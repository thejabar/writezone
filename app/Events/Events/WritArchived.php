<?php

declare(strict_types=1);

namespace App\Events\Events;

use App\Events\Contracts\Event;
use DateTimeImmutable;

/**
 * WP-02: a writ was archived (reversible only through the workflow's own
 * rules - archiving is a distinct state, not a delete).
 *
 * As with the other writ events, the payload carries no content.
 */
final class WritArchived implements Event
{
    private readonly DateTimeImmutable $occurredAt;

    public function __construct(
        private readonly int $writId,
        private readonly int $authorId,
        ?DateTimeImmutable $occurredAt = null
    ) {
        $this->occurredAt = $occurredAt ?? new DateTimeImmutable();
    }

    public function name(): string
    {
        return 'writ.archived';
    }

    public function payload(): array
    {
        return [
            'writ_id'   => $this->writId,
            'author_id' => $this->authorId,
        ];
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}