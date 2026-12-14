# WriteZone Project Continuity Record

**Canonical continuity record.** A new session must be able to resume from this file and the
repository alone, without any chat history. It is updated at every stable-stage commit.
`board/WRITEZONE-SSH-PROJECT.md` is a disposable working artefact and is **not** the source of truth.

`as_of`: 2026-12-14 · `latest verified commit`: `ab200b1` (branch `feature/wz38-knowledge-network`) ·
`main`: `893250f`

---

## Session start — do these seven things in order

1. Read this document.
2. Read `docs/ARCHITECTURE_AUTHORITY.md` (the architecture authority).
3. Read `docs/Roadmap/README.md` (WZ-MASTER-ROADMAP-2027.2, the governing planning reference).
4. Read `docs/A-Z-COMPLETENESS-REGISTER.md` (the 26-domain completeness control).
5. Verify Git state: branch, HEAD, clean tree, `main` HEAD, open PRs, PR dependency order.
6. Verify CI state through the GitHub API — never from a report summary.
7. Resume the exact next task in section K below.

---

## A. Project identity

- **Product:** WriteZone — a Knowledge Network platform: publishing, communities, discussions, Q&A,
  knowledge graph, search, and a creator workspace. Content-first editorial and technology-oriented
  design; it is not a generic social network.
- **Architecture:** PHP 8.2.x custom MVC, MariaDB, Composer, Tailwind CSS, Alpine.js, existing
  services/models, Python intelligence service boundary where approved. Do not replace the framework
  or rewrite the application.
- **Current programme:** WZ-39 — Master Gap Audit, A–Z Product Expansion and Development Continuity.
  WZ-38 is the implementation cycle being completed; WZ-39 does not replace it.
- **Release boundary:** STAGING ONLY | PHASE 1 OPEN | PUBLIC BETA NO-GO | PRODUCTION NOT AUTHORISED.

## B. Governing documents (exact paths)

