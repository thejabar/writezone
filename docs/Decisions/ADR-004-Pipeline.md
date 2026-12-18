# ADR 004 Pipeline

**Populated (WZ-AZ-29 / BT6-07), per `docs/ARCHITECTURE_AUTHORITY.md`:** the
architecture decision this ADR names is a delivered fact of the codebase.

**Decision record:** the pipeline composes processors over feed candidates: App\Pipeline\Pipeline + the FeedPipeline stages (Relationship, Freshness).

The product/governance decision log is `docs/DECISIONS.md` (D-001…D-013);
the module boundary contract is `docs/engineering/MODULE-BOUNDARIES.md`.
