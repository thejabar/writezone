# WriteZone Batch Dependency Graph

**Programme:** WZ-MASTER-ROADMAP-2027 · **Established:** WZ-AZ-23 (2026-12-16)
**Companion to:** `WZ-MASTER-EXECUTION-BATCHES.md` + `WZ-MASTER-TASK-REGISTER.md`.
**Authority:** the canonical A-Z register, the WZ-AZ-19/21 reconciliation
dependency model, and the delivered evidence (WP-01…WP-08). The graph is built
from actual implementation state, not from package labels.

---

## 1. Foundational chains (delivered — the graph's base)

```
WP-01 publishing pipeline (D-006) ──→ WP-02 durable events ──→ WP-05 event reader
        │                                     │
        ├─→ WP-07 taxonomy (D-010) ──→ WP-08 topic search   [closed, WZ-AZ-22]
        ├─→ WP-13 account lifecycle (D-008/D-009)            [closed, WZ-AZ-20]
        └─→ WP-06 journey integration                        [closed, WZ-AZ-19]
```

Every batch task below hangs off one of these delivered foundations; none
re-opens them (the directive's rule: no reopening without demonstrated
regression evidence).

## 2. Batch-internal dependencies

```
BATCH 1 — Creator Experience (WP-09)
  BT1-01 draft save ─┬─→ BT1-02 management surface ─┬─→ BT1-03 draft edit
                     │                              ├─→ BT1-04 publish from draft
                     │                              ├─→ BT1-05 archive control
                     │                              └─→ BT1-06 draft delete
                     ├─→ BT1-07 T-01 conventions (needs 02..06 to verify against)
                     ├─→ BT1-08 navigation (needs 02)
                     ├─→ BT1-09 frontend/a11y (needs 02)
                     ├─→ BT1-10 version verification (needs 01..05)
                     └─→ BT1-11 journey suite (needs all) → BT1-12 traceability
  Critical path: BT1-01 → BT1-02 → {BT1-03..06 in parallel} → BT1-11 → BT1-12

BATCH 2 — Personal Content (T-09/T-12)
  BT2-01 unsave route → BT2-02 controls → BT2-03 invariants
                    ↘ BT2-04 library organisation → BT2-05 library experience
  BT2-06 duplicate prevention (with BT2-01) → BT2-07 journeys → BT2-08 traceability
  Critical path: BT2-01 → BT2-04 → BT2-07 → BT2-08
  (Technically independent of batch 1; sequenced after it per the decided order.)

BATCH 3 — Identity/Profile (WP-15 + authorisation audit)
  BT3-01 migration → BT3-02 edit surface → {BT3-03 validation, BT3-05 history,
                  BT3-07 account integration, BT3-08 attribution}
  BT3-09 authorisation audit (independent — can start immediately)
  BT3-04/BT3-06 assess/record (independent)
  → BT3-10 journeys → BT3-11 traceability
  Critical path: BT3-01 → BT3-02 → BT3-03 → BT3-10 → BT3-11
  (Independent of batches 1–2: users table vs writs/bookmarks tables — no shared
  boundary. Parallelisable with either, per the reconciliation's caution notes.)

BATCH 4 — Social/Community (WP-11 + G + WP-18)
  BT4-04 consumer policy → BT4-05 fan-out implementation → BT4-10 feed integration
  BT4-01 follower lists (independent), BT4-02 integrity (independent)
  BT4-06 rules display (independent), BT4-07 community moderation (independent)
  → BT4-11 journeys → BT4-12 traceability
  BT4-03 block/restrict: BLOCKED (owner-gated, OG-08)
  BT4-09 appeals: BLOCKED (owner-gated, OG-08)
  BT4-08 community analytics: DEFERRED to batch 6 (BT6-10)
  Critical path: BT4-04 → BT4-05 → BT4-11 → BT4-12

BATCH 5 — Knowledge/Intelligence/Discovery
  BT5-01 production derivation (needs batch 4's mapping-expansion discipline —
                 the consumer-mapping control WP-05 established; the pattern,
                 not the fan-out itself)
  BT5-02 2-hop UI (needs BT5-01 for a richer graph; technically independent)
  BT5-05 governance + stubs → BT5-06 lab auth (governance first — register rule)
  BT5-04 dead-engine decision (independent), BT5-07 runner (independent)
  → BT5-10 journeys → BT5-11 traceability
  BT5-03 provenance: BLOCKED (content-model decision)
  BT5-08 ranking/pagination: BLOCKED (owner-approved weights, OG-09)
  BT5-09 multilingual framework: BLOCKED (owner decision, OG-12)
  Critical path: BT5-04/BT5-05 → BT5-06 → BT5-10; BT5-01 → BT5-02

BATCH 6 — Platform/Trust/Operations + debt
  BT6-01 analytics (needs batch 4 fan-out for rich events) → BT6-10 community analytics
  BT6-02 reputation design (needs batch 4 signals; design FIRST — register rule)
  BT6-03 reliability → BT6-04 observability → BT6-05 capacity
  BT6-06 R-21 snapshot (independent), BT6-07 R-22 stubs (independent),
  BT6-09 extensibility docs (independent)
  → BT6-11 journeys → BT6-12 traceability
  BT6-08 W-4 governance: BLOCKED (owner decision, OG-13)
  Critical path: BT6-03 → BT6-04 → BT6-05 → BT6-11
```