| Document | Path |
|---|---|
| Architecture authority | `docs/ARCHITECTURE_AUTHORITY.md` |
| Master roadmap | `docs/Roadmap/README.md` (+ `docs/Roadmap/02-WORK-PACKAGE-REGISTER.md`) |
| Roadmap index | `docs/ROADMAP.md` (0 bytes — an index, never a competing master) |
| A–Z register | `docs/A-Z-COMPLETENESS-REGISTER.md` |
| Gap audit | `docs/WZ-39-MASTER-GAP-AUDIT.md` |
| Task register / WZ-38 execution | `D:\WriteZone-Audit\WZ-38\` (audit history, preserved) |
| Security governance | `docs/Security/` |
| Testing instructions | `scripts/test/run.sh`, `tests/` |

## C. Verified repository state

- **Feature branch:** `feature/wz38-knowledge-network` @ `ab200b1`, clean tree, no untracked files.
- **Parent:** `feature/wz37-knowledge-network` @ `9f43e548`. PR #8 head is an ancestor.
- **Main:** `893250f`, unchanged through all WZ-24..WZ-38 cycles.
- **Open PRs (0 reviews on every one):** #2 → #3 → #8, and #5/#6 → #7. The WZ-38 branch has no PR
  yet; its first PR must target `feature/wz34-vertical-slice` (PR #7's base) or continue the chain
  by stacking on PR #8's base per the merge-order rule #5 → #7 → #8 → main.
- **Merge order is load-bearing:** never rebase or force-push to preserve it.

## D. Programme checkpoint

- **Latest completed cycle:** WZ-38 Stages 1–6 delivered and CI-verified (see register).
- **Current cycle:** WZ-39 Stage 0 audit complete and persisted.
- **WZ-38 remaining stages:** S7 reporting/moderation, S8 Creator OS extension, S9 frontend
  integration, S10 performance/security, S11 integrated journeys.
- **Blocked:** independent review (see section G).

## E. Implementation inventory

Delivered and CI-verified: domain events + event store, notifications, reactions, timelines,
knowledge graph, unified search, communities, discussions, Q&A, publishing workflow, RBAC.
Partially delivered: profiles, Creator OS, trust/moderation, analytics, APIs, multilingual.
Missing: feature control system (being built in WZ-39), reporting/moderation, topic taxonomy,
personal library collections, reputation, analytics, public API, webhooks, mobile foundations.
Migrations: 11 active. Services: 18. Controllers: 13. Models: 8. Tests: 44 suites. Routes: 34.

## F. Test environment

- **PHP:** Windows 8.2.35 (`C:\Users\DELL\AppData\Local\Programs\PHP\php`), WSL 8.3.6. CI uses 8.2.36.
- **Databases:** MariaDB 10.11.14 on `127.0.0.1:3306`; MySQL 8.0.46 in CI. `wz_test_phase3` is the
  local test DB. **Five non-system databases exist and all must be preserved.**
- **Commands:** aggregate `bash scripts/test/run.sh` from Git Bash (`C:\Program Files\Git\bin\bash.exe`);
  migrations `WZ_ENVIRONMENT=test php migrate.php migrate`; single suite `php tests/<Name>.php`.
- **Clean-database runner:** `scripts/test/run-isolated.sh` creates `wz_test_<runid>` per run, migrates
  fresh, runs the aggregate, and drops only the database it created and verified it owns.
- **Last verified results:** 45 suites, 0 failures, on both PHP 8.2.35 and 8.3.6; CI #62 success.
- Never record secrets. Never write a config file with `Set-Content -NoNewline` (it destroyed `.env`
  in EB-13).

## G. Security and defects

| Finding | Severity | Status | Closure authority |
|---|---|---|---|
| R13D-07 credential containment | HIGH — OPEN | owner exposure-window review outstanding; CI green is not closure | Owner only |
| WZ-38 S4 `Writ::feed()` no visibility filter | Critical functionality | FIXED at `d877612`, CI #60 | closed with evidence |
| WZ-38 S4 `Hashtag::findWrits()` no visibility filter | Critical functionality | FIXED at `d877612` | closed with evidence |
| WZ-38 S5 dual symmetric-edge normalisation | Test/operational | FIXED at `ab200b1`, CI #62 | closed with evidence |
| Independent review absent on PRs #2,#3,#5,#6,#7,#8 | Governance | OPEN — reviewer not a collaborator, 3× HTTP 422 | Owner decision |

## H. A–Z status

See `docs/A-Z-COMPLETENESS-REGISTER.md` — 26 domains, `as_of 2026-12-14`. **0 COMPLETE, 0 ACCEPTED,
0 REVIEWED.** Six domains CI VERIFIED (F, I, J, K, N and the knowledge/social surfaces).

## I. Task execution

- WZ-38 S1–S6 complete and CI-verified.
- WZ-39 Stage 0 (audit, A–Z register, continuity record) complete at the commit that adds this file.
- WZ-39 Stage 1 (clean-database test runner) and Stage 2 (feature control system) next.
- 100 registered ADP roles and 16 departments are authoritative; role allocation ≠ launched workers.
  **0 workers launched.** EDEA concurrency cap remains 2.

## J. Decisions

- **Approved:** local MariaDB on 3306; disposable credential rotation; `r13f-remediation` closed as
  unrecoverable; local green tests never compensate for failed CI; stable-stage commits mandatory.
- **Rejected:** manufacturing tasks to hit a target count; reporting local tests as CI success;
  treating documentation as functionality.
- **Pending owner decisions:** R13D-07 exposure-window review; reviewer access; monetisation and
  external publishing scope; mobile framework selection (evidence-based only).

## K. Exact next action

**Current priority: WZ-39 Stage 1 — reproducible clean-database testing** (the directive's mandatory
remediation, and the direct cause of two masked defects).

1. Add `tests/support/IsolatedTestDatabase.php`: create `wz_test_<runid>`, verify ownership by name
   pattern and by the creation record, run migrations, expose connection overrides.
2. Add `scripts/test/run-isolated.sh`: provision, migrate, run the aggregate, drop only the owned
   database; preserve the other five.
3. Add `tests/IsolatedTestDatabaseRegression.php` proving: fresh database, run-id uniqueness,
   ownership refusal for an unknown database, no drop of an unowned database, and a pass from a
   clean state.
4. Verify on Windows PHP 8.2.35 and WSL PHP 8.3.6, commit, push, verify CI.

**Stop conditions:** any suite that passes only with accumulated history; any attempt to drop a
database that does not match `wz_test_<runid>`; any CI failure that is not root-caused with evidence.

**Then:** WZ-39 Stage 2 feature control system → WZ-38 Stage 7 reporting/moderation → Stage 9
frontend → Stage 10 performance/security → Stage 11 journeys.

## L. Prohibited

No production deployment, public beta, production DB modification, destructive operations against
unidentified databases, force-push, history rewrite, branch-protection bypass, unapproved spend,
credential disclosure, privilege escalation, self-approval, fabricated reviews or test results,
bypassing failed tests, unapproved architecture changes, unapproved external publishing or
monetisation integrations.