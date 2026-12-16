<?php

declare(strict_types=1);

/**
 * WZ-AZ-15 / WP-02: the explicit bounded-retry command for failed domain events.
 *
 * Failed events are historical records until an operator decides otherwise:
 * this command requeues failed events whose attempt count is still under the
 * ceiling, and only those. Events at or above the ceiling stay failed -
 * permanent failures do not retry forever. Nothing here runs automatically;
 * the dispatcher never requeues by itself.
 *
 *   php scripts/events/retry-failed.php [maxAttempts] [limit]
 *
 * Defaults: maxAttempts=3, limit=50.
 *
 * Exit 0 on a clean run, 1 on usage, 2 when the environment is undeclared.
 */

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

use App\Services\EventStore;
use Core\Database\MigrationTargetGuard;

$args = array_slice($argv, 1);
$maxAttempts = 3;
$limit = 50;
foreach ($args as $i => $arg) {
    if (preg_match('/^[0-9]+$/', $arg) !== 1) {
        fwrite(STDERR, "usage: retry-failed.php [maxAttempts] [limit]\n");
        exit(1);
    }
    if ($i === 0) {
        $maxAttempts = max(1, (int) $arg);
    } else {
        $limit = min(500, (int) $arg);
    }
}

// The same target guard the migrator and dispatcher use.
try {
    $target = MigrationTargetGuard::describeTargetFromEnvironment();
    MigrationTargetGuard::assertAllowed($target, 'status');
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    fwrite(STDERR, "Declare WZ_ENVIRONMENT=local|test|staging and the DB_* target before retrying.\n");
    exit(2);
}

$store = new EventStore();
$requeued = $store->retryFailed($maxAttempts, $limit);

fwrite(STDOUT, json_encode([
    'requeued' => $requeued,
    'max_attempts' => $maxAttempts,
    'stats' => $store->stats(),
], JSON_UNESCAPED_SLASHES) . "\n");
exit(0);