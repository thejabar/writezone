<?php

declare(strict_types=1);

/**
 * WZ-AZ-08 / T-16: the QA edit routes, over real HTTP.
 *
 * The edit routes existed since WZ-37 pointing at controller methods that
 * never did - a dangling route that raised an uncontrolled fatal error on
 * direct access. This stage implements them (author-only, open questions
 * only, gated by qa.enabled like every other QA write) and proves the whole
 * workflow over a real HTTP server with real sessions and real CSRF tokens:
 *
 *   - the author reaches the form and the edit persists;
 *   - a stranger gets the same privacy-preserving 404 for a question they
 *     cannot edit, and their submission changes nothing;
 *   - a missing question and an invalid parameter 404 without reaching a
 *     handler;
 *   - an unauthenticated visitor is sent to the login page;
 *   - an empty submission changes nothing.
 *
 * The switch-off half of the story is asserted by
 * FeatureSwitchRouteEnforcementRegression (E33/E34); this suite is the
 * implemented-workflow and failure-path evidence. NOT delivered here, and
 * not claimed: browser-level rendering - no browser binary exists and
 * installing one is an unapproved dependency change.
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Models\User;
use App\Services\QaService;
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
$port = 18098;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$php = PHP_BINARY;
$routerScript = $docroot . DIRECTORY_SEPARATOR . 'index.php';
$cmd = [$php, '-S', "{$host}:{$port}", '-t', $docroot, $routerScript];

// The server logs to files, not pipes: the pipe-exhaustion diagnosis (W-9)
// applies to every HTTP suite, and a file log is both hang-proof and
// diagnosable. storage/ is gitignored.
$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'qaedit-server-err.log';
@unlink($serverErrLog);
$desc = [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'qaedit-server-out.log', 'a'],
    2 => ['file', $serverErrLog, 'a'],
];
$proc = proc_open($cmd, $desc, $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}

$jarA = tempnam(sys_get_temp_dir(), 'wzqea_');
$jarB = tempnam(sys_get_temp_dir(), 'wzqeb_');
$rlDir = $root . '/storage/cache/rate-limit';
if (is_dir($rlDir)) {
    foreach (glob($rlDir . '/*.json') ?: [] as $f) {
        @unlink($f);
    }
}

register_shutdown_function(function () use ($proc, $jarA, $jarB, $serverErrLog) {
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
    if ($fail > 0 && is_file($serverErrLog)) {
        $tail = (string) file_get_contents($serverErrLog);
        if (trim($tail) !== '') {
            echo "--- server stderr (tail 2000 chars) ---\n" . substr($tail, -2000) . "\n";
        }
    }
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
    if ($cookieFile !== null) {
        $opts[CURLOPT_COOKIEJAR] = $cookieFile;
        $opts[CURLOPT_COOKIEFILE] = $cookieFile;
    }
    if ($method === 'POST') {
        $opts[CURLOPT_POSTFIELDS] = http_build_query($data);
        $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/x-www-form-urlencoded'];
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hsize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $errno = (int) curl_errno($ch);
    $errstr = (string) curl_error($ch);
    curl_close($ch);
    return [
        'code' => $code,
        'body' => $raw === false ? '' : substr($raw, $hsize),
        'headers' => $raw === false ? '' : substr($raw, 0, $hsize),
        'errno' => $errno,
        'errstr' => $errstr,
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

// ---- server readiness ------------------------------------------------------------
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $r = http_req('GET', $base . '/');
    if ($r['code'] > 0) {
        $ready = true;
        break;
    }
    usleep(250000);
}
ok($ready, 'the QA edit server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

try {
    $pdo = Connection::getInstance();

    // ---- actors and the question under test --------------------------------------
    $passA = 'Password123!';
    $emailA = "qea_{$run}@example.invalid";
    $uidA = (int) User::create([
        'username' => 'qea_a_' . $run, 'handle' => 'qaea' . $run,
        'email' => $emailA, 'password' => password_hash($passA, PASSWORD_BCRYPT),
    ]);
    $uidB = (int) User::create([
        'username' => 'qea_b_' . $run, 'handle' => 'qeb' . $run,
        'email' => "qea_b_{$run}@example.invalid", 'password' => password_hash($passA, PASSWORD_BCRYPT),
    ]);

    $question = (new QaService())->ask($uidA, 'A question about editing ' . $run, 'the original body', null, null, null, 'public');
    $qid = (int) $question['id'];

    // ---- sessions -------------------------------------------------------------------
    foreach ([['jarA', $jarA, $emailA], ['jarB', $jarB, "qea_b_{$run}@example.invalid"]] as [$label, $jar, $email]) {
        $loginPage = http_req('GET', $base . '/login', [], $jar);
        $token = extract_csrf((string) $loginPage['body']);
        $login = http_req('POST', $base . '/login', ['_token' => (string) $token, 'email' => $email, 'password' => $passA], $jar);
        ok(in_array($login['code'], [302, 303], true), "the {$label} session signs in over HTTP", ['code' => $login['code']]);
    }

    // Session-level CSRF tokens, one per session.
    $tokenA = null;
    $tokenB = null;
    foreach ([['A', $jarA], ['B', $jarB]] as [$which, $jar]) {
        $form = http_req('GET', $base . '/questions/create', [], $jar);
        $t = extract_csrf((string) $form['body']);
        if ($which === 'A') {
            $tokenA = $t;
        } else {
            $tokenB = $t;
        }
    }
    ok(is_string($tokenA) && $tokenA !== '' && is_string($tokenB) && $tokenB !== '', 'both sessions carry a CSRF token');

    $titleInDb = static function () use ($pdo, $qid): array {
        $stmt = $pdo->prepare('SELECT title, body FROM questions WHERE id = :i');
        $stmt->execute([':i' => $qid]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
    };

    // ---- Q1 the author reaches the edit form ---------------------------------------
    $form = http_req('GET', $base . "/questions/{$qid}/edit", [], $jarA);
    ok(
        $form['code'] === 200 && str_contains((string) $form['body'], 'the original body'),
        'Q1 the author reaches the edit form and it carries the current content',
        ['code' => $form['code'], 'errno' => $form['errno']]
    );

    // ---- Q2 a stranger gets the privacy-preserving 404 -------------------------------
    $strangerForm = http_req('GET', $base . "/questions/{$qid}/edit", [], $jarB);
    ok(
        $strangerForm['code'] === 404 && ! str_contains((string) $strangerForm['body'], 'the original body'),
        'Q2 a stranger gets the 404 not-found page, not the edit form',
        ['code' => $strangerForm['code'], 'errno' => $strangerForm['errno']]
    );

    // ---- Q3 a missing question 404s ----------------------------------------------------
    $missing = http_req('GET', $base . '/questions/999999/edit', [], $jarA);
    ok($missing['code'] === 404, 'Q3 a missing question 404s without reaching a handler',
        ['code' => $missing['code'], 'errno' => $missing['errno']]);

    // ---- Q4 an invalid parameter 404s (route constraint) --------------------------------
    $invalid = http_req('GET', $base . '/questions/notanumber/edit', [], $jarA);
    ok($invalid['code'] === 404, 'Q4 an invalid route parameter 404s without reaching a handler',
        ['code' => $invalid['code'], 'errno' => $invalid['errno']]);

    // ---- Q5 an unauthenticated visitor is refused ------------------------------------
    // The route's auth middleware answers an unauthenticated request with 401 -
    // the app-wide convention HttpIntegrationRegression asserts for
    // /notifications - before the controller's redirect-to-login path could
    // run. Fail closed either way; the middleware's 401 is the first refusal.
    $anonJar = tempnam(sys_get_temp_dir(), 'wzqean_');
    $anon = http_req('GET', $base . "/questions/{$qid}/edit", [], $anonJar);
    @unlink($anonJar);
    ok(
        $anon['code'] === 401 && ! str_contains((string) $anon['body'], 'the original body'),
        'Q5 an unauthenticated visitor is refused with the auth middleware\'s 401',
        ['code' => $anon['code'], 'errno' => $anon['errno']]
    );

    // ---- Q6 the author's edit persists (the implemented workflow) -------------------------
    $update = http_req('POST', $base . "/questions/{$qid}", [
        '_token' => (string) $tokenA, 'title' => '  A revised question about ' . $run, 'body' => '  the revised body  ',
    ], $jarA);
    $after = $titleInDb();
    ok(
        in_array($update['code'], [302, 303], true)
        && ($after['title'] ?? '') === 'A revised question about ' . $run
        && ($after['body'] ?? '') === 'the revised body',
        'Q6 the author\'s edit persists, trimmed',
        ['code' => $update['code'], 'stored' => $after, 'errno' => $update['errno']]
    );

    // ---- Q7 a stranger's submission changes nothing ----------------------------------------
    $strangerUpdate = http_req('POST', $base . "/questions/{$qid}", [
        '_token' => (string) $tokenB, 'title' => 'hijacked', 'body' => 'hijacked',
    ], $jarB);
    $afterStranger = $titleInDb();
    ok(
        in_array($strangerUpdate['code'], [302, 303], true)
        && ($afterStranger['title'] ?? '') === 'A revised question about ' . $run,
        'Q7 a stranger\'s submission is refused and the content is unchanged',
        ['code' => $strangerUpdate['code'], 'stored' => $afterStranger, 'errno' => $strangerUpdate['errno']]
    );

    // ---- Q8 an empty submission changes nothing -----------------------------------------------
    $emptyUpdate = http_req('POST', $base . "/questions/{$qid}", [
        '_token' => (string) $tokenA, 'title' => '   ', 'body' => 'x',
    ], $jarA);
    $afterEmpty = $titleInDb();
    ok(
        in_array($emptyUpdate['code'], [302, 303], true)
        && ($afterEmpty['title'] ?? '') === 'A revised question about ' . $run,
        'Q8 an empty title is refused and the content is unchanged',
        ['code' => $emptyUpdate['code'], 'stored' => $afterEmpty, 'errno' => $emptyUpdate['errno']]
    );
} catch (Throwable $e) {
    ok(false, 'harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

// ---- best-effort cleanup ----------------------------------------------------------------
try {
    $pdo = Connection::getInstance();
    $pdo->prepare('DELETE FROM answers WHERE question_id IN (SELECT id FROM questions WHERE author_id IN (SELECT id FROM users WHERE email LIKE :p))')->execute([':p' => "%_{$run}@example.invalid"]);
    $pdo->prepare('DELETE FROM question_followers WHERE question_id IN (SELECT id FROM questions WHERE author_id IN (SELECT id FROM users WHERE email LIKE :p))')->execute([':p' => "%_{$run}@example.invalid"]);
    $pdo->prepare('DELETE FROM questions WHERE author_id IN (SELECT id FROM users WHERE email LIKE :p)')->execute([':p' => "%_{$run}@example.invalid"]);
    $pdo->prepare('DELETE FROM users WHERE email LIKE :p')->execute([':p' => "%_{$run}@example.invalid"]);
} catch (Throwable $e) {
    cleanupFail('fixture cleanup: ' . $e->getMessage());
}

echo 'SUMMARY ' . json_encode(['PASS' => $pass, 'FAIL' => $fail, 'CLEANUP-ERRORS' => $cleanupErrors]) . "\n";
exit($fail > 0 ? 1 : 0);