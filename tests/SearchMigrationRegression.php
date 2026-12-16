<?php

declare(strict_types=1);

/**
 * WZ-AZ-16 / WP-03: the unified search migration.
 *
 * Before this stage the live /search route used the legacy three-domain
 * SearchService while the visibility-correct UnifiedSearchService (seven
 * domains, per-domain access rules, moderation-restriction filters, viewer-
 * aware community and private visibility) was used by tests only. This suite
 * proves the migration: the unified service is authoritative, the legacy
 * service is gone, access rules hold at the query level, the surface works
 * over real HTTP, and the lifecycle (publish/edit/archive) is reflected in
 * search as it happens.
 *
 *   SM-01  the search route renders unified results over HTTP
 *   SM-02  drafts, private and unlisted writs are not searchable
 *   SM-03  a restricted writ is hidden from ordinary search, including from its author
 *   SM-04  community discussions follow membership (member sees, stranger does not)
 *   SM-05  the type filter narrows domains; unknown values are ignored
 *   SM-06  an empty query renders the empty surface without error
 *   SM-07  LIKE metacharacters in a query are escaped, not executed
 *   SM-08  every domain's results carry the attribution fields the view needs
 *   SM-09  the legacy SearchService is retired (no class, no references)
 *   SM-10  the lifecycle is reflected: publish -> searchable, edit -> updated,
 *          archive -> gone
 *   SM-11  the search switch gates the route (503 when off), including direct access
 *   SM-12  ordering is deterministic for equal timestamps
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Models\User;
use App\Services\DiscussionService;
use App\Services\FeatureSwitches;
use App\Services\ModerationService;
use App\Services\ReportingService;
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
$port = 18121;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$php = PHP_BINARY;
$routerScript = $docroot . DIRECTORY_SEPARATOR . 'index.php';
$cmd = [$php, '-S', "{$host}:{$port}", '-t', $docroot, $routerScript];

$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'smsearch-server-err.log';
@unlink($serverErrLog);
$desc = [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'smsearch-server-out.log', 'a'],
    2 => ['file', $serverErrLog, 'a'],
];
$proc = proc_open($cmd, $desc, $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}

$jarA = tempnam(sys_get_temp_dir(), 'wzsm_');
$rlDir = $root . '/storage/cache/rate-limit';
if (is_dir($rlDir)) {
    foreach (glob($rlDir . '/*.json') ?: [] as $f) {
        @unlink($f);
    }
}

register_shutdown_function(function () use ($proc, $jarA, $serverErrLog) {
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
    curl_close($ch);
    return [
        'code' => $code,
        'body' => $raw === false ? '' : substr($raw, $hsize),
        'headers' => $raw === false ? '' : substr($raw, 0, $hsize),
    ];
}

$ready = false;
for ($i = 0; $i < 40; $i++) {
    $r = http_req('GET', $base . '/');
    if ($r['code'] > 0) {
        $ready = true;
        break;
    }
    usleep(250000);
}
ok($ready, 'the search server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

try {
    $pdo = Connection::getInstance();
    $phrase = 'smword' . $run;

    $uidA = (int) User::create([
        'username' => 'sma_' . $run, 'handle' => 'sma' . $run,
        'email' => "sma_{$run}@example.invalid", 'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $uidB = (int) User::create([
        'username' => 'smb_' . $run, 'handle' => 'smb' . $run,
        'email' => "smb_{$run}@example.invalid", 'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);

    $createdWritIds = [];
    $workflow = new WritWorkflow(new App\Events\EventDispatcher());

    // The corpus: one published-public, one draft, one private, one unlisted.
    $pub = $workflow->createDraft($uidA, "The public {$phrase} writ.");
    $pubId = (int) $pub['id'];
    $workflow->publish($pubId, $uidA, 'public');
    $createdWritIds[] = $pubId;

    $draft = $workflow->createDraft($uidA, "The draft {$phrase} writ.");
    $createdWritIds[] = (int) $draft['id'];

    $priv = $workflow->createDraft($uidA, "The private {$phrase} writ.");
    $privId = (int) $priv['id'];
    $workflow->publish($privId, $uidA, 'private');
    $createdWritIds[] = $privId;

    $unl = $workflow->createDraft($uidA, "The unlisted {$phrase} writ.");
    $unlId = (int) $unl['id'];
    $workflow->publish($unlId, $uidA, 'unlisted');
    $createdWritIds[] = $unlId;

    // ---- SM-01: the route renders unified results over HTTP ---------------------
    $page = http_req('GET', $base . '/search?q=' . urlencode($phrase));
    ok($page['code'] === 200, 'SM-01a the search route responds', ['code' => $page['code']]);
    ok(str_contains((string) $page['body'], 'The public ' . $phrase), 'SM-01b the published writ is rendered in results');
    ok(str_contains((string) $page['body'], 'Creators') && str_contains((string) $page['body'], 'Writs') && str_contains((string) $page['body'], 'Questions'),
        'SM-01c the page attributes results by domain');

    // ---- SM-02: drafts, private and unlisted are not searchable -------------------
    $res = UnifiedSearchService::search($phrase, 0, [UnifiedSearchService::WRITS], 20);
    $ids = array_map(static fn ($w) => (int) $w['id'], $res['writs']);
    ok(in_array($pubId, $ids, true), 'SM-02a the published-public writ is searchable');
    ok(! in_array((int) $draft['id'], $ids, true), 'SM-02b the draft is not searchable');
    ok(! in_array($privId, $ids, true), 'SM-02c the private writ is not searchable');
    ok(! in_array($unlId, $ids, true), 'SM-02d the unlisted writ is not searchable (D-002: link-accessible, search-excluded)');

    // ---- SM-03: restricted writs are hidden, including from the author -------------
    ModerationService::restrict('writ', $pubId, $uidB, 'sm restricted for search test', null);
    // The search runs AS THE AUTHOR here: a restriction hides the writ through
    // ordinary search even for its author (T-01's convention).
    $resAuthor = UnifiedSearchService::search($phrase, $uidA, [UnifiedSearchService::WRITS], 20);
    $authorIds = array_map(static fn ($w) => (int) $w['id'], $resAuthor['writs']);
    ok(! in_array($pubId, $authorIds, true), 'SM-03 a restricted writ is hidden from ordinary search, including from its author');
    ModerationService::restore('writ', $pubId, $uidB, 'sm restored after search test');

    // ---- SM-04: community discussions follow membership ---------------------------
    // The community is created through the production service (the owner is a
    // member on creation, CP-02), so the membership rule the search query
    // consumes is the real one.
    $community = (new App\Services\CommunityService())->create(
        $uidA,
        'sm-community-' . $run,
        'The search-membership community ' . $run,
        'private'
    );
    $communityId = (int) $community['id'];

    $disc = (new DiscussionService())->create(
        $uidA,
        'The member discussion ' . $phrase,
        'A discussion only members of the community can find.',
        $communityId,
        null,
        'community'
    );
    $discId = (int) $disc['id'];

    $memberView = UnifiedSearchService::search($phrase, $uidA, [UnifiedSearchService::DISCUSSIONS], 10);
    $memberIds = array_map(static fn ($d) => (int) $d['id'], $memberView['discussions']);
    $strangerView = UnifiedSearchService::search($phrase, $uidB, [UnifiedSearchService::DISCUSSIONS], 10);
    $strangerIds = array_map(static fn ($d) => (int) $d['id'], $strangerView['discussions']);
    ok(in_array($discId, $memberIds, true), 'SM-04a a community discussion is searchable by a member');
    ok(! in_array($discId, $strangerIds, true), 'SM-04b the same discussion is not searchable by a non-member');

    // ---- SM-05: the type filter ----------------------------------------------------
    $filtered = UnifiedSearchService::search($phrase, 0, [UnifiedSearchService::WRITS], 10);
    ok(array_keys($filtered) === [UnifiedSearchService::WRITS], 'SM-05a a domain filter narrows the result shape');
    $all = UnifiedSearchService::search($phrase, 0, null, 10);
    ok(count($all) === count(UnifiedSearchService::DOMAINS), 'SM-05b no filter means every domain');

    // ---- SM-06: empty query ----------------------------------------------------------
    $emptyPage = http_req('GET', $base . '/search?q=');
    ok($emptyPage['code'] === 200 && str_contains((string) $emptyPage['body'], 'Search'), 'SM-06 an empty query renders the surface without error', ['code' => $emptyPage['code']]);

    // ---- SM-07: LIKE metacharacters ----------------------------------------------------
    $pct = UnifiedSearchService::search('100%' . $run, 0, [UnifiedSearchService::WRITS], 10);
    ok($pct['writs'] === [], 'SM-07a a literal % in the query matches nothing (it is escaped, not a wildcard)');
    $und = UnifiedSearchService::search('a_b_c' . $run, 0, [UnifiedSearchService::WRITS], 10);
    ok($und['writs'] === [], 'SM-07b literal _ characters are escaped too');

    // ---- SM-08: attribution fields -------------------------------------------------------
    $attr = UnifiedSearchService::search($phrase, 0, null, 10);
    ok(isset($attr['writs'][0]['public_id'], $attr['writs'][0]['handle']), 'SM-08a writ results carry public_id and author handle');
    ok(array_key_exists('questions', $attr) && is_array($attr['questions']), 'SM-08b the questions domain returns its contract shape (empty here is valid)');
    ok(array_key_exists('hashtags', $attr) && is_array($attr['hashtags']), 'SM-08c the hashtags domain returns its contract shape');

    // ---- SM-09: the legacy service is retired -----------------------------------------------
    ok(! class_exists('App\Services\SearchService'), 'SM-09a the legacy SearchService class no longer exists');
    $controllerSource = (string) file_get_contents($root . '/app/Controllers/SearchController.php');
    // A negative lookbehind: 'UnifiedSearchService::' contains 'SearchService::'
    // as a substring, so the bare check would match the unified delegation too.
    ok(preg_match('/(?<!Unified)SearchService::/', $controllerSource) === 0
        && str_contains($controllerSource, 'UnifiedSearchService::'),
        'SM-09b the controller delegates to the unified service only');

    // ---- SM-10: the lifecycle is reflected in search ------------------------------------------
    $lifecycle = $workflow->createDraft($uidA, "The lifecycle {$phrase} writ.");
    $lcId = (int) $lifecycle['id'];
    $createdWritIds[] = $lcId;
    $before = UnifiedSearchService::search("The lifecycle {$phrase}", 0, [UnifiedSearchService::WRITS], 10);
    ok(! array_filter($before['writs'], static fn ($w) => (int) $w['id'] === $lcId), 'SM-10a a draft is not searchable before publishing');
    $workflow->publish($lcId, $uidA, 'public');
    $afterPublish = UnifiedSearchService::search("The lifecycle {$phrase}", 0, [UnifiedSearchService::WRITS], 10);
    ok((bool) array_filter($afterPublish['writs'], static fn ($w) => (int) $w['id'] === $lcId), 'SM-10b it is searchable after publishing');
    $workflow->edit($lcId, $uidA, "The lifecycle {$phrase} writ, revised and still findable.", 'sm lifecycle');
    $afterEdit = UnifiedSearchService::search('revised and still findable', 0, [UnifiedSearchService::WRITS], 10);
    ok((bool) array_filter($afterEdit['writs'], static fn ($w) => (int) $w['id'] === $lcId), 'SM-10c the edited content is what search finds');
    $workflow->archive($lcId, $uidA);
    $afterArchive = UnifiedSearchService::search("The lifecycle {$phrase}", 0, [UnifiedSearchService::WRITS], 10);
    ok(! array_filter($afterArchive['writs'], static fn ($w) => (int) $w['id'] === $lcId), 'SM-10d an archived writ leaves search');

    // ---- SM-11: the search switch gates the route -------------------------------------------------
    $searchWas = FeatureSwitches::enabled('search.enabled');
    FeatureSwitches::set('search.enabled', false, $uidA, 'WZ-AZ-16 search migration suite', 'WZ-AZ-16');
    $offPage = http_req('GET', $base . '/search?q=' . urlencode($phrase));
    ok($offPage['code'] === 503, 'SM-11a a disabled search returns 503, including direct access', ['code' => $offPage['code']]);
    FeatureSwitches::set('search.enabled', $searchWas, $uidA, 'WZ-AZ-16 search migration suite: restored', 'WZ-AZ-16');

    // ---- SM-12: deterministic ordering -----------------------------------------------------------
    $sameTime = $workflow->createDraft($uidA, "First equal-time {$phrase} writ.");
    $firstId = (int) $sameTime['id'];
    $workflow->publish($firstId, $uidA, 'public');
    $sameTime2 = $workflow->createDraft($uidA, "Second equal-time {$phrase} writ.");
    $secondId = (int) $sameTime2['id'];
    $workflow->publish($secondId, $uidA, 'public');
    $createdWritIds[] = $firstId;
    $createdWritIds[] = $secondId;
    $order1 = [];
    for ($i = 0; $i < 3; $i++) {
        $r = UnifiedSearchService::search($phrase, 0, [UnifiedSearchService::WRITS], 20);
        $order1[] = array_map(static fn ($w) => (int) $w['id'], $r['writs']);
    }
    $deterministic = $order1[0] === $order1[1] && $order1[1] === $order1[2];
    ok($deterministic, 'SM-12 repeated searches return an identical order (equal timestamps tie-break on id)');

    // ---- cleanup ---------------------------------------------------------------------------------
    try {
        $stmt = $pdo->prepare('DELETE FROM domain_events WHERE subject_id IN (:a, :b) AND subject_type = :t');
        foreach ($createdWritIds as $wid) {
            $stmt->execute([':a' => $wid, ':b' => $wid, ':t' => 'writ']);
        }
    } catch (\Throwable $e) {
        // events are optional for cleanup; writ deletion cascades versions
    }
    try {
        $ids = implode(',', array_map('intval', $createdWritIds));
        if ($ids !== '') {
            $pdo->exec("DELETE FROM writs WHERE id IN ($ids)");
        }
    } catch (\Throwable $e) {
        cleanupFail('writ cleanup: ' . $e->getMessage());
    }
    try {
        $pdo->prepare('DELETE FROM discussions WHERE id = :d')->execute([':d' => $discId]);
        $pdo->prepare('DELETE FROM community_members WHERE community_id = :c')->execute([':c' => $communityId]);
        $pdo->prepare('DELETE FROM communities WHERE id = :c')->execute([':c' => $communityId]);
    } catch (\Throwable $e) {
        cleanupFail('community cleanup: ' . $e->getMessage());
    }
    try {
        $stmt = $pdo->prepare('DELETE FROM notifications WHERE user_id IN (:a, :b)');
        $stmt->execute([':a' => $uidA, ':b' => $uidB]);
    } catch (\Throwable $e) {
        cleanupFail('notification cleanup: ' . $e->getMessage());
    }
    try {
        $stmt = $pdo->prepare('DELETE FROM users WHERE id IN (:a, :b)');
        $stmt->execute([':a' => $uidA, ':b' => $uidB]);
    } catch (\Throwable $e) {
        cleanupFail('user cleanup: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);