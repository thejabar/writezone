<?php

declare(strict_types=1);

/**
 * WZ-AZ-17 / WP-04: the community timeline.
 *
 * Before this stage the community timeline route rendered an empty items
 * collection: the capability existed as a route, a switch and a view, with no
 * query behind it. This stage implements the timeline over the community's
 * actual content - its discussions and its questions - under the authoritative
 * visibility rules (public, or community-visible to an ACTIVE member, or
 * private to its author; not removed; not restricted), composed at query level.
 *
 * The two systems stay separate: membership never widens writ visibility, and
 * writ visibility never widens membership. Writs do not belong to communities,
 * so none can appear through one (CT-08).
 *
 *   CT-01  a member sees the community's public and community content, and
 *          neither deleted, restricted, private-to-others nor other-community items
 *   CT-02  a member of a private community sees its content
 *   CT-03  a non-member of a private community is refused at the route (403),
 *          and the service returns no community-visible content for it
 *   CT-04  a requested (pending) membership receives no member-only access
 *   CT-05  a left membership receives no member-only access
 *   CT-06  membership revocation takes effect immediately
 *   CT-07  an author-only discussion (no community scope) surfaces through no
 *          community timeline, for its author or anyone else
 *   CT-08  writs never appear in a community timeline (any visibility, any state)
 *   CT-09  restricted discussions and questions are hidden, including from the author
 *   CT-10  an empty community renders an honest empty timeline
 *   CT-11  pagination walks every item exactly once, with no duplicates
 *   CT-12  ordering is deterministic across repeated calls
 *   CT-13  the HTTP surface renders real content for a member
 *   CT-14  the feature switch gates the route (503), including direct access
 *   CT-15  items carry only the fields the surface is allowed to show
 *   CT-16  removed content leaves the timeline; archived follows the
 *          authoritative rule (visible, like the discussion/question pages)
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
use App\Services\ModerationService;
use App\Services\TimelineService;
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
$pdo = Connection::getInstance();

try {
    $mkUser = static function (string $tag) use ($run): int {
        return (int) User::create([
            'username' => "ct{$tag}_" . $run, 'handle' => "ct{$tag}" . $run,
            'email' => "ct{$tag}_{$run}@example.invalid", 'password' => password_hash('x', PASSWORD_BCRYPT),
        ]);
    };

    $uidOwner = $mkUser('o');   // owner of both communities
    $uidMember = $mkUser('m');  // active member of the public community
    $uidPending = $mkUser('p'); // requested membership only
    $uidLeft = $mkUser('l');    // left the public community
    $uidStranger = $mkUser('s');

    // ---- communities and content ------------------------------------------------
    $publicC = (new CommunityService())->create($uidOwner, 'ct-public-' . $run, 'The public community ' . $run, 'public');
    $publicId = (int) $publicC['id'];
    $privateC = (new CommunityService())->create($uidOwner, 'ct-private-' . $run, 'The private community ' . $run, 'private');
    $privateId = (int) $privateC['id'];

    // Memberships: owner is active in both (CP-02). The member joins the public
    // community (public -> direct active membership). The pending user requests.
    // The left user joins and then leaves.
    (new CommunityService())->join($publicId, $uidMember);
    $stmt = $pdo->prepare("INSERT INTO community_members (community_id, user_id, role, status) VALUES (:c, :u, 'member', 'requested')");
    $stmt->execute([':c' => $publicId, ':u' => $uidPending]);
    (new CommunityService())->join($publicId, $uidLeft);
    $pdo->prepare("UPDATE community_members SET status = 'left' WHERE community_id = :c AND user_id = :u")
        ->execute([':c' => $publicId, ':u' => $uidLeft]);

    $discussions = new DiscussionService();

    // The public community's content.
    $pubDisc = (int) $discussions->create($uidOwner, 'Public discussion ' . $run, 'Visible to everyone.', $publicId, null, 'public')['id'];
    $comDisc = (int) $discussions->create($uidMember, 'Community discussion ' . $run, 'Visible to active members.', $publicId, null, 'community')['id'];
    // A discussion that belongs to a community CANNOT be private - the service
    // enforces it - so the author-only fixture has no community scope. Its place
    // in this suite is scope isolation: it must never surface through a
    // community timeline, for anyone.
    $privDisc = (int) $discussions->create($uidOwner, 'Private discussion ' . $run, 'Visible to its author only.', null, null, 'private')['id'];
    $removedDisc = (int) $discussions->create($uidOwner, 'Removed discussion ' . $run, 'Gone.', $publicId, null, 'public')['id'];
    $pdo->prepare("UPDATE discussions SET status = 'removed' WHERE id = :d")->execute([':d' => $removedDisc]);
    $archivedDisc = (int) $discussions->create($uidOwner, 'Archived discussion ' . $run, 'Archived content.', $publicId, null, 'public')['id'];
    $pdo->prepare("UPDATE discussions SET status = 'archived' WHERE id = :d")->execute([':d' => $archivedDisc]);
    // A restricted discussion (reported + restricted; the moderator user exists for the audit trail).
    $restrictedDisc = (int) $discussions->create($uidOwner, 'Restricted discussion ' . $run, 'Restricted.', $publicId, null, 'public')['id'];
    ModerationService::restrict('discussion', $restrictedDisc, $uidOwner, 'ct restricted for timeline test');

    $mkQuestion = static function (int $author, int $community, string $title, string $body, string $visibility) use ($pdo): int {
        $stmt = $pdo->prepare(
            "INSERT INTO questions (public_id, author_id, community_id, title, body, visibility, status)
             VALUES (:p, :a, :c, :t, :b, :v, 'open')"
        );
        $stmt->execute([
            ':p' => strtoupper(bin2hex(random_bytes(5))), ':a' => $author, ':c' => $community,
            ':t' => $title, ':b' => $body, ':v' => $visibility,
        ]);
        return (int) $pdo->lastInsertId();
    };
    $pubQ = $mkQuestion($uidOwner, $publicId, 'Public question ' . $run, 'Visible to everyone.', 'public');
    $comQ = $mkQuestion($uidMember, $publicId, 'Community question ' . $run, 'Visible to active members.', 'community');
    $restrictedQ = $mkQuestion($uidOwner, $publicId, 'Restricted question ' . $run, 'Restricted.', 'public');
    ModerationService::restrict('question', $restrictedQ, $uidOwner, 'ct restricted question for timeline test');

    // Noise: a discussion in a DIFFERENT community must never leak in.
    $otherC = (new CommunityService())->create($uidOwner, 'ct-other-' . $run, 'Other community ' . $run, 'public');
    $otherDisc = (int) $discussions->create($uidOwner, 'Other community discussion ' . $run, 'Not this community.', (int) $otherC['id'], null, 'public')['id'];

    // Private community content.
    $privComDisc = (int) $discussions->create($uidOwner, 'Private community discussion ' . $run, 'Member content.', $privateId, null, 'community')['id'];

    // A writ with every state, to prove writs never surface through a community.
    $workflow = new WritWorkflow(new App\Events\EventDispatcher());
    $writPub = $workflow->createDraft($uidOwner, 'A public writ ' . $run);
    $workflow->publish((int) $writPub['id'], $uidOwner, 'public');
    $writDraft = $workflow->createDraft($uidOwner, 'A draft writ ' . $run);
    $writPriv = $workflow->createDraft($uidOwner, 'A private writ ' . $run);
    $workflow->publish((int) $writPriv['id'], $uidOwner, 'private');
    $writUnlisted = $workflow->createDraft($uidOwner, 'An unlisted writ ' . $run);
    $workflow->publish((int) $writUnlisted['id'], $uidOwner, 'unlisted');

    $createdWritIds = [(int) $writPub['id'], (int) $writDraft['id'], (int) $writPriv['id'], (int) $writUnlisted['id']];

    // ---- CT-01: the member's view --------------------------------------------------
    $memberView = TimelineService::community($publicId, $uidMember, 50);
    $ids = array_map(static fn ($i) => $i['kind'] . ':' . $i['id'], $memberView['items']);
    ok(in_array('discussion:' . $pubDisc, $ids, true), 'CT-01a the public discussion is in the timeline');
    ok(in_array('discussion:' . $comDisc, $ids, true), 'CT-01b the community discussion is in the timeline for an active member');
    ok(in_array('question:' . $pubQ, $ids, true), 'CT-01c the public question is in the timeline');
    ok(in_array('question:' . $comQ, $ids, true), 'CT-01d the community question is in the timeline for an active member');
    ok(! in_array('discussion:' . $privDisc, $ids, true), 'CT-01e the author-only discussion (no community scope) is absent from every community timeline');
    ok(! in_array('discussion:' . $removedDisc, $ids, true), 'CT-01f the removed discussion is absent');
    ok(! in_array('discussion:' . $restrictedDisc, $ids, true), 'CT-01g the restricted discussion is absent');
    ok(! in_array('question:' . $restrictedQ, $ids, true), 'CT-01h the restricted question is absent');
    ok(! in_array('discussion:' . $otherDisc, $ids, true), 'CT-01i the other community\'s discussion is absent');
    ok(in_array('discussion:' . $archivedDisc, $ids, true), 'CT-01j the archived discussion follows the authoritative rule (visible, like the discussion page)');

    // ---- CT-02/CT-03: the private community ------------------------------------------
    $ownerView = TimelineService::community($privateId, $uidOwner, 50);
    $ownerIds = array_map(static fn ($i) => $i['kind'] . ':' . $i['id'], $ownerView['items']);
    ok(in_array('discussion:' . $privComDisc, $ownerIds, true),
        'CT-02 a member (the owner) sees the private community\'s content');
    $outsiderView = TimelineService::community($privateId, $uidStranger, 50);
    $outsiderIds = array_map(static fn ($i) => $i['kind'] . ':' . $i['id'], $outsiderView['items']);
    ok(! in_array('discussion:' . $privComDisc, $outsiderIds, true), 'CT-03a a stranger gets no community-visible content from the private community');

    // ---- CT-04/CT-05/CT-06: membership states ------------------------------------------
    $pendingView = TimelineService::community($publicId, $uidPending, 50);
    $pendingIds = array_map(static fn ($i) => $i['kind'] . ':' . $i['id'], $pendingView['items']);
    ok(! in_array('discussion:' . $comDisc, $pendingIds, true), 'CT-04a a requested membership receives no member-only discussion');
    ok(! in_array('question:' . $comQ, $pendingIds, true), 'CT-04b a requested membership receives no member-only question');
    $leftView = TimelineService::community($publicId, $uidLeft, 50);
    $leftIds = array_map(static fn ($i) => $i['kind'] . ':' . $i['id'], $leftView['items']);
    ok(! in_array('discussion:' . $comDisc, $leftIds, true), 'CT-05 a left membership receives no member-only access');
    // Revocation: demote the active member to 'left'; the content disappears immediately.
    $pdo->prepare("UPDATE community_members SET status = 'left' WHERE community_id = :c AND user_id = :u")
        ->execute([':c' => $publicId, ':u' => $uidMember]);
    $revokedView = TimelineService::community($publicId, $uidMember, 50);
    $revokedIds = array_map(static fn ($i) => $i['kind'] . ':' . $i['id'], $revokedView['items']);
    ok(! in_array('discussion:' . $comDisc, $revokedIds, true) && ! in_array('question:' . $comQ, $revokedIds, true),
        'CT-06 membership revocation takes effect immediately');
    // Restore for later assertions.
    $pdo->prepare("UPDATE community_members SET status = 'active' WHERE community_id = :c AND user_id = :u")
        ->execute([':c' => $publicId, ':u' => $uidMember]);

    // ---- CT-07: scope isolation for author-only discussions ------------------------------
    // A community discussion cannot be private (the service enforces it), so the
    // author-only case is a discussion with NO community scope: it belongs to no
    // community timeline, for its author or anyone else. The author-visibility
    // rule for private discussions (findVisible) is asserted by the existing
    // discussion engine suite, not re-invented here.
    $authorView = TimelineService::community($publicId, $uidOwner, 50);
    $authorIds = array_map(static fn ($i) => $i['kind'] . ':' . $i['id'], $authorView['items']);
    ok(! in_array('discussion:' . $privDisc, $authorIds, true), 'CT-07a the author-only discussion is absent from the community timeline even for its author');
    ok(! in_array('discussion:' . $privDisc, $ids, true), 'CT-07b and for every other viewer');

    // ---- CT-08: writs never surface through a community ----------------------------------
    $writKinds = array_filter($memberView['items'], static fn ($i) => ! in_array($i['kind'], ['discussion', 'question'], true));
    ok($writKinds === [], 'CT-08a no non-discussion/question item ever appears');
    // Structural evidence: the community query itself never touches the writs table -
    // membership cannot widen writ visibility because writs are not in the query at all.
    $serviceSource = (string) file_get_contents($root . '/app/Services/TimelineService.php');
    $communityMethod = substr($serviceSource, (int) strpos($serviceSource, 'public static function community('));
    $communityMethod = substr($communityMethod, 0, (int) strpos($communityMethod, 'public static function page('));
    ok(! str_contains($communityMethod, 'writs') && ! str_contains($communityMethod, 'FROM writ'),
        'CT-08b the community timeline query has no writ source at all (the two systems stay separate)');

    // ---- CT-09: restricted content, including from the author ------------------------------
    ok(! in_array('discussion:' . $restrictedDisc, $authorIds, true), 'CT-09a the restricted discussion is hidden from its author too (T-01)');
    ok(! in_array('question:' . $restrictedQ, $authorIds, true), 'CT-09b the restricted question is hidden from its author too');
    ModerationService::restore('discussion', $restrictedDisc, $uidOwner, 'ct restored after timeline test');
    ModerationService::restore('question', $restrictedQ, $uidOwner, 'ct restored question after timeline test');

    // ---- CT-10: empty community ---------------------------------------------------------------
    $emptyC = (new CommunityService())->create($uidOwner, 'ct-empty-' . $run, 'The empty community ' . $run, 'public');
    $emptyView = TimelineService::community((int) $emptyC['id'], $uidOwner, 20);
    ok($emptyView['items'] === [] && $emptyView['next_cursor'] === null, 'CT-10 an empty community renders an honest empty timeline');

    // ---- CT-11/CT-12: pagination and determinism -----------------------------------------------
    $createdIds = [];
    for ($i = 0; $i < 25; $i++) {
        $createdIds[] = (int) $discussions->create($uidOwner, "Paged discussion {$i} {$run}", 'Pagination fixture.', $publicId, null, 'public')['id'];
    }
    $page1 = TimelineService::community($publicId, $uidOwner, 10);
    ok(count($page1['items']) === 10 && $page1['next_cursor'] !== null, 'CT-11a a full page reports a next cursor');
    // Items are keyed kind:id - a discussion and a question can share an id.
    $key = static fn (array $i): string => $i['kind'] . ':' . (int) $i['id'];
    $seen = array_map($key, $page1['items']);
    $seen = array_flip($seen);
    $dupes = 0;
    $cursor = $page1['next_cursor'];
    $guard = 0;
    while ($cursor !== null && $guard++ < 10) {
        $page = TimelineService::community($publicId, $uidOwner, 10, $cursor);
        foreach ($page['items'] as $i) {
            if (isset($seen[$key($i)])) {
                $dupes++;
            }
            $seen[$key($i)] = true;
        }
        $cursor = $page['next_cursor'];
    }
    $seenIds = array_map(static fn ($k) => (int) substr($k, strpos($k, ':') + 1), array_keys($seen));
    $missing = array_diff($createdIds, $seenIds);
    ok($dupes === 0, 'CT-11b walking the cursor produces no duplicate items');
    ok($missing === [], 'CT-11c walking the cursor reaches every item (no skips)', ['missing' => count($missing)]);

    $orderA = TimelineService::community($publicId, $uidOwner, 50);
    $orderB = TimelineService::community($publicId, $uidOwner, 50);
    $keysA = array_map(static fn ($i) => $i['kind'] . ':' . $i['id'] . ':' . $i['created_at'], $orderA['items']);
    $keysB = array_map(static fn ($i) => $i['kind'] . ':' . $i['id'] . ':' . $i['created_at'], $orderB['items']);
    ok($keysA === $keysB, 'CT-12 ordering is deterministic across repeated calls');

    // ---- CT-13/CT-14: the HTTP surface and the switch gate -----------------------------------
    // The route requires a signed-in session per its existing contract (unchanged
    // by this stage); the checks run over real HTTP with a real session.
    $port = 18123;
    $base = "http://127.0.0.1:{$port}";
    $docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
    $cmd = [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $docroot, $docroot . DIRECTORY_SEPARATOR . 'index.php'];
    $logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
    if (! is_dir($logDir)) {
        @mkdir($logDir, 0777, true);
    }
    $serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'ctimeline-server-err.log';
    @unlink($serverErrLog);
    $proc = proc_open($cmd, [
        0 => ['file', 'NUL', 'r'],
        1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'ctimeline-server-out.log', 'a'],
        2 => ['file', $serverErrLog, 'a'],
    ], $pipes, $root);
    if (! is_resource($proc)) {
        ok(false, 'CT-13 the HTTP server started');
    } else {
        register_shutdown_function(static function () use ($proc): void {
            @proc_terminate($proc);
        });

        $httpReq = static function (string $method, string $url, array $data = [], ?string $jar = null): array {
            $ch = curl_init($url);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 15,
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
            curl_close($ch);
            return ['code' => $code, 'body' => $raw === false ? '' : substr($raw, $hsize)];
        };

        for ($i = 0; $i < 40; $i++) {
            if ($httpReq('GET', $base . '/')['code'] > 0) {
                break;
            }
            usleep(250000);
        }

        // Clear the file-based rate-limit state so a previous run's login hits
        // cannot throttle this suite's two sign-ins (the pattern every HTTP
        // suite in this repository uses).
        $rlDir = $root . '/storage/cache/rate-limit';
        if (is_dir($rlDir)) {
            foreach (glob($rlDir . '/*.json') ?: [] as $f) {
                @unlink($f);
            }
        }

        $jarMember = tempnam(sys_get_temp_dir(), 'ctmem_');
        $jarStranger = tempnam(sys_get_temp_dir(), 'ctstr_');
        // The fixture users were created with password 'x' (see $mkUser above).
        $fixturePass = 'x';
        foreach ([[$jarMember, "ctm_{$run}@example.invalid"], [$jarStranger, "cts_{$run}@example.invalid"]] as [$jar, $email]) {
            $loginPage = $httpReq('GET', $base . '/login', [], $jar);
            preg_match('/name="_token"\s+value="([^"]+)"/', (string) $loginPage['body'], $m);
            $httpReq('POST', $base . '/login', ['_token' => $m[1] ?? '', 'email' => $email, 'password' => $fixturePass], $jar);
        }

        // CT-13: a member sees the community's real content over HTTP. The first
        // page holds the NEWEST 20 items, and the CT-11 walk created 25 newer
        // discussions - so the assertion targets the newest of those, which is
        // guaranteed to be on page 1.
        $memberPage = $httpReq('GET', $base . '/communities/' . $publicId . '/timeline', [], $jarMember);
        ok($memberPage['code'] === 200 && str_contains((string) $memberPage['body'], 'Paged discussion 24 ' . $run),
            'CT-13a the member\'s timeline renders the community\'s real content (newest page)',
            ['code' => $memberPage['code'], 'has_content' => str_contains((string) $memberPage['body'], 'Paged discussion 24 ' . $run)]);
        ok(! str_contains((string) $memberPage['body'], 'Private discussion ' . $run),
            'CT-13b a private discussion (not the member\'s) is not rendered');
        ok(! str_contains((string) $memberPage['body'], 'Removed discussion ' . $run),
            'CT-13c removed content is not rendered');

        // CT-13d: a stranger of a PRIVATE community is refused at the route (403).
        $strangerPrivate = $httpReq('GET', $base . '/communities/' . $privateId . '/timeline', [], $jarStranger);
        ok($strangerPrivate['code'] === 403, 'CT-13d a non-member of a private community is refused (403)', ['code' => $strangerPrivate['code']]);

        // CT-14: the switch gates the route, including direct access.
        $switchWas = FeatureSwitches::enabled('timelines.community');
        FeatureSwitches::set('timelines.community', false, $uidOwner, 'WZ-AZ-17 timeline suite', 'WZ-AZ-17');
        $offPage = $httpReq('GET', $base . '/communities/' . $publicId . '/timeline', [], $jarMember);
        ok($offPage['code'] === 503, 'CT-14a a disabled community timeline is 503, including direct access', ['code' => $offPage['code']]);
        // The query itself is switch-independent: the controller decides availability.
        $independent = TimelineService::community($publicId, $uidOwner, 5);
        ok(count($independent['items']) > 0, 'CT-14b the timeline query is switch-independent (availability is the controller\'s decision, as before)');
        FeatureSwitches::set('timelines.community', $switchWas, $uidOwner, 'WZ-AZ-17 timeline suite: restored', 'WZ-AZ-17');

        @unlink($jarMember);
        @unlink($jarStranger);
    }

    // ---- CT-15: field contract ---------------------------------------------------------------------
    $fields = array_keys($memberView['items'][0] ?? []);
    sort($fields);
    $expected = ['author_id', 'body', 'created_at', 'handle', 'id', 'kind', 'title', 'username'];
    ok($fields === $expected, 'CT-15 items carry exactly the surface fields (no more, no less)', ['fields' => $fields]);

    // ---- CT-16: removed vs archived -------------------------------------------------------------------
    $memberKeys = array_map(static fn ($i) => $i['kind'] . ':' . (int) $i['id'], $memberView['items']);
    ok(! in_array('discussion:' . $removedDisc, $memberKeys, true), 'CT-16a removed content leaves the timeline');
    $archivedVisible = in_array('discussion:' . $archivedDisc, array_map(static fn ($i) => $i['kind'] . ':' . $i['id'], $memberView['items']), true);
    ok($archivedVisible, 'CT-16b archived content follows the authoritative rule (the discussion page shows it; so does the timeline)');

    // ---- cleanup ------------------------------------------------------------------------------------
    try {
        $idsSql = implode(',', array_map('intval', $createdWritIds));
        if ($idsSql !== '') {
            $pdo->exec("DELETE FROM writs WHERE id IN ($idsSql)");
        }
    } catch (\Throwable $e) {
        cleanupFail('writ cleanup: ' . $e->getMessage());
    }
    try {
        // Replies are scoped to THIS suite's discussions - never a blanket delete
        // (the suite must be safe to run against a development database too).
        // PDO::exec takes no parameters, so every statement is prepared with
        // exactly its own placeholders.
        $runCleanup = static function (string $sql, array $params) use ($pdo): void {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        };
        $runCleanup('DELETE r FROM discussion_replies r INNER JOIN discussions d ON d.id = r.discussion_id WHERE d.community_id IN (:p, :v, :o)',
            [':p' => $publicId, ':v' => $privateId, ':o' => (int) $otherC['id']]);
        $runCleanup('DELETE FROM discussions WHERE community_id IN (:p, :v, :o)',
            [':p' => $publicId, ':v' => $privateId, ':o' => (int) $otherC['id']]);
        $runCleanup('DELETE FROM questions WHERE community_id IN (:p, :v)',
            [':p' => $publicId, ':v' => $privateId]);
        $runCleanup('DELETE FROM community_members WHERE community_id IN (:p, :v, :o)',
            [':p' => $publicId, ':v' => $privateId, ':o' => (int) $otherC['id']]);
        $runCleanup('DELETE FROM communities WHERE id IN (:p, :v, :o, :e)',
            [':p' => $publicId, ':v' => $privateId, ':o' => (int) $otherC['id'], ':e' => (int) $emptyC['id']]);
    } catch (\Throwable $e) {
        cleanupFail('community cleanup: ' . $e->getMessage());
    }
    try {
        $userIds = [$uidOwner, $uidMember, $uidPending, $uidLeft, $uidStranger];
        $in = implode(',', array_map('intval', $userIds));
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ($in)");
        $pdo->exec("DELETE FROM users WHERE id IN ($in)");
    } catch (\Throwable $e) {
        cleanupFail('user cleanup: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);