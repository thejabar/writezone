#!/bin/sh
set -eu

ROOT="$(CDPATH= cd -- "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"

echo "=== WriteZone Regression Test Suite ==="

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
# WZ-23: these four suites exist on disk but were not in this list, so they never
# ran - not locally, not in CI. A committed test that is not in the list is not
# evidence of anything. They are the migration-safety regression suites and the
# two runner-contract suites; without them the guard and the DDL auditor are
# untested by the only command that reports an aggregate result.
run_test "Migration Target Safety" tests/MigrationTargetSafetyRegression.php
run_test "Migration DDL Audit" tests/MigrationDdlAuditRegression.php
run_test "Release Runner Contract" tests/ReleaseRunnerContractRegression.php
run_test "Harness Exit Code Contract" tests/HarnessExitCodeContractRegression.php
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
