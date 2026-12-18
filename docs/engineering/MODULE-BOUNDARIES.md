# WriteZone Module Boundaries

**WZ-AZ-29 / batch 6 (BT6-09).** Documented from the actual architecture and verified against the live code — the register's own note governs this document: *"document; do not build speculatively."* There is no plugin system, and none is proposed here; what is documented is the boundary structure a future one would have to respect.

The canonical architecture handbook is `docs/ARCHITECTURE.md` (governed by `docs/ARCHITECTURE_AUTHORITY.md`: documentation describes intent, implementation evidence decides). This document is the dependency map between modules — the boundary contract BT6-09 was scoped to deliver.

---

## 1. The layers (and the one allowed dependency direction)

```
routes/web.php          route registrations only (no logic)
        ↓
app/Middleware          cross-cutting request concerns (auth, csrf, rate limit,
        ↓                permission, request boundary)
app/Controllers         HTTP mapping only: read input, call one service, render
        ↓               or redirect. No SQL, no policy decisions.
app/Services            the application's business boundary. Every capability
        ↓               decision lives here, at the service/query level.
app/Models              table access for simple CRUD (the persistence boundary
        ↓               for models with invariants; complex reads live in
core/                   services with explicit SQL)
HTTP / Routing / Session / Security / Database / Authorization / Error / Container
        ↓               framework layer: everything above depends on it,
                        it depends on nothing above.
```

**Dependency rule:** controllers may call services; services may call services
and models; models may call `core/Database`. Nothing downward calls upward, and
nothing skips a layer to reach the database (every read-surface rule is
composed in a service's SQL, never in a controller or a view — the boundary
story the dead-stack removal (D-012) finally made visible).

## 2. The modules (verified against the live tree)

