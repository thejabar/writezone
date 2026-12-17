<?php

declare(strict_types=1);

namespace App\Models;

use Core\Database\Model;
use Core\Database\Connection;
use PDO;

class Follow extends Model
{
    protected static string $table = 'follows';

    public static function isFollowing(
        int $followerId,
        int $followingId
    ): bool {

        $db = Connection::getInstance();

        $stmt = $db->prepare(
            'SELECT id
             FROM follows
             WHERE follower_id = ?
             AND following_id = ?
             LIMIT 1'
        );

        $stmt->execute([
            $followerId,
            $followingId,
        ]);

        return (bool) $stmt->fetch();
    }

    public static function followersCount(
        int $userId
    ): int {

        $db = Connection::getInstance();

        $stmt = $db->prepare(
            'SELECT COUNT(*)
             FROM follows
             WHERE following_id = ?'
        );

        $stmt->execute([$userId]);

        return (int) $stmt->fetchColumn();
    }

    public static function followingCount(
        int $userId
    ): int {

        $db = Connection::getInstance();

        $stmt = $db->prepare(
            'SELECT COUNT(*)
             FROM follows
             WHERE follower_id = ?'
        );

        $stmt->execute([$userId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * WZ-AZ-27 / BT4-01: the bounded, deterministic list behind the
     * follower/following list pages. $followers true lists who follows the
     * user; false lists who the user follows. Either way the order is newest
     * relationship first (follows.id DESC) and the result is bounded, so a
     * large audience cannot stall a page render.
     *
     * The column names are derived from the $followers flag - internal
     * constants, never request input - and both bound parameters are bound
     * as integers (PDO string-binding turns LIMIT into a syntax error).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function listRelationships(
        int $userId,
        bool $followers,
        int $limit = 50
    ): array {

        $db = Connection::getInstance();

        $relationshipColumn = $followers ? 'following_id' : 'follower_id';
        $userColumn = $followers ? 'follower_id' : 'following_id';

        $stmt = $db->prepare(
            "SELECT u.id, u.handle, u.display_name, u.username,
                    f.created_at AS followed_at
             FROM follows f
             INNER JOIN users u ON u.id = f.{$userColumn}
             WHERE f.{$relationshipColumn} = :uid
             ORDER BY f.id DESC
             LIMIT :lim"
        );

        $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}