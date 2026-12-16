<?php

declare(strict_types=1);

/**
 * WZ-AZ-19 / WP-06: end-to-end journey integration.
 *
 * The reconciliation (WZ-AZ-19 PART 2) found the platform's journeys broken at
 * their seams: post-authentication landing on an admin-gated stub, report
 * forms on question/discussion pages posting to an empty route with the wrong
 * subject type, notification types with no destination although their routes
 * exist, and six dead-end routes reachable only by typing a URL. This suite
 * proves the seams are joined - over real HTTP with real sessions, and at the
 * service boundary where HTTP fixtures would be fixtures rather than journeys.
 *
 *   JI-01  login lands on the product's core, not an admin surface
 *   JI-02  registration lands on the product's core
 *   JI-03  a signed-in visitor of a guest-only route goes to the core
 *   JI-04  the writ page links the related-content surface (switch-aware)
 *   JI-05  the bookmark list is navigable (nav entry + route)
 *   JI-06  the timelines link each other (Discover <-> Following)
 *   JI-07  the community page links its discussion/question surfaces
 *   JI-08  the unanswered-questions surface is linked
 *   JI-09  a question can be reported: the form posts to a valid route with
 *          the right subject, and the report lands
 *   JI-10  the writ report form still works after the generic partial
 *   JI-11  the moderation queue links the reported content (real moderator)
 *   JI-12  the home feed renders mentions and hashtags as links
 *   JI-13  the notification journey: publish -> mention -> notification with
 *          a working destination -> mark read
 *   JI-14  community + Q&A journey: join -> discussion -> timeline; ask ->
 *          answer -> accept
 *   JI-15  creator journey: create -> publish -> search -> bookmark -> list
 *          -> edit (versioned) -> stranger refused
 *   JI-16  a notification destination never bypasses access: a restricted
 *          writ's page refuses the notified reader
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Models\User;
use App\Services\QaService;
use App\Services\ReportingService;
use App\Services\TimelineService;
use Core\Authorization\RbacService;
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
$port = 18125;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$cmd = [PHP_BINARY, '-S', "{$host}:{$port}", '-t', $docroot, $docroot . DIRECTORY_SEPARATOR . 'index.php'];

$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'ji-server-err.log';
@unlink($serverErrLog);
$proc = proc_open($cmd, [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'ji-server-out.log', 'a'],
    2 => ['file', $serverErrLog, 'a'],
], $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}

$jars = [];
foreach (['a', 'b', 'm', 's'] as $tag) {
    $jars[$tag] = tempnam(sys_get_temp_dir(), "wzji{$tag}_");
}
$rlDir = $root . '/storage/cache/rate-limit';
if (is_dir($rlDir)) {
    foreach (glob($rlDir . '/*.json') ?: [] as $f) {
        @unlink($f);
    }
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
    $location = '';
    if (preg_match('/^Location:\s*(\S+)/mi', $headers, $m)) {
        $location = $m[1];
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
ok($ready, 'the journey server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

try {
    $pdo = Connection::getInstance();
    $pass_word = 'JourneyPass1!';

    $mkUser = static function (string $tag) use ($run, $pass_word): int {
        return (int) User::create([
            'username' => "j{$tag}_" . $run, 'handle' => "j{$tag}" . $run,
            'email' => "j{$tag}_{$run}@example.invalid", 'password' => password_hash($pass_word, PASSWORD_BCRYPT),
        ]);
    };
    $uidA = $mkUser('a');   // creator
    $uidB = $mkUser('b');   // reader
    $uidM = $mkUser('m');   // moderator
    $uidS = $mkUser('s');   // stranger

    // The moderator's permission, through the authoritative RBAC service.
    RbacService::assignRole($uidM, 'moderator', 'platform', 'platform', null, $uidA);

    // Every switch the journeys touch is set explicitly and restored after.
    $switches = ['publishing.enabled', 'search.enabled', 'communities.enabled', 'discussions.enabled',
        'qa.enabled', 'timelines.personal', 'notifications.enabled', 'reporting.enabled',
        'moderation.enabled', 'knowledge_graph.enabled', 'reactions.enabled'];
    $switchWas = [];
    foreach ($switches as $key) {
        $switchWas[$key] = \App\Services\FeatureSwitches::enabled($key);
        \App\Services\FeatureSwitches::set($key, true, $uidA, 'WZ-AZ-19 journey suite', 'WZ-AZ-19');
    }

    $login = static function (string $jar, string $email) use ($base): void {
        $page = http_req('GET', $base . '/login', [], $jar);
        $token = extract_csrf((string) $page['body']);
        http_req('POST', $base . '/login', ['_token' => (string) $token, 'email' => $email, 'password' => 'JourneyPass1!'], $jar);
    };
    $login($jars['a'], "ja_{$run}@example.invalid");
    $login($jars['b'], "jb_{$run}@example.invalid");
    $login($jars['m'], "jm_{$run}@example.invalid");
    $login($jars['s'], "js_{$run}@example.invalid");

    $createdWritIds = [];
    $createdQuestionIds = [];
    $createdDiscussionIds = [];
    $createdCommunityIds = [];

    // ---- JI-01/02/03: the post-authentication landing -------------------------------
    // JI-01: a real sign-in with a fresh session.
    $uidL = $mkUser('l');
    $jarL = tempnam(sys_get_temp_dir(), 'wzjiL_');
    $loginPageL = http_req('GET', $base . '/login', [], $jarL);
    $loginL = http_req('POST', $base . '/login', [
        '_token' => (string) extract_csrf((string) $loginPageL['body']),
        'email' => "jl_{$run}@example.invalid", 'password' => $pass_word,
    ], $jarL);
    ok(in_array($loginL['code'], [302, 303], true)
        && str_contains($loginL['location'], 'dashboard') === false
        && ($loginL['location'] === '/' || (bool) preg_match('#^https?://[^/]+/$#', $loginL['location'])),
        'JI-01 login lands on the product core, not an admin surface',
        ['code' => $loginL['code'], 'location' => $loginL['location']]);
    $homeAfterLogin = http_req('GET', $base . '/', [], $jarL);
    ok($homeAfterLogin['code'] === 200 && str_contains((string) $homeAfterLogin['body'], 'Latest Writs'),
        'JI-01b the authenticated home renders the product core');
    @unlink($jarL);

    // JI-02: registration with a FRESH anonymous jar. The registration route
    // is guest-only, so a signed-in jar would be redirected by the guest
    // middleware instead of registering - the stranger's jar (jarS) must stay
    // the stranger for the reporting journeys below.
    $jarReg = tempnam(sys_get_temp_dir(), 'wzjiR_');
    $anonLogin = http_req('GET', $base . '/register', [], $jarReg);
    $token = extract_csrf((string) $anonLogin['body']);
    $newEmail = "jreg_{$run}@example.invalid";
    $reg = http_req('POST', $base . '/register', [
        '_token' => (string) $token, 'username' => 'jreg_' . $run, 'email' => $newEmail,
        'password' => $pass_word,
    ], $jarReg);
    ok(in_array($reg['code'], [302, 303], true)
        && str_contains($reg['location'], 'dashboard') === false
        && ($reg['location'] === '/' || (bool) preg_match('#^https?://[^/]+/$#', $reg['location'])),
        'JI-02 registration lands on the product core, not an admin surface',
        ['code' => $reg['code'], 'location' => $reg['location']]);
    $regUser = User::where('email', $newEmail);
    ok($regUser !== null, 'JI-02b the registration actually created the account');
    @unlink($jarReg);

    // JI-03: a signed-in visitor of a guest-only route.
    $guestRoute = http_req('GET', $base . '/login', [], $jars['a']);
    ok(in_array($guestRoute['code'], [302, 303], true) && str_contains($guestRoute['location'], '/login') === false,
        'JI-03 a signed-in visitor of a guest-only route leaves it for the core',
        ['code' => $guestRoute['code'], 'location' => $guestRoute['location']]);

    // ---- JI-12/13 fixture: a published writ with a mention ---------------------------
    $handleB = 'jb' . $run; // the reader's handle (mkUser('b'))
    $mentionContent = "Hello @{$handleB}, a journey writ about #journey{$run}.";
    $createForm = http_req('GET', $base . '/writs/create', [], $jars['a']);
    $store = http_req('POST', $base . '/writs', [
        '_token' => (string) extract_csrf((string) $createForm['body']),
        'content' => $mentionContent,
    ], $jars['a']);
    ok(in_array($store['code'], [302, 303], true), 'JI-15a the creator publishes over HTTP', ['code' => $store['code']]);
    $writRow = null;
    $stmt = $pdo->prepare('SELECT id, public_id FROM writs WHERE user_id = :u ORDER BY id DESC LIMIT 1');
    $stmt->execute([':u' => $uidA]);
    $writRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $writId = (int) ($writRow['id'] ?? 0);
    $writPublicId = (string) ($writRow['public_id'] ?? '');
    $createdWritIds[] = $writId;

    // JI-12: the home feed renders the mention and the hashtag as links.
    $home = http_req('GET', $base . '/', []);
    ok(str_contains((string) $home['body'], 'href="/@jb' . $run . '"'),
        'JI-12a the home feed renders the mention as a link');
    ok(str_contains((string) $home['body'], 'href="/hashtags/journey' . $run . '"'),
        'JI-12b the home feed renders the hashtag as a link');

    // JI-13: the mention produced a notification with a working destination.
    $stmt = $pdo->prepare('SELECT id, type, reference_type, reference_id FROM notifications WHERE user_id = :u ORDER BY id DESC LIMIT 1');
    $stmt->execute([':u' => $uidB]);
    $notif = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    ok((string) ($notif['type'] ?? '') === 'mention_writ', 'JI-13a the mention produced a notification for the mentioned user');
    $notifUrl = \App\Services\NotificationLinks::for($notif + ['handle' => '']);
    ok($notifUrl === '/writs/' . $writPublicId, 'JI-13b the notification destination resolves to the writ',
        ['url' => $notifUrl]);
    $notifPage = http_req('GET', $base . '/notifications', [], $jars['b']);
    ok(str_contains((string) $notifPage['body'], '/writs/' . $writPublicId)
        && str_contains((string) $notifPage['body'], 'mentioned you in a writ'),
        'JI-13c the notification centre shows the destination and the specific label');
    $notifId = (int) ($notif['id'] ?? 0);
    if ($notifId > 0) {
        $markForm = http_req('GET', $base . '/notifications', [], $jars['b']);
        $markToken = extract_csrf((string) $markForm['body']);
        $mark = http_req('POST', $base . '/notifications/' . $notifId . '/read', [
            '_token' => (string) $markToken,
        ], $jars['b']);
        ok(in_array($mark['code'], [302, 303], true), 'JI-13d the notification marks read over HTTP');
        $stmt = $pdo->prepare('SELECT is_read FROM notifications WHERE id = :i');
        $stmt->execute([':i' => $notifId]);
        ok((int) $stmt->fetchColumn() === 1, 'JI-13e the read state persisted');
    }

    // ---- JI-04: the related-content link ---------------------------------------------
    $writPage = http_req('GET', $base . '/writs/' . $writPublicId, [], $jars['b']);
    ok(str_contains((string) $writPage['body'], '/writs/' . $writPublicId . '/related'),
        'JI-04a the writ page links the related-content surface');
    $related = http_req('GET', $base . '/writs/' . $writPublicId . '/related', [], $jars['b']);
    ok($related['code'] === 200, 'JI-04b the related surface answers', ['code' => $related['code']]);
    \App\Services\FeatureSwitches::set('knowledge_graph.enabled', false, $uidA, 'WZ-AZ-19 journey suite', 'WZ-AZ-19');
    $writPageOff = http_req('GET', $base . '/writs/' . $writPublicId, [], $jars['b']);
    ok(! str_contains((string) $writPageOff['body'], '/related'),
        'JI-04c the link disappears when the switch is off (navigation and refusal cannot drift)');
    \App\Services\FeatureSwitches::set('knowledge_graph.enabled', true, $uidA, 'WZ-AZ-19 journey suite: restored', 'WZ-AZ-19');

    // ---- JI-05: the bookmark list is navigable ------------------------------------------
    $navHome = http_req('GET', $base . '/', [], $jars['a']);
    ok(str_contains((string) $navHome['body'], 'href="/bookmarks"'), 'JI-05a the navigation carries the bookmark list');
    $bookmarkForm = http_req('GET', $base . '/writs/' . $writPublicId, [], $jars['b']);
    $bookmark = http_req('POST', $base . '/bookmarks/' . $writPublicId, [
        '_token' => (string) extract_csrf((string) $bookmarkForm['body']),
    ], $jars['b']);
    ok(in_array($bookmark['code'], [302, 303], true), 'JI-05b the reader saves the writ', ['code' => $bookmark['code']]);
    $bookmarkPage = http_req('GET', $base . '/bookmarks', [], $jars['b']);
    ok($bookmarkPage['code'] === 200 && str_contains((string) $bookmarkPage['body'], $writPublicId),
        'JI-05c the saved writ is in the list, and the list is reachable');

    // ---- JI-06: the timelines link each other --------------------------------------------
    $discoverPage = http_req('GET', $base . '/timeline', [], $jars['a']);
    ok(str_contains((string) $discoverPage['body'], 'href="/timeline/following"'), 'JI-06a Discover links Following');
    $followingPage = http_req('GET', $base . '/timeline/following', [], $jars['a']);
    ok($followingPage['code'] === 200 && str_contains((string) $followingPage['body'], 'href="/timeline"'),
        'JI-06b Following links back to Discover', ['code' => $followingPage['code']]);

    // ---- JI-07/14: community journey -------------------------------------------------------
    $community = (new \App\Services\CommunityService())->create($uidA, 'ji-community-' . $run, 'The journey community ' . $run, 'public');
    $communityId = (int) $community['id'];
    $createdCommunityIds[] = $communityId;
    (new \App\Services\CommunityService())->join($communityId, $uidB);

    $communityPage = http_req('GET', $base . '/communities/' . $communityId, [], $jars['b']);
    ok(str_contains((string) $communityPage['body'], '/communities/' . $communityId . '/discussions/create')
        && str_contains((string) $communityPage['body'], '/communities/' . $communityId . '/questions/create'),
        'JI-07a the community page links its discussion and question surfaces');
    $discList = http_req('GET', $base . '/communities/' . $communityId . '/discussions', [], $jars['b']);
    $qList = http_req('GET', $base . '/communities/' . $communityId . '/questions', [], $jars['b']);
    ok($discList['code'] === 200 && $qList['code'] === 200, 'JI-07b both lists answer', ['disc' => $discList['code'], 'q' => $qList['code']]);

    $disc = (new \App\Services\DiscussionService())->create(
        $uidB,
        'The journey discussion ' . $run,
        'A community discussion for the journey.',
        $communityId,
        null,
        'community'
    );
    $discId = (int) $disc['id'];
    $createdDiscussionIds[] = $discId;
    $timeline = TimelineService::community($communityId, $uidB, 50);
    $timelineIds = array_map(static fn ($i) => $i['kind'] . ':' . (int) $i['id'], $timeline['items']);
    ok(in_array('discussion:' . $discId, $timelineIds, true), 'JI-14a the discussion appears on the community timeline');

    $qa = new QaService();
    $question = $qa->ask($uidB, 'The journey question ' . $run, 'Asked for the journey.', $communityId, null, null, 'community');
    $questionId = (int) $question['id'];
    $createdQuestionIds[] = $questionId;
    $qa->answer($questionId, $uidA, 'Answered for the journey.');
    $answers = $qa->answers($questionId, $uidB);
    $answerId = (int) ($answers[0]['id'] ?? 0);
    $qa->accept($questionId, $uidB, $answerId);
    $qRow = $pdo->query('SELECT accepted_answer_id FROM questions WHERE id = ' . $questionId)->fetch(PDO::FETCH_ASSOC);
    ok((int) ($qRow['accepted_answer_id'] ?? 0) === $answerId, 'JI-14b the question journey completes: ask -> answer -> accept');

    // ---- JI-08: the unanswered surface is linked ---------------------------------------------
    $qIndex = http_req('GET', $base . '/questions', [], $jars['b']);
    ok(str_contains((string) $qIndex['body'], 'href="/questions/unanswered"'), 'JI-08a the questions index links the unanswered surface');
    $unanswered = http_req('GET', $base . '/questions/unanswered', [], $jars['b']);
    ok($unanswered['code'] === 200, 'JI-08b the unanswered surface answers', ['code' => $unanswered['code']]);

    // ---- JI-09/10: reporting from question, discussion and writ pages ------------------------
    // REASONS is a list: the VALUE at index 0, not the key (array_key_first
    // would return 0, and '0' is not a reportable reason).
    $reason = ReportingService::REASONS[0];

    // The reporting journey needs subjects the stranger can SEE: the
    // community-scoped fixtures above are (correctly) invisible to
    // non-members, so dedicated public subjects are used here. The stranger
    // (uidS) reports; the author is uidA, so no self-report is involved.
    $pubQuestion = (new QaService())->ask($uidA, 'The reportable question ' . $run, 'Public, for the reporting journey.', null, null, null, 'public');
    $pubQuestionId = (int) $pubQuestion['id'];
    $createdQuestionIds[] = $pubQuestionId;
    $pubDiscussion = (new \App\Services\DiscussionService())->create(
        $uidA,
        'The reportable discussion ' . $run,
        'Public, for the reporting journey.',
        null,
        null,
        'public'
    );
    $pubDiscussionId = (int) $pubDiscussion['id'];
    $createdDiscussionIds[] = $pubDiscussionId;

    $qPage = http_req('GET', $base . '/questions/' . $pubQuestionId, [], $jars['s']);
    $qFormAction = '';
    $qSubjectType = '';
    if (preg_match('/action="(\/report\/[^"]+)".*?name="subject_type" value="([^"]+)"/s', (string) $qPage['body'], $m)) {
        $qFormAction = $m[1];
        $qSubjectType = $m[2];
    }
    ok($qFormAction === '/report/' . $pubQuestionId && $qSubjectType === 'question',
        'JI-09a the question page\'s report form carries the right action and subject',
        ['action' => $qFormAction, 'subject' => $qSubjectType, 'page' => $qPage['code']]);
    if ($qFormAction !== '') {
        $qToken = extract_csrf((string) $qPage['body']);
        $qReport = http_req('POST', $base . $qFormAction, [
            '_token' => (string) $qToken, 'subject_type' => $qSubjectType, 'reason' => $reason,
        ], $jars['s']);
        ok(in_array($qReport['code'], [302, 303], true), 'JI-09b the question report posts to a valid route', ['code' => $qReport['code']]);
        // The flash tells which branch the controller took - the diagnostic
        // that keeps this assertion honest rather than hopeful.
        $afterQ = http_req('GET', $base . '/', [], $jars['s']);
        $stmt = $pdo->prepare('SELECT COUNT(*) c FROM reports WHERE subject_type = :t AND subject_id = :s');
        $stmt->execute([':t' => 'question', ':s' => $pubQuestionId]);
        $landed = (int) $stmt->fetchColumn() >= 1;
        ok($landed, 'JI-09c the question report landed', $landed ? [] : ['flash_hint' => str_contains((string) $afterQ['body'], 'Thank you') ? 'success-flash-seen' : 'no-success-flash']);
    }

    // Discussion page.
    $dPage = http_req('GET', $base . '/discussions/' . $pubDiscussionId, [], $jars['s']);
    $dFormAction = '';
    $dSubjectType = '';
    if (preg_match('/action="(\/report\/[^"]+)".*?name="subject_type" value="([^"]+)"/s', (string) $dPage['body'], $m)) {
        $dFormAction = $m[1];
        $dSubjectType = $m[2];
    }
    ok($dFormAction === '/report/' . $pubDiscussionId && $dSubjectType === 'discussion',
        'JI-09d the discussion page\'s report form carries the right action and subject',
        ['action' => $dFormAction, 'subject' => $dSubjectType, 'page' => $dPage['code']]);
    if ($dFormAction !== '') {
        $dToken = extract_csrf((string) $dPage['body']);
        $dReport = http_req('POST', $base . $dFormAction, [
            '_token' => (string) $dToken, 'subject_type' => $dSubjectType, 'reason' => $reason,
        ], $jars['s']);
        ok(in_array($dReport['code'], [302, 303], true), 'JI-09e the discussion report posts to a valid route', ['code' => $dReport['code']]);
        $stmt = $pdo->prepare('SELECT COUNT(*) c FROM reports WHERE subject_type = :t AND subject_id = :s');
        $stmt->execute([':t' => 'discussion', ':s' => $pubDiscussionId]);
        ok((int) $stmt->fetchColumn() >= 1, 'JI-09f the discussion report landed');
    }

    // Writ page (regression: the generic partial must not break the writ form).
    $wPage = http_req('GET', $base . '/writs/' . $writPublicId, [], $jars['s']);
    $wFormAction = '';
    $wSubjectType = '';
    if (preg_match('/action="(\/report\/[^"]+)".*?name="subject_type" value="([^"]+)"/s', (string) $wPage['body'], $m)) {
        $wFormAction = $m[1];
        $wSubjectType = $m[2];
    }
    ok($wFormAction === '/report/' . $writPublicId && $wSubjectType === 'writ',
        'JI-10a the writ report form still posts by public_id with the writ subject',
        ['action' => $wFormAction, 'subject' => $wSubjectType]);
    if ($wFormAction !== '') {
        $wToken = extract_csrf((string) $wPage['body']);
        $wReport = http_req('POST', $base . $wFormAction, [
            '_token' => (string) $wToken, 'subject_type' => $wSubjectType, 'reason' => $reason,
        ], $jars['s']);
        ok(in_array($wReport['code'], [302, 303], true), 'JI-10b the writ report posts to a valid route', ['code' => $wReport['code']]);
        $stmt = $pdo->prepare('SELECT COUNT(*) c FROM reports WHERE subject_type = :t AND subject_id = :s');
        $stmt->execute([':t' => 'writ', ':s' => $writId]);
        ok((int) $stmt->fetchColumn() >= 1, 'JI-10c the writ report landed');
    }

    // ---- JI-11: the moderation queue links the reported content -------------------------------
    $queuePage = http_req('GET', $base . '/moderation', [], $jars['m']);
    ok($queuePage['code'] === 200, 'JI-11a the moderator reaches the queue', ['code' => $queuePage['code']]);
    ok(str_contains((string) $queuePage['body'], 'View content')
        && str_contains((string) $queuePage['body'], '/writs/' . $writPublicId),
        'JI-11b the queue links the reported writ to its page');

    // ---- JI-15: the creator journey completes ----------------------------------------------------
    // The published fixture says "a journey writ about ...": the unified
    // surface must find it for an anonymous viewer (published public).
    $searchHits = \App\Services\UnifiedSearchService::search('journey writ', 0, [\App\Services\UnifiedSearchService::WRITS], 50);
    $foundByAuthor = false;
    foreach ($searchHits['writs'] as $hit) {
        if ((int) $hit['user_id'] === $uidA && (int) $hit['id'] === $writId) {
            $foundByAuthor = true;
        }
    }
    ok($foundByAuthor, 'JI-15b the published writ is discoverable through unified search');

    $editForm = http_req('GET', $base . '/writs/' . $writPublicId . '/edit', [], $jars['a']);
    $edit = http_req('POST', $base . '/writs/' . $writPublicId . '/update', [
        '_token' => (string) extract_csrf((string) $editForm['body']),
        'content' => 'The journey writ, edited after publication.',
    ], $jars['a']);
    ok(in_array($edit['code'], [302, 303], true), 'JI-15c the creator edits over HTTP', ['code' => $edit['code']]);
    $versions = (new \App\Services\WritWorkflow(new App\Events\EventDispatcher()))->versions($writId, $uidA);
    ok(count($versions) >= 2, 'JI-15d the edit recorded an immutable version');

    $strangerEdit = http_req('POST', $base . '/writs/' . $writPublicId . '/update', [
        '_token' => (string) extract_csrf((string) http_req('GET', $base . '/writs/' . $writPublicId, [], $jars['s'])['body']),
        'content' => 'A stranger rewrites the journey.',
    ], $jars['s']);
    ok(in_array($strangerEdit['code'], [302, 303, 403], true), 'JI-15e the stranger\'s edit is refused', ['code' => $strangerEdit['code']]);
    $stmt = $pdo->prepare('SELECT content FROM writs WHERE id = :i');
    $stmt->execute([':i' => $writId]);
    ok(str_contains((string) $stmt->fetchColumn(), 'edited after publication'), 'JI-15f the content survived the refused edit');

    // ---- JI-16: a notification destination never bypasses access -----------------------------------
    \App\Services\ModerationService::restrict('writ', $writId, $uidM, 'WZ-AZ-19 journey restriction test');
    $restrictedPage = http_req('GET', $base . '/writs/' . $writPublicId, [], $jars['b']);
    ok($restrictedPage['code'] === 404, 'JI-16 the notified reader is refused the restricted writ (the notification is a record, not a key)',
        ['code' => $restrictedPage['code']]);
    \App\Services\ModerationService::restore('writ', $writId, $uidM, 'WZ-AZ-19 journey restriction test: restored');

    // ---- restore switches and clean up -------------------------------------------------------------
    foreach ($switchWas as $key => $was) {
        \App\Services\FeatureSwitches::set($key, $was, $uidA, 'WZ-AZ-19 journey suite: restored', 'WZ-AZ-19');
    }

    try {
        $idsSql = implode(',', array_map('intval', array_filter($createdWritIds)));
        if ($idsSql !== '') {
            $pdo->exec("DELETE FROM writs WHERE id IN ($idsSql)");
        }
    } catch (\Throwable $e) {
        cleanupFail('writ cleanup: ' . $e->getMessage());
    }
    try {
        if ($createdQuestionIds !== []) {
            $in = implode(',', array_map('intval', $createdQuestionIds));
            $pdo->exec("DELETE FROM answers WHERE question_id IN ($in)");
            $pdo->exec("DELETE FROM question_followers WHERE question_id IN ($in)");
            $pdo->exec("DELETE FROM questions WHERE id IN ($in)");
        }
        if ($createdDiscussionIds !== []) {
            $in = implode(',', array_map('intval', $createdDiscussionIds));
            $pdo->exec("DELETE FROM discussion_replies WHERE discussion_id IN ($in)");
            $pdo->exec("DELETE FROM discussions WHERE id IN ($in)");
        }
        if ($createdCommunityIds !== []) {
            $in = implode(',', array_map('intval', $createdCommunityIds));
            $pdo->exec("DELETE FROM community_members WHERE community_id IN ($in)");
            $pdo->exec("DELETE FROM discussions WHERE community_id IN ($in)");
            $pdo->exec("DELETE FROM questions WHERE community_id IN ($in)");
            $pdo->exec("DELETE FROM communities WHERE id IN ($in)");
        }
    } catch (\Throwable $e) {
        cleanupFail('content cleanup: ' . $e->getMessage());
    }
    try {
        $pdo->exec("DELETE FROM reports WHERE subject_type IN ('writ','question','discussion')");
        $pdo->exec('DELETE FROM moderation_actions');
        $pdo->exec('DELETE FROM moderated_subjects');
    } catch (\Throwable $e) {
        cleanupFail('report cleanup: ' . $e->getMessage());
    }
    try {
        $in = implode(',', array_map('intval', [$uidA, $uidB, $uidM, $uidS]));
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ($in)");
        $pdo->exec("DELETE FROM user_roles WHERE user_id IN ($in)");
        $pdo->exec("DELETE FROM domain_events WHERE actor_id IN ($in) OR recipient_id IN ($in)");
        $pdo->exec("DELETE FROM follows WHERE follower_id IN ($in) OR following_id IN ($in)");
        $pdo->exec("DELETE FROM bookmarks WHERE user_id IN ($in)");
        $pdo->exec("DELETE FROM users WHERE id IN ($in)");
        // The registration-fixture user (JI-02).
        $regRow = $pdo->prepare('SELECT id FROM users WHERE email = :e');
        $regRow->execute([':e' => "jreg_{$run}@example.invalid"]);
        $regId = (int) $regRow->fetchColumn();
        if ($regId > 0) {
            $pdo->exec('DELETE FROM notifications WHERE user_id = ' . $regId);
            $pdo->exec('DELETE FROM user_roles WHERE user_id = ' . $regId);
            $pdo->exec('DELETE FROM users WHERE id = ' . $regId);
        }
    } catch (\Throwable $e) {
        cleanupFail('user cleanup: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);