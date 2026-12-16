<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database\Connection;
use InvalidArgumentException;
use PDO;
use PDOStatement;

/**
 * WZ-38 Stage 6: one search box over every content domain.
 *
 * SearchService searched users, writs and hashtags, so the discussion engine,
 * the Q&A engine and communities added in WZ-35..WZ-37 were invisible to
 * search. This service searches all of them in one call.
 *
 * The important part is not the union, it is that each domain keeps its own
 * visibility rule. A writ is published-and-public; a discussion is open-or-
 * archived, and public, or a community the viewer belongs to, or theirs; a
 * question follows the same rule; an answer is visible and belongs to a
 * question the viewer may see; a community is public. The rules are already
 * written in DiscussionService and QaService, and they are repeated here
 * because a search must not resolve visibility any more permissively than the
 * page the result leads to. The negative assertions in the regression suite are
 * what keep that true.
 *
 * The per-domain limit is bounded here: a caller cannot widen it, because a
 * limit that comes from a request is a value a user chooses.
 */
final class UnifiedSearchService
{
    public const MIN_QUERY_LENGTH = 2;
    public const MAX_PER_DOMAIN = 20;
    public const DEFAULT_PER_DOMAIN = 10;

    public const USERS = 'users';
    public const WRITS = 'writs';
    public const DISCUSSIONS = 'discussions';
    public const QUESTIONS = 'questions';
    public const ANSWERS = 'answers';
    public const COMMUNITIES = 'communities';
    public const HASHTAGS = 'hashtags';

    /** @var string[] */
    public const DOMAINS = [
        self::USERS,
        self::WRITS,
        self::DISCUSSIONS,
        self::QUESTIONS,
        self::ANSWERS,
        self::COMMUNITIES,
        self::HASHTAGS,
    ];

