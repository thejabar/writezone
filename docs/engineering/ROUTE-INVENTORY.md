# WriteZone Consolidated Route and API Inventory

**Canonical route record.** Stage WZ-AZ-09 / WP-D. Generated 2026-12-16 from
`routes/web.php` by `scripts/audit/route-inventory.php` (reproducible; the raw JSON is a local
artefact under the gitignored `storage/`), then enriched with the feature-switch, domain,
authorisation and test mappings. Baseline: `feature/wz38-knowledge-network` @ `375aa2f`
(CI #103 success).

**API and admin route files (WZ-AZ-29 / BT6-03 adjudication):** `routes/admin.php`
and `routes/auth.php` were REMOVED (0-byte, inert — the bootstrap loads only
`routes/web.php` — and referenced by no code). `routes/api.php` is RETAINED as a
0-byte placeholder by adjudication: its emptiness is the pinned no-API guard
(PC-15 in `ProfileCompletionRegression`), and deleting it would remove that
guard.

**Counts: 101 routes — 49 GET, 52 POST** (the POST count is pinned by
`SecurityCompositionRegression`: "Exactly 52 POST routes are registered"). One closure handler
(`GET /dashboard`); the remaining 100 are array handlers. Re-verified with
`scripts/audit/route-inventory.php` after the WZ-AZ-29 / BT6-01 analytics routes and
BT6-10 community-analytics route.

**Route names:** this codebase registers routes anonymously (no named-route mechanism exists),
so the name column is structurally empty — recorded, not omitted.

**API and admin route files:** `routes/api.php`, `routes/admin.php` and `routes/auth.php` are
**empty placeholders (0 bytes)**. There is no versioned public API (domain T; debt R-11) and no
separate admin route table (admin surfaces live in `web.php`). Their emptiness is an inventory
finding, not a parsing gap.

**Status vocabulary:** ACTIVE = the route resolves to an existing handler and its enforcement is
asserted. Dangling = registered but the handler is missing (none since T-16; the router's
missing-handler guard now fails closed with a 404 + internal log, asserted by
RouterFailClosedRegression G2).

**Switch column:** the feature switch governing the route's capability, or "—" with the
enforcement that applies. "Public by design" routes are listed with their enforcement in the
findings (§F2) — a public route is not an unprotected route when its query or policy enforces
the boundary.

---

## A — Identity & access

| Method | Path | Handler | Middleware | Switch | Enforcement / tests | Status |
|---|---|---|---|---|---|---|
| GET | /login | AuthController::showLogin | guest | — | public form; SecurityComposition guest boundary | ACTIVE |
| POST | /login | AuthController::login | guest, ratelimit, csrf | — | rate-limit login profile (5-attempt); CSRF; HttpIntegration session flows; SessionSecurity | ACTIVE |
| GET | /register | AuthController::showRegister | guest | — | public form | ACTIVE |
| POST | /register | AuthController::register | guest, ratelimit, csrf | — | register profile; duplicate rejection (ControllerIntegration); HttpIntegration | ACTIVE |
| POST | /logout | AuthController::logout | auth, ratelimit, csrf | — | HttpIntegration logout + session invalidation; SessionSecurity | ACTIVE |
| GET | /password/forgot | AccountController::showForgot | — | — | WZ-AZ-20 / WP-13: public recovery request; AL-13 identical response for known/unknown addresses (no enumeration) | ACTIVE |
| POST | /password/forgot | AccountController::sendForgot | ratelimit, csrf | — | password_recovery profile (5/900s, IP); AL-18 rate-limit refusal; AL-13/AL-14 HTTP flow | ACTIVE |
| GET | /password/reset | AccountController::showReset | — | — | WZ-AZ-20 / WP-13: recovery completion form; token in the link only | ACTIVE |
| POST | /password/reset | AccountController::sendReset | ratelimit, csrf | — | expiring single-use hashed token (AL-04/05/06); AL-14c redirect to sign-in | ACTIVE |
| GET | /account | AccountController::showAccount | auth | — | WZ-AZ-20 / WP-13: account surface (status, password, closure); AL-17 auth-gated; closed accounts refused by AuthMiddleware (AL-15b) | ACTIVE |
| POST | /account/password | AccountController::changePassword | auth, ratelimit, csrf | — | current-password verified; credentials epoch invalidates other sessions (AL-07/16) | ACTIVE |
| POST | /account/close | AccountController::closeAccount | auth, ratelimit, csrf | — | D-008 soft-close: explicit, password-confirmed, audited, one-way; content preserved (AL-08/09/10/11) | ACTIVE |

## B — Profiles

| Method | Path | Handler | Middleware | Switch | Enforcement / tests | Status |
|---|---|---|---|---|---|---|
| GET | /@{handle} | ProfileController::show | — | — | public profile; Phase3D missing-profile 404 (body + no leakage); registry query excludes restricted/unpublished (R3). **WZ-AZ-26 / WP-15:** renders self-reported expertise/interests + a public-scope contribution summary (read surface 37); counts are query-level, restricted/draft/private excluded | ACTIVE |
| GET | /profile/edit | ProfileController::editForm | auth | — | WZ-AZ-26 / WP-15: the owner's profile edit form; auth-gated; edits the authenticated user only (no handle/user parameter) | ACTIVE |
| POST | /profile/edit | ProfileController::update | auth, ratelimit, csrf | — | WZ-AZ-26 / WP-15: owner-scoped profile save (targets Auth::id(), never request input — a forged user field cannot redirect the write); identity/auth columns outside the update set; validation errors re-render; PC-02/07/08/14 | ACTIVE |

## C — Publishing & Writs (incl. bookmarks and reactions)

| Method | Path | Handler | Middleware | Switch | Enforcement / tests | Status |
|---|---|---|---|---|---|---|
| GET | / | HomeController::index | — | — | public home; renders the FeedService feed (domain K entry); HttpJourney reachable | ACTIVE |
| GET | /writs | WritController::index | — | — | public archive by design; EX2 (readable while publishing off) | ACTIVE |
| GET | /writs/create | WritController::create | auth | publishing.enabled | FeatureGate; E-suite pattern; HttpIntegration. **WZ-AZ-24 / WP-09:** the form offers Save Draft alongside Publish (formaction, JS-free); the draft goes through the authoritative workflow | ACTIVE |
| GET | /writs/drafts | WritController::drafts | auth | publishing.enabled | WZ-AZ-24 / WP-09: the owner's draft management surface (read surface 36); owner-keyed listing composing the T-01 restriction convention; registered BEFORE /writs/{id} (router order); DJ-01/02/07 | ACTIVE |
| GET | /writs/{id} | WritController::show | — | — | T-01 authoritative policy (viewableByPublicId); R23–R28; EX3; HttpIntegration XSS-escaped show | ACTIVE |
| GET | /writs/{id}/edit | WritController::edit | auth | publishing.enabled | gate + WritPolicy ownership; E7 | ACTIVE |
| POST | /writs | WritController::store | auth, ratelimit, csrf | publishing.enabled | gate; HttpIntegration create 302 | ACTIVE |
| POST | /writs/{id}/update | WritController::update | auth, ratelimit, csrf | publishing.enabled | gate + ownership; E8 + EX; Phase3D ownership | ACTIVE |
| POST | /writs/{id}/delete | WritController::delete | auth, ratelimit, csrf | publishing.enabled | gate + ownership; E9 + EX; Phase3D ownership | ACTIVE |
| POST | /writs/draft | WritController::storeDraft | auth, ratelimit, csrf | publishing.enabled | WZ-AZ-24 / WP-09: draft save through WritWorkflow::createDraft (D-006 — no direct write path; version 1 in the same transaction, WP-01); empty refused; DJ-01/09/11 | ACTIVE |
| POST | /writs/{id}/publish | WritController::publish | auth, ratelimit, csrf | publishing.enabled | WZ-AZ-24 / WP-09: publish-from-draft through WritWorkflow::publish (one-way; durable event in the transaction); policy ownership + workflow re-check; refusal redirects to the neutral page; DJ-04/06/10 | ACTIVE |
| POST | /writs/{id}/archive | WritController::archive | auth, ratelimit, csrf | publishing.enabled | WZ-AZ-24 / WP-09: archive through WritWorkflow::archive (the test-only trigger becomes a production path; durable writ.archived event); policy ownership + workflow re-check; DJ-05/06 | ACTIVE |
| POST | /writs/{id}/react | ReactionController::react | auth, ratelimit, csrf | reactions.enabled | gate (T-03) + T-01 viewability; E1; ReactionEngine; A6 | ACTIVE |
| GET | /bookmarks | BookmarkController::index | auth | — (no switch; W-4) | T-01 per-viewer policy; R22/R27; HttpJourney reachable | ACTIVE |
| POST | /bookmarks/{id} | BookmarkController::store | auth, ratelimit, csrf | — (no switch; W-4) | T-01 policy at save (back door closed, R27); Phase3D idempotency (1062); HttpIntegration actor scoping | ACTIVE |
| POST | /bookmarks/{id}/delete | BookmarkController::destroy | auth, ratelimit, csrf | — (no switch; W-4) | WZ-AZ-25 / T-09: owner-scoped idempotent unsave (Bookmark::remove keys on user_id); response indistinguishable (existing/absent/invalid identical); a bookmark is never an access grant; BookmarkRegression BM-01..04, BookmarkLibraryJourneyRegression BL-04/07/08 | ACTIVE |

## D — Discussion (writ comments, replies, votes)

| Method | Path | Handler | Middleware | Switch | Enforcement / tests | Status |
|---|---|---|---|---|---|---|
| POST | /writs/{id}/comments | CommentController::store | auth, ratelimit, csrf | — (no switch; W-4) | T-01 viewability at the target writ; ControllerIntegration validation; HttpIntegration | ACTIVE |
| POST | /comments/{id}/reply | CommentController::reply | auth, ratelimit, csrf | — | T-01 policy via the target writ; HttpIntegration | ACTIVE |
| GET | /comments/{id}/edit | CommentController::edit | auth | — | CommentPolicy ownership; 403 for non-owners | ACTIVE |
| POST | /comments/{id}/update | CommentController::update | auth, ratelimit, csrf | — | CommentPolicy ownership; HttpIntegration/Phase3D unchanged-on-denial | ACTIVE |
| POST | /comments/{id}/delete | CommentController::delete | auth, ratelimit, csrf | — | CommentPolicy ownership; Phase3D unchanged-on-denial | ACTIVE |
| POST | /comments/{id}/upvote | CommentVoteController::upvote | auth, ratelimit, csrf | — (no switch; W-4) | HttpIntegration forged-target handling | ACTIVE |
| POST | /comments/{id}/downvote | CommentVoteController::downvote | auth, ratelimit, csrf | — | HttpIntegration | ACTIVE |

## E — Communities (incl. community and standalone discussions)

Domain note: the register's D "Discussion" covers writ comments (section D); community and
standalone discussions live here under E with this note.

| Method | Path | Handler | Middleware | Switch | Enforcement / tests | Status |
|---|---|---|---|---|---|---|
| GET | /communities | CommunityController::index | — | communities.enabled | public listing; canSee() decides visibility; C1/CP-11/CP-12 | ACTIVE |
| GET | /communities/create | CommunityController::createForm | auth | communities.enabled | gate + auth | ACTIVE |
| POST | /communities | CommunityController::store | auth, ratelimit, csrf | communities.enabled | gate (T-04); E10; HttpJourney create | ACTIVE |
| GET | /communities/{id} | CommunityController::show | — | communities.enabled | gate + canSee(); 404-not-403 concealment; C4/CP-06 | ACTIVE |
| GET | /communities/{id}/edit | CommunityController::editForm | auth | communities.enabled | gate + canManage; E16 | ACTIVE |
| POST | /communities/{id} | CommunityController::update | auth, ratelimit, csrf | communities.enabled | gate + canManage; E17 | ACTIVE |
| POST | /communities/{id}/join | CommunityController::join | auth, ratelimit, csrf | communities.enabled | gate; E11; CP-03/CP-04/CP-05 | ACTIVE |
| POST | /communities/{id}/leave | CommunityController::leave | auth, ratelimit, csrf | — deliberately ungated | trap principle (a switch must not trap a membership); EX1; CP-13/CP-14 | ACTIVE |
| POST | /communities/{id}/approve | CommunityController::approve | auth, ratelimit, csrf | communities.enabled | gate; service re-checks authority; E12; C5/C6/CP-08/CP-09 | ACTIVE |
| POST | /communities/{id}/reject | CommunityController::reject | auth, ratelimit, csrf | communities.enabled | gate; E13; C7 | ACTIVE |
| POST | /communities/{id}/role | CommunityController::setRole | auth, ratelimit, csrf | communities.enabled | gate; owner cannot be demoted; E14; C8/C9 | ACTIVE |
| POST | /communities/{id}/remove | CommunityController::removeMember | auth, ratelimit, csrf | communities.enabled | gate; E15 | ACTIVE |
| GET | /discussions | DiscussionController::index | — | discussions.enabled | gate; visibility SQL; D11 | ACTIVE |
| GET | /discussions/create | DiscussionController::createForm | auth, ratelimit | discussions.enabled | gate; HttpJourney | ACTIVE |
| POST | /discussions | DiscussionController::store | auth, ratelimit, csrf | discussions.enabled | gate (T-04); E18; HttpJourney | ACTIVE |
| GET | /discussions/{id} | DiscussionController::show | — | discussions.enabled | gate; findVisible; 404-not-403; R9/D8 | ACTIVE |
| GET | /discussions/{id}/edit | DiscussionController::editForm | auth, ratelimit | discussions.enabled | gate + author-only; D6 | ACTIVE |
| POST | /discussions/{id} | DiscussionController::update | auth, ratelimit, csrf | discussions.enabled | gate + author-only (service); E21/D7 | ACTIVE |
| POST | /discussions/{id}/reply | DiscussionController::reply | auth, ratelimit, csrf | discussions.enabled | gate; E19; D2/D3/D10 | ACTIVE |
| GET | /communities/{id}/discussions | DiscussionController::index | — | discussions.enabled | gate + community canSee(); D1 | ACTIVE |
| GET | /communities/{id}/discussions/create | DiscussionController::createForm | auth, ratelimit | discussions.enabled | gate | ACTIVE |
| POST | /communities/{id}/discussions | DiscussionController::store | auth, ratelimit, csrf | discussions.enabled | gate; community rules enforced by the service | ACTIVE |

## F — Q&A (incl. community questions)

| Method | Path | Handler | Middleware | Switch | Enforcement / tests | Status |
|---|---|---|---|---|---|---|
| GET | /questions | QaController::index | — | qa.enabled | gate; visibility SQL; R12 | ACTIVE |
| GET | /questions/unanswered | QaController::unanswered | — | qa.enabled | gate; restriction enforced; R20 | ACTIVE |
| GET | /questions/create | QaController::createForm | auth, ratelimit | qa.enabled | gate; HttpJourney | ACTIVE |
| POST | /questions | QaController::store | auth, ratelimit, csrf | qa.enabled | gate; E22; HttpJourney | ACTIVE |
| GET | /questions/{id} | QaController::show | — | qa.enabled | gate; findVisible; R11; 404-not-403 | ACTIVE |
| GET | /questions/{id}/edit | QaController::editForm | auth, ratelimit | qa.enabled | gate (T-16) + author-only + open-only; T-01 convention on restricted; Q1/Q2/Q3; E33 | ACTIVE |
| POST | /questions/{id} | QaController::update | auth, ratelimit, csrf | qa.enabled | gate (T-16) + QaService::update (author, open, restricted-denied); Q6/Q7/Q8; Q13–Q17; E34 | ACTIVE |
| POST | /questions/{id}/answer | QaController::answer | auth, ratelimit, csrf | qa.enabled | gate; E23; Q2/Q8 | ACTIVE |
| POST | /questions/{id}/accept | QaController::accept | auth, ratelimit, csrf | qa.enabled | gate; service authorises against the question; E24; Q3/Q4/Q5/Q12 | ACTIVE |
| POST | /questions/{id}/follow | QaController::follow | auth, ratelimit, csrf | qa.enabled | gate; E25; Q9 idempotency | ACTIVE |
| GET | /communities/{id}/questions | QaController::index | — | qa.enabled | gate + community canSee(); Q1 (CQ integration) | ACTIVE |
| GET | /communities/{id}/questions/create | QaController::createForm | auth, ratelimit | qa.enabled | gate | ACTIVE |
| POST | /communities/{id}/questions | QaController::store | auth, ratelimit, csrf | qa.enabled | gate | ACTIVE |

## G — Social Graph

| Method | Path | Handler | Middleware | Switch | Enforcement / tests | Status |
|---|---|---|---|---|---|---|
| POST | /follow/{id} | FollowController::follow | auth, ratelimit, csrf | social.follow | gate (WZ-41); MD-05..MD-10; G7/G8; self-follow refused | ACTIVE |
| POST | /unfollow/{id} | FollowController::unfollow | auth, ratelimit, csrf | — deliberately ungated | trap principle (original form); idempotent; MD-08/MD-09 | ACTIVE |
| GET | /@{handle}/followers | FollowController::followers | — | social.follow (controller gate, G3) | **WZ-AZ-27 / BT4-01:** the follower list; public data under the existing follow convention (no new access rule); bounded (50) + deterministic (newest relationship first); unknown handle 404; SJ-01a/c/d/e/g | ACTIVE |
| GET | /@{handle}/following | FollowController::following | — | social.follow (controller gate, G3) | **WZ-AZ-27 / BT4-01:** the following list; same convention; the profile entries disappear while the switch is off (G4 discipline); SJ-01b/f/g/h | ACTIVE |

## I — Knowledge Graph

| Method | Path | Handler | Middleware | Switch | Enforcement / tests | Status |
|---|---|---|---|---|---|---|
| GET | /writs/{id}/related | KnowledgeController::related | — | knowledge_graph.enabled | gate (503 not empty panel, R18); origin resolves through the T-01 policy (hidden origin 404s); relatedContent enforces restriction; R15/R16; E28; HttpJourney H8b | ACTIVE |
| GET | /tags | TagController::showIndex | — | — (no switch; D-010 placement) | WZ-AZ-21 / WP-07: topic discovery over the canonical tag entity; active tags only, deterministic order, bounded; public read surface 35; TT-09 | ACTIVE |
| POST | /tags/{id:[1-9][0-9]*}/archive | TagController::archive | auth, ratelimit, csrf, moderate | — | WZ-AZ-21 / WP-07: moderation boundary (`platform.content.moderate`, the moderation queue's permission); audited; archived = hidden from discovery, never from content (D-010); TT-10 | ACTIVE |
| POST | /tags/{id:[1-9][0-9]*}/restore | TagController::restore | auth, ratelimit, csrf, moderate | — | WZ-AZ-21 / WP-07: the reverse transition, audited; TT-11 | ACTIVE |

## J — Search & discovery

| Method | Path | Handler | Middleware | Switch | Enforcement / tests | Status |
|---|---|---|---|---|---|---|
| GET | /search | SearchController::index | — | search.enabled | gate (503 not empty page); results visibility-safe; G3/G4; S-suite; R4/R5/R19/R21; E27. **WZ-AZ-16 / WP-03:** delegates to UnifiedSearchService (7 domains, viewer-aware at query level); optional `type` filter (whitelist, narrows only); legacy SearchService retired. **WZ-AZ-22 / WP-08:** the hashtags domain is the topic domain over the canonical entity (visibility in the source scan; entity discoverability gate; bounded + name-ordered); query-length bound; TopicSearchRegression TS-01…TS-20 | ACTIVE |
| GET | /hashtags/{tag} | HashtagController::show | — | — (no switch; query rules) | findWrits: published+public+unrestricted (R6); IntegratedJourneys J8. **WZ-AZ-21 / WP-07:** resolves through the canonical tag entity (lazy reconciliation, D-010); an archived tag still resolves with a notice — hidden from discovery, never from content (TT-08) | ACTIVE |

## K — Feeds & recommendation

| Method | Path | Handler | Middleware | Switch | Enforcement / tests | Status |
|---|---|---|---|---|---|---|
| GET | /timeline | TimelineController::index | auth | timelines.personal | gate; discover feed visibility; R8 | ACTIVE |
| GET | /timeline/following | TimelineController::following | auth | timelines.personal | gate; follows-based visibility; R8; T-suite | ACTIVE |
| GET | /communities/{id}/timeline | TimelineController::community | auth | timelines.community | gate + community canSee() (service is the single authority); R8. **WZ-AZ-17 / WP-04:** now renders the community's actual discussions/questions under the authoritative visibility rules (query-level authorisation, restriction filters, composite cursor `created_at\|kind\|id`); previously an empty items collection | ACTIVE |

## M — Intelligence layer

| Method | Path | Handler | Middleware | Switch | Enforcement / tests | Status |
|---|---|---|---|---|---|---|
| GET | /lab | LabController::index | auth | — | **WZ-AZ-28 / BT5-06 (F7 auth half closed):** authenticated local-analysis surface (the product-purpose decision: removal was the alternative, not chosen); LOCAL text analysis only (no Python service call, no DB write); anonymous access 401 (KI-04a–c); IntelligenceLab suites | ACTIVE |
| POST | /lab | LabController::index | auth, ratelimit, csrf | — | auth (F7) + lab rate-limit profile (RateLimitMiddleware "Lab analyze shares lab profile"); CSRF | ACTIVE |
| POST | /lab/analyze | LabController::analyze | auth, ratelimit, csrf | — | auth (F7) + lab profile; CSRF; JSON contract; PythonClassificationClient suites cover the (caller-less) remote boundary | ACTIVE |

## N — Notifications

| Method | Path | Handler | Middleware | Switch | Enforcement / tests | Status |
|---|---|---|---|---|---|---|
| GET | /notifications | NotificationController::index | auth | notifications.enabled | gate (T-03); recipient only; read-state not mutated by GET (NotificationHttpSemantics); N7 | ACTIVE |
| POST | /notifications/read | NotificationController::markRead | auth, ratelimit, csrf | notifications.enabled | gate; E3 | ACTIVE |
| POST | /notifications/{id}/read | NotificationController::markOne | auth, ratelimit, csrf | notifications.enabled | gate; actor-scoped (foreign id = no-op); E4 | ACTIVE |
| GET | /notifications/preferences | NotificationController::preferences | auth | notifications.enabled | gate; E5 | ACTIVE |
| POST | /notifications/preferences | NotificationController::savePreferences | auth, ratelimit, csrf | notifications.enabled | gate; E6; preference decides delivery, never permission | ACTIVE |

## O — Trust & moderation

| Method | Path | Handler | Middleware | Switch | Enforcement / tests | Status |
|---|---|---|---|---|---|---|
| POST | /report/{id} | ReportController::store | auth, ratelimit, csrf | reporting.enabled | gate; subject resolved by public_id (no forged numeric id); M1 | ACTIVE |
| GET | /moderation | ReportController::queue | auth, ratelimit, csrf, **moderate** | moderation.enabled (default OFF) | gate + ContentModerationMiddleware (platform.content.moderate); HttpJourney H8 fail-closed | ACTIVE |
| POST | /moderation/{id} | ReportController::action | auth, ratelimit, csrf, **moderate** | moderation.enabled | gate + middleware; service records the action | ACTIVE |

## R — Administration

| Method | Path | Handler | Middleware | Switch | Enforcement / tests | Status |
|---|---|---|---|---|---|---|
| GET | /dashboard | (closure) | auth | admin.enabled | inline FeatureGate (the closure route the controller scan never sees); E26 both directions; currently a signed-in landing surface with NO admin data — see finding F8 | ACTIVE |

---

## Findings (WP-D §4 categories)

**F1. Dangling routes: NONE.** Both historical danglers (the QA edit routes) were implemented in
T-16; the router's missing-handler guard (WZ-AZ-08) makes any future dangling registration fail
closed (404 + internal diagnostic log) instead of 500 — asserted by RouterFailClosedRegression
G2.

**F2. Public-by-design routes and their enforcement:** `/` (feed visibility rules, R2),
`/@{handle}` (registry rules, R3; missing-profile 404), `/communities`, `/communities/{id}`
(canSee()), `/discussions*`, `/questions*` (visibility SQL + restriction), `/search`
(search.enabled gate), `/hashtags/{tag}` (query rules, R6), `/writs`, `/writs/{id}` (T-01
policy), `/writs/{id}/related` (gate + T-01 origin policy), `/lab` (local analysis only),
`/login`, `/register` (guest middleware). A public route is not an unprotected route where its
query or policy enforces the boundary; each is asserted in the cited suite.

**F3. Routes without a feature switch (recorded, no switch exists for the capability):** home,
profile, writs index/show (archive principle — EX2/EX3), bookmarks and comment/vote paths
(W-4: switch creation is a governance decision, not actioned), hashtag page (query rules),
`/lab` (local analysis; `intelligence.enabled` governs Python-service operations, which have no
production caller — F7). No route bypasses a switch that exists for its capability: the E-suite
(E1–E34) proves every enforced switch refuses its routes when off.

**F4. Duplicate routes: none detected** (79 unique method+path pairs; the POST count is pinned
at 41 by SecurityCompositionRegression). Parser limit recorded: the inventory script keys
routes by method+path, so a duplicate would overwrite — the POST pin catches POST duplicates;
GET duplicates would be caught only by route-level tests.

**F5. Unprotected state-changing routes: none.** Every POST carries `auth + ratelimit + csrf`
(SecurityComposition's 139 assertions enumerate each), except the guest-suffixed auth routes
which carry `guest + ratelimit + csrf`.

**F6. Empty route files:** `api.php`, `admin.php`, `auth.php` are 0-byte placeholders. The API
domain (T) has no versioned surface (debt R-11); when one is built, every endpoint enters this
inventory and the read-surface inventory first (the inventory's "surfaces that do not yet exist"
rule).

**F7. `intelligence.enabled` — capability-level finding (recorded, remediation deferred with
reason):** the switch ("Approved AI operations through the Python service boundary") is
registered but not wired to the capability entry. `PythonClassificationClient` exists and is
tested (18 assertions) but has **no production caller**; the fail-closed construction gate is
`config/intelligence.php` via `PythonClassificationClientFactory` (returns null on invalid or
disabled config — the same `WRITEZONE_INTELLIGENCE_ENABLED` env var the switch default reads).
Unlike the derive gate (W-1: default ON, safely gateable at the service entry, K19), gating the
client entry now would break its transport suite, which constructs with explicit configuration.
Remediation belongs to the Intelligence product work (domain M, WZ-AZ-14 onward): wire the
caller AND compose the gate together, preserving the suite's explicit-config path. Recorded as
a tracked gap, not a live bypass (no route or production path reaches the capability).

**F7 status (WZ-AZ-28 / batch 5):** the finding had two halves. The LAB AUTH half is CLOSED
(BT5-06: all three lab routes now carry `auth`; anonymous access is refused — the Intelligence
Studio is an authenticated surface; the product-purpose decision and the recorded reasoning are
in the route section above and in `docs/Intelligence/GOVERNANCE.md`). The PYTHON CLIENT WIRING
half remains OPEN BY DESIGN: wiring a production caller without an approved capability
requirement would be capability-first, which the governance document rules out. The client
stays constructed, gated, fail-closed and caller-less until an approved capability requires it.

**F8. `/dashboard` — forward requirement recorded:** the route is gated by `auth + admin.enabled`
and currently renders a signed-in landing surface with **no admin data** (verified: the view is
a welcome message + a create-writ link). `admin.enabled` governs availability, never permission
(the switch's own description: "Authorisation is never delegated to this switch"). When admin
data is added to this surface, an explicit admin authorisation check must be composed with the
switch — recorded so the nav entry can never outrun enforcement (register finding W-3).

**F9. Management-only functionality exposure:** `/moderation*` requires the `moderate`
middleware (ContentModerationMiddleware checks `platform.content.moderate`) behind auth — the
permission boundary is the middleware, and the route is what makes it real (WZ-38 Stage 7
comment, verified intact). No management surface is reachable by an ordinary authenticated user
beyond the dashboard landing (F8).

**F10. Response-convention deviations: none found.** Not-found answers are 404 with
privacy-preserving bodies (concealment); disabled capabilities answer 503 (FeatureGate) or
redirect (void actions); the router's missing-handler guard answers 404 (F1); the central error
boundary keeps production errors generic (ErrorHandlerRegression).

---

## Cross-references

- Feature-switch mapping: `docs/engineering/FEATURE-SWITCH-RECONCILIATION.md` (authoritative
  for switches; this inventory's switch column cites it).
- Read-surface enforcement: `docs/security/READ-SURFACE-INVENTORY.md` (authoritative for read
  surfaces; R1–R28 assert them).
- Traceability: `docs/engineering/MASTER-IMPLEMENTATION-REGISTER.md` (task → chain).
- T-16 evidence: `D:\WriteZone-Audit\AZ-COMPLETION\WZ-AZ-08-T16-QA-ROUTE-REPORT.md`.