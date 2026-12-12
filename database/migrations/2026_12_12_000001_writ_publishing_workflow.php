<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-31: publishing workflow support for Writs.
 *
 * Adds the draft/publish/archive lifecycle, a visibility control, and immutable
 * version history so that an edit does not silently overwrite prior content.
 *
 * RE-RUNNABLE BY CONSTRUCTION: every ALTER is guarded by an information_schema
 * check, and the CREATE TABLE is IF NOT EXISTS. A re-run is therefore a no-op
 * rather than an "duplicate column" fatal - which is what the DDL auditor's
 * re-runnable-with-caveat classification is about.
 */
final class WritPublishingWorkflow implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $this->addColumn(
            $pdo,
            'writs',
            'status',
            "ALTER TABLE writs ADD COLUMN status ENUM('draft','published','archived') NOT NULL DEFAULT 'published'"
        );
        $this->addColumn(
            $pdo,
            'writs',
            'visibility',
            "ALTER TABLE writs ADD COLUMN visibility ENUM('public','unlisted','private') NOT NULL DEFAULT 'public'"
        );
        $this->addColumn(
            $pdo,
            'writs',
            'published_at',
            'ALTER TABLE writs ADD COLUMN published_at TIMESTAMP NULL DEFAULT NULL'
        );

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS writ_versions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                writ_id BIGINT UNSIGNED NOT NULL,
                version INT UNSIGNED NOT NULL,
                content MEDIUMTEXT NOT NULL,
                edited_by BIGINT UNSIGNED NOT NULL,
                edit_reason VARCHAR(120) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_writ_version (writ_id, version),
                KEY idx_writ_versions_writ (writ_id),
                CONSTRAINT fk_writ_versions_writ
                    FOREIGN KEY (writ_id) REFERENCES writs (id) ON DELETE CASCADE,
                CONSTRAINT fk_writ_versions_author
                    FOREIGN KEY (edited_by) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    /**
     * Add a column only when it is genuinely absent, so a re-run cannot fail.
     */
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
}