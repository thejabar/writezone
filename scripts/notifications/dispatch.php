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

$result = NotificationDispatcher::run($limit);

fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES) . "\n");
exit($result['failed'] > 0 ? 1 : 0);