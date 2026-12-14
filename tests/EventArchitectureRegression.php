<?php

declare(strict_types=1);

/**
 * WZ-38 Stage 1: domain-event foundation tests.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Events\Contracts\Event;
use App\Models\User;
use App\Services\EventStore;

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

final class TestEvent implements Event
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
        return new \DateTimeImmutable('2026-12-14 00:00:00');
    }
}

function mk(string $l): int
{
    $h = 'wze' . $l . bin2hex(random_bytes(3));
    return User::create([
        'username' => $h, 'handle' => $h, 'email' => $h . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
}

try {
    $actor = mk('actor');
    $recipient = mk('recipient');
    $store = new EventStore();
    $subject = 12345;
    // Run-unique keys: the suite must be green on every run, not only the first.
    $run = bin2hex(random_bytes(4));

    // ---- E1 an event can be recorded ----------------------------------
    $id1 = $store->record(new TestEvent('discussion.created', ['title' => 'hello']), [
        'subject_type' => 'discussion', 'subject_id' => $subject,
        'actor_id' => $actor, 'recipient_id' => $recipient, 'dedupe_key' => 'd1-' . $run,
    ]);
    record($id1 !== null && $id1 > 0, 'E1', 'An event can be recorded');

    // ---- E2 a duplicate dedupe key does not duplicate --------------------
    $id1b = $store->record(new TestEvent('discussion.created', ['title' => 'hello']), [
        'subject_type' => 'discussion', 'subject_id' => $subject,
        'actor_id' => $actor, 'recipient_id' => $recipient, 'dedupe_key' => 'd1-' . $run,
    ]);
    record($id1b === $id1, 'E2', 'Recording the same event twice returns the first id', ['first' => $id1, 'second' => $id1b]);

    // ---- E3 a distinct key is a distinct event ---------------------------
    $id2 = $store->record(new TestEvent('discussion.replied', ['depth' => 2]), [
        'subject_type' => 'discussion', 'subject_id' => $subject,
        'actor_id' => $actor, 'recipient_id' => null, 'dedupe_key' => 'd2-' . $run,
    ]);
    record($id2 !== null && $id2 !== $id1, 'E3', 'A different dedupe key records a new event');

    // ---- E4 pending events are visible ------------------------------------
    // Every pending event, not the newest page: the assertion is about this
    // event's state, so it must not depend on how much history the table holds.
    $pending = $store->pending(PHP_INT_MAX);
    $ids = array_column($pending, 'id');
    record(in_array($id1, $ids, true) && in_array($id2, $ids, true), 'E4', 'Pending events are retrievable');

    // ---- E5 a processed event leaves the pending set ------------------------
    record($store->markProcessed((int) $id1) === true, 'E5', 'An event can be marked processed');
    $pending2 = $store->pending(PHP_INT_MAX);
    $ids2 = array_column($pending2, 'id');
    record(!in_array($id1, $ids2, true) && in_array($id2, $ids2, true), 'E6', 'A processed event leaves the pending set');

    // ---- E7 a second processor cannot reprocess it ---------------------------
    record($store->markProcessed((int) $id1) === false, 'E7', 'A second processor cannot reprocess an event');

    // ---- E8 a failed event records attempts ----------------------------------
    $store->markFailed((int) $id2, 'transient failure');
    $pdo = \Core\Database\Connection::getInstance();
    $q = $pdo->prepare('SELECT status, attempts FROM domain_events WHERE id = :i');
    $q->execute([':i' => $id2]);
    $row = $q->fetch(\PDO::FETCH_ASSOC);
    record($row['status'] === 'failed' && (int) $row['attempts'] === 1, 'E8', 'A failed event records its failure and attempt count',
        ['status' => $row['status'], 'attempts' => $row['attempts']]);

    // ---- E9 a rolled-back transaction leaves no event -------------------------
    $pdo->beginTransaction();
    $store->record(new TestEvent('answer.submitted', ['id' => 9]), [
        'subject_type' => 'answer', 'subject_id' => 9,
        'actor_id' => $actor, 'recipient_id' => $recipient, 'dedupe_key' => 'd3-' . $run,
    ]);
    $pdo->rollBack();
    $q = $pdo->prepare('SELECT COUNT(*) FROM domain_events WHERE dedupe_key = :k');
    $q->execute([':k' => 'd3-' . $run]);
    record((int) $q->fetchColumn() === 0, 'E9', 'A rolled-back transaction leaves no event behind');

    // ---- E10 recipients only see their own events -----------------------------
    $mine = $store->forRecipient($recipient, 50);
    $outsider = mk('out');
    $notMine = $store->forRecipient($outsider, 50);
    record(count($mine) >= 1 && count($notMine) === 0, 'E10', 'A user only sees the events addressed to them',
        ['mine' => count($mine), 'not_mine' => count($notMine)]);

    // ---- E11 event ids are unique ----------------------------------------------
    $ids3 = $pdo->query('SELECT event_id, COUNT(*) c FROM domain_events GROUP BY event_id HAVING c > 1')
        ->fetchAll(\PDO::FETCH_ASSOC);
    record(count($ids3) === 0, 'E11', 'Event identifiers are unique');
} catch (Throwable $e) {
    record(false, 'E-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);