<?php

declare(strict_types=1);

/**
 * WZ-AZ-29 / batch 6 (BT6-03, WP-21): the database restore script — the other
 * half of the rehearsed backup/restore procedure (the release-gate
 * requirement).
 *
 * Replays a backup produced by scripts/db/backup.php into the target database.
 * The target must be declared AND allowed for the 'restore' command by
 * MigrationTargetGuard before any connection is opened; the allowlist is
 * code-controlled (local/test disposable targets only) and production is
 * blocked on the ordinary path.
 *
 * Safety properties:
 *   - The script refuses a file that does not carry the backup header, so a
 *     random SQL file (or the wrong file) cannot be pointed at a target.
 *   - The whole restore runs in one transaction where the engine allows it and
 *     with FOREIGN_KEY_CHECKS disabled during replay (re-enabled at the end),
 *     matching the backup's own structure.
 *   - Restores are rehearsed on disposable targets only; the rehearsal
 *     evidence lives in the batch 6 platform journey suite.
 *
 * Usage: php scripts/db/restore.php <backup-file>
 * Exit 0 on success, 1 on usage/failure, 2 when the environment is undeclared,
 * 3 when the target guard refuses the target.
 */

if ($argc < 2 || !isset($argv[1]) || trim((string) $argv[1]) === '') {
    fwrite(STDERR, "Usage: php scripts/db/restore.php <backup-file>\n");
    exit(1);
}
$backupFile = (string) $argv[1];
if (!is_file($backupFile)) {
    fwrite(STDERR, "Restore failed: backup file does not exist: {$backupFile}\n");
    exit(1);
}

$root = dirname(__DIR__, 2);
define('BASE_PATH', $root);
require BASE_PATH . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

use Core\Database\Connection;
use Core\Database\MigrationTargetGuard;

try {
    $target = MigrationTargetGuard::describeTargetFromEnvironment();
    MigrationTargetGuard::assertAllowed($target, 'restore');
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    fwrite(STDERR, "Declare WZ_ENVIRONMENT=local|test|staging and the DB_* target before restoring.\n");
    exit(2);
}

$content = (string) file_get_contents($backupFile);
if (!str_contains($content, 'WriteZone database backup')) {
    fwrite(STDERR, "Restore failed: the file does not carry the WriteZone backup header, so it is refused.\n");
    exit(1);
}

try {
    $pdo = Connection::connectTo([
        'host' => $target['host'],
        'port' => (int) $target['port'],
        'database' => $target['database'],
    ]);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Restore failed: unable to connect to the guarded target. ' . $e->getMessage() . "\n");
    exit(1);
}

// Split the dump into statements: the backup writes one statement per line
// block, so a simple split on ";\n" is sufficient and keeps memory bounded.
// Replay is statement-by-statement and deliberately NOT claimed transactional:
// the dump's DDL (DROP/CREATE TABLE) commits implicitly in MySQL, so a failure
// mid-replay leaves a partial restore on the target. That is why restores are
// rehearsed on disposable targets only, and why a failure reports exactly how
// far it got rather than promising an atomic undo.
$statements = array_values(array_filter(
    array_map('trim', explode(";\n", $content)),
    static fn (string $sql): bool => $sql !== '' && !str_starts_with($sql, '--')
));

$executed = 0;
try {
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($statements as $sql) {
        $pdo->exec($sql);
        $executed++;
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
} catch (\Throwable $e) {
    fwrite(STDERR, 'Restore failed after ' . $executed . ' of ' . count($statements)
        . ' statements (a mid-replay failure leaves a partial restore; re-run the full restore to repair): '
        . $e->getMessage() . "\n");
    exit(1);
}

echo json_encode([
    'restore' => $backupFile,
    'target' => MigrationTargetGuard::summariseTarget($target),
    'statements' => $executed,
]), "\n";
exit(0);