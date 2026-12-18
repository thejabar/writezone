# WriteZone Intelligence

The intelligence layer has TWO boundaries (the governance document is
authoritative): local deterministic analysis (`App\Intelligence\Lab` and the
analyzer/evaluation/language family) and the gated Python classification
boundary (`App\Intelligence\Remote\*`, no production caller by design).

- Governance: `docs/Intelligence/GOVERNANCE.md` (WZ-AZ-28 / BT5-05).
- Lab surface: `/lab` (authenticated, BT5-06).
- A-Z domain: M (`docs/A-Z-COMPLETENESS-REGISTER.md`).

Filled from existing records — WZ-AZ-29 / BT6-07 (R-22). The per-domain stubs
beside this file now carry their factual status.
