<?php
declare(strict_types=1);
namespace App\Models;
use Core\Database\Model;
use Core\Database\Connection;
use PDO;
class Bookmark extends Model
{
    protected static string $table = 'bookmarks';
    public static function isBookmarked(
        int $userId,
        int $writId
    ): bool {
        $db = Connection::getInstance();
        $stmt = $db->prepare(
            'SELECT id
             FROM bookmarks
             WHERE user_id = ?
             AND writ_id = ?
             LIMIT 1'
        );
        $stmt->execute([
            $userId,
            $writId,
        ]);
        return (bool) $stmt->fetch();
    }
    /**
     * WZ-AZ-02 / T-02: the bookmark list joined every bookmarked writ with no
     * status or restriction clause, so content restricted after being
     * bookmarked - and unpublished drafts, which should never have been
     * listable - stayed on the list. Restricted and unpublished content is
     * excluded for every viewer, including the bookmark's owner. The
     * owner-visibility nuance for community/private content is deferred to the
     * T-01 visibility model and recorded in the read-surface inventory rather
     * than silently decided here.
     */
    public static function forUser(
        int $userId
    ): array {
        $db = Connection::getInstance();
        $stmt = $db->prepare(
            'SELECT
                w.*,
                u.handle,
                u.username,
                u.display_name
             FROM bookmarks b
             INNER JOIN writs w
                ON w.id = b.writ_id
             INNER JOIN users u
                ON u.id = w.user_id
             WHERE b.user_id = ?
               AND w.status = \'published\'
               AND NOT EXISTS (
                   SELECT 1 FROM moderated_subjects ms
                   WHERE ms.subject_type = \'writ\' AND ms.subject_id = w.id
                     AND ms.restricted = 1
               )
             ORDER BY b.created_at DESC'
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll(
            PDO::FETCH_OBJ
        );
    }
}