# WriteZone A–Z Product Completeness Register

**Authority:** WZ-MASTER-ROADMAP-2027.2
**Canonical register:** this document is the repository-resident A–Z completeness register.
**Historical origin:** carried forward verbatim from the WZ-28 A–Z Product Capability Register
(`D:\WriteZone-Audit\WZ-28\WZ-28-AZ-PRODUCT-CAPABILITY-REGISTER.md`), which remains preserved as
the audit history. Domain identifiers and definitions have not been renamed, merged or redefined.
**Status:** re-verified against the repository at `feature/wz38-knowledge-network` @ `ade8919`
by the WZ-AZ-13 complete assessment (2026-12-16); prior verification `ab200b1`/`89b9553`.

A register is a completeness control, not evidence of implementation. A domain may only become
COMPLETE when its implementation, integration, testing, security, acceptance and required review
evidence support that status.

## Maturity vocabulary (retained from WZ-28; no competing scale)

`NOT STARTED` · `DOCUMENTED` · `MINIMAL` · `PARTIAL` · `IMPLEMENTED` · `TESTED` · `CI VERIFIED` ·
`REVIEWED` · `ACCEPTED` · `BLOCKED`

Maturity never implies acceptance. The evidence column states separately what has been implemented,
tested, CI-verified, independently reviewed and accepted, because those are different states.

## Register as of 2026-12-16 (WZ-AZ-13 re-verification; baseline `ade8919`)

