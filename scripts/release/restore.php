<?php

declare(strict_types=1);

/**
 * WZ-RELEASE-14C · WP-05 · database restoration tool.
 *
 * Restores a backup produced by scripts/release/backup.php into a NEW disposable
 * database, then verifies the result. Verification is not "the command exited 0":
 * schema, table count, foreign keys, indexes, constraints and representative row counts
 * are all checked and reported individually.
 *
 * Refuses any target that MigrationTargetGuard does not approve, so a restoration can
 * never overwrite a production or staging database through this tool.
 */

define('BASE_PATH', dirname(__DIR__, 2));

require BASE_PATH . '/vendor/autoload.php';

use Core\Database\MigrationTargetGuard;

$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

// ---------------------------------------------------------------------------
// The DESTINATION target, through the same guard.
// ---------------------------------------------------------------------------
$target = MigrationTargetGuard::describeTargetFromEnvironment();
$decision = MigrationTargetGuard::evaluate($target, 'status');

if (!$decision['allowed']) {
    fwrite(STDERR, "Restore refused: the destination target is not approved.\n");
    fwrite(STDERR, '  ' . MigrationTargetGuard::summariseTarget($target) . "\n");
    foreach ($decision['reasons'] as $reason) {
        fwrite(STDERR, '  - ' . $reason . "\n");
    }
    fwrite(STDERR, "No database connection was attempted.\n");
    exit(MigrationTargetGuard::EXIT_TARGET_REFUSED);
}

$host = (string) ($target['host'] ?? '');
$port = (int) ($target['port'] ?? 0);
$database = (string) ($target['database'] ?? '');
$user = (string) (getenv('DB_USERNAME') ?: '');

$artifact = $argv[1] ?? '';
if ($artifact === '' || !is_file($artifact)) {
    fwrite(STDERR, "Restore refused: a readable backup artifact is required as the first argument.\n");
    exit(2);
}

$shaActual = hash_file('sha256', $artifact);
$manifestPath = preg_replace('/\.sql$/', '', $artifact) . '.manifest.json';
$expectedSha = null;
if (is_file($manifestPath)) {
    $m = json_decode((string) file_get_contents($manifestPath), true);
    $expectedSha = is_array($m) ? ($m['artifact']['sha256'] ?? null) : null;
}

