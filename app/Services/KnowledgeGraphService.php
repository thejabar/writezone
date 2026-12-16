<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\DomainEvent;
use Core\Database\Connection;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * WZ-38 Stage 5: the knowledge graph.
 *
 * Writs were islands: nothing recorded that one piece of content cites another,
 * or that two pieces share a topic.
 *
 * Relation kinds are either directional or symmetric, and the difference is
 * enforced rather than assumed: "A cites B" is directional, so A-B and B-A are
 * two different facts; "A shares a hashtag with B" is symmetric, so it is one
 * fact that must be stored once. Symmetric edges are normalised on the
 * (type, id) ordering before the write, which is why linking B to A and then A
 * to B produces one row, and why removing either direction removes the edge.
 *
 * A polymorphic subject has no foreign key, so the service refuses a link to a
 * subject that does not exist: an orphan edge would be counted, traversed and
 * never resolvable to an owner.
 */
final class KnowledgeGraphService
{
    public const CITES = 'cites';
    public const RELATED = 'related';
    public const SHARED_HASHTAG = 'shared_hashtag';

    /** @var string[] */
    public const RELATIONS = [self::CITES, self::RELATED, self::SHARED_HASHTAG];

    /**
     * Relations whose meaning does not depend on direction. These are stored
     * once, in the normalised order.
     *
     * @var string[]
     */
    private const SYMMETRIC = [self::RELATED, self::SHARED_HASHTAG];

    /** Bounded so a pathological graph cannot turn traversal into an unbounded scan. */
    public const MAX_DEPTH = 3;
    public const MAX_RESULTS = 200;

    /**
     * Record a link. Returns the edge id, or the existing one when the edge is
     * already there, which makes a retried link a no-op.
     */
    public static function link(
        string $fromType,
        int $fromId,
        string $toType,
        int $toId,
        string $relation,
        ?int $actorId = null
    ): ?int {
        self::assertRelation($relation);
        self::assertSubject($fromType, $fromId);
        self::assertSubject($toType, $toId);

        if ($fromType === $toType && $fromId === $toId) {
            throw new InvalidArgumentException('A subject cannot be linked to itself.');
        }

        [$fromType, $fromId, $toType, $toId] = self::normalize(
            $fromType, $fromId, $toType, $toId, $relation
        );

        $pdo = Connection::getInstance();

        try {
            $pdo->prepare(
                'INSERT INTO knowledge_edges
                    (from_type, from_id, to_type, to_id, relation, created_by)
                 VALUES
                    (:ft, :fi, :tt, :ti, :r, :cb)'
            )->execute([
                ':ft' => $fromType, ':fi' => $fromId,
                ':tt' => $toType, ':ti' => $toId,
                ':r' => $relation, ':cb' => $actorId,
            ]);
            $id = (int) $pdo->lastInsertId();
        } catch (PDOException $e) {
            // The driver error code is a string on this driver; compare loosely
            // and accept the SQLSTATE / message as corroboration.
            $driverCode = (string) ($e->errorInfo[1] ?? '');
            if ($driverCode === '1062' || $e->getCode() === '23000'
                || str_contains($e->getMessage(), 'Duplicate entry')) {
                return self::existingId($fromType, $fromId, $toType, $toId, $relation);
            }
            throw $e;
        }

        self::recordEvent($fromType, $fromId, $toType, $toId, $relation, $actorId);

        return $id;
    }

