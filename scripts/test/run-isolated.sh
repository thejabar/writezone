#!/bin/sh
# WZ-39 Stage 1: run the aggregate against a fresh, disposable database.
#
# Every suite previously wrote into wz_test_phase3 and depended on whatever rows
# were already there, which masked real defects. This run:
#
#   1. creates wz_test_r<runid> and stamps ownership inside it
#   2. runs the migrations from scratch against that database
#   3. runs the full aggregate against that database
#   4. drops the database, but only if its marker still proves this run owns it
#
# wz_test_phase3, wz_test_ci, wz_test_restore, wz_test_restored and the `test`
# database are never touched: this script only ever names the database it created,
# and the drop refuses anything whose marker does not match.
#
#   scripts/test/run-isolated.sh                 run, then clean up
#   scripts/test/run-isolated.sh --keep          keep the database for inspection
#   WZ_KEEP=1 scripts/test/run-isolated.sh       same, via environment

set -eu

ROOT="$(CDPATH= cd -- "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"

KEEP=0
for arg in "$@"; do
    case "$arg" in
        --keep) KEEP=1 ;;
        *) echo "unknown option: $arg" >&2; exit 1 ;;
    esac
done
[ "${WZ_KEEP:-0}" = "1" ] && KEEP=1

RUN_ID="$(php -r 'echo bin2hex(random_bytes(6));')"
DB_NAME="wz_test_r${RUN_ID}"
LEDGER_DIR="${WZ_LEDGER_DIR:-/tmp/writezone-isolation}"
mkdir -p "$LEDGER_DIR"

echo "=== Isolated regression run ==="
echo "run id:      $RUN_ID"
echo "database:    $DB_NAME"

# Remove databases left behind by runs that died before they could clean up.
# Only provably empty or provably owned ones are dropped; anything holding
# tables with no marker is reported and left in place for an operator.
echo "--- sweeping abandoned provisions ---"
php tests/support/provision-isolated.php --sweep

echo "--- provisioning a disposable test database ---"
if ! php tests/support/provision-isolated.php "$RUN_ID" > "$LEDGER_DIR/$RUN_ID.name" 2>&1; then
    echo "[provision] FAILED" >&2
    cat "$LEDGER_DIR/$RUN_ID.name" >&2
    exit 3
fi
CREATED_NAME="$(cat "$LEDGER_DIR/$RUN_ID.name")"
if [ "$CREATED_NAME" != "$DB_NAME" ]; then
    echo "[provision] REFUSED: expected $DB_NAME, got $CREATED_NAME" >&2
    exit 3
fi
echo "[provision] PASS $DB_NAME (empty)"

echo "--- migrations from scratch ---"
set +e
WZ_ENVIRONMENT=test DB_DATABASE="$DB_NAME" php migrate.php migrate
MIGRATE_RC=$?
set -e
if [ "$MIGRATE_RC" -ne 0 ]; then
    echo "[migrate] FAIL EXIT=$MIGRATE_RC"
    # No marker is written, so drop() would refuse this database. If it holds
    # nothing at all it is removed, because an empty provisioned database loses
    # nothing; if it holds any table with no marker it is KEPT and reported,
    # because a table with no marker is somebody's data and this runner will not
    # guess whose.
    set +e
    php tests/support/provision-isolated.php --drop-empty "$RUN_ID" > "$LEDGER_DIR/$RUN_ID.empty" 2>&1
    EMPTY_RC=$?
    set -e
    if [ "$EMPTY_RC" -eq 0 ]; then
        echo "[cleanup] DROPPED-EMPTY $DB_NAME (it held nothing)"
    else
        echo "[cleanup] KEPT $DB_NAME (no marker and it holds tables - see the leftover ledger)"
        echo "$DB_NAME" >> "$LEDGER_DIR/leftover"
    fi
    KEEP=1
fi

STAMPED=0
if [ "$MIGRATE_RC" -eq 0 ]; then
    echo "--- stamping ownership into the migrated database ---"
    if php tests/support/provision-isolated.php --stamp "$RUN_ID" > "$LEDGER_DIR/$RUN_ID.stamp" 2>&1; then
        STAMPED=1
        echo "[stamp] PASS $DB_NAME"
    else
        echo "[stamp] FAILED"
        cat "$LEDGER_DIR/$RUN_ID.stamp" >&2
        KEEP=1
    fi
fi

TEST_RC=0
if [ "$MIGRATE_RC" -eq 0 ] && [ "$STAMPED" -eq 1 ]; then
    echo "--- aggregate against $DB_NAME ---"
    set +e
    WZ_ENVIRONMENT=test DB_DATABASE="$DB_NAME" bash scripts/test/run.sh
    TEST_RC=$?
    set -e
else
    TEST_RC=$MIGRATE_RC
    [ "$TEST_RC" -eq 0 ] && TEST_RC=1
fi

# Ownership is re-verified inside the database before anything is dropped, so a
# failure half-way through can never turn into an unowned drop.
echo "--- cleanup ---"
set +e
php tests/support/provision-isolated.php --verify "$RUN_ID"
VERIFY_RC=$?
set -e

if [ "$KEEP" = "1" ]; then
    echo "[cleanup] KEPT $DB_NAME for inspection (owner verified: $([ "$VERIFY_RC" -eq 0 ] && echo yes || echo no))"
    echo "$DB_NAME" >> "$LEDGER_DIR/kept"
    exit "$TEST_RC"
fi

set +e
php tests/support/provision-isolated.php --drop "$RUN_ID"
DROP_RC=$?
set -e
if [ "$DROP_RC" -eq 0 ]; then
    echo "[cleanup] DROPPED $DB_NAME (ownership was proven by its marker)"
else
    # A refused drop is reported loudly: a leftover database is a known state,
    # never a silent success.
    echo "[cleanup] REFUSED to drop $DB_NAME (exit $DROP_RC) - ownership not proven"
    echo "$DB_NAME" >> "$LEDGER_DIR/leftover"
fi

if [ "$VERIFY_RC" -ne 0 ]; then
    echo "WARNING: ownership of $DB_NAME could not be proven; it was not dropped."
fi

exit "$TEST_RC"