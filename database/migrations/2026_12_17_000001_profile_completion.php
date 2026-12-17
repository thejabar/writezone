<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-AZ-26 / WP-15: profile completion (domain B).
 *
 * Two additive columns on users, each guarded, preserving every existing row:
 *
 *   - users.expertise + users.interests: the user-provided profile claims.
 *     Stored as a JSON array of strings (a TEXT column carrying JSON, the
 *     same convention domain_events.payload uses - app-validated, no DB JSON
 *     type to constrain the guarded migration). They are CLAIMS, not
 *     verified credentials: the profile shows what the user says about
 *     themselves, and nothing here implies platform verification (the
 *     directive is explicit that no credential-verification system is
 *     introduced). Existing users resolve to NULL - no existing row is
 *     disturbed, and the profile renders the absence honestly.
 *
 * The avatar column already exists (users.avatar); this migration does not
 * touch it - avatar UPLOAD is deferred with its blocker recorded (no approved
 * media infrastructure), not silently stubbed.
 *
 * RE-RUNNABLE BY CONSTRUCTION: every ALTER is guarded by an information_schema
 * check.
 */
final class ProfileCompletion implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $this->addColumn($pdo, 'users', 'expertise',
            'ALTER TABLE users ADD COLUMN expertise TEXT NULL DEFAULT NULL');
        $this->addColumn($pdo, 'users', 'interests',
            'ALTER TABLE users ADD COLUMN interests TEXT NULL DEFAULT NULL');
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