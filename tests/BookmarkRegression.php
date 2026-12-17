<?php

declare(strict_types=1);

/**
 * WZ-AZ-25 / T-09: the bookmark layer (batch 2, layer 1 of 2).
 *
 * The complete approved bookmark capability: save and remove, duplicate
 * prevention, ownership and cross-user isolation, and the critical invariant
 * - a bookmark never grants access. This suite is the T-09 layer; it must
 * pass on its own merits (the library layer, T-12, is tested separately and
 * neither may pass solely because the other does).
 *
 *   BM-01  save then remove over real HTTP (the full cycle)
 *   BM-02  unsave is idempotent (twice is not an error)
 *   BM-03  unsave is owner-scoped (a stranger cannot remove another's save)
 *   BM-04  the unsave response is indistinguishable (no state/leak oracle)
 *   BM-05  duplicate save prevention (unique key; the 1062 path)
 *   BM-06  a restricted writ is never granted through a bookmark
 *   BM-07  unlisted content stays link-accessible, listed nowhere (D-002)
 *   BM-08  archived content leaves the non-owner's list
 *   BM-09  a closed account cannot operate the library (WP-13 chokepoint)
 *   BM-10  the duplicate-prevention uniqueness is schema-level
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Models\Bookmark;
use App\Models\User;
use App\Models\Writ;
use App\Services\AccountService;
use App\Services\ModerationService;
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
$port = 18131;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$cmd = [PHP_BINARY, '-S', "{$host}:{$port}", '-t', $docroot, $docroot . DIRECTORY_SEPARATOR . 'index.php'];

$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'bm-server-err.log';
@unlink($serverErrLog);
$proc = proc_open($cmd, [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'bm-server-out.log', 'a'],
    2 => ['file', $serverErrLog, 'a'],
], $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}

$jarOwner = tempnam(sys_get_temp_dir(), 'bm_owner_');
$jarStranger = tempnam(sys_get_temp_dir(), 'bm_stranger_');
$jarMod = tempnam(sys_get_temp_dir(), 'bm_mod_');

// The aggregate convention: a fresh limiter budget (the login profile is
// per-IP; earlier suites in a run log in from the same address).
$rlDir = $root . '/storage/cache/rate-limit';
if (is_dir($rlDir)) {
    foreach (glob($rlDir . '/*.json') ?: [] as $f) {
        @unlink($f);
    }
}

register_shutdown_function(function () use ($proc, $jarOwner, $jarStranger, $jarMod, $serverErrLog) {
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
    @unlink($jarOwner);
    @unlink($jarStranger);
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
        CURLOPT_TIMEOUT => 15,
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
    $headers = $raw === false ? '' : substr($raw, 0, $hsize);
    curl_close($ch);
    $location = null;
    if (preg_match('/^Location:\s*(\S+)/mi', $headers, $m)) {
        $location = trim($m[1]);
    }

    return [
        'code' => $code,
        'body' => $raw === false ? '' : substr($raw, $hsize),
        'location' => $location,
    ];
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
ok($ready, 'the bookmark server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

$pdo = Connection::getInstance();
$uidOwner = 0;
$uidStranger = 0;
$uidMod = 0;
$writIds = [];

try {
    $pw = 'BookmarkPass1!';
    $mkUser = static function (string $tag) use ($run, $pw): int {
        return (int) User::create([
            'username' => "bm{$tag}_" . $run, 'handle' => "bm{$tag}" . $run,
            'email' => "bm{$tag}_{$run}@example.invalid", 'password' => password_hash($pw, PASSWORD_BCRYPT),
        ]);
    };
    $uidOwner = $mkUser('o');
    $uidStranger = $mkUser('s');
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
    ok($signIn($jarOwner, "bmo_{$run}@example.invalid", $pw), 'the owner signs in');
    ok($signIn($jarStranger, "bms_{$run}@example.invalid", $pw), 'the stranger signs in');

    $workflow = new WritWorkflow(new App\Events\EventDispatcher());
    $publish = static function (int $author, string $content, string $visibility = WritWorkflow::VISIBILITY_PUBLIC) use ($workflow): array {
        $draft = $workflow->createDraft($author, $content);
        $workflow->publish((int) $draft['id'], $author, $visibility);

        return ['id' => (int) $draft['id'], 'public_id' => (string) $draft['public_id']];
    };

    // Fixtures: a public writ (the bookmarkable subject), an unlisted writ,
    // a writ that will be restricted, a writ that will be archived, and a
    // private writ (never bookmarkable by a stranger).
    $pubWrit = $publish($uidOwner, "Public bookmark fixture {$run}.");
    $unlWrit = $publish($uidOwner, "Unlisted bookmark fixture {$run}.", WritWorkflow::VISIBILITY_UNLISTED);
    $restrWrit = $publish($uidOwner, "Restriction bookmark fixture {$run}.");
    $archWrit = $publish($uidOwner, "Archive bookmark fixture {$run}.");
    $privWrit = $publish($uidOwner, "Private bookmark fixture {$run}.", WritWorkflow::VISIBILITY_PRIVATE);
    $writIds = array_merge(array_column([$pubWrit, $unlWrit, $restrWrit, $archWrit, $privWrit], 'id'));

    // The CSRF token is sourced from a writ detail page, not /bookmarks: the
    // bookmarks page renders no form (and thus no token) in its empty state,
    // while a writ page always renders the bookmark + comment forms for an
    // authenticated viewer. $pubWrit stays public throughout the suite, so
    // this source is stable for every jar.
    $token = static function (string $jar) use ($base, $pubWrit): string {
        return (string) extract_csrf((string) http_req('GET', $base . '/writs/' . $pubWrit['public_id'], [], $jar)['body']);
    };

    // ---- BM-01: the full save -> remove cycle over real HTTP.
    $saveTok = $token($jarOwner);
    $save = http_req('POST', $base . '/bookmarks/' . $pubWrit['public_id'], ['_token' => $saveTok], $jarOwner);
    ok(in_array($save['code'], [302, 303], true) && Bookmark::isBookmarked($uidOwner, $pubWrit['id']),
        'BM-01a saving over HTTP creates the bookmark',
        ['code' => $save['code']]);
    $delTok = $token($jarOwner);
    $del = http_req('POST', $base . '/bookmarks/' . $pubWrit['public_id'] . '/delete', ['_token' => $delTok], $jarOwner);
    ok(in_array($del['code'], [302, 303], true) && $del['location'] === '/bookmarks'
        && ! Bookmark::isBookmarked($uidOwner, $pubWrit['id']),
        'BM-01b removing over HTTP deletes the bookmark and returns to the library',
        ['code' => $del['code'], 'location' => $del['location']]);

    // ---- BM-02: unsave is idempotent.
    http_req('POST', $base . '/bookmarks/' . $pubWrit['public_id'], ['_token' => $token($jarOwner)], $jarOwner);
    $t1 = $token($jarOwner);
    $d1 = http_req('POST', $base . '/bookmarks/' . $pubWrit['public_id'] . '/delete', ['_token' => $t1], $jarOwner);
    $t2 = $token($jarOwner);
    $d2 = http_req('POST', $base . '/bookmarks/' . $pubWrit['public_id'] . '/delete', ['_token' => $t2], $jarOwner);
    ok(in_array($d1['code'], [302, 303], true) && in_array($d2['code'], [302, 303], true)
        && ! Bookmark::isBookmarked($uidOwner, $pubWrit['id']),
        'BM-02 removing an already-absent bookmark is not an error (idempotent)',
        ['d1' => $d1['code'], 'd2' => $d2['code']]);

    // ---- BM-03: unsave is owner-scoped.
    http_req('POST', $base . '/bookmarks/' . $pubWrit['public_id'], ['_token' => $token($jarOwner)], $jarOwner);
    $strangerDel = http_req('POST', $base . '/bookmarks/' . $pubWrit['public_id'] . '/delete', ['_token' => $token($jarStranger)], $jarStranger);
    ok(in_array($strangerDel['code'], [302, 303], true)
        && Bookmark::isBookmarked($uidOwner, $pubWrit['id']),
        'BM-03 a stranger cannot remove the owner\'s bookmark (the delete is user_id-scoped)',
        ['code' => $strangerDel['code'], 'owner_still_saved' => Bookmark::isBookmarked($uidOwner, $pubWrit['id'])]);
    // Clean up the owner's save for the next assertions.
    http_req('POST', $base . '/bookmarks/' . $pubWrit['public_id'] . '/delete', ['_token' => $token($jarOwner)], $jarOwner);

    // ---- BM-04: the unsave response is indistinguishable.
    // (a) an existing bookmark, (b) a writ never bookmarked, (c) an invalid id.
    http_req('POST', $base . '/bookmarks/' . $pubWrit['public_id'], ['_token' => $token($jarOwner)], $jarOwner);
    $rExisting = http_req('POST', $base . '/bookmarks/' . $pubWrit['public_id'] . '/delete', ['_token' => $token($jarOwner)], $jarOwner);
    $rAbsent = http_req('POST', $base . '/bookmarks/' . $unlWrit['public_id'] . '/delete', ['_token' => $token($jarOwner)], $jarOwner);
    $rInvalid = http_req('POST', $base . '/bookmarks/ZZZZZZZ/delete', ['_token' => $token($jarOwner)], $jarOwner);
    $shape = static fn (array $r): string => $r['code'] . '|' . (string) $r['location'];
    ok($shape($rExisting) === $shape($rAbsent) && $shape($rAbsent) === $shape($rInvalid),
        'BM-04 the unsave response reveals nothing (existing / absent / invalid are identical)',
        ['existing' => $shape($rExisting), 'absent' => $shape($rAbsent), 'invalid' => $shape($rInvalid)]);

    // ---- BM-05: duplicate save prevention (the unique key; the 1062 path).
    http_req('POST', $base . '/bookmarks/' . $pubWrit['public_id'], ['_token' => $token($jarOwner)], $jarOwner);
    http_req('POST', $base . '/bookmarks/' . $pubWrit['public_id'], ['_token' => $token($jarOwner)], $jarOwner);
    http_req('POST', $base . '/bookmarks/' . $pubWrit['public_id'], ['_token' => $token($jarOwner)], $jarOwner);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM bookmarks WHERE user_id = :u AND writ_id = :w');
    $stmt->execute([':u' => $uidOwner, ':w' => $pubWrit['id']]);
    ok((int) $stmt->fetchColumn() === 1,
        'BM-05 three saves yield exactly one bookmark row (the unique key is the safety net)');

    // ---- BM-06: a restricted writ is never granted through a bookmark.
    Bookmark::create(['user_id' => $uidOwner, 'writ_id' => $restrWrit['id']]);
    ModerationService::restrict('writ', $restrWrit['id'], $uidMod, 'BM fixture restriction');
    $ownerList = array_map(static fn ($w) => (int) $w->id, Bookmark::forUser($uidOwner));
    $strangerList = array_map(static fn ($w) => (int) $w->id, Bookmark::forUser($uidStranger));
    $restrPageOwner = http_req('GET', $base . '/writs/' . $restrWrit['public_id'], [], $jarOwner);
    ok(! in_array($restrWrit['id'], $ownerList, true) && ! in_array($restrWrit['id'], $strangerList, true)
        && $restrPageOwner['code'] === 404,
        'BM-06 a restricted writ leaves every bookmark list and its page is a concealment 404 (even for its owner)',
        ['in_owner_list' => in_array($restrWrit['id'], $ownerList, true), 'page' => $restrPageOwner['code']]);

    // ---- BM-07: unlisted content stays link-accessible, listed nowhere (D-002).
    Bookmark::create(['user_id' => $uidStranger, 'writ_id' => $unlWrit['id']]);
    $strangerBookmarks = array_map(static fn ($w) => (int) $w->id, Bookmark::forUser($uidStranger));
    $unlPage = http_req('GET', $base . '/writs/' . $unlWrit['public_id'], [], $jarStranger);
    $writsIndex = http_req('GET', $base . '/writs', [], $jarStranger);
    ok(in_array($unlWrit['id'], $strangerBookmarks, true),
        'BM-07a an unlisted writ the viewer bookmarked appears in their own library');
    ok($unlPage['code'] === 200,
        'BM-07b the unlisted writ page is link-accessible to the holder of its link (D-002)',
        ['code' => $unlPage['code']]);
    ok(! str_contains((string) $writsIndex['body'], "Unlisted bookmark fixture {$run}"),
        'BM-07c the unlisted writ is absent from the public writs listing');

    // ---- BM-08: archived content leaves the non-owner's list.
    // The stranger bookmarks the author's public writ; the author archives it.
    Bookmark::create(['user_id' => $uidStranger, 'writ_id' => $archWrit['id']]);
    $beforeArch = in_array($archWrit['id'], array_map(static fn ($w) => (int) $w->id, Bookmark::forUser($uidStranger)), true);
    $workflow->archive($archWrit['id'], $uidOwner);
    $afterArch = in_array($archWrit['id'], array_map(static fn ($w) => (int) $w->id, Bookmark::forUser($uidStranger)), true);
    ok($beforeArch && ! $afterArch,
        'BM-08 an archived writ leaves a non-owner viewer\'s bookmark list (the owner branch is the owner\'s alone)',
        ['before' => $beforeArch, 'after' => $afterArch]);

    // ---- BM-09: a closed account cannot operate the library (WP-13).
    $closedEmail = "bmc_{$run}@example.invalid";
    $uidClosed = (int) User::create([
        'username' => "bmc_" . $run, 'handle' => "bmc" . $run,
        'email' => $closedEmail, 'password' => password_hash($pw, PASSWORD_BCRYPT),
    ]);
    $jarClosed = tempnam(sys_get_temp_dir(), 'bm_closed_');
    $signIn($jarClosed, $closedEmail, $pw);
    $preClose = http_req('GET', $base . '/bookmarks', [], $jarClosed);
    AccountService::closeAccount($uidClosed, $pw);
    $postClose = http_req('GET', $base . '/bookmarks', [], $jarClosed);
    ok($preClose['code'] === 200 && $postClose['code'] === 401,
        'BM-09 a closed account\'s session is refused at the library (WP-13 chokepoint)',
        ['pre' => $preClose['code'], 'post' => $postClose['code']]);
    @unlink($jarClosed);

    // ---- BM-10: duplicate prevention is schema-level.
    $idx = $pdo->query('SHOW INDEX FROM bookmarks WHERE Key_name = "uniq_bookmark"')->fetchAll(PDO::FETCH_ASSOC);
    $cols = array_column($idx, 'Column_name');
    sort($cols);
    ok((bool) $idx && $cols === ['user_id', 'writ_id'] && (int) $idx[0]['Non_unique'] === 0,
        'BM-10 the uniqueness that prevents duplicates is enforced by the schema',
        ['columns' => $cols, 'rows' => count($idx)]);

    // ---- cleanup.
    try {
        $writIn = $writIds === [] ? '0' : implode(',', array_map('intval', array_values(array_filter($writIds, 'is_int'))));
        $usersIn = implode(',', array_map('intval', [$uidOwner, $uidStranger, $uidMod, $uidClosed]));
        $pdo->exec("DELETE FROM bookmarks WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM moderated_subjects WHERE subject_type = 'writ' AND subject_id IN ($writIn)");
        $pdo->exec("DELETE FROM domain_events WHERE actor_id IN ($usersIn)");
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM user_roles WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM writs WHERE id IN ($writIn)");
        $pdo->exec("DELETE FROM account_lifecycle_audit WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM password_reset_tokens WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM users WHERE id IN ($usersIn)");
    } catch (\Throwable $e) {
        cleanupFail('row cleanup: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
    try {
        $pdo2 = Connection::getInstance();
        $pdo2->exec("DELETE FROM users WHERE email LIKE 'bm%\\_" . $run . "@example.invalid'");
    } catch (\Throwable $e2) {
        cleanupFail('emergency cleanup: ' . $e2->getMessage());
    }
    // No switch restoration: this suite never toggles a feature switch (the
    // bookmark capability is ungated by design - the W-4 governance gap is
    // recorded, not silently switched).
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);