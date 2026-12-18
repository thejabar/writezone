# ADR 002 Service Layer

**Populated (WZ-AZ-29 / BT6-07), per `docs/ARCHITECTURE_AUTHORITY.md`:** the
architecture decision this ADR names is a delivered fact of the codebase.

**Decision record:** the service layer is the application boundary: 30 domain services own every capability decision; controllers never run SQL. Recorded in MODULE-BOUNDARIES.md §1-2.

The product/governance decision log is `docs/DECISIONS.md` (D-001…D-013);
the module boundary contract is `docs/engineering/MODULE-BOUNDARIES.md`.