| Module | Path | Responsibility | Boundary rule |
|---|---|---|---|
| **Framework (core/)** | `core/` | HTTP, routing, session, CSRF, rate limiting, DB connection, RBAC service, migration guard/auditor, error handling | No knowledge of any domain concept. `core/Authorization/RbacService` knows roles and permissions — not writs or communities. |
| **Controllers** | `app/Controllers/` (22) | HTTP in/out; each action calls exactly one service path | A controller never runs SQL and never decides visibility (the docblock contract on KnowledgeController is the model: "a controller that filtered after retrieval would be a second visibility decision"). |
| **Domain services** | `app/Services/` (30) | Every capability decision: visibility (T-01 composition), workflow, moderation, notifications, analytics, taxonomy, search, community, account lifecycle | Services own their SQL. Cross-service calls go through public methods only. Every list/read composes the restriction filter at the query level. |
| **Models** | `app/Models/` (10) | Simple table CRUD + a few targeted reads | Invariant-bearing reads (writ visibility) live in the model; analytics-scale reads live in services. |
| **Policies** | `app/Policies/` | Object-level policy checks (`WritPolicy`, `CommentPolicy`) via `Authorization::allows` | One policy per object type; the policy is the only place object-level allow/deny is decided. |
| **Workflow (publishing)** | `app/Services/WritWorkflow.php` (+ `WritPublisher`, `app/Events/Events/*`) | The authoritative publishing pipeline: draft → publish/archive, immutable versions, durable events in the same transaction | The ONLY writer of writ lifecycle state. Batch 1 (WP-09) consumes it; nothing else writes `writs.status`. |
| **Event system** | `app/Services/EventStore`, `EventConsumers`, `NotificationDispatcher`, `DomainEvents` | The durable bus: record (in the writer's transaction), claim, consume, settle | Single bus (D-013). New consumers join through the explicit mapping under the WP-05 expansion discipline (D-011, BT5-01 precedents). No second bus, queue or dispatcher. |
| **Feed chain** | `app/Engines/` (Engine, Processor contract, FeedEngine), `app/Ranking/*`, `app/Feed/*`, `app/Pipeline/Pipeline` | Home/writs feed: candidates → pipeline (Relationship + Freshness processors) → recency ranking | Declared by D-012 after the dead-stack removal. Ranking weights are owner-gated (OG-09); the live behaviour is deterministic recency. Nothing else claims the feed domain. |
| **Intelligence** | `app/Intelligence/` (Lab, Analysis, Evaluation, Language, Remote, …) | Local deterministic analysis + the gated Python classification boundary | Governed by `docs/Intelligence/GOVERNANCE.md`: two boundaries only, no third; the external boundary has no production caller until a capability requires one (F7's open half). |
| **Knowledge graph** | `app/Services/KnowledgeGraphService` | Edge storage + derivation + bounded traversal | Edges are polymorphic (no FK); every subject resolves through `Subjects`; hydration composes the T-01 policy. A relationship never grants access. |
| **Views** | `resources/views/` | Presentation with `htmlspecialchars` everywhere; no SQL, no policy | Views re-check nothing: data arrives already authorised (the second-visibility-decision rule). |
| **CLI scripts** | `scripts/` | Operator tooling: migrations, backup/restore, schema snapshot, event ops, inventories | Every DB-touching script passes `MigrationTargetGuard` (fail-closed allowlist, local/test only; staging/production blocked on the ordinary path). |
| **Intelligence service (external)** | `services/intelligence/` (Python) | Classification only, `/internal/v1/classifications` | A separate process with its own contract; reached only through `App\Intelligence\Remote\*` under the governance document's constraints. |

## 3. The seams (where modules meet — and what holds them together)

1. **Publishing → events:** the workflow records `writ.*` events inside the
   same transaction as the state change (WP-02). A successful publish never
   leaves its event missing.
2. **Events → consumers:** the explicit mapping (`EventConsumers`) decides
   what an event means; contract validation runs before any consumer; the
   dispatcher claims, gates and settles. Expansions are recorded decisions.
3. **Consumers → read surfaces:** notifications and derived edges never widen
   access — a notification's destination re-checks the T-01 policy at render
   time, and derived edges hydrate through the same visibility composition.
4. **Account lifecycle → everything:** the WP-13 chokepoint (closed accounts,
   credentials epoch) sits in the auth middleware, so every authenticated
   surface inherits account-state enforcement without re-implementing it.
5. **Switches → surfaces:** a switch's nav entry and its controller gate are
   the same key (the G5 discipline); a switch never grants permission.
6. **Moderation → every read surface:** the restriction filter is composed at
   the query level (NOT EXISTS on `moderated_subjects`), so restricted content
   is absent from listings, search, timelines, bookmarks, analytics and the
   knowledge graph — not hidden after retrieval.

## 4. Extension points (what a future capability would build on)

- **A new event consumer:** add the mapping entry under the WP-05 discipline
  (a recorded decision), teach `NotificationDispatcher` the consumer name,
  keep the consumer idempotent. Precedents: D-011 (fan-out), BT5-01
  (derivation).
- **A new domain read surface:** a service method composing the visibility
  rules at the query level + a read-surface inventory entry + a journey
  suite. The read surface inventory is the completeness control.
- **A new guarded CLI:** `MigrationTargetGuard` + the exit ladder
  (0/1/2/3), per `scripts/db/*` and `scripts/ops/status.php`.
- **A new permission:** the RBAC seed is `INSERT IGNORE`-idempotent; a new
  permission is an additive guarded migration + role mapping, never an inline
  role-name check in a controller.
- **A new intelligence boundary:** forbidden by the governance document until
  a capability requires one and the owner approves the third boundary.

## 5. What is deliberately NOT extensible today (recorded)

- No plugin system, no third-party module loading, no runtime service
  discovery ("document; do not build speculatively" — the register's own
  note). The boundaries above are the contract a future system would respect;
  nothing here invents one.
- No second event bus, no second search service, no second moderation
  authority, no second work queue (D-013) — each of these is a competing
  representation of an authoritative module, and the boundary story treats
  them as defects, not options.