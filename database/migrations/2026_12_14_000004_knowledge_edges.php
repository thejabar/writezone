<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-38 Stage 5: the knowledge graph.
 *
 * Writs were islands: nothing recorded that one piece of content cites another,
 * or that two pieces share a topic. This adds the edge table, and the shape of
 * the schema is the shape of the rules:
 *
 *   - one edge per (from, to, relation): re-deriving the graph, or retrying a
 *     link, cannot double an edge
 *   - from/to is polymorphic, because the graph connects writs, discussions,
 *     questions and answers, and it cannot do that through foreign keys
 *   - the relation is closed and CHECK-constrained, and the symmetric relations
 *     are stored exactly once: KnowledgeGraphService normalises the direction
 *     so A-B and B-A land on the same row rather than creating two
 *
 * RE-RUNNABLE BY CONSTRUCTION: CREATE TABLE IF NOT EXISTS.
 */
final class KnowledgeEdges implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS knowledge_edges (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                from_type VARCHAR(40) NOT NULL,
                from_id BIGINT UNSIGNED NOT NULL,
                to_type VARCHAR(40) NOT NULL,
                to_id BIGINT UNSIGNED NOT NULL,
                relation VARCHAR(40) NOT NULL,
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_knowledge_edge (from_type, from_id, to_type, to_id, relation),
                KEY idx_knowledge_edge_from (from_type, from_id, relation),
                KEY idx_knowledge_edge_to (to_type, to_id, relation),
                CONSTRAINT fk_knowledge_edge_created_by
                    FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT chk_knowledge_edge_relation
                    CHECK (relation IN ('cites','related','shared_hashtag'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
}