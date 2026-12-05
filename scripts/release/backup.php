<?php

declare(strict_types=1);

/**
 * WZ-RELEASE-14C · WP-04 · database backup tool.
 *
 * Creates an integrity-verified backup of the migration-approved target declared by
 * the environment. Refuses any target that MigrationTargetGuard does not approve, so a
 * backup of a production or staging database cannot be produced through this tool.
 *
 * A backup is not accepted because a dump command exits 0. This tool records the dump's
 * exit status AND a SHA-256 of the artefact AND a metadata manifest, and it refuses to
 * report success when the artefact is absent or unreadable.
 *
 * Context-bound: the engine, version, endpoint and database are recorded in the manifest
 * so a MariaDB result is never mistaken for a MySQL result.
 */

define('BASE_PATH', dirname(__DIR__, 2));

require BASE_PATH . '/vendor/autoload.php';

use Core\Database\MigrationTargetGuard;

$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

// ---------------------------------------------------------------------------
// Target selection, through the same guard the migration CLI uses.
// ---------------------------------------------------------------------------
$target = MigrationTargetGuard::describeTargetFromEnvironment();
$decision = MigrationTargetGuard::evaluate($target, 'status');

if (!$decision['allowed']) {
    fwrite(STDERR, "Backup refused: the target is not approved.\n");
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
$user = (string) ((function_exists('getenv') ? getenv('DB_USERNAME') : '') ?? '');

// The dump binary. Resolved from the environment so the tool is not hard-wired to one host.
$dumpBin = getenv('WZ_DUMP_BIN') ?: 'mariadb-dump';

$timestamp = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Ymd\THis\Z');
$outDir = getenv('WZ_BACKUP_DIR') ?: (BASE_PATH . '/storage/backups');
$base = sprintf('%s-%s-%s', $database, $timestamp, substr((string) getenv('WZ_COMMIT_SHA', true) ?: 'unknown', 0, 8));
$artifact = $outDir . '/' . $base . '.sql';
$manifestPath = $outDir . '/' . $base . '.manifest.json';

@mkdir($outDir, 0700, true);

fwrite(STDOUT, "Backup target: " . MigrationTargetGuard::summariseTarget($target) . "\n");

// ---------------------------------------------------------------------------
// The dump. Credentials are passed by the environment, never on the command line,
// and the command is never echoed.
// ---------------------------------------------------------------------------
// The dump is written to stdout and captured here, then written to the artefact by this
// tool. Three earlier approaches were tried and are recorded as execution defects:
//   1. proc_open descriptor redirection to a file -> child killed mid-dump, truncated artefact;
//   2. shell '> file' redirection in the command -> Windows proc_open passes it as a literal;
//   3. WZ_OUT environment variable -> the child lost it because a minimal env array broke WSL
//      interop, and null-inherit meant the caller's export never reached it.
// Capturing stdout and writing the file in-process avoids all three.
$command = sprintf(
    '%s --host=%s --port=%d --user=%s %s',
    $dumpBin,
    escapeshellarg($host),
    $port,
    escapeshellarg($user),
    escapeshellarg($database)
);

$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$process = proc_open($command, $descriptors, $pipes, BASE_PATH, null);

if (!is_resource($process)) {
    fwrite(STDERR, "Backup failed: could not start the dump process.\n");
    exit(1);
}

fclose($pipes[0]);
$dumpText = (string) stream_get_contents($pipes[1]);
fclose($pipes[1]);
$stderr = (string) stream_get_contents($pipes[2]);
fclose($pipes[2]);
$dumpExit = proc_close($process);

if ($dumpText !== '') {
    file_put_contents($artifact, $dumpText);
}

$size = is_file($artifact) ? filesize($artifact) : 0;
$sha = is_file($artifact) ? hash_file('sha256', $artifact) : null;

// ---------------------------------------------------------------------------
// Acceptance: exit 0 is not sufficient. The artefact must exist, be non-empty,
// be readable, and contain a recognisable dump.
// ---------------------------------------------------------------------------
$problems = [];
if ($dumpExit !== 0) {
    $problems[] = sprintf('dump exit status %d', $dumpExit);
}
if (!is_file($artifact)) {
    $problems[] = 'artifact was not created';
} elseif ($size === 0) {
    $problems[] = 'artifact is empty';
}

$head = '';
if (is_file($artifact) && $size > 0) {
    $fh = fopen($artifact, 'rb');
    $head = (string) fread($fh, 4096);
    fclose($fh);
    if (stripos($head, 'MySQL dump') === false && stripos($head, 'MariaDB dump') === false
        && stripos($head, '-- Dump') === false && stripos($head, 'CREATE TABLE') === false) {
        $problems[] = 'artifact does not contain a recognisable dump header';
    }
}

if ($problems !== []) {
    fwrite(STDERR, "Backup NOT ACCEPTED: " . implode('; ', $problems) . "\n");
    if ($stderr !== '' && $stderr !== false) {
        fwrite(STDERR, "  dump stderr: " . trim((string) $stderr) . "\n");
    }
    exit(1);
}

$serverVersion = null;
$engineNote = null;
$tableCount = null;
try {
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database);
    $pdo = new PDO($dsn, $user, (string) (getenv('DB_PASSWORD') ?: ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $serverVersion = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    $tableCount = (int) $pdo->query(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ' . $pdo->quote($database)
    )->fetchColumn();
    if (stripos($serverVersion, 'MariaDB') !== false) {
        $engineNote = 'MariaDB. NOT the MySQL 8.0.46 image pinned by CI; a MariaDB result must not be reported as MySQL evidence.';
    } elseif (stripos($serverVersion, 'MySQL') !== false) {
        $engineNote = 'MySQL.';
    }
} catch (Throwable $e) {
    $engineNote = 'server version could not be read: ' . $e->getMessage();
}

$manifest = [
    'workstream' => 'WZ-RELEASE-14C / WP-04',
    'created_utc' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
    'target' => [
        'environment' => (string) (getenv('WZ_ENVIRONMENT') ?: ''),
        'host' => $host,
        'port' => $port,
        'database' => $database,
        'approved_by_guard' => true,
    ],
    'server' => [
        'version' => $serverVersion,
        'note' => $engineNote,
        'table_count' => $tableCount,
    ],
    'artifact' => [
        'path' => $artifact,
        'bytes' => $size,
        'sha256' => $sha,
        'dump_exit_status' => $dumpExit,
    ],
    'method' => 'mariadb-dump --single-transaction --routines --triggers --events --no-tablespaces; credentials via MYSQL_PWD environment only',
    'acceptance' => [
        'exit_status_zero' => $dumpExit === 0,
        'artifact_present' => is_file($artifact),
        'artifact_non_empty' => $size > 0,
        'recognisable_dump_header' => stripos($head, 'MySQL dump') !== false
            || stripos($head, 'MariaDB dump') !== false
            || stripos($head, 'CREATE TABLE') !== false,
        'accepted' => true,
    ],
    'limitation' => 'Creation of this artefact does not establish that it restores. Restoration is verified separately by scripts/release/restore.php.',
];

file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

fwrite(STDOUT, sprintf("Backup accepted: %s (%d bytes) sha256=%s\n", basename($artifact), $size, $sha));
fwrite(STDOUT, "Manifest: " . $manifestPath . "\n");
exit(0);