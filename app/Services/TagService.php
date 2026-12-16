<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Tag;
use Core\Database\Connection;
use PDO;

/**
 * WZ-AZ-21 / WP-07: the taxonomy boundary (T-11, decision D-010).
 *
 * One service owns the tag entity's identity and lifecycle, so the rules
 * cannot drift between the surfaces that use it:
 *
 *   - ensure(): the lazy reconciliation. A tag becomes a row the first time
 *     a surface resolves it (a tag page view, the backfill command). The
 *     insert is IGNORE-based and idempotent: re-ensuring an existing tag is
 *     a no-op that returns its id, never an error and never a duplicate.
 *     Names longer than the column cap are skipped, not truncated - a
 *     truncated name would silently merge two distinct tags, which is
 *     exactly what the unique identifier exists to prevent.
 *   - Lifecycle: active -> archived (moderated, audited) and the reverse.
 *     An archived tag is hidden from DISCOVERY (suggestions, the browse
 *     index), never from its content: a tag page for an archived tag still
 *     resolves and still lists the public content that carries it, with an
 *     archived notice. That is the tag analogue of unlisted content under
 *     D-002 - link-accessible, discoverable nowhere - and it is recorded in
 *     D-010 because it is the one rule a future package must not drift from.
 *   - The association between tags and content stays content-derived:
 *     HashtagService::extractTags is the one extractor, and no association
 *     table exists (D-010 records the deferral). Nothing here mutates
 *     content; the entity is a discovery and identity layer over content
 *     that remains authoritative.
 *
 * Transitions are permissioned at the route (the moderation middleware) and
 * audited here; an invalid transition (archiving an archived tag) is refused
 * with no audit row - the trail records executed changes, not attempts.
 */
final class TagService
{
    public const NAME_MAX_LENGTH = 100;

    public const EVENT_ARCHIVED = 'tag_archived';
    public const EVENT_RESTORED = 'tag_restored';

    /**
     * Materialise a tag name as an entity row, idempotently.
     *
     * @return int|null the tag id, or null when the name exceeds the column
     *                   cap (skipped, not truncated) or the insert fails
     */
    public static function ensure(string $name): ?int
    {
        if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            return null;
        }

        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('INSERT IGNORE INTO tags (name) VALUES (:n)');
        $stmt->execute([':n' => $name]);

        $id = (int) $pdo->lastInsertId();
        if ($id > 0) {
            return $id;
        }

        // IGNORE swallowed a duplicate: resolve the existing row's id.
        $lookup = $pdo->prepare('SELECT id FROM tags WHERE name = :n LIMIT 1');
        $lookup->execute([':n' => $name]);
        $found = $lookup->fetchColumn();

        return $found === false ? null : (int) $found;
    }

    /**
     * @param array<int,string> $names
     * @return int the number of names whose rows now exist
     */
    public static function ensureAll(array $names): int
    {
        $ensured = 0;
        foreach (array_unique($names) as $name) {
            if (self::ensure((string) $name) !== null) {
                $ensured++;
            }
        }

        return $ensured;
    }

    /**
     * The lifecycle state the discovery surfaces enforce. A tag with no row
     * yet resolves to active: an unmaterialised tag is discoverable exactly
     * as it is today (lazy reconciliation, D-010) - materialisation must not
     * silently hide content.
     */
    public static function statusOf(string $name): string
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT status FROM tags WHERE name = :n LIMIT 1'
        );
        $stmt->execute([':n' => $name]);
        $status = $stmt->fetchColumn();

        return $status === false ? Tag::STATUS_ACTIVE : (string) $status;
    }

    public static function isDiscoverable(string $name): bool
    {
        return self::statusOf($name) === Tag::STATUS_ACTIVE;
    }

    /**
     * The browse index: active tags, deterministic order, bounded. Archived
     * tags are absent - discovery hides them by rule, not by omission.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function activeTags(int $limit = 100): array
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT id, name, created_at FROM tags
             WHERE status = :s
             ORDER BY name ASC
             LIMIT :lim'
        );
        $stmt->bindValue(':s', Tag::STATUS_ACTIVE, PDO::PARAM_STR);
        $stmt->bindValue(':lim', max(1, min($limit, 500)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function find(int $tagId): ?array
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT id, name, status, archived_at FROM tags WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $tagId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Archive an active tag: hidden from discovery from now on, audited, and
     * refused when the tag is not active (an idempotent re-archive would
     * write a second audit row for one state change).
     */
    public static function archive(int $tagId, int $actorId, ?string $reason = null): bool
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "UPDATE tags SET status = 'archived', archived_at = CURRENT_TIMESTAMP
             WHERE id = :id AND status = 'active'"
        );
        $stmt->execute([':id' => $tagId]);

        if ($stmt->rowCount() !== 1) {
            return false;
        }

        self::audit($tagId, self::EVENT_ARCHIVED, $actorId, $reason);

        return true;
    }

    /**
     * Restore an archived tag to discovery, audited; refused when the tag is
     * not archived.
     */
    public static function restore(int $tagId, int $actorId, ?string $reason = null): bool
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "UPDATE tags SET status = 'active', archived_at = NULL
             WHERE id = :id AND status = 'archived'"
        );
        $stmt->execute([':id' => $tagId]);

        if ($stmt->rowCount() !== 1) {
            return false;
        }

        self::audit($tagId, self::EVENT_RESTORED, $actorId, $reason);

        return true;
    }

    private static function audit(int $tagId, string $event, int $actorId, ?string $reason): void
    {
        Connection::getInstance()->prepare(
            'INSERT INTO tag_lifecycle_audit (tag_id, event, actor_id, reason)
             VALUES (:t, :e, :a, :r)'
        )->execute([
            ':t' => $tagId,
            ':e' => $event,
            ':a' => $actorId,
            ':r' => $reason,
        ]);
    }
}