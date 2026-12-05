<?php

declare(strict_types=1);

/*
 * WriteZone governed migration entry point.
 *
 * WZ-RELEASE-13B: the target is validated *before* any database connection is
 * constructed. A refused target exits without connecting, so a wrong-target
 * migration cannot even begin. Passwords are never read into the descriptor and
 * never printed.
 *
 * Exit codes:
 *   0  command completed
 *   1  migration failure
 *   2  usage error
 *   3  target validation refused (see Core\Database\MigrationTargetGuard)
 */

define('BASE_PATH', __DIR__);

require BASE_PATH . '/vendor/autoload.php';

use Core\Database\MigrationTargetGuard;

$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
try {
    // safeLoad: a missing .env is not an exception here. The target guard then
    // fails closed because the environment and target are undeclared.
    $dotenv->safeLoad();
} catch (Throwable $e) {
    fwrite(STDERR, "WARNING: unable to load .env (" . $e->getMessage() . ").\n");
}

$argvLocal = $_SERVER['argv'] ?? [];
$command = is_array($argvLocal) && isset($argvLocal[1]) ? (string) $argvLocal[1] : 'status';

if (in_array($command, ['--help', '-h', 'help'], true)) {
    fwrite(STDOUT, "Usage: php migrate.php [status|baseline|migrate]\n");
    fwrite(STDOUT, "       php migrate.php --print-target\n");
    fwrite(STDOUT, "       php migrate.php --audit-ddl\n");
    fwrite(STDOUT, "\n");
    fwrite(STDOUT, "Target selection is validated before connecting. Declare WZ_ENVIRONMENT\n");
    fwrite(STDOUT, "(local|test|staging|production) and DB_HOST/DB_PORT/DB_DATABASE. Production\n");
    fwrite(STDOUT, "migration is blocked on this command path and requires a separate, explicit\n");
    fwrite(STDOUT, "deployment approval.\n");
    exit(0);
}

$printTargetOnly = in_array($command, ['--print-target', 'print-target'], true);
$auditDdlOnly = in_array($command, ['--audit-ddl', 'audit-ddl'], true);

if ($auditDdlOnly) {
    // Static analysis only: no target validation, no database connection.
    $audit = Core\Database\MigrationDdlAuditor::auditDirectory(BASE_PATH . '/database/migrations');
    $summary = Core\Database\MigrationDdlAuditor::summarise($audit);
    fwrite(STDOUT, "Migration DDL risk audit (static analysis; no database connection)\n");
    fwrite(STDOUT, "Migrations analysed: " . $summary['migration_count'] . "\n");
    foreach ($audit as $entry) {
        fwrite(STDOUT, '  ' . $entry['migration'] . ' => ' . $entry['classification']
            . ($entry['idempotent'] ? ' (idempotent)' : ' (not idempotent)') . "\n");
        foreach ($entry['alters'] as $statement) {
            fwrite(STDOUT, '      ALTER: ' . $statement . "\n");
        }
        foreach ($entry['drops'] as $statement) {
            fwrite(STDOUT, '      DROP: ' . $statement . "\n");
        }
    }
    foreach ($summary['any_non_idempotent'] as $entry) {
        fwrite(STDOUT, '  WARNING: ' . $entry['migration'] . ' is not re-runnable; a partial failure needs manual reconciliation.' . "\n");
    }
    exit(0);
}

if (!$printTargetOnly && !in_array($command, MigrationTargetGuard::COMMANDS, true)) {
    fwrite(
        STDERR,
        "Usage: php migrate.php [status|baseline|migrate] or php migrate.php --print-target\n"
    );
    exit(2);
}

/*
 * ---------------------------------------------------------------------------
 * Target validation. This happens before Core\Database\Connection is touched.
 * ---------------------------------------------------------------------------
 */
$target = MigrationTargetGuard::describeTargetFromEnvironment();
$decision = MigrationTargetGuard::evaluate($target, $printTargetOnly ? 'status' : $command);

if (!$decision['allowed']) {
    fwrite(STDERR, "WriteZone migration target validation FAILED.\n");
    fwrite(STDERR, '  ' . MigrationTargetGuard::summariseTarget($target) . "\n");
    foreach ($decision['reasons'] as $reason) {
        fwrite(STDERR, '  - ' . $reason . "\n");
    }
    fwrite(STDERR, "No database connection was attempted.\n");
    fwrite(STDERR, "Production migration requires a separate, explicit deployment approval and a verified production release procedure.\n");
    exit(MigrationTargetGuard::EXIT_TARGET_REFUSED);
}

fwrite(STDOUT, "WriteZone migration target: " . MigrationTargetGuard::summariseTarget($target) . "\n");

if ($printTargetOnly) {
    $files = glob(BASE_PATH . '/database/migrations/*.php') ?: [];
    sort($files, SORT_STRING);
    $names = [];
    foreach ($files as $file) {
        $name = pathinfo($file, PATHINFO_FILENAME);
        if ($name === 'MigrationInterface') {
            continue;
        }
        $names[] = $name;
    }
    fwrite(STDOUT, "Migration files present (" . count($names) . "):\n");
    foreach ($names as $name) {
        fwrite(STDOUT, '  ' . $name . "\n");
    }
    fwrite(STDOUT, "Target validation: PASS. No database connection was made.\n");
    exit(0);
}

try {
    $pdo = Core\Database\Connection::getInstance();
} catch (Throwable $e) {
    // A connection failure is an operational failure, not an unhandled fatal.
    fwrite(STDERR, "Migration error: unable to connect to the approved target. " . MigrationTargetGuard::summariseTarget($target) . PHP_EOL);
    fwrite(STDERR, "No schema change was attempted." . PHP_EOL);
    exit(1);
}

$migrator = new Core\Database\Migrator($pdo);

try {
    match ($command) {
        'status' => $migrator->status(),
        'baseline' => $migrator->baseline(),
        'migrate' => $migrator->migrate(),
    };
} catch (Throwable $e) {
    fwrite(
        STDERR,
        "Migration error: " . $e->getMessage() . PHP_EOL
    );
    exit(1);
}