    /**
     * Remove a link, in either direction for a symmetric relation.
     */
    public static function unlink(
        string $fromType,
        int $fromId,
        string $toType,
        int $toId,
        string $relation
    ): bool {
        self::assertRelation($relation);

        [$fromType, $fromId, $toType, $toId] = self::normalize(
            $fromType, $fromId, $toType, $toId, $relation
        );

        $stmt = Connection::getInstance()->prepare(
            'DELETE FROM knowledge_edges
             WHERE from_type = :ft AND from_id = :fi
               AND to_type = :tt AND to_id = :ti AND relation = :r'
        );
        $stmt->execute([
            ':ft' => $fromType, ':fi' => $fromId,
            ':tt' => $toType, ':ti' => $toId, ':r' => $relation,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Every edge touching a subject, in both directions. A symmetric edge is
     * returned once even when the caller asks from the far end.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function edges(string $subjectType, int $subjectId, int $limit = 50): array
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT id, from_type, from_id, to_type, to_id, relation, created_at
             FROM knowledge_edges
             WHERE (from_type = :t AND from_id = :i)
                OR (to_type = :t2 AND to_id = :i2)
             ORDER BY id DESC
             LIMIT :lim'
        );
        $stmt->bindValue(':t', $subjectType, PDO::PARAM_STR);
        $stmt->bindValue(':i', $subjectId, PDO::PARAM_INT);
        $stmt->bindValue(':t2', $subjectType, PDO::PARAM_STR);
        $stmt->bindValue(':i2', $subjectId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', self::bound($limit), PDO::PARAM_INT);
        $stmt->execute();

        $edges = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $row['id'] = (int) $row['id'];
            $row['from_id'] = (int) $row['from_id'];
            $row['to_id'] = (int) $row['to_id'];
            $edges[] = $row;
        }
        return $edges;
    }

    /**
     * Walk the graph outward from a subject and return the neighbours it
     * reaches, with the distance at which each was found.
     *
     * The origin is never returned, a visited set makes a cycle terminate, and
     * both the depth and the result count are bounded, so a densely connected
     * graph degrades rather than running away.
     *
     * This returns IDENTIFIERS ONLY. It is deliberately not a read surface: an id
     * is not content, and a caller that hydrates it must apply the visibility and
     * restriction rules itself. Use relatedContent() when content is wanted.
     *
     * @return array<int,array{type:string,id:int,distance:int,via:string}>
     */
    public static function related(
        string $subjectType,
        int $subjectId,
        int $depth = 1,
        int $limit = 50
    ): array {
        $depth = max(1, min($depth, self::MAX_DEPTH));
        $limit = self::bound($limit);

        $found = [];
        $visited = [$subjectType . ':' . $subjectId => true];
        $frontier = [[$subjectType, $subjectId]];

        for ($step = 1; $step <= $depth; $step++) {
            $next = [];

            foreach ($frontier as [$type, $id]) {
                foreach (self::edges($type, $id, self::MAX_RESULTS) as $edge) {
                    if ((string) $edge['from_type'] === $type && (int) $edge['from_id'] === $id) {
                        $neighbour = [(string) $edge['to_type'], (int) $edge['to_id']];
                    } else {
                        $neighbour = [(string) $edge['from_type'], (int) $edge['from_id']];
                    }

                    $key = $neighbour[0] . ':' . $neighbour[1];
                    if (isset($visited[$key])) {
                        continue;
                    }
                    $visited[$key] = true;
                    $found[] = [
                        'type' => $neighbour[0],
                        'id' => $neighbour[1],
                        'distance' => $step,
                        'via' => (string) $edge['relation'],
                    ];
                    $next[] = $neighbour;
                }
            }

            if (count($found) >= $limit) {
                break;
            }
            $frontier = $next;
        }

        return array_slice($found, 0, $limit);
    }

    /**
     * Related CONTENT, as a read surface.
     *
     * WZ-41 continuation: graph traversal existed and returned identifiers only,
     * so it was not yet a surface a user could read through. This hydrates the
     * traversal, and hydrating is exactly where the enforcement has to happen: a
     * traversal that returns an id the reader may not see is the same defect as
     * every other read surface that skipped its filter.
     *
     * So the hydration query is the same published-and-public, restriction-
     * enforced query every other writ surface uses, composed here rather than
     * assumed. A subject with no owner (a restricted or nonexistent writ) simply
     * does not appear, and the caller cannot widen that.
     *
     * @return array<int,array<string,mixed>> content rows, each carrying the
     *         distance and relation by which the graph reached it
     */
    public static function relatedContent(
        string $subjectType,
        int $subjectId,
        int $depth = 1,
        int $limit = 20
    ): array {
        $limit = max(1, min($limit, 50));

        $related = self::related($subjectType, $subjectId, $depth, self::MAX_RESULTS);

        // Rank by distance first: a direct neighbour is more relevant than one
        // reached through a second hop, and the graph should not present them as
        // equal.
        usort($related, static function (array $a, array $b): int {
            return [$a['distance'], $a['id']] <=> [$b['distance'], $b['id']];
        });

        $writs = [];
        foreach ($related as $entry) {
            if ($entry['type'] !== Subjects::WRIT) {
                continue;
            }
            $writs[(int) $entry['id']] = $entry;
        }

        if ($writs === []) {
            return [];
        }

        $ids = array_slice(array_keys($writs), 0, $limit);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        // The same published-and-public, restriction-enforced shape as every
        // other writ read surface, composed here rather than trusted to the
        // traversal. An unreadable writ is absent from the result, not present
        // and then hidden in a view.
        $sql = 'SELECT w.id, w.public_id, w.user_id, w.content, w.created_at,
                       u.handle, u.username, u.display_name
                FROM writs w
                INNER JOIN users u ON u.id = w.user_id
                WHERE w.id IN (' . $placeholders . ')
                  AND w.status = ?
                  AND w.visibility = ?
                  AND NOT EXISTS (
                      SELECT 1 FROM moderated_subjects ms
                      WHERE ms.subject_type = ?
                        AND ms.subject_id = w.id
                        AND ms.restricted = 1
                  )';

        $stmt = Connection::getInstance()->prepare($sql);
        $position = 1;
        foreach ($ids as $id) {
            $stmt->bindValue($position++, $id, PDO::PARAM_INT);
        }
        $stmt->bindValue($position++, WritWorkflow::STATUS_PUBLISHED, PDO::PARAM_STR);
        $stmt->bindValue($position++, WritWorkflow::VISIBILITY_PUBLIC, PDO::PARAM_STR);
        $stmt->bindValue($position++, Subjects::WRIT, PDO::PARAM_STR);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $id = (int) $row['id'];
            if (! isset($writs[$id])) {
                continue;
            }
            $row['id'] = $id;
            $row['distance'] = $writs[$id]['distance'];
            $row['via'] = $writs[$id]['via'];
            $items[] = $row;
        }

        // Preserve the graph's relevance order rather than the database's.
        usort($items, static function (array $a, array $b): int {
            return [$a['distance'], $a['id']] <=> [$b['distance'], $b['id']];
        });

        return $items;
    }

