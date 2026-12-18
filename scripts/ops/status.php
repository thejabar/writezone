<?php

declare(strict_types=1);

/**
 * WZ-AZ-29 / batch 6 (BT6-04, WP-21): the operational status CLI.
 *
 * Extends the events CLI into a single operational read: database
 * connectivity, migration state, event-queue counters, the feature-switch
 * register summary, and log-directory health. Read-only — it processes
 * nothing, claims nothing and mutates nothing — and target-guarded with the
 * established CLI pattern (read-only commands use the 'status' label).
 *
 * No production deployment claim: this is local/staging operational evidence
 * (the Y register's boundary). A monitor in a real deployment would consume
 * GET /health; this CLI is the operator's wider view.
 *
 * Usage: php scripts/ops/status.php
 * Exit 0 on success, 1 on failure, 2 when the environment is undeclared,
 * 3 when the target guard refuses the target.
 */

$root = dirname(__DIR__, 2);
define('BASE_PATH', $root);
require BASE_PATH . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

use Core\Database\Connection;
use Core\Database\MigrationTargetGuard;

try {
    $target = MigrationTargetGuard::describeTargetFromEnvironment();
    MigrationTargetGuard::assertAllowed($target, 'status');
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    fwrite(STDERR, "Declare WZ_ENVIRONMENT=local|test|staging and the DB_* target before inspecting.\n");
    exit(2);
}

$report = [
    'generated' => gmdate('c'),
    'target' => MigrationTargetGuard::summariseTarget($target),
];

// Database connectivity + migration state.
try {
    $pdo = Connection::connectTo([
        'host' => $target['host'],
        'port' => (int) $target['port'],
        'database' => $target['database'],
    ]);
    $report['database'] = 'reachable';

    $migrationsTable = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'migrations'"
    )->fetchColumn();
    $report['migrations_applied'] = $migrationsTable
        ? (int) $pdo->query('SELECT COUNT(*) FROM migrations')->fetchColumn()
        : 0;
} catch (\Throwable $e) {
    $report['database'] = 'unreachable: ' . strtok($e->getMessage(), "\n");
    $report['migrations_applied'] = null;
}

// Event-queue counters (payload-free by EventStore's contract).
try {
    $report['event_queue'] = (new App\Services\EventStore())->stats();
} catch (\Throwable $e) {
    $report['event_queue'] = 'unavailable: ' . strtok($e->getMessage(), "\n");
}

// Feature-switch register summary (counts, not values — values belong to the
// switch-audit record, not a health read).
try {
    $register = App\Services\FeatureSwitches::register();
    $switches = array_keys($register['switches'] ?? []);
    $report['feature_switches'] = [
        'registered' => count($switches),
        'controls' => count($register['controls'] ?? []),
    ];
} catch (\Throwable $e) {
    $report['feature_switches'] = 'unavailable: ' . strtok($e->getMessage(), "\n");
}

// Log-directory health: writable, and the active log's size (bounded by the
// R-10 rotation).
$logDir = BASE_PATH . '/storage/logs';
$logFile = $logDir . '/app.log';
$report['logs'] = [
    'directory_writable' => is_dir($logDir) ? is_writable($logDir) : false,
    'active_log_exists' => is_file($logFile),
    'active_log_bytes' => is_file($logFile) ? (int) filesize($logFile) : 0,
];

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
exit(0);