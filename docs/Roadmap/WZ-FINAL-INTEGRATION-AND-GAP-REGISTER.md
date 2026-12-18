# WriteZone — Final Integration and Gap Register

**WZ-AZ-29 / batch 6.** The cross-domain integration assessment (directive §6) and the consolidated outstanding-gap register (§7). The seams are the programme's wiring diagram; the gaps are what remains, with their gates. Companion to `WZ-FINAL-AZ-IMPLEMENTATION-STATUS.md`.

---

## 1. The ten seams (source → destination, contract, boundary, evidence)

### Seam 1 — Publishing → event bus → event reader → notifications
- **Contract:** `WritWorkflow` records `writ.*` events inside the state-change transaction (WP-02); `EventConsumers::MAPPINGS` decides what an event means; `NotificationDispatcher` claims → validates the contract → gates on `notifications.enabled` → delivers → settles.
- **Data flow:** writ state change + `domain_events` row commit together; the dispatch CLI claims atomically; notifications are deduped (`evt:{event_id}`, per-recipient fan-out keys) and preference-gated.
- **Access boundary:** a notification's destination re-checks the T-01 policy at render time (`NotificationLinks`); a notification is never an access grant.
- **Failure behaviour:** a failing consumer marks the event failed with the attempt counted; bounded retry is operator-only; stale claims recover (120 s).
- **Integration tests:** `EventReaderRegression` (ER-01…ER-16), `EventBridgeRegression`, `WritPublicationEventRegression`, the batch 4/5/6 journey suites.
- **Remaining limitation:** real-time delivery (pull-based dispatch CLI only); dispatch throughput ~56 ms/event bounded-synchronous (recorded, not claimed production-grade).

### Seam 2 — Publishing → taxonomy → derivation → related-content discovery
- **Contract:** publish (public+unrestricted) → the `derivation` consumer (BT5-01) → `KnowledgeGraphService::deriveHashtagEdges` (gate: `knowledge_graph.derive` at the service entry; content gate: published+public+unrestricted at derivation time) → shared-topic edges → `relatedContent` hydration (T-01 composed).
- **Data flow:** hashtags extracted from content (the one extractor, D-010); peers scanned bounded (200); edges idempotent (exists-before-link); traversal bounded (MAX_DEPTH 3, ≤ 50 hydrated).
- **Access boundary:** private/unlisted/restricted publications are not processed; restricted peers never surface (R15/R16/R18).
- **Integration tests:** `KnowledgeGraphRegression` (K1–K19), `KnowledgeIntelligenceJourneyRegression` KI-01/02, `TagTaxonomyRegression` TT-16.
- **Remaining limitation:** derivation re-parses peer content in PHP (bounded; the WZ-39 finding stands); provenance edges are owner-gated (BT5-03).

### Seam 3 — Profile → Social Graph → community participation
- **Contract:** the profile is the identity anchor (handle, attribution); follows key on `Auth::id()`; community membership keys on the same identity; contribution attribution is author-column based.
- **Data flow:** profile → follow → the following timeline + fan-out; profile → community join → the community timeline + community analytics.
- **Access boundary:** a relationship and a membership are never access grants (the batch 4 invariant, asserted at every destination).
- **Integration tests:** `SocialCommunityJourneyRegression` (SJ-01…07), `MultiDomainJourneyRegression`, `ProfileCompletionRegression`.
- **Remaining limitation:** the private-join HTTP seam (recorded batch 4; needs an owner-confirmed design).

### Seam 4 — Search → topic discovery → authorised content access
- **Contract:** `UnifiedSearchService` is the only search surface; 7 domains; every domain query composes visibility at the query level (query-level predicates, never retrieve-then-filter).
- **Data flow:** query → per-domain scans with the restriction filter + visibility predicates → bounded, deterministically ordered results.
- **Access boundary:** private/draft/restricted/unlisted content is absent by construction; topic discovery honours the tag entity's lifecycle (D-010).
- **Integration tests:** `UnifiedSearchRegression`, `TopicSearchRegression` (TS-01…TS-20), `SearchMigrationRegression`, `UserSearchExposureRegression`.
- **Remaining limitation:** no semantic search (out of approved scope — recorded BT5-08); ranking weights owner-gated (OG-09).

