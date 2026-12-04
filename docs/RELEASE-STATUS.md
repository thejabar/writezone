# WriteZone — Verified Project Status

**Status document. This file describes what is true today. It does not describe plans as
capabilities, and it does not change any release decision.**

**Release classification: `STAGING ONLY`.**
**Phase 1: `OPEN`.**

Last verified: 2026-12-04 (WZ-RELEASE-13G).
Authoritative source of this document: the WZ-RELEASE-13G evidence package, which is held in the
project's private audit repository, **not** in this repository.

---

## 1. Current project state

WriteZone is a knowledge platform in a **governed remediation and readiness programme**. The
application runs; the operational and assurance scaffolding around it does not yet exist.

This repository's `main` branch is **not** the current state of the project. It is a published
snapshot that predates substantial recent work (see §7).

---

## 2. Release classification and Phase 1

| Item | Status |
|---|---|
| Release classification | **STAGING ONLY** |
| Phase 1 | **OPEN** |
| Production deployment | **not performed, not authorised by the current work packages** |
| Public beta | **not open** |
| User data collection | **none. No feedback collection, telemetry or analytics is open.** |

**No gate has been waived, no severity lowered, and no planning document has been treated as an
implementation.**

---

## 3. Completed work packages

| Package | What it produced | Status |
|---|---|---|
| WZ-RELEASE-13C | migration DDL audit, migration-target safety baseline, harness teardown, focused test evidence | complete |
| WZ-RELEASE-13D | independent-assurance preparation, security review, regression review, CI allowlist review, health-control classification, R-01/R-05 investigation | complete |
| WZ-RELEASE-13E | decision briefs (D-13, independent challenge), DDL auditor remediation design, migration proof design, finding triage | complete |
| WZ-RELEASE-13F | **implementation** of the harness exit contract and a six-stage DDL auditor rewrite; user-feedback and controlled-beta design | complete (code changes **uncommitted**) |

**Verified by execution in 13F:** 70 test assertions green across four regression suites; the DDL
auditor run against the real migration corpus; a mutation test in which the new exit-contract test
correctly failed against the pristine baseline.

---

## 4. Open work packages

| Package | Purpose |
|---|---|
| WZ-RELEASE-13G | governance decisions, severity reconciliation, operational architecture, independent-review preparation |

---

## 5. The controlling facts

Stated plainly because they determine everything else.

### 5.1 There is no usable database on the development host

No MySQL or MariaDB server binary, service, container runtime or listener exists on the host used for
this work. The application's PDO client driver is present; there is nothing to connect to.

**This blocks**, without further owner decision: the positive migration-allowlist test, execution of
the migration connection-proof, the `MigratorRetryRegression` suite (which *is* in the required test
manifest), the aggregate test runner, backup rehearsal and rollback rehearsal.

### 5.2 Backup and rollback capability does not exist

There is no backup capability of any kind — no `mysqldump` invocation, no backup script, no restore
path anywhere in the codebase. `MigrationInterface` exposes **only `up()`**; there is no `down()` and
no schema rollback.

The repository documents rollback as "return to a previously verified Git commit" and explicitly
states that application rollback must not automatically reverse database changes.

**No restoration has ever been demonstrated. Backup and rollback readiness must not be claimed.**

### 5.3 Nine health controls: none implemented

| Control | Status |
|---|---|
| Health endpoint | missing |
| Release identifier | missing |
| Application error monitoring | **partial** (error capture exists; redaction, rotation, retention and alerting do not) |
| Database connectivity monitoring | missing |
| Deployment lock | missing |
| Maintenance mode | missing |
| Backup verification | missing |
| Rollback readiness | documentation only |
| Post-deployment smoke tests | missing |

Two of these — backup verification and rollback readiness — are **unconditional blockers** under the
project's own release-gate rules and cannot be waived by a conditional pass.

### 5.4 Independent assurance has not been achieved

All reviews to date were performed by coordinated agents in the same execution context. **That is not
independent external assurance, and it is not counted as such.** A human independent reviewer is
required and has not been appointed. This blocks every production release gate.

### 5.5 R-01 and R-05

Both remain **open** in the audit register. Their closure depends on the database and infrastructure
above.

### 5.6 No operational/admin surface exists

