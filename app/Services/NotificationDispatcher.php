<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\EventStore;
use Core\Database\Connection;
use PDO;

/**
 * WZ-40 Stage 1: the bridge from the event log to notifications.
 *
 * WZ-38 Stage 1 built a durable event log with a claim protocol, and nothing
 * consumed it. Every reaction, every knowledge edge and every moderation action
 * wrote an event that nothing ever read, so the owner was never told. The write
 * path existed and the read path did not.
 *
 * This dispatches pending events into notifications and settles each event:
 * processed when a notification was produced or deliberately not, failed when the
 * attempt raised, with the error recorded and the attempt counted. A failed event
 * stays out of the pending set until it is retried deliberately, so one broken
 * event cannot block every event behind it forever.
 *
 * A user's preferences are honoured here, not at the write path: an event is
 * recorded either way, because a preference decides delivery, not what happened.
 * A muted type is settled without producing a notification rather than being
 * retried forever.
 */
final class NotificationDispatcher
{
    /**
     * WZ-AZ-27 / WP-11 (D-011): the fan-out bound. One publication notifies at
     * most this many followers, in deterministic order (oldest follow first).
     * The bound exists because the platform has no queue infrastructure: a
     * dispatch run processes events inline, and an unbounded fan-out would let
     * one large audience stall the whole run.
     */
    public const FANOUT_LIMIT = 500;

