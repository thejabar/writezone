<?php

declare(strict_types=1);

/**
 * WZ-RELEASE-13B: automated coverage for the fail-closed migration target guard
 * (core/Database/MigrationTargetGuard.php + migrate.php).
 *
 * Two layers of evidence:
 *   1. Unit decisions from MigrationTargetGuard::evaluate() - no process, no
 *      database, no connection.
 *   2. Differential execution of the real CLI: a refused target must exit
 *      before connecting, while an approved target must get past validation.
 *
 * No credential is read, printed, or used. Where a connection would be
 * attempted, the test asserts only the *nature* of the failure, never content.
 *
 * Exit codes follow the repository regression convention:
 *   0 = all assertions passed
 *   1 = an assertion failed
 *   2 = blocked / environment unavailable
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);

// WZ-RELEASE-13F (R13D-37): the Composer autoloader is a hard environmental prerequisite.
// Requiring it outside any try/catch turns a missing vendor/ directory into an unhandled
// fatal with exit 255, which run.sh maps to FAIL. A missing dependency is a BLOCKED
// condition (exit 2), so the require is wrapped and re-thrown with the blocking code.
try {
    require $root . '/vendor/autoload.php';
} catch (Throwable $e) {
    fwrite(STDERR, 'Harness blocked: unable to load vendor/autoload.php - is Composer installed?' . PHP_EOL);
    exit(2);
}

use Core\Database\MigrationTargetGuard;

$results = [];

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

    // WZ-23: a failing assertion must state WHY. Every layer-2 case builds a full
    // diagnostic payload (child exit code, captured stdout/stderr, per-field values)
    // and it was previously discarded, so a CI run printed "[FAIL] MTS-10 ..." and
    // nothing else - the payload existed precisely for the cases that failed. That
    // is what stalled the diagnosis of the Linux runner. Print it, and only for
    // failures: a passing suite stays quiet.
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
        // Long captured output is truncated, never truncated-without-saying-so.
        if (strlen($value) > 800) {
            $value = substr($value, 0, 800) . '...[' . strlen($value) . ' bytes total]';
        }
        echo '      ' . $key . ': ' . $value . PHP_EOL;
    }
}

/**
 * @return array{exit:int,stdout:string,stderr:string}
 */
