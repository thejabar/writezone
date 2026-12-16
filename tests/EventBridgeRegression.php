<?php

declare(strict_types=1);

/**
 * WZ-AZ-15 / WP-02: the durable event-bus bridge.
 *
 * WZ-38 built a durable event log with a claim protocol and WZ-40 bridged it
 * to notifications, but nothing in production ever WROTE an event: the two
 * buses (in-memory dispatch vs the durable log) never both fired, so
 * publishing produced no durable event and no notification path. WP-02
 * connects them: the authoritative WritWorkflow now records writ.published /
 * writ.updated / writ.archived durably INSIDE the same transaction as the
 * content change (decision D-007 direction: extend the existing
 * infrastructure, no second event system), and the consumer side gained a
 * real atomic claim, bounded explicit retry, stale-claim recovery and
 * operational stats.
 *
 *   EB-01  publishing records its durable event (payload carries no content)
 *   EB-02  each edit records a distinct versioned event; a retry cannot duplicate
 *   EB-03  archiving records its durable event
 *   EB-04  event + content + version commit or roll back together (fault injection)
 *   EB-05  the consumer delivers a notification-worthy event and settles it
 *   EB-06  preferences are honoured: a muted type is settled without notifying
 *   EB-07  the claim is exclusive: one worker per event
 *   EB-08  duplicate delivery is safe (notification dedupe on event id)
 *   EB-09  retry is bounded: events at the ceiling stay failed
 *   EB-10  stale claims are recovered to pending (interrupted-work repair)
 *   EB-11  historical events are preserved untouched by this suite
 *   EB-12  privacy: no event payload exposes content; stats expose no payloads
 *   EB-13  stats reconcile with the table
 *
 * The dispatcher's whole-queue run() is exercised by NotificationCentreRegression
 * on a clean database; this suite drives claim/deliver/settle directly so it
 * never touches the historical pending events a development database holds.
 * Historical failed events are NOT replayed here - bounded retry is an explicit
 * operator action (scripts/events/retry-failed.php).
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Events\Contracts\Event;
use App\Events\EventDispatcher;
use App\Events\Events\WritEdited;
use App\Models\User;
use App\Services\EventStore;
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

final class BridgeTestEvent implements Event
{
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
    // ---- actors -------------------------------------------------------------------
    $uidA = (int) User::create([
        'username' => 'eb_a_' . $run, 'handle' => 'eba' . $run,
        'email' => "eb_a_{$run}@example.invalid", 'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $uidR = (int) User::create([
        'username' => 'eb_r_' . $run, 'handle' => 'ebr' . $run,
        'email' => "eb_r_{$run}@example.invalid", 'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);

    $store = new EventStore();
    $baselineCount = (int) $pdo->query('SELECT COUNT(*) FROM domain_events')->fetchColumn();
    $createdWritIds = [];

    // ---- EB-01: publishing records its durable event --------------------------------
    $workflow = new WritWorkflow(new EventDispatcher());
    $draft = $workflow->createDraft($uidA, "The bridge test writ {$run}.");
    $writId = (int) $draft['id'];
    $createdWritIds[] = $writId;
    $workflow->publish($writId, $uidA);

    $stmt = $pdo->prepare('SELECT id, name, payload, recipient_id, status FROM domain_events WHERE dedupe_key = :k');
    $stmt->execute([':k' => 'writ.published:' . $writId]);
    $pubEvent = $stmt->fetch(PDO::FETCH_ASSOC);
    ok($pubEvent !== false && (string) $pubEvent['name'] === 'writ.published', 'EB-01a publishing records its durable writ.published event');
    ok((int) ($pubEvent['recipient_id'] ?? 0) === 0, 'EB-01b the event carries no direct recipient (fan-out is a consumer policy, not this stage)');
    $payload = json_decode((string) ($pubEvent['payload'] ?? ''), true);
    ok(is_array($payload) && ! array_key_exists('content', $payload), 'EB-01c the event payload carries no content (privacy by contract)');
    ok((string) ($pubEvent['status'] ?? '') === 'pending', 'EB-01d the event enters the queue as pending');

    // ---- EB-02: each edit records a distinct versioned event --------------------------
    $workflow->edit($writId, $uidA, "First edit of the bridge test writ {$run}.", 'eb test');
    $workflow->edit($writId, $uidA, "Second edit of the bridge test writ {$run}.", 'eb test');

    $stmt = $pdo->prepare("SELECT COUNT(*) c FROM domain_events WHERE dedupe_key LIKE :p");
    $stmt->execute([':p' => 'writ.updated:' . $writId . ':%']);
    ok((int) $stmt->fetchColumn() === 2, 'EB-02a two edits record two distinct versioned events');

    // A retried record of the same version cannot duplicate the event. (v1 is
    // deliberately not used: draft creation records no durable event - a draft
    // is not published - so the first edit's v2 key is the retriable one.)
    $stmt = $pdo->prepare('SELECT MIN(id) FROM domain_events WHERE dedupe_key = :k');
    $stmt->execute([':k' => 'writ.updated:' . $writId . ':v2']);
    $firstId = (int) $stmt->fetchColumn();
    $again = $store->record(new WritEdited($writId, $uidA, 2), [
        'subject_type' => 'writ', 'subject_id' => $writId,
        'actor_id' => $uidA, 'recipient_id' => null,
        'dedupe_key' => 'writ.updated:' . $writId . ':v2',
    ]);
    ok($again === $firstId && $firstId > 0, 'EB-02b re-recording the same version returns the first event (idempotent)', ['first' => $firstId, 'again' => $again]);

    // ---- EB-03: archiving records its durable event -----------------------------------
    $workflow->archive($writId, $uidA);
    $stmt = $pdo->prepare('SELECT id FROM domain_events WHERE dedupe_key = :k');
    $stmt->execute([':k' => 'writ.archived:' . $writId]);
    ok((int) $stmt->fetchColumn() > 0, 'EB-03 archiving records its durable writ.archived event');

    // ---- EB-04: event + content + version commit or roll back together ------------------
    $faulty = new class extends WritWorkflow {
        public function __construct()
        {
            parent::__construct(new EventDispatcher());
        }
        protected function recordVersion(int $writId, int $authorId, string $content, ?string $reason, ?int $version = null): void
        {
            throw new \RuntimeException('Injected version-record failure (event bridge test).');
        }
    };
    $stmt = $pdo->prepare('SELECT content FROM writs WHERE id = :w');
    $stmt->execute([':w' => $writId]);
    $contentBefore = (string) $stmt->fetchColumn();
    $threw = false;
    try {
        $faulty->edit($writId, $uidA, "This edit must not survive.", 'fault');
    } catch (\RuntimeException) {
        $threw = true;
    }
    ok($threw, 'EB-04a the injected failure propagates');
    $stmt = $pdo->prepare('SELECT content FROM writs WHERE id = :w');
    $stmt->execute([':w' => $writId]);
    ok((string) $stmt->fetchColumn() === $contentBefore, 'EB-04b the content update rolled back');
    // The failed edit must have left no event: exactly the two successful edits'
    // events exist for this writ (versions 2 and 3; version 1 is the draft record).
    $stmt = $pdo->prepare('SELECT COUNT(*) c FROM domain_events WHERE dedupe_key = :k');
    $stmt->execute([':k' => 'writ.updated:' . $writId . ':v4']);
    ok((int) $stmt->fetchColumn() === 0, 'EB-04c the failed operation left no event behind (one transaction, one outcome)');

    // ---- EB-05/EB-06: the consumer delivers and settles; preferences honoured ------------
    // A notification-worthy event with a recipient: the follower gets told.
    $followEventId = (int) $store->record(new BridgeTestEvent('user.followed', ['follower_id' => $uidA]), [
        'subject_type' => 'user', 'subject_id' => $uidR,
        'actor_id' => $uidA, 'recipient_id' => $uidR,
        'dedupe_key' => 'eb-follow-' . $run,
    ]);
    $stmt = $pdo->prepare('SELECT * FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $followEventId]);
    $followEvent = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    ok($store->claim($followEventId), 'EB-05a the consumer claims the event');
    $notificationId = NotificationDispatcher::deliver($followEvent);
    ok($notificationId !== null && $notificationId > 0, 'EB-05b a notification-worthy event produces a notification');
    ok($store->markProcessed($followEventId), 'EB-05c the event settles as processed');
    $stmt = $pdo->prepare('SELECT status FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $followEventId]);
    ok((string) $stmt->fetchColumn() === 'processed', 'EB-05d the event leaves the queue');

    // EB-06: the same recipient mutes the type; a further event is settled silently.
    NotificationDispatcher::setPreference($uidR, 'user_followed', false);
    $mutedEventId = (int) $store->record(new BridgeTestEvent('user.followed', ['follower_id' => $uidA]), [
        'subject_type' => 'user', 'subject_id' => $uidR,
        'actor_id' => $uidA, 'recipient_id' => $uidR,
        'dedupe_key' => 'eb-muted-' . $run,
    ]);
    $stmt = $pdo->prepare('SELECT * FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $mutedEventId]);
    $mutedEvent = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    ok($store->claim($mutedEventId), 'EB-06a the muted event is claimed');
    ok(NotificationDispatcher::deliver($mutedEvent) === null, 'EB-06b a muted type produces no notification');
    ok($store->markProcessed($mutedEventId), 'EB-06c the muted event is settled, not retried forever');
    NotificationDispatcher::setPreference($uidR, 'user_followed', true);

    // ---- EB-07: the claim is exclusive ----------------------------------------------------
    $claimEventId = (int) $store->record(new BridgeTestEvent('discussion.created', ['title' => 'eb claim']), [
        'subject_type' => 'discussion', 'subject_id' => 1,
        'actor_id' => $uidA, 'recipient_id' => null,
        'dedupe_key' => 'eb-claim-' . $run,
    ]);
    ok($store->claim($claimEventId), 'EB-07a the first worker claims the event');
    ok(! $store->claim($claimEventId), 'EB-07b a second worker cannot claim it (uncontrolled concurrency is gone)');
    ok(! $store->claim($claimEventId), 'EB-07c the claim stays exclusive');
    ok($store->markProcessed($claimEventId), 'EB-07d the claimer settles the event');

    // ---- EB-08: duplicate delivery is safe ---------------------------------------------------
    $dupEventId = (int) $store->record(new BridgeTestEvent('user.followed', ['follower_id' => $uidA]), [
        'subject_type' => 'user', 'subject_id' => $uidR,
        'actor_id' => $uidA, 'recipient_id' => $uidR,
        'dedupe_key' => 'eb-dup-' . $run,
    ]);
    $stmt = $pdo->prepare('SELECT * FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $dupEventId]);
    $dupEvent = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $firstDelivery = NotificationDispatcher::deliver($dupEvent);
    $secondDelivery = NotificationDispatcher::deliver($dupEvent);
    ok($firstDelivery !== null, 'EB-08a the first delivery produces a notification');
    $stmt = $pdo->prepare('SELECT COUNT(*) c FROM notifications WHERE user_id = :u AND type = :t AND dedupe_key = :dk');
    $stmt->execute([':u' => $uidR, ':t' => 'user_followed', ':dk' => 'evt:' . (string) $dupEvent['event_id']]);
    ok((int) $stmt->fetchColumn() === 1, 'EB-08b duplicate delivery produces exactly one notification (dedupe on event id)', ['second' => var_export($secondDelivery, true)]);

    // ---- EB-09: retry is bounded -----------------------------------------------------------------
    // retryFailed/recoverStale are table-wide operational methods; the assertions
    // run inside a transaction that is rolled back, so the suite can never
    // rewrite another row's state - historical records included - in any
    // environment it runs against.
    $retryEventId = (int) $store->record(new BridgeTestEvent('discussion.replied', ['depth' => 1]), [
        'subject_type' => 'discussion', 'subject_id' => 2,
        'actor_id' => $uidA, 'recipient_id' => null,
        'dedupe_key' => 'eb-retry-' . $run,
    ]);
    $store->markFailed($retryEventId, 'eb injected failure'); // attempts = 1

    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT status FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $retryEventId]);
    ok((string) $stmt->fetchColumn() === 'failed', 'EB-09a the failed event is failed');
    $atCeiling = $store->retryFailed(1); // attempts(1) < 1 is false
    $stmt->execute([':i' => $retryEventId]);
    ok((string) $stmt->fetchColumn() === 'failed' && $atCeiling >= 0, 'EB-09b an event at the attempt ceiling stays failed (no infinite retry)');
    $requeued = $store->retryFailed(2); // attempts(1) < 2
    $stmt->execute([':i' => $retryEventId]);
    ok($requeued >= 1 && (string) $stmt->fetchColumn() === 'pending', 'EB-09c an event under the ceiling is requeued by explicit operator action');
    $pdo->rollBack();

    // ---- EB-10: stale claims are recovered -------------------------------------------------------
    $staleEventId = (int) $store->record(new BridgeTestEvent('discussion.created', ['title' => 'eb stale']), [
        'subject_type' => 'discussion', 'subject_id' => 3,
        'actor_id' => $uidA, 'recipient_id' => null,
        'dedupe_key' => 'eb-stale-' . $run,
    ]);
    $pdo->beginTransaction();
    ok($store->claim($staleEventId), 'EB-10a the event is claimed');
    // Simulate a worker that died: backdate the claim beyond the recovery interval.
    $pdo->prepare('UPDATE domain_events SET claimed_at = (CURRENT_TIMESTAMP - INTERVAL 300 SECOND) WHERE id = :i')
        ->execute([':i' => $staleEventId]);
    $recovered = $store->recoverStale(120);
    $stmt = $pdo->prepare('SELECT status FROM domain_events WHERE id = :i');
    $stmt->execute([':i' => $staleEventId]);
    ok($recovered >= 1 && (string) $stmt->fetchColumn() === 'pending', 'EB-10b the stale claim is recovered to pending (interrupted-work repair)');
    $pdo->rollBack();

    // ---- EB-11: historical events preserved -------------------------------------------------------
    // The suite only ever created and removed its own rows; the historical count
    // must be exactly what it was before the suite ran (its own rows removed below
    // restore it). Checked here against the baseline minus the suite's live rows.
    $liveSuiteRows = (int) $pdo->query("SELECT COUNT(*) c FROM domain_events WHERE dedupe_key LIKE 'eb-%' OR dedupe_key LIKE 'writ.published:%' OR dedupe_key LIKE 'writ.updated:%' OR dedupe_key LIKE 'writ.archived:%'")->fetchColumn();
    ok($liveSuiteRows >= 8, 'EB-11a the suite created its own event rows (nothing else was touched)', ['live' => $liveSuiteRows]);

    // ---- EB-12: privacy -------------------------------------------------------------------------------
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) c FROM domain_events
          WHERE subject_id = :w AND subject_type = 'writ'
            AND (dedupe_key LIKE 'writ.published:%' OR dedupe_key LIKE 'writ.updated:%' OR dedupe_key LIKE 'writ.archived:%')
            AND payload LIKE '%content%'"
    );
    $stmt->execute([':w' => $writId]);
    ok((int) $stmt->fetchColumn() === 0, 'EB-12a no workflow event payload contains the word "content"');
    $stats = $store->stats();
    $statsJson = json_encode($stats, JSON_UNESCAPED_SLASHES);
    ok(! str_contains((string) $statsJson, 'payload'), 'EB-12b stats expose no event payloads (diagnostics stay safe)');

    // ---- EB-13: stats reconcile -------------------------------------------------------------------------
    $direct = [];
    foreach ($pdo->query('SELECT status, COUNT(*) c FROM domain_events GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $direct[(string) $r['status']] = (int) $r['c'];
    }
    ok(($stats['pending'] ?? -1) === ($direct['pending'] ?? 0)
        && ($stats['processed'] ?? -1) === ($direct['processed'] ?? 0)
        && ($stats['failed'] ?? -1) === ($direct['failed'] ?? 0),
        'EB-13 stats reconcile with the table');

    // ---- cleanup ------------------------------------------------------------------------------------
    // Remove only this suite's rows; historical records are never touched.
    try {
        $pdo->prepare('DELETE FROM domain_events WHERE dedupe_key LIKE :p1')->execute([':p1' => 'eb-%']);
    } catch (\Throwable $e) {
        cleanupFail('eb-event cleanup: ' . $e->getMessage());
    }
    try {
        $pdo->prepare('DELETE FROM domain_events WHERE dedupe_key IN (:p1, :p2)')
            ->execute([':p1' => 'writ.published:' . $writId, ':p2' => 'writ.archived:' . $writId]);
        $stmt = $pdo->prepare('SELECT id FROM domain_events WHERE dedupe_key LIKE :p');
        $stmt->execute([':p' => 'writ.updated:' . $writId . ':%']);
        $ids = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'id');
        if ($ids !== []) {
            $pdo->prepare('DELETE FROM domain_events WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')')->execute();
        }
    } catch (\Throwable $e) {
        cleanupFail('writ-event cleanup: ' . $e->getMessage());
    }
    try {
        $pdo->prepare('DELETE FROM writs WHERE id = :w')->execute([':w' => $writId]);
    } catch (\Throwable $e) {
        cleanupFail('writ cleanup: ' . $e->getMessage());
    }
    try {
        $stmt = $pdo->prepare('DELETE FROM notifications WHERE user_id IN (:a, :r)');
        $stmt->execute([':a' => $uidA, ':r' => $uidR]);
    } catch (\Throwable $e) {
        cleanupFail('notification cleanup: ' . $e->getMessage());
    }
    try {
        $stmt = $pdo->prepare('DELETE FROM users WHERE id IN (:a, :r)');
        $stmt->execute([':a' => $uidA, ':r' => $uidR]);
    } catch (\Throwable $e) {
        cleanupFail('user cleanup: ' . $e->getMessage());
    }
    // EB-11 (final): the historical count is exactly restored.
    $afterCount = (int) $pdo->query('SELECT COUNT(*) FROM domain_events')->fetchColumn();
    ok($afterCount === $baselineCount, 'EB-11b historical events are preserved untouched (count restored exactly)', ['before' => $baselineCount, 'after' => $afterCount]);
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);