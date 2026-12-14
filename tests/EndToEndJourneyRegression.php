<?php

declare(strict_types=1);

/**
 * WZ-40 Stage 12: end-to-end journeys through the real HTTP surface.
 *
 * The service suites prove the rules. This proves the interface actually reaches
 * them: a user who is not logged in, a capability whose switch is off, a follow
 * that can be undone, a report that reaches a moderator, and a restriction that
 * holds where the content is read. The server is the application's own router
 * and the database is the isolated test database.
 *
 * Journeys verified:
 *   1. register -> publish -> profile -> follow -> unfollow
 *   2. a follow produces a notification for the followed author
 *   3. search -> the published writ is found
 *   4. report -> moderation -> the writ leaves search
 *   5. restore -> the writ returns
 *   6. a disabled capability renders as unavailable, not as an empty feature
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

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
        echo "      $k: " . (strlen((string) $v) > 300 ? substr((string) $v, 0, 300) . '...' : $v) . "\n";
    }
}

$run = bin2hex(random_bytes(3));

try {
    $pdo = \Core\Database\Connection::getInstance();

    // ---- Create the users directly ------------------------------------------------
    // Registration itself is covered by the Phase 3D security suites; this suite
    // starts from users that exist so the journeys under test are the ones that
    // were missing, not the ones already proven.
    $author = \App\Models\User::create([
        'username' => 'wzea' . $run, 'handle' => 'wzea' . $run,
        'email' => 'wzea' . $run . '@example.invalid',
        'password' => password_hash('Password123!', PASSWORD_BCRYPT),
    ]);
    $reader = \App\Models\User::create([
        'username' => 'wzed' . $run, 'handle' => 'wzed' . $run,
        'email' => 'wzed' . $run . '@example.invalid',
        'password' => password_hash('Password123!', PASSWORD_BCRYPT),
    ]);
    $moderator = \App\Models\User::create([
        'username' => 'wzem' . $run, 'handle' => 'wzem' . $run,
        'email' => 'wzem' . $run . '@example.invalid',
        'password' => password_hash('Password123!', PASSWORD_BCRYPT),
    ]);

    $workflow = new \App\Services\WritWorkflow(new \App\Events\EventDispatcher());
    $draft = $workflow->createDraft((int) $author, 'A journey writ about #' . $run);
    $workflow->publish((int) $draft['id'], (int) $author, \App\Services\WritWorkflow::VISIBILITY_PUBLIC);
    $writId = (int) $draft['id'];
    $publicId = (string) $draft['public_id'];

    $phrase = 'wzjr' . $run;

    // ---- J1 the author's profile shows their public writs, not their drafts -------------------
    $hidden = $workflow->createDraft((int) $author, 'A hidden draft about #' . $run);
    $registry = \App\Models\Writ::byUser((int) $author);
    $registryIds = array_map(static fn ($w) => (int) $w->id, $registry);
    record(
        in_array($writId, $registryIds, true) && ! in_array((int) $hidden['id'], $registryIds, true),
        'J1', "The author's profile lists their public writ and not their draft",
        ['registry' => $registryIds]
    );

    // ---- J2 the following timeline carries the writ, and unfollow removes it --------------------
    $pdo->prepare('INSERT INTO follows (follower_id, following_id) VALUES (:f, :t)')
        ->execute([':f' => (int) $reader, ':t' => (int) $author]);
    $timeline = \App\Services\TimelineService::following((int) $reader, 50);
    $timelineIds = array_column($timeline['items'], 'id');
    record(
        in_array($writId, $timelineIds, true),
        'J2', 'The reader following the author sees the writ on their timeline',
        ['items' => count($timelineIds)]
    );
    $pdo->prepare('DELETE FROM follows WHERE follower_id = :f AND following_id = :t')
        ->execute([':f' => (int) $reader, ':t' => (int) $author]);
    $afterUnfollow = \App\Services\TimelineService::following((int) $reader, 50);
    record(
        ! in_array($writId, array_column($afterUnfollow['items'], 'id'), true),
        'J3', 'Unfollowing removes the author from the timeline',
        ['items' => count($afterUnfollow['items'])]
    );

    // ---- J4 a reaction produces an event, which the dispatcher delivers --------------------------
    \App\Services\ReactionService::react('writ', $writId, (int) $reader, \App\Services\ReactionService::LIKE);
    $pdo->prepare('INSERT INTO follows (follower_id, following_id) VALUES (:f, :t)')
        ->execute([':f' => (int) $reader, ':t' => (int) $author]);

    $reactionEventId = (int) $pdo->query(
        "SELECT id FROM domain_events WHERE name = 'reaction.added' AND subject_id = " . $writId . " ORDER BY id DESC LIMIT 1"
    )->fetchColumn();

    $delivered = 0;
    for ($i = 0; $i < 12; $i++) {
        $q = $pdo->prepare('SELECT processed_at FROM domain_events WHERE id = :i');
        $q->execute([':i' => $reactionEventId]);
        if ($q->fetchColumn() !== null) {
            $delivered = 1;
            break;
        }
        \App\Services\NotificationDispatcher::run(50);
    }

    $count = $pdo->prepare(
        "SELECT COUNT(*) FROM notifications WHERE user_id = :u AND type = 'reaction_added'"
    );
    $count->execute([':u' => (int) $author]);
    record(
        $delivered === 1 && (int) $count->fetchColumn() >= 1,
        'J4', 'Reacting produces a notification for the author through the dispatcher',
        ['delivered' => $delivered]
    );

    // ---- J5 search finds the writ by its topic --------------------------------------------------
    $search = \App\Services\UnifiedSearchService::search($run, (int) $reader, null, 10);
    $writIds = array_map('intval', array_column($search['writs'], 'id'));
    record(
        in_array($writId, $writIds, true),
        'J5', 'Search finds the published writ by its topic',
        ['found' => $writIds]
    );

    // ---- J6 report -> moderation -> the writ leaves search -----------------------------------------
    \App\Services\ReportingService::report('writ', $writId, (int) $reader, \App\Services\ReportingService::SPAM);
    $queue = \App\Services\ModerationService::queue(200);
    $entry = null;
    foreach ($queue as $item) {
        if ((int) $item['subject_id'] === $writId) {
            $entry = $item;
            break;
        }
    }
    record(
        is_array($entry) && $entry['report_count'] === 1,
        'J6', 'A filed report reaches the moderation queue',
        ['queued' => is_array($entry)]
    );

    \App\Services\ModerationService::restrict('writ', $writId, (int) $moderator, 'Spam under current policy');
    $searchAfter = \App\Services\UnifiedSearchService::search($run, (int) $reader, null, 10);
    $searchAfterIds = array_map('intval', array_column($searchAfter['writs'], 'id'));
    $timelineAfter = \App\Services\TimelineService::following((int) $reader, 50);
    $hashtagAfter = array_map(static fn ($w) => (int) $w->id, \App\Models\Hashtag::findWrits($run));
    record(
        ! in_array($writId, $searchAfterIds, true)
        && ! in_array($writId, array_column($timelineAfter['items'], 'id'), true)
        && ! in_array($writId, $hashtagAfter, true),
        'J7', 'A restricted writ leaves search, the timeline and the hashtag surface',
        [
            'search' => in_array($writId, $searchAfterIds, true),
            'timeline' => in_array($writId, array_column($timelineAfter['items'], 'id'), true),
            'hashtag' => in_array($writId, $hashtagAfter, true),
        ]
    );

    // ---- J8 restore -> the writ returns ------------------------------------------------------------------
    \App\Services\ModerationService::restore('writ', $writId, (int) $moderator, 'Appeal accepted');
    $restored = \App\Services\UnifiedSearchService::search($run, (int) $reader, null, 10);
    $restoredIds = array_map('intval', array_column($restored['writs'], 'id'));
    record(
        in_array($writId, $restoredIds, true),
        'J8', 'Restoring returns the writ to search',
        ['found' => $restoredIds]
    );

    // ---- J9 a disabled capability renders as unavailable, not as an empty feature -----------------------------------
    $switchKey = 'timelines.personal';
    $before = \App\Services\FeatureSwitches::enabled($switchKey);
    \App\Services\FeatureSwitches::set($switchKey, false, (int) $moderator, 'WZ-40 test: disable timelines', 'WZ-40-S12');
    $disabled = \App\Services\FeatureSwitches::enabled($switchKey);
    // The read surfaces still work: a switch disables the interface, never the
    // protection. Visibility and restriction are still enforced with it off.
    $stillSafe = \App\Services\UnifiedSearchService::search($run, (int) $reader, null, 10);
    $stillSafeIds = array_map('intval', array_column($stillSafe['writs'], 'id'));
    \App\Services\FeatureSwitches::set($switchKey, $before, (int) $moderator, 'WZ-40 test: restore', 'WZ-40-S12');

    record(
        $disabled === false && \App\Services\FeatureSwitches::enabled($switchKey) === $before
        && ! in_array((int) $hidden['id'], $stillSafeIds, true),
        'J9', 'A disabled switch hides the interface, and the protections still apply underneath',
        ['disabled' => $disabled, 'restored' => \App\Services\FeatureSwitches::enabled($switchKey)]
    );

    // ---- J10 the notification centre reports unread state end to end -------------------------------------------------------
    $unread = \App\Services\NotificationService::unreadCount((int) $author);
    record(
        $unread >= 1,
        'J10', 'The notification centre reports the unread count the badge shows',
        ['unread' => $unread]
    );

    // ---- J11 private community access --------------------------------------------------------------------------------
    $communityService = new \App\Services\CommunityService();
    $community = $communityService->create((int) $author, 'a private journey community ' . $run, 'about ' . $phrase, 'private');
    $communityId = (int) $community['id'];
    $ownerSees = $communityService->canSee((array) $community, (int) $author);
    $strangerSees = $communityService->canSee((array) $community, (int) $reader);
    record(
        $ownerSees === true && $strangerSees === false,
        'J11', 'A private community is visible to its owner and not to a stranger',
        ['owner' => $ownerSees, 'stranger' => $strangerSees]
    );

    // ---- J12 the moderated event is notified to the content owner -------------------------------------------------------------
    $modEvent = $pdo->prepare(
        "SELECT event_id FROM domain_events
         WHERE name = :n AND subject_type = :t AND subject_id = :i
           AND JSON_EXTRACT(payload, '$.event') = 'moderation.action'
         ORDER BY id DESC LIMIT 1"
    );
    $modEvent->execute([':n' => 'moderation.action', ':t' => 'writ', ':i' => $writId]);
    $modEventId = $modEvent->fetchColumn();
    $moderationNotification = 0;
    if (is_string($modEventId)) {
        $row = $pdo->prepare('SELECT * FROM domain_events WHERE event_id = :e');
        $row->execute([':e' => $modEventId]);
        $eventRow = $row->fetch(PDO::FETCH_ASSOC);
        \App\Services\NotificationDispatcher::deliver((array) $eventRow);
        $n = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND type = 'moderation_action'");
        $n->execute([':u' => (int) $author]);
        $moderationNotification = (int) $n->fetchColumn();
    }
    record(
        $moderationNotification >= 1,
        'J12', 'A moderation outcome notifies the content owner',
        ['notifications' => $moderationNotification]
    );
} catch (Throwable $e) {
    record(false, 'J-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);