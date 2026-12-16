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
    public const COMMUNITY = 'community';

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
     * WZ-AZ-17 / WP-04: the community timeline.
     *
     * A community's actual content is its discussions and its questions - the
     * artefacts a community owns. Writs do not belong to communities (the
     * community_id lives on discussions and questions), so the timeline does
     * not invent a writ-to-community relationship: membership never grants
     * access to a writ, and a writ's visibility is never reinterpreted here
     * (directive section 4: the two systems stay separate).
     *
     * Every row carries its own authoritative visibility predicate - the same
     * rules DiscussionService::findVisible and the Q&A list queries enforce:
     * public, or community-visible to an ACTIVE member of that community
     * (requested/invited/declined/left memberships are not eligible), or
     * private to its author - plus the not-removed and not-restricted rules.
     * Authorisation is composed at query level: unauthorised rows are never
     * retrieved and filtered afterwards, so counts and pages cannot leak them.
     *
     * Ordering is deterministic: created_at DESC, then kind, then id. The
     * cursor is the composite (created_at, kind, id) of the last item, because
     * ids are only unique within each table - an id-only cursor would collide
     * across the two sources.
     *
     * @param array{0:string,1:string,2:int}|null $cursor [created_at, kind, id]
     * @return array{items:array<int,array<string,mixed>>,next_cursor:?array{0:string,1:string,2:int}}
     */
    public static function community(
        int $communityId,
        int $viewerId,
        int $limit = self::DEFAULT_LIMIT,
        ?array $cursor = null
    ): array {
        $limit = self::boundLimit($limit);

        $sql = '
            SELECT * FROM (
                SELECT
                    \'discussion\' AS kind,
                    d.id,
                    d.author_id,
                    d.title,
                    d.body,
                    d.created_at,
                    u.handle,
                    u.username
                FROM discussions d
                INNER JOIN users u ON u.id = d.author_id
                WHERE d.community_id = :cid
                  AND d.status <> \'removed\'
                  AND NOT EXISTS (
                      SELECT 1 FROM moderated_subjects ms
                      WHERE ms.subject_type = \'discussion\' AND ms.subject_id = d.id
                        AND ms.restricted = 1
                  )
                  AND (
                      d.visibility = \'public\'
                      OR (d.visibility = \'community\' AND EXISTS (
                          SELECT 1 FROM community_members m
                          WHERE m.community_id = d.community_id
                            AND m.user_id = :viewer
                            AND m.status = \'active\'))
                      OR (d.visibility = \'private\' AND d.author_id = :viewer)
                  )
                UNION ALL
                SELECT
                    \'question\' AS kind,
                    q.id,
                    q.author_id,
                    q.title,
                    q.body,
                    q.created_at,
                    u.handle,
                    u.username
                FROM questions q
                INNER JOIN users u ON u.id = q.author_id
                WHERE q.community_id = :cid
                  AND q.status <> \'removed\'
                  AND NOT EXISTS (
                      SELECT 1 FROM moderated_subjects ms
                      WHERE ms.subject_type = \'question\' AND ms.subject_id = q.id
                        AND ms.restricted = 1
                  )
                  AND (
                      q.visibility = \'public\'
                      OR (q.visibility = \'community\' AND EXISTS (
                          SELECT 1 FROM community_members m
                          WHERE m.community_id = q.community_id
                            AND m.user_id = :viewer
                            AND m.status = \'active\'))
                      OR (q.visibility = \'private\' AND q.author_id = :viewer)
                  )
            ) AS feed
        ';

        $params = [
            ':cid' => $communityId,
            ':viewer' => $viewerId,
        ];

        if ($cursor !== null) {
            $sql .= ' WHERE (feed.created_at, feed.kind, feed.id) < (:cursor_ts, :cursor_kind, :cursor_id)';
            $params[':cursor_ts'] = (string) $cursor[0];
            $params[':cursor_kind'] = (string) $cursor[1];
            $params[':cursor_id'] = (int) $cursor[2];
        }

        $sql .= ' ORDER BY feed.created_at DESC, feed.kind DESC, feed.id DESC LIMIT :lim';

        $stmt = Connection::getInstance()->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $row['id'] = (int) $row['id'];
            $row['author_id'] = (int) $row['author_id'];
            $items[] = $row;
        }

        $last = $items === [] ? null : $items[count($items) - 1];
        $nextCursor = count($items) === $limit && $last !== null
            ? [(string) $last['created_at'], (string) $last['kind'], (int) $last['id']]
            : null;

        return ['items' => $items, 'next_cursor' => $nextCursor];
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