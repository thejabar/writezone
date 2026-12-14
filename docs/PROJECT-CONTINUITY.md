# WriteZone Project Continuity Record

**Canonical continuity record.** A new session must be able to resume from this file and the
repository alone, without any chat history. It is updated at every stable-stage commit.
`board/WRITEZONE-SSH-PROJECT.md` is a disposable working artefact and is **not** the source of truth.

`as_of`: 2026-12-14 · `latest verified commit`: `0cf372a` (branch `feature/wz38-knowledge-network`) ·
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
- **Databases:** MariaDB 10.11.14 on `127.0.0.1:3306`; MySQL 8.0.46 in CI.
- **Commands:**
  - aggregate: `bash scripts/test/run.sh` from Git Bash (`C:\Program Files\Git\bin\bash.exe`)
  - **isolated aggregate: `bash scripts/test/run-isolated.sh`** (fresh `wz_test_r<runid>` per run,
    migrations from scratch, proven-ownership cleanup). Use this one; it is the reliable runner.
  - migrations: `WZ_ENVIRONMENT=test php migrate.php migrate`
  - single suite: `php tests/<Name>.php`
- **Never** write a config file with PowerShell `Set-Content -NoNewline` (it destroyed `.env`, EB-13).
- **Last verified results:** isolated aggregate **46 suites, 0 failures** from a clean database;
  ordinary aggregate also 46/46; both green on Windows PHP 8.2.35 and WSL PHP 8.3.6.
- **Cleanup rules:** a database is dropped only when a marker inside it proves this run owns it, or
  when it holds zero tables. `wz_test_phase3`, `wz_test_ci`, `wz_test_restore`, `wz_test_restored` and
  `test` are never touched.

## G. Security and defects

| Finding | Severity | Status | Closure authority |
|---|---|---|---|
| R13D-07 credential containment | HIGH — OPEN | owner exposure-window review outstanding; CI green is not closure | Owner only |
| WZ-38 S4 `Writ::feed()` no visibility filter | Critical functionality | FIXED at `d877612`, CI #60 | closed with evidence |
| WZ-38 S4 `Hashtag::findWrits()` no visibility filter | Critical functionality | FIXED at `d877612` | closed with evidence |
| WZ-38 S5 dual symmetric-edge normalisation | Test/operational | FIXED at `ab200b1`, CI #62 | closed with evidence |
| WZ-39 S4 restriction recorded but never applied at a read surface | Critical functionality | FIXED at 4ed1a43 — enforced in unified search, both timelines, profile, hashtag and legacy search | closed with evidence |
| WZ-39 S2 `config/database.php` read `$_ENV` only | Environment | FIXED at `52fca22` — getenv() is read as well | closed with evidence |
| `wz_test_rmigprobe2` — schema, no marker, no ledger record | Data safety | **LEFT IN PLACE deliberately**; an operator must inspect it before any drop | Operator |
| Independent review absent on PRs #2,#3,#5,#6,#7,#8 | Governance | OPEN — reviewer not a collaborator, 3× HTTP 422 | Owner decision |

## H. A–Z status

See `docs/A-Z-COMPLETENESS-REGISTER.md` — 26 domains, `as_of 2026-12-14`. **0 COMPLETE, 0 ACCEPTED,
0 REVIEWED.** Six domains CI VERIFIED (F, I, J, K, N and the knowledge/social surfaces).

## I. Task execution

- **WZ-38 S1–S7** complete and CI-verified: domain events, notifications, reactions, timelines,
  knowledge graph, unified search, reporting and moderation.
- WZ-39 Stage 0 — audit, A–Z register, continuity record: `04f84e5`.
- WZ-39 Stage 1 — reproducible clean-database testing: `12bf76a`.
- WZ-39 Stage 2 — Module and Feature Control System: `5fcdced`.
- WZ-38 Stage 7 / WZ-39 Stage 3 — reporting and moderation: 3300401.
- WZ-38 Stage 11 / WZ-39 Stage 4 — integrated journeys, plus the restriction-enforcement fix
  they exposed: 4ed1a43.
- **Next: WZ-38 Stage 9 frontend integration** (notification centre, reaction counts, timelines, knowledge-graph navigation, moderation interfaces), then Stage 10 performance and security.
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

**Current priority: WZ-38 Stage 11 - integrated journeys.**
The delivered capabilities have never been exercised end to end as one user story, which is the only
way to prove they compose rather than merely coexist.

1. Add `tests/IntegratedJourneysRegression.php` covering, in one session each:
   publish -> react -> knowledge-graph edge -> the writ appears in the following timeline and in
   unified search -> report -> moderate restrict -> the content leaves search and the timeline and
   the owner receives the moderation event -> restore.
2. Include the restricted-content and private-community scenarios: a restricted writ must not be
   returned by search, the following timeline, the profile timeline or the hashtag surface; a private
   discussion must not be returned to a non-member.
3. Assert against the real services and the real database, as every other suite does.
4. Verify with `bash scripts/test/run-isolated.sh` on Windows PHP 8.2.35 and WSL PHP 8.3.6, commit,
   push, verify CI, then update this record.

**Restricted content must be filtered at every read surface.** If a journey finds a leak, fix the
read surface and add the negative assertion; do not filter in the view.

**Then:** WZ-38 Stage 9 frontend integration (notification centre, reaction counts, timelines,
knowledge-graph navigation, moderation interfaces) -> Stage 10 performance and security profiling ->
the remaining A-Z modules in dependency order (topic taxonomy, personal library, trust and
recognition, analytics, APIs).

**Stop conditions:** any switch that bypasses authentication, authorisation or privacy checks; any
fabricated review or test result; any CI failure that is not root-caused with evidence; any attempt
to mark an A-Z domain COMPLETE without its acceptance evidence.
**Current priority: WZ-38 Stage 11 - integrated journeys.**
The delivered capabilities have never been exercised end to end as one user story, which is the only
way to prove they compose rather than merely coexist.

1. Add `tests/IntegratedJourneysRegression.php` covering, in one session each:
   publish -> react -> knowledge-graph edge -> the writ appears in the following timeline and in
   unified search -> report -> moderate restrict -> the content leaves search and the timeline and
   the owner receives the moderation event -> restore.
2. Include the restricted-content and private-community scenarios: a restricted writ must not be
   returned by search, the following timeline, the profile timeline or the hashtag surface; a private
   discussion must not be returned to a non-member.
3. Assert against the real services and the real database, as every other suite does.
4. Verify with `bash scripts/test/run-isolated.sh` on Windows PHP 8.2.35 and WSL PHP 8.3.6, commit,
   push, verify CI, then update this record.

**Restricted content must be filtered at every read surface.** If a journey finds a leak, fix the
read surface and add the negative assertion; do not filter in the view.

**Then:** WZ-38 Stage 9 frontend integration (notification centre, reaction counts, timelines,
knowledge-graph navigation, moderation interfaces) -> Stage 10 performance and security profiling ->
the remaining A-Z modules in dependency order (topic taxonomy, personal library, trust and
recognition, analytics, APIs).

**Stop conditions:** any switch that bypasses authentication, authorisation or privacy checks; any
fabricated review or test result; any CI failure that is not root-caused with evidence; any attempt
to mark an A-Z domain COMPLETE without its acceptance evidence.
## L. Prohibited

No production deployment, public beta, production DB modification, destructive operations against
unidentified databases, force-push, history rewrite, branch-protection bypass, unapproved spend,
credential disclosure, privilege escalation, self-approval, fabricated reviews or test results,
bypassing failed tests, unapproved architecture changes, unapproved external publishing or
monetisation integrations.
