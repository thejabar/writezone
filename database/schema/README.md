# WriteZone Database Schema Reference

## Purpose

`live-schema.sql` is a verified reference snapshot of the WriteZone migrated
schema.

It is **not an executable migration** and must never be applied directly to a
live database. The canonical schema authority is the migration chain under
`database/migrations/`; this snapshot exists so a reader (and the Migrator's
live-schema verification) can see the delivered structure without running
anything.

## Current snapshot (WZ-AZ-29 / batch 6, BT6-06 — R-21 closed)

- 34 tables captured (the 8-table 2026-09-22 baseline snapshot was stale —
  R-21 recorded that drift)
- InnoDB · utf8mb4 / utf8mb4_unicode_ci
- Generated from a **freshly migrated disposable test database** (provision →
  migrate → snapshot → drop, via `tests/support/provision-isolated.php` + the
  migration chain), so it matches a fresh migration run by construction
- Deterministic: AUTO_INCREMENT counters stripped; tables ordered by name

## Verification

The snapshot is generated with PDO `SHOW TABLES` and `SHOW CREATE TABLE` by
`scripts/db/schema-snapshot.php` against a MigrationTargetGuard-validated
target, and the Migrator's live-schema verification (`migrate.php status`)
parses the same format.

## Regeneration (reproducible)

The snapshot is regenerated with a script, not by hand:

```
# 1. Provision a fresh disposable target (run-id becomes wz_test_r<run-id>)
php tests/support/provision-isolated.php <run-id>
# 2. Migrate it from scratch (test-env target)
WZ_ENVIRONMENT=test DB_DATABASE=wz_test_r<run-id> php migrate.php migrate
# 3. Snapshot it
php scripts/db/schema-snapshot.php database/schema/live-schema.sql
# 4. Release the disposable target (stamp ownership, then drop)
php tests/support/provision-isolated.php --stamp <run-id>
php tests/support/provision-isolated.php --drop <run-id>
```

Regenerate deliberately, after an intentional schema change. Do not regenerate
it as part of normal application deployment.