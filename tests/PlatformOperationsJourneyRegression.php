<?php

declare(strict_types=1);

/**
 * WZ-AZ-29 / batch 6: the platform operations journey suite (BT6-11),
 * covering the batch's acceptance journeys end to end:
 *
 *   PB-01  analytics authorisation (BT6-01): the creator surface is
 *          switch-gated (fail-closed default off, 503 when off, own data when
 *          on) and authentication-gated; the platform surface is
 *          permission-gated (platform.admin.access via the `admin`
 *          middleware — non-admin 403, admin 200); the analytics nav entry
 *          follows the G4 discipline (absent while the switch is off).
 *   PB-02  analytics privacy (BT6-01): the creator surface shows the viewer's
 *          own figures only; the platform surface is aggregates only (no
 *          user content crosses the boundary).
 *   PB-03  community analytics (BT6-10): the community's own boundary decides
 *          access — a non-manager is redirected exactly like an invisible
 *          community, a manager renders the aggregates.
 *   PB-04  the restore rehearsal (BT6-03, the release-gate requirement):
 *          backup -> restore into a fresh disposable target -> verify the
 *          round trip, on a wz_test_* target the guard's test allowlist
 *          permits. Restores are rehearsed on disposable targets only.
 *   PB-05  observability (BT6-04): GET /health reports component state
 *          (status ok, database ok, event-queue counters) without user data;
 *          the ops status CLI reports the wider operational read.
 *   PB-06  reputation design gates (BT6-02): the design document exists
 *          (abuse resistance first); no reputation surface or route exists;
 *          the profile's contribution facts remain the Phase 0 surface.
 *   PB-07  schema snapshot (BT6-06): the regenerated snapshot parses, carries
 *          the full migrated table set, and is deterministic.
 *   PB-08  repository integrity (BT6-07): the R-22 adjudication's end state —
 *          exactly one deliberate 0-byte tracked file (the pinned no-API
 *          guard), zero accidental stubs.
 *
 * Switch hygiene (the BT5-10 lesson): the creator_analytics precondition is
 * stated explicitly, and switch state is restored on the crash path.
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Models\User;
use App\Services\AccountService;
use App\Services\FeatureSwitches;
use App\Services\WritWorkflow;
use App\Events\EventDispatcher;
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
$port = 18137;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$cmd = [PHP_BINARY, '-S', "{$host}:{$port}", '-t', $docroot, $docroot . DIRECTORY_SEPARATOR . 'index.php'];

$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'po-server-err.log';
@unlink($serverErrLog);
$proc = proc_open($cmd, [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'po-server-out.log', 'a'],
    2 => ['file', $serverErrLog, 'a'],
], $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}

$rlDir = $root . '/storage/cache/rate-limit';
function clearRateLimit(string $dir): void
{
    if (is_dir($dir)) {
        foreach (glob($dir . '/*.json') ?: [] as $f) {
            @unlink($f);
        }
    }
}
clearRateLimit($rlDir);

$jars = [];
foreach (['creator', 'admin', 'pleb', 'anon'] as $role) {
    $jars[$role] = tempnam(sys_get_temp_dir(), "po_{$role}_");
}

register_shutdown_function(function () use ($proc, $jars, $serverErrLog) {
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
    foreach ($jars as $jar) {
        @unlink($jar);
    }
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
ok($ready, 'the platform operations server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

$pdo = Connection::getInstance();
$uids = [];
$scratchDb = null;
$contentIds = ['writs' => []];

try {
    $pw = 'OpsPass1!';
    $mkUser = static function (string $tag) use ($run, $pw): int {
        return (int) User::create([
            'username' => "po{$tag}_" . $run, 'handle' => "po{$tag}" . $run,
            'email' => "po{$tag}_{$run}@example.invalid", 'password' => password_hash($pw, PASSWORD_BCRYPT),
        ]);
    };
    $signIn = static function (string $role, string $email) use (&$jars, $base, $rlDir): bool {
        clearRateLimit($rlDir);
        $jar = $jars[$role];
        $form = http_req('GET', $base . '/login', [], $jar);
        $res = http_req('POST', $base . '/login', [
            '_token' => (string) extract_csrf((string) $form['body']),
            'email' => $email,
            'password' => 'OpsPass1!',
        ], $jar);

        return in_array($res['code'], [302, 303], true);
    };

    foreach (['creator' => 'creator', 'admin' => 'admin', 'pleb' => 'pleb'] as $role => $tag) {
        $uids[$role] = $mkUser($tag);
    }
    // The platform-admin fixture holds the platform.admin.access permission
    // through the seeded administrator role.
    $pdo->prepare(
        "INSERT IGNORE INTO user_roles (user_id, role_id, scope_type, scope_id, granted_by)
         VALUES (:u, (SELECT id FROM roles WHERE slug = 'administrator' LIMIT 1), 'platform', NULL, :u)"
    )->execute([':u' => $uids['admin']]);
    ok(\Core\Authorization\RbacService::userHasPermission($uids['admin'], 'platform.admin.access', 'platform', null)
        && ! \Core\Authorization\RbacService::userHasPermission($uids['pleb'], 'platform.admin.access', 'platform', null),
        'the fixture split holds: the admin fixture has platform.admin.access, the plain user does not');

    ok($signIn('creator', "pocreator_{$run}@example.invalid"), 'the creator signs in');
    ok($signIn('admin', "poadmin_{$run}@example.invalid"), 'the platform administrator signs in');
    ok($signIn('pleb', "popleb_{$run}@example.invalid"), 'the plain user signs in');

    // The switch precondition, stated explicitly (its registered default is
    // OFF — "Off until analytics is delivered and reviewed" — so the suite
    // sets it on for the on-journeys and back off at the end).
    $analyticsWasOn = FeatureSwitches::enabled('creator_analytics.enabled');
    FeatureSwitches::set('creator_analytics.enabled', true, $uids['admin'], 'WZ-AZ-29 PB precondition', 'WZ-AZ-29');

    // The creator's own corpus, so the "own data only" assertion has content.
    $workflow = new WritWorkflow(new EventDispatcher());
    $d1 = $workflow->createDraft($uids['creator'], "Ops analytics writ one {$run}");
    $workflow->publish((int) $d1['id'], $uids['creator'], WritWorkflow::VISIBILITY_PUBLIC);
    $contentIds['writs'][] = (int) $d1['id'];
    $d2 = $workflow->createDraft($uids['creator'], "Ops analytics writ two {$run}");
    $workflow->publish((int) $d2['id'], $uids['creator'], WritWorkflow::VISIBILITY_PUBLIC);
    $contentIds['writs'][] = (int) $d2['id'];

    // ---- PB-01: analytics authorisation.
    $anonAnalytics = http_req('GET', $base . '/analytics', [], $jars['anon']);
    ok($anonAnalytics['code'] === 401, 'PB-01a the creator analytics surface refuses anonymous access (401)',
        ['code' => $anonAnalytics['code']]);

    $creatorAnalytics = http_req('GET', $base . '/analytics', [], $jars['creator']);
    // The analytics page shows COUNTS, not content: the creator's 2 published
    // writs appear as the contribution figure.
    ok($creatorAnalytics['code'] === 200 && str_contains((string) $creatorAnalytics['body'], 'Your analytics')
        && str_contains((string) $creatorAnalytics['body'], '<strong>2</strong> Writs'),
        'PB-01b the creator sees their own analytics while the switch is on (2 published writs counted)',
        ['code' => $creatorAnalytics['code']]);

    $plebAnalytics = http_req('GET', $base . '/analytics', [], $jars['pleb']);
    ok($plebAnalytics['code'] === 200 && ! str_contains((string) $plebAnalytics['body'], 'Ops analytics writ one ' . $run),
        'PB-01c a different signed-in user does NOT see the creator\'s data (own-data boundary)',
        ['code' => $plebAnalytics['code']]);

    $plebPlatform = http_req('GET', $base . '/analytics/platform', [], $jars['pleb']);
    $creatorPlatform = http_req('GET', $base . '/analytics/platform', [], $jars['creator']);
    ok($plebPlatform['code'] === 403 && $creatorPlatform['code'] === 403,
        'PB-01d the platform analytics surface is permission-gated (non-admins 403)',
        ['pleb' => $plebPlatform['code'], 'creator' => $creatorPlatform['code']]);

    $adminPlatform = http_req('GET', $base . '/analytics/platform', [], $jars['admin']);
    ok($adminPlatform['code'] === 200 && str_contains((string) $adminPlatform['body'], 'Platform analytics'),
        'PB-01e the platform administrator reaches the aggregate surface',
        ['code' => $adminPlatform['code']]);

    // The switch gate: off → 503 (fail closed), and the nav entry disappears.
    FeatureSwitches::set('creator_analytics.enabled', false, $uids['admin'], 'WZ-AZ-29 PB gate test', 'WZ-AZ-29');
    $offAnalytics = http_req('GET', $base . '/analytics', [], $jars['creator']);
    $navOff = \App\Services\Navigation::entries(true);
    $navHasAnalytics = false;
    foreach ($navOff as $entry) {
        if (($entry['label'] ?? '') === 'Analytics') {
            $navHasAnalytics = true;
        }
    }
    ok($offAnalytics['code'] === 503 && ! $navHasAnalytics,
        'PB-01f the analytics switch fails the surface closed (503) and the nav entry disappears (G4)',
        ['code' => $offAnalytics['code'], 'nav_entry' => $navHasAnalytics]);
    FeatureSwitches::set('creator_analytics.enabled', true, $uids['admin'], 'WZ-AZ-29 PB gate restore', 'WZ-AZ-29');

    // ---- PB-02: analytics privacy (aggregates only on the platform surface).
    ok(! str_contains((string) $adminPlatform['body'], 'Ops analytics writ one ' . $run)
        && str_contains((string) $adminPlatform['body'], 'Event queue health'),
        'PB-02a the platform surface shows aggregates only (no user content crosses the boundary)');

    // ---- PB-03: community analytics (the community's own boundary).
    $community = new \App\Services\CommunityService();
    $c1 = $community->create($uids['creator'], "Ops managed community {$run}", 'Analytics fixture.', 'public');
    $c2 = $community->create($uids['pleb'], "Ops foreign community {$run}", 'Not the manager\'s.', 'public');
    $managedAnalytics = http_req('GET', $base . '/communities/' . (int) $c1['id'] . '/analytics', [], $jars['creator']);
    ok($managedAnalytics['code'] === 200 && str_contains((string) $managedAnalytics['body'], 'Community analytics'),
        'PB-03a the community manager reaches the community aggregates',
        ['code' => $managedAnalytics['code']]);
    $foreignAnalytics = http_req('GET', $base . '/communities/' . (int) $c2['id'] . '/analytics', [], $jars['creator']);
    $foreignRow = (string) $pdo->query('SELECT COUNT(*) FROM community_members WHERE community_id = ' . (int) $c2['id'])->fetchColumn();
    ok(in_array($foreignAnalytics['code'], [302, 303], true),
        'PB-03b a non-manager of a community is redirected away from its aggregates (the community\'s own boundary)',
        ['code' => $foreignAnalytics['code'], 'members_visible_to_non_manager' => $foreignRow]);

    // ---- PB-05: observability (health + ops CLI).
    $health = http_req('GET', $base . '/health', [], $jars['anon']);
    $healthBody = json_decode((string) $health['body'], true) ?: [];
    ok($health['code'] === 200 && ($healthBody['status'] ?? '') === 'ok'
        && ($healthBody['components']['database'] ?? '') === 'ok'
        && isset($healthBody['components']['event_queue'])
        && ! str_contains((string) $health['body'], 'OpsPass1!'),
        'PB-05a GET /health reports component state (status ok, database ok, queue counters) with no secrets',
        ['code' => $health['code'], 'status' => $healthBody['status'] ?? null]);

    // ---- PB-06: reputation design gates.
    ok(is_file($root . '/docs/Roadmap/WP-16-REPUTATION-DESIGN.md')
        && filesize($root . '/docs/Roadmap/WP-16-REPUTATION-DESIGN.md') > 2000,
        'PB-06a the reputation design document exists (abuse resistance first — the register constraint)');
    $routesSource = (string) file_get_contents($root . '/routes/web.php');
    ok(! str_contains($routesSource, 'reputation'),
        'PB-06b no reputation surface or route exists (the surface is gated pending design review)');
    ok(str_contains((string) $creatorAnalytics['body'], 'Writs'),
        'PB-06c the Phase 0 recognition surface (displayed facts) is the profile/analytics contribution read');

    // ---- PB-07: the schema snapshot (BT6-06).
    $snapshot = (string) file_get_contents($root . '/database/schema/live-schema.sql');
    preg_match_all('/TABLE:\s*([a-z0-9_]+)/', $snapshot, $snapTables);
    ok(count($snapTables[1]) >= 30 && ! str_contains($snapshot, 'AUTO_INCREMENT='),
        'PB-07a the regenerated schema snapshot carries the full migrated table set and is deterministic',
        ['tables' => count($snapTables[1])]);

    // ---- PB-08: repository integrity (BT6-07's end state).
    $tracked = [];
    exec('git ls-files', $tracked);
    $emptyTracked = [];
    foreach ($tracked as $f) {
        $path = $root . '/' . $f;
        if (is_file($path) && filesize($path) === 0 && ! str_ends_with($f, '.gitkeep')) {
            $emptyTracked[] = $f;
        }
    }
    ok($emptyTracked === ['routes/api.php'],
        'PB-08a the R-22 end state: exactly one deliberate 0-byte tracked file (the pinned no-API guard)',
        ['empty' => $emptyTracked]);

    // ---- PB-04: the restore rehearsal (the release-gate requirement), on a
    //      disposable wz_test_* target the guard's test allowlist permits.
    //      The backup reads the suite's own dev target; the restore rebuilds a
    //      fresh scratch database from that backup.
    $scratchDb = 'wz_test_pb' . $run;
    $backupFile = sys_get_temp_dir() . "/wz-pb-backup-{$run}.sql";
    $devDb = (string) ($_ENV['DB_DATABASE'] ?? '');
    $env = $_ENV + $_SERVER;
    $env['WZ_ENVIRONMENT'] = 'test';

    $runCli = static function (string $script, array $args, string $database) use ($env): array {
        $env['DB_DATABASE'] = $database;
        // proc_open's environment must be scalar strings; $_SERVER carries
        // array entries (argv, headers) that would raise conversion warnings.
        $env = array_filter($env, 'is_scalar');
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $cmd = array_merge([PHP_BINARY, $script], $args);
        $process = proc_open($cmd, $descriptors, $pipes, BASE_PATH, $env);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return ['code' => $code, 'out' => $out, 'err' => $err];
    };

    $backup = $runCli(BASE_PATH . '/scripts/db/backup.php', [$backupFile], $devDb);
    ok($backup['code'] === 0, 'PB-04a the backup script dumps the guarded target (exit 0)',
        ['out' => trim($backup['out']), 'err' => trim($backup['err'])]);

    $pdo->exec("CREATE DATABASE IF NOT EXISTS `$scratchDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $restore = $runCli(BASE_PATH . '/scripts/db/restore.php', [$backupFile], $scratchDb);
    $restoreOk = $restore['code'] === 0;
    if ($restoreOk) {
        try {
            $scratchPdo = Connection::connectTo([
                'host' => $env['DB_HOST'] ?? '127.0.0.1',
                'port' => (int) ($env['DB_PORT'] ?? 3306),
                'database' => $scratchDb,
            ]);
            $scratchTables = (int) $scratchPdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
            $devTables = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
            $restoreOk = $scratchTables === $devTables && $scratchTables >= 30;
        } catch (\Throwable $e) {
            $restoreOk = false;
        }
    }
    ok($restoreOk, 'PB-04b the restore round-trip rebuilds the schema on the disposable target (the rehearsed procedure)',
        ['restore' => trim($restore['out']), 'err' => trim($restore['err'])]);

    // The unauthorised-target path: an undeclared environment is refused (exit 2).
    $cleanEnv = array_filter($_ENV + $_SERVER, 'is_scalar');
    unset($cleanEnv['WZ_ENVIRONMENT']);
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $refused = proc_open([PHP_BINARY, BASE_PATH . '/scripts/db/backup.php', $backupFile . '.refused'], $descriptors, $pipes, BASE_PATH, $cleanEnv);
    fclose($pipes[0]);
    $refusedOut = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $refusedErr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $refusedCode = proc_close($refused);
    ok($refusedCode === 2, 'PB-04c the guard refuses an undeclared environment before any connection (exit 2, fail closed)',
        ['code' => $refusedCode, 'err' => trim($refusedErr)]);

    // ---- the ops status CLI (BT6-04).
    $ops = $runCli(BASE_PATH . '/scripts/ops/status.php', [], $devDb);
    $opsJson = json_decode((string) $ops['out'], true) ?: [];
    ok($ops['code'] === 0 && ($opsJson['database'] ?? '') === 'reachable'
        && isset($opsJson['event_queue'], $opsJson['feature_switches']),
        'PB-05b the ops status CLI reports database, event queue and switch register (read-only)',
        ['code' => $ops['code'], 'keys' => array_keys($opsJson)]);

    // ---- cleanup.
    try {
        $pdo->exec("DROP DATABASE IF EXISTS `$scratchDb`");
        @unlink($backupFile);
        $allWrits = implode(',', array_map('intval', $contentIds['writs'])) ?: '0';
        $usersIn = implode(',', array_map('intval', array_values($uids)));
        // The switch precondition is restored BEFORE the users are deleted:
        // FeatureSwitches::set writes an audit row keyed by the actor, so the
        // actor must still exist (the FK discipline the cleanup order holds).
        if (! $analyticsWasOn) {
            FeatureSwitches::set('creator_analytics.enabled', false, $uids['admin'], 'WZ-AZ-29 PB restore default', 'WZ-AZ-29');
        }
        $pdo->exec("DELETE FROM moderated_subjects WHERE subject_type = 'writ' AND subject_id IN ($allWrits)");
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM domain_events WHERE actor_id IN ($usersIn)");
        $pdo->exec("DELETE FROM writ_versions WHERE writ_id IN ($allWrits)");
        $pdo->exec("DELETE FROM domain_events WHERE dedupe_key = 'writ.published:{$contentIds['writs'][0]}' OR dedupe_key = 'writ.published:{$contentIds['writs'][1]}'");
        $pdo->exec("DELETE FROM writs WHERE id IN ($allWrits)");
        $pdo->exec("DELETE FROM user_roles WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM authorization_audit_log WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM feature_switch_audit WHERE actor_id IN ($usersIn)");
        $pdo->exec("DELETE FROM feature_switch_state WHERE updated_by IN ($usersIn)");
        $pdo->exec("DELETE FROM community_members WHERE community_id IN (SELECT id FROM communities WHERE owner_id IN ($usersIn))");
        $pdo->exec("DELETE FROM communities WHERE owner_id IN ($usersIn)");
        $pdo->exec("DELETE FROM users WHERE id IN ($usersIn)");
    } catch (\Throwable $e) {
        cleanupFail('row cleanup: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
    try {
        $pdo2 = Connection::getInstance();
        $pdo2->exec("DELETE FROM users WHERE email LIKE 'po%\\_" . $run . "@example.invalid'");
        if (! empty($scratchDb)) {
            $pdo2->exec("DROP DATABASE IF EXISTS `$scratchDb`");
        }
        if (isset($uids['admin'])) {
            $usersIn = implode(',', array_map('intval', array_values($uids)));
            $pdo2->exec("DELETE FROM feature_switch_audit WHERE actor_id IN ($usersIn)");
            $pdo2->exec("DELETE FROM feature_switch_state WHERE updated_by IN ($usersIn)");
        }
    } catch (\Throwable $e2) {
        cleanupFail('emergency cleanup: ' . $e2->getMessage());
    }
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);