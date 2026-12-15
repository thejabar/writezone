<?php

declare(strict_types=1);

/**
 * WZ-39 Stage 2: the Module and Feature Control System.
 *
 * The switch register existed before this stage as a 0-byte file. The behaviour
 * under test is not "a flag can be read" - it is the four properties that make a
 * control system safe:
 *
 *   - a switch never grants permission
 *   - a security control cannot be switched off
 *   - a security-sensitive capability fails closed
 *   - a dependent capability cannot be enabled while its dependency is off
 *
 * and the operational properties around them: an emergency stop, an audit trail
 * that records every change, and an environment override that does not leak into
 * another environment.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\User;
use App\Services\FeatureSwitches;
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
    $admin = User::create([
        'username' => 'wzfs' . $run, 'handle' => 'wzfs' . $run,
        'email' => 'wzfs' . $run . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    $pdo = Connection::getInstance();

    $register = FeatureSwitches::register();
    $switches = $register['switches'] ?? [];

    // ---- F1 the register is populated, the 0-byte file is gone -----------------------
    record(
        count($switches) >= 20
        && isset($register['controls'])
        && count($register['controls']) >= 5,
        'F1', 'The switch register carries every module capability and the security controls',
        ['switches' => count($switches), 'controls' => count($register['controls'] ?? [])]
    );

    // ---- F2 an unknown key is refused, not silently off ---------------------------------
    try {
        FeatureSwitches::enabled('not.a.key');
        record(false, 'F2', 'An unknown switch key is refused');
    } catch (RuntimeException $e) {
        record(true, 'F2', 'An unknown switch key is refused');
    }

    // ---- F3 a security control is always on and cannot be switched off -------------------
    $control = $register['controls'][0];
    record(
        FeatureSwitches::enabled($control) === true
        && FeatureSwitches::isControl($control) === true,
        'F3', 'A security control is always enabled',
        ['control' => $control]
    );
    try {
        FeatureSwitches::set($control, false, (int) $admin, 'test refusal');
        record(false, 'F4', 'A security control cannot be switched off');
    } catch (RuntimeException $e) {
        record(
            str_contains($e->getMessage(), 'security control'),
            'F4', 'A security control cannot be switched off',
            ['message' => $e->getMessage()]
        );
    }

    // ---- F5 a switch never grants permission -------------------------------------------------
    // The assertion is structural: no switch key may name a permission, a role, or
    // a user, and the service exposes no method that takes a user for `enabled()`.
    $permissionShaped = array_filter(array_keys($switches), static function ($key) {
        return preg_match('/(permission|role|grant|admin\.user|auth\.)/i', $key) === 1;
    });
    record(
        $permissionShaped === [],
        'F5', 'No switch key names a permission, a role or a grant',
        ['permission_shaped' => $permissionShaped]
    );

    // ---- F6 a capability can be disabled, and disabling takes effect -------------------------
    $key = 'reactions.enabled';
    $before = FeatureSwitches::enabled($key);
    FeatureSwitches::set($key, false, (int) $admin, 'WZ-39 test: isolate reactions', 'WZ-39-S2');
    $after = FeatureSwitches::enabled($key);
    record(
        $before === true && $after === false,
        'F6', 'A capability can be disabled and the change takes effect',
        ['before' => $before, 'after' => $after]
    );

    // ---- F7 the dependency of a dependent switch follows it down -----------------------------------
    // knowledge_graph.derive requires knowledge_graph.enabled.
    $deriveKey = 'knowledge_graph.derive';
    $graphKey = 'knowledge_graph.enabled';
    $deriveBefore = FeatureSwitches::enabled($deriveKey);
    FeatureSwitches::set($graphKey, false, (int) $admin, 'WZ-39 test: disable the graph', 'WZ-39-S2');
    record(
        $deriveBefore === true && FeatureSwitches::enabled($deriveKey) === false
        && FeatureSwitches::state($deriveKey)['reason'] === 'dependency',
        'F7', 'A dependent capability cannot be enabled while its dependency is off',
        ['state' => FeatureSwitches::state($deriveKey)]
    );

    // ---- F8 a dependent switch cannot be turned back on while the dependency is off -------------------
    try {
        FeatureSwitches::set($deriveKey, true, (int) $admin, 'WZ-39 test: wrong order');
        record(false, 'F8', 'Enabling a switch while its dependency is off is refused');
    } catch (RuntimeException $e) {
        record(
            str_contains($e->getMessage(), 'dependencies are disabled'),
            'F8', 'Enabling a switch while its dependency is off is refused',
            ['message' => $e->getMessage()]
        );
    }

    // ---- F9 enabling the dependency restores the dependent switch -----------------------------------------
    FeatureSwitches::set($graphKey, true, (int) $admin, 'WZ-39 test: restore the graph', 'WZ-39-S2');
    record(
        FeatureSwitches::enabled($deriveKey) === true
        && FeatureSwitches::state($deriveKey)['reason'] === 'enabled',
        'F9', 'Restoring the dependency restores the dependent capability',
        ['state' => FeatureSwitches::state($deriveKey)]
    );

    // ---- F10 every change is recorded with the actor, the reason and the references ------------------------
    // The environment is compared against the service's own view of it, not against
    // a literal: a suite run without WZ_ENVIRONMENT set resolves to "local", and an
    // assertion hardcoded to "test" would fail for the wrong reason.
    $currentEnvironment = getenv('WZ_ENVIRONMENT') ?: 'local';
    $history = FeatureSwitches::history($key, 20);
    $latest = $history[0] ?? null;
    record(
        is_array($latest)
        && (int) $latest['new_value'] === 0
        && (int) $latest['actor_id'] === (int) $admin
        && $latest['reason'] === 'WZ-39 test: isolate reactions'
        && $latest['environment'] === $currentEnvironment
        && $latest['task_reference'] === 'WZ-39-S2',
        'F10', 'Every change is recorded with the actor, reason, environment and task reference',
        ['latest' => $latest ? array_intersect_key($latest, array_flip(['switch_key','previous_value','new_value','reason','environment','task_reference'])) : null,
         'expected_environment' => $currentEnvironment]
    );

    // ---- F11 the audit trail records the previous value, not just the new one ------------------------------
    $graphHistory = FeatureSwitches::history($graphKey, 20);
    $toggles = [];
    foreach ($graphHistory as $entry) {
        $toggles[] = (int) $entry['previous_value'] . '->' . (int) $entry['new_value'];
    }
    record(
        in_array('0->1', $toggles, true),
        'F11', 'The audit trail records the previous value as well as the new one',
        ['toggles' => array_slice($toggles, 0, 5)]
    );

    // ---- F12 state does not leak between environments -----------------------------------------------------------
    // The same key recorded in another environment must not affect this one. The
    // test environment row is set explicitly rather than assumed, so the assertion
    // checks the two rows are independent of each other.
    FeatureSwitches::set($key, true, (int) $admin, 'WZ-39 test: test environment row', 'WZ-39-S2');
    $pdo->prepare(
        'INSERT INTO feature_switch_state (switch_key, environment, enabled, updated_by, updated_at)
         VALUES (:k, :e, 0, NULL, CURRENT_TIMESTAMP)
         ON DUPLICATE KEY UPDATE enabled = 0'
    )->execute([':k' => $key, ':e' => 'staging']);

    $scoped = $pdo->prepare(
        'SELECT enabled FROM feature_switch_state WHERE switch_key = :k AND environment = :e LIMIT 1'
    );
    $scoped->execute([':k' => $key, ':e' => 'staging']);
    $stagingRow = $scoped->fetch(PDO::FETCH_ASSOC);
    $testRow = $pdo->prepare(
        'SELECT enabled FROM feature_switch_state WHERE switch_key = :k AND environment = :e LIMIT 1'
    );
    $testRow->execute([':k' => $key, ':e' => 'test']);
    $testState = $testRow->fetch(PDO::FETCH_ASSOC);
    record(
        is_array($stagingRow) && (int) $stagingRow['enabled'] === 0
        && is_array($testState) && (int) $testState['enabled'] === 1
        && FeatureSwitches::enabled($key) === true,
        'F12', 'One switch key holds independent state per environment',
        ['staging' => $stagingRow, 'test' => $testState, 'resolved_here' => FeatureSwitches::enabled($key)]
    );
    $pdo->prepare('DELETE FROM feature_switch_state WHERE switch_key = :k AND environment = :e')
        ->execute([':k' => $key, ':e' => 'staging']);

    // ---- F13 a fails-closed capability cannot be opened by a broken configuration -------------------------------
    $failsClosedKeys = array_filter(array_keys($switches), static function ($k) use ($switches) {
        return (bool) ($switches[$k]['fails_closed'] ?? false);
    });
    $defaultsOff = [];
    foreach ($failsClosedKeys as $k) {
        if ((bool) ($switches[$k]['default'] ?? false)) {
            $defaultsOff[] = $k;
        }
    }
    record(
        $defaultsOff === [],
        'F13', 'Every fails-closed capability defaults to off',
        ['fails_closed_keys' => array_values($failsClosedKeys), 'defaults_on' => $defaultsOff]
    );

    // ---- F14 the emergency stop disables capabilities without touching controls -----------------------------------
    $liveKey = 'publishing.enabled';
    $beforeStop = FeatureSwitches::enabled($liveKey);
    putenv('WZ_FEATURE_EMERGENCY_STOP=1');
    record(
        $beforeStop === true
        && FeatureSwitches::emergencyStop() === true
        && FeatureSwitches::enabled($liveKey) === false
        && FeatureSwitches::enabled('search.enabled') === false
        && FeatureSwitches::enabled($control) === true,
        'F14', 'The emergency stop disables every capability and leaves the security controls running',
        ['before' => $beforeStop]
    );
    putenv('WZ_FEATURE_EMERGENCY_STOP');
    record(
        FeatureSwitches::emergencyStop() === false
        && FeatureSwitches::enabled($liveKey) === $beforeStop,
        'F15', 'Clearing the emergency stop restores the recorded state',
        ['now' => FeatureSwitches::enabled($liveKey)]
    );

    // ---- F16 an environment override is visible but does not change the record -------------------------------------
    // WZ-41: this assertion required that no row existed for search.enabled, which
    // is only true on a database no other suite has written to. A suite that
    // passes on a fresh database and fails on an accumulated one is not hermetic,
    // and the accumulated database is what the isolated runner exists to avoid.
    // The key under test is now one no other suite touches, and any row another
    // run may have left is removed first, so the assertion holds in both states.
    $pdo->prepare('DELETE FROM feature_switch_state WHERE switch_key = :k')
        ->execute([':k' => 'timelines.personal']);
    putenv('WZ_FEATURE_timelines.personal=0');
    record(
        FeatureSwitches::enabled('timelines.personal') === false
        && FeatureSwitches::state('timelines.personal')['environment_override'] === false
        && (int) $pdo->query('SELECT COUNT(*) FROM feature_switch_state WHERE switch_key = \'timelines.personal\'')
            ->fetchColumn() === 0,
        'F16', 'An environment override is visible in state and writes no record',
        ['override' => FeatureSwitches::state('timelines.personal')['environment_override']]
    );
    putenv('WZ_FEATURE_timelines.personal');
    record(
        FeatureSwitches::enabled('timelines.personal') === true,
        'F17', 'Removing the override restores the recorded state'
    );

    // ---- F18 the state surface reports every switch, so an administrator cannot be surprised ---------------------
    $states = FeatureSwitches::states();
    record(
        count($states) === count($switches)
        && isset($states[$key]['blocked_by'], $states[$key]['reason']),
        'F18', 'The administrative surface reports every switch with its blocking reason',
        ['states' => count($states)]
    );

    // ---- F19 restore the capability under test ----------------------------------------------------------------------
    FeatureSwitches::set($key, true, (int) $admin, 'WZ-39 test: restore reactions', 'WZ-39-S2');
    record(
        FeatureSwitches::enabled($key) === true,
        'F19', 'The capability under test is restored after the assertions'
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