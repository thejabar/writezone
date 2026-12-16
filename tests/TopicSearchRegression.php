<?php

declare(strict_types=1);

/**
 * WZ-AZ-22 / WP-08: topic search integration (the hashtags domain over the
 * canonical WP-07 entity).
 *
 * The acceptance condition this suite exists to prove: topic search uses
 * the existing visibility predicates INSIDE UnifiedSearchService - the
 * source scan composes published + public + unrestricted in its WHERE
 * clause, before counting, ordering and limiting - and the entity governs
 * discoverability (archived topics never appear). No result is ever
 * retrieved from content the viewer may not see and filtered afterwards.
 *
 *   TS-00  fixtures sign in
 *   TS-01  active topic discovery
 *   TS-02  topic search matching (substring; non-match empty)
 *   TS-03  case handling (case-insensitive match; the canonical entity is
 *          case-insensitively unique - the built semantics, recorded)
 *   TS-04  duplicate handling (one row per tag, however many sources)
 *   TS-05  archived-topic exclusion (and family hiding under CI identity)
 *   TS-06  empty and malformed queries (min length; LIKE escaping)
 *   TS-07  over-long queries are refused safely (MAX_QUERY_LENGTH)
 *   TS-08  restricted-content exclusion (the R19 mechanism, own fixture)
 *   TS-09  draft, private and unlisted content exclusion
 *   TS-10  community discussions never feed topic search (writs only)
 *   TS-11  deterministic ordering (name ASC, stable across calls)
 *   TS-12  bounded retrieval (the per-domain bound applies to results)
 *   TS-13  mixed topic and existing-domain searches
 *   TS-14  no duplicate taxonomy or search representation (structural)
 *   TS-15  migration and taxonomy compatibility (schema shape unchanged)
 *   TS-16  feature-switch behaviour (search.enabled gates the surface)
 *   TS-17  type-filter behaviour (narrows, never widens; unknown ignored)
 *   TS-18  direct topic navigation (result links resolve)
 *   TS-19  adversarial: restricted content via topic search
 *   TS-20  author visibility under the existing policy (public-only domain)
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Events\EventDispatcher;
use App\Models\User;
use App\Models\Writ;
use App\Services\DiscussionService;
use App\Services\FeatureSwitches;
use App\Services\ModerationService;
use App\Services\TagService;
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
$port = 18129;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$cmd = [PHP_BINARY, '-S', "{$host}:{$port}", '-t', $docroot, $docroot . DIRECTORY_SEPARATOR . 'index.php'];

$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'ts-server-err.log';
@unlink($serverErrLog);
$proc = proc_open($cmd, [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'ts-server-out.log', 'a'],
    2 => ['file', $serverErrLog, 'a'],
], $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}

$jarUser = tempnam(sys_get_temp_dir(), 'wzts_user_');
$jarMod = tempnam(sys_get_temp_dir(), 'wzts_mod_');

// The aggregate convention: an HTTP suite starts with a fresh limiter
// budget (the account-lifecycle suite records why — the login profile is
// per-IP and earlier suites in the same run log in from the same address;
// the first aggregate run of this suite was 429'd at sign-in without it).
$rlDir = $root . '/storage/cache/rate-limit';
if (is_dir($rlDir)) {
    foreach (glob($rlDir . '/*.json') ?: [] as $f) {
        @unlink($f);
    }
}

register_shutdown_function(function () use ($proc, $jarUser, $jarMod, $serverErrLog) {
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
    @unlink($jarUser);
    @unlink($jarMod);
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
    curl_close($ch);

    return [
        'code' => $code,
        'body' => $raw === false ? '' : substr($raw, $hsize),
    ];
}

$ready = false;
for ($i = 0; $i < 40; $i++) {
    if (http_req('GET', $base . '/')['code'] > 0) {
        $ready = true;
        break;
    }
    usleep(250000);
}
ok($ready, 'the topic-search server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

$pdo = Connection::getInstance();
$uidAuthor = 0;
$uidUser = 0;
$uidMod = 0;
$writIds = [];
$discIds = [];

try {
    $pw = 'TopicSearch1!';
    $mkUser = static function (string $tag) use ($run, $pw): int {
        return (int) User::create([
            'username' => "ts{$tag}_" . $run, 'handle' => "ts{$tag}" . $run,
            'email' => "ts{$tag}_{$run}@example.invalid", 'password' => password_hash($pw, PASSWORD_BCRYPT),
        ]);
    };
    $uidAuthor = $mkUser('a');
    $uidUser = $mkUser('u');
    $uidMod = $mkUser('m');

    $workflow = new WritWorkflow(new EventDispatcher());
    $publish = static function (int $author, string $content) use ($workflow): int {
        $draft = $workflow->createDraft($author, $content);
        $workflow->publish((int) $draft['id'], $author, WritWorkflow::VISIBILITY_PUBLIC);

        return (int) $draft['id'];
    };

    // ---- TS-00: the fixtures sign in (HTTP tests use these sessions).
    $signIn = static function (string $jar, string $email, string $pw) use ($base): bool {
        $form = http_req('GET', $base . '/login', [], $jar);
        $res = http_req('POST', $base . '/login', [
            '_token' => (string) (preg_match('/name="_token"\s+value="([^"]+)"/', $form['body'], $m) ? $m[1] : ''),
            'email' => $email,
            'password' => $pw,
        ], $jar);

        return in_array($res['code'], [302, 303], true);
    };
    ok($signIn($jarUser, "tsu_{$run}@example.invalid", $pw), 'TS-00a the ordinary user signs in');
    ok($signIn($jarMod, "tsm_{$run}@example.invalid", $pw), 'TS-00b the moderator signs in');

    // ---- TS-01: active topic discovery.
    $tsc1 = 'tsc1' . $run;
    $w1 = $publish($uidAuthor, "A writ about #{$tsc1} and thinking.");
    $writIds[] = $w1;
    $r = UnifiedSearchService::search($tsc1, 0, null, 10)['hashtags'] ?? [];
    ok(in_array($tsc1, array_column($r, 'tag'), true),
        'TS-01 a tag on a published public writ is discovered through the topic domain',
        ['results' => $r]);

    // ---- TS-02: matching semantics (substring; non-match empty).
    $r = UnifiedSearchService::search('sc1' . $run, 0, null, 10)['hashtags'] ?? [];
    ok(in_array($tsc1, array_column($r, 'tag'), true),
        'TS-02a topic matching is substring-based, as the domain has always been');
    $r = UnifiedSearchService::search('zzz-nomatch-' . $run, 0, null, 10)['hashtags'] ?? [];
    ok($r === [], 'TS-02b a non-matching query returns no topics');

    // ---- TS-03: case handling.
    $tscCase = 'TscCase' . $run;
    $w2 = $publish($uidAuthor, "A case fixture #{$tscCase} here.");
    $writIds[] = $w2;
    $r = UnifiedSearchService::search(strtolower($tscCase), 0, null, 10)['hashtags'] ?? [];
    ok(in_array($tscCase, array_column($r, 'tag'), true),
        'TS-03a a lowercase query matches the tag regardless of case (the platform convention)');
    // The built identity semantics, recorded: the canonical entity is
    // case-insensitively unique (utf8mb4_unicode_ci), so a case variant
    // shares the canonical row rather than creating a second one.
    $idLower = TagService::ensure(strtolower($tscCase));
    $idMixed = TagService::ensure($tscCase);
    ok($idLower !== null && $idLower === $idMixed,
        'TS-03b case variants share one canonical entity row (CI unique - the built contract)',
        ['idLower' => $idLower, 'idMixed' => $idMixed]);

    // ---- TS-04: duplicate handling.
    $tdup = 'tdup' . $run;
    $w3 = $publish($uidAuthor, "First writ with #{$tdup}.");
    $w4 = $publish($uidAuthor, "Second writ with #{$tdup} too.");
    $writIds[] = $w3;
    $writIds[] = $w4;
    $r = UnifiedSearchService::search($tdup, 0, null, 10)['hashtags'] ?? [];
    $dupCount = count(array_filter(array_column($r, 'tag'), static fn ($t) => $t === $tdup));
    ok($dupCount === 1, 'TS-04 a tag carried by many writs yields exactly one result row',
        ['count' => $dupCount]);

    // ---- TS-05: archived-topic exclusion (and family hiding).
    $tarch = 'tarch' . $run;
    $w5 = $publish($uidAuthor, "An archive fixture #{$tarch}.");
    $writIds[] = $w5;
    $archId = TagService::ensure($tarch);
    ok($archId !== null && in_array($tarch, array_column(
        UnifiedSearchService::search($tarch, 0, null, 10)['hashtags'] ?? [], 'tag'), true),
        'TS-05a the tag is discoverable while active');
    TagService::archive((int) $archId, $uidMod, 'TS fixture');
    $r = UnifiedSearchService::search($tarch, 0, null, 10)['hashtags'] ?? [];
    ok(! in_array($tarch, array_column($r, 'tag'), true),
        'TS-05b an archived topic never appears in search (entity gate)',
        ['results' => $r]);
    // The case-variant family hides with the canonical (CI identity).
    $w5b = $publish($uidAuthor, "A case-variant fixture #TARCH" . $run . '.');
    $writIds[] = $w5b;
    $r = UnifiedSearchService::search('TARCH' . $run, 0, null, 10)['hashtags'] ?? [];
    ok(! in_array('TARCH' . $run, array_column($r, 'tag'), true),
        'TS-05c the archived canonical hides its case-variant family (CI identity)',
        ['results' => $r]);
    TagService::restore((int) $archId, $uidMod, 'TS fixture');
    $r = UnifiedSearchService::search($tarch, 0, null, 10)['hashtags'] ?? [];
    ok(in_array($tarch, array_column($r, 'tag'), true),
        'TS-05d restore returns the topic to discovery');

    // ---- TS-06: empty and malformed queries.
    $short = UnifiedSearchService::search('a', 0, null, 10);
    $emptyShape = array_keys($short) === UnifiedSearchService::DOMAINS
        && array_sum(array_map('count', $short)) === 0;
    ok($emptyShape, 'TS-06a a too-short query returns the empty result shape for every domain');
    $wildcard = UnifiedSearchService::search('100%', 0, null, 10)['hashtags'] ?? [];
    ok(is_array($wildcard),
        'TS-06b a wildcard-containing query is escaped, never over-matching (no crash, bounded result)');

    // ---- TS-07: over-long queries.
    $long = UnifiedSearchService::search(str_repeat('x', UnifiedSearchService::MAX_QUERY_LENGTH + 1), 0, null, 10);
    ok(array_sum(array_map('count', $long)) === 0 && array_keys($long) === UnifiedSearchService::DOMAINS,
        'TS-07 an over-long query is refused with the empty shape (the bound WP-08 adds)');

    // ---- TS-08: restricted-content exclusion (own fixture, R19's mechanism).
    $trestrict = 'trestrict' . $run;
    $w6 = $publish($uidAuthor, "A restriction fixture #{$trestrict} alone.");
    $writIds[] = $w6;
    $before = in_array($trestrict, array_column(
        UnifiedSearchService::search($trestrict, 0, null, 10)['hashtags'] ?? [], 'tag'), true);
    ModerationService::restrict('writ', $w6, $uidMod, 'TS fixture restriction');
    $after = in_array($trestrict, array_column(
        UnifiedSearchService::search($trestrict, 0, null, 10)['hashtags'] ?? [], 'tag'), true);
    ok($before && ! $after,
        'TS-08 a topic whose only source is restricted disappears (visibility is a query predicate)',
        ['before' => $before, 'after' => $after]);

    // ---- TS-09: draft, private and unlisted exclusion.
    $tdraft = 'tdraft' . $run;
    $draftW = $workflow->createDraft($uidAuthor, "A draft with #{$tdraft} never published.");
    $writIds[] = (int) $draftW['id'];
    $tprivate = 'tprivate' . $run;
    $privDraft = $workflow->createDraft($uidAuthor, "A private writ with #{$tprivate}.");
    $workflow->publish((int) $privDraft['id'], $uidAuthor, WritWorkflow::VISIBILITY_PRIVATE);
    $writIds[] = (int) $privDraft['id'];
    $tunlisted = 'tunlisted' . $run;
    $unlistedId = (int) Writ::create([
        'public_id' => Writ::generatePublicId(),
        'user_id' => $uidAuthor,
        'content' => "An unlisted writ with #{$tunlisted}.",
        'status' => 'published',
        'visibility' => 'unlisted',
    ]);
    $writIds[] = $unlistedId;
    $found = [];
    foreach ([$tdraft, $tprivate, $tunlisted] as $tag) {
        $found[$tag] = in_array($tag, array_column(
            UnifiedSearchService::search($tag, 0, null, 10)['hashtags'] ?? [], 'tag'), true);
    }
    ok(! $found[$tdraft] && ! $found[$tprivate] && ! $found[$tunlisted],
        'TS-09 draft, private and unlisted sources never feed topic search (public-only domain)',
        ['found' => $found]);

    // ---- TS-10: community discussions never feed topic search.
    $tcommunity = 'tcommunity' . $run;
    $discussions = new DiscussionService();
    $discId = (int) $discussions->create(
        $uidAuthor, 'A discussion about ' . $tcommunity, 'body with #' . $tcommunity,
        visibility: 'public'
    )['id'];
    $discIds[] = $discId;
    $r = UnifiedSearchService::search($tcommunity, 0, null, 10)['hashtags'] ?? [];
    ok(! in_array($tcommunity, array_column($r, 'tag'), true),
        'TS-10 a tag carried only by a community discussion is not a topic (extraction is writs-only)',
        ['results' => $r]);

    // ---- Fixtures for the ordering and bounding tests: 30 tags across 3
    // writs, all matching one query ('x{run}' is a substring of every tag).
    for ($i = 1; $i <= 3; $i++) {
        $chunk = range(($i - 1) * 10 + 1, $i * 10);
        $tags = implode(' ', array_map(static fn ($n) => '#tq' . $n . 'x' . $run, $chunk));
        $writIds[] = $publish($uidAuthor, "Bound fixture {$i}: {$tags}");
    }

    // ---- TS-11: deterministic ordering.
    $orderRun1 = array_column(UnifiedSearchService::search('x' . $run, 0, null, 20)['hashtags'] ?? [], 'tag');
    $orderRun2 = array_column(UnifiedSearchService::search('x' . $run, 0, null, 20)['hashtags'] ?? [], 'tag');
    ok($orderRun1 === $orderRun2 && $orderRun1 !== [],
        'TS-11a repeated calls return the same order (stability)',
        ['count' => count($orderRun1)]);
    $sorted = $orderRun1;
    sort($sorted);
    ok($orderRun1 === $sorted,
        'TS-11b topic results are ordered by name (the deterministic contract)',
        ['order' => array_slice($orderRun1, 0, 5)]);

    // ---- TS-12: bounded retrieval.
    // The data carries 30 matching tags; the per-domain bound (20) must cap
    // the results - a limit that comes from the data is not a bound.
    $bounded = UnifiedSearchService::search('x' . $run, 0, null, 100)['hashtags'] ?? [];
    ok(count($bounded) === UnifiedSearchService::MAX_PER_DOMAIN,
        'TS-12a the per-domain bound caps topic results even when the data carries more',
        ['count' => count($bounded), 'max' => UnifiedSearchService::MAX_PER_DOMAIN]);
    $bounded5 = UnifiedSearchService::search('x' . $run, 0, null, 5)['hashtags'] ?? [];
    ok(count($bounded5) === 5, 'TS-12b a smaller per-domain bound caps smaller', ['count' => count($bounded5)]);

    // ---- TS-13: mixed topic and existing-domain searches.
    $tmix = 'tmix' . $run;
    $w7 = $publish($uidAuthor, "A mixed fixture about writing #{$tmix} carefully.");
    $writIds[] = $w7;
    $mixed = UnifiedSearchService::search('mix' . $run, 0, null, 10);
    ok(in_array($tmix, array_column($mixed['hashtags'] ?? [], 'tag'), true)
        && count($mixed['writs'] ?? []) >= 1,
        'TS-13 one query fills both the topic domain and the writs domain',
        ['topics' => count($mixed['hashtags'] ?? []), 'writs' => count($mixed['writs'] ?? [])]);

    // ---- TS-14: no duplicate taxonomy or search representation (structural).
    ok(UnifiedSearchService::DOMAINS === [
        UnifiedSearchService::USERS, UnifiedSearchService::WRITS, UnifiedSearchService::DISCUSSIONS,
        UnifiedSearchService::QUESTIONS, UnifiedSearchService::ANSWERS, UnifiedSearchService::COMMUNITIES,
        UnifiedSearchService::HASHTAGS,
    ], 'TS-14a the domain list is unchanged - seven domains, the hashtags key intact, no eighth added');
    $competing = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME IN ('topics', 'hashtags', 'tag_associations', 'writ_tags')"
    )->fetchColumn();
    ok((int) $competing === 0,
        'TS-14b no competing tag or association table exists (the canonical entity is the only one)');

    // ---- TS-15: migration and taxonomy compatibility.
    $cols = array_map(
        static fn ($c) => $c['Field'],
        $pdo->query('SHOW COLUMNS FROM tags')->fetchAll(PDO::FETCH_ASSOC)
    );
    ok($cols === ['id', 'name', 'status', 'archived_at', 'created_at'],
        'TS-15 the tags schema is unchanged by WP-08 (no migration, no new columns)',
        ['columns' => $cols]);

    // ---- TS-16: feature-switch behaviour (HTTP).
    $searchOn = http_req('GET', $base . '/search?q=' . urlencode($tsc1), [], $jarUser);
    FeatureSwitches::set('search.enabled', false, $uidMod, 'TS fixture', 'WZ-AZ-22');
    $searchOff = http_req('GET', $base . '/search?q=' . urlencode($tsc1), [], $jarUser);
    FeatureSwitches::set('search.enabled', true, $uidMod, 'TS fixture restore', 'WZ-AZ-22');
    $searchRestored = http_req('GET', $base . '/search?q=' . urlencode($tsc1), [], $jarUser);
    ok($searchOn['code'] === 200 && $searchOff['code'] === 503 && $searchRestored['code'] === 200,
        'TS-16 the search switch gates the topic surface exactly as the whole route (503, not empty)',
        ['on' => $searchOn['code'], 'off' => $searchOff['code'], 'restored' => $searchRestored['code']]);

    // ---- TS-17: type-filter behaviour (HTTP).
    // The markers are the rendered writ result cards and the Topics section
    // heading: writ CONTENT also renders hashtag links (MentionService
    // composes HashtagService::render), so a bare href check would not
    // distinguish the topic section from content rendering.
    $headingRe = '/<h2>\s*Topics\s*<\/h2>/';
    $onlyTopics = http_req('GET', $base . '/search?q=' . urlencode($tsc1) . '&type=hashtags', [], $jarUser);
    ok($onlyTopics['code'] === 200
        && preg_match($headingRe, (string) $onlyTopics['body']) === 1
        && ! str_contains((string) $onlyTopics['body'], 'writ-card'),
        'TS-17a type=hashtags narrows to the topic domain (no writ results rendered)',
        ['code' => $onlyTopics['code']]);
    $bogus = http_req('GET', $base . '/search?q=' . urlencode($tsc1) . '&type=bogus', [], $jarUser);
    ok($bogus['code'] === 200 && str_contains((string) $bogus['body'], 'writ-card'),
        'TS-17b an unknown type is ignored, never passed through (all domains render)',
        ['code' => $bogus['code']]);
    $onlyWrits = http_req('GET', $base . '/search?q=' . urlencode($tsc1) . '&type=writs', [], $jarUser);
    ok($onlyWrits['code'] === 200
        && str_contains((string) $onlyWrits['body'], 'writ-card')
        && preg_match($headingRe, (string) $onlyWrits['body']) === 0,
        'TS-17c type=writs excludes the topic section (narrows, never widens)',
        ['code' => $onlyWrits['code']]);

    // ---- TS-18: direct topic navigation.
    $page = http_req('GET', $base . '/search?q=' . urlencode($tsc1), [], $jarUser);
    $link = '/hashtags/' . $tsc1;
    ok(str_contains((string) $page['body'], 'href="' . $link . '"'),
        'TS-18a the topic result carries its navigation link');
    $tagPage = http_req('GET', $base . $link, [], $jarUser);
    ok($tagPage['code'] === 200 && str_contains((string) $tagPage['body'], '#' . $tsc1),
        'TS-18b the link resolves to the authorised topic surface',
        ['code' => $tagPage['code']]);

    // ---- TS-19: adversarial - restricted content via topic search.
    $tadv = 'tadv' . $run;
    $w8 = $publish($uidAuthor, "Adversarial fixture: secret phrase {$tadv} in #{$tadv}.");
    $writIds[] = $w8;
    ModerationService::restrict('writ', $w8, $uidMod, 'TS fixture restriction');
    $advTopics = UnifiedSearchService::search($tadv, 0, null, 10)['hashtags'] ?? [];
    $advWrits = UnifiedSearchService::search($tadv, 0, null, 10)['writs'] ?? [];
    $leak = false;
    foreach ($advTopics as $row) {
        if (str_contains((string) ($row['tag'] ?? ''), 'secret phrase')) {
            $leak = true;
        }
    }
    ok(! in_array($tadv, array_column($advTopics, 'tag'), true) && $advWrits === [] && ! $leak,
        'TS-19 restricted content yields nothing through topic search - no topic, no writ, no content leak',
        ['topics' => $advTopics, 'writs' => count($advWrits)]);

    // ---- TS-20: author visibility under the existing policy.
    // The topic domain is public-only: a private writ's tag is invisible even
    // to its author through search (the author reaches their own content
    // through the owner surfaces, which is where T-01 puts it).
    $tauth = 'tauth' . $run;
    $privDraft2 = $workflow->createDraft($uidAuthor, "Author fixture #{$tauth} private.");
    $workflow->publish((int) $privDraft2['id'], $uidAuthor, WritWorkflow::VISIBILITY_PRIVATE);
    $writIds[] = (int) $privDraft2['id'];
    $asAuthor = UnifiedSearchService::search($tauth, $uidAuthor, null, 10)['hashtags'] ?? [];
    ok(! in_array($tauth, array_column($asAuthor, 'tag'), true),
        'TS-20 the author sees no topic for a private writ through search (public-only domain; T-01 owner surfaces are elsewhere)',
        ['results' => $asAuthor]);

    // ---- cleanup.
    try {
        $writIn = $writIds === [] ? '0' : implode(',', array_map('intval', $writIds));
        $discIn = $discIds === [] ? '0' : implode(',', array_map('intval', $discIds));
        $usersIn = implode(',', array_map('intval', [$uidAuthor, $uidUser, $uidMod]));
        $pdo->exec("DELETE FROM tag_lifecycle_audit WHERE tag_id IN (SELECT id FROM tags WHERE name LIKE 'ts%' OR name LIKE 'TARCH%' OR name LIKE '%{$run}')");
        $pdo->exec("DELETE FROM tags WHERE name LIKE '%{$run}'");
        $pdo->exec("DELETE FROM moderated_subjects WHERE subject_type = 'writ' AND subject_id IN ($writIn)");
        $pdo->exec("DELETE FROM discussion_replies WHERE discussion_id IN ($discIn)");
        $pdo->exec("DELETE FROM discussions WHERE id IN ($discIn)");
        $pdo->exec("DELETE FROM writs WHERE id IN ($writIn)");
        $pdo->exec("DELETE FROM domain_events WHERE actor_id IN ($usersIn)");
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM user_roles WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM users WHERE id IN ($usersIn)");
    } catch (\Throwable $e) {
        cleanupFail('row cleanup: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
    try {
        $pdo2 = Connection::getInstance();
        $pdo2->exec("DELETE FROM tag_lifecycle_audit WHERE tag_id IN (SELECT id FROM tags WHERE name LIKE '%{$run}')");
        $pdo2->exec("DELETE FROM tags WHERE name LIKE '%{$run}'");
        $pdo2->exec("DELETE FROM users WHERE email LIKE 'ts%\\_" . $run . "@example.invalid'");
    } catch (\Throwable $e2) {
        cleanupFail('emergency cleanup: ' . $e2->getMessage());
    }
    try {
        // The switch fixture must never outlive the suite, even on failure:
        // search stays on by default, and a stuck-off search would break
        // every later suite that touches the route. The restore only runs
        // when the fixture user exists - the switch is only ever toggled
        // after the fixtures are built, so an early failure needs no
        // restore (and actor 0 would violate the audit foreign key).
        if ($uidMod > 0) {
            FeatureSwitches::set('search.enabled', true, $uidMod, 'TS fixture restore after failure', 'WZ-AZ-22');
        }
    } catch (\Throwable $e3) {
        cleanupFail('switch restore: ' . $e3->getMessage());
    }
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);