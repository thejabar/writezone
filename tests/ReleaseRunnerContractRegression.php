<?php

declare(strict_types=1);

/**
 * WZ-RELEASE-13B: regression coverage for the hardened test-runner exit-code
 * contract in scripts/test/run.sh.
 *
 * This harness does not run the application. It creates disposable stub tests,
 * points the real runner at them with WZ_TEST_MANIFEST / WZ_TEST_SKIPS, and
 * asserts the runner's exit code and printed result. Nothing outside the
 * per-run temporary directory is written or deleted.
 *
 * Exit codes follow the repository regression convention:
 *   0 = all assertions passed
 *   1 = an assertion failed
 *   2 = blocked / could not execute the required environment
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);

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

    // WZ-23: print WHY on failure. Same defect as the sibling suites: the payload
    // each case builds was discarded, so a blocked or failing runner contract
    // reported a status and nothing else.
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

/**
 * Convert a Windows path to the POSIX form a MSYS/Git-Bash shell resolves.
 */
function toPosixPath(string $path): string
{
    if (preg_match('#^([A-Za-z]):[\\\\/](.*)$#', $path, $m) === 1) {
        return '/' . strtolower($m[1]) . '/' . str_replace('\\', '/', $m[2]);
    }
    return str_replace('\\', '/', $path);
}

function findPosixShell(): ?string
{
    $override = getenv('WZ_POSIX_SHELL');
    if (is_string($override) && $override !== '' && is_file($override)) {
        return $override;
    }
    foreach ([
        'C:/Program Files/Git/bin/bash.exe',
        'C:/Program Files (x86)/Git/bin/bash.exe',
        'C:/Program Files/Git/usr/bin/bash.exe',
    ] as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }
    // WZ-32: this used to be `shell_exec('where bash 2>nul')`. Under cmd.exe that is a
    // device redirect and creates nothing; under the POSIX shell the aggregate runner
    // uses, `nul` is an ordinary filename, so the redirect created a file literally
    // named `nul` in the working tree on every run. A PHP-native scan of PATH produces
    // the same answer, creates nothing, and behaves identically on every shell.
    $path = (string) (getenv('PATH') ?: '');
    foreach (($path === '' ? [] : explode(PATH_SEPARATOR, $path)) as $dir) {
        foreach (['bash.exe', 'bash'] as $binary) {
            $candidate = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $binary;
            if (is_file($candidate)) {
                return $candidate;
            }
        }
    }

    // WZ-23: POSIX shells are probed here now, and why this was previously refused is
    // worth recording. The lookup used to be Windows-only, and adding /bin/sh would
    // NOT have produced coverage: run.sh then ran a fixed, hardcoded list and ignored
    // WZ_TEST_MANIFEST and WZ_TEST_SKIPS, so every case would have launched the
    // ENTIRE 34-suite aggregate, waited out its 180s deadline, and then blocked in
    // proc_close() - this harness has no proc_terminate(), and ~29 minutes of
    // orphaned php processes were observed on a local Linux run to prove it. That
    // would have converted an honest KNOWN-GAP into a hung job, so the lookup stayed
    // disabled and BLOCKED was the correct answer.
    //
    // It is safe now because run.sh honours the manifest and skips overrides and
    // fails closed on a manifest path that does not exist: the cases run against
    // disposable stubs as designed, and the exit ladder, per-test reporting and
    // summary are identical in both paths. Appended after the Windows probes so a
    // Windows host still takes the Git-Bash path first (a bare `where bash` on
    // Windows resolves to the WSL launcher, which cannot run a Git-Bash script).
    foreach (['/bin/sh', '/bin/bash', '/usr/bin/sh', '/usr/bin/bash', '/usr/local/bin/bash'] as $candidate) {
        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }
    $found = @shell_exec('command -v sh 2>/dev/null');
    if (is_string($found)) {
        $line = trim(explode("\n", trim($found))[0] ?? '');
        if ($line !== '' && is_file($line)) {
            return $line;
        }
    }

    return null;
}

/**
 * POSIX single-quote a value for embedding in a shell script.
 */
function posixQuote(string $value): string
{
    return "'" . str_replace("'", "'\\''", $value) . "'";
}

/**
 * Run the real runner with a synthetic manifest and return its output/exit code.
 *
 * The environment is inherited (not replaced) and the overrides are exported by
 * a generated wrapper script. Replacing the environment from PHP would strip the
 * MSYS runtime's PATH fixups and break coreutils resolution inside Git Bash.
 *
 * @return array{exit:int,stdout:string,stderr:string}
 */
