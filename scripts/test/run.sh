#!/bin/sh
set -eu

ROOT="$(CDPATH= cd -- "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"

echo "=== WriteZone Regression Test Suite ==="

PASS_COUNT=0
FAIL_COUNT=0
KNOWN_GAP_COUNT=0
SKIP_COUNT=0
MISSING_COUNT=0

# A test file that does not exist is a MISSING test, not a silent skip. It counts
# as a failure so a manifest that names an absent file can never look clean.
run_test() {
    name="$1"
    file="$2"
    if [ ! -f "$file" ]; then
        echo "--- $name ---"
        echo "[$name] MISSING"
        FAIL_COUNT=$((FAIL_COUNT + 1))
        MISSING_COUNT=$((MISSING_COUNT + 1))
        return 0
    fi
    echo "--- $name ---"
    set +e
    php "$file"
    rc=$?
    set -e
    if [ "$rc" -eq 0 ]; then
        echo "[$name] PASS"
        PASS_COUNT=$((PASS_COUNT + 1))
    elif [ "$rc" -eq 2 ]; then
        echo "[$name] KNOWN-GAP"
        KNOWN_GAP_COUNT=$((KNOWN_GAP_COUNT + 1))
    else
        echo "[$name] FAIL EXIT=$rc"
        FAIL_COUNT=$((FAIL_COUNT + 1))
    fi
    return 0
}

# A name declared in the skips file is reported as SKIPPED and is not executed.
# It never counts as a pass, so it cannot make a run look greener than it is.
is_skipped() {
    [ -n "${WZ_TEST_SKIPS:-}" ] || return 1
    [ -f "${WZ_TEST_SKIPS:-}" ] || return 1
    while IFS= read -r line || [ -n "$line" ]; do
        case "$line" in
            ''|\#*) continue ;;
        esac
        if [ "${line%%|*}" = "$1" ]; then
            return 0
        fi
    done < "$WZ_TEST_SKIPS"
    return 1
}

# WZ-23: test selection override.
#
# The list below is the default and is what every release run uses. When
# WZ_TEST_MANIFEST names a file, the tests come from that file instead: one
# "Name|path" entry per line. This exists so that the release-runner contract
# (tests/ReleaseRunnerContractRegression.php) can point the REAL runner at
# disposable stub tests and assert its exit ladder, instead of the runner
# silently ignoring the request and executing the whole suite - which is exactly
# what it did before, and why that suite could never run anywhere.
#
# Only the SELECTION is overridable. The exit ladder, the per-test reporting and
# the summary are identical in both paths, and the manifest path fails closed:
# a missing manifest is refused before any test runs, and a manifest that names
# no tests is never reported as a pass.
WZ_TEST_MANIFEST="${WZ_TEST_MANIFEST:-}"

if [ -n "$WZ_TEST_MANIFEST" ]; then
    if [ ! -f "$WZ_TEST_MANIFEST" ]; then
        echo "WZ_TEST_MANIFEST does not exist: $WZ_TEST_MANIFEST" >&2
        echo "No tests were run; the run is refused rather than silently executed." >&2
        echo "RESULT: FAIL"
        exit 1
    fi
    ENTRIES=0
    while IFS= read -r line || [ -n "$line" ]; do
        case "$line" in
            ''|\#*) continue ;;
        esac
        case "$line" in
            *\|*) ;;
            *) continue ;;
        esac
        name="${line%%|*}"
        file="${line#*|}"
        [ -n "$name" ] || continue
        [ -n "$file" ] || continue
        ENTRIES=$((ENTRIES + 1))
        if is_skipped "$name"; then
            echo "--- $name ---"
            echo "[$name] SKIPPED"
            SKIP_COUNT=$((SKIP_COUNT + 1))
            continue
        fi
        run_test "$name" "$file"
    done < "$WZ_TEST_MANIFEST"
else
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
    run_test "Q&A Engine" tests/QaEngineRegression.php
