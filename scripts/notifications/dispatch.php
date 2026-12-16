<?php

declare(strict_types=1);

/**
 * WZ-40 Stage 1: deliver pending domain events as notifications.
 *
 * The event log is durable and had no consumer, so this is the runtime bridge.
 * There is no durable job runner in the application yet (domain W records it as
 * its next action), so this is an explicit operational command rather than a
 * silent background process: it is run, and it reports what it did.
 *
 *   php scripts/notifications/dispatch.php [limit]
 *
 * WP-02: the run now also recovers stale claims (a worker that died mid-
 * processing leaves its event 'processing'; after the recovery interval it
 * returns to pending - repair of interrupted in-flight work, and safe because
 * consumers are idempotent by contract) and prints operational stats. Bounded
 * retry of FAILED events is deliberately NOT automatic: historical failed
 * events are historical records, and requeueing them is the explicit operator
 * action scripts/events/retry-failed.php performs.
 *
 * Exit 0 on a clean run, 1 on usage, 2 when the environment is undeclared.
 */

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

use App\Services\NotificationDispatcher;
use Core\Database\MigrationTargetGuard;

$args = array_slice($argv, 1);
$limit = 50;
if ($args !== []) {
    if (preg_match('/^[1-9][0-9]*$/', $args[0]) !== 1) {
        fwrite(STDERR, "usage: dispatch.php [limit]\n");
        exit(1);
    }
    $limit = min(500, (int) $args[0]);
}

// The same target guard the migrator uses: a delivery run must not point at a
// production database by accident.
try {
    $target = MigrationTargetGuard::describeTargetFromEnvironment();
    MigrationTargetGuard::assertAllowed($target, 'status');
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    fwrite(STDERR, "Declare WZ_ENVIRONMENT=local|test|staging and the DB_* target before dispatching.\n");
    exit(2);
}

$store = new App\Services\EventStore();

// Recovery interval: a claim older than this was abandoned by its worker.
$recovered = $store->recoverStale(120, $limit);

$result = NotificationDispatcher::run($limit);

fwrite(STDOUT, json_encode([
    'run' => $result,
    'recovered_stale_claims' => $recovered,
    'stats' => $store->stats(),
    // WP-05: contract failures are a distinct outcome - they are settled as
    // failed with a diagnostic, and an operator deciding on retry needs to see
    // them apart from consumer failures.
    'contract_failed' => $result['contract_failed'] ?? 0,
], JSON_UNESCAPED_SLASHES) . "\n");
exit($result['failed'] > 0 || ($result['contract_failed'] ?? 0) > 0 ? 1 : 0);