function runRunner(string $shell, string $manifest, ?string $skips, ?string $pathPrefix): array
{
    global $root, $runDir;
    $runner = $root . '/scripts/test/run.sh';

    $wrapper = ($runDir ?? sys_get_temp_dir()) . '/wrapper-' . bin2hex(random_bytes(4)) . '.sh';
    $lines = ['#!/bin/sh'];
    if ($pathPrefix !== null && $pathPrefix !== '') {
        $lines[] = 'PATH=' . posixQuote(toPosixPath($pathPrefix) . ':$PATH');
        $lines[] = 'export PATH';
    }
    $lines[] = 'WZ_R13B_SHELL=' . posixQuote($shell);
    $lines[] = 'export WZ_R13B_SHELL';
    $lines[] = 'WZ_TEST_MANIFEST=' . posixQuote($manifest);
    $lines[] = 'export WZ_TEST_MANIFEST';
    if ($skips !== null) {
        $lines[] = 'WZ_TEST_SKIPS=' . posixQuote($skips);
        $lines[] = 'export WZ_TEST_SKIPS';
    } elseif (getenv('WZ_TEST_SKIPS') !== false) {
        $lines[] = 'unset WZ_TEST_SKIPS';
    }
    $lines[] = posixQuote($shell) . ' ' . posixQuote($runner);
    file_put_contents($wrapper, implode("\n", $lines) . "\n");

    $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open([$shell, $wrapper], $descriptor, $pipes, $root, null);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to launch the POSIX shell for the runner.');
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $exit = -1;
    $source = 'deadline-expired';
    $lastStatus = null;
    $deadline = microtime(true) + 180;
    while (microtime(true) < $deadline) {
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        $info = proc_get_status($process);
        $lastStatus = $info;
        if (!$info['running']) {
            // WZ-23: take the exit code from the SAME call that observed the child
            // terminate. Reading it again after the pipes are closed returned -1 for
            // a normally-exited child on the GitHub Ubuntu runner, and it is the same
            // defect already fixed in MigrationTargetSafetyRegression::runMigrate() -
            // where it made every exit-code assertion fail. run #33 shows it here too:
            // RUNNER-01 and RUNNER-07, the two cases that assert exit === 0, read -1
            // while every case asserting "not 0" passed.
            $exit = (int) ($info['exitcode'] ?? -1);
            $source = $exit === -1 ? 'proc_get_status(exited, exitcode=-1)' : 'proc_get_status';
            break;
        }
        usleep(50000);
    }
    $stdout .= (string) stream_get_contents($pipes[1]);
    $stderr .= (string) stream_get_contents($pipes[2]);
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }
    // WZ-23: do NOT re-read the status here. The observation above is kept instead.
    // This block is reached only when the loop expired with the child still
    // running, or when the observation itself reported -1.
    $status = is_array($lastStatus ?? null) ? $lastStatus : [];

    // exitcode -1 is ambiguous on Linux: PHP returns it both while the child is
    // still running and when the child has terminated but has not been reaped.
    // proc_close() performs the actual wait and returns the termination status, so
    // it is the last resort. The child has already produced all of its output by
    // this point, so the wait returns immediately; the bound exists only so a
    // genuinely hung child cannot hang the suite silently.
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
                break;
            }
            usleep(5000);
        }
    }

    if ($exit === -1) {
        $waited = @proc_close($process);
        $process = null;
        $source = 'proc_close';
        if (is_int($waited)) {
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
        fwrite(STDOUT, '[harness] runner exit status read via ' . $source
            . ' (proc_get_status reported exitcode=-1; running='
            . var_export($status['running'] ?? null, true)
            . ', signaled=' . var_export($status['signaled'] ?? null, true)
            . ', termsig=' . var_export($status['termsig'] ?? null, true) . ')' . PHP_EOL);
    }

    @unlink($wrapper);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
}

function makeStub(string $dir, string $name, string $body): string
{
    $path = $dir . '/' . $name;
    file_put_contents($path, $body);
    return $path;
}

function writeManifest(string $path, array $entries): string
{
    $lines = [];
    foreach ($entries as $name => $file) {
        $lines[] = $name . '|' . $file;
    }
    file_put_contents($path, implode("\n", $lines) . "\n");
    return $path;
}

