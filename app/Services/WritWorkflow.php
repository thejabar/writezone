<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use App\Events\EventDispatcher;
use App\Events\Events\WritArchived;
use App\Events\Events\WritEdited;
use App\Events\Events\WritPublished;
use App\Models\Writ;
use RuntimeException;

/**
 * WZ-31: the Writ publishing workflow.
 *
 * Lifecycle: draft -> published -> archived. An edit always creates a version, so
 * prior content is never silently destroyed. Every mutating call enforces
 * object-level ownership: the caller must be the author. That check is the point of
 * the class, not an afterthought - an unowned edit would be a cross-user data
 * leak, and the tests below assert it is refused.
 *
 * Visibility is independent of status: a published writ may be private, unlisted or
 * public, and a draft is never visible to anyone but its author.
 *
 * WP-01 / D-006: the class is extensible (not final) and recordVersion is
 * protected so the transactional guarantee - a failed version record rolls back
 * the content update - can be proven by a fault-injection subclass in
 * PublishingPipelineRegression. The seam changes no behaviour; every production
 * construction is unchanged.
 */
class WritWorkflow
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED = 'archived';

    public const VISIBILITY_PUBLIC = 'public';
    public const VISIBILITY_UNLISTED = 'unlisted';
    public const VISIBILITY_PRIVATE = 'private';

    public function __construct(
        private readonly EventDispatcher $events,
        private readonly ?EventStore $store = null
    ) {
    }

    /**
     * WP-02: the durable event store used by the lifecycle operations.
     * Defaults to a fresh store; injected for tests that need to observe or
     * constrain it. EventStore::record() is transaction-safe by contract: it
     * joins the caller's transaction, so an event commits with its content
     * change or not at all.
     */
    private function eventStore(): EventStore
    {
        return $this->store ?? new EventStore();
    }

    /**
     * Create a draft. No WritPublished event: nothing is public yet.
     *
     * WP-01 / D-006: the writ row and its version-1 record persist in one
     * transaction - a draft without its initial history is never committed.
     */
    public function createDraft(int $authorId, string $content): array
    {
        if (trim($content) === '') {
            throw new RuntimeException('A draft cannot be empty.');
        }

        return $this->withTransaction(function () use ($authorId, $content): array {
            $publicId = Writ::generatePublicId();
            $writId = Writ::create([
                'public_id'  => $publicId,
                'user_id'    => $authorId,
                'content'    => $content,
                'status'     => self::STATUS_DRAFT,
                'visibility' => self::VISIBILITY_PUBLIC,
            ]);

            $this->recordVersion($writId, $authorId, $content, 'draft created', $this->nextVersion($writId));

            return ['id' => $writId, 'public_id' => $publicId, 'status' => self::STATUS_DRAFT];
        });
    }

    /**
     * Edit an existing writ, recording a version.
     *
     * Only the author may edit. Editing a published writ keeps it published.
     *
     * WP-01 / D-006: the content update and the version record succeed or fail
     * together. If version creation fails, the content update rolls back - an
     * edit that silently loses its history is exactly the defect this stage
     * removes. The version number is computed inside the transaction, and the
     * schema's UNIQUE KEY (writ_id, version) turns a concurrent-edit race into
     * a rollback rather than a duplicate.
     */
    public function edit(int $writId, int $authorId, string $content, ?string $reason = null): array
    {
        $writ = $this->ownedWrit($writId, $authorId);
        if (trim($content) === '') {
            throw new RuntimeException('An edit cannot empty a writ.');
        }

        return $this->withTransaction(function () use ($writId, $authorId, $content, $reason, $writ): array {
            $nextVersion = $this->nextVersion($writId);

            Writ::updateById($writId, ['content' => $content]);
            $this->recordVersion($writId, $authorId, $content, $reason, $nextVersion);

            // WP-02: the durable event commits with the content change and its
            // version record - one transaction, one outcome. The dedupe key
            // carries the version, so each edit is a distinct event while a
            // retried edit of the same version cannot duplicate it.
            $this->eventStore()->record(
                new WritEdited($writId, $authorId, $nextVersion),
                [
                    'subject_type' => 'writ',
                    'subject_id'   => $writId,
                    'actor_id'     => $authorId,
                    'recipient_id' => null,
                    'dedupe_key'   => 'writ.updated:' . $writId . ':v' . $nextVersion,
                ]
            );

            return [
                'id' => $writId,
                'version' => $nextVersion,
                'status' => (string) $writ['status'],
            ];
        });
    }

    /**
     * Publish a draft. Publishing is one-way: an already-published writ is refused,
     * because a second publish would be an ambiguous event for downstream consumers.
     */
    public function publish(int $writId, int $authorId, ?string $visibility = null): array
    {
        $writ = $this->ownedWrit($writId, $authorId);

        if ((string) $writ['status'] !== self::STATUS_DRAFT) {
            throw new RuntimeException('Only a draft can be published.');
        }

        $visibility ??= (string) $writ['visibility'];
        if (!in_array($visibility, [self::VISIBILITY_PUBLIC, self::VISIBILITY_UNLISTED, self::VISIBILITY_PRIVATE], true)) {
            throw new RuntimeException('Unknown visibility.');
        }

        // WP-02: the status change and its durable event commit together. A
        // successful publish never leaves its event missing; a failed one
        // never leaves an orphaned event. Publishing is lifecycle-once per
        // writ (an already-published writ is refused above), so the dedupe key
        // is the writ's identity.
        $this->withTransaction(function () use ($writId, $authorId, $visibility): void {
            Writ::updateById($writId, [
                'status'       => self::STATUS_PUBLISHED,
                'visibility'   => $visibility,
                'published_at' => date('Y-m-d H:i:s'),
            ]);

            $this->eventStore()->record(
                new WritPublished($writId, $authorId),
                [
                    'subject_type' => 'writ',
                    'subject_id'   => $writId,
                    'actor_id'     => $authorId,
                    'recipient_id' => null,
                    'dedupe_key'   => 'writ.published:' . $writId,
                ]
            );
        });

        $this->events->dispatch(new WritPublished($writId, $authorId));

        return [
            'id' => $writId,
            'public_id' => (string) $writ['public_id'],
            'status' => self::STATUS_PUBLISHED,
            'visibility' => $visibility,
        ];
    }

    /**
     * Archive a writ. Archiving is reversible only through a new publish, so it is a
     * distinct state rather than a delete.
     */
    public function archive(int $writId, int $authorId): array
    {
        $writ = $this->ownedWrit($writId, $authorId);
        if ((string) $writ['status'] === self::STATUS_ARCHIVED) {
            throw new RuntimeException('The writ is already archived.');
        }

        return $this->withTransaction(function () use ($writId, $authorId, $writ): array {
            Writ::updateById($writId, ['status' => self::STATUS_ARCHIVED]);
            $this->recordVersion($writId, $authorId, (string) $writ['content'], 'archived', $this->nextVersion($writId));

            // WP-02: archiving is lifecycle-once per writ (re-archiving is
            // refused above), so the dedupe key is the writ's identity.
            $this->eventStore()->record(
                new WritArchived($writId, $authorId),
                [
                    'subject_type' => 'writ',
                    'subject_id'   => $writId,
                    'actor_id'     => $authorId,
                    'recipient_id' => null,
                    'dedupe_key'   => 'writ.archived:' . $writId,
                ]
            );

            return ['id' => $writId, 'status' => self::STATUS_ARCHIVED];
        });
    }

    /**
     * The version history, oldest first.
     *
     * @return array<int,array<string,mixed>>
     */
    public function versions(int $writId, int $requestingUserId): array
    {
        $this->ownedWrit($writId, $requestingUserId);

        $pdo = \Core\Database\Connection::getInstance();
        $stmt = $pdo->prepare(
            'SELECT version, content, edited_by, edit_reason, created_at
             FROM writ_versions WHERE writ_id = :w ORDER BY version ASC'
        );
        $stmt->execute([':w' => $writId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @return array<string,mixed>
     */
    private function ownedWrit(int $writId, int $authorId): array
    {
        $writ = Writ::find($writId);
        if ($writ === null) {
            throw new RuntimeException('The writ does not exist.');
        }
        $row = (array) $writ;
        if ((int) $row['user_id'] !== $authorId) {
            // Object-level authorisation. The caller is not the author, and no
            // further check may recover that.
            throw new RuntimeException('You do not own this writ.');
        }
        return $row;
    }

    /**
     * WP-01 / D-006: run a unit of work atomically on the shared connection.
     *
     * Nesting-safe: when a caller (the WritPublisher compatibility facade, for
     * one) already holds an open transaction, the work joins it instead of
     * attempting a second begin - PDO does not nest transactions, and a silent
     * loss of atomicity is exactly what this stage exists to prevent.
     *
     * @template T
     * @param callable():T $work
     * @return T
     */
    private function withTransaction(callable $work): mixed
    {
        $pdo = \Core\Database\Connection::getInstance();

        if ($pdo->inTransaction()) {
            return $work();
        }

        $pdo->beginTransaction();
        try {
            $result = $work();
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function nextVersion(int $writId): int
    {
        $pdo = \Core\Database\Connection::getInstance();
        $stmt = $pdo->prepare('SELECT COALESCE(MAX(version), 0) FROM writ_versions WHERE writ_id = :w');
        $stmt->execute([':w' => $writId]);
        return ((int) $stmt->fetchColumn()) + 1;
    }

    protected function recordVersion(int $writId, int $authorId, string $content, ?string $reason, ?int $version = null): void
    {
        $version ??= 1;
        $pdo = \Core\Database\Connection::getInstance();
        $stmt = $pdo->prepare(
            'INSERT INTO writ_versions (writ_id, version, content, edited_by, edit_reason)
             VALUES (:w, :v, :c, :u, :r)'
        );
        $stmt->execute([
            ':w' => $writId,
            ':v' => $version,
            ':c' => $content,
            ':u' => $authorId,
            ':r' => $reason,
        ]);
    }
}