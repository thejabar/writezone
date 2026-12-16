<?php

declare(strict_types=1);

/**
 * WZ-AZ-20 / WP-13: the account lifecycle foundation (domain A).
 *
 * The reconciliation (WZ-AZ-19) identified account lifecycle as the
 * highest-priority outstanding requirement cluster: identity and account
 * lifecycle underpin nearly every other journey. This suite proves the
 * approved scope - password recovery, password change, and account closure
 * with a preservation retention policy (D-008) - at both the service boundary
 * and over real HTTP.
 *
 *   AL-01  recovery issues a token for an existing account, none for an unknown one
 *   AL-02  the token is stored hashed, never in the clear
 *   AL-03  recovery completes: the new password works
 *   AL-04  an expired token is refused
 *   AL-05  a used token is refused (replay)
 *   AL-06  a too-short password is refused
 *   AL-07  password change: wrong current refused; right current works; epoch stamped
 *   AL-08  closure: wrong password refused; right password closes + audits
 *   AL-09  closure is one-way: a second closure is refused
 *   AL-10  closure preserves content (ownership integrity, D-008)
 *   AL-11  the lifecycle audit records every transition
 *   AL-12  an unknown account's status resolves to closed (deny by default)
 *   AL-13  the forgot response is identical for known and unknown addresses
 *   AL-14  the full recovery works over HTTP (request -> token file -> reset -> login)
 *   AL-15  a closed account is refused at login generically and gets no session
 *   AL-16  the session epoch invalidates a session authenticated before a credential change
 *   AL-17  the account surface is auth-gated
 *   AL-18  the recovery endpoints are rate-limited (existing limiter infrastructure)
 *   AL-19  existing registration/login behaviour is intact
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Models\User;
use App\Models\Writ;
use App\Services\AccountService;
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
$port = 18127;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$cmd = [PHP_BINARY, '-S', "{$host}:{$port}", '-t', $docroot, $docroot . DIRECTORY_SEPARATOR . 'index.php'];

$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'al-server-err.log';
@unlink($serverErrLog);
$proc = proc_open($cmd, [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'al-server-out.log', 'a'],
    2 => ['file', $serverErrLog, 'a'],
], $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}

$jarA = tempnam(sys_get_temp_dir(), 'wzal_a_');
$jarB = tempnam(sys_get_temp_dir(), 'wzal_b_');
// A fresh jar for the epoch test: jarA carries a signed-in session from the
// HTTP recovery flow, and the login route is guest-only - a signed-in jar is
// redirected away from it instead of re-authenticating (the first run of this
// suite proved that the hard way: the "re-login" was a redirect, and the
// epoch test silently measured the previous user).
$jarC = tempnam(sys_get_temp_dir(), 'wzal_c_');
$rlDir = $root . '/storage/cache/rate-limit';
if (is_dir($rlDir)) {
    foreach (glob($rlDir . '/*.json') ?: [] as $f) {
        @unlink($f);
    }
}
$recoveryDir = $root . '/storage/recovery';
if (is_dir($recoveryDir)) {
    foreach (glob($recoveryDir . '/*.token') ?: [] as $f) {
        @unlink($f);
    }
}

register_shutdown_function(function () use ($proc, $jarA, $jarB, $jarC, $serverErrLog) {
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
    @unlink($jarC);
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
    if (preg_match("/name='_token'\s+value='([^']+)'/", $html, $m)) {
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
ok($ready, 'the lifecycle server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

try {
    $pdo = Connection::getInstance();
    $pw = 'LifecyclePass1!';

    $mkUser = static function (string $tag) use ($run, $pw): int {
        return (int) User::create([
            'username' => "al{$tag}_" . $run, 'handle' => "al{$tag}" . $run,
            'email' => "al{$tag}_{$run}@example.invalid", 'password' => password_hash($pw, PASSWORD_BCRYPT),
        ]);
    };
    $uidA = $mkUser('a');
    $uidB = $mkUser('b');
    $uidC = $mkUser('c'); // the closed account
    $unknownEmail = "alunknown_{$run}@example.invalid";

    // ---- AL-18 first: the rate limit must be measured before the functional
    // recovery tests consume the same per-IP budget.
    $rlCodes = [];
    for ($i = 0; $i < 6; $i++) {
        $form = http_req('GET', $base . '/password/forgot');
        $rlCodes[] = http_req('POST', $base . '/password/forgot', [
            '_token' => (string) extract_csrf((string) $form['body']),
            'email' => $unknownEmail,
        ], $jarA)['code'];
    }
    ok($rlCodes[5] === 429 && $rlCodes[0] !== 429,
        'AL-18 the recovery request endpoint is rate-limited (5 allowed, 6th refused)',
        ['codes' => $rlCodes]);
    // Reset the limiter so the functional tests below are not throttled.
    if (is_dir($rlDir)) {
        foreach (glob($rlDir . '/*.json') ?: [] as $f) {
            @unlink($f);
        }
    }

    // ---- AL-01/AL-02: token issuance and hashed storage.
    $issued = AccountService::requestPasswordRecovery("ala_{$run}@example.invalid");
    ok($issued !== null && isset($issued['token']) && strlen($issued['token']) === 64,
        'AL-01a recovery issues a 64-char token for an existing account');
    $stmt = $pdo->prepare('SELECT token_hash FROM password_reset_tokens WHERE user_id = :u ORDER BY id DESC LIMIT 1');
    $stmt->execute([':u' => $uidA]);
    $storedHash = (string) $stmt->fetchColumn();
    ok($storedHash !== '' && $storedHash !== $issued['token'] && $storedHash === hash('sha256', $issued['token']),
        'AL-02 the token is stored hashed, never in the clear');
    ok(AccountService::requestPasswordRecovery($unknownEmail) === null,
        'AL-01b an unknown address gets no token (and no distinguishable signal)');

    // ---- AL-03: recovery completes.
    $ok = $issued !== null
        && AccountService::completePasswordRecovery($issued['token'], 'RecoveredPass1!');
    ok($ok, 'AL-03a the recovery completes with the issued token');
    $user = User::whereForAuth('email', "ala_{$run}@example.invalid");
    ok($user !== null && password_verify('RecoveredPass1!', $user->password),
        'AL-03b the new password authenticates');

    // ---- AL-04: expiry.
    $expIssued = AccountService::requestPasswordRecovery("alb_{$run}@example.invalid");
    $pdo->prepare('UPDATE password_reset_tokens SET expires_at = (CURRENT_TIMESTAMP - INTERVAL 10 SECOND) WHERE token_hash = :h')
        ->execute([':h' => hash('sha256', $expIssued['token'])]);
    ok(! AccountService::completePasswordRecovery($expIssued['token'], 'ExpiredPass1!'),
        'AL-04 an expired token is refused');

    // ---- AL-05: replay.
    $replayIssued = AccountService::requestPasswordRecovery("alb_{$run}@example.invalid");
    AccountService::completePasswordRecovery($replayIssued['token'], 'ReplayPass1!');
    ok(! AccountService::completePasswordRecovery($replayIssued['token'], 'ReplayAgain1!'),
        'AL-05 a used token is refused (replay)');

    // ---- AL-06: short password.
    $shortIssued = AccountService::requestPasswordRecovery("alb_{$run}@example.invalid");
    ok(! AccountService::completePasswordRecovery($shortIssued['token'], 'short'),
        'AL-06 a too-short password is refused');

    // ---- AL-07: password change.
    ok(! AccountService::changePassword($uidB, 'WrongCurrent1!', 'ChangedPass1!'),
        'AL-07a a wrong current password is refused');
    ok(AccountService::changePassword($uidB, 'ReplayPass1!', 'ChangedPass1!'),
        'AL-07b the right current password changes it');
    $stmt = $pdo->prepare('SELECT credentials_changed_at FROM users WHERE id = :u');
    $stmt->execute([':u' => $uidB]);
    $epochValue = $stmt->fetchColumn();
    ok($epochValue !== null && $epochValue !== false,
        'AL-07c the credentials epoch is stamped');

    // ---- AL-08/09/10/11: closure.
    // (A writ first, to prove content preservation.)
    $writId = (int) Writ::create([
        'public_id' => Writ::generatePublicId(),
        'user_id' => $uidC,
        'content' => "The closed account's writ {$run}.",
        'status' => 'published',
        'visibility' => 'public',
    ]);
    ok(! AccountService::closeAccount($uidC, 'WrongClose1!'),
        'AL-08a closure without the current password is refused');
    ok(AccountService::closeAccount($uidC, $pw),
        'AL-08b closure with the current password succeeds');
    $stmt = $pdo->prepare("SELECT status, closed_at FROM users WHERE id = :u");
    $stmt->execute([':u' => $uidC]);
    $closedRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    ok((string) ($closedRow['status'] ?? '') === 'closed' && ($closedRow['closed_at'] ?? null) !== null,
        'AL-08c the account is in the explicit closed state with a timestamp');
    ok(! AccountService::closeAccount($uidC, $pw),
        'AL-09 a second closure is refused (one-way)');
    $stmt = $pdo->prepare('SELECT user_id FROM writs WHERE id = :i');
    $stmt->execute([':i' => $writId]);
    ok((int) $stmt->fetchColumn() === $uidC,
        'AL-10 the closed account\'s content is preserved under its ownership (D-008)');

    // ---- AL-11: the audit trail.
    $stmt = $pdo->prepare('SELECT event FROM account_lifecycle_audit WHERE user_id = :u ORDER BY id');
    $stmt->execute([':u' => $uidC]);
    $events = $stmt->fetchAll(PDO::FETCH_COLUMN);
    ok(in_array(AccountService::EVENT_ACCOUNT_CLOSED, $events, true),
        'AL-11a the closure is audited');
    $stmt = $pdo->prepare('SELECT event FROM account_lifecycle_audit WHERE user_id = :u ORDER BY id');
    $stmt->execute([':u' => $uidA]);
    $eventsA = $stmt->fetchAll(PDO::FETCH_COLUMN);
    ok(in_array(AccountService::EVENT_RECOVERY_REQUESTED, $eventsA, true)
        && in_array(AccountService::EVENT_RECOVERY_COMPLETED, $eventsA, true),
        'AL-11b the recovery transitions are audited');
    $stmt = $pdo->prepare('SELECT event FROM account_lifecycle_audit WHERE user_id = :u');
    $stmt->execute([':u' => $uidB]);
    ok(in_array(AccountService::EVENT_PASSWORD_CHANGED, $stmt->fetchAll(PDO::FETCH_COLUMN), true),
        'AL-11c the password change is audited');

    // ---- AL-12: deny by default.
    ok(AccountService::statusOf(999999999) === 'closed',
        'AL-12 an unknown account resolves to closed (deny by default)');

    // ---- AL-13: identical response for known and unknown addresses.
    // The request endpoint is PRG: the POST redirects, and the message renders
    // as a flash on the page it redirects back to. Each POST is therefore
    // followed by the GET that shows its result.
    $flash = static function (string $body): string {
        if (preg_match('/(If that account exists[^<]*)/i', $body, $m)) {
            return trim($m[1]);
        }

        return '';
    };
    // The form must come from the SAME jar that posts it: the CSRF token is
    // per-session, and a token from another session is a refusal, not a
    // result (the first run of this suite proved that the hard way).
    $formA = http_req('GET', $base . '/password/forgot', [], $jarA);
    $postKnown = http_req('POST', $base . '/password/forgot', [
        '_token' => (string) extract_csrf((string) $formA['body']),
        'email' => "alb_{$run}@example.invalid",
    ], $jarA);
    $viewKnown = $flash((string) http_req('GET', $base . '/password/forgot', [], $jarA)['body']);
    $formB = http_req('GET', $base . '/password/forgot', [], $jarA);
    $postUnknown = http_req('POST', $base . '/password/forgot', [
        '_token' => (string) extract_csrf((string) $formB['body']),
        'email' => $unknownEmail,
    ], $jarA);
    $viewUnknown = $flash((string) http_req('GET', $base . '/password/forgot', [], $jarA)['body']);
    ok($postKnown['code'] === 302 && $postUnknown['code'] === 302
        && $viewKnown === $viewUnknown && $viewKnown !== '',
        'AL-13 the forgot response is identical for known and unknown addresses',
        ['known' => $viewKnown, 'unknown' => $viewUnknown]);

    // ---- AL-14: the full recovery over HTTP, against an account that is
    // still active (uidB): request -> delivered token file -> reset -> sign in.
    $beforeFiles = is_dir($recoveryDir) ? glob($recoveryDir . '/*.token') ?: [] : [];
    $form = http_req('GET', $base . '/password/forgot', [], $jarA);
    $postForgot = http_req('POST', $base . '/password/forgot', [
        '_token' => (string) extract_csrf((string) $form['body']),
        'email' => "alb_{$run}@example.invalid",
    ], $jarA);
    $afterFiles = is_dir($recoveryDir) ? glob($recoveryDir . '/*.token') ?: [] : [];
    $newFile = array_values(array_diff($afterFiles, $beforeFiles));
    ok($postForgot['code'] === 302 && count($newFile) === 1,
        'AL-14a the recovery request delivered exactly one token file',
        ['code' => $postForgot['code'], 'files' => count($newFile)]);
    $token = '';
    if ($newFile !== []) {
        if (preg_match('/Token:\s*([a-f0-9]{64})/', (string) file_get_contents($newFile[0]), $m)) {
            $token = $m[1];
        }
    }
    ok($token !== '', 'AL-14b the delivered file carries a well-formed token');
    $resetForm = http_req('GET', $base . '/password/reset?token=' . urlencode($token), [], $jarA);
    $reset = http_req('POST', $base . '/password/reset', [
        '_token' => (string) extract_csrf((string) $resetForm['body']),
        'token' => $token,
        'password' => 'HttpRecovered1!',
    ], $jarA);
    ok(in_array($reset['code'], [302, 303], true) && $reset['location'] === '/login',
        'AL-14c the reset succeeds and sends the user to sign in',
        ['code' => $reset['code'], 'location' => $reset['location']]);
    $loginForm = http_req('GET', $base . '/login', [], $jarA);
    $login = http_req('POST', $base . '/login', [
        '_token' => (string) extract_csrf((string) $loginForm['body']),
        'email' => "alb_{$run}@example.invalid",
        'password' => 'HttpRecovered1!',
    ], $jarA);
    ok(in_array($login['code'], [302, 303], true) && $login['location'] !== null
        && ! str_contains((string) $login['location'], '/login'),
        'AL-14d the recovered account signs in with the new password',
        ['code' => $login['code'], 'location' => $login['location']]);

    // ---- AL-15: the closed account is refused generically and gets no session.
    $loginForm = http_req('GET', $base . '/login', [], $jarB);
    $closedLogin = http_req('POST', $base . '/login', [
        '_token' => (string) extract_csrf((string) $loginForm['body']),
        'email' => "alc_{$run}@example.invalid",
        'password' => $pw,
    ], $jarB);
    ok(in_array($closedLogin['code'], [200, 302], true) && str_contains((string) $closedLogin['body'], 'Invalid credentials'),
        'AL-15a the closed account is refused with the generic failure (no enumeration)',
        ['code' => $closedLogin['code']]);
    $afterClosed = http_req('GET', $base . '/account', [], $jarB);
    ok($afterClosed['code'] === 401,
        'AL-15b the refused closed account holds no session',
        ['code' => $afterClosed['code']]);

    // ---- AL-16: the session epoch invalidates a pre-change session.
    // The login runs on the fresh jarC: the route is guest-only, so the test
    // must genuinely re-authenticate rather than ride jarA's existing
    // session (see the jar declaration above).
    $uidE = $mkUser('e');
    $loginForm = http_req('GET', $base . '/login', [], $jarC);
    $reLogin = http_req('POST', $base . '/login', [
        '_token' => (string) extract_csrf((string) $loginForm['body']),
        'email' => "ala_{$run}@example.invalid",
        'password' => 'RecoveredPass1!',
    ], $jarC);
    ok(in_array($reLogin['code'], [302, 303], true) && $reLogin['location'] === '/',
        'AL-16a0 the session authenticates before the change',
        ['code' => $reLogin['code'], 'location' => $reLogin['location']]);
    $acctPage = http_req('GET', $base . '/account', [], $jarC);
    ok($acctPage['code'] === 200, 'AL-16a the session is valid before the credential change', ['code' => $acctPage['code']]);
    // The epoch is a TIMESTAMP value: second granularity. The sleep makes the
    // new stamp strictly different from the one the session was authenticated
    // under, so the invalidation below cannot flake on a fast run.
    sleep(2);
    $changeOk = AccountService::changePassword($uidA, 'RecoveredPass1!', 'EpochPass1!');
    ok($changeOk, 'AL-16a1 the credential change itself succeeds');
    $afterEpoch = http_req('GET', $base . '/account', [], $jarC);
    ok($afterEpoch['code'] === 401,
        'AL-16b the session authenticated before the change is invalid afterwards',
        ['code' => $afterEpoch['code']]);

    // ---- AL-17: the account surface is auth-gated.
    $anonAccount = http_req('GET', $base . '/account', [], tempnam(sys_get_temp_dir(), 'wzal_anon_'));
    ok($anonAccount['code'] === 401, 'AL-17 the account surface refuses an unauthenticated visitor', ['code' => $anonAccount['code']]);

    // ---- AL-19: existing behaviour intact.
    $regForm = http_req('GET', $base . '/register', [], $jarB);
    $reg = http_req('POST', $base . '/register', [
        '_token' => (string) extract_csrf((string) $regForm['body']),
        'username' => 'alreg_' . $run, 'email' => "alreg_{$run}@example.invalid", 'password' => $pw,
    ], $jarB);
    ok(in_array($reg['code'], [302, 303], true) && $reg['location'] !== null
        && ! str_contains((string) $reg['location'], 'dashboard'),
        'AL-19a registration still lands on the product core', ['code' => $reg['code'], 'location' => $reg['location']]);

    // ---- cleanup.
    cleanupRun($pdo, $run, $recoveryDir);
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
    // Cleanup also runs when the suite died mid-test. The run prefix is unique
    // to this suite, so the pattern can only ever match rows this suite
    // created; a half-finished run leaves the dev database exactly as it was.
    try {
        cleanupRun($pdo ?? null, $run, $recoveryDir ?? ($root . '/storage/recovery'));
    } catch (\Throwable $e2) {
        cleanupFail('emergency cleanup: ' . $e2->getMessage());
    }
}

/**
 * Remove every row this suite could have created, keyed by the run prefix.
 * The prefixes (ala_, alb_, alc_, ale_, alreg_ at email positions 1-5) belong
 * to this suite alone, so the pattern is exact rather than approximate.
 */
