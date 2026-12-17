<?php

declare(strict_types=1);

/**
 * WZ-AZ-27 / batch 4: the social graph and community journey suite (BT4-11),
 * covering the batch's acceptance journeys end to end:
 *
 *   SJ-01  the follower/following list pages (BT4-01): public convention,
 *          bounded + deterministic, 404 for unknown handles, the capability
 *          switch fails the pages closed (G3) and the profile entry points
 *          disappear with it (G4 discipline).
 *   SJ-02  the follow lifecycle (BT4-02): follow, duplicate idempotence,
 *          self-follow refusal, unfollow idempotence, forged-identifier
 *          immunity, cross-user unfollow refusal.
 *   SJ-03  the WP-11 fan-out (BT4-05, D-011): followers are notified about a
 *          new public publication; mutes, closed accounts, restricted and
 *          unlisted content produce nothing; the dispatcher switch gates the
 *          fan-out; retries stay deduped; the actor is never their own
 *          recipient.
 *   SJ-04  community rules and moderation (BT4-06/BT4-07): rules render (and
 *          the empty state renders), a restricted community leaves the read
 *          surfaces and accepts no joins, restoration returns it, and a
 *          community administrator does NOT gain platform moderation
 *          authority (the WZP-PUB-02 scope note, asserted).
 *   SJ-05  closed-account integrity across the graph (BT4-02): a closed
 *          account's session is refused at the follow route, its follow rows
 *          stay intact (D-008), and it still appears in the lists whose
 *          convention preserves it.
 *   SJ-06  relationship -> feed integration (BT4-10): the following timeline
 *          tracks the relationship, a relationship is never an access grant
 *          (private content stays invisible to a follower), and the fan-out
 *          notification renders in the centre.
 *   SJ-07  membership escalation (BT4-07 adversarial): role and removal
 *          manipulation is refused for non-managers; the private-community
 *          request/approve lifecycle holds.
 *
 * The invariants under test: follows are public data but a relationship is
 * never an access grant; membership is never a substitute for content
 * authorisation; community administrators hold community authority only;
 * every relationship and membership operation is owner-scoped by
 * construction.
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Events\EventDispatcher;
use App\Models\Follow;
use App\Models\User;
use App\Services\AccountService;
use App\Services\CommunityService;
use App\Services\DiscussionService;
use App\Services\FeatureSwitches;
use App\Services\ModerationService;
use App\Services\NotificationDispatcher;
use App\Services\QaService;
use App\Services\TimelineService;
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
$port = 18135;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$cmd = [PHP_BINARY, '-S', "{$host}:{$port}", '-t', $docroot, $docroot . DIRECTORY_SEPARATOR . 'index.php'];

$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'sc-server-err.log';
@unlink($serverErrLog);
$proc = proc_open($cmd, [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'sc-server-out.log', 'a'],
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
foreach (['author', 'f1', 'f2', 'muted', 'closed', 'mod', 'stranger', 'anon'] as $role) {
    $jars[$role] = tempnam(sys_get_temp_dir(), "sc_{$role}_");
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
ok($ready, 'the social/community server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

$pdo = Connection::getInstance();
$uids = [];
$handles = [];
$contentIds = ['writs' => [], 'questions' => [], 'discussions' => [], 'communities' => []];

try {
    $pw = 'SocialPass1!';
    $mkUser = static function (string $tag) use ($run, $pw): array {
        $id = (int) User::create([
            'username' => "sj{$tag}_" . $run, 'handle' => "sj{$tag}" . $run,
            'email' => "sj{$tag}_{$run}@example.invalid", 'password' => password_hash($pw, PASSWORD_BCRYPT),
        ]);

        return ['id' => $id, 'handle' => "sj{$tag}" . $run];
    };
    $signIn = static function (string $role, string $email) use (&$jars, $base, $rlDir): bool {
        // The login profile is per-IP (5/300s); the suite signs in many
        // fixture actors, so the limiter cache is reset before each sign-in
        // (the same mid-suite reset the account lifecycle suite uses). The
        // limiter itself is pinned by its own suites, never by this one.
        clearRateLimit($rlDir);
        $jar = $jars[$role];
        $form = http_req('GET', $base . '/login', [], $jar);
        $res = http_req('POST', $base . '/login', [
            '_token' => (string) extract_csrf((string) $form['body']),
            'email' => $email,
            'password' => 'SocialPass1!',
        ], $jar);

        return in_array($res['code'], [302, 303], true);
    };

    foreach (['author', 'f1', 'f2', 'muted', 'closed', 'mod', 'stranger'] as $role) {
        $u = $mkUser($role);
        $uids[$role] = $u['id'];
        $handles[$role] = $u['handle'];
    }

    ok($signIn('author', "sjauthor_{$run}@example.invalid"), 'the author signs in');
    ok($signIn('f1', "sjf1_{$run}@example.invalid"), 'follower 1 signs in');
    ok($signIn('f2', "sjf2_{$run}@example.invalid"), 'follower 2 signs in');
    ok($signIn('muted', "sjmuted_{$run}@example.invalid"), 'the muted follower signs in');
    ok($signIn('closed', "sjclosed_{$run}@example.invalid"), 'the closed-account fixture signs in');
    ok($signIn('mod', "sjmod_{$run}@example.invalid"), 'the moderator signs in');
    ok($signIn('stranger', "sjstranger_{$run}@example.invalid"), 'the stranger signs in');

    // The moderator carries the platform moderation permission through the
    // seeded role (the same grant RbacService::grant performs).
    $pdo->prepare(
        "INSERT IGNORE INTO user_roles (user_id, role_id, scope_type, scope_id, granted_by)
         VALUES (:u, (SELECT id FROM roles WHERE slug = 'moderator' LIMIT 1), 'platform', NULL, :u)"
    )->execute([':u' => $uids['mod']]);
    ok(
        \Core\Authorization\RbacService::userHasPermission($uids['mod'], 'platform.content.moderate', 'platform', null),
        'the fixture moderator holds platform.content.moderate through the seeded role'
    );

    $community = new CommunityService();
    $c1 = $community->create($uids['author'], 'Social Rules Community ' . $run, 'Rules display fixture.', 'public');
    $contentIds['communities'][] = (int) $c1['id'];
    $c2 = $community->create($uids['stranger'], 'No Rules Community ' . $run, 'Empty-state fixture.', 'public');
    $contentIds['communities'][] = (int) $c2['id'];
    $c3 = $community->create($uids['author'], 'Private Community ' . $run, 'Private lifecycle fixture.', 'private');
    $contentIds['communities'][] = (int) $c3['id'];

    // C1 carries rules; C2 deliberately does not (the empty state).
    $community->update((int) $c1['id'], $uids['author'], rules: "Be excellent to each other. Rule {$run}.");

    $workflow = new WritWorkflow(new EventDispatcher());
    $qa = new QaService();
    $disc = new DiscussionService();

    // ---- SJ-01: the follower/following list pages (BT4-01).
    // Fixture relationships, created in a known order so the deterministic
    // order (newest relationship first) is assertable.
    Follow::create(['follower_id' => $uids['f1'], 'following_id' => $uids['author']]);
    Follow::create(['follower_id' => $uids['f2'], 'following_id' => $uids['author']]);
    Follow::create(['follower_id' => $uids['stranger'], 'following_id' => $uids['author']]);
    Follow::create(['follower_id' => $uids['muted'], 'following_id' => $uids['author']]);

    $anonFollowers = http_req('GET', $base . '/@' . $handles['author'] . '/followers', [], $jars['anon']);
    ok($anonFollowers['code'] === 200
        && str_contains((string) $anonFollowers['body'], 'sjf1' . $run)
        && str_contains((string) $anonFollowers['body'], 'sjstranger' . $run),
        'SJ-01a the followers list is public and renders the followers',
        ['code' => $anonFollowers['code']]);
    $anonFollowing = http_req('GET', $base . '/@' . $handles['stranger'] . '/following', [], $jars['anon']);
    ok($anonFollowing['code'] === 200 && str_contains((string) $anonFollowing['body'], 'sjauthor' . $run),
        'SJ-01b the following list is public and renders the followed users',
        ['code' => $anonFollowing['code']]);
    $missingList = http_req('GET', $base . '/@nosuch' . $run . '/followers', [], $jars['anon']);
    ok($missingList['code'] === 404, 'SJ-01c an unknown handle is the same 404 the profile page produces',
        ['code' => $missingList['code']]);

    // Deterministic order: newest relationship first (follows.id DESC).
    $ordered = array_column(Follow::listRelationships($uids['author'], true), 'handle');
    ok($ordered === ['sjmuted' . $run, 'sjstranger' . $run, 'sjf2' . $run, 'sjf1' . $run],
        'SJ-01d the list is deterministic: newest relationship first',
        ['ordered' => $ordered]);
    // The bound is honoured (the LIMIT parameter binds as an integer).
    $bounded = Follow::listRelationships($uids['author'], true, 2);
    ok(count($bounded) === 2, 'SJ-01e the list query is bounded', ['count' => count($bounded)]);

    // The profile page carries the entries while the capability is on.
    $profileOn = http_req('GET', $base . '/@' . $handles['author'], [], $jars['anon']);
    ok(str_contains((string) $profileOn['body'], '/@' . $handles['author'] . '/followers')
        && str_contains((string) $profileOn['body'], '/@' . $handles['author'] . '/following'),
        'SJ-01f the profile links the counts to the list pages while the capability is on');

    // G3: the capability switch fails the list pages closed; G4 discipline:
    // the profile entries disappear with it (no entry to a disabled capability).
    FeatureSwitches::set('social.follow', false, $uids['mod'], 'WZ-AZ-27 test: disable follow', 'WZ-AZ-27');
    $offList = http_req('GET', $base . '/@' . $handles['author'] . '/followers', [], $jars['anon']);
    $profileOff = http_req('GET', $base . '/@' . $handles['author'], [], $jars['anon']);
    ok($offList['code'] === 503, 'SJ-01g the list pages fail closed (503) while social.follow is off',
        ['code' => $offList['code']]);
    ok(! str_contains((string) $profileOff['body'], '/@' . $handles['author'] . '/followers'),
        'SJ-01h the profile entries disappear while the capability is off (G4 discipline)');
    FeatureSwitches::set('social.follow', true, $uids['mod'], 'WZ-AZ-27 test: restore follow', 'WZ-AZ-27');

    // ---- SJ-02: the follow lifecycle (BT4-02).
    $followForm = http_req('GET', $base . '/@' . $handles['author'], [], $jars['f2']);
    $f2Token = (string) extract_csrf((string) $followForm['body']);
    // f2 already follows (fixture); a duplicate follow is idempotent.
    $dup = http_req('POST', $base . '/follow/' . $uids['author'], [
        '_token' => $f2Token,
    ], $jars['f2']);
    $dupCount = (int) $pdo->query(
        'SELECT COUNT(*) FROM follows WHERE follower_id = ' . $uids['f2'] . ' AND following_id = ' . $uids['author']
    )->fetchColumn();
    ok(in_array($dup['code'], [302, 303], true) && $dupCount === 1,
        'SJ-02a a duplicate follow is idempotent (one row)',
        ['code' => $dup['code'], 'rows' => $dupCount]);

    // Self-follow is refused (no-op redirect, no row). The author's own
    // profile renders no follow form (self is excluded from it), so the
    // author's session token is sourced from the community page the author
    // owns (the manage section always renders a form).
    $authorForm = http_req('GET', $base . '/communities/' . (int) $c1['id'], [], $jars['author']);
    $self = http_req('POST', $base . '/follow/' . $uids['author'], [
        '_token' => (string) extract_csrf((string) $authorForm['body']),
    ], $jars['author']);
    $selfRows = (int) $pdo->query(
        'SELECT COUNT(*) FROM follows WHERE follower_id = ' . $uids['author'] . ' AND following_id = ' . $uids['author']
    )->fetchColumn();
    ok(in_array($self['code'], [302, 303], true) && $selfRows === 0,
        'SJ-02b self-follow creates no relationship',
        ['code' => $self['code'], 'rows' => $selfRows]);

    // Identifier manipulation: forged follower_id/following_id body fields are
    // ignored - the write is keyed by Auth::id() alone.
    $forge = http_req('POST', $base . '/follow/' . $uids['author'], [
        '_token' => $f2Token,
        'follower_id' => (string) $uids['stranger'],
        'following_id' => (string) $uids['mod'],
    ], $jars['f2']);
    $forgedRow = (int) $pdo->query(
        'SELECT COUNT(*) FROM follows WHERE follower_id = ' . $uids['stranger'] . ' AND following_id = ' . $uids['mod']
    )->fetchColumn();
    ok(in_array($forge['code'], [302, 303], true) && $forgedRow === 0,
        'SJ-02c forged follower_id/following_id fields are ignored (the write targets Auth::id())',
        ['code' => $forge['code'], 'forged_rows' => $forgedRow]);

    // Cross-user unfollow refusal: f2 cannot remove f1's relationship.
    $f2Unfollow = http_req('POST', $base . '/unfollow/' . $uids['author'], [
        '_token' => $f2Token,
    ], $jars['f2']);
    $f1Row = (int) $pdo->query(
        'SELECT COUNT(*) FROM follows WHERE follower_id = ' . $uids['f1'] . ' AND following_id = ' . $uids['author']
    )->fetchColumn();
    $f2Row = (int) $pdo->query(
        'SELECT COUNT(*) FROM follows WHERE follower_id = ' . $uids['f2'] . ' AND following_id = ' . $uids['author']
    )->fetchColumn();
    ok(in_array($f2Unfollow['code'], [302, 303], true) && $f1Row === 1 && $f2Row === 0,
        'SJ-02d unfollow removes only the actor\'s own relationship (f1\'s is untouched)',
        ['f1' => $f1Row, 'f2' => $f2Row]);
    // Unfollow is idempotent: again, no error, still gone.
    $f2Again = http_req('POST', $base . '/unfollow/' . $uids['author'], [
        '_token' => $f2Token,
    ], $jars['f2']);
    ok(in_array($f2Again['code'], [302, 303], true), 'SJ-02e a repeated unfollow is idempotent',
        ['code' => $f2Again['code']]);
    // Restore f2's follow for the fan-out phase.
    Follow::create(['follower_id' => $uids['f2'], 'following_id' => $uids['author']]);

    // ---- SJ-03: the WP-11 fan-out (BT4-05, D-011).
    $w1 = $workflow->createDraft($uids['author'], "Fan-out writ one {$run}.");
    $w1Id = (int) $w1['id'];
    $contentIds['writs'][] = $w1Id;
    $workflow->publish($w1Id, $uids['author'], WritWorkflow::VISIBILITY_PUBLIC);

    $evStmt = $pdo->prepare("SELECT id, event_id FROM domain_events WHERE dedupe_key = :k");
    $evStmt->execute([':k' => 'writ.published:' . $w1Id]);
    $ev = $evStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    ok($ev !== [], 'SJ-03a the publication recorded its durable event (writ.published:{id})');

    $result = NotificationDispatcher::run(500);
    ok(($result['processed'] ?? 0) >= 1, 'SJ-03b the dispatch run processed the queue', ['result' => $result]);

    $fanoutCount = static function (string $eventId, int $followerId) use ($pdo): int {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM notifications
             WHERE dedupe_key = :k"
        );
        $stmt->execute([':k' => 'evt:' . $eventId . ':f' . $followerId]);

        return (int) $stmt->fetchColumn();
    };
    // event_id needed for the keys; re-read by subject.
    $evRow = $pdo->prepare("SELECT event_id FROM domain_events WHERE dedupe_key = :k");
    $evRow->execute([':k' => 'writ.published:' . $w1Id]);
    $eventId = (string) ($evRow->fetchColumn() ?: '');

    ok($fanoutCount($eventId, $uids['f1']) === 1 && $fanoutCount($eventId, $uids['f2']) === 1,
        'SJ-03c the active followers are notified about the publication (one each, deduped)',
        ['f1' => $fanoutCount($eventId, $uids['f1']), 'f2' => $fanoutCount($eventId, $uids['f2'])]);

    // The muted follower gets nothing (per-recipient preference).
    NotificationDispatcher::setPreference($uids['muted'], 'writ_published', false);
    $w2 = $workflow->createDraft($uids['author'], "Fan-out writ two {$run}.");
    $w2Id = (int) $w2['id'];
    $contentIds['writs'][] = $w2Id;
    $workflow->publish($w2Id, $uids['author'], WritWorkflow::VISIBILITY_PUBLIC);
    NotificationDispatcher::run(500);
    $evRow->execute([':k' => 'writ.published:' . $w2Id]);
    $eventId2 = (string) ($evRow->fetchColumn() ?: '');
    ok($fanoutCount($eventId2, $uids['muted']) === 0 && $fanoutCount($eventId2, $uids['f1']) === 1,
        'SJ-03d a muted follower is not notified; an unmuted one is (preferences are per recipient)',
        ['muted' => $fanoutCount($eventId2, $uids['muted']), 'f1' => $fanoutCount($eventId2, $uids['f1'])]);

    // A closed account receives nothing (its follow row stays intact).
    ok(AccountService::statusOf($uids['closed']) === 'active', 'the closed fixture starts active');
    Follow::create(['follower_id' => $uids['closed'], 'following_id' => $uids['author']]);
    AccountService::closeAccount($uids['closed'], $pw);
    ok(AccountService::statusOf($uids['closed']) === 'closed', 'the closed fixture is closed');
    $w3 = $workflow->createDraft($uids['author'], "Fan-out writ three {$run}.");
    $w3Id = (int) $w3['id'];
    $contentIds['writs'][] = $w3Id;
    $workflow->publish($w3Id, $uids['author'], WritWorkflow::VISIBILITY_PUBLIC);
    NotificationDispatcher::run(500);
    $evRow->execute([':k' => 'writ.published:' . $w3Id]);
    $eventId3 = (string) ($evRow->fetchColumn() ?: '');
    $closedRows = (int) $pdo->query(
        'SELECT COUNT(*) FROM follows WHERE follower_id = ' . $uids['closed'] . ' AND following_id = ' . $uids['author']
    )->fetchColumn();
    ok($fanoutCount($eventId3, $uids['closed']) === 0 && $closedRows === 1,
        'SJ-03e a closed account is not notified but its follow row stays intact (D-008)',
        ['notified' => $fanoutCount($eventId3, $uids['closed']), 'rows' => $closedRows]);

    // Restricted content produces no notification (the gate is the read-surface rule).
    $w4 = $workflow->createDraft($uids['author'], "Fan-out restricted writ {$run}.");
    $w4Id = (int) $w4['id'];
    $contentIds['writs'][] = $w4Id;
    $workflow->publish($w4Id, $uids['author'], WritWorkflow::VISIBILITY_PUBLIC);
    ModerationService::restrict('writ', $w4Id, $uids['mod'], 'SJ fixture restriction');
    NotificationDispatcher::run(500);
    $evRow->execute([':k' => 'writ.published:' . $w4Id]);
    $eventId4 = (string) ($evRow->fetchColumn() ?: '');
    ok($fanoutCount($eventId4, $uids['f1']) === 0,
        'SJ-03f a restricted publication fans out to nobody',
        ['f1' => $fanoutCount($eventId4, $uids['f1'])]);

    // Unlisted content fans out to nobody.
    $w5 = $workflow->createDraft($uids['author'], "Fan-out unlisted writ {$run}.");
    $w5Id = (int) $w5['id'];
    $contentIds['writs'][] = $w5Id;
    $workflow->publish($w5Id, $uids['author'], WritWorkflow::VISIBILITY_UNLISTED);
    NotificationDispatcher::run(500);
    $evRow->execute([':k' => 'writ.published:' . $w5Id]);
    $eventId5 = (string) ($evRow->fetchColumn() ?: '');
    ok($fanoutCount($eventId5, $uids['f1']) === 0,
        'SJ-03g an unlisted publication fans out to nobody',
        ['f1' => $fanoutCount($eventId5, $uids['f1'])]);

    // The dispatcher switch gates the fan-out (inherited, WP-05).
    FeatureSwitches::set('notifications.enabled', false, $uids['mod'], 'WZ-AZ-27 test: disable notifications', 'WZ-AZ-27');
    $w6 = $workflow->createDraft($uids['author'], "Fan-out switch-off writ {$run}.");
    $w6Id = (int) $w6['id'];
    $contentIds['writs'][] = $w6Id;
    $workflow->publish($w6Id, $uids['author'], WritWorkflow::VISIBILITY_PUBLIC);
    $offResult = NotificationDispatcher::run(500);
    FeatureSwitches::set('notifications.enabled', true, $uids['mod'], 'WZ-AZ-27 test: restore notifications', 'WZ-AZ-27');
    $evRow->execute([':k' => 'writ.published:' . $w6Id]);
    $eventId6 = (string) ($evRow->fetchColumn() ?: '');
    ok(($offResult['processed'] ?? 0) >= 1 && $fanoutCount($eventId6, $uids['f1']) === 0,
        'SJ-03h notifications.enabled off: the event settles, the fan-out produces nothing (gate inherited)',
        ['result' => $offResult, 'f1' => $fanoutCount($eventId6, $uids['f1'])]);

    // Retry idempotence: a re-queued event cannot duplicate the notifications.
    $pdo->prepare("UPDATE domain_events SET status = 'pending' WHERE dedupe_key = :k")
        ->execute([':k' => 'writ.published:' . $w1Id]);
    NotificationDispatcher::run(500);
    ok($fanoutCount($eventId, $uids['f1']) === 1 && $fanoutCount($eventId, $uids['f2']) === 1,
        'SJ-03i a retried event stays deduped (per-recipient keys absorb the retry)',
        ['f1' => $fanoutCount($eventId, $uids['f1']), 'f2' => $fanoutCount($eventId, $uids['f2'])]);

    // The actor is never their own recipient, even if a self-follow row exists.
    Follow::create(['follower_id' => $uids['author'], 'following_id' => $uids['author']]);
    $w7 = $workflow->createDraft($uids['author'], "Fan-out self-follow guard writ {$run}.");
    $w7Id = (int) $w7['id'];
    $contentIds['writs'][] = $w7Id;
    $workflow->publish($w7Id, $uids['author'], WritWorkflow::VISIBILITY_PUBLIC);
    NotificationDispatcher::run(500);
    $evRow->execute([':k' => 'writ.published:' . $w7Id]);
    $eventId7 = (string) ($evRow->fetchColumn() ?: '');
    $selfNotified = $pdo->prepare(
        "SELECT COUNT(*) FROM notifications WHERE user_id = :u AND actor_id = :u AND type = 'writ_published'"
    );
    $selfNotified->execute([':u' => $uids['author']]);
    ok((int) $selfNotified->fetchColumn() === 0,
        'SJ-03j the actor is never their own recipient (actor exclusion holds even with a self-follow row)');
    $pdo->exec('DELETE FROM follows WHERE follower_id = ' . $uids['author'] . ' AND following_id = ' . $uids['author']);

    // ---- SJ-04: community rules and moderation (BT4-06/BT4-07).
    $c1View = http_req('GET', $base . '/communities/' . (int) $c1['id'], [], $jars['anon']);
    ok($c1View['code'] === 200 && str_contains((string) $c1View['body'], "Be excellent to each other. Rule {$run}."),
        'SJ-04a the community page renders the rules',
        ['code' => $c1View['code']]);
    $c2View = http_req('GET', $base . '/communities/' . (int) $c2['id'], [], $jars['anon']);
    ok($c2View['code'] === 200 && str_contains((string) $c2View['body'], 'has not published rules yet'),
        'SJ-04b a community without rules shows the honest empty state',
        ['code' => $c2View['code']]);

    // Moderation boundary: the platform moderator acts; the community
    // administrator does not gain platform authority.
    FeatureSwitches::set('moderation.enabled', true, $uids['mod'], 'WZ-AZ-27 test: enable moderation', 'WZ-AZ-27');
    ModerationService::restrict('community', (int) $c1['id'], $uids['mod'], 'SJ fixture community restriction');

    $restrictedShow = http_req('GET', $base . '/communities/' . (int) $c1['id'], [], $jars['anon']);
    $restrictedDiscover = http_req('GET', $base . '/communities', [], $jars['anon']);
    ok($restrictedShow['code'] === 404,
        'SJ-04c a restricted community is hidden from the profile page (404, confirms nothing)',
        ['code' => $restrictedShow['code']]);
    ok(! str_contains((string) $restrictedDiscover['body'], 'Social Rules Community ' . $run),
        'SJ-04d a restricted community leaves discovery');

    // The stranger's session token is sourced from the stranger's own
    // community page (C2, which renders manage forms) - tokens are
    // session-scoped, never borrowed across jars.
    $strangerPage = http_req('GET', $base . '/communities/' . (int) $c2['id'], [], $jars['stranger']);
    $strangerToken = (string) extract_csrf((string) $strangerPage['body']);
    $joinRestricted = http_req('POST', $base . '/communities/' . (int) $c1['id'] . '/join', [
        '_token' => $strangerToken,
    ], $jars['stranger']);
    $restrictedMember = (int) $pdo->query(
        'SELECT COUNT(*) FROM community_members WHERE community_id = ' . (int) $c1['id']
        . ' AND user_id = ' . $uids['stranger'] . " AND status = 'active'"
    )->fetchColumn();
    ok(in_array($joinRestricted['code'], [302, 303], true) && $restrictedMember === 0,
        'SJ-04e a restricted community accepts no new members',
        ['code' => $joinRestricted['code'], 'members' => $restrictedMember]);

    // The community administrator (stranger owns C2) does NOT hold platform
    // moderation authority: the platform queue refuses them (WZP-PUB-02).
    $adminQueue = http_req('GET', $base . '/moderation', [], $jars['stranger']);
    $memberQueue = http_req('GET', $base . '/moderation', [], $jars['f1']);
    ok($adminQueue['code'] === 403 && $memberQueue['code'] === 403,
        'SJ-04f community administrators and members do not gain platform moderation authority (403)',
        ['owner' => $adminQueue['code'], 'member' => $memberQueue['code']]);
    $modQueue = http_req('GET', $base . '/moderation', [], $jars['mod']);
    ok($modQueue['code'] === 200, 'SJ-04g the platform moderator reaches the queue',
        ['code' => $modQueue['code']]);

    ModerationService::restore('community', (int) $c1['id'], $uids['mod'], 'SJ fixture restoration');
    $restoredShow = http_req('GET', $base . '/communities/' . (int) $c1['id'], [], $jars['anon']);
    ok($restoredShow['code'] === 200, 'SJ-04h restoration returns the community to its surfaces',
        ['code' => $restoredShow['code']]);

    // Restricted community content stays out of the community timeline.
    $d1 = $disc->create($uids['author'], 'Community discussion ' . $run, 'Body.', (int) $c1['id'], null, 'community');
    $contentIds['discussions'][] = (int) $d1['id'];
    ModerationService::restrict('discussion', (int) $d1['id'], $uids['mod'], 'SJ fixture discussion restriction');
    $timelineItems = TimelineService::community((int) $c1['id'], $uids['author'], 50);
    $timelineHas = false;
    foreach ($timelineItems['items'] as $item) {
        if (($item['kind'] ?? '') === 'discussion' && (int) ($item['id'] ?? 0) === (int) $d1['id']) {
            $timelineHas = true;
        }
    }
    ok(! $timelineHas, 'SJ-04i a restricted discussion leaves the community timeline',
        ['items' => count($timelineItems['items'])]);
    ModerationService::restore('discussion', (int) $d1['id'], $uids['mod'], 'SJ fixture discussion restoration');
    FeatureSwitches::set('moderation.enabled', false, $uids['mod'], 'WZ-AZ-27 test: restore moderation off', 'WZ-AZ-27');

    // ---- SJ-05: closed-account integrity across the graph (BT4-02).
    // A relationship in which the closed account is the FOLLOWEE: it must
    // survive closure (D-008), and the list under it resolves under the
    // recorded convention.
    Follow::create(['follower_id' => $uids['stranger'], 'following_id' => $uids['closed']]);

    // The closed fixture's session is refused at the follow route (the WP-13
    // chokepoint).
    $closedFollow = http_req('POST', $base . '/follow/' . $uids['author'], [
        '_token' => 'stale-token',
    ], $jars['closed']);
    ok($closedFollow['code'] === 401,
        'SJ-05a a closed account\'s session is refused at the follow route (401)',
        ['code' => $closedFollow['code']]);
    $heldRows = (int) $pdo->query(
        'SELECT COUNT(*) FROM follows WHERE
            (follower_id = ' . $uids['stranger'] . ' AND following_id = ' . $uids['closed'] . ')
         OR (follower_id = ' . $uids['closed'] . ' AND following_id = ' . $uids['author'] . ')'
    )->fetchColumn();
    ok($heldRows === 2, 'SJ-05b follow rows of and with closed accounts stay intact (D-008)',
        ['rows' => $heldRows]);
    $closedList = http_req('GET', $base . '/@' . $handles['closed'] . '/followers', [], $jars['anon']);
    ok($closedList['code'] === 200 && str_contains((string) $closedList['body'], 'sjstranger' . $run),
        'SJ-05c the closed account\'s lists resolve under the recorded convention (the profile still does)',
        ['code' => $closedList['code']]);

    // ---- SJ-06: relationship -> feed integration (BT4-10).
    $w8 = $workflow->createDraft($uids['author'], "Feed integration writ {$run}.");
    $w8Id = (int) $w8['id'];
    $contentIds['writs'][] = $w8Id;
    $workflow->publish($w8Id, $uids['author'], WritWorkflow::VISIBILITY_PUBLIC);
    $following = TimelineService::following($uids['f1'], 50);
    $inFollowing = false;
    foreach ($following['items'] as $item) {
        if ((int) ($item['id'] ?? 0) === $w8Id) {
            $inFollowing = true;
        }
    }
    ok($inFollowing, 'SJ-06a the following timeline carries the followed author\'s new publication');
    // Unfollow removes it; the relationship and the feed cannot drift.
    $pdo->exec('DELETE FROM follows WHERE follower_id = ' . $uids['f1'] . ' AND following_id = ' . $uids['author']);
    $followingAfter = TimelineService::following($uids['f1'], 50);
    $goneFromFollowing = true;
    foreach ($followingAfter['items'] as $item) {
        if ((int) ($item['id'] ?? 0) === $w8Id) {
            $goneFromFollowing = false;
        }
    }
    ok($goneFromFollowing, 'SJ-06b unfollow removes the author\'s content from the following timeline');
    Follow::create(['follower_id' => $uids['f1'], 'following_id' => $uids['author']]);

    // A relationship is never an access grant: a follower who is not a member
    // cannot see the author's private question.
    $q1 = $qa->ask($uids['author'], "Private question {$run}", 'Private body.', null, null, null, 'private');
    $contentIds['questions'][] = (int) $q1['id'];
    $found = UnifiedSearchService::search('Private question ' . $run, $uids['f1'], [UnifiedSearchService::QUESTIONS], 20);
    $leaked = false;
    foreach ($found[UnifiedSearchService::QUESTIONS] ?? [] as $row) {
        if ((int) ($row['id'] ?? 0) === (int) $q1['id']) {
            $leaked = true;
        }
    }
    ok(! $leaked, 'SJ-06c a relationship is never an access grant (a private question stays invisible to a follower)');

    // The fan-out notification renders in the centre.
    $notifPage = http_req('GET', $base . '/notifications', [], $jars['f2']);
    ok($notifPage['code'] === 200 && str_contains((string) $notifPage['body'], 'published something you follow'),
        'SJ-06d the fan-out notification renders in the notification centre',
        ['code' => $notifPage['code']]);

    // ---- SJ-07: membership escalation (BT4-07 adversarial).
    // f1 is an active member of C1 (joined below); the stranger forges role
    // and removal operations against it.
    $f1C1Page = http_req('GET', $base . '/communities/' . (int) $c1['id'], [], $jars['f1']);
    $joinC1 = http_req('POST', $base . '/communities/' . (int) $c1['id'] . '/join', [
        '_token' => (string) extract_csrf((string) $f1C1Page['body']),
    ], $jars['f1']);
    ok(in_array($joinC1['code'], [302, 303], true), 'SJ-07a the member joins the public community',
        ['code' => $joinC1['code']]);

    $roleForge = http_req('POST', $base . '/communities/' . (int) $c1['id'] . '/role', [
        '_token' => $strangerToken,
        'user' => (string) $uids['f1'],
        'role' => 'owner',
    ], $jars['stranger']);
    $f1Role = (string) $pdo->query(
        'SELECT role FROM community_members WHERE community_id = ' . (int) $c1['id'] . ' AND user_id = ' . $uids['f1']
    )->fetchColumn();
    ok(in_array($roleForge['code'], [302, 303], true) && $f1Role === 'member',
        'SJ-07b a non-manager cannot escalate a member\'s role (the forged operation is refused)',
        ['code' => $roleForge['code'], 'role' => $f1Role]);

    $removeForge = http_req('POST', $base . '/communities/' . (int) $c1['id'] . '/remove', [
        '_token' => $strangerToken,
        'user' => (string) $uids['f1'],
    ], $jars['stranger']);
    $f1Status = (string) $pdo->query(
        'SELECT status FROM community_members WHERE community_id = ' . (int) $c1['id'] . ' AND user_id = ' . $uids['f1']
    )->fetchColumn();
    ok(in_array($removeForge['code'], [302, 303], true) && $f1Status === 'active',
        'SJ-07c a non-manager cannot remove another member (refused, membership intact)',
        ['code' => $removeForge['code'], 'status' => $f1Status]);

    // The private-community lifecycle: invisible to non-members, request ->
    // approve -> active. The service contract is the authority; the HTTP join
    // surface is gated by canSee, which a non-member cannot pass for a
    // private community - a recorded seam (the stage report carries it as an
    // open E-domain item), not something this batch silently changes. The
    // attempt below pins the current convention (refused, no membership);
    // the lifecycle is then asserted at the service boundary where the
    // contract lives, and approval over HTTP (which the manager can reach).
    $privateShow = http_req('GET', $base . '/communities/' . (int) $c3['id'], [], $jars['stranger']);
    ok($privateShow['code'] === 404, 'SJ-07d a private community is 404 to a non-member',
        ['code' => $privateShow['code']]);
    $httpJoin = http_req('POST', $base . '/communities/' . (int) $c3['id'] . '/join', [
        '_token' => $strangerToken,
    ], $jars['stranger']);
    $httpJoinRows = (int) $pdo->query(
        'SELECT COUNT(*) FROM community_members WHERE community_id = ' . (int) $c3['id'] . ' AND user_id = ' . $uids['stranger']
    )->fetchColumn();
    ok(in_array($httpJoin['code'], [302, 303], true) && $httpJoinRows === 0,
        'SJ-07e the HTTP join against a private community is refused at the visibility gate (recorded seam: no membership created)',
        ['code' => $httpJoin['code'], 'rows' => $httpJoinRows]);
    $svcResult = $community->join((int) $c3['id'], $uids['stranger']);
    $reqStatus = (string) $pdo->query(
        'SELECT status FROM community_members WHERE community_id = ' . (int) $c3['id'] . ' AND user_id = ' . $uids['stranger']
    )->fetchColumn();
    ok($svcResult['status'] === 'requested' && $reqStatus === 'requested',
        'SJ-07f the service contract holds: joining a private community creates a request (not membership)',
        ['status' => $svcResult['status'], 'db' => $reqStatus]);
    $authorC3 = http_req('GET', $base . '/communities/' . (int) $c3['id'], [], $jars['author']);
    $approve = http_req('POST', $base . '/communities/' . (int) $c3['id'] . '/approve', [
        '_token' => (string) extract_csrf((string) $authorC3['body']),
        'user' => (string) $uids['stranger'],
    ], $jars['author']);
    $approvedStatus = (string) $pdo->query(
        'SELECT status FROM community_members WHERE community_id = ' . (int) $c3['id'] . ' AND user_id = ' . $uids['stranger']
    )->fetchColumn();
    ok(in_array($approve['code'], [302, 303], true) && $approvedStatus === 'active',
        'SJ-07g the owner approves the request into active membership',
        ['code' => $approve['code'], 'status' => $approvedStatus]);

    // ---- cleanup.
    try {
        $writIn = $contentIds['writs'] === [] ? '0' : implode(',', $contentIds['writs']);
        $qIn = $contentIds['questions'] === [] ? '0' : implode(',', $contentIds['questions']);
        $dIn = $contentIds['discussions'] === [] ? '0' : implode(',', $contentIds['discussions']);
        $cIn = $contentIds['communities'] === [] ? '0' : implode(',', $contentIds['communities']);
        $usersIn = implode(',', array_map('intval', array_values($uids)));
        $pdo->exec("DELETE FROM moderated_subjects WHERE (subject_type = 'writ' AND subject_id IN ($writIn)) OR (subject_type = 'discussion' AND subject_id IN ($dIn)) OR (subject_type = 'community' AND subject_id IN ($cIn))");
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM notification_preferences WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM follows WHERE follower_id IN ($usersIn) OR following_id IN ($usersIn)");
        $pdo->exec("DELETE FROM domain_events WHERE actor_id IN ($usersIn) OR dedupe_key IN ('writ.published:$w1Id', 'writ.published:$w2Id', 'writ.published:$w3Id', 'writ.published:$w4Id', 'writ.published:$w5Id', 'writ.published:$w6Id', 'writ.published:$w7Id', 'writ.published:$w8Id')");
        $pdo->exec("DELETE FROM writ_versions WHERE writ_id IN ($writIn)");
        $pdo->exec("DELETE FROM discussion_replies WHERE discussion_id IN ($dIn)");
        $pdo->exec("DELETE FROM discussions WHERE id IN ($dIn)");
        $pdo->exec("DELETE FROM question_followers WHERE question_id IN ($qIn)");
        $pdo->exec("DELETE FROM questions WHERE id IN ($qIn)");
        $pdo->exec("DELETE FROM communities WHERE id IN ($cIn)");
        $pdo->exec("DELETE FROM user_roles WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM authorization_audit_log WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM account_lifecycle_audit WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM password_reset_tokens WHERE user_id IN ($usersIn)");
        // Switch state + audit: the audit rows reference the actor, so they go
        // before the users (the emergency cleanup must never write an audit
        // row with a deleted actor). The audit table keys the actor as
        // actor_id; the state table as updated_by.
        $pdo->exec("DELETE FROM feature_switch_audit WHERE actor_id IN ($usersIn)");
        $pdo->exec("DELETE FROM feature_switch_state WHERE updated_by IN ($usersIn)");
        $pdo->exec("DELETE FROM bookmarks WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM writs WHERE id IN ($writIn)");
        $pdo->exec("DELETE FROM users WHERE id IN ($usersIn)");
    } catch (\Throwable $e) {
        cleanupFail('row cleanup: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
    try {
        $pdo2 = Connection::getInstance();
        $pdo2->exec("DELETE FROM users WHERE email LIKE 'sj%\\_" . $run . "@example.invalid'");
    } catch (\Throwable $e2) {
        cleanupFail('emergency cleanup: ' . $e2->getMessage());
    }
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);