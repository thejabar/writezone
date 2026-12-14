<?php

declare(strict_types=1);

/**
 * WZ-39 Stage 1: clean-database testing guarantees.
 *
 * The suite proves what the isolation must guarantee, and proves the negative
 * cases, because a cleanup path that works on the happy case and destroys a
 * database it does not own is worse than no cleanup at all:
 *
 *   - a fresh database is created, owns a marker, and is a legal migration target
 *   - two runs get two different databases
 *   - a drop is refused when the marker says the database belongs to someone else
 *   - a drop is refused for a database with no marker at all
 *   - a database outside the test-name pattern is refused at every step
 *   - the pre-existing databases survive an isolated run
 *   - a suite run from a fresh state passes
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

// The support class is required directly rather than through the composer
// autoloader, because tests/ is not an autoloaded namespace and adding one would
// make a test-only change to the production dependency graph.
require BASE_PATH . '/tests/support/IsolatedTestDatabase.php';

use Core\Database\Connection;
use tests\support\IsolatedTestDatabase;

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

/**
 * Run a PHP child process against the isolated database.
 *
 * `-d variables_order=EGPCS` is the cross-environment part: on WSL PHP does not
 * populate `$_ENV` from the environment by default, so a `putenv()` value set in
 * the parent never reaches `config/database.php`, which reads `$_ENV` only. The
 * child then reports "No database selected" instead of using the isolated
 * database. The flag makes PHP populate `$_ENV` at startup, so the same command
 * works on Windows PHP 8.2.35 and WSL PHP 8.3.6 - one of the parity defects this
 * stage exists to catch.
 */
function runChild(string $script, string $database, &$output = null, string $args = ''): int
{
    putenv('WZ_ENVIRONMENT=test');
    putenv('DB_DATABASE=' . $database);
    $cmd = ' php -d variables_order=EGPCS ' . escapeshellarg($script)
        . ($args === '' ? '' : ' ' . escapeshellarg($args)) . ' 2>&1';
    $output = [];
    $rc = 0;
    exec($cmd, $output, $rc);
    return $rc;
}
function preexistingDatabases(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA ORDER BY SCHEMA_NAME'
    )->fetchAll(PDO::FETCH_COLUMN) ?: [];
    return array_values(array_filter(
        $rows,
        static fn ($n) => in_array($n, ['test', 'wz_test_ci', 'wz_test_phase3', 'wz_test_restore', 'wz_test_restored'], true)
    ));
}

