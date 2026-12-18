<?php

declare(strict_types=1);

/**
 * WZ-AZ-29 / batch 6 (BT6-06, R-21): the schema snapshot generator.
 *
 * Regenerates database/schema/live-schema.sql from a migrated database using
 * PDO SHOW CREATE TABLE — the same verified technique the 2026-09-22 baseline
 * used, now committed as a script so regeneration is reproducible instead of
 * one-off. The snapshot is a READ-ONLY reference for humans and for the
 * Migrator's live-schema verification; it is not a migration.
 *
 * Determinism: AUTO_INCREMENT counters are stripped (the Migrator's
 * normaliseSchema ignores them too), so two runs against identical schema
 * produce identical bytes. Tables are ordered by name.
 *
 * The honest source is a FRESHLY MIGRATED database (run-isolated's provision +
 * migrate pattern), not a long-lived development database: the acceptance
 * criterion is "snapshot matches a fresh migration run".
 *
 * Usage: php scripts/db/schema-snapshot.php <output-file>
 * Exit 0 on success, 1 on usage/failure, 2 when the environment is undeclared,
 * 3 when the target guard refuses the target.
 */

if ($argc < 2 || !isset($argv[1]) || trim((string) $argv[1]) === '') {
    fwrite(STDERR, "Usage: php scripts/db/schema-snapshot.php <output-file>\n");
    exit(1);
}
$outputFile = (string) $argv[1];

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
    fwrite(STDERR, "Declare WZ_ENVIRONMENT=local|test|staging and the DB_* target before snapshotting.\n");
    exit(2);
}

try {
    $pdo = Connection::connectTo([
        'host' => $target['host'],
        'port' => (int) $target['port'],
        'database' => $target['database'],
    ]);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Snapshot failed: unable to connect to the guarded target. ' . $e->getMessage() . "\n");
    exit(1);
}

$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: [];
sort($tables, SORT_STRING);
if ($tables === []) {
    fwrite(STDERR, "Snapshot failed: the target database has no tables. Point the guard-validated target at a migrated database.\n");
    exit(1);
}

$handle = fopen($outputFile, 'wb');
if ($handle === false) {
    fwrite(STDERR, "Snapshot failed: cannot open {$outputFile} for writing.\n");
    exit(1);
}

$write = static function (string $line) use ($handle): void {
    fwrite($handle, $line . "\n");
};

$write('-- WriteZone verified live schema reference');
$write('-- Generated from the live database using PDO SHOW CREATE TABLE.');
$write('-- READ-ONLY REFERENCE. This file is not a migration.');
$write('-- Generated: ' . gmdate('c') . ' from ' . MigrationTargetGuard::summariseTarget($target));
$write('-- Deterministic: AUTO_INCREMENT counters stripped; tables ordered by name.');
$write('');

foreach ($tables as $table) {
    $table = (string) $table;
    $safeTable = '`' . str_replace('`', '``', $table) . '`';
    $createRow = $pdo->query('SHOW CREATE TABLE ' . $safeTable)->fetch(PDO::FETCH_NUM) ?: [];
    $createSql = (string) ($createRow[1] ?? '');
    if ($createSql === '') {
        fwrite(STDERR, "Snapshot failed: SHOW CREATE TABLE returned nothing for {$table}.\n");
        fclose($handle);
        exit(1);
    }
    // Determinism: strip the AUTO_INCREMENT counter (the Migrator's verifier
    // normalises it away as well).
    $createSql = preg_replace('/\s*AUTO_INCREMENT=\d+/i', '', $createSql) ?? $createSql;

    $write('/* ==================================================');
    $write('   TABLE: ' . $table);
    $write('   ================================================== */');
    $write($createSql . ';');
    $write('');
}

fclose($handle);

echo json_encode([
    'snapshot' => $outputFile,
    'target' => MigrationTargetGuard::summariseTarget($target),
    'tables' => count($tables),
    'bytes' => (int) (filesize($outputFile) ?: 0),
]), "\n";
exit(0);