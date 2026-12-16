<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-AZ-21 / WP-07: the taxonomy foundation (T-11, decision D-010).
 *
 * Two additive tables, each guarded, each preserving every existing row:
 *
 *   - tags: the single canonical tag entity. One row per canonical tag name;
 *     the name IS the canonical identifier and the URL segment (the existing
 *     /hashtags/{tag} convention), so no second normalisation is introduced -
 *     case variants stay distinct tags, exactly as the existing surfaces
 *     treat them. status carries the lifecycle (active/archived); an archived
 *     tag is hidden from discovery, never from its content (the tag analogue
 *     of unlisted content under D-002).
 *   - tag_lifecycle_audit: the append-only trail for privileged lifecycle
 *     actions (archive/restore), the same pattern the account lifecycle uses.
 *
 * There is deliberately no content-tag association table: the association
 * stays content-derived through HashtagService::extractTags - the one
 * extractor every surface shares. An association table would put the
 * publishing workflow's write path inside the taxonomy's scope; D-010
 * records that as a deliberate deferral until scale demands it.
 *
 * RE-RUNNABLE BY CONSTRUCTION: every CREATE is IF NOT EXISTS.
 */
final class TaxonomyFoundation implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS tags (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                status ENUM('active','archived') NOT NULL DEFAULT 'active',
                archived_at TIMESTAMP NULL DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_tags_name (name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS tag_lifecycle_audit (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                tag_id BIGINT UNSIGNED NOT NULL,
                event VARCHAR(60) NOT NULL,
                actor_id BIGINT UNSIGNED NULL DEFAULT NULL,
                reason VARCHAR(255) NULL DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY idx_tag_lifecycle_tag (tag_id),
                KEY idx_tag_lifecycle_event (event),
                CONSTRAINT fk_tag_lifecycle_tag
                    FOREIGN KEY (tag_id) REFERENCES tags (id) ON DELETE CASCADE,
                CONSTRAINT fk_tag_lifecycle_actor
                    FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
}