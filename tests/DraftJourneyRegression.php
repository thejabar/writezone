<?php

declare(strict_types=1);

/**
 * WZ-AZ-24 / WP-09: the creator draft interface (batch 1 of the master
 * execution programme).
 *
 * The draft lifecycle over the authoritative workflow (D-006 - no competing
 * write path): save -> manage -> edit -> publish / archive / delete, with
 * the T-01 conventions, the publishing gate, ownership refusals and the
 * WP-01 version guarantee verified on every new path.
 *
 *   DJ-01  the draft-save journey: save -> listed -> not public
 *   DJ-02  the management surface is owner-only
 *   DJ-03  the owner edits a draft (versions recorded)
 *   DJ-04  publish-from-draft makes the writ public (event recorded)
 *   DJ-05  archive-from-draft leaves the public surfaces (event recorded)
 *   DJ-06  ownership refusals: a stranger cannot drive another's draft
 *   DJ-07  the publishing gate governs the whole surface (503/refusals/nav)
 *   DJ-08  T-01 conventions: a restricted owner draft is hidden from everyone
 *   DJ-09  an empty draft is refused (no row)
 *   DJ-10  publishing an already-published writ is refused
 *   DJ-11  the draft routes enforce CSRF
 *   DJ-12  the WP-01 version guarantee holds on the new paths
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Models\User;
use App\Models\Writ;
use App\Services\FeatureSwitches;
use App\Services\ModerationService;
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
$port = 18130;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$cmd = [PHP_BINARY, '-S', "{$host}:{$port}", '-t', $docroot, $docroot . DIRECTORY_SEPARATOR . 'index.php'];

$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'dj-server-err.log';
@unlink($serverErrLog);
$proc = proc_open($cmd, [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'dj-server-out.log', 'a'],
    2 => ['file', $serverErrLog, 'a'],
], $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}

$jarAuthor = tempnam(sys_get_temp_dir(), 'dj_author_');
$jarStranger = tempnam(sys_get_temp_dir(), 'dj_stranger_');

// The aggregate convention: a fresh limiter budget (the login profile is
// per-IP; earlier suites in a run log in from the same address).
$rlDir = $root . '/storage/cache/rate-limit';
if (is_dir($rlDir)) {
    foreach (glob($rlDir . '/*.json') ?: [] as $f) {
        @unlink($f);
    }
}

register_shutdown_function(function () use ($proc, $jarAuthor, $jarStranger, $serverErrLog) {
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
    @unlink($jarAuthor);
    @unlink($jarStranger);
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
ok($ready, 'the draft-journey server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

$pdo = Connection::getInstance();
$uidAuthor = 0;
$uidStranger = 0;
$uidMod = 0;
$writIds = [];

try {
    $pw = 'DraftJourney1!';
    $mkUser = static function (string $tag) use ($run, $pw): int {
        return (int) User::create([
            'username' => "dj{$tag}_" . $run, 'handle' => "dj{$tag}" . $run,
            'email' => "dj{$tag}_{$run}@example.invalid", 'password' => password_hash($pw, PASSWORD_BCRYPT),
        ]);
    };
    $uidAuthor = $mkUser('a');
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
    ok($signIn($jarAuthor, "dja_{$run}@example.invalid", $pw), 'the author signs in');
    ok($signIn($jarStranger, "djs_{$run}@example.invalid", $pw), 'the stranger signs in');

    $draftOf = static function (string $jar, string $content) use ($base): ?string {
        $form = http_req('GET', $base . '/writs/create', [], $jar);
        $res = http_req('POST', $base . '/writs/draft', [
            '_token' => (string) extract_csrf((string) $form['body']),
            'content' => $content,
        ], $jar);

        return $res['code'] === 302 ? $res['location'] : null;
    };

    $findDraft = static function (int $userId, string $needle) use ($pdo): ?object {
        $rows = Writ::draftsFor($userId);
        foreach ($rows as $row) {
            if (str_contains((string) $row->content, $needle)) {
                return $row;
            }
        }

        return null;
    };

    // ---- DJ-01: the draft-save journey.
    $draft1 = $draftOf($jarAuthor, "Draft one {$run}: work in progress.");
    ok($draft1 === '/writs/drafts', 'DJ-01a saving a draft redirects to the management surface',
        ['location' => $draft1]);
    $row = $findDraft($uidAuthor, "Draft one {$run}");
    ok($row !== null && $row->status === 'draft', 'DJ-01b the draft is listed for its owner in draft state',
        ['found' => $row !== null]);
    $writIds[] = (int) ($row->id ?? 0);
    $strangerView = http_req('GET', $base . '/writs/' . $row->public_id, [], $jarStranger);
    ok($strangerView['code'] === 404, 'DJ-01c the draft is not public (a stranger gets the concealment 404)',
        ['code' => $strangerView['code']]);
    $writsIndex = http_req('GET', $base . '/writs', [], $jarStranger);
    ok(! str_contains((string) $writsIndex['body'], "Draft one {$run}"),
        'DJ-01d the draft is absent from the public writs listing');

    // ---- DJ-02: the management surface is owner-only.
    $strangerDrafts = http_req('GET', $base . '/writs/drafts', [], $jarStranger);
    ok($strangerDrafts['code'] === 200 && ! str_contains((string) $strangerDrafts['body'], "Draft one {$run}"),
        'DJ-02 the stranger\'s management surface does not show the author\'s drafts');

    // ---- DJ-03: the owner edits a draft (versions recorded).
    $editForm = http_req('GET', $base . '/writs/' . $row->public_id . '/edit', [], $jarAuthor);
    ok($editForm['code'] === 200, 'DJ-03a the owner reaches the draft edit form', ['code' => $editForm['code']]);
    $edited = http_req('POST', $base . '/writs/' . $row->public_id . '/update', [
        '_token' => (string) extract_csrf((string) $editForm['body']),
        'content' => "Draft one {$run}: revised content.",
    ], $jarAuthor);
    ok(in_array($edited['code'], [302, 303], true), 'DJ-03b the edit posts successfully', ['code' => $edited['code']]);
    $versions = $pdo->prepare('SELECT COUNT(*) FROM writ_versions WHERE writ_id = :w');
    $versions->execute([':w' => (int) $row->id]);
    ok((int) $versions->fetchColumn() >= 2,
        'DJ-03c the draft edit recorded its versions (WP-01 guarantee on the new path)');

    // ---- DJ-04: publish-from-draft.
    $publishForm = http_req('GET', $base . '/writs/drafts', [], $jarAuthor);
    $pubToken = extract_csrf((string) $publishForm['body']);
    $pub = http_req('POST', $base . '/writs/' . $row->public_id . '/publish', [
        '_token' => (string) $pubToken,
    ], $jarAuthor);
    ok(in_array($pub['code'], [302, 303], true) && $pub['location'] === '/writs/' . $row->public_id,
        'DJ-04a publishing a draft redirects to the published writ',
        ['code' => $pub['code'], 'location' => $pub['location']]);
    $strangerAfter = http_req('GET', $base . '/writs/' . $row->public_id, [], $jarStranger);
    ok($strangerAfter['code'] === 200 && str_contains((string) $strangerAfter['body'], 'revised content'),
        'DJ-04b the published writ is public to a stranger',
        ['code' => $strangerAfter['code']]);
    // The event is located by its metadata columns (name + actor + subject),
    // not by payload shape - the contract the event reader pins.
    $evStmt = $pdo->prepare("SELECT COUNT(*) FROM domain_events WHERE name = 'writ.published' AND actor_id = :a AND subject_id = :w AND subject_type = 'writ'");
    $evStmt->execute([':a' => $uidAuthor, ':w' => (int) $row->id]);
    $evCount = (int) $evStmt->fetchColumn();
    ok($evCount >= 1, 'DJ-04c the durable publish event was recorded', ['events' => $evCount]);

    // ---- DJ-05: archive-from-draft (a second draft, edited then archived).
    $draft2 = $draftOf($jarAuthor, "Draft two {$run}: to be archived.");
    $row2 = $findDraft($uidAuthor, "Draft two {$run}");
    $writIds[] = (int) ($row2->id ?? 0);
    $edit2Form = http_req('GET', $base . '/writs/' . $row2->public_id . '/edit', [], $jarAuthor);
    http_req('POST', $base . '/writs/' . $row2->public_id . '/update', [
        '_token' => (string) extract_csrf((string) $edit2Form['body']),
        'content' => "Draft two {$run}: revised before archive.",
    ], $jarAuthor);
    $archToken = extract_csrf((string) http_req('GET', $base . '/writs/drafts', [], $jarAuthor)['body']);
    $arch = http_req('POST', $base . '/writs/' . $row2->public_id . '/archive', [
        '_token' => (string) $archToken,
    ], $jarAuthor);
    ok(in_array($arch['code'], [302, 303], true), 'DJ-05a archiving a draft succeeds', ['code' => $arch['code']]);
    ok($findDraft($uidAuthor, "Draft two {$run}") === null,
        'DJ-05b the archived draft leaves the management listing');
    $archEv = $pdo->prepare("SELECT COUNT(*) FROM domain_events WHERE name = 'writ.archived' AND actor_id = :a AND subject_id = :w AND subject_type = 'writ'");
    $archEv->execute([':a' => $uidAuthor, ':w' => (int) $row2->id]);
    ok((int) $archEv->fetchColumn() >= 1, 'DJ-05c the durable archive event was recorded');

    // ---- DJ-06: ownership refusals. The refusal convention is the policy's
    // redirect-to-/writs with a flash error. NOTE the environment fact this
    // suite established the hard way: under the php -S built-in server any
    // response carrying a Location header is delivered as 302 regardless of
    // the http_response_code() set before it - the codebase's
    // Response::redirect($url, 403) therefore surfaces as 302 under php -S
    // (and as 403 under FPM/Apache). The security invariant is what matters
    // and what is asserted here: the action is refused (redirect to the
    // neutral page, never a success destination) and the draft survives
    // every attempt untouched. The workflow re-checks ownership
    // independently of the policy, so even a broken policy could not let a
    // stranger through.
    $draft3 = $draftOf($jarAuthor, "Draft three {$run}: stranger bait.");
    $row3 = $findDraft($uidAuthor, "Draft three {$run}");
    $writIds[] = (int) ($row3->id ?? 0);
    $sToken = extract_csrf((string) http_req('GET', $base . '/writs/drafts', [], $jarStranger)['body']);
    $sPub = http_req('POST', $base . '/writs/' . $row3->public_id . '/publish', ['_token' => (string) $sToken], $jarStranger);
    $sArch = http_req('POST', $base . '/writs/' . $row3->public_id . '/archive', ['_token' => (string) $sToken], $jarStranger);
    $sUpd = http_req('POST', $base . '/writs/' . $row3->public_id . '/update', ['_token' => (string) $sToken, 'content' => 'stranger overwrite'], $jarStranger);
    $sDel = http_req('POST', $base . '/writs/' . $row3->public_id . '/delete', ['_token' => (string) $sToken], $jarStranger);
    $refused = static fn (array $r): bool => $r['code'] === 302 && $r['location'] === '/writs';
    ok($refused($sPub), 'DJ-06a the stranger cannot publish the author\'s draft (refused to the neutral page)',
        ['code' => $sPub['code'], 'location' => $sPub['location']]);
    ok($refused($sArch), 'DJ-06a2 the stranger cannot archive the author\'s draft (refused)',
        ['code' => $sArch['code'], 'location' => $sArch['location']]);
    ok($refused($sUpd), 'DJ-06b the stranger cannot update the author\'s draft (refused)',
        ['code' => $sUpd['code'], 'location' => $sUpd['location']]);
    ok($refused($sDel), 'DJ-06c the stranger cannot delete the author\'s draft (refused)',
        ['code' => $sDel['code'], 'location' => $sDel['location']]);
    // The draft survived every stranger attempt, unchanged.
    $survivor = $findDraft($uidAuthor, "Draft three {$run}");
    ok($survivor !== null && $survivor->status === 'draft'
        && ! str_contains((string) $survivor->content, 'stranger overwrite'),
        'DJ-06d the author\'s draft is intact and unchanged after the refusal attempts');

    // ---- DJ-07: the publishing gate governs the whole surface.
    // The CSRF token is session-stable, so it is taken BEFORE the switch
    // goes off (the form pages refuse with 503 while it is off, and the
    // CSRF middleware runs before the controller's gate check - a missing
    // token would prove CSRF, not the gate).
    $switchBefore = FeatureSwitches::enabled('publishing.enabled');
    $preOffToken = (string) extract_csrf((string) http_req('GET', $base . '/writs/drafts', [], $jarAuthor)['body']);
    FeatureSwitches::set('publishing.enabled', false, $uidMod, 'DJ fixture', 'WZ-AZ-24');
    $draftsOff = http_req('GET', $base . '/writs/drafts', [], $jarAuthor);
    $saveOff = http_req('POST', $base . '/writs/draft', [
        '_token' => $preOffToken,
        'content' => "Should not save {$run}",
    ], $jarAuthor);
    $pubOff = http_req('POST', $base . '/writs/' . $row3->public_id . '/publish', [
        '_token' => $preOffToken,
    ], $jarAuthor);
    $navOff = \App\Services\Navigation::entries(true);
    $draftsNavOff = array_filter($navOff, static fn ($e) => ($e['label'] ?? '') === 'Drafts');
    FeatureSwitches::set('publishing.enabled', $switchBefore, $uidMod, 'DJ fixture restore', 'WZ-AZ-24');
    ok($draftsOff['code'] === 503, 'DJ-07a the management surface refuses while publishing is off',
        ['code' => $draftsOff['code']]);
    ok($saveOff['location'] !== '/writs/drafts',
        'DJ-07b draft save is refused while publishing is off (redirected away, never to the surface)',
        ['code' => $saveOff['code'], 'location' => $saveOff['location']]);
    ok($pubOff['location'] !== '/writs/' . $row3->public_id,
        'DJ-07b2 publish is refused while publishing is off (redirected away)',
        ['code' => $pubOff['code'], 'location' => $pubOff['location']]);
    ok(count($draftsNavOff) === 0, 'DJ-07c the navigation omits the entry (G4 discipline)',
        ['entries' => count($draftsNavOff)]);
    $navOn = \App\Services\Navigation::entries(true);
    $draftsNavOn = array_filter($navOn, static fn ($e) => ($e['label'] ?? '') === 'Drafts');
    ok(count($draftsNavOn) === 1, 'DJ-07d the navigation carries the entry while publishing is on');

    // ---- DJ-08: T-01 conventions - a restricted owner draft is hidden from everyone.
    $draft4 = $draftOf($jarAuthor, "Draft four {$run}: to be restricted.");
    $row4 = $findDraft($uidAuthor, "Draft four {$run}");
    $writIds[] = (int) ($row4->id ?? 0);
    ModerationService::restrict('writ', (int) $row4->id, $uidMod, 'DJ fixture restriction');
    ok($findDraft($uidAuthor, "Draft four {$run}") === null,
        'DJ-08a the restricted owner draft leaves the management listing (T-01: hidden from everyone including the author)');
    $ownerView = http_req('GET', $base . '/writs/' . $row4->public_id, [], $jarAuthor);
    ok($ownerView['code'] === 404, 'DJ-08b the restricted draft page is a concealment 404 even for its owner',
        ['code' => $ownerView['code']]);

    // ---- DJ-09: an empty draft is refused (no row).
    $draftCountBefore = Writ::draftsFor($uidAuthor);
    $createPage = http_req('GET', $base . '/writs/create', [], $jarAuthor);
    http_req('POST', $base . '/writs/draft', [
        '_token' => (string) extract_csrf((string) $createPage['body']),
        'content' => '   ',
    ], $jarAuthor);
    ok(count(Writ::draftsFor($uidAuthor)) === count($draftCountBefore),
        'DJ-09 an empty draft is refused and no row appears');

    // ---- DJ-10: publishing an already-published writ is refused (the
    // workflow is lifecycle-once): the refusal redirects away from the
    // writ page, and the writ stays published.
    $rePubToken = extract_csrf((string) http_req('GET', $base . '/writs/drafts', [], $jarAuthor)['body']);
    $rePub = http_req('POST', $base . '/writs/' . $row->public_id . '/publish', [
        '_token' => (string) $rePubToken,
    ], $jarAuthor);
    $statusStmt = $pdo->prepare('SELECT status FROM writs WHERE id = :w');
    $statusStmt->execute([':w' => (int) $row->id]);
    ok($rePub['location'] !== '/writs/' . $row->public_id
        && (string) $statusStmt->fetchColumn() === 'published',
        'DJ-10 publishing an already-published writ is refused; the writ stays published',
        ['location' => $rePub['location']]);

    // ---- DJ-11: the draft routes enforce CSRF.
    $noToken = http_req('POST', $base . '/writs/draft', ['content' => "No token {$run}"], $jarAuthor);
    ok($noToken['code'] === 403, 'DJ-11 the draft route refuses a request without a CSRF token',
        ['code' => $noToken['code']]);

    // ---- DJ-12: the WP-01 version guarantee on the new paths.
    $verStmt = $pdo->prepare('SELECT COUNT(*) FROM writ_versions WHERE writ_id = :w');
    $verStmt->execute([':w' => (int) $row2->id]);
    $verCount = (int) $verStmt->fetchColumn();
    ok($verCount >= 3,
        'DJ-12 draft + edit + archive recorded every version (v1 draft, v2 edit, v3 archive)',
        ['versions' => $verCount]);

    // ---- cleanup.
    try {
        $writIn = $writIds === [] ? '0' : implode(',', array_map('intval', $writIds));
        $usersIn = implode(',', array_map('intval', [$uidAuthor, $uidStranger, $uidMod]));
        $pdo->exec("DELETE FROM writ_versions WHERE writ_id IN ($writIn)");
        $pdo->exec("DELETE FROM moderated_subjects WHERE subject_type = 'writ' AND subject_id IN ($writIn)");
        $pdo->exec("DELETE FROM domain_events WHERE actor_id IN ($usersIn)");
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
        $pdo2->exec("DELETE FROM users WHERE email LIKE 'dj%\\_" . $run . "@example.invalid'");
    } catch (\Throwable $e2) {
        cleanupFail('emergency cleanup: ' . $e2->getMessage());
    }
    try {
        // The switch is only ever toggled after the fixtures exist, so an
        // early failure needs no restore (and actor 0 would violate the
        // audit foreign key).
        if ($uidMod > 0) {
            FeatureSwitches::set('publishing.enabled', true, $uidMod, 'DJ fixture restore after failure', 'WZ-AZ-24');
        }
    } catch (\Throwable $e3) {
        cleanupFail('switch restore: ' . $e3->getMessage());
    }
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);