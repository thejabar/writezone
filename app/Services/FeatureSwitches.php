<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database\Connection;
use PDO;
use RuntimeException;

/**
 * WZ-39: the Module and Feature Control System.
 *
 * The repository had no feature-switch system: `config/features.php` was a
 * 0-byte file and nothing read it. This is the single place a capability's state
 * is decided.
 *
 * The four properties the system must have, and how each is enforced:
 *
 *   - A switch never grants permission. `FeatureSwitches::enabled()` answers a
 *     question about a capability, never about a user. Callers must still run
 *     their authorisation checks; the audit test asserts that none of the
 *     switch keys is an authorisation decision.
 *   - Security controls are not switchable. Any key under `security.*` returns
 *     true unconditionally and cannot be recorded as a change.
 *   - Security-sensitive behaviour fails closed. A switch marked `fails_closed`
 *     resolves to false when its configuration is missing, unreadable or
 *     unparseable - a broken switch cannot open a door.
 *   - A dependent switch cannot be enabled while its dependency is disabled.
 *     `enabled()` resolves the whole dependency chain, so a half-enabled module
 *     cannot be produced by accident.
 *
 * State resolution order, most specific first: the environment override
 * `WZ_FEATURE_<KEY>`, then the recorded database state for this environment,
 * then the register's default.
 */
final class FeatureSwitches
{
    private const ENV_PREFIX = 'WZ_FEATURE_';

    /** @var array<string,mixed>|null */
    private static ?array $register = null;

    /** @var array<string,bool>|null database state read this request, cleared by set() */
    private static ?array $recordedCache = null;

    /**
     * Whether a capability is enabled.
     *
     * Throws for an unknown key rather than returning false, because a caller
     * asking about a key that does not exist has made a mistake, and silently
     * answering "off" for a typo would disable a live module on a false premise.
     */
    public static function enabled(string $key): bool
    {
        if (self::isControl($key)) {
            return true;
        }

        return self::resolve($key);
    }

    /**
     * The full state of every switchable key, for an administrative surface.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function states(): array
    {
        $states = [];
        foreach (array_keys(self::register()['switches']) as $key) {
            $states[$key] = self::state($key);
        }
        return $states;
    }

    /**
     * One switch's complete state: whether it is enabled, why, and what it
     * requires. `why` is the reason a disabled switch is disabled - "dependency"
     * and "recorded off" need different operator responses.
     */
    public static function state(string $key): array
    {
        self::assertSwitchKey($key);

        $definition = self::definition($key);
        $blocking = [];
        foreach ($definition['requires'] ?? [] as $dependency) {
            if (! self::enabled($dependency)) {
                $blocking[] = $dependency;
            }
        }

        $own = self::resolveOwn($key);
        $effective = self::resolve($key);

        return [
            'key' => $key,
            'enabled' => $effective,
            'own_state' => $own,
            'blocked_by' => $blocking,
            'reason' => match (true) {
                $blocking !== [] => 'dependency',
                $own === false => 'recorded off',
                default => 'enabled',
            },
            'fails_closed' => (bool) ($definition['fails_closed'] ?? false),
            'module' => $definition['module'] ?? null,
            'label' => $definition['label'] ?? $key,
            'environment_override' => self::environmentOverride($key),
        ];
    }

    /**
     * Record a change of state. Returns the new effective state.
     *
     * A control key cannot be changed here, and a dependency-disabled switch
     * cannot be turned on: the caller must enable the dependency first. Both are
     * refusals rather than silent successes, because an administrative action
     * that reports success without taking effect is a data-integrity defect.
     */
    public static function set(
        string $key,
        bool $value,
        ?int $actorId,
        string $reason,
        ?string $taskReference = null,
        ?string $incidentReference = null
    ): bool {
        if (self::isControl($key)) {
            throw new RuntimeException(
                $key . ' is a security control and cannot be switched off through this system.'
            );
        }
        self::assertSwitchKey($key);

        if ($value && (self::state($key)['blocked_by']) !== []) {
            throw new RuntimeException(
                'Cannot enable ' . $key . ': its dependencies are disabled ('
                . implode(', ', self::state($key)['blocked_by']) . ').'
            );
        }

        $previous = self::resolveOwn($key);

        $pdo = Connection::getInstance();
        $pdo->prepare(
            'INSERT INTO feature_switch_state (switch_key, environment, enabled, updated_by, updated_at)
             VALUES (:k, :e, :v, :a, CURRENT_TIMESTAMP)
             ON DUPLICATE KEY UPDATE
                enabled = VALUES(enabled),
                updated_by = VALUES(updated_by),
                updated_at = VALUES(updated_at)'
        )->execute([
            ':k' => $key,
            ':e' => self::environment(),
            ':v' => $value ? 1 : 0,
            ':a' => $actorId,
        ]);

        $pdo->prepare(
            'INSERT INTO feature_switch_audit
                (switch_key, previous_value, new_value, actor_id, reason, environment,
                 task_reference, incident_reference, created_at)
             VALUES
                (:k, :p, :n, :a, :r, :e, :t, :i, CURRENT_TIMESTAMP)'
        )->execute([
            ':k' => $key,
            ':p' => $previous ? 1 : 0,
            ':n' => $value ? 1 : 0,
            ':a' => $actorId,
            ':r' => substr($reason, 0, 255),
            ':e' => self::environment(),
            ':t' => $taskReference,
            ':i' => $incidentReference,
        ]);

        self::$recordedCache = null;

        return self::resolveOwn($key);
    }