    /**
     * Process pending events. Returns the counts, so a caller can tell "nothing
     * to do" from "everything failed".
     *
     * WP-05: the loop now runs through the explicit consumer framework
     * (EventConsumers): contract validation before any consumer runs, the
     * event-to-consumer mapping decides what an event means, and the
     * notification consumer honours the notifications.enabled switch - the
     * switch whose registered description covers "creating, delivering and
     * listing notifications", and which closes the recorded open finding that
     * notification creation was ungated at the dispatcher layer. With the
     * switch off, a mapped event is settled without notifying (the same
     * treatment a muted preference receives): the event is a record of what
     * happened, and the switch decides delivery, not the record.
     *
     * @return array{processed:int,notified:int,failed:int,skipped:int,contract_failed:int}
     */
    public static function run(int $limit = 50): array
    {
        $store = new EventStore();
        $events = $store->pending($limit);

        $processed = 0;
        $notified = 0;
        $failed = 0;
        $skipped = 0;
        $contractFailed = 0;

        foreach ($events as $event) {
            $id = (int) ($event['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            // WP-02: claim before processing. The claim is a single atomic
            // UPDATE, so exactly one concurrent worker wins an event and the
            // other skips it - uncontrolled concurrent delivery is gone. A
            // claimed event that this worker cannot finish stays 'processing'
            // for stale-claim recovery, never blindly redelivered.
            if (! $store->claim($id)) {
                continue;
            }

            try {
                // WP-05: contract validation before any consumer runs. A
                // contracted event with a malformed payload is failed with a
                // diagnostic, never processed against a malformed shape.
                $eventName = (string) ($event['name'] ?? '');
                $contractError = EventConsumers::validate($eventName, EventConsumers::decodePayload($event));
                if ($contractError !== null) {
                    $store->markFailed($id, $contractError);
                    $contractFailed++;
                    continue;
                }

                $consumers = EventConsumers::consumersFor($eventName);
                $notificationProduced = false;

                foreach ($consumers as $consumer) {
                    if ($consumer !== 'notification' && $consumer !== 'follower-notification'
                        && $consumer !== 'derivation') {
                        // The mapping is closed and known; an unknown consumer
                        // name is a programming error, settled as a failure
                        // rather than silently ignored.
                        throw new \RuntimeException('Unknown event consumer: ' . $consumer . '.');
                    }
                    if ($consumer === 'derivation') {
                        // WZ-AZ-28 / batch 5 (BT5-01, cluster 13): shared-topic
                        // knowledge edges derive in production. Derivation is
                        // graph work, not notification, so:
                        //   - the notifications.enabled gate does not govern it
                        //     (that switch covers notification creation; the
                        //     derivation gate, knowledge_graph.derive, lives at
                        //     the service entry point - the K19 pattern);
                        //   - the notification counters do not move for it
                        //     (ER-14's result keys stand unchanged).
                        self::deliverDerivation($event);
                        continue;
                    }
                    if (! FeatureSwitches::enabled('notifications.enabled')) {
                        // The switch gates creation (its registered description
                        // covers it): settled without notifying, like a mute.
                        // WZ-AZ-27 / WP-11: the gate is inherited by every
                        // notification-side consumer of the event, the fan-out
                        // consumer included.
                        continue;
                    }
                    if ($consumer === 'follower-notification') {
                        // WZ-AZ-27 / WP-11 (D-011): the author's followers are
                        // notified about a new public publication - recipients
                        // resolved at the query level, per-recipient preferences
                        // and per-recipient dedupe.
                        if (self::deliverToFollowers($event) > 0) {
                            $notificationProduced = true;
                        }
                        continue;
                    }
                    $notificationId = self::deliver($event);
                    if ($notificationId !== null) {
                        $notificationProduced = true;
                    }
                }

                $store->markProcessed($id);
                $processed++;
                if ($notificationProduced) {
                    $notified++;
                } else {
                    $skipped++;
                }
            } catch (\Throwable $e) {
                // A failing event is not left pending: it is marked failed with the
                // attempt counted, so it does not block the queue and its record
                // shows the failure. Bounded retry is an explicit operator action
                // (EventStore::retryFailed), never automatic - historical failed
                // events are not replayed.
                $store->markFailed($id, $e->getMessage());
                $failed++;
            }
        }

        return [
            'processed' => $processed,
            'notified' => $notified,
            'failed' => $failed,
            'skipped' => $skipped,
            'contract_failed' => $contractFailed,
        ];
    }

    /**
     * Deliver one event as a notification, or return null when the user's
     * preferences ask for none.
     *
     * @param array<string,mixed> $event
     */
    public static function deliver(array $event): ?int
    {
        $recipientId = (int) ($event['recipient_id'] ?? 0);
        if ($recipientId <= 0) {
            return null;
        }

        $type = DomainEvents::notificationType((string) ($event['name'] ?? ''));
        if ($type === null) {
            // An event that is not notification-worthy is settled, not retried.
            return null;
        }

        if (! NotificationService::prefers($recipientId, $type)) {
            return null;
        }

        return NotificationService::fromDomainEvent($event);
    }

    /**
     * WZ-AZ-27 / WP-11 (D-011): deliver one event to the author's followers.
     *
     * Only writ.published is mapped to this consumer; the name guard is
     * defensive. The recipient set is resolved at the query level under the
     * recorded policy:
     *
     *   - the writ must still be published, public and unrestricted at fan-out
     *     time - a notification is never produced for content a recipient
     *     cannot see (the same rule every read surface composes);
     *   - recipients are the author's ACTIVE followers: a closed account
     *     receives nothing (its follow row stays intact for audit, D-008);
     *   - the audience is bounded (FANOUT_LIMIT) and deterministic (oldest
     *     follow first), so the bound cannot silently reorder who is heard;
     *   - each recipient's writ_published preference is honoured individually -
     *     a mute is one user's choice, not the event's;
     *   - each notification carries a per-recipient dedupe key
     *     (evt:{event_id}:f{follower_id}), so a retry of the same event cannot
     *     produce a duplicate.
     *
     * Actor exclusion is composed by NotificationService::notify (an actor is
     * never their own recipient); the author cannot follow themselves anyway
     * (FollowController refuses self-follows), so the set cannot contain them.
     *
     * @param array<string,mixed> $event
     * @return int the number of notifications produced
     */
    public static function deliverToFollowers(array $event): int
    {
        if ((string) ($event['name'] ?? '') !== DomainEvents::WRIT_PUBLISHED) {
            return 0;
        }

        $payload = EventConsumers::decodePayload($event);
        $writId = (int) ($payload['writ_id'] ?? 0);
        $authorId = (int) ($payload['author_id'] ?? 0);
        if ($writId <= 0 || $authorId <= 0) {
            return 0;
        }

        $pdo = Connection::getInstance();

        // The content gate: published, public, unrestricted - at fan-out time.
        $stmt = $pdo->prepare(
            "SELECT 1 FROM writs w
             WHERE w.id = :w
               AND w.status = 'published'
               AND w.visibility = 'public'
               AND NOT EXISTS (
                   SELECT 1 FROM moderated_subjects ms
                   WHERE ms.subject_type = 'writ' AND ms.subject_id = w.id
                     AND ms.restricted = 1
               )
             LIMIT 1"
        );
        $stmt->execute([':w' => $writId]);
        if (! $stmt->fetchColumn()) {
            return 0;
        }

        $stmt = $pdo->prepare(
            "SELECT f.follower_id
             FROM follows f
             INNER JOIN users u ON u.id = f.follower_id AND u.status = 'active'
             WHERE f.following_id = :a
             ORDER BY f.id ASC
             LIMIT :lim"
        );
        $stmt->bindValue(':a', $authorId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', self::FANOUT_LIMIT, PDO::PARAM_INT);
        $stmt->execute();

        $eventId = (string) ($event['event_id'] ?? '');
        $data = $payload;
        $data['event_id'] = $eventId;

        $produced = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $followerId) {
            $followerId = (int) $followerId;
            if ($followerId <= 0 || ! NotificationService::prefers($followerId, 'writ_published')) {
                continue;
            }
            $notificationId = NotificationService::notify(
                $followerId,
                'writ_published',
                $authorId,
                'writ',
                $writId,
                $data,
                'evt:' . $eventId . ':f' . $followerId
            );
            if ($notificationId !== null) {
                $produced++;
            }
        }

        return $produced;
    }

    /**
     * WZ-AZ-28 / batch 5 (BT5-01, cluster 13): run production knowledge-graph
     * derivation for one event.
     *
     * Only writ.published is mapped to this consumer; the name guard is
     * defensive. The work is delegated wholesale to
     * KnowledgeGraphService::deriveHashtagEdges, which owns the gate
     * (knowledge_graph.derive, at its service entry point - the K19 pattern),
     * the content rule (published + public peers only), the bounded peer scan
     * and the idempotent exists()-before-link contract. The consumer adds no
     * policy of its own: derivation writes edges, never content, and a
     * notification is never a side effect of it.
     *
     * @param array<string,mixed> $event
     * @return int the number of edges added (0 when the gate is off, the event
     *             is for another event name, or nothing new connects)
     */
    public static function deliverDerivation(array $event): int
    {
        if ((string) ($event['name'] ?? '') !== DomainEvents::WRIT_PUBLISHED) {
            return 0;
        }

        $payload = EventConsumers::decodePayload($event);
        $writId = (int) ($payload['writ_id'] ?? 0);
        if ($writId <= 0) {
            return 0;
        }

        // WZ-AZ-28 / batch 5 (BT5-01): the content gate. Intelligence
        // processing does not touch private, unlisted or restricted content
        // merely because the bus can retrieve it - the same composition
        // every read surface makes, and the same gate the fan-out consumer
        // makes at fan-out time (D-011). A private or unlisted publication
        // is a record of something happening, not input for the graph.
        $gate = Connection::getInstance()->prepare(
            "SELECT 1 FROM writs w
             WHERE w.id = :w
               AND w.status = 'published'
               AND w.visibility = 'public'
               AND NOT EXISTS (
                   SELECT 1 FROM moderated_subjects ms
                   WHERE ms.subject_type = 'writ' AND ms.subject_id = w.id
                     AND ms.restricted = 1
               )
             LIMIT 1"
        );
        $gate->execute([':w' => $writId]);
        if (! $gate->fetchColumn()) {
            return 0;
        }

        // The service owns the derive gate and the peer content rule; a writ
        // that no longer resolves raises inside the service and the
        // dispatcher's failure path settles the event explicitly (bounded
        // retry is an operator action, never automatic).
        return KnowledgeGraphService::deriveHashtagEdges($writId);
    }

    /**
     * The notification types a user can control, taken from the vocabulary so a
     * preference cannot be set for a type that cannot be delivered.
     *
     * @return array<int,string>
     */
    public static function preferenceTypes(): array
    {
        $types = [];
        foreach (DomainEvents::all() as $name) {
            $type = DomainEvents::notificationType($name);
            if ($type !== null && ! in_array($type, $types, true)) {
                $types[] = $type;
            }
        }
        sort($types);
        return $types;
    }

    /**
     * @return array<string,bool> type => enabled, for the user's saved preferences
     */
    public static function preferencesFor(int $userId): array
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT type, enabled FROM notification_preferences WHERE user_id = :u'
        );
        $stmt->execute([':u' => $userId]);

        $saved = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $saved[(string) $row['type']] = (int) $row['enabled'] === 1;
        }

        // Every controllable type appears, so a preference page can show the
        // default as well as the exception rather than hiding the type entirely.
        $preferences = [];
        foreach (self::preferenceTypes() as $type) {
            $preferences[$type] = $saved[$type] ?? true;
        }
        return $preferences;
    }

    public static function setPreference(int $userId, string $type, bool $enabled): void
    {
        $allowed = self::preferenceTypes();
        if (! in_array($type, $allowed, true)) {
            throw new \InvalidArgumentException('Unknown notification type: ' . $type . '.');
        }

        Connection::getInstance()->prepare(
            'INSERT INTO notification_preferences (user_id, type, enabled)
             VALUES (:u, :t, :e)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)'
        )->execute([
            ':u' => $userId,
            ':t' => $type,
            ':e' => $enabled ? 1 : 0,
        ]);
    }
}