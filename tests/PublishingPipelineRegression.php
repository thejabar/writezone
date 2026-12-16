<?php

declare(strict_types=1);

/**
 * WZ-AZ-14 / WP-01 / T-05: the publishing pipeline reconciliation, over real
 * HTTP and the authoritative workflow (decision D-006).
 *
 * Before this stage the repository carried three divergent writ write paths:
 * the controller's store() published instantly through WritPublisher without a
 * version; the controller's update() wrote the row directly and destroyed the
 * version history silently; and WritWorkflow - the tested, version-preserving
 * path - was used by tests only. This stage makes WritWorkflow the single
 * business-operation boundary, turns WritPublisher into a compatibility facade,
 * routes every live edit through the workflow, and proves the owner's
 * architectural requirement: a successful edit persists its content and its
 * immutable version record together, and a failed version record rolls the
 * content update back.
 *
 *   PP-01  a web-created writ is published AND carries its version-1 record
 *   PP-02  a web edit updates the content AND records the next version
 *          (author, reason, content)
 *   PP-03  historical versions are immutable: the first version's content is
 *          untouched after later edits, and ordering is preserved
 *   PP-04  a failed version record rolls the content update back (fault
 *          injection); refusal paths (empty content, non-owner) write nothing
 *   PP-05  the facade preserves the legacy contract: return shape, exactly one
 *          WritPublished event, version-1 record, and mention notification
 *   PP-06  a stranger's web edit is refused and changes nothing
 *   PP-07  the workflow refuses a non-owner edit at the service boundary
 *   PP-08  archiving still works and an edit after archiving keeps the state
 *   PP-09  the facade holds no lifecycle logic and performs no direct writes
 *   PP-10  version history is not publicly exposed (no route serves it)
 *
 * NOT delivered here, and not claimed: WP-02 (durable event emission on the
 * unified path) is the next work package; browser-level rendering (no browser
 * binary exists).
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Events\EventDispatcher;
use App\Events\Events\WritPublished;
use App\Models\User;
use App\Models\Writ;
use App\Services\FeatureSwitches;
use App\Services\WritPublisher;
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
$port = 18113;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$php = PHP_BINARY;
$routerScript = $docroot . DIRECTORY_SEPARATOR . 'index.php';
$cmd = [$php, '-S', "{$host}:{$port}", '-t', $docroot, $routerScript];

// File logs, not pipes: the W-9 pipe-exhaustion diagnosis applies to every HTTP
// suite; storage/ is gitignored.
$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'ppipeline-server-err.log';
@unlink($serverErrLog);
$desc = [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'ppipeline-server-out.log', 'a'],
    2 => ['file', $serverErrLog, 'a'],
];
$proc = proc_open($cmd, $desc, $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}

$jarA = tempnam(sys_get_temp_dir(), 'wzppa_');
$jarB = tempnam(sys_get_temp_dir(), 'wzppb_');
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

function versions_of(int $writId): array
{
    $pdo = Connection::getInstance();
    $stmt = $pdo->prepare('SELECT version, content, edited_by, edit_reason FROM writ_versions WHERE writ_id = :w ORDER BY version ASC');
    $stmt->execute([':w' => $writId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

// ---- server readiness -------------------------------------------------------------
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $r = http_req('GET', $base . '/');
    if ($r['code'] > 0) {
        $ready = true;
        break;
    }
    usleep(250000);
}
ok($ready, 'the pipeline server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

try {
    $pdo = Connection::getInstance();

    // ---- actors -------------------------------------------------------------------
    $passA = 'Password123!';
    $uidA = (int) User::create([
        'username' => 'pp_a_' . $run, 'handle' => 'ppa' . $run,
        'email' => "pp_a_{$run}@example.invalid", 'password' => password_hash($passA, PASSWORD_BCRYPT),
    ]);
    $uidB = (int) User::create([
        'username' => 'pp_b_' . $run, 'handle' => 'ppb' . $run,
        'email' => "pp_b_{$run}@example.invalid", 'password' => password_hash($passA, PASSWORD_BCRYPT),
    ]);
    $uidM = (int) User::create([
        'username' => 'pp_m_' . $run, 'handle' => 'ppm' . $run,
        'email' => "pp_m_{$run}@example.invalid", 'password' => password_hash($passA, PASSWORD_BCRYPT),
    ]);

    // The publishing switch is set explicitly: the suite must not depend on
    // ambient state, and it restores whatever it found.
    $publishingWas = FeatureSwitches::enabled('publishing.enabled');
    FeatureSwitches::set('publishing.enabled', true, $uidA, 'WZ-AZ-14 pipeline suite', 'WZ-AZ-14');

    $createdWritIds = [];

    // ---- sessions -------------------------------------------------------------------
    foreach ([['jarA', $jarA, "pp_a_{$run}@example.invalid"], ['jarB', $jarB, "pp_b_{$run}@example.invalid"]] as [$label, $jar, $email]) {
        $loginPage = http_req('GET', $base . '/login', [], $jar);
        $token = extract_csrf((string) $loginPage['body']);
        $login = http_req('POST', $base . '/login', ['_token' => (string) $token, 'email' => $email, 'password' => $passA], $jar);
        ok(in_array($login['code'], [302, 303], true), "the {$label} session signs in over HTTP", ['code' => $login['code']]);
    }
    $csrfA = extract_csrf((string) http_req('GET', $base . '/writs/create', [], $jarA)['body']);
    ok($csrfA !== null, 'the session CSRF token is available for the state-changing cases');

    // ---- PP-01: a web-created writ is published AND carries version 1 ----------------
    $original = "The original content of the pipeline writ {$run}.";
    $createForm = http_req('GET', $base . '/writs/create', [], $jarA);
    $store = http_req('POST', $base . '/writs', [
        '_token' => (string) (extract_csrf((string) $createForm['body']) ?? $csrfA),
        'content' => $original,
    ], $jarA);
    ok(in_array($store['code'], [302, 303], true), 'PP-01a the author creates a writ over HTTP', ['code' => $store['code']]);

    $writRow = null;
    foreach (['SELECT id, public_id, status, visibility FROM writs WHERE user_id = :u ORDER BY id DESC LIMIT 1'] as $q) {
        $stmt = $pdo->prepare($q);
        $stmt->execute([':u' => $uidA]);
        $writRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    ok($writRow !== null && (string) $writRow['status'] === 'published', 'PP-01b the created writ is published (the legacy end state is preserved)', ['row' => $writRow]);
    $writId = (int) ($writRow['id'] ?? 0);
    $publicId = (string) ($writRow['public_id'] ?? '');
    $createdWritIds[] = $writId;

    $versions = versions_of($writId);
    ok(count($versions) === 1 && (int) $versions[0]['version'] === 1, 'PP-01c the creation recorded its version-1 record through the workflow', ['count' => count($versions)]);
    ok((string) ($versions[0]['content'] ?? '') === $original, 'PP-01d the version-1 content is the original content');

    // ---- PP-02/PP-03: a web edit records the next version; history is immutable -------
    $edited = "The edited content of the pipeline writ {$run}, now versioned.";
    $editForm = http_req('GET', $base . "/writs/{$publicId}/edit", [], $jarA);
    ok($editForm['code'] === 200, 'PP-02a the author reaches the edit form', ['code' => $editForm['code']]);
    $editPost = http_req('POST', $base . "/writs/{$publicId}/update", [
        '_token' => (string) (extract_csrf((string) $editForm['body']) ?? $csrfA),
        'content' => $edited,
    ], $jarA);
    ok(in_array($editPost['code'], [302, 303], true), 'PP-02b the author submits the edit over HTTP', ['code' => $editPost['code']]);

    $stmt = $pdo->prepare('SELECT content FROM writs WHERE id = :w');
    $stmt->execute([':w' => $writId]);
    $liveContent = (string) $stmt->fetchColumn();
    ok($liveContent === $edited, 'PP-02c the live content is the edited content');

    $versions = versions_of($writId);
    ok(count($versions) === 2 && (int) $versions[1]['version'] === 2, 'PP-02d the edit recorded version 2 (the defect this stage removes is gone)', ['count' => count($versions)]);
    ok((string) ($versions[1]['content'] ?? '') === $edited, 'PP-02e version 2 carries the edited content');
    ok((int) ($versions[1]['edited_by'] ?? 0) === $uidA, 'PP-02f version 2 records its author');
    ok((string) ($versions[1]['edit_reason'] ?? '') === 'web edit', 'PP-02g version 2 records the change context');

    ok((string) ($versions[0]['content'] ?? '') === $original, 'PP-03a the first version is immutable after the edit');
    ok((int) ($versions[0]['version'] ?? 0) === 1 && (int) ($versions[1]['version'] ?? 0) === 2, 'PP-03b version ordering is preserved');

    // The edited content is live on the public page (end-to-end visibility).
    $showPage = http_req('GET', $base . "/writs/{$publicId}", [], $jarB);
    ok($showPage['code'] === 200 && str_contains((string) $showPage['body'], 'versioned'), 'PP-03c the edited content is served on the writ page');

    // ---- PP-04: a failed version record rolls the content update back ------------------
    // Fault injection: a workflow whose version recording fails. The content
    // update must not survive it (D-006: history is not an optional side effect).
    $faulty = new class extends WritWorkflow {
        public bool $failVersions = true;
        public function __construct()
        {
            parent::__construct(new EventDispatcher());
        }
        protected function recordVersion(int $writId, int $authorId, string $content, ?string $reason, ?int $version = null): void
        {
            if ($this->failVersions) {
                throw new \RuntimeException('Injected version-record failure.');
            }
            parent::recordVersion($writId, $authorId, $content, $reason, $version);
        }
    };

    $versionsBefore = count(versions_of($writId));
    $threw = false;
    try {
        $faulty->edit($writId, $uidA, 'This content must not survive a failed version record.', 'fault test');
    } catch (\RuntimeException) {
        $threw = true;
    }
    ok($threw, 'PP-04a the injected version-record failure propagates');
    $stmt = $pdo->prepare('SELECT content FROM writs WHERE id = :w');
    $stmt->execute([':w' => $writId]);
    ok((string) $stmt->fetchColumn() === $edited, 'PP-04b the content update rolled back with the failed version record');
    ok(count(versions_of($writId)) === $versionsBefore, 'PP-04c no partial version was committed');

    // Refusal paths write nothing at all.
    $emptyThrew = false;
    try {
        (new WritWorkflow(new EventDispatcher()))->edit($writId, $uidA, '   ', 'empty test');
    } catch (\RuntimeException) {
        $emptyThrew = true;
    }
    ok($emptyThrew, 'PP-04d an empty edit is refused');
    $strangerThrew = false;
    try {
        (new WritWorkflow(new EventDispatcher()))->edit($writId, $uidB, 'A stranger tries to edit.', 'stranger test');
    } catch (\RuntimeException) {
        $strangerThrew = true;
    }
    ok($strangerThrew, 'PP-04e a non-owner edit is refused at the workflow boundary');
    $stmt = $pdo->prepare('SELECT content FROM writs WHERE id = :w');
    $stmt->execute([':w' => $writId]);
    ok((string) $stmt->fetchColumn() === $edited, 'PP-04f the refusal paths changed nothing');

    // ---- PP-05: the facade preserves the legacy contract --------------------------------
    $events = new EventDispatcher();
    $emitted = [];
    $events->listen(static function ($event) use (&$emitted): void {
        if ($event instanceof WritPublished) {
            $emitted[] = $event;
        }
    });
    $mentionContent = "Hello @ppm{$run}, this writ mentions you ({$run}).";
    $facadeResult = (new WritPublisher($events))->publish($uidA, $mentionContent);
    $facadeWritId = (int) ($facadeResult['id'] ?? 0);
    $createdWritIds[] = $facadeWritId;
    ok($facadeWritId > 0 && (string) ($facadeResult['public_id'] ?? '') !== '', 'PP-05a the facade returns the legacy id/public_id shape', ['result' => $facadeResult]);
    $stmt = $pdo->prepare('SELECT status FROM writs WHERE id = :w');
    $stmt->execute([':w' => $facadeWritId]);
    ok((string) $stmt->fetchColumn() === 'published', 'PP-05b the facade publishes (the legacy end state)');
    ok(count($emitted) === 1, 'PP-05c the facade emits exactly one WritPublished event (the workflow owns emission)', ['count' => count($emitted)]);
    ok(count(versions_of($facadeWritId)) === 1, 'PP-05d the facade path carries its version-1 record');
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :u AND type = :t');
    $stmt->execute([':u' => $uidM, ':t' => 'mention_writ']);
    ok((int) $stmt->fetchColumn() === 1, 'PP-05e mention notification survives the facade migration');

    // ---- PP-06: a stranger's web edit is refused and changes nothing ----------------------
    $versionsBeforeStranger = count(versions_of($writId));
    $strangerForm = http_req('GET', $base . "/writs/{$publicId}/edit", [], $jarB);
    $strangerPost = http_req('POST', $base . "/writs/{$publicId}/update", [
        '_token' => (string) (extract_csrf((string) $strangerForm['body']) ?? ''),
        'content' => 'A stranger rewrites the author\'s words.',
    ], $jarB);
    ok(in_array($strangerPost['code'], [302, 303, 403], true), 'PP-06a the stranger\'s submission is refused', ['code' => $strangerPost['code']]);
    $stmt = $pdo->prepare('SELECT content FROM writs WHERE id = :w');
    $stmt->execute([':w' => $writId]);
    ok((string) $stmt->fetchColumn() === $edited, 'PP-06b the content is unchanged');
    ok(count(versions_of($writId)) === $versionsBeforeStranger, 'PP-06c no version was created by the refused edit');

    // ---- PP-08: archiving still works; an edit after archiving keeps the state ------------
    $workflow = new WritWorkflow(new EventDispatcher());
    $archiveResult = $workflow->archive($writId, $uidA);
    ok((string) $archiveResult['status'] === 'archived', 'PP-08a the author archives the writ');
    $afterArchive = $workflow->edit($writId, $uidA, 'An edit after archiving.', 'post-archive test');
    ok((string) $afterArchive['status'] === 'archived', 'PP-08b editing an archived writ keeps it archived (lifecycle preserved)');
    $stmt = $pdo->prepare('SELECT status FROM writs WHERE id = :w');
    $stmt->execute([':w' => $writId]);
    ok((string) $stmt->fetchColumn() === 'archived', 'PP-08c the archived state persists');

    // ---- PP-09: the facade holds no lifecycle logic and performs no direct writes ---------
    $facadeSource = (string) file_get_contents($root . '/app/Services/WritPublisher.php');
    ok(! str_contains($facadeSource, 'INSERT INTO') && ! str_contains($facadeSource, 'Writ::create'), 'PP-09a the facade performs no direct writes');
    ok(! str_contains($facadeSource, 'STATUS_') && ! str_contains($facadeSource, "STATUS_"), 'PP-09b the facade holds no lifecycle constants of its own');
    ok(str_contains($facadeSource, 'WritWorkflow'), 'PP-09c the facade delegates to the workflow');

    // ---- PP-10: version history is not publicly exposed -----------------------------------
    $versionsRoute = http_req('GET', $base . "/writs/{$publicId}/versions", [], $jarB);
    ok($versionsRoute['code'] === 404, 'PP-10a no route serves version history publicly (owner-only via the workflow)', ['code' => $versionsRoute['code']]);

    // ---- restore the switch ---------------------------------------------------------------
    FeatureSwitches::set('publishing.enabled', $publishingWas, $uidA, 'WZ-AZ-14 pipeline suite: restored', 'WZ-AZ-14');

    // ---- cleanup -------------------------------------------------------------------------
    $stmt = $pdo->prepare('DELETE FROM writs WHERE id IN (' . implode(',', array_map('intval', array_unique($createdWritIds))) . ')');
    try {
        $stmt->execute();
    } catch (\Throwable $e) {
        cleanupFail('writ cleanup: ' . $e->getMessage());
    }
    $stmt = $pdo->prepare('DELETE FROM notifications WHERE user_id IN (:a, :b, :m)');
    try {
        $stmt->execute([':a' => $uidA, ':b' => $uidB, ':m' => $uidM]);
    } catch (\Throwable $e) {
        cleanupFail('notification cleanup: ' . $e->getMessage());
    }
    $stmt = $pdo->prepare('DELETE FROM users WHERE id IN (:a, :b, :m)');
    try {
        $stmt->execute([':a' => $uidA, ':b' => $uidB, ':m' => $uidM]);
    } catch (\Throwable $e) {
        cleanupFail('user cleanup: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);