| Domain | Definition | Maturity | Verified evidence | Missing | Next action |
|---|---|---|---|---|---|
| A Identity & access | Authentication, authorisation, RBAC, session | PARTIAL | RBAC migrations `rbac_foundation`, `rbac_scope_uniqueness`; `AuthorizationRegression`, `SessionSecurity`, `Phase3D*` all PASS on CI. **WP-13 delivered (WZ-AZ-20):** explicit lifecycle state (`users.status`) and audited one-way closure with content preservation (D-008); password recovery via expiring, single-use, hashed tokens with an enumeration-identical response; credentials-epoch session invalidation on reset/change; lifecycle audit trail; dedicated recovery rate-limit profile; `AccountLifecycleRegression` 35/35 | hard deletion (deliberately deferred pending confirmed retention/legal requirements — D-008); object-level authorisation end to end; admin wiring of `PlatformAdminMiddleware` (deferred to WP-10 — D-009); identity-verification email flow (no mail infrastructure — unapproved dependency) | object-level authorisation end to end; admin surfaces (WP-10) |
| B Profiles | User and professional profiles | PARTIAL | `ProfileController`, `User` model, profile routes. **WP-15 delivered (WZ-AZ-26):** owner-facing profile editing (display name, bio, self-reported expertise + interests — additive guarded migration, JSON tag storage, validation + normalisation at the service boundary); a public-scope contribution summary (writs / questions / answers / discussions, query-level visibility, restricted/draft/private excluded so a count cannot leak); the object-level authorisation audit for the profile boundary (the write targets Auth::id(), never request input — cross-user modification and identifier manipulation are structurally impossible); closed-account + stale-session refusal verified; `ProfileCompletionRegression` 29/29 | privacy controls (profiles are public by design; private/field-level privacy is an owner product decision — assessed, recorded, not invented); avatar upload (no approved media infrastructure — the column exists, the upload path is deferred with its blocker recorded) | Social Graph foundations (batch 4) build on the stable profile contracts (handle identity, JSON tag representation, contribution attribution); owner decisions for privacy + media |
| C Publishing & Writs | Drafts, versions, publish, archive, visibility | PARTIAL | `WritWorkflow`/`WritPublisher`, `writ_versions` (813 rows), migration `writ_publishing_workflow`; `VerticalSlicePublishingJourneyRegression` PASS; T-01 access policy R23–R28. **T-05 CLOSED (WZ-AZ-14, D-006):** WritWorkflow is the single authoritative path; WritPublisher is a compatibility facade; every live edit records an immutable version transactionally (content + version succeed or fail together); `PublishingPipelineRegression` 39/39 incl. rollback under injected version failure. **WP-09 delivered (WZ-AZ-24):** the draft interface — save-as-draft, the owner's draft management surface (read surface 36), draft edit, publish-from-draft, archive, delete — every transition through the authoritative workflow (D-006; no direct write path), versions transactional (WP-01), T-01 conventions composed (a restricted owner draft is hidden from everyone), the publishing gate governs the whole surface; `DraftJourneyRegression` 33/33. **T-09/T-12 delivered (WZ-AZ-25):** bookmark unsave (owner-scoped, idempotent, indistinguishable response) closes the save→list→unsave loop; the saved list is the bounded, deterministically-ordered personal library (read surface 32, `LIST_LIMIT` + created_at/id ordering); the invariant holds at every destination — a bookmark is never an access grant (restricted/archived content drops from the library and its page re-authorises; unlisted stays link-accessible, listed nowhere, D-002); three independent suites (`BookmarkRegression` 16/16, `ContentLibraryRegression` 13/13, `BookmarkLibraryJourneyRegression` 12/12) | version-history view (owner-only access asserted; no public route — the WP-10 slot), rich media, scheduling, visibility matrix UI | version view (WP-10 slot); B profile completion (WP-15) next per the batch programme |
| D Discussion | Comments, replies, mentions | PARTIAL | `CommentController`, `MentionService`, `CommentVote`; `ControllerIntegration`, `HttpIntegration` PASS | thread depth bound, per-comment references | thread model hardening |
| E Communities | Community membership and lifecycle | PARTIAL | `CommunityService`, `communities`, `community_members`, governance columns (rules, decline_reason); `CommunityPlatformRegression` 15/15 PASS; E10–E17 enforcement. **Timeline CLOSED (WZ-AZ-17, WP-04):** the community timeline renders the community's actual discussions/questions under the authoritative visibility rules (public / community-visible to active members / author-only), query-level authorisation, restriction filters, composite cursor pagination; `CommunityTimelineRegression` 36/36; membership never widens writ visibility (the query has no writ source at all) | community-level content moderation, rules display/enforcement beyond the column, community analytics | remaining E requirements assessed independently; status stays PARTIAL |
| F Q&A | Questions and answers | CI VERIFIED | `QaService`, `questions`, `answers`, `question_followers`, accepted answers; `QaEngineRegression` PASS on CI | expertise signals | after A |
| G Social Graph | Follow relationships | PARTIAL | `FollowController` follow + unfollow; `MultiDomainJourneyRegression` PASS | relationship types, privacy, integrity | after Stage 7 |
| H Content Graph | Content relationships and provenance | PARTIAL | `writ_versions`, `knowledge_edges`, `KnowledgeGraphService` | provenance/citation edges beyond hashtag derivation | Stage 5 extension |
| I Knowledge Graph | Entities, topics, relationships | CI VERIFIED | **was NOT STARTED at WZ-28**; `knowledge_edges` + `KnowledgeGraphService` + `KnowledgeGraphRegression` PASS on CI #57–#62. **WP-07 delivered (WZ-AZ-21, T-11, D-010):** the canonical tag entity (`tags`: unique name, active/archived lifecycle, moderated + audited transitions; association stays content-derived through the one extractor — no fourth representation); lazy reconciliation + idempotent backfill; topic browse surface 35; lifecycle routes behind the existing moderation boundary; `TagTaxonomyRegression` 40/40. Search-side topic results are WP-08's scope | 2-hop UI navigation; production derivation (reconciliation cluster 13; the W-2 production trigger is still absent) | WP-08 (topic search) next; 2-hop UI and production derivation after |
| J Search & discovery | Search surfaces | CI VERIFIED | **T-06 CLOSED (WZ-AZ-16):** `UnifiedSearchService` is the authoritative search service over 7 domains (users, writs, discussions, questions, answers, communities, hashtags), viewer-aware at query level; the live `/search` route delegates to it; the legacy 3-domain `SearchService` is retired (deleted; its only production caller migrated); `SearchMigrationRegression` 27/27 incl. access rules, lifecycle and switch; `UnifiedSearchRegression` 13/13. **WP-08 delivered (WZ-AZ-22):** the hashtags domain is the topic domain over the canonical WP-07 entity — membership content-derived through the one extractor (D-010), visibility composed in the source scan WHERE clause, archived topics gated by the entity (CI identity, D-010 addendum), results bounded and name-ordered; query-length bound added; `TopicSearchRegression` 35/35 | relevance ranking beyond recency, full pagination, semantic search | ranking needs documented weights (owner-approved, WZP-PUB-03); pagination is the dead-engine-stack adjacent decision |
| K Feeds & recommendation | Personal and discover feeds | CI VERIFIED | `TimelineService` (following/discover/profile, cursor pagination), `Writ::feed()` visibility fixed; `TimelineRegression` PASS on CI #60 | personalisation, diversity, transparency, ranking | after recommendation data foundations |
| L Creator OS | Creator workspace and tools | PARTIAL | `WritWorkflow` publishing history — real and CI-verified but **test-only** (no production route uses it; WZ-AZ-13 grep-confirmed); `creator_os.enabled` registered with no interface; no workspace controller/service/model/view/route | the entire workspace: calendar, Master Content, variants, entitlements (T-10 NOT STARTED) | WP-07 after WP-01 (authoritative pipeline) |
| M Intelligence layer | AI classification, enrichment | PARTIAL | `LabController`, `PythonClassificationClient` (17 assertions), `A25/A26/A27` suites; `config/intelligence.php`. WZ-AZ-13 stub census: 13 zero-byte files under `app/Intelligence/` (six analyzer/report stub pairs + `Signals/QualitySignal.php`; the root `bootstrap/container.php` is also empty); `intelligence.enabled` gates nothing; lab routes carry no auth (F7, deferred with recorded reason) | stub resolution (implement or remove deliberately — WP-13), AI safety governance, summarisation | safety before capability; WP-13 |
| N Notifications | Notification delivery | CI VERIFIED | `notifications` table extended, `NotificationService`, `DomainEvents`, scoped dismissal; `NotificationServiceRegression` PASS on CI #58; preferences UI delivered. **WZ-AZ-18 / WP-05:** the durable event reader — explicit event-to-consumer mapping pinned against the vocabulary, payload contract validation before any consumer runs, notification creation gated by `notifications.enabled` (the recorded open finding closed), read-only operational status CLI; `EventReaderRegression` 33/33 | follower/recipient fan-out (WP-11), real-time delivery | WP-11 fan-out after the journey integration |
| O Trust & moderation | Reporting, moderation, appeals | CI VERIFIED | `reports`, `moderation_actions`, `moderated_subjects`; `ReportingModerationRegression` and the restricted-read assertions in `IntegratedJourneysRegression` pass on CI | appeals workflow (policy first), abuse detection | appeal policy, then abuse detection |
| P Reputation | Reputation and recognition | NOT STARTED | none | all | after O; abuse resistance designed first |
| Q Organisation / WZ-CORP | Corporate identity and governance | BLOCKED | `docs/Corporate` design baseline only | owner decision | owner decision — unchanged from WZ-28 |
| R Administration | Administrative control centre | PARTIAL | RBAC admin surfaces; `FeatureSwitches` API with working audit history (125 rows); WZ-AZ-13 correction: `/dashboard` **exists** (auth + `admin.enabled` gate, WZ-41 St9) but renders a stub view; `PlatformAdminMiddleware` implemented and aliased but attached to zero routes | role administration UI, content administration, real dashboard content, switch-admin UI over the existing API, admin middleware wiring (WP-10) | WP-10 |
| S Analytics | Platform analytics | NOT STARTED | `domain_events` is a durable, queryable event log with a claim protocol; no analytics surface reads it | every analytics surface | analytics surfaces reading the event log |
| T APIs & integrations | Public API, webhooks, versioning | PARTIAL | internal routes only; no versioned API | public API, webhooks, versioning | approve scope first |
| U UX & accessibility | Responsive, accessible interface | PARTIAL | `AccessibilityAssuranceRegression` covers every delivered view: labels, accessible names, heading order, empty states, CSRF | keyboard-only traversal and contrast measurement remain unmeasured | keyboard and contrast audit |
| V Multilingual | i18n, l10n, RTL, Unicode | MINIMAL | **Moved NOT STARTED → MINIMAL by WZ-AZ-13 on new repository evidence:** a real, tested, CI-green Unicode/language foundation exists under the Intelligence stack — `A25LanguageFoundationRegression` (20 reserved language slots, unique codes, English default/active, Urdu reserved), `A26LanguageTextRegression` (Arabic/Chinese tokenisation through a shared processor), `A27LanguageSentenceRegression` (19 assertions incl. Arabic question boundaries and Chinese full-width punctuation). Placeholder language resources are deliberately empty (correct behaviour) | product-level i18n entirely: UI string localisation, RTL layout, user language preference, locale formatting; framework selection (D-009 when WP-15 starts) | WP-15 after the framework decision; the analysis foundation is reusable |
| W Workflow & automation | Background and scheduled jobs | PARTIAL | durable `domain_events` store with claim protocol (936 historical rows preserved); **T-07 CLOSED (WZ-AZ-15):** the durable bus is authoritative — publish/edit/archive emit events inside the WP-01 transactions, consumers claim atomically, bounded explicit retry (`scripts/events/retry-failed.php`), stale-claim recovery, payload-free stats; `EventBridgeRegression` 33/33; `MigratorRetryRegression`. `config/queue.php` remains **0 bytes** — there is still no queue or scheduler | durable runner (T-14/WP-14), scheduler, fan-out consumer policy (who is notified about what), search-index consumers | WP-14 after the search/timeline packages |
| X Security & privacy | Security controls | PARTIAL | CSRF, XSS, session, rate-limit suites PASS; CI secret handling | **R13D-07 open HIGH**; retention, isolation | R13D-07 owner exposure-window review |
| Y Reliability & infra | Observability, DR, capacity | PARTIAL | CI green on both engines | observability, backup/restore testing, capacity | tested restore procedure |
| Z Extensibility | Modular boundaries | PARTIAL | MVC + engines | plugin boundaries, dev docs | document; do not build speculatively |

