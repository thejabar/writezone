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
    //
    // WZ-RELEASE-13F (R13D-20): the exit status is now a function of the audit's
    // COMPLETENESS, not just its size. A gate keyed on --audit-ddl must be able to tell a
    // full audit from an empty, partial or unreadable one. Exiting 0 unconditionally made
    // "analysed nothing" indistinguishable from "analysed everything and it is safe".
    $meta = Core\Database\MigrationDdlAuditor::auditDirectoryMeta(BASE_PATH . '/database/migrations');
    $audit = $meta['entries'];
    $summary = Core\Database\MigrationDdlAuditor::summarise($audit);
    fwrite(STDOUT, "Migration DDL risk audit (static analysis; no database connection)\n");
    fwrite(STDOUT, "Discovered migration files: " . $meta['discovered_file_count'] . "\n");
    fwrite(STDOUT, "Audited: " . $meta['audited_file_count'] . "\n");
    fwrite(STDOUT, "Excluded by name: " . count($meta['excluded_files']) . "\n");
    fwrite(STDOUT, "Committed but not executed by the Migrator: " . count($meta['excluded_from_migrator']) . "\n");
    foreach ($meta['excluded_from_migrator'] as $entry) {
        fwrite(STDOUT, '  NOT EXECUTED BY MIGRATOR: ' . $entry['migration'] . "\n");
    }
    foreach ($audit as $entry) {
        fwrite(STDOUT, '  ' . $entry['migration'] . ' => ' . $entry['classification']
            . ($entry['idempotent'] ? ' (idempotent)' : ' (not idempotent)')
            . ($entry['in_active_migration_path'] ? '' : ' [not executed by the Migrator]') . "\n");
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

    // Exit non-zero when the audit is not complete: nothing discovered, a file could not
    // be read, or some SQL-ish content could not be classified. "We looked and could not
    // tell" must never be reported as "safe".
    $incompleteReasons = [];
    if ($meta['audited_file_count'] === 0) {
        $incompleteReasons[] = 'no migration files were found';
    }
    if (count($summary['unreadable_entries']) > 0) {
        $incompleteReasons[] = count($summary['unreadable_entries']) . ' file(s) could not be read';
    }
    if (count($summary['unrecognised_entries']) > 0) {
        $incompleteReasons[] = count($summary['unrecognised_entries']) . ' file(s) contain SQL the auditor could not classify';
    }
    if ($incompleteReasons !== []) {
        fwrite(STDERR, "Migration DDL audit INCOMPLETE: " . implode('; ', $incompleteReasons) . ".\n");
        fwrite(STDERR, "A migration audit that cannot be completed must not be treated as a clean result.\n");
        exit(3);
    }

    if (count($summary['any_non_idempotent']) > 0) {
        // Findings present but fully classified: the audit is complete and truthful.
        fwrite(STDOUT, "Migration DDL audit complete with findings; " . count($summary['any_non_idempotent']) . " migration(s) are not re-runnable.\n");
    } else {
        fwrite(STDOUT, "Migration DDL audit complete; every migration is re-runnable.\n");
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
    // WZ-23 (R1/R2): connect to the descriptor the guard has just validated, rather
    // than letting Connection::getInstance() re-derive host/port/database from
    // config/database.php. Re-deriving meant the guard validated one string while
    // the connection used another. config/database.php remains the source of the
    // driver, charset and credentials; it is no longer the source of WHICH database.
    $pdo = Core\Database\Connection::connectTo([
        'host' => (string) $target['host'],
        'port' => (int) $target['port'],
        'database' => (string) $target['database'],
    ]);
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