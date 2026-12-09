<?php

declare(strict_types=1);

namespace Core\Database;

use PDO;
use PDOException;

class Connection
{
    private static ?PDO $pdo = null;

    /**
     * Connect to a target the migration guard has already validated (WZ-23 / R1).
     *
     * WHY THIS EXISTS
     * `getInstance()` re-derives host/port/database from `config/database.php`,
     * which reads `$_ENV` RAW. `MigrationTargetGuard::describeTargetFromEnvironment()`
     * reads the same variables TRIMMED. So the guard previously validated one string
     * while the connection used another:
     *
     *   DB_DATABASE='wz_test_ci '  ->  guard validates 'wz_test_ci' (allowed)
     *                              ->  DSN carries 'wz_test_ci ' (unreachable)
     *
     * That is finding R1 (guard validates a tuple the connection re-derives) and the
     * fail-closed half of R2 (values silently trimmed, then used raw). Both disappear
     * when the connection consumes the descriptor the guard actually approved, which
     * is what this method does.
     *
     * The credentials are deliberately NOT part of the guard's descriptor - the guard
     * never returns a password. They are read here through the same normalisation the
     * guard applies, so a value cannot differ between "validated" and "connected".
     *
     * @param array{host:string,port:int,database:string} $target Guard-validated descriptor.
     */
    public static function connectTo(array $target): PDO
    {
        $host = (string) ($target['host'] ?? '');
        $port = (int) ($target['port'] ?? 0);
        $database = (string) ($target['database'] ?? '');

        // Fail closed: an incomplete descriptor is never silently completed from
        // defaults, because a defaulted target has not been validated by anyone.
        if ($host === '' || $database === '') {
            throw new \RuntimeException(
                'Refusing to connect: the validated migration target has no host or database name.'
            );
        }
        if ($port <= 0) {
            throw new \RuntimeException(
                'Refusing to connect: the validated migration target has no usable port.'
            );
        }

        $config = require BASE_PATH . '/config/database.php';

        // Credentials only. Everything that decides WHICH database is used comes from
        // the validated descriptor above.
        $username = trim((string) ($_ENV['DB_USERNAME'] ?? getenv('DB_USERNAME') ?: ''));
        $password = $_ENV['DB_PASSWORD'] ?? getenv('DB_PASSWORD');
        $password = is_scalar($password) ? trim((string) $password) : '';

        $dsn = sprintf(
            '%s:host=%s;port=%d;dbname=%s;charset=%s',
            $config['driver'],
            $host,
            $port,
            $database,
            $config['charset']
        );

        try {
            return new PDO(
                $dsn,
                $username,
                $password,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]
            );
        } catch (PDOException $e) {
            throw new \RuntimeException('Database connection failed.', 0, $e);
        }
    }

    public static function getInstance(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $config = require BASE_PATH . '/config/database.php';

        $dsn = sprintf(
            '%s:host=%s;port=%d;dbname=%s;charset=%s',
            $config['driver'],
            $config['host'],
            $config['port'],
            $config['database'],
            $config['charset']
        );

        try {
            self::$pdo = new PDO(
                $dsn,
                $config['username'],
                $config['password'],
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]
            );

            return self::$pdo;

        } catch (PDOException $e) {
            throw new \RuntimeException('Database connection failed.', 0, $e);
        }
    }
}
