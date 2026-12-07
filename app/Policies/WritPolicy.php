<?php
declare(strict_types=1);

namespace App\Policies;

final class WritPolicy
{
    public function update(int|string $userId, object $writ): bool
    {
        return (int) ($writ->user_id ?? 0) === (int) $userId;
    }

    public function delete(int|string $userId, object $writ): bool
    {
        return (int) ($writ->user_id ?? 0) === (int) $userId;
    }
}
