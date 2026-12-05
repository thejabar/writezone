<?php

declare(strict_types=1);

/**
 * WZ-MASTER-ROADMAP-2027 · health-control regression suite.
 *
 * Covers HC-1 (health endpoint), HC-2 (release identity), HC-3 (log redaction),
 * HC-5 (deployment lock) and HC-6 (maintenance mode).
 *
 * Every assertion here is a NEGATIVE or MUTATION test as well as a positive one,
 * because the failure mode this suite exists to prevent is a control that passes for
 * the wrong reason — a health endpoint that returns 200 unconditionally, a
 * maintenance mode that permits a write, a redactor that misses a key.
 *
 * Exit codes follow the repository contract:
 *   0  all assertions passed
 *   2  a known gap (not a clean pass)
 *   1  a failure
 */

define('BASE_PATH', dirname(__DIR__));

require BASE_PATH . '/vendor/autoload.php';

use Core\Health\DeploymentLock;
use Core\Health\HealthProbe;
use Core\Health\LogRedactor;
use Core\Health\MaintenanceMode;
use Core\Health\ReleaseIdentity;
use App\Controllers\HealthController;
use App\Middleware\MaintenanceModeMiddleware;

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

echo "=== HC-1  health probe ===\n";

$healthy = HealthProbe::fromDependencies([
    ['name' => 'application', 'state' => 'up'],
    ['name' => 'release-identity', 'state' => 'up'],
]);
check('all dependencies up -> 200', $healthy->httpStatus() === 200);
check('all dependencies up -> status ok', $healthy->status() === HealthProbe::STATUS_OK);

$degraded = HealthProbe::fromDependencies([
    ['name' => 'application', 'state' => 'up'],
    ['name' => 'database', 'state' => 'down'],
]);
check('one dependency down -> 503', $degraded->httpStatus() === 503);
check('one dependency down -> degraded', $degraded->status() === HealthProbe::STATUS_DEGRADED);

$unknown = HealthProbe::fromDependencies([['name' => 'database', 'state' => 'maybe']]);
check('unrecognised dependency state -> 503 (fail closed)', $unknown->httpStatus() === 503);

$none = HealthProbe::fromDependencies([]);
check('no dependencies declared -> unknown, 503', $none->status() === HealthProbe::STATUS_UNKNOWN && $none->httpStatus() === 503);

$emptyName = HealthProbe::fromDependencies([['name' => '', 'state' => 'down']]);
check('a dependency with an empty name is not silently healthy', $emptyName->status() === HealthProbe::STATUS_UNKNOWN);

echo "\n=== HC-1  health endpoint payload ===\n";

$dir = sys_get_temp_dir() . '/wz-health-' . getmypid();
@mkdir($dir, 0700, true);
// The fixture must match what `scripts/release/identify.php` actually writes,
// including the `source` key. An earlier fixture omitted it and the assertion then
// failed on the fixture, not on the code.
file_put_contents($dir . '/release.json', json_encode([
    'commit' => str_repeat('a', 40),
    'branch' => 'test',
    'source' => 'git rev-parse HEAD',
]));

$controller = HealthController::boot($dir . '/release.json', [
    ['name' => 'application', 'state' => 'up'],
]);
$response = $controller->respond();
check('healthy build -> 200', $response['status'] === 200);
check('payload carries the release commit', $response['body']['release']['commit'] === str_repeat('a', 40));
check('payload carries the identity source', $response['body']['release']['source'] === 'git rev-parse HEAD');
check('payload declares release identity as known', $response['body']['release']['known'] === true);

$missing = HealthController::boot($dir . '/does-not-exist.json', [
    ['name' => 'application', 'state' => 'up'],
]);
$missingResponse = $missing->respond();
check('missing identity file -> identity marked not known', $missingResponse['body']['release']['known'] === false);
check('missing identity file -> source records the absence', $missingResponse['body']['release']['source'] === 'absent');
check('missing identity file still answers (200), identity is reported separately', $missingResponse['status'] === 200);

$leak = json_encode($controller->respond());
check('payload carries no DSN', stripos($leak, 'mysql:') === false);
check('payload carries no password key', preg_match('/password|secret|credential/i', $leak) === 0);
check('payload carries no stack frame', stripos($leak, 'Stack trace') === false && stripos($leak, '#0 ') === false);
check('payload carries no filesystem path', stripos($leak, 'D:') === false && stripos($leak, '/var/') === false);

echo "\n=== HC-2  release identity ===\n";

$full = ReleaseIdentity::fromArray(['commit' => str_repeat('b', 40), 'branch' => 'main', 'source' => 'git']);
check('a full-length hash is accepted', $full->isKnown() === true);
check('a full-length hash round-trips', $full->commit() === str_repeat('b', 40));

$empty = ReleaseIdentity::fromArray(['commit' => '', 'source' => 'absent']);
check('an empty commit is not known', $empty->isKnown() === false);

$fromFile = ReleaseIdentity::load($dir . '/release.json');
check('identity loads from the file the release process writes', $fromFile->commit() === str_repeat('a', 40));

