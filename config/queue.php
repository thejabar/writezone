<?php

declare(strict_types=1);

/**
 * WZ-AZ-28 / batch 5 (BT5-07, T-14): the queue configuration decision.
 *
 * This file was 0 bytes - a configuration shape for infrastructure that was
 * never chosen. D-013 records the decision that resolves it:
 *
 *   - The durable event store (domain_events + EventStore) IS the platform's
 *     work queue. Its claim protocol, stale-claim recovery, bounded explicit
 *     retry and idempotent-consumer contract are the runner semantics.
 *   - The durable job runner is the consumer framework (EventConsumers) +
 *     NotificationDispatcher::run + scripts/notifications/dispatch.php:
 *     operator-invoked, bounded (limit capped), target-guarded
 *     (MigrationTargetGuard), explicit failure outcomes, retry never automatic.
 *   - No second queue exists or may be created: a separate queue would
 *     compete with the authoritative work-queue infrastructure (the batch
 *     rules forbid competing infrastructure for buses, dispatchers and search).
 *   - There is no daemon scheduler and none is planned here. Scheduled work
 *     means operator-invoked bounded runs; a daemon scheduler would be a
 *     separate owner-approved decision with its own governance (capacity:
 *     ~0.8 GB free RAM, max_connections 20, no queue infrastructure - WZ-AZ-23).
 *
 * The full decision record is D-013 in docs/DECISIONS.md. This file carries
 * the architecture at the location the 0-byte stub pointed at, so the
 * resolution is visible here and not only in a register. No code reads this
 * file; it is the decision record in config form, and the array below states
 * the resolved posture explicitly.
 */

return [
    // The work queue is the durable event store; no external queue broker.
    'driver' => 'durable-event-store',

    // The runner is the consumer framework + dispatch CLI (operator-invoked).
    'runner' => [
        'entry' => 'scripts/notifications/dispatch.php',
        'stale_recovery_seconds' => 120,
        'default_limit' => 50,
        'max_limit' => 500,
        'retry' => 'operator-only',
        'default_max_attempts' => 3,
        'target_guard' => 'MigrationTargetGuard',
    ],

    // No daemon scheduler: scheduled work is operator-invoked bounded runs.
    // A scheduler is a separate owner-approved decision (D-013).
    'scheduler' => 'none',
];