function cleanupRun(?object $pdo, string $run, string $recoveryDir): void
{
    if ($pdo !== null) {
        try {
            $like = static fn (string $prefix): string => $prefix . '\\_%' . $run . '@example.invalid';
            $stmt = $pdo->prepare(
                'SELECT id FROM users WHERE email LIKE :a OR email LIKE :b OR email LIKE :c OR email LIKE :d OR email LIKE :e'
            );
            $stmt->execute([
                ':a' => $like('ala'), ':b' => $like('alb'), ':c' => $like('alc'),
                ':d' => $like('ale'), ':e' => $like('alreg'),
            ]);
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            if ($ids !== []) {
                $in = implode(',', $ids);
                $pdo->exec("DELETE FROM password_reset_tokens WHERE user_id IN ($in)");
                $pdo->exec("DELETE FROM account_lifecycle_audit WHERE user_id IN ($in)");
                $pdo->exec("DELETE FROM writs WHERE user_id IN ($in)");
                $pdo->exec("DELETE FROM notifications WHERE user_id IN ($in)");
                $pdo->exec("DELETE FROM user_roles WHERE user_id IN ($in)");
                $pdo->exec("DELETE FROM domain_events WHERE actor_id IN ($in) OR recipient_id IN ($in)");
                $pdo->exec("DELETE FROM follows WHERE follower_id IN ($in) OR following_id IN ($in)");
                $pdo->exec("DELETE FROM bookmarks WHERE user_id IN ($in)");
                $pdo->exec("DELETE FROM users WHERE id IN ($in)");
            }
        } catch (\Throwable $e) {
            cleanupFail('user cleanup: ' . $e->getMessage());
        }
    }
    try {
        if (is_dir($recoveryDir)) {
            foreach (glob($recoveryDir . '/*.token') ?: [] as $f) {
                @unlink($f);
            }
        }
    } catch (\Throwable $e) {
        cleanupFail('token file cleanup: ' . $e->getMessage());
    }
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);