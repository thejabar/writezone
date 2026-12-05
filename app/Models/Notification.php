<?php
declare(strict_types=1);
namespace App\Models;
use Core\Database\Model;
use Core\Database\Connection;
use PDO;
class Notification extends Model
{
    protected static string $table = 'notifications';
    public static function unreadCount(
        int $userId
    ): int {
        $db = Connection::getInstance();
        $stmt = $db->prepare(
            'SELECT COUNT(*)
             FROM notifications
             WHERE user_id = ?
             AND is_read = 0'
        );
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }
    public static function forUser(
    int $userId
): array {
    $db = Connection::getInstance();
    $stmt = $db->prepare(
        'SELECT
            notifications.*,
            users.handle,
            users.username
         FROM notifications
         LEFT JOIN users
            ON users.id = notifications.actor_id
         WHERE notifications.user_id = ?
         ORDER BY notifications.created_at DESC'
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll(
        PDO::FETCH_OBJ
    );
}
    public static function markAllRead(
        int $userId
    ): void {
        $db = Connection::getInstance();
        $stmt = $db->prepare(
            'UPDATE notifications
             SET is_read = 1
             WHERE user_id = ?'
        );
        $stmt->execute([$userId]);
    }

    public static function destination(object $n): ?string
    {
        $db = Connection::getInstance();
        $type = (string) ($n->type ?? '');
        $ref = (int) ($n->reference_id ?? 0);
        $actorHandle = (string) ($n->handle ?? $n->username ?? '');

        if ($type === 'user_followed') {
            return $actorHandle !== '' ? '/@' . rawurlencode($actorHandle) : null;
        }

        if ($type === 'mention_writ') {
            if ($ref <= 0) return null;
            $stmt = $db->prepare('SELECT public_id FROM writs WHERE id = ? LIMIT 1');
            $stmt->execute([$ref]);
            $publicId = $stmt->fetchColumn();
            return is_string($publicId) && $publicId !== '' ? '/writs/' . rawurlencode($publicId) : null;
        }

        if (in_array($type, ['reply_created', 'mention_comment', 'mention_reply'], true)) {
            if ($ref <= 0) return null;
            $stmt = $db->prepare(
                'SELECT w.public_id FROM comments c INNER JOIN writs w ON w.id = c.writ_id WHERE c.id = ? LIMIT 1'
            );
            $stmt->execute([$ref]);
            $publicId = $stmt->fetchColumn();
            return is_string($publicId) && $publicId !== '' ? '/writs/' . rawurlencode($publicId) . '#comment-' . $ref : null;
        }

        return null;
    }
}