#!/bin/sh
#
# WriteZone aggregate regression suite.
#
# REPOSITORY SELF-CONTAINMENT (WZ-RELEASE-14D)
# --------------------------------------------
# The suite boots the real application entry point (public_html/index.php ->
# bootstrap/app.php), which calls `Dotenv\Dotenv::createImmutable(BASE_PATH)->load()`.
# `.env` is git-ignored, so a fresh clone has no `.env` and `load()` used to abort
# the run with `Dotenv\Exception\InvalidPathException` before any assertion ran.
#
# The runner is now self-contained:
#
#   * it checks its prerequisites before running anything (PHP, composer install,
#     required extensions, reachable test database);
#   * when `.env` is absent it bootstraps `.env` from the committed synthetic
#     template `.env.test` for the duration of the run only, and removes that
#     generated file again on exit - the workspace is left exactly as found;
#   * an existing `.env` is never read into the runner's output, written or
#     deleted by this script;
#   * a missing prerequisite is reported as BLOCKED with a clear message instead
#     of an obscure exception. BLOCKED is never reported as a pass.
#
# Suite exit codes (unchanged): 0 all suites passed, 1 a suite failed,
# 2 unresolved known gap (runner reports NOT CLEAN).
# New runner exit code: 3 = BLOCKED, the suite did not run.

set -eu

ROOT="$(CDPATH= cd -- "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"

echo "=== WriteZone Regression Test Suite ==="

GENERATED_ENV_FILE=""

remove_generated_env_file() {
    if [ -n "$GENERATED_ENV_FILE" ] && [ -f "$GENERATED_ENV_FILE" ]; then
        rm -f "$GENERATED_ENV_FILE"
        echo "[preflight] removed the generated .env (test-only synthetic configuration)"
    fi
}

trap remove_generated_env_file EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

report_blocked() {
    echo "[preflight] BLOCKED: $*"
    echo "[preflight] The aggregate suite did not run. Satisfy the prerequisite above, then re-run."
    echo "=== Regression Test Suite Summary: not run (BLOCKED) ==="
    echo "RESULT: BLOCKED"
    exit 3
}

# ---- Pre-flight: PHP ----------------------------------------------------
if ! command -v php >/dev/null 2>&1; then
    report_blocked "php is not available on PATH. composer.json requires PHP ^8.2."
fi

# ---- Pre-flight: composer install --------------------------------------
if [ ! -f vendor/autoload.php ]; then
    report_blocked "vendor/autoload.php is missing. Run 'composer install' in $ROOT before the aggregate suite."
fi

# ---- Pre-flight: PHP extensions the suites require ---------------------
# pdo_mysql and pdo_sqlite: database suites / QueryBuilderIdentifierRegression
# curl: the two suites that drive the built-in HTTP server over real requests
# mbstring: the intelligence language suites
for extension in pdo_mysql pdo_sqlite curl mbstring; do
    if ! php -r "exit(extension_loaded('$extension') ? 0 : 1);" >/dev/null 2>&1; then
        report_blocked "the PHP extension '$extension' is not loaded, so the suites that need it cannot run."
    fi
done

# ---- Pre-flight: environment --------------------------------------------
# `.env` is git-ignored, so no clone contains it. `.env.test` is the committed
# template of synthetic, local-only values. An existing `.env` is left untouched.
if [ -f .env ]; then
    echo "[preflight] an existing .env is present in this workspace; it is left untouched."
elif [ -f .env.test ]; then
    cp .env.test .env
    GENERATED_ENV_FILE="$ROOT/.env"
    echo "[preflight] .env is absent (git-ignored, so no clone carries it)."
    echo "[preflight] bootstrapped .env from the committed synthetic template .env.test."
    echo "[preflight] real environment variables still take precedence over it,"
    echo "[preflight] and the generated file is removed when this run ends."
else
    echo "[preflight] WARNING: neither .env nor .env.test exists in $ROOT."
    echo "[preflight] Suites that call Dotenv::load() will abort with InvalidPathException."
fi

# ---- Pre-flight: database reachability ----------------------------------
# Read-only probe of the database the suites are about to use. It echoes the
# host, port and database name only - never a username or password. A probe that
# cannot itself run does not block the suite; an unreachable database does.
set +e
db_probe_result="$(WZ_PROBE_ROOT="$ROOT" php -r '
$root = rtrim(getenv("WZ_PROBE_ROOT"), "/\\");
require $root . "/vendor/autoload.php";
try {
    Dotenv\Dotenv::createImmutable($root)->safeLoad();
    $host = $_ENV["DB_HOST"] ?? "127.0.0.1";
    $port = $_ENV["DB_PORT"] ?? "3306";
    $database = $_ENV["DB_DATABASE"] ?? "";
    $username = $_ENV["DB_USERNAME"] ?? "";
    $password = $_ENV["DB_PASSWORD"] ?? "";
    if ($database === "") {
        fwrite(STDERR, "[preflight] DB_DATABASE is not set by .env or the environment.\n");
        exit(3);
    }
    new PDO(
        "mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",
        $username,
        $password,
        [PDO::ATTR_TIMEOUT => 3]
    );
    echo "[preflight] database probe: host=$host port=$port database=$database\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "[preflight] database probe could not connect: " . $e->getMessage() . "\n");
    exit(3);
}
')"
db_probe_status=$?
set -e

