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

---

## Architecture decision records

The architectural ADRs (MVC boundaries, service layer, engine layer, pipeline, feed
candidates, feed items, signals, processors, read models) are maintained in
`docs/Decisions/` as ADR-001 through ADR-009 and are not duplicated here.