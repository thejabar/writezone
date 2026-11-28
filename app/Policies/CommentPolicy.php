<?php
declare(strict_types=1);

namespace App\Policies;

final class CommentPolicy
{
    public function update(int|string $userId, object $comment): bool
    {
        return (int) ($comment->user_id ?? 0) === (int) $userId;
    }

    public function delete(int|string $userId, object $comment): bool
    {
        return (int) ($comment->user_id ?? 0) === (int) $userId;
    }
}
