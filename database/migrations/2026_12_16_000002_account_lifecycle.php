<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-AZ-20 / WP-13: the account lifecycle foundation (A).
 *
 * Three additive changes, each guarded, each preserving every existing row:
 *
 *   - users.status + users.closed_at: the explicit lifecycle state. Existing
 *     accounts resolve to 'active' by the column default - no existing user
 *     is disturbed, and closure is an explicit, audited transition.
 *   - users.credentials_changed_at: the session epoch. A password reset or
 *     change stamps this; sessions authenticated before it are invalid, which
 *     is how recovery invalidates other sessions without a session index the
 *     stack does not have.
 *   - password_reset_tokens + account_lifecycle_audit: the recovery token
 *     store (hashed, expiring, single-use) and the audit trail for lifecycle
 *     actions.
 *
 * Hard deletion is deliberately NOT here: D-008 records that closure preserves
 * content for ownership and audit integrity, and irreversible deletion waits
 * for confirmed retention/legal requirements.
 *
 * RE-RUNNABLE BY CONSTRUCTION: every ALTER is guarded by an information_schema
 * check, every CREATE is IF NOT EXISTS.
 */
final class AccountLifecycle implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $this->addColumn($pdo, 'users', 'status',
            "ALTER TABLE users ADD COLUMN status ENUM('active','closed') NOT NULL DEFAULT 'active'");
        $this->addColumn($pdo, 'users', 'closed_at',
            'ALTER TABLE users ADD COLUMN closed_at TIMESTAMP NULL DEFAULT NULL');
        $this->addColumn($pdo, 'users', 'credentials_changed_at',
            'ALTER TABLE users ADD COLUMN credentials_changed_at TIMESTAMP NULL DEFAULT NULL');

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS password_reset_tokens (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL,
                token_hash CHAR(64) NOT NULL,
                expires_at TIMESTAMP NOT NULL,
                used_at TIMESTAMP NULL DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_password_reset_token (token_hash),
                KEY idx_password_reset_user (user_id),
                CONSTRAINT fk_password_reset_user
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS account_lifecycle_audit (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL,
                event VARCHAR(60) NOT NULL,
                actor_id BIGINT UNSIGNED NULL DEFAULT NULL,
                reason VARCHAR(255) NULL DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY idx_account_lifecycle_user (user_id),
                KEY idx_account_lifecycle_event (event),
                CONSTRAINT fk_account_lifecycle_user
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT fk_account_lifecycle_actor
                    FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE SET NULL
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