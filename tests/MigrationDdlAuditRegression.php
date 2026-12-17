<?php

declare(strict_types=1);

/**
 * WZ-RELEASE-13B: static DDL risk audit coverage.
 *
 * Exercises core/Database/MigrationDdlAuditor.php against the real migration
 * directory plus synthetic fixtures. No database connection, no execution, no
 * writes outside the per-run temporary directory.
 *
 * Exit codes follow the repository regression convention.
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);

// WZ-RELEASE-13F (R13D-37): the Composer autoloader is a hard environmental prerequisite.
// A missing vendor/ directory must be BLOCKED (exit 2), not an unhandled fatal (255/FAIL).
try {
    require $root . '/vendor/autoload.php';
} catch (Throwable $e) {
    fwrite(STDERR, 'Harness blocked: unable to load vendor/autoload.php - is Composer installed?' . PHP_EOL);
    exit(2);
}

use Core\Database\MigrationDdlAuditor;

$results = [];
$runDir = null;

function record(string $id, string $scenario, bool $pass, array $detail): void
{
    global $results;
    $results[] = [
        'test_id' => $id,
        'scenario' => $scenario,
        'status' => $pass ? 'PASS' : 'FAIL',
        'detail' => $detail,
    ];
    echo '[' . ($pass ? 'PASS' : 'FAIL') . '] ' . $id . ' ' . $scenario . PHP_EOL;

    // WZ-23: a failing assertion must state WHY. The payload each case builds was
    // discarded on failure, so DDL-14 reported a bare "[FAIL]" on the Linux runner
    // with no indication of which arm failed or what the auditor actually returned.
    if ($pass) {
        return;
    }
    foreach ($detail as $key => $value) {
        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_SLASHES);
        } elseif (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        } elseif ($value === null) {
            $value = 'null';
        }
        $value = (string) $value;
        if (strlen($value) > 800) {
            $value = substr($value, 0, 800) . '...[' . strlen($value) . ' bytes total]';
        }
        echo '      ' . $key . ': ' . $value . PHP_EOL;
    }
}

try {
    // ---- Real migration directory -------------------------------------
    $audit = MigrationDdlAuditor::auditDirectory($root . '/database/migrations');
    $names = array_map(static fn ($e) => (string) $e['migration'], $audit);

    // WZ-RELEASE-13F (R13D-39): the auditor's discovery is now RECURSIVE and reports every
    // committed migration file, including the three under database/migrations/legacy/ that
    // the Migrator does not execute. The pre-13F assertion pinned count === 3 and the exact
    // three active names, which enshrined the coverage blind spot rather than testing the
    // coverage claim. The scenario text is unchanged; only the expected value now matches it.
    // Order is the stable path sort discover() uses: root migration files first, then the
    // legacy/ subdirectory (because '2' sorts before 'l' in the path string).
    $expectNames = [
        '2026_09_22_000000_writezone_baseline',
        '2026_11_28_000001_rbac_foundation',
        '2026_11_29_000001_rbac_scope_uniqueness',
        '2026_12_12_000001_writ_publishing_workflow',
        '2026_12_13_000001_community_platform',
        '2026_12_13_000002_discussion_engine',
        '2026_12_13_000003_qa_engine',
        '2026_12_14_000001_domain_events',
        '2026_12_14_000002_notification_payload',
        '2026_12_14_000003_reactions',
        '2026_12_14_000004_knowledge_edges',
        '2026_12_14_000005_feature_switch_state',
        '2026_12_14_000006_reporting_moderation',
        '2026_12_14_000007_notification_preferences',
        '2026_12_14_000008_community_governance',
        '2026_12_16_000001_event_claim_support',
        // WZ-AZ-20 / WP-13: the account lifecycle migration. Same discipline as
        // the R13D-39 update above: the pin moves because the coverage claim
        // (every committed migration is audited) covers the new file too -
        // DDL-05 classifies it re-runnable-with-guard, like the rest.
        '2026_12_16_000002_account_lifecycle',
        // WZ-AZ-21 / WP-07: the taxonomy foundation (tags + tag lifecycle
        // audit), same discipline: the pin moves because the coverage claim
        // covers the new file; DDL-05 classifies it re-runnable like the rest.
        '2026_12_16_000003_taxonomy_foundation',
        // WZ-AZ-26 / WP-15: the profile completion migration (expertise +
        // interests), same discipline: the pin moves because the coverage claim
        // (every committed migration is audited) covers the new file too - the
        // guarded addColumn form classifies like the WP-13/WP-07 migrations.
        '2026_12_17_000001_profile_completion',
        '2025_01_01_000000_create_migrations_table',
        '2025_01_01_000001_create_users_table',
        '2025_01_01_000002_create_writs_table',
    ];
    $meta = MigrationDdlAuditor::auditDirectoryMeta($root . '/database/migrations');
    record('DDL-01', 'The auditor reports every committed migration file', $names === $expectNames
        && $meta['discovered_file_count'] === 23
        && $meta['audited_file_count'] === 22
        && count($meta['excluded_files']) === 1
        && $meta['excluded_files'][0]['reason'] === 'interface declaration, not a migration'
        && count($meta['excluded_from_migrator']) === 3, [
        'audited' => $names,
        'count' => count($audit),
        'discovered' => $meta['discovered_file_count'],
        'excluded_from_migrator' => array_map(static fn ($e) => $e['migration'], $meta['excluded_from_migrator']),
    ]);

    $baseline = null;
    $rbacFoundation = null;
    $scopeUniqueness = null;
    foreach ($audit as $entry) {
        if ($entry['migration'] === '2026_09_22_000000_writezone_baseline') { $baseline = $entry; }
        if ($entry['migration'] === '2026_11_28_000001_rbac_foundation') { $rbacFoundation = $entry; }
        if ($entry['migration'] === '2026_11_29_000001_rbac_scope_uniqueness') { $scopeUniqueness = $entry; }
    }

    record('DDL-02', 'The CREATE TABLE baseline is classified re-runnable', is_array($baseline)
        && $baseline['classification'] === 're-runnable'
        && $baseline['idempotent'] === true
        && $baseline['destructive'] === false
        && count($baseline['creates']) >= 8, [
        'classification' => $baseline['classification'] ?? null,
        'creates' => $baseline['creates'] ?? null,
        'idempotent' => $baseline['idempotent'] ?? null,
    ]);

    record('DDL-03', 'The RBAC foundation seed migration is idempotent (CREATE IF NOT EXISTS + INSERT IGNORE)', is_array($rbacFoundation)
        && ($rbacFoundation['classification'] === 're-runnable' || $rbacFoundation['classification'] === 'idempotent')
        && $rbacFoundation['idempotent'] === true
        && $rbacFoundation['destructive'] === false, [
        'classification' => $rbacFoundation['classification'] ?? null,
        'notes' => $rbacFoundation['notes'] ?? null,
    ]);

    record('DDL-04', 'The ALTER TABLE migration is re-runnable-with-caveat (DDL commits implicitly)', is_array($scopeUniqueness)
        && $scopeUniqueness['classification'] === 're-runnable-with-caveat'
        && count($scopeUniqueness['alters']) === 3
        && count($scopeUniqueness['drops']) >= 1, [
        'classification' => $scopeUniqueness['classification'] ?? null,
        'alters' => $scopeUniqueness['alters'] ?? null,
        'drops' => $scopeUniqueness['drops'] ?? null,
        'notes' => $scopeUniqueness['notes'] ?? null,
    ]);

    // WZ-RELEASE-13F: DDL-05's pre-13F conjunct `any_non_idempotent === []` encoded the old
    // taxonomy's blind spot. `any_non_idempotent` is now a conservative predicate over the
    // classification string, and `re-runnable-with-caveat` is correctly in it — a guarded
    // ALTER that is safe to re-run still leaves an implicit-commit window, which is exactly
    // the caveat DDL-04 names. The finding's actual intent is preserved and now testable:
    // no committed migration is destructive-unguarded, and none is classified destructive
    // or non-idempotent. The pre-13F text conflated the two.
    $sum = MigrationDdlAuditor::summarise($audit);
    record('DDL-05', 'No committed migration is destructive-unguarded, destructive or non-idempotent',
        ($sum['destructive_unguarded'] ?? []) === []
        && ($sum['by_classification']['destructive'] ?? 0) === 0
        && ($sum['by_classification']['non-idempotent'] ?? 0) === 0
        && ($sum['by_classification']['unrecognised'] ?? 0) === 0
        && ($sum['unreadable_entries'] ?? []) === []
        && count($sum['contains_destructive_ddl']) === 1
        // WZ-41: a second guarded-ALTER migration was added this cycle
        // (2026_12_14_000008_community_governance). WZ-AZ-15 adds a third
        // (2026_12_16_000001_event_claim_support - the durable-event claim
        // support, written in the auditable columnExists/indexExists guard
        // form so the auditor correlates every ALTER with its guard). The
        // count is a position-dependent pin, and moving it is the honest
        // update - the assertion that matters is above it: none is
        // destructive-unguarded, destructive, non-idempotent, unrecognised
        // or unreadable.
        && count($sum['any_non_idempotent']) === 3, [
        'summary' => $sum,
    ]);

    // ---- Synthetic fixtures --------------------------------------------
    $runDir = sys_get_temp_dir() . '/wz-ddl-audit-' . bin2hex(random_bytes(6));
    if (!@mkdir($runDir, 0700, true) && !is_dir($runDir)) {
        throw new RuntimeException('Unable to create the disposable audit directory.', 2);
    }

    $put = static function (string $name, string $body) use ($runDir): string {
        $path = $runDir . '/' . $name;
        file_put_contents($path, $body);
        return $path;
    };

    $guarded = $put('guarded_create.php', "<?php\n\$pdo->exec(\"CREATE TABLE IF NOT EXISTS t1 (id INT PRIMARY KEY)\");\n");
    $audited = MigrationDdlAuditor::auditFile($guarded);
    record('DDL-06', 'A guarded CREATE TABLE IF NOT EXISTS fixture is re-runnable', $audited['classification'] === 're-runnable' && $audited['idempotent'], [
        'classification' => $audited['classification'],
        'creates' => $audited['creates'],
    ]);

    $unguardedAlter = $put('unguarded_alter.php', "<?php\n\$pdo->exec(\"ALTER TABLE user_roles ADD COLUMN x INT\");\n");
    $audited = MigrationDdlAuditor::auditFile($unguardedAlter);
    record('DDL-07', 'An unguarded ALTER TABLE fixture is non-idempotent', $audited['classification'] === 'non-idempotent' && !$audited['idempotent'], [
        'classification' => $audited['classification'],
        'alters' => $audited['alters'],
    ]);

    // WZ-RELEASE-13F (R13D-38, design rule R1 + R2): DDL-08 was the circular fixture. Its guard
    // checked column 'c' while the DDL dropped index 'i' — semantically unrelated in three
    // independent ways (wrong object class, wrong polarity, and no correlation check existing
    // at all). The pre-13F auditor matched the literal token `columnExists` anywhere in the
    // file, so the fixture PASSED by satisfying the auditor's regex rather than by being
    // guarded. The expected value is now the truthful one, and the pair below discriminates:
    // a guard on the index itself must be trusted; a guard on an unrelated column must not.
    $wrongGuardAlter = $put('wrong_guard_alter.php', "<?php\nif (\$this->columnExists(\$pdo,'t','c')) { return; }\n\$pdo->exec(\"ALTER TABLE t DROP INDEX i\");\n");
    $rightGuardAlter = $put('right_guard_alter.php', "<?php\nif (\$this->indexExists(\$pdo,'t','i')) { return; }\n\$pdo->exec(\"ALTER TABLE t DROP INDEX i\");\n");
    $wrong = MigrationDdlAuditor::auditFile($wrongGuardAlter);
    $right = MigrationDdlAuditor::auditFile($rightGuardAlter);
    record('DDL-08', 'A guard on an unrelated object does NOT make an ALTER guarded', $wrong['classification'] === 'non-idempotent'
        && $wrong['idempotent'] === false, [
        'classification' => $wrong['classification'],
        'drops' => $wrong['drops'],
        'alters' => $wrong['alters'],
    ]);
    record('DDL-08b', 'The same ALTER with a guard on the SAME index IS guarded (discriminator pair)', $right['classification'] === 're-runnable-with-caveat'
        && $right['idempotent'] === true
        && $wrong['classification'] !== $right['classification'], [
        'wrong_guard_classification' => $wrong['classification'],
        'right_guard_classification' => $right['classification'],
    ]);

    $unguardedDrop = $put('unguarded_drop.php', "<?php\n\$pdo->exec(\"DROP TABLE writs\");\n");
    $audited = MigrationDdlAuditor::auditFile($unguardedDrop);
    record('DDL-09', 'An unguarded DROP TABLE fixture is destructive', $audited['classification'] === 'destructive' && $audited['destructive'] && !$audited['idempotent'], [
        'classification' => $audited['classification'],
        'drops' => $audited['drops'],
    ]);

    $seedOnly = $put('seed_only.php', "<?php\n\$pdo->prepare(\"INSERT IGNORE INTO roles (slug) VALUES (:s)\")->execute([]);\n");
    $audited = MigrationDdlAuditor::auditFile($seedOnly);
    // WZ-RELEASE-13F: the honest bucket for INSERT IGNORE is seed-idempotent, NOT the
    // unqualified 'idempotent'. The auditor is schema-blind and cannot verify that the
    // target table has the unique key that makes IGNORE safe, so an unqualified "idempotent"
    // would be an assertion the tool cannot support. The caveat is carried in the note.
    record('DDL-10', 'A seed-only migration fixture is idempotent', in_array($audited['classification'], ['seed-idempotent', 'idempotent'], true)
        && $audited['idempotent'] === true, [
        'classification' => $audited['classification'],
        'notes' => $audited['notes'],
    ]);

    $empty = $put('empty.php', "<?php\n// nothing\n");
    $audited = MigrationDdlAuditor::auditFile($empty);
    record('DDL-11', 'An empty migration fixture does not crash the auditor', is_array($audited) && $audited['migration'] === 'empty', [
        'classification' => $audited['classification'],
        'statements' => $audited['statements'],
    ]);

    // WZ-RELEASE-13F: the synthetic set gained a fixture (the DDL-08b discriminator pair), so
    // the count is 7. The classification mix is re-derived from the now-correct behaviour:
    // guarded_create -> re-runnable; unguarded_alter -> non-idempotent; wrong_guard_alter
    // -> non-idempotent; right_guard_alter -> re-runnable-with-caveat; unguarded_drop ->
    // destructive; seed_only -> seed-idempotent; the comment-only "empty" fixture -> no-ddl
    // (it is NOT 0 bytes, so 'empty' is the wrong bucket for it — see DDL-13).
    $mixed = MigrationDdlAuditor::auditDirectory($runDir);
    $mixedSum = MigrationDdlAuditor::summarise($mixed);
    record('DDL-12', 'auditDirectory classifies the synthetic set and reports a mixed summary', count($mixed) === 7
        && ($mixedSum['by_classification']['destructive'] ?? 0) === 1
        && ($mixedSum['by_classification']['non-idempotent'] ?? 0) === 2
        && ($mixedSum['by_classification']['re-runnable'] ?? 0) === 1
        && ($mixedSum['by_classification']['re-runnable-with-caveat'] ?? 0) === 1
        && ($mixedSum['by_classification']['seed-idempotent'] ?? 0) === 1
        && ($mixedSum['by_classification']['no-ddl'] ?? 0) === 1, [
        'names' => array_map(static fn ($e) => (string) $e['migration'], $mixed),
        'summary' => $mixedSum,
    ]);

    // WZ-RELEASE-13F (R13D-35, design criterion B.1c): the three read states must be
    // distinct. The pre-13F code cast a failed read and a 0-byte file to the same '' and
    // reported both as 'unreadable', which for a safety audit is the wrong direction: an
    // unreadable migration must be flagged, an intentionally empty one must not be called
    // unreadable.
    //
    // WZ-23: the read-failure FIXTURE was platform-dependent, which is why DDL-14 passed
    // on Windows and failed on the Linux CI runner. auditFile() decides with
    // `$readFailed = @file_get_contents($file) === false`, and a DIRECTORY path does not
    // produce false everywhere. Measured under Linux PHP on this repository:
    //     directory, mode 0700 -> ''      read_failed = false -> classified 'empty'
    //     directory, mode 0000 -> false   read_failed = true  -> 'unreadable'
    //     missing path        -> false
    // On Windows fopen() on a directory fails outright, so the single-arm fixture happened
    // to work there - and on Linux it silently proved the OPPOSITE of what it claimed: an
    // entry that cannot be read is reported as an empty, idempotent, safe file. A read
    // failure that only manifests on one OS is not a test of the auditor. Both arms are
    // asserted below, and the observed raw read value is reported so any future divergence
    // is visible rather than silent.
    $zeroByte = $runDir . '/zero_byte.php';
    file_put_contents($zeroByte, '');
    $dirPath = $runDir . '/a_directory_named_like_a_migration.php';
    @mkdir($dirPath, 0700, true);
    @chmod($dirPath, 0000);
    $rawDirectory = @file_get_contents($dirPath);
    $unreadable = MigrationDdlAuditor::auditFile($dirPath);
    // Restore before the finally-block cleanup removes the run directory.
    @chmod($dirPath, 0700);

    $missingPath = $runDir . '/no_such_migration.php';
    $rawMissing = @file_get_contents($missingPath);
    $missing = MigrationDdlAuditor::auditFile($missingPath);

    $zero = MigrationDdlAuditor::auditFile($zeroByte);

    record('DDL-13', 'A genuinely 0-byte file is classified empty, not unreadable', $zero['classification'] === 'empty'
        && $zero['read_failed'] === false
        && $zero['empty_file'] === true, [
        'classification' => $zero['classification'],
        'read_failed' => $zero['read_failed'],
        'empty_file' => $zero['empty_file'],
    ]);
    record('DDL-14', 'A path that cannot be read is classified unreadable and is never idempotent', $unreadable['classification'] === 'unreadable'
        && $unreadable['read_failed'] === true
        && $unreadable['idempotent'] === false
        && $missing['classification'] === 'unreadable'
        && $missing['read_failed'] === true
        && $missing['idempotent'] === false, [
        'directory_arm' => [
            'classification' => $unreadable['classification'],
            'read_failed' => $unreadable['read_failed'],
            'idempotent' => $unreadable['idempotent'],
            'raw_file_get_contents' => var_export($rawDirectory, true),
        ],
        'missing_path_arm' => [
            'classification' => $missing['classification'],
            'read_failed' => $missing['read_failed'],
            'idempotent' => $missing['idempotent'],
            'raw_file_get_contents' => var_export($rawMissing, true),
        ],
    ]);
} catch (Throwable $e) {
    // WZ-RELEASE-13F (R13D-37): exactly one status per exception.
    //   exception code 2 -> BLOCKED only -> exit 2 (environment unavailable)
    //   any other code   -> FAIL only    -> exit 1 (genuine assertor/harness failure)
    // Previously every exception recorded BOTH a FAIL and a BLOCKED row, so the exit ladder
    // (FAIL checked first) reported a blocked environment as a failing assertion.
    if ($e->getCode() === 2) {
        $results[] = [
            'test_id' => 'DDL-HARNESS-STATUS',
            'scenario' => 'Harness blocked: ' . $e->getMessage(),
            'status' => 'BLOCKED',
            'detail' => ['exception' => $e::class, 'message' => $e->getMessage()],
        ];
    } else {
        record('DDL-HARNESS', 'Harness exception: ' . $e->getMessage(), false, [
            'exception' => $e::class,
            'message' => $e->getMessage(),
        ]);
    }
} finally {
    if ($runDir !== null && is_dir($runDir)) {
        $real = realpath($runDir);
        if ($real !== false && str_starts_with($real, sys_get_temp_dir())) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $item) {
                if ($item->isDir()) {
                    @rmdir($item->getPathname());
                } else {
                    @unlink($item->getPathname());
                }
            }
            @rmdir($real);
        }
    }
}

$summary = ['PASS' => 0, 'FAIL' => 0, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
foreach ($results as $result) {
    $status = (string) ($result['status'] ?? 'FAIL');
    $summary[$status] = ($summary[$status] ?? 0) + 1;
}

$evidence = [
    'generated_at' => date(DATE_ATOM),
    'harness' => 'tests/MigrationDdlAuditRegression.php',
    'auditor' => 'core/Database/MigrationDdlAuditor.php',
    'database_accessed' => false,
    'migration_executed' => false,
    'run_directory_removed' => $runDir === null || !is_dir((string) $runDir),
    'summary' => $summary,
    'results' => $results,
];

$path = getenv('WZ_R13B_DDL_EVIDENCE');
if (is_string($path) && $path !== '') {
    file_put_contents($path, json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . PHP_EOL;
echo 'EVIDENCE_PATH ' . ((is_string($path) && $path !== '') ? $path : 'not configured') . PHP_EOL;

if ($summary['FAIL'] > 0) {
    exit(1);
}
if ($summary['BLOCKED'] > 0 || $summary['INCONCLUSIVE'] > 0) {
    exit(2);
}
exit(0);