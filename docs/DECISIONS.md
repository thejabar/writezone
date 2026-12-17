# WriteZone Decision Log

**Canonical product/technical decision log.** Architecture decision records live in
`docs/Decisions/` (ADR-001 MVC through ADR-009 Read-Models); this log carries the product,
policy and process decisions that do not belong to an ADR, each recorded with the eight
elements the WZ-AZ-08 directive requires: original question, evidence, options, decision,
rationale, consequences, required implementation, verification evidence.

Decisions are never invented, and owner authority is cited only where it exists.

---

## D-001 — The switch-audit dimension count (W-8)

1. **Original question.** The WZ-AZ-07 directive required auditing every feature switch
   against "the thirteen dimensions already defined in the canonical project records" and
   forbade inventing, renaming or merging dimensions. No thirteen-dimension definition exists
   in any canonical record (exhaustively searched 2026-12-16: repository `docs/`, the WZ-39
   report, the WZ-40/WZ-41 reports, the entire audit tree). The only concrete enumeration is
   the WZ-AZ-03 directive's §6 list, which has **fourteen** items.
2. **Evidence.** The search record and the fourteen-item list are reproduced in
   `docs/engineering/FEATURE-SWITCH-RECONCILIATION.md` §1 and in the WZ-AZ-07 stage report
   (`D:\WriteZone-Audit\AZ-COMPLETION\WZ-AZ-07-WP-C-SWITCH-RECONCILIATION-REPORT.md`).
3. **Options considered.** (a) Ask the owner and wait; (b) audit a chosen thirteen-item
   subset (which one?); (c) audit the fourteen-item superset and flag the discrepancy.
4. **Decision.** The owner resolved it on 2026-12-16 (WZ-AZ-08 directive §6): **the fourteen
   enumerated dimensions are the operational assessment standard. The thirteen-dimensional
   reference is an inconsistent count and is formally superseded.** All fourteen definitions
   are preserved; no dimension is merged, renamed or removed.
5. **Rationale.** A superset audit covers any subset without dropping anything; the count
   discrepancy is a documentation defect, not an engineering one, and inventing a thirteenth
   item or silently dropping one would both violate the directive's own rule.
6. **Consequences.** The switch register's dimension set is the fourteen items; the historical
   discrepancy is preserved here and in the WZ-AZ-07 records; subsequent registers and
   directives use fourteen and must not reintroduce the thirteen reference.
7. **Required implementation.** None beyond documentation consistency: the register, the
   master report and the continuity record reference fourteen dimensions; the W-8 entry in
   the register is marked resolved.