**Totals: COMPLETE 0 · ACCEPTED 0 · REVIEWED 0 · CI VERIFIED 6 · PARTIAL 16 ·
NOT STARTED 2 · BLOCKED 1 · MINIMAL 1 (26).**

The movement since the first version of this register, all within WZ-39:
- **O Trust & moderation** moved PARTIAL → CI VERIFIED: reporting, a moderation queue, four audited
  actions, reversible restriction, and read-surface enforcement at every surface.
- **R Administration** gained the feature-switch control system, with audit history.
- **S Analytics** gained a durable event store with a claim protocol, which is the only honest
  analytics foundation: a queryable log of what happened.
- **I Knowledge Graph** kept CI VERIFIED and gained derivation plus traversal, both asserted.
- **V Multilingual** and **P Reputation** remain NOT STARTED. **Q WZ-CORP** remains BLOCKED on the
  owner decision.

No domain is COMPLETE and none is claimed to be.

The WZ-AZ-13 movement (2026-12-16, complete re-assessment at `ade8919`):
- **V Multilingual** moved NOT STARTED → MINIMAL: the A2.5/A2.6/A2.7 suites are current,
  CI-green repository evidence of a Unicode/language foundation; product-level i18n remains
  unstarted, so MINIMAL — not higher — is the honest state.
- Every other status holds. Evidence and next-action columns were refreshed against source:
  C (three divergent write paths confirmed), E (community timeline renders an empty list),
  L (version-history backend is test-only), M (thirteen 0-byte stubs censused), R (dashboard
  route exists but is a stub; admin middleware unwired), W (queue-config evidence corrected —
  `config/queue.php` is 0 bytes). The full assessment, dependency map and the WZ-AZ-14+
  work-package register are in
  `D:\WriteZone-Audit\AZ-COMPLETION\WZ-AZ-13-COMPLETE-AZ-GAP-ASSESSMENT.md`.

## Traceability

A–Z domain → product module → task → code → test → CI → review → acceptance is maintained in
`docs/WZ-39-MASTER-GAP-AUDIT.md` and in the task register. Domains O, P, R and S changed most
recently: O moves to Stage 7 delivery, R to the feature-switch control system, S gains an event
foundation, and I/K/J/N reach CI VERIFIED for the first time in WZ-38.