<?php

declare(strict_types=1);

/**
 * WZ-38 Stage 3: the reaction engine.
 *
 * One reaction per user per subject, toggling on repeat, replacing on change,
 * and a domain event per resulting state. The negative cases are the point: an
 * unknown kind, an unknown subject and a subject that does not exist are all
 * refused rather than silently stored, because a polymorphic subject has no
 * foreign key to catch them.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\User;
use App\Services\DomainEvents;
use App\Services\EventStore;
use App\Services\ReactionService;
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

try {
    $pdo = Connection::getInstance();

    $author = User::create([
        'username' => 'wzra' . $run, 'handle' => 'wzra' . $run,
        'email' => 'wzra' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $reactor = User::create([
        'username' => 'wzrr' . $run, 'handle' => 'wzrr' . $run,
        'email' => 'wzrr' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);

    $workflow = new WritWorkflow(new App\Events\EventDispatcher());
    $draft = $workflow->createDraft((int) $author, 'A writ to react to ' . $run);
    $workflow->publish((int) $draft['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
    $writId = (int) $draft['id'];

    // ---- R1 a reaction can be applied --------------------------------------
    record(
        ReactionService::react(ReactionService::WRIT, $writId, (int) $reactor, ReactionService::LIKE)
            === ReactionService::LIKE,
        'R1', 'A reaction can be applied'
    );
    record(
        ReactionService::userReaction(ReactionService::WRIT, $writId, (int) $reactor) === ReactionService::LIKE
        && ReactionService::counts(ReactionService::WRIT, $writId) === [ReactionService::LIKE => 1],
        'R2', 'The applied reaction is visible to its owner and counted for the subject',
        ['counts' => ReactionService::counts(ReactionService::WRIT, $writId)]
    );

    // ---- R3 the same reaction again removes it -------------------------------
    record(
        ReactionService::react(ReactionService::WRIT, $writId, (int) $reactor, ReactionService::LIKE) === null
        && ReactionService::userReaction(ReactionService::WRIT, $writId, (int) $reactor) === null
        && ReactionService::counts(ReactionService::WRIT, $writId) === [],
        'R3', 'Repeating the same reaction removes it'
    );

    // ---- R4 a different kind replaces it ---------------------------------------
    ReactionService::react(ReactionService::WRIT, $writId, (int) $reactor, ReactionService::LIKE);
    $changed = ReactionService::react(ReactionService::WRIT, $writId, (int) $reactor, ReactionService::CELEBRATE);
    $rows = $pdo->prepare('SELECT COUNT(*) FROM reactions WHERE subject_type = :t AND subject_id = :i AND user_id = :u');
    $rows->execute([':t' => ReactionService::WRIT, ':i' => $writId, ':u' => $reactor]);
    record(
        $changed === ReactionService::CELEBRATE
        && (int) $rows->fetchColumn() === 1
        && ReactionService::counts(ReactionService::WRIT, $writId) === [ReactionService::CELEBRATE => 1],
        'R4', 'Changing the reaction replaces the row rather than stacking a second',
        ['counts' => ReactionService::counts(ReactionService::WRIT, $writId)]
    );

    // ---- R5 two users are counted separately ------------------------------------
    ReactionService::react(ReactionService::WRIT, $writId, (int) $author, ReactionService::CELEBRATE);
    record(
        ReactionService::counts(ReactionService::WRIT, $writId) === [ReactionService::CELEBRATE => 2],
        'R5', 'Each user contributes exactly one reaction',
        ['counts' => ReactionService::counts(ReactionService::WRIT, $writId)]
    );

    // ---- R6 an unknown kind is refused -------------------------------------------
    try {
        ReactionService::react(ReactionService::WRIT, $writId, (int) $reactor, 'adore');
        record(false, 'R6', 'An unknown reaction kind is refused', ['no exception thrown' => true]);
    } catch (InvalidArgumentException $e) {
        record(
            ReactionService::userReaction(ReactionService::WRIT, $writId, (int) $reactor) === ReactionService::CELEBRATE,
            'R6', 'An unknown reaction kind is refused and changes nothing'
        );
    }

    // ---- R7 an unknown subject is refused -------------------------------------------
    try {
        ReactionService::react('writ_comment', $writId, (int) $reactor, ReactionService::LIKE);
        record(false, 'R7', 'An unknown reaction subject is refused');
    } catch (InvalidArgumentException $e) {
        record(true, 'R7', 'An unknown reaction subject is refused');
    }

    // ---- R8 a subject that does not exist is refused ---------------------------------
    $before = ReactionService::countsForUser((int) $reactor);
    try {
        ReactionService::react(ReactionService::WRIT, 999999999, (int) $reactor, ReactionService::LIKE);
        record(false, 'R8', 'Reacting to a nonexistent subject is refused');
    } catch (RuntimeException $e) {
        $after = ReactionService::countsForUser((int) $reactor);
        record(
            $before === $after,
            'R8', 'Reacting to a nonexistent subject leaves no orphan reaction behind',
            ['before' => $before, 'after' => $after]
        );
    }

    // ---- R9 the schema refuses a kind the service does not know ----------------------
    // If the database does not enforce the CHECK constraint, the row is removed
    // and reported as a known gap rather than left behind as pollution.
    try {
        $pdo->prepare(
            'INSERT INTO reactions (subject_type, subject_id, user_id, kind)
             VALUES (:t, :i, :u, :k)'
        )->execute([':t' => ReactionService::WRIT, ':i' => $writId, ':u' => $reactor, ':k' => 'adore']);
        $pdo->prepare('DELETE FROM reactions WHERE kind = :k AND subject_type = :t AND subject_id = :i')
            ->execute([':k' => 'adore', ':t' => ReactionService::WRIT, ':i' => $writId]);
        record(false, 'R9', 'The kind CHECK constraint is enforced by the database', [
            'known-gap' => 'the CHECK constraint exists but this database did not enforce it',
        ]);
    } catch (PDOException $e) {
        record(true, 'R9', 'The kind CHECK constraint is enforced by the database');
    }

    // ---- R10 reacting records a domain event -----------------------------------------
    $q = $pdo->prepare(
        "SELECT event_id, name, actor_id, recipient_id, subject_type, subject_id, payload
         FROM domain_events
         WHERE subject_type = :st AND subject_id = :i AND actor_id = :a
           AND recipient_id = :r AND name = :n
         ORDER BY id DESC LIMIT 1"
    );
    $q->execute([
        ':st' => ReactionService::WRIT, ':i' => $writId, ':a' => $reactor, ':r' => $author,
        ':n' => DomainEvents::REACTION_ADDED,
    ]);
    $event = $q->fetch(PDO::FETCH_ASSOC);
    $payload = is_array($event) ? json_decode((string) $event['payload'], true) : null;
    record(
        is_array($event)
        && is_array($payload)
        && $payload['subject_type'] === ReactionService::WRIT
        && (int) $payload['subject_id'] === $writId
        && $payload['kind'] === ReactionService::CELEBRATE
        && (int) $payload['reactor_id'] === (int) $reactor,
        'R10', 'Reacting records a domain event naming the subject, the kind and the reactor',
        ['event' => $event ? ['name' => $event['name'], 'recipient' => $event['recipient_id']] : null, 'payload' => $payload]
    );

    // ---- R11 the event is addressed to the content owner ----------------------------
    record(
        is_array($event) && (int) $event['recipient_id'] === (int) $author,
        'R11', 'The event is addressed to the owner of the content, not the reactor'
    );

    // ---- R12 reacting to your own content is addressed to yourself ---------------------
    // Stage 2 suppresses the resulting notification; the event still records the
    // truth, so an audit can see it.
    $own = ReactionService::react(ReactionService::WRIT, $writId, (int) $author, ReactionService::LIKE);
    $q2 = $pdo->prepare(
        "SELECT event_id, name, actor_id, recipient_id, subject_type, subject_id, payload
         FROM domain_events
         WHERE subject_type = :st AND subject_id = :i AND actor_id = :a AND name = :n
         ORDER BY id DESC LIMIT 1"
    );
    $q2->execute([
        ':st' => ReactionService::WRIT, ':i' => $writId, ':a' => $author,
        ':n' => DomainEvents::REACTION_ADDED,
    ]);
    $ownEvent = $q2->fetch(PDO::FETCH_ASSOC);
    record(
        $own === ReactionService::LIKE
        && is_array($ownEvent)
        && (int) $ownEvent['recipient_id'] === (int) $author
        && json_decode((string) $ownEvent['payload'], true)['kind'] === ReactionService::LIKE
        && json_decode((string) $ownEvent['payload'], true)['previous_kind'] === ReactionService::CELEBRATE,
        'R12', 'Reacting to your own content records the event, addressed to you',
        ['payload' => is_array($ownEvent) ? json_decode((string) $ownEvent['payload'], true) : null]
    );

    // ---- R13 removing a reaction records no new event ---------------------------------
    $beforeCount = $pdo->prepare(
        'SELECT COUNT(*) FROM domain_events
         WHERE name = :n AND subject_type = :st AND subject_id = :i AND actor_id = :a'
    );
    $beforeCount->execute([
        ':n' => DomainEvents::REACTION_ADDED, ':st' => ReactionService::WRIT,
        ':i' => $writId, ':a' => (int) $author,
    ]);
    $beforeEvents = (int) $beforeCount->fetchColumn();
    ReactionService::react(ReactionService::WRIT, $writId, (int) $author, ReactionService::LIKE);
    $beforeCount->execute([
        ':n' => DomainEvents::REACTION_ADDED, ':st' => ReactionService::WRIT,
        ':i' => $writId, ':a' => (int) $author,
    ]);
    record(
        (int) $beforeCount->fetchColumn() === $beforeEvents
        && ReactionService::userReaction(ReactionService::WRIT, $writId, (int) $author) === null,
        'R13', 'Removing a reaction records no event'
    );

    // ---- R14 re-applying after removing does not duplicate the event ------------------
    ReactionService::react(ReactionService::WRIT, $writId, (int) $author, ReactionService::LIKE);
    $dupe = $pdo->prepare(
        'SELECT COUNT(*) FROM domain_events
         WHERE name = :n AND subject_type = :st AND subject_id = :i AND actor_id = :a
           AND recipient_id = :r AND JSON_EXTRACT(payload, "$.kind") = "like"'
    );
    $dupe->execute([
        ':n' => DomainEvents::REACTION_ADDED, ':st' => ReactionService::WRIT,
        ':i' => $writId, ':a' => (int) $author, ':r' => (int) $author,
    ]);
    record(
        (int) $dupe->fetchColumn() === 1,
        'R14', 'Re-applying the same reaction does not duplicate the event',
        ['events' => (int) $dupe->fetchColumn()]
    );

    // ---- R15 a user's totals aggregate across their reactions --------------------------
    $totals = ReactionService::countsForUser((int) $author);
    $rowCount = $pdo->prepare('SELECT COUNT(*) FROM reactions WHERE user_id = :u');
    $rowCount->execute([':u' => $author]);
    record(
        array_sum($totals) === (int) $rowCount->fetchColumn() && array_sum($totals) === 1,
        'R15', 'A user\'s reaction totals account for every row they hold',
        ['totals' => $totals]
    );

    // ---- R16 the user-facing route and action exist --------------------------------------
    $routes = (string) file_get_contents(BASE_PATH . '/routes/web.php');
    $hasRoute = str_contains($routes, "->post('/writs/{id}/react'")
        && str_contains($routes, 'ReactionController::class');
    $hasAction = class_exists(App\Controllers\ReactionController::class)
        && method_exists(App\Controllers\ReactionController::class, 'react');
    record($hasRoute && $hasAction, 'R16', 'Reacting through the web has a route and an action', [
        'route' => $hasRoute, 'action' => $hasAction,
    ]);
} catch (Throwable $e) {
    record(false, 'R-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);