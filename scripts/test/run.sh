#!/bin/sh
# WriteZone Regression Test Suite runner.
#
# Contract (hardened in WZ-RELEASE-13B):
#   * Every required test runs to completion before any RESULT line is printed.
#   * The final summary and RESULT are printed exactly once, after all tests.
#   * A required test failing, missing, or not executed always yields a non-zero
#     exit code. RESULT: PASS is printed only when none of those hold.
#   * A test's own exit status is captured verbatim; nothing is masked and no
#     '|| true' or status-eating subshell is used.
#   * Skipped tests are reported separately from passed tests, and a skip must
#     be explicitly declared in skip_declarations() - it is never inferred.
#
# The test list is a fixed, ordered manifest. Set WZ_TEST_MANIFEST to a file of
# "name|relative-path" lines to substitute a different ordered list; this is how
# tests/ReleaseRunnerContractRegression.php exercises the runner's contract
# against synthetic tests. Order is significant and must not be changed without
# a documented reason.

set -eu

ROOT="$(CDPATH= cd -- "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"

PASS_COUNT=0
FAIL_COUNT=0
KNOWN_GAP_COUNT=0
SKIPPED_COUNT=0
MISSING_COUNT=0
EXECUTED_COUNT=0
REQUIRED_TOTAL=0
FINISHED=0
RESULT_CODE=1

# ---------------------------------------------------------------------------
# Ordered list of required tests. One "name|path" entry per line.
# ---------------------------------------------------------------------------
required_tests() {
    cat <<'MANIFEST'
Intelligence Lab|tests/Intelligence/IntelligenceLabRegression.php
Writ Publication Event|tests/WritPublicationEventRegression.php
CSRF Security|tests/SecurityCsrfRegression.php
Request Boundary Security|tests/RequestBoundaryRegression.php
Route Constraint Security|tests/RouteConstraintRegression.php
Rate Limiter Security|tests/RateLimiterRegression.php
Rate Limit Middleware Security|tests/RateLimitMiddlewareRegression.php
Rate Limit H4 Profile Security|tests/RateLimitH4Regression.php
Request Boundary Router Security|tests/RequestBoundaryRouterRegression.php
Authorization Security|tests/AuthorizationRegression.php
Central Error Boundary|tests/ErrorHandlerRegression.php
Database Disclosure Security|tests/DatabaseDisclosureRegression.php
Session Security|tests/SessionSecurityRegression.php
Security Composition|tests/SecurityCompositionRegression.php
A2.5 Language Foundation|tests/Intelligence/A25LanguageFoundationRegression.php
A2.6 Language Text|tests/Intelligence/A26LanguageTextRegression.php
A2.7 Language Sentence|tests/Intelligence/A27LanguageSentenceRegression.php
QueryBuilder Identifier Security|tests/QueryBuilderIdentifierRegression.php
Rate Limit Router|tests/RateLimitRouterRegression.php
Python Classification Client|tests/Intelligence/Remote/PythonClassificationClientRegression.php
Migrator Retry Recovery|tests/MigratorRetryRegression.php
RBAC Scope Uniqueness Migration|tests/RbacScopeUniquenessMigrationRegression.php
Notification HTTP Semantics|tests/NotificationHttpSemanticsRegression.php
Controller Integration|tests/ControllerIntegrationRegression.php
RBAC Foundation|tests/RbacFoundationRegression.php
HTTP Integration|tests/HttpIntegrationRegression.php
User Search Exposure|tests/UserSearchExposureRegression.php
Phase 3D Security Regression|tests/Phase3DSecurityRegression.php
Phase 3D HTTP Security Regression|tests/Phase3DHttpSecurityRegression.php
Notification Deep Link Regression|tests/NotificationDeepLinkRegression.php
MANIFEST
}

# ---------------------------------------------------------------------------
# Declared skips, "name|reason". A listed test is not executed and is reported
# as SKIPPED, never as PASS. Keep this empty unless a skip carries an explicit,
# documented owner decision; an undeclared test can never be skipped.
#
# WZ_TEST_SKIPS may point at a file of the same "name|reason" lines to
# substitute a different skip set; tests/ReleaseRunnerContractRegression.php
# uses it to exercise the skip path without editing this file.
# ---------------------------------------------------------------------------
skip_declarations() {
    if [ -n "${WZ_TEST_SKIPS:-}" ]; then
        if [ ! -f "${WZ_TEST_SKIPS}" ]; then
            echo "ERROR: WZ_TEST_SKIPS is set but the file does not exist: ${WZ_TEST_SKIPS}" >&2
            exit 1
        fi
        cat "${WZ_TEST_SKIPS}"
        return 0
    fi
    cat <<'SKIPS'
SKIPS
}

manifest_source() {
    if [ -n "${WZ_TEST_MANIFEST:-}" ]; then
        printf '%s\n' "${WZ_TEST_MANIFEST}"
    else
        printf '%s\n' 'built-in ordered required_tests list'
    fi
}

