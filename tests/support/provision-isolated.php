<?php

declare(strict_types=1);

/**
 * WZ-39 Stage 1: provision or drop a disposable test database.
 *
 * Usage:
 *   php tests/support/provision-isolated.php <run-id>            create empty database
 *   php tests/support/provision-isolated.php --stamp <run-id>    stamp ownership after migration
 *   php tests/support/provision-isolated.php --drop <run-id>     drop, owned only
 *   php tests/support/provision-isolated.php --verify <run-id>   print ownership state
 *   php tests/support/provision-isolated.php --describe <run-id> print JSON state
 *
 * Exit codes: 0 success, 1 usage, 2 refused (ownership not proven), 3 environment/privilege.
 * A refusal is never reported as success, and a drop that does not happen is a
 * refusal rather than a silent pass.
 */

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/vendor/autoload.php';

// tests/ is not an autoloaded namespace; the class is required directly so a
// test-only helper never changes the production dependency graph.
require BASE_PATH . '/tests/support/IsolatedTestDatabase.php';

$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

use tests\support\IsolatedTestDatabase;

$args = array_slice($argv, 1);
$mode = 'provision';
if ($args !== [] && in_array($args[0], ['--drop', '--verify', '--stamp', '--describe', '--drop-empty', '--sweep'], true)) {
    $mode = ltrim($args[0], '-');
    $args = array_slice($args, 1);
}

// Modes that act on the ledger rather than on a single run take no argument.
$noArgumentModes = ['sweep'];

if ($mode !== 'sweep' && (count($args) !== 1 || preg_match('/^[a-z0-9_]{4,32}$/', $args[0]) !== 1)) {
    fwrite(STDERR, "usage: provision-isolated.php <run-id> | --stamp <run-id> | --drop <run-id> | --verify <run-id> | --describe <run-id> | --drop-empty <run-id> | --sweep\n");
    exit(1);
}

try {
    if ($mode === 'sweep') {
        fwrite(STDOUT, json_encode(tests\support\IsolatedTestDatabase::sweep(), JSON_UNESCAPED_SLASHES) . "\n");
        exit(0);
    }

    $isolated = new IsolatedTestDatabase($args[0]);
    $name = $isolated->name();

    if ($mode === 'provision') {
        fwrite(STDOUT, $isolated->provision() . "\n");
        exit(0);
    }

    if ($mode === 'stamp') {
        fwrite(STDOUT, $isolated->stamp() . "\n");
        exit(0);
    }

    if ($mode === 'verify') {
        fwrite(STDOUT, ($isolated->verifyOwner($name) ? 'OWNED' : 'NOT-OWNED') . "\n");
        exit(0);
    }

    if ($mode === 'describe') {
        fwrite(STDOUT, json_encode($isolated->describe(), JSON_UNESCAPED_SLASHES) . "\n");
        exit(0);
    }

    if ($mode === 'sweep') {
        $results = tests\support\IsolatedTestDatabase::sweep();
        fwrite(STDOUT, json_encode($results, JSON_UNESCAPED_SLASHES) . "\n");
        exit(0);
    }

    if ($mode === 'drop-empty') {
        if ($isolated->dropIfEmpty($name)) {
            fwrite(STDOUT, "DROPPED-EMPTY " . $name . "\n");
            exit(0);
        }
        fwrite(STDOUT, "REFUSED-EMPTY " . $name . "\n");
        exit(2);
    }

    // --drop
    if ($isolated->drop($name)) {
        fwrite(STDOUT, "DROPPED " . $name . "\n");
        exit(0);
    }
    fwrite(STDOUT, "REFUSED " . $name . "\n");
    exit(2);
} catch (Throwable $e) {
    // The message names the refused database but never a credential value.
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(3);
}