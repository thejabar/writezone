# WriteZone Project Continuity Record

**Canonical continuity record.** A new session must be able to resume from this file and the
repository alone, without any chat history. It is updated at every stable-stage commit.
`board/WRITEZONE-SSH-PROJECT.md` is a disposable working artefact and is **not** the source of truth.

`as_of`: 2026-12-16 · `latest verified commit`: `917c6fd` (branch `feature/wz38-knowledge-network`) ·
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

  knowledge graph, unified search, reporting and moderation.
- WZ-39 Stage 0 - audit, A-Z register, continuity record: `04f84e5`.
- WZ-39 Stage 1 - reproducible clean-database testing: `12bf76a`.
- WZ-39 Stage 2 - Module and Feature Control System: `5fcdced`.
- WZ-38 Stage 7 / WZ-39 Stage 3 - reporting and moderation: `3300401`.
- WZ-38 Stage 11 / WZ-39 Stage 4 - integrated journeys, plus the restriction-enforcement fix
  they exposed: `4ed1a43`.
- WZ-40 S1-S5 - notification centre + event dispatcher, timelines/reactions/unfollow/reporting
  interfaces, end-to-end journeys, measured performance baseline, continuity: `0070963`,
  `cbe674f`, `fd890a6`, `0cf372a`, `219335f`.
- WZ-41 S1 - community governance completion, community/discussion/Q&A interfaces: `da5d907`.
- WZ-41 S2 - accessibility assurance and the three defects it closed: `1070a02`.
- WZ-41 continuation S1 - feature-switch interface integration and the read-surface control:
  `0b5aa9d`.
- WZ-41 continuation S2 - HTTP journeys, performance comparison, the namespace control:
  `ce3240a`.
- WZ-41 continuation S3 - case-sensitive path fix CI caught: `89b9553`.
- WZ-41 continuation S4 - continuity record made current, and a reporting error recorded:
  `5f70007`.
- WZ-41 continuation S5 - knowledge-graph navigation as a read surface: `b6af678`.
- WZ-AZ-01 - manifest reconciliation + TestManifestCoverageRegression control: `e90413d`.
- WZ-AZ-02 - two read-surface restriction leaks closed (QaService::unanswered,
  UnifiedSearchService::hashtags), asserted by R19/R20: `886c026`.
- WZ-AZ-03 - T-08: A-Z register summary reconciled with its table
  (CI VERIFIED 6, PARTIAL 16, NOT STARTED 3, BLOCKED 1) and pinned by
  AZRegisterReconciliationRegression: `dc0c651`.
- WZ-AZ-04 - T-03/T-04: reactions/notifications and the ungated write
  paths gated at the controllers; 64 real-HTTP assertions incl. the
  state-unchanged proof; leave stays ungated (trap principle): `3b49de5`.
- WZ-AZ-05 - T-02: legacy hashtag search and bookmark list filtered at
  the query; R21/R22 assert both. Both surfaces had been unregistered,
  which is why they leaked; now inventory surfaces 31/32: `fb8d5df`.
- WZ-AZ-06 - T-01: the authoritative writ access policy (Writ::viewable*) -
  owner any state, published public/unlisted open to all, restricted hidden
  from everyone including the author; six surfaces routed through it; R23-R28;
  HIGH writ-detail finding closed on CI-verified evidence: `eb89208`.
