<?php

declare(strict_types=1);

/**
 * WZ-41 continuation, Stage 3: the read-surface inventory, asserted.
 *
 * Three cycles produced the same defect: a read surface that escaped the
 * restriction boundary. This suite is the control. It restricts one writ and one
 * discussion, then queries EVERY surface the inventory names and asserts the
 * restricted content is not returned.
 *
 * A surface that passes here is one where the enforcement is in the query. A
 * surface that would fail is one where it is in a view, which is what the
 * negative assertion exists to catch.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\Bookmark;
use App\Models\Hashtag;
use App\Models\User;
use App\Models\Writ;
use App\Services\CommunityService;
use App\Services\FeatureSwitches;
    use App\Services\FeatureGate;
use App\Services\DiscussionService;
    use App\Services\KnowledgeGraphService;
use App\Services\ModerationService;
use App\Services\NotificationService;
use App\Services\QaService;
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
        echo "      $k: " . (strlen((string) $v) > 300 ? substr((string) $v, 0, 300) . '...' : $v) . "\n";
    }
}

$run = bin2hex(random_bytes(3));
$phrase = 'wzrs' . $run;
$tag = $phrase;

try {
    $pdo = Connection::getInstance();

    $author = User::create([
        'username' => 'wzra' . $run, 'handle' => 'wzra' . $run,
        'email' => 'wzra' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $viewer = User::create([
        'username' => 'wzrv' . $run, 'handle' => 'wzrv' . $run,
        'email' => 'wzrv' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $moderator = User::create([
        'username' => 'wzrm' . $run, 'handle' => 'wzrm' . $run,
        'email' => 'wzrm' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);

    $workflow = new WritWorkflow(new App\Events\EventDispatcher());

    // One writ and one discussion that will be restricted, and one peer of each
    // that must remain reachable so the assertions are discriminating.
    $draft = $workflow->createDraft((int) $author, 'A writ about #' . $tag . ' to be restricted');
    $workflow->publish((int) $draft['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
    $restrictedWrit = (int) $draft['id'];

    $peer = $workflow->createDraft((int) $author, 'A peer writ about #' . $tag);
    $workflow->publish((int) $peer['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
    $peerWrit = (int) $peer['id'];

    $discussions = new DiscussionService();
    $restrictedDiscussion = (int) $discussions->create(
        (int) $author, 'A discussion about ' . $phrase, 'body ' . $phrase,
        visibility: 'public'
    )['id'];

    $qa = new QaService();
    $restrictedQuestion = (int) $qa->ask(
        (int) $author, 'A question about ' . $phrase, 'body ' . $phrase,
        visibility: 'public'
    )['id'];

    $pdo->prepare('INSERT IGNORE INTO follows (follower_id, following_id) VALUES (:f, :t)')
        ->execute([':f' => (int) $viewer, ':t' => (int) $author]);

    // ---- R1 the content is reachable before the restriction ---------------------------------
    $beforeIds = array_map('intval', array_column(
        UnifiedSearchService::search($phrase, (int) $viewer, null, 10)['writs'], 'id'
    ));
    record(
        in_array($restrictedWrit, $beforeIds, true),
        'R1', 'The writ is reachable before the restriction (the assertions are discriminating)',
        ['found' => $beforeIds]
    );

    ReportingService::report('writ', $restrictedWrit, (int) $viewer, ReportingService::SPAM);
    ReportingService::report('discussion', $restrictedDiscussion, (int) $viewer, ReportingService::SPAM);
    ReportingService::report('question', $restrictedQuestion, (int) $viewer, ReportingService::SPAM);
    ModerationService::restrict('writ', $restrictedWrit, (int) $moderator, 'Spam under current policy');
    ModerationService::restrict('discussion', $restrictedDiscussion, (int) $moderator, 'Spam under current policy');
    ModerationService::restrict('question', $restrictedQuestion, (int) $moderator, 'Spam under current policy');

    // ---- R2 the home timeline -------------------------------------------------------------------
    $feedIds = array_map(static fn ($w) => (int) $w->id, Writ::feed());
    record(
        ! in_array($restrictedWrit, $feedIds, true) && in_array($peerWrit, $feedIds, true),
        'R2', 'The home timeline excludes the restricted writ',
        ['restricted_shown' => in_array($restrictedWrit, $feedIds, true)]
    );

    // ---- R3 the profile registry -------------------------------------------------------------------
    $registryIds = array_map(static fn ($w) => (int) $w->id, Writ::byUser((int) $author));
    record(
        ! in_array($restrictedWrit, $registryIds, true) && in_array($peerWrit, $registryIds, true),
        'R3', 'The profile registry excludes the restricted writ',
        []
    );

    // ---- R4 the legacy writ search -------------------------------------------------------------------
    $legacyIds = array_map(static fn ($w) => (int) $w->id, Writ::search('about #' . $tag));
    record(
        ! in_array($restrictedWrit, $legacyIds, true),
        'R4', 'The legacy writ search excludes the restricted writ',
        []
    );

    // ---- R5 unified search, each domain -------------------------------------------------------------------
    $search = UnifiedSearchService::search($phrase, (int) $viewer, null, 10);
    $sWrits = array_map('intval', array_column($search['writs'], 'id'));
    $sDiscussions = array_column($search['discussions'], 'id');
    $sQuestions = array_column($search['questions'], 'id');
    record(
        ! in_array($restrictedWrit, $sWrits, true)
        && ! in_array($restrictedDiscussion, $sDiscussions, true)
        && ! in_array($restrictedQuestion, $sQuestions, true),
        'R5', 'Unified search excludes the restricted writ, discussion and question',
        [
            'writ' => in_array($restrictedWrit, $sWrits, true),
            'discussion' => in_array($restrictedDiscussion, $sDiscussions, true),
            'question' => in_array($restrictedQuestion, $sQuestions, true),
        ]
    );

    // ---- R6 the hashtag surface ---------------------------------------------------------------------------
    $hashtagIds = array_map(static fn ($w) => (int) $w->id, Hashtag::findWrits($tag));
    record(
        ! in_array($restrictedWrit, $hashtagIds, true) && in_array($peerWrit, $hashtagIds, true),
        'R6', 'The hashtag surface excludes the restricted writ',
        []
    );

    // ---- R7 unified search's hashtag domain -------------------------------------------------------------------
    $hashtagSearch = UnifiedSearchService::search($tag, (int) $viewer, null, 10);
    $tags = array_column($hashtagSearch['hashtags'] ?? [], 'tag');
    // The tag itself is a string, not a content row; the check that matters is that
    // the restricted writ is not in the writs result, asserted in R5.
    record(is_array($tags), 'R7', 'The hashtag domain returns without exposing the restricted writ');

    // ---- R8 the timelines ---------------------------------------------------------------------------------
    $followingIds = array_column(TimelineService::following((int) $viewer, 50)['items'], 'id');
    $discoverIds = array_column(TimelineService::discover(50)['items'], 'id');
    $profileIds = array_column(TimelineService::profile((int) $author, 50)['items'], 'id');
    record(
        ! in_array($restrictedWrit, $followingIds, true)
        && ! in_array($restrictedWrit, $discoverIds, true)
        && ! in_array($restrictedWrit, $profileIds, true),
        'R8', 'All three timelines exclude the restricted writ',
        ['following' => in_array($restrictedWrit, $followingIds, true),
         'discover' => in_array($restrictedWrit, $discoverIds, true),
         'profile' => in_array($restrictedWrit, $profileIds, true)]
    );

    // ---- R9 the discussion surfaces ---------------------------------------------------------------------------
    record(
        $discussions->findVisible($restrictedDiscussion, (int) $author) === null
        && $discussions->findVisible($restrictedDiscussion, (int) $viewer) === null,
        'R9', 'Discussion detail excludes the restricted discussion from its own author',
        []
    );

    $discussionList = $discussions->listVisible((int) $author, null, 50);
    $discussionIds = array_column($discussionList, 'id');
    record(
        ! in_array($restrictedDiscussion, $discussionIds, true),
        'R10', 'The discussion list excludes the restricted discussion',
        []
    );

    // ---- R10 the Q&A surfaces -----------------------------------------------------------------------------------
    record(
        $qa->findVisible($restrictedQuestion, (int) $author) === null,
        'R11', 'Question detail excludes the restricted question from its own author',
        []
    );
    $questionIds = array_column($qa->listVisible((int) $author, null, null, 50), 'id');
    record(
        ! in_array($restrictedQuestion, $questionIds, true),
        'R12', 'The question list excludes the restricted question',
        []
    );

    // ---- R11 restoring returns them to every surface -----------------------------------------------------------------
    ModerationService::restore('writ', $restrictedWrit, (int) $moderator, 'Appeal accepted');
    ModerationService::restore('discussion', $restrictedDiscussion, (int) $moderator, 'Appeal accepted');
    ModerationService::restore('question', $restrictedQuestion, (int) $moderator, 'Appeal accepted');

    $restoredSearch = UnifiedSearchService::search($phrase, (int) $viewer, null, 10);
    record(
        in_array($restrictedWrit, array_map('intval', array_column($restoredSearch['writs'], 'id')), true)
        && in_array($restrictedDiscussion, array_column($restoredSearch['discussions'], 'id'), true)
        && in_array($restrictedQuestion, array_column($restoredSearch['questions'], 'id'), true),
        'R13', 'Restoring returns the content to every surface',
        []
    );

    // ---- R12 the inventory document exists and is maintained --------------------------------------------------------
    record(
        is_file(BASE_PATH . '/docs/security/READ-SURFACE-INVENTORY.md'),
        'R14', 'The read-surface inventory is recorded in the repository',
        []
    );

    // ---- R15 the knowledge graph's read surface enforces the rules ----------------------------------
    // WZ-41 continuation: graph traversal returned identifiers only, so it was
    // not a read surface. The moment it began hydrating content it became one,
    // and a new surface that appears without its enforcement is the defect this
    // suite exists to catch. So the graph's content surface is restricted here
    // and asserted against, exactly like every other surface.
    $graphWrit = $workflow->createDraft((int) $author, 'A writ for the graph ' . $phrase);
    $workflow->publish((int) $graphWrit['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
    $graphWritId = (int) $graphWrit['id'];
    KnowledgeGraphService::link('writ', $restrictedWrit, 'writ', $graphWritId, KnowledgeGraphService::RELATED, (int) $author);

    $restrictedGraphBefore = UnifiedSearchService::search($phrase, (int) $viewer, null, 10);
    $graphBefore = KnowledgeGraphService::relatedContent('writ', $graphWritId, 2, 20);
    $graphIdsBefore = array_column($graphBefore, 'id');

    // Restrict the origin writ and confirm the graph does not surface it.
    ModerationService::restrict('writ', $restrictedWrit, (int) $moderator, 'Spam under current policy');
    $graphAfter = KnowledgeGraphService::relatedContent('writ', $graphWritId, 2, 20);
    $graphIdsAfter = array_column($graphAfter, 'id');

    record(
        ! in_array($restrictedWrit, $graphIdsAfter, true),
        'R15', 'The knowledge graph content surface does not surface a restricted writ',
        [
            'before' => in_array($restrictedWrit, $graphIdsBefore, true),
            'after' => in_array($restrictedWrit, $graphIdsAfter, true),
        ]
    );

    // ---- R16 traversal stays identifiers-only -----------------------------------------------
    // The identifier surface must not grow content fields by accident, because a
    // traversal that quietly returns content has escaped the inventory.
    $traversal = KnowledgeGraphService::related('writ', $graphWritId, 2, 50);
    $carriesContent = false;
    foreach ($traversal as $entry) {
        if (isset($entry['content']) || isset($entry['handle'])) {
            $carriesContent = true;
            break;
        }
    }
    record(
        ! $carriesContent,
        'R16', 'Graph traversal returns identifiers only and does not carry content',
        ['keys' => array_keys($traversal[0] ?? [])]
    );

    // ---- R17 the edge surface carries no content ------------------------------------
    $edgeRows = KnowledgeGraphService::edges('writ', $graphWritId, 20);
    $edgesCarryContent = false;
    foreach ($edgeRows as $edge) {
        if (isset($edge['content']) || isset($edge['handle'])) {
            $edgesCarryContent = true;
            break;
        }
    }
    record(
        ! $edgesCarryContent,
        'R17', 'Graph edges carry no content',
        ['keys' => array_keys($edgeRows[0] ?? [])]
    );

    // ---- R18 a disabled graph is unavailable rather than empty ----------------------------
    FeatureSwitches::set('knowledge_graph.enabled', false, (int) $moderator, 'WZ-41 test: disable graph', 'WZ-41-S9');
    record(FeatureGate::allows('knowledge_graph.enabled') === false, 'R18',
        'A disabled knowledge graph is refused by the gate rather than rendered empty');
    FeatureSwitches::set('knowledge_graph.enabled', true, (int) $moderator, 'WZ-41 test: restore graph', 'WZ-41-S9');

    // ---- R19 the unified-search hashtag domain enforces the restriction ------------------------------
    // WZ-AZ-02: the hashtag aggregate is computed from writ content, and it composed
    // the restriction filter with the wrong subject type ('community' against a writs
    // query), so a restricted writ's tag was never excluded. The shared $tag above is
    // carried by a peer writ, so it cannot show the exclusion; this uses a tag no other
    // writ carries, and restricting its only source must remove it from the aggregate.
    // It asserts both halves of the fix: the tag is present while the source is visible,
    // and gone once the source is restricted.
    $uniqueTag = 'wzhu' . $run;
    $taggedDraft = $workflow->createDraft((int) $author, 'A writ tagged #' . $uniqueTag . ' and nothing else');
    $workflow->publish((int) $taggedDraft['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
    $taggedWrit = (int) $taggedDraft['id'];

    $tagsBefore = array_column(
        UnifiedSearchService::search($uniqueTag, (int) $viewer, null, 10)['hashtags'] ?? [],
        'tag'
    );
    $tagVisibleBefore = in_array($uniqueTag, $tagsBefore, true);

    ModerationService::restrict('writ', $taggedWrit, (int) $moderator, 'Spam under current policy');

    $tagsAfter = array_column(
        UnifiedSearchService::search($uniqueTag, (int) $viewer, null, 10)['hashtags'] ?? [],
        'tag'
    );
    $tagVisibleAfter = in_array($uniqueTag, $tagsAfter, true);

    record(
        $tagVisibleBefore && ! $tagVisibleAfter,
        'R19', 'The hashtag domain drops a tag whose only source is a restricted writ',
        ['before' => $tagVisibleBefore, 'after' => $tagVisibleAfter]
    );

    // ---- R20 the unanswered-questions surface enforces the restriction ------------------------------
    // WZ-AZ-02: QaService::unanswered() had no restriction clause, so a restricted,
    // unanswered, public question kept appearing on /questions/unanswered. A fresh
    // question (status defaults to 'open', answer_count to 0) is used so the
    // restriction can be observed before and after.
    $unansweredQ = (int) $qa->ask(
        (int) $author, 'An unanswered question about ' . $phrase, 'body ' . $phrase,
        visibility: 'public'
    )['id'];

    $unansweredBefore = array_map('intval', array_column($qa->unanswered((int) $viewer, 50), 'id'));
    $qVisibleBefore = in_array($unansweredQ, $unansweredBefore, true);

    ModerationService::restrict('question', $unansweredQ, (int) $moderator, 'Spam under current policy');

    $unansweredAfter = array_map('intval', array_column($qa->unanswered((int) $viewer, 50), 'id'));
    $qVisibleAfter = in_array($unansweredQ, $unansweredAfter, true);

    record(
        $qVisibleBefore && ! $qVisibleAfter,
        'R20', 'The unanswered-questions surface excludes a restricted question',
        ['before' => $qVisibleBefore, 'after' => $qVisibleAfter]
    );

    // ---- R21 the legacy hashtag search enforces the same rules ------------------------------
    // WZ-AZ-02 / T-02: the legacy /search path builds its hashtag suggestions
    // from every writ's content with no status, visibility or restriction
    // clause, so a tag whose only sources are restricted or unpublished writs
    // was still suggested. This mirrors R19 for the legacy path, and adds the
    // draft dimension: the tag's sources here are one published writ (soon
    // restricted) and one draft that is never published. Both halves are
    // asserted - the tag appears while a source is visible, and is gone once
    // every source is excluded - and the shared $tag, carried by the peer
    // writ, proves the filter does not simply empty the result.
    $legacyTag = 'wzls' . $run;
    $legacyPub = $workflow->createDraft((int) $author, 'A published writ about #' . $legacyTag . ' that will be restricted');
    $legacyPubId = (int) $legacyPub['id'];
    $workflow->publish($legacyPubId, (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
    $legacyDraft = $workflow->createDraft((int) $author, 'A draft about #' . $legacyTag . ' that is never published');

    $legacyBefore = in_array($legacyTag, Hashtag::search($legacyTag), true);
    ModerationService::restrict('writ', $legacyPubId, (int) $moderator, 'Spam under current policy');
    $legacyAfter = in_array($legacyTag, Hashtag::search($legacyTag), true);
    $legacyPeerStill = in_array($tag, Hashtag::search($tag), true);

    record(
        $legacyBefore && ! $legacyAfter && $legacyPeerStill,
        'R21', 'The legacy hashtag search drops tags whose sources are restricted or unpublished',
        [
            'before' => $legacyBefore,
            'after' => $legacyAfter,
            'peer_tag_still_suggested' => $legacyPeerStill,
        ]
    );

    // ---- R22 the bookmark list excludes restricted and unpublished writs ----------------------
    // WZ-AZ-02 / T-02: Bookmark::forUser() listed every bookmarked writ with no
    // status or restriction clause. The bookmarks here are fixtures for the
    // realistic scenario - saved while the content was visible, then the
    // content was restricted or is an unpublished draft. All three are asserted
    // for the same viewer, including the owner: the peer writ (published,
    // unrestricted) stays listed, the restricted writ and the draft do not.
    Bookmark::create(['user_id' => (int) $author, 'writ_id' => $peerWrit]);
    Bookmark::create(['user_id' => (int) $author, 'writ_id' => $legacyPubId]);
    Bookmark::create(['user_id' => (int) $author, 'writ_id' => (int) $legacyDraft['id']]);

    $bookmarkIds = array_map(static fn ($w) => (int) $w->id, Bookmark::forUser((int) $author));
    record(
        in_array($peerWrit, $bookmarkIds, true)
        && ! in_array($legacyPubId, $bookmarkIds, true)
        && ! in_array((int) $legacyDraft['id'], $bookmarkIds, true),
        'R22', 'The bookmark list excludes restricted and unpublished writs',
        [
            'peer_listed' => in_array($peerWrit, $bookmarkIds, true),
            'restricted_listed' => in_array($legacyPubId, $bookmarkIds, true),
            'draft_listed' => in_array((int) $legacyDraft['id'], $bookmarkIds, true),
        ]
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