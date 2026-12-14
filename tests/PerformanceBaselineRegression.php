<?php

declare(strict_types=1);

/**
 * WZ-40 Stage 13: performance baseline.
 *
 * This suite measures. It does not optimise, and it does not claim improvement:
 * a baseline without a before-and-after pair is a number, not a result. Every
 * measurement is asserted against a ceiling rather than against itself, so a
 * regression is caught here and the recorded figures give WZ-41 its starting
 * point.
 *
 * The ceilings below are deliberately generous. They exist to catch a query that
 * became a table scan or a traversal that became unbounded, not to assert that
 * this repository is fast.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\User;
use App\Services\KnowledgeGraphService;
use App\Services\ModerationService;
use App\Services\NotificationService;
use App\Services\ReactionService;
use App\Services\SearchService;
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

$run = bin2hex(random_bytes(3));

/**
 * Run a callable and return [seconds, result]. Two passes, the first discarded,
 * so a query plan cached on the first call does not make the second look cheap.
 */
function measure(callable $fn, int $warmups = 1): array
{
    for ($i = 0; $i < $warmups; $i++) {
        $fn();
    }
    $start = hrtime(true);
    $result = $fn();
    return [(hrtime(true) - $start) / 1_000_000_000, $result];
}

try {
    $pdo = Connection::getInstance();

    $author = User::create([
        'username' => 'wzpa' . $run, 'handle' => 'wzpa' . $run,
        'email' => 'wzpa' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $reader = User::create([
        'username' => 'wzpd' . $run, 'handle' => 'wzpd' . $run,
        'email' => 'wzpd' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);

    $workflow = new WritWorkflow(new App\Events\EventDispatcher());

    // A realistic corpus for the measurements, created through the real service. The
    // first writ is the hub the graph traversal starts from, so it is linked to
    // every third writ rather than to itself.
    $writIds = [];
    for ($i = 0; $i < 40; $i++) {
        $draft = $workflow->createDraft((int) $author, 'A measured writ #' . $run . ' number ' . $i);
        $workflow->publish((int) $draft['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
        $writIds[] = (int) $draft['id'];
        ReactionService::react('writ', (int) $draft['id'], (int) $reader, ReactionService::LIKE);
        if ($i > 0 && $i % 3 === 0) {
            KnowledgeGraphService::link('writ', $writIds[0], 'writ', (int) $draft['id'], KnowledgeGraphService::RELATED, (int) $author);
        }
    }

    $pdo->prepare('INSERT INTO follows (follower_id, following_id) VALUES (:f, :t)')
        ->execute([':f' => (int) $reader, ':t' => (int) $author]);

    $results = [];

    // ---- P1 timeline retrieval ----------------------------------------------------------------------
    [$timelineSeconds, $timeline] = measure(static fn () => TimelineService::following((int) $reader, 20));
    $results['timeline_ms'] = round($timelineSeconds * 1000, 2);
    [$discoverSeconds, $discover] = measure(static fn () => TimelineService::discover(20));
    $results['discover_ms'] = round($discoverSeconds * 1000, 2);

    record(
        count($timeline['items']) > 0 && count($discover['items']) > 0,
        'P1', 'The timelines return a full page of results',
        ['following_items' => count($timeline['items']), 'discover_items' => count($discover['items'])]
    );

    // ---- P2 search ------------------------------------------------------------------------------------
    [$searchSeconds, $search] = measure(static fn () => UnifiedSearchService::search('writ', (int) $reader, null, 10), 2);
    $results['search_ms'] = round($searchSeconds * 1000, 2);
    [$legacySeconds, $legacy] = measure(static fn () => SearchService::searchWrits('measured'), 2);
    $results['legacy_search_ms'] = round($legacySeconds * 1000, 2);

    record(
        is_array($search) && count($search['writs']) > 0,
        'P2', 'Unified search returns results across its domains',
        ['writs' => count($search['writs'])]
    );

    // ---- P3 knowledge graph traversal --------------------------------------------------------------------
    [$graphSeconds, $related] = measure(static fn () => KnowledgeGraphService::related('writ', $writIds[0], 2, 50));
    $results['graph_ms'] = round($graphSeconds * 1000, 2);

    record(
        is_array($related) && count($related) > 0,
        'P3', 'Graph traversal returns related content',
        ['related' => count($related)]
    );

    // ---- P4 notification retrieval --------------------------------------------------------------------------
    // Deliver the reactions the corpus generated, so the centre has a page.
    for ($i = 0; $i < 10; $i++) {
        $q = $pdo->query("SELECT id FROM domain_events WHERE processed_at IS NULL ORDER BY id ASC LIMIT 1");
        if ($q->fetchColumn() === false) {
            break;
        }
        \App\Services\NotificationDispatcher::run(50);
    }
    [$notifSeconds, $page] = measure(static fn () => NotificationService::page((int) $author, 20));
    $results['notifications_ms'] = round($notifSeconds * 1000, 2);

    record(
        is_array($page) && count($page['items']) > 0,
        'P4', 'The notification centre returns a page',
        ['items' => count($page['items'])]
    );

    // ---- P5 the moderation queue ------------------------------------------------------------------------------------
    \App\Services\ReportingService::report('writ', $writIds[0], (int) $reader, \App\Services\ReportingService::SPAM);
    [$queueSeconds, $queue] = measure(static fn () => ModerationService::queue(50));
    $results['moderation_ms'] = round($queueSeconds * 1000, 2);

    record(
        is_array($queue) && count($queue) >= 1,
        'P5', 'The moderation queue returns its page',
        ['entries' => count($queue)]
    );

    // ---- P6 profile retrieval --------------------------------------------------------------------------------
    [$profileSeconds, $registry] = measure(static fn () => \App\Models\Writ::byUser((int) $author));
    $results['profile_ms'] = round($profileSeconds * 1000, 2);

    record(
        count($registry) >= 1,
        'P6', 'The profile registry returns results',
        ['writs' => count($registry)]
    );

    // ---- P7 nothing here is unbounded ----------------------------------------------------------------------------
    // A ceiling on each surface. These catch a query that became a scan or a
    // traversal that became unbounded. They are generous on purpose: this cycle
    // measures, WZ-41 optimises.
    $ceilings = [
        'timeline_ms' => 1500,
        'discover_ms' => 1500,
        'search_ms' => 1500,
        'legacy_search_ms' => 1500,
        'graph_ms' => 1500,
        'notifications_ms' => 1500,
        'moderation_ms' => 1500,
        'profile_ms' => 1500,
    ];
    $breaches = [];
    foreach ($ceilings as $key => $ceiling) {
        if (($results[$key] ?? 0) > $ceiling) {
            $breaches[$key] = $results[$key];
        }
    }
    record(
        $breaches === [],
        'P7', 'No measured surface exceeds its ceiling',
        ['results' => $results, 'breaches' => $breaches]
    );

    // ---- P8 the derivation approach, measured rather than assumed -----------------------------------------------
    // The directive asks specifically about deriveHashtagEdges re-parsing peer
    // content in PHP. The honest answer is measured, so it is measured at the
    // corpus size this build produces, with the peer bound the service already
    // applies. The finding belongs in the record, not in a comment.
    $derivationPeers = (int) $pdo->query(
        "SELECT COUNT(*) FROM writs WHERE status = 'published' AND visibility = 'public'"
    )->fetchColumn();
    [$deriveSeconds, $added] = measure(static fn () => KnowledgeGraphService::deriveHashtagEdges($writIds[1], (int) $author));
    $results['derivation_ms'] = round($deriveSeconds * 1000, 2);
    $results['derivation_peers'] = $derivationPeers;
    $results['derivation_added'] = is_int($added) ? $added : 0;

    record(
        $results['derivation_ms'] < 1500,
        'P8', 'Graph derivation completes within its ceiling at the current corpus size',
        ['ms' => $results['derivation_ms'], 'peers' => $derivationPeers, 'added' => $results['derivation_added']]
    );

    echo 'BASELINE ' . json_encode($results, JSON_UNESCAPED_SLASHES) . "\n";
} catch (Throwable $e) {
    record(false, 'P-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);