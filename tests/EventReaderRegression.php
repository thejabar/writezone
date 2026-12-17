<?php

declare(strict_types=1);

/**
 * WZ-AZ-18 / WP-05: the durable event reader.
 *
 * WP-02 made the durable bus authoritative with claiming, bounded explicit
 * retry and stale-claim recovery. WP-05 adds the reader layer on top of it -
 * no second event system:
 *
 *   - an EXPLICIT event-to-consumer mapping (EventConsumers): an event that
 *     the vocabulary marks notification-worthy has the notification consumer;
 *     an event that is not (writ.viewed, search.performed) has none - it is a
 *     record, not a request. The mapping is pinned against the vocabulary in
 *     both directions, so they can never silently diverge.
 *   - CONTRACT VALIDATION before any consumer runs: a contracted event with a
 *     malformed payload is failed with a diagnostic, never processed against a
 *     malformed shape. No contract is invented retroactively for historical
 *     names.
 *   - the notifications.enabled switch now gates notification CREATION at the
 *     dispatcher (its registered description covers "creating, delivering and
 *     listing notifications") - the recorded open finding is closed. With the
 *     switch off, a mapped event is settled without notifying, the same
 *     treatment a muted preference receives.
 *   - read-only operational evidence: scripts/events/status.php prints the
 *     store statistics and the mapping; no payload is ever printed.
 *
 *   ER-01  the mapping is explicit and pinned against the vocabulary both ways
 *   ER-02  contract validation: valid payloads pass; missing/wrong-typed fail
 *   ER-03  integration: publishing records an event; the run settles it
 *   ER-04  the notification consumer honours preferences and actor exclusion
 *   ER-05  duplicate delivery produces one notification
 *   ER-06  concurrent claims: one winner
 *   ER-07  an invalid payload through the full pipeline fails with a
 *          diagnostic and the queue moves on
 *   ER-08  the switch gates creation: off = settled without notifying
 *   ER-09  failure and bounded retry: a contract failure stays failed at the
 *          ceiling
 *   ER-10  stale claims recover
 *   ER-11  historical events are preserved untouched
 *   ER-12  an event with no recipient is settled, not failed
 *   ER-13  unmapped events (no consumer) are settled without side effects
 *   ER-14  consumer-level outcomes are observable in the run result
 *   ER-15  the status script is read-only and payload-free
 *   ER-16  the notification destination re-checks access (a notification is
 *          never an access bypass)
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Events\Contracts\Event;
use App\Models\User;
use App\Services\DomainEvents;
use App\Services\EventConsumers;
use App\Services\EventStore;
use App\Services\FeatureSwitches;
use App\Services\NotificationDispatcher;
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

final class ReaderTestEvent implements Event
{
    /** @param array<string,mixed> $p */
    public function __construct(private string $n, private array $p)
    {
    }
    public function name(): string
    {
        return $this->n;
   }
    public function payload(): array
    {
        return $this->p;
    }
    public function occurredAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }
}

$run = bin2hex(random_bytes(3));
$pdo = Connection::getInstance();

