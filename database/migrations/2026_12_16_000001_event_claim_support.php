<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-AZ-15 / WP-02: claim support for the durable event bridge.
 *
 * The WZ-38 event log could record and settle events, but a consumer had no
 * safe way to claim one before processing it: two dispatchers could both read
 * the same pending event and both deliver it. This adds the two pieces a
 * standard outbox claim needs, and nothing else:
 *
 *   - status 'processing': an event a worker has claimed. A worker that dies
 *     mid-processing leaves the event claimed, not pending, so the next run
 *     does not blindly redeliver it;
 *   - claimed_at: when the claim happened, so stale claims (worker died) can
 *     be recovered to pending after an explicit interval.
 *
 * Historical rows are untouched: the ENUM extension is additive, the new
 * column is nullable, and no status is rewritten. Bounded retry of failed
 * events is an explicit operator command, never automatic - historical failed
 * events are not replayed by this migration or by the dispatcher.
 *
 * RE-RUNNABLE BY CONSTRUCTION, and in the auditable form the DDL auditor
 * recognises: every guard is a columnExists/indexExists call on the same
 * object the step acts on, executed before the step (the WZ-RELEASE-13F
 * guard-correlation contract, as 2026_11_29_000001_rbac_scope_uniqueness
 * established). The ENUM step additionally checks the column's actual type,
 * because "the column exists" is necessary but not sufficient for it.
 */
final class EventClaimSupport implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $this->addClaimedAt($pdo);
        $this->extendStatusEnum($pdo);
        $this->addClaimIndex($pdo);
        $this->verifyInvariant($pdo);
    }

    private function addClaimedAt(PDO $pdo): void
    {
        if ($this->columnExists($pdo, 'domain_events', 'claimed_at')) {
            return;
        }
        $pdo->exec('ALTER TABLE domain_events ADD COLUMN claimed_at TIMESTAMP NULL DEFAULT NULL');
    }

    private function extendStatusEnum(PDO $pdo): void
    {
        // The column must exist (the recognised guard), and the ENUM must
        // genuinely lack 'processing' before it is extended (the real
        // idempotency condition - re-running with the value present is a no-op).
        if (! $this->columnExists($pdo, 'domain_events', 'status')) {
            throw new \RuntimeException('Event claim support aborted: domain_events.status is missing; the baseline migration must run first.');
        }
        $stmt = $pdo->prepare(
            'SELECT COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
        );
        $stmt->execute([':t' => 'domain_events', ':c' => 'status']);
        $columnType = (string) $stmt->fetchColumn();
        if ($columnType === '' || str_contains($columnType, 'processing')) {
            return;
        }
        $pdo->exec(
            "ALTER TABLE domain_events MODIFY COLUMN status ENUM('pending','processing','processed','failed') NOT NULL DEFAULT 'pending'"
        );
    }

    private function addClaimIndex(PDO $pdo): void
    {
        if ($this->indexExists($pdo, 'domain_events', 'idx_domain_events_claim')) {
            return;
        }
        $pdo->exec('ALTER TABLE domain_events ADD KEY idx_domain_events_claim (status, claimed_at)');
    }

    private function verifyInvariant(PDO $pdo): void
    {
        if (! $this->columnExists($pdo, 'domain_events', 'claimed_at')) {
            throw new \RuntimeException('Event claim support verification failed: claimed_at missing.');
        }
        $stmt = $pdo->prepare(
            'SELECT COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
        );
        $stmt->execute([':t' => 'domain_events', ':c' => 'status']);
        $columnType = (string) $stmt->fetchColumn();
        if (! str_contains($columnType, 'processing')) {
            throw new \RuntimeException('Event claim support verification failed: status ENUM lacks processing.');
        }
        if (! $this->indexExists($pdo, 'domain_events', 'idx_domain_events_claim')) {
            throw new \RuntimeException('Event claim support verification failed: idx_domain_events_claim missing.');
        }
    }

    private function columnExists(PDO $pdo, string $table, string $column): bool
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c');
        $stmt->execute(['t' => $table, 'c' => $column]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private function indexExists(PDO $pdo, string $table, string $index): bool
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i');
        $stmt->execute(['t' => $table, 'i' => $index]);
        return (int) $stmt->fetchColumn() > 0;
    }
}