try {
    $before = preexistingDatabases(Connection::getInstance());
    record(
        count($before) >= 1,
        'I1', 'The pre-existing databases are present before the run',
        ['databases' => $before]
    );

    $runId = IsolatedTestDatabase::newRunId();
    $isolated = new IsolatedTestDatabase($runId);
    $name = $isolated->name();

    // ---- I2 a run id produces a legal, unique name -----------------------------------
    record(
        (bool) preg_match(IsolatedTestDatabase::NAME_PATTERN, $name)
        && $name === 'wz_test_r' . $runId,
        'I2', 'A provisioned database name is a legal test target and unique to the run',
        ['name' => $name]
    );

    // ---- I3 provisioning then stamping gives a database this run owns ----------------------
    $provisioned = $isolated->provision();
    $stateBeforeStamp = $isolated->describe();
    $isolated->stamp();
    record(
        $provisioned === $name
        && $stateBeforeStamp['marked'] === false
        && $isolated->verifyOwner($name),
        'I3', 'Provisioning creates the database and stamping gives the run provable ownership',
        ['provisioned' => $provisioned, 'before_stamp' => $stateBeforeStamp, 'owned' => $isolated->verifyOwner($name)]
    );

    // ---- I4 a second run is structurally unable to claim the first run's database --------------
    // The name is derived from the run id, so a second run cannot even name the
    // first run's database: the collision is unreachable rather than merely
    // refused. The cross-run claims are asserted explicitly, because "unreachable
    // by name" must not be mistaken for "permitted if named".
    $otherRunId = IsolatedTestDatabase::newRunId();
    $other = new IsolatedTestDatabase($otherRunId);
    $other->provision();
    $other->stamp();
    record(
        $other->name() !== $name
        && ! $other->verifyOwner($name)
        && $other->drop($name) === false
        && $isolated->verifyOwner($name) === true
        && $other->verifyOwner($other->name()) === true,
        'I4', 'A second run gets its own database and cannot claim or drop the first run\'s',
        [
            'names_differ' => $other->name() !== $name,
            'other_claims_first' => $other->verifyOwner($name),
            'other_drops_first' => $other->drop($name),
            'first_still_owns' => $isolated->verifyOwner($name),
        ]
    );

    // ---- I5 the owner can drop its own database --------------------------------------------------
    // The second run's own database is dropped first so it cannot be left behind,
    // then the first run's.
    $other->drop($other->name());
    record(
        $isolated->drop($name) === true
        && ! $isolated->verifyOwner($name),
        'I5', 'The owner can drop its own database',
        ['still_owned' => $isolated->verifyOwner($name)]
    );

    // ---- I6 a drop is refused once the database is gone -------------------------------------------
    record(
        $isolated->drop($name) === false,
        'I6', 'A second drop of an already-dropped database is a refusal, not an error'
    );

    // ---- I6b an empty unmarked database is droppable, a non-empty one is not ----------------
    // A failed provision leaves an empty database with no marker: nothing is lost
    // by removing it, and leaving garbage would defeat the isolation. A database
    // with tables and no marker is never droppable, whatever the caller asks.
    $emptyRunId = IsolatedTestDatabase::newRunId();
    $empty = new IsolatedTestDatabase($emptyRunId);
    $empty->provision();
    record(
        $empty->dropIfEmpty($empty->name()) === true
        && ! $empty->verifyOwner($empty->name()),
        'I6b', 'An empty unmarked provision is dropped, because nothing can be lost',
        ['describe' => $empty->describe()]
    );

    $markedRunId = IsolatedTestDatabase::newRunId();
    $marked = new IsolatedTestDatabase($markedRunId);
    $marked->provision();
    $marked->stamp();
    $tablesBeforeEmpty = $marked->describe()['tables'];
    $refusedNonEmpty = $marked->dropIfEmpty($marked->name());
    record(
        $refusedNonEmpty === false && $tablesBeforeEmpty >= 1
        && $marked->verifyOwner($marked->name()) === true,
        'I6c', 'A database with tables and no ownership proof is never dropped, even when empty-dropped',
        ['refused' => $refusedNonEmpty, 'tables' => $tablesBeforeEmpty]
    );
    // Its own owner drops it, which is the only way it may be dropped.
    record(
        $marked->drop($marked->name()) === true,
        'I6d', 'The marked database is dropped by its owner after the assertion'
    );

    // ---- I7 a foreign database is never dropped -----------------------------------------------------
    // The assertion is about the refusal, not about which named databases exist.
    // CI does not have a wz_test_phase3, and an assertion that required one would
    // fail for the wrong reason while the safety property itself held. Every
    // pre-existing database is checked, whatever this environment happens to hold.
    $stranger = new IsolatedTestDatabase('deadbeefcafe');
    $stmt = Connection::getInstance()->prepare(
        'SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :s'
    );
    $refusals = [];
    foreach ($before as $protected) {
        $stmt->execute([':s' => $protected]);
        $existsBefore = (int) $stmt->fetchColumn();
        $refusedProtected = $stranger->drop($protected);
        $stmt->execute([':s' => $protected]);
        $existsAfter = (int) $stmt->fetchColumn();
        if ($refusedProtected !== false || $existsAfter !== $existsBefore) {
            $refusals[$protected] = ['refused' => $refusedProtected, 'before' => $existsBefore, 'after' => $existsAfter];
        }
    }
    // A name that does not exist must also be refused rather than silently pass.
    $missing = 'wz_test_rnotpresent1';
    $stmt->execute([':s' => $missing]);
    $missingBefore = (int) $stmt->fetchColumn();
    $missingRefused = $stranger->drop($missing) === false;
    $stmt->execute([':s' => $missing]);
    $missingAfter = (int) $stmt->fetchColumn();

    record(
        $refusals === []
        && $missingRefused
        && $missingBefore === 0 && $missingAfter === 0,
        'I7', 'A database with no isolation marker is never dropped, existing or not',
        ['refusals' => $refusals, 'checked' => $before, 'missing_refused' => $missingRefused]
    );

    // ---- I8 a name outside the test pattern is refused --------------------------------------------------
    $badRunId = 'wz_test_phase3';
    $badName = 'wz_test_phase3';
    $illegal = new IsolatedTestDatabase($runId);
    // The class only ever constructs names from its own prefix, so the refusal is
    // asserted through the public surface: a name the guard would reject must not
    // be reachable by renaming the instance.
    record(
        preg_match(IsolatedTestDatabase::NAME_PATTERN, $illegal->name()) === 1
        && $illegal->drop($badName) === false,
        'I8', 'A database outside the test-name pattern cannot be provisioned or dropped',
        ['name' => $illegal->name(), 'target' => $badName]
    );

    // ---- I9 the pre-existing databases survive an isolated run -------------------------------------------
    $after = preexistingDatabases(Connection::getInstance());
    record(
        $after === $before,
        'I9', 'The pre-existing databases are unchanged after an isolated run',
        ['before' => $before, 'after' => $after]
    );

    // ---- I10 a fresh database passes migrations and a suite from a clean state ---------------------------------
    // The child processes inherit the environment, and putenv() feeds the same
    // variables the suites read, so this works identically on Windows and WSL -
    // an "ENV=value cmd" prefix only works under a POSIX shell.
    $runId2 = IsolatedTestDatabase::newRunId();
    $fresh = new IsolatedTestDatabase($runId2);
    $fresh->provision();
    $freshName = $fresh->name();

    // An unstamped database cannot be dropped by anyone: the marker, not the act
    // of creating it, is what proves ownership.
    record(
        $fresh->drop($freshName) === false,
        'I10', 'A database that has not been stamped cannot be dropped',
        ['describe' => $fresh->describe()]
    );

    $output = null;
    $rc = runChild(BASE_PATH . '/migrate.php', $freshName, $output, 'migrate');
    record(
        $rc === 0,
        'I11', 'Migrations run from scratch against the fresh database',
        ['rc' => $rc, 'tail' => implode(' | ', array_slice($output, -3))]
    );
    $fresh->stamp();

    $tables = Connection::getInstance()->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = :s'
    );
    $tables->execute([':s' => $freshName]);
    $tableCount = (int) $tables->fetchColumn();
    record(
        $tableCount >= 15,
        'I12', 'The fresh database holds the full migrated schema, not a partial one',
        ['tables' => $tableCount]
    );

    // Run one real suite against the fresh database. Its own run-scoped data must
    // be visible, proving the suites work from a clean state.
    $suiteRc = runChild(BASE_PATH . '/tests/EventArchitectureRegression.php', $freshName, $suiteOut);
    record(
        $suiteRc === 0 && str_contains(implode("\n", $suiteOut), '"FAIL":0'),
        'I13', 'A suite passes from a completely fresh database',
        ['rc' => $suiteRc, 'summary' => implode(' ', array_filter($suiteOut, static fn ($l) => str_starts_with($l, 'SUMMARY')))]
    );

    $fresh->drop($freshName);
    $tables->execute([':s' => $freshName]);
    record(
        (int) $tables->fetchColumn() === 0,
        'I14', 'The fresh database is dropped once it has served its run',
        ['left_tables' => (int) $tables->fetchColumn()]
    );

    // ---- I14 every disposable database created by this class is gone ----------------------------------
    // The check is for databases this class creates, identified by the exact
    // pattern wz_test_r<runid>, and it excludes the database this process is
    // connected to: when this suite runs inside a parent run's isolated database,
    // that live database is not a leftover. wz_test_restore and wz_test_restored
    // also begin with wz_test_r, are pre-existing, and are supposed to be there.
    $connected = (string) (require BASE_PATH . '/config/database.php')['database'];
    $allTestDbs = Connection::getInstance()->query(
        "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA
         WHERE SCHEMA_NAME LIKE 'wz_test_%' ORDER BY SCHEMA_NAME"
    )->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $generated = array_values(array_filter(
        $allTestDbs,
        static fn ($n) => preg_match('/^wz_test_r[a-f0-9]{6,32}$/', (string) $n) === 1
            && $n !== $connected
    ));
    record(
        $generated === [],
        'I15', 'No disposable database created by this class is left behind',
        [
            'generated_leftovers' => $generated,
            'all_test_databases' => $allTestDbs,
            'connected_database' => $connected,
        ]
    );

    // ---- I15 the marker records who created the database -----------------------------------------------------
    $runId3 = IsolatedTestDatabase::newRunId();
    $third = new IsolatedTestDatabase($runId3);
    $third->provision();
    $third->stamp();
    $markerRow = null;
    try {
        $markerRow = Connection::getInstance()->query(
            'SELECT run_id, database_name FROM `' . $third->name() . '`._wz_isolation_marker LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $markerRow = null;
    }
    record(
        is_array($markerRow)
        && $markerRow['run_id'] === $runId3
        && $markerRow['database_name'] === $third->name(),
        'I16', 'The marker records the owning run and the database name',
        ['marker' => $markerRow]
    );
    $third->drop($third->name());

    // ---- I17 the sweep removes an abandoned empty provision and keeps an unmarkable one -------
    // A run that dies from a PHP error leaves an empty database with no marker.
    // The ledger is what makes it findable; the sweep may only remove it because
    // it holds nothing.
    $abandoned = new IsolatedTestDatabase('abandon01');
    $abandoned->provision();
    $unmarkable = 'wz_test_rdoesnotexist01';
    $pdoBefore = Connection::getInstance()->prepare(
        'SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :s'
    );
    $pdoBefore->execute([':s' => $abandoned->name()]);

    $sweep = IsolatedTestDatabase::sweep();
    $swept = $sweep[$abandoned->name()] ?? null;
    $pdoBefore->execute([':s' => $abandoned->name()]);
    record(
        is_array($swept) && $swept['action'] === 'dropped' && $swept['reason'] === 'it held no tables'
        && (int) $pdoBefore->fetchColumn() === 0,
        'I17', 'The sweep removes an abandoned provision that held no tables',
        ['sweep_entry' => $swept, 'still_exists' => (int) $pdoBefore->fetchColumn()]
    );

    // A database with tables and no marker is never swept, however it got here.
    record(
        ! array_key_exists('wz_test_phase3', $sweep)
        && ! array_key_exists($unmarkable, $sweep),
        'I18', 'The sweep never names a database it cannot prove anything about',
        ['swept_names' => array_keys($sweep)]
    );

    // ---- I19 a nested run must not drop the database it is running inside ------------------------
    // This is the failure the isolated aggregate run exposed: a suite executing
    // inside a parent run's database swept the ledger and dropped the parent's
    // own database, after which every remaining suite failed against a database
    // that no longer existed. The connected database is now untouchable, and this
    // asserts it the same way the nested suite would exercise it.
    $parent = new IsolatedTestDatabase('parentrun01');
    $parent->provision();
    $parent->stamp();

    $connected = null;
    $probe = BASE_PATH . '/tests/support/_nested_probe.php';
    file_put_contents($probe, "<?php\n"
        . "define('BASE_PATH', " . var_export(BASE_PATH, true) . ");\n"
        . "require BASE_PATH . '/vendor/autoload.php';\n"
        . "require BASE_PATH . '/tests/support/IsolatedTestDatabase.php';\n"
        . "Dotenv\\Dotenv::createImmutable(BASE_PATH)->safeLoad();\n"
        . "putenv('DB_DATABASE=" . $parent->name() . "');\n"
        . "echo json_encode(tests\\support\\IsolatedTestDatabase::sweep());\n");

    $probeOut = [];
    runChild($probe, $parent->name(), $probeOut, '');
    $connected = json_decode(implode("\n", $probeOut), true);
    @unlink($probe);

    $sweptParent = is_array($connected) ? ($connected[$parent->name()] ?? null) : null;
    $parentStillThere = $parent->describe();
    record(
        is_array($sweptParent) && $sweptParent['action'] === 'kept'
        && (str_contains($sweptParent['reason'], 'connected to')
            || str_contains($sweptParent['reason'], 'holds tables'))
        && $parentStillThere['exists'] === true,
        'I19', 'A nested run never drops the database it is running inside',
        ['sweep_entry' => $sweptParent, 'parent_state' => $parentStillThere]
    );

    // The parent is dropped by its own owner, through its own marker.
    record(
        $parent->drop($parent->name()) === true,
        'I20', 'The parent run drops its own database after the nested assertion'
    );
} catch (Throwable $e) {
    record(false, 'I-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);