<?php
declare(strict_types=1);
namespace App\Services;
use App\Models\User;
class MentionService
{
    public static function render(
        string $content
    ): string {
        $content = htmlspecialchars(
            $content,
            ENT_QUOTES,
            'UTF-8'
        );
        $content = preg_replace(
            '/@([A-Za-z0-9_]+)/',
            '<a href="/@$1">@$1</a>',
            $content
        );
        $content = HashtagService::render(
            $content,
            false
        );
        return nl2br(
            $content
        );
    }
    public static function extractHandles(
        string $content
    ): array {
        preg_match_all(
            '/@([A-Za-z0-9_]+)/',
            $content,
            $matches
        );
        return array_unique(
            $matches[1] ?? []
        );
    }
    public static function notifyMentions(
        string $content,
        int $actorId,
        string $type,
        int $referenceId
    ): void {
        $handles = static::extractHandles(
            $content
        );
        foreach ($handles as $handle) {
            $user = User::where(
                'handle',
                $handle
            );
            if (! $user) {
                continue;
            }
            if ((int) $user->id === $actorId) {
                continue;
            }
            NotificationService::notify(
                (int) $user->id,
                $type,
                $actorId,
                $type === 'mention_writ' ? 'writ' : 'comment',
                $referenceId,
                ['handle' => $handle],
                // One mention of this recipient in this unit of work, so a
                // re-processed mention cannot notify the same person twice.
                'mention:' . $type . ':' . $referenceId . ':' . (int) $user->id
            );
        }
    }
}