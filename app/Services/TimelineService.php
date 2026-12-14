<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database\Connection;
use InvalidArgumentException;
use PDO;

/**
 * WZ-38 Stage 4: the timelines.
 *
 * Three feeds, and the difference between them is a WHERE clause, not a
 * different reader:
 *
 *   following()  - published public writs by the authors you follow
 *   discover()   - published public writs by everyone, newest first
 *   profile()    - another user's published public writs
 *
 * Every feed is cursor-paginated on the primary key. OFFSET pagination drifts:
 * between two requests a new writ shifts the whole window and a reader sees
 * duplicates or misses entries, so the cursor is the last id the reader saw.
 *
 * The limit is bounded here rather than trusting the caller, because a limit
 * that comes from a request is a value a user chooses.
 */
final class TimelineService
{
    public const MAX_LIMIT = 50;
    public const DEFAULT_LIMIT = 20;

    public const FOLLOWING = 'following';
    public const DISCOVER = 'discover';
    public const PROFILE = 'profile';

    private const SELECT = "
        SELECT
            w.id,
            w.public_id,
            w.user_id,
            w.content,
            w.created_at,
            u.handle,
            u.username,
            u.display_name,
            (SELECT COUNT(*) FROM comments c WHERE c.writ_id = w.id) AS comment_count,
            (SELECT COUNT(*) FROM reactions r
              WHERE r.subject_type = 'writ' AND r.subject_id = w.id) AS reaction_count
        FROM writs w
        INNER JOIN users u ON u.id = w.user_id
    ";

    private const PUBLISHED_AND_PUBLIC = "
        w.status = 'published'
        AND w.visibility = 'public'
        AND NOT EXISTS (
            SELECT 1 FROM moderated_subjects ms
            WHERE ms.subject_type = 'writ' AND ms.subject_id = w.id AND ms.restricted = 1
        )
    ";

    /**
     * @return array{items:array<int,array<string,mixed>>,next_cursor:?int}
     */
    public static function following(
        int $viewerId,
        int $limit = self::DEFAULT_LIMIT,
        ?int $cursor = null
    ): array {
        $limit = self::boundLimit($limit);

        $sql = self::SELECT . "
            INNER JOIN follows f
                ON f.following_id = w.user_id
                AND f.follower_id = :viewer
            WHERE " . self::PUBLISHED_AND_PUBLIC . "
              AND w.id < :cursor_id
            ORDER BY w.id DESC
            LIMIT :lim
        ";

        return self::run($sql, [
            ':viewer' => $viewerId,
            ':cursor_id' => $cursor ?? PHP_INT_MAX,
        ], $limit);
    }

    /**
     * @return array{items:array<int,array<string,mixed>>,next_cursor:?int}
     */
    public static function discover(
        int $limit = self::DEFAULT_LIMIT,
        ?int $cursor = null
    ): array {
        $limit = self::boundLimit($limit);

        $sql = self::SELECT . '
            WHERE ' . self::PUBLISHED_AND_PUBLIC . '
              AND w.id < :cursor_id
            ORDER BY w.id DESC
            LIMIT :lim
        ';

        return self::run($sql, [
            ':cursor_id' => $cursor ?? PHP_INT_MAX,
        ], $limit);
    }

    /**
     * Another user's published public writs. A viewer never widens this: a
     * stranger's drafts and private writs are not theirs to see, and the owner's
     * own drafts are returned by the profile editor, not by this feed.
     *
     * @return array{items:array<int,array<string,mixed>>,next_cursor:?int}
     */
    public static function profile(
        int $userId,
        int $limit = self::DEFAULT_LIMIT,
        ?int $cursor = null
    ): array {
        $limit = self::boundLimit($limit);

        $sql = self::SELECT . '
            WHERE ' . self::PUBLISHED_AND_PUBLIC . '
              AND w.user_id = :user
              AND w.id < :cursor_id
            ORDER BY w.id DESC
            LIMIT :lim
        ';

        return self::run($sql, [
            ':user' => $userId,
            ':cursor_id' => $cursor ?? PHP_INT_MAX,
        ], $limit);
    }

    /**
     * @return array{items:array<int,array<string,mixed>>,next_cursor:?int}
     */
    public static function page(
        string $kind,
        int $viewerId,
        int $limit = self::DEFAULT_LIMIT,
        ?int $cursor = null
    ): array {
        switch ($kind) {
            case self::FOLLOWING:
                return self::following($viewerId, $limit, $cursor);
            case self::DISCOVER:
                return self::discover($limit, $cursor);
            case self::PROFILE:
                return self::profile($viewerId, $limit, $cursor);
            default:
                throw new InvalidArgumentException('Unknown timeline kind: ' . $kind . '.');
        }
    }

    /**
     * @param array<string,int> $params
     * @return array{items:array<int,array<string,mixed>>,next_cursor:?int}
     */
    private static function run(string $sql, array $params, int $limit): array
    {
        $stmt = Connection::getInstance()->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_INT);
        }
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $row['id'] = (int) $row['id'];
            $row['comment_count'] = (int) $row['comment_count'];
            $row['reaction_count'] = (int) $row['reaction_count'];
            $items[] = $row;
        }

        // A full page means there may be another page; a short page is the end.
        $nextCursor = count($items) === $limit && $items !== []
            ? (int) $items[count($items) - 1]['id']
            : null;

        return ['items' => $items, 'next_cursor' => $nextCursor];
    }

    private static function boundLimit(int $limit): int
    {
        if ($limit < 1) {
            return 1;
        }
        return $limit > self::MAX_LIMIT ? self::MAX_LIMIT : $limit;
    }
}