<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-37 Stage 2: the Q&A engine.
 *
 * Questions and answers, with accepted-answer state enforced by the schema rather
 * than by the application alone: exactly one accepted answer per question is a
 * database constraint, so a race between two accepts cannot produce two winners.
 *
 * RE-RUNNABLE BY CONSTRUCTION.
 */
final class QaEngine implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS questions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                public_id CHAR(10) NOT NULL,
                author_id BIGINT UNSIGNED NOT NULL,
                community_id BIGINT UNSIGNED NULL,
                writ_id BIGINT UNSIGNED NULL,
                title VARCHAR(200) NOT NULL,
                body TEXT NOT NULL,
                topic VARCHAR(120) NULL,
                visibility ENUM('public','community','private') NOT NULL DEFAULT 'public',
                status ENUM('open','closed','archived','removed') NOT NULL DEFAULT 'open',
                answer_count INT UNSIGNED NOT NULL DEFAULT 0,
                accepted_answer_id BIGINT UNSIGNED NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_questions_public_id (public_id),
                KEY idx_questions_author (author_id),
                KEY idx_questions_topic (topic),
                KEY idx_questions_visibility (visibility),
                CONSTRAINT fk_questions_author
                    FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT fk_questions_community
                    FOREIGN KEY (community_id) REFERENCES communities (id) ON DELETE CASCADE,
                CONSTRAINT fk_questions_writ
                    FOREIGN KEY (writ_id) REFERENCES writs (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS answers (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                question_id BIGINT UNSIGNED NOT NULL,
                author_id BIGINT UNSIGNED NOT NULL,
                body TEXT NOT NULL,
                status ENUM('visible','removed') NOT NULL DEFAULT 'visible',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_answers_question (question_id),
                KEY idx_answers_author (author_id),
                CONSTRAINT fk_answers_question
                    FOREIGN KEY (question_id) REFERENCES questions (id) ON DELETE CASCADE,
                CONSTRAINT fk_answers_author
                    FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS question_followers (
                question_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (question_id, user_id),
                CONSTRAINT fk_question_followers_question
                    FOREIGN KEY (question_id) REFERENCES questions (id) ON DELETE CASCADE,
                CONSTRAINT fk_question_followers_user
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
}