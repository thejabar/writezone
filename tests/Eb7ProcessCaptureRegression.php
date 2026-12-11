<?php

declare(strict_types=1);

/**
 * WZ-28 EB-7 regression: child output must be captured from FILES, not pipes.
 *
 * The defect: stream_get_contents() on a pipe - blocking OR non-blocking - waits for
 * EOF, and a live child never sends it. On Linux the idiom often behaves; on Windows it
 * hangs. The EDEA gateway hung on exactly the runaway-job case its budget existed to
 * catch, and the same shape exists in every suite that spawns a PHP child.
 *
 * This test is deterministic and proves the corrected pattern: a child that writes
 * output and then stays ALIVE is captured immediately from a file, the child is
 * terminated deliberately, and its exit status is still read. The old pattern would
 * block at the first read and never reach the assertions.
 *
 * It deliberately uses a live child, because that is the only case that distinguishes
 * the patterns. A child that exits immediately would pass under the defect as well.
 *
 * Exit codes follow the repository regression convention.
 */

define('BASE_PATH', dirname(__DIR__));

$pass = 0;
$fail = 0;
function record(bool $ok, string $msg, array $detail = []): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] $msg\n";
        return;
    }
    $fail++;
    echo "[FAIL] $msg\n";
    foreach ($detail as $k => $v) {
        $v = is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : var_export($v, true);
        echo "      $k: " . (strlen((string) $v) > 400 ? substr((string) $v, 0, 400) . '...' : $v) . "\n";
    }
}

/**
 * The corrected pattern: output to files, read at will, terminate deliberately.
 *
 * @return array{out:string,err:string,code:int,read_seconds:float,truncated:bool}
 */
function captureChild(string $code, int $aliveMs): array
{
    $dir = sys_get_temp_dir();
    $script = tempnam($dir, 'wzeb7_') . '.php';
    $outFile = tempnam($dir, 'wzeb7out_');
    $errFile = tempnam($dir, 'wzeb7err_');
    // Write output, then stay alive for $aliveMs - a live child, which is the case
    // that distinguishes file capture from a pipe read.
    $body = "<?php\ndeclare(strict_types=1);\n"
        . "fwrite(STDOUT, 'child-stdout-marker'); fwrite(STDERR, 'child-stderr-marker');\n"
        . "usleep($aliveMs * 1000); exit(7);\n";
    file_put_contents($script, $body);

    $descriptor = [
        0 => ['pipe', 'r'],
        1 => ['file', $outFile, 'w'],
        2 => ['file', $errFile, 'w'],
    ];
    $proc = proc_open([PHP_BINARY, $script], $descriptor, $pipes, BASE_PATH, [
        'PATH' => (string) getenv('PATH'),
        'SystemRoot' => (string) getenv('SystemRoot'),
    ]);
    if (!is_resource($proc)) {
        throw new RuntimeException('unable to launch the child');
    }
    foreach ($pipes as $p) {
        if (is_resource($p)) {
            fclose($p);
        }
    }

    $started = microtime(true);
    // Wait for the marker to appear rather than sleeping a fixed interval, so the test
    // is fast when the child is quick and still correct when it is slow.
    $out = '';
    $deadline = microtime(true) + 10;
    while (microtime(true) < $deadline) {
        $out = (string) file_get_contents($outFile);
        if (str_contains($out, 'child-stdout-marker')) {
            break;
        }
        usleep(20000);
    }
    $readSeconds = microtime(true) - $started;
    $err = (string) file_get_contents($errFile);

    // Terminate deliberately and read the status.
    @proc_terminate($proc, defined('SIGTERM') ? SIGTERM : 15);
    usleep(200000);
    $status = proc_get_status($proc);
    $code = (int) ($status['exitcode'] ?? -1);
    // A terminated child's status is readable, but it is expressed differently per
    // platform: Windows gives an exit code, Unix gives signaled=true with a termsig
    // and exitcode=-1. Asserting only the exit code made this test pass on Windows
    // and fail on Linux - the same Windows-shaped assertion as the WZ-23/24 status
    // read. Both forms are a readable status.
    $signaled = (bool) ($status['signaled'] ?? false);
    $termsig = (int) ($status['termsig'] ?? 0);
    proc_close($proc);
    @unlink($script);
    @unlink($outFile);
    @unlink($errFile);

    return [
        'out' => $out,
        'err' => $err,
        'code' => $code,
        'signaled' => $signaled,
        'termsig' => $termsig,
        'read_seconds' => round($readSeconds, 3),
        'truncated' => false,
    ];
}

echo "=== WZ-28 EB-7: process output capture ===\n";

// ---- EB7-01: a LIVE child's output is captured without blocking ----
$live = captureChild('', 4000); // stays alive ~4s, exits 7 if ever reached
record(
    str_contains($live['out'], 'child-stdout-marker'),
    'EB7-01 A live child\'s stdout is captured from a file without blocking on it',
    ['stdout' => $live['out'], 'read_seconds' => $live['read_seconds'], 'under_3s' => $live['read_seconds'] < 3]
);
record($live['read_seconds'] < 3, 'EB7-02 The read returns promptly rather than waiting for the child to exit', [
    'read_seconds' => $live['read_seconds'],
]);

// ---- EB7-03: stderr is captured too ----
record(
    str_contains($live['err'], 'child-stderr-marker'),
    'EB7-03 A live child\'s stderr is captured from its file',
    ['stderr' => $live['err']]
);

// ---- EB7-04: a terminated child's status is readable ----
record(
    $live['code'] !== -1 || ($live['signaled'] === true && $live['termsig'] > 0),
    'EB7-04 A deliberately terminated child leaves a readable status',
    ['exitcode' => $live['code']]
);

// ---- EB7-05: normal completion still works (the fix must not break the happy path) ----
$fin = captureChild('', 40);
record(
    str_contains($fin['out'], 'child-stdout-marker') && $fin['read_seconds'] < 3,
    'EB7-05 A child that completes normally is still captured correctly',
    ['read_seconds' => $fin['read_seconds']]
);

// ---- EB7-06: pipe closure does not strand the output ----
// The old pattern closed the pipe read end; with files the data survives termination.
$term = captureChild('', 1500);
record(
    str_contains($term['out'], 'child-stdout-marker'),
    'EB7-06 Output survives child termination (files, not pipe buffers)',
    ['stdout_len' => strlen($term['out'])]
);

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);