function runMigrate(array $envOverrides, string $command): array
{
    global $root;
    $env = [
        'PATH' => (string) getenv('PATH'),
        'SystemRoot' => (string) getenv('SystemRoot'),
        'TEMP' => (string) getenv('TEMP'),
        'TMP' => (string) getenv('TMP'),
        // Explicitly empty so no ambient value can leak a real credential or a
        // production-looking target into a negative case.
        'DB_USERNAME' => '',
        'DB_PASSWORD' => '',
    ];
    foreach ($envOverrides as $k => $v) {
        $env[$k] = $v;
    }

    $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open(
        [PHP_BINARY, $root . '/migrate.php', $command],
        $descriptor,
        $pipes,
        $root,
        $env
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to launch migrate.php.');
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $exit = -1;
    $source = 'deadline-expired';
    $deadline = microtime(true) + 60;
    while (microtime(true) < $deadline) {
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        $info = proc_get_status($process);
        $lastStatus = $info;
        if (!$info['running']) {
            // WZ-23: take the exit code from the SAME call that observed the child
            // terminate. This call previously ran and its result was thrown away,
            // and the status was then read a SECOND time after the pipes were
            // closed. On the GitHub Ubuntu runner that second read returned
            // exitcode=-1 for a child that had exited normally (running=false,
            // signaled=false, termsig=0) while the first observation was the one
            // that held the status. Reading it twice was the bug: the observation
            // is the only reliable moment, so it must not be discarded.
            $exit = (int) ($info['exitcode'] ?? -1);
            $source = $exit === -1 ? 'proc_get_status(exited, exitcode=-1)' : 'proc_get_status';
            break;
        }
        usleep(20000);
    }
    $stdout .= (string) stream_get_contents($pipes[1]);
    $stderr .= (string) stream_get_contents($pipes[2]);
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }
    // WZ-23: do NOT re-read the status here. Reading it a second time, after the
    // pipes were closed, is precisely what returned exitcode=-1 for a child that
    // had exited normally on the GitHub Ubuntu runner (run #31: running=false,
    // signaled=false, termsig=0, exitcode=-1). The observation above is kept
    // instead; this block is reached only when the loop expired with the child
    // still running, or when the observation itself reported -1.
    $status = is_array($lastStatus ?? null) ? $lastStatus : [];

    // WZ-23: exitcode -1 is ambiguous: PHP returns it both while the child is still
    // running and when the child has terminated but has not been reaped. It is
    // reached here only when the loop above expired with the child still running,
    // or when the observation itself reported -1. proc_close() performs the actual
    // wait and returns the termination status, so it is the last resort. The child
    // has already produced all of its output by this point, so the wait returns
    // immediately; the bound exists only so a genuinely hung child cannot hang the
    // suite silently.
    if ($exit === -1) {
        $bound = microtime(true) + 10;
        while (microtime(true) < $bound) {
            $status = proc_get_status($process);
            $candidate = (int) ($status['exitcode'] ?? -1);
            if ($candidate !== -1) {
                $exit = $candidate;
                break;
            }
            if (($status['running'] ?? true) !== true) {
                break; // terminated: proc_close will report how
            }
            usleep(5000);
        }
    }

    if ($exit === -1) {
        $waited = @proc_close($process);
        $process = null;
        $source = 'proc_close';
        if (is_int($waited)) {
            // A build that hands back the raw wait status encodes the exit code in
            // the high byte (exit << 8). A decoded exit code can never exceed 255,
            // so any multiple of 256 must be that raw form.
            if ($waited >= 256 && $waited % 256 === 0) {
                $waited = intdiv($waited, 256);
            }
            if ($waited >= 0) {
                $exit = $waited;
            }
        }
    }

    if ($process !== null) {
        proc_close($process);
    }

    if ($source !== 'proc_get_status') {
        // Report the fallback rather than hiding it: an exit status that had to be
        // recovered by waiting is worth seeing, and it names the signal if the
        // child was killed rather than exited.
        fwrite(STDOUT, '[harness] child exit status read via ' . $source
            . ' (proc_get_status reported exitcode=-1; running='
            . var_export($status['running'] ?? null, true)
            . ', signaled=' . var_export($status['signaled'] ?? null, true)
            . ', termsig=' . var_export($status['termsig'] ?? null, true) . ')' . PHP_EOL);
    }

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
}

function decision(array $fields, string $command = 'migrate'): array
{
    return MigrationTargetGuard::evaluate($fields, $command);
}

