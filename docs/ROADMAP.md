# WriteZone Master Roadmap

**Status:** Governing strategic roadmap index. **This document is an index, not an authority grant.**
**Authority:** The canonical delivery-programme baseline is
[`docs/Roadmap/README.md`](Roadmap/README.md) (**WZ-MASTER-ROADMAP-2027.2**). Where this file and that
document could ever differ, **`docs/Roadmap/README.md` governs**.
**Last updated:** 2026-12-06, by the WZ-MASTER-ROADMAP-2027 execution wave.

---

## Why this file exists

Until 2026-12-06 this file was an empty 0-byte placeholder. Its purpose is to be the
single entry point a reader finds first, and to route them to the authoritative documents
without duplicating them. **It deliberately contains no roadmap content of its own** —
a competing roadmap is the failure mode this file is designed to avoid.

The board CTO roadmap (`board/CTO-roadmap.md`) and the Book-VI product roadmap
(`docs/Book-VI-Product/Product-Roadmap.md`) are strategic narratives. They already carry
notices pointing here. They are not delivery plans and remain unchanged.

---

## Governing release sequence

Seven decisions, approved and preserved verbatim from the owner:

1. Complete the approved website development before public beta.
2. Develop the corporate backend alongside the public platform.
3. Develop Android and iOS applications after the core backend and APIs stabilise.
4. Conduct a comprehensive technical, security, functional and operational audit before beta.
5. Release a controlled public beta and collect structured feedback.
6. Resolve beta findings and conduct a final production audit.
7. Launch the website and mobile applications publicly only after the required release approvals.

**No beta, launch, production access, or deployment is authorised by this roadmap.**

---

## Delivery tracks

| Track | Sequence rule | Gate |
|---|---|---|
| **Public website** | Complete before public beta | Gate 2 |
| **Corporate backend** | Develop alongside the public platform | Gate 2 / Gate 3 per inventory |
| **Android / iOS** | Start **only** after the core backend and shared API contracts are stable | Gate 3 |
| **Comprehensive audit** | Before beta | Gate 2 |
| **Controlled public beta** | After audit clearance and explicit owner approval | owner approval |
| **Final production audit and launch** | After beta findings are closed | owner approval |

Mobile implementation must not start ahead of the agreed backend/API stabilisation
milestone. Technology assessment may happen earlier; implementation may not.

---

## Authoritative document set

| Document | Covers |
|---|---|
| [`Roadmap/README.md`](Roadmap/README.md) | **The governing baseline.** Release sequence, three release scopes, status vocabulary, evidence limits |
| [`Roadmap/02-WORK-PACKAGE-REGISTER.md`](Roadmap/02-WORK-PACKAGE-REGISTER.md) | The one work-package register and status vocabulary |
| [`Roadmap/03-DEPENDENCIES-AND-SEQUENCING.md`](Roadmap/03-DEPENDENCIES-AND-SEQUENCING.md) | Dependencies and safe parallelism |
| [`Roadmap/04-PROVISIONAL-SCHEDULE.md`](Roadmap/04-PROVISIONAL-SCHEDULE.md) | Provisional windows (not a forecast) |
| [`Roadmap/05-PRODUCT-ACCEPTANCE.md`](Roadmap/05-PRODUCT-ACCEPTANCE.md) | Acceptance framework |
| [`Roadmap/07-AUDIT-AND-RELEASE-GATES.md`](Roadmap/07-AUDIT-AND-RELEASE-GATES.md) | Audit and release gates |
| [`Roadmap/08-BETA-AND-LAUNCH-GOVERNANCE.md`](Roadmap/08-BETA-AND-LAUNCH-GOVERNANCE.md) | Beta entry, conduct, exit, incident, rollback, approval |
| [`Roadmap/09-RISKS-DECISIONS-AND-CHANGE-CONTROL.md`](Roadmap/09-RISKS-DECISIONS-AND-CHANGE-CONTROL.md) | RAID register and change control |
| [`Engineering/WZ-IMPLEMENTATION-DELIVERY-SCHEDULE-2027.md`](Engineering/WZ-IMPLEMENTATION-DELIVERY-SCHEDULE-2027.md) | Risk-adjusted schedule supplement |

---

## WP1.5.2.1 — retained in sequence

**`WP1.5.2.1` is not skipped, replaced, renumbered or redefined by this roadmap.**

Its accepted design baseline is maintained as **`WZP-CORP-00` (WZ-CORP logical/physical design baseline)**
in the work-package register, under the *Corporate architecture and backend* section. Its original
acceptance criteria, dependency position and status are preserved there and are **not** restated or
restated differently here. Status for that package is read from the register, never from this file.

---

## Verification state at 2026-12-06

Read this before trusting any status in this repository.

| Item | State |
|---|---|
| Published `main` | `893250fe856c5f9144a26aa617c365ebd0323a18` |
| Current work branch (WS-A) | `feature/phase3d-rbac-resource-enforcement` @ `e8179d3` |
| Recovery reference | `archive/rollback-f87f59ac` @ `4781a6c` |
| Migration target guard | **restored on `remediation/wz-14b-restore-safety-controls`, NOT on `main`** |
| Aggregate regression suite | passes 29/0/0 — **MariaDB 10.11.14 only**, not the MySQL 8.0.46 CI pins |
| Backup and restoration | implemented and demonstrated — **MariaDB only, unmerged** |
| DB backup/restoration, migration recovery, operator surface, health controls | not implemented |
| Independent security assurance | **NOT ACHIEVED** |
| Release classification | **STAGING ONLY** |
| Phase 1 | **OPEN** |

**A roadmap label is not proof of implementation.** Status values are `PASS`, `FAIL`, `BLOCKED`,
`NOT ATTEMPTED`, `NOT APPLICABLE` — read from the register and the audit evidence, not inferred from a
document.