<?php

declare(strict_types=1);

namespace App\Services;

/**
 * WZ-AZ-18 / WP-05: the durable event reader's consumer layer.
 *
 * WP-02 made the durable bus authoritative and gave it claiming, bounded
 * explicit retry and stale-claim recovery. What it did not have was an
 * explicit answer to "which event has which consumer" and "what does a
 * well-formed payload look like". This class supplies both, on the existing
 * infrastructure - no second event system, no new queue, no replay mechanism.
 *
 * TWO RULES GOVERN WHAT IS HERE:
 *
 * 1. Not every event needs a consumer. The mapping below is the complete set
 *    of consumer requirements the product currently has. Events outside it
 *    (writ.viewed, search.performed, and every historical name without an
 *    entry) are settled without consumers - they are records, not requests.
 *    Adding an entry here is a product decision, made with a requirement
 *    behind it (WP-11's fan-out will add the first new one).
 *
 * 2. A contract is validated BEFORE any consumer runs. An event whose payload
 *    does not match its contract is failed with a diagnostic, never processed
 *    against a malformed shape. Events without a registered contract (the
 *    historical vocabulary) are not subject to validation - no contract is
 *    invented for them retroactively.
 *
 * The notification consumer is the existing delivery path (preferences,
 * deduplication on the event id, actor exclusion via NotificationService,
 * destination access re-checked at render time). A notification is never an
 * access-control bypass.
 */
final class EventConsumers
{
    /**
     * The complete event-to-consumer mapping. Consumer names are identifiers
     * of processing strategies, not classes: 'notification' is the delivery
     * path implemented by NotificationDispatcher.
     *
     * The rule this mapping encodes: an event that the vocabulary marks
     * notification-worthy has the notification consumer (and, where the
     * recorded policy calls for it, a fan-out consumer); an event that is
     * not (writ.viewed, search.performed) has no consumer at all - it is a
     * record, not a request. The EventReaderRegression suite pins the
     * mapping against the vocabulary in both directions, so the two can
     * never silently diverge. Adding an entry is a product decision made
     * with a requirement behind it.
     *
     * WZ-AZ-27 / WP-11 (D-011): the first deliberate expansion. writ.published
     * gains the 'follower-notification' consumer alongside 'notification':
     * the author's followers are notified about a new public publication.
     * The policy that governs it (which events fan out, to whom, bounded and
     * deduplicated how) is recorded as D-011 in docs/DECISIONS.md - this is
     * the expansion WP-05's discipline exists to control, not a casual one.
     * The two-way invariant is unchanged: writ.published is still
     * notification-worthy (notificationType is non-null) and still mapped;
     * only the number of consumers grew, under a recorded decision.
     *
     * WZ-AZ-28 / batch 5 (BT5-01, cluster 13): the second deliberate
     * expansion. writ.published gains the 'derivation' consumer: shared-topic
     * knowledge edges derive in production, not only in tests (the W-2 finding
     * closes - the derive capability gains its production trigger). The
     * requirement behind the entry is the registered cluster 13 task, and the
     * gate (knowledge_graph.derive) is inherited at the service entry point
     * (the K19 pattern). Derivation writes edges, never content, and is
     * idempotent by construction (the exists()-before-link contract).
     *
     * @var array<string, string[]>
     */
    public const MAPPINGS = [
        // Writ lifecycle (the production emitters, WP-02).
        // WZ-AZ-27 / WP-11 (D-011): the follower fan-out consumer joins the
        // notification consumer on the one event the policy fans out.
        // WZ-AZ-28 / batch 5 (BT5-01): the derivation consumer closes W-2.
        DomainEvents::WRIT_PUBLISHED => ['notification', 'follower-notification', 'derivation'],
        DomainEvents::WRIT_UPDATED => ['notification'],
        DomainEvents::WRIT_ARCHIVED => ['notification'],
        DomainEvents::WRIT_BOOKMARKED => ['notification'],
        // Engagement and community.
        DomainEvents::COMMENT_CREATED => ['notification'],
        DomainEvents::DISCUSSION_CREATED => ['notification'],
        DomainEvents::DISCUSSION_REPLIED => ['notification'],
        DomainEvents::QUESTION_ASKED => ['notification'],
        DomainEvents::ANSWER_SUBMITTED => ['notification'],
        DomainEvents::ANSWER_ACCEPTED => ['notification'],
        DomainEvents::COMMUNITY_JOINED => ['notification'],
        DomainEvents::USER_FOLLOWED => ['notification'],
        DomainEvents::REACTION_ADDED => ['notification'],
        DomainEvents::MENTION_CREATED => ['notification'],
        // Governance.
        DomainEvents::MODERATION_ACTION => ['notification'],
        DomainEvents::CONTENT_REMOVED => ['notification'],
        DomainEvents::KNOWLEDGE_EDGE_CREATED => ['notification'],
    ];

    /**
     * Payload contracts for the events the production emitters produce.
     * Each entry: required field => expected scalar type ('int' or 'string').
     *
     * @var array<string, array<string, string>>
     */
    public const CONTRACTS = [
        DomainEvents::WRIT_PUBLISHED => [
            'writ_id' => 'int',
            'author_id' => 'int',
        ],
        DomainEvents::WRIT_UPDATED => [
            'writ_id' => 'int',
            'author_id' => 'int',
            'version' => 'int',
        ],
        DomainEvents::WRIT_ARCHIVED => [
            'writ_id' => 'int',
            'author_id' => 'int',
        ],
    ];

    /**
     * The consumers an event name maps to. An empty array is a legitimate,
     * explicit answer: the event is a record, not a request.
     *
     * @return string[]
     */
    public static function consumersFor(string $eventName): array
    {
        return self::MAPPINGS[$eventName] ?? [];
    }

    /**
     * Whether a payload contract is registered for the event name. Only
     * contracted events are validated; the absence of a contract is not an
     * error and no contract is invented retroactively for historical names.
     */
    public static function hasContract(string $eventName): bool
    {
        return isset(self::CONTRACTS[$eventName]);
    }

    /**
     * Validate a decoded payload against the event's contract.
     *
     * @param array<string,mixed>|null $payload the decoded JSON payload (null when the row carries none)
     * @return string|null null when valid or uncontracted; otherwise a diagnostic safe to store
     */
    public static function validate(string $eventName, ?array $payload): ?string
    {
        if (! self::hasContract($eventName)) {
            return null;
        }

        if ($payload === null) {
            return 'contract violation: payload missing for a contracted event';
        }

        foreach (self::CONTRACTS[$eventName] as $field => $type) {
            if (! array_key_exists($field, $payload)) {
                return "contract violation: missing field {$field}";
            }
            $value = $payload[$field];
            if ($type === 'int' && ! is_int($value)) {
                return "contract violation: field {$field} must be an integer";
            }
            if ($type === 'string' && ! is_string($value)) {
                return "contract violation: field {$field} must be a string";
            }
        }

        return null;
    }

    /**
     * Decode an event row's payload for validation. A row with no payload
     * decodes to null; a row with malformed JSON decodes to an empty array,
     * which a contracted event then fails on (a contracted event with no
     * usable payload is a contract violation, not a parse surprise).
     *
     * @param array<string,mixed> $event a domain_events row
     * @return array<string,mixed>|null
     */
    public static function decodePayload(array $event): ?array
    {
        $raw = (string) ($event['payload'] ?? '');
        if (trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }
}