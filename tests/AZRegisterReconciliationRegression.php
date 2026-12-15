<?php

declare(strict_types=1);

/**
 * WZ-AZ-02 / T-08: the canonical A-Z register must reconcile with itself.
 *
 * The register's summary line once claimed "CI VERIFIED 7 · PARTIAL 14 · NOT
 * STARTED 2", which summed to 39 against a claimed total of 26 and matched
 * nothing in the table above it. The table was right; the summary was stale.
 * That is the exact class of defect this programme is not allowed to carry: a
 * completeness control that overstates completion.
 *
 * This control recomputes the maturity counts from the 26-domain table and
 * asserts the summary agrees, domain by domain and category by category. It
 * hard-codes no expected counts - it derives them - so a domain whose maturity
 * changes without the summary being updated fails here. The register's
 * structure (26 domains, A-Z, canonical vocabulary) is asserted alongside.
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
        echo "      $k: " . (strlen((string) $v) > 400 ? substr((string) $v, 0, 400) . '...' : $v) . "\n";
    }
}

// The canonical maturity vocabulary, retained from WZ-28. No competing scale.
$vocabulary = [
    'NOT STARTED', 'DOCUMENTED', 'MINIMAL', 'PARTIAL', 'IMPLEMENTED',
    'TESTED', 'CI VERIFIED', 'REVIEWED', 'ACCEPTED', 'BLOCKED',
];

$path = BASE_PATH . '/docs/A-Z-COMPLETENESS-REGISTER.md';
$lines = file($path, FILE_IGNORE_NEW_LINES);
if ($lines === false) {
    record(false, 'AZ-0', 'The canonical A-Z register is readable', ['path' => $path]);
    echo "SUMMARY {\"PASS\":0,\"FAIL\":1}\n";
    exit(1);
}

// ---- Parse the 26-domain table -----------------------------------------------
// A domain row begins "| X " where X is the domain identifier. The maturity is
// the third pipe-delimited cell.
$table = [];       // identifier => maturity
$order = [];       // identifiers in document order
$outOfVocab = [];
foreach ($lines as $line) {
    if (! preg_match('/^\|\s*([A-Z])\s+/u', $line, $m)) {
        continue;
    }
    $id = $m[1];
    $cells = array_map('trim', explode('|', $line));
    // cells[0] is empty (before the first pipe); cells[1] is "X Name"; cells[2]
    // is the definition; cells[3] is the maturity.
    $maturity = $cells[3] ?? '';
    $table[$id] = $maturity;
    $order[] = $id;
    if (! in_array($maturity, $vocabulary, true)) {
        $outOfVocab[] = "$id: '$maturity'";
    }
}

record(count($table) === 26, 'AZ-1', 'The register carries exactly 26 domains', ['count' => count($table)]);
record($order === range('A', 'Z'), 'AZ-2', 'The 26 domain identifiers are A-Z, in order, with no duplicates or omissions',
    ['order' => implode('', $order)]);
record($outOfVocab === [], 'AZ-3', 'Every domain maturity is in the canonical vocabulary', ['offenders' => $outOfVocab]);

// ---- Recompute the maturity counts from the table -----------------------------
$counts = array_fill_keys($vocabulary, 0);
foreach ($table as $maturity) {
    if (isset($counts[$maturity])) {
        $counts[$maturity]++;
    }
}
record(array_sum($counts) === 26, 'AZ-4', 'The recomputed maturity counts sum to 26', ['sum' => array_sum($counts)]);

// ---- Parse the summary line and reconcile it against the table ----------------
$content = implode("\n", $lines);
$totalsBlock = null;
if (preg_match('/\*\*Totals:(.+?)\*\*/su', $content, $tm)) {
    $totalsBlock = $tm[1];
}
record($totalsBlock !== null, 'AZ-5', 'The register carries a Totals summary line');

if ($totalsBlock !== null) {
    // The parenthetical grand total, e.g. "(26)."
    $parenTotal = null;
    if (preg_match('/\((\d+)\)/', $totalsBlock, $pm)) {
        $parenTotal = (int) $pm[1];
    }
    record($parenTotal === 26, 'AZ-6', 'The summary grand total is 26', ['found' => $parenTotal]);

    // Every "CATEGORY n" pair the summary lists.
    $summary = [];
    if (preg_match_all('/([A-Z][A-Z \/-]*?)\s+(\d+)/u', $totalsBlock, $pairs, PREG_SET_ORDER)) {
        foreach ($pairs as $p) {
            $summary[trim($p[1])] = (int) $p[2];
        }
    }

    // Reconcile every summary category that is a canonical maturity term against
    // the count recomputed from the table. This is the core control: the summary
    // may not claim a maturity count the table does not support.
    $mismatch = [];
    foreach ($summary as $term => $claimed) {
        if (in_array($term, $vocabulary, true)) {
            $actual = $counts[$term];
            if ($claimed !== $actual) {
                $mismatch[] = "$term: summary $claimed vs table $actual";
            }
        }
    }
    record($mismatch === [], 'AZ-7', 'Every maturity count in the summary matches the table', ['mismatches' => $mismatch]);

    // COMPLETE is a programme-level claim, not a maturity. It must be zero while
    // no domain has reached an accepting state, and the register must not claim
    // completions the table cannot support.
    record(($summary['COMPLETE'] ?? -1) === 0, 'AZ-8', 'The summary claims zero COMPLETE domains',
        ['complete' => $summary['COMPLETE'] ?? 'absent']);

    // The four categories this programme most often overstates must each be
    // present in the summary and reconcile (AZ-7 covers the value; this covers
    // presence, so a dropped category cannot hide a regression).
    $mustAppear = ['CI VERIFIED', 'PARTIAL', 'NOT STARTED', 'BLOCKED'];
    $missing = array_values(array_diff($mustAppear, array_keys($summary)));
    record($missing === [], 'AZ-9', 'The summary reports every category the completeness claim depends on',
        ['missing' => $missing]);
}

echo 'AZ-RECONCILIATION ' . json_encode(['domains' => count($table), 'counts' => $counts]) . "\n";
echo 'SUMMARY ' . json_encode(['PASS' => $pass, 'FAIL' => $fail]) . "\n";
exit($fail > 0 ? 1 : 0);
