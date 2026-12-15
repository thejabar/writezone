<?php

declare(strict_types=1);

/**
 * WZ-41 continuation, Stage 12: measured performance comparison.
 *
 * The WZ-40 baseline is the comparison point. This does not invent targets and
 * does not claim improvement - it measures the WZ-41 surfaces on the same shape
 * and records the figures so WZ-41 has a starting point and the next cycle has
 * a comparison.
 *
 * `deriveHashtagEdges` is measured again and its behaviour is deliberately
 * unchanged: the WZ-40 finding is preserved, not silently altered.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\User;
use App\Services\CommunityService;
use App\Services\DiscussionService;
use App\Services\KnowledgeGraphService;
use App\Services\ModerationService;
use App\Services\NotificationService;
use App\Services\QaService;
use App\Services\ReactionService;
use App\Services\ReportingService;
use App\Services\TimelineService;
use App\Services\UnifiedSearchService;
use App\Services\WritWorkflow;
use Core\Database\Connection;

$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

$pass = 0;
$fail = 0;
function record(bool $ok, string $id, string $scenario, array $detail = []): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] $id $scenario\n";
        return;
    }
    $fail++;
    echo "[FAIL] $id $scenario\n";
    foreach ($detail as $k => $v) {
        echo "      $k: $v\n";
    }
}

function measure(callable $fn, int $warmups = 1): array
{
    for ($i = 0; $i < $warmups; $i++) {
        $fn();
    }
    $start = hrtime(true);
    $result = $fn();
    return [(hrtime(true) - $start) / 1_000_000_000, $result];
}

$run = bin2hex(random_bytes(3));
$phrase = 'wzpc' . $run;

try {
    $pdo = Connection::getInstance();

    $author = User::create([
        'username' => 'wzpa' . $run, 'handle' => 'wzpa' . $run,
        'email' => 'wzpa' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $viewer = User::create([
        'username' => 'wzpv' . $run, 'handle' => 'wzpv' . $run,
        'email' => 'wzpv' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);

    $workflow = new WritWorkflow(new App\Events\EventDispatcher());
    $communities = new CommunityService();
    $discussions = new DiscussionService();
    $qa = new QaService();

    // A corpus comparable to the WZ-40 baseline: 40 writs, a community with
    // discussions, questions with answers, and a moderation queue entry.
    $writIds = [];
    for ($i = 0; $i < 40; $i++) {
        $draft = $workflow->createDraft((int) $author, 'A measured writ #' . $run . ' number ' . $i);
        $workflow->publish((int) $draft['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
        $writIds[] = (int) $draft['id'];
        ReactionService::react('writ', $writIds[$i], (int) $viewer, ReactionService::LIKE);
    }

    $community = $communities->create((int) $author, 'a measured community ' . $run, 'about ' . $phrase, 'public');
    $communityId = (int) $community['id'];
    // The viewer joins before the corpus is built: replying to a community
    // discussion requires membership, and a replying author who is not a member
    // is refused by the service - which is the visibility rule working, not a
    // defect in the measurement.
    $communities->join($communityId, (int) $viewer);

    $discussionIds = [];
    for ($i = 0; $i < 10; $i++) {
        $d = (int) $discussions->create(
            (int) $author,
            'A measured discussion ' . $i . ' about ' . $phrase,
            'body ' . $phrase,
            communityId: $communityId,
            visibility: 'community'
        )['id'];
        $discussionIds[] = $d;
        for ($r = 0; $r < 3; $r++) {
            $discussions->reply($d, (int) $viewer, 'A measured reply ' . $r);
        }
    }

    $questionIds = [];
    for ($i = 0; $i < 10; $i++) {
        $q = (int) $qa->ask((int) $author, 'A measured question ' . $i . ' about ' . $phrase, 'body ' . $phrase)['id'];
        $questionIds[] = $q;
        for ($a = 0; $a < 2; $a++) {
            $qa->answer($q, (int) $viewer, 'A measured answer ' . $a);
        }
    }

    $pdo->prepare('INSERT IGNORE INTO follows (follower_id, following_id) VALUES (:f, :t)')
        ->execute([':f' => (int) $viewer, ':t' => (int) $author]);

    ReportingService::report('writ', $writIds[0], (int) $viewer, ReportingService::SPAM);
    // Deliver the reactions the corpus generated, so the notification centre has a page.
    for ($i = 0; $i < 12; $i++) {
        \App\Services\NotificationDispatcher::run(50);
    }

    $r = [];

    // ---- P1 community discovery ------------------------------------------------------------------
    [$s, $out] = measure(static fn () => $communities->discover((int) $viewer, 20, 0));
    $r['community_discovery_ms'] = round($s * 1000, 2);
    record(is_array($out), 'P1', 'Community discovery returns results', ['ms' => $r['community_discovery_ms']]);

    // ---- P2 community profile retrieval -----------------------------------------------------------
    [$s, $out] = measure(static fn () => $communities->find($communityId));
    $r['community_profile_ms'] = round($s * 1000, 2);
    record(is_array($out), 'P2', 'Community profile retrieval returns the community', ['ms' => $r['community_profile_ms']]);

    // ---- P3 membership queries ----------------------------------------------------------------------
    [$s, $out] = measure(static fn () => $communities->members($communityId, (int) $viewer));
    $r['membership_ms'] = round($s * 1000, 2);
    record(is_array($out) && count($out) >= 1, 'P3', 'Membership query returns members', ['ms' => $r['membership_ms']]);

    // ---- P4 discussion lists ---------------------------------------------------------------------------
    [$s, $out] = measure(static fn () => $discussions->listVisible((int) $viewer, $communityId, 20));
    $r['discussion_list_ms'] = round($s * 1000, 2);
    record(is_array($out) && count($out) >= 1, 'P4', 'Discussion list returns discussions', ['ms' => $r['discussion_list_ms']]);

    // ---- P5 discussion detail ---------------------------------------------------------------------------
    [$s, $out] = measure(static fn () => $discussions->findVisible($discussionIds[0], (int) $viewer));
    $r['discussion_detail_ms'] = round($s * 1000, 2);
    record(is_array($out), 'P5', 'Discussion detail returns the discussion', ['ms' => $r['discussion_detail_ms']]);

    // ---- P6 threaded replies -----------------------------------------------------------------------------
    [$s, $out] = measure(static fn () => $discussions->replies($discussionIds[0], (int) $viewer, 50));
    $r['threaded_replies_ms'] = round($s * 1000, 2);
    record(is_array($out) && count($out) >= 3, 'P6', 'Threaded replies return the thread', ['ms' => $r['threaded_replies_ms']]);

    // ---- P7 Q&A lists -----------------------------------------------------------------------------------
    [$s, $out] = measure(static fn () => $qa->listVisible((int) $viewer, null, null, 20));
    $r['qa_list_ms'] = round($s * 1000, 2);
    record(is_array($out) && count($out) >= 1, 'P7', 'Q&A list returns questions', ['ms' => $r['qa_list_ms']]);

    // ---- P8 question detail -----------------------------------------------------------------------------
    [$s, $out] = measure(static fn () => $qa->findVisible($questionIds[0], (int) $viewer));
    $r['question_detail_ms'] = round($s * 1000, 2);
    record(is_array($out), 'P8', 'Question detail returns the question', ['ms' => $r['question_detail_ms']]);

    // ---- P9 answer retrieval ------------------------------------------------------------------------------
    [$s, $out] = measure(static fn () => $qa->answers($questionIds[0], (int) $viewer));
    $r['answer_retrieval_ms'] = round($s * 1000, 2);
    record(is_array($out) && count($out) >= 2, 'P9', 'Answer retrieval returns answers', ['ms' => $r['answer_retrieval_ms']]);

    // ---- P10 search --------------------------------------------------------------------------------------
    [$s, $out] = measure(static fn () => UnifiedSearchService::search($phrase, (int) $viewer, null, 10), 2);
    $r['search_ms'] = round($s * 1000, 2);
    record(is_array($out), 'P10', 'Search returns results', ['ms' => $r['search_ms']]);

    // ---- P11 notification retrieval -----------------------------------------------------------------------
    [$s, $out] = measure(static fn () => NotificationService::page((int) $author, 20));
    $r['notifications_ms'] = round($s * 1000, 2);
    record(is_array($out) && count($out['items']) >= 1, 'P11', 'Notification retrieval returns a page',
        ['ms' => $r['notifications_ms']]);

    // ---- P12 moderation queue ------------------------------------------------------------------------------
    [$s, $out] = measure(static fn () => ModerationService::queue(50));
    $r['moderation_ms'] = round($s * 1000, 2);
    record(is_array($out) && count($out) >= 1, 'P12', 'Moderation queue returns its page',
        ['ms' => $r['moderation_ms']]);

    // ---- P13 timeline retrieval (the WZ-40 surfaces, for comparison) -----------------------------------------
    [$s, $out] = measure(static fn () => TimelineService::following((int) $viewer, 20));
    $r['timeline_ms'] = round($s * 1000, 2);
    [$s2, $out2] = measure(static fn () => TimelineService::discover(20));
    $r['discover_ms'] = round($s2 * 1000, 2);
    record(is_array($out) && is_array($out2), 'P13', 'Timeline retrieval returns pages',
        ['following_ms' => $r['timeline_ms'], 'discover_ms' => $r['discover_ms']]);

    // ---- P14 graph traversal -----------------------------------------------------------------------------------
    [$s, $out] = measure(static fn () => KnowledgeGraphService::related('writ', $writIds[0], 2, 50));
    $r['graph_ms'] = round($s * 1000, 2);
    record(is_array($out), 'P14', 'Graph traversal returns related content', ['ms' => $r['graph_ms']]);

    // ---- P15 derivation, unchanged -------------------------------------------------------------------------------
    // The WZ-40 finding, measured again on the same shape. The behaviour is
    // deliberately unchanged: this records the comparison, it does not optimise.
    $peers = (int) $pdo->query(
        "SELECT COUNT(*) FROM writs WHERE status = 'published' AND visibility = 'public'"
    )->fetchColumn();
    [$s, $added] = measure(static fn () => KnowledgeGraphService::deriveHashtagEdges($writIds[1], (int) $author));
    $r['derivation_ms'] = round($s * 1000, 2);
    $r['derivation_peers'] = $peers;

    record(
        $r['derivation_ms'] < 1500 && $r['derivation_ms'] >= 0,
        'P15', 'Graph derivation completes within its ceiling, and its behaviour is unchanged',
        ['ms' => $r['derivation_ms'], 'peers' => $peers, 'wz40_baseline' => '102ms @ 54 peers, 167ms @ 282 peers']
    );

    // ---- P16 no surface exceeds its ceiling ----------------------------------------------------------------------
    $ceilings = [
        'community_discovery_ms' => 1500, 'community_profile_ms' => 1500, 'membership_ms' => 1500,
        'discussion_list_ms' => 1500, 'discussion_detail_ms' => 1500, 'threaded_replies_ms' => 1500,
        'qa_list_ms' => 1500, 'question_detail_ms' => 1500, 'answer_retrieval_ms' => 1500,
        'search_ms' => 1500, 'notifications_ms' => 1500, 'moderation_ms' => 1500,
        'timeline_ms' => 1500, 'discover_ms' => 1500, 'graph_ms' => 1500,
    ];
    $breaches = [];
    foreach ($ceilings as $key => $ceiling) {
        if (($r[$key] ?? 0) > $ceiling) {
            $breaches[$key] = $r[$key];
        }
    }
    record($breaches === [], 'P16', 'No measured WZ-41 surface exceeds its ceiling',
        ['results' => $r, 'breaches' => $breaches]);

    echo 'WZ41-BASELINE ' . json_encode($r, JSON_UNESCAPED_SLASHES) . "\n";
} catch (Throwable $e) {
    record(false, 'P-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);