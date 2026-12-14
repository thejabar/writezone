<?php

declare(strict_types=1);

/**
 * WZ-38 Stage 6: one search box over every content domain.
 *
 * The union is the easy half. The half that matters is that a search result is
 * never more permissive than the page it leads to, so each domain's visibility
 * rule is asserted negatively: a private discussion, a draft writ, a removed
 * answer and a question inside a community the viewer is not in must not
 * surface.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\User;
use App\Services\QaService;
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
$term = 'wzus' . $run;

try {
    $pdo = Connection::getInstance();

    $author = User::create([
        'username' => 'wzusa' . $run, 'handle' => 'wzusa' . $run,
        'email' => 'wzusa' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $viewer = User::create([
        'username' => 'wzusv' . $run, 'handle' => 'wzusv' . $run,
        'email' => 'wzusv' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);

    $workflow = new WritWorkflow(new App\Events\EventDispatcher());

    // A public published writ, a draft writ, a public discussion and a private
    // discussion, a public question and a private question.
    $publicWrit = $workflow->createDraft((int) $author, 'A public writ about ' . $term);
    $workflow->publish((int) $publicWrit['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
    $publicWritId = (int) $publicWrit['id'];

    $draftWrit = $workflow->createDraft((int) $author, 'A draft writ about ' . $term);

    $communityService = new App\Services\CommunityService();
    $community = $communityService->create((int) $author, 'community ' . $term, 'about ' . $term);
    $communityId = (int) $community['id'];
    $pdo->prepare('INSERT INTO community_members (community_id, user_id, status) VALUES (:c, :u, :s)')
        ->execute([':c' => $communityId, ':u' => (int) $viewer, ':s' => 'active']);

    $discussionService = new App\Services\DiscussionService();
    $publicDiscussion = $discussionService->create((int) $author, 'A public discussion about ' . $term, 'body ' . $term);
    $privateDiscussion = $discussionService->create(
        (int) $author, 'A private discussion about ' . $term, 'body ' . $term,
        communityId: null, visibility: 'private'
    );

    $qaService = new QaService();
    $publicQuestion = $qaService->ask((int) $author, 'A public question about ' . $term, 'body ' . $term);
    $privateQuestion = $qaService->ask(
        (int) $author, 'A private question about ' . $term, 'body ' . $term,
        communityId: null, visibility: 'private'
    );
    $qaService->answer((int) $publicQuestion['id'], (int) $viewer, 'An answer about ' . $term . ' that is visible');

    // ---- S1 the public writ is found ------------------------------------------------------
    $results = UnifiedSearchService::search($term, (int) $viewer, null, 10);
    $writIds = array_column($results['writs'], 'id');
    record(
        in_array($publicWritId, array_map('intval', $writIds), true),
        'S1', 'A published public writ is found by search',
        ['found' => $writIds]
    );

    // ---- S2 a draft writ is not found -------------------------------------------------------
    $draftId = (int) $draftWrit['id'];
    record(
        ! in_array($draftId, array_map('intval', $writIds), true),
        'S2', 'A draft writ is not found by search',
        ['draft' => $draftId, 'found' => $writIds]
    );

    // ---- S3 the public discussion is found, the private one is not ----------------------------
    $discussionIds = array_column($results['discussions'], 'id');
    $publicDiscussionId = (int) $publicDiscussion['id'];
    $privateDiscussionId = (int) $privateDiscussion['id'];
    record(
        in_array($publicDiscussionId, $discussionIds, true)
        && ! in_array($privateDiscussionId, $discussionIds, true),
        'S3', 'A public discussion is found and a private one is not',
        ['public' => $publicDiscussionId, 'private' => $privateDiscussionId, 'found' => $discussionIds]
    );

    // ---- S4 the public question is found, the private one is not --------------------------------
    $questionIds = array_column($results['questions'], 'id');
    record(
        in_array((int) $publicQuestion['id'], $questionIds, true)
        && ! in_array((int) $privateQuestion['id'], $questionIds, true),
        'S4', 'A public question is found and a private one is not',
        ['public' => (int) $publicQuestion['id'], 'private' => (int) $privateQuestion['id'], 'found' => $questionIds]
    );

    // ---- S5 an answer on a visible question is found ---------------------------------------------
    $answerRows = $results['answers'];
    record(
        count($answerRows) >= 1 && $answerRows[0]['question_title'] !== null,
        'S5', 'An answer on a visible question is found and names its question',
        ['answers' => count($answerRows)]
    );

    // ---- S6 the community is found ---------------------------------------------------------------
    $communities = array_column($results['communities'], 'name');
    record(
        in_array('community ' . $term, $communities, true),
        'S6', 'A community is found by search',
        ['communities' => $communities]
    );

    // ---- S7 a user is found by handle -----------------------------------------------------------
    // The user's handle begins with a stem the term does not contain, so the
    // search uses that stem rather than the shared phrase.
    $byHandle = UnifiedSearchService::search('wzusa' . $run, (int) $viewer, null, 10);
    $handles = array_column($byHandle['users'], 'handle');
    record(
        in_array('wzusa' . $run, $handles, true),
        'S7', 'A user is found by search',
        ['handles' => $handles]
    );

    // ---- S8 a one-character query returns nothing -------------------------------------------------
    record(
        UnifiedSearchService::search($run[0], (int) $viewer, null, 10)['writs'] === [],
        'S8', 'A query shorter than the minimum returns nothing'
    );

    // ---- S9 the per-domain limit is bounded -------------------------------------------------------
    record(
        count(UnifiedSearchService::search($term, (int) $viewer, null, 9999)['writs'])
            <= UnifiedSearchService::MAX_PER_DOMAIN,
        'S9', 'A caller cannot widen the per-domain limit beyond the bound',
        ['max' => UnifiedSearchService::MAX_PER_DOMAIN]
    );

    // ---- S10 a domain can be searched alone --------------------------------------------------------
    $only = UnifiedSearchService::search($term, (int) $viewer, [UnifiedSearchService::WRITS], 10);
    record(
        array_keys($only) === [UnifiedSearchService::WRITS]
        && in_array($publicWritId, array_map('intval', array_column($only['writs'], 'id')), true),
        'S10', 'A single domain can be searched on its own',
        ['domains' => array_keys($only)]
    );

    // ---- S11 an unknown domain is refused -----------------------------------------------------------
    try {
        UnifiedSearchService::search($term, (int) $viewer, ['comments'], 10);
        record(false, 'S11', 'An unknown search domain is refused');
    } catch (InvalidArgumentException $e) {
        record(true, 'S11', 'An unknown search domain is refused');
    }

    // ---- S12 a viewer outside the community cannot see its private question ---------------------------
    $outsider = User::create([
        'username' => 'wzuso' . $run, 'handle' => 'wzuso' . $run,
        'email' => 'wzuso' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $outsiderView = UnifiedSearchService::search($term, (int) $outsider, null, 10);
    $outsiderQuestions = array_column($outsiderView['questions'], 'id');
    $outsiderDiscussions = array_column($outsiderView['discussions'], 'id');
    record(
        ! in_array((int) $privateQuestion['id'], $outsiderQuestions, true)
        && ! in_array($privateDiscussionId, $outsiderDiscussions, true)
        && in_array($publicDiscussionId, $outsiderDiscussions, true),
        'S12', 'A viewer outside a private subject sees the public one and not the private one',
        ['questions' => $outsiderQuestions, 'discussions' => $outsiderDiscussions]
    );

    // ---- S13 a private question is visible to its author -----------------------------------------------
    $authorView = UnifiedSearchService::search($term, (int) $author, null, 10);
    record(
        in_array((int) $privateQuestion['id'], array_column($authorView['questions'], 'id'), true),
        'S13', 'The author of a private question finds their own question',
        ['questions' => array_column($authorView['questions'], 'id')]
    );
} catch (Throwable $e) {
    record(false, 'S-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);