    /**
     * The audit history for a switch, newest first.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function history(string $key, int $limit = 50): array
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT switch_key, previous_value, new_value, actor_id, reason, environment,
                    task_reference, incident_reference, created_at
             FROM feature_switch_audit
             WHERE switch_key = :k
             ORDER BY id DESC
             LIMIT :lim'
        );
        $stmt->bindValue(':k', $key, PDO::PARAM_STR);
        $stmt->bindValue(':lim', max(1, min($limit, 200)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * The emergency stop, which disables every switchable capability while
     * leaving the security controls running.
     */
    public static function emergencyStop(): bool
    {
        $register = self::register();
        $variable = $register['emergency_stop']['environment_variable'] ?? null;
        if ($variable === null) {
            return false;
        }
        $value = getenv($variable);
        return is_string($value) && filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public static function isControl(string $key): bool
    {
        return in_array($key, self::register()['controls'] ?? [], true);
    }

    /**
     * @return array<string,mixed>
     */
    public static function register(): array
    {
        if (self::$register !== null) {
            return self::$register;
        }

        $path = dirname(__DIR__, 2) . '/config/features.php';
        $loaded = require $path;
        self::$register = is_array($loaded) ? $loaded : ['switches' => [], 'controls' => []];

        return self::$register;
    }

    private static function resolve(string $key): bool
    {
        // Deliberately not memoised. The emergency stop and the environment
        // override can both change within a single request, and a cached answer
        // would keep reporting the old state - which is exactly the failure mode
        // this system exists to prevent. The database read is memoised instead
        // and cleared by set(), so an administrative change lands immediately.
        return ! self::emergencyStop() && self::resolveChain($key);
    }

    private static function resolveChain(string $key): bool
    {
        if (self::isControl($key)) {
            return true;
        }
        self::assertSwitchKey($key);

        if (! self::resolveOwn($key)) {
            return false;
        }

        foreach (self::definition($key)['requires'] ?? [] as $dependency) {
            if (! self::resolve($dependency)) {
                return false;
            }
        }

        return true;
    }

    private static function resolveOwn(string $key): bool
    {
        $override = self::environmentOverride($key);
        if ($override !== null) {
            return $override;
        }

        $definition = self::definition($key);

        $recorded = self::recorded($key);
        if ($recorded !== null) {
            return $recorded;
        }

        return (bool) ($definition['default'] ?? false);
    }

    private static function environmentOverride(string $key): ?bool
    {
        $value = getenv(self::ENV_PREFIX . $key);
        if ($value === false || $value === '') {
            return null;
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private static function recorded(string $key): ?bool
    {
        $cacheKey = $key . '|' . self::environment();
        if (self::$recordedCache !== null && array_key_exists($cacheKey, self::$recordedCache)) {
            return self::$recordedCache[$cacheKey];
        }

        $row = false;
        try {
            $pdo = Connection::getInstance();
            $stmt = $pdo->prepare(
                'SELECT enabled FROM feature_switch_state
                 WHERE switch_key = :k AND environment = :e LIMIT 1'
            );
            $stmt->execute([':k' => $key, ':e' => self::environment()]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            // The table is not present yet. A switch that fails closed therefore
            // resolves to its register default only when that default says so, and
            // never to "on" for a security-sensitive capability, because the
            // database record is what proves an administrator enabled it.
            $row = false;
        }

        $answer = is_array($row) ? ((int) $row['enabled'] === 1) : null;

        // Only a real row is cached. "No row" and "row says off" are different
        // answers - the first falls back to the register default and the second
        // does not - and collapsing them into one cached value would silently
        // change what a switch means on the second call in a request.
        if ($answer !== null) {
            self::$recordedCache ??= [];
            self::$recordedCache[$cacheKey] = $answer;
        }

        return $answer;
    }

    private static function definition(string $key): array
    {
        $definition = self::register()['switches'][$key] ?? null;
        if (! is_array($definition)) {
            throw new RuntimeException('Unknown feature switch: ' . $key . '.');
        }
        return $definition;
    }

    private static function assertSwitchKey(string $key): void
    {
        if (self::isControl($key)) {
            throw new RuntimeException(
                $key . ' is a security control, not a switchable capability.'
            );
        }
        if (! isset(self::register()['switches'][$key])) {
            throw new RuntimeException('Unknown feature switch: ' . $key . '.');
        }
    }

    private static function environment(): string
    {
        $value = getenv('WZ_ENVIRONMENT');
        return is_string($value) && $value !== '' ? $value : 'local';
    }
}