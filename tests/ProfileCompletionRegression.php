<?php

declare(strict_types=1);

/**
 * WZ-AZ-26 / WP-15: profile completion (domain B) + the object-level
 * authorisation audit for the profile boundary (batch 3).
 *
 * Covers the directive's eighteen areas: profile retrieval, editing, input
 * validation, expertise/interests, contribution history, profile visibility,
 * cross-user access, identifier manipulation, account closure, session
 * invalidation, avatar ownership/validation, search integration, restricted-
 * contribution exclusion, direct-route access, API access, migration safety,
 * feature-switch behaviour, and the Social Graph integration contracts.
 *
 * The authorisation posture under test: the profile write targets Auth::id(),
 * never request input, so cross-user modification and identifier manipulation
 * are structurally impossible; contribution counts are public-scope and
 * query-level, so they cannot leak inaccessible material.
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Models\User;
use App\Services\AccountService;
use App\Services\DiscussionService;
use App\Services\ModerationService;
use App\Services\ProfileService;
use App\Services\QaService;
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
$port = 18134;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$cmd = [PHP_BINARY, '-S', "{$host}:{$port}", '-t', $docroot, $docroot . DIRECTORY_SEPARATOR . 'index.php'];

$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'pc-server-err.log';
@unlink($serverErrLog);
$proc = proc_open($cmd, [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'pc-server-out.log', 'a'],
    2 => ['file', $serverErrLog, 'a'],
], $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}

$jarOwner = tempnam(sys_get_temp_dir(), 'pc_owner_');
$jarStranger = tempnam(sys_get_temp_dir(), 'pc_stranger_');
$jarMod = tempnam(sys_get_temp_dir(), 'pc_mod_');
$jarAnon = tempnam(sys_get_temp_dir(), 'pc_anon_');

$rlDir = $root . '/storage/cache/rate-limit';
if (is_dir($rlDir)) {
    foreach (glob($rlDir . '/*.json') ?: [] as $f) {
        @unlink($f);
    }
}

register_shutdown_function(function () use ($proc, $jarOwner, $jarStranger, $jarMod, $jarAnon, $serverErrLog) {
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
ok($ready, 'the profile server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

$pdo = Connection::getInstance();
$uidOwner = 0;
$uidStranger = 0;
$uidMod = 0;
$ownerHandle = '';
$contentIds = ['writs' => [], 'questions' => [], 'discussions' => [], 'answers' => []];

try {
    $pw = 'ProfilePass1!';
    $mkUser = static function (string $tag) use ($run, $pw): array {
        $id = (int) User::create([
            'username' => "pc{$tag}_" . $run, 'handle' => "pc{$tag}" . $run,
            'email' => "pc{$tag}_{$run}@example.invalid", 'password' => password_hash($pw, PASSWORD_BCRYPT),
        ]);

        return ['id' => $id, 'handle' => "pc{$tag}" . $run];
    };
    $owner = $mkUser('o');
    $stranger = $mkUser('s');
    $mod = $mkUser('m');
    $uidOwner = $owner['id'];
    $uidStranger = $stranger['id'];
    $uidMod = $mod['id'];
    $ownerHandle = $owner['handle'];

    $signIn = static function (string $jar, string $email, string $pw) use ($base): bool {
        $form = http_req('GET', $base . '/login', [], $jar);
        $res = http_req('POST', $base . '/login', [
            '_token' => (string) extract_csrf((string) $form['body']),
            'email' => $email,
            'password' => $pw,
        ], $jar);

        return in_array($res['code'], [302, 303], true);
    };
    ok($signIn($jarOwner, "pco_{$run}@example.invalid", $pw), 'the owner signs in');
    ok($signIn($jarStranger, "pcs_{$run}@example.invalid", $pw), 'the stranger signs in');

    $workflow = new WritWorkflow(new \App\Events\EventDispatcher());
    $qa = new QaService();
    $disc = new DiscussionService();

    // ---- PC-16: migration safety (the columns exist, nullable, existing data intact).
    $cols = [];
    foreach ($pdo->query("SHOW COLUMNS FROM users WHERE Field IN ('expertise','interests')")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $cols[$c['Field']] = $c;
    }
    ok(isset($cols['expertise'], $cols['interests'])
        && $cols['expertise']['Null'] === 'YES' && $cols['interests']['Null'] === 'YES',
        'PC-16 the expertise/interests columns exist and are nullable (additive migration)',
        ['cols' => array_keys($cols)]);

    // ---- PC-03/PC-04: service-level validation + normalisation (fast, no server).
    $tags = ProfileService::normalizeTags('PHP, php,  Security ,,' . str_repeat('x', 80));
    ok($tags === ['PHP', 'Security', substr(str_repeat('x', 80), 0, 50)],
        'PC-03a tags are trimmed, deduplicated case-insensitively, and length-capped',
        ['tags' => $tags]);
    ok(ProfileService::normalizeTags("a\x00b\ncontrol\rc") === ['ab', 'control', 'c'],
        'PC-03b control characters are stripped',
        ['tags' => ProfileService::normalizeTags("a\x00b\ncontrol\rc")]);
    $many = ProfileService::normalizeTags(implode(',', range(1, 40)));
    ok(count($many) === ProfileService::TAG_MAX_ITEMS,
        'PC-03c the tag list is bounded',
        ['count' => count($many)]);
    $norm = ProfileService::normalizeProfile(['display_name' => str_repeat('n', 150), 'bio' => str_repeat('b', 3000)]);
    ok(! empty($norm['errors']) && mb_strlen($norm['fields']['display_name']) === ProfileService::NAME_MAX,
        'PC-03d over-long display name and bio are reported and capped',
        ['errors' => $norm['errors']]);
    ok(ProfileService::decodeTags(null) === [] && ProfileService::decodeTags('not-json') === []
        && ProfileService::decodeTags(json_encode(['A', 'B'])) === ['A', 'B'],
        'PC-04a stored tag JSON decodes cleanly; invalid/absent decodes to empty');

    // ---- Contribution fixtures: published writs, a restricted writ, a draft,
    //      a public question, an answer to it, a public discussion.
    $pub1 = $workflow->createDraft($uidOwner, "Profile contribution writ one {$run}.");
    $workflow->publish((int) $pub1['id'], $uidOwner, WritWorkflow::VISIBILITY_PUBLIC);
    $contentIds['writs'][] = (int) $pub1['id'];
    $pub2 = $workflow->createDraft($uidOwner, "Profile contribution writ two {$run}.");
    $workflow->publish((int) $pub2['id'], $uidOwner, WritWorkflow::VISIBILITY_PUBLIC);
    $contentIds['writs'][] = (int) $pub2['id'];
    $restr = $workflow->createDraft($uidOwner, "Profile restricted writ {$run}.");
    $workflow->publish((int) $restr['id'], $uidOwner, WritWorkflow::VISIBILITY_PUBLIC);
    $contentIds['writs'][] = (int) $restr['id'];
    $draftW = $workflow->createDraft($uidOwner, "Profile draft writ {$run} never published.");
    $contentIds['writs'][] = (int) $draftW['id'];

    $q = $qa->ask($uidOwner, "Profile question {$run}", "Body of the profile question {$run}.", visibility: 'public');
    $contentIds['questions'][] = (int) $q['id'];
    $a = $qa->answer((int) $q['id'], $uidOwner, "An answer to the profile question {$run}.");
    $contentIds['answers'][] = (int) $a['id'];
    $d = $disc->create($uidOwner, "Profile discussion {$run}", "Body of the profile discussion {$run}.", visibility: 'public');
    $contentIds['discussions'][] = (int) $d['id'];

    // ---- PC-05: contribution history (public scope, query-level).
    // At this point the owner has three published-public writs (the "restr"
    // fixture is published but not yet restricted), one public question, one
    // answer to it, one public discussion. The draft is unpublished and never
    // counted.
    $counts = ProfileService::contributionCounts($uidOwner);
    ok($counts['writs'] === 3 && $counts['questions'] === 1 && $counts['answers'] === 1 && $counts['discussions'] === 1,
        'PC-05a contribution counts reflect the public contributions (writs/questions/answers/discussions)',
        ['counts' => $counts]);

    // ---- PC-13: restricted + draft content excluded from the counts (no leak).
    ModerationService::restrict('writ', (int) $restr['id'], $uidMod, 'PC fixture restriction');
    $countsAfter = ProfileService::contributionCounts($uidOwner);
    ok($countsAfter['writs'] === 2,
        'PC-13a a restricted writ leaves the contribution count (the draft was never counted: 3 -> 2)',
        ['before' => $counts['writs'], 'after' => $countsAfter['writs']]);

    // ---- PC-01/PC-06: profile retrieval + public visibility.
    $anonProfile = http_req('GET', $base . '/@' . $ownerHandle, [], $jarAnon);
    ok($anonProfile['code'] === 200 && str_contains((string) $anonProfile['body'], $ownerHandle),
        'PC-01a the public profile is reachable unauthenticated',
        ['code' => $anonProfile['code']]);
    $missingProfile = http_req('GET', $base . '/@nonexistent' . $run, [], $jarAnon);
    ok($missingProfile['code'] === 404, 'PC-06a an unknown handle is a 404 (no existence leak)',
        ['code' => $missingProfile['code']]);

    // ---- PC-02: profile editing (owner, over HTTP).
    $editForm = http_req('GET', $base . '/profile/edit', [], $jarOwner);
    ok($editForm['code'] === 200 && str_contains((string) $editForm['body'], 'name="expertise"'),
        'PC-02a the owner reaches the edit form',
        ['code' => $editForm['code']]);
    $newExpertise = 'Alpha ' . $run . ', Beta ' . $run;
    $save = http_req('POST', $base . '/profile/edit', [
        '_token' => (string) extract_csrf((string) $editForm['body']),
        'display_name' => 'Owner Name ' . $run,
        'bio' => 'A bio for the owner ' . $run,
        'expertise' => $newExpertise,
        'interests' => 'Graphs ' . $run,
    ], $jarOwner);
    ok(in_array($save['code'], [302, 303], true) && $save['location'] === '/@' . $ownerHandle,
        'PC-02b saving the profile redirects to the profile',
        ['code' => $save['code'], 'location' => $save['location']]);
    $afterSave = http_req('GET', $base . '/@' . $ownerHandle, [], $jarAnon);
    ok(str_contains((string) $afterSave['body'], 'Owner Name ' . $run)
        && str_contains((string) $afterSave['body'], 'Alpha ' . $run),
        'PC-02c the saved profile renders the new display name and expertise');
    // Stored as a JSON array, deduplicated.
    $stored = $pdo->query("SELECT expertise FROM users WHERE id = $uidOwner")->fetchColumn();
    ok(ProfileService::decodeTags((string) $stored) === ['Alpha ' . $run, 'Beta ' . $run],
        'PC-04b expertise is stored as a clean JSON array',
        ['stored' => $stored]);

    // ---- PC-07: cross-user access (the stranger edits THEIR OWN profile; the owner is untouched).
    $strangerForm = http_req('GET', $base . '/profile/edit', [], $jarStranger);
    $strangerSave = http_req('POST', $base . '/profile/edit', [
        '_token' => (string) extract_csrf((string) $strangerForm['body']),
        'display_name' => 'Stranger Name ' . $run,
        'bio' => '',
        'expertise' => '',
        'interests' => '',
    ], $jarStranger);
    $strangerRow = $pdo->query("SELECT display_name FROM users WHERE id = $uidStranger")->fetchColumn();
    $ownerRow = $pdo->query("SELECT display_name FROM users WHERE id = $uidOwner")->fetchColumn();
    ok(in_array($strangerSave['code'], [302, 303], true)
        && $strangerRow === 'Stranger Name ' . $run
        && $ownerRow === 'Owner Name ' . $run,
        'PC-07 the stranger edits their own profile and cannot touch the owner\'s',
        ['stranger' => $strangerRow, 'owner' => $ownerRow]);

    // ---- PC-08: identifier manipulation (a forged user field cannot redirect the write).
    $ownerForm2 = http_req('GET', $base . '/profile/edit', [], $jarOwner);
    $forge = http_req('POST', $base . '/profile/edit', [
        '_token' => (string) extract_csrf((string) $ownerForm2['body']),
        'display_name' => 'Hacked Name ' . $run,
        'bio' => '',
        'expertise' => '',
        'interests' => '',
        'user_id' => (string) $uidStranger,   // forged: must be ignored
        'handle' => $stranger['handle'],       // forged: must be ignored
    ], $jarOwner);
    $ownerRow2 = $pdo->query("SELECT display_name FROM users WHERE id = $uidOwner")->fetchColumn();
    $strangerRow2 = $pdo->query("SELECT display_name FROM users WHERE id = $uidStranger")->fetchColumn();
    ok($ownerRow2 === 'Hacked Name ' . $run && $strangerRow2 === 'Stranger Name ' . $run,
        'PC-08 a forged user_id/handle field is ignored - the write hits only the authenticated user',
        ['owner' => $ownerRow2, 'stranger' => $strangerRow2]);

    // ---- PC-03e: validation errors re-render (over-long display name not saved).
    $badForm = http_req('GET', $base . '/profile/edit', [], $jarOwner);
    $badSave = http_req('POST', $base . '/profile/edit', [
        '_token' => (string) extract_csrf((string) $badForm['body']),
        'display_name' => str_repeat('N', 150),
        'bio' => '',
        'expertise' => '',
        'interests' => '',
    ], $jarOwner);
    $ownerRow3 = $pdo->query("SELECT display_name FROM users WHERE id = $uidOwner")->fetchColumn();
    ok($badSave['code'] === 200 && str_contains((string) $badSave['body'], 'at most')
        && $ownerRow3 === 'Hacked Name ' . $run,
        'PC-03e an over-long display name is rejected (error shown, value not saved)',
        ['code' => $badSave['code'], 'stored' => $ownerRow3]);

    // ---- PC-14: direct-route access (unauthenticated + CSRF-less refused).
    $anonEdit = http_req('GET', $base . '/profile/edit', [], $jarAnon);
    ok($anonEdit['code'] === 401 || in_array($anonEdit['code'], [302, 303], true),
        'PC-14a the edit form is not reachable unauthenticated',
        ['code' => $anonEdit['code']]);
    $csrfless = http_req('POST', $base . '/profile/edit', ['display_name' => 'x'], $jarOwner);
    ok($csrfless['code'] === 403, 'PC-14b a CSRF-less profile save is refused (403)',
        ['code' => $csrfless['code']]);

    // ---- PC-12: search integration (the public profile stays discoverable; expertise is public, not a leak).
    $userSearch = UnifiedSearchService::search($ownerHandle, 0, [UnifiedSearchService::USERS], 10)[UnifiedSearchService::USERS] ?? [];
    $found = false;
    foreach ($userSearch as $row) {
        if ((int) ($row['id'] ?? 0) === $uidOwner) {
            $found = true;
        }
    }
    ok($found, 'PC-12a the profile owner remains findable through the authoritative user search',
        ['found' => $found]);

    // ---- PC-09: account closure (a closed account cannot operate the profile).
    $uidClosed = $mkUser('c')['id'];
    $closedEmail = "pcc_{$run}@example.invalid";
    $pdo->prepare('DELETE FROM users WHERE id = :u')->execute([':u' => $uidClosed]);
    $uidClosed = (int) User::create([
        'username' => "pcc_" . $run, 'handle' => "pcc" . $run,
        'email' => $closedEmail, 'password' => password_hash($pw, PASSWORD_BCRYPT),
    ]);
    $jarClosed = tempnam(sys_get_temp_dir(), 'pc_closed_');
    $signIn($jarClosed, $closedEmail, $pw);
    $preClose = http_req('GET', $base . '/profile/edit', [], $jarClosed);
    AccountService::closeAccount($uidClosed, $pw);
    $postClose = http_req('GET', $base . '/profile/edit', [], $jarClosed);
    ok($preClose['code'] === 200 && ($postClose['code'] === 401 || in_array($postClose['code'], [302, 303], true)),
        'PC-09 a closed account is refused at the profile edit surface (fails closed)',
        ['pre' => $preClose['code'], 'post' => $postClose['code']]);
    @unlink($jarClosed);

    // ---- PC-10: session invalidation (a credential change invalidates the old session at the edit surface).
    $jarEpoch = tempnam(sys_get_temp_dir(), 'pc_epoch_');
    $epochEmail = "pce_{$run}@example.invalid";
    $uidEpoch = (int) User::create([
        'username' => "pce_" . $run, 'handle' => "pce" . $run,
        'email' => $epochEmail, 'password' => password_hash($pw, PASSWORD_BCRYPT),
    ]);
    $signIn($jarEpoch, $epochEmail, $pw);
    $preEpoch = http_req('GET', $base . '/profile/edit', [], $jarEpoch);
    AccountService::changePassword($uidEpoch, $pw, 'EpochChanged1!');
    $postEpoch = http_req('GET', $base . '/profile/edit', [], $jarEpoch);
    ok($preEpoch['code'] === 200 && ($postEpoch['code'] === 401 || in_array($postEpoch['code'], [302, 303], true)),
        'PC-10 a stale session (post credential change) is invalid at the profile edit surface',
        ['pre' => $preEpoch['code'], 'post' => $postEpoch['code']]);
    @unlink($jarEpoch);

    // ---- PC-11: avatar ownership/validation — the blocker is recorded, not stubbed.
    //      There is no approved media infrastructure, so no upload route exists;
    //      the avatar column remains for a future approved path.
    $routes = (string) file_get_contents($root . '/routes/web.php');
    ok(! str_contains($routes, '/profile/avatar') && ! str_contains($routes, '/avatar'),
        'PC-11 avatar upload is deferred with its blocker recorded (no upload route exists; no competing media system)');

    // ---- PC-15: API access — there is no public API; the profile is route-only.
    ok(filesize($root . '/routes/api.php') === 0,
        'PC-15 there is no public API surface (api.php is an empty placeholder); profile access is route-only');

    // ---- PC-17: feature-switch behaviour — profile editing is a core capability, not switch-gated.
    $switches = require $root . '/config/features.php';
    $profileSwitch = false;
    foreach (array_keys($switches) as $key) {
        if (is_string($key) && (str_contains($key, 'profile'))) {
            $profileSwitch = true;
        }
    }
    ok(! $profileSwitch, 'PC-17 no feature switch governs profile editing (a core identity capability, not a switchable capability)');

    // ---- PC-18: Social Graph integration contracts (stable, documented).
    // Re-save a known tag set (PC-08 cleared the interests) and verify the
    // round-trip: the handle is a stable public identifier and the tag fields
    // are a JSON-array representation that decodes cleanly - the contracts
    // batch 4 builds relationship and discovery features on.
    ProfileService::updateProfile($uidOwner, [
        'display_name' => 'Owner Name ' . $run,
        'bio' => '',
        'expertise' => 'Contract ' . $run,
        'interests' => 'Graphs ' . $run,
    ]);
    $contractRow = $pdo->query("SELECT expertise, interests FROM users WHERE id = $uidOwner")->fetch(PDO::FETCH_ASSOC) ?: [];
    ok(User::where('handle', $ownerHandle) !== null
        && ProfileService::decodeTags((string) ($contractRow['expertise'] ?? null)) === ['Contract ' . $run]
        && ProfileService::decodeTags((string) ($contractRow['interests'] ?? null)) === ['Graphs ' . $run],
        'PC-18 the stable public handle + the JSON tag representation are the contracts batch 4 builds on',
        ['row' => $contractRow]);

    // ---- cleanup.
    try {
        $writIn = $contentIds['writs'] === [] ? '0' : implode(',', $contentIds['writs']);
        $qIn = $contentIds['questions'] === [] ? '0' : implode(',', $contentIds['questions']);
        $aIn = $contentIds['answers'] === [] ? '0' : implode(',', $contentIds['answers']);
        $dIn = $contentIds['discussions'] === [] ? '0' : implode(',', $contentIds['discussions']);
        $usersIn = implode(',', array_map('intval', [$uidOwner, $uidStranger, $uidMod, $uidClosed, $uidEpoch]));
        $pdo->exec("DELETE FROM answers WHERE id IN ($aIn)");
        $pdo->exec("DELETE FROM question_followers WHERE question_id IN ($qIn)");
        $pdo->exec("DELETE FROM questions WHERE id IN ($qIn)");
        $pdo->exec("DELETE FROM discussion_replies WHERE discussion_id IN ($dIn)");
        $pdo->exec("DELETE FROM discussions WHERE id IN ($dIn)");
        $pdo->exec("DELETE FROM writ_versions WHERE writ_id IN ($writIn)");
        $pdo->exec("DELETE FROM moderated_subjects WHERE (subject_type = 'writ' AND subject_id IN ($writIn)) OR (subject_type = 'question' AND subject_id IN ($qIn)) OR (subject_type = 'discussion' AND subject_id IN ($dIn))");
        $pdo->exec("DELETE FROM domain_events WHERE actor_id IN ($usersIn) OR subject_id IN ($writIn, $qIn, $dIn)");
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM user_roles WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM account_lifecycle_audit WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM password_reset_tokens WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM bookmarks WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM follows WHERE follower_id IN ($usersIn) OR following_id IN ($usersIn)");
        $pdo->exec("DELETE FROM feature_switch_state WHERE updated_by IN ($usersIn)");
        $pdo->exec("DELETE FROM authorization_audit_log WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM writs WHERE id IN ($writIn)");
        $pdo->exec("DELETE FROM users WHERE id IN ($usersIn)");
    } catch (\Throwable $e) {
        cleanupFail('row cleanup: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
    try {
        $pdo2 = Connection::getInstance();
        $pdo2->exec("DELETE FROM users WHERE email LIKE 'pc%\\_" . $run . "@example.invalid'");
    } catch (\Throwable $e2) {
        cleanupFail('emergency cleanup: ' . $e2->getMessage());
    }
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);