## 3. Cross-batch dependencies

```
batch 1 (WP-09) ──→ batch 2        [decided sequence, not a hard technical edge —
                                    bookmarks are independent of the draft surface;
                                    the order is the owner's decided sequence]
batch 3 (WP-15)  ∥ batches 1–2     [independent boundaries: users vs writs/bookmarks]
batch 4 (WP-11)  ──→ batch 5 BT5-01 [mapping-expansion discipline + consumer pattern]
                  ──→ batch 6 BT6-01/BT6-02 [fan-out events feed analytics/reputation]
batch 5 BT5-04   ──→ batch 6 BT6-07 [dead-engine decision informs stub adjudication]
```

## 4. Shared-boundary cautions (the reconciliation's rules, preserved)

1. **`domain_events` consumers** — any consumer addition (BT4-05, BT5-01) follows
   the WP-05 mapping-expansion discipline: the 17-event mapping is pinned;
   expansion is an explicit, recorded decision in both directions. Never casual.
2. **The publishing workflow** — WP-09 (batch 1), the WP-10 slot and WP-12 all
   extend `WritWorkflow`: sequence, do not parallelise workflow-touching work.
   Batch 1 consumes the workflow (routes over it); it does not modify it unless
   a genuine gap is demonstrated.
3. **Account deletion / lifecycle** — closed by D-008 (soft-close); any future
   hard-deletion cascade design is owner-gated (OG-05) and would touch every
   table's FK: single atomic package, no parallel work on dependent integrity.
4. **Security boundaries** — no competing worker modifies a security boundary
   independently (capacity document §4); BT3-09 (authorisation audit) is the
   single owner of authorisation-hardening work in its window.
5. **Migrations** — BT3-01 (users fields) and any BT6-03 config resolution are
   the batch's only migration-bearing tasks; each follows the additive-guarded-
   re-runnable pattern with the DDL audit pin moving under its own discipline.

## 5. The decided sequence is authoritative

Directive §4: WP-08 (closed) → WP-09 → T-09/T-12 → WP-15 stands unless repository
evidence establishes a genuine dependency problem. The graph above found none:
WP-09's dependencies (the workflow, the switch, T-01) are all delivered; T-09/T-12
are independent and sequenced; WP-15's dependency (WP-13) is delivered. If a
problem is demonstrated mid-execution, it is documented and resolved through the
governance process before the sequence changes — silently reordering is not an
option.