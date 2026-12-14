<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-38 Stage 2: notification payload, reference typing, and deduplication.
 *
 * The baseline notifications table carries a type string and one untyped
 * reference_id, so a notification cannot say what it points at, cannot carry
 * any payload, and cannot be deduplicated: a double-submitted reply produced a
 * second identical row. This stage adds the three missing columns and a unique
 * dedupe key, and adds read_at so a single notification can be dismissed
 * instead of only the whole list at once.
 *
 * Existing rows get NULL in every new column, which a UNIQUE index permits in
 * any number, so the index is safe to add before the service populates it.
 *
 * RE-RUNNABLE BY CONSTRUCTION: every ALTER is guarded by an information_schema
 * existence check, so a second run is a no-op rather than a duplicate-column
 * error (DDL-04 / DDL-05).
 */
final class NotificationPayload implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $this->addColumn(
            $pdo,
            'notifications',
            'reference_type',
            "ALTER TABLE notifications ADD COLUMN reference_type VARCHAR(60) NULL DEFAULT NULL AFTER type"
        );

        $this->addColumn(
            $pdo,
            'notifications',
            'data',
            "ALTER TABLE notifications ADD COLUMN data JSON NULL DEFAULT NULL AFTER reference_id"
        );

        $this->addColumn(
            $pdo,
            'notifications',
            'dedupe_key',
            "ALTER TABLE notifications ADD COLUMN dedupe_key VARCHAR(255) NULL DEFAULT NULL AFTER data"
        );

        $this->addColumn(
            $pdo,
            'notifications',
            'read_at',
            "ALTER TABLE notifications ADD COLUMN read_at TIMESTAMP NULL DEFAULT NULL AFTER is_read"
        );

        // A unique index rather than a SELECT-then-INSERT check: two concurrent
        // writers must not both pass a check and both insert.
        $this->addIndex(
            $pdo,
            'notifications',
            'uniq_notifications_dedupe',
            "ALTER TABLE notifications ADD UNIQUE KEY uniq_notifications_dedupe (dedupe_key)"
        );

        // Per-item dismissal reads by (owner, unread, newest), which the baseline
        // index does not cover once read_at exists.
        $this->addIndex(
            $pdo,
            'notifications',
            'idx_notifications_unread',
            "ALTER TABLE notifications ADD INDEX idx_notifications_unread (user_id, read_at, created_at)"
        );
    }

    private function addColumn(PDO $pdo, string $table, string $column, string $ddl): void
    {
        $present = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
        );
        $present->execute([':t' => $table, ':c' => $column]);
        if ((int) $present->fetchColumn() === 0) {
            $pdo->exec($ddl);
        }
    }

    private function addIndex(PDO $pdo, string $table, string $index, string $ddl): void
    {
        $present = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i'
        );
        $present->execute([':t' => $table, ':i' => $index]);
        if ((int) $present->fetchColumn() === 0) {
            $pdo->exec($ddl);
        }
    }
}