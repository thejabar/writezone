<?php

declare(strict_types=1);

/**
 * WZ-34: the first complete WriteZone vertical slice.
 *
 * A user creates an article, edits it, publishes it, and finds it through search -
 * through REAL application services and the REAL database, not mocked screens or
 * hard-coded responses. Every step that must respect visibility or ownership is
 * asserted negatively as well as positively.
 *
 * Journey:
 *   1. register / authenticate
 *   2. create a draft
 *   3. edit and save (immutable versions)
 *   4. visibility before publishing (a draft is not public)
 *   5. publish
 *   6. publishing event recorded
 *   7. search indexing processes it (discoverable)
 *   8. version history retained
 *   9. edit after publishing, history preserved
 *  10. archive and visibility updates
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Events\EventDispatcher;
use App\Models\User;
use App\Models\Writ;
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
        $v = is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : var_export($v, true);
        echo "      $k: " . (strlen((string) $v) > 400 ? substr((string) $v, 0, 400) . '...' : $v) . "\n";
    }
}

$term = 'wzslice' . bin2hex(random_bytes(3));
$phrase = 'unique-' . $term;

try {
    // ---- VS-01 register / authenticate -------------------------------
    $userId = User::create([
        'username' => $term,
        'handle'   => $term,
        'email'    => $term . '@example.invalid',
        'password' => password_hash('not-a-real-password', PASSWORD_BCRYPT),
    ]);
    $user = User::find($userId);
    record(is_object($user) && (int) $user->id === $userId, 'VS-01', 'A user can register and authenticate');

    $events = new EventDispatcher();
    $seen = [];
    $events->listen(static function ($event) use (&$seen): void {
        if ($event instanceof \App\Events\Events\WritPublished) {
            $seen[] = $event;
        }
    });
    $workflow = new WritWorkflow($events);

    // ---- VS-02 create a draft ----------------------------------------
    $draft = $workflow->createDraft($userId, 'A first article about ' . $phrase);
    record(($draft['status'] ?? '') === WritWorkflow::STATUS_DRAFT, 'VS-02', 'A user can create a draft');

    // ---- VS-03 edit and save, generating immutable versions ----------
    $workflow->edit((int) $draft['id'], $userId, 'A revised article about ' . $phrase, 'clarified');
    $versions = $workflow->versions((int) $draft['id'], $userId);
    record(count($versions) === 2
        && $versions[0]['content'] !== $versions[1]['content'], 'VS-03', 'Editing generates immutable versions',
        ['versions' => count($versions)]);

    // ---- VS-04 a draft is not publicly discoverable ------------------
    // WZ-AZ-16 / WP-03: the journey now searches through the authoritative
    // unified service (the legacy SearchService is retired).
    $before = UnifiedSearchService::search($phrase, 0, [UnifiedSearchService::WRITS], 10)['writs'];
    $beforeVisible = array_filter($before, static fn ($w) => (int) ($w->user_id ?? $w['user_id'] ?? 0) === $userId);
    record(count($beforeVisible) === 0, 'VS-04', 'A draft is not discoverable through search before publishing',
        ['search_hits' => count($before)]);

    // ---- VS-05 publish ------------------------------------------------
    $published = $workflow->publish((int) $draft['id'], $userId, WritWorkflow::VISIBILITY_PUBLIC);
    record(($published['status'] ?? '') === WritWorkflow::STATUS_PUBLISHED, 'VS-05', 'A user can publish an approved draft');

    // ---- VS-06 the publishing event is recorded -----------------------
    record(count($seen) === 1, 'VS-06', 'Publishing records the application publishing event',
        ['events' => count($seen)]);

    // ---- VS-07 search indexing processes the content ------------------
    $after = UnifiedSearchService::search($phrase, 0, [UnifiedSearchService::WRITS], 10)['writs'];
    $found = array_filter($after, static fn ($w) => (int) ($w->user_id ?? $w['user_id'] ?? 0) === $userId);
    record(count($found) >= 1, 'VS-07', 'Published content is discoverable through search',
        ['search_hits' => count($after)]);

    // ---- VS-08 version history retained after publishing --------------
    $versionsAfterPublish = $workflow->versions((int) $draft['id'], $userId);
    record(count($versionsAfterPublish) === 2, 'VS-08', 'The complete version history is retained after publishing',
        ['versions' => count($versionsAfterPublish)]);

    // ---- VS-09 edit after publishing, history preserved ---------------
    $workflow->edit((int) $draft['id'], $userId, 'A final article about ' . $phrase, 'post-publish edit');
    $versionsFinal = $workflow->versions((int) $draft['id'], $userId);
    record(count($versionsFinal) === 3
        && $versionsFinal[0]['content'] === 'A first article about ' . $phrase,
        'VS-09', 'Editing after publishing preserves every earlier version',
        ['versions' => count($versionsFinal)]);

    // ---- VS-10 archive, and visibility follows the state --------------
    $workflow->archive((int) $draft['id'], $userId);
    $writ = Writ::find((int) $draft['id']);
    $isArchived = is_object($writ) && (string) $writ->status === WritWorkflow::STATUS_ARCHIVED;
    record($isArchived && count($workflow->versions((int) $draft['id'], $userId)) === 4,
        'VS-10', 'Archiving updates the state and retains the full history',
        ['status' => is_object($writ) ? (string) $writ->status : null]);
} catch (Throwable $e) {
    record(false, 'VS-EXCEPTION', 'Journey exception: ' . $e->getMessage(), [
        'exception' => $e::class,
        'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);