`routes/admin.php` is an empty, unloaded placeholder. There is no administrative controller, view or
route, and the two authorisation primitives that exist gate no routes. Feedback review, bug triage and
moderation therefore have nowhere to execute.

### 5.7 User feedback: designed, not built

The user-feedback system is **architecturally designed and not implemented**. No feedback collection,
storage, moderation or triage capability exists. Nothing collects user data.

---

## 6. Test evidence — what actually ran

| Suite | Result |
|---|---|
| ReleaseRunnerContractRegression | 12 pass |
| MigrationTargetSafetyRegression | 22 pass |
| MigrationDdlAuditRegression | 15 pass |
| HarnessExitCodeContractRegression | 21 pass |

**Total: 70 assertions, all pass, exit 0.**

**What has not been run:** the aggregate suite `scripts/test/run.sh`. It has never been executed in
this programme. This matters: two of the four green suites above are **not** currently admitted to the
aggregate manifest, so they are not required tests, and the manifest contains one suite
(`MigratorRetryRegression`) that cannot run on this host.

The release gate `scripts/release/check.sh` requires a clean working tree and has never been evaluated
against the remediation, which remains uncommitted.

---

## 7. Repository topology — please read before branching

| Branch | Files | Notes |
|---|---|---|
| `main` (this branch) | 287 | the published snapshot |
| `feature/phase3d-rbac-resource-enforcement` | 630 | current application work, **not published** |

`main` contains **no `tests/`, no `scripts/` and no `.github/`**. All testing, CI and release-gate
work exists only on unpublished local branches. **Contributors should not assume `main` reflects the
project's real state.**

`vendor/` is tracked in git despite `.gitignore` listing `/vendor/` — ignore rules do not affect
files already tracked. This is a known hygiene issue.

---

## 8. Deployment readiness

Deployment is **manual**. There is no CI/CD system. The live application tree is the repository root
on Hostinger, with `public_html/` as the document root. Releases are tied to exact Git commits.

**Outstanding deployment requirements:** backup and restore capability, rollback or an approved
recovery strategy, a deployment lock, post-deployment smoke tests, production configuration
verification, monitoring and incident response, a rehearsed rollback, and explicit production release
approval.

**No deployment has been triggered by any status or documentation work.**

---

## 9. Owner decisions awaiting resolution

| Decision | Status |
|---|---|
| D-13 remediation option (seven options) | awaiting selection |
| AP-01 disposition | awaiting decision |
| Disposable database and least-privilege test credential | awaiting approval — infrastructure |
| Independent assurance appointment | **not appointed; every field unfilled** |
| Human independent assurance reviewer | **not appointed** |
| CI correction (database naming and `WZ_ENVIRONMENT=test`) | approved in principle, not applied |
| Comment-creation authorisation policy | awaiting decision |
| Feedback retention and deletion policy | awaiting decision — **gates all feedback collection** |
| Privacy/legal review of feedback collection | **not performed — a precondition to inviting any user** |
| Two severity disputes on findings R13D-07 and R13D-12 | awaiting ruling |

---

## 10. Next authorised actions

1. Owner decisions on the open items in §9.
2. Approval of a disposable database for test and rehearsal use.
3. Appointment of independent reviewers.
4. Engineering work on the four health controls that need no database.
5. Publication of a maintained branch so that CI and a rollback target exist.

**Anything beyond that requires separate approval.**

---

## 11. Where the authoritative evidence lives

The detailed audit corpus — findings, severities, remediation records and evidence — is held in the
project's **private** audit repository. It is deliberately not published here: it contains internal
security findings and operational detail that should not be in a public repository.

This document therefore reports **status**, not vulnerability detail.

---

## 12. Summary

| | |
|---|---|
| Release classification | **STAGING ONLY** |
| Phase 1 | **OPEN** |
| 13F | complete (code uncommitted) |
| 13G | analysis and architecture; no implementation |
| Health controls implemented | 0 of 9 |
| R-01 / R-05 | open / 0 of 12 closed |
| Backup capability | none |
| Rollback capability | documentation only |
| Database on host | none |
| Independent assurance | not achieved |
| User feedback system | designed, not built |
| User data collected | none |
| Production deployments | none |