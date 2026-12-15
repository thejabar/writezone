<?php

declare(strict_types=1);

/**
 * WZ-AZ-01: the test manifest must cover every committed suite.
 *
 * This defect has now occurred twice. In WZ-23 four migration-safety suites were
 * committed but never added to scripts/test/run.sh, so they never ran anywhere -
 * not locally, not in CI. In WZ-41 continuation S2 (ce3240a) two more,
 * HttpJourneyRegression and Wz41PerformanceComparisonRegression, were committed
 * in the same commit that added a *different* suite to the manifest, and were
 * themselves left out. Neither was referenced by CI or by any runner. A committed
 * suite that the aggregate runner never executes is not CI evidence, and the cycle
 * reports kept citing suite counts that silently excluded them.
 *
 * The run.sh header already states the rule - "a committed test that is not in the
 * list is not evidence of anything" - but nothing enforced it, which is exactly why
 * it was broken twice. This control enforces it.
 *
 * The check is static: it reads the manifest and the tests/ directory and compares
 * them. It touches no database, so it is fast and cannot be flaky.
 */

$root = dirname(__DIR__);

// Suites that are deliberately NOT part of the aggregate, each with the reason it
// cannot run in the aggregate. This list must stay empty unless a suite genuinely
// requires an environment the aggregate runner does not provide (for example, a
// service that does not exist in CI). An empty list is the healthy state: every
// committed suite runs everywhere, so "it passes" means the same thing in CI as
// locally. Adding an entry here is a deliberate, reviewed decision, not a way to
// make a red suite disappear.
$excluded = [
    // 'tests/ExampleRegression.php' => 'reason it cannot run in the aggregate',
];

$pass = 0;
$fail = 0;
function ok(bool $c, string $m, array $d = []): void
{
    global $pass, $fail;
    if ($c) {
        $pass++;
        echo "[PASS] $m\n";
        return;
    }
    $fail++;
    echo "[FAIL] $m\n";
    foreach ($d as $k => $v) {
        echo "      $k: " . (is_array($v) ? json_encode($v) : (string) $v) . "\n";
    }
}

// ---- M1 every *Regression.php under tests/, relative to the repository root ----
$onDisk = [];
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root . '/tests', FilesystemIterator::SKIP_DOTS)
);
foreach ($it as $f) {
    if ($f->isFile() && str_ends_with($f->getFilename(), 'Regression.php')) {
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
        $onDisk[] = $rel;
    }
}
sort($onDisk);
ok($onDisk !== [], 'The tests directory contains suites to check');

// ---- M2 the default manifest in run.sh ------------------------------------------
// Only the static default branch is parsed. The WZ_TEST_MANIFEST override branch
// uses the variable form run_test "$name" "$file", which is skipped below.
$runSh = file_get_contents($root . '/scripts/test/run.sh');
ok(is_string($runSh) && $runSh !== '', 'run.sh is readable');

$manifest = [];
if (is_string($runSh) && $runSh !== '') {
    preg_match_all('/run_test\s+"([^"]+)"\s+([^\s#]+)/', $runSh, $m, PREG_SET_ORDER);
    foreach ($m as $entry) {
        if (str_contains($entry[1], '$')) {
            continue; // the manifest-override branch, not the default list
        }
        $manifest[] = $entry[2];
    }
}
$manifest = array_values(array_unique($manifest));
sort($manifest);
ok($manifest !== [], 'run.sh declares a default manifest');

// ---- M3 every committed suite is in the manifest, or explicitly excluded --------
$unregistered = [];
foreach ($onDisk as $suite) {
    if (in_array($suite, $excluded, true)) {
        continue;
    }
    if (! in_array($suite, $manifest, true)) {
        $unregistered[] = $suite;
    }
}
ok(
    $unregistered === [],
    'Every committed suite is run by the default manifest (or explicitly excluded)',
    ['unregistered' => $unregistered]
);

// ---- M4 every manifest entry points to a suite that exists ----------------------
// A manifest entry naming an absent file is a MISSING test at runtime, which the
// runner counts as a failure. Asserting it here makes the breakage visible in this
// suite too, and catches a renamed or deleted suite that the manifest still names.
$absent = [];
foreach ($manifest as $path) {
    if (! is_file($root . '/' . $path)) {
        $absent[] = $path;
    }
}
ok($absent === [], 'Every manifest entry points to an existing suite', ['absent' => $absent]);

// ---- M5 the exclusion list, if any, is honest -----------------------------------
// Each excluded suite must actually exist on disk and carry a non-empty reason, so
// the list cannot be used to hide a suite that was deleted or to exclude without
// stating why.
$exclusionProblems = [];
foreach ($excluded as $suite => $reason) {
    if (! in_array($suite, $onDisk, true)) {
        $exclusionProblems[] = "$suite is excluded but not on disk";
    }
    if (trim((string) $reason) === '') {
        $exclusionProblems[] = "$suite is excluded with no reason";
    }
}
ok($exclusionProblems === [], 'Every exclusion names an existing suite and a reason', $exclusionProblems);

echo 'MANIFEST-COVERAGE ' . json_encode([
    'on_disk' => count($onDisk),
    'manifest' => count($manifest),
    'excluded' => count($excluded),
]) . "\n";

echo 'TestManifestCoverageRegression: ' . ($fail === 0 ? 'PASS' : 'FAIL') . " ($pass passed, $fail failed)\n";
exit($fail === 0 ? 0 : 1);
