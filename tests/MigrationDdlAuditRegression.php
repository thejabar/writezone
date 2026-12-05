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

require $root . '/vendor/autoload.php';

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
}

try {
    // ---- Real migration directory -------------------------------------
    $audit = MigrationDdlAuditor::auditDirectory($root . '/database/migrations');
    $names = array_map(static fn ($e) => (string) $e['migration'], $audit);

    record('DDL-01', 'The auditor reports every committed migration file', count($audit) === 3
        && $names === [
            '2026_09_22_000000_writezone_baseline',
            '2026_11_28_000001_rbac_foundation',
            '2026_11_29_000001_rbac_scope_uniqueness',
        ], ['audited' => $names, 'count' => count($audit)]);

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

    record('DDL-05', 'No committed migration is classified non-idempotent or destructive-unguarded', MigrationDdlAuditor::summarise($audit)['any_non_idempotent'] === []
        && count(MigrationDdlAuditor::summarise($audit)['contains_destructive_ddl']) === 1, [
        'summary' => MigrationDdlAuditor::summarise($audit),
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

    $guardedAlter = $put('guarded_alter.php', "<?php\nif (\$this->columnExists(\$pdo,'t','c')) { return; }\n\$pdo->exec(\"ALTER TABLE t DROP INDEX i\");\n");
    $audited = MigrationDdlAuditor::auditFile($guardedAlter);
    record('DDL-08', 'A guarded ALTER/DROP fixture is re-runnable-with-caveat', $audited['classification'] === 're-runnable-with-caveat' && $audited['destructive'], [
        'classification' => $audited['classification'],
        'drops' => $audited['drops'],
        'alters' => $audited['alters'],
    ]);

    $unguardedDrop = $put('unguarded_drop.php', "<?php\n\$pdo->exec(\"DROP TABLE writs\");\n");
    $audited = MigrationDdlAuditor::auditFile($unguardedDrop);
    record('DDL-09', 'An unguarded DROP TABLE fixture is destructive', $audited['classification'] === 'destructive' && $audited['destructive'] && !$audited['idempotent'], [
        'classification' => $audited['classification'],
        'drops' => $audited['drops'],
    ]);

    $seedOnly = $put('seed_only.php', "<?php\n\$pdo->prepare(\"INSERT IGNORE INTO roles (slug) VALUES (:s)\")->execute([]);\n");
    $audited = MigrationDdlAuditor::auditFile($seedOnly);
    record('DDL-10', 'A seed-only migration fixture is idempotent', $audited['classification'] === 'idempotent' && $audited['idempotent'], [
        'classification' => $audited['classification'],
        'notes' => $audited['notes'],
    ]);

    $empty = $put('empty.php', "<?php\n// nothing\n");
    $audited = MigrationDdlAuditor::auditFile($empty);
    record('DDL-11', 'An empty migration fixture does not crash the auditor', is_array($audited) && $audited['migration'] === 'empty', [
        'classification' => $audited['classification'],
        'statements' => $audited['statements'],
    ]);

    $mixed = MigrationDdlAuditor::auditDirectory($runDir);
    record('DDL-12', 'auditDirectory classifies the synthetic set and reports a mixed summary', count($mixed) === 6
        && MigrationDdlAuditor::summarise($mixed)['by_classification']['destructive'] === 1
        && MigrationDdlAuditor::summarise($mixed)['by_classification']['non-idempotent'] === 1, [
        'names' => array_map(static fn ($e) => (string) $e['migration'], $mixed),
        'summary' => MigrationDdlAuditor::summarise($mixed),
    ]);
} catch (Throwable $e) {
    record('DDL-HARNESS', 'Harness exception: ' . $e->getMessage(), false, [
        'exception' => $e::class,
        'message' => $e->getMessage(),
    ]);
    $results[] = [
        'test_id' => 'DDL-HARNESS-STATUS',
        'scenario' => 'Harness exception',
        'status' => 'BLOCKED',
        'detail' => ['exception' => $e::class, 'message' => $e->getMessage()],
    ];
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