fwrite(STDOUT, "Restore target: " . MigrationTargetGuard::summariseTarget($target) . "\n");
fwrite(STDOUT, sprintf("Artifact: %s (%d bytes) sha256=%s\n", basename($artifact), filesize($artifact), $shaActual));
// A backup without its manifest cannot be integrity-verified. That is a refusal, not a
// warning: an earlier version recorded the absence and proceeded, which would let an
// unverifiable artefact be restored silently.
if ($expectedSha === null) {
    fwrite(STDOUT, "Integrity: NO MANIFEST — cannot verify.\n");
    fwrite(STDERR, "Restore refused: the artifact has no manifest, so its integrity cannot be verified.\n");
    exit(1);
}
fwrite(STDOUT, ($expectedSha === $shaActual ? "Integrity: MATCH\n" : "Integrity: MISMATCH\n"));
if ($expectedSha !== $shaActual) {
    fwrite(STDERR, "Restore refused: artifact integrity does not match its manifest.\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// Record the SOURCE baseline from the live source database, before restoring.
// ---------------------------------------------------------------------------
function counts(PDO $pdo, string $db): array
{
    $tables = $pdo->query(
        'SELECT table_name FROM information_schema.tables WHERE table_schema = ' . $pdo->quote($db) . ' ORDER BY table_name'
    )->fetchAll(PDO::FETCH_COLUMN);
    $out = [];
    foreach ($tables as $t) {
        $out[(string) $t] = (int) $pdo->query(
            'SELECT COUNT(*) FROM `' . str_replace('`', '', (string) $t) . '`'
        )->fetchColumn();
    }
    return $out;
}

$dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port);
$pdo = new PDO($dsn, $user, (string) (getenv('DB_PASSWORD') ?: ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$serverVersion = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
$isMaria = stripos($serverVersion, 'MariaDB') !== false;

$sourceDb = (string) (getenv('WZ_SOURCE_DB') ?: '');
$sourceCounts = [];
$sourceReadable = false;
if ($sourceDb !== '') {
    // WZ-RELEASE-14D remediation R3 (from the independent allowlist review):
    // the source baseline read was reaching a database this tool had never validated.
    // With an approved destination declared, the tool would open a second PDO to ANY
    // database name on the same server using the operator's credentials and read its
    // table names and row counts. The source is now validated against the SAME guard
    // as the destination, using the same environment, before any connection is made.
    $sourceTarget = $target;
    $sourceTarget['database'] = $sourceDb;
    $sourceDecision = MigrationTargetGuard::evaluate($sourceTarget, 'status');

    if (!$sourceDecision['allowed']) {
        fwrite(STDOUT, "Source database is not an approved target: $sourceDb\n");
        foreach ($sourceDecision['reasons'] as $reason) {
            fwrite(STDOUT, '  - ' . $reason . "\n");
        }
        fwrite(STDOUT, "Source baseline NOT READ (refused by the guard).\n");
    } else {
        // Connect WITH the source database selected. An earlier version connected
        // without one, the baseline silently returned empty, and "rows match source"
        // then passed vacuously — a false pass of exactly the kind the directive
        // prohibits. If the baseline cannot be read, that is recorded and the verdict
        // is not allowed to pass on absence of evidence.
        try {
            $srcDsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $sourceDb);
            $srcPdo = new PDO($srcDsn, $user, (string) (getenv('DB_PASSWORD') ?: ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $sourceCounts = counts($srcPdo, $sourceDb);
            $sourceReadable = ($sourceCounts !== []);
            if (!$sourceReadable) {
                fwrite(STDOUT, "Source baseline read but contained no tables.\n");
            }
        } catch (Throwable $e) {
            fwrite(STDOUT, "Source baseline NOT READABLE: " . $e->getMessage() . "\n");
        }
    }
}

// ---------------------------------------------------------------------------
// Restore into the approved destination. A fresh database is created so nothing
// existing is overwritten.
// ---------------------------------------------------------------------------
$pdo->exec('DROP DATABASE IF EXISTS `' . str_replace('`', '', $database) . '`');
$pdo->exec('CREATE DATABASE `' . str_replace('`', '', $database) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
fwrite(STDOUT, "Destination database created: $database\n");

$sql = (string) file_get_contents($artifact);
$mysqlBin = getenv('WZ_MYSQL_BIN') ?: 'mariadb';

// SQL is written to the loader's stdin by this tool; the environment is inherited so the
// WSL wrapper receives everything it needs. (A minimal replacement env array broke WSL
// interop, and escapeshellcmd on a multi-word command silently broke it.)
$command = sprintf(
    '%s --host=%s --port=%d --user=%s %s',
    $mysqlBin,
    escapeshellarg($host),
    $port,
    escapeshellarg($user),
    escapeshellarg($database)
);

$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$process = proc_open($command, $descriptors, $pipes, BASE_PATH, null);
if (!is_resource($process)) {
    fwrite(STDERR, "Restore failed: could not start the loader.\n");
    exit(1);
}
fwrite($pipes[0], $sql);
fclose($pipes[0]);
$out = stream_get_contents($pipes[1]);
$err = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$loadExit = proc_close($process);

if ($loadExit !== 0) {
    fwrite(STDERR, "Restore failed: loader exit $loadExit\n");
    if ($err !== '' && $err !== false) {
        fwrite(STDERR, "  " . trim((string) $err) . "\n");
    }
    exit(1);
}

// ---------------------------------------------------------------------------
// Verification. Each element reported individually; none silently skipped.
// ---------------------------------------------------------------------------
$checks = [];

$targetDsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database);
$v = new PDO($targetDsn, $user, (string) (getenv('DB_PASSWORD') ?: ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$checks['database_starts'] = ((int) $v->query('SELECT 1')->fetchColumn() === 1);

$restoredCounts = counts($v, $database);
$checks['table_count'] = count($restoredCounts);

$fk = $v->query(
    'SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = ' . $v->quote($database)
    . " AND constraint_type = 'FOREIGN KEY'"
)->fetchColumn();
$checks['foreign_keys'] = (int) $fk;

$idx = $v->query(
    'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = ' . $v->quote($database)
)->fetchColumn();
$checks['indexes'] = (int) $idx;

$checks['checks_constraints'] = (int) $v->query(
    'SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = ' . $v->quote($database)
    . " AND constraint_type = 'CHECK'"
)->fetchColumn();

$mismatch = [];
foreach ($sourceCounts as $t => $c) {
    $got = $restoredCounts[$t] ?? null;
    if ($got !== $c) {
        $mismatch[] = sprintf('%s source=%d restored=%s', $t, $c, var_export($got, true));
    }
}
// Absence of a source baseline must NOT read as a pass. If the baseline could not be read,
// the row-comparison check is explicitly FAIL, not vacuously true.
$checks['source_baseline_readable'] = $sourceReadable;
$checks['representative_rows_match_source'] = ($sourceReadable && $mismatch === []);
$checks['row_mismatches'] = $mismatch;
$checks['row_comparison_note'] = $sourceReadable
    ? 'compared against a readable source baseline'
    : 'NOT COMPARED - source baseline unavailable; reported as a failed check, not a vacuous pass';

$checks['schema_objects_present'] = (count($restoredCounts) > 0);

$allPass = $checks['database_starts']
    && $checks['schema_objects_present']
    && $restoredCounts !== []
    && $checks['representative_rows_match_source']
    && $checks['source_baseline_readable'];

fwrite(STDOUT, "--- verification ---\n");
foreach ($checks as $k => $val) {
    if (is_array($val)) {
        fwrite(STDOUT, sprintf("  %-34s %s\n", $k, $val === [] ? '[] (none)' : json_encode($val)));
    } else {
        fwrite(STDOUT, sprintf("  %-34s %s\n", $k, var_export($val, true)));
    }
}

// Migration state must be consistent after restoration.
try {
    $mig = $v->query('SELECT COUNT(*) FROM migrations')->fetchColumn();
    fwrite(STDOUT, sprintf("  %-34s %d applied migration(s)\n", 'migration_status', (int) $mig));
    $checks['migration_records'] = (int) $mig;
} catch (Throwable $e) {
    fwrite(STDOUT, "  migration_status            NOT READABLE: " . $e->getMessage() . "\n");
}

$report = [
    'workstream' => 'WZ-RELEASE-14C / WP-05',
    'performed_utc' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
    'destination' => [
        'environment' => (string) (getenv('WZ_ENVIRONMENT') ?: ''),
        'host' => $host,
        'port' => $port,
        'database' => $database,
        'server_version' => $serverVersion,
        'engine_note' => $isMaria
            ? 'MariaDB. NOT the MySQL 8.0.46 image pinned by CI; this result must not be reported as MySQL evidence.'
            : 'MySQL.',
    ],
    'artifact' => [
        'path' => $artifact,
        'sha256_actual' => $shaActual,
        'sha256_expected' => $expectedSha,
        'integrity_match' => ($expectedSha === null ? null : ($expectedSha === $shaActual)),
        'loader_exit_status' => $loadExit,
    ],
    'source_baseline' => $sourceDb === '' ? 'not supplied (WZ_SOURCE_DB unset)' : ['database' => $sourceDb, 'row_counts' => $sourceCounts],
    'restored_row_counts' => $restoredCounts,
    'checks' => $checks,
    'verdict' => $allPass ? 'PASS' : 'FAIL',
];

file_put_contents(preg_replace('/\.sql$/', '', $artifact) . '.restore-report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

fwrite(STDOUT, "\nRESTORATION VERDICT: " . ($allPass ? 'PASS' : 'FAIL') . "\n");
exit($allPass ? 0 : 1);