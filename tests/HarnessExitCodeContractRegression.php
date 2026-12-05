<?php

declare(strict_types=1);

/**
 * WZ-RELEASE-13F — HarnessExitCodeContractRegression (R13D-37, R13D-40).
 *
 * Enforces the mandatory exit contract across every WZ regression harness:
 *
 *   PASS    -> exit 0
 *   FAIL    -> exit 1
 *   BLOCKED -> exit 2   (environment unavailable)
 *
 * Two classes of assertion:
 *
 *   A. BEHAVIOURAL — the exit decision is exercised over a truth table, including the
 *      mixed case (FAIL > 0 AND BLOCKED > 0) that the pre-13F code got wrong. A blocked
 *      environment recorded BOTH a FAIL and a BLOCKED row, and the ladder checked FAIL
 *      first, so "environment unavailable" exited 1 and looked like a failing assertion.
 *
 *   B. STRUCTURAL — each real harness is read from disk and checked for the properties
 *      that make the contract hold: the FAIL check precedes the BLOCKED check, a code-2
 *      exception records ONLY a BLOCKED row (never a FAIL row), and the Composer
 *      autoloader is required inside a guard so a missing vendor/ directory exits 2
 *      rather than 255.
 *
 * Exit codes follow the repository regression convention:
 *   0 = all assertions passed
 *   1 = an assertion failed
 *   2 = blocked / environment unavailable
 *
 * No database connection, no credential access, no writes outside the evidence sink.
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);

try {
    require $root . '/vendor/autoload.php';
} catch (Throwable $e) {
    fwrite(STDERR, 'Harness blocked: unable to load vendor/autoload.php - is Composer installed?' . PHP_EOL);
    exit(2);
}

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
}

/**
 * The single exit decision every harness must make. Reflecting it here keeps the
 * behavioural assertions independent of any harness's control flow.
 */
function exitDecision(int $fail, int $blocked, int $inconclusive): int
{
    if ($fail > 0) {
        return 1;
    }
    if ($blocked > 0 || $inconclusive > 0) {
        return 2;
    }
    return 0;
}

// ---------------------------------------------------------------------------
// A. BEHAVIOURAL — the exit decision over a truth table
// ---------------------------------------------------------------------------

$table = [
    // [label, fail, blocked, inconclusive, expected, rationale]
    ['all pass',                     0, 0, 0, 0, 'nothing failed and nothing blocked'],
    ['all blocked',                  0, 3, 0, 2, 'environment unavailable only'],
    ['inconclusive only',            0, 0, 2, 2, 'no conclusion; must not look like a pass'],
    ['one failure',                  1, 0, 0, 1, 'a genuine assertion failure'],
    ['MIXED fail + blocked',         1, 1, 0, 1, 'FAIL must dominate: blocked cannot mask a real failure'],
    ['MIXED fail + blocked + incon', 1, 2, 3, 1, 'FAIL dominates every non-zero status'],
    ['large blocked, one failure',   1, 99, 0, 1, 'one failure in a mostly-blocked run is still FAIL'],
];

foreach ($table as [$label, $fail, $blocked, $inconclusive, $expected, $why]) {
    $actual = exitDecision($fail, $blocked, $inconclusive);
    record(
        'EXIT-01',
        'Exit decision is ' . $expected . ' when ' . $label
            . ' (FAIL=' . $fail . ', BLOCKED=' . $blocked . ', INCONCLUSIVE=' . $inconclusive . ')',
        $actual === $expected,
        [
            'label' => $label,
            'fail' => $fail,
            'blocked' => $blocked,
            'inconclusive' => $inconclusive,
            'expected' => $expected,
            'actual' => $actual,
            'rationale' => $why,
        ]
    );
}

// ---------------------------------------------------------------------------
// B. STRUCTURAL — each real harness honours the contract
// ---------------------------------------------------------------------------

$harnesses = [
    'ReleaseRunnerContractRegression.php',
    'MigrationTargetSafetyRegression.php',
    'MigrationDdlAuditRegression.php',
];

