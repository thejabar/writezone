# Read-Surface Inventory

**WZ-41 continuation, Stage 3.** This is the systemic control for the defect that has
now occurred three times: **a newly introduced read surface escaped an existing
restriction boundary.**

- WZ-39: `Writ::feed()` and `Hashtag::findWrits()` had no visibility filter.
- WZ-39: `DiscussionService::findVisible()` and `QaService::findVisible()` were added
  later and never composed the restriction filter.
- WZ-41: the same two services were missed again when the community surfaces were
  added.

The pattern is consistent and worth naming: **defence is drawn at the boundary that
exists when it is drawn, and a surface added afterwards inherits nothing.** The fix is
not another fix; it is this inventory, and the rule that a new surface is not accepted
until it appears here with a regression test.

## The rule

A surface is a way a user retrieves content. Every surface in this inventory must, at
acceptance:

1. Name its **visibility authority** — the one service or rule that decides who may see
   this content type. There is exactly one per content type and no surface may hold a
   second opinion.
2. Name its **restriction enforcement** — how a moderated restriction is applied in
   the query itself, not in a view or a controller after the fact.
3. Carry **automated regression coverage** asserting restricted content does not
   appear, from a fresh database.

A successful database query is not evidence that content is safe to display. Only the
negative assertion is.

## Inventory

