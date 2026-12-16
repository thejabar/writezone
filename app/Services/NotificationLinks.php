<?php

declare(strict_types=1);

namespace App\Services;

/**
 * WZ-40 Stage 1: where a notification points.
 *
 * A notification that says something happened and offers nowhere to go is a
 * record, not a centre. Each type resolves to the destination a user would
 * actually want: the writ they were mentioned in, the discussion they were replied
 * to, the question their answer belongs to, the profile that followed them.
 *
 * The reference_id is a database id, not a public identifier, so the link
 * resolves through the owning service rather than assuming a route shape - a
 * numeric id in a URL would leak a sequential key and break the moment routes
 * change.
 */
final class NotificationLinks
{
    /**
     * The URL for a notification, or null when it has no readable destination.
     * Null means the centre still shows the entry; it just is not a link.
     */
    public static function for(array $notification): ?string
    {
        $type = (string) ($notification['type'] ?? '');
        $referenceType = (string) ($notification['reference_type'] ?? '');
        $referenceId = (int) ($notification['reference_id'] ?? 0);

        if ($referenceId <= 0) {
            return null;
        }

        switch ($type) {
            case 'user_followed':
                return self::profileUrl($referenceId);
            case 'reaction_added':
            case 'writ_published':
            case 'writ_bookmarked':
            case 'comment_created':
                return self::writUrl($referenceId);
            case 'reply_created':
                // The reference is the parent comment the reply answers (the
                // producer's unit of work); the destination is the writ the
                // comment lives on - comments have no page of their own.
                return self::commentWritUrl($referenceId);
            case 'mention_writ':
                return self::writUrl($referenceId);
            case 'mention_comment':
            case 'mention_reply':
                // A mention of a comment or of a comment-reply: the reference
                // is the comment id, and the destination is its writ.
                return self::commentWritUrl($referenceId);
            case 'mention_created':
                // The generic mention resolves through its reference type.
                return match ($referenceType) {
                    'writ' => self::writUrl($referenceId),
                    'comment' => self::commentWritUrl($referenceId),
                    default => null,
                };
            case 'discussion_created':
                return self::discussionUrl($referenceId);
            case 'question_asked':
            case 'answer_submitted':
            case 'answer_accepted':
                return self::questionUrl($referenceId);
            case 'moderation_action':
            case 'content_removed':
                // Both stay null on purpose. moderation_action's destination
                // depends on the action taken: restricted content is hidden
                // from everyone, author included (T-01), so a fixed link
                // would be a dead end, and resolving per-action belongs with
                // the notification fan-out work. The moderation journey's
                // navigation fix is the queue's "View content" link
                // (subjectUrl below), which JI-11 proves. content_removed's
                // subject is gone by definition. A link that 404s is worse
                // than an entry that is plainly not navigable.
                return null;
            case 'writ_updated':
            case 'writ_archived':
                // Lifecycle notifications resolve their writ through the
                // closed registry; when their producers arrive (fan-out), the
                // destination is the writ's page, which re-checks access.
                return self::subjectUrl($referenceType, $referenceId);
            case 'community_joined':
                return self::communityUrl($referenceId);
            default:
                return null;
        }
    }

    /**
     * WZ-AZ-19 / WP-06: where a content subject lives, for surfaces that show
     * subjects rather than notifications (the moderation queue). Resolves
     * through the closed subject registry; an answer resolves to its question,
     * because answers have no page of their own. An unknown or missing subject
     * resolves to null - never a fabricated URL.
     */
    public static function subjectUrl(string $subjectType, int $subjectId): ?string
    {
        if ($subjectId <= 0) {
            return null;
        }
        switch ($subjectType) {
            case 'writ':
                return self::writUrl($subjectId);
            case 'discussion':
                return self::discussionUrl($subjectId);
            case 'question':
                return self::questionUrl($subjectId);
            case 'answer':
                $stmt = \Core\Database\Connection::getInstance()->prepare(
                    'SELECT question_id FROM answers WHERE id = :id LIMIT 1'
                );
                $stmt->execute([':id' => $subjectId]);
                $questionId = $stmt->fetchColumn();
                return is_numeric($questionId) ? self::questionUrl((int) $questionId) : null;
            default:
                return null;
        }
    }

