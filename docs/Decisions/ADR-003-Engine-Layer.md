# ADR 003 Engine Layer

**Populated (WZ-AZ-29 / BT6-07), per `docs/ARCHITECTURE_AUTHORITY.md`:** the
architecture decision this ADR names is a delivered fact of the codebase.

**Decision record:** the engine layer is the feed domain, declared by D-012 after the dead-stack removal: Engine contract + FeedEngine + the Ranking/Feed modules. Nothing else claims the feed domain.

The product/governance decision log is `docs/DECISIONS.md` (D-001…D-013);
the module boundary contract is `docs/engineering/MODULE-BOUNDARIES.md`.