// Needles are single-quoted so no escaping is involved anywhere in this section.
$NEEDLE_FAIL_CHECK    = "if (\$summary['FAIL'] > 0) {";
$NEEDLE_BLOCKED_CHECK = "if (\$summary['BLOCKED'] > 0";
$NEEDLE_CODE2_BRANCH  = "if (\$e->getCode() === 2) {";
$NEEDLE_BLOCKED_STATUS = "'status' => 'BLOCKED'";
$NEEDLE_MSG_EXIT1     = 'exit(1);';
$NEEDLE_MSG_EXIT2     = 'exit(2);';
$NEEDLE_MSG_EXIT0     = 'exit(0);';
$NEEDLE_MSG_EXIT255   = 'exit(255)';
$NEEDLE_UNCOND_FAIL   = 'getMessage(), false';
$NEEDLE_AUTOLOAD      = "require \$root . '/vendor/autoload.php';";
$NEEDLE_AUTOLOAD_GUARD = 'Harness blocked: unable to load vendor/autoload.php';

foreach ($harnesses as $file) {
    $path = $root . '/tests/' . $file;
    $src = file_get_contents($path);
    if ($src === false) {
        record('EXIT-02', 'Harness source is readable: ' . $file, false, ['path' => $path]);
        continue;
    }

    // Isolate the harness's own catch block: from its LAST '} catch (Throwable $e) {'
    // up to the exit ladder. That is the code that decides the exception's status.
    $ladderOffset = strpos($src, $NEEDLE_FAIL_CHECK);
    $catchStart = $ladderOffset === false
        ? false
        : strrpos(substr($src, 0, $ladderOffset), '} catch (Throwable $e) {');
    $catchBlock = ($catchStart === false || $ladderOffset === false)
        ? ''
        : substr($src, $catchStart, $ladderOffset - $catchStart);
    // The top-of-file autoload region (the guarded require lives here). The window is
    // wide enough to include the explanatory comment block that precedes the try {
    // so the guard can be verified, not merely the require.
    $autoloadOffset = strpos($src, $NEEDLE_AUTOLOAD);
    $autoloadRegion = $autoloadOffset === false
        ? ''
        : substr($src, max(0, $autoloadOffset - 700), 1100);

    // B1 — the FAIL exit is evaluated before the BLOCKED exit.
    $failPos = strpos($src, $NEEDLE_FAIL_CHECK);
    $blockedPos = strpos($src, $NEEDLE_BLOCKED_CHECK);
    record(
        'EXIT-02',
        $file . ': the FAIL exit is evaluated before the BLOCKED exit',
        $failPos !== false && $blockedPos !== false && $failPos < $blockedPos,
        [
            'file' => $file,
            'fail_check_offset' => $failPos,
            'blocked_check_offset' => $blockedPos,
        ]
    );

    // B2 — the three mandated exit codes are present, and 255 is not.
    record(
        'EXIT-03',
        $file . ': the exit ladder uses exactly 1, 2 and 0 (and never 255)',
        strpos($src, $NEEDLE_MSG_EXIT1) !== false
            && strpos($src, $NEEDLE_MSG_EXIT2) !== false
            && strpos($src, $NEEDLE_MSG_EXIT0) !== false
            && strpos($src, $NEEDLE_MSG_EXIT255) === false,
        ['file' => $file]
    );

    // B3 — the code-2 (blocking) branch of the catch produces a BLOCKED row and no FAIL row.
    //      The FAIL record must be CONDITIONAL (inside an else branch), never unconditional
    //      at the top of the catch. The pre-13F harnesses failed exactly this: they called
    //      record(..., false, ...) for every exception, so a blocked environment produced
    //      FAIL=1 and the ladder turned it into exit 1.
    $preBranch = $catchBlock === '' || strpos($catchBlock, $NEEDLE_CODE2_BRANCH) === false
        ? ''
        : substr($catchBlock, 0, (int) strpos($catchBlock, $NEEDLE_CODE2_BRANCH));
    $uncondFailBeforeBranch = $preBranch !== '' && strpos($preBranch, $NEEDLE_UNCOND_FAIL) !== false;
    $hasElse = $catchBlock !== '' && strpos($catchBlock, '} else {') !== false;
    record(
        'EXIT-04',
        $file . ': a code-2 (blocking) exception records a BLOCKED row and no FAIL row',
        $catchBlock !== ''
            && strpos($catchBlock, $NEEDLE_CODE2_BRANCH) !== false
            && strpos($catchBlock, $NEEDLE_BLOCKED_STATUS) !== false
            && !$uncondFailBeforeBranch
            && $hasElse,
        [
            'file' => $file,
            'catch_block_found' => $catchBlock !== '',
            'has_code2_branch' => strpos($catchBlock, $NEEDLE_CODE2_BRANCH) !== false,
            'has_else_branch' => $hasElse,
            'records_fail_unconditionally_before_branch' => $uncondFailBeforeBranch,
        ]
    );

    // B4 — the Composer autoloader, where the harness uses one, is required inside a guard
    //      so a missing vendor/ directory exits 2 (BLOCKED) rather than 255 (fatal).
    //      A harness that does not load the autoloader at all has nothing to guard; that is
    //      recorded explicitly rather than silently satisfied.
    $usesAutoload = strpos($src, $NEEDLE_AUTOLOAD) !== false;
    $autoloadGuarded = $usesAutoload
        && strpos($autoloadRegion, 'try {') !== false
        && strpos($autoloadRegion, $NEEDLE_AUTOLOAD) !== false
        && strpos($autoloadRegion, $NEEDLE_AUTOLOAD_GUARD) !== false;
    record(
        'EXIT-05',
        $file . ': vendor/autoload.php is required inside a guarded block (or not used at all)',
        $autoloadGuarded || !$usesAutoload,
        [
            'file' => $file,
            'uses_autoload' => $usesAutoload,
            'autoload_guarded' => $autoloadGuarded,
            'not_applicable' => !$usesAutoload,
        ]
    );
}

