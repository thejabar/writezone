#!/bin/sh
set -eu

ROOT="$(CDPATH= cd -- "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"

echo "=== WriteZone Regression Test Suite ==="

run_test() {
    name="$1"
    file="$2"
    echo "--- $name ---"
    php "$file"
    echo "[$name] PASS"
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
run_test "Notification HTTP Semantics" tests/NotificationHttpSemanticsRegression.php
run_test "Controller Integration" tests/ControllerIntegrationRegression.php
run_test "RBAC Foundation" tests/RbacFoundationRegression.php
run_test "HTTP Integration" tests/HttpIntegrationRegression.php
run_test "User Search Exposure" tests/UserSearchExposureRegression.php
run_test "Phase 3D Security Regression" tests/Phase3DSecurityRegression.php

echo "=== Regression Test Suite: PASS ==="
