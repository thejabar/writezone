<?php

declare(strict_types=1);

/**
 * WZ-AZ-28 / batch 5: the knowledge + intelligence journey suite (BT5-10),
 * covering the batch's acceptance journeys end to end:
 *
 *   KI-01  production derivation (BT5-01, cluster 13): shared-topic edges
 *          derive from the writ.published event through the consumer (not a
 *          direct call); idempotent under re-queue; the knowledge_graph.derive
 *          gate is a no-op when off and derives when on (the K19 pattern
 *          through the consumer); derivation writes edges, never content; the
 *          event payload carries identifiers, never content.
 *   KI-02  2-hop navigation (BT5-02): the related surface renders the hop
 *          structure and carries the per-item next-hop entry; the graph is
 *          traversable hop by hop; hidden origins 404 (R18); restricted
 *          content drops out (R15); the capability gate fails closed (503);
 *          traversal is bounded (depth clamp + result bound).
 *   KI-03  deliberate resolutions (BT5-04/BT5-05): the 13 stub files and the
 *          12 dead-stack files are gone with zero references; the live feed
 *          chain still renders; the governance document exists.
 *   KI-04  lab authentication (BT5-06, F7): the Intelligence Studio is
 *          authenticated; anonymous access is refused.
 *   KI-05  queue resolution (BT5-07, D-013): config/queue.php carries the
 *          recorded decision; the decision is in the log.
 *   KI-06  consumer behaviour + adversarial: the derivation consumer is
 *          mapped; closed-account content follows the content rules (a
 *          closed author's published public writ derives like anyone's);
 *          duplicate consumption is safe; excessive traversal is bounded.
 *
 * The invariants under test: derivation writes edges, never content; a graph
 * relationship never grants access (the related surface composes the T-01
 * policy); the derive gate is truthful; closed-account state does not change
 * content visibility rules.
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Events\EventDispatcher;
use App\Services\DomainEvents;
use App\Services\EventConsumers;
use App\Services\FeatureSwitches;
use App\Services\KnowledgeGraphService;
use App\Services\ModerationService;
use App\Services\NotificationDispatcher;
use App\Services\Subjects;
use App\Services\WritWorkflow;
use Core\Database\Connection;
use App\Models\User;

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
$port = 18136;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$cmd = [PHP_BINARY, '-S', "{$host}:{$port}", '-t', $docroot, $docroot . DIRECTORY_SEPARATOR . 'index.php'];

$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'ki-server-err.log';
@unlink($serverErrLog);
$proc = proc_open($cmd, [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'ki-server-out.log', 'a'],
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
foreach (['author', 'anon'] as $role) {
    $jars[$role] = tempnam(sys_get_temp_dir(), "ki_{$role}_");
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
ok($ready, 'the knowledge/intelligence server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

$pdo = Connection::getInstance();
$uids = [];
$writIds = [];   // label => id
$publicIds = []; // label => public_id
$moderatedIds = [];

try {
    $pw = 'KnowPass1!';
    $mkUser = static function (string $tag) use ($run, $pw): int {
        return (int) User::create([
            'username' => "ki{$tag}_" . $run, 'handle' => "ki{$tag}" . $run,
            'email' => "ki{$tag}_{$run}@example.invalid", 'password' => password_hash($pw, PASSWORD_BCRYPT),
        ]);
    };
    $uids['author'] = $mkUser('author');
    $uids['closed'] = $mkUser('closed');

    // The author signs in (the lab-auth assertions need an authenticated jar;
    // the related surface is public).
    clearRateLimit($rlDir);
    $loginForm = http_req('GET', $base . '/login', [], $jars['author']);
    $login = http_req('POST', $base . '/login', [
        '_token' => (string) extract_csrf((string) $loginForm['body']),
        'email' => "kiauthor_{$run}@example.invalid",
        'password' => $pw,
    ], $jars['author']);
    ok(in_array($login['code'], [302, 303], true), 'the author signs in');

    // Preconditions, stated explicitly: this suite's derivation and related-
    // surface assertions assume the registered defaults (both switches on).
    // Setting them here - rather than inheriting whatever state the database
    // happens to hold - means a pre-existing orphaned state from another
    // suite cannot make these assertions lie in either direction.
    FeatureSwitches::set('knowledge_graph.derive', true, $uids['author'], 'WZ-AZ-28 KI precondition', 'WZ-AZ-28');
    FeatureSwitches::set('knowledge_graph.enabled', true, $uids['author'], 'WZ-AZ-28 KI precondition', 'WZ-AZ-28');

    $workflow = new WritWorkflow(new EventDispatcher());
    $pub = static function (int $authorId, string $content) use ($workflow): array {
        $draft = $workflow->createDraft($authorId, $content);
        $id = (int) $draft['id'];
        $res = $workflow->publish($id, $authorId, WritWorkflow::VISIBILITY_PUBLIC);
        return ['id' => $id, 'public_id' => (string) $res['public_id']];
    };

    // The fixture graph: A -[ab]- B -[bc]- C (a genuine two-hop chain),
    // D (private, for the hidden-origin 404), E (public, later restricted),
    // F (closed author) -[z1]- G (author) for the closed-account content rule.
    $a = $pub($uids['author'], "KI origin {$run} #ki{$run}ab");
    $b = $pub($uids['author'], "KI middle {$run} #ki{$run}ab #ki{$run}bc");
    $c = $pub($uids['author'], "KI far {$run} #ki{$run}bc");
    $dDraft = $workflow->createDraft($uids['author'], "KI private {$run} #ki{$run}ab");
    $dRes = $workflow->publish((int) $dDraft['id'], $uids['author'], WritWorkflow::VISIBILITY_PRIVATE);
    $d = ['id' => (int) $dDraft['id'], 'public_id' => (string) $dRes['public_id']];
    $e = $pub($uids['author'], "KI restricted {$run}");
    $f = $pub($uids['closed'], "KI closed {$run} #ki{$run}z1");
    $g = $pub($uids['author'], "KI closed peer {$run} #ki{$run}z1");
    foreach (['a' => $a, 'b' => $b, 'c' => $c, 'd' => $d, 'e' => $e, 'f' => $f, 'g' => $g] as $label => $row) {
        $writIds[$label] = $row['id'];
        $publicIds[$label] = $row['public_id'];
    }

    // The closed account closes AFTER its content is published: D-008 preserves
    // the content, and the content rules (not the account state) govern
    // intelligence processing.
    \App\Services\AccountService::closeAccount($uids['closed'], $pw);

    // ---- KI-01: production derivation (BT5-01, cluster 13).
    ok(EventConsumers::consumersFor(DomainEvents::WRIT_PUBLISHED) === ['notification', 'follower-notification', 'derivation'],
        'KI-01a the derivation consumer is mapped on writ.published (the second recorded expansion, BT5-01)');

    NotificationDispatcher::run(500);

    ok(KnowledgeGraphService::exists(Subjects::WRIT, $writIds['a'], Subjects::WRIT, $writIds['b'], KnowledgeGraphService::SHARED_HASHTAG)
        && KnowledgeGraphService::exists(Subjects::WRIT, $writIds['b'], Subjects::WRIT, $writIds['c'], KnowledgeGraphService::SHARED_HASHTAG),
        'KI-01b shared-topic edges derive from the production event through the consumer (A-B, B-C)',
        ['a' => $writIds['a'], 'b' => $writIds['b'], 'c' => $writIds['c']]);
    ok(KnowledgeGraphService::exists(Subjects::WRIT, $writIds['f'], Subjects::WRIT, $writIds['g'], KnowledgeGraphService::SHARED_HASHTAG),
        'KI-01c a closed account\'s published public content derives under the content rules (F-G)',
        ['f' => $writIds['f'], 'g' => $writIds['g']]);
    ok(! KnowledgeGraphService::exists(Subjects::WRIT, $writIds['a'], Subjects::WRIT, $writIds['c'], KnowledgeGraphService::SHARED_HASHTAG),
        'KI-01d non-co-tagged writs do not derive (A-C share no tag)');

    // Idempotence: re-queue the A publication; the edge must not duplicate.
    $pdo->prepare("UPDATE domain_events SET status = 'pending' WHERE dedupe_key = :k")
        ->execute([':k' => 'writ.published:' . $writIds['a']]);
    $before = KnowledgeGraphService::counts(Subjects::WRIT, $writIds['a'])[KnowledgeGraphService::SHARED_HASHTAG] ?? 0;
    NotificationDispatcher::run(500);
    $after = KnowledgeGraphService::counts(Subjects::WRIT, $writIds['a'])[KnowledgeGraphService::SHARED_HASHTAG] ?? 0;
    ok($before === $after && $after >= 1,
        'KI-01e re-consuming the event is idempotent (no duplicate edges)',
        ['before' => $before, 'after' => $after]);

    // The gate is truthful through the consumer: off is a no-op, on derives.
    FeatureSwitches::set('knowledge_graph.derive', false, $uids['author'], 'WZ-AZ-28 KI gate test', 'WZ-AZ-28');
    $h = $pub($uids['author'], "KI gate off {$run} #ki{$run}gh");
    $iGate = $pub($uids['author'], "KI gate peer {$run} #ki{$run}gh");
    $writIds['h'] = $h['id'];
    $writIds['i'] = $iGate['id'];
    NotificationDispatcher::run(500);
    $gateOff = KnowledgeGraphService::exists(Subjects::WRIT, $h['id'], Subjects::WRIT, $iGate['id'], KnowledgeGraphService::SHARED_HASHTAG);
    FeatureSwitches::set('knowledge_graph.derive', true, $uids['author'], 'WZ-AZ-28 KI gate restore', 'WZ-AZ-28');
    $pdo->prepare("UPDATE domain_events SET status = 'pending' WHERE dedupe_key = :k")
        ->execute([':k' => 'writ.published:' . $h['id']]);
    NotificationDispatcher::run(500);
    $gateOn = KnowledgeGraphService::exists(Subjects::WRIT, $h['id'], Subjects::WRIT, $iGate['id'], KnowledgeGraphService::SHARED_HASHTAG);
    ok(! $gateOff && $gateOn,
        'KI-01f the derive gate is truthful through the consumer: off is a no-op, on derives (the K19 pattern)',
        ['off' => $gateOff, 'on' => $gateOn]);

    // Derivation writes edges, never content; the payload carries identifiers.
    $writRow = $pdo->prepare('SELECT content FROM writs WHERE id = :w');
    $writRow->execute([':w' => $writIds['a']]);
    ok(str_contains((string) $writRow->fetchColumn(), "KI origin {$run}"),
        'KI-01g derivation did not alter the content (edges only)');
    $payloadStmt = $pdo->prepare('SELECT payload FROM domain_events WHERE dedupe_key = :k');
    $payloadStmt->execute([':k' => 'writ.published:' . $writIds['a']]);
    $payload = json_decode((string) $payloadStmt->fetchColumn(), true) ?: [];
    ok(isset($payload['writ_id'], $payload['author_id']) && ! isset($payload['content']),
        'KI-01h the event payload carries identifiers, never content (payload minimisation)',
        ['keys' => array_keys($payload)]);

    // The content gate: a private publication is not processed by
    // intelligence merely because the bus can retrieve it (D shares the
    // fixture tag with A and B, yet derives nothing while private).
    ok(! KnowledgeGraphService::exists(Subjects::WRIT, $writIds['d'], Subjects::WRIT, $writIds['a'], KnowledgeGraphService::SHARED_HASHTAG)
        && ! KnowledgeGraphService::exists(Subjects::WRIT, $writIds['d'], Subjects::WRIT, $writIds['b'], KnowledgeGraphService::SHARED_HASHTAG),
        'KI-01i a private publication is not processed by derivation (the consumer content gate; private/unlisted/restricted stay out)');

    // ---- KI-02: 2-hop navigation (BT5-02).
    $aRelated = http_req('GET', $base . '/writs/' . $publicIds['a'] . '/related', [], $jars['anon']);
    ok($aRelated['code'] === 200
        && str_contains((string) $aRelated['body'], 'First hop')
        && str_contains((string) $aRelated['body'], 'Second hop')
        && str_contains((string) $aRelated['body'], '/writs/' . $publicIds['b'] . '/related'),
        'KI-02a the related surface renders the hop structure and the per-item next-hop entry',
        ['code' => $aRelated['code']]);

    // The graph is traversable hop by hop: A's page reaches B (hop 1) and C
    // (hop 2); B's own page reaches A and C directly.
    $bRelated = http_req('GET', $base . '/writs/' . $publicIds['b'] . '/related', [], $jars['anon']);
    $cRelated = http_req('GET', $base . '/writs/' . $publicIds['c'] . '/related', [], $jars['anon']);
    ok($bRelated['code'] === 200 && str_contains((string) $bRelated['body'], '/writs/' . $publicIds['a'] . '/related')
        && str_contains((string) $bRelated['body'], '/writs/' . $publicIds['c'] . '/related')
        && $cRelated['code'] === 200 && str_contains((string) $cRelated['body'], '/writs/' . $publicIds['b'] . '/related'),
        'KI-02b the chain is navigable in both directions (A->B->C and C->B->A)');

    // Hidden origins 404 (R18): the private writ and the restricted writ.
    $privateRelated = http_req('GET', $base . '/writs/' . $publicIds['d'] . '/related', [], $jars['anon']);
    ok($privateRelated['code'] === 404, 'KI-02c a hidden origin is a 404 (the R18 pattern; private writ)',
        ['code' => $privateRelated['code']]);
    ModerationService::restrict('writ', $writIds['e'], $uids['author'], 'KI fixture restriction');
    $restrictedRelated = http_req('GET', $base . '/writs/' . $publicIds['e'] . '/related', [], $jars['anon']);
    ok($restrictedRelated['code'] === 404, 'KI-02d a restricted origin is hidden from everyone (R18 composed with T-01)',
        ['code' => $restrictedRelated['code']]);
    $moderatedIds[] = $writIds['e'];

    // Restricted content drops out of the related surface (R15): restrict B,
    // it leaves A's page; restoration returns it.
    ModerationService::restrict('writ', $writIds['b'], $uids['author'], 'KI fixture R15 restriction');
    $aAfterRestrict = http_req('GET', $base . '/writs/' . $publicIds['a'] . '/related', [], $jars['anon']);
    $moderatedIds[] = $writIds['b'];
    ModerationService::restore('writ', $writIds['b'], $uids['author'], 'KI fixture R15 restoration');
    $aAfterRestore = http_req('GET', $base . '/writs/' . $publicIds['a'] . '/related', [], $jars['anon']);
    ok(! str_contains((string) $aAfterRestrict['body'], '/writs/' . $publicIds['b'] . '/related')
        && str_contains((string) $aAfterRestore['body'], '/writs/' . $publicIds['b'] . '/related'),
        'KI-02e restricted content drops out of the related surface and returns on restoration (R15)');

    // The capability gate fails closed (503, not an empty panel).
    FeatureSwitches::set('knowledge_graph.enabled', false, $uids['author'], 'WZ-AZ-28 KI gate test', 'WZ-AZ-28');
    $gateOffRelated = http_req('GET', $base . '/writs/' . $publicIds['a'] . '/related', [], $jars['anon']);
    FeatureSwitches::set('knowledge_graph.enabled', true, $uids['author'], 'WZ-AZ-28 KI gate restore', 'WZ-AZ-28');
    ok($gateOffRelated['code'] === 503, 'KI-02f the capability gate fails closed (503, R18)',
        ['code' => $gateOffRelated['code']]);

    // Traversal is bounded: depth clamps at MAX_DEPTH; the content limit binds.
    $deep = KnowledgeGraphService::related(Subjects::WRIT, $writIds['a'], 99, 999);
    $maxSeen = 0;
    foreach ($deep as $entry) {
        $maxSeen = max($maxSeen, (int) $entry['distance']);
    }
    ok($maxSeen <= KnowledgeGraphService::MAX_DEPTH,
        'KI-02g traversal depth clamps at MAX_DEPTH (excessive traversal is bounded)',
        ['max_distance' => $maxSeen]);
    $contentBounded = KnowledgeGraphService::relatedContent(Subjects::WRIT, $writIds['a'], 2, 999);
    ok(count($contentBounded) <= 50, 'KI-02h the related-content retrieval is bounded (limit <= 50)',
        ['count' => count($contentBounded)]);

    // ---- KI-03: deliberate resolutions (BT5-04/BT5-05).
    $stubs = [
        'app/Intelligence/Analysis/AcademicAnalyzer.php', 'app/Intelligence/Analysis/AcademicReport.php',
        'app/Intelligence/Analysis/ArgumentAnalyzer.php', 'app/Intelligence/Analysis/ArgumentReport.php',
        'app/Intelligence/Analysis/HumanizationAnalyzer.php', 'app/Intelligence/Analysis/HumanizationReport.php',
        'app/Intelligence/Analysis/SeoAnalyzer.php', 'app/Intelligence/Analysis/SeoReport.php',
        'app/Intelligence/Analysis/StyleAnalyzer.php', 'app/Intelligence/Analysis/StyleReport.php',
        'app/Intelligence/Analysis/ToneAnalyzer.php', 'app/Intelligence/Analysis/ToneReport.php',
        'app/Intelligence/Signals/QualitySignal.php',
        'app/Engines/Feed/DiscoveryEngine.php', 'app/Engines/Feed/DiversityEngine.php',
        'app/Engines/Feed/FreshnessEngine.php', 'app/Engines/Feed/QualityEngine.php',
        'app/Engines/Feed/RankingEngine.php', 'app/Engines/Feed/RelationshipEngine.php',
        'app/Engines/Support/Pipeline.php', 'app/Engines/Support/Score.php', 'app/Engines/Support/Weight.php',
        'app/Pipeline/Stage.php', 'app/Pipeline/CollectionPipeline.php', 'app/Feed/FeedContext.php',
    ];
    $present = array_values(array_filter($stubs, static fn (string $f): bool => file_exists($root . '/' . $f)));
    ok($present === [], 'KI-03a the 13 stub files and the 12 dead-stack files are gone (deliberate resolutions)',
        ['present' => $present]);

    // The dead-stack FQNs must not appear anywhere in app/ (recursive). The
    // live names QualityEngine/RankingEngine survive in their live
    // namespaces; only the dead App\Engines\Feed\* FQNs and the orphaned
    // support/pipeline/feed-context references are dead.
    $deadFragments = [
        'Engines\\Feed\\DiscoveryEngine', 'Engines\\Feed\\DiversityEngine',
        'Engines\\Feed\\FreshnessEngine', 'Engines\\Feed\\QualityEngine',
        'Engines\\Feed\\RankingEngine', 'Engines\\Feed\\RelationshipEngine',
        'Engines\\Support', 'Pipeline\\Stage', 'Pipeline\\CollectionPipeline',
        'Feed\\FeedContext',
    ];
    $refs = 0;
    $refDetails = [];
    $rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS));
    foreach ($rii as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $content = (string) file_get_contents($file->getPathname());
        foreach ($deadFragments as $frag) {
            if (str_contains($content, $frag)) {
                $refs++;
                $refDetails[] = str_replace($root . DIRECTORY_SEPARATOR, '', $file->getPathname()) . " [$frag]";
            }
        }
    }
    ok($refs === 0, 'KI-03b no reference to the dead-stack FQNs remains in app/ (recursive scan)',
        ['refs' => $refDetails]);

    $home = http_req('GET', $base . '/', [], $jars['anon']);
    ok($home['code'] === 200, 'KI-03c the live feed chain still renders (the home page through FeedEngine)',
        ['code' => $home['code']]);
    ok(file_exists($root . '/docs/Intelligence/GOVERNANCE.md')
        && filesize($root . '/docs/Intelligence/GOVERNANCE.md') > 1000,
        'KI-03d the intelligence governance document exists (safety before capability)');

    // ---- KI-04: lab authentication (BT5-06, F7).
    $anonLab = http_req('GET', $base . '/lab', [], $jars['anon']);
    ok($anonLab['code'] === 401, 'KI-04a the Intelligence Studio refuses anonymous access (F7 closed)',
        ['code' => $anonLab['code']]);
    $authLab = http_req('GET', $base . '/lab', [], $jars['author']);
    ok($authLab['code'] === 200, 'KI-04b the authenticated user reaches the Studio',
        ['code' => $authLab['code']]);
    $anonAnalyze = http_req('POST', $base . '/lab/analyze', ['content' => 'hello'], $jars['anon']);
    ok($anonAnalyze['code'] === 401, 'KI-04c the anonymous analyze endpoint is refused',
        ['code' => $anonAnalyze['code']]);

    // ---- KI-05: queue resolution (BT5-07, D-013).
    $queueConfig = require $root . '/config/queue.php';
    ok(is_array($queueConfig) && ($queueConfig['driver'] ?? '') === 'durable-event-store'
        && ($queueConfig['scheduler'] ?? '') === 'none'
        && is_array($queueConfig['runner'] ?? null),
        'KI-05a config/queue.php carries the recorded decision (the durable event store IS the work queue)',
        ['config' => $queueConfig]);
    ok(str_contains((string) file_get_contents($root . '/docs/DECISIONS.md'), 'D-013'),
        'KI-05b the queue/runner decision is recorded (D-013)');
    ok(str_contains((string) file_get_contents($root . '/docs/DECISIONS.md'), 'D-012'),
        'KI-05c the dead-engine-stack decision is recorded (D-012)');

    // ---- KI-06: consumer behaviour + adversarial (bounded above).
    // Duplicate consumption safety was asserted in KI-01e; the closed-account
    // content rule in KI-01c; the bounded traversal in KI-02g/h. What remains:
    // the derived edge records its contract event (the K13 discipline holds
    // through production derivation - notification semantics belong to the
    // link, not the consumer).
    $edgeEventStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM domain_events
         WHERE name = 'knowledge.edge.created'
           AND (dedupe_key LIKE :p1 OR dedupe_key LIKE :p2)"
    );
    $edgeEventStmt->execute([
        ':p1' => '%:writ:' . $writIds['a'] . ':%',
        ':p2' => '%:writ:' . $writIds['b'] . ':%',
    ]);
    ok((int) $edgeEventStmt->fetchColumn() >= 1,
        'KI-06a the derived edge records its contract event (K13 holds through production derivation)',
        ['events' => (int) $edgeEventStmt->fetchColumn()]);

    // ---- cleanup.
    try {
        $allWrits = implode(',', array_map('intval', array_values($writIds)));
        $usersIn = implode(',', array_map('intval', array_values($uids)));
        $pdo->exec("DELETE FROM moderated_subjects WHERE subject_type = 'writ' AND subject_id IN ($allWrits)");
        // The derived edges and their contract events, scoped to this suite's
        // writs (the dedupe pattern carries both endpoints).
        $edgeLikes = [];
        foreach (array_values($writIds) as $wid) {
            $edgeLikes[] = "DELETE FROM domain_events WHERE dedupe_key LIKE 'edge:%:writ:{$wid}:%'";
            $edgeLikes[] = "DELETE FROM domain_events WHERE dedupe_key = 'writ.published:{$wid}'";
        }
        foreach ($edgeLikes as $sql) {
            $pdo->exec($sql);
        }
        $pdo->exec("DELETE FROM knowledge_edges WHERE (from_type = 'writ' AND from_id IN ($allWrits)) OR (to_type = 'writ' AND to_id IN ($allWrits))");
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM writ_versions WHERE writ_id IN ($allWrits)");
        $pdo->exec("DELETE FROM domain_events WHERE actor_id IN ($usersIn)");
        $pdo->exec("DELETE FROM user_roles WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM account_lifecycle_audit WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM password_reset_tokens WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM feature_switch_audit WHERE actor_id IN ($usersIn)");
        $pdo->exec("DELETE FROM feature_switch_state WHERE updated_by IN ($usersIn)");
        $pdo->exec("DELETE FROM writs WHERE id IN ($allWrits)");
        $pdo->exec("DELETE FROM users WHERE id IN ($usersIn)");
    } catch (\Throwable $e) {
        cleanupFail('row cleanup: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
    try {
        $pdo2 = Connection::getInstance();
        $pdo2->exec("DELETE FROM users WHERE email LIKE 'ki%\\_" . $run . "@example.invalid'");
    } catch (\Throwable $e2) {
        cleanupFail('emergency cleanup: ' . $e2->getMessage());
    }
    // Switch hygiene on the crash path: a mid-suite failure between a toggle
    // and its restore would otherwise orphan the switch state for every later
    // suite (a real failure mode, observed during this suite's development).
    // Removing this suite's state rows lets resolution fall back to the
    // registered defaults - the same end state the happy-path cleanup reaches.
    try {
        if (! empty($uids)) {
            $pdo2 = Connection::getInstance();
            $usersIn = implode(',', array_map('intval', array_values($uids)));
            $pdo2->exec("DELETE FROM feature_switch_audit WHERE actor_id IN ($usersIn)");
            $pdo2->exec("DELETE FROM feature_switch_state WHERE updated_by IN ($usersIn)");
        }
    } catch (\Throwable $e3) {
        cleanupFail('switch hygiene: ' . $e3->getMessage());
    }
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);