| # | Surface | Content type | Retrieval service | Visibility authority | Restriction enforcement | Regression coverage |
|---|---|---|---|---|---|---|
| 1 | Home timeline | writ | `Writ::feed()` | published + public | NOT EXISTS on moderated_subjects | TimelineRegression T3; FrontendIntegrationRegression F2 |
| 2 | Writs index | writ | `Writ::byUser()` / index | published + public + ownership | NOT EXISTS on moderated_subjects | FrontendIntegrationRegression F1/F2 |
| 3 | Writ search | writ | `Writ::search()` | published + public | NOT EXISTS on moderated_subjects | UnifiedSearchRegression S2 |
| 4 | Unified search — writs | writ | `UnifiedSearchService::writs()` | published + public | restrictionFilter('w.id','writ') | UnifiedSearchRegression S2 |
| 5 | Unified search — discussions | discussion | `UnifiedSearchService::discussions()` | discussion visibility SQL | restrictionFilter('d.id','discussion') | CommunityDiscussionQaIntegration S1/M2 |
| 6 | Unified search — questions | question | `UnifiedSearchService::questions()` | question visibility SQL | restrictionFilter('q.id','question') | CommunityDiscussionQaIntegration S1 |
| 7 | Unified search — answers | answer | `UnifiedSearchService::answers()` | question visibility joins through | restrictionFilter('a.id','answer') | UnifiedSearchRegression S12/S13 |
| 8 | Unified search — communities | community | `UnifiedSearchService::communities()` | public or active membership | n/a — membership is the authority | CommunityDiscussionQaIntegration S1 |
| 9 | Unified search — topics (hashtags domain) | writ | `UnifiedSearchService::topics()` (WZ-AZ-22 / WP-08: the domain key stays 'hashtags' by contract; membership stays content-derived through the one extractor, D-010) | published + public, composed in the source scan WHERE clause before counting/ordering/limiting; the canonical entity gates discoverability (archived names removed by one batched CI query; unmaterialised tags stay discoverable — lazy reconciliation) | restrictionFilter('writs.id','writ') on source writs; results bounded by the per-domain limit and ordered by name | ReadSurfaceInventoryRegression R19; TopicSearchRegression TS-01…TS-20 |
| 10 | Following timeline | writ | `TimelineService::following()` | follows + published + public | PUBLISHED_AND_PUBLIC constant | TimelineRegression J2/J3 |
| 11 | Discover timeline | writ | `TimelineService::discover()` | published + public | PUBLISHED_AND_PUBLIC constant | TimelineRegression T1/T2 |
| 12 | Profile timeline | writ | `TimelineService::profile()` | published + public | PUBLISHED_AND_PUBLIC constant | TimelineRegression T10 |
| 13 | Hashtag surface | writ | `Hashtag::findWrits()` | published + public | NOT EXISTS on moderated_subjects | IntegratedJourneysRegression J8 |
| 14 | Discussion list | discussion | `DiscussionService::listVisible()` | discussion visibility SQL | NOT EXISTS on moderated_subjects | CommunityDiscussionQaIntegration D1 |
| 15 | Discussion detail | discussion | `DiscussionService::findVisible()` | discussion visibility SQL | NOT EXISTS on moderated_subjects | CommunityDiscussionQaIntegration D1/D4/M2 |
| 16 | Discussion replies | reply | `DiscussionService::replies()` | parent discussion visibility | inherited via findVisible gate | DiscussionEngineRegression |
| 17 | Question list | question | `QaService::listVisible()` | question visibility SQL | NOT EXISTS on moderated_subjects | QaEngineRegression |
| 18 | Question detail | question | `QaService::findVisible()` | question visibility SQL | NOT EXISTS on moderated_subjects | CommunityDiscussionQaIntegration Q1 |
| 19 | Answers | answer | `QaService::answers()` | question visibility via findVisible | inherited via findVisible gate | QaEngineRegression |
| 20 | Unanswered questions | question | `QaService::unanswered()` | published + visibility SQL | NOT EXISTS on moderated_subjects | QaEngineRegression; ReadSurfaceInventoryRegression R20 |
| 21 | Community discovery | community | `CommunityService::discover()` | public or active membership | n/a — membership is the authority | CommunityDiscussionQaIntegration C1 |
| 22 | Community profile | community | `CommunityService::find()` + canSee() | canSee() is the single authority | n/a | CommunityDiscussionQaIntegration C4 |
| 23 | Community members | member | `CommunityService::members()` | canSee() | n/a | CommunityDiscussionQaIntegration C9 |
| 24 | Moderation queue | report | `ModerationService::queue()` | manage role via assertCanManage | n/a | ReportingModerationRegression |
| 25 | Notification centre | notification | `NotificationService::page()` | recipient only | n/a | NotificationCentreRegression N7 |
| 26 | Linked activity | mixed | `NotificationLinks::for()` | resolved via owning service | subject lookup | FrontendIntegrationRegression F4/F5 |
| 27 | Knowledge graph — related content | writ | `KnowledgeGraphService::relatedContent()` | published + public, and the same NOT EXISTS restriction filter composed in the hydration query. **WZ-AZ-28 / BT5-02:** the surface now renders the hop structure and carries the per-item next-hop entry — the graph is navigable hop by hop, and every hop resolves its origin through the authoritative T-01 policy (a hidden origin is a 404); the traversal stays bounded (MAX_DEPTH, retrieval ≤ 50) | none beyond visibility | ReadSurfaceInventoryRegression R15; KnowledgeIntelligenceJourneyRegression KI-02a–h |
| 28 | Knowledge graph — traversal (ids) | identifiers | `KnowledgeGraphService::related()` | n/a — identifiers only, deliberately not a read surface | none | ReadSurfaceInventoryRegression R16 (asserts it does not leak content) |
| 29 | Knowledge graph — edges | mixed | `KnowledgeGraphService::edges()` | none — edge metadata only, no content | none | ReadSurfaceInventoryRegression R17 (asserts no content field) |
| 30 | Writ page — related panel | writ | `KnowledgeController::related` → relatedContent() | the origin writ resolves through the surface-33 policy (hidden origin → 404); related items inherit surface 27 | knowledge_graph.enabled | HttpJourneyRegression; ReadSurfaceInventoryRegression R28 |
| 31 | Hashtag suggestions (model surface) | writ | `Hashtag::search()` (WZ-AZ-16: the legacy `SearchService` wrapper was retired with the unified search migration; the model method remains and is asserted directly. WZ-AZ-21 / WP-07: suggestions exclude tags whose entity is archived — discovery hides them, content does not change, D-010) | published + public | NOT EXISTS on moderated_subjects; archived-tag filter via `TagService::isDiscoverable` | ReadSurfaceInventoryRegression R21; TagTaxonomyRegression TT-07 |
| 32 | Content library (bookmark list) | writ | `Bookmark::forUser()` (WZ-AZ-25 / T-12: the personal library — bounded to `LIST_LIMIT`, deterministic created_at/id ordering) | the authoritative writ access policy per viewer: the viewer's own writ in any state, or anyone's published public/unlisted writ | NOT EXISTS on moderated_subjects | ReadSurfaceInventoryRegression R22/R27; ContentLibraryRegression CL-01..10; BookmarkLibraryJourneyRegression BL-02/03/06 |
| 33 | Writ detail page | writ | `WritController::show` → `Writ::viewableByPublicId()` | the authoritative writ access policy: owner any state; published public/unlisted anyone; restricted hidden from everyone | NOT EXISTS on moderated_subjects inside the policy | ReadSurfaceInventoryRegression R23–R26, R28; HttpJourneyRegression (nonexistent writ 404) |
| 34 | Community timeline | discussion/question | `TimelineService::community()` (WZ-AZ-17 / WP-04) | each row's own authoritative visibility rule: public, or community-visible to an ACTIVE member of that community, or private to its author; not removed; community access via `canSee()` at the controller | restriction NOT EXISTS per subject type, composed at query level | CommunityTimelineRegression CT-01…CT-16 |
| 35 | Topic index | tag entity | `TagService::activeTags()` (WZ-AZ-21 / WP-07) | the tag entity's lifecycle only: active tags, deterministic order, bounded; the index lists tag identities, never content — each entry navigates to the tag page, whose content rules are surfaces 13's | none needed (no content in the query); archived tags absent by rule (D-010) | TagTaxonomyRegression TT-06/TT-09 |
| 36 | Draft management (owner's drafts) | writ (draft) | `Writ::draftsFor()` (WZ-AZ-24 / WP-09) | the owner's own drafts only (the query is keyed by user_id; auth-gated; publishing-gated); a moderated restriction hides the draft from everyone including the author (the T-01 convention composed at query level) | restriction NOT EXISTS on moderated_subjects, composed in the listing query | DraftJourneyRegression DJ-01/02/08 |
| 37 | Public profile (/@{handle}) | user + published content | `ProfileController::show` (WZ-AZ-26 / WP-15) | public user identity (handle, display name, bio, avatar, self-reported expertise/interests — claims, not credentials) + the owner's published writs (`Writ::byUser`: published + public + unrestricted) + a public-scope contribution summary (writs / questions / answers / discussions) | the contribution counts and the writ listing are scoped at the query level: restricted, draft, private and otherwise inaccessible material is excluded by the queries themselves (NOT EXISTS moderated_subjects; published+public+visible rules), so a count can never include content the viewer may not see and cannot become an information-leak channel | ProfileCompletionRegression PC-01/05/06/13 |
| 38 | Follower/following lists (/@{handle}/followers, /@{handle}/following) | user relationship data (public) | `Follow::listRelationships()` via `FollowController::followers/following` (WZ-AZ-27 / BT4-01) | the existing follow convention, composed not invented: follows are public data (the profile has always shown the counts to anyone), so the lists are public, bounded (50) and deterministic (newest relationship first); closed accounts appear because their profiles resolve (D-008 preserves the account); the capability switch fails the pages closed (G3) and the profile entries disappear with it (G4 discipline) | none needed (no content in the query — relationship identities only); unknown handle 404s like the profile page | SocialCommunityJourneyRegression SJ-01a–h, SJ-05c |

Surfaces 31 and 32 were **found unregistered** during WZ-AZ-02/T-02 and are the reason both leaked:
an unregistered surface escapes the enforcement discipline this inventory exists to impose. Both are
now filtered at the query and asserted negatively.

Surface 33 — the writ detail page — was **unregistered and unenforced** until WZ-AZ-06/T-01: it
served whatever `findByPublicId()` returned, so a valid public_id reached drafts, private, archived
and restricted content. WZ-AZ-06 established `Writ::viewable()` / `viewableByPublicId()` as the one
authoritative writ access policy and routed the detail page, the bookmark list, the comment and
reaction targets, and the related-content panel through it. The same stage closed the bookmark
back-door (a bookmark of content the viewer cannot read is refused at save and dropped from the
list) and resolved the nuance T-02 deferred: the writ schema has **no community visibility** —
community-scoped content is discussions and questions, governed by `CommunityService::canSee()` —
so there is no community branch for the writ policy to compose, and inventing one would be a schema
decision, not an access fix.

**Policy decisions recorded, not hidden (WZ-AZ-06):**

- *Unlisted* is read as **link-accessible, listed nowhere**: readable by anyone holding the public_id
  (the detail page, bookmark list, comments, reactions), excluded from every listing surface (which
  all require `visibility='public'`). This is the interpretation the codebase convention implies; it
  is flagged here for owner review.
- **Restricted content is hidden from everyone, the author included** — the convention R9/R11 already
  enforce for discussions and questions. Ownership and administration do not reopen it. Explicit
  moderation access is the moderation queue: role-gated and audited, and deliberately not a branch
  of the writ policy.
- The writ detail page answers with a **404 that does not distinguish hidden from nonexistent**
  (`writs.missing`), the convention the community, discussion and question not-found pages set.
- `findByPublicId()` / `findWithAuthor()` remain as **raw lookups for management and ownership
  flows** (the owner's edit form, update, delete, redirect resolution) and are documented as not
  read surfaces. The remaining `findWithAuthor()` uses in comment update/delete resolve a redirect
  destination only; the destination enforces.
- **Version history has no HTTP read surface** (`WritWorkflow::versions()` is service-level with an
  author guard, asserted by PW-08); **media/attachments and a public API have no surfaces at all**.
  When any of them is built, it enters this inventory first.
- Notification links resolve to a writ URL by raw lookup; the **destination enforces** (a link to
  hidden content lands on the 404), which keeps one decision point rather than two.

## Surfaces that do not yet exist

Recorded so they cannot be added silently:

- **Creator OS workspace** — no read surface yet. When it is built it must appear here.
- **Recommendation panels** — no surface yet. When built, it must enforce the same filters
  as search (surface 4–9), not a permissive one.
- **Public API** — no surface yet. When built, every endpoint must appear here.
- **Knowledge graph navigation** — DELIVERED as surfaces 27–30 above in WZ-41 continuation.
  Traversal (`related()`) remains identifiers-only by design, and that is asserted: a
  traversal that starts returning content without the filters must fail the suite.

## Gaps found by writing this inventory

Three, all now closed:

1. `TimelineService::profile()` composed the visibility rule but the shared
   `PUBLISHED_AND_PUBLIC` constant was the only place the restriction filter lived —
   a per-surface copy could drift. **Now** every writ surface composes the same
   `ModerationService::restrictionFilter()` shape.
2. Surface 16 and 19 inherit restriction enforcement through their parent's gate.
   That is correct but implicit, and an implicit inheritance is exactly what failed
   three times. Both are now covered by a negative assertion in the integration suite.
3. **Graph traversal returning identifiers was safe by accident, not by design.** It had
   no content to leak, so no filter was needed — and the first time it began hydrating
   content it would have been a read surface with no enforcement. The hydration now
   composes the same filter, and `related()` is documented as identifiers-only so the
   distinction cannot be lost.

## Enforcement

`tests/ReadSurfaceInventoryRegression.php` reads this table's claims and asserts each
surface against a restricted row. A surface that cannot be asserted automatically is
recorded as a gap in this file, not asserted and left.