case "$db_probe_status" in
    0)
        echo "$db_probe_result"
        echo "[preflight] prerequisites satisfied."
        ;;
    3)
        report_blocked "no reachable test database for the configured DB_DATABASE. Set DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME and DB_PASSWORD (or create .env from .env.test) for a local, disposable test database, then re-run."
        ;;
    *)
        echo "[preflight] WARNING: the database probe itself failed (exit $db_probe_status); the suite continues without it."
        ;;
esac

PASS_COUNT=0
FAIL_COUNT=0
KNOWN_GAP_COUNT=0

run_test() {
    name="$1"
    file="$2"
    echo "--- $name ---"
    set +e
    php "$file"
    rc=$?
    set -e
    if [ "$rc" -eq 0 ]; then
        echo "[$name] PASS"
        PASS_COUNT=$((PASS_COUNT + 1))
    elif [ "$rc" -eq 2 ]; then
        echo "[$name] KNOWN-GAP (not clean)"
        KNOWN_GAP_COUNT=$((KNOWN_GAP_COUNT + 1))
    else
        echo "[$name] FAIL EXIT=$rc"
        FAIL_COUNT=$((FAIL_COUNT + 1))
    fi
}

run_test "Intelligence Lab" tests/Intelligence/IntelligenceLabRegression.php
run_test "Writ Publication Event" tests/WritPublicationEventRegression.php
run_test "CSRF Security" tests/SecurityCsrfRegression.php
run_test "Request Boundary Security" tests/RequestBoundaryRegression.php
run_test "Route Constraint Security" tests/RouteConstraintRegression.php
run_test "Rate Limiter Security" tests/RateLimiterRegression.php
run_test "Rate Limit Middleware Security" tests/RateLimitMiddlewareRegression.php
run_test "Rate Limit H4 Profile Security" tests/RateLimitH4Regression.php
run_test "Request Boundary Router Security" tests/RequestBoundaryRouterRegression.php
run_test "Authorization Security" tests/AuthorizationRegression.php
run_test "Central Error Boundary" tests/ErrorHandlerRegression.php
run_test "Database Disclosure Security" tests/DatabaseDisclosureRegression.php
run_test "Session Security" tests/SessionSecurityRegression.php
run_test "Security Composition" tests/SecurityCompositionRegression.php
run_test "A2.5 Language Foundation" tests/Intelligence/A25LanguageFoundationRegression.php
run_test "A2.6 Language Text" tests/Intelligence/A26LanguageTextRegression.php
run_test "A2.7 Language Sentence" tests/Intelligence/A27LanguageSentenceRegression.php
run_test "QueryBuilder Identifier Security" tests/QueryBuilderIdentifierRegression.php
run_test "Rate Limit Router" tests/RateLimitRouterRegression.php
run_test "Python Classification Client" tests/Intelligence/Remote/PythonClassificationClientRegression.php
run_test "Migrator Retry Recovery" tests/MigratorRetryRegression.php
run_test "RBAC Scope Uniqueness Migration" tests/RbacScopeUniquenessMigrationRegression.php
run_test "Notification HTTP Semantics" tests/NotificationHttpSemanticsRegression.php
run_test "Controller Integration" tests/ControllerIntegrationRegression.php
run_test "RBAC Foundation" tests/RbacFoundationRegression.php
run_test "HTTP Integration" tests/HttpIntegrationRegression.php
run_test "User Search Exposure" tests/UserSearchExposureRegression.php
run_test "Phase 3D Security Regression" tests/Phase3DSecurityRegression.php
run_test "Phase 3D HTTP Security Regression" tests/Phase3DHttpSecurityRegression.php

echo "=== Regression Test Suite Summary: ${PASS_COUNT} passed, ${FAIL_COUNT} failed, ${KNOWN_GAP_COUNT} known-gaps ==="
if [ "$FAIL_COUNT" -gt 0 ]; then
    echo "RESULT: FAIL"
    exit 1
fi
if [ "$KNOWN_GAP_COUNT" -gt 0 ]; then
    echo "RESULT: NOT CLEAN - unresolved known security gaps remain. Release-gate MUST NOT treat as clean pass."
    exit 1
fi
echo "RESULT: PASS"