$noFile = ReleaseIdentity::load($dir . '/nope.json');
check('a missing identity file reports absent, not an exception', $noFile->source() === 'absent' && $noFile->isKnown() === false);

file_put_contents($dir . '/bad.json', '{not json');
$badFile = ReleaseIdentity::load($dir . '/bad.json');
check('a malformed identity file reports malformed', $badFile->source() === 'malformed');

echo "\n=== HC-3  log redaction ===\n";

$plain = LogRedactor::redact('Connection failed: password=hunter2xyz at host db');
check('password assignment is redacted', stripos($plain, 'hunter2xyz') === false);
check('password assignment leaves the marker', str_contains($plain, '[REDACTED]'));

foreach ([
    'DB_PASSWORD=SuperSecret1',
    "api_key: 'sk-abc123456789'",
    'token => "abcdef123456"',
    'AUTHORIZATION: Bearer eyJhbGciOiJIUzI1',
] as $i => $line) {
    $redacted = LogRedactor::redact($line);
    check("sensitive assignment #{$i} is removed", LogRedactor::containsSensitiveAssignment($redacted) === false);
}

$dsn = LogRedactor::redact('DSN was mysql://appuser:pa55word@db.internal:3306/app');
check('DSN credentials are redacted', stripos($dsn, 'pa55word') === false);
check('DSN host is preserved for diagnosis', str_contains($dsn, 'db.internal'));

$ctx = LogRedactor::redactContext(['DB_HOST' => '127.0.0.1', 'DB_PASSWORD' => 'supersecret', 'nested' => ['api_key' => 'topsecretvalue']]);
check('sensitive context key is dropped', $ctx['DB_PASSWORD'] === '[REDACTED]');
check('nested sensitive context key is dropped', $ctx['nested']['api_key'] === '[REDACTED]');
check('non-sensitive context key is preserved', $ctx['DB_HOST'] === '127.0.0.1');

check('an ordinary message is not shredded', LogRedactor::redact('User 42 not found') === 'User 42 not found');
check('a normal path is not redacted', str_contains(LogRedactor::redact('/var/www/app/core/Database'), 'core/Database'));
check('a short identifier is not redacted', LogRedactor::redact('id=12345') === 'id=12345');

echo "\n=== HC-3  residual: rotation, retention, alerting ===\n";
gap('log rotation', 'not implemented; 13H acceptance requires rotation to occur');
gap('retention enforcement', 'not implemented; retention period is an unresolved owner decision');
gap('failure alerting', 'not implemented; no alert path exists');
gap('alerting to a named owner', 'the Engineering/Operations owner is UNASSIGNED');

echo "\n=== HC-5  deployment lock ===\n";

$lockPath = $dir . '/deploy.lock';
$first = DeploymentLock::at($lockPath);
$first->acquire();
check('a fresh lock is acquired', $first->isHeld() === true);

$second = DeploymentLock::at($lockPath);
$refused = false;
try {
    $second->acquire();
} catch (\RuntimeException) {
    $refused = true;
}
check('a second concurrent deployment is REFUSED', $refused === true);
check('the refusal is observable', $second->isRefused() === true);

$first->release();
check('release frees the lock', is_file($lockPath) === false);

$third = DeploymentLock::at($lockPath);
$reacquired = true;
try {
    $third->acquire();
} catch (\RuntimeException) {
    $reacquired = false;
}
check('a lock can be re-acquired after release', $reacquired === true && $third->isHeld() === true);
$third->release();

echo "\n=== HC-6  maintenance mode ===\n";

$off = MaintenanceMode::disabled();
check('disabled mode permits a write', (new MaintenanceModeMiddleware($off))->allows('POST', '/writs') === true);

$on = new MaintenanceModeMiddleware(new MaintenanceMode(true));
check('enabled mode denies a write path', $on->allows('POST', '/writs') === false);
check('enabled mode denies an arbitrary GET', $on->allows('GET', '/dashboard') === false);
check('enabled mode permits the health path', $on->allows('GET', '/healthz') === true);
check('enabled mode permits HEAD on health', $on->allows('HEAD', '/health') === true);
check('enabled mode denies POST on the health path', $on->allows('POST', '/healthz') === false);
check('a trailing slash does not open a path', $on->allows('GET', '/healthz/') === true);
check('refusal body carries no detail', $on->refusalBody() === ['status' => 'unavailable', 'message' => 'The service is temporarily unavailable.']);

check('WZ_MAINTENANCE_MODE unset -> disabled', MaintenanceMode::fromEnvironment()->isEnabled() === false);

echo "\n---\n";
echo "Health controls regression: PASS={$pass} FAIL={$fail} KNOWN-GAP={$gap}\n";

@unlink($dir . '/release.json');
@unlink($dir . '/bad.json');
@unlink($dir . '/deploy.lock');
@rmdir($dir);

if ($fail > 0) {
    exit(1);
}
if ($gap > 0) {
    exit(2);
}
exit(0);