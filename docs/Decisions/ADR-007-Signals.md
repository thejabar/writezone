# ADR 007 Signals

**Populated (WZ-AZ-29 / BT6-07), per `docs/ARCHITECTURE_AUTHORITY.md`:** the
architecture decision this ADR names is a delivered fact of the codebase.

**Decision record:** the signals are the scored inputs: RelationshipSignal (follow-based) and FreshnessSignal (recency), consumed by the pipeline processors and the ranking scorers.

The product/governance decision log is `docs/DECISIONS.md` (D-001…D-013);
the module boundary contract is `docs/engineering/MODULE-BOUNDARIES.md`.
