<?php

declare(strict_types=1);

namespace Core\Database;

use RuntimeException;

/**
 * Fail-closed migration target validation.
 *
 * The guard decides *whether a migration may connect at all*, before any PDO
 * object exists. It never opens a connection, never reads a password, and never
 * prints one.
 *
 * Design rules (WZ-RELEASE-13B):
 *   - The approved target tuple is code-controlled. Environment variables may
 *     authenticate to an approved target; they can never extend the allowlist.
 *   - A safe target is never inferred. Loopback alone does not authorise a
 *     target: the declared environment and the database-name pattern must both
 *     match.
 *   - Production migration is blocked on the ordinary command path and requires
 *     a separate, explicit deployment approval and a verified release procedure.
 *   - Any missing, unknown, malformed, or unapproved value fails closed.
 */
final class MigrationTargetGuard
{
    /**
     * WZ-AZ-29 / BT6-03: 'backup' and 'restore' join the guarded command set.
     * A backup reads the whole target; a restore replaces it - both are
     * write-shaped on the target and both must pass the same fail-closed
     * allowlist discipline as migrate. The allowlist itself is unchanged:
     * local/test only, staging/production blocked on the ordinary path.
     */
    public const COMMANDS = ['status', 'baseline', 'migrate', 'backup', 'restore'];

    public const ENVIRONMENTS = ['local', 'test', 'staging', 'production'];

    /**
     * Code-controlled allowlist. Add entries only through an explicit owner
     * decision; never from .env, never from a CLI flag.
     *
     * Empty host/pattern lists mean "not approved for use": that environment is
     * refused until an owner completes and verifies the entry.
     *
     * @var array<string,array{hosts:array<int,string>,ports:array<int,int>,database_patterns:array<int,string>,description:string}>
     */
    private const ALLOWED = [
        'local' => [
            'hosts' => ['127.0.0.1'],
            'ports' => [3306, 3307],
            'database_patterns' => ['/^wz_(test|dev|scratch)_[a-z0-9_]+$/'],
            'description' => 'Disposable local development targets only.',
        ],
        'test' => [
            'hosts' => ['127.0.0.1'],
            'ports' => [3306, 3307],
            'database_patterns' => ['/^wz_test_[a-z0-9_]+$/'],
            'description' => 'Disposable regression targets only. Production and staging names never match.',
        ],
        'staging' => [
            'hosts' => [],
            'ports' => [],
            'database_patterns' => [],
            'description' => 'NOT APPROVED - requires owner approval and independently verified environment identity.',
        ],
        'production' => [
            'hosts' => [],
            'ports' => [],
            'database_patterns' => [],
            'description' => 'BLOCKED - production migration requires a separate, explicit deployment approval and a verified production release procedure.',
        ],
    ];

    /** Exit code used by migrate.php when the target guard refuses execution. */
    public const EXIT_TARGET_REFUSED = 3;

    /**
     * Resolve the target the environment describes, without connecting.
     * Password material is deliberately excluded from the descriptor.
     *
     * @return array{
     *     environment:string, host:string, port:int, database:string,
     *     declaration_present:bool, credentials_present:bool, notes:array<int,string>
     * }
     */
    public static function describeTargetFromEnvironment(): array
    {
        $read = static function (string $key): string {
            $value = getenv($key);
            if ($value === false) {
                $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
            }
            return is_scalar($value) ? trim((string) $value) : '';
        };

        $environment = $read('WZ_ENVIRONMENT');
        $host = $read('DB_HOST');
        $port = $read('DB_PORT');
        $database = $read('DB_DATABASE');
        $user = $read('DB_USERNAME');
        $pass = getenv('DB_PASSWORD');

        $notes = [];
        if ($environment === '') {
            $notes[] = 'WZ_ENVIRONMENT is not declared.';
        }
        if ($host === '') {
            $notes[] = 'DB_HOST is not declared.';
        }
        if ($port === '') {
            $notes[] = 'DB_PORT is not declared.';
        }
        if ($database === '') {
            $notes[] = 'DB_DATABASE is not declared.';
        }

        return [
            'environment' => $environment,
            'host' => $host,
            'port' => ($port === '' || !ctype_digit($port)) ? 0 : (int) $port,
            'database' => $database,
            'declaration_present' => $environment !== '',
            'credentials_present' => $user !== '' && $pass !== false && $pass !== '',
            'notes' => $notes,
        ];
    }

