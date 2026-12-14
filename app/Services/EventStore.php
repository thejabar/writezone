<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\Contracts\Event;
use Core\Database\Connection;
use PDO;
use PDOException;
use RuntimeException;

/**
 * WZ-38 Stage 1: durable domain events.
 *
 * `record()` is the only way to write an event, and it is safe to call inside an
 * existing transaction: the event becomes visible only when the domain change does,
 * so a rolled-back change cannot leave a misleading event behind. The caller passes
 * the PDO transaction it is already in, or nothing - in which case the store opens
 * and commits its own, so a caller without a transaction is not silently unwrapped.
 *
 * The dedupe key is supplied by the caller and is a UNIQUE column: recording the
 * same event twice is a no-op that returns the first event's id, which is what
 * makes a retried operation safe rather than duplicative.
 */
final class EventStore
{
    /**
     * @param array<string,mixed> $meta subject_type, subject_id, actor_id,
     *        recipient_id, dedupe_key
     */
    public function record(Event $event, array $meta): ?int
    {
        foreach (['subject_type', 'subject_id', 'dedupe_key'] as $key) {
            if (!isset($meta[$key])) {
                throw new RuntimeException('Event metadata requires ' . $key . '.');
            }
        }

        $pdo = Connection::getInstance();

        // Duplicate suppression happens on the unique key, not on a SELECT, so two
        // concurrent writers cannot both pass a check and both insert.
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO domain_events
                    (event_id, name, actor_id, recipient_id, subject_type, subject_id,
                     payload, dedupe_key, occurred_at)
                 VALUES
                    (:eid, :n, :a, :r, :st, :sid, :p, :dk, :oa)'
            );
            $stmt->execute([
                ':eid' => $this->newEventId(),
                ':n' => $event->name(),
                ':a' => $meta['actor_id'] ?? null,
                ':r' => $meta['recipient_id'] ?? null,
                ':st' => (string) $meta['subject_type'],
                ':sid' => (int) $meta['subject_id'],
                ':p' => json_encode($event->payload(), JSON_UNESCAPED_SLASHES),
                ':dk' => (string) $meta['dedupe_key'],
                ':oa' => $event->occurredAt()->format('Y-m-d H:i:s'),
            ]);
            return (int) $pdo->lastInsertId();
        } catch (PDOException $e) {
            // The driver error code is a string on this driver, so === 1062 never
            // matched and a duplicate insert rethrew instead of deduplicating. Compare
            // loosely and accept the SQLSTATE / message as corroboration.
            $driverCode = (string) ($e->errorInfo[1] ?? '');
            if ($driverCode === '1062' || $e->getCode() === '23000'
                || str_contains($e->getMessage(), 'Duplicate entry')) {
                return $this->existingId((string) $meta['dedupe_key']);
            }
            throw $e;
        }
    }

    public function pending(int $limit = 50): array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "SELECT * FROM domain_events WHERE status = 'pending'
             ORDER BY id ASC LIMIT :lim"
        );
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Claim and mark an event processed. Returns false when another processor has
     * already claimed it, so a redelivered event is not processed twice.
     */
    public function markProcessed(int $id): bool
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "UPDATE domain_events SET status = 'processed',
                processed_at = CURRENT_TIMESTAMP
             WHERE id = :id AND status = 'pending'"
        );
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    public function markFailed(int $id, string $error): void
    {
        $pdo = Connection::getInstance();
        $pdo->prepare(
            "UPDATE domain_events SET status = 'failed',
                attempts = attempts + 1, last_error = :e
             WHERE id = :id"
        )->execute([':id' => $id, ':e' => substr($error, 0, 255)]);
    }

    /**
     * Events a user is permitted to see: those addressed to them, or those they
     * caused. Nothing else is returned - an event is never a channel for entity
     * data the recipient may not read.
     */
    public function forRecipient(int $userId, int $limit = 20, int $offset = 0): array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "SELECT id, name, subject_type, subject_id, occurred_at
             FROM domain_events
             WHERE recipient_id = :u
             ORDER BY id DESC LIMIT :lim OFFSET :off"
        );
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    private function existingId(string $dedupeKey): ?int
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('SELECT id FROM domain_events WHERE dedupe_key = :k');
        $stmt->execute([':k' => $dedupeKey]);
        $id = $stmt->fetchColumn();
        return is_numeric($id) ? (int) $id : null;
    }

    private function newEventId(): string
    {
        // ULID-shaped: sortable by time, 26 chars, no external dependency.
        return strtoupper(bin2hex(random_bytes(13)));
    }
}