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
                return self::pending('reply', $referenceType, $referenceId);
            case 'mention_created':
            case 'mention_reply':
            case 'mention_writ':
            case 'mention_comment':
                return self::pending('mention', $referenceType, $referenceId);
            case 'discussion_created':
                return self::pending('discussion', $referenceType, $referenceId);
            case 'question_asked':
            case 'answer_submitted':
            case 'answer_accepted':
                return self::pending('question', $referenceType, $referenceId);
            case 'moderation_action':
                return null;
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

    /**
     * A destination whose route does not exist yet in the application.
     *
     * Returning null rather than a fabricated URL is deliberate: a link that
     * 404s is worse than an entry that is plainly not yet navigable, and the
     * routes arrive with the Stage 4-6 interfaces.
     */
    private static function pending(string $kind, string $referenceType, int $referenceId): ?string
    {
        return null;
    }
}