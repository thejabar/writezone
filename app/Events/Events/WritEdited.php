<?php

declare(strict_types=1);

namespace App\Events\Events;

use App\Events\Contracts\Event;
use DateTimeImmutable;

/**
 * WP-02: a writ's content was edited and the new immutable version recorded.
 *
 * The payload carries the aggregate, the actor and the version number - and
 * deliberately NOT the content: an event is a durable internal record, not a
 * copy of the writ, and consumers re-evaluate access where they produce
 * user-facing results (T-01/D-002).
 */
final class WritEdited implements Event
{
    private readonly DateTimeImmutable $occurredAt;

    public function __construct(
        private readonly int $writId,
        private readonly int $authorId,
        private readonly int $version,
        ?DateTimeImmutable $occurredAt = null
    ) {
        $this->occurredAt = $occurredAt ?? new DateTimeImmutable();
    }

    public function name(): string
    {
        return 'writ.updated';
    }

    public function payload(): array
    {
        return [
            'writ_id'   => $this->writId,
            'author_id' => $this->authorId,
            'version'   => $this->version,
        ];
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}