try {
    // ---------------------------------------------------------------------
    // Layer 1 - unit decisions (no process, no connection)
    // ---------------------------------------------------------------------

    // MTS-01 missing environment configuration fails closed
    $d = decision([
        'environment' => '',
        'host' => '127.0.0.1',
        'port' => 3307,
        'database' => 'wz_test_guard',
        'credentials_present' => false,
    ]);
    record('MTS-01', 'Missing environment declaration fails closed', $d['allowed'] === false
        && str_contains(implode(' ', $d['reasons']), 'not declared'), [
        'allowed' => $d['allowed'],
        'reasons' => $d['reasons'],
    ]);

    // MTS-02 unknown environment fails closed
    $d = decision([
        'environment' => 'qa-sandbox-42',
        'host' => '127.0.0.1',
        'port' => 3307,
        'database' => 'wz_test_guard',
        'credentials_present' => false,
    ]);
    record('MTS-02', 'Unknown environment fails closed', $d['allowed'] === false
        && str_contains(implode(' ', $d['reasons']), 'Unknown execution environment'), [
        'allowed' => $d['allowed'],
        'reasons' => $d['reasons'],
    ]);

    // MTS-03 test execution cannot target production
    foreach ([
        'non-loopback-host' => ['host' => '203.0.113.10', 'port' => 3306, 'database' => 'writezone_production', 'must_reject' => true],
        'production-name-local' => ['host' => '127.0.0.1', 'port' => 3307, 'database' => 'writezone', 'must_reject' => true],
        'staging-name-local' => ['host' => '127.0.0.1', 'port' => 3307, 'database' => 'writezone_staging', 'must_reject' => true],
        'unprefixed-name-local' => ['host' => '127.0.0.1', 'port' => 3307, 'database' => 'app_db', 'must_reject' => true],
        'missing-suffix' => ['host' => '127.0.0.1', 'port' => 3307, 'database' => 'wz_test_', 'must_reject' => true],
        'no-separator' => ['host' => '127.0.0.1', 'port' => 3307, 'database' => 'wztest_guard', 'must_reject' => true],
        'uppercase-name' => ['host' => '127.0.0.1', 'port' => 3307, 'database' => 'WZ_TEST_GUARD', 'must_reject' => true],
        'prod-lookalike-but-still-test-name' => ['host' => '127.0.0.1', 'port' => 3307, 'database' => 'wz_test_production', 'must_reject' => false],
    ] as $label => $fields) {
        $d = decision([
            'environment' => 'test',
            'host' => $fields['host'],
            'port' => $fields['port'],
            'database' => $fields['database'],
            'credentials_present' => false,
        ]);
        $reasons = implode(' ', $d['reasons']);
        if ($fields['must_reject']) {
            $ok = $d['allowed'] === false && (
                str_contains($reasons, 'not approved for environment')
                || str_contains($reasons, 'does not match an approved pattern')
                || str_contains($reasons, 'is malformed')
            );
        } else {
            $ok = $d['allowed'] === true;
        }
        record('MTS-03', 'Test environment target decision for ' . $label . ' (expect '
            . ($fields['must_reject'] ? 'reject' : 'allow') . ')', $ok, [
            'allowed' => $d['allowed'],
            'expected_allowed' => !$fields['must_reject'],
            'reasons' => $d['reasons'],
        ]);
    }

    // MTS-04 unexpected database host fails closed
    $d = decision([
        'environment' => 'test',
        'host' => '10.11.12.13',
        'port' => 3307,
        'database' => 'wz_test_guard',
        'credentials_present' => false,
    ]);
    record('MTS-04', 'Unexpected database host fails closed', $d['allowed'] === false
        && str_contains(implode(' ', $d['reasons']), 'is not approved for environment'), [
        'allowed' => $d['allowed'],
        'reasons' => $d['reasons'],
    ]);

    // MTS-05 unexpected database name fails closed
    $d = decision([
        'environment' => 'test',
        'host' => '127.0.0.1',
        'port' => 3307,
        'database' => 'wz_local_snapshot',
        'credentials_present' => false,
    ]);
    record('MTS-05', 'Unexpected database name fails closed', $d['allowed'] === false
        && str_contains(implode(' ', $d['reasons']), 'does not match an approved pattern'), [
        'allowed' => $d['allowed'],
        'reasons' => $d['reasons'],
    ]);

    // MTS-05b port is part of the approved tuple
    $d = decision([
        'environment' => 'test',
        'host' => '127.0.0.1',
        'port' => 3399,
        'database' => 'wz_test_guard',
        'credentials_present' => false,
    ]);
    record('MTS-05', 'Unexpected database port fails closed', $d['allowed'] === false
        && str_contains(implode(' ', $d['reasons']), 'is not approved for environment'), [
        'allowed' => $d['allowed'],
        'reasons' => $d['reasons'],
    ]);

    // MTS-06 approved isolated test configuration passes validation
    $approved = [
        'environment' => 'test',
        'host' => '127.0.0.1',
        'port' => 3307,
        'database' => 'wz_test_guard_probe_' . bin2hex(random_bytes(3)),
        'credentials_present' => false,
    ];
    $d = decision($approved);
    record('MTS-06', 'Approved isolated test configuration passes target validation', $d['allowed'] === true
        && $d['reasons'] === [], [
        'allowed' => $d['allowed'],
        'reasons' => $d['reasons'],
        'target' => MigrationTargetGuard::summariseTarget($approved),
    ]);

    // MTS-07 production environment is refused even with an allowlisted-looking target
    $d = decision([
        'environment' => 'production',
        'host' => '127.0.0.1',
        'port' => 3307,
        'database' => 'wz_test_guard',
        'credentials_present' => true,
    ]);
    record('MTS-07', 'Production environment is refused on the ordinary command path', $d['allowed'] === false
        && str_contains(implode(' ', $d['reasons']), 'Production migration is blocked'), [
        'allowed' => $d['allowed'],
        'reasons' => $d['reasons'],
    ]);

    // MTS-08 staging is refused (no owner-approved entry exists)
    $d = decision([
        'environment' => 'staging',
        'host' => '127.0.0.1',
        'port' => 3307,
        'database' => 'wz_test_guard',
        'credentials_present' => false,
    ]);
    record('MTS-08', 'Staging environment is refused until an owner approves an entry', $d['allowed'] === false
        && str_contains(implode(' ', $d['reasons']), 'no approved target configured'), [
        'allowed' => $d['allowed'],
        'reasons' => $d['reasons'],
    ]);

    // MTS-09 the guard never carries credential material
    $summary = MigrationTargetGuard::summariseTarget([
        'environment' => 'test',
        'host' => '127.0.0.1',
        'port' => 3307,
        'database' => 'wz_test_guard',
        'credentials_present' => true,
    ]);
    record('MTS-09', 'The target summary never contains credential material', !str_contains($summary, 'password')
        && !str_contains($summary, 'username') && str_contains($summary, 'credentials=present'), [
        'summary' => $summary,
    ]);

    // ---------------------------------------------------------------------
    // Layer 2 - differential execution of the real CLI
    // ---------------------------------------------------------------------

    // MTS-10 a refused target exits before any connection is attempted.
    // Port 3399 is not approved for any environment, so a connection attempt
    // would surface a connection error. Its absence proves no attempt happened.
    $r = runMigrate([
        'WZ_ENVIRONMENT' => 'test',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '3399',
        'DB_DATABASE' => 'wz_test_guard_probe_' . bin2hex(random_bytes(3)),
    ], 'migrate');
    $combined = $r['stdout'] . $r['stderr'];
    record('MTS-10', 'A migration cannot start after target validation fails (unapproved port)', $r['exit'] === MigrationTargetGuard::EXIT_TARGET_REFUSED
        && str_contains($combined, 'target validation FAILED')
        && str_contains($combined, 'No database connection was attempted')
        && !str_contains($combined, 'No connection could be made')
        && !str_contains($combined, 'Database connection failed')
        && !str_contains($combined, 'Access denied'), [
        'exit_code' => $r['exit'],
        'expected_exit' => MigrationTargetGuard::EXIT_TARGET_REFUSED,
        'stdout' => trim($r['stdout']),
        'stderr' => trim($r['stderr']),
        'any_connection_error_absent' => !str_contains($combined, 'No connection could be made')
            && !str_contains($combined, 'Database connection failed')
            && !str_contains($combined, 'Access denied'),
    ]);

    // MTS-11 the same refusal for a production-shaped name on an approved host/port
    $r = runMigrate([
        'WZ_ENVIRONMENT' => 'test',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '3307',
        'DB_DATABASE' => 'writezone',
    ], 'migrate');
    $combined = $r['stdout'] . $r['stderr'];
    record('MTS-11', 'A migration to a production-shaped name exits before connecting', $r['exit'] === MigrationTargetGuard::EXIT_TARGET_REFUSED
        && str_contains($combined, 'does not match an approved pattern')
        && !str_contains($combined, 'Access denied')
        && !str_contains($combined, 'Database connection failed'), [
        'exit_code' => $r['exit'],
        'stderr' => trim($r['stderr']),
        'auth_error_absent' => !str_contains($combined, 'Access denied') && !str_contains($combined, 'Database connection failed'),
    ]);

    // MTS-12 no environment declared at all: fails closed without connecting
    $r = runMigrate([
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '3307',
        'DB_DATABASE' => 'wz_test_guard_probe_' . bin2hex(random_bytes(3)),
    ], 'migrate');
    $combined = $r['stdout'] . $r['stderr'];
    record('MTS-12', 'Missing environment configuration fails closed at the real entry point', $r['exit'] === MigrationTargetGuard::EXIT_TARGET_REFUSED
        && str_contains($combined, 'Execution environment is not declared')
        && !str_contains($combined, 'Access denied')
        && !str_contains($combined, 'Database connection failed'), [
        'exit_code' => $r['exit'],
        'stderr' => trim($r['stderr']),
    ]);

    // MTS-13 an approved isolated test configuration passes validation and is
    // executed through the real entry point. --print-target performs no
    // connection, so success here is a complete end-to-end pass.
    $approvedName = 'wz_test_guard_probe_' . bin2hex(random_bytes(3));
    $r = runMigrate([
        'WZ_ENVIRONMENT' => 'test',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '3307',
        'DB_DATABASE' => $approvedName,
    ], '--print-target');
    $combined = $r['stdout'] . $r['stderr'];
    record('MTS-13', 'Approved isolated test configuration succeeds through the real entry point', $r['exit'] === 0
        && str_contains($combined, 'Target validation: PASS')
        && str_contains($combined, 'Migration files present')
        && !str_contains($combined, 'target validation FAILED'), [
        'exit_code' => $r['exit'],
        'stdout_head' => implode(' | ', array_slice(preg_split('/\r\n|\r|\n/', trim($r['stdout'])) ?: [], 0, 6)),
        'stderr' => trim($r['stderr']),
    ]);

    // MTS-14 positive control: with an approved target, validation passes and
    // execution proceeds to a connection attempt (which then fails on
    // authentication). This proves the guard is not simply always refusing.
    $r = runMigrate([
        'WZ_ENVIRONMENT' => 'test',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '3307',
        'DB_DATABASE' => $approvedName,
    ], 'status');
    $combined = $r['stdout'] . $r['stderr'];
    $passedValidation = str_contains($r['stdout'], 'WriteZone migration target: environment=test');
    $attemptedConnection = str_contains($combined, 'unable to connect to the approved target')
        || str_contains($combined, 'Database connection failed')
        || str_contains($combined, 'Access denied')
        || str_contains($combined, 'No connection could be made');
    record('MTS-14', 'Positive control: an approved target passes validation and proceeds to connect', $passedValidation
        && !str_contains($combined, 'target validation FAILED')
        && $attemptedConnection, [
        'exit_code' => $r['exit'],
        'passed_validation' => $passedValidation,
        'connection_attempted' => $attemptedConnection,
        'stderr_excerpt' => trim($r['stderr']) === '' ? '(empty)' : trim(implode(' | ', preg_split('/\r\n|\r|\n/', trim($r['stderr'])) ?: [])),
        'note' => 'The connection itself cannot succeed in this batch: no disposable local database credentials are available without touching protected files. This assertion proves only that validation passed and execution continued to the connection step.',
    ]);
} catch (Throwable $e) {
    // WZ-RELEASE-13F (R13D-37): exactly one status per exception.
    //   exception code 2 -> BLOCKED only -> exit 2 (environment unavailable)
    //   any other code   -> FAIL only    -> exit 1 (genuine assertor/harness failure)
    // Previously every exception recorded BOTH a FAIL and a BLOCKED row, so the exit ladder
    // (FAIL checked first) reported a blocked environment as a failing assertion.
    if ($e->getCode() === 2) {
        $results[] = [
            'test_id' => 'MTS-HARNESS-STATUS',
            'scenario' => 'Harness blocked: ' . $e->getMessage(),
            'status' => 'BLOCKED',
            'detail' => ['exception' => $e::class, 'message' => $e->getMessage()],
        ];
    } else {
        record('MTS-HARNESS', 'Harness exception: ' . $e->getMessage(), false, [
            'exception' => $e::class,
            'message' => $e->getMessage(),
        ]);
    }
}

$summary = ['PASS' => 0, 'FAIL' => 0, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
foreach ($results as $result) {
    $status = (string) ($result['status'] ?? 'FAIL');
    $summary[$status] = ($summary[$status] ?? 0) + 1;
}

$evidence = [
    'generated_at' => date(DATE_ATOM),
    'harness' => 'tests/MigrationTargetSafetyRegression.php',
    'guard' => 'core/Database/MigrationTargetGuard.php',
    'entry_point' => 'migrate.php',
    'allowlist' => MigrationTargetGuard::describeAllowlist(),
    'local_database_listener' => ['host' => '127.0.0.1', 'port' => 3307, 'usable_credentials_available' => false],
    'database_connection_performed' => false,
    'credentials_read_or_printed' => false,
    'summary' => $summary,
    'results' => $results,
];

$path = getenv('WZ_R13B_MIGRATION_EVIDENCE');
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