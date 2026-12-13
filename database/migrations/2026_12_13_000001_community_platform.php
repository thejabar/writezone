<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-36: community platform.
 *
 * Communities, their membership, and the roles that govern what a member may do.
 * Visibility is a real column, not a frontend convention: a private community's
 * rows are filtered in every query the service issues, so a leaked route cannot
 * bypass the rule.
 *
 * RE-RUNNABLE BY CONSTRUCTION: CREATE TABLE IF NOT EXISTS, and every ALTER is
 * guarded by an information_schema check, so a re-run is a no-op.
 */
final class CommunityPlatform implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS communities (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                public_id CHAR(10) NOT NULL,
                owner_id BIGINT UNSIGNED NOT NULL,
                name VARCHAR(120) NOT NULL,
                slug VARCHAR(140) NOT NULL,
                description TEXT NULL,
                visibility ENUM('public','private') NOT NULL DEFAULT 'public',
                member_count INT UNSIGNED NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_communities_public_id (public_id),
                UNIQUE KEY uniq_communities_slug (slug),
                KEY idx_communities_owner (owner_id),
                KEY idx_communities_visibility (visibility),
                CONSTRAINT fk_communities_owner
                    FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS community_members (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                community_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                role ENUM('owner','admin','moderator','member') NOT NULL DEFAULT 'member',
                status ENUM('requested','invited','active','declined','left') NOT NULL DEFAULT 'active',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_community_member (community_id, user_id),
                KEY idx_community_members_user (user_id),
                CONSTRAINT fk_community_members_community
                    FOREIGN KEY (community_id) REFERENCES communities (id) ON DELETE CASCADE,
                CONSTRAINT fk_community_members_user
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->addColumn(
            $pdo,
            'communities',
            'topic',
            "ALTER TABLE communities ADD COLUMN topic VARCHAR(120) NULL DEFAULT NULL"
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