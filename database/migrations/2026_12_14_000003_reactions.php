<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-38 Stage 3: reactions on content.
 *
 * comment_votes is a ranking store with one row per user per comment and a
 * -1/+1 value; it is left untouched because a vote and a reaction are different
 * things. This adds the reaction store: one reaction per user per subject, with
 * a kind, over a polymorphic subject so writs, discussions, questions and
 * answers all react the same way.
 *
 * The unique key is (subject_type, subject_id, user_id) rather than including
 * the kind, because the rule this schema enforces is "one reaction per user per
 * subject": changing your reaction replaces it rather than stacking a second.
 *
 * RE-RUNNABLE BY CONSTRUCTION: CREATE TABLE IF NOT EXISTS.
 */
final class Reactions implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS reactions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                subject_type VARCHAR(40) NOT NULL,
                subject_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                kind VARCHAR(40) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                    ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_reactions_subject_user (subject_type, subject_id, user_id),
                KEY idx_reactions_subject (subject_type, subject_id, kind),
                KEY idx_reactions_user (user_id),
                CONSTRAINT fk_reactions_user
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT chk_reactions_kind
                    CHECK (kind IN ('like','celebrate','curious'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
}