8. **Verification evidence.** `docs/engineering/FEATURE-SWITCH-RECONCILIATION.md` §1/§2 (the
   register as audited against the superset); this record; the WZ-AZ-08 directive §6 (the
   owner's resolution).

## D-002 — Unlisted content semantics

1. **Original question.** The writ schema carries `visibility ENUM('public','unlisted','private')`.
   T-01's authoritative access policy had to decide what "unlisted" means at the detail page
   and every secondary read surface. WZ-AZ-06 implemented the reading "link-accessible,
   listed nowhere" and flagged it for owner review rather than presenting it as a directive
   quote (the interpretation was recorded, not hidden).
2. **Evidence.** The existing convention: every listing surface in the codebase (feed,
   profile registry, search, timelines, hashtag pages) requires `visibility='public'` —
   unlisted content is already listed nowhere by construction. R26 asserts the implemented
   behaviour (link-readable; absent from registry, feed and search; public peer stays listed).
3. **Options considered.** (a) Unlisted = owner-only (identical to private — two values with
   one meaning, a duplicate representation); (b) unlisted = link-accessible, listed nowhere
   (the standard meaning, distinct semantics, matches the existing listing convention).
4. **Decision.** The owner adopted option (b) on 2026-12-16 (WZ-AZ-08 directive §6): unlisted
   published content is accessible through its direct link; it does not appear in public
   listings, ordinary public search or discovery, public recommendations or public feeds;
   knowing a public identifier does not bypass authorisation; restrictions and privacy
   changes take effect across all read surfaces; bookmarks and notifications do not grant
   access; media and attachments must enforce the same access policy. The T-01 authoritative
   policy is preserved; no new visibility state is introduced.
5. **Rationale.** It gives "unlisted" a distinct, standard meaning consistent with every
   listing surface already in the codebase, and the owner's conditions match the implemented
   policy point for point (T-01's policy already enforces authorisation, restriction and the
   bookmark/destination rules).
6. **Consequences.** The interpretation flagged in WZ-AZ-06 is now owner-adopted policy. The
   inventory note changes from "flagged for owner review" to "adopted". No code change is
   required: the implemented behaviour and the adopted policy agree (R26 is the standing
   assertion). Media/attachments: no media surface exists yet; when built, it must enter the
   inventory and enforce the same policy (recorded requirement).
7. **Required implementation.** None for current surfaces. Future: media/attachments surfaces
   enforce this policy at build time; recommendation/creator surfaces (when built) exclude
   unlisted content from any public listing.
8. **Verification evidence.** R23–R28 (T-01 policy, incl. R26's unlisted half); the switch
   register §4.1/§4.10; `docs/security/READ-SURFACE-INVENTORY.md` surface 33 + policy notes;
   the WZ-AZ-08 directive §6 (the owner's adoption).

## D-003 — T-16: the dangling QA edit routes — implement, not retire

1. **Original question.** `GET /questions/{id}/edit` and `POST /questions/{id}` have been
   registered since WZ-37 pointing at `QaController::editForm`/`update`, which never existed.
   The router had no `method_exists` guard, so direct access raised an uncontrolled fatal
   error (HTTP 500). T-16 required an implement-or-retire decision for each route.
2. **Evidence.** The routes are wired with the standard QA middleware
   (`auth` / `auth+ratelimit+csrf`); the questions schema supports title/body edits
   (`updated_at` auto-maintains); the WZ-AZ-08 directive's Q&A area (§6.G) explicitly lists
   "Editing" among the required capabilities; `QaService` had no update method; the
   discussions module already implements the same pattern (author-only edit form + update
   route, `DiscussionController::editForm/update`).
3. **Options considered.** (a) Retire both routes (remove from the route table; the
   "exactly 41 POST routes" assertion in SecurityCompositionRegression would be updated);
   (b) implement both (service method + controller + view + tests), gated and authorised
   like every other QA write; (c) router guard only, leaving the routes dangling-but-404.
4. **Decision.** **Implement both routes** (option b), plus the router guard (which the
   directive requires regardless). Retiring would leave a product gap the directive lists as
   required; option (c) leaves dead routes registered forever — worse than either.
5. **Rationale.** The capability is enumerated in the approved product direction; the
   discussions module proves the pattern; the service, schema and middleware already exist,
   so the implementation is thin and consistent rather than novel.
6. **Consequences.** `QaService::update` (author-only, open questions only, non-empty,
   restricted not editable — T-01's convention on the write path), `QaController::editForm`
   + `update` (gated by `qa.enabled` like every other QA write), `resources/views/qa/edit.php`,
   an author edit link on the question page, the router's missing-handler guard, and tests:
   QaEngineRegression Q13–Q17 (service rules), QaEditRouteRegression Q1–Q8 (HTTP workflow +
   failure paths), RouterFailClosedRegression G1–G6 (guard properties), enforcement E33/E34
   (switch-off half). The qa.enabled route-integration assessment moves from PARTIAL to PASS.
7. **Required implementation.** As delivered in the WZ-AZ-08 stage.
8. **Verification evidence.** The four suites above, all green standalone (QaEngine 17/17,
   QaEditRoute 12/12, RouterFailClosed 7/7, enforcement 80/80); isolated aggregate 65 suites,
   0 failures (run `aed4a64296a8`); stage commit `75431a4`, CI #102 success.

**Addendum (owner, 2026-12-16, WZ-AZ-09 preamble):** one architectural detail remains protected —
**moderator restoration and ordinary author editing are separate operations.** Do not accidentally
give authors a route around the restricted-content policy. This is enforced today and asserted:
`QaService::update` resolves through `findVisible`, which returns null for a restricted question
(R11's convention), so an author's edit of a restricted question is refused (Q17); the edit form
answers the privacy-preserving 404 for anything that is not the author's open question (Q2/Q3).
The remediation path for restricted content is a moderator's audited restore — never an author
edit, and never a switch or ownership bypass.

## D-004 — T-15: the WSL claim is formally withdrawn

1. **Original question.** T-15 ("make the regression suites shell-agnostic so the WSL path is
   real") exists because the WZ-41 acceptance record claimed "tests pass on Windows and WSL from
   a fresh database," while the verified reality diverged: an A/B execution on 2026-12-15 showed
   the WSL shell failing 12 of 62 suites on environment plumbing while the identical code passed
   62/0 under Git Bash (Windows PHP) and CI (Linux) was green on the same commits. The question:
   resolve the finding — make the claim true, or correct the record.
2. **Evidence.** The A/B runs (WSL: 50 passed / 12 failed, failures on `$_ENV` population and
   `http_response_code` after output; Git Bash: 62/0 then 65/0; CI #86–#106 green throughout on
   the same code). Root cause, diagnosed: WSL PHP does not populate `$_ENV` from the process
   environment (the suites read `$_ENV['DB_*']`), and its output-buffering configuration flushes
   before `http_response_code()`, breaking the in-process HTTP simulations. The aggregate has
   since grown to 65 suites; the WSL failure set remains environmental, not code.
3. **Options considered.** (a) Make the suites shell-agnostic — a getenv fallback across the
   database-reading suites plus output buffering in the in-process HTTP suites (~12 test files),
   then re-verify under WSL; (b) formally withdraw the WSL claim and record Git Bash + CI as the
   verified paths, with the shell-agnostic fix preserved as an optional future improvement;
   (c) leave the finding open.
4. **Decision.** **(b) — formally withdraw.** The T-15 acceptance criterion explicitly allows it
   ("aggregate green under both Git Bash and WSL, **or the WSL claim formally withdrawn**"), and
   the owner's WZ-AZ-08 instruction offered the same choice.
5. **Rationale.** The withdrawal is the criterion's own clause and the minimal safe resolution.
   The fix path would touch ~12 test files to serve a third environment with no programme
   consumer: CI (Linux) already carries the non-Windows verification story, and Git Bash carries
   local development on the actual dev host. The marginal value is small; the marginal risk
   (new flakiness across 12 suites) is not. Option (c) would leave a false claim standing, which
   the programme's honesty rules forbid.
6. **Consequences.** The verified local path is Git Bash + Windows PHP; the verified
   integration path is CI (Linux, MySQL 8.0.46 + MariaDB 10.11.14). The WSL failure mode is
   recorded with its root cause so no future session mistakes it for a code regression. The
   WZ-41 acceptance claim stands corrected in the continuity record (amended in WZ-AZ-07) and
   here; historical WZ-41 reports are preserved unaltered as history. The shell-agnostic fix
   remains a recorded optional improvement — if a future programme need arises for a third
   local environment, the root cause and the fix shape are documented above.
7. **Required implementation.** Records only: this decision; the T-15 line in the master
   implementation register (resolved by withdrawal); the master gap-audit report §3/§12; the
   master completion report. No code change; no suite change.
8. **Verification evidence.** The register updates in the WZ-AZ-10 commit; CI for that commit;
   the A/B evidence above (reproducible: `bash scripts/test/run-isolated.sh` under Git Bash vs
   `wsl bash scripts/test/run-isolated.sh` — the latter's 12-suite failure set is the recorded
   environmental baseline, not a regression).

## D-005 — R-20: the Composer-managed dependency policy (vendor untracked)

1. **Original question.** Whether WriteZone should track its Composer `vendor/` directory in
   git. The directory is tracked (95 files) although `.gitignore` lists `/vendor/` — it was
   committed before the ignore rule existed, and gitignore does not untrack committed files.
   R-20 (debt register) required an owner decision; it was explicitly not to be actioned
   unilaterally.
2. **Evidence.** The phpdotenv security bump (`feb5d3c`, WZ-AZ-07) produced a 39-file vendor
   diff — the noise the tracking causes. CI already runs `composer install
   --no-interaction --no-progress --prefer-dist` before the test suites in all three jobs
   (`.github/workflows/ci.yml`), so CI never depended on the tracked copy. The WZ-AZ-12
   pre-migration inspection (2026-12-16) established: `composer.json` requires only
   `php: ^8.2` and `vlucas/phpdotenv: ^5.6`; `composer.lock` pins 6 packages; the tracked
   vendor tree matches the lock's package set; every `Dotenv` consumer resolves through the
   Composer autoloader; the test scripts touch `vendor/` only via `vendor/autoload.php`;
   `.env` (DB credentials) is environment-provisioned and gitignored, so no runtime file is
   lost by untracking.
3. **Options considered.** (a) Untrack vendor (`git rm -r --cached vendor/`) and rely on
   `composer install` from the lockfile; (b) formally adopt a vendor-committed policy and
   drop the ignore rule; (c) defer.
4. **Decision.** The owner approved **(a) — untrack vendor** on 2026-12-16 (WZ-AZ-12
   directive, decision D-005, status APPROVED): the Composer-managed dependency policy is
   adopted; `composer.json` + `composer.lock` are the authoritative dependency definitions;
   every clean development or CI environment installs with Composer; the committed vendor
   directory is not relied upon; `/vendor/` stays in `.gitignore`.
5. **Rationale.** Reproducible dependency installation, reduced repository noise, and
   consistency with the existing CI behaviour and the existing ignore rule. The tracked copy
   is a stale local artefact: the WZ-AZ-12 proof showed a from-scratch `composer install`
   regenerating 7 of the tracked vendor files with different content (Composer generator
   output drift) — the tracked state was already diverging from what the lockfile produces.
6. **Consequences.** Clean environments require a Composer installation step before tests or
   bootstrap (CI already does this; local development on the dev host keeps its physical
   vendor and gains Composer 2.11.4 with the zip extension enabled — an installation-process
   correction recorded in the WZ-AZ-12 report). Dependency updates no longer produce vendor
   diffs in commits; only `composer.lock` changes. Accidental commits of local vendor state
   are no longer possible.
7. **Required implementation.** Remove `vendor/` from the git index without deleting the
   local working copy (`git rm -r --cached vendor/`), retain `/vendor/` in `.gitignore`,
   prove reproducibility on a clean checkout BEFORE the removal, and verify with a fresh
   checkout after it: no tracked vendor files, Composer install recreates the tree,
   autoload and bootstrap succeed, the full aggregate passes, `composer audit --locked` is
   clean, and CI installs dependencies and passes. No history rewrite; no force-push; no
   dependency version changes.
8. **Verification evidence.** The WZ-AZ-12 stage report
   (`D:\WriteZone-Audit\AZ-COMPLETION\WZ-AZ-12-R20-COMPOSER-MIGRATION-REPORT.md`): the
   pre-migration inspection, the clean-checkout reproducibility proof (clone from origin,
   `composer validate --check-lock`, from-scratch `composer install` at the locked versions,
   autoload/bootstrap checks, full aggregate, `composer audit --locked`), the index removal
   diff review, and the post-commit fresh-checkout verification + CI runs.

## D-006 — WP-01: the publishing pipeline is reconciled on WritWorkflow

1. **Original question.** T-05 (WZ-AZ-13 §13, WP-01): the repository carried three
   divergent writ write paths — `WritController::store` → `WritPublisher` (instant
   publish, no version), `WritController::update` → direct `Writ::updateWhere`
   (**no version recorded at all** — live edits silently destroyed the history the
   `writ_versions` schema promises), and `WritWorkflow` (draft/edit/publish/archive
   with versions, tested but used by tests only). Which path is authoritative, and
   how do live edits become history-preserving?
2. **Evidence.** `WritWorkflow` is the tested, version-preserving path
   (`WritPublishingWorkflowRegression` 13/13, CI since WZ-31); `WritPublisher`'s
   instant-publish behaviour matches the `writs.status` DB default (`'published'`),
   so the lifecycle outcome of routing creation through the workflow
   (createDraft → publish) is identical to today's; `writ_versions` has
   `UNIQUE KEY uniq_writ_version (writ_id, version)` and cascade FKs; the PDO
   connection is a singleton, so a workflow-level transaction covers the model
   writes. The WZ-AZ-13 assessment verified all of this in source
   (`WZ-AZ-13-COMPLETE-AZ-GAP-ASSESSMENT.md` §3.C).
3. **Options considered.** (a) `WritWorkflow` authoritative, `WritPublisher` becomes
   a compatibility facade, every live edit records a version transactionally;
   (b) keep `WritPublisher` and add versioning to it (two publishing implementations,
   the duplication the debt describes); (c) retire the workflow and version nothing
   (destroys the history guarantee the schema and tests assert).
4. **Decision.** The owner approved **(a)** on 2026-12-16 (WZ-AZ-14 directive):
   `WritWorkflow` is the single business-operation boundary for draft creation,
   draft updates, publishing, live editing, archiving and approved visibility
   transitions; `WritPublisher` becomes a thin compatibility facade delegating to
   it (existing signatures and caller behaviour preserved, including mention
   notification and the single `WritPublished` event); every successful live edit
   creates an immutable version; content update and version record persist in one
   transaction — if version creation fails, the content update rolls back.
   No parallel publishing service; no new lifecycle states; T-01/D-002 access rules
   preserved.
5. **Rationale.** The workflow is the only path that already implements the
   product's stated guarantee ("an edit always creates a version, so prior content
   is never silently destroyed"); the facade route preserves every existing caller
   during migration; the transaction makes the history guarantee structural rather
   than best-effort, which is the owner's stated architectural requirement.
6. **Consequences.** `WritController::update` routes through the workflow (HTTP
   concerns stay in the controller; business rules do not duplicate); new writs
   created through the publisher carry a version-1 draft record before publishing
   (additive; the published end-state is unchanged); the version-history guarantee
   now holds for web edits, which it never did before; WP-02 (durable event bus)
   hangs off the now-unified publish path.
7. **Required implementation.** As delivered in the WZ-AZ-14 stage: workflow
   transactions, publisher facade, controller reconciliation, `PublishingPipelineRegression`
   (workflow/version/compatibility/security assertions), manifest registration,
   aggregate + CI.
8. **Verification evidence.** The WZ-AZ-14 stage report
   (`D:\WriteZone-Audit\AZ-COMPLETION\WZ-AZ-14-WP-01-PUBLISHING-PIPELINE-REPORT.md`):
   the new suite green, the existing publishing suites green, aggregate green,
   CI on the stage commit, and the repository records updated.

## D-007 — WP-02: the durable event bus is authoritative; the in-memory bus serves listeners only

1. **Original question.** T-07 (WZ-AZ-13 §13, WP-02): two event buses existed and never
   both fired — the in-memory `EventDispatcher` (production registered zero listeners) and
   the durable `domain_events` log (no producer wrote to it). Publishing produced no
   durable event and no notification path. Which bus is authoritative, and how are
   production operations connected to downstream consumers without losing events or
   duplicating them?
2. **Evidence.** The WZ-38 event store is transaction-safe by contract and dedupes on a
   UNIQUE key (idempotent re-record, proven E2/E9); the WZ-40 dispatcher drains pending
   events, honours preferences and settles failures without blocking the queue;
   `NotificationService::fromDomainEvent` dedupes notifications on the event id; the
   936 historical events were audited read-only before any change (zero dedupe duplicates,
   zero state inconsistencies, dev-era test residue mixed with real domain events).
   WP-01 had just unified the publish path, giving durable emission one place to hang.
3. **Options considered.** (a) The durable `EventStore` bus is authoritative; production
   operations record durable events inside their existing transactions; the in-memory bus
   remains for in-process listeners; extend the existing infrastructure (atomic claim,
   bounded explicit retry, stale-claim recovery, stats) — no external broker; (b) introduce
   Redis/RabbitMQ/Kafka or another external message bus; (c) keep the in-memory bus and
   add ad-hoc notification calls at each write site.
4. **Decision.** The owner approved **(a)** on 2026-12-16 (WZ-AZ-15 directive): database-
   backed event delivery on the existing `domain_events` infrastructure; transactional
   event creation (content, version and event commit or roll back together); reliable
   consumption with retries, idempotency and failure recovery; separation of concerns
   (workflows produce events; consumers handle notifications, search indexing and other
   downstream activities); **no duplicate event systems** — extend what exists unless a
   demonstrated necessity says otherwise. The 936 historical events were inspected and are
   preserved; they are not replayed automatically.
5. **Rationale.** The existing infrastructure already had the two hard properties (atomic
   transactional recording and dedupe); what it lacked was a producer, an exclusive claim,
   bounded retry and observability — all addable without new infrastructure. An external
   broker would add an operational dependency the current environment cannot reliably
   operate (§6 of the directive) for no demonstrated need.
6. **Consequences.** `WritWorkflow` emits `writ.published`/`writ.updated`/`writ.archived`
   durably inside the WP-01 transactions; the consumer side gained an atomic claim
   (`status='processing'` + `claimed_at`, via a re-runnable migration), bounded explicit
   retry (`scripts/events/retry-failed.php` — nothing retries automatically), stale-claim
   recovery and payload-free stats; the dispatch CLI recovers and reports. Follower
   fan-out, search-index consumers and the durable job runner remain later packages: event
   persistence working does not make notifications or search complete. Historical failed
   events stay failed until an operator explicitly requeues them.
7. **Required implementation.** As delivered in the WZ-AZ-15 stage: `EventStore` claim /
   recover / retry / stats; `WritEdited` + `WritArchived` contracts; workflow emission;
   claim-first dispatcher; `scripts/events/retry-failed.php`; migration
   `2026_12_16_000001_event_claim_support`; `EventBridgeRegression` (33 assertions).
8. **Verification evidence.** The WZ-AZ-15 stage report
   (`D:\WriteZone-Audit\AZ-COMPLETION\WZ-AZ-15-WP-02-DURABLE-EVENT-BUS-REPORT.md`): the
   936-event inventory, the compatibility suites green (EventArchitecture 11/11 incl. the
   pinned E1–E11 semantics), aggregate and CI on the stage commit, and the preserved
   historical count asserted by the suite.

## D-008 — WP-13: account closure preserves content; hard deletion waits for retention requirements

1. **Original question.** WP-13 (WZ-AZ-19 reconciliation, highest-priority cluster A):
   account closure requires a data-lifecycle decision. What happens to an account's
   content — writs, comments, discussions, questions, answers, reactions, bookmarks,
   memberships — when the account is closed? Hard-delete, anonymise, or preserve?
2. **Evidence.** The WZ-AZ-19 reconciliation recorded the gap ("account deletion/data
   handling lifecycle") and the dependency (closure integrity gates G/E/X). The schema
   carries ownership through `user_id` on every content table; handles and usernames are
   unique and reserved. No retention or legal requirement has been confirmed for this
   project (staging-only; no production data exists to reason about).
3. **Options considered.** (a) hard-delete the account and cascade content; (b)
   anonymise content on closure; (c) soft-close: an explicit `closed` state that blocks
   sign-in and protected access, with content preserved under the owner's name for
   ownership and audit integrity.
4. **Decision.** **(c) — soft-close with preserved content.** Closure is an explicit,
   password-confirmed, audited, one-way transition for the user (no self-service
   restoration, no automatic restoration without an approved rule). Content is
   preserved. Hard deletion is NOT introduced: the directive for this package forbids
   irreversible deletion without confirmed retention and legal requirements, and none
   are confirmed.
5. **Rationale.** Ownership integrity (the register's own closure requirement) and audit
   evidence survive soft-close; cascade deletion would destroy moderation history,
   ownership provenance and audit records, and anonymisation would rewrite content the
   platform has already acted upon. A future, explicitly approved retention decision can
   add a purge path once requirements are confirmed; the lifecycle state and audit trail
   built here are the foundation either way.
6. **Consequences.** `users.status ENUM('active','closed')` + `closed_at`; login refuses
   closed accounts with the generic failure (no enumeration); the auth middleware refuses
   closed sessions (401, session destroyed); closure destroys the session and writes an
   `account_lifecycle_audit` record; the handle stays reserved. Recovery and password
   change stamp `credentials_changed_at`, invalidating sessions authenticated before the
   change (the session-epoch pattern — no session index exists in this stack).
7. **Required implementation.** As delivered in WZ-AZ-20: the migration, `AccountService`,
   the enforcement points, the account surface, and `AccountLifecycleRegression`.
8. **Verification evidence.** The WZ-AZ-20 stage report
   (`D:\WriteZone-Audit\AZ-COMPLETION\WZ-AZ-20-WP-13-ACCOUNT-LIFECYCLE-REPORT.md`): the
   lifecycle assertions (AL series), the auth/session regression suites, aggregate and CI.

## D-009 — WP-13: PlatformAdminMiddleware wiring is deferred to WP-10 with reason

1. **Original question.** The reconciliation recorded "admin middleware wiring (implemented,
   zero routes)" as an A-domain gap and listed an "admin-wiring decision" inside WP-13.
   `PlatformAdminMiddleware` exists, is aliased `admin`, and guards nothing.
2. **Evidence.** The dashboard (`/dashboard`) is gated by `auth` + `admin.enabled` and is
   asserted by `FeatureSwitchRouteEnforcementRegression` E26 (switch off → 503 for any
   signed-in user). Wiring the permission middleware onto it would change that asserted
   contract: ordinary users would meet a permission refusal where the suite asserts a
   switch refusal. The dashboard's current contract is a switch-gated surface, not a
   permission-gated one.
3. **Options considered.** (a) wire `PlatformAdminMiddleware` onto `/dashboard` now and
   update E26; (b) defer the wiring to WP-10 (the administration-surface package) where
   the permission-gated admin surfaces are actually built; (c) leave the decision open.
4. **Decision.** **(b) — deferred to WP-10.** The dashboard's asserted contract is not
   weakened (the directive forbids weakening existing assertions), and the permission
   middleware lands with the admin surfaces that need it, as one coherent change.
5. **Rationale.** Wiring the middleware now would either break an asserted security
   behaviour (E26) or change product behaviour (ordinary users losing the dashboard)
   without a product decision behind it. Neither belongs inside an account-lifecycle
   package.
6. **Consequences.** The A-domain gap stays open and is recorded; WP-10 inherits it with
   the admin-surface scope; `PlatformAdminMiddleware` remains implemented and aliased,
   awaiting its surfaces.
7. **Required implementation.** None in WP-13 (recorded deferral).
8. **Verification evidence.** This decision record; the WP-13 report's scope section;
   E26 green throughout.

## D-010 — WP-07: one canonical tag entity; association stays content-derived; no new switch

1. **Original question.** T-11 requires the topic taxonomy entity without a duplicate tag
   engine: "single tag entity; no fourth representation". Hashtags currently have no entity
   at all — three representations exist (regex render/extract; LIKE-based listing and
   suggestions; KG hashtag edges) and the audit flags the triplication. The WZ-AZ-13
   assessment reserved a decision slot for this ("D-008 (proposed, WP-08): one tag entity
   reusing HashtagService extraction"); WZ-AZ-20's account-lifecycle decisions took D-008
   and D-009 first, so the taxonomy decision takes the next available number: D-010. Every
   earlier record that says "the D-008 decision" for taxonomy reads as this decision.
2. **Evidence.** `HashtagService::render/extractTags` (the one extractor, regex
   `#[A-Za-z0-9_]+`); `Hashtag::findWrits/search` (content LIKE scans under the
   published+public+unrestricted rule, surfaces 13/31); `UnifiedSearchService::hashtags()`
   (surface 9, its own content scan); `KnowledgeGraphService::deriveHashtagEdges`
   (extraction-fed, test-only trigger per W-2). The backfill against the dev corpus
   materialised 69 distinct tags from published public content, idempotently.
3. **Options considered.** (a) a content-tag association table maintained by the write
   path; (b) a tag entity with content-derived association (extraction stays the single
   source of membership); (c) leave the triplication and add a topics table alongside
   (the fourth representation the directive forbids).
4. **Decision.** **(b) — a tag entity (`tags`: unique canonical name, lifecycle state,
   audit) with content-derived association.** `HashtagService::extractTags` remains the
   one extractor; tags materialise lazily (ensure-on-view) and by explicit backfill
   (`scripts/tags/reconcile.php`, idempotent, public content only). No association table:
   membership stays a fact of content, so the publishing workflow's write path is not
   pulled into taxonomy scope. The name IS the canonical identifier and the URL segment
   (the existing `/hashtags/{tag}` convention); case variants stay distinct tags — no
   second normalisation, because silent merging of variants is exactly what the unique
   identifier exists to prevent.
5. **Lifecycle and discovery rules.** `active`/`archived`, moderated (the existing
   `platform.content.moderate` boundary) and audited (`tag_lifecycle_audit`). An archived
   tag is hidden from DISCOVERY (suggestions, the browse index) and never from its
   content: its page still resolves and lists the public content carrying it, with a
   notice. That is the tag analogue of unlisted content under D-002 — link-accessible,
   discoverable nowhere. Over-cap names (>100 chars) are skipped, never truncated.
6. **Switch placement.** No new switch. The register's rule is "no new switch without a
   genuine requirement"; the surfaces taxonomy extends (hashtag pages, search suggestions)
   are governed by the existing switch layout, and a taxonomy switch would fragment it
   (the W-4 discipline). The lifecycle actions run behind the existing moderation
   permission, not a switch. Asserted: `taxonomy.enabled` is an unknown key (refused),
   the nav entry carries no switch, the switch count stays 21 (G1).
7. **Consequences and multilingual note.** WP-08 (topic search) consumes the entity; H/I
   production derivation and B expertise fields hang off the chain. Extraction stays
   ASCII (`#[A-Za-z0-9_]+`) — behaviour preservation over speculative Unicode; the entity
   is UTF-8 and language-independent by design, so the approved multilingual direction
   (canonical WP-20) can extend extraction without a schema change. Translated labels are
   not separate canonical topics when that work lands (recorded now so it cannot drift).
   The search-side unification of topic results is WP-08's scope, not this package's.
8. **Verification evidence.** The WZ-AZ-21 stage report
   (`D:\WriteZone-Audit\AZ-COMPLETION\WZ-AZ-21-WP-07-TAXONOMY-REPORT.md`): `TagTaxonomyRegression`
   40/40 (TT-00…TT-16), the migration safety evidence, the aggregate and CI.

**Addendum (WZ-AZ-22 / WP-08, 2026-12-16) — case-variant identity as built.** Element 4
above says case variants remain distinct tags. The schema as built is case-insensitive:
`tags.name` inherits `utf8mb4_unicode_ci`, so the unique key treats `php` and `PHP` as the
same name — case variants share one canonical row (the first materialised spelling wins),
and the WP-08 discoverability gate matches them the same way (TS-03b/TS-05c assert both
halves). The decision is unchanged — one entity, content-derived association, the
discovery rules, no switch, no normalisation layer — and the deferrals stand; this
addendum records the built semantics so the record cannot mislead: extraction keeps case
(the vocabulary layer is case-sensitive, as before), the canonical entity is
case-insensitively unique, and search/discovery are case-insensitive (the platform-wide
convention — every search domain's LIKE is CI). The coherent reading: one lifecycle
decision governs a case-variant family. A future owner decision could move the entity to
case-sensitive identity; that would diverge from the platform's case-insensitive search
and is deliberately not taken here.

---

## D-011 - WP-11: the follower fan-out policy (WZ-AZ-27 / batch 4)

**Status:** DECIDED (implemented in WZ-AZ-27)

**Context.** WP-11's fan-out was the recorded open gap in the N domain: durable
events were recorded and consumed by the single-recipient notification path,
but a new publication told nobody who follows the author. WP-05's discipline
exists for exactly this moment: the 17-event mapping is pinned, and expansion
is a recorded decision, never a casual one. This decision is that record.

**Decision.** `writ.published` fans out to the author's followers, under these
rules (all implemented in `NotificationDispatcher::deliverToFollowers`, pinned
by the batch 4 journey suite):

1. **One event fans out.** Only `writ.published` gains the second consumer
   (`follower-notification`, alongside `notification`). Author-activity types
   (`writ.updated`, `writ.archived`) deliberately do NOT fan out: a version
   bump or a removal is not news to an audience, and fanning them out would
   train followers to ignore the channel. The recipient-based consumers for
   those events are unchanged.
2. **Recipients are active followers.** The query joins `users` on
   `status = 'active'`: a closed account receives nothing. Its follow row
   stays intact for audit (D-008) - the relationship is preserved, the
   delivery is not.
3. **The content gate is the read-surface rule.** The writ must be published,
   public and unrestricted at fan-out time (the same composition every read
   surface makes). A notification is never produced for content a recipient
   cannot see; unlisted and private publications fan out to nobody.
4. **Preferences are per recipient.** Each follower's `writ_published`
   preference is honoured individually - a mute is one user's choice, not the
   event's. The `notifications.enabled` dispatcher gate is inherited
   unchanged (WP-05).
5. **Dedupe is per recipient.** Each notification carries
   `evt:{event_id}:f{follower_id}`, so a retry of the same event cannot
   produce a duplicate (the event-level `evt:{event_id}` key belongs to the
   single-recipient consumer and is not reused).
6. **The audience is bounded and deterministic.** At most `FANOUT_LIMIT` (500)
   followers per event, oldest follow first. The platform has no queue
   infrastructure; a dispatch run processes inline, and an unbounded fan-out
   would let one large audience stall the run. The bound is recorded here so
   it is a policy, not an accident.
7. **`user.followed` stays controller-direct.** The follow notification is
   created by `FollowController` synchronously (single recipient, immediate,
   deduped on the relationship). Routing it through the bus as well would
   duplicate it under a different key; the mapping is unchanged.

**Consequences.** The ER-01a pin moves under the WP-05 discipline (the two-way
invariant ER-01d is unchanged); the N domain's recorded gap ("follower/
recipient fan-out (WP-11)") closes; batch 5's BT5-01 and batch 6's BT6-01/
BT6-02 get the consumer pattern and the fan-out events they depend on.

**Not decided here (remains open).** Real-time delivery (the N gap's second
half) - the dispatch run remains pull-based. Block/restriction interactions
with fan-out (a blocked follower) - owner-gated (OG-08), see BT4-03.

---

## D-012 - cluster 12: the dead engine stack is removed; the live feed boundary is declared (WZ-AZ-28 / batch 5)

**Status:** DECIDED and executed (WZ-AZ-28, batch 5, BT5-04)

**Context.** Reconciliation cluster 12 recorded an unused engine stack: no-op
pass-throughs, a superseded relationship engine, orphaned support classes and a
0-byte `FeedContext`, all sitting beside the LIVE feed chain (`FeedEngine` ->
`App\Ranking\*` -> `App\Feed\*`, reachable at `/` and `/writs`). The WZ-AZ-13
assessment named the harm: the dead stack "actively obscures the boundary
story" and "both claim the feed domain". BT5-04 required a recorded decision -
removed or completed deliberately - with the work following the decision.

**Decision: REMOVE the orphaned stack; the live feed boundary is declared.**
"Complete" was not a viable path: completing the Discovery/Diversity/Freshness/
Quality/Ranking pass-throughs means implementing ranking behaviour, and
relevance ranking requires owner-approved weights (WZP-PUB-03 / R-17 / OG-09,
BT5-08's gate). The dead stack's `Weight` constants (RELATIONSHIP=40,
FRESHNESS=25, ...) are NOT approved weights - completing them would smuggle an
unapproved ranking through a deletion-shaped task. Removal is the only path
that respects the owner gate.

**Removed (per-file, each verified zero-reference before removal - R-22's
no-blanket-deletion rule satisfied by verification, not assumption):**

| File | Why |
|---|---|
| `app/Engines/Feed/DiscoveryEngine.php` | no-op pass-through; discovery ranking is owner-gated (OG-09) |
| `app/Engines/Feed/DiversityEngine.php` | no-op pass-through; same gate |
| `app/Engines/Feed/FreshnessEngine.php` | no-op; the LIVE freshness processor is `App\Intelligence\Processors\FreshnessProcessor` |
| `app/Engines/Feed/QualityEngine.php` | no-op; the LIVE quality engine is `App\Intelligence\Evaluation\QualityEngine` (the name collision is itself part of the boundary confusion) |
| `app/Engines/Feed/RankingEngine.php` | no-op; collides with the LIVE `App\Ranking\Engines\RankingEngine`; ranking weights owner-gated |
| `app/Engines/Feed/RelationshipEngine.php` | superseded by the LIVE `App\Intelligence\Processors\RelationshipProcessor` used by the live pipeline |
| `app/Engines/Support/Pipeline.php` | orphaned; the live pipelines are `App\Pipeline\Pipeline` and `App\Feed\Pipeline\FeedPipeline` |
| `app/Engines/Support/Score.php` | orphaned |
| `app/Engines/Support/Weight.php` | orphaned; its constants are NOT approved ranking weights (the trap this removal closes) |
| `app/Pipeline/Stage.php` | orphaned |
| `app/Pipeline/CollectionPipeline.php` | orphaned |
| `app/Feed/FeedContext.php` | 0-byte stub (R-22 census) |

**Kept (live, verified by reference):** `app/Engines/Engine.php` (the abstract
base `FeedEngine` extends), `app/Engines/Contracts/Processor.php` (the interface
`App\Pipeline\Pipeline` and the Intelligence processors implement), and the
whole `App\Ranking\*` / `App\Feed\*` / `App\Pipeline\Pipeline` chain.

**Declared boundary:** the home/writs feed is `FeedEngine` ->
`FeedCandidateFactory` -> `App\Feed\Pipeline\FeedPipeline` (Relationship +
Freshness processors) -> `App\Ranking\Engines\RankingEngine` (recency-based
ordering - the approved behaviour; weights remain owner-gated). Nothing else
claims the feed domain.

**Consequences.** Cluster 12 closes; R-22's code/config census loses
`app/Feed/FeedContext.php`; the aggregate stays green (every removed class was
verified orphaned, and the removal is asserted structurally by the batch 5
journey suite). Documentation mentions of the dead stack become stale and are
carry-forward items for the BT6-07 documentation sweep.

---

## D-013 - T-14: the durable event store IS the work queue; no second queue, no daemon scheduler (WZ-AZ-28 / batch 5)

**Status:** DECIDED (WZ-AZ-28, batch 5, BT5-07)

**Context.** T-14 (WP-14) required a durable job runner with claim/recovery
semantics consistent with the event bus, governance for scheduled work, and a
resolution for `config/queue.php` (0 bytes, read by nothing). The capacity
record is explicit: no queue infrastructure exists, and the directive forbids
claiming production-grade asynchronous processing where only bounded synchronous
or existing event-reader processing is implemented.

**Decision: recognise and harden what exists; do not build a second queue.**

1. **The durable event store (`domain_events` + `EventStore`) is the platform's
   work queue.** Its claim protocol (atomic UPDATE-rowcount claim), stale-claim
   recovery (120 s), bounded explicit retry (operator-only, attempt ceiling,
   never automatic) and idempotent-consumer contract ARE the runner semantics
   T-14 requires. A separate queue would be a second piece of work-queue
   infrastructure competing with the authoritative one - the same anti-pattern
   the batch rules forbid for event buses, dispatchers and search.
2. **The durable job runner is the consumer framework + dispatch CLI:**
   `EventConsumers` (explicit mapping, contract validation before any consumer
   runs) + `NotificationDispatcher::run` (claim -> validate -> gate -> deliver
   -> settle) + `scripts/notifications/dispatch.php` (stale recovery, bounded
   run, exit ladder). The runner is operator-invoked; its identity is the CLI
   process; its target guard is `MigrationTargetGuard` (the established CLI
   pattern). Batch 5's derivation consumer (BT5-01) rides this runner unchanged.
3. **`config/queue.php` is resolved:** the 0-byte file carried a configuration
   shape for infrastructure that the decision rules out. It is replaced by this
   decision record (the file now documents the architecture and points here),
   so the resolution is visible at the file rather than only in a register.
4. **Scheduled work governance:** there is no daemon scheduler and none is
   planned in this batch. Scheduled work means operator-invoked, bounded runs
   (limit capped, target-guarded, explicit failure outcomes). A daemon scheduler
   would be a separate owner-approved decision with its own governance (it
   introduces always-on processes into a capacity envelope measured at ~0.8 GB
   free RAM and max_connections 20). Recorded with reason - this is the
   "decision recorded with a schedule" path of BT5-07's acceptance criterion.
5. **Runner safety is pinned, not re-invented:** claim exclusivity (ER-06),
   attempt-ceiling retry (ER-09), stale-claim recovery (ER-10) and the
   event-bridge semantics are pinned by `EventReaderRegression` and
   `EventBridgeRegression`; the batch 5 journey suite extends the coverage to
   the derivation consumer through the same claim semantics.

**Consequences.** T-14 closes as "the runner works" (the runner is the delivered
event-reader infrastructure, now carrying a second consumer) + "the scheduler
decision is recorded with its schedule". W domain's gap narrows to: scheduler
(owner-gated posture), search-index consumers (future), and the remaining
0-byte config stubs (BT6-03/07). The no-claim rule stands: bounded synchronous
and event-reader processing only.

---

## Architecture decision records

The architectural ADRs (MVC boundaries, service layer, engine layer, pipeline, feed
candidates, feed items, signals, processors, read models) are maintained in
`docs/Decisions/` as ADR-001 through ADR-009 and are not duplicated here.