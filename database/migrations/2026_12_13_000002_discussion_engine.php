<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-37 Stage 1: the discussion engine.
 *
 * Discussions and their replies. A discussion may belong to a community, a piece of
 * published content, or neither, so community_id and writ_id are nullable and the
 * service is responsible for the "exactly one, or none" rule rather than the schema
 * pretending it can express it.
 *
 * Replies thread through parent_id, with a depth guard enforced in the service so a
 * pathological chain cannot produce unbounded query cost.
 *
 * RE-RUNNABLE BY CONSTRUCTION: CREATE TABLE IF NOT EXISTS; ALTERs guarded by an
 * information_schema check.
 */
final class DiscussionEngine implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS discussions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                public_id CHAR(10) NOT NULL,
                author_id BIGINT UNSIGNED NOT NULL,
                community_id BIGINT UNSIGNED NULL,
                writ_id BIGINT UNSIGNED NULL,
                title VARCHAR(200) NOT NULL,
                body TEXT NOT NULL,
                visibility ENUM('public','community','private') NOT NULL DEFAULT 'public',
                status ENUM('open','archived','removed') NOT NULL DEFAULT 'open',
                reply_count INT UNSIGNED NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_discussions_public_id (public_id),
                KEY idx_discussions_author (author_id),
                KEY idx_discussions_community (community_id),
                KEY idx_discussions_writ (writ_id),
                KEY idx_discussions_visibility (visibility),
                CONSTRAINT fk_discussions_author
                    FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT fk_discussions_community
                    FOREIGN KEY (community_id) REFERENCES communities (id) ON DELETE CASCADE,
                CONSTRAINT fk_discussions_writ
                    FOREIGN KEY (writ_id) REFERENCES writs (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS discussion_replies (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                discussion_id BIGINT UNSIGNED NOT NULL,
                parent_id BIGINT UNSIGNED NULL,
                author_id BIGINT UNSIGNED NOT NULL,
                body TEXT NOT NULL,
                depth TINYINT UNSIGNED NOT NULL DEFAULT 0,
                status ENUM('visible','removed') NOT NULL DEFAULT 'visible',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_discussion_reply_parent (discussion_id, parent_id, author_id, body(180)),
                KEY idx_discussion_replies_parent (parent_id),
                KEY idx_discussion_replies_author (author_id),
                CONSTRAINT fk_discussion_replies_discussion
                    FOREIGN KEY (discussion_id) REFERENCES discussions (id) ON DELETE CASCADE,
                CONSTRAINT fk_discussion_replies_parent
                    FOREIGN KEY (parent_id) REFERENCES discussion_replies (id) ON DELETE CASCADE,
                CONSTRAINT fk_discussion_replies_author
                    FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->addColumn(
            $pdo,
            'discussions',
            'reply_count_index',
            "ALTER TABLE discussions ADD INDEX idx_discussions_reply_count (reply_count)"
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
}