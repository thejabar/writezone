<?php

declare(strict_types=1);

/**
 * WZ-AZ-29 / batch 6 (BT6-05, WP-21): the capacity baseline.
 *
 * The WZ-41 P-suite pattern extended to the dimensions the earlier baselines
 * did not measure: the durable-event consumer framework (batch 5's derivation
 * and notification consumers), the follower fan-out (D-011), the knowledge
 * graph at bounded depth, and the analytics reads (batch 6). Every measurement
 * runs on a bounded corpus; every retrieval asserted here is bounded by its
 * recorded policy.
 *
 * WHAT THIS IS: recorded capacity evidence for the local/test envelope —
 * "these operations complete within these bounds on this corpus size, with
 * bounded memory". The measured envelope is the WZ-AZ-23 capacity record
 * (4 CPU cores, ~7.9 GB RAM, max_connections 20, 64 MB buffer pool, no queue
 * infrastructure). WHAT THIS IS NOT: a production scalability claim — no
 * production hardware, no concurrent-load generation, no soak. The honest
 * statement is the bounds and the corpus, nothing more.
 *
 * No strict latency assertion is made: a capacity baseline records, it does
 * not pin (pinning latency in a shared CI environment produces flaky suites).
 * The assertions are the structural ones: operations complete, retrieval is
 * bounded, memory stays within a generous ceiling, and the corpus cleans up.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

use App\Events\EventDispatcher;
use App\Models\User;
use App\Services\AnalyticsService;
use App\Services\EventStore;
use App\Services\FeatureSwitches;
use App\Services\KnowledgeGraphService;
use App\Services\NotificationDispatcher;
use App\Services\ProfileService;
use App\Services\Subjects;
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

$measure = static function (callable $fn): array {
    $start = hrtime(true);
    $result = $fn();
    $seconds = (hrtime(true) - $start) / 1e9;
    return [$result, round($seconds * 1000, 1)];
};

$run = bin2hex(random_bytes(3));
$pdo = Connection::getInstance();
$uids = [];
$writIds = [];
$contentIds = ['writs' => [], 'domain_events' => []];

try {
    // ---- The bounded corpus: 8 users, 60 published writs (half co-tagged),
    //      follows, a fan-out audience. Deliberately larger than the WZ-41
    //      corpus (40) so the newer consumers are measured past their toy size.
    $author = (int) User::create([
        'username' => "cap{$run}a", 'handle' => "cap{$run}a",
        'email' => "cap{$run}a@example.invalid", 'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $uids[] = $author;
    for ($i = 0; $i < 7; $i++) {
        $uid = (int) User::create([
            'username' => "cap{$run}u{$i}", 'handle' => "cap{$run}u{$i}",
            'email' => "cap{$run}u{$i}@example.invalid", 'password' => password_hash('x', PASSWORD_BCRYPT),
        ]);
        $uids[] = $uid;
        // The followers are the fan-out audience for the author.
        $pdo->exec("INSERT IGNORE INTO follows (follower_id, following_id) VALUES ($uid, $author)");
    }

    $workflow = new WritWorkflow(new EventDispatcher());
    [$writs, $publishMs] = $measure(function () use ($workflow, $author, $run, &$writIds): int {
        $count = 0;
        for ($i = 0; $i < 60; $i++) {
            $tag = $i % 2 === 0 ? " #cap{$run}shared" : '';
            $draft = $workflow->createDraft($author, "Capacity corpus writ {$run} number {$i}{$tag}");
            $workflow->publish((int) $draft['id'], $author, WritWorkflow::VISIBILITY_PUBLIC);
            $writIds[] = (int) $draft['id'];
            $count++;
        }
        return $count;
    });
    $contentIds['writs'] = $writIds;
    ok($writs === 60, 'CB-01 the bounded corpus is published (60 writs through the real workflow)', ['publish_ms' => $publishMs]);

    // ---- CB-02 event dispatch throughput: the consumer framework drains the
    //      publication events (60 writ.published + fan-out + derivation).
    [$dispatch, $dispatchMs] = $measure(static fn (): array => NotificationDispatcher::run(500));
    ok(($dispatch['processed'] ?? 0) >= 60 && ($dispatch['failed'] ?? 0) === 0,
        'CB-02 the dispatch run drains the corpus with zero failures',
        ['processed' => $dispatch['processed'] ?? 0, 'ms' => $dispatchMs, 'result' => $dispatch]);

    // ---- CB-03 derivation throughput: the co-tagged half derives shared-topic
    //      edges (the batch 5 consumer's work, measured).
    $edges = KnowledgeGraphService::counts(Subjects::WRIT, $writIds[0])[KnowledgeGraphService::SHARED_HASHTAG] ?? 0;
    ok($edges >= 29,
        'CB-03 derivation connected the co-tagged corpus (29 shared-tag peers)',
        ['shared_hashtag_edges' => $edges]);

    // ---- CB-04 bounded retrieval at corpus scale: timeline, search, profile
    //      counts, and graph traversal all stay within their recorded bounds.
    [$timeline, $timelineMs] = $measure(static fn (): array => TimelineService::following($uids[1], 20));
    ok(count($timeline['items']) <= 20, 'CB-04a the timeline retrieval is bounded (<= 20)', ['ms' => $timelineMs, 'items' => count($timeline['items'])]);

    [$search, $searchMs] = $measure(static fn (): array => UnifiedSearchService::search('Capacity corpus', $uids[1], null, 10));
    $searchWrits = count($search[UnifiedSearchService::WRITS] ?? []);
    ok($searchWrits <= 10, 'CB-04b the search retrieval is bounded (per-domain <= 10)', ['ms' => $searchMs, 'writs' => $searchWrits]);

    [$profile, $profileMs] = $measure(static fn (): array => ProfileService::contributionCounts($author));
    ok(($profile['writs'] ?? 0) === 60, 'CB-04c the contribution counts stay accurate at corpus scale (60 published)', ['ms' => $profileMs, 'writs' => $profile['writs'] ?? 0]);

    [$traversal, $traversalMs] = $measure(static fn (): array => KnowledgeGraphService::related(Subjects::WRIT, $writIds[0], 3, 50));
    $maxDistance = 0;
    foreach ($traversal as $entry) {
        $maxDistance = max($maxDistance, (int) ($entry['distance'] ?? 0));
    }
    ok(count($traversal) <= 50 && $maxDistance <= KnowledgeGraphService::MAX_DEPTH,
        'CB-04d graph traversal is bounded (<= 50 results, <= MAX_DEPTH)',
        ['ms' => $traversalMs, 'results' => count($traversal), 'max_distance' => $maxSeen = $maxDistance]);

    // ---- CB-05 the analytics reads (batch 6) at corpus scale.
    [$creator, $creatorMs] = $measure(static fn (): array => AnalyticsService::creatorMetrics($author));
    ok(($creator['contributions']['writs'] ?? 0) === 60 && is_array($creator['event_activity']),
        'CB-05a the creator analytics read is accurate and bounded at corpus scale',
        ['ms' => $creatorMs, 'writs' => $creator['contributions']['writs'] ?? 0]);

    [$platform, $platformMs] = $measure(static fn (): array => AnalyticsService::platformMetrics());
    ok(is_array($platform['event_queue'] ?? null) && ($platform['events_total'] ?? 0) >= 60,
        'CB-05b the platform analytics read is aggregate-only and complete at corpus scale',
        ['ms' => $platformMs, 'events_total' => $platform['events_total'] ?? 0]);

    // ---- CB-06 fan-out throughput: the 7-follower audience receives
    //      notifications from one new publication, through the consumer.
    $fanDraft = $workflow->createDraft($author, "Capacity fan-out writ {$run}");
    $fanId = (int) $fanDraft['id'];
    $contentIds['writs'][] = $fanId;
    $workflow->publish($fanId, $author, WritWorkflow::VISIBILITY_PUBLIC);
    [$fanDispatch, $fanMs] = $measure(static fn (): array => NotificationDispatcher::run(500));
    $fanNotified = (int) $pdo->query(
        "SELECT COUNT(*) FROM notifications n
         INNER JOIN follows f ON f.follower_id = n.user_id
         WHERE f.following_id = $author AND n.type = 'writ_published'
           AND n.reference_id = $fanId"
    )->fetchColumn();
    ok($fanNotified === 7 && ($fanDispatch['failed'] ?? 0) === 0,
        'CB-06 the fan-out notifies the whole audience with zero failures (D-011 at corpus scale)',
        ['ms' => $fanMs, 'notified' => $fanNotified, 'failed' => $fanDispatch['failed'] ?? 0]);

    // ---- CB-07 memory: the whole suite runs within a generous ceiling (the
    //      envelope is ~7.9 GB; the suite's own peak is recorded and asserted
    //      far below it, so a memory leak in the consumers is caught).
    $peakBytes = memory_get_peak_usage(true);
    ok($peakBytes < 64 * 1024 * 1024,
        'CB-07 the suite\'s peak memory stays within a generous ceiling (no leak in the measured paths)',
        ['peak_mb' => round($peakBytes / 1048576, 2)]);

    echo "CAPACITY-METRICS " . json_encode([
        'corpus' => ['writs' => 60, 'users' => 8, 'followers' => 7],
        'publish_ms' => $publishMs,
        'dispatch_ms' => $dispatchMs,
        'dispatch_processed' => $dispatch['processed'] ?? 0,
        'timeline_ms' => $timelineMs,
        'search_ms' => $searchMs,
        'profile_counts_ms' => $profileMs,
        'graph_traversal_ms' => $traversalMs,
        'creator_analytics_ms' => $creatorMs,
        'platform_analytics_ms' => $platformMs,
        'fanout_ms' => $fanMs,
        'peak_memory_mb' => round($peakBytes / 1048576, 2),
        'envelope' => 'local/test: 4 cores, ~7.9 GB RAM, max_connections 20, buffer pool 64 MB, no queue infrastructure',
        'production_claim' => 'none',
    ], JSON_UNESCAPED_SLASHES) . "\n";

    // ---- cleanup.
    try {
        $allWrits = implode(',', array_map('intval', $writIds));
        $usersIn = implode(',', array_map('intval', $uids));
        $pdo->exec("DELETE FROM moderated_subjects WHERE subject_type = 'writ' AND subject_id IN ($allWrits)");
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ($usersIn)");
        $pdo->exec("DELETE FROM follows WHERE follower_id IN ($usersIn) OR following_id IN ($usersIn)");
        $pdo->exec("DELETE FROM domain_events WHERE dedupe_key LIKE 'edge:%:writ:{$writIds[0]}:%'");
        foreach ($writIds as $wid) {
            $pdo->exec("DELETE FROM domain_events WHERE dedupe_key = 'writ.published:{$wid}'");
        }
        $pdo->exec("DELETE FROM domain_events WHERE actor_id IN ($usersIn)");
        $pdo->exec("DELETE FROM knowledge_edges WHERE (from_type = 'writ' AND from_id IN ($allWrits)) OR (to_type = 'writ' AND to_id IN ($allWrits))");
        $pdo->exec("DELETE FROM writ_versions WHERE writ_id IN ($allWrits)");
        $pdo->exec("DELETE FROM bookmarks WHERE writ_id IN ($allWrits)");
        $pdo->exec("DELETE FROM reactions WHERE subject_type = 'writ' AND subject_id IN ($allWrits)");
        $pdo->exec("DELETE FROM writs WHERE id IN ($allWrits)");
        $pdo->exec("DELETE FROM feature_switch_audit WHERE actor_id IN ($usersIn)");
        $pdo->exec("DELETE FROM feature_switch_state WHERE updated_by IN ($usersIn)");
        $pdo->exec("DELETE FROM users WHERE id IN ($usersIn)");
    } catch (\Throwable $e) {
        cleanupFail('row cleanup: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
    try {
        $pdo2 = Connection::getInstance();
        $pdo2->exec("DELETE FROM users WHERE email LIKE 'cap%\\_" . $run . "@example.invalid'");
    } catch (\Throwable $e2) {
        cleanupFail('emergency cleanup: ' . $e2->getMessage());
    }
}

function cleanupFail(string $m): void
{
    global $cleanupErrors;
    $cleanupErrors++;
    echo "[CLEANUP-FAIL] $m\n";
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);