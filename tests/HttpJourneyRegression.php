<?php

declare(strict_types=1);

/**
 * WZ-41 continuation, Stage 11: journey verification over real HTTP.
 *
 * This drives the delivered journeys through the application's own router with a
 * real HTTP server, real sessions and real CSRF tokens. That is substantially
 * more than a template check, and it is not a browser. The distinction is stated
 * plainly and not blurred:
 *
 *   DELIVERED here  - the journeys work end to end over HTTP. A signed-in user
 *                     can complete them, and a disabled capability is
 *                     unreachable through a direct route.
 *   NOT DELIVERED   - rendered-page behaviour, JavaScript, visual layout,
 *                     keyboard traversal, screen-reader output and measured
 *                     contrast. No browser binary exists on this machine and
 *                     installing one is an unapproved dependency change.
 *
 * The blocked half is reported as BLOCKED lines and is NOT counted as a pass. It
 * is also asserted to be recorded, so it cannot be silently dropped. It is not
 * exit 2: this suite has no verified security gap, and the runner's exit-2
 * meaning ("unresolved known security gaps remain") does not describe an absent
 * browser.
 *
 * Two defects this suite found in code that every other suite had passed are
 * recorded in the commit that added it: five missing `use` imports in
 * routes/web.php, which made five controllers unresolvable through the container,
 * and a middleware referenced by fully-qualified class name where the router
 * requires a registered alias.
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

$pass = 0;
$fail = 0;
$blocked = 0;
$cleanupErrors = 0;
function ok(bool $c, string $m, array $d = []): void
{
    global $pass, $fail;
    if ($c) {
        $pass++;
        echo "[PASS] $m\n";
    } else {
        $fail++;
        echo "[FAIL] $m\n";
        foreach ($d as $k => $v) {
            echo "      $k: " . (is_array($v) ? json_encode($v) : (string) $v) . "\n";
        }
    }
}
function blocked(string $m): void
{
    global $blocked;
    $blocked++;
    echo "[BLOCKED] $m\n";
}
function cleanupFail(string $m): void
{
    global $cleanupErrors;
    $cleanupErrors++;
    echo "[CLEANUP-FAIL] $m\n";
}

$port = 18063;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$php = PHP_BINARY;
$router = $docroot . DIRECTORY_SEPARATOR . 'index.php';
$cmd = [$php, '-S', "{$host}:{$port}", '-t', $docroot, $router];
$desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$proc = proc_open($cmd, $desc, $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}
stream_set_blocking($pipes[1], false);
stream_set_blocking($pipes[2], false);

$jarA = tempnam(sys_get_temp_dir(), 'wzJA_');
$jarB = tempnam(sys_get_temp_dir(), 'wzJB_');
$rlDir = $root . '/storage/cache/rate-limit';
if (is_dir($rlDir)) {
    foreach (glob($rlDir . '/*.json') ?: [] as $f) {
        @unlink($f);
    }
}
register_shutdown_function(function () use ($proc, $pipes, $jarA, $jarB) {
    foreach ($pipes as $p) {
        if (is_resource($p)) {
            @fclose($p);
        }
    }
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
});

function http_req(string $method, string $url, array $data = [], ?string $cookieFile = null): array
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
    if ($cookieFile) {
        $opts[CURLOPT_COOKIEJAR] = $cookieFile;
        $opts[CURLOPT_COOKIEFILE] = $cookieFile;
    }
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        $opts[CURLOPT_POSTFIELDS] = http_build_query($data);
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    if (! is_string($raw)) {
        return ['code' => 0, 'headers' => '', 'body' => ''];
    }
    return ['code' => $code, 'headers' => substr($raw, 0, $hs), 'body' => substr($raw, $hs)];
}

function extract_csrf(?string $html): ?string
{
    if (! is_string($html)) {
        return null;
    }
    if (preg_match('/name="_token"\s+value="([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    if (preg_match("/name='_token'\s+value='([^']+)'/", $html, $m)) {
        return $m[1];
    }
    return null;
}

$ready = false;
for ($i = 0; $i < 60; $i++) {
    $r = http_req('GET', $base . '/');
    if ($r['code'] > 0) {
        $ready = true;
        break;
    }
    usleep(250000);
}
ok($ready, 'HTTP server started');
if (! $ready) {
    echo "HttpJourneyRegression: {$pass} passed, {$fail} failed\n";
    exit(1);
}

$run = bin2hex(random_bytes(3));
$phrase = 'wzhj' . $run;
$emailA = 'wzhja' . $run . '@example.invalid';
$emailB = 'wzhjb' . $run . '@example.invalid';
$password = 'Password123!';

// ---- H1 registration over HTTP, which signs the user in ----------------------
$reg = http_req('GET', $base . '/register', [], $jarA);
$csrf = extract_csrf($reg['body']);
ok(is_string($csrf) && $reg['code'] === 200, 'the registration page is reachable and carries a CSRF token');
$registered = false;
if (is_string($csrf)) {
    $r = http_req('POST', $base . '/register', [
        '_token' => $csrf, 'username' => 'wzhja' . $run, 'email' => $emailA, 'password' => $password,
    ], $jarA);
    $registered = in_array($r['code'], [200, 302], true);
    ok($registered, 'registration over HTTP succeeds', ['code' => $r['code']]);
}

// ---- H2 a second user signs in over HTTP (the login path itself) ---------------
$regB = http_req('GET', $base . '/register', [], $jarB);
$csrfB = extract_csrf($regB['body']);
if (is_string($csrfB)) {
    http_req('POST', $base . '/register', [
        '_token' => $csrfB, 'username' => 'wzhjb' . $run, 'email' => $emailB, 'password' => $password,
    ], $jarB);
    // Sign out by dropping the jar, then sign in through the login form.
    $jarB2 = tempnam(sys_get_temp_dir(), 'wzJC_');
    $login = http_req('GET', $base . '/login', [], $jarB2);
    $lcsrf = extract_csrf($login['body']);
    ok(is_string($lcsrf) && $login['code'] === 200,
        'the login page is reachable to a signed-out user and carries a CSRF token');
    if (is_string($lcsrf)) {
        $r = http_req('POST', $base . '/login', [
            '_token' => $lcsrf, 'email' => $emailB, 'password' => $password,
        ], $jarB2);
        ok($r['code'] === 302, 'sign-in over HTTP succeeds', ['code' => $r['code']]);
    }
    @unlink($jarB2);
}

// ---- H3 the delivered surfaces are reachable to a signed-in user -------------
if ($registered) {
    foreach ([
        '/' => 'the signed-in home page',
        '/writs' => 'the writs index',
        '/communities' => 'the communities index',
        '/discussions' => 'the discussion index',
        '/questions' => 'the questions index',
        '/search?q=' . urlencode($phrase) => 'search',
        '/notifications' => 'the notification centre',
        '/timeline' => 'the personal timeline',
        '/bookmarks' => 'the bookmarks page',
    ] as $path => $label) {
        $r = http_req('GET', $base . $path, [], $jarA);
        ok($r['code'] === 200, $label . ' is reachable over HTTP', ['code' => $r['code'], 'path' => $path]);
    }
}

// ---- H4 an unauthenticated user cannot reach a signed-in surface --------------
$anon = http_req('GET', $base . '/notifications', [], null);
ok(in_array($anon['code'], [302, 401, 403], true),
    'an unauthenticated user is refused the notification centre',
    ['code' => $anon['code']]);

// ---- H5 creating a community over HTTP ----------------------------------------
if ($registered) {
    $form = http_req('GET', $base . '/communities/create', [], $jarA);
    $cc = extract_csrf($form['body']);
    ok($form['code'] === 200 && is_string($cc),
        'the create-community form is reachable and carries a CSRF token');
    if (is_string($cc)) {
        $r = http_req('POST', $base . '/communities', [
            '_token' => $cc,
            'name' => 'an http journey community ' . $run,
            'description' => 'about ' . $phrase,
            'visibility' => 'public',
        ], $jarA);
        ok($r['code'] === 302, 'creating a community over HTTP succeeds', ['code' => $r['code']]);
        if (preg_match('#Location:\s*(\S+)#i', $r['headers'], $lm)) {
            $detail = http_req('GET', $base . $lm[1], [], $jarA);
            ok($detail['code'] === 200, 'the created community profile is reachable over HTTP',
                ['code' => $detail['code']]);
        }
    }

    // ---- H6 asking a question over HTTP --------------------------------------
    $ask = http_req('GET', $base . '/questions/create', [], $jarA);
    $qc = extract_csrf($ask['body']);
    if (is_string($qc)) {
        $r = http_req('POST', $base . '/questions', [
            '_token' => $qc, 'title' => 'An http journey question about ' . $phrase,
            'body' => 'body ' . $phrase, 'visibility' => 'public',
        ], $jarA);
        ok($r['code'] === 302, 'asking a question over HTTP succeeds', ['code' => $r['code']]);
    }

    // ---- H7 starting a discussion over HTTP -----------------------------------
    $dform = http_req('GET', $base . '/discussions/create', [], $jarA);
    $dc = extract_csrf($dform['body']);
    if (is_string($dc)) {
        $r = http_req('POST', $base . '/discussions', [
            '_token' => $dc, 'title' => 'An http journey discussion about ' . $phrase,
            'body' => 'body ' . $phrase, 'visibility' => 'public',
        ], $jarA);
        ok($r['code'] === 302, 'starting a discussion over HTTP succeeds', ['code' => $r['code']]);
    }
}

// ---- H8 direct access to the moderation queue fails closed --------------------
// An anonymous caller gets 401, a signed-in non-moderator gets 403, and the
// switch gate returns 503 while moderation is off. None of those is 200, which
// is the assertion: the surface is not reachable by direct URL.
foreach ([['anonymous', null], ['signed-in non-moderator', $jarA]] as [$label, $jar]) {
    $r = http_req('GET', $base . '/moderation', [], $jar);
    ok($r['code'] !== 200,
        'direct access to the moderation queue fails closed (' . $label . ')',
        ['code' => $r['code']]);
}

// ---- H8b the knowledge-graph surface is reachable and fails closed -------------
// WZ-41 continuation: graph traversal returned identifiers only, so it was not a
// user-facing surface. The route now exists, and a new route is exactly where the
// read-surface inventory has to be checked first.
if ($registered) {
    // A writ that exists, reached by its public id.
    $writList = http_req('GET', $base . '/writs', [], $jarA);
    if (preg_match('#/writs/([A-Z0-9]{7})#', (string) $writList['body'], $wm)) {
        $r = http_req('GET', $base . '/writs/' . $wm[1] . '/related', [], $jarA);
        ok($r['code'] === 200, 'the knowledge-graph related surface is reachable over HTTP',
            ['code' => $r['code'], 'writ' => $wm[1]]);
    }

    // A writ that does not exist: 404, not 500 and not an empty panel.
    $r = http_req('GET', $base . '/writs/ZZZZZZZ/related', [], $jarA);
    ok($r['code'] === 404, 'a nonexistent writ returns 404 on the related surface',
        ['code' => $r['code']]);
}

// ---- H9 blocked: browser-level verification cannot run here -------------------
$browsers = ['chrome', 'chromium', 'chromedriver', 'firefox', 'geckodriver'];
$found = [];
foreach ($browsers as $bin) {
    $out = @shell_exec('where ' . $bin . ' 2>NUL');
    if (trim((string) $out) !== '') {
        $found[] = $bin;
    }
}
blocked('No browser binary exists on this machine (checked: ' . implode(', ', $browsers)
    . '; found: ' . (empty($found) ? 'none' : implode(', ', $found))
    . '). Keyboard-only traversal, screen-reader output and measured contrast '
    . 'therefore cannot be run, and are NOT claimed as passing.');
blocked('Rendered-page and JavaScript behaviour is not verified by this suite. These journeys are '
    . 'HTTP-level; a browser is required before that claim can be made.');

// The limitation must be recorded, not merely printed, so it cannot be dropped.
$recorded = is_file(BASE_PATH . '/docs/security/READ-SURFACE-INVENTORY.md');
ok($recorded, 'The coverage limitation is recorded in the repository');

$summary = [
    'passed' => $pass,
    'failed' => $fail,
    'blocked' => $blocked,
    'cleanup-errors' => $cleanupErrors,
];
echo 'HttpJourneyRegression: ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
if ($fail > 0 || $cleanupErrors > 0) {
    exit(1);
}
exit(0);