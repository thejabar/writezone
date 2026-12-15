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
     * bookmarked - and unpublished drafts - stayed on the list.
     *
     * WZ-AZ-06 / T-01: the list now applies the full authoritative writ access
     * policy per viewer, so a bookmark can never become a back door: the
     * bookmark's owner sees a bookmarked writ only if they could read it
     * anyway - their own writ in any state, or anyone's published public or
     * unlisted writ. Restricted content is excluded for every viewer. The
     * community-visibility nuance T-02 deferred is resolved by a finding, not
     * a decision: the writ schema has no community visibility (community-
     * scoped content is discussions and questions, governed by canSee()), so
     * there is no community branch for this surface to compose.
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
               AND (
                     w.user_id = ?
                  or (w.status = \'published\' and w.visibility in (\'public\', \'unlisted\'))
               )
               AND NOT EXISTS (
                   SELECT 1 FROM moderated_subjects ms
                   WHERE ms.subject_type = \'writ\' AND ms.subject_id = w.id
                     AND ms.restricted = 1
               )
             ORDER BY b.created_at DESC'
        );
        $stmt->execute([$userId, $userId]);
        return $stmt->fetchAll(
            PDO::FETCH_OBJ
        );
    }
}