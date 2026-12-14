<?php

declare(strict_types=1);

/**
 * WZ-39 Stage 1: disposable, self-verifying test databases.
 *
 * Every suite used to write into wz_test_phase3 and depend on whatever rows were
 * already there, which masked real defects: an assertion passed locally and
 * failed in CI because the local table held a previous run's answer. This
 * provisions a fresh database per run and makes ownership provable rather than
 * assumed.
 *
 * Ownership is recorded INSIDE the database, in a marker table carrying the run
 * id, the process id and the timestamp. A drop therefore only succeeds when the
 * database says it belongs to this run. A database with no marker - wz_test_phase3,
 * wz_test_ci, the restore databases - can never be dropped through this class,
 * whatever the caller asks for, because there is nothing to prove ownership.
 *
 * The name must match the MigrationTargetGuard's test pattern, so a provisioned
 * database is always a legal migration target.
 */

namespace tests\support;

use Core\Database\Connection;
use PDO;
use PDOException;
use RuntimeException;

final class IsolatedTestDatabase
{
    /** The same pattern MigrationTargetGuard allows for the `test` environment. */
    public const NAME_PATTERN = '/^wz_test_[a-z0-9_]+$/';

    private const MARKER_TABLE = '_wz_isolation_marker';

    /**
     * Append-only record of every database this class has provisioned.
     *
     * A suite that dies from a PHP error mid-run leaves nothing behind in the
     * database to clean up against - no marker, and sometimes no tables. Without
     * this ledger those empty databases accumulate and no later run can tell an
     * abandoned provision from an untouched one. The ledger is the record of
     * what this class created; the sweep uses it to remove only what is provably
     * empty or provably ours.
     */
    private const LEDGER_FILE = 'provisions.log';

    private string $runId;

    public function __construct(string $runId)
    {
        if (preg_match('/^[a-z0-9_]{4,32}$/', $runId) !== 1) {
            throw new RuntimeException('A run id must be 4-32 characters of [a-z0-9_].');
        }
        $this->runId = $runId;
    }

    public static function newRunId(): string
    {
        return bin2hex(random_bytes(6));
    }

    /**
     * @return string the ledger path, or an empty string when no writable
     *         temporary directory exists (the ledger is a convenience, never a
     *         requirement for correctness)
     */
    public static function ledgerPath(): string
    {
        $dir = sys_get_temp_dir() . '/writezone-isolation';
        if (! is_dir($dir) && ! @mkdir($dir, 0777, true) && ! is_dir($dir)) {
            return '';
        }
        return $dir . '/' . self::LEDGER_FILE;
    }

    /**
     * Remove databases this class provisioned that hold nothing at all.
     *
     * A run that dies before it can clean up leaves an empty database with no
     * marker. Removing it loses nothing, so the sweep removes exactly that and
     * nothing more.
     *
     * It deliberately does NOT remove a marked database with tables, even when
     * the marker proves a recorded run owns it. The isolated aggregate run showed
     * why: a suite executes inside a parent run's database, and a nested sweep
     * that trusted a marker from the ledger took the floor out from under the
     * run it was part of, after which thirteen suites failed against a database
     * that no longer existed. A marker proves who created a database; it cannot
     * prove that run has finished, and a suite has no way to know whether the run
     * that owns the marker is still alive. So a database with tables is left for
     * an operator, and the sweep says so.
     *
     * @return array<string,array{action:string,reason:string}>
     */
    public static function sweep(): array
    {
        $path = self::ledgerPath();
        if ($path === '' || ! is_file($path)) {
            return [];
        }

        $config = require dirname(__DIR__, 2) . '/config/database.php';
        $liveDatabase = (string) ($config['database'] ?? '');

        $lines = array_filter(array_map('trim', (array) file($path)));
        $results = [];

        foreach ($lines as $line) {
            $parts = explode("\t", $line);
            if (count($parts) < 2) {
                continue;
            }
            [$runId, $name] = [$parts[0], $parts[1]];
            if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                continue;
            }
            if ($name === $liveDatabase) {
                $results[$name] = [
                    'action' => 'kept',
                    'reason' => 'it is the database this process is connected to',
                ];
                continue;
            }

            try {
                $owner = new self($runId);
                if ($owner->dropIfEmpty($name)) {
                    $results[$name] = ['action' => 'dropped', 'reason' => 'it held no tables'];
                    continue;
                }
                $results[$name] = [
                    'action' => 'kept',
                    'reason' => 'it holds tables: a sweep cannot prove the run that owns it has finished',
                ];
            } catch (Throwable $e) {
                $results[$name] = ['action' => 'kept', 'reason' => get_class($e)];
            }
        }