try {
    $shell = findPosixShell();
    if ($shell === null) {
        throw new RuntimeException('No POSIX shell (Git Bash) is available on this host.', 2);
    }

    $runDir = sys_get_temp_dir() . '/wz-runner-contract-' . bin2hex(random_bytes(6));
    if (!@mkdir($runDir, 0700, true) && !is_dir($runDir)) {
        throw new RuntimeException('Unable to create the disposable run directory.', 2);
    }

    $passStub = makeStub($runDir, 'pass.php', "<?php\nfwrite(STDOUT, \"stub passed\\n\");\nexit(0);\n");
    $failStub = makeStub($runDir, 'fail.php', "<?php\nfwrite(STDOUT, \"stub failing deliberately\\n\");\nexit(3);\n");
    $exit42Stub = makeStub($runDir, 'exit42.php', "<?php\nfwrite(STDOUT, \"stub exit 42\\n\");\nexit(42);\n");
    $gapStub = makeStub($runDir, 'gap.php', "<?php\nfwrite(STDOUT, \"stub known gap\\n\");\nexit(2);\n");
    $pipelineStub = makeStub($runDir, 'pipeline.php', <<<'PHP'
<?php
// A pipeline whose first command fails while the last one succeeds. Without
// pipefail the shell reports the final command's status (0) and the failure is
// hidden; with pipefail the true status is propagated to the runner.
// The POSIX shell is supplied explicitly: on this host a bare "bash" resolves
// to the WSL launcher, which cannot run a Git-Bash script.
//
// WZ-23: pipefail is NOT POSIX. /bin/sh on Linux is dash, which refuses the
// option and exits before the pipeline runs, so this stub printed an empty
// status and exited 0 on Linux - it passed for the wrong reason there and on
// Windows it exited 1 correctly. The probe runs in a subshell so that a refusal
// cannot kill the script, and when pipefail is unavailable the failing command's
// status is reported directly. Either way the stub exits non-zero, which is what
// the runner must not mask; the note goes to stderr so it cannot be mistaken for
// the status on stdout.
$shell = getenv('WZ_R13B_SHELL');
if (!is_string($shell) || $shell === '') {
    fwrite(STDOUT, "pipeline stub: no POSIX shell supplied\n");
    exit(2);
}
$script = 'if (set -o pipefail) 2>/dev/null; then set -o pipefail; false | true; st=$?; else st=1; echo "note: pipefail unsupported by this shell; reporting the failing command directly" >&2; fi; echo $st';
$descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$process = proc_open([$shell, '-c', $script], $descriptors, $pipes);
$status = '';
if (is_resource($process)) {
    $status = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
}
$status = trim($status);
fwrite(STDOUT, 'pipeline stub: "false | true" under pipefail reports ' . $status . PHP_EOL);
exit((int) $status);
PHP
    );

    // ------------------------------------------------------------------
    // RUNNER-01 - all tests passing: exit 0, single summary, PASS last.
    // ------------------------------------------------------------------
    $manifest = writeManifest(
        $runDir . '/manifest-all-pass.txt',
        [
            'First Pass' => toPosixPath($passStub),
            'Second Pass' => toPosixPath($passStub),
            'Final Pass' => toPosixPath($passStub),
        ]
    );
    $r = runRunner($shell, $manifest, null, null);
    $summaryCount = substr_count($r['stdout'], '=== Regression Test Suite Summary ===');
    $resultPos = strrpos($r['stdout'], 'RESULT:');
    $lastCasePos = strrpos($r['stdout'], '[Final Pass] PASS');
    record('RUNNER-01', 'All three tests pass: exit 0, summary printed once, RESULT after the final test result', $r['exit'] === 0
        && $summaryCount === 1
        && str_contains($r['stdout'], 'RESULT: PASS')
        && $resultPos !== false
        && $lastCasePos !== false
        && $resultPos > $lastCasePos, [
        'exit_code' => $r['exit'],
        'summary_printed' => $summaryCount,
        'result_line' => trim((string) substr($r['stdout'], (int) $resultPos)),
        'result_after_final_case' => $resultPos !== false && $lastCasePos !== false && $resultPos > $lastCasePos,
    ]);

    // ------------------------------------------------------------------
    // RUNNER-02 - an early test fails: no PASS, non-zero exit.
    // ------------------------------------------------------------------
    $manifest = writeManifest(
        $runDir . '/manifest-early-fail.txt',
        [
            'First Pass' => toPosixPath($passStub),
            'Middle Fail' => toPosixPath($failStub),
            'Final Pass' => toPosixPath($passStub),
        ]
    );
    $r = runRunner($shell, $manifest, null, null);
    record('RUNNER-02', 'An early test fails: non-zero exit and no PASS result', $r['exit'] !== 0
        && !str_contains($r['stdout'], 'RESULT: PASS')
        && str_contains($r['stdout'], 'RESULT: FAIL')
        && str_contains($r['stdout'], '[Middle Fail] FAIL EXIT=3'), [
        'exit_code' => $r['exit'],
        'result_line' => trim((string) substr($r['stdout'], (int) strrpos($r['stdout'], 'RESULT:'))),
    ]);

    // ------------------------------------------------------------------
    // RUNNER-03 - the defect this batch fixes: the FINAL test fails.
    // The original runner printed RESULT: PASS and ran this test afterwards.
    // ------------------------------------------------------------------
    $manifest = writeManifest(
        $runDir . '/manifest-final-fail.txt',
        [
            'First Pass' => toPosixPath($passStub),
            'Second Pass' => toPosixPath($passStub),
            'Final Fail' => toPosixPath($failStub),
        ]
    );
    $r = runRunner($shell, $manifest, null, null);
    $summaryCount = substr_count($r['stdout'], '=== Regression Test Suite Summary ===');
    $resultPos = strrpos($r['stdout'], 'RESULT:');
    $lastCasePos = strrpos($r['stdout'], '[Final Fail] FAIL EXIT=3');
    record('RUNNER-03', 'The final test fails after earlier passes: non-zero exit, no PASS, summary after all tests', $r['exit'] !== 0
        && !str_contains($r['stdout'], 'RESULT: PASS')
        && str_contains($r['stdout'], 'RESULT: FAIL')
        && $summaryCount === 1
        && $resultPos !== false
        && $lastCasePos !== false
        && $resultPos > $lastCasePos, [
        'exit_code' => $r['exit'],
        'summary_printed' => $summaryCount,
        'result_line' => trim((string) substr($r['stdout'], (int) $resultPos)),
        'result_after_final_case' => $resultPos !== false && $lastCasePos !== false && $resultPos > $lastCasePos,
    ]);

    // ------------------------------------------------------------------
    // RUNNER-04 - a required test file is missing.
    // ------------------------------------------------------------------
    $manifest = writeManifest(
        $runDir . '/manifest-missing-file.txt',
        [
            'First Pass' => toPosixPath($passStub),
            'Missing File' => toPosixPath($runDir . '/does-not-exist.php'),
        ]
    );
    $r = runRunner($shell, $manifest, null, null);
    record('RUNNER-04', 'A required test file is missing: non-zero exit, reported as MISSING, no PASS', $r['exit'] !== 0
        && !str_contains($r['stdout'], 'RESULT: PASS')
        && str_contains($r['stdout'], '[Missing File] MISSING')
        && str_contains($r['stdout'], 'RESULT: FAIL'), [
        'exit_code' => $r['exit'],
        'result_line' => trim((string) substr($r['stdout'], (int) strrpos($r['stdout'], 'RESULT:'))),
    ]);

    // ------------------------------------------------------------------
    // RUNNER-05 - the test command itself is missing (a PATH shim).
    // ------------------------------------------------------------------
    $shimDir = $runDir . '/shim';
    @mkdir($shimDir, 0700, true);
    file_put_contents(
        $shimDir . '/php.cmd',
        "@echo off\r\necho shim: php is unavailable\r\nexit /b 127\r\n"
    );
    file_put_contents(
        $shimDir . '/php',
        "#!/bin/sh\necho 'shim: php is unavailable'\nexit 127\n"
    );
    // WZ-33: the shim MUST be executable or the PATH lookup skips it and the REAL
    // php runs, which makes this case assert the opposite of what it claims.
    // Confirmed empirically on Linux: without the bit "REAL PHP RAN"; with it the
    // shim wins. On Windows chmod is a no-op and the .cmd shim is used instead, so
    // this is safe on both platforms and fails CI #43/#44 without it.
    @chmod($shimDir . '/php', 0755);
    $manifest = writeManifest(
        $runDir . '/manifest-missing-command.txt',
        ['Command Missing' => toPosixPath($passStub)]
    );
    $r = runRunner($shell, $manifest, null, $shimDir);
    record('RUNNER-05', 'The test command is unavailable (exit 127): non-zero exit, no PASS', $r['exit'] !== 0
        && !str_contains($r['stdout'], 'RESULT: PASS')
        && str_contains($r['stdout'], 'FAIL EXIT=127'), [
        'exit_code' => $r['exit'],
        'result_line' => trim((string) substr($r['stdout'], (int) strrpos($r['stdout'], 'RESULT:'))),
    ]);

    // ------------------------------------------------------------------
    // RUNNER-06 - a pipeline whose earlier command fails while the last
    // succeeds. The stub propagates the true pipeline status; the runner must
    // not mask it.
    // ------------------------------------------------------------------
    $manifest = writeManifest(
        $runDir . '/manifest-pipeline.txt',
        [
            'First Pass' => toPosixPath($passStub),
            'Pipeline Failure' => toPosixPath($pipelineStub),
        ]
    );
    $r = runRunner($shell, $manifest, null, null);
    record('RUNNER-06', 'A test whose pipeline earlier command fails exits non-zero: runner reports FAIL with non-zero exit', $r['exit'] !== 0
        && !str_contains($r['stdout'], 'RESULT: PASS')
        && str_contains($r['stdout'], '[Pipeline Failure] FAIL')
        && str_contains($r['stdout'], 'RESULT: FAIL'), [
        'exit_code' => $r['exit'],
        'result_line' => trim((string) substr($r['stdout'], (int) strrpos($r['stdout'], 'RESULT:'))),
        'stub_output_excerpt' => implode(' | ', array_slice(preg_split('/\r\n|\r|\n/', trim($r['stdout'])) ?: [], 0, 12)),
    ]);

    // ------------------------------------------------------------------
    // RUNNER-07 - an explicitly declared skip is reported as SKIPPED and does
    // not count as a pass, and does not fail the gate.
    // ------------------------------------------------------------------
    $skips = $runDir . '/skips.txt';
    file_put_contents($skips, "Declared Skip|owner-approved exclusion for the synthetic fixture\n");
    $manifest = writeManifest(
        $runDir . '/manifest-skip.txt',
        [
            'First Pass' => toPosixPath($passStub),
            'Declared Skip' => toPosixPath($passStub),
        ]
    );
    $r = runRunner($shell, $manifest, $skips, null);
    record('RUNNER-07', 'A declared skip is reported separately from passes and still passes the gate', $r['exit'] === 0
        && str_contains($r['stdout'], '[Declared Skip] SKIPPED')
        && str_contains($r['stdout'], 'skipped: 1')
        && str_contains($r['stdout'], 'passed: 1')
        && str_contains($r['stdout'], 'RESULT: PASS'), [
        'exit_code' => $r['exit'],
        'result_line' => trim((string) substr($r['stdout'], (int) strrpos($r['stdout'], 'RESULT:'))),
    ]);

    // ------------------------------------------------------------------
    // RUNNER-08 - a declared skip must never hide a real failure: the same
    // manifest plus a genuinely failing test must fail.
    // ------------------------------------------------------------------
    $manifest = writeManifest(
        $runDir . '/manifest-skip-plus-fail.txt',
        [
            'First Pass' => toPosixPath($passStub),
            'Declared Skip' => toPosixPath($passStub),
            'Real Fail' => toPosixPath($failStub),
        ]
    );
    $r = runRunner($shell, $manifest, $skips, null);
    record('RUNNER-08', 'A declared skip does not mask a separate genuine failure: non-zero exit, no PASS', $r['exit'] !== 0
        && !str_contains($r['stdout'], 'RESULT: PASS')
        && str_contains($r['stdout'], '[Real Fail] FAIL')
        && str_contains($r['stdout'], 'skipped: 1'), [
        'exit_code' => $r['exit'],
        'result_line' => trim((string) substr($r['stdout'], (int) strrpos($r['stdout'], 'RESULT:'))),
    ]);

    // ------------------------------------------------------------------
    // RUNNER-09 - a test process returning an arbitrary non-zero exit code.
    // ------------------------------------------------------------------
    $manifest = writeManifest(
        $runDir . '/manifest-exit42.txt',
        ['Exit Forty Two' => toPosixPath($exit42Stub)]
    );
    $r = runRunner($shell, $manifest, null, null);
    record('RUNNER-09', 'A test process returning exit 42: runner fails with non-zero exit and reports the code', $r['exit'] !== 0
        && str_contains($r['stdout'], '[Exit Forty Two] FAIL EXIT=42')
        && !str_contains($r['stdout'], 'RESULT: PASS'), [
        'exit_code' => $r['exit'],
        'result_line' => trim((string) substr($r['stdout'], (int) strrpos($r['stdout'], 'RESULT:'))),
    ]);

    // ------------------------------------------------------------------
    // RUNNER-10 - a KNOWN-GAP (exit 2) is reported separately from a pass and
    // is not a clean pass.
    // ------------------------------------------------------------------
    $manifest = writeManifest(
        $runDir . '/manifest-gap.txt',
        ['Known Gap Stub' => toPosixPath($gapStub)]
    );
    $r = runRunner($shell, $manifest, null, null);
    record('RUNNER-10', 'A test exiting 2 is reported as KNOWN-GAP, distinct from PASS, and is not a clean pass', $r['exit'] !== 0
        && str_contains($r['stdout'], '[Known Gap Stub] KNOWN-GAP')
        && str_contains($r['stdout'], 'RESULT: NOT CLEAN')
        && !str_contains($r['stdout'], 'RESULT: PASS')
        && !str_contains($r['stdout'], 'passed: 1'), [
        'exit_code' => $r['exit'],
        'result_line' => trim((string) substr($r['stdout'], (int) strrpos($r['stdout'], 'RESULT:'))),
    ]);

    // ------------------------------------------------------------------
    // RUNNER-11 - an empty manifest is not a pass.
    // ------------------------------------------------------------------
    $empty = $runDir . '/manifest-empty.txt';
    file_put_contents($empty, "\n");
    $r = runRunner($shell, $empty, null, null);
    record('RUNNER-11', 'An empty manifest is reported INCOMPLETE and never as a pass', $r['exit'] !== 0
        && !str_contains($r['stdout'], 'RESULT: PASS')
        && str_contains($r['stdout'], 'RESULT: INCOMPLETE'), [
        'exit_code' => $r['exit'],
        'result_line' => trim((string) substr($r['stdout'], (int) strrpos($r['stdout'], 'RESULT:'))),
    ]);

    // ------------------------------------------------------------------
    // RUNNER-12 - a missing manifest override is refused, never silently run.
    // ------------------------------------------------------------------
    $r = runRunner($shell, $runDir . '/no-such-manifest.txt', null, null);
    record('RUNNER-12', 'A WZ_TEST_MANIFEST path that does not exist fails closed before any test runs', $r['exit'] !== 0
        && !str_contains($r['stdout'], 'RESULT: PASS')
        && (str_contains($r['stdout'], 'does not exist') || str_contains($r['stderr'], 'does not exist')), [
        'exit_code' => $r['exit'],
        'stderr_excerpt' => trim($r['stderr']) === '' ? '(empty)' : trim(implode(' | ', preg_split('/\r\n|\r|\n/', trim($r['stderr'])) ?: [])),
    ]);
} catch (Throwable $e) {
    // WZ-RELEASE-13F (R13D-37): a blocked environment must be reported as BLOCKED and ONLY
    // as BLOCKED. The previous code recorded BOTH a FAIL row and a BLOCKED row, and the exit
    // ladder below checks FAIL first, so "environment unavailable" exited 1 - indistinguishable
    // from "assertion failed". Exactly one status is now recorded per exception:
    //   exception code 2 -> BLOCKED only -> exit 2 (environment unavailable)
    //   any other code   -> FAIL only    -> exit 1 (genuine assertor/harness failure)
    // This makes a genuine test failure impossible to disguise as BLOCKED, and a blocked
    // environment impossible to misreport as an ordinary failure.
    if ($e->getCode() === 2) {
        $results[] = [
            'test_id' => 'RUNNER-HARNESS-STATUS',
            'scenario' => 'Harness blocked: ' . $e->getMessage(),
            'status' => 'BLOCKED',
            'detail' => ['exception' => $e::class, 'message' => $e->getMessage()],
        ];
    } else {
        record('RUNNER-HARNESS', 'Harness exception: ' . $e->getMessage(), false, [
            'exception' => $e::class,
            'message' => $e->getMessage(),
            'code' => $e->getCode(),
        ]);
    }
} finally {
    if ($runDir !== null && is_dir($runDir)) {
        // Containment-checked cleanup: only the exact per-run directory.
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
    'harness' => 'tests/ReleaseRunnerContractRegression.php',
    'runner_under_test' => 'scripts/test/run.sh',
    'posix_shell' => findPosixShell(),
    'run_directory' => $runDir,
    'run_directory_removed' => $runDir === null || !is_dir((string) $runDir),
    'summary' => $summary,
    'results' => $results,
];

$path = getenv('WZ_R13B_RUNNER_EVIDENCE');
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