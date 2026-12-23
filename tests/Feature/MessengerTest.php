<?php

declare(strict_types=1);

use MiraFive\MiraError;
use MiraFive\Symfony\Messenger\DeliverBatch;
use MiraFive\Symfony\Messenger\DeliverBatchHandler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

function messengerConfig(): array
{
    return [
        'messenger' => [
            'transports' => ['mirafive' => 'in-memory://'],
            'routing' => [DeliverBatch::class => 'mirafive'],
        ],
    ];
}

it('hands batches to Messenger instead of sending them', function (): void {
    $kernel = $this->boot(['messenger' => true], messengerConfig());

    $this->serve($kernel, Request::create('/track'));

    $queue = $this->service($kernel, 'messenger.transport.mirafive');
    assert($queue instanceof InMemoryTransport);
    $messages = $queue->getSent();

    expect($this->recording($kernel)->requests())->toBe([])
        ->and($messages)->toHaveCount(1);

    $message = $messages[0]->getMessage();
    assert($message instanceof DeliverBatch);
    expect(time() - ($message->at ?? 0))->toBeLessThan(5);
    $batch = json_decode($message->payload, true);

    expect($batch['seq'])->toBe(1)
        ->and(array_column($batch['events'], 'event'))->toBe(['checkout_completed', '$revenue'])
        ->and($message->payload)->not->toContain('secretTail');

    $handler = $this->service($kernel, DeliverBatchHandler::class);
    assert($handler instanceof DeliverBatchHandler);
    $handler($message);
    $handler($message);

    [$first, $second] = $this->recording($kernel)->requests();

    expect($first['batch']['events'])->toBe($second['batch']['events'])
        ->and($first['batch']['seq'])->toBe(1)
        ->and($first['headers']['Authorization'])->toBe('Bearer mira_sk_live_secretTail');
});

it('retries for a day, whatever the retry strategy allows, and then hands it to the failure transport', function (int $age, ?int $delay): void {
    $kernel = $this->boot(['messenger' => true, 'max_retries' => 0], messengerConfig());
    $handler = $this->service($kernel, DeliverBatchHandler::class);
    assert($handler instanceof DeliverBatchHandler);
    $this->recording($kernel)->answerNext(answer(503));

    try {
        $handler(new DeliverBatch('{"stream":"s","seq":1,"events":[{"event_id":"x"}]}', time() - $age));
        $error = null;
    } catch (ExceptionInterface $error) {
        // Messenger's default strategy would give up after 7 seconds.
    }

    expect($error)->toBeInstanceOf($delay === null ? UnrecoverableMessageHandlingException::class : RecoverableMessageHandlingException::class)
        ->and($error?->getPrevious())->toBeInstanceOf(MiraError::class)
        ->and($error instanceof RecoverableMessageHandlingException ? $error->getRetryDelay() : null)->toBe($delay);
})->with([
    'just now' => [0, 10_000],
    'for ten minutes' => [600, 300_000],
    'for ten hours' => [36_000, 3_600_000],
    'for a day' => [86_400, null],
]);

it('leaves a message that version 2.3 queued to the retry strategy', function (): void {
    $kernel = $this->boot(['messenger' => true, 'max_retries' => 0], messengerConfig());
    $handler = $this->service($kernel, DeliverBatchHandler::class);
    assert($handler instanceof DeliverBatchHandler);
    $this->recording($kernel)->answerNext(answer(503));
    $payload = '{"stream":"s","seq":1,"events":[{"event_id":"x"}]}';

    $message = unserialize(sprintf('O:%d:"%s":1:{s:7:"payload";s:%d:"%s";}', strlen(DeliverBatch::class), DeliverBatch::class, strlen($payload), $payload));
    assert($message instanceof DeliverBatch);

    expect(fn () => $handler($message))->toThrow(MiraError::class);
});

it('throws what the ingest refuses for good as unrecoverable', function (): void {
    $kernel = $this->boot(['messenger' => true], messengerConfig());
    $handler = $this->service($kernel, DeliverBatchHandler::class);
    assert($handler instanceof DeliverBatchHandler);
    $message = new DeliverBatch('{"stream":"s","seq":1,"events":[{"event_id":"x"}]}');

    $this->recording($kernel)->answerNext(answer(400, ['error' => 'invalid_batch']));
    expect(fn () => $handler($message))->toThrow(UnrecoverableMessageHandlingException::class);

    expect(fn () => $handler(new DeliverBatch('not json')))->toThrow(UnrecoverableMessageHandlingException::class);
});

it('fails a batch on a worker without a secret key', function (): void {
    $kernel = $this->boot(['messenger' => true, 'secret_key' => null], messengerConfig());
    $handler = $this->service($kernel, DeliverBatchHandler::class);
    assert($handler instanceof DeliverBatchHandler);

    $handler(new DeliverBatch('{"stream":"s","seq":1,"events":[{}]}'));
})->throws(UnrecoverableMessageHandlingException::class, 'no secret key');

it('hands nothing to Messenger with a public key in place of the secret key', function (): void {
    $kernel = $this->boot(['messenger' => true, 'secret_key' => 'mira_pk_live_1'], messengerConfig());

    $this->serve($kernel, Request::create('/track'));

    $queue = $this->service($kernel, 'messenger.transport.mirafive');
    assert($queue instanceof InMemoryTransport);

    expect($queue->getSent())->toBe([])
        ->and($this->recording($kernel)->requests())->toBe([]);
});
