<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-40 Stage 1: notification preferences.
 *
 * The notifications table records what was delivered. This records what a user
 * asked to receive, per notification type.
 *
 * The default is ON and the table holds only rows a user has actually changed, so
 * the absence of a row means "deliver", not "mute": a table that starts empty
 * because a user disabled one type cannot be distinguished from one that is empty
 * because the user disabled nothing. An explicit `enabled` column carries the
 * stored answer and a missing row means the default.
 *
 * RE-RUNNABLE BY CONSTRUCTION: CREATE TABLE IF NOT EXISTS.
 */
final class NotificationPreferences implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS notification_preferences (
                user_id BIGINT UNSIGNED NOT NULL,
                type VARCHAR(50) NOT NULL,
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                    ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY uniq_notification_preference (user_id, type),
                KEY idx_notification_preferences_type (type),
                CONSTRAINT fk_notification_preferences_user
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
}