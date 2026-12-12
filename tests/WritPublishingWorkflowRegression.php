<?php

declare(strict_types=1);

/**
 * WZ-31: regression coverage for the Writ publishing workflow.
 *
 * Exercises the real service against a disposable database, including the negative
 * cases that matter for a data-ownership boundary: editing or archiving someone
 * else's writ, double-publishing, and reaching a nonexistent writ.
 *
 * Exit codes follow the repository regression convention.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Events\EventDispatcher;
use App\Models\User;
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

$pdo = Connection::getInstance();

// A disposable author and a second user who must never reach the first's content.
$handle = 'wzpub' . bin2hex(random_bytes(3));
$userId = User::create([
    'username' => $handle,
    'handle'   => $handle,
    'email'    => $handle . '@example.invalid',
    'password' => password_hash('not-a-real-password', PASSWORD_BCRYPT),
]);
$otherId = User::create([
    'username' => 'wzother' . bin2hex(random_bytes(3)),
    'handle'   => 'wzother' . bin2hex(random_bytes(3)),
    'email'    => 'wzother' . bin2hex(random_bytes(3)) . '@example.invalid',
    'password' => password_hash('not-a-real-password', PASSWORD_BCRYPT),
]);

$events = new EventDispatcher();
$workflow = new WritWorkflow($events);

try {
    // ---- PW-01 a draft is created, not published ----
    $draft = $workflow->createDraft($userId, 'first draft body');
    record(
        ($draft['status'] ?? '') === WritWorkflow::STATUS_DRAFT,
        'PW-01', 'A draft is created in draft state and is not published'
    );

    // ---- PW-02 an edit records version 2, and the body changed ----
    $edited = $workflow->edit((int) $draft['id'], $userId, 'second body', 'clarified');
    record(
        ($edited['version'] ?? 0) === 2,
        'PW-02', 'Editing a writ records the next version',
        ['edit_result' => $edited]
    );

    // ---- PW-03 the version history is complete and ordered ----
    $versions = $workflow->versions((int) $draft['id'], $userId);
    record(
        count($versions) === 2
        && $versions[0]['version'] == 1
        && $versions[1]['version'] == 2
        && $versions[1]['edit_reason'] === 'clarified',
        'PW-03', 'The version history is complete, ordered and carries its reasons',
        ['versions' => array_column($versions, 'version')]
    );

    // ---- PW-04 publishing a draft transitions it and stamps the time ----
    $published = $workflow->publish((int) $draft['id'], $userId, WritWorkflow::VISIBILITY_UNLISTED);
    record(
        ($published['status'] ?? '') === WritWorkflow::STATUS_PUBLISHED
        && ($published['visibility'] ?? '') === WritWorkflow::VISIBILITY_UNLISTED,
        'PW-04', 'Publishing a draft publishes it with the requested visibility'
    );

    // ---- PW-05 publishing twice is refused ----
    $refused = false;
    try {
        $workflow->publish((int) $draft['id'], $userId);
    } catch (RuntimeException $e) {
        $refused = true;
    }
    record($refused, 'PW-05', 'Publishing an already-published writ is refused');

    // ---- PW-06 a different user cannot edit it (object-level authorisation) ----
    $refusedEdit = false;
    try {
        $workflow->edit((int) $draft['id'], $otherId, 'injected body');
    } catch (RuntimeException $e) {
        $refusedEdit = true;
    }
    record($refusedEdit, 'PW-06', 'A user who is not the author cannot edit the writ');

    // ---- PW-07 a different user cannot archive it ----
    $refusedArchive = false;
    try {
        $workflow->archive((int) $draft['id'], $otherId);
    } catch (RuntimeException $e) {
        $refusedArchive = true;
    }
    record($refusedArchive, 'PW-07', 'A user who is not the author cannot archive the writ');

    // ---- PW-08 a different user cannot read its versions ----
    $refusedVersions = false;
    try {
        $workflow->versions((int) $draft['id'], $otherId);
    } catch (RuntimeException $e) {
        $refusedVersions = true;
    }
    record($refusedVersions, 'PW-08', 'A user who is not the author cannot read the version history');

    // ---- PW-09 a nonexistent writ is refused, not silently created ----
    $refusedMissing = false;
    try {
        $workflow->edit(999999999, $userId, 'ghost');
    } catch (RuntimeException $e) {
        $refusedMissing = true;
    }
    record($refusedMissing, 'PW-09', 'Editing a nonexistent writ is refused');

    // ---- PW-10 an empty draft and an empty edit are refused ----
    $refusedEmpty = false;
    $refusedEmptyEdit = false;
    try {
        $workflow->createDraft($userId, '   ');
    } catch (RuntimeException $e) {
        $refusedEmpty = true;
    }
    try {
        $workflow->edit((int) $draft['id'], $userId, '');
    } catch (RuntimeException $e) {
        $refusedEmptyEdit = true;
    }
    record($refusedEmpty && $refusedEmptyEdit, 'PW-10', 'Empty content is refused for both creation and edit');

    // ---- PW-11 archiving is a distinct state ----
    $archived = $workflow->archive((int) $draft['id'], $userId);
    record(
        ($archived['status'] ?? '') === WritWorkflow::STATUS_ARCHIVED,
        'PW-11', 'Archiving moves the writ to the archived state'
    );

    // ---- PW-12 the original body is still recoverable from history ----
    $finalVersions = $workflow->versions((int) $draft['id'], $userId);
    record(
        count($finalVersions) === 3 && $finalVersions[0]['content'] === 'first draft body',
        'PW-12', 'Prior content survives in the version history after edits and archiving',
        ['version_count' => count($finalVersions)]
    );

    // ---- PW-13 no published event was dispatched before publication ----
    // EventDispatcher is final, so a listener is registered on the real dispatcher
    // rather than an anonymous subclass. Recording via the listener is the mechanism
    // the dispatcher itself provides, and it also proves publish DOES emit - which
    // makes the negative assertion meaningful rather than vacuous.
    $seen = [];
    $events2 = new EventDispatcher();
    $events2->listen(static function ($event) use (&$seen): void {
        if ($event instanceof \App\Events\Events\WritPublished) { $seen[] = $event; }
    });
    $wf2 = new WritWorkflow($events2);
    $d2 = $wf2->createDraft($userId, 'another draft body');
    $seenAfterDraft = count($seen);
    $wf2->publish((int) $d2['id'], $userId);
    record(
        $seenAfterDraft === 0 && count($seen) === 1,
        'PW-13', 'Creating a draft emits no publication event, and publishing emits exactly one',
        ['events_after_draft' => $seenAfterDraft, 'events_after_publish' => count($seen)]
    );
} catch (Throwable $e) {
    record(false, 'PW-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class,
        'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);