<?php

declare(strict_types=1);

namespace MiraFive\Symfony\Messenger;

use MiraFive\MiraError;
use MiraFive\Symfony\ClientFactory;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Sends one queued batch with the worker's client: the same events and sequence number however
 * often it runs. While the ingest cannot be reached Messenger tries again for a day; its retry
 * strategies give up sooner, by default after seven seconds. After that, or when the ingest refuses
 * the batch or the worker has no secret key, it goes to the failure transport.
 */
final readonly class DeliverBatchHandler
{
    private const int DAY = 86_400;

    public function __construct(private ClientFactory $clients, private ?LoggerInterface $logger = null) {}

    public function __invoke(DeliverBatch $message): void
    {
        // Switched off on this worker: dropped on purpose, as everything else is.
        if (! $this->clients->switchedOn()) {
            return;
        }

        if ($this->clients->secretKey() === '') {
            $problem = 'MIRA FIVE cannot deliver a queued batch: this worker has no secret key (MIRAFIVE_SECRET_KEY).';
            $this->logger?->error($problem);

            throw new UnrecoverableMessageHandlingException($problem);
        }

        try {
            $this->clients->mira()->deliverPrepared($message->payload);
        } catch (MiraError $error) {
            $age = time() - ($message->at ?? time());

            throw match (true) {
                ! $error->retryable, $age >= self::DAY => new UnrecoverableMessageHandlingException($error->getMessage(), 0, $error),
                // Nobody knows how long this one has waited: the transport's retry strategy decides.
                ($message->at ?? null) === null => $error,
                // The longer it has waited, the longer the next wait: 10 seconds at first, an hour at the end.
                default => new RecoverableMessageHandlingException($error->getMessage(), 0, $error, 1000 * min(3600, max(10, intdiv($age, 2)))),
            };
        }
    }
}
