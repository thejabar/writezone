# WriteZone Feature-Switch Reconciliation Register

**Canonical register.** Stage WZ-AZ-07 / WP-C of the WZ-MASTER-ROADMAP-2027 programme.
Baseline: branch `feature/wz38-knowledge-network` @ `506d10e` (CI #96 success), verified fresh
from the repository on 2026-12-16 before this register was written. This register is delivered
in the WZ-AZ-07 stage commit that follows the baseline.

It reconciles every registered feature switch against the module it governs, the routes and
controllers that enforce it, the tests that prove it, and the gaps that remain. It was produced
from a machine-collected evidence pipeline (`scripts/audit/switch-reconciliation.php`, reproducible
by re-running it; `storage/` is gitignored, so the raw JSON is a local artefact and the citations
in this register are the committed evidence) plus direct source inspection. Every assessment cites
its evidence. Nothing here is asserted from memory or from a previous report.

---

## 1. The dimension set — and a discrepancy, recorded not hidden

The WZ-AZ-07 directive requires "the thirteen dimensions already defined in the canonical project
records" and forbids inventing, renaming or silently merging them.

**Finding W-8 (governance, owner action required):** no thirteen-dimension definition exists in any
canonical record. Exhaustively searched on 2026-12-16: repository `docs/`, the WZ-39 report (the
switch system's origin), the WZ-40 and WZ-41 reports, the entire `D:\WriteZone-Audit` tree, and the
master gap-audit report. The only concrete enumeration that exists anywhere is the WZ-AZ-03
directive's §6 list, which has **fourteen** items.

The fourteen, in the directive's exact words:

1. Registration
2. Default state
3. Dependency
4. Environment handling
5. Fail-closed behaviour
6. Permission independence
7. Controller integration
8. Route integration
9. View integration
10. Write-path enforcement
11. Navigation integration
12. Audit requirements
13. Emergency disable behaviour
14. Automated tests

Until the owner resolves the count, this register audits the **fourteen-item superset**: it covers
any thirteen-item subset without dropping, renaming or merging anything. The operational definition
applied to each dimension is stated where it is first used (section 2). The discrepancy is flagged
for owner resolution in the stage report and the continuity record; it is not resolved by this
register unilaterally.

**RESOLVED 2026-12-16 (owner decision D-001, `docs/DECISIONS.md`):** the fourteen enumerated
dimensions are the operational assessment standard; the thirteen-dimensional reference is an
inconsistent count and is formally superseded. All fourteen definitions are preserved; none is
merged, renamed or removed. Subsequent registers and directives use fourteen.

## 2. Classification vocabulary and system-level assessments

Per the directive, every dimension is classified **PASS / PARTIAL / FAIL / NOT APPLICABLE (with
justification) / NOT VERIFIED**. A switch is never complete merely because its configuration entry
exists.

Dimensions 1–6, 12 and 13 are properties of the switch **system** — every switch resolves through
the same `FeatureSwitches` machinery, so each is assessed once here with test evidence, and the
per-switch entries reference it with switch-specific notes. Dimensions 7–11 and 14 are per-switch
properties of the interfaces a switch governs, and are assessed per switch.

**S1. Registration — PASS.** Every switch is registered in `config/features.php` with label,
module, description, default, and requires list. Five keys are security controls, not switchable
capabilities (`security.csrf`, `security.rate_limit`, `security.session`,
`security.output_escaping`, `security.authorisation`). Evidence: `FeatureSwitchRegression` F1
(register populated, ≥20 switches, ≥5 controls); `FeatureSwitchInterfaceIntegrationRegression` G1
(exactly 21 switches — the "24" once reported is reconciled in the master report §6.1 as a WZ-39
miscount, likely conflating the "24 tables" note in the config header).

**S2. Default state — PASS.** Resolution order, most specific first: environment override
`WZ_FEATURE_<KEY>` → recorded database state for this environment → register default
(`FeatureSwitches::resolveOwn`). Per-environment isolation is asserted (F12: one key holds
independent state per environment; a staging row does not affect the test environment). Per-switch
defaults are recorded in the section-4 matrix. Two defaults deserve explicit note:
`moderation.enabled` defaults **off** by design ("Off until the moderation workflow is delivered
and reviewed"), and `intelligence.enabled` has an **environment-driven default**
(`WRITEZONE_INTELLIGENCE_ENABLED === 'true'`) — recorded per switch, both are deliberate.

**S3. Dependency — PASS.** `requires` chains are resolved by `resolveChain`: a dependent cannot be
enabled while its dependency is disabled, and disabling a dependency pulls dependents down.
Evidence: F7 (a dependent follows its dependency down, with `reason = 'dependency'`), F8 (enabling
a dependent while its dependency is off is refused), F9 (restoring the dependency restores the
dependent). Per-switch requires lists are in the section-4 matrix.

**S4. Environment handling — PASS.** Environment overrides are visible in `state()` and write no
record (F16/F17: the override shows in `environment_override`, no `feature_switch_state` row is
written, removing the override restores the recorded state). Recorded state is environment-scoped
(S2/F12). The emergency stop is environment-driven (S8).

**S5. Fail-closed behaviour — PASS (mechanism).** Six switches carry `fails_closed => true`
(`moderation`, `creator_analytics`, `intelligence`, `recommendations`, `integrations`,
`mobile_api` — all `.enabled`); every one defaults off, asserted structurally by F13. An unknown
switch key throws rather than resolving false (F2, G2), so a typo cannot silently enable a
capability. Unreadable configuration yields an empty register, and `definition()` throws for any
key — the system fails closed through error, not through a permissive default. Switches **not**
marked fails-closed default on by design; that is the documented default-state semantics (S2), not
a fail-open defect — a default-on switch resolves off the moment a recorded state says off.

**S6. Permission independence — PASS.** `FeatureSwitches::enabled()` never takes a user; it answers
a capability question, never an authorisation one. F5 asserts structurally that no switch key names
a permission, role or grant. Controllers behind every gate still run authentication, authorisation
and policy (the E-suite's routes carry `auth`/`ratelimit`/`csrf` middleware independently of the
switch; T-01's writ access policy is untouched by switch state). `FeatureGate`'s contract states
it: availability and authorisation are different questions.

**S7. Audit requirements — PASS.** Every `FeatureSwitches::set()` writes the state row **and** an
append-only `feature_switch_audit` row (actor, previous value, new value, reason, environment,
task/incident references). `history()` reads it back. Evidence: F10 (actor, reason, environment and
task reference recorded), F11 (the previous value is recorded, not just the new one).

**S8. Emergency disable behaviour — PASS.** `WZ_FEATURE_EMERGENCY_STOP` disables every switchable
capability while leaving the five security controls running; clearing it restores the recorded
state. Evidence: F14/F15. `config/features.php` records the variable and its default (false).

## 3. Bypass-class coverage (directive §4)

For every enforced switch, the directive's eight reachability classes are covered as follows:

| Class | Coverage |
|---|---|
| Direct URLs | **Covered** — E1–E32 assert every enforced route refuses a direct request while its switch is off (503 rendered / redirect for state changes) **and produces no state change**. |
| Direct controller invocation | **Covered** — gates sit at controller entry (T-03/T-04 design) or, where the service method is itself the interface, at the service entry (the derive gate, K19). |
| API requests | **N/A — no public API exists** (`mobile_api.enabled` is registered with no surface). The read-surface inventory's "surfaces that do not yet exist" section requires every future endpoint to enter the inventory first. |
| Background jobs | **N/A — no queue exists** (`config/queue.php` is 0 bytes; no worker launches). When T-14 delivers a job runner, jobs must compose the gate; recorded as a requirement. |
| Scheduled tasks | **N/A — none exist** (same basis as background jobs). |
| Alternate navigation paths | **Covered** — G4 (navigation omits a disabled capability's entry), G5 (every navigable entry is backed by an enforced switch), and the route gates make the URL the only path. |
| Internal service calls | **Covered by convention + one remediation** — gates live at the outermost reachable interface; services stay switch-agnostic except where the service method is itself the interface (the `knowledge_graph.derive` gate, W-1/K19). No other switch-governed service has an internal caller outside its gated controller; the E-suite's no-state-change assertions prove the route path end to end. Requirement recorded: any future internal caller of a switch-governed capability composes the gate. |
| Cached or stale frontend state | **Covered/N-A** — navigation is rendered per request (`Navigation::entries` reads the switch live), views check per render (`partials/reactions.php`, `partials/navbar.php`), and no frontend caching layer exists. |

## 4. The 21-switch register

Statuses used: **RECONCILED — ENFORCED** (interface exists, gate proven at route level);
**RECONCILED — GAP REMEDIATED** (a defect found by this reconciliation was fixed and tested);
**RECONCILED — REGISTERED, NO INTERFACE** (pre-registration for a module that does not exist yet;
the gap is the product task, tracked, not a switch defect).

System dimensions (S1–S8) apply identically to all 21 switches unless a per-switch note says
otherwise; they are not repeated per switch below.

### 4.1 publishing.enabled — Publishing
- Config: `config/features.php:43` · module publishing · default **true** · requires none · not fails-closed.
- D7 Controller: **PASS** — `WritController` create (:50) and store (:61) gated since WZ-41; edit/update/delete gated by WZ-AZ-04 (T-04). index/show deliberately ungated: the archive stays readable while publishing is off ("a switch disables the action, not the archive") — asserted by EX2/EX3.
- D8 Route: **PASS** — 7 routes; the five write actions gated, the two archive reads ungated by design.
- D9 View: **N/A** — no view-level check; the controller is the decision point (a view check would be a second decision).
- D10 Write-path: **PASS** — E7 (edit form 503), E8 (update redirected, content unchanged), E9 (delete redirected, writ retained), EX2/EX3 (archive reads unaffected).
- D11 Navigation: **PASS** — two entries (Writs, New Writ), both switch-backed; G4/G5.
- D14 Tests: **PASS** — E7–E9, EX2/EX3, F14 (emergency stop uses this key), G3–G5, HttpIntegration (POST /writs 302).
- Dependents: discussions, qa, reactions, knowledge_graph.enabled, creator_os. DB: writs, writ_versions.
- **Status: RECONCILED — ENFORCED.**

### 4.2 communities.enabled — Communities
- Config: `:52` · default **true** · requires none.
- D7: **PASS** — index/createForm/show gated (WZ-41); store/join/approve/reject/setRole/removeMember/editForm/update gated (WZ-AZ-04). `leave` deliberately **not** gated — the unfollow trap principle (a capability switch must not trap a user in a membership they cannot leave), asserted by EX1.
- D8: **PASS** — 12 routes, all gated except leave (by design).
- D9: **N/A** (controller decision point). D10: **PASS** — E10–E16, EX1. D11: **PASS** — 1 nav entry.
- D14: **PASS** — E10–E16, EX1, Community Platform suite (service level), G5.
- Dependent: timelines.community. DB: communities, community_members.
- **Status: RECONCILED — ENFORCED.**

### 4.3 discussions.enabled — Discussions
- Config: `:61` · default **true** · requires publishing.enabled.
- D7: **PASS** — index/createForm/show (WZ-41); store/reply/editForm/update (WZ-AZ-04).
- D8: **PASS** — 10 routes including community-scoped create/store. D9: **N/A**. D10: **PASS** — E18–E21. D11: **PASS** — 1 nav entry.
- D14: **PASS** — E18–E21, Discussion Engine suite, G5.
- DB: discussions, discussion_replies.
- **Status: RECONCILED — ENFORCED.**

### 4.4 qa.enabled — Q&A
- Config: `:70` · default **true** · requires publishing.enabled.
- D7: **PASS** — index/unanswered/createForm/show (WZ-41); store/answer/accept/follow (WZ-AZ-04).
- D8: **PASS** (updated WZ-AZ-08/T-16) — the 2 previously dangling routes (`GET /questions/{id}/edit`, `POST /questions/{id}`) are **implemented** (decision D-003: implement, not retire — "Editing" is an enumerated Q&A capability): `QaService::update` (author-only, open questions only, restricted not editable per T-01's convention), `QaController::editForm`/`update` gated by `qa.enabled`, `qa/edit.php`, author edit link, and the router's missing-handler guard (fail-closed 404 + internal log). Proven by QaEngineRegression Q13–Q17, QaEditRouteRegression Q1–Q8, RouterFailClosedRegression G1–G6, E33/E34. All 13 routes now resolve and are gated.
- D9: **N/A**. D10: **PASS** — E22–E25. D11: **PASS** — 1 nav entry.
- D14: **PASS** — E22–E25, QaEngine suite, R20, G5.
- DB: questions, answers, question_followers.
- **Status: RECONCILED — ENFORCED** (dangling routes tracked as T-16).

### 4.5 social.follow — Following
- Config: `:79` · default **true** · requires none.
- D7: **PASS** — `FollowController::follow` gated (WZ-41). `unfollow` deliberately **not** gated — the trap principle in its original form ("removing a relationship a user already has must not be blocked by a capability switch, because that would trap them in a follow they cannot leave").
- D8: **PASS** — 2 routes; follow gated, unfollow exempt by design. D9: **N/A**. D10: **PASS** — G7 (protections unaffected while off), G8 (leaving a follow remains possible). D11: **N/A** — contextual action, no nav entry; surface reachable from profiles; controller-enforced.
- D14: **PASS** — G7/G8, MD-05..MD-10 (follow journeys), HttpIntegration follow assertions.
- DB: follows.
- **Status: RECONCILED — ENFORCED** (unfollow exempt by design).

### 4.6 reactions.enabled — Reactions
- Config: `:88` · default **true** · requires publishing.enabled.
- D7: **PASS** — `ReactionController::react` gated (WZ-AZ-04 / T-03; before that it was view-only — navigation hid the entry, the route stayed reachable).
- D8: **PASS** — 1 route. D9: **PASS** — `partials/reactions.php:19` hides the control while off; dual enforcement (view + controller) since WZ-AZ-04. D10: **PASS** — E1 (redirected, no reaction row). D11: **N/A** — contextual control, no nav entry.
- D14: **PASS** — E1, F6 (this key is the live disable/restore test key), A6 (accessible reaction control), G9.
- DB: reactions.
- **Status: RECONCILED — ENFORCED** (view-only defect class closed by WZ-AZ-04).

### 4.7 notifications.enabled — Notifications
- Config: `:97` · default **true** · requires none.
- D7: **PASS** — all five actions gated (WZ-AZ-04 / T-03): index, markRead, markOne, preferences, savePreferences.
- D8: **PASS** — 5 routes. D9: **PASS** — `partials/navbar.php:10` hides the bell while off; dual enforcement.
- D10: **PASS** — E2–E6 (503/redirect + no state change, including preferences). D11: **PASS** — nav references present.
- D14: **PASS** — E2–E6, Notification Service/Centre suites, G5.
- DB: notifications, notification_preferences.
- Recorded note: **notification creation at the dispatcher layer is not gated** while the switch is off — notifications keep being created and delivered; the listing/management surface is what the switch governs at the interface layer. Recorded (WZ-AZ-04 + inventory), not silently changed: gating creation is a delivery-policy decision.
- **Status: RECONCILED — ENFORCED** (view-only defect class closed by WZ-AZ-04; dispatcher layer recorded).

### 4.8 timelines.personal — Personal timelines
- Config: `:106` · default **true** · requires none.
- D7: **PASS** — `TimelineController::index` (:30) and `following` (:51) gated (WZ-41).
- D8: **PASS** — 2 of the controller's 3 routes gated (the third, community timeline, is governed by timelines.community). D9: **N/A**. D10: **N/A** — read-only capability, no write path.
- D11: **PASS** — 1 nav entry. D14: **PASS** — F16/F17 (this key is the environment-override test key), G5, Timeline suite (service level); route-level disabled proof added by WZ-AZ-07 (E29).
- DB: follows + writs (reads).
- **Status: RECONCILED — ENFORCED.**

### 4.9 timelines.community — Community timelines
- Config: `:113` · default **true** · requires communities.enabled.
- D7: **PASS** — `TimelineController::community` (:79) gated (WZ-41); the community's own visibility rule (canSee) decides access behind the gate — the controller does not reinterpret community visibility.
- D8: **PASS** — 1 route. D9: **N/A**. D10: **N/A** — read-only. D11: **N/A** — no dedicated nav entry (reached via community pages); controller-enforced.
- D14: **PASS** — route-level disabled proof added by WZ-AZ-07 (E30); dependency chain system-proven (F7–F9); G5.
- DB: community_members + writs (reads).
- **Status: RECONCILED — ENFORCED.**

### 4.10 knowledge_graph.enabled — Knowledge graph
- Config: `:122` · default **true** · requires publishing.enabled.
- D7: **PASS** — `KnowledgeController::related` (:34) gated via FeatureGate (WZ-41 continuation); the origin writ resolves through T-01's authoritative writ access policy, so a hidden origin 404s instead of confirming existence.
- D8: **PASS** — 1 route. D9: **N/A**. D10: **N/A** — the read panel is the surface; edge derivation is governed by knowledge_graph.derive (4.11).
- D11: **N/A** — no nav entry (the panel lives on writ pages); controller-enforced.
- D14: **PASS** — R18 (a disabled graph is refused by the gate rather than rendered empty), route-level disabled proof added by WZ-AZ-07 (E28), HttpJourney H8b (enabled-side reachability), P14–P16 (performance).
- Dependents: knowledge_graph.derive, recommendations. DB: knowledge_edges.
- **Status: RECONCILED — ENFORCED.**

### 4.11 knowledge_graph.derive — Graph derivation
- Config: `:129` · default **true** · requires knowledge_graph.enabled.
- **Finding W-1 (this stage): the switch was registered but enforced nowhere.** `KnowledgeGraphService::deriveHashtagEdges()` ran regardless of the switch — a disabled capability reachable through an internal service call. There is no route and no production caller (the only callers are tests), so no live bypass existed, but the switch was not truthful: an operator turning it off would have seen no effect.
- **Remediation (this stage):** the gate now sits at the service entry point (`deriveHashtagEdges` returns 0 before any work while the switch is off). The switch defaults on, so nothing changes until an operator turns it off. Asserted by **K19** (KnowledgeGraphRegression): off → no-op with no edge created; on → the same pair derives. Both halves discriminating, on a fresh tag no other fixture carries.
- D7: **PASS (service entry)** — no controller exists; the service method is the interface. D8: **N/A** — no route. D9: **N/A**. D10: **PASS** — derivation is the write path; gated (K19). D11: **N/A** — internal capability.
- D14: **PASS** — K19 (both directions), F7/F8/F9 (dependency chain with knowledge_graph.enabled).
- DB: knowledge_edges, writs (via HashtagService).
- **Recorded gap W-2:** the capability has **no production trigger** — "safe to run on every write" is aspirational; no production code calls it yet. When a caller is added (knowledge-graph product work), it inherits the now-enforced gate.
- **Status: RECONCILED — GAP REMEDIATED.**

### 4.12 search.enabled — Search
- Config: `:138` · default **true** · requires none.
- D7: **PASS** — `SearchController::index` (:20) gated via FeatureGate (WZ-41); a disabled search returns 503 rather than an empty result page, because an empty page is indistinguishable from a search that found nothing.
- D8: **PASS** — 1 route. D9: **N/A**. D10: **N/A** — read-only. D11: **PASS** — 1 nav entry.
- D14: **PASS** — G3 (gate refuses when disabled), G4 (nav omits), route-level disabled proof added by WZ-AZ-07 (E27), HttpJourney (enabled-side reachability), Unified Search suite.
- Recorded note: the live `/search` route uses the **legacy** `SearchService`, not `UnifiedSearchService`; the legacy path's surfaces are registered and filtered (inventory surfaces 3, 31; R4, R21). Retiring or migrating the legacy path is task T-06 — a behaviour change to scope deliberately, not a switch defect.
- **Status: RECONCILED — ENFORCED.**

### 4.13 reporting.enabled — Reporting
- Config: `:147` · default **true** · requires none.
- D7: **PASS** — `ReportController::store` (:32) gated (WZ-41): a user who cannot report because the capability is off cannot file one by posting to the route directly.
- D8: **PASS** — 1 route. D9: **N/A** (the report form renders, but the route refuses — the controller is the decision point). D10: **PASS** — route-level disabled proof added by WZ-AZ-07 (E31: redirected, no report row). D11: **N/A** — contextual action.
- D14: **PASS** — E31, M1 (report filing journey, service level), G5.
- DB: reports.
- **Status: RECONCILED — ENFORCED.**

### 4.14 moderation.enabled — Moderation
- Config: `:154` · default **FALSE** · **fails_closed true** · requires reporting.enabled · "Off until the moderation workflow is delivered and reviewed."
- D7: **PASS** — `ReportController::queue` (:87) and `action` (:109) gated (WZ-41): the queue returns 503 while off; the two different questions (availability and permission) are both enforced.
- D8: **PASS** — 2 routes, middleware `auth + ratelimit + csrf + moderate` (ContentModerationMiddleware checks `platform.content.moderate` — the route is what makes that permission boundary real).
- D9: **N/A**. D10: **PASS** — moderation actions are writes; gated at the controller (the E-suite pattern plus the default-off state exercised by HttpJourney H8: the queue is unreachable for unauthorised callers in the default state).
- D11: **PASS** — nav references present; G5-backed.
- D14: **PASS** — F13 (every fails-closed capability defaults off), HttpJourney H8 (fail-closed direct access), P12 (service-level performance measurement — see finding W-6 on its label), G5.
- DB: reports, moderated_subjects.
- Recorded observation: with moderation off (the default), **filed reports accumulate without a review surface** — that is the deliberate current state stated by the switch description, and the reason the switch is off; it becomes a delivery decision when the moderation workflow is built.
- **Status: RECONCILED — ENFORCED** (default-off by design).

### 4.15 admin.enabled — Administrative interfaces
- Config: `:217` · default **true** · requires none · "Authorisation is never delegated to this switch."
- D7: **PASS (route closure)** — no admin controller exists; the one administrative surface, `GET /dashboard`, is a closure-registered route gated inline (`routes/web.php:93-101`: auth middleware decides who may sign in; the switch decides whether the capability exists — "Neither is the other"). The audit's controller-reference scan does not see closure routes (finding W-7); the source citation is the evidence.
- D8: **PASS** — 1 route (closure), gated. D9: **N/A**. D10: **N/A** — the dashboard is a read surface.
- D11: **PASS** — the Dashboard nav entry is switch-backed (Navigation.php:66-67).
- D14: **PASS** — E26 added by WZ-AZ-07: the dashboard is refused with 503 while off **and** reachable (200) while on — the gate is a gate, not a permanent block, and the first route-level evidence for this switch in either direction.
- **Recorded gap W-3:** `/dashboard` is the **only** administrative surface that exists. Every future admin surface must gate itself; the nav entry must not outrun the enforcement.
- **Status: RECONCILED — ENFORCED.**

### 4.16–4.21 The six pre-registrations with no interface

These switches are registered for modules that do not exist yet. `FeatureSwitchInterfaceIntegrationRegression` G10 names them as having no interface — they are **not counted as integrated**, and their "integration" is blocked on the corresponding product tasks, not on the switch system. For each: D1–S6/S7/S8 apply (system); D7–D11 are **N/A (no interface exists)**; D14 is **PARTIAL** (named honestly by G10; behavioural tests are impossible until an interface exists — the gap is the product task).

| Switch | Config | Default / fails_closed / requires | Blocked on |
|---|---|---|---|
| creator_os.enabled | `:164` | true / — / publishing.enabled | T-10 (Creator OS workspace) |
| creator_analytics.enabled | `:171` | **false** / **yes** / creator_os.enabled | T-10 + analytics work (M area) |
| intelligence.enabled | `:181` | **env-driven** (`WRITEZONE_INTELLIGENCE_ENABLED`) / **yes** / none | Intelligence product work (L area); the env-driven default is the fail-closed mechanism: off unless the environment explicitly enables it |
| recommendations.enabled | `:189` | **false** / **yes** / knowledge_graph.enabled + intelligence.enabled | Recommendation work (L area); "Off until evaluation foundations exist" |
| integrations.enabled | `:199` | **false** / **yes** / none | Provider approval — governance ("Off until a provider is separately approved") |
| mobile_api.enabled | `:209` | **false** / **yes** / none | API contract approval (O area) |

**Status (all six): RECONCILED — REGISTERED, NO INTERFACE.**

## 5. Summary matrix

D1–D6/D12/D13 are system-level (S1–S8, PASS for all 21 unless noted). D7–D11, D14 per switch:

| Switch | D7 Ctrl | D8 Route | D9 View | D10 Write | D11 Nav | D14 Tests | Status |
|---|---|---|---|---|---|---|---|
| publishing.enabled | PASS | PASS | N/A | PASS | PASS | PASS | ENFORCED |
| communities.enabled | PASS | PASS | N/A | PASS | PASS | PASS | ENFORCED |
| discussions.enabled | PASS | PASS | N/A | PASS | PASS | PASS | ENFORCED |
| qa.enabled | PASS | PASS (dangling routes implemented, T-16/D-003) | N/A | PASS | PASS | PASS | ENFORCED |
| social.follow | PASS | PASS | N/A | PASS | N/A | PASS | ENFORCED |
| reactions.enabled | PASS | PASS | PASS | PASS | N/A | PASS | ENFORCED |
| notifications.enabled | PASS | PASS | PASS | PASS | PASS | PASS | ENFORCED |
| timelines.personal | PASS | PASS | N/A | N/A | PASS | PASS | ENFORCED |
| timelines.community | PASS | PASS | N/A | N/A | N/A | PASS | ENFORCED |
| knowledge_graph.enabled | PASS | PASS | N/A | N/A | N/A | PASS | ENFORCED |
| knowledge_graph.derive | PASS (service) | N/A | N/A | PASS | N/A | PASS | **GAP REMEDIATED** |
| search.enabled | PASS | PASS | N/A | N/A | PASS | PASS | ENFORCED |
| reporting.enabled | PASS | PASS | N/A | PASS | N/A | PASS | ENFORCED |
| moderation.enabled | PASS | PASS | N/A | PASS | PASS | PASS | ENFORCED (default off) |
| admin.enabled | PASS (closure) | PASS | N/A | N/A | PASS | PASS | ENFORCED |
| creator_os.enabled | N/A | N/A | N/A | N/A | N/A | PARTIAL | REGISTERED, NO INTERFACE |
| creator_analytics.enabled | N/A | N/A | N/A | N/A | N/A | PARTIAL | REGISTERED, NO INTERFACE |
| intelligence.enabled | N/A | N/A | N/A | N/A | N/A | PARTIAL | REGISTERED, NO INTERFACE |
| recommendations.enabled | N/A | N/A | N/A | N/A | N/A | PARTIAL | REGISTERED, NO INTERFACE |
| integrations.enabled | N/A | N/A | N/A | N/A | N/A | PARTIAL | REGISTERED, NO INTERFACE |
| mobile_api.enabled | N/A | N/A | N/A | N/A | N/A | PARTIAL | REGISTERED, NO INTERFACE |

No switch is FAIL. No assessment is NOT VERIFIED: every PASS cites a test or a source citation
above; every N/A carries its justification; the two PARTIAL entries carry their tracked gaps.

## 6. Findings

| ID | Finding | Disposition |
|---|---|---|
| W-1 | `knowledge_graph.derive` registered but enforced nowhere | **Remediated this stage** — service-entry gate + K19 |
| W-2 | The derive capability has no production trigger | **Closed WZ-AZ-28 / batch 5 (BT5-01, cluster 13)** — the production trigger is the derivation consumer on `writ.published` (the second recorded mapping expansion under the WP-05 discipline); the `knowledge_graph.derive` gate is inherited at the service entry point, exactly as this disposition anticipated |
| W-3 | `admin.enabled` governs only `/dashboard` (the only admin surface) | Recorded — every future admin surface must gate itself |
| W-4 | Comments, bookmarks and comment votes have **no feature switch** (they exist and are governed by T-01's access policy, auth, CSRF) | Recorded — creating switches for them is a governance decision (avoid fragmentation); not actioned |
| W-5 | The six pre-registrations have no interface | Recorded — blocked on product tasks T-10..T-14 etc., not switch defects |
| W-6 | Wz41 P12's label ("Moderation queue returns its page") measures `ModerationService::queue()` directly — service-level performance, not the gated route | Recorded — label imprecision, no security impact (route behaviour asserted by H8 + the controller gate); fix the label at next touch of that suite |
| W-7 | The audit route parser does not capture closure-registered routes (`/dashboard`) | Recorded — tool limit; the register cites source directly |
| W-8 | The directive's "thirteen dimensions" have no canonical definition; the only existing enumeration is fourteen items | **RESOLVED — owner decision D-001 (2026-12-16):** fourteen dimensions are the operational standard; the thirteen reference is formally superseded; no dimension invented, renamed or merged |
| W-9 | E26/EX3 diagnosis: the enforcement suite's server **stderr pipe filled** (undrained during the run; ~100 bytes logged per request; the ~4 KB buffer crossed at the suite's ~41st request after E26 added two), blocking the single php -S worker; EX3 then failed at connection level (code 0) | **Diagnosed and fixed this stage** — server output now logs to files (`storage/audit/`, gitignored); the application was healthy throughout (clean server logs, every request served); **no retry mechanism used**, because there was no application defect to retry over. Suite green 74/74 after the fix. |

## 7. T-03/T-04 evidence reconciliation

WZ-AZ-04 (`3b49de5`, CI #91 success) gated 25 actions and asserted them with E1–E25 + EX1–EX3
(64 assertions). Fresh inspection for this register: every gate line named in that stage is present
in the current tree (the evidence pipeline's reference scan lists them per controller), and the
enforcement suite — extended by this stage to E32 — passes 74/74. **No regression; the evidence is
preserved and reconciled.** The two view-only switches (reactions, notifications) remain
controller-enforced; the view-only tier is empty.

## 8. Final status and next actions

- **15 switches RECONCILED — ENFORCED** (13 controller-gated + admin closure route + derive service gate).
- **1 GAP REMEDIATED** (knowledge_graph.derive, W-1/K19).
- **6 REGISTERED, NO INTERFACE** (product gaps, tracked).
- **0 FAIL, 0 NOT VERIFIED.**

Next actions, in order:
1. WZ-AZ-08: **T-16** — the dangling QA edit routes (fail-closed router remediation + implement-or-retire record). qa.enabled's D8 PARTIAL closes with it.
2. WP-D task-to-domain traceability; T-15 (shell-agnostic suites or the WSL claim formally withdrawn).
3. Owner resolution of W-8 (the dimension count).
4. The module completion programme in dependency order (T-09, T-06 scoping, T-05/T-07 decisions, T-10..T-14).

**Prohibited, restated:** a switch never grants permission; a disabled capability fails closed; no
new switch without a genuine requirement; T-01's authoritative writ access policy is untouched by
any switch logic.