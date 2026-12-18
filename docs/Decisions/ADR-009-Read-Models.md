# ADR 009 Read Models

**Populated (WZ-AZ-29 / BT6-07), per `docs/ARCHITECTURE_AUTHORITY.md`:** the
architecture decision this ADR names is a delivered fact of the codebase.

**Decision record:** the read models are the query-level projections: TimelineService, UnifiedSearchService, AnalyticsService — every read composes visibility at the query level (the T-01 discipline).

The product/governance decision log is `docs/DECISIONS.md` (D-001…D-013);
the module boundary contract is `docs/engineering/MODULE-BOUNDARIES.md`.