# Strip a trailing carriage record so a manifest authored on Windows (CRLF)
# cannot silently turn every entry into a missing file.
cr=$(printf '\r')
strip_cr() {
    printf '%s' "${1%"$cr"}"
}

# Prints the declared skip reason for a test name and returns 0, or returns 1.
skip_reason_for() {
    want="$1"
    while IFS='|' read -r sname sreason; do
        [ -n "$sname" ] || continue
        if [ "$sname" = "$want" ]; then
            if [ -n "$sreason" ]; then
                printf '%s' "$sreason"
            else
                printf '%s' 'declared skip with no recorded reason'
            fi
            return 0
        fi
    done <<EOF
$(skip_declarations)
EOF
    return 1
}

# ---------------------------------------------------------------------------
# finish: print the summary exactly once and set RESULT_CODE.
# Registered as an EXIT trap so an abnormal early exit still reports honestly
# rather than silently exiting 0 or leaving a half-printed gate.
# ---------------------------------------------------------------------------
finish() {
    if [ "$FINISHED" -eq 1 ]; then
        return 0
    fi
    FINISHED=1

    echo "=== Regression Test Suite Summary ==="
    echo "manifest: $(manifest_source)"
    echo "required tests declared: $REQUIRED_TOTAL"
    echo "executed: $EXECUTED_COUNT"
    echo "passed: $PASS_COUNT"
    echo "failed: $FAIL_COUNT"
    echo "known-gaps: $KNOWN_GAP_COUNT"
    echo "skipped: $SKIPPED_COUNT"
    echo "missing: $MISSING_COUNT"

    if [ "$REQUIRED_TOTAL" -eq 0 ]; then
        echo "RESULT: INCOMPLETE - no required tests were declared."
        RESULT_CODE=1
        return 0
    fi
    if [ "$MISSING_COUNT" -gt 0 ]; then
        echo "RESULT: FAIL - $MISSING_COUNT required test file(s) missing."
        RESULT_CODE=1
        return 0
    fi
    if [ $((EXECUTED_COUNT + SKIPPED_COUNT)) -ne "$REQUIRED_TOTAL" ]; then
        echo "RESULT: INCOMPLETE - not every required test was executed or declared skipped ($((EXECUTED_COUNT + SKIPPED_COUNT)) of $REQUIRED_TOTAL)."
        RESULT_CODE=1
        return 0
    fi
    if [ "$FAIL_COUNT" -gt 0 ]; then
        echo "RESULT: FAIL - $FAIL_COUNT required test(s) failed."
        RESULT_CODE=1
        return 0
    fi
    if [ "$KNOWN_GAP_COUNT" -gt 0 ]; then
        echo "RESULT: NOT CLEAN - $KNOWN_GAP_COUNT unresolved known security gap(s) remain. Release-gate MUST NOT treat as clean pass."
        RESULT_CODE=1
        return 0
    fi

    echo "RESULT: PASS - $PASS_COUNT passed, 0 failed, 0 known-gaps."
    RESULT_CODE=0
    return 0
}

trap finish EXIT

# ---------------------------------------------------------------------------
# run_test <name> <file>
# The test is invoked as a single simple command, so its own exit status is
# preserved exactly. The function itself always returns 0 so that 'set -e' does
# not abort the run before every test has been attempted.
# ---------------------------------------------------------------------------
run_test() {
    name="$1"
    file="$2"

    REQUIRED_TOTAL=$((REQUIRED_TOTAL + 1))
    echo "--- $name ($file) ---"

    if skip_reason=$(skip_reason_for "$name"); then
        echo "[$name] SKIPPED (declared: $skip_reason)"
        SKIPPED_COUNT=$((SKIPPED_COUNT + 1))
        return 0
    fi

    if [ ! -f "$file" ]; then
        echo "[$name] MISSING - required test file does not exist: $file"
        MISSING_COUNT=$((MISSING_COUNT + 1))
        return 0
    fi

    set +e
    php "$file"
    rc=$?
    set -e

    EXECUTED_COUNT=$((EXECUTED_COUNT + 1))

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
    return 0
}

echo "=== WriteZone Regression Test Suite ==="
echo "runner: $0"
echo "manifest: $(manifest_source)"

if [ -n "${WZ_TEST_MANIFEST:-}" ]; then
    if [ ! -f "${WZ_TEST_MANIFEST}" ]; then
        echo "ERROR: WZ_TEST_MANIFEST is set but the file does not exist: ${WZ_TEST_MANIFEST}"
        exit 1
    fi
    while IFS='|' read -r mname mfile; do
        [ -n "$mname" ] || continue
        case "$mname" in
            \#*) continue ;;
        esac
        mname=$(strip_cr "$mname")
        mfile=$(strip_cr "$mfile")
        run_test "$mname" "$mfile"
    done <"${WZ_TEST_MANIFEST}"
else
    while IFS='|' read -r mname mfile; do
        [ -n "$mname" ] || continue
        run_test "$mname" "$mfile"
    done <<EOF
$(required_tests)
EOF
fi

finish
exit "$RESULT_CODE"