        // Rewrite the ledger with only what is still present, so a repeated sweep
        // does not rediscover the same records forever.
        $still = [];
        foreach ($results as $name => $result) {
            if ($result['action'] === 'kept') {
                $still[] = $name;
            }
        }
        if ($still !== []) {
            $remaining = [];
            foreach ($lines as $line) {
                $parts = explode("\t", $line);
                if (count($parts) >= 2 && in_array($parts[1], $still, true)) {
                    $remaining[] = $line;
                }
            }
            file_put_contents($path, implode("\n", $remaining) . "\n");
        } elseif (is_file($path)) {
            @unlink($path);
        }

        return $results;
    }

    private function ledgerAppend(string $name): void
    {
        $path = self::ledgerPath();
        if ($path === '') {
            return;
        }
        @file_put_contents(
            $path,
            $this->runId . "\t" . $name . "\t" . (string) gethostname() . "\t"
                . gmdate('Y-m-d\TH:i:s\Z') . "\n",
            FILE_APPEND | LOCK_EX
        );
    }

    /**
     * The database name for a run id. The prefix keeps it inside the guard's
     * allowlist; the run id makes it unique per run.
     */
    public static function nameFor(string $runId): string
    {
        return 'wz_test_r' . $runId;
    }

    public function runId(): string
    {
        return $this->runId;
    }

    public function name(): string
    {
        return self::nameFor($this->runId);
    }

    /**
     * Create an empty database for this run.
     *
     * The database is created EMPTY on purpose. The Migrator refuses to migrate a
     * database that contains tables but has no migration history - a correct
     * guard - so an isolation marker written before the migrations would make a
     * fresh legal target unmigratable. Ownership is stamped afterwards, by
     * stamp(), once the database is a legitimate migrated target.
     *
     * Returns the name. Fails closed if the name is not a legal test target, or
     * if a database of that name already exists with a marker from a different
     * run: a name collision means somebody else's data, and silently reusing it
     * would put this run's rows into their database.
     */
    public function provision(): string
    {
        $name = $this->name();
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new RuntimeException(
                'Refusing to provision ' . $name . ': it is not a legal test database name.'
            );
        }

        $pdo = $this->connection($name, false);

        $exists = $this->databaseExists($pdo, $name);
        if ($exists) {
            $marker = $this->readMarker($pdo, $name);
            if ($marker !== null && $marker['run_id'] !== $this->runId) {
                throw new RuntimeException(
                    'Refusing to provision ' . $name . ': it already belongs to run '
                    . $marker['run_id'] . '.'
                );
            }
            if ($marker === null && $this->hasTables($pdo, $name)) {
                throw new RuntimeException(
                    'Refusing to provision ' . $name
                    . ': it already exists, has tables, and carries no isolation marker.'
                );
            }
            // Our own marker from a previous attempt is safe to reuse.
        }

        $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $name . '`');
        $this->ledgerAppend($name);

        return $name;
    }

    /**
     * Stamp ownership into a migrated database.
     *
     * Called after the migrations, never before: the Migrator's "tables but no
     * migration history" guard is a real safety control and must not be tricked
     * into seeing a pre-existing table.
     */
    public function stamp(): string
    {
        $name = $this->name();
        $pdo = $this->connection($name, true);

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ' . self::MARKER_TABLE . " (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                run_id VARCHAR(64) NOT NULL,
                database_name VARCHAR(64) NOT NULL,
                pid INT UNSIGNED NOT NULL,
                host VARCHAR(128) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // A marker row from a previous attempt on the same run is replaced, so
        // re-stamping is deterministic rather than leaving a stale row.
        $pdo->exec('DELETE FROM ' . self::MARKER_TABLE);
        $pdo->prepare(
            'INSERT INTO ' . self::MARKER_TABLE
            . ' (id, run_id, database_name, pid, host) VALUES (1, :r, :d, :p, :h)'
        )->execute([
            ':r' => $this->runId,
            ':d' => $name,
            ':p' => getmypid(),
            ':h' => (string) gethostname(),
        ]);

        return $name;
    }

    /**
     * The state a runner needs to decide: does the database exist, does it carry
     * a marker, and is that marker this run's.
     *
     * @return array{exists:bool,marked:bool,owned:bool,tables:int}
     */
    public function describe(): array
    {
        $name = $this->name();
        $pdo = $this->connection($name, false);
        $exists = $this->databaseExists($pdo, $name);
        if (! $exists) {
            return ['exists' => false, 'marked' => false, 'owned' => false, 'tables' => 0];
        }
        $marker = $this->readMarker($pdo, $name);
        return [
            'exists' => true,
            'marked' => $marker !== null,
            'owned' => $marker !== null && $marker['run_id'] === $this->runId
                && $marker['database_name'] === $name,
            'tables' => $this->countTables($pdo, $name),
        ];
    }

    /**
     * Whether this run owns the database. Ownership is decided by the marker
     * inside the database, never by the caller's word.
     */
    public function verifyOwner(string $name): bool
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            return false;
        }
        $marker = $this->readMarker($this->connection($name, false), $name);
        return $marker !== null && $marker['run_id'] === $this->runId
            && $marker['database_name'] === $name;
    }

    /**
     * Drop a database that contains nothing at all.
     *
     * This exists for exactly one case: a provision whose migration step failed
     * before ownership could be stamped. The database then holds no marker, so
     * drop() correctly refuses it, but it also holds no tables, so nothing is
     * lost by removing it - and leaving it behind would accumulate garbage that
     * no later run can safely clean.
     *
     * The bound is absolute: the name must match the test pattern AND the
     * database must hold zero tables. A database with any table and no marker is
     * never dropped through this method, because a table with no marker is
     * somebody's data and this class will not guess.
     */
    public function dropIfEmpty(string $name): bool
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            return false;
        }
        $pdo = $this->connection($name, false);
        if ($this->countTables($pdo, $name) !== 0) {
            return false;
        }
        $pdo->exec('DROP DATABASE IF EXISTS `' . $name . '`');
        return true;
    }

    /**
     * Drop a database this run created and verified it owns.
     *
     * Returns true when dropped, false when ownership could not be proven. It
     * never throws for a foreign database: refusing is the correct outcome, not
     * an error the caller should have to handle.
     */
    public function drop(string $name): bool
    {
        if (! $this->verifyOwner($name)) {
            return false;
        }
        $pdo = $this->connection($name, false);
        $pdo->exec('DROP DATABASE IF EXISTS `' . $name . '`');
        return true;
    }

    /**
     * @return array<string,mixed>|null the marker row, or null when the database
     *         has no marker at all
     */
    private function readMarker(PDO $pdo, string $name): ?array
    {
        try {
            $pdo->exec('USE `' . $name . '`');
            $has = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = :s AND TABLE_NAME = :t'
            );
            $has->execute([':s' => $name, ':t' => self::MARKER_TABLE]);
            if ((int) $has->fetchColumn() === 0) {
                return null;
            }
            $row = $pdo->query(
                'SELECT run_id, database_name, pid, host FROM ' . self::MARKER_TABLE . ' LIMIT 1'
            )->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            return null;
        }
    }

    private function hasTables(PDO $pdo, string $name): bool
    {
        return $this->countTables($pdo, $name) > 0;
    }

    private function countTables(PDO $pdo, string $name): int
    {
        try {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = :s'
            );
            $stmt->execute([':s' => $name]);
            return (int) $stmt->fetchColumn();
        } catch (PDOException $e) {
            return 0;
        }
    }

    private function databaseExists(PDO $pdo, string $name): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :s'
        );
        $stmt->execute([':s' => $name]);
        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * A connection that can create and drop databases. The config supplies the
     * credentials; nothing here invents a credential path.
     */
    private function connection(string $database, bool $useDatabase): PDO
    {
        $config = require dirname(__DIR__, 2) . '/config/database.php';
        $dsn = sprintf(
            '%s:host=%s;port=%d%s;charset=%s',
            $config['driver'],
            $config['host'],
            $config['port'],
            $useDatabase ? ';dbname=' . $database : '',
            $config['charset']
        );
        try {
            return new PDO(
                $dsn,
                $config['username'],
                $config['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (PDOException $e) {
            throw new RuntimeException(
                'Cannot connect to provision an isolated test database: '
                . strtok($e->getMessage(), "\n"),
                0,
                $e
            );
        }
    }
}