    /**
     * Derive the shared_topic edges for one writ: every other published public
     * writ that shares one of its hashtags. Idempotent by construction, so this
     * is safe to run on every write.
     *
     * @return int the number of edges added
     */
    public static function deriveHashtagEdges(int $writId, ?int $actorId = null): int
    {
        // WZ-AZ-07 / WP-C: the knowledge_graph.derive switch governs this
        // capability, and a disabled capability must not remain reachable
        // through an internal service call - so the gate lives here, at the
        // entry point, before any work. The switch defaults on, so nothing
        // changes until an operator turns it off; then derivation is a no-op
        // reporting zero edges added. The dependency on knowledge_graph.enabled
        // is resolved by the switch system itself (a dependent cannot be
        // enabled while its dependency is off), so no second decision is made
        // here. Asserted by KnowledgeGraphRegression K19.
        if (! FeatureSwitches::enabled('knowledge_graph.derive')) {
            return 0;
        }

        $writ = self::writ($writId);
        if ($writ === null) {
            throw new RuntimeException('Writ does not exist: ' . $writId . '.');
        }

        $tags = HashtagService::extractTags((string) $writ->content);
        if ($tags === []) {
            return 0;
        }

        $added = 0;
        $pdo = Connection::getInstance();
        $peers = $pdo->prepare(
            'SELECT id FROM writs
             WHERE id <> :self
               AND status = :published
               AND visibility = :public
             ORDER BY id DESC
             LIMIT 200'
        );
        $peers->execute([
            ':self' => $writId,
            ':published' => WritWorkflow::STATUS_PUBLISHED,
            ':public' => WritWorkflow::VISIBILITY_PUBLIC,
        ]);

        $peerIds = array_map('intval', $peers->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if ($peerIds === []) {
            return 0;
        }

        foreach ($peerIds as $peerId) {
            $peer = self::writ($peerId);
            if ($peer === null) {
                continue;
            }
            if (array_intersect($tags, HashtagService::extractTags((string) $peer->content)) === []) {
                continue;
            }

            // One authority on direction: exists() normalises the pair the same
            // way the insert does, so a re-derivation can never count an edge
            // that the normalisation already stored under the other order.
            $before = self::exists(
                'writ', $writId,
                'writ', $peerId,
                self::SHARED_HASHTAG
            );
            $edgeId = self::link(
                'writ', $writId,
                'writ', $peerId,
                self::SHARED_HASHTAG,
                $actorId
            );
            if ($edgeId !== null && $before === false) {
                $added++;
            }
        }

        return $added;
    }

    /**
     * @return array<string,int> relation => number of edges the subject has, in
     *         both directions
     */
    /**
     * Whether this edge already exists, in either direction for a symmetric
     * relation.
     *
     * This is the only other place that may normalise direction, and it goes
     * through the same normalize() the insert goes through, so a caller can never
     * hold a second opinion about which way round a symmetric edge is stored. An
     * earlier version of deriveHashtagEdges ordered the pair itself with
     * min()/max(), which disagrees with the string comparison in normalize() as
     * soon as the two ids have different digit lengths, so a re-derivation then
     * counted an edge that already existed.
     */
    public static function exists(
        string $fromType,
        int $fromId,
        string $toType,
        int $toId,
        string $relation
    ): bool {
        self::assertRelation($relation);

        [$fromType, $fromId, $toType, $toId] = self::normalize(
            $fromType, $fromId, $toType, $toId, $relation
        );

        return self::existingId($fromType, $fromId, $toType, $toId, $relation) !== null;
    }

    public static function counts(string $subjectType, int $subjectId): array
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT relation, COUNT(*) AS total
             FROM knowledge_edges
             WHERE (from_type = :t AND from_id = :i)
                OR (to_type = :t2 AND to_id = :i2)
             GROUP BY relation'
        );
        $stmt->execute([
            ':t' => $subjectType, ':i' => $subjectId,
            ':t2' => $subjectType, ':i2' => $subjectId,
        ]);

        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $counts[(string) $row['relation']] = (int) $row['total'];
        }
        return $counts;
    }

    private static function writ(int $writId): ?object
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT id, content FROM writs WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $writId]);
        $row = $stmt->fetch(PDO::FETCH_OBJ);
        return is_object($row) ? $row : null;
    }

    private static function recordEvent(
        string $fromType,
        int $fromId,
        string $toType,
        int $toId,
        string $relation,
        ?int $actorId
    ): void {
        $ownerId = Subjects::ownerId($fromType, $fromId);
        if ($ownerId === null) {
            return;
        }

        (new EventStore())->record(new DomainEvent(
            DomainEvents::KNOWLEDGE_EDGE_CREATED,
            [
                'from_type' => $fromType,
                'from_id' => $fromId,
                'to_type' => $toType,
                'to_id' => $toId,
                'relation' => $relation,
            ]
        ), [
            'subject_type' => $fromType,
            'subject_id' => $fromId,
            'actor_id' => $actorId ?? $ownerId,
            'recipient_id' => $ownerId,
            'dedupe_key' => 'edge:' . $relation . ':' . $fromType . ':' . $fromId
                . ':' . $toType . ':' . $toId,
        ]);
    }

    /**
     * @return array{0:string,1:int,2:string,3:int}
     */
    private static function normalize(
        string $fromType,
        int $fromId,
        string $toType,
        int $toId,
        string $relation
    ): array {
        if (in_array($relation, self::SYMMETRIC, true)) {
            $from = $fromType . ':' . $fromId;
            $to = $toType . ':' . $toId;
            if (strcmp($from, $to) > 0) {
                return [$toType, $toId, $fromType, $fromId];
            }
        }

        return [$fromType, $fromId, $toType, $toId];
    }

    private static function existingId(
        string $fromType,
        int $fromId,
        string $toType,
        int $toId,
        string $relation
    ): ?int {
        $stmt = Connection::getInstance()->prepare(
            'SELECT id FROM knowledge_edges
             WHERE from_type = :ft AND from_id = :fi
               AND to_type = :tt AND to_id = :ti AND relation = :r
             LIMIT 1'
        );
        $stmt->execute([
            ':ft' => $fromType, ':fi' => $fromId,
            ':tt' => $toType, ':ti' => $toId, ':r' => $relation,
        ]);
        $id = $stmt->fetchColumn();
        return is_numeric($id) ? (int) $id : null;
    }

    private static function assertSubject(string $subjectType, int $subjectId): void
    {
        if (Subjects::ownerId($subjectType, $subjectId) === null) {
            throw new RuntimeException(
                'Subject does not exist: ' . $subjectType . ' ' . $subjectId . '.'
            );
        }
    }

    private static function assertRelation(string $relation): void
    {
        if (! in_array($relation, self::RELATIONS, true)) {
            throw new InvalidArgumentException('Unsupported edge relation: ' . $relation . '.');
        }
    }

    private static function bound(int $value): int
    {
        return $value < 1 ? 1 : min($value, self::MAX_RESULTS);
    }
}