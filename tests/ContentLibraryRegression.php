<?php

declare(strict_types=1);

/**
 * WZ-AZ-25 / T-12: the Content Library layer (batch 2, layer 2 of 2).
 *
 * The library is the organised, bounded, owner-private view of the owner's
 * saved content. This suite is the T-12 layer; it must pass on its own merits
 * (the bookmark mechanism, T-09, is tested separately and neither may pass
 * solely because the other does). The library builds on the existing bookmark
 * infrastructure - it is not a second content-access system, and every item
 * it lists passed the authoritative writ access policy to get there.
 *
 *   CL-01  the library is owner-private (cross-user isolation)
 *   CL-02  content retrieval returns the saved writs with their fields
 *   CL-03  the empty state is stated, not implied
 *   CL-04  restricted content is excluded from the library
 *   CL-05  archived content leaves a non-owner's library
 *   CL-06  retrieval is bounded (LIST_LIMIT) - proven with more than the bound
 *   CL-07  ordering is deterministic (created_at, then id tie-break)
 *   CL-08  saves persist across requests
 *   CL-09  the library does not disturb search (saved content stays findable)
 *   CL-10  the library reflects T-09's unsave (the two layers integrate)
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Models\Bookmark;
use App\Models\User;
use App\Models\Writ;
use App\Services\ModerationService;
use App\Services\UnifiedSearchService;
use App\Services\WritWorkflow;
use Core\Database\Connection;

$pass = 0;
$fail = 0;
$cleanupErrors = 0;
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
        $v = is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : (string) $v;
        echo "      $k: " . (strlen($v) > 300 ? substr($v, 0, 300) . '...' : $v) . "\n";
    }
}
function cleanupFail(string $m): void
{
    global $cleanupErrors;
    $cleanupErrors++;
    echo "[CLEANUP-FAIL] $m\n";
}

$run = bin2hex(random_bytes(3));
$port = 18132;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$cmd = [PHP_BINARY, '-S', "{$host}:{$port}", '-t', $docroot, $docroot . DIRECTORY_SEPARATOR . 'index.php'];

$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'cl-server-err.log';
@unlink($serverErrLog);
$proc = proc_open($cmd, [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'cl-server-out.log', 'a'],
    2 => ['file', $serverErrLog, 'a'],
], $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}

$jarA = tempnam(sys_get_temp_dir(), 'cl_a_');
$jarB = tempnam(sys_get_temp_dir(), 'cl_b_');
$jarMod = tempnam(sys_get_temp_dir(), 'cl_mod_');

$rlDir = $root . '/storage/cache/rate-limit';
if (is_dir($rlDir)) {
    foreach (glob($rlDir . '/*.json') ?: [] as $f) {
        @unlink($f);
    }
}

register_shutdown_function(function () use ($proc, $jarA, $jarB, $jarMod, $serverErrLog) {
    global $fail;
    if (is_resource($proc)) {
        @proc_terminate($proc);
        if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
            $s = @proc_get_status($proc);
            if (! empty($s['running'])) {
                @proc_terminate($proc);
            }
        } else {
            @proc_close($proc);
        }
    }
    @unlink($jarA);
    @unlink($jarB);
    @unlink($jarMod);
    if ($fail > 0 && is_file($serverErrLog)) {
        $tail = (string) file_get_contents($serverErrLog);
        if (trim($tail) !== '') {
            echo "--- server stderr (tail 2000 chars) ---\n" . substr($tail, -2000) . "\n";
        }
    }
});

function http_req(string $method, string $url, array $data = [], ?string $jar = null): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_HEADER => true,
        CURLOPT_CUSTOMREQUEST => $method,
    ];
    if ($jar !== null) {
        $opts[CURLOPT_COOKIEJAR] = $jar;
        $opts[CURLOPT_COOKIEFILE] = $jar;
    }
    if ($method === 'POST') {
        $opts[CURLOPT_POSTFIELDS] = http_build_query($data);
        $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/x-www-form-urlencoded'];
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hsize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return ['code' => $code, 'body' => $raw === false ? '' : substr($raw, $hsize)];
}

function extract_csrf(string $html): ?string
{
    if (preg_match('/name="_token"\s+value="([^"]+)"/', $html, $m)) {
        return $m[1];
    }

    return null;
}

$ready = false;
for ($i = 0; $i < 40; $i++) {
    if (http_req('GET', $base . '/')['code'] > 0) {
        $ready = true;
        break;
    }
    usleep(250000);
}
ok($ready, 'the library server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

$pdo = Connection::getInstance();
$uidA = 0;
$uidB = 0;
$uidMod = 0;
$fixtureWritIds = [];

try {
    $pw = 'LibraryPass1!';
    $mkUser = static function (string $tag) use ($run, $pw): int {
        return (int) User::create([
            'username' => "cl{$tag}_" . $run, 'handle' => "cl{$tag}" . $run,
            'email' => "cl{$tag}_{$run}@example.invalid", 'password' => password_hash($pw, PASSWORD_BCRYPT),
        ]);
    };
    $uidA = $mkUser('a');
    $uidB = $mkUser('b');
    $uidMod = $mkUser('m');

    $signIn = static function (string $jar, string $email, string $pw) use ($base): bool {
        $form = http_req('GET', $base . '/login', [], $jar);
        $res = http_req('POST', $base . '/login', [
            '_token' => (string) extract_csrf((string) $form['body']),
            'email' => $email,
            'password' => $pw,
        ], $jar);

        return in_array($res['code'], [302, 303], true);
    };
    ok($signIn($jarA, "cla_{$run}@example.invalid", $pw), 'user A signs in');
    ok($signIn($jarB, "clb_{$run}@example.invalid", $pw), 'user B signs in');

    $workflow = new WritWorkflow(new App\Events\EventDispatcher());

    // A few named fixtures for the state assertions (restricted / archived).
    $mkWrit = static function (int $author, string $content) use ($workflow): array {
        $draft = $workflow->createDraft($author, $content);
        $workflow->publish((int) $draft['id'], $author, WritWorkflow::VISIBILITY_PUBLIC);

        return ['id' => (int) $draft['id'], 'public_id' => (string) $draft['public_id']];
    };
    $wRest = $mkWrit($uidA, "Library restriction fixture {$run}.");
    $wArch = $mkWrit($uidA, "Library archive fixture {$run}.");
    $wSearch = $mkWrit($uidA, "Library search fixture uniquephrase{$run} here.");
    $fixtureWritIds = [$wRest['id'], $wArch['id'], $wSearch['id']];

    // ---- CL-01: the library is owner-private (cross-user isolation).
    Bookmark::create(['user_id' => $uidA, 'writ_id' => $wRest['id']]);
    $aIds = array_map(static fn ($w) => (int) $w->id, Bookmark::forUser($uidA));
    $bIds = array_map(static fn ($w) => (int) $w->id, Bookmark::forUser($uidB));
    ok(in_array($wRest['id'], $aIds, true) && ! in_array($wRest['id'], $bIds, true),
        'CL-01 user A\'s library does not leak into user B\'s (owner-keyed listing)',
        ['a_has' => in_array($wRest['id'], $aIds, true), 'b_has' => in_array($wRest['id'], $bIds, true)]);

    // ---- CL-02: content retrieval returns the saved writs with their fields.
    $row = Bookmark::forUser($uidA)[0] ?? null;
    ok($row !== null && isset($row->public_id, $row->handle, $row->content),
        'CL-02 the library returns saved writs with the fields the view needs',
        ['row' => $row === null ? null : array_keys((array) $row)]);

    // ---- CL-03: the empty state is stated, not implied (HTTP).
    $emptyPage = http_req('GET', $base . '/bookmarks', [], $jarB);
    ok($emptyPage['code'] === 200 && str_contains((string) $emptyPage['body'], 'My Library')
        && str_contains((string) $emptyPage['body'], 'not saved anything'),
        'CL-03 an empty library states its empty state',
        ['code' => $emptyPage['code']]);

    // ---- CL-04: restricted content is excluded from the library.
    // (wRest is already bookmarked by A from CL-01 - restricting it now must
    // drop it from A's library; a bookmark is never an access grant.)
    ModerationService::restrict('writ', $wRest['id'], $uidMod, 'CL fixture restriction');
    $afterRestrict = array_map(static fn ($w) => (int) $w->id, Bookmark::forUser($uidA));
    ok(! in_array($wRest['id'], $afterRestrict, true),
        'CL-04 a restricted writ leaves the library (a bookmark is never an access grant)',
        ['still_listed' => in_array($wRest['id'], $afterRestrict, true)]);

    // ---- CL-05: archived content leaves a non-owner's library.
    Bookmark::create(['user_id' => $uidB, 'writ_id' => $wArch['id']]);
    $bBefore = in_array($wArch['id'], array_map(static fn ($w) => (int) $w->id, Bookmark::forUser($uidB)), true);
    $workflow->archive($wArch['id'], $uidA);
    $bAfter = in_array($wArch['id'], array_map(static fn ($w) => (int) $w->id, Bookmark::forUser($uidB)), true);
    ok($bBefore && ! $bAfter,
        'CL-05 an archived writ leaves a non-owner\'s library',
        ['before' => $bBefore, 'after' => $bAfter]);

    // ---- CL-06 + CL-07: bounded retrieval and deterministic ordering.
    // More than LIST_LIMIT saved items, inserted directly (the workflow is not
    // under test here), to prove the bound is real and the order is stable.
    $bound = \App\Models\Bookmark::LIST_LIMIT;
    $bulkOwner = $uidA;
    $bulkIds = [];
    $ins = $pdo->prepare('INSERT INTO writs (public_id, user_id, content, status, visibility) VALUES (:p, :u, :c, \'published\', \'public\')');
    $bmIns = $pdo->prepare('INSERT IGNORE INTO bookmarks (user_id, writ_id) VALUES (:u, :w)');
    $total = $bound + 5;
    for ($i = 0; $i < $total; $i++) {
        $pub = sprintf('CL%05d', $i);
        $ins->execute([':p' => $pub, ':u' => $bulkOwner, ':c' => "Bound fixture {$pub} {$run}."]);
        $bulkIds[] = (int) $pdo->lastInsertId();
        $bmIns->execute([':u' => $bulkOwner, ':w' => $bulkIds[$i]]);
    }
    $listed = Bookmark::forUser($bulkOwner);
    ok(count($listed) === $bound,
        'CL-06 the library is bounded to LIST_LIMIT even when more are saved',
        ['listed' => count($listed), 'bound' => $bound, 'saved' => $total]);
    // Deterministic ordering: (created_at DESC, id DESC). With rapid inserts
    // the timestamps tie, so the id tie-break must produce strict id DESC.
    $ordered = true;
    for ($i = 1; $i < count($listed); $i++) {
        $prevC = (string) $listed[$i - 1]->created_at;
        $curC = (string) $listed[$i]->created_at;
        $prevId = (int) $listed[$i - 1]->id;
        $curId = (int) $listed[$i]->id;
        if ($prevC === $curC ? $prevId <= $curId : $prevC < $curC) {
            $ordered = false;
            break;
        }
    }
    ok($ordered && count($listed) > 1,
        'CL-07 the library order is deterministic (created_at DESC, id DESC tie-break)',
        ['first_ids' => array_slice(array_map(static fn ($w) => (int) $w->id, $listed), 0, 5)]);

    // ---- CL-08: saves persist across requests.
    $persistWrit = $mkWrit($uidA, "Library persistence fixture {$run}.");
    $fixtureWritIds[] = $persistWrit['id'];
    Bookmark::create(['user_id' => $uidA, 'writ_id' => $persistWrit['id']]);
    $again = array_map(static fn ($w) => (int) $w->id, Bookmark::forUser($uidA));
    ok(in_array($persistWrit['id'], $again, true),
        'CL-08 a save persists and is returned on a subsequent read');

    // ---- CL-09: the library does not disturb search (saved content stays findable).
    Bookmark::create(['user_id' => $uidB, 'writ_id' => $wSearch['id']]);
    $searchHits = array_map(
        static fn ($r) => (int) ($r['id'] ?? 0),
        UnifiedSearchService::search('uniquephrase' . $run, 0, [UnifiedSearchService::WRITS], 10)[UnifiedSearchService::WRITS] ?? []
    );
    ok(in_array($wSearch['id'], $searchHits, true),
        'CL-09 a bookmarked public writ remains findable through the authoritative search (no competing index)',
        ['found' => in_array($wSearch['id'], $searchHits, true)]);

    // ---- CL-10: the library reflects T-09's unsave (the layers integrate).
    $unsaveWrit = $mkWrit($uidA, "Library unsave-bridge fixture {$run}.");
    $fixtureWritIds[] = $unsaveWrit['id'];
    Bookmark::create(['user_id' => $uidA, 'writ_id' => $unsaveWrit['id']]);
    $beforeUnsave = in_array($unsaveWrit['id'], array_map(static fn ($w) => (int) $w->id, Bookmark::forUser($uidA)), true);
    Bookmark::remove($uidA, $unsaveWrit['id']);
    $afterUnsave = in_array($unsaveWrit['id'], array_map(static fn ($w) => (int) $w->id, Bookmark::forUser($uidA)), true);
    ok($beforeUnsave && ! $afterUnsave,
        'CL-10 the library reflects the T-09 unsave (the two layers integrate)',
        ['before' => $beforeUnsave, 'after' => $afterUnsave]);

    // ---- cleanup.
    try {
        $allWrits = implode(',', array_map('intval', array_merge($fixtureWritIds, $bulkIds)));
        $usersIn = implode(',', array_map('intval', [$uidA, $uidB, $uidMod]));
        $pdo->exec("DELETE FROM bookmarks WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM moderated_subjects WHERE subject_type = 'writ' AND subject_id IN ($allWrits)");
        $pdo->exec("DELETE FROM writ_versions WHERE writ_id IN ($allWrits)");
        $pdo->exec("DELETE FROM domain_events WHERE actor_id IN ($usersIn) OR subject_id IN ($allWrits)");
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM user_roles WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM writs WHERE id IN ($allWrits)");
        $pdo->exec("DELETE FROM users WHERE id IN ($usersIn)");
    } catch (\Throwable $e) {
        cleanupFail('row cleanup: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
    try {
        $pdo2 = Connection::getInstance();
        $pdo2->exec("DELETE FROM bookmarks WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'cl%\\_" . $run . "@example.invalid')");
        $pdo2->exec("DELETE FROM writs WHERE content LIKE '%{$run}%'");
        $pdo2->exec("DELETE FROM users WHERE email LIKE 'cl%\\_" . $run . "@example.invalid'");
    } catch (\Throwable $e2) {
        cleanupFail('emergency cleanup: ' . $e2->getMessage());
    }
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);