    /**
     * A human-readable sentence for a notification, so the view does not have to
     * carry a copy of the type vocabulary.
     */
    public static function label(array $notification): string
    {
        $type = (string) ($notification['type'] ?? '');
        $handle = (string) ($notification['handle'] ?? $notification['username'] ?? 'Someone');

        $messages = [
            'user_followed' => '@%s followed you.',
            'reaction_added' => '@%s reacted to your content.',
            'reply_created' => '@%s replied to your comment.',
            'mention_created' => '@%s mentioned you.',
            'writ_published' => '@%s published something you follow.',
            'discussion_created' => '@%s started a discussion you follow.',
            'question_asked' => '@%s asked a question.',
            'answer_submitted' => '@%s answered your question.',
            'answer_accepted' => '@%s accepted your answer.',
            'comment_created' => '@%s commented on your writ.',
            'writ_bookmarked' => '@%s bookmarked your writ.',
            'moderation_action' => 'A moderator acted on your content.',
            // WZ-AZ-19 / WP-06: the mention types the producers actually emit
            // (MentionService) had no templates and rendered the generic
            // fallback; they now say what happened and where.
            'mention_writ' => '@%s mentioned you in a writ.',
            'mention_comment' => '@%s mentioned you in a comment.',
            'mention_reply' => '@%s mentioned you in a reply.',
        ];

        $template = $messages[$type] ?? 'You have a new notification.';

        return sprintf($template, $handle);
    }

    /**
     * The category a notification belongs to, for the centre's filters.
     */
    public static function category(string $type): string
    {
        foreach (NotificationService::categories() as $category => $categoryType) {
            if ($categoryType === $type) {
                return $category;
            }
        }
        return 'other';
    }

    private static function writUrl(int $writId): ?string
    {
        $stmt = \Core\Database\Connection::getInstance()->prepare(
            'SELECT public_id FROM writs WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $writId]);
        $publicId = $stmt->fetchColumn();
        return is_string($publicId) && $publicId !== '' ? '/writs/' . $publicId : null;
    }

    private static function profileUrl(int $userId): ?string
    {
        $stmt = \Core\Database\Connection::getInstance()->prepare(
            'SELECT handle FROM users WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $userId]);
        $handle = $stmt->fetchColumn();
        return is_string($handle) && $handle !== '' ? '/@' . $handle : null;
    }

    private static function discussionUrl(int $discussionId): ?string
    {
        $stmt = \Core\Database\Connection::getInstance()->prepare(
            'SELECT id FROM discussions WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $discussionId]);
        return $stmt->fetchColumn() !== false ? '/discussions/' . $discussionId : null;
    }

    private static function questionUrl(int $questionId): ?string
    {
        $stmt = \Core\Database\Connection::getInstance()->prepare(
            'SELECT id FROM questions WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $questionId]);
        return $stmt->fetchColumn() !== false ? '/questions/' . $questionId : null;
    }

    private static function communityUrl(int $communityId): ?string
    {
        $stmt = \Core\Database\Connection::getInstance()->prepare(
            'SELECT id FROM communities WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $communityId]);
        return $stmt->fetchColumn() !== false ? '/communities/' . $communityId : null;
    }

    private static function commentWritUrl(int $commentId): ?string
    {
        $stmt = \Core\Database\Connection::getInstance()->prepare(
            'SELECT writ_id FROM comments WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $commentId]);
        $writId = $stmt->fetchColumn();
        return is_numeric($writId) ? self::writUrl((int) $writId) : null;
    }
}