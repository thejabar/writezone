<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-38 Stage 1: the domain-event foundation.
 *
 * The existing EventDispatcher is in-memory only: a listener that is not attached
 * at the moment of dispatch loses the event permanently, and nothing survives the
 * request. This adds a durable, queryable event log with an explicit dedupe key,
 * so a retried or re processed operation cannot produce a second event.
 *
 * status/processed_at give a processing record: an event is written, then claimed
 * by a processor, and a failed attempt leaves attempts incremented rather than
 * silently vanishing.
 *
 * RE-RUNNABLE BY CONSTRUCTION.
 */
final class DomainEvents implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS domain_events (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                event_id CHAR(26) NOT NULL,
                name VARCHAR(80) NOT NULL,
                actor_id BIGINT UNSIGNED NULL,
                recipient_id BIGINT UNSIGNED NULL,
                subject_type VARCHAR(60) NOT NULL,
                subject_id BIGINT UNSIGNED NOT NULL,
                payload JSON NULL,
                dedupe_key VARCHAR(255) NOT NULL,
                occurred_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                processed_at TIMESTAMP NULL DEFAULT NULL,
                status ENUM('pending','processed','failed') NOT NULL DEFAULT 'pending',
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                last_error VARCHAR(255) NULL,
                UNIQUE KEY uniq_domain_events_event_id (event_id),
                UNIQUE KEY uniq_domain_events_dedupe (dedupe_key),
                KEY idx_domain_events_name (name),
                KEY idx_domain_events_recipient (recipient_id),
                KEY idx_domain_events_subject (subject_type, subject_id),
                KEY idx_domain_events_status (status),
                CONSTRAINT fk_domain_events_actor
                    FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT fk_domain_events_recipient
                    FOREIGN KEY (recipient_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
}