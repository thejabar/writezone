<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database\Connection;
use PDO;
use PDOException;
use RuntimeException;

/**
 * WZ-38 Stage 2: notification creation with deduplication and scoped reads.
 *
 * Notification::create() was previously called directly from three controllers,
 * so a double-submitted reply, follow or mention produced a second identical
 * notification: nothing in the schema or the call sites could prevent it. This
 * service is the single creation path and makes each row carry a dedupe key,
 * a typed reference, and a JSON payload.
 *
 * Read paths are scoped by owner. The baseline could only mark an entire list
 * read, which meant one user's dismissal wiped another's unread state if the
 * scoping were ever loosened; markRead() takes the notification id AND the
 * acting user and matches on both, so a forged id cannot touch a foreign row.
 *
 * Self-notification is suppressed here rather than at each call site: the actor
 * caused the event and does not need to be told about their own action.
 */
final class NotificationService
{
    /**
     * @param array<string,mixed> $data
     */
    public static function notify(
        int $recipientId,
        string $type,
        ?int $actorId,
        string $referenceType,
        int $referenceId,
        array $data = [],
        ?string $dedupeKey = null
    ): ?int {
        if ($recipientId <= 0) {
            throw new RuntimeException('A notification requires a recipient.');
        }
        if ($actorId !== null && $actorId === $recipientId) {
            return null;
        }

        $pdo = Connection::getInstance();

        $dedupe = $dedupeKey ?? self::deriveKey($type, $referenceType, $referenceId, $actorId, $recipientId);

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO notifications
                    (user_id, actor_id, type, reference_type, reference_id,
                     data, dedupe_key)
                 VALUES
                    (:u, :a, :t, :rt, :r, :d, :k)'
            );
            $stmt->execute([
                ':u' => $recipientId,
                ':a' => $actorId,
                ':t' => $type,
                ':rt' => $referenceType,
                ':r' => $referenceId,
                ':d' => $data === [] ? null : json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ':k' => $dedupe,
            ]);
            return (int) $pdo->lastInsertId();
        } catch (PDOException $e) {
            // The driver error code is a string on this driver; compare loosely and
            // accept the SQLSTATE / message as corroboration.
            $driverCode = (string) ($e->errorInfo[1] ?? '');
            if ($driverCode === '1062' || $e->getCode() === '23000'
                || str_contains($e->getMessage(), 'Duplicate entry')) {
                return self::existingId($dedupe);
            }
            throw $e;
        }
    }

    /**
     * Turn a pending domain event into a notification. Returns null when the
     * event is not notification-worthy, has no recipient, or would notify the
     * actor of their own action - the event itself is still valid, it simply
     * does not produce a notification.
     *
     * @param array<string,mixed> $event a domain_events row
     */
    public static function fromDomainEvent(array $event): ?int
    {
        $name = (string) ($event['name'] ?? '');
        $type = DomainEvents::notificationType($name);
        if ($type === null) {
            return null;
        }

        $recipient = (int) ($event['recipient_id'] ?? 0);
        if ($recipient <= 0) {
            return null;
        }

        $payload = ['event_id' => (string) ($event['event_id'] ?? '')];
        $decoded = json_decode((string) ($event['payload'] ?? ''), true);
        if (is_array($decoded)) {
            $payload = $decoded + $payload;
        }

        return self::notify(
            $recipient,
            $type,
            isset($event['actor_id']) ? (int) $event['actor_id'] : null,
            (string) ($event['subject_type'] ?? 'unknown'),
            (int) ($event['subject_id'] ?? 0),
            $payload,
            'evt:' . (string) ($event['event_id'] ?? '')
        );
    }

    /**
     * Whether this user wants notifications of this type.
     *
     * The default is ON: a user who has never changed a preference receives
     * everything, and only an explicit row muting a type stops delivery. A missing
     * table never silently mutes anyone.
     */
    public static function prefers(int $userId, string $type): bool
    {
        try {
            $stmt = Connection::getInstance()->prepare(
                'SELECT enabled FROM notification_preferences
                 WHERE user_id = :u AND type = :t LIMIT 1'
            );
            $stmt->execute([':u' => $userId, ':t' => $type]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            // The preferences table is not present: deliver rather than mute.
            return true;
        }

        if (! is_array($row)) {
            return true;
        }

        return (int) $row['enabled'] === 1;
    }

    /**
     * A page of notifications for a user, with the actor who caused them.
     *
     * Cursor-paginated on the primary key rather than OFFSET, so a new
     * notification arriving between two requests does not shift the window and
     * make a reader miss one or see a duplicate - the same reason the timelines
     * paginate by cursor.
     *
     * @return array{items:array<int,array<string,mixed>>,next_cursor:?int}
     */
    public static function page(int $userId, int $limit = 20, ?int $cursor = null, ?string $type = null): array
    {
        $limit = max(1, min($limit, 50));

        $params = [':u' => $userId, ':cursor' => $cursor ?? PHP_INT_MAX];
        $typeFilter = '';
        if ($type !== null && $type !== '') {
            $typeFilter = ' AND n.type = :type';
            $params[':type'] = $type;
        }

        $stmt = Connection::getInstance()->prepare(
            'SELECT n.id, n.actor_id, n.type, n.reference_type, n.reference_id, n.data,
                    n.is_read, n.read_at, n.created_at,
                    u.handle, u.username, u.display_name
             FROM notifications n
             LEFT JOIN users u ON u.id = n.actor_id
             WHERE n.user_id = :u
               AND n.id < :cursor' . $typeFilter . '
             ORDER BY n.id DESC
             LIMIT ' . $limit
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $row['id'] = (int) $row['id'];
            $row['is_read'] = (int) $row['is_read'] === 1;
            $row['data'] = json_decode((string) ($row['data'] ?? ''), true) ?: null;
            $items[] = $row;
        }

        $nextCursor = count($items) === $limit && $items !== []
            ? (int) $items[count($items) - 1]['id']
            : null;

        return ['items' => $items, 'next_cursor' => $nextCursor];
    }

    /**
     * The categories a notification centre can filter by, in a stable order.
     *
     * @return array<int,string>
     */
    public static function categories(): array
    {
        return [
            'follows' => 'user_followed',
            'engagement' => 'reaction_added',
            'replies' => 'reply_created',
            'mentions' => 'mention_created',
            'publication' => 'writ_published',
            'discussions' => 'discussion_created',
            'questions' => 'question_asked',
            'moderation' => 'moderation_action',
        ];
    }

    /**
     * The unread count for a user, exposed here so the centre's callers do not
     * have to reach for the model.
     */
    public static function unreadCount(int $userId): int
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT COUNT(*) FROM notifications WHERE user_id = :u AND is_read = 0'
        );
        $stmt->execute([':u' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Mark one notification read, scoped to its owner. Returns false when the
     * row does not exist or belongs to someone else.
     */
    public static function markRead(int $notificationId, int $userId): bool
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "UPDATE notifications
             SET is_read = 1, read_at = CURRENT_TIMESTAMP
             WHERE id = :i AND user_id = :u AND read_at IS NULL"
        );
        $stmt->execute([':i' => $notificationId, ':u' => $userId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function forUser(int $userId, int $limit = 50): array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            'SELECT id, actor_id, type, reference_type, reference_id, data,
                    is_read, read_at, created_at
             FROM notifications
             WHERE user_id = :u
             ORDER BY created_at DESC, id DESC
             LIMIT :lim'
        );
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    private static function existingId(string $dedupeKey): ?int
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('SELECT id FROM notifications WHERE dedupe_key = :k');
        $stmt->execute([':k' => $dedupeKey]);
        $id = $stmt->fetchColumn();
        return is_numeric($id) ? (int) $id : null;
    }

    private static function deriveKey(
        string $type,
        string $referenceType,
        int $referenceId,
        ?int $actorId,
        int $recipientId
    ): string {
        // Deterministic, so a retried identical action collapses to one row while
        // a genuinely different action still produces its own.
        return $type . ':' . $referenceType . ':' . $referenceId
            . ':' . ($actorId ?? 0) . ':' . $recipientId;
    }
}