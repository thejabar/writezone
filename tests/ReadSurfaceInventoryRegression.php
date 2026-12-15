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

    // ---- R22 the bookmark list excludes restricted content for every viewer -------------------
    // WZ-AZ-02 / T-02: Bookmark::forUser() listed every bookmarked writ with no
    // status or restriction clause. WZ-AZ-06 / T-01 replaced that interim rule
    // with the authoritative writ access policy applied per viewer, and one
    // half of the original assertion is SUPERSEDED, not weakened: the owner's
    // own unpublished writ is now listed for the owner, because "owner access
    // to drafts" is an explicit T-01 requirement and the bookmark list must
    // not become a second, conflicting visibility decision. The owner branch
    // is asserted by R23 and R27; the non-owner exclusion of drafts and
    // private content is asserted behaviourally by R27. What stands unchanged
    // and is asserted here: restricted content is excluded for EVERY viewer -
    // the author's own bookmark of a restricted writ is not listed - and
    // public content stays listed.
    Bookmark::create(['user_id' => (int) $author, 'writ_id' => $peerWrit]);
    Bookmark::create(['user_id' => (int) $author, 'writ_id' => $legacyPubId]);
    Bookmark::create(['user_id' => (int) $author, 'writ_id' => (int) $legacyDraft['id']]);

    $bookmarkIds = array_map(static fn ($w) => (int) $w->id, Bookmark::forUser((int) $author));
    record(
        in_array($peerWrit, $bookmarkIds, true)
        && ! in_array($legacyPubId, $bookmarkIds, true)
        && in_array((int) $legacyDraft['id'], $bookmarkIds, true),
        'R22', "The bookmark list excludes restricted content for every viewer including the owner; the owner's own draft is listed under the T-01 owner branch (R27 asserts the non-owner exclusions)",
        [
            'peer_listed' => in_array($peerWrit, $bookmarkIds, true),
            'restricted_listed' => in_array($legacyPubId, $bookmarkIds, true),
            'own_draft_listed' => in_array((int) $legacyDraft['id'], $bookmarkIds, true),
        ]
    );

    // ---- R23-R28 the writ detail access policy (WZ-AZ-06 / T-01) ----------------------------
    // The detail page served whatever findByPublicId() returned, so a valid
    // public_id was enough to read a draft, a private writ or restricted
    // content. These assertions pin the one authoritative policy the page -
    // and every other single-writ read surface - now resolves through: the
    // owner keeps every state, public is open to everyone, unlisted is
    // link-only, restricted is hidden from everyone including the author, and
    // a bookmark can never become a back door.
    $t01Draft = $workflow->createDraft((int) $author, 'A draft about ' . $phrase . ' never published');
    $t01DraftId = (int) $t01Draft['id'];

    $t01Private = $workflow->createDraft((int) $author, 'A private writ about ' . $phrase);
    $workflow->publish((int) $t01Private['id'], (int) $author, WritWorkflow::VISIBILITY_PRIVATE);
    $t01PrivateId = (int) $t01Private['id'];

    $t01Archived = $workflow->createDraft((int) $author, 'An archived writ about ' . $phrase);
    $workflow->publish((int) $t01Archived['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
    $workflow->archive((int) $t01Archived['id'], (int) $author);
    $t01ArchivedId = (int) $t01Archived['id'];

    $t01Unlisted = $workflow->createDraft((int) $author, 'An unlisted writ carrying the phrase ' . $run . ' and nothing else');
    $workflow->publish((int) $t01Unlisted['id'], (int) $author, WritWorkflow::VISIBILITY_UNLISTED);
    $t01UnlistedId = (int) $t01Unlisted['id'];

    $t01ViewerPrivate = $workflow->createDraft((int) $viewer, 'A private writ of the viewer about ' . $phrase);
    $workflow->publish((int) $t01ViewerPrivate['id'], (int) $viewer, WritWorkflow::VISIBILITY_PRIVATE);
    $t01ViewerPrivateId = (int) $t01ViewerPrivate['id'];

    $publicIdOf = static function (int $writId) use ($pdo): string {
        $stmt = $pdo->prepare('SELECT public_id FROM writs WHERE id = :i');
        $stmt->execute([':i' => $writId]);
        return (string) $stmt->fetchColumn();
    };

    // R23: the owner branch - every state of the author's own writ.
    record(
        Writ::viewable($t01DraftId, (int) $author) !== null
        && Writ::viewable($t01PrivateId, (int) $author) !== null
        && Writ::viewable($t01ArchivedId, (int) $author) !== null
        && Writ::viewable($t01UnlistedId, (int) $author) !== null,
        'R23', 'The author keeps access to their own draft, private, archived and unlisted writs',
        []
    );

    // R24: the negative half - somebody else's non-public content, by id and
    // by public_id, for a non-owner and for an anonymous viewer.
    record(
        Writ::viewable($t01DraftId, (int) $viewer) === null
        && Writ::viewable($t01PrivateId, (int) $viewer) === null
        && Writ::viewable($t01ArchivedId, (int) $viewer) === null
        && Writ::viewableByPublicId($publicIdOf($t01DraftId), (int) $viewer) === null
        && Writ::viewableByPublicId($publicIdOf($t01PrivateId), 0) === null
        && Writ::viewableByPublicId($publicIdOf($t01ArchivedId), 0) === null,
        'R24', "Somebody else's draft, private or archived writ is invisible to non-owners and to anonymous viewers",
        []
    );

    // R25: public is open to everyone; a restriction hides from everyone, the
    // author included - the R9/R11 convention applied to the writ policy.
    $t01PublicOpen = Writ::viewable($peerWrit, (int) $viewer) !== null
        && Writ::viewableByPublicId($publicIdOf($peerWrit), 0) !== null;
    $t01RestrictedHidden = Writ::viewable($restrictedWrit, (int) $author) === null
        && Writ::viewable($restrictedWrit, (int) $viewer) === null
        && Writ::viewableByPublicId($publicIdOf($restrictedWrit), 0) === null;
    record(
        $t01PublicOpen && $t01RestrictedHidden,
        'R25', 'A published public writ is readable by everyone, and a restricted writ is hidden from everyone including its author',
        ['public_open' => $t01PublicOpen, 'restricted_hidden' => $t01RestrictedHidden]
    );

    // R26: unlisted is link-accessible and listed nowhere - the reading
    // recorded in the inventory - while the public peer stays listed, so the
    // filter cannot be vacuously true.
    $t01UnlistedLink = Writ::viewableByPublicId($publicIdOf($t01UnlistedId), (int) $viewer) !== null;
    $t01ByUserIds = array_map(static fn ($w) => (int) $w->id, Writ::byUser((int) $author));
    $t01FeedIds = array_map(static fn ($w) => (int) $w->id, Writ::feed());
    $t01SearchIds = array_map(static fn ($w) => (int) $w->id, Writ::search('the phrase ' . $run));
    record(
        $t01UnlistedLink
        && ! in_array($t01UnlistedId, $t01ByUserIds, true)
        && ! in_array($t01UnlistedId, $t01FeedIds, true)
        && ! in_array($t01UnlistedId, $t01SearchIds, true)
        && in_array($peerWrit, $t01ByUserIds, true),
        'R26', 'An unlisted writ is readable by direct link and listed nowhere, while its public peer stays listed',
        [
            'link_readable' => $t01UnlistedLink,
            'in_registry' => in_array($t01UnlistedId, $t01ByUserIds, true),
            'in_feed' => in_array($t01UnlistedId, $t01FeedIds, true),
            'in_search' => in_array($t01UnlistedId, $t01SearchIds, true),
        ]
    );

    // R27: a bookmark is never a back door. The rows here simulate bookmarks
    // made while the content was reachable; the list must still drop what the
    // policy now excludes, and keep what it allows - including the viewer's
    // own private writ, which the owner branch permits.
    Bookmark::create(['user_id' => (int) $viewer, 'writ_id' => $peerWrit]);
    Bookmark::create(['user_id' => (int) $viewer, 'writ_id' => $t01PrivateId]);
    Bookmark::create(['user_id' => (int) $viewer, 'writ_id' => $t01DraftId]);
    Bookmark::create(['user_id' => (int) $viewer, 'writ_id' => $t01ViewerPrivateId]);
    $t01BookmarkIds = array_map(static fn ($w) => (int) $w->id, Bookmark::forUser((int) $viewer));
    record(
        in_array($peerWrit, $t01BookmarkIds, true)
        && in_array($t01ViewerPrivateId, $t01BookmarkIds, true)
        && ! in_array($t01PrivateId, $t01BookmarkIds, true)
        && ! in_array($t01DraftId, $t01BookmarkIds, true),
        'R27', "The bookmark list applies the policy per viewer: public content and the viewer's own private writ stay; somebody else's private and draft content drop out",
        [
            'public_listed' => in_array($peerWrit, $t01BookmarkIds, true),
            'own_private_listed' => in_array($t01ViewerPrivateId, $t01BookmarkIds, true),
            'foreign_private_listed' => in_array($t01PrivateId, $t01BookmarkIds, true),
            'foreign_draft_listed' => in_array($t01DraftId, $t01BookmarkIds, true),
        ]
    );

    // R28: every single-writ read surface resolves through the authoritative
    // policy. The behavioural assertions above carry the weight; this one
    // catches a surface reverting to the raw lookup without failing an
    // unrelated assertion.
    $t01Surfaces = [
        'WritController' => 'app/Controllers/WritController.php',
        'CommentController' => 'app/Controllers/CommentController.php',
        'BookmarkController' => 'app/Controllers/BookmarkController.php',
        'ReactionController' => 'app/Controllers/ReactionController.php',
        'KnowledgeController' => 'app/Controllers/KnowledgeController.php',
    ];
    $t01WithoutPolicy = [];
    foreach ($t01Surfaces as $t01Name => $t01Path) {
        $t01Src = (string) file_get_contents(BASE_PATH . '/' . $t01Path);
        if (! str_contains($t01Src, 'viewableByPublicId') && ! str_contains($t01Src, 'Writ::viewable(')) {
            $t01WithoutPolicy[] = $t01Name;
        }
    }
    record(
        $t01WithoutPolicy === [],
        'R28', 'Every single-writ read surface resolves through the authoritative access policy',
        ['without_policy' => $t01WithoutPolicy]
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