    /**
     * @param string[]|null $domains defaults to every domain
     * @return array<string,array<int,array<string,mixed>>>
     */
    public static function search(
        string $query,
        ?int $viewerId = null,
        ?array $domains = null,
        int $perDomain = self::DEFAULT_PER_DOMAIN
    ): array {
        $query = trim($query);
        if (mb_strlen($query) < self::MIN_QUERY_LENGTH) {
            return self::emptyResult($domains);
        }

        if ($domains === null || $domains === []) {
            $domains = self::DOMAINS;
        }

        $perDomain = self::bound($perDomain);
        $pattern = '%' . self::escapeLike($query) . '%';
        $viewer = $viewerId ?? 0;

        $results = [];
        foreach ($domains as $domain) {
            $results[$domain] = self::dispatch($domain, $pattern, $viewer, $perDomain);
        }
        return $results;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function users(string $pattern, int $viewer, int $limit): array
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT id, username, handle, display_name, created_at
             FROM users
             WHERE username LIKE :p ESCAPE \'\\\\\'
                OR handle LIKE :p ESCAPE \'\\\\\'
                OR display_name LIKE :p ESCAPE \'\\\\\'
             ORDER BY username ASC, id ASC
             LIMIT :lim'
        );
        $stmt->bindValue(':p', $pattern, PDO::PARAM_STR);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return self::rows($stmt);
    }

    /**
     * The moderation restriction filter for this subject type.
     *
     * A restriction is only real if it is enforced where content is read, so
     * every query in this service composes this fragment. The integrated journey
     * found the difference: a restricted writ was still returned by search when
     * the restriction was recorded but never applied.
     */
    private static function restriction(string $column, string $subjectType): string
    {
        return ModerationService::restrictionFilter($column, $subjectType);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function writs(string $pattern, int $viewer, int $limit): array
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT w.id, w.public_id, w.user_id, w.content, w.created_at,
                    u.handle, u.username
             FROM writs w
             INNER JOIN users u ON u.id = w.user_id
             WHERE w.content LIKE :p ESCAPE \'\\\\\'
               AND w.status = \'published\'
                AND w.visibility = \'public\''
              . self::restriction('w.id', 'writ') . '
             ORDER BY w.created_at DESC, w.id DESC
             LIMIT :lim'
        );
        $stmt->bindValue(':p', $pattern, PDO::PARAM_STR);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return self::rows($stmt);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function discussions(string $pattern, int $viewer, int $limit): array
    {
        $stmt = Connection::getInstance()->prepare(
            "SELECT d.id, d.public_id, d.author_id, d.title, d.created_at,
                    u.handle, u.display_name
             FROM discussions d
             INNER JOIN users u ON u.id = d.author_id
             WHERE (d.title LIKE :p ESCAPE '\\\\' OR d.body LIKE :p ESCAPE '\\\\')
               AND d.status <> 'removed'
               AND (
                    d.visibility = 'public'
                    OR (d.visibility = 'community' AND d.community_id IN (
                        SELECT m.community_id FROM community_members m
                        WHERE m.user_id = :u AND m.status = 'active'))
                    OR (d.visibility = 'private' AND d.author_id = :a)
               )
               " . self::restriction('d.id', 'discussion') . "
             ORDER BY d.created_at DESC, d.id DESC
             LIMIT :lim"
        );
        $stmt->bindValue(':p', $pattern, PDO::PARAM_STR);
        $stmt->bindValue(':u', $viewer, PDO::PARAM_INT);
        $stmt->bindValue(':a', $viewer, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return self::rows($stmt);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function questions(string $pattern, int $viewer, int $limit): array
    {
        $stmt = Connection::getInstance()->prepare(
            "SELECT q.id, q.public_id, q.author_id, q.title, q.body, q.created_at,
                    u.handle, u.display_name
             FROM questions q
             INNER JOIN users u ON u.id = q.author_id
             WHERE (q.title LIKE :p ESCAPE '\\\\' OR q.body LIKE :p ESCAPE '\\\\')
               AND q.status <> 'removed'
               AND (
                    q.visibility = 'public'
                    OR (q.visibility = 'community' AND q.community_id IN (
                        SELECT m.community_id FROM community_members m
                        WHERE m.user_id = :u AND m.status = 'active'))
                    OR (q.visibility = 'private' AND q.author_id = :a)
               )
               " . self::restriction('q.id', 'question') . "
             ORDER BY q.created_at DESC, q.id DESC
             LIMIT :lim"
        );
        $stmt->bindValue(':p', $pattern, PDO::PARAM_STR);
        $stmt->bindValue(':u', $viewer, PDO::PARAM_INT);
        $stmt->bindValue(':a', $viewer, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return self::rows($stmt);
    }

    /**
     * An answer is only searchable when its question is searchable, so the
     * visibility rule joins through to the question rather than being applied to
     * the answer alone.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function answers(string $pattern, int $viewer, int $limit): array
    {
        $stmt = Connection::getInstance()->prepare(
            "SELECT a.id, a.question_id, a.author_id, a.body, a.created_at,
                    u.handle, u.display_name, q.title AS question_title
             FROM answers a
             INNER JOIN users u ON u.id = a.author_id
             INNER JOIN questions q ON q.id = a.question_id
             WHERE (a.body LIKE :p ESCAPE '\\\\')
               AND a.status = 'visible'
               AND q.status <> 'removed'
               AND (
                    q.visibility = 'public'
                    OR (q.visibility = 'community' AND q.community_id IN (
                        SELECT m.community_id FROM community_members m
                        WHERE m.user_id = :u AND m.status = 'active'))
                    OR (q.visibility = 'private' AND q.author_id = :a)
               )
               " . self::restriction('a.id', 'answer') . "
             ORDER BY a.created_at DESC, a.id DESC
             LIMIT :lim"
        );
        $stmt->bindValue(':p', $pattern, PDO::PARAM_STR);
        $stmt->bindValue(':u', $viewer, PDO::PARAM_INT);
        $stmt->bindValue(':a', $viewer, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return self::rows($stmt);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function communities(string $pattern, int $viewer, int $limit): array
    {
        $stmt = Connection::getInstance()->prepare(
            "SELECT id, public_id, owner_id, name, description, created_at
             FROM communities
             WHERE (name LIKE :p ESCAPE '\\\\' OR description LIKE :p ESCAPE '\\\\')
               AND (
                    visibility = 'public'
                    OR id IN (
                        SELECT m.community_id FROM community_members m
                        WHERE m.user_id = :u AND m.status = 'active')
               )
               " . self::restriction('id', 'community') . "
             ORDER BY created_at DESC, id DESC
             LIMIT :lim"
        );
        $stmt->bindValue(':p', $pattern, PDO::PARAM_STR);
        $stmt->bindValue(':u', $viewer, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return self::rows($stmt);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function hashtags(string $pattern, int $viewer, int $limit): array
    {
        // A hashtag is a tag on content, and only on content a viewer may see,
        // so the aggregate is computed from the published public writs rather
        // than from every writ that carries the tag.
        $stmt = Connection::getInstance()->prepare(
            "SELECT content FROM writs
             WHERE content LIKE :p ESCAPE '\\\\'
               AND status = 'published'
               AND visibility = 'public'
               " . self::restriction('writs.id', 'writ') . "
             ORDER BY created_at DESC, id DESC
             LIMIT :lim"
        );
        $stmt->bindValue(':p', $pattern, PDO::PARAM_STR);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $tags = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            foreach (HashtagService::extractTags((string) $row['content']) as $tag) {
                if (stripos($tag, $pattern) !== false || stripos($tag, trim($pattern, '%')) !== false) {
                    $tags[$tag] = true;
                }
            }
        }
        return array_map(static fn ($t) => ['tag' => $t], array_keys($tags));
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function dispatch(
        string $domain,
        string $pattern,
        int $viewer,
        int $limit
    ): array {
        switch ($domain) {
            case self::USERS:
                return self::users($pattern, $viewer, $limit);
            case self::WRITS:
                return self::writs($pattern, $viewer, $limit);
            case self::DISCUSSIONS:
                return self::discussions($pattern, $viewer, $limit);
            case self::QUESTIONS:
                return self::questions($pattern, $viewer, $limit);
            case self::ANSWERS:
                return self::answers($pattern, $viewer, $limit);
            case self::COMMUNITIES:
                return self::communities($pattern, $viewer, $limit);
            case self::HASHTAGS:
                return self::hashtags($pattern, $viewer, $limit);
            default:
                throw new InvalidArgumentException('Unknown search domain: ' . $domain . '.');
        }
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function rows(PDOStatement $stmt): array
    {
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param string[]|null $domains
     * @return array<string,array<int,array<string,mixed>>>
     */
    private static function emptyResult(?array $domains): array
    {
        $domains = $domains === null || $domains === [] ? self::DOMAINS : $domains;
        $empty = [];
        foreach ($domains as $domain) {
            $empty[$domain] = [];
        }
        return $empty;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private static function bound(int $value): int
    {
        if ($value < 1) {
            return 1;
        }
        return $value > self::MAX_PER_DOMAIN ? self::MAX_PER_DOMAIN : $value;
    }
}
