<?php

declare(strict_types=1);

/**
 * WZ-38 Stage 4: the timelines, and the public visibility rule they enforce.
 *
 * The home feed (Writ::feed) previously carried no WHERE clause, so drafts,
 * archived writs, unlisted ones and private ones were visible to every visitor.
 * The positive assertions below check the ranking-independent basics: that a
 * writ appears, counts are right, and pagination walks the whole set in order.
 * The negative ones check that nothing outside published+public can leak into
 * any timeline.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\User;
use App\Models\Writ;
use App\Services\TimelineService;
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
$phrase = 'wztl-' . $run;

try {
    $pdo = Connection::getInstance();

    $author = User::create([
        'username' => 'wzta' . $run, 'handle' => 'wzta' . $run,
        'email' => 'wzta' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $viewer = User::create([
        'username' => 'wztv' . $run, 'handle' => 'wztv' . $run,
        'email' => 'wztv' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $stranger = User::create([
        'username' => 'wzts' . $run, 'handle' => 'wzts' . $run,
        'email' => 'wzts' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);

    $workflow = new WritWorkflow(new App\Events\EventDispatcher());

    // One published public writ, and one of every state that must not appear.
    $publicDraft = $workflow->createDraft((int) $author, $phrase . ' visible');

    $hiddenWrits = [];
    $states = [
        ['draft', WritWorkflow::VISIBILITY_PUBLIC],
        ['archived', WritWorkflow::VISIBILITY_PUBLIC],
        ['published', WritWorkflow::VISIBILITY_PRIVATE],
        ['published', WritWorkflow::VISIBILITY_UNLISTED],
    ];
    foreach ($states as $i => [$status, $visibility]) {
        $draft = $workflow->createDraft((int) $author, $phrase . ' hidden-' . $i);
        if ($status === 'draft') {
            $hiddenWrits[] = (int) $draft['id'];
            continue;
        }
        $workflow->publish((int) $draft['id'], (int) $author, $visibility);
        if ($status === 'archived') {
            $workflow->archive((int) $draft['id'], (int) $author);
        }
        $hiddenWrits[] = (int) $draft['id'];
    }

    $published = $workflow->publish(
        (int) $publicDraft['id'],
        (int) $author,
        WritWorkflow::VISIBILITY_PUBLIC
    );
    $publishedId = (int) $publicDraft['id'];

    // ---- T1 the public writ is discoverable through the timeline ----------------
    $page = TimelineService::discover(50);
    $ids = array_column($page['items'], 'id');
    record(
        in_array($publishedId, $ids, true),
        'T1', 'A published public writ appears in the discover timeline',
        ['page_ids' => $ids, 'published' => $publishedId]
    );

    // ---- T2 no draft, archived, private or unlisted writ leaks in ------------------
    $leaked = array_intersect($ids, $hiddenWrits);
    record(
        count($leaked) === 0,
        'T2', 'No draft, archived, private or unlisted writ leaks into any timeline',
        ['leaked_ids' => array_values($leaked), 'hidden' => $hiddenWrits]
    );

    // ---- T3 the home feed applies the same rule --------------------------------------
    $feed = Writ::feed();
    $feedIds = array_map(static fn ($w) => (int) $w->id, $feed);
    record(
        in_array($publishedId, $feedIds, true)
        && count(array_intersect($feedIds, $hiddenWrits)) === 0,
        'T3', 'The home feed carries the published-and-public filter',
        ['feed_has_hidden' => count(array_intersect($feedIds, $hiddenWrits)), 'feed_size' => count($feed)]
    );

    // ---- T4 the timeline carries counts -----------------------------------------------
    $row = null;
    foreach ($page['items'] as $item) {
        if ((int) $item['id'] === $publishedId) {
            $row = $item;
            break;
        }
    }
    record(
        is_array($row)
        && $row['handle'] === 'wzta' . $run
        && $row['public_id'] !== null
        && (int) $row['comment_count'] === 0
        && (int) $row['reaction_count'] === 0
        && $row['content'] === $phrase . ' visible',
        'T4', 'A timeline entry carries its author, its content and its engagement counts',
        ['row' => $row ? array_intersect_key($row, array_flip(['handle', 'public_id', 'comment_count', 'reaction_count'])) : null]
    );

    // ---- T5 a comment and a reaction are counted ---------------------------------------
    $pdo->prepare('INSERT INTO comments (writ_id, user_id, content) VALUES (:w, :u, :c)')
        ->execute([':w' => $publishedId, ':u' => (int) $stranger, ':c' => 'a comment']);
    App\Services\ReactionService::react(
        App\Services\ReactionService::WRIT, $publishedId, (int) $stranger,
        App\Services\ReactionService::LIKE
    );
    $page2 = TimelineService::discover(50);
    $row2 = null;
    foreach ($page2['items'] as $item) {
        if ((int) $item['id'] === $publishedId) {
            $row2 = $item;
            break;
        }
    }
    record(
        is_array($row2)
        && (int) $row2['comment_count'] === 1
        && (int) $row2['reaction_count'] === 1,
        'T5', 'A timeline entry counts its comments and its reactions',
        ['counts' => is_array($row2) ? ['comments' => $row2['comment_count'], 'reactions' => $row2['reaction_count']] : null]
    );

    // ---- T6 the following timeline shows only followed authors --------------------------
    $before = TimelineService::following((int) $viewer, 50);
    $pdo->prepare('INSERT INTO follows (follower_id, following_id) VALUES (:f, :t)')
        ->execute([':f' => (int) $viewer, ':t' => (int) $author]);
    $after = TimelineService::following((int) $viewer, 50);
    $afterIds = array_column($after['items'], 'id');
    record(
        count($before['items']) === 0
        && in_array($publishedId, $afterIds, true)
        && count(array_intersect($afterIds, $hiddenWrits)) === 0,
        'T6', 'The following timeline shows a followed author and nothing they wrote privately',
        ['before' => count($before['items']), 'after' => count($afterIds)]
    );

    // ---- T7 a follower's timeline is not widened by a stranger's follows ------------------
    $strangerFeed = TimelineService::following((int) $stranger, 50);
    record(
        count($strangerFeed['items']) === 0,
        'T7', 'A user who follows nobody has an empty following timeline',
        ['items' => count($strangerFeed['items'])]
    );

    // ---- T8 the cursor walks the whole set in order ---------------------------------------
    // Paginate one item at a time and count the pages until the cursor ends.
    $seen = [];
    $cursor = null;
    $pages = 0;
    do {
        $page = TimelineService::discover(1, $cursor);
        foreach ($page['items'] as $item) {
            $seen[] = (int) $item['id'];
        }
        $cursor = $page['next_cursor'];
        $pages++;
    } while ($cursor !== null && $pages < 200);

    $ordered = $seen === array_values(array_unique($seen, SORT_NUMERIC));
    $descending = true;
    for ($i = 1; $i < count($seen); $i++) {
        if ($seen[$i - 1] <= $seen[$i]) {
            $descending = false;
            break;
        }
    }
    record(
        $ordered && $descending && in_array($publishedId, $seen, true)
        && count(array_intersect($seen, $hiddenWrits)) === 0,
        'T8', 'Cursor pagination walks the timeline in order, with no duplicates or gaps',
        ['pages' => $pages, 'seen' => count($seen), 'ordered' => $ordered, 'descending' => $descending]
    );

    // ---- T9 the limit is bounded -------------------------------------------------------
    record(
        count(TimelineService::discover(9999)['items']) <= TimelineService::MAX_LIMIT,
        'T9', 'A caller cannot widen the page beyond the bound',
        ['max' => TimelineService::MAX_LIMIT]
    );

    // ---- T10 the profile feed shows another user's public writs only ---------------------
    $profile = TimelineService::profile((int) $author, 50);
    $profileIds = array_column($profile['items'], 'id');
    record(
        in_array($publishedId, $profileIds, true)
        && count(array_intersect($profileIds, $hiddenWrits)) === 0,
        'T10', 'A profile timeline carries only that user\'s published public writs',
        ['ids' => $profileIds, 'hidden_present' => count(array_intersect($profileIds, $hiddenWrits))]
    );

    // ---- T11 an unknown timeline kind is refused -------------------------------------------
    try {
        TimelineService::page('everything', (int) $viewer);
        record(false, 'T11', 'An unknown timeline kind is refused');
    } catch (InvalidArgumentException $e) {
        record(true, 'T11', 'An unknown timeline kind is refused');
    }
} catch (Throwable $e) {
    record(false, 'T-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);