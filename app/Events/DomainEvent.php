<?php

declare(strict_types=1);

namespace App\Events;

use App\Events\Contracts\Event;

/**
 * An event that actually happened, as a value.
 *
 * The Event contract already existed and the dispatcher already runs it; what
 * was missing was something to construct one at a call site without hand-rolling
 * name(), payload() and occurredAt() every time, which is why services had no
 * reason to emit anything durable. This is the emitter's building block, not a
 * second contract.
 */
final class DomainEvent implements Event
{
    /**
     * @param array<string,mixed> $payload
     */
    public function __construct(
        private string $eventName,
        private array $payload = [],
        private ?\DateTimeImmutable $occurredAt = null
    ) {
    }

    public function name(): string
    {
        return $this->eventName;
    }

    public function payload(): array
    {
        return $this->payload;
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt ?? new \DateTimeImmutable();
    }
}