- WZ-AZ-07 - WP-C: the 21-switch reconciliation register
  (docs/engineering/FEATURE-SWITCH-RECONCILIATION.md: 15 enforced, 1 gap remediated,
  6 registered-no-interface, 0 fail), the derive-gate remediation + K19, route-level
  proof for every enforced switch (E26-E32, suite 74/74), the EX3 harness diagnosis
  (pipe exhaustion - not an application defect; no retry used), and the phpdotenv
  security bump clearing CI #97: `7d87917`, `ae8f045`, `feb5d3c` (CI #99),
  `6c62eb3` (CI #100).
- WZ-AZ-08 - T-16: the dangling QA edit routes implemented (decision D-003),
  the router fails closed on a missing handler with an internal diagnostic log,
  and the owner decisions recorded in docs/DECISIONS.md (D-001: fourteen
  dimensions are the standard; D-002: unlisted = link-accessible, listed nowhere;
  D-003: implement the QA routes). QaEngine 17/17, QaEditRoute 12/12,
  RouterFailClosed 7/7, enforcement 80/80, aggregate 65 suites 0 fail: `75431a4`
  (CI #102).
- WZ-AZ-09 - WP-D: the consolidated route inventory
  (docs/engineering/ROUTE-INVENTORY.md: 79 routes, ten findings - no danglers,
  no duplicates, no unprotected writes; intelligence.enabled recorded as a
  capability-level finding with deferred remediation and reason) and the master
  implementation register (docs/engineering/MASTER-IMPLEMENTATION-REGISTER.md:
  T-01..T-16 traceability; nothing REVIEWED or ACCEPTED without an independent
  reviewer); the D-003 guardrail addendum (moderator restore and author editing
  stay separate operations). `921faae` + casing fix `63241f7` (CI #105; #104 was
  cancelled by concurrency supersession, not a failure). Aggregate 65 suites,
  0 failures.
- WZ-AZ-10 - T-15: the WSL claim formally withdrawn (decision D-004,
  docs/DECISIONS.md) - the acceptance criterion's own withdrawal clause; Git Bash
  + CI are the recorded verified paths; the 12-suite WSL failure set is recorded
  with its environmental root cause so it is never mistaken for a code regression;
  the shell-agnostic fix is preserved as an optional improvement. Registers
  reconciled (implementation register T-15 line RESOLVED). `3746476` (CI #107).
- WZ-AZ-11 - R-19: the docs-tree case split is permanently reconciled at the
  git index - canonical lowercase docs/engineering/ (59 per-operation-verified
  renames, 2 identical empty duplicates deduplicated, 18 references updated,
  2 descriptive records preserved verbatim); RepositoryCaseIntegrityRegression
  (C1-C6) added and running in CI; aggregate 66 suites, 0 failures; fresh-checkout
  verification from origin on case-sensitive WSL ext4: 7/7. `7e7e35c` (CI #109).
- WZ-AZ-12 - R-20: vendor untracked under decision D-005 (owner-approved
  Composer-managed policy). Reproducibility proven FIRST on a clean clone
  (validate --check-lock; from-scratch locked install; the regeneration exposed 7
  already-stale tracked generator files; aggregate 66/0; composer audit clean),
  then 95 index entries removed with the local copy preserved; /vendor/ retained;
  fresh checkout from origin verified post-commit (0 tracked vendor, composer
  recreates, aggregate 66/0); CI #111 green. Windows PHP zip extension enabled as an
  installation-process correction (recorded). `ac4ee81` (CI #111).
- WZ-AZ-13 - the complete 26-domain gap assessment: every domain re-assessed
  against source at the WZ-AZ-13 baseline; one movement (V Multilingual NOT
  STARTED -> MINIMAL on the A2.5/A2.6/A2.7 CI-green foundation); corrections
  recorded (C three divergent write paths confirmed; E community timeline renders
  an empty list; L version-history backend is test-only; M 13 zero-byte stubs;
  R dashboard exists as a stub; W queue-config evidence was an empty file); new
  debt R-21 (stale live-schema.sql) and R-22 (140 zero-byte tracked files
  repo-wide); dependency map, journey audit and the WP-01..WP-19 backlog delivered.
  First WZ-AZ-14 package: WP-01 (publishing-pipeline reconciliation, T-05).
  `a10bc03` (CI #113).
- WZ-AZ-14 - WP-01: the publishing pipeline is reconciled (T-05, decision
  D-006 approved): WritWorkflow is the single authoritative path; WritPublisher
  is a compatibility facade (legacy contract + mention notification preserved);
  every live web edit records an immutable version transactionally - rollback
  under a failed version record asserted by fault injection;
  PublishingPipelineRegression 39/39; existing publishing suites green on the
  new implementation; aggregate 67 suites, 0 failures. `ae2e020` (CI #115).
- WZ-AZ-15 - WP-02: the durable event-bus bridge (T-07, decision D-007).
  The 936 historical events were inventoried read-only first (preserved, not
  replayed); WritWorkflow now emits writ.published/writ.updated/writ.archived
  durably INSIDE the WP-01 transactions; the consumer side gained an atomic
  claim, bounded explicit retry, stale-claim recovery and payload-free stats;
  EventBridgeRegression 33/33; compatibility suites green (EventArchitecture
  11/11 incl. pinned semantics); aggregate 68 suites, 0 failures. The DDL
  auditor caught the migration's first form (uncorrelatable guards); it was
  rewritten in the auditable columnExists/indexExists form and the pins updated
  per the suite's own precedent - recorded in the stage report.
  `4840827` (CI #117).
- WZ-AZ-16 - WP-03: the unified search migration (T-06). UnifiedSearchService
  is the authoritative search service over 7 domains, viewer-aware at query
  level; the live /search route delegates to it; the legacy 3-domain
  SearchService is retired (deleted; its only production caller migrated; four
  journey suites migrated); optional type filter (whitelist, narrows only);
  deterministic ordering; SearchMigrationRegression 27/27; aggregate 69 suites,
  0 failures. No search index introduced (direct queries retained; the WP-02
  event contracts are the future mechanism); historical 936 events untouched.
  `e06c330` (CI #119).
- WZ-AZ-17 - WP-04: the community timeline renders actual authorised
  content. The empty items collection is replaced by the community's
  discussions and questions under the authoritative visibility rules
  (public / community-visible to active members / author-only), query-level
  authorisation with restriction filters, composite cursor pagination,
  deterministic ordering; membership never widens writ visibility (the query
  has no writ source at all); CommunityTimelineRegression 36/36; nine
  adjacent suites green; read surface 34 registered; aggregate 70 suites,
  0 failures. `2deb497` (CI #121).
- WZ-AZ-18 - WP-05: the durable event reader. Explicit event-to-consumer
  mapping pinned against the vocabulary in both directions; payload contract
  validation before any consumer runs; notification creation gated by
  notifications.enabled (the recorded open finding closed); read-only
  operational status CLI; EventReaderRegression 33/33; ten adjacent suites
  green; historical events preserved, no replay mechanism; aggregate 71
  suites, 0 failures. `a2a0b9b` (CI #123).
- WZ-AZ-19 - the full 26-domain reconciliation + WP-06 journey integration.
  PART 2: the mandatory reconciliation (WZ-AZ-19-FULL-26-DOMAIN-
  RECONCILIATION.md): statuses hold (0 COMPLETE / 0 REVIEWED / 0 ACCEPTED);
  15 requirement clusters the WP-06..WP-12 plan does not number identified,
  account lifecycle (A) highest-priority; dependency-ordered backlog + critical
  path recorded. PART 3 (WP-06): eight journey seams fixed - post-auth
  landing (was the admin-gated dashboard stub), question/discussion report
  forms, notification destinations, six dead-end routes, moderation-queue
  content links, mention-rendering consistency, bounded home feed, create-page
  double document; JourneyIntegrationRegression 45/45; the F4 pin caught and
  reverted a moderation-destination overreach (restricted subjects stay
  unlinkable by design); aggregate 72 suites, 0 failures. `0727653` (CI #125).
- WZ-AZ-20 - WP-13 account lifecycle foundation (A).
  The recorded WP-13 scope delivered: explicit lifecycle state + audited
  one-way closure with content preservation (D-008; hard deletion deferred
  pending confirmed retention/legal requirements); expiring single-use hashed
  password recovery with an enumeration-identical response and a dedicated
  rate-limit profile; credentials-epoch session invalidation (value comparison
  - the suite caught a PHP/MySQL clock disagreement in the first wall-clock
  design); lifecycle audit; AuthMiddleware enforces closed accounts and stale
  epochs at the single chokepoint; layout error-flash rendering fixed
  (pre-existing: error flashes were stored, never shown); admin-wiring deferred
  to WP-10 (D-009). AccountLifecycleRegression 35/35; the first aggregate run
  (7c17d7ce6dad, 71/2) caught two real defects, both fixed without weakening
  anything (epoch stamp moved out of the DB-free core login into the App layer;
  DDL-01 pin moved under its own coverage claim); aggregate 73 suites,
  0 failures (feea5be24e44). `b380590` (CI #127).
- WZ-AZ-21 - the full dependency reconciliation + WP-07 taxonomy
  foundation (T-11).
  PART 2/3: WZ-AZ-21-NEXT-FIVE-WORK-PACKAGES.md - all 26 domains
  reconciled (statuses hold: 0 COMPLETE / 0 REVIEWED / 0 ACCEPTED); the
  WP-xx numbering collision resolved (the WZ-AZ-19 reconciliation
  numbering is canonical; WZ-AZ-13 superseded with a collision map); the
  next five packages queued (WP-07, WP-08, WP-09, T-09/T-12, WP-15) with
  dependency graph. PART 4/5 (WP-07): one canonical tag entity (unique
  name, active/archived lifecycle, moderated + audited transitions),
  content-derived association through the one extractor (no fourth
  representation, D-010), lazy reconciliation + idempotent backfill (69
  corpus tags), topic browse surface 35, moderation-boundary lifecycle
  routes; archived = hidden from discovery, never from content (the D-002
  analogue); no new switch. TagTaxonomyRegression 40/40; aggregate 74
  suites, 0 failures (f5ae6f045b54). `4906bd5` (CI #129).
- WZ-AZ-22 - WP-08 topic search integration.
  The hashtags domain of UnifiedSearchService is now the topic domain
  over the canonical WP-07 entity: membership stays content-derived
  through the one extractor (D-010), visibility is composed in the source
  scan WHERE clause (query-level, never retrieve-then-filter), archived
  topics are gated by the entity (CI identity; a D-010 addendum records
  the built case-variant semantics - the discrepancy between the decision
  text and the CI-unique schema, resolved through the governance process,
  decision and deferrals unchanged), results are bounded by the per-domain
  limit and name-ordered, and MAX_QUERY_LENGTH (200) bounds the query.
  The domain key stays 'hashtags' by contract; the view says Topics.
  TopicSearchRegression 35/35; the first aggregate run (3a9c81712ae1, 74/1)
  caught the suite's sign-ins being rate-limited by hits earlier suites
  had earned
  (fixed with the limiter-budget convention, nothing weakened); aggregate
  75 suites, 0 failures (cc5b88094c30). `ded1087` (CI #131).
- WZ-AZ-23 - the master execution batch programme (planning stage).
  The owner directive reorganised the remaining roadmap into substantial
  execution batches: six batches + the owner-gated register (OG-01..OG-13),
  65 tracked tasks (every task traced to a canonical requirement, 16 fields
  each - no invented work; four honest assess/record or blocked states),
  the dependency graph, and the MEASURED capacity/parallelism posture (4
  cores; 0.8 GB free RAM; serial aggregate by design; two concurrent work
  processes is the honest limit). The decided sequence stands: WP-09 (batch
  1) -> T-09/T-12 (batch 2) -> WP-15 (batch 3); batches 4-6 carry the
  post-WP-15 reassessment. Planning documents committed under
  docs/Roadmap/. `82646f5` (CI #133).
- WZ-AZ-24 - WP-09 creator draft interface (batch 1 of the batch
  programme).
  The draft lifecycle over the authoritative WritWorkflow: save-as-draft,
  the owner's draft management surface (read surface 36), draft edit,
  publish-from-draft, archive, delete - every transition through the workflow
  (D-006, no competing write path; versions transactional, WP-01), T-01
  conventions composed (a restricted owner draft is hidden from everyone),
  the publishing gate governs the surface. Environment fact recorded: php -S
  delivers Location-header responses as 302 regardless of the pre-set status
  (the 403-refusal intent holds under FPM/Apache; the security invariant -
  refusal to the neutral page + unchanged state - is what the suite asserts).
  DraftJourneyRegression 33/33; aggregate 76 suites, 0 failures
  (39ab60af0ff8). `fe26316` (CI #135).
- WZ-AZ-25 - batch 2: T-09 bookmarks + T-12 content library.
  One package, two independently testable layers; the invariant held
  throughout - a bookmark is never an access grant. T-09: owner-scoped
  idempotent unsave (POST /bookmarks/{id}/delete) closing the save-list-
  unsave loop, with an indistinguishable response. T-12: the saved list
  is the bounded (LIST_LIMIT), deterministically ordered personal library;
  collections assessed and recorded unspecified (none invented). No
  migration (the bookmarks schema already carries uniqueness + indexes).
  Three independent suites - BookmarkRegression 16/16,
  ContentLibraryRegression 13/13, BookmarkLibraryJourneyRegression
  12/12 - neither passing solely on the other. Aggregate 79 suites,
  0 failures (453807086e38). Environment: the WSL MariaDB instance (the
  app's 127.0.0.1:3306 target) did not survive the overnight host reboot;
  restarted on its existing datadir/config/credentials (no data modified),
  wz_test_phase3 verified intact. `917c6fd` (CI #137).

**On this records own currency:** a continuity record updated inside a commit can never name
that commit, because the commit does not exist yet when the record is written. It is therefore
current as of the commit BEFORE the one that edits it, and each following stage adds its own
line. Verifying it after each stage - reading it back rather than trusting the edit - is what
keeps the gap to one commit instead of several.
- **A reporting correction is recorded here, not buried:** several WZ-40 and WZ-41 commit
  messages stated that sections I and K of this record had been updated. They had not - the
  edit anchors did not match and the silent no-op went unnoticed. The record is now current.
  A commit message that describes a change must be checked against the file it describes.
- 100 registered ADP roles and 16 departments are authoritative; role allocation equals zero
  launched workers. **0 workers launched.** EDEA concurrency cap remains 2.

## J. Decisions

- **Approved:** local MariaDB on 3306; disposable credential rotation; `r13f-remediation` closed as
  unrecoverable; local green tests never compensate for failed CI; stable-stage commits mandatory.
- **Rejected:** manufacturing tasks to hit a target count; reporting local tests as CI success;
  treating documentation as functionality.
- **Pending owner decisions:** R13D-07 exposure-window review; reviewer access; monetisation and
  external publishing scope; mobile framework selection (evidence-based only).

## K. Exact next action
**Current priority: WZ-AZ Completion Programme.** WZ-AZ-00 audit is complete; WZ-AZ-01
(manifest reconciliation + TestManifestCoverageRegression), WZ-AZ-02 (two read-surface
restriction leaks closed, R19/R20), WZ-AZ-03 (T-08: A-Z register summary reconciled
with its table, pinned by AZRegisterReconciliationRegression), WZ-AZ-04 (T-03/T-04:
the view-only switches and the ungated write paths gated at the controllers, proven
over real HTTP), WZ-AZ-05 (T-02: legacy hashtag search and bookmark list
filtered, R21/R22) and WZ-AZ-06 (T-01: the authoritative writ access policy,
six surfaces, R23-R28, HIGH finding closed on evidence), WZ-AZ-07 (WP-C: the
21-switch reconciliation register, the derive-gate remediation, route-level proof
for every enforced switch, and the phpdotenv security bump), WZ-AZ-08 (T-16: the
QA edit routes implemented + the router fail-closed handler guard + the owner
decisions recorded), WZ-AZ-09 (WP-D: the consolidated route inventory + the master
implementation register + the D-003 guardrail addendum), WZ-AZ-10 (T-15: the WSL claim
formally withdrawn, D-004), WZ-AZ-11 (R-19: the docs-tree case split permanently
reconciled at the git index), WZ-AZ-12 (R-20: vendor untracked under D-005,
Composer-managed dependency policy), WZ-AZ-13 (the complete 26-domain gap
assessment + the WP-01..WP-19 development backlog), WZ-AZ-14 (WP-01: the
publishing pipeline reconciled on WritWorkflow, D-006) and WZ-AZ-15 (WP-02: the
durable event-bus bridge, D-007) and WZ-AZ-16 (WP-03: the unified search
migration - UnifiedSearchService authoritative, legacy service retired) and
WZ-AZ-17 (WP-04: the community timeline renders actual authorised content) and
WZ-AZ-18 (WP-05: the durable event reader), WZ-AZ-19 (the full 26-domain
reconciliation + WP-06 journey integration), WZ-AZ-20 (WP-13: the account
lifecycle foundation), WZ-AZ-21 (the full dependency reconciliation +
WP-07: the taxonomy foundation), WZ-AZ-22 (WP-08: topic search integration),
WZ-AZ-23 (the master execution batch programme - planning),
WZ-AZ-24 (WP-09: the creator draft interface) and WZ-AZ-25 (batch 2:
T-09/T-12 bookmarks + content library) are committed and CI-verified. Master report and full task register:
D:/WriteZone-Audit/AZ-COMPLETION/WRITEZONE-AZ-MASTER-GAP-AUDIT-AND-EXECUTION-REPORT.md.
WZ-41's two blocked items (browser journeys, independent review) remain open owner decisions.

WZ-41 acceptance criteria that are met: community discovery and membership work end to end;
discussion and reply interfaces work end to end; Q&A works end to end; community visibility is
enforced through CommunityService::canSee(); moderation and reporting are connected to the
workflow; notifications are delivered through the existing event infrastructure; search results
respect visibility and restrictions; 14 of 21 registered feature switches are integrated into
interfaces; tests pass from a fresh database under Git Bash/Windows PHP and under CI. The
earlier claim that they also pass under WSL is corrected here and formally withdrawn
(WZ-AZ-10, D-004): the WSL shell fails 12 suites on environment plumbing (empty $_ENV,
output flushed before http_response_code), not on code; Git Bash + CI are the verified
paths. Changes are committed, pushed and CI-verified.

WZ-41 acceptance criteria that are NOT met, with reasons:

1. **Browser-level journeys - BLOCKED.** No browser binary exists on this machine (no chrome,
   chromium, chromedriver, firefox or geckodriver on PATH, and no composer dev dependency
   provides one), and installing one is an unapproved dependency change. The journeys are
   verified over real HTTP instead (tests/HttpJourneyRegression.php, 25 assertions), which is
   not the same claim. Keyboard-only traversal, screen-reader output and measured contrast
   remain unverified and are not claimed.
2. **Independent review - BLOCKED.** 0 reviews on PRs #2, #3, #5, #6, #7 and #8, and 0 on the
   WZ-38/WZ-39/WZ-40/WZ-41 branch. The verified reviewer is not a collaborator.

Owner decision required on both. Neither is an engineering gap that can be closed by writing
code: one needs an approved dependency, the other needs an authorised reviewer.

**Then (WZ-AZ execution order, WZ-AZ-12 delivery):** R-19 is done (`7e7e35c`, CI #109)
and R-20 is done (`ac4ee81`, CI #111, decision D-005): the git index is reconciled to
the canonical lowercase docs/engineering/ with the case-integrity check (C1-C6) in CI,
and vendor/ is untracked under the Composer-managed policy - reproducibility proven on
a clean clone before removal, fresh checkout verified after, composer audit clean.
WZ-AZ-13 is done (`a10bc03`, CI #113), WP-01 is done (`ae2e020`, CI #115, D-006)
and WP-02 is done (`4840827`, CI #117, D-007): WritWorkflow is the single
authoritative publishing path, every live edit records an immutable version
transactionally, and publishing/editing/archiving now emit durable domain events
inside those same transactions, consumed through an atomic claim with bounded
explicit retry (EventBridgeRegression 33/33; aggregate 68 suites, 0 failures).
WZ-AZ-16 is done (`e06c330`, CI #119, T-06 closed): UnifiedSearchService is the
authoritative search service over 7 domains, viewer-aware at query level; the
legacy SearchService is retired; the type filter narrows but never widens;
ordering is deterministic; no search index introduced (direct queries retained,
the event contracts are the future mechanism). WZ-AZ-17 is done (`2deb497`, CI #121): the community timeline renders the
community's actual discussions and questions under the authoritative visibility
rules, with query-level authorisation and composite cursor pagination;
membership never widens writ visibility. WZ-AZ-18 is done (`a2a0b9b`, CI #123): the durable event reader - explicit
consumer mapping, contract validation, notification-creation gating closed,
operational status CLI. Owner control before WP-06: reconcile the complete
26-domain register against the delivered evidence and identify any missing
dependencies or additional work packages (the delivery sequence is a plan, not
a declaration that all remaining A-Z work is limited to the named packages).
WZ-AZ-19 is done (`0727653`, CI #125): the 26-domain reconciliation identified
15 unnumbered requirement clusters and the journey integration joined the
platform's broken seams (post-auth landing, report forms, notification
destinations, dead-end routes, moderation links, rendering consistency).
WZ-AZ-20 is done (`b380590`, CI #127): WP-13 account lifecycle foundation -
explicit state + audited one-way closure with content preservation (D-008),
expiring single-use hashed recovery, credentials-epoch session invalidation,
lifecycle audit, chokepoint enforcement; admin-wiring deferred to WP-10 (D-009).
WZ-AZ-21 is done (`4906bd5`, CI #129): the full dependency reconciliation and
next-five-package queue (numbering collisions resolved - the WZ-AZ-19
reconciliation numbering is canonical; D-010 takes the taxonomy decision slot),
plus the WP-07 taxonomy foundation - one canonical tag entity with lifecycle
and audit, content-derived association (no fourth representation), idempotent
backfill, topic browse surface, moderation-boundary lifecycle routes.
WZ-AZ-22 is done (`ded1087`, CI #131): WP-08 topic search - the hashtags
domain is the topic domain over the canonical entity (query-level visibility,
entity discoverability gate, bounded + name-ordered results, query-length bound;
D-010 addendum records the CI case-variant semantics).
WZ-AZ-23 is done (`82646f5`, CI #133): the master execution batch programme
planning - six batches + the owner-gated register, 65 tasks, dependency
graph, measured capacity posture; the decided sequence stands.
WZ-AZ-24 is done (`fe26316`, CI #135): batch 1 execution - WP-09, the
creator draft interface on the authoritative WritWorkflow (BT1-01..11:
draft save, management surface (read surface 36), edit, publish-from-draft,
archive, delete; DraftJourneyRegression 33/33; aggregate 76/0 run
39ab60af0ff8; the php -S Location-header/302 environment fact recorded in
the stage report).
WZ-AZ-25 is done (`917c6fd`, CI #137): batch 2 - T-09 bookmarks + T-12
content library (one package, two independently testable layers; a bookmark
is never an access grant; three independent suites 16/16 + 13/13 + 12/12;
aggregate 79/0 run 453807086e38; the WSL MariaDB environment restored after
the host reboot).
WZ-AZ-26 is done (`86ce754`, CI #139): batch 3 - WP-15 profile completion
(BT3-01..11: owner-facing profile editing over an additive guarded migration
- self-reported expertise/interests as JSON tag claims, never credentials;
public-scope contribution summary composed at the query level so a count
cannot leak; the profile write targets Auth::id(), so cross-user modification
and identifier manipulation are structurally impossible; avatar upload +
privacy controls assessed and recorded as deferred/owner-gated; Social Graph
integration contracts prepared, no follow tables; ProfileCompletionRegression
29/29; aggregate 80/0 run 6b4c6e457404; read surface 37).
WZ-AZ-27 is done (`9bd89ba`, CI #141): batch 4 - social graph and community
foundations (BT4-01..12: the WP-11 fan-out closed under the D-011 policy record
- the first deliberate mapping expansion under the WP-05 discipline, writ.published
fans out to active followers, query-level recipient resolution, per-recipient
preferences + dedupe, bounded 500; follower/following list pages on the public
follow convention, read surface 38; relationship integrity verified - closed
accounts refused at the chokepoint, rows preserved per D-008, excluded from
fan-out; community rules display + moderation within the existing platform
boundary - community admins gain no platform authority; block/restrict + appeals
assessed and recorded owner-gated (OG-08/OG-11); the private-join HTTP seam
recorded, not silently changed; no migration; SocialCommunityJourneyRegression
57/57; aggregate 81/0 run 14873687c07c).
WZ-AZ-28 is done (`6ebbb18`, CI #143): batch 5 - intelligence and knowledge
integration (BT5-01..11: production KG derivation closed - the derivation consumer
on writ.published, the second recorded mapping expansion under the WP-05 discipline,
W-2 closed, consumer content gate keeps private/unlisted/restricted content out of
intelligence processing; 2-hop UI navigation on the related surface, R15/R18 hold;
intelligence governance document first + the 13 analyzer stubs removed deliberately;
lab authentication closed F7's auth half; T-14 closed by D-013 - the durable event
store IS the work queue, config/queue.php resolved, no second queue, no daemon
scheduler; dead engine stack removed by D-012 - 12 orphaned files, live feed boundary
declared; BT5-03/08/09 assessed and recorded owner-gated; no migration;
KnowledgeIntelligenceJourneyRegression 30/30; aggregate 82/0 run 1a013f910d5c;
EventReader pins moved under discipline including the ER-03b bounded-loop fix for
the isolated-aggregate backlog).
WZ-AZ-29 is done (`fbb75aa`, CI #145): batch 6 - the programme's closing batch
(BT6-01..12: the analytics surfaces - the durable event log's first reader, the
creator_analytics switch interface, platform analytics behind the admin
middleware's first attachment, community analytics for managers; the reputation
design delivered abuse-resistance-first with the scored surface gated; the
tested backup/restore procedure with the target guard extended; R-10 logging
redaction/rotation/retention; GET /health + the ops status CLI; capacity
baselines with the envelope stated and no production claim; R-21 closed - the
34-table snapshot regenerated reproducibly; R-22 closed - 140 zero-byte files
adjudicated to exactly one deliberate file, the pinned no-API guard; the
module-boundary contract; the task-count reconciliation 65 -> 66; the four
closing documents. No migration. CapacityBaseline 11/11;
PlatformOperationsJourney 24/24; aggregate 84/0 run 946bd378573c). The
six-batch programme is COMPLETE: 52 of 66 tasks CI VERIFIED, 6 owner-gated,
8/26 domains CI VERIFIED, 0 domains COMPLETE (no independent reviewer exists,
OG-10); production and public beta remain unauthorised (the 8 launch blockers
are in docs/Roadmap/WZ-INITIAL-RELEASE-READINESS.md).
Next: the owner decides. The programme's own gates are closed; everything
outstanding is owner-side (the gap register's 22 items, the 8 launch blockers,
R13D-07, OG-10/OG-11 assurance).
Then Creator
OS, topic taxonomy, personal knowledge library, analytics, public API, and the remaining A-Z
modules in dependency order. Seven feature switches still have no interface and are named in
docs/security/READ-SURFACE-INVENTORY.md and by the SWITCH-STATUS line of
FeatureSwitchInterfaceIntegrationRegression rather than counted as integrated.

**Stop conditions:** any switch that bypasses authentication, authorisation or privacy checks; any
fabricated review or test result; any CI failure that is not root-caused with evidence; any attempt
to mark an A-Z domain COMPLETE without its acceptance evidence.
## L. Prohibited

No production deployment, public beta, production DB modification, destructive operations against
unidentified databases, force-push, history rewrite, branch-protection bypass, unapproved spend,
credential disclosure, privilege escalation, self-approval, fabricated reviews or test results,
bypassing failed tests, unapproved architecture changes, unapproved external publishing or
monetisation integrations.
