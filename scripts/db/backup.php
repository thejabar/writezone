<?php

declare(strict_types=1);

/**
 * WZ-AZ-29 / batch 6 (BT6-03, WP-21): the database backup script.
 *
 * Dumps the target database's schema and data to a single portable SQL file.
 * The restore half is scripts/db/restore.php; the rehearsal evidence (backup ->
 * wipe -> restore -> verify on a disposable target) lives in the batch 6
 * platform journey suite.
 *
 * Fail-closed target discipline (the established CLI pattern): the target must
 * be declared AND allowed for the 'backup' command by MigrationTargetGuard
 * before any connection is opened. The allowlist is code-controlled (local/test
 * only); staging and production are blocked on the ordinary path.
 *
 * Values are re-quoted through PDO itself, never interpolated from untrusted
 * input. Large tables are streamed row by row, so memory stays bounded
 * regardless of corpus size.
 *
 * Usage: php scripts/db/backup.php <output-file>
 * Exit 0 on success, 1 on usage/failure, 2 when the environment is undeclared,
 * 3 when the target guard refuses the target.
 */

if ($argc < 2 || !isset($argv[1]) || trim((string) $argv[1]) === '') {
    fwrite(STDERR, "Usage: php scripts/db/backup.php <output-file>\n");
    exit(1);
}
$outputFile = (string) $argv[1];

$root = dirname(__DIR__, 2);
define('BASE_PATH', $root);
require BASE_PATH . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

use Core\Database\Connection;
use Core\Database\MigrationTargetGuard;

try {
    $target = MigrationTargetGuard::describeTargetFromEnvironment();
    MigrationTargetGuard::assertAllowed($target, 'backup');
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    fwrite(STDERR, "Declare WZ_ENVIRONMENT=local|test|staging and the DB_* target before backing up.\n");
    exit(2);
}

try {
    $pdo = Connection::connectTo([
        'host' => $target['host'],
        'port' => (int) $target['port'],
        'database' => $target['database'],
    ]);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Backup failed: unable to connect to the guarded target. ' . $e->getMessage() . "\n");
    exit(1);
}

$outDir = dirname($outputFile);
if (!is_dir($outDir)) {
    fwrite(STDERR, "Backup failed: output directory does not exist: {$outDir}\n");
    exit(1);
}

$handle = fopen($outputFile, 'wb');
if ($handle === false) {
    fwrite(STDERR, "Backup failed: cannot open {$outputFile} for writing.\n");
    exit(1);
}

$write = static function (string $line) use ($handle): void {
    fwrite($handle, $line . "\n");
};

$write('-- WriteZone database backup');
$write('-- Generated: ' . gmdate('c'));
$write('-- Target: ' . MigrationTargetGuard::summariseTarget($target));
$write('-- This file is a portable schema+data dump for scripts/db/restore.php.');
$write('SET NAMES utf8mb4;');
$write('SET FOREIGN_KEY_CHECKS = 0;');
$write('');

$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: [];
if ($tables === []) {
    fwrite(STDERR, "Backup failed: the target database has no tables.\n");
    fclose($handle);
    exit(1);
}

$totalRows = 0;
foreach ($tables as $table) {
    $table = (string) $table;
    $safeTable = '`' . str_replace('`', '``', $table) . '`';

    $createRow = $pdo->query('SHOW CREATE TABLE ' . $safeTable)->fetch(PDO::FETCH_NUM) ?: [];
    $createSql = (string) ($createRow[1] ?? '');
    if ($createSql === '') {
        fwrite(STDERR, "Backup failed: SHOW CREATE TABLE returned nothing for {$table}.\n");
        fclose($handle);
        exit(1);
    }
    $write('DROP TABLE IF EXISTS ' . $safeTable . ';');
    $write($createSql . ';');
    $write('');

    $columns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM ' . $safeTable)->fetchAll(PDO::FETCH_ASSOC) ?: [] as $col) {
        // Generated columns are computed by the engine and cannot be INSERTed
        // (MySQL error 1906) — they are skipped, and the restore recomputes
        // them from the stored columns they derive from.
        if (stripos((string) ($col['Extra'] ?? ''), 'GENERATED') !== false) {
            continue;
        }
        $columns[] = '`' . str_replace('`', '``', (string) $col['Field']) . '`';
    }
    $columnList = implode(', ', $columns);

    $stmt = $pdo->query('SELECT ' . $columnList . ' FROM ' . $safeTable);
    $rows = 0;
    $batch = [];
    while ($stmt !== false && ($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
        $cells = array_map(static fn ($v): string => $v === null ? 'NULL' : $pdo->quote((string) $v), $row);
        $batch[] = '(' . implode(', ', $cells) . ')';
        $rows++;
        if (count($batch) >= 200) {
            $write('INSERT INTO ' . $safeTable . ' (' . $columnList . ') VALUES');
            $write(implode(",\n", $batch) . ';');
            $batch = [];
        }
    }
    if ($batch !== []) {
        $write('INSERT INTO ' . $safeTable . ' (' . $columnList . ') VALUES');
        $write(implode(",\n", $batch) . ';');
    }
    if ($rows > 0) {
        $write('');
    }
    $totalRows += $rows;
}

$write('SET FOREIGN_KEY_CHECKS = 1;');
$write('-- End of backup: ' . count($tables) . ' tables, ' . $totalRows . ' rows.');
fclose($handle);

echo json_encode([
    'backup' => $outputFile,
    'target' => MigrationTargetGuard::summariseTarget($target),
    'tables' => count($tables),
    'rows' => $totalRows,
    'bytes' => (int) (filesize($outputFile) ?: 0),
]), "\n";
exit(0);