run_test "Event Architecture" tests/EventArchitectureRegression.php
run_test "Notification Service" tests/NotificationServiceRegression.php
run_test "Reaction Engine" tests/ReactionEngineRegression.php
run_test "Timeline" tests/TimelineRegression.php
run_test "Knowledge Graph" tests/KnowledgeGraphRegression.php
run_test "Unified Search" tests/UnifiedSearchRegression.php
run_test "Isolated Test Database" tests/IsolatedTestDatabaseRegression.php
run_test "Feature Switches" tests/FeatureSwitchRegression.php
run_test "Reporting and Moderation" tests/ReportingModerationRegression.php
run_test "Integrated Journeys" tests/IntegratedJourneysRegression.php
run_test "Notification Centre" tests/NotificationCentreRegression.php
run_test "Frontend Integration" tests/FrontendIntegrationRegression.php
run_test "End-to-End Journeys" tests/EndToEndJourneyRegression.php
run_test "Performance Baseline" tests/PerformanceBaselineRegression.php
run_test "WZ-41 Performance Comparison" tests/Wz41PerformanceComparisonRegression.php
run_test "Community, Discussion and Q&A" tests/CommunityDiscussionQaIntegrationRegression.php
run_test "Accessibility Assurance" tests/AccessibilityAssuranceRegression.php
run_test "Feature Switch Interface Integration" tests/FeatureSwitchInterfaceIntegrationRegression.php
run_test "Read Surface Inventory" tests/ReadSurfaceInventoryRegression.php
run_test "Unqualified Global Class" tests/UnqualifiedGlobalClassRegression.php
run_test "Discussion Engine" tests/DiscussionEngineRegression.php
run_test "Community Platform" tests/CommunityPlatformRegression.php
run_test "Multi-Domain Journey - Creator, Follow, Discovery" tests/MultiDomainJourneyRegression.php
run_test "Vertical Slice - Publishing Journey" tests/VerticalSlicePublishingJourneyRegression.php
run_test "Writ Publishing Workflow" tests/WritPublishingWorkflowRegression.php
run_test "HTTP Journey" tests/HttpJourneyRegression.php
run_test "Test Manifest Coverage" tests/TestManifestCoverageRegression.php
run_test "A-Z Register Reconciliation" tests/AZRegisterReconciliationRegression.php
run_test "Feature Switch Route Enforcement" tests/FeatureSwitchRouteEnforcementRegression.php
run_test "Router Fail-Closed" tests/RouterFailClosedRegression.php
run_test "QA Edit Routes" tests/QaEditRouteRegression.php
run_test "Repository Case Integrity" tests/RepositoryCaseIntegrityRegression.php
run_test "Publishing Pipeline" tests/PublishingPipelineRegression.php
run_test "Event Bridge" tests/EventBridgeRegression.php
run_test "Search Migration" tests/SearchMigrationRegression.php
run_test "Community Timeline" tests/CommunityTimelineRegression.php
run_test "Event Reader" tests/EventReaderRegression.php
run_test "Journey Integration" tests/JourneyIntegrationRegression.php
run_test "Account Lifecycle" tests/AccountLifecycleRegression.php
run_test "Tag Taxonomy" tests/TagTaxonomyRegression.php
run_test "Topic Search" tests/TopicSearchRegression.php
run_test "Draft Journey" tests/DraftJourneyRegression.php
run_test "Bookmark Regression" tests/BookmarkRegression.php
run_test "Content Library" tests/ContentLibraryRegression.php
run_test "Bookmark Library Journey" tests/BookmarkLibraryJourneyRegression.php
run_test "Profile Completion" tests/ProfileCompletionRegression.php
run_test "Social Community Journey" tests/SocialCommunityJourneyRegression.php
run_test "Knowledge Intelligence Journey" tests/KnowledgeIntelligenceJourneyRegression.php
run_test "Capacity Baseline" tests/CapacityBaselineRegression.php
run_test "Platform Operations Journey" tests/PlatformOperationsJourneyRegression.php
    run_test "Notification HTTP Semantics" tests/NotificationHttpSemanticsRegression.php
    run_test "Controller Integration" tests/ControllerIntegrationRegression.php
    run_test "RBAC Foundation" tests/RbacFoundationRegression.php
    run_test "HTTP Integration" tests/HttpIntegrationRegression.php
    run_test "User Search Exposure" tests/UserSearchExposureRegression.php
    run_test "Phase 3D Security Regression" tests/Phase3DSecurityRegression.php
    run_test "Phase 3D HTTP Security Regression" tests/Phase3DHttpSecurityRegression.php
fi

# The summary banner is a single fixed line and the counts follow on their own
# line. tests/ReleaseRunnerContractRegression.php counts occurrences of the
# banner and then matches the counts as "passed: N" / "skipped: N", so the counts
# must not be embedded inside the banner.
echo "=== Regression Test Suite Summary ==="
echo "passed: ${PASS_COUNT}, failed: ${FAIL_COUNT}, known-gaps: ${KNOWN_GAP_COUNT}, skipped: ${SKIP_COUNT}, missing: ${MISSING_COUNT}"

if [ "$FAIL_COUNT" -gt 0 ]; then
    echo "RESULT: FAIL"
    exit 1
fi
if [ "$KNOWN_GAP_COUNT" -gt 0 ]; then
    echo "RESULT: NOT CLEAN - unresolved known security gaps remain. Release-gate MUST NOT treat as clean pass."
    exit 1
fi
if [ "$PASS_COUNT" -eq 0 ]; then
    echo "RESULT: INCOMPLETE - no test was executed. A run that verified nothing must never be reported as a pass."
    exit 1
fi
echo "RESULT: PASS"