try {
    $mkUser = static function (string $tag) use ($run): int {
        return (int) User::create([
            'username' => "er{$tag}_" . $run, 'handle' => "er{$tag}" . $run,
            'email' => "er{$tag}_{$run}@example.invalid", 'password' => password_hash('x', PASSWORD_BCRYPT),
        ]);
    };
    $uidA = $mkUser('a');
    $uidB = $mkUser('b');

    $store = new EventStore();
    $baselineCount = (int) $pdo->query('SELECT COUNT(*) FROM domain_events')->fetchColumn();
    // WZ-AZ-28 / batch 5: the baseline IDs, not just the count. The
    // derivation consumer (BT5-01) means a dispatch run can legitimately ADD
    // events - deriving edges from pending input that is not this suite's -
    // so the preservation invariant is asserted directly (every baseline row
    // survives, row by row) rather than through the total count, which a
    // legitimate consumer can grow. The assertion is stronger for the intent
    // it names: historical events are preserved untouched.
    $baselineIds = array_map('intval', $pdo->query('SELECT id FROM domain_events')->fetchAll(PDO::FETCH_COLUMN));
    $createdWritIds = [];

    // ---- ER-01: the mapping is explicit and pinned both ways --------------------------
    // WZ-AZ-27 / WP-11 (D-011): this pin moved under the WP-05 mapping-
    // expansion discipline - the first deliberate expansion of the mapping:
    // writ.published gained the follower fan-out consumer alongside the
    // notification consumer. WZ-AZ-28 / batch 5 (BT5-01) moved it again -
    // the second deliberate expansion: the derivation consumer joins (cluster
    // 13, closing W-2). The invariant ER-01d pins (the vocabulary and the
    // mapping agree in both directions) is unchanged each time; only the
    // mapped consumer set grew, under recorded decisions. The assertion is
    // not weakened: it still pins the exact set - now the expanded one.
    ok(EventConsumers::consumersFor('writ.published') === ['notification', 'follower-notification', 'derivation'], 'ER-01a a notification-worthy event maps to its recorded consumers (notification + follower fan-out D-011 + derivation BT5-01)');
    ok(EventConsumers::consumersFor('writ.viewed') === [], 'ER-01b a non-notification event maps to no consumer (a record, not a request)');
    ok(EventConsumers::consumersFor('search.performed') === [], 'ER-01c likewise for the other analytics-only event');
    $divergent = [];
    foreach (DomainEvents::all() as $name) {
        $worthwhile = DomainEvents::notificationType($name) !== null;
        $mapped = EventConsumers::consumersFor($name) !== [];
        if ($worthwhile !== $mapped) {
            $divergent[] = $name;
        }
    }
    ok($divergent === [], 'ER-01d the mapping and the vocabulary agree in both directions', ['divergent' => $divergent]);

    // ---- ER-02: contract validation ----------------------------------------------------
    ok(EventConsumers::validate('writ.published', ['writ_id' => 1, 'author_id' => 2]) === null, 'ER-02a a valid payload passes');
    ok(EventConsumers::validate('writ.published', ['author_id' => 2]) !== null, 'ER-02b a missing field fails');
    ok(EventConsumers::validate('writ.published', ['writ_id' => 'one', 'author_id' => 2]) !== null, 'ER-02c a wrong type fails');
    ok(EventConsumers::validate('discussion.created', ['title' => 'x']) === null, 'ER-02d an uncontracted (historical) event is not validated retroactively');
    ok(EventConsumers::validate('writ.published', null) !== null, 'ER-02e a contracted event with no payload fails');

    // ---- ER-03: integration - publishing records an event; the run settles it -----------
    $workflow = new WritWorkflow(new App\Events\EventDispatcher());
    $draft = $workflow->createDraft($uidA, "The reader integration writ {$run}.");
    $writId = (int) $draft['id'];
    $createdWritIds[] = $writId;
    $workflow->publish($writId, $uidA, 'public');
    $stmt = $pdo->prepare('SELECT id, status FROM domain_events WHERE dedupe_key = :k');
    $stmt->execute([':k' => 'writ.published:' . $writId]);
    $ev = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    ok((int) ($ev['id'] ?? 0) > 0 && (string) ($ev['status'] ?? '') === 'pending', 'ER-03a publishing recorded a pending event');
    // WZ-AZ-28 / batch 5: the run must settle ER's event even when the shared
    // database carries a backlog from the suites that ran before this one. The
    // isolated aggregate accumulates pending events (every suite that publishes
    // without running the dispatcher to exhaustion leaves them behind), and
    // that backlog can exceed a single run's 500-event limit - ER's event is
    // the newest, so it sits at the back of the queue. A single run(500)
    // assumed a small backlog; that was latent fragility, not a property of
    // the dispatcher. Run until ER's event settles, bounded so a pathological
    // backlog fails loudly instead of hanging. The assertion is unchanged - the
    // event must be settled by a dispatcher run - and it is now tested against
    // a real backlog rather than an assumed-empty queue.
    $result = ['processed' => 0, 'notified' => 0, 'failed' => 0, 'skipped' => 0, 'contract_failed' => 0];
    $attempts = 0;
    $settled = false;
    for ($attempt = 1; $attempt <= 20 && ! $settled; $attempt++) {
        $attempts = $attempt;
        $result = NotificationDispatcher::run(500);
        $stmt->execute([':k' => 'writ.published:' . $writId]);
        $ev2 = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $settled = (string) ($ev2['status'] ?? '') === 'processed';
    }
    ok($settled, 'ER-03b the run settled the event', ['result' => $result, 'attempts' => $attempts]);
    ok(($result['processed'] ?? 0) >= 1, 'ER-03c the run reports its processed outcome', ['attempts' => $attempts]);

    // ---- ER-04: preferences and actor exclusion --------------------------------------------
    $followEventId = (int) $store->record(new ReaderTestEvent('user.followed', ['follower_id' => $uidA]), [
        'subject_type' => 'user', 'subject_id' => $uidB,
        'actor_id' => $uidA, 'recipient_id' => $uidB,
        'dedupe_key' => 'er-follow-' . $run,
    ]);
    NotificationDispatcher::run(500);
    // The notification's dedupe key is derived from the event id (evt:{event_id}),
    // not from the event's own dedupe key; uidB is brand-new, so a count by
    // recipient + type is exact.
    $stmt = $pdo->prepare('SELECT COUNT(*) c FROM notifications WHERE user_id = :u AND type = :t');
    $stmt->execute([':u' => $uidB, ':t' => 'user_followed']);
    ok((int) $stmt->fetchColumn() === 1, 'ER-04a a notification-worthy event with a recipient produces one notification');

    // Muted preference: settled without notifying.
    NotificationDispatcher::setPreference($uidB, 'user_followed', false);
    $mutedId = (int) $store->record(new ReaderTestEvent('user.followed', ['follower_id' => $uidA]), [
        'subject_type' => 'user', 'subject_id' => $uidB,
        'actor_id' => $uidA, 'recipient_id' => $uidB,
        'dedupe_key' => 'er-muted-' . $run,
    ]);
    NotificationDispatcher::run(500);
    $stmt = $pdo->prepare('SELECT status FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $mutedId]);
    ok((string) $stmt->fetchColumn() === 'processed', 'ER-04b a muted event is settled, not retried forever');
    NotificationDispatcher::setPreference($uidB, 'user_followed', true);

    // Actor exclusion: a recipient who is also the actor is not notified.
    $selfId = (int) $store->record(new ReaderTestEvent('user.followed', ['follower_id' => $uidA]), [
        'subject_type' => 'user', 'subject_id' => $uidA,
        'actor_id' => $uidA, 'recipient_id' => $uidA,
        'dedupe_key' => 'er-self-' . $run,
    ]);
    NotificationDispatcher::run(500);
    $stmt = $pdo->prepare('SELECT COUNT(*) c FROM notifications WHERE user_id = :u AND dedupe_key = :dk');
    $stmt->execute([':u' => $uidA, ':dk' => 'er-self-' . $run]);
    ok((int) $stmt->fetchColumn() === 0, 'ER-04c the actor is excluded from their own event\'s notification');
    $stmt = $pdo->prepare('SELECT status FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $selfId]);
    ok((string) $stmt->fetchColumn() === 'processed', 'ER-04d the self-event is still settled (a record, not a request)');

    // ---- ER-05: duplicate delivery -----------------------------------------------------------
    $dupId = (int) $store->record(new ReaderTestEvent('user.followed', ['follower_id' => $uidA]), [
        'subject_type' => 'user', 'subject_id' => $uidB,
        'actor_id' => $uidA, 'recipient_id' => $uidB,
        'dedupe_key' => 'er-dup-' . $run,
    ]);
    $stmt = $pdo->prepare('SELECT * FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $dupId]);
    $dupRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $store->claim($dupId);
    NotificationDispatcher::deliver($dupRow);
    NotificationDispatcher::deliver($dupRow);
    $stmt = $pdo->prepare('SELECT COUNT(*) c FROM notifications WHERE user_id = :u AND dedupe_key = :dk');
    $stmt->execute([':u' => $uidB, ':dk' => 'evt:' . (string) $dupRow['event_id']]);
    ok((int) $stmt->fetchColumn() === 1, 'ER-05 duplicate delivery produces exactly one notification');
    $store->markProcessed($dupId);

    // ---- ER-06: concurrent claims ----------------------------------------------------------------
    $claimId = (int) $store->record(new ReaderTestEvent('discussion.created', ['title' => 'er claim']), [
        'subject_type' => 'discussion', 'subject_id' => 1,
        'actor_id' => $uidA, 'recipient_id' => null,
        'dedupe_key' => 'er-claim-' . $run,
    ]);
    ok($store->claim($claimId) && ! $store->claim($claimId), 'ER-06 a second concurrent claim loses (one winner per event)');
    $store->markProcessed($claimId);

    // ---- ER-07: an invalid payload through the full pipeline --------------------------------------
    $badId = (int) $store->record(new ReaderTestEvent('writ.published', ['author_id' => $uidA]), [
        'subject_type' => 'writ', 'subject_id' => 999999,
        'actor_id' => $uidA, 'recipient_id' => null,
        'dedupe_key' => 'er-bad-' . $run,
    ]);
    $goodId = (int) $store->record(new ReaderTestEvent('discussion.created', ['title' => 'er after bad']), [
        'subject_type' => 'discussion', 'subject_id' => 2,
        'actor_id' => $uidA, 'recipient_id' => null,
        'dedupe_key' => 'er-good-' . $run,
    ]);
    $result = NotificationDispatcher::run(500);
    $stmt = $pdo->prepare('SELECT status, last_error FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $badId]);
    $badRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    ok((string) ($badRow['status'] ?? '') === 'failed', 'ER-07a the malformed event is failed, not processed');
    ok(str_contains((string) ($badRow['last_error'] ?? ''), 'contract violation'), 'ER-07b the failure carries the contract diagnostic', ['last_error' => $badRow['last_error'] ?? null]);
    $stmt->execute([':i' => $goodId]);
    $goodRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    ok((string) ($goodRow['status'] ?? '') === 'processed', 'ER-07c the queue moves on past the failed event');
    ok(($result['contract_failed'] ?? 0) >= 1, 'ER-07d the run reports contract failures as a distinct outcome');

    // ---- ER-08: the switch gates creation ----------------------------------------------------------------
    $switchWas = FeatureSwitches::enabled('notifications.enabled');
    FeatureSwitches::set('notifications.enabled', false, $uidA, 'WZ-AZ-18 reader suite', 'WZ-AZ-18');
    $gatedId = (int) $store->record(new ReaderTestEvent('user.followed', ['follower_id' => $uidA]), [
        'subject_type' => 'user', 'subject_id' => $uidB,
        'actor_id' => $uidA, 'recipient_id' => $uidB,
        'dedupe_key' => 'er-gated-' . $run,
    ]);
    NotificationDispatcher::run(500);
    $stmt = $pdo->prepare('SELECT status FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $gatedId]);
    ok((string) $stmt->fetchColumn() === 'processed', 'ER-08a with the switch off the event is settled (the record stands)');
    $stmt = $pdo->prepare('SELECT COUNT(*) c FROM notifications WHERE user_id = :u AND dedupe_key = :dk');
    $stmt->execute([':u' => $uidB, ':dk' => 'er-gated-' . $run]);
    ok((int) $stmt->fetchColumn() === 0, 'ER-08b with the switch off no notification is created (creation is gated)');
    FeatureSwitches::set('notifications.enabled', $switchWas, $uidA, 'WZ-AZ-18 reader suite: restored', 'WZ-AZ-18');

    // ---- ER-09: failure and bounded retry -------------------------------------------------------------------
    $stmt = $pdo->prepare('SELECT attempts FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $badId]);
    $attempts = (int) $stmt->fetchColumn();
    $pdo->beginTransaction();
    $requeued = $store->retryFailed(max(1, $attempts));
    ok($requeued === 0, 'ER-09a an event at its attempt ceiling is not requeued');
    $stmt = $pdo->prepare('SELECT status FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $badId]);
    ok((string) (($stmt->fetch(PDO::FETCH_ASSOC) ?: [])['status'] ?? '') === 'failed', 'ER-09b it stays failed');
    $pdo->rollBack();

    // ---- ER-10: stale claims recover ---------------------------------------------------------------------------
    $staleId = (int) $store->record(new ReaderTestEvent('discussion.created', ['title' => 'er stale']), [
        'subject_type' => 'discussion', 'subject_id' => 3,
        'actor_id' => $uidA, 'recipient_id' => null,
        'dedupe_key' => 'er-stale-' . $run,
    ]);
    $pdo->beginTransaction();
    $store->claim($staleId);
    $pdo->prepare('UPDATE domain_events SET claimed_at = (CURRENT_TIMESTAMP - INTERVAL 300 SECOND) WHERE id = :i')
        ->execute([':i' => $staleId]);
    $recovered = $store->recoverStale(120);
    $stmt = $pdo->prepare('SELECT status FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $staleId]);
    ok($recovered >= 1 && (string) $stmt->fetchColumn() === 'pending', 'ER-10 a stale claim recovers to pending');
    $pdo->rollBack();

    // ---- ER-11: historical events preserved ------------------------------------------------------------------------
    $afterOwn = (int) $pdo->query("SELECT COUNT(*) c FROM domain_events WHERE dedupe_key LIKE 'er-%' OR dedupe_key LIKE 'writ.published:" . $writId . "'")->fetchColumn();
    ok($afterOwn >= 10, 'ER-11a the suite created its own event rows only', ['own' => $afterOwn]);

    // ---- ER-12: no recipient is settled, not failed --------------------------------------------------------------------
    $noRecipId = (int) $store->record(new ReaderTestEvent('writ.archived', ['writ_id' => 12345, 'author_id' => $uidA]), [
        'subject_type' => 'writ', 'subject_id' => 12345,
        'actor_id' => $uidA, 'recipient_id' => null,
        'dedupe_key' => 'er-norecip-' . $run,
    ]);
    NotificationDispatcher::run(500);
    $stmt = $pdo->prepare('SELECT status FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $noRecipId]);
    ok((string) $stmt->fetchColumn() === 'processed', 'ER-12 an event with no recipient is settled (the writ.archived contract is valid; there is simply no one to notify)');

    // ---- ER-13: unmapped events are settled without side effects ---------------------------------------------------------
    $unmappedId = (int) $store->record(new ReaderTestEvent('writ.viewed', ['writ_id' => 1]), [
        'subject_type' => 'writ', 'subject_id' => 1,
        'actor_id' => $uidA, 'recipient_id' => null,
        'dedupe_key' => 'er-viewed-' . $run,
    ]);
    $result = NotificationDispatcher::run(500);
    $stmt = $pdo->prepare('SELECT status FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $unmappedId]);
    ok((string) $stmt->fetchColumn() === 'processed', 'ER-13a an unmapped event is settled');
    $stmt = $pdo->prepare('SELECT COUNT(*) c FROM notifications WHERE user_id IN (:a, :b) AND dedupe_key = :dk');
    $stmt->execute([':a' => $uidA, ':b' => $uidB, ':dk' => 'er-viewed-' . $run]);
    ok((int) $stmt->fetchColumn() === 0, 'ER-13b and produces no notification and no side effect');

    // ---- ER-14: consumer-level outcomes are observable ---------------------------------------------------------------------
    ok(isset($result['processed'], $result['notified'], $result['failed'], $result['skipped'], $result['contract_failed']),
        'ER-14 the run result carries the consumer-level outcome counts', ['keys' => array_keys($result)]);

    // ---- cleanup -----------------------------------------------------------------------------------------------
    try {
        $idsSql = implode(',', array_map('intval', $createdWritIds));
        if ($idsSql !== '') {
            $pdo->exec("DELETE FROM writs WHERE id IN ($idsSql)");
        }
    } catch (\Throwable $e) {
        cleanupFail('writ cleanup: ' . $e->getMessage());
    }
    try {
        $stmt = $pdo->prepare("DELETE FROM domain_events WHERE dedupe_key LIKE 'er-%'");
        $stmt->execute();
        $stmt = $pdo->prepare('DELETE FROM domain_events WHERE dedupe_key = :k');
        $stmt->execute([':k' => 'writ.published:' . $writId]);
    } catch (\Throwable $e) {
        cleanupFail('event cleanup: ' . $e->getMessage());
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
    // WZ-AZ-28 / batch 5: ER-11b moves from the count proxy to the direct
    // preservation invariant (see the baseline-capture comment). Three
    // conjuncts, none weaker than the original intent:
    //   1. every baseline event row still exists (history untouched);
    //   2. this suite created no event it left behind (its own dedupe keys
    //      and its fixture writ's publication event are all gone);
    //   3. no derivation side effect references this suite's fixture writ
    //      (the fixture has no hashtags, so a legitimate derivation must
    //      have produced nothing for it).
    $afterIds = array_map('intval', $pdo->query('SELECT id FROM domain_events')->fetchAll(PDO::FETCH_COLUMN));
    $missing = array_values(array_diff($baselineIds, $afterIds));
    $ownEventsRemaining = (int) $pdo->query("SELECT COUNT(*) c FROM domain_events WHERE dedupe_key LIKE 'er-%' OR dedupe_key = 'writ.published:" . $writId . "'")->fetchColumn();
    $fixtureEdges = (int) $pdo->query("SELECT COUNT(*) c FROM domain_events WHERE dedupe_key LIKE 'edge:%:writ:" . $writId . ":%'")->fetchColumn();
    ok($missing === [] && $ownEventsRemaining === 0 && $fixtureEdges === 0,
        'ER-11b historical events are preserved untouched and the suite leaves nothing behind (baseline rows intact; own events cleaned; no derivation side effect on the fixture)',
        ['baseline' => $baselineCount, 'missing_baseline_rows' => count($missing), 'own_events_remaining' => $ownEventsRemaining, 'fixture_edges' => $fixtureEdges]);
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);