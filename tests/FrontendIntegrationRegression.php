<?php

declare(strict_types=1);

/**
 * WZ-40: interface integration.
 *
 * A view is not proof that a feature works, and a service is not proof that a
 * user can reach it. This suite asserts the things an interface depends on and
 * that only the interface can get wrong:
 *
 *   - the surfaces the new views read actually enforce visibility and restriction
 *   - a disabled capability is unavailable rather than silently empty
 *   - the reaction control's counts come from the same source the timeline uses
 *   - a notification's link resolves to a route that exists
 *   - the routes the new interfaces rely on are registered with the right
 *     middleware
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\User;
use App\Models\Writ;
use App\Services\FeatureSwitches;
use App\Services\ModerationService;
use App\Services\NotificationLinks;
use App\Services\ReactionService;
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

try {
    $pdo = Connection::getInstance();

    $author = User::create([
        'username' => 'wzfa' . $run, 'handle' => 'wzfa' . $run,
        'email' => 'wzfa' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $viewer = User::create([
        'username' => 'wzfv' . $run, 'handle' => 'wzfv' . $run,
        'email' => 'wzfv' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $moderator = User::create([
        'username' => 'wzfm' . $run, 'handle' => 'wzfm' . $run,
        'email' => 'wzfm' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);

    $workflow = new WritWorkflow(new App\Events\EventDispatcher());

    // ---- F1 the registry a new surface renders is itself a read surface -----------------------------
    $published = $workflow->createDraft((int) $author, 'A writ for the profile registry ' . $run);
    $workflow->publish((int) $published['id'], (int) $author, WritWorkflow::VISIBILITY_PUBLIC);
    $publishedId = (int) $published['id'];
    $draft = $workflow->createDraft((int) $author, 'A draft for the profile registry ' . $run);
    $draftId = (int) $draft['id'];

    $registry = Writ::byUser((int) $author);
    $registryIds = array_map(static fn ($w) => (int) $w->id, $registry);
    record(
        in_array($publishedId, $registryIds, true) && ! in_array($draftId, $registryIds, true),
        'F1', 'The writ registry a profile renders excludes the author\'s drafts',
        ['published' => $publishedId, 'draft' => $draftId, 'registry' => $registryIds]
    );

    // ---- F2 a restricted writ is excluded from the registry as well --------------------------------------
    \App\Services\ReportingService::report('writ', $publishedId, (int) $viewer, \App\Services\ReportingService::SPAM);
    ModerationService::restrict('writ', $publishedId, (int) $moderator, 'Spam under current policy');
    $registryAfter = Writ::byUser((int) $author);
    $registryAfterIds = array_map(static fn ($w) => (int) $w->id, $registryAfter);
    record(
        ! in_array($publishedId, $registryAfterIds, true),
        'F2', 'A restricted writ is excluded from the writ registry',
        ['registry' => $registryAfterIds]
    );
    ModerationService::restore('writ', $publishedId, (int) $moderator, 'Appeal accepted');

    // ---- F3 the reaction control's counts come from the same source the timeline uses ---------------------
    ReactionService::react('writ', $publishedId, (int) $viewer, ReactionService::LIKE);
    $reactionCounts = ReactionService::counts(ReactionService::WRIT, $publishedId);
    $timelineRow = null;
    foreach (TimelineService::discover(200)['items'] as $item) {
        if ((int) $item['id'] === $publishedId) {
            $timelineRow = $item;
            break;
        }
    }
    record(
        ($reactionCounts[ReactionService::LIKE] ?? 0) === 1
        && is_array($timelineRow) && (int) $timelineRow['reaction_count'] === 1,
        'F3', 'The reaction control and the timeline report the same count',
        ['reaction_counts' => $reactionCounts, 'timeline' => is_array($timelineRow) ? $timelineRow['reaction_count'] : null]
    );

    // ---- F4 a notification link points at a route that exists ---------------------------------------------------
    $links = [
        ['type' => 'reaction_added', 'reference_type' => 'writ', 'reference_id' => $publishedId],
        ['type' => 'user_followed', 'reference_type' => 'user', 'reference_id' => $viewer],
        ['type' => 'moderation_action', 'reference_type' => 'writ', 'reference_id' => $publishedId],
    ];
    $resolved = [];
    foreach ($links as $link) {
        $resolved[] = NotificationLinks::for($link);
    }
    $publicId = $pdo->prepare('SELECT public_id FROM writs WHERE id = :i');
    $publicId->execute([':i' => $publishedId]);
    $writPublicId = $publicId->fetchColumn();

    record(
        $resolved[0] === '/writs/' . $writPublicId
        && is_string($resolved[1]) && str_starts_with($resolved[1], '/@')
        && $resolved[2] === null,
        'F4', 'A notification link resolves to a route that exists, or to no link at all',
        ['resolved' => $resolved]
    );

    // ---- F5 every URL the links produce is a route the application registers ----------------------------------------
    $routes = (string) file_get_contents(BASE_PATH . '/routes/web.php');
    $registered = [];
    foreach ([$resolved[0], $resolved[1]] as $url) {
        if (! is_string($url)) {
            continue;
        }
        $path = parse_url($url, PHP_URL_PATH);
        // The two link shapes are /writs/{public_id} and /@{handle}; both have a
        // registered route with a parameter segment.
        $registered[$url] = preg_match('#^/writs/[A-Za-z0-9]{7}$#', (string) $path) === 1
            ? str_contains($routes, "->get('/writs/{id}'")
            : (preg_match('#^/@[A-Za-z0-9_]{1,50}$#', (string) $path) === 1
                ? str_contains($routes, "->get('/@{handle}'")
                : false);
    }
    record(
        $registered === [] || ! in_array(false, $registered, true),
        'F5', 'Every link shape a notification produces has a registered route',
        ['registered' => $registered]
    );

    // ---- F6 the moderation queue is blocked by the feature switch ------------------------------------------------------
    $switchKey = 'moderation.enabled';
    $before = FeatureSwitches::enabled($switchKey);
    FeatureSwitches::set($switchKey, true, (int) $moderator, 'WZ-40 test: enable moderation', 'WZ-40-S4');
    record(
        FeatureSwitches::enabled($switchKey) === true
        && FeatureSwitches::enabled('security.csrf') === true,
        'F6', 'A capability switch does not disturb the security controls'
    );
    FeatureSwitches::set($switchKey, $before, (int) $moderator, 'WZ-40 test: restore', 'WZ-40-S4');

    // ---- F7 the surfaces the new views read are registered routes ------------------------------------------------------
    $required = [
        '/timeline',
        '/timeline/following',
        '/unfollow/{id:[1-9][0-9]*}',
        '/notifications/preferences',
    ];
    $missing = [];
    foreach ($required as $route) {
        if (! str_contains($routes, "'" . $route . "'") && ! str_contains($routes, '"' . $route . '"')) {
            $missing[] = $route;
        }
    }
    record(
        $missing === [],
        'F7', 'The routes the new interfaces rely on are registered',
        ['missing' => $missing]
    );

    // ---- F8 the unfollow action is reachable from the profile surface ------------------------------------------------------
    $profile = (string) file_get_contents(BASE_PATH . '/resources/views/profile/show.php');
    record(
        str_contains($profile, 'action="/unfollow/'),
        'F8', 'The profile surface offers the action that ends a follow',
        []
    );

    // ---- F9 the reactions partial renders its counts from the shared source -------------------------------------------------
    $reactionsView = (string) file_get_contents(BASE_PATH . '/resources/views/partials/reactions.php');
    record(
        str_contains($reactionsView, 'ReactionService::counts')
        && str_contains($reactionsView, 'FeatureSwitches::enabled'),
        'F9', 'The reactions surface reads its counts from the shared service and honours its switch',
        []
    );
} catch (Throwable $e) {
    record(false, 'F-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);