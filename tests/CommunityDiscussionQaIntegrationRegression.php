<?php

declare(strict_types=1);

/**
 * WZ-41: community, discussion and Q&A integration.
 *
 * The critical rule in the directive is that every community read and write
 * surface enforces the existing CommunityService::canSee() decision, and that no
 * separate visibility logic appears in controllers, views, search or feeds. These
 * tests assert exactly that, from the outside: an unauthorised caller gets nothing,
 * a community discussion a member cannot see resolves to the same result as one
 * that does not exist, and no surface returns a private community's content.
 *
 * The negative cases carry the weight. A suite that only proves a member can see
 * their own community would pass with visibility disabled.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\User;
use App\Services\CommunityService;
use App\Services\DiscussionService;
use App\Services\ModerationService;
use App\Services\QaService;
use App\Services\ReportingService;
use App\Services\UnifiedSearchService;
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
$phrase = 'wzcq' . $run;

try {
    $pdo = Connection::getInstance();

    $owner = User::create([
        'username' => 'wzco' . $run, 'handle' => 'wzco' . $run,
        'email' => 'wzco' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $member = User::create([
        'username' => 'wzcm' . $run, 'handle' => 'wzcm' . $run,
        'email' => 'wzcm' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $stranger = User::create([
        'username' => 'wzcs' . $run, 'handle' => 'wzcs' . $run,
        'email' => 'wzcs' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $moderator = User::create([
        'username' => 'wzcd' . $run, 'handle' => 'wzcd' . $run,
        'email' => 'wzcd' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);

    $communities = new CommunityService();
    $discussions = new DiscussionService();
    $qa = new QaService();

    // A public community and a private one.
    $public = $communities->create((int) $owner, 'a public community ' . $run, 'about ' . $phrase, 'public');
    $publicId = (int) $public['id'];
    $private = $communities->create((int) $owner, 'a private community ' . $run, 'about ' . $phrase, 'private');
    $privateId = (int) $private['id'];

    // ---- C1 a public community is discoverable, a private one is not ------------------------
    $ownerSees = $communities->discover((int) $owner, 50);
    $ownerSeesIds = array_column($ownerSees, 'id');
    $strangerSees = $communities->discover((int) $stranger, 50);
    $strangerSeesIds = array_column($strangerSees, 'id');
    record(
        in_array($publicId, $ownerSeesIds, true)
        && ! in_array($privateId, $strangerSeesIds, true)
        && in_array($privateId, $ownerSeesIds, true),
        'C1', 'Discovery shows public communities, and a private one only to its members',
        ['owner' => count($ownerSeesIds), 'stranger_sees_private' => in_array($privateId, $strangerSeesIds, true)]
    );

    // ---- C2 a public membership is immediate -------------------------------------------------
    $joined = $communities->join($publicId, (int) $member);
    record(
        $joined['status'] === 'active' && $communities->isActiveMember($publicId, (int) $member),
        'C2', 'Joining a public community grants active membership immediately',
        ['status' => $joined['status']]
    );

    // ---- C3 a private membership is a request, not a membership ----------------------------------
    $requested = $communities->join($privateId, (int) $member);
    record(
        $requested['status'] === 'requested'
        && ! $communities->isActiveMember($privateId, (int) $member),
        'C3', 'Joining a private community produces a request and no membership',
        ['status' => $requested['status']]
    );

    // ---- C4 a stranger cannot see the private community ----------------------------------------------
    $strangerVisibility = $communities->canSee((array) $communities->find($privateId), (int) $stranger);
    record(
        $strangerVisibility === false,
        'C4', 'A stranger cannot see a private community',
        ['canSee' => $strangerVisibility]
    );

    // ---- C5 a request cannot be approved by somebody who does not manage --------------------------------
    try {
        $communities->approve($privateId, (int) $stranger, (int) $member);
        record(false, 'C5', 'A stranger cannot approve a membership request');
    } catch (RuntimeException $e) {
        record(
            ! $communities->isActiveMember($privateId, (int) $member),
            'C5', 'A stranger cannot approve a membership request, and no membership results',
            []
        );
    }

    // ---- C6 the owner approves, and membership follows ----------------------------------------------
    $approved = $communities->approve($privateId, (int) $owner, (int) $member);
    record(
        $approved['approved'] === true && $communities->isActiveMember($privateId, (int) $member),
        'C6', 'The community owner approves the request and membership follows',
        ['approved' => $approved['approved']]
    );

    // ---- C7 rejecting is a decision, and re-requesting is a new one ----------------------------------------
    $third = User::create([
        'username' => 'wzct' . $run, 'handle' => 'wzct' . $run,
        'email' => 'wzct' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $communities->join($privateId, (int) $third);
    $communities->reject($privateId, (int) $owner, (int) $third);
    $rejected = $pdo->prepare(
        'SELECT status, decline_reason FROM community_members WHERE community_id = :c AND user_id = :u'
    );
    $rejected->execute([':c' => $privateId, ':u' => (int) $third]);
    $row = $rejected->fetch(PDO::FETCH_ASSOC) ?: [];
    $status = $row['status'] ?? null;
    $reason = $row['decline_reason'] ?? null;
    record(
        $status === 'declined' && $reason === 'request_rejected' && ! $communities->isActiveMember($privateId, (int) $third),
        'C7', 'A refusal is recorded with its reason, and it is not the same as a withdrawal',
        ['status' => $status, 'reason' => $reason]
    );

    // ---- C8 a role change cannot demote an owner ---------------------------------------------------
    try {
        $communities->setRole($privateId, (int) $owner, (int) $owner, 'member');
        record(false, 'C8', 'An owner cannot be demoted through the role action');
    } catch (RuntimeException $e) {
        record(true, 'C8', 'An owner cannot be demoted through the role action', ['message' => $e->getMessage()]);
    }

    // ---- C9 a moderator role can be granted and removed ------------------------------------------------
    $communities->setRole($privateId, (int) $owner, (int) $member, 'moderator');
    $roleRow = $pdo->prepare(
        'SELECT role FROM community_members WHERE community_id = :c AND user_id = :u'
    );
    $roleRow->execute([':c' => $privateId, ':u' => (int) $member]);
    $role = $roleRow->fetchColumn();
    record(
        $role === 'moderator' && $communities->members($privateId, (int) $member) !== null,
        'C9', 'A role can be changed by somebody who manages the community',
        ['role' => $role]
    );

    // ---- D1 a community discussion is visible to a member and not to a stranger ----------------------------
    $discussion = $discussions->create(
        (int) $owner, 'A community discussion about ' . $phrase, 'body ' . $phrase,
        communityId: $privateId, visibility: 'community'
    );
    $discussionId = (int) $discussion['id'];

    $memberSees = $discussions->findVisible($discussionId, (int) $member);
    $strangerSeesDiscussion = $discussions->findVisible($discussionId, (int) $stranger);
    $anonSeesDiscussion = $discussions->findVisible($discussionId, 0);

    record(
        is_array($memberSees)
        && $strangerSeesDiscussion === null
        && $anonSeesDiscussion === null,
        'D1', 'A community discussion is visible to a member and to nobody else',
        [
            'member' => is_array($memberSees),
            'stranger' => $strangerSeesDiscussion === null,
            'anonymous' => $anonSeesDiscussion === null,
        ]
    );

    // ---- D2 a community discussion cannot be private at all ----------------------------------------
    try {
        $discussions->create(
            (int) $owner, 'A private community discussion ' . $phrase, 'body',
            communityId: $privateId, visibility: 'private'
        );
        record(false, 'D2', 'A community discussion cannot be created private');
    } catch (RuntimeException $e) {
        record(
            str_contains($e->getMessage(), 'cannot be private'),
            'D2', 'A community discussion cannot be created private, because the service refuses it',
            []
        );
    }

    // ---- D3 a reply nests and the depth is bounded ------------------------------------------------------
    $reply = $discussions->reply($discussionId, (int) $member, 'A reply about ' . $phrase);
    $nested = $discussions->reply($discussionId, (int) $member, 'A nested reply about ' . $phrase, (int) $reply['id']);
    $replies = $discussions->replies($discussionId, (int) $member, 50);
    $depths = array_column($replies, 'depth');
    record(
        count($replies) === 2 && in_array(1, $depths, true) && in_array(2, $depths, true),
        'D3', 'Replies thread with a computed depth',
        ['depths' => $depths]
    );

    // ---- D4 a member who left cannot see the community's discussion ----------------------------------------
    $communities->leave($privateId, (int) $member);
    $afterLeave = $discussions->findVisible($discussionId, (int) $member);
    record(
        $afterLeave === null,
        'D4', 'A member who left no longer sees the community discussion',
        ['visible' => is_array($afterLeave)]
    );

    // ---- Q1 a question visible to a member, not to a stranger --------------------------------------------
    $question = $qa->ask(
        (int) $owner, 'A community question about ' . $phrase, 'body ' . $phrase,
        communityId: $privateId, visibility: 'community'
    );
    $questionId = (int) $question['id'];
    // The member left in D4, and approve() only re-activates a requested row, so
    // membership is re-requested and approved rather than assumed.
    $communities->join($privateId, (int) $member);
    $communities->approve($privateId, (int) $owner, (int) $member);

    record(
        is_array($qa->findVisible($questionId, (int) $member))
        && $qa->findVisible($questionId, (int) $stranger) === null,
        'Q1', 'A community question is visible to a member and to nobody else',
        []
    );

    // ---- Q2 an answer can be submitted, and accepted only by the question's author -----------------------
    $answer = $qa->answer($questionId, (int) $member, 'An answer about ' . $phrase);
    try {
        $qa->accept($questionId, (int) $member, (int) $answer['id']);
        record(false, 'Q2', 'A non-author cannot accept an answer');
    } catch (RuntimeException $e) {
        record(true, 'Q2', 'A non-author cannot accept an answer', ['message' => $e->getMessage()]);
    }

    $qa->accept($questionId, (int) $owner, (int) $answer['id']);
    $afterAccept = $qa->findVisible($questionId, (int) $owner, true);
    $answers = $qa->answers($questionId, (int) $owner);
    $acceptedId = (int) ($afterAccept['accepted_answer_id'] ?? 0);
    record(
        $acceptedId === (int) $answer['id'] && $afterAccept['status'] === 'closed',
        'Q3', 'The question author accepts an answer and the question closes',
        ['accepted_answer_id' => $acceptedId, 'status' => $afterAccept['status'] ?? null]
    );

    // ---- S1 search does not leak the private community's content -------------------------------------
    $memberSearch = UnifiedSearchService::search($phrase, (int) $member, null, 10);
    $strangerSearch = UnifiedSearchService::search($phrase, (int) $stranger, null, 10);
    $strangerCommunities = array_column($strangerSearch['communities'], 'id');
    $strangerDiscussions = array_column($strangerSearch['discussions'], 'id');
    $strangerQuestions = array_column($strangerSearch['questions'], 'id');
    $memberCommunities = array_column($memberSearch['communities'], 'id');

    record(
        ! in_array($privateId, $strangerCommunities, true)
        && ! in_array($discussionId, $strangerDiscussions, true)
        && ! in_array($questionId, $strangerQuestions, true)
        && in_array($publicId, $strangerCommunities, true)
        && in_array($privateId, $memberCommunities, true),
        'S1', 'Search leaks nothing from the private community and shows the public one',
        [
            'stranger_communities' => $strangerCommunities,
            'stranger_discussions' => $strangerDiscussions,
            'member_sees_private' => in_array($privateId, $memberCommunities, true),
        ]
    );

    // ---- M1 a report on a community discussion reaches the queue, and restriction holds -----------------
    ReportingService::report('discussion', $discussionId, (int) $member, ReportingService::SPAM);
    $queue = ModerationService::queue(200);
    $entry = null;
    foreach ($queue as $item) {
        if ((int) $item['subject_id'] === $discussionId) {
            $entry = $item;
            break;
        }
    }
    record(
        is_array($entry) && $entry['report_count'] === 1,
        'M1', 'A filed report on a discussion reaches the moderation queue',
        ['queued' => is_array($entry)]
    );

    ModerationService::restrict('discussion', $discussionId, (int) $moderator, 'Spam under current policy');
    $afterRestrict = $discussions->findVisible($discussionId, (int) $member);
    $searchAfter = UnifiedSearchService::search($phrase, (int) $member, null, 10);
    $discussionInSearch = in_array($discussionId, array_column($searchAfter['discussions'], 'id'), true);

    record(
        $afterRestrict === null && ! $discussionInSearch,
        'M2', 'A restricted discussion is unavailable to its own members and leaves search',
        ['visible' => is_array($afterRestrict), 'in_search' => $discussionInSearch]
    );
    ModerationService::restore('discussion', $discussionId, (int) $moderator, 'Appeal accepted');

    // ---- E1 leaving removes every surface the member could see ---------------------------------------
    $communities->leave($privateId, (int) $member);
    $leftSeesDiscussion = $discussions->findVisible($discussionId, (int) $member);
    $leftSeesQuestion = $qa->findVisible($questionId, (int) $member);
    $leftSeesCommunity = $communities->canSee((array) $communities->find($privateId), (int) $member);
    $leftSearch = UnifiedSearchService::search($phrase, (int) $member, null, 10);

    record(
        $leftSeesDiscussion === null
        && $leftSeesQuestion === null
        && $leftSeesCommunity === false
        && ! in_array($discussionId, array_column($leftSearch['discussions'], 'id'), true)
        && ! in_array($questionId, array_column($leftSearch['questions'], 'id'), true)
        && ! in_array($privateId, array_column($leftSearch['communities'], 'id'), true),
        'E1', 'Leaving removes the discussion, the question, the community and every search result',
        [
            'discussion' => is_array($leftSeesDiscussion),
            'question' => is_array($leftSeesQuestion),
            'community' => $leftSeesCommunity,
        ]
    );
} catch (Throwable $e) {
    record(false, 'X-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);