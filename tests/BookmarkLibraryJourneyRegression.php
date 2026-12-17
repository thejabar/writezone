<?php

declare(strict_types=1);

/**
 * WZ-AZ-25 / batch 2: the combined bookmark + library integration journey.
 *
 * The complete user journey - content discovery -> bookmark -> library ->
 * authorised content access -> remove bookmark - driven over real HTTP, with
 * an adversarial access attempt at every transition. This suite verifies the
 * two layers work TOGETHER; the T-09 and T-12 layers are each verified by
 * their own suite, and neither passes here solely because the other does.
 *
 * The invariant under test throughout: a bookmark is a pointer, never an
 * access grant. Every transition either re-authorises on its own surface or
 * refuses.
 *
 *   BL-01  discovery -> bookmark: the save transition works and the detail
 *          page reflects the saved state
 *   BL-02  bookmark -> library: the saved item appears in the library
 *   BL-03  library -> authorised access: the destination re-authorises and
 *          serves the content to a viewer who may see it
 *   BL-04  authorised access -> remove: the remove transition works, the item
 *          leaves the library, and the detail page reverts to "save"
 *   BL-05  adversarial at discovery: content the viewer may not read cannot
 *          be bookmarked (the save is refused)
 *   BL-06  adversarial at the library: a bookmark whose content became
 *          restricted grants no access (library drops it, page 404s)
 *   BL-07  adversarial at the endpoints: unauthenticated and CSRF-less
 *          save/remove are refused
 *   BL-08  adversarial across users: one user's library never shows another's
 *          saves, and one cannot remove another's bookmark
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Models\Bookmark;
use App\Models\User;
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
$port = 18133;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$cmd = [PHP_BINARY, '-S', "{$host}:{$port}", '-t', $docroot, $docroot . DIRECTORY_SEPARATOR . 'index.php'];

$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'bl-server-err.log';
@unlink($serverErrLog);
$proc = proc_open($cmd, [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'bl-server-out.log', 'a'],
    2 => ['file', $serverErrLog, 'a'],
], $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}

$jarReader = tempnam(sys_get_temp_dir(), 'bl_reader_');
$jarOwner = tempnam(sys_get_temp_dir(), 'bl_owner_');
$jarMod = tempnam(sys_get_temp_dir(), 'bl_mod_');
$jarAnon = tempnam(sys_get_temp_dir(), 'bl_anon_');

$rlDir = $root . '/storage/cache/rate-limit';
if (is_dir($rlDir)) {
    foreach (glob($rlDir . '/*.json') ?: [] as $f) {
        @unlink($f);
    }
}

register_shutdown_function(function () use ($proc, $jarReader, $jarOwner, $jarMod, $jarAnon, $serverErrLog) {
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
    @unlink($jarReader);
    @unlink($jarOwner);
    @unlink($jarMod);
    @unlink($jarAnon);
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

    return ['code' => $code, 'body' => $raw === false ? '' : substr($raw, $hsize), 'location' => $location];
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
ok($ready, 'the journey server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

$pdo = Connection::getInstance();
$uidReader = 0;
$uidOwner = 0;
$uidMod = 0;
$writIds = [];

try {
    $pw = 'JourneyPass1!';
    $mkUser = static function (string $tag) use ($run, $pw): int {
        return (int) User::create([
            'username' => "bl{$tag}_" . $run, 'handle' => "bl{$tag}" . $run,
            'email' => "bl{$tag}_{$run}@example.invalid", 'password' => password_hash($pw, PASSWORD_BCRYPT),
        ]);
    };
    $uidReader = $mkUser('r');  // the reader who bookmarks
    $uidOwner = $mkUser('o');   // the content author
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
    ok($signIn($jarReader, "blr_{$run}@example.invalid", $pw), 'the reader signs in');
    ok($signIn($jarOwner, "blo_{$run}@example.invalid", $pw), 'the owner signs in');

    $workflow = new WritWorkflow(new App\Events\EventDispatcher());
    $pub = $workflow->createDraft($uidOwner, "Journey fixture {$run}: a public writ to bookmark.");
    $workflow->publish((int) $pub['id'], $uidOwner, WritWorkflow::VISIBILITY_PUBLIC);
    $priv = $workflow->createDraft($uidOwner, "Journey fixture {$run}: a private writ.");
    $workflow->publish((int) $priv['id'], $uidOwner, WritWorkflow::VISIBILITY_PRIVATE);
    $writIds = [(int) $pub['id'], (int) $priv['id']];
    $pubId = (string) $pub['public_id'];
    $privId = (string) $priv['public_id'];

    // A CSRF token sourced from a page that always renders a form for the
    // signed-in reader (the detail page of a public writ). The token is
    // session-stable and reusable, so it is captured once here - while the
    // fixture writ is still public - and reused; later steps must not re-source
    // it from a page a restriction may have turned into a 404.
    $readerToken = static fn (): string => (string) extract_csrf((string) http_req('GET', $base . '/writs/' . $pubId, [], $jarReader)['body']);
    $rtEarly = $readerToken();

    // ---- BL-01: discovery -> bookmark (the save transition + saved state).
    $discovery = http_req('GET', $base . '/writs/' . $pubId, [], $jarReader);
    ok($discovery['code'] === 200 && str_contains((string) $discovery['body'], 'Save Bookmark'),
        'BL-01a discovery: the reader reaches the writ and sees the save control',
        ['code' => $discovery['code']]);
    $save = http_req('POST', $base . '/bookmarks/' . $pubId, ['_token' => $readerToken()], $jarReader);
    $afterSave = http_req('GET', $base . '/writs/' . $pubId, [], $jarReader);
    ok(in_array($save['code'], [302, 303], true)
        && Bookmark::isBookmarked($uidReader, (int) $pub['id'])
        && str_contains((string) $afterSave['body'], 'Remove Bookmark')
        && ! str_contains((string) $afterSave['body'], 'Save Bookmark'),
        'BL-01b the save transition works and the detail page reflects the saved state',
        ['code' => $save['code'], 'saved' => Bookmark::isBookmarked($uidReader, (int) $pub['id'])]);

    // ---- BL-02: bookmark -> library (the item appears).
    $library = http_req('GET', $base . '/bookmarks', [], $jarReader);
    ok($library['code'] === 200 && str_contains((string) $library['body'], 'My Library')
        && str_contains((string) $library['body'], "Journey fixture {$run}"),
        'BL-02 the saved item appears in the reader\'s library',
        ['code' => $library['code']]);

    // ---- BL-03: library -> authorised access (the destination re-authorises).
    $fromLibrary = http_req('GET', $base . '/writs/' . $pubId, [], $jarReader);
    ok($fromLibrary['code'] === 200,
        'BL-03 the library item leads to a destination that serves content the viewer may read',
        ['code' => $fromLibrary['code']]);

    // ---- BL-04: authorised access -> remove (the remove transition).
    $remove = http_req('POST', $base . '/bookmarks/' . $pubId . '/delete', ['_token' => $readerToken()], $jarReader);
    $libraryAfter = http_req('GET', $base . '/bookmarks', [], $jarReader);
    $pageAfter = http_req('GET', $base . '/writs/' . $pubId, [], $jarReader);
    ok(in_array($remove['code'], [302, 303], true)
        && ! Bookmark::isBookmarked($uidReader, (int) $pub['id'])
        && ! str_contains((string) $libraryAfter['body'], "Journey fixture {$run}")
        && str_contains((string) $pageAfter['body'], 'Save Bookmark'),
        'BL-04 the remove transition works: the item leaves the library and the page reverts to save',
        ['code' => $remove['code'], 'saved' => Bookmark::isBookmarked($uidReader, (int) $pub['id'])]);

    // ---- BL-05: adversarial at discovery (private content is not bookmarkable).
    $privPage = http_req('GET', $base . '/writs/' . $privId, [], $jarReader);
    $privSave = http_req('POST', $base . '/bookmarks/' . $privId, ['_token' => $readerToken()], $jarReader);
    ok($privPage['code'] === 404 && ! Bookmark::isBookmarked($uidReader, (int) $priv['id']),
        'BL-05 a reader cannot bookmark content they may not read (the save is refused, the page 404s)',
        ['page' => $privPage['code'], 'saved' => Bookmark::isBookmarked($uidReader, (int) $priv['id'])]);

    // ---- BL-06: adversarial at the library (a bookmark whose content became restricted).
    Bookmark::create(['user_id' => $uidReader, 'writ_id' => (int) $pub['id']]);
    ModerationService::restrict('writ', (int) $pub['id'], $uidMod, 'BL fixture restriction');
    $libraryRestricted = http_req('GET', $base . '/bookmarks', [], $jarReader);
    $pageRestricted = http_req('GET', $base . '/writs/' . $pubId, [], $jarReader);
    ok(! str_contains((string) $libraryRestricted['body'], "Journey fixture {$run}")
        && $pageRestricted['code'] === 404,
        'BL-06 a bookmark whose content became restricted grants no access (library drops it, page 404s)',
        ['library_has' => str_contains((string) $libraryRestricted['body'], "Journey fixture {$run}"), 'page' => $pageRestricted['code']]);
    // Clean the restricted bookmark so it does not linger.
    Bookmark::remove($uidReader, (int) $pub['id']);

    // ---- BL-07: adversarial at the endpoints (unauthenticated + CSRF-less).
    $anonSave = http_req('POST', $base . '/bookmarks/' . $pubId, ['_token' => 'x'], $jarAnon);
    $anonRemove = http_req('POST', $base . '/bookmarks/' . $pubId . '/delete', ['_token' => 'x'], $jarAnon);
    // A signed-in reader posting without a valid token.
    $csrflessRemove = http_req('POST', $base . '/bookmarks/' . $pubId . '/delete', ['_token' => 'invalid'], $jarReader);
    ok($anonSave['code'] === 401 && $anonRemove['code'] === 401 && $csrflessRemove['code'] === 403,
        'BL-07 unauthenticated save/remove are refused (401) and a CSRF-less request is refused (403)',
        ['anon_save' => $anonSave['code'], 'anon_remove' => $anonRemove['code'], 'csrfless' => $csrflessRemove['code']]);

    // ---- BL-08: adversarial across users (isolation + scoped remove).
    // The owner bookmarks their own writ; the reader's library must not show it,
    // and the reader cannot remove the owner's bookmark.
    Bookmark::create(['user_id' => $uidOwner, 'writ_id' => (int) $pub['id']]);
    $readerLibrary = array_map(static fn ($w) => (int) $w->id, Bookmark::forUser($uidReader));
    // The reader's token is the one captured while the fixture was still
    // public (BL-06 restricted it, so re-sourcing would 404); it is still
    // valid - the CSRF token is session-stable, not single-use.
    $readerRemove = http_req('POST', $base . '/bookmarks/' . $pubId . '/delete', ['_token' => $rtEarly], $jarReader);
    $ownerStillSaved = Bookmark::isBookmarked($uidOwner, (int) $pub['id']);
    ok(! in_array((int) $pub['id'], $readerLibrary, true) && $ownerStillSaved,
        'BL-08 one user\'s library never shows another\'s saves, and one cannot remove another\'s bookmark',
        ['reader_sees_owner_save' => in_array((int) $pub['id'], $readerLibrary, true), 'owner_still_saved' => $ownerStillSaved]);

    // ---- cleanup.
    try {
        $writIn = implode(',', array_map('intval', $writIds));
        $usersIn = implode(',', array_map('intval', [$uidReader, $uidOwner, $uidMod]));
        $pdo->exec("DELETE FROM bookmarks WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM moderated_subjects WHERE subject_type = 'writ' AND subject_id IN ($writIn)");
        $pdo->exec("DELETE FROM writ_versions WHERE writ_id IN ($writIn)");
        $pdo->exec("DELETE FROM domain_events WHERE actor_id IN ($usersIn) OR subject_id IN ($writIn)");
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM user_roles WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM writs WHERE id IN ($writIn)");
        $pdo->exec("DELETE FROM users WHERE id IN ($usersIn)");
    } catch (\Throwable $e) {
        cleanupFail('row cleanup: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
    try {
        $pdo2 = Connection::getInstance();
        $pdo2->exec("DELETE FROM bookmarks WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'bl%\\_" . $run . "@example.invalid')");
        $pdo2->exec("DELETE FROM writs WHERE content LIKE '%{$run}%'");
        $pdo2->exec("DELETE FROM users WHERE email LIKE 'bl%\\_" . $run . "@example.invalid'");
    } catch (\Throwable $e2) {
        cleanupFail('emergency cleanup: ' . $e2->getMessage());
    }
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);