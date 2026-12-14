<?php

declare(strict_types=1);

/**
 * WZ-39 / WZ-38 Stage 7: reporting and moderation.
 *
 * The repository already had the permission half of moderation -
 * ContentModerationMiddleware checks `platform.content.moderate` - and no
 * workflow, and the middleware was registered on no route. This suite covers the
 * workflow. The negative cases are the load-bearing ones: reporting yourself,
 * duplicate reports, reporting something that does not exist, and an action with
 * no reason are all routes into the moderation pipeline that must not exist.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\User;
use App\Services\DomainEvents;
use App\Services\ModerationService;
use App\Services\ReportingService;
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
        'username' => 'wzma' . $run, 'handle' => 'wzma' . $run,
        'email' => 'wzma' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $reporter = User::create([
        'username' => 'wzmr' . $run, 'handle' => 'wzmr' . $run,
        'email' => 'wzmr' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $moderator = User::create([
        'username' => 'wzmm' . $run, 'handle' => 'wzmm' . $run,
        'email' => 'wzmm' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);

    $workflow = new WritWorkflow(new App\Events\EventDispatcher());
    $draft = $workflow->createDraft((int) $author, 'A writ that will be reported ' . $run);
    $workflow->publish((int) $draft['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
    $writId = (int) $draft['id'];

    // ---- R1 a writ can be reported -------------------------------------------------
    $reportId = ReportingService::report('writ', $writId, (int) $reporter, ReportingService::SPAM);
    record(
        $reportId !== null && $reportId > 0,
        'R1', 'A writ can be reported',
        ['report' => $reportId]
    );

    // ---- R2 the same report from the same user collapses to one ------------------------
    $again = ReportingService::report('writ', $writId, (int) $reporter, ReportingService::SPAM);
    record(
        $again === $reportId,
        'R2', 'The same report from the same user returns the first report',
        ['first' => $reportId, 'second' => $again]
    );

    // ---- R3 a different reason is a different report --------------------------------------
    $other = ReportingService::report('writ', $writId, (int) $reporter, ReportingService::HARASSMENT);
    record(
        $other !== null && $other !== $reportId,
        'R3', 'A different reason is a different report',
        ['other' => $other]
    );

    // ---- R4 a user cannot report their own content ------------------------------------------
    try {
        ReportingService::report('writ', $writId, (int) $author, ReportingService::SPAM);
        record(false, 'R4', 'A user cannot report their own content');
    } catch (InvalidArgumentException $e) {
        record(
            str_contains($e->getMessage(), 'own content'),
            'R4', 'A user cannot report their own content',
            ['message' => $e->getMessage()]
        );
    }

    // ---- R5 an unknown reason is refused -------------------------------------------------------
    try {
        ReportingService::report('writ', $writId, (int) $reporter, 'fixed_it_myself');
        record(false, 'R5', 'An unknown report reason is refused');
    } catch (InvalidArgumentException $e) {
        record(true, 'R5', 'An unknown report reason is refused');
    }

    // ---- R6 an unsupported subject is refused ------------------------------------------------------
    try {
        ReportingService::report('galaxy', $writId, (int) $reporter, ReportingService::SPAM);
        record(false, 'R6', 'An unsupported report subject is refused');
    } catch (InvalidArgumentException $e) {
        record(true, 'R6', 'An unsupported report subject is refused');
    }

    // ---- R7 a subject that does not exist is refused ---------------------------------------------------
    try {
        ReportingService::report('writ', 999999999, (int) $reporter, ReportingService::SPAM);
        record(false, 'R7', 'Reporting a subject that does not exist is refused');
    } catch (RuntimeException $e) {
        record(true, 'R7', 'Reporting a subject that does not exist is refused');
    }

    // ---- R8 the report counts are per reason -------------------------------------------------------------
    $counts = ReportingService::countsFor('writ', $writId);
    record(
        ($counts[ReportingService::SPAM] ?? 0) === 1
        && ($counts[ReportingService::HARASSMENT] ?? 0) === 1,
        'R8', 'Open reports are counted per reason',
        ['counts' => $counts]
    );

    // ---- R9 the queue groups by subject, not by report --------------------------------------------------------
    $queue = ModerationService::queue(50);
    $entry = null;
    foreach ($queue as $item) {
        if ((int) $item['subject_id'] === $writId) {
            $entry = $item;
            break;
        }
    }
    record(
        is_array($entry) && $entry['report_count'] === 2 && count($entry['reports']) === 2
        && $entry['restricted'] === false,
        'R9', 'The moderation queue is one decision per subject, carrying its reports',
        ['entry' => is_array($entry) ? ['count' => $entry['report_count'], 'reports' => count($entry['reports']), 'restricted' => $entry['restricted']] : null]
    );

    // ---- R10 restricting takes effect, records the reason, and answers the reports -------------------------------
    $actionId = ModerationService::restrict('writ', $writId, (int) $moderator, 'Spam: repeated promotional content', $reportId);
    record(
        $actionId > 0
        && ModerationService::isRestricted('writ', $writId) === true
        && count(ModerationService::actionsFor('writ', $writId, 10)) === 1,
        'R10', 'Restricting a subject takes effect and records the action',
        ['action' => $actionId]
    );

    $actions = ModerationService::actionsFor('writ', $writId, 10);
    $action = $actions[0] ?? null;
    record(
        is_array($action)
        && $action['action'] === 'restrict'
        && (int) $action['moderator_id'] === (int) $moderator
        && $action['reason'] === 'Spam: repeated promotional content'
        && (int) $action['report_id'] === (int) $reportId
        && is_array(json_decode((string) ($pdo->query(
            'SELECT related_report_ids FROM moderation_actions WHERE id = ' . (int) $action['id']
        )->fetchColumn() ?: 'null'), true)),
        'R11', 'The action records the moderator, the reason and the reports it answered',
        ['action' => $action]
    );

    $afterRestrict = ReportingService::countsFor('writ', $writId);
    $allReports = ReportingService::forSubject('writ', $writId, 10);
    $statuses = array_unique(array_column($allReports, 'status'));
    record(
        $afterRestrict === [] && $statuses === ['actioned'],
        'R12', 'Restricting answers the open reports so the queue stops showing them',
        ['statuses' => $statuses]
    );

    // ---- R13 an already-restricted subject cannot be restricted again ----------------------------------------------
    try {
        ModerationService::restrict('writ', $writId, (int) $moderator, 'again');
        record(false, 'R13', 'An already-restricted subject cannot be restricted twice');
    } catch (InvalidArgumentException $e) {
        record(true, 'R13', 'An already-restricted subject cannot be restricted twice');
    }

    // ---- R14 restoring is reversible, and records its own reason ------------------------------------------------------
    $restoreAction = ModerationService::restore('writ', $writId, (int) $moderator, 'Appeal accepted: content is editorial');
    record(
        $restoreAction > 0
        && ModerationService::isRestricted('writ', $writId) === false
        && count(ModerationService::actionsFor('writ', $writId, 10)) === 2,
        'R14', 'Restoring is reversible and records its own action',
        ['action' => $restoreAction]
    );

    // ---- R15 a subject that is not restricted cannot be restored -------------------------------------------------------
    try {
        ModerationService::restore('writ', $writId, (int) $moderator, 'nothing to do');
        record(false, 'R15', 'Restoring a subject that is not restricted is refused');
    } catch (InvalidArgumentException $e) {
        record(true, 'R15', 'Restoring a subject that is not restricted is refused');
    }

    // ---- R16 dismissing answers the reports without touching the subject ------------------------------------------------
    $draft2 = $workflow->createDraft((int) $author, 'A second writ for dismissal ' . $run);
    $workflow->publish((int) $draft2['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
    $writ2 = (int) $draft2['id'];
    ReportingService::report('writ', $writ2, (int) $reporter, ReportingService::OTHER);
    ModerationService::dismiss('writ', $writ2, (int) $moderator, 'Not a violation under current policy');
    record(
        ModerationService::isRestricted('writ', $writ2) === false
        && ReportingService::countsFor('writ', $writ2) === [],
        'R16', 'Dismissing answers the reports without restricting the subject',
        ['counts' => ReportingService::countsFor('writ', $writ2)]
    );

    // ---- R17 an action with no reason is refused ------------------------------------------------------------------------
    try {
        ModerationService::restrict('writ', $writ2, (int) $moderator, '   ');
        record(false, 'R17', 'A moderation action with no reason is refused');
    } catch (InvalidArgumentException $e) {
        record(true, 'R17', 'A moderation action with no reason is refused');
    }

    // ---- R18 a moderator who does not exist is refused ---------------------------------------------------------------------
    try {
        ModerationService::restrict('writ', $writ2, 999999999, 'a reason');
        record(false, 'R18', 'A moderation action by a moderator who does not exist is refused');
    } catch (RuntimeException $e) {
        record(true, 'R18', 'A moderation action by a moderator who does not exist is refused');
    }

    // ---- R19 escalating records the escalation and clears it from this queue ----------------------------------------------------
    ReportingService::report('writ', $writ2, (int) $reporter, ReportingService::HARASSMENT);
    ModerationService::escalate('writ', $writ2, (int) $moderator, 'Requires a policy owner decision');
    $escalation = ModerationService::actionsFor('writ', $writ2, 10)[0] ?? null;
    record(
        is_array($escalation)
        && $escalation['action'] === 'escalate'
        && ReportingService::countsFor('writ', $writ2) === [],
        'R19', 'Escalating records the escalation and answers the reports',
        ['escalation' => $escalation ? $escalation['action'] : null]
    );

    // ---- R20 the moderation event names the content owner so an appeal has a recipient -------------------------------------------
    $eventRow = $pdo->prepare(
        "SELECT event_id, actor_id, recipient_id, payload
         FROM domain_events
         WHERE name = :n AND subject_type = :t AND subject_id = :i
           AND JSON_EXTRACT(payload, '$.event') = 'moderation.action'
         ORDER BY id DESC LIMIT 1"
    );
    $eventRow->execute([
        ':n' => DomainEvents::MODERATION_ACTION, ':t' => 'writ', ':i' => $writId,
    ]);
    $event = $eventRow->fetch(PDO::FETCH_ASSOC);
    record(
        is_array($event)
        && (int) $event['recipient_id'] === (int) $author
        && (int) $event['actor_id'] === (int) $moderator
        && json_decode((string) $event['payload'], true)['action'] === 'restore',
        'R20', 'A moderation event is addressed to the content owner and names the moderator',
        ['event' => $event ? ['recipient' => $event['recipient_id'], 'actor' => $event['actor_id']] : null]
    );

    // ---- R21 the report event also names the content owner ------------------------------------------------------------------------
    $reportEvent = $pdo->prepare(
        "SELECT actor_id, recipient_id, payload
         FROM domain_events
         WHERE name = :n AND subject_type = :t AND subject_id = :i
           AND JSON_EXTRACT(payload, '$.event') = 'report.filed'
         ORDER BY id DESC LIMIT 1"
    );
    $reportEvent->execute([
        ':n' => DomainEvents::MODERATION_ACTION, ':t' => 'writ', ':i' => $writ2,
    ]);
    $reportRow = $reportEvent->fetch(PDO::FETCH_ASSOC);
    record(
        is_array($reportRow)
        && (int) $reportRow['recipient_id'] === (int) $author
        && (int) $reportRow['actor_id'] === (int) $reporter,
        'R21', 'A report event is addressed to the content owner and names the reporter',
        ['event' => $reportRow ? ['recipient' => $reportRow['recipient_id'], 'actor' => $reportRow['actor_id']] : null]
    );

    // ---- R22 the queue no longer carries a decided subject --------------------------------------------------------------------------
    $queueAfter = ModerationService::queue(200);
    $stillQueued = [];
    foreach ($queueAfter as $item) {
        if ((int) $item['subject_id'] === $writId || (int) $item['subject_id'] === $writ2) {
            $stillQueued[] = (int) $item['subject_id'];
        }
    }
    record(
        $stillQueued === [],
        'R22', 'A decided subject leaves the moderation queue',
        ['still_queued' => $stillQueued]
    );
} catch (Throwable $e) {
    record(false, 'R-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);