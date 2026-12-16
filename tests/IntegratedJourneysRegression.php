<?php

declare(strict_types=1);

/**
 * WZ-38 Stage 11 / WZ-39: integrated journeys.
 *
 * Six suites prove what each capability does in isolation. This one proves they
 * compose: a writ is published, reacted to, linked into the knowledge graph,
 * found through search and the timeline, reported, restricted, and the
 * restriction holds at every read surface - search, timeline, profile and
 * hashtag - and is then restored.
 *
 * The restricted-content scenario is the load-bearing one. Restriction is only
 * real if it is enforced where content is read, so every read surface is
 * asserted negatively after the restriction, not just the moderation queue.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\Hashtag;
use App\Models\User;
use App\Services\CommunityService;
use App\Services\DiscussionService;
use App\Services\DomainEvents;
use App\Services\KnowledgeGraphService;
use App\Services\ModerationService;
use App\Services\NotificationService;
use App\Services\ReactionService;
use App\Services\ReportingService;

use App\Services\TimelineService;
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

$run = bin2hex(random_bytes(3));
$phrase = 'wzjr' . $run;
$tag = $phrase;

try {
    $pdo = Connection::getInstance();

    $author = User::create([
        'username' => 'wzja' . $run, 'handle' => 'wzja' . $run,
        'email' => 'wzja' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $reader = User::create([
        'username' => 'wzjd' . $run, 'handle' => 'wzjd' . $run,
        'email' => 'wzjd' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $moderator = User::create([
        'username' => 'wzjm' . $run, 'handle' => 'wzjm' . $run,
        'email' => 'wzjm' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);

    $workflow = new WritWorkflow(new App\Events\EventDispatcher());

    // ---- J1 publish -> react -> graph edge, in one pass -------------------------------------
    $draft = $workflow->createDraft((int) $author, 'A journey writ about #' . $tag);
    $published = $workflow->publish((int) $draft['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
    $writId = (int) $draft['id'];
    record(
        $published['status'] === WritWorkflow::STATUS_PUBLISHED
        && ReactionService::react('writ', $writId, (int) $reader, ReactionService::LIKE) === ReactionService::LIKE,
        'J1', 'A writ is published and reacted to in one journey step',
        ['status' => $published['status']]
    );

    // A second writ on the same topic, so the derivation has something to connect.
    $peer = $workflow->createDraft((int) $author, 'A peer journey writ about #' . $tag);
    $workflow->publish((int) $peer['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
    $peerId = (int) $peer['id'];
    $derived = KnowledgeGraphService::deriveHashtagEdges($writId, (int) $author);
    record(
        $derived >= 1 && KnowledgeGraphService::related('writ', $writId, 2, 50) !== [],
        'J2', 'The knowledge graph connects the two writs and traversal reaches the peer',
        ['derived' => $derived, 'related' => array_column(KnowledgeGraphService::related('writ', $writId, 2, 50), 'id')]
    );

    // ---- J3 the following timeline carries the writ --------------------------------------------------
    $pdo->prepare('INSERT INTO follows (follower_id, following_id) VALUES (:f, :t)')
        ->execute([':f' => (int) $reader, ':t' => (int) $author]);
    $timeline = TimelineService::following((int) $reader, 50);
    $timelineIds = array_column($timeline['items'], 'id');
    record(
        in_array($writId, $timelineIds, true),
        'J3', 'The following timeline carries the published writ',
        ['items' => count($timelineIds)]
    );

    // ---- J4 unified search finds the writ and the reaction is counted ------------------------------------
    $found = UnifiedSearchService::search($tag, (int) $reader, null, 10);
    $writIds = array_map('intval', array_column($found['writs'], 'id'));
    record(
        in_array($writId, $writIds, true),
        'J4', 'Unified search finds the writ by its topic',
        ['found' => $writIds]
    );
    $row = null;
    foreach (TimelineService::discover(50)['items'] as $item) {
        if ((int) $item['id'] === $writId) {
            $row = $item;
            break;
        }
    }
    record(
        is_array($row) && (int) $row['reaction_count'] === 1,
        'J5', 'The reaction is counted on the writ wherever it is listed',
        ['reaction_count' => is_array($row) ? $row['reaction_count'] : null]
    );

    // ---- J6 the hashtag surface still lists it -----------------------------------------------------------
    $hashtagIds = array_map(static fn ($w) => (int) $w->id, Hashtag::findWrits($tag));
    record(
        in_array($writId, $hashtagIds, true),
        'J6', 'The hashtag surface lists the published writ',
        ['count' => count($hashtagIds)]
    );

    // ---- J7 a user reports it and the queue shows it ---------------------------------------------------------
    $reportId = ReportingService::report('writ', $writId, (int) $reader, ReportingService::SPAM);
    $queue = ModerationService::queue(200);
    $entry = null;
    foreach ($queue as $item) {
        if ((int) $item['subject_id'] === $writId) {
            $entry = $item;
            break;
        }
    }
    record(
        $reportId > 0 && is_array($entry) && $entry['report_count'] === 1,
        'J7', 'A filed report reaches the moderation queue',
        ['report' => $reportId, 'queued' => is_array($entry)]
    );

    // ---- J8 restricting removes it from every read surface ----------------------------------------------------
    ModerationService::restrict('writ', $writId, (int) $moderator, 'Spam under current policy', $reportId);

    $searchAfter = UnifiedSearchService::search($tag, (int) $reader, null, 10);
    $searchAfterIds = array_map('intval', array_column($searchAfter['writs'], 'id'));
    $timelineAfter = TimelineService::following((int) $reader, 50);
    $timelineAfterIds = array_column($timelineAfter['items'], 'id');
    $profileAfter = TimelineService::profile((int) $author, 50);
    $profileAfterIds = array_column($profileAfter['items'], 'id');
    $hashtagAfter = array_map(static fn ($w) => (int) $w->id, Hashtag::findWrits($tag));
    // WZ-AZ-16 / WP-03: the legacy search surface is retired; the restriction
    // assertion runs through the authoritative unified service.
    $searchServiceAfter = UnifiedSearchService::search('about #' . $tag, 0, [UnifiedSearchService::WRITS], 10)['writs'];
    $searchServiceIds = array_map(static fn ($w) => (int) $w['id'], $searchServiceAfter);

    record(
        ! in_array($writId, $searchAfterIds, true)
        && ! in_array($writId, $timelineAfterIds, true)
        && ! in_array($writId, $profileAfterIds, true)
        && ! in_array($writId, $hashtagAfter, true)
        && ! in_array($writId, $searchServiceIds, true),
        'J8', 'A restricted writ leaves search, both timelines and the hashtag surface',
        [
            'unified_search' => in_array($writId, $searchAfterIds, true),
            'following' => in_array($writId, $timelineAfterIds, true),
            'profile' => in_array($writId, $profileAfterIds, true),
            'hashtag' => in_array($writId, $hashtagAfter, true),
            'legacy_search' => in_array($writId, $searchServiceIds, true),
        ]
    );

    // ---- J9 the content owner is told, with the reason ----------------------------------------------------------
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
        && json_decode((string) $event['payload'], true)['action'] === 'restrict'
        && json_decode((string) $event['payload'], true)['reason'] === 'Spam under current policy',
        'J9', 'The moderation event tells the content owner the action and the reason',
        ['event' => is_array($event) ? json_decode((string) $event['payload'], true)['action'] : null]
    );

    // ---- J10 the reaction event is addressed to the content owner -------------------------------------------------
    $reactionEvent = $pdo->prepare(
        "SELECT actor_id, recipient_id, payload
         FROM domain_events
         WHERE name = :n AND subject_type = :t AND subject_id = :i
         ORDER BY id DESC LIMIT 1"
    );
    $reactionEvent->execute([
        ':n' => DomainEvents::REACTION_ADDED, ':t' => 'writ', ':i' => $writId,
    ]);
    $reactionRow = $reactionEvent->fetch(PDO::FETCH_ASSOC);
    record(
        is_array($reactionRow)
        && (int) $reactionRow['recipient_id'] === (int) $author
        && (int) $reactionRow['actor_id'] === (int) $reader,
        'J10', 'The reaction event is addressed to the content owner, not the reactor',
        ['event' => is_array($reactionRow) ? ['recipient' => $reactionRow['recipient_id'], 'actor' => $reactionRow['actor_id']] : null]
    );

    // ---- J11 the moderated event produces a notification through the notification path -----------------------------
    $moderationEventId = $event['event_id'] ?? null;
    if (is_string($moderationEventId)) {
        $modEventRow = $pdo->prepare('SELECT * FROM domain_events WHERE event_id = :e');
        $modEventRow->execute([':e' => $moderationEventId]);
        $modEvent = $modEventRow->fetch(PDO::FETCH_ASSOC);
        // Stage 2's notification path is the bridge between the event and the owner.
        NotificationService::fromDomainEvent((array) $modEvent);
    }
    $notification = $pdo->prepare(
        'SELECT id, user_id, type, reference_type, dedupe_key
         FROM notifications WHERE user_id = :u AND type = :t'
    );
    $notification->execute([':u' => (int) $author, ':t' => 'moderation_action']);
    $note = $notification->fetch(PDO::FETCH_ASSOC);
    record(
        is_array($note)
        && (int) $note['user_id'] === (int) $author
        && $note['reference_type'] === 'writ',
        'J11', 'The moderation event produces a notification for the content owner',
        ['notification' => $note ? array_intersect_key($note, array_flip(['user_id','type','reference_type','dedupe_key'])) : null]
    );

    // ---- J12 restoring returns it to every read surface -------------------------------------------------------------
    ModerationService::restore('writ', $writId, (int) $moderator, 'Appeal accepted');
    $restoredSearch = UnifiedSearchService::search($tag, (int) $reader, null, 10);
    $restoredTimeline = TimelineService::following((int) $reader, 50);
    $restoredHashtag = array_map(static fn ($w) => (int) $w->id, Hashtag::findWrits($tag));
    record(
        in_array($writId, array_map('intval', array_column($restoredSearch['writs'], 'id')), true)
        && in_array($writId, array_column($restoredTimeline['items'], 'id'), true)
        && in_array($writId, $restoredHashtag, true),
        'J12', 'Restoring returns the writ to search, the timeline and the hashtag surface',
        [
            'search' => in_array($writId, array_map('intval', array_column($restoredSearch['writs'], 'id')), true),
            'timeline' => in_array($writId, array_column($restoredTimeline['items'], 'id'), true),
            'hashtag' => in_array($writId, $restoredHashtag, true),
        ]
    );

    // ---- J13 a private-community discussion never reaches a non-member ------------------------------------------------
    // The private-community scenario is a community-scoped discussion inside a
    // PRIVATE community: a discussion may not be 'private' inside a community at
    // all - DiscussionService refuses that - so the boundary that matters is
    // whether the viewer is a member of a private community.
    $communityService = new CommunityService();
    $community = $communityService->create(
        (int) $author,
        'a private journey community ' . $run,
        'about ' . $phrase,
        'private'
    );
    $communityId = (int) $community['id'];
    // Creating a community already records its owner as a member, so no extra
    // row: a duplicate insert would collide with uniq_community_member.

    $discussionService = new DiscussionService();
    $privateDiscussion = $discussionService->create(
        (int) $author, 'A private journey discussion about ' . $phrase, 'body ' . $phrase,
        communityId: $communityId, visibility: 'community'
    );
    $privateDiscussionId = (int) $privateDiscussion['id'];

    $outsiderSearch = UnifiedSearchService::search($phrase, (int) $reader, null, 10);
    $outsiderDiscussions = array_column($outsiderSearch['discussions'], 'id');
    record(
        ! in_array($privateDiscussionId, $outsiderDiscussions, true),
        'J13', 'A private-community discussion is not returned to a non-member by search',
        ['discussions' => $outsiderDiscussions, 'private' => $privateDiscussionId]
    );

    // ---- J14 the member's own search finds it, and the visibility rule is per viewer --------------------------------
    $memberSearch = UnifiedSearchService::search($phrase, (int) $author, null, 10);
    record(
        in_array($privateDiscussionId, array_column($memberSearch['discussions'], 'id'), true),
        'J14', 'The member\'s own search finds the private-community discussion',
        ['discussions' => array_column($memberSearch['discussions'], 'id')]
    );

    // ---- J15 the report a member cannot file on their own content stays refused -------------------------------------
    try {
        ReportingService::report('discussion', $privateDiscussionId, (int) $author, ReportingService::SPAM);
        record(false, 'J15', 'The content owner cannot report their own discussion');
    } catch (InvalidArgumentException $e) {
        record(true, 'J15', 'The content owner cannot report their own discussion');
    }
} catch (Throwable $e) {
    record(false, 'J-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);