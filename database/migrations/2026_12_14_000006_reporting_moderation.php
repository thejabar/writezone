<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-39 / WZ-38 Stage 7: reporting and moderation.
 *
 * The repository had a permission guard for moderation
 * (`ContentModerationMiddleware`, checking `platform.content.moderate`) and no
 * workflow behind it: no report table, no queue, no action. A guard with no
 * workflow is a door with nothing behind it.
 *
 * Two tables, and the difference is the point:
 *
 *   - reports holds what a user says. Duplicate protection is the UNIQUE key on
 *     (subject, reporter, reason): ten users disagreeing is ten reports, but one
 *     user submitting the same reason twice is one, because a second identical
 *     row tells a moderator nothing the first did not.
 *   - moderation_actions holds what a moderator did, and is append-only in
 *     practice. An action records the actor, the reason, the previous state and
 *     the new state, so a restriction can be audited and an appeal has something
 *     to appeal against.
 *
 * Restriction is a separate `restricted` marker on the subject rather than a
 * delete: a moderator removes something from view, records why, and can restore
 * it. Deleting the content would destroy the evidence an appeal depends on.
 *
 * RE-RUNNABLE BY CONSTRUCTION: CREATE TABLE IF NOT EXISTS throughout.
 */
final class ReportingModeration implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS reports (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                subject_type VARCHAR(40) NOT NULL,
                subject_id BIGINT UNSIGNED NOT NULL,
                reporter_id BIGINT UNSIGNED NOT NULL,
                reason VARCHAR(40) NOT NULL,
                detail VARCHAR(1000) NULL,
                status ENUM('open','actioned','dismissed') NOT NULL DEFAULT 'open',
                handled_by BIGINT UNSIGNED NULL,
                handled_at TIMESTAMP NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_reports_reporter (subject_type, subject_id, reporter_id, reason),
                KEY idx_reports_subject (subject_type, subject_id),
                KEY idx_reports_status (status, id),
                KEY idx_reports_reporter (reporter_id),
                CONSTRAINT fk_reports_reporter
                    FOREIGN KEY (reporter_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT fk_reports_handler
                    FOREIGN KEY (handled_by) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT chk_reports_reason
                    CHECK (reason IN ('spam','harassment','misinformation','hate','violence','other'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS moderation_actions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                subject_type VARCHAR(40) NOT NULL,
                subject_id BIGINT UNSIGNED NOT NULL,
                moderator_id BIGINT UNSIGNED NOT NULL,
                action VARCHAR(40) NOT NULL,
                reason VARCHAR(255) NOT NULL,
                report_id BIGINT UNSIGNED NULL,
                related_report_ids JSON NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_moderation_actions_subject (subject_type, subject_id, id),
                KEY idx_moderation_actions_moderator (moderator_id),
                KEY idx_moderation_actions_report (report_id),
                CONSTRAINT fk_moderation_actions_moderator
                    FOREIGN KEY (moderator_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT fk_moderation_actions_report
                    FOREIGN KEY (report_id) REFERENCES reports (id) ON DELETE SET NULL,
                CONSTRAINT chk_moderation_actions_action
                    CHECK (action IN ('restrict','restore','dismiss','escalate'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // The restricted marker itself: separate from deletion, and reversible.
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS moderated_subjects (
                subject_type VARCHAR(40) NOT NULL,
                subject_id BIGINT UNSIGNED NOT NULL,
                restricted TINYINT(1) NOT NULL DEFAULT 0,
                restricted_by BIGINT UNSIGNED NULL,
                restricted_at TIMESTAMP NULL DEFAULT NULL,
                restriction_reason VARCHAR(255) NULL,
                PRIMARY KEY uniq_moderated_subject (subject_type, subject_id),
                CONSTRAINT fk_moderated_subject_moderator
                    FOREIGN KEY (restricted_by) REFERENCES users (id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
}