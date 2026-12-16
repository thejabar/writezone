<?php

declare(strict_types=1);

/**
 * WZ-AZ-03 / T-03+T-04: feature-switch route enforcement.
 *
 * Before this stage, reactions.enabled and notifications.enabled were
 * view-only - navigation hid the entry but the routes stayed reachable, so a
 * direct URL bypassed the switch - and the write paths of the publishing,
 * communities, discussions and qa modules carried no gate at all. The read
 * surfaces were gated; the writes were the bypass.
 *
 * This suite drives the delivered routes through the application's own router
 * with a real HTTP server, a real session and real CSRF tokens, and asserts
 * the property the directive names: **a disabled capability is unreachable
 * through a direct route, and a blocked action produces no state change.**
 * The state-change assertion is the evidence that matters - a redirect alone
 * would not distinguish a gate from an error.
 *
 * For every gated route:
 *   - with the switch OFF, a direct request is refused (503 for rendered
 *     actions, a redirect for state changes) and the underlying rows are
 *     untouched;
 *   - with the switch ON, a representative route performs its action (the gate
 *     is a gate, not a permanent block);
 *   - the documented exceptions hold: leaving a community stays available
 *     while the communities switch is off (the unfollow trap principle), and
 *     the writ archive stays readable while publishing is off (a switch
 *     disables the action, not the archive).
 *
 * NOT DELIVERED here, and not claimed: rendered-page behaviour, JavaScript,
 * keyboard traversal, screen-reader output and measured contrast. No browser
 * binary exists on this machine and installing one is an unapproved dependency
 * change. These assertions are HTTP-level, which is not the same claim.
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Models\User;
use App\Services\CommunityService;
use App\Services\DiscussionService;
use App\Services\FeatureSwitches;
use App\Services\QaService;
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
$port = 18094;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$php = PHP_BINARY;
$router = $docroot . DIRECTORY_SEPARATOR . 'index.php';
$cmd = [$php, '-S', "{$host}:{$port}", '-t', $docroot, $router];
// WZ-AZ-08: the server's stdout/stderr go to log files instead of pipes.
// Pipes are a hang risk in the shutdown path (proven while diagnosing EX3)
// and they discard the server's own error output, which is exactly the
// evidence a connection-level failure needs. The log directory is under
// storage/, which is gitignored.
$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverOutLog = $logDir . DIRECTORY_SEPARATOR . 'enforcement-server-out.log';
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'enforcement-server-err.log';
@unlink($serverOutLog);
@unlink($serverErrLog);
$desc = [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $serverOutLog, 'a'],
    2 => ['file', $serverErrLog, 'a'],
];
$proc = proc_open($cmd, $desc, $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}

$jar = tempnam(sys_get_temp_dir(), 'wzFS_');
$rlDir = $root . '/storage/cache/rate-limit';

function clear_rate_limits(string $rlDir): void
{
    if (is_dir($rlDir)) {
        foreach (glob($rlDir . '/*.json') ?: [] as $f) {
            @unlink($f);
        }
    }
}

register_shutdown_function(function () use ($proc, $jar, $serverErrLog) {
    // No pipe handles to close (the server logs to files now), and no pipe
    // reads in the shutdown path - that is where the diagnosis repro hung.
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
    @unlink($jar);
    // Surface the server's own error output when the run failed, so a
    // connection-level failure is diagnosable from the run log alone.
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
    $headers = $raw === false ? '' : substr($raw, 0, $hsize);
    $body = $raw === false ? '' : substr($raw, $hsize);
    // WZ-AZ-08: errno distinguishes "server refused" (7) from "server hung"
    // (28) from "connection reset" (56) - the three ways a code-0 response
    // can arise, with three different diagnoses. Recorded, not guessed.
    $errno = (int) curl_errno($ch);
    $errstr = (string) curl_error($ch);
    curl_close($ch);
    return ['code' => $code, 'body' => $body, 'headers' => $headers, 'errno' => $errno, 'errstr' => $errstr];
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

// ---- server readiness ---------------------------------------------------------
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $r = http_req('GET', $base . '/');
    if ($r['code'] > 0) {
        $ready = true;
        break;
    }
    usleep(250000);
}
ok($ready, 'the enforcement server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

try {
    $pdo = Connection::getInstance();

    // ---- actors ----------------------------------------------------------------
    // The acting user is created through the model (deterministic) and signs in
    // over real HTTP (the session is what the routes check).
    $emailA = "fsa_{$run}@example.invalid";
    $passA = 'Password123!';
    // User::create returns the new row id, not a model instance.
    $uidA = (int) User::create([
        'username' => 'fsa_' . $run, 'handle' => 'fsa' . $run,
        'email' => $emailA, 'password' => password_hash($passA, PASSWORD_BCRYPT),
    ]);
    $uidB = (int) User::create([
        'username' => 'fsb_' . $run, 'handle' => 'fsb' . $run,
        'email' => "fsb_{$run}@example.invalid", 'password' => password_hash($passA, PASSWORD_BCRYPT),
    ]);

    clear_rate_limits($rlDir);
    $loginPage = http_req('GET', $base . '/login', [], $jar);
    $loginCsrf = extract_csrf((string) $loginPage['body']);
    ok(is_string($loginCsrf) && $loginCsrf !== '', 'the login page carries a CSRF token');
    $login = http_req('POST', $base . '/login', ['_token' => (string) $loginCsrf, 'email' => $emailA, 'password' => $passA], $jar);
    ok(in_array($login['code'], [302, 303], true), 'the actor signs in over HTTP', ['code' => $login['code']]);

    // The CSRF token is session-level (one token per session), so it is taken
    // once from a reachable form page and reused by every case below.
    $csrf = null;
    foreach (['/writs/create', '/questions/create', '/communities/create'] as $formPath) {
        $form = http_req('GET', $base . $formPath, [], $jar);
        $t = extract_csrf((string) $form['body']);
        if (is_string($t) && $t !== '') {
            $csrf = $t;
            break;
        }
    }
    ok(is_string($csrf) && $csrf !== '', 'a session CSRF token is available for the state-changing cases');
    if (! is_string($csrf) || $csrf === '') {
        echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
        exit(1);
    }

    // ---- fixture builders (services, in-process; the routes are still hit over HTTP)
    $mkWrit = function (string $tag) use ($uidA, $pdo, $run): array {
        $wf = new WritWorkflow(new \App\Events\EventDispatcher());
        $content = 'enforcement writ ' . $tag . ' ' . $run;
        $draft = $wf->createDraft($uidA, $content);
        $wf->publish((int) $draft['id'], $uidA, WritWorkflow::VISIBILITY_PUBLIC);
        $stmt = $pdo->prepare('SELECT id, public_id, content FROM writs WHERE id = :i');
        $stmt->execute([':i' => (int) $draft['id']]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        return ['id' => (int) $row['id'], 'public_id' => (string) $row['public_id'], 'content' => (string) $row['content']];
    };
    $mkCommunity = function (int $owner, string $name): array {
        $c = (new CommunityService())->create($owner, $name, 'enforcement fixture', 'public', null);
        return ['id' => (int) $c['id']];
    };
    $mkPending = function (int $cid, int $uid) use ($pdo): void {
        $pdo->prepare("INSERT INTO community_members (community_id, user_id, role, status) VALUES (:c, :u, 'member', 'requested')")
            ->execute([':c' => $cid, ':u' => $uid]);
    };
    $mkMembership = function (int $cid, int $uid, string $status) use ($pdo): void {
        $pdo->prepare("INSERT INTO community_members (community_id, user_id, role, status) VALUES (:c, :u, 'member', :s)")
            ->execute([':c' => $cid, ':u' => $uid, ':s' => $status]);
    };
    $mkDiscussion = function (string $title) use ($uidA): array {
        $d = (new DiscussionService())->create($uidA, $title, 'enforcement fixture body', null, null, 'public');
        return ['id' => (int) $d['id'], 'body' => 'enforcement fixture body'];
    };
    $mkQuestion = function (string $title) use ($uidA): array {
        $q = (new QaService())->ask($uidA, $title, 'enforcement fixture body', null, null, null, 'public');
        return ['id' => (int) $q['id'], 'body' => 'enforcement fixture body'];
    };
    $mkAnswer = function (int $qid, int $uidB) use ($pdo): int {
        (new QaService())->answer($qid, $uidB, 'an enforcement fixture answer');
        $stmt = $pdo->prepare('SELECT id FROM answers WHERE question_id = :q AND author_id = :a LIMIT 1');
        $stmt->execute([':q' => $qid, ':a' => $uidB]);
        return (int) $stmt->fetchColumn();
    };
    $mkNotification = function (int $uidA) use ($pdo): int {
        $pdo->prepare("INSERT INTO notifications (user_id, actor_id, type, is_read) VALUES (:u, :u, 'user_followed', 0)")
            ->execute([':u' => $uidA]);
        return (int) $pdo->lastInsertId();
    };

    $scalar = function (string $sql, array $params) use ($pdo) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    };

    $switchOff = function (string $key) use ($uidA): void {
        FeatureSwitches::set($key, false, $uidA, 'WZ-AZ-03 enforcement test: switch off', 'WZ-AZ-03');
    };
    $switchOn = function (string $key) use ($uidA): void {
        FeatureSwitches::set($key, true, $uidA, 'WZ-AZ-03 enforcement test: switch restored', 'WZ-AZ-03');
    };

    // ---- the gated routes -------------------------------------------------------
    // kind 'string': the action renders; blocked means 503.
    // kind 'void':   the action changes state; blocked means a redirect and no state change.
    $cases = [
        // reactions.enabled (T-03: was view-only)
        [
            'id' => 'E1', 'label' => 'reacting to a writ', 'switch' => 'reactions.enabled', 'kind' => 'void',
            'fixture' => fn () => ['writ' => $mkWrit('react')],
            'path' => fn (array $f) => '/writs/' . $f['writ']['public_id'] . '/react',
            'data' => fn (array $f) => ['kind' => 'like'],
            'effect' => fn (array $f) => (int) $scalar(
                "SELECT COUNT(*) FROM reactions WHERE user_id = :u AND subject_type = 'writ' AND subject_id = :s",
                [':u' => $GLOBALS['uidA'], ':s' => $f['writ']['id']]
            ),
            'untouched' => 0, 'achieved' => 1, 'on_side' => true,
        ],
        // notifications.enabled (T-03: was view-only)
        [
            'id' => 'E2', 'label' => 'the notification centre', 'switch' => 'notifications.enabled', 'kind' => 'string',
            'fixture' => fn () => [],
            'path' => fn () => '/notifications',
            'data' => fn () => [],
            'effect' => fn () => null, 'untouched' => null,
        ],
        [
            'id' => 'E3', 'label' => 'marking all notifications read', 'switch' => 'notifications.enabled', 'kind' => 'void',
            'fixture' => fn () => ['nid' => $mkNotification($GLOBALS['uidA'])],
            'path' => fn () => '/notifications/read',
            'data' => fn () => [],
            'effect' => fn (array $f) => (int) $scalar(
                'SELECT COUNT(*) FROM notifications WHERE user_id = :u AND is_read = 0',
                [':u' => $GLOBALS['uidA']]
            ),
            'untouched' => 1,
        ],
        [
            'id' => 'E4', 'label' => 'dismissing one notification', 'switch' => 'notifications.enabled', 'kind' => 'void',
            'fixture' => fn () => ['nid' => $mkNotification($GLOBALS['uidA'])],
            'path' => fn (array $f) => '/notifications/' . $f['nid'] . '/read',
            'data' => fn () => [],
            'effect' => fn (array $f) => (int) $scalar(
                'SELECT is_read FROM notifications WHERE id = :i AND user_id = :u',
                [':i' => $f['nid'], ':u' => $GLOBALS['uidA']]
            ),
            'untouched' => 0,
        ],
        [
            'id' => 'E5', 'label' => 'the notification preferences page', 'switch' => 'notifications.enabled', 'kind' => 'string',
            'fixture' => fn () => [],
            'path' => fn () => '/notifications/preferences',
            'data' => fn () => [],
            'effect' => fn () => null, 'untouched' => null,
        ],
        [
            'id' => 'E6', 'label' => 'saving notification preferences', 'switch' => 'notifications.enabled', 'kind' => 'void',
            'fixture' => fn () => [],
            'path' => fn () => '/notifications/preferences',
            'data' => fn () => ['pref_user_followed' => '1'],
            // The controller writes one row per controllable type (an unchecked
            // box is an explicit off), so the effect is scoped to the submitted
            // type rather than counted as a single row.
            'effect' => fn () => (int) $scalar(
                "SELECT COUNT(*) FROM notification_preferences WHERE user_id = :u AND type = 'user_followed' AND enabled = 1",
                [':u' => $GLOBALS['uidA']]
            ),
            'untouched' => 0, 'achieved' => 1, 'on_side' => true,
        ],
        // publishing.enabled write paths (T-04)
        [
            'id' => 'E7', 'label' => 'the writ edit form', 'switch' => 'publishing.enabled', 'kind' => 'string',
            'fixture' => fn () => ['writ' => $mkWrit('edit')],
            'path' => fn (array $f) => '/writs/' . $f['writ']['public_id'] . '/edit',
            'data' => fn () => [],
            'effect' => fn () => null, 'untouched' => null,
        ],
        [
            'id' => 'E8', 'label' => 'updating a writ', 'switch' => 'publishing.enabled', 'kind' => 'void',
            'fixture' => fn () => ['writ' => $mkWrit('update')],
            'path' => fn (array $f) => '/writs/' . $f['writ']['public_id'] . '/update',
            'data' => fn (array $f) => ['content' => 'overwritten by a blocked request ' . $run],
            'effect' => fn (array $f) => (string) $scalar(
                'SELECT content FROM writs WHERE id = :i',
                [':i' => $f['writ']['id']]
            ),
            'untouched' => null, // set per fixture below: the original content
            'on_side' => true, 'achieved' => 'overwritten by a blocked request ' . $run,
        ],
        [
            'id' => 'E9', 'label' => 'deleting a writ', 'switch' => 'publishing.enabled', 'kind' => 'void',
            'fixture' => fn () => ['writ' => $mkWrit('delete')],
            'path' => fn (array $f) => '/writs/' . $f['writ']['public_id'] . '/delete',
            'data' => fn () => [],
            'effect' => fn (array $f) => (int) $scalar(
                'SELECT COUNT(*) FROM writs WHERE id = :i',
                [':i' => $f['writ']['id']]
            ),
            'untouched' => 1, 'achieved' => 0,
        ],
        // communities.enabled write paths (T-04)
        [
            'id' => 'E10', 'label' => 'creating a community', 'switch' => 'communities.enabled', 'kind' => 'void',
            'fixture' => fn () => ['name' => 'fs-community-' . $run],
            'path' => fn () => '/communities',
            'data' => fn (array $f) => ['name' => $f['name'], 'description' => 'blocked fixture', 'visibility' => 'public'],
            'effect' => fn (array $f) => (int) $scalar(
                'SELECT COUNT(*) FROM communities WHERE name = :n',
                [':n' => $f['name']]
            ),
            'untouched' => 0,
        ],
        [
            'id' => 'E11', 'label' => 'joining a community', 'switch' => 'communities.enabled', 'kind' => 'void',
            'fixture' => fn () => ['cid' => $mkCommunity($GLOBALS['uidB'], 'fs-join-' . $run)['id']],
            'path' => fn (array $f) => '/communities/' . $f['cid'] . '/join',
            'data' => fn () => [],
            'effect' => fn (array $f) => (int) $scalar(
                'SELECT COUNT(*) FROM community_members WHERE community_id = :c AND user_id = :u',
                [':c' => $f['cid'], ':u' => $GLOBALS['uidA']]
            ),
            'untouched' => 0, 'achieved' => 1, 'on_side' => true,
        ],
        [
            'id' => 'E12', 'label' => 'approving a membership request', 'switch' => 'communities.enabled', 'kind' => 'void',
            'fixture' => function () use ($mkCommunity, $mkPending, $uidA, $uidB, $run) {
                $cid = $mkCommunity($uidA, 'fs-approve-' . $run)['id'];
                $mkPending($cid, $uidB);
                return ['cid' => $cid];
            },
            'path' => fn (array $f) => '/communities/' . $f['cid'] . '/approve',
            'data' => fn (array $f) => ['user' => (string) $GLOBALS['uidB']],
            'effect' => fn (array $f) => (string) $scalar(
                "SELECT status FROM community_members WHERE community_id = :c AND user_id = :u",
                [':c' => $f['cid'], ':u' => $GLOBALS['uidB']]
            ),
            'untouched' => 'requested', 'achieved' => 'active',
        ],
        [
            'id' => 'E13', 'label' => 'rejecting a membership request', 'switch' => 'communities.enabled', 'kind' => 'void',
            'fixture' => function () use ($mkCommunity, $mkPending, $uidA, $uidB, $run) {
                $cid = $mkCommunity($uidA, 'fs-reject-' . $run)['id'];
                $mkPending($cid, $uidB);
                return ['cid' => $cid];
            },
            'path' => fn (array $f) => '/communities/' . $f['cid'] . '/reject',
            'data' => fn (array $f) => ['user' => (string) $GLOBALS['uidB']],
            'effect' => fn (array $f) => (string) $scalar(
                'SELECT status FROM community_members WHERE community_id = :c AND user_id = :u',
                [':c' => $f['cid'], ':u' => $GLOBALS['uidB']]
            ),
            'untouched' => 'requested', 'achieved' => 'declined',
        ],
        [
            'id' => 'E14', 'label' => 'changing a member role', 'switch' => 'communities.enabled', 'kind' => 'void',
            'fixture' => function () use ($mkCommunity, $mkPending, $uidA, $uidB, $run) {
                $cid = $mkCommunity($uidA, 'fs-role-' . $run)['id'];
                $mkPending($cid, $uidB);
                return ['cid' => $cid];
            },
            'path' => fn (array $f) => '/communities/' . $f['cid'] . '/role',
            'data' => fn (array $f) => ['user' => (string) $GLOBALS['uidB'], 'role' => 'moderator'],
            'effect' => fn (array $f) => (string) $scalar(
                'SELECT role FROM community_members WHERE community_id = :c AND user_id = :u',
                [':c' => $f['cid'], ':u' => $GLOBALS['uidB']]
            ),
            'untouched' => 'member', 'achieved' => 'moderator',
        ],
        [
            'id' => 'E15', 'label' => 'removing a member', 'switch' => 'communities.enabled', 'kind' => 'void',
            'fixture' => function () use ($mkCommunity, $mkPending, $uidA, $uidB, $run) {
                $cid = $mkCommunity($uidA, 'fs-remove-' . $run)['id'];
                $mkPending($cid, $uidB);
                return ['cid' => $cid];
            },
            'path' => fn (array $f) => '/communities/' . $f['cid'] . '/remove',
            'data' => fn (array $f) => ['user' => (string) $GLOBALS['uidB']],
            'effect' => fn (array $f) => (int) $scalar(
                'SELECT COUNT(*) FROM community_members WHERE community_id = :c AND user_id = :u',
                [':c' => $f['cid'], ':u' => $GLOBALS['uidB']]
            ),
            'untouched' => 1, 'achieved' => 0,
        ],
        [
            'id' => 'E16', 'label' => 'the community edit form', 'switch' => 'communities.enabled', 'kind' => 'string',
            'fixture' => fn () => ['cid' => $mkCommunity($GLOBALS['uidA'], 'fs-cedit-' . $run)['id']],
            'path' => fn (array $f) => '/communities/' . $f['cid'] . '/edit',
            'data' => fn () => [],
            'effect' => fn () => null, 'untouched' => null,
        ],
        [
            'id' => 'E17', 'label' => 'updating a community', 'switch' => 'communities.enabled', 'kind' => 'void',
            'fixture' => fn () => ['cid' => $mkCommunity($GLOBALS['uidA'], 'fs-cupd-' . $run)['id']],
            'path' => fn (array $f) => '/communities/' . $f['cid'],
            'data' => fn (array $f) => ['name' => 'renamed by a blocked request ' . $run],
            'effect' => fn (array $f) => (string) $scalar(
                'SELECT name FROM communities WHERE id = :i',
                [':i' => $f['cid']]
            ),
            'untouched' => null, // per fixture: the original name
            'achieved' => 'renamed by a blocked request ' . $run,
        ],
        // discussions.enabled write paths (T-04)
        [
            'id' => 'E18', 'label' => 'starting a discussion', 'switch' => 'discussions.enabled', 'kind' => 'void',
            'fixture' => fn () => ['title' => 'fs-discussion-' . $run],
            'path' => fn () => '/discussions',
            'data' => fn (array $f) => ['title' => $f['title'], 'body' => 'blocked fixture', 'visibility' => 'public'],
            'effect' => fn (array $f) => (int) $scalar(
                'SELECT COUNT(*) FROM discussions WHERE title = :t',
                [':t' => $f['title']]
            ),
            'untouched' => 0,
        ],
        [
            'id' => 'E19', 'label' => 'replying to a discussion', 'switch' => 'discussions.enabled', 'kind' => 'void',
            'fixture' => fn () => ['d' => $mkDiscussion('fs-reply-' . $run)],
            'path' => fn (array $f) => '/discussions/' . $f['d']['id'] . '/reply',
            'data' => fn () => ['body' => 'a blocked reply'],
            'effect' => fn (array $f) => (int) $scalar(
                'SELECT reply_count FROM discussions WHERE id = :i',
                [':i' => $f['d']['id']]
            ),
            'untouched' => 0, 'achieved' => 1, 'on_side' => true,
        ],
        [
            'id' => 'E20', 'label' => 'the discussion edit form', 'switch' => 'discussions.enabled', 'kind' => 'string',
            'fixture' => fn () => ['d' => $mkDiscussion('fs-dedit-' . $run)],
            'path' => fn (array $f) => '/discussions/' . $f['d']['id'] . '/edit',
            'data' => fn () => [],
            'effect' => fn () => null, 'untouched' => null,
        ],
        [
            'id' => 'E21', 'label' => 'updating a discussion', 'switch' => 'discussions.enabled', 'kind' => 'void',
            'fixture' => fn () => ['d' => $mkDiscussion('fs-dupd-' . $run)],
            'path' => fn (array $f) => '/discussions/' . $f['d']['id'],
            'data' => fn () => ['body' => 'overwritten by a blocked request ' . $run],
            'effect' => fn (array $f) => (string) $scalar(
                'SELECT body FROM discussions WHERE id = :i',
                [':i' => $f['d']['id']]
            ),
            'untouched' => 'enforcement fixture body',
            'achieved' => 'overwritten by a blocked request ' . $run,
        ],
        // qa.enabled write paths (T-04)
        [
            'id' => 'E22', 'label' => 'asking a question', 'switch' => 'qa.enabled', 'kind' => 'void',
            'fixture' => fn () => ['title' => 'fs-question-' . $run],
            'path' => fn () => '/questions',
            'data' => fn (array $f) => ['title' => $f['title'], 'body' => 'blocked fixture', 'visibility' => 'public'],
            'effect' => fn (array $f) => (int) $scalar(
                'SELECT COUNT(*) FROM questions WHERE title = :t',
                [':t' => $f['title']]
            ),
            'untouched' => 0,
        ],
        [
            'id' => 'E23', 'label' => 'answering a question', 'switch' => 'qa.enabled', 'kind' => 'void',
            'fixture' => fn () => ['q' => $mkQuestion('fs-answer-' . $run)],
            'path' => fn (array $f) => '/questions/' . $f['q']['id'] . '/answer',
            'data' => fn () => ['body' => 'a blocked answer'],
            'effect' => fn (array $f) => (int) $scalar(
                'SELECT COUNT(*) FROM answers WHERE question_id = :q',
                [':q' => $f['q']['id']]
            ),
            'untouched' => 0, 'achieved' => 1, 'on_side' => true,
        ],
        [
            'id' => 'E24', 'label' => 'accepting an answer', 'switch' => 'qa.enabled', 'kind' => 'void',
            'fixture' => function () use ($mkQuestion, $mkAnswer, $uidB, $run) {
                $q = $mkQuestion('fs-accept-' . $run);
                $aid = $mkAnswer($q['id'], $uidB);
                return ['q' => $q, 'aid' => $aid];
            },
            'path' => fn (array $f) => '/questions/' . $f['q']['id'] . '/accept',
            'data' => fn (array $f) => ['answer' => (string) $f['aid']],
            'effect' => fn (array $f) => (int) $scalar(
                'SELECT COALESCE(accepted_answer_id, 0) FROM questions WHERE id = :i',
                [':i' => $f['q']['id']]
            ),
            'untouched' => 0, 'achieved' => null, // per fixture: the answer id
        ],
        [
            'id' => 'E25', 'label' => 'following a question', 'switch' => 'qa.enabled', 'kind' => 'void',
            'fixture' => fn () => ['q' => $mkQuestion('fs-follow-' . $run)],
            'path' => fn (array $f) => '/questions/' . $f['q']['id'] . '/follow',
            'data' => fn () => [],
            'effect' => fn (array $f) => (int) $scalar(
                'SELECT COUNT(*) FROM question_followers WHERE question_id = :q AND user_id = :u',
                [':q' => $f['q']['id'], ':u' => $GLOBALS['uidA']]
            ),
            'untouched' => 0, 'achieved' => 1,
        ],
        // admin.enabled (WZ-AZ-07): the dashboard is a closure-registered route
        // gated inline (routes/web.php:93-101), so the controller-reference scan
        // never saw it; this case is the route-level evidence that the gate is
        // real in both directions.
        [
            'id' => 'E26', 'label' => 'the administrative dashboard', 'switch' => 'admin.enabled', 'kind' => 'string',
            'fixture' => fn () => [],
            'path' => fn () => '/dashboard',
            'data' => fn () => [],
            'effect' => fn () => null, 'untouched' => null,
            'on_side' => true,
        ],
        // WZ-AZ-07 / WP-C: route-level disabled proofs for the remaining
        // interface switches, so every enforced switch has direct-route evidence
        // and not only gate-level or source-wiring evidence. Their enabled-side
        // reachability is already asserted by the journey suites (search and the
        // personal timeline by HttpJourneyRegression, the related surface by its
        // H8b, following by HttpIntegrationRegression and the MD journey).
        [
            'id' => 'E27', 'label' => 'search', 'switch' => 'search.enabled', 'kind' => 'string',
            'fixture' => fn () => [],
            'path' => fn () => '/search?q=' . $run,
            'data' => fn () => [],
            'effect' => fn () => null, 'untouched' => null,
        ],
        [
            'id' => 'E28', 'label' => 'the related-content panel', 'switch' => 'knowledge_graph.enabled', 'kind' => 'string',
            'fixture' => fn () => ['writ' => $mkWrit('kg')],
            'path' => fn (array $f) => '/writs/' . $f['writ']['public_id'] . '/related',
            'data' => fn () => [],
            'effect' => fn () => null, 'untouched' => null,
        ],
        [
            'id' => 'E29', 'label' => 'the personal timeline', 'switch' => 'timelines.personal', 'kind' => 'string',
            'fixture' => fn () => [],
            'path' => fn () => '/timeline',
            'data' => fn () => [],
            'effect' => fn () => null, 'untouched' => null,
        ],
        [
            'id' => 'E30', 'label' => 'the community timeline', 'switch' => 'timelines.community', 'kind' => 'string',
            'fixture' => fn () => ['cid' => $mkCommunity($GLOBALS['uidA'], 'fs-timeline-' . $GLOBALS['run'])['id']],
            'path' => fn (array $f) => '/communities/' . $f['cid'] . '/timeline',
            'data' => fn () => [],
            'effect' => fn () => null, 'untouched' => null,
        ],
        [
            'id' => 'E31', 'label' => 'filing a report', 'switch' => 'reporting.enabled', 'kind' => 'void',
            'fixture' => fn () => ['writ' => $mkWrit('report')],
            'path' => fn (array $f) => '/report/' . $f['writ']['public_id'],
            'data' => fn () => ['subject_type' => 'writ', 'reason' => 'a blocked report', 'detail' => 'must not be filed'],
            'effect' => fn (array $f) => (int) $scalar(
                'SELECT COUNT(*) FROM reports WHERE subject_type = :t AND subject_id = :s AND reporter_id = :r',
                [':t' => 'writ', ':s' => $f['writ']['id'], ':r' => $GLOBALS['uidA']]
            ),
            'untouched' => 0,
        ],
        [
            'id' => 'E32', 'label' => 'following a user', 'switch' => 'social.follow', 'kind' => 'void',
            'fixture' => fn () => [],
            'path' => fn () => '/follow/' . $GLOBALS['uidB'],
            'data' => fn () => [],
            'effect' => fn () => (int) $scalar(
                'SELECT COUNT(*) FROM follows WHERE follower_id = :f AND following_id = :t',
                [':f' => $GLOBALS['uidA'], ':t' => $GLOBALS['uidB']]
            ),
            'untouched' => 0,
        ],
        // qa.enabled edit form + update (WZ-AZ-08 / T-16: the routes existed
        // since WZ-37 pointing at methods that never did; both are implemented
        // now and gated like every other QA write). The workflow, the
        // stranger refusal and the failure paths are QaEditRouteRegression's
        // evidence; these two cases are the switch-off half.
        [
            'id' => 'E33', 'label' => 'the question edit form', 'switch' => 'qa.enabled', 'kind' => 'string',
            'fixture' => fn () => ['q' => $mkQuestion('fs-qedit-' . $run)],
            'path' => fn (array $f) => '/questions/' . $f['q']['id'] . '/edit',
            'data' => fn () => [],
            'effect' => fn () => null, 'untouched' => null,
            'on_side' => true,
        ],
        [
            'id' => 'E34', 'label' => 'updating a question', 'switch' => 'qa.enabled', 'kind' => 'void',
            'fixture' => fn () => ['q' => $mkQuestion('fs-qupdate-' . $run)],
            'path' => fn (array $f) => '/questions/' . $f['q']['id'],
            'data' => fn (array $f) => ['title' => 'revised by an enabled switch ' . $run, 'body' => 'revised body'],
            'effect' => fn (array $f) => (string) $scalar(
                'SELECT title FROM questions WHERE id = :i',
                [':i' => $f['q']['id']]
            ),
            'untouched' => 'fs-qupdate-' . $run,
            'achieved' => 'revised by an enabled switch ' . $run,
            'on_side' => true,
        ],
    ];

    // ---- the off-side run: every gated route, blocked and state-unchanged --------
    foreach ($cases as $case) {
        $fixture = ($case['fixture'])();

        // Per-fixture expectations for effects whose baseline depends on the fixture.
        $untouched = $case['untouched'];
        if ($case['id'] === 'E8') {
            $untouched = $fixture['writ']['content'];
        }
        if ($case['id'] === 'E17') {
            $stmt = $pdo->prepare('SELECT name FROM communities WHERE id = :i');
            $stmt->execute([':i' => $fixture['cid']]);
            $untouched = (string) $stmt->fetchColumn();
        }

        $switchOff($case['switch']);
        try {
            clear_rate_limits($rlDir);
            $data = ($case['data'])($fixture);
            $data['_token'] = $csrf;
            $method = $case['kind'] === 'string' ? 'GET' : 'POST';
            $resp = http_req($method, $base . ($case['path'])($fixture), $data, $jar);

            if ($case['kind'] === 'string') {
                ok($resp['code'] === 503, $case['id'] . ' ' . $case['label'] . ' is refused with 503 while ' . $case['switch'] . ' is off',
                    ['code' => $resp['code'], 'switch' => $case['switch']]);
            } else {
                $blocked = in_array($resp['code'], [302, 303], true)
                    && str_contains((string) $resp['headers'], 'Location: /');
                ok($blocked, $case['id'] . ' ' . $case['label'] . ' is redirected away while ' . $case['switch'] . ' is off',
                    ['code' => $resp['code'], 'switch' => $case['switch']]);

                $after = ($case['effect'])($fixture);
                ok($after === $untouched, $case['id'] . ' ' . $case['label'] . ' produced no state change',
                    ['expected' => $untouched, 'actual' => $after, 'switch' => $case['switch']]);
            }
        } finally {
            $switchOn($case['switch']);
        }
    }

    // ---- the on-side proof: a gate is a gate, not a permanent block --------------
    foreach ($cases as $case) {
        if (empty($case['on_side'])) {
            continue;
        }
        $fixture = ($case['fixture'])();
        $switchOn($case['switch']);
        try {
            clear_rate_limits($rlDir);
            $data = ($case['data'])($fixture);
            $data['_token'] = $csrf;
            // String-kind cases are GET routes (E26); their on-side proof is the
            // success code alone - there is no state change to assert.
            $method = $case['kind'] === 'string' ? 'GET' : 'POST';
            $resp = http_req($method, $base . ($case['path'])($fixture), $data, $jar);
            ok(in_array($resp['code'], [200, 302, 303], true), $case['id'] . ' ' . $case['label'] . ' succeeds while ' . $case['switch'] . ' is on',
                ['code' => $resp['code']]);

            if ($case['kind'] === 'string') {
                continue;
            }

            $achieved = $case['achieved'];
            if ($case['id'] === 'E24') {
                $achieved = $fixture['aid'];
            }
            $after = ($case['effect'])($fixture);
            ok($after === $achieved, $case['id'] . ' ' . $case['label'] . ' performs its action while the switch is on',
                ['expected' => $achieved, 'actual' => $after]);
        } finally {
            $switchOn($case['switch']);
        }
    }

    // ---- the documented exceptions ------------------------------------------------
    // EX1: leaving stays available while communities is off (trap principle).
    $leaveCid = $mkCommunity($uidB, 'fs-leave-' . $run)['id'];
    $mkMembership($leaveCid, $uidA, 'active');
    $switchOff('communities.enabled');
    try {
        clear_rate_limits($rlDir);
        $resp = http_req('POST', $base . '/communities/' . $leaveCid . '/leave', ['_token' => $csrf], $jar);
        $status = (string) $scalar(
            'SELECT status FROM community_members WHERE community_id = :c AND user_id = :u',
            [':c' => $leaveCid, ':u' => $uidA]
        );
        ok($resp['code'] === 302 && $status === 'left',
            'EX1 leaving a community still works while communities.enabled is off',
            ['code' => $resp['code'], 'status' => $status]);
    } finally {
        $switchOn('communities.enabled');
    }

    // EX2/EX3: the writ archive stays readable while publishing is off - a switch
    // disables the action, not the archive.
    $archiveWrit = $mkWrit('archive');
    $switchOff('publishing.enabled');
    try {
        $index = http_req('GET', $base . '/writs', [], $jar);
        ok($index['code'] === 200, 'EX2 the writs index stays readable while publishing.enabled is off',
            ['code' => $index['code'], 'errno' => $index['errno'], 'errstr' => $index['errstr']]);
        $show = http_req('GET', $base . '/writs/' . $archiveWrit['public_id'], [], $jar);
        ok($show['code'] === 200, 'EX3 a writ detail page stays readable while publishing.enabled is off',
            [
                'code' => $show['code'],
                'errno' => $show['errno'],
                'errstr' => $show['errstr'],
                'public_id' => $archiveWrit['public_id'],
                'writ_id' => $archiveWrit['id'],
            ]);
    } finally {
        $switchOn('publishing.enabled');
    }
} catch (Throwable $e) {
    ok(false, 'harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

// ---- best-effort cleanup (fixture rows; the runner's database is disposable) ----
try {
    $pdo = Connection::getInstance();
    $pdo->prepare("DELETE FROM reactions WHERE user_id IN (SELECT id FROM users WHERE email LIKE :p)")->execute([':p' => "%_{$run}@example.invalid"]);
    $pdo->prepare('DELETE FROM question_followers WHERE user_id IN (SELECT id FROM users WHERE email LIKE :p)')->execute([':p' => "%_{$run}@example.invalid"]);
    $pdo->prepare('DELETE FROM answers WHERE author_id IN (SELECT id FROM users WHERE email LIKE :p)')->execute([':p' => "%_{$run}@example.invalid"]);
    $pdo->prepare('DELETE FROM questions WHERE author_id IN (SELECT id FROM users WHERE email LIKE :p)')->execute([':p' => "%_{$run}@example.invalid"]);
    $pdo->prepare('DELETE FROM discussion_replies WHERE author_id IN (SELECT id FROM users WHERE email LIKE :p)')->execute([':p' => "%_{$run}@example.invalid"]);
    $pdo->prepare('DELETE FROM discussions WHERE author_id IN (SELECT id FROM users WHERE email LIKE :p)')->execute([':p' => "%_{$run}@example.invalid"]);
    $pdo->prepare('DELETE FROM community_members WHERE user_id IN (SELECT id FROM users WHERE email LIKE :p)')->execute([':p' => "%_{$run}@example.invalid"]);
    $pdo->prepare('DELETE FROM communities WHERE owner_id IN (SELECT id FROM users WHERE email LIKE :p)')->execute([':p' => "%_{$run}@example.invalid"]);
    $pdo->prepare('DELETE FROM notification_preferences WHERE user_id IN (SELECT id FROM users WHERE email LIKE :p)')->execute([':p' => "%_{$run}@example.invalid"]);
    $pdo->prepare('DELETE FROM notifications WHERE user_id IN (SELECT id FROM users WHERE email LIKE :p)')->execute([':p' => "%_{$run}@example.invalid"]);
    $pdo->prepare('DELETE FROM writs WHERE user_id IN (SELECT id FROM users WHERE email LIKE :p)')->execute([':p' => "%_{$run}@example.invalid"]);
    $pdo->prepare('DELETE FROM users WHERE email LIKE :p')->execute([':p' => "%_{$run}@example.invalid"]);
} catch (Throwable $e) {
    cleanupFail('fixture cleanup: ' . $e->getMessage());
}

echo 'SUMMARY ' . json_encode(['PASS' => $pass, 'FAIL' => $fail, 'CLEANUP-ERRORS' => $cleanupErrors]) . "\n";
exit($fail > 0 ? 1 : 0);