### Seam 5 — Bookmark → personal library → authorised content access
- **Contract:** a bookmark is never an access grant (the batch 2 invariant, held at every destination); the library composes the T-01 policy at the query level.
- **Data flow:** save → the owner's library list (T-01-composed) → unsave (owner-scoped, idempotent).
- **Access boundary:** content that becomes restricted/private after saving drops out of the library (re-authorisation at read time).
- **Integration tests:** `BookmarkRegression`, `ContentLibraryRegression`, `BookmarkLibraryJourneyRegression` (BL-01…08).
- **Remaining limitation:** none recorded beyond the shared seams.

### Seam 6 — Community membership → discussion visibility → moderation
- **Contract:** `CommunityService::canSee` (public or active member) gates the community; discussions/questions carry their own visibility (public/community/private) composed per row; the community timeline is a UNION with per-branch rules; moderation restriction excludes at the query level.
- **Data flow:** join (public → active; private → requested → approved) → member-only content becomes visible → moderation restricts it back out.
- **Access boundary:** membership never widens writ visibility (the timeline has no writ source); restricted community content drops out everywhere (BT4-07's enforcement).
- **Integration tests:** `CommunityTimelineRegression` (CT-01…16), `CommunityPlatformRegression`, `PlatformOperationsJourneyRegression` PB-03.
- **Remaining limitation:** community-level moderation beyond the platform boundary (recorded, WZ-PUB-02); the private-join seam (§3).

### Seam 7 — Account lifecycle → profile, relationships, bookmarks, notifications
- **Contract:** the WP-13 chokepoint (auth middleware) refuses closed accounts and stale sessions at every authenticated surface; D-008 preserves content; the fan-out excludes closed accounts.
- **Data flow:** closure → session destruction → every authenticated surface 401s → the content survives (preserved) → relationships survive for audit → notifications stop (active-follower resolution).
- **Access boundary:** a closed account cannot act anywhere; its public content remains publicly readable per D-008 (the content rules, not the account state, govern visibility).
- **Integration tests:** `AccountLifecycleRegression` (AL-01…19), batch 3/4/5/6 closed-account journeys (PC-09, PB closed-account checks, SJ-05, KI-01c).
- **Remaining limitation:** hard deletion waits for retention/legal direction (D-008).

### Seam 8 — Feature switches → service entry points → frontend behaviour
- **Contract:** a switch's nav entry and its controller gate are the same key (G5); a disabled capability is unreachable by direct route (G3), absent from navigation (G4), and its protection is unaffected (G7).
- **Data flow:** DB state → env override → register default (fails closed); `FeatureGate::require` returns 503; `Navigation::entries` filters.
- **Access boundary:** a switch never grants permission (the register's first rule); controls are not switchable.
- **Integration tests:** `FeatureSwitchInterfaceIntegrationRegression` (G1–G10), `FeatureSwitchRouteEnforcementRegression` (EX-suite), `FeatureSwitchRegression` (F1–F19).
- **Remaining limitation:** `intelligence.enabled` gates no production path (recorded — the Python boundary has no production caller by design); the switch-admin UI is WP-10 scope.

### Seam 9 — Reporting → moderation → restricted-content enforcement
- **Contract:** `ReportingService` (rate-limited, reason-checked) → the moderation queue (permission-gated) → four audited actions → `moderated_subjects` → the restriction filter composed into every read surface at the query level.
- **Data flow:** report → queue (grouped by subject) → restrict/restore/dismiss/escalate → the subject drops out of every surface (hidden from everyone, T-01) → restoration returns it.
- **Access boundary:** restriction is hidden from everyone including the author; every action carries the moderator identity + reason; the history is append-only.
- **Integration tests:** `ReportingModerationRegression` (R1–R22), the restricted-read assertions in `IntegratedJourneysRegression`, the per-batch restricted-content journeys (CT, SJ-04, KI-02).
- **Remaining limitation:** appeals implementation (owner-gated); community-level moderation beyond the platform boundary (recorded).

### Seam 10 — Intelligence processing → consent, visibility, provenance
- **Contract:** the two governance boundaries (local analysis; the gated Python classification service); the derivation consumer's content gate (published+public+unrestricted at derivation time); payload minimisation (identifiers, never content).
- **Data flow:** events → consumers (derivation gate first) → edges (never content) → notifications via the link contract; the Python boundary is constructed, fail-closed and caller-less.
- **Access boundary:** private/unlisted/restricted content never reaches intelligence processing (the D-011 precedent composed at the consumer); consent/configuration is the governance document's §2.
- **Integration tests:** `KnowledgeIntelligenceJourneyRegression` KI-01, `PythonClassificationClientRegression` (18 assertions), `IntelligenceLabRegression`.
- **Remaining limitation:** the Python boundary's production caller (F7's open half — capability-first ruled out); real-time anything (no queue infrastructure).

---

## 2. The consolidated gap register (everything outstanding, with its gate)

| # | Gap | Domain | Gate / owner | Evidence |
|---|---|---|---|---|
| 1 | Email verification / mail infrastructure | A, P (reputation precondition 1) | OG-05-adjacent governance class; owner decision | recorded in the reputation design §2 |
| 2 | Block/restrict + appeals implementation | G, O | OG-08 (Trust/Safety authority UNASSIGNED) | BT4-03/BT4-09 assess/record |
| 3 | Profile privacy controls | B | owner product decision (profiles are public by design) | BT3-06 |
| 4 | Avatar/media upload | B | OG-06-adjacent (media infrastructure unapproved) | BT3-04 |
| 5 | Provenance/citation edges | H | content-model decision (owner/product) | BT5-03 |
| 6 | Ranking weights / leaderboards | J, K, S | OG-09 (WZP-PUB-03) | BT5-08 |
| 7 | Multilingual framework | V | OG-12 | BT5-09 |
| 8 | W-4 switch governance (comments/bookmarks/votes) | W/R | OG-13 | BT6-08 |
| 9 | R13D-07 security exposure review | X | owner-side + specialist review + independent assurance | unchanged; never self-closed |
| 10 | Independent reviewer appointment | every REVIEWED/ACCEPTED claim | OG-10 | 0 PR reviews programme-wide |
| 11 | Specialist appointments (WZP-01.4) | governance-wide | OG-11 | UNASSIGNED |
| 12 | Private-community join-request HTTP seam | E | owner-confirmed design (the gate predates batch 4) | recorded BT4-07 |
| 13 | Creator OS workspace | L | T-10 (product decision) | the switch is registered; no surface |
| 14 | Public API | T | WZP-API-01/02 (approved consumers required) | routes/api.php is the pinned no-API guard |
| 15 | Browser-level accessibility verification | U | browser dependency (measured a11y) | recorded |
| 16 | Multilingual product i18n | V | OG-12 | BT5-09 |
| 17 | Daemon scheduler / async processing | W | owner decision + capacity | D-013 records the posture |
| 18 | Production DR/monitoring/scalability | Y | R-18 / WZP-OPS-01 (hosting decisions) | BT6-03/04/05 deliver the local/staging evidence |
| 19 | Role administration UI / dashboard content | R | WP-10 | the middleware carries its first attachment (analytics) |
| 20 | Real-time notification delivery | N | owner-side | pull-based dispatch only |
| 21 | WZ-CORP (organisation domain) | Q | owner direction | BLOCKED |
| 22 | Platform-wide object-level authorisation | X | per-batch audits are scope-bounded; completion needs the review leg | the §8 assurance status document |

**The register's honest summary:** 22 named gaps, every one carrying its gate. None is hidden inside a "complete" claim; none was implemented without its owner decision.