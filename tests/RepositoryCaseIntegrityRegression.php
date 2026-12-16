<?php

declare(strict_types=1);

/**
 * WZ-AZ-11 / R-19 regression protection: repository case integrity.
 *
 * The git index once tracked both docs/Engineering/ and docs/engineering/ -
 * two case variants of one documentation tree. On Windows the variants merge
 * into one directory and everything looks fine; on a case-sensitive checkout
 * they become two directories, references resolve differently per platform,
 * and new files land in whichever casing the working directory happens to
 * carry. The defect recurred twice during the WZ-AZ programme while adding
 * documentation, which is why this is now a CI-checked invariant rather than
 * a note.
 *
 * The checks:
 *   C1 git is available (fail closed - every environment that runs the tests
 *      has git; a missing git is an environmental failure, not a skip).
 *   C2 the tracked-file listing is available.
 *   C3 no case-variant path collisions under docs/ (the generic detector: two
 *      tracked paths differing only by case can never both materialise on a
 *      case-sensitive checkout without ambiguity).
 *   C4 the docs tree carries only the canonical lowercase docs/engineering/
 *      casing - a capitalised docs/Engineering/ entry is a regression to the
 *      split even when its basename does not collide (the split re-growing
 *      quietly).
 *   C5 the canonical docs/engineering/ tree exists in the index.
 *   C6 the index has no unresolved entries.
 *
 * Scoped to docs/ deliberately: case-variant paths elsewhere (for example
 * inside vendor/) can be legitimate upstream artefacts, and the directive
 * scopes this control to the protected documentation tree.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

$pass = 0;
$fail = 0;
function record(bool $ok, string $id, string $scenario, array $detail = []): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] $id $scenario\n";
        return;
    }
    $fail++;
    echo "[FAIL] $id $scenario\n";
    foreach ($detail as $k => $v) {
        $v = is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : var_export($v, true);
        echo "      $k: " . (strlen($v) > 400 ? substr($v, 0, 400) . '...' : $v) . "\n";
    }
}

// ---- C1/C2: git and the tracked-file listing -----------------------------------
$gitVersion = trim((string) shell_exec('git --version 2>&1'));
record(
    str_starts_with($gitVersion, 'git version'),
    'C1', 'git is available to the integrity check',
    ['git' => $gitVersion]
);
if (! str_starts_with($gitVersion, 'git version')) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"BLOCKED\":0,\"INCONCLUSIVE\":0}\n";
    exit(1);
}

$lsOut = shell_exec('git -C ' . escapeshellarg(BASE_PATH) . ' ls-files 2>&1');
$paths = is_string($lsOut) ? array_values(array_filter(explode("\n", trim($lsOut)), static fn ($l) => $l !== '')) : [];
record(
    count($paths) > 0 && ! str_starts_with((string) ($paths[0] ?? ''), 'fatal:'),
    'C2', 'the tracked-file listing is available',
    ['count' => count($paths), 'first' => $paths[0] ?? null]
);
if (count($paths) === 0) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"BLOCKED\":0,\"INCONCLUSIVE\":0}\n";
    exit(1);
}

// ---- C3: no case-variant collisions under docs/ ---------------------------------
$byLower = [];
foreach ($paths as $p) {
    if (! str_starts_with($p, 'docs/')) {
        continue;
    }
    $byLower[strtolower($p)][] = $p;
}
$collisions = [];
foreach ($byLower as $group) {
    if (count(array_unique($group)) > 1) {
        $collisions[] = $group;
    }
}
record(
    $collisions === [],
    'C3', 'no case-variant path collisions under docs/',
    ['collisions' => $collisions]
);

// ---- C4: canonical casing only ----------------------------------------------------
$capEntries = array_values(array_filter($paths, static fn ($p) => str_starts_with($p, 'docs/Engineering/')));
record(
    $capEntries === [],
    'C4', 'the docs tree carries only the canonical lowercase docs/engineering/ casing',
    ['offenders' => array_slice($capEntries, 0, 10), 'offender_count' => count($capEntries)]
);

// ---- C5: the canonical tree exists --------------------------------------------------
$lowEntries = array_values(array_filter($paths, static fn ($p) => str_starts_with($p, 'docs/engineering/')));
record(
    count($lowEntries) > 0,
    'C5', 'the canonical docs/engineering/ tree exists in the index',
    ['count' => count($lowEntries)]
);

// ---- C6: no unresolved index entries --------------------------------------------------
$unresolved = trim((string) shell_exec('git -C ' . escapeshellarg(BASE_PATH) . ' ls-files -u 2>&1'));
record(
    $unresolved === '',
    'C6', 'the index has no unresolved entries',
    ['unresolved' => substr($unresolved, 0, 300)]
);

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);