    /**
     * Decide whether the described target may be used for the given command.
     *
     * @return array{allowed:bool,reasons:array<int,string>,environment:string,allowlist_entry:?array<string,mixed>,target_summary:string}
     */
    public static function evaluate(array $target, string $command): array
    {
        $reasons = [];
        $environment = (string) ($target['environment'] ?? '');
        $host = (string) ($target['host'] ?? '');
        $port = (int) ($target['port'] ?? 0);
        $database = (string) ($target['database'] ?? '');

        if (!in_array($command, self::COMMANDS, true)) {
            $reasons[] = 'Unknown migration command: ' . $command . '.';
        }

        if ($environment === '') {
            $reasons[] = 'Execution environment is not declared. Set WZ_ENVIRONMENT to one of: '
                . implode(', ', self::ENVIRONMENTS) . '.';
        } elseif (!in_array($environment, self::ENVIRONMENTS, true)) {
            $reasons[] = 'Unknown execution environment "' . $environment . '". Approved values: '
                . implode(', ', self::ENVIRONMENTS) . '.';
        }

        $entry = self::ALLOWED[$environment] ?? null;
        if ($environment !== '' && in_array($environment, self::ENVIRONMENTS, true) && $entry !== null) {
            if ($entry['hosts'] === [] || $entry['database_patterns'] === []) {
                $reasons[] = 'Environment "' . $environment . '" has no approved target configured. '
                    . $entry['description'];
            }
        }

        // Production is blocked on the ordinary command path regardless of the
        // allowlist state: it requires a separate deployment approval.
        if ($environment === 'production') {
            $reasons[] = 'Production migration is blocked on the ordinary command path. '
                . 'Production schema changes require a separate, explicit deployment approval '
                . 'and a verified production release procedure.';
        }

        if ($host === '') {
            $reasons[] = 'Database host is not declared.';
        } elseif (str_contains($host, ':') || str_contains($host, '/') || str_contains($host, '\\')) {
            $reasons[] = 'Database host "' . $host . '" is malformed (host must not contain a port or path separator).';
        }

        if ($port <= 0) {
            $reasons[] = 'Database port is not declared or is not a positive integer.';
        }

        if ($database === '') {
            $reasons[] = 'Database name is not declared.';
        } elseif (preg_match('/^[A-Za-z0-9_]+$/', $database) !== 1) {
            $reasons[] = 'Database name "' . $database . '" is malformed (only letters, digits and underscore are permitted).';
        }

        if ($entry !== null && $entry['hosts'] !== []) {
            if ($host !== '' && !in_array($host, $entry['hosts'], true)) {
                $reasons[] = 'Database host "' . $host . '" is not approved for environment "' . $environment . '".';
            }
            if ($port > 0 && !in_array($port, $entry['ports'], true)) {
                $reasons[] = 'Database port ' . $port . ' is not approved for environment "' . $environment . '".';
            }
            if ($database !== '' && preg_match('/^[A-Za-z0-9_]+$/', $database) === 1) {
                $matched = false;
                foreach ($entry['database_patterns'] as $pattern) {
                    if (preg_match($pattern, $database) === 1) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    $reasons[] = 'Database name "' . $database . '" does not match an approved pattern for environment "'
                        . $environment . '". Approved patterns: ' . implode(', ', $entry['database_patterns']) . '.';
                }
            }
        }

        return [
            'allowed' => $reasons === [],
            'reasons' => $reasons,
            'environment' => $environment,
            'allowlist_entry' => $entry === null ? null : [
                'hosts' => $entry['hosts'],
                'ports' => $entry['ports'],
                'database_patterns' => $entry['database_patterns'],
                'description' => $entry['description'],
            ],
            'target_summary' => self::summariseTarget($target),
        ];
    }

    /**
     * A printable target description that can never contain a credential.
     */
    public static function summariseTarget(array $target): string
    {
        $environment = (string) ($target['environment'] ?? '');
        $host = (string) ($target['host'] ?? '');
        $port = (int) ($target['port'] ?? 0);
        $database = (string) ($target['database'] ?? '');
        $credentials = !empty($target['credentials_present']) ? 'present' : 'absent';

        return sprintf(
            'environment=%s host=%s port=%d database=%s credentials=%s',
            $environment === '' ? '(undeclared)' : $environment,
            $host === '' ? '(undeclared)' : $host,
            $port,
            $database === '' ? '(undeclared)' : $database,
            $credentials
        );
    }

    /**
     * Describe the allowlist without exposing anything beyond host, port,
     * pattern and owner-approved description text.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function describeAllowlist(): array
    {
        $out = [];
        foreach (self::ALLOWED as $environment => $entry) {
            $out[$environment] = [
                'hosts' => $entry['hosts'],
                'ports' => $entry['ports'],
                'database_patterns' => $entry['database_patterns'],
                'description' => $entry['description'],
            ];
        }
        return $out;
    }

    /**
     * @throws RuntimeException when the target is refused
     */
    public static function assertAllowed(array $target, string $command): void
    {
        $decision = self::evaluate($target, $command);
        if ($decision['allowed']) {
            return;
        }
        throw new RuntimeException(
            'Migration target refused: ' . self::summariseTarget($target) . ' :: ' . implode(' ', $decision['reasons'])
        );
    }
}