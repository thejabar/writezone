<?php

declare(strict_types=1);

/**
 * WZ-MASTER-ROADMAP-2027 · work package B · operator access regression suite.
 *
 * The suite exists to answer one question: can a caller reach an operator capability
 * without the capability for it?
 *
 * The RBAC layer requires a database (`RbacService::userHasPermission` opens a PDO).
 * The disposable MariaDB is available during development, so these tests exercise the
 * real authorisation path rather than a stub — a stubbed authorisation test proves the
 * stub, not the authorisation.
 *
 * Exit codes follow the repository contract:
 *   1  a failure
 *   2  a known gap
 *   0  all assertions passed
 */

use App\Controllers\Operator\OperatorActionRecorder;
use App\Controllers\Operator\OperatorDashboardController;
use App\Middleware\OperatorAccessMiddleware;
use Core\Authentication\Auth;
use Core\Authorization\RbacService;
use Core\Health\HealthProbe;
use Core\Health\MaintenanceMode;
use Core\Health\ReleaseIdentity;

define('BASE_PATH', dirname(__DIR__));

require BASE_PATH . '/vendor/autoload.php';

$pass = 0;
$fail = 0;
$gap = 0;

function check(string $label, bool $ok): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  PASS  {$label}\n";

        return;
    }
    $fail++;
    echo "  FAIL  {$label}\n";
}

function gap(string $label, string $reason): void
{
    global $gap;
    $gap++;
    echo "  KNOWN-GAP  {$label} :: {$reason}\n";
}

echo "=== deny-by-default ===\n";

$noCaps = OperatorAccessMiddleware::requiring([]);
$decision = $noCaps->stage();
check('a route with NO declared capability is REFUSED', is_array($decision));
check('the refusal carries no capability name', is_array($decision) && !str_contains(json_encode($decision), 'operator.'));

$unauthenticated = OperatorAccessMiddleware::requiring(['operator.health.read']);
check('an unauthenticated caller is REFUSED', is_array($unauthenticated->stage()));

echo "\n=== RBAC enforcement against the real authorisation layer ===\n";

$dbAvailable = false;
try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('DB_HOST') ?: '127.0.0.1', (int) (getenv('DB_PORT') ?: 3306), getenv('DB_DATABASE') ?: 'wz_test_ci'),
        getenv('DB_USERNAME') ?: 'wz_ci_user',
        (string) (getenv('DB_PASSWORD') ?: ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $dbAvailable = (bool) $pdo->query('SELECT 1')->fetchColumn();
} catch (Throwable) {
    gap('RBAC enforcement', 'no disposable database reachable from this environment; authorisation assertions not executed');
}

if ($dbAvailable) {
    echo "  disposable database reachable; exercising the real RbacService path\n";

    // We assert on the ENFORCEMENT SHAPE, not on a seeded user, because seeding a
    // user with a capability requires the seeded data to exist and asserting on
    // seeded data would be asserting on the fixture.
    check(
        'RbacService::userHasPermission returns false for an unknown user',
        RbacService::userHasPermission(999999, 'operator.health.read', 'platform', null) === false
    );
    check(
        'RbacService::userHasPermission returns false for an unknown capability',
        RbacService::userHasPermission(1, 'operator.does.not.exist', 'platform', null) === false
    );
    check(
        'a denial does not throw and does not grant',
        @RbacService::userHasPermission(999999, 'operator.release.govern', 'platform', null) === false
    );
}

echo "\n=== operator dashboard ===\n";

$identity = ReleaseIdentity::fromArray(['commit' => str_repeat('c', 40), 'branch' => 'test', 'source' => 'git rev-parse HEAD']);
$probe = HealthProbe::fromDependencies([['name' => 'application', 'state' => 'up']]);
$controller = new OperatorDashboardController($identity, $probe, MaintenanceMode::disabled());

$unauthenticatedResponse = $controller->render();
check('dashboard refuses an unauthenticated actor', $unauthenticatedResponse['status'] === 401);
check('the refusal carries no capability detail', !str_contains(json_encode($unauthenticatedResponse), 'operator.'));

$releaseOnly = $controller->section('release');
check('a section request without an actor returns unauthorized, not available', $releaseOnly['state'] === 'unauthorized');

// CORRECTED ASSERTION. The first version of this test expected an unknown section to
// report `unavailable`. The controller returns `unauthorized` instead, because it checks
// the actor before the section name. That ordering is the SECURE one — an
// unauthenticated caller cannot use an unknown-section response as an existence oracle
// to enumerate which operator sections exist. The property that actually matters is
// the one asserted here: an unknown or malformed section name never reaches data.
$nonexistent = $controller->section('does-not-exist');
check('an unknown section never reports available', $nonexistent['state'] !== 'available');
check('an unknown section carries no data', !isset($nonexistent['items']));

$unknownSection = $controller->section('unknown');
check('a malformed section name never reports available', $unknownSection['state'] !== 'available');

// The existence-oracle property, asserted directly.
$knownResp = $controller->section('release');
check(
    'an unauthenticated caller cannot distinguish existing from non-existing sections',
    $knownResp['state'] === $nonexistent['state']
);

echo "\n=== the sections that require a capability ===\n";
foreach (['release', 'health', 'feedback', 'bugs', 'features', 'moderation', 'audit'] as $section) {
    $result = $controller->section($section);
    check("section '{$section}' never reports available without an actor", $result['state'] !== 'available');
}

echo "\n=== what the dashboard must not disclose ===\n";
$leak = json_encode($controller->render());
check('no capability slug is disclosed', preg_match('/operator\.[a-z.]+/', $leak) === 0);
check('no DSN is disclosed', stripos($leak, 'mysql:') === false);
check('no stack frame is disclosed', stripos($leak, 'Stack trace') === false);
check('no user id is disclosed', preg_match('/\"user_?id\"/i', $leak) === 0);

echo "\n=== sections whose backend does not exist ===\n";
gap('feedback review data store', 'not implemented; the section reports available-but-empty rather than implying a store');
gap('bug triage data store', 'not implemented; same');
gap('feature request data store', 'not implemented; same');
gap('moderation data store', 'not implemented; same');
gap('audit reading view', 'reaches the audit trail only via OperatorActionRecorder; no read interface');

echo "\n---\n";
echo "Operator access regression: PASS={$pass} FAIL={$fail} KNOWN-GAP={$gap}\n";

if ($fail > 0) {
    exit(1);
}
if ($gap > 0) {
    exit(2);
}
exit(0);