# WriteZone Master Implementation Register

**Canonical traceability register** (WZ-AZ-09 / WP-D). The relationship it carries:

> Task → A–Z Domain → Module → Submodule → Feature Switch → Route/API → Controller → Service →
> Model → Database → Test → CI → Review → Acceptance.

Baseline: `feature/wz38-knowledge-network` @ `ade8919` (CI #112 success), 2026-12-16;
WZ-AZ-13 complete assessment incorporated.

**Status vocabulary** (never collapsed): REPORTED · IMPLEMENTED · TESTED · CI VERIFIED ·
REVIEWED · ACCEPTED · COMPLETE · BLOCKED · NOT STARTED. **CI VERIFIED never implies REVIEWED or
ACCEPTED.** Independent review remains unavailable (0 reviews on all six PRs; the verified
reviewer is not a collaborator), so no entry below carries REVIEWED or ACCEPTED unless an
accepting authority exists — currently none does, and none is fabricated.

This register is the mapping and status index. The detail lives in the authoritative record for
each subject (the cross-register map is at the end); nothing here duplicates a register, and no
register is duplicated.

---

## 1. Task register traceability (T-01 … T-16)

| Task | Domain(s) | Module / submodule | Switch(es) | Key routes | Services / models | Database | Tests | CI | Status |
|---|---|---|---|---|---|---|---|---|---|
| T-01 writ-detail visibility | C Publishing, X Security | Writs / detail + secondary surfaces | publishing (indirect); T-01 policy is switch-independent | `/writs/{id}`, bookmark/comment/reaction/related paths | `Writ::viewable*` (authoritative policy), controllers | writs, moderated_subjects | R23–R28, E-suite, EX2/EX3 | `eb89208` #95 | **CI VERIFIED** (HIGH finding closed on evidence; not REVIEWED/ACCEPTED) |
| T-02 hashtag + bookmark filters | J Search, C Publishing | Search / hashtag suggestions; Library / bookmark list | search (context) | `/search`, `/bookmarks` | `Hashtag::search`, `Bookmark::forUser` | writs, bookmarks, moderated_subjects | R21, R22, R27 | `fb8d5df` #93 | **CI VERIFIED** |
| T-03/T-04 switch gating | all module domains | per-module controllers | 15 enforced switches | all gated routes | FeatureGate::require at controller/service entry | feature_switch_state | E1–E32, EX1–EX3, F/G/K suites | `3b49de5` #91 | **CI VERIFIED** |
| T-05 publishing pipeline reconciliation | C Publishing | Writs / edit pipeline | publishing | `/writs/{id}/update` | **WritWorkflow authoritative (D-006)**; WritPublisher is now a compatibility facade; WritController::update routes through the workflow | writs, writ_versions | PublishingPipelineRegression PP-01…PP-10 (39 assertions incl. transactional rollback under injected version failure); PW/VS/WE suites green on the new implementation | WZ-AZ-14 | **CI VERIFIED** (WZ-AZ-14, decision D-006 approved; every live edit records an immutable version transactionally; the domain is NOT complete — drafts UI, version-history view, scheduling and rich media remain) |
| T-06 legacy search retirement | J Search | Search / unified migration | search | `/search` | **UnifiedSearchService authoritative (7 domains, viewer-aware)**; legacy SearchService **deleted** | writs, users, discussions, questions, answers, communities, hashtags | SearchMigrationRegression SM-01…SM-12 (27 assertions: access rules at query level, lifecycle, switch, determinism); UnifiedSearch 13/13; journey suites migrated and green | WZ-AZ-16 | **CI VERIFIED** (WZ-AZ-16: the live route delegates to the unified service; the legacy service is retired — its only production caller migrated; ranking/pagination/topic search recorded as gaps) |
| T-07 event bus bridge | W Workflow, N Notifications | Events / durable emission | — | — | **EventStore durable bus authoritative; in-memory bus kept for in-process listeners** (WZ-AZ-15) | domain_events (+ claim support migration) | EventBridgeRegression EB-01…EB-13 (33 assertions: transactional emission, exclusive claim, bounded retry, stale recovery, idempotent delivery); EventArchitecture 11/11; NotificationCentre 13/13 | WZ-AZ-15 | **CI VERIFIED** (WZ-AZ-15, durable events on publish/edit/archive in the WP-01 transactions; historical 936 events preserved; fan-out/search consumers are later packages — event persistence working does not make notifications or search complete) |
| T-08 register summary reconciliation | governance | A–Z register | — | — | — | — | AZRegisterReconciliationRegression (AZ-1..AZ-9) | `dc0c651` #89 | **CI VERIFIED** |
| T-09 bookmark delete/unbookmark | C Publishing (Library) | Library / bookmarks | — (no switch; W-4) | `POST /bookmarks/{id}` (exists); no delete route | Bookmark model | bookmarks | none yet (feature absent) | — | **NOT STARTED** |
| T-10 Creator OS workspace | L Creator OS | Creator OS | creator_os.enabled (registered, no interface) | none | none | none | G10 names it no-interface | — | **NOT STARTED — product task** |
| T-11 topic taxonomy | I Knowledge Graph, H Content Graph | Taxonomy | — (D-010: no new switch) | none | HashtagService extraction reused (the one extractor); `tags` entity + lazy reconciliation + idempotent backfill; lifecycle moderated + audited; browse surface 35 | tags, tag_lifecycle_audit | TagTaxonomyRegression 40/40 | (this stage) | **CI VERIFIED — decision D-010 recorded (WZ-AZ-21 / WP-07); single tag entity, no fourth representation; association content-derived; archived = hidden from discovery, never from content** |
| T-12 personal knowledge library | C Publishing (Library) | Library | — | `/bookmarks` (exists) | Bookmark | bookmarks | — | — | **NOT STARTED — depends on T-02 (done)** |
| T-13 analytics surface | S Analytics | Analytics | creator_analytics / intelligence (registered, no interface) | none | domain_events (durable event log exists; no reader) | domain_events | — | — | **NOT STARTED** |
| T-14 durable job runner | W Workflow | Queue | — | none | config/queue.php is 0 bytes | — | — | — | **NOT STARTED — decision** |
| T-15 shell-agnostic suites | X Security (env quality) | Test infrastructure | — | — | — | — | aggregate under WSL fails 12 suites on environment plumbing (root cause diagnosed: `$_ENV` population + output buffering under WSL PHP; CI green on the same code) | D-004 | **RESOLVED — WSL claim formally withdrawn (D-004, WZ-AZ-10)**; Git Bash + CI are the verified paths; the shell-agnostic fix is recorded as an optional future improvement |
| T-16 dangling QA routes | F Q&A | Q&A / edit | qa.enabled | `/questions/{id}/edit`, `POST /questions/{id}` | `QaService::update`, `QaController::editForm/update`, router guard | questions | Q13–Q17, Q1–Q8 (HTTP), G1–G6, E33/E34 | `75431a4` #102 | **CI VERIFIED** |

## 2. WZ-AZ stage commits (programme history, preserved)

| Stage | Commit(s) | CI | Content |
|---|---|---|---|
| WZ-AZ-01 | `e90413d` | #86 | manifest reconciliation + TestManifestCoverageRegression |
| WZ-AZ-02 | `886c026` | #87 | QaService::unanswered + UnifiedSearchService::hashtags restriction fixes (R19/R20) |
| WZ-AZ-03 (T-08) | `dc0c651` | #89 | A–Z register summary reconciled + pinned |
| WZ-AZ-04 (T-03/04) | `3b49de5` | #91 | 25 gated actions + enforcement suite (E1–E25, EX1–EX3) |
| WZ-AZ-05 (T-02) | `fb8d5df` | #93 | legacy hashtag + bookmark filters (R21/R22), surfaces 31/32 |
| WZ-AZ-06 (T-01) | `eb89208` | #95 | authoritative writ access policy, six surfaces (R23–R28) |
| WZ-AZ-07 (WP-C) | `7d87917`, `ae8f045`, `feb5d3c`, `6c62eb3` | #99, #100 (#97/#98 failed on external dependency-audit drift, superseded) | switch reconciliation register, derive gate + K19, E26–E32, casing fix, phpdotenv security bump, debt register R-19/R-20 |
| WZ-AZ-08 (T-16) | `75431a4` | #102 | QA edit routes implemented + router fail-closed guard + decisions D-001/D-002/D-003 |
| WZ-AZ-09 (WP-D) | `921faae` + `63241f7` | #105 (#104 cancelled by supersession) | route inventory (79 routes, F1–F10) + this register + D-003 addendum |
| WZ-AZ-10 (T-15) | `3746476` | #107 | WSL claim formally withdrawn (D-004) |
| WZ-AZ-11 (R-19) | `7e7e35c` | #109 | docs-tree case split reconciled at the index + RepositoryCaseIntegrityRegression (C1–C6) |
| WZ-AZ-12 (R-20) | `ac4ee81` | #111 | vendor untracked under D-005 (reproducibility proven first) |
| WZ-AZ-13 | `a10bc03` | #113 | complete 26-domain gap assessment + WZ-AZ-14+ work-package register + V→MINIMAL + R-21/R-22 |
| WZ-AZ-14 (WP-01) | `ae2e020` | #115 | publishing-pipeline reconciliation (T-05, D-006): WritWorkflow authoritative, publisher facade, transactional version history |
| WZ-AZ-15 (WP-02) | `4840827` | #117 | durable event-bus bridge (T-07): transactional event emission on publish/edit/archive, atomic claim, bounded explicit retry, stale-claim recovery, stats; historical 936 events preserved |
| WZ-AZ-16 (WP-03) | `e06c330` | #119 | unified search migration (T-06): UnifiedSearchService authoritative over 7 domains, legacy SearchService retired, viewer-aware access at query level |
| WZ-AZ-17 (WP-04) | `2deb497` | #121 | community timeline implementation: the empty `items` collection replaced by the community's actual discussions/questions under authoritative visibility rules, query-level authorisation, composite cursor pagination |
| WZ-AZ-18 (WP-05) | `a2a0b9b` | #123 | durable event reader: explicit event-to-consumer mapping pinned against the vocabulary, payload contract validation, notification-creation gating closed, read-only operational status CLI |
| WZ-AZ-19 (reconciliation + WP-06) | `0727653` | #125 | full 26-domain reconciliation (15 unnumbered requirement clusters identified; dependency-ordered backlog) + journey integration: post-auth landing, report forms, notification destinations, dead-end routes, moderation queue links, mention-rendering consistency; JourneyIntegrationRegression 45/45 |
| WZ-AZ-20 (WP-13) | `b380590` | #127 | account lifecycle foundation (domain A): explicit lifecycle state + closure with preservation policy (D-008), expiring single-use hashed password recovery, credentials-epoch session invalidation, lifecycle audit, recovery delivery adapter (local channel; production delivery a recorded gap), error-flash rendering; AccountLifecycleRegression 35/35; decisions D-008/D-009 |
| WZ-AZ-21 (reconciliation + WP-07) | `4906bd5` | #129 | full dependency reconciliation + next-five-package queue (numbering collisions resolved: WZ-AZ-19 reconciliation numbering canonical; D-010 takes the taxonomy decision slot) + taxonomy foundation (T-11): canonical tag entity with lifecycle + audit, content-derived association (no fourth representation), lazy reconciliation + idempotent backfill, topic browse surface 35, moderation-boundary lifecycle routes; TagTaxonomyRegression 40/40; decision D-010 |
| WZ-AZ-22 (WP-08) | `ded1087` | #131 | topic search integration: the hashtags domain is the topic domain over the canonical WP-07 entity — membership content-derived through the one extractor (D-010), visibility composed in the source scan WHERE clause (query-level, never post-filtered), archived topics gated by the entity (CI identity; D-010 addendum records the built case-variant semantics), results bounded by the per-domain limit and name-ordered; query-length bound added; TopicSearchRegression 35/35; no new switch, no migration, no route change |
| WZ-AZ-23 (batch programme planning) | `82646f5` | #133 | master execution batch programme: six batches + the owner-gated register, 65 tracked tasks (16 fields each, every task traced to a canonical requirement), dependency graph, measured capacity/parallelism posture; the decided sequence stands (WP-09 → T-09/T-12 → WP-15); docs/Roadmap/ |
| WZ-AZ-24 (WP-09) | `fe26316` | #135 | creator draft interface (batch 1): save-as-draft, the owner's draft management surface (read surface 36), draft edit, publish-from-draft, archive, delete — every transition through the authoritative workflow (D-006), versions transactional (WP-01), T-01 conventions composed, publishing gate governs the surface; DraftJourneyRegression 33/33; environment fact recorded: php -S delivers Location-header responses as 302 regardless of the pre-set status |
| WZ-AZ-25 (batch 2: T-09/T-12) | `917c6fd` | #137 | bookmarks + content library (one package, two independently testable layers): T-09 owner-scoped idempotent unsave closing the save→list→unsave loop; T-12 the bounded, deterministically-ordered personal library (read surface 32); the invariant holds at every destination — a bookmark is never an access grant; three independent suites (BookmarkRegression 16/16, ContentLibraryRegression 13/13, BookmarkLibraryJourneyRegression 12/12); no migration (bookmarks pre-exist in the baseline schema); environment restored (WSL MariaDB, see the stage report) |
| WZ-AZ-26 (batch 3: WP-15) | `86ce754` | #139 | profile completion + the profile-boundary object-level authorisation audit: owner-facing profile editing (display name, bio, self-reported expertise + interests — additive guarded migration, JSON tag storage, service-boundary validation); a public-scope contribution summary (query-level visibility, no leak channel); the write targets Auth::id() (cross-user modification + identifier manipulation structurally impossible); closed-account + stale-session refusal verified; avatar upload + privacy controls recorded as deferred/owner-gated; ProfileCompletionRegression 29/29; read surface 37 |
| WZ-AZ-27 (batch 4: WP-11 + G + WP-18) | `9bd89ba` | #141 | social graph + community foundations: WP-11 fan-out closed (D-011 policy — the first deliberate mapping expansion under the WP-05 discipline; `writ.published` fans out to active followers, query-level recipient resolution, per-recipient preferences + dedupe, bounded 500, dispatcher gate inherited); follower/following list pages (public convention, bounded + deterministic, G3/G4 switch behaviour, read surface 38); relationship integrity verified (closed-account refusal, rows preserved, fan-out excludes closed accounts); community rules display (always-present card + honest empty state); community moderation within the existing platform boundary (restricted community leaves show/discover/join; community admins gain no platform authority — asserted); BT4-03/BT4-09 assessed and recorded owner-gated (OG-08/OG-11); private-join HTTP seam recorded, not silently changed; no migration; `SocialCommunityJourneyRegression` 57/57; aggregate 81/0 |
| WZ-AZ-28 (batch 5: WP-19 + cluster 13 + T-14) | `6ebbb18` | #143 | intelligence + knowledge integration: production KG derivation closed (BT5-01 — the `derivation` consumer on `writ.published`, second recorded mapping expansion under WP-05; W-2 closed; consumer content gate keeps private/unlisted/restricted content out of intelligence processing); 2-hop UI navigation (BT5-02 — hop structure + per-item next-hop entry, R15/R18 hold, bounded traversal); intelligence governance document first (BT5-05 — `docs/Intelligence/GOVERNANCE.md`) + the 13 stubs removed deliberately; lab authentication (BT5-06 — F7 auth half closed, all three lab routes carry `auth`); T-14 closed by D-013 (the durable event store IS the work queue; runner = consumer framework + dispatch CLI; `config/queue.php` resolved; no second queue; no daemon scheduler — recorded with reason); dead engine stack removed (BT5-04, D-012 — 12 orphaned files, per-file verified, live feed boundary declared); BT5-03/08/09 assessed and recorded owner-gated; no migration; `KnowledgeIntelligenceJourneyRegression` 30/30; aggregate 82/0 |
| WZ-AZ-29 (batch 6: WP-17/16/21 + completion) | (this stage) | (this stage) | remaining roadmap integration + the programme's closing assessment: analytics surfaces (BT6-01 — the event log's first reader: creator own-data + platform aggregates + the creator_analytics switch interface; the admin middleware's first attachment); the reputation design first (BT6-02 — abuse-resistance before recognition; the scored surface gated); the tested restore procedure + R-10 logging (BT6-03 — backup/restore scripts, target-guard 'backup'/'restore', redaction/rotation/retention); observability (BT6-04 — GET /health + the ops status CLI); capacity baselines (BT6-05 — 11/11, the envelope stated, no production claim); R-21 closed (BT6-06 — the 34-table snapshot regenerated reproducibly); R-22 closed (BT6-07 — 118 doc stubs + the remaining code/config stubs adjudicated per file; exactly one deliberate 0-byte file remains, the pinned no-API guard); the module-boundary contract (BT6-09); community analytics (BT6-10 — the BT4-08 carry-over delivered); the platform journey suite (BT6-11 — 24/24); BT6-08 owner-gated (OG-13); the task-count reconciliation (65 → 66, the Batch-4 arithmetic corrected); no migration; CapacityBaselineRegression 11/11; PlatformOperationsJourneyRegression 24/24; aggregate 84/0; the four closing documents (A-Z status, integration/gap register, security/assurance status, initial-release readiness) |
| Handovers | `373e9c9`, `11e5a4b`, `6e3378b`, `fb8cbf2`, `506d10e`, `a8ccbba`, `375aa2f`, `ade8919` | #88, #90, #92, #94, #96, #101, #103, #112 | continuity record updates (docs-only) |

## 3. Technical debt and security findings (pointers, not duplicates)

- **Technical debt:** `docs/engineering/TECHNICAL-DEBT-AND-RISK-REGISTER.md` (R-01…R-20) is
  canonical. R-19 (docs-tree case variants) is **CLOSED** (WZ-AZ-11, commit `7e7e35c`, CI #109:
  the index reconciled to the canonical lowercase, regression check C1–C6 in CI, fresh-checkout
  verification 7/7 from origin on case-sensitive ext4). R-20 (tracked vendor) is **CLOSED**
  (WZ-AZ-12, decision D-005, commit `ac4ee81`, CI #111: vendor untracked after a proven
  reproducible clean-checkout install; `/vendor/` retained; `composer audit --locked` clean).
- **Security findings:** the master gap-audit report §7/§13 carries the register. Closed on
  evidence: writ-detail HIGH (T-01), hashtag/bookmark leaks (T-02), view-only switches + ungated
  writes (T-03/04), dangling-route 500 (T-16); notification-creation gating at the dispatcher
  layer (**CLOSED, WZ-AZ-18 / WP-05:** the dispatcher now gates notification creation on
  `notifications.enabled` — the switch whose registered description covers "creating,
  delivering and listing notifications"; with it off, events settle without notifying, the
  same treatment a muted preference receives; asserted by EventReaderRegression ER-08).
  **Open:** R13D-07 (HIGH — owner exposure-window review; CI green is not closure; no
  self-approval).

## 4. Owner decisions (canonical log: `docs/DECISIONS.md`)

- **D-001** (2026-12-16): fourteen assessment dimensions are the standard; the thirteen reference
  is formally superseded.
- **D-002** (2026-12-16): unlisted = link-accessible, listed nowhere; authorisation, restriction
  and visibility still enforced; bookmarks/notifications never grant access; media must comply
  when built.
- **D-003** (2026-12-16): T-16 implement-vs-retire — implemented, with the owner's architectural
  guardrail recorded as an addendum: moderator restoration and ordinary author editing remain
  separate operations; no author route around the restricted-content policy (asserted by Q17 and
  the editForm 404).
- **Standing owner decisions (unchanged):** R13D-07 review; independent reviewer; browser
  dependency; Domain Q (WZ-CORP); `wz_test_rmigprobe2` ownership; T-05/T-07 pipeline and event
  decisions.

## 5. A–Z domain representation (all 26; the register is authoritative for status)

The canonical maturity record is `docs/A-Z-COMPLETENESS-REGISTER.md` (pinned by
AZRegisterReconciliationRegression). Snapshot at this baseline — **0 COMPLETE, 0 ACCEPTED,
0 REVIEWED**:

WZ-AZ-13 re-verification (2026-12-16, `ade8919`): **one movement — V Multilingual
NOT STARTED → MINIMAL** (the A2.5/A2.6/A2.7 CI-green Unicode/language foundation is current
repository evidence; product i18n remains unstarted). All other statuses hold.

- **CI VERIFIED (6):** F Q&A, I Knowledge Graph, J Search & discovery, K Feeds & recommendation,
  N Notifications, O Trust & moderation.
- **PARTIAL (16):** A Identity & access, B Profiles, C Publishing & Writs, D Discussion,
  E Communities, G Social Graph, H Content Graph, L Creator OS, M Intelligence layer,
  R Administration, T APIs & integrations, U UX & accessibility, W Workflow & automation,
  X Security & privacy, Y Reliability & infra, Z Extensibility.
- **MINIMAL (1):** V Multilingual.
- **NOT STARTED (2):** P Reputation, S Analytics.
- **BLOCKED (1):** Q Organisation / WZ-CORP (owner decision).

**Domains without an implementation task:** closed by the WZ-AZ-13 work-package register
(WP-01…WP-19 in `D:\WriteZone-Audit\AZ-COMPLETION\WZ-AZ-13-COMPLETE-AZ-GAP-ASSESSMENT.md` §13):
P is WP-12 (abuse-resistance design first), V is WP-15 (framework decision first), S is
WP-11 (extends T-13). **First WZ-AZ-14 package: WP-01** (publishing-pipeline reconciliation,
T-05 — dependency-ready, foundational, correctness-critical).

## 6. Cross-register consistency map (one authoritative record per subject)

| Subject | Authoritative record |
|---|---|
| A–Z domain identities, definitions, maturity | `docs/A-Z-COMPLETENESS-REGISTER.md` |
| Task traceability and stage history | this register |
| Feature switches (definitions, enforcement, tests) | `docs/engineering/FEATURE-SWITCH-RECONCILIATION.md` |
| Routes and APIs | `docs/engineering/ROUTE-INVENTORY.md` |
| Read surfaces and their enforcement | `docs/security/READ-SURFACE-INVENTORY.md` |
| Security findings | master gap-audit report §7/§13 + debt register R-xx |
| Integration and acceptance evidence | `WZ-MASTER-AZ-COMPLETION-REPORT.md` (audit side) + this register's status column |
| Technical debt | `docs/engineering/TECHNICAL-DEBT-AND-RISK-REGISTER.md` |
| Architecture decisions | `docs/Decisions/` (ADR-001…ADR-009) |
| Product/technical decisions | `docs/DECISIONS.md` (D-001…D-003) |
| Test manifest and CI evidence | `scripts/test/run.sh` + GitHub Actions + master completion report §10/§11 |
| Module inventory (historical) | `docs/engineering/REPOSITORY-AND-MODULE-INVENTORY.md` (WZP era; current assessment: master gap-audit §5) |
| Continuity and handover | `docs/PROJECT-CONTINUITY.md` |

## 7. Unmapped and unresolved items (explicit)

1. Six registered switches with no interface (creator_os, creator_analytics, intelligence,
   recommendations, integrations, mobile_api) — blocked on the module completion programme;
   `intelligence.enabled` additionally carries the capability-level finding in the route
   inventory F7 (remediation deferred with reason, not a live bypass).
2. T-14 awaits a queue decision (recorded above; independent work continues around it).
   T-11 is resolved (WZ-AZ-21, decision D-010: one canonical tag entity, content-derived
   association, no new switch). T-05 is resolved (WZ-AZ-14, decision D-006); T-07 is
   resolved (WZ-AZ-15: the durable EventStore bus is authoritative, the in-memory bus
   serves in-process listeners only); T-06 is resolved (WZ-AZ-16: the unified service is
   authoritative and the legacy service is retired).
3. ~~P and V have no implementation tasks yet~~ — the WZ-AZ-13 numbering was superseded by
   the WZ-AZ-19/21 reconciliation numbering (collision map:
   `WZ-AZ-21-NEXT-FIVE-WORK-PACKAGES.md` §3.1): canonical P = WP-16, V = WP-20,
   S = WP-17; the durable job runner (T-14) is carried unnumbered until it enters the
   sequence.
4. W-4: comments, bookmarks and comment votes have no feature switch (governance decision, not
   actioned unilaterally).
5. R13D-07 remains HIGH — OPEN pending owner exposure-window review and independent assurance.
6. Independent review: unavailable for every entry in this register; no entry is REVIEWED or
   ACCEPTED, and none may be labelled otherwise without an authorised reviewer.