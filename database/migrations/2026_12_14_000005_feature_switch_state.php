<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-39: the Module and Feature Control System.
 *
 * Two tables, and the difference between them is the point:
 *
 *   - feature_switch_state holds the CURRENT state per switch per environment.
 *     The unique key is (switch_key, environment) because a switch is a control
 *     for one environment at a time; test and staging are configured separately
 *     and must never share a row.
 *   - feature_switch_audit holds the HISTORY. It is append-only by convention and
 *     never updated, because an audit trail that can be edited is not one. Every
 *     administrative change appends here with the actor, the previous value, the
 *     new value, the reason, the environment and the related task or incident.
 *
 * switch_key is a plain varchar rather than an ENUM because the switch register
 * lives in config/features.php, and an ENUM would require a migration to add a
 * switch - which would make the control system a deployment-time concern. The
 * register, not the schema, is the authority on which keys exist, and the
 * service refuses any key it does not know.
 * RE-RUNNABLE BY CONSTRUCTION: CREATE TABLE IF NOT EXISTS throughout.
 */
final class FeatureSwitchState implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS feature_switch_state (
                switch_key VARCHAR(80) NOT NULL,
                environment VARCHAR(32) NOT NULL,
                enabled TINYINT(1) NOT NULL,
                updated_by BIGINT UNSIGNED NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                    ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY uniq_feature_switch_state (switch_key, environment),
                KEY idx_feature_switch_state_environment (environment),
                CONSTRAINT fk_feature_switch_state_user
                    FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS feature_switch_audit (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                switch_key VARCHAR(80) NOT NULL,
                previous_value TINYINT(1) NULL,
                new_value TINYINT(1) NOT NULL,
                actor_id BIGINT UNSIGNED NULL,
                reason VARCHAR(255) NOT NULL,
                environment VARCHAR(32) NOT NULL,
                task_reference VARCHAR(64) NULL,
                incident_reference VARCHAR(64) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_feature_switch_audit_key (switch_key, id),
                KEY idx_feature_switch_audit_actor (actor_id),
                KEY idx_feature_switch_audit_incident (incident_reference),
                CONSTRAINT fk_feature_switch_audit_user
                    FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
}