<?php

declare(strict_types=1);

namespace MiraFive\Symfony\Messenger;

/** One batch as the client handed it off. It carries no key: the worker sends it with its own. */
final readonly class DeliverBatch
{
    /**
     * @param  int|null  $at  when it was handed off, in epoch seconds. Messages that version 2.3 queued have none: read it with `??`
     */
    public function __construct(public string $payload, public ?int $at = null) {}
}