// ---------------------------------------------------------------------------
// C. Cross-harness invariants
// ---------------------------------------------------------------------------

record(
    'EXIT-06',
    'A blocked-only run exits 2 and a failed run exits 1 (the two are never interchangeable)',
    exitDecision(0, 1, 0) === 2 && exitDecision(1, 0, 0) === 1,
    ['blocked_only' => exitDecision(0, 1, 0), 'failed_run' => exitDecision(1, 0, 0)]
);

record(
    'EXIT-07',
    'Exit 0 requires zero FAIL, zero BLOCKED and zero INCONCLUSIVE',
    exitDecision(0, 0, 0) === 0
        && exitDecision(0, 1, 0) !== 0
        && exitDecision(1, 0, 0) !== 0
        && exitDecision(0, 0, 1) !== 0,
    ['all_clean' => exitDecision(0, 0, 0)]
);

$summary = ['PASS' => 0, 'FAIL' => 0, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
foreach ($results as $result) {
    $status = (string) ($result['status'] ?? 'FAIL');
    $summary[$status] = ($summary[$status] ?? 0) + 1;
}

$evidence = [
    'generated_at' => date(DATE_ATOM),
    'harness' => 'tests/HarnessExitCodeContractRegression.php',
    'contract' => ['PASS' => 0, 'FAIL' => 1, 'BLOCKED' => 2],
    'harnesses_checked' => $harnesses,
    'summary' => $summary,
    'results' => $results,
];

$path = getenv('WZ_R13F_HARNESS_EXIT_EVIDENCE');
if (is_string($path) && $path !== '') {
    file_put_contents($path, json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . PHP_EOL;

if ($summary['FAIL'] > 0) {
    exit(1);
}
if ($summary['BLOCKED'] > 0 || $summary['INCONCLUSIVE'] > 0) {
    exit(2);
}
exit(0);