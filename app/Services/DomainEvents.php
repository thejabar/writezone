<?php

declare(strict_types=1);

namespace App\Services;

/**
 * WZ-38: the closed vocabulary of domain event names.
 *
 * A name outside this list is rejected rather than recorded, so a typo in an
 * emitting call site cannot create a permanently unhandled event that the
 * notification processor silently ignores. The list is deliberately the single
 * place an event name may be introduced.
 *
 * NOT every event is notification-worthy: `writ.viewed` and `search.performed`
 * exist for analytics and feeds and would flood a recipient's notification
 * list if they produced notifications.
 */
final class DomainEvents
{
    public const WRIT_PUBLISHED = 'writ.published';
    public const WRIT_UPDATED = 'writ.updated';
    public const WRIT_ARCHIVED = 'writ.archived';
    public const WRIT_BOOKMARKED = 'writ.bookmarked';
    public const COMMENT_CREATED = 'comment.created';
    public const DISCUSSION_CREATED = 'discussion.created';
    public const DISCUSSION_REPLIED = 'discussion.replied';
    public const QUESTION_ASKED = 'question.asked';
    public const ANSWER_SUBMITTED = 'answer.submitted';
    public const ANSWER_ACCEPTED = 'answer.accepted';
    public const COMMUNITY_JOINED = 'community.joined';
    public const USER_FOLLOWED = 'user.followed';
    public const REACTION_ADDED = 'reaction.added';
    public const MENTION_CREATED = 'mention.created';
    public const MODERATION_ACTION = 'moderation.action';
    public const CONTENT_REMOVED = 'content.removed';
    public const KNOWLEDGE_EDGE_CREATED = 'knowledge.edge.created';
    public const WRIT_VIEWED = 'writ.viewed';
    public const SEARCH_PERFORMED = 'search.performed';

    /** @var string[] */
    private const ALL = [
        self::WRIT_PUBLISHED,
        self::WRIT_UPDATED,
        self::WRIT_ARCHIVED,
        self::WRIT_BOOKMARKED,
        self::COMMENT_CREATED,
        self::DISCUSSION_CREATED,
        self::DISCUSSION_REPLIED,
        self::QUESTION_ASKED,
        self::ANSWER_SUBMITTED,
        self::ANSWER_ACCEPTED,
        self::COMMUNITY_JOINED,
        self::USER_FOLLOWED,
        self::REACTION_ADDED,
        self::MENTION_CREATED,
        self::MODERATION_ACTION,
        self::CONTENT_REMOVED,
        self::KNOWLEDGE_EDGE_CREATED,
        self::WRIT_VIEWED,
        self::SEARCH_PERFORMED,
    ];

    /**
     * @return string[]
     */
    public static function all(): array
    {
        return self::ALL;
    }

    public static function isKnown(string $name): bool
    {
        return in_array($name, self::ALL, true);
    }

    /**
     * The notification type a domain event produces, or null when the event
     * must not notify (see the class docblock).
     *
     * The values are the type strings the notifications view already renders,
     * so an event-driven notification reads correctly rather than falling
     * through to "Notification received."
     */
    public static function notificationType(string $name): ?string
    {
        $map = [
            self::WRIT_PUBLISHED => 'writ_published',
            self::WRIT_UPDATED => 'writ_updated',
            self::WRIT_ARCHIVED => 'writ_archived',
            self::WRIT_BOOKMARKED => 'writ_bookmarked',
            self::COMMENT_CREATED => 'comment_created',
            self::DISCUSSION_CREATED => 'discussion_created',
            self::DISCUSSION_REPLIED => 'reply_created',
            self::QUESTION_ASKED => 'question_asked',
            self::ANSWER_SUBMITTED => 'answer_submitted',
            self::ANSWER_ACCEPTED => 'answer_accepted',
            self::COMMUNITY_JOINED => 'community_joined',
            self::USER_FOLLOWED => 'user_followed',
            self::REACTION_ADDED => 'reaction_added',
            self::MENTION_CREATED => 'mention_created',
            self::MODERATION_ACTION => 'moderation_action',
            self::CONTENT_REMOVED => 'content_removed',
            self::KNOWLEDGE_EDGE_CREATED => 'knowledge_edge_created',
        ];

        return $map[$name] ?? null;
    }
}