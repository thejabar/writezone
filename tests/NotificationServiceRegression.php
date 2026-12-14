<?php

declare(strict_types=1);

/**
 * WZ-38 Stage 2: notification creation, deduplication and scoped reads.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\User;
use App\Services\DomainEvents;
use App\Services\EventStore;
use App\Services\NotificationService;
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

function mk(string $l): int
{
    $h = 'wzn' . $l . bin2hex(random_bytes(3));
    return User::create([
        'username' => $h, 'handle' => $h, 'email' => $h . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
}

function countWhere(string $sql, array $params): int
{
    $pdo = Connection::getInstance();
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

$run = bin2hex(random_bytes(4));

try {
    $actor = mk('actor');
    $recipient = mk('recipient');
    $stranger = mk('stranger');
    $pdo = Connection::getInstance();

    // ---- N1 the payload columns exist on the live table -------------------
    $cols = $pdo->prepare(
        'SELECT COLUMN_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t
           AND COLUMN_NAME IN (\'reference_type\',\'data\',\'dedupe_key\',\'read_at\')'
    );
    $cols->execute([':t' => 'notifications']);
    $present = array_flip($cols->fetchAll(PDO::FETCH_COLUMN));
    record(
        isset($present['reference_type'], $present['data'], $present['dedupe_key'], $present['read_at']),
        'N1',
        'The Stage 2 columns exist on notifications',
        ['present' => array_keys($present)]
    );

    // ---- N2 a notification can be created with a typed reference and payload --
    $id1 = NotificationService::notify(
        $recipient,
        'reply_created',
        $actor,
        'comment',
        4242,
        ['reply_id' => 77],
        'k1-' . $run
    );
    record($id1 !== null && $id1 > 0, 'N2', 'A notification can be created');

    $row = null;
    if ($id1) {
        $q = $pdo->prepare('SELECT * FROM notifications WHERE id = :i');
        $q->execute([':i' => $id1]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
    }
    record(
        is_array($row)
        && $row['reference_type'] === 'comment'
        && (int) $row['reference_id'] === 4242
        && (int) $row['user_id'] === $recipient
        && (int) $row['actor_id'] === $actor
        && is_array(json_decode((string) $row['data'], true))
        && json_decode((string) $row['data'], true)['reply_id'] === 77
        && $row['dedupe_key'] === 'k1-' . $run
        && (int) $row['is_read'] === 0
        && $row['read_at'] === null,
        'N3',
        'The created row carries its type, reference, payload and dedupe key',
        ['row' => $row ? array_intersect_key($row, array_flip(['reference_type', 'reference_id', 'data', 'dedupe_key', 'is_read', 'read_at'])) : null]
    );

    // ---- N4 a duplicate dedupe key inserts nothing ----------------------------
    $id1b = NotificationService::notify(
        $recipient,
        'reply_created',
        $actor,
        'comment',
        4242,
        ['reply_id' => 77],
        'k1-' . $run
    );
    $rows = countWhere('SELECT COUNT(*) FROM notifications WHERE dedupe_key = :k', [':k' => 'k1-' . $run]);
    record(
        $id1b === $id1 && $rows === 1,
        'N4',
        'A repeated notification with the same key returns the first row',
        ['first' => $id1, 'second' => $id1b, 'rows' => $rows]
    );

    // ---- N5 a distinct key is a distinct notification ---------------------------
    $id2 = NotificationService::notify(
        $recipient,
        'reply_created',
        $actor,
        'comment',
        4243,
        ['reply_id' => 78],
        'k2-' . $run
    );
    record($id2 !== null && $id2 !== $id1, 'N5', 'A different key creates a different notification');

    // ---- N6 nobody is notified about their own action -----------------------------
    $self = NotificationService::notify(
        $actor, 'reply_created', $actor, 'comment', 999,
        [], 'k3-' . $run
    );
    $selfRows = countWhere('SELECT COUNT(*) FROM notifications WHERE dedupe_key = :k', [':k' => 'k3-' . $run]);
    record(
        $self === null && $selfRows === 0,
        'N6',
        'A user is not notified about their own action',
        ['returned' => $self, 'rows' => $selfRows]
    );

    // ---- N7 a notification-worthy event becomes a notification ---------------------
    $evtId = (new EventStore())->record(new class() implements App\Events\Contracts\Event {
        public function name(): string
        {
            return DomainEvents::USER_FOLLOWED;
        }
        public function payload(): array
        {
            return ['follower_id' => 5];
        }
        public function occurredAt(): \DateTimeImmutable
        {
            return new \DateTimeImmutable('2026-12-14 00:00:00');
        }
    }, [
        'subject_type' => 'user', 'subject_id' => $actor,
        'actor_id' => $actor, 'recipient_id' => $recipient, 'dedupe_key' => 'e1-' . $run,
    ]);
    $q = $pdo->prepare('SELECT * FROM domain_events WHERE id = :i');
    $q->execute([':i' => $evtId]);
    $event = $q->fetch(PDO::FETCH_ASSOC);

    $fromEvt = NotificationService::fromDomainEvent((array) $event);
    record(
        $fromEvt !== null && $fromEvt > 0,
        'N7',
        'A notification-worthy domain event produces a notification',
        ['notification_id' => $fromEvt]
    );
    if ($fromEvt) {
        $q = $pdo->prepare('SELECT * FROM notifications WHERE id = :i');
        $q->execute([':i' => $fromEvt]);
        $n = $q->fetch(PDO::FETCH_ASSOC);
        record(
            $n['type'] === 'user_followed'
            && (int) $n['user_id'] === $recipient
            && (int) $n['actor_id'] === $actor
            && $n['reference_type'] === 'user'
            && $n['dedupe_key'] === 'evt:' . $event['event_id']
            && is_array(json_decode((string) $n['data'], true))
            && json_decode((string) $n['data'], true)['follower_id'] === 5
            && json_decode((string) $n['data'], true)['event_id'] === $event['event_id'],
            'N8',
            'The event-driven notification carries the mapped type, subject and payload',
            ['notification' => $n ? array_intersect_key($n, array_flip(['type', 'user_id', 'reference_type', 'dedupe_key', 'data'])) : null]
        );
    }

    // ---- N9 re-processing the same event does not duplicate -------------------------
    $fromEvtAgain = NotificationService::fromDomainEvent((array) $event);
    $evtRows = countWhere(
        'SELECT COUNT(*) FROM notifications WHERE dedupe_key = :k',
        [':k' => 'evt:' . $event['event_id']]
    );
    record(
        $fromEvtAgain === $fromEvt && $evtRows === 1,
        'N9',
        'Re-processing the same event produces no second notification',
        ['first' => $fromEvt, 'again' => $fromEvtAgain, 'rows' => $evtRows]
    );

    // ---- N10 a non-notification event creates nothing -------------------------------
    $neutral = (new EventStore())->record(new class() implements App\Events\Contracts\Event {
        public function name(): string
        {
            return DomainEvents::WRIT_VIEWED;
        }
        public function payload(): array
        {
            return ['writ_id' => 1];
        }
        public function occurredAt(): \DateTimeImmutable
        {
            return new \DateTimeImmutable('2026-12-14 00:00:00');
        }
    }, [
        'subject_type' => 'writ', 'subject_id' => 1,
        'actor_id' => $actor, 'recipient_id' => $recipient, 'dedupe_key' => 'e2-' . $run,
    ]);
    $q = $pdo->prepare('SELECT * FROM domain_events WHERE id = :i');
    $q->execute([':i' => $neutral]);
    $neutralEvent = $q->fetch(PDO::FETCH_ASSOC);
    record(
        NotificationService::fromDomainEvent((array) $neutralEvent) === null,
        'N10',
        'An event that must not notify creates no notification'
    );

    // ---- N11 an event with no recipient creates nothing ----------------------------
    $noRecipient = [
        'event_id' => $event['event_id'], 'name' => DomainEvents::USER_FOLLOWED,
        'actor_id' => $actor, 'recipient_id' => null,
        'subject_type' => 'user', 'subject_id' => $actor, 'payload' => '{}',
    ];
    record(
        NotificationService::fromDomainEvent($noRecipient) === null,
        'N11',
        'An event with no recipient creates no notification'
    );

    // ---- N12 the owner can dismiss one notification ----------------------------------
    record(NotificationService::markRead((int) $id1, $recipient) === true, 'N12', 'The owner can mark one notification read');
    $q = $pdo->prepare('SELECT is_read, read_at FROM notifications WHERE id = :i');
    $q->execute([':i' => $id1]);
    $after = $q->fetch(PDO::FETCH_ASSOC);
    record(
        (int) $after['is_read'] === 1 && $after['read_at'] !== null,
        'N13',
        'The dismissal records when it happened',
        ['is_read' => $after['is_read'], 'read_at' => $after['read_at']]
    );

    // ---- N14 a second dismissal is a no-op -------------------------------------------
    record(NotificationService::markRead((int) $id1, $recipient) === false, 'N14', 'Dismissing a read notification again is a no-op');

    // ---- N15 a stranger cannot dismiss someone else's notification --------------------
    $q = $pdo->prepare('SELECT is_read, read_at FROM notifications WHERE id = :i');
    $q->execute([':i' => $id2]);
    $before = $q->fetch(PDO::FETCH_ASSOC);
    $forged = NotificationService::markRead((int) $id2, $stranger);
    $q->execute([':i' => $id2]);
    $after2 = $q->fetch(PDO::FETCH_ASSOC);
    record(
        $forged === false
        && (int) $after2['is_read'] === (int) $before['is_read']
        && $after2['read_at'] === $before['read_at'],
        'N15',
        "Another user cannot mark someone else's notification read",
        ['returned' => $forged, 'before' => $before, 'after' => $after2]
    );

    // ---- N16 a nonexistent notification is a no-op -------------------------------------
    record(NotificationService::markRead(999999999, $recipient) === false, 'N16', 'Marking a nonexistent notification read is a no-op');

    // ---- N17 the owner's listing returns their own rows only -----------------------------
    $mine = NotificationService::forUser($recipient, 50);
    $others = NotificationService::forUser($stranger, 50);
    $mineIds = array_column($mine, 'id');
    record(
        in_array((int) $id1, $mineIds, true) && in_array((int) $id2, $mineIds, true)
        && count($others) === 0,
        'N17',
        "A user's listing contains only their own notifications",
        ['mine' => count($mine), 'stranger' => count($others)]
    );

    // ---- N18 the scoped dismissal route and action exist ---------------------------------
    $routes = file_get_contents(BASE_PATH . '/routes/web.php');
    $hasRoute = is_string($routes)
        && str_contains($routes, "/notifications/{id:[1-9][0-9]*}/read")
        && str_contains($routes, "'markOne'");
    $hasAction = method_exists(App\Controllers\NotificationController::class, 'markOne');
    record($hasRoute && $hasAction, 'N18', 'The scoped dismissal route and action exist', [
        'route' => $hasRoute, 'action' => $hasAction,
    ]);
} catch (Throwable $e) {
    record(false, 'N-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);