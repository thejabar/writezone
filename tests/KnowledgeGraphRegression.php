<?php

declare(strict_types=1);

/**
 * WZ-38 Stage 5: the knowledge graph.
 *
 * Writs were islands: nothing recorded that one piece of content cites another,
 * or that two pieces share a topic. The rules under test are the ones the schema
 * cannot express on its own - direction normalisation for symmetric relations,
 * refusal to link a subject that does not exist, and traversal that terminates
 * on a cycle.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\Hashtag;
use App\Models\User;
use App\Services\DomainEvents;
use App\Services\EventStore;
use App\Services\KnowledgeGraphService;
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
        $v = is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : var_export($v, true);
        echo "      $k: " . (strlen((string) $v) > 400 ? substr((string) $v, 0, 400) . '...' : $v) . "\n";
    }
}

$run = bin2hex(random_bytes(3));
$tag = 'wzkg' . $run;

try {
    $pdo = Connection::getInstance();

    $author = User::create([
        'username' => 'wzka' . $run, 'handle' => 'wzka' . $run,
        'email' => 'wzka' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $other = User::create([
        'username' => 'wzko' . $run, 'handle' => 'wzko' . $run,
        'email' => 'wzko' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);

    $workflow = new WritWorkflow(new App\Events\EventDispatcher());
    $writ = static function (string $content) use ($workflow, $author): int {
        $draft = $workflow->createDraft((int) $author, $content);
        $workflow->publish((int) $draft['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
        return (int) $draft['id'];
    };

    $a = $writ('Writ A about #' . $tag);
    $b = $writ('Writ B about #' . $tag);
    $c = $writ('Writ C about #' . $tag);
    $lonely = $writ('Writ D about nothing shared at all');

    // ---- K1 an edge can be created and read back -------------------------------
    $edgeId = KnowledgeGraphService::link('writ', $a, 'writ', $b, KnowledgeGraphService::CITES, (int) $author);
    $edges = KnowledgeGraphService::edges('writ', $a);
    record(
        $edgeId !== null && $edgeId > 0 && count($edges) === 1
        && (int) $edges[0]['from_id'] === $a && (int) $edges[0]['to_id'] === $b
        && $edges[0]['relation'] === KnowledgeGraphService::CITES,
        'K1', 'An edge can be created and read back',
        ['edges' => $edges]
    );

    // ---- K2 linking the same pair twice is a no-op ---------------------------------
    $again = KnowledgeGraphService::link('writ', $a, 'writ', $b, KnowledgeGraphService::CITES, (int) $author);
    record(
        $again === $edgeId && count(KnowledgeGraphService::edges('writ', $a)) === 1,
        'K2', 'Linking the same pair twice returns the same edge and adds nothing',
        ['first' => $edgeId, 'second' => $again]
    );

    // ---- K3 a subject cannot be linked to itself -------------------------------------
    try {
        KnowledgeGraphService::link('writ', $a, 'writ', $a, KnowledgeGraphService::RELATED);
        record(false, 'K3', 'A subject cannot be linked to itself');
    } catch (InvalidArgumentException $e) {
        record(true, 'K3', 'A subject cannot be linked to itself');
    }

    // ---- K4 an unknown relation is refused ---------------------------------------------
    try {
        KnowledgeGraphService::link('writ', $a, 'writ', $c, 'admires');
        record(false, 'K4', 'An unknown edge relation is refused');
    } catch (InvalidArgumentException $e) {
        record(true, 'K4', 'An unknown edge relation is refused');
    }

    // ---- K5 a subject that does not exist cannot be linked -------------------------------
    try {
        KnowledgeGraphService::link('writ', $a, 'writ', 999999999, KnowledgeGraphService::RELATED);
        record(false, 'K5', 'Linking a subject that does not exist is refused');
    } catch (RuntimeException $e) {
        $orphans = $pdo->prepare(
            'SELECT COUNT(*) FROM knowledge_edges WHERE to_id = :i OR from_id = :j'
        );
        $orphans->execute([':i' => 999999999, ':j' => 999999999]);
        record((int) $orphans->fetchColumn() === 0, 'K5',
            'Linking a subject that does not exist leaves no orphan edge',
            ['orphans' => (int) $orphans->fetchColumn()]);
    }

    // ---- K6 a symmetric relation is stored once, whichever way it is created --------------
    KnowledgeGraphService::link('writ', $b, 'writ', $a, KnowledgeGraphService::RELATED);
    KnowledgeGraphService::link('writ', $a, 'writ', $b, KnowledgeGraphService::RELATED);
    $symmetric = $pdo->prepare(
        'SELECT COUNT(*) FROM knowledge_edges
         WHERE relation = :r
           AND ((from_id = :a AND to_id = :b) OR (from_id = :b2 AND to_id = :a2))'
    );
    $symmetric->execute([
        ':r' => KnowledgeGraphService::RELATED, ':a' => $a, ':b' => $b,
        ':b2' => $b, ':a2' => $a,
    ]);
    record(
        (int) $symmetric->fetchColumn() === 1,
        'K6', 'A symmetric relation is stored once regardless of direction',
        ['edges' => (int) $symmetric->fetchColumn()]
    );

    // ---- K7 a directional relation is directional -----------------------------------------
    KnowledgeGraphService::link('writ', $b, 'writ', $a, KnowledgeGraphService::CITES);
    $fromA = $pdo->prepare(
        'SELECT COUNT(*) FROM knowledge_edges
         WHERE relation = :r AND from_id = :a AND to_id = :b'
    );
    $fromA->execute([':r' => KnowledgeGraphService::CITES, ':a' => $a, ':b' => $b]);
    $fromB = $pdo->prepare(
        'SELECT COUNT(*) FROM knowledge_edges
         WHERE relation = :r AND from_id = :b AND to_id = :a'
    );
    $fromB->execute([':r' => KnowledgeGraphService::CITES, ':b' => $b, ':a' => $a]);
    record(
        (int) $fromA->fetchColumn() === 1 && (int) $fromB->fetchColumn() === 1,
        'K7', 'A directional relation is stored per direction, because they are different facts',
        ['a_to_b' => (int) $fromA->fetchColumn(), 'b_to_a' => (int) $fromB->fetchColumn()]
    );

    // ---- K8 traversal finds neighbours and terminates on a cycle ---------------------------
    KnowledgeGraphService::link('writ', $b, 'writ', $c, KnowledgeGraphService::CITES);
    KnowledgeGraphService::link('writ', $c, 'writ', $b, KnowledgeGraphService::CITES);
    $relatedA = KnowledgeGraphService::related('writ', $a, 3, 50);
    $ids = array_column($relatedA, 'id');
    record(
        in_array($b, $ids, true) && in_array($c, $ids, true) && ! in_array($a, $ids, true)
        && count($relatedA) === 2,
        'K8', 'Traversal reaches the neighbours, excludes the origin and terminates on a cycle',
        ['found' => $ids, 'count' => count($relatedA)]
    );
    // One step reaches b, two steps reach c through b, and the cycle b-c
    // terminates. The count is exactly the two reachable subjects.

    $distances = [];
    foreach ($relatedA as $entry) {
        $distances[(int) $entry['id']] = (int) $entry['distance'];
    }
    record(
        ($distances[$b] ?? 0) === 1 && ($distances[$c] ?? 0) === 2,
        'K8b', 'Each reachable subject reports the distance at which it was found',
        ['distances' => $distances]
    );

    // ---- K9 a connected subject reaches further than an unconnected one --------------------
    $isolated = KnowledgeGraphService::related('writ', $lonely, 3, 50);
    record(
        $isolated === [],
        'K9', 'A writ with no edges has no related content',
        ['isolated' => $isolated]
    );

    // ---- K10 deriving hashtag edges connects writs that share a topic ----------------------
    // The test database is not fresh between runs, so any edge a previous run
    // derived between these writs is removed first. Without this the assertion
    // only holds on a clean database, which is exactly how a suite becomes
    // flaky in one environment and green in another.
    $deleted = $pdo->prepare(
        'DELETE FROM knowledge_edges
         WHERE relation = :r
           AND ((from_type = :t AND from_id IN (:i1, :i2, :i3, :i4))
             OR (to_type = :t2 AND to_id IN (:j1, :j2, :j3, :j4)))'
    );
    $deleted->execute([
        ':r' => KnowledgeGraphService::SHARED_HASHTAG, ':t' => 'writ',
        ':i1' => $a, ':i2' => $b, ':i3' => $c, ':i4' => $lonely,
        ':t2' => 'writ', ':j1' => $a, ':j2' => $b, ':j3' => $c, ':j4' => $lonely,
    ]);
    $added = KnowledgeGraphService::deriveHashtagEdges($a, (int) $author);
    $derived = $pdo->prepare(
        'SELECT from_id, to_id FROM knowledge_edges
         WHERE relation = :r AND from_type = :t AND to_type = :t2
           AND (LEAST(from_id, to_id) = :a OR GREATEST(from_id, to_id) = :a)'
    );
    $derived->execute([
        ':r' => KnowledgeGraphService::SHARED_HASHTAG, ':t' => 'writ', ':t2' => 'writ',
        ':a' => $a,
    ]);
    $rows = $derived->fetchAll(PDO::FETCH_ASSOC);
    $partners = [];
    foreach ($rows as $row) {
        $partners[] = (int) $row['from_id'] === $a ? (int) $row['to_id'] : (int) $row['from_id'];
    }
    record(
        $added >= 2 && in_array($b, $partners, true) && in_array($c, $partners, true)
        && ! in_array($lonely, $partners, true),
        'K10', 'Deriving the graph connects writs that share a hashtag and no others',
        ['added' => $added, 'partners' => $partners]
    );

    // ---- K11 re-deriving adds nothing ------------------------------------------------------
    $second = KnowledgeGraphService::deriveHashtagEdges($a, (int) $author);
    $count = $pdo->prepare(
        'SELECT COUNT(*) FROM knowledge_edges WHERE relation = :r'
    );
    $count->execute([':r' => KnowledgeGraphService::SHARED_HASHTAG]);
    record(
        $second === 0,
        'K11', 'Re-deriving the graph adds nothing',
        ['added_again' => $second, 'total_shared_hashtag' => (int) $count->fetchColumn()]
    );

    // ---- K12 a draft sharing the tag is not connected ----------------------------------------
    $draft = $workflow->createDraft((int) $author, 'A draft about #' . $tag);
    $draftId = (int) $draft['id'];
    KnowledgeGraphService::deriveHashtagEdges($a, (int) $author);
    $draftEdges = $pdo->prepare(
        'SELECT COUNT(*) FROM knowledge_edges
         WHERE from_id = :d OR to_id = :d2'
    );
    $draftEdges->execute([':d' => $draftId, ':d2' => $draftId]);
    record(
        (int) $draftEdges->fetchColumn() === 0,
        'K12', 'A draft that shares the hashtag is not connected to the graph',
        ['edges' => (int) $draftEdges->fetchColumn()]
    );

    // ---- K13 an edge is recorded as a domain event addressed to the subject's owner -----------
    $evt = $pdo->prepare(
        "SELECT event_id, name, actor_id, recipient_id, subject_type, subject_id
         FROM domain_events
         WHERE name = :n AND subject_type = :t AND subject_id = :i
         ORDER BY id DESC LIMIT 1"
    );
    $evt->execute([
        ':n' => DomainEvents::KNOWLEDGE_EDGE_CREATED, ':t' => 'writ', ':i' => $a,
    ]);
    $event = $evt->fetch(PDO::FETCH_ASSOC);
    record(
        is_array($event) && (int) $event['recipient_id'] === (int) $author,
        'K13', 'An edge records a domain event addressed to the subject owner',
        ['event' => $event ? ['name' => $event['name'], 'recipient' => $event['recipient_id']] : null]
    );

    // ---- K14 unlinking removes the edge either way --------------------------------------------
    record(
        KnowledgeGraphService::unlink('writ', $a, 'writ', $b, KnowledgeGraphService::CITES) === true
        && KnowledgeGraphService::unlink('writ', $b, 'writ', $a, KnowledgeGraphService::CITES) === true
        && count(KnowledgeGraphService::edges('writ', $b)) >= 1,
        'K14', 'Unlinking in either direction removes the directional edge'
    );

    // ---- K15 the hashtag page no longer shows unpublished content ------------------------------
    $hashtagWrits = Hashtag::findWrits($tag);
    $ids = array_map(static fn ($w) => (int) $w->id, $hashtagWrits);
    record(
        in_array($a, $ids, true) && in_array($b, $ids, true)
        && ! in_array($draftId, $ids, true) && ! in_array($lonely, $ids, true),
        'K15', 'The hashtag page shows only published public writs',
        ['draft_shown' => in_array($draftId, $ids, true), 'lonely_shown' => in_array($lonely, $ids, true), 'count' => count($ids)]
    );

    // ---- K16 counts report per relation ---------------------------------------------------------
    $counts = KnowledgeGraphService::counts('writ', $a);
    record(
        ($counts[KnowledgeGraphService::SHARED_HASHTAG] ?? 0) >= 2
        && ($counts[KnowledgeGraphService::RELATED] ?? 0) === 1,
        'K16', 'Counts are reported per relation for the subject',
        ['counts' => $counts]
    );

    // A directional edge removed in both directions leaves no trace, which is
    // the point of unlinking in either direction.
    record(
        ! isset($counts[KnowledgeGraphService::CITES]),
        'K16b', 'An unlinked relation is absent from the counts',
        ['counts' => $counts]
    );

    // ---- K17 the stored direction of a symmetric edge is one answer, not two -----------------------
    // CI caught a bug here that a local database masked: normalisation by string
    // comparison and by numeric order disagree once two ids have different
    // digit lengths, so a re-derivation counted an edge that already existed.
    // exists() is asserted in both directions against the row actually stored,
    // which is the only authority on the answer.
    $stored = $pdo->prepare(
        'SELECT from_id, to_id FROM knowledge_edges
         WHERE relation = :r AND from_type = :t AND to_type = :t2
           AND ((from_id = :a AND to_id = :b) OR (from_id = :b2 AND to_id = :a2))
         LIMIT 1'
    );
    $stored->execute([
        ':r' => KnowledgeGraphService::SHARED_HASHTAG, ':t' => 'writ', ':t2' => 'writ',
        ':a' => $a, ':b' => $b, ':b2' => $b, ':a2' => $a,
    ]);
    $edge = $stored->fetch(PDO::FETCH_ASSOC);
    record(
        is_array($edge)
        && KnowledgeGraphService::exists('writ', $a, 'writ', $b, KnowledgeGraphService::SHARED_HASHTAG)
        && KnowledgeGraphService::exists('writ', $b, 'writ', $a, KnowledgeGraphService::SHARED_HASHTAG)
        && (int) $edge['from_id'] === min($a, $b)
        && (int) $edge['to_id'] === max($a, $b),
        'K17', 'A symmetric edge is stored in one direction and found from either end',
        ['stored' => $edge, 'a' => $a, 'b' => $b]
    );

    // ---- K18 re-derivation agrees with that same answer ---------------------------------------------
    $again = KnowledgeGraphService::deriveHashtagEdges($a, (int) $author);
    record(
        $again === 0,
        'K18', 'A re-derivation adds nothing when the edge is already stored',
        ['added_again' => $again]
    );

    // ---- K19 the derive switch governs derivation (WZ-AZ-07 / WP-C) ----------------------------------
    // knowledge_graph.derive was registered but enforced nowhere: with the switch
    // off, an internal service call still derived edges. The gate now lives at the
    // service entry point, and this asserts both halves on a fresh pair carrying a
    // tag no other fixture uses: with the switch off, derivation is a no-op and no
    // edge exists; with the switch on, the same pair derives. The edge is checked
    // directly in the table, so the assertion cannot pass on a leftover edge.
    $k19Tag = 'wzk19' . $run;
    $k19X = $writ('A writ about #' . $k19Tag . ' one');
    $k19Y = $writ('A writ about #' . $k19Tag . ' two');

    $k19EdgeExists = static function (int $x, int $y) use ($pdo): bool {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM knowledge_edges
             WHERE relation = :r AND from_type = :t AND to_type = :t2
               AND LEAST(from_id, to_id) = :lo AND GREATEST(from_id, to_id) = :hi'
        );
        $stmt->execute([
            ':r' => KnowledgeGraphService::SHARED_HASHTAG, ':t' => 'writ', ':t2' => 'writ',
            ':lo' => min($x, $y), ':hi' => max($x, $y),
        ]);
        return (int) $stmt->fetchColumn() > 0;
    };

    // Defaults are chosen so a harness failure fails the assertion, not passes it.
    $k19OffAdded = -1;
    $k19OffEdge = true;
    $k19OnAdded = -1;
    $k19OnEdge = false;
    try {
        \App\Services\FeatureSwitches::set('knowledge_graph.derive', false, (int) $author, 'WZ-AZ-07 test: isolate derive', 'WZ-AZ-07');
        $k19OffAdded = KnowledgeGraphService::deriveHashtagEdges($k19Y, (int) $author);
        $k19OffEdge = $k19EdgeExists($k19X, $k19Y);

        \App\Services\FeatureSwitches::set('knowledge_graph.derive', true, (int) $author, 'WZ-AZ-07 test: restore derive', 'WZ-AZ-07');
        $k19OnAdded = KnowledgeGraphService::deriveHashtagEdges($k19Y, (int) $author);
        $k19OnEdge = $k19EdgeExists($k19X, $k19Y);
    } finally {
        \App\Services\FeatureSwitches::set('knowledge_graph.derive', true, (int) $author, 'WZ-AZ-07 test: ensure derive restored', 'WZ-AZ-07');
    }

    record(
        $k19OffAdded === 0 && ! $k19OffEdge && $k19OnAdded >= 1 && $k19OnEdge,
        'K19', 'The derive switch governs derivation: off is a no-op with no edge, on derives the pair',
        [
            'off_added' => $k19OffAdded, 'off_edge' => $k19OffEdge,
            'on_added' => $k19OnAdded, 'on_edge' => $k19OnEdge,
        ]
    );
} catch (Throwable $e) {
    record(false, 'K-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);
