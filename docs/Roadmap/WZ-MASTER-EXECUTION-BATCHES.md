# WriteZone Master Execution Batches

**Programme:** WZ-MASTER-ROADMAP-2027 · **Established:** WZ-AZ-23 (2026-12-16)
**Authority:** owner directive 2026-12-16 (WZ-AZ-23). **Environment:** local/staging
only; production NOT AUTHORISED; public beta NO-GO.
**Companions:** `WZ-MASTER-TASK-REGISTER.md` (the task inventory),
`WZ-BATCH-DEPENDENCY-GRAPH.md` (ordering + parallelism),
`WZ-BATCH-CAPACITY-AND-PARALLELISM.md` (capacity + concurrency rules).

---

## 1. Why batches

WP-01…WP-08 each closed as a small isolated milestone — sound for governance, slow
for delivery. The owner's directive reorganises the remaining approved roadmap into
substantial execution batches: multiple independently trackable tasks per cycle,
real product delivery per batch (connected capabilities moving towards usable,
integrated functionality), the same stage/handover workflow and the same evidence
standards. This is an execution-planning directive, not governance bypass: every
task in the register traces to a canonical requirement, every gate is preserved,
and the owner-gated register (13 items) stays exactly where it is.

**Sequencing preserved (directive §4):** the already-decided sequence is
authoritative — WP-08 (closed: `ded1087`/CI #131, `51db823`/CI #132, aggregate
75/0 run `cc5b88094c30`), then WP-09, then T-09/T-12 (one package, two
independently testable layers), then WP-15. Batches 1–3 realise exactly that
sequence; batches 4–6 carry the post-WP-15 reassessment the directive requires
(social graph, community, intelligence, platform — against the actual A-Z
register, not the old candidate list).

## 2. The batches

| Batch | Theme | Workstream | Packages / clusters | Tasks | Dependency-ready? |
|---|---|---|---|---|---|
| 1 | Creator Experience and Publishing | A | WP-09 (draft interface on the authoritative `WritWorkflow`) | 12 (BT1-01…12) | **YES — first executable** |
| 2 | Personal Content Management | A | T-09 + T-12 (one package, two layers) | 8 (BT2-01…08) | YES after batch 1 (ordering per the decided sequence; technically independent) |
| 3 | Identity and Profile Completion | A (+A/X) | WP-15 + object-level authorisation audit | 11 (BT3-01…11) | YES (WP-13 foundation delivered; independent of batches 1–2) |
| 4 | Social and Community Integration | A+B | WP-11 fan-out + G list pages + WP-18 community moderation/rules | 9 executable + 2 owner-gated (assessed) + 1 deferred (BT4-01…12) | **DELIVERED (WZ-AZ-27)** — fan-out + lists + rules + community moderation delivered; block/restrict + appeals owner-gated (OG-08); community analytics deferred to batch 6. (The planning row's earlier "11 executable + 1 deferred + 1 blocked" was an arithmetic slip: BT4-01…12 is twelve tasks — 9 executable, BT4-03/BT4-09 owner-gated with their assess/record work done, BT4-08 deferred.) |
| 5 | Knowledge, Intelligence and Discovery | A+C+H | cluster 13 derivation + 2-hop UI + WP-19 governance/stubs + T-14 runner | 8 executable + 3 blocked (BT5-01…11) | **DELIVERED (WZ-AZ-28)** — production derivation (W-2 closed) + 2-hop UI + governance-first stub resolution + lab auth (F7 auth half) + T-14 (D-013) + dead-stack removal (D-012) delivered; provenance edges / ranking weights / multilingual framework owner-gated (assessed and recorded) |
| 6 | Platform, Trust and Operations | B+G+H | WP-17 analytics + WP-16 reputation + WP-21 reliability + R-21/R-22 debt | 11 executable + 1 blocked (BT6-01…12) | **DELIVERED (WZ-AZ-29)** — analytics surfaces (creator/platform/community; the creator_analytics switch interface) + the reputation design (abuse-resistance first; surface gated) + the tested restore procedure + R-10 logging + observability + capacity baselines + R-21 snapshot regeneration + R-22 stub adjudication (140 → 1 deliberate file) + the module-boundary contract delivered; BT6-08 owner-gated (OG-13). The programme closes: 66 tasks reconciled, 52 CI VERIFIED, the domain statuses 8 CI VERIFIED / 16 PARTIAL / 1 BLOCKED / 1 MINIMAL — no domain inflated to COMPLETE (the closing assessment: `docs/Roadmap/WZ-FINAL-AZ-IMPLEMENTATION-STATUS.md`, `WZ-INITIAL-RELEASE-READINESS.md`). (The planning row's earlier "10 executable + 1 blocked" was an arithmetic slip: BT6-01…12 is twelve tasks — 11 executable, BT6-08 owner-gated (OG-13).) |

Plus the **owner-gated register** (OG-01…OG-13) — cross-cutting items that must
not start without owner decisions (Q/WZ-CORP, public API scope, browser a11y,
R13D-07, retention/legal, mail infrastructure, privacy detail, block/appeals +
trust authority, relevance weights, independent reviewer, specialist appointments,
multilingual framework, W-4 governance).

**Why six, not five:** the directive requires a minimum of five and says to
include all dependency-ready work rather than stopping at five. The canonical
backlog supports six themes without padding — batches 5 and 6 split cleanly
along the knowledge/intelligence vs platform/operations boundary that the A-Z
register and the workstream architecture already draw (workstreams C/H vs G/B).
No task was split to inflate a number; four tasks are honest assess/record or
blocked states because the canonical backlog genuinely gates them there.

## 3. Batch structure and gates

Every batch passes the directive's §8 gate list, in order:

1. Scope reconciliation (register rows for the batch's tasks re-read against live
   source before the batch starts).
2. Dependency verification (every task's named dependencies verified, not assumed).
3. Implementation completion (all executable tasks; blocked/assess tasks recorded
   with their gate reason — never silently dropped).
4. Unit + focused regression tests (the batch's journey suite + package suites).
5. Integration tests (cross-package journeys inside the batch).
6. Security + authorisation checks (refusal matrices; the batch's security tasks).
7. Database + migration audits where applicable (the DDL audit pin + migration
   safety pattern).
8. Feature-switch verification (switch semantics unchanged; G4/G5 discipline).
9. Full aggregate test suite (isolated run; the established convention).
10. Code + change-set inspection (diff review; no unrelated files, artefacts or
    secrets).
11. Documentation + traceability updates (registers, inventories, continuity).
12. Stage commit + push.
13. Stage CI verification.
14. Continuity handover.
15. Handover commit + push + CI verification.

A batch may contain multiple work packages; package-level evidence and statuses
remain individually traceable (the task register's per-task evidence column +
per-package stage reports in `D:\WriteZone-Audit\AZ-COMPLETION\`). Within a batch,
each package still follows the stage/handover rhythm — the batch boundary is an
additional reconciliation point, not a replacement for package evidence.

## 4. Master execution register (programme progress)

Progress is reported by **actual requirements completed**, not task or commit
counts. Statuses use the programme ladder; a domain is never COMPLETE because a
batch closed.

| Measure | Count | Detail |
|---|---|---|
| Total approved requirements (tracked) | 79 | 66 batch tasks + 13 owner-gated items |
| Total decomposed tasks | 66 | task register, batches 1–6 (reconciled WZ-AZ-29: Batch 4 holds 12 IDs, BT4-01…BT4-12 — the earlier 65 carried the Batch-4 arithmetic error) |
| Total batches | 6 | + 1 owner-gated register |
| Tasks completed (CI VERIFIED) | 52 | Batch 1 (BT1-01..12, WZ-AZ-24 `fe26316`) + Batch 2 (BT2-01..08, WZ-AZ-25 `917c6fd`) + Batch 3 (BT3-01..11, WZ-AZ-26 `86ce754`) + Batch 4 (BT4-01/02/04/05/06/07/10/11/12, WZ-AZ-27 `9bd89ba`) + Batch 5 (BT5-01/02/04/05/06/07/10/11, WZ-AZ-28 `6ebbb18`) + Batch 6 (BT6-01/02/03/04/05/06/07/09/10/11/12, WZ-AZ-29 (this stage)) |
| Tasks implemented but not integrated | 0 | — |
| Tasks integrated but not CI verified | 0 | — |
| Tasks CI VERIFIED | 52 | per-task evidence in the task register; batch reports in `D:\WriteZone-Audit\AZ-COMPLETION\` |
| Tasks blocked (owner-gated) | 6 in-batch + 13 register | BT4-03, BT4-09, BT5-03, BT5-08, BT5-09, BT6-08 (+ OG-01…OG-13) — the assess/record work of each is delivered; the tasks themselves stay blocked until the owner decisions (OG-08 trust/safety, OG-09 ranking weights, OG-12 multilingual framework, content-model decision for provenance edges) |
| Tasks deferred (sequenced) | 1 in-batch | BT4-08 → batch 6 (BT6-10) — DELIVERED as BT6-10 |
| Outstanding dependencies | the six-batch programme is complete; the outstanding gates are the owner decisions in the gap register (`WZ-FINAL-INTEGRATION-AND-GAP-REGISTER.md`) + independent assurance (OG-10/OG-11) | dependency graph document |
| Open security findings | R13D-07 (HIGH, owner-side) | unchanged; no self-closure |
| Remaining A-Z domain gaps | see the A-Z register per domain | 0 COMPLETE / 0 REVIEWED / 0 ACCEPTED holds |

**Programme context (delivered before this plan):** T-01…T-08 + T-16 closed;
T-11 closed (WZ-AZ-21); WP-01…WP-08 delivered (WZ-AZ-14…22); D-001…D-010
recorded; R-19/R-20 closed; 75-suite aggregate green at baseline
(`cc5b88094c30`). The batch programme stands on that evidence.

## 5. Execution order and expected handovers

1. **Planning stage (this stage):** the batch programme + task register +
   dependency graph + capacity document are committed; the audit-side plan report
   records the reconciliation. Handover: WZ-AZ-24 begins batch 1.
2. **Batch 1 (WP-09):** tasks BT1-01…12 delivered across one or more stage commits
   (the package rhythm is preserved); batch gate at the end; handover recommends
   batch 2 (or the owner's redirect).
3. **Batch 2 (T-09/T-12):** two independently accepted layers; batch gate;
   handover.
4. **Batch 3 (WP-15 + authorisation audit):** batch gate; handover.
5. **Batch 4 (fan-out + social/community):** batch gate; handover.
6. **Batch 5 (knowledge/intelligence/discovery):** batch gate; handover.
7. **Batch 6 (platform/trust/operations + debt):** batch gate; handover; the
   programme's dependency-ready backlog is then exhausted — what remains is the
   owner-gated register.

At every batch boundary continuity is updated and the next executable batch is
recommended (directive §12). If repository evidence ever establishes a genuine
dependency problem in the decided sequence, it is documented and resolved through
the governance process before execution — the sequence is not changed silently.

## 6. What batches are NOT

- Not permission to bypass governance (directive §1/§10): every restriction in
  force stays in force; R13D-07 stays owner-side; no fabricated review; no test
  bypass; no production/beta.
- Not permission to invent scope (directive §5/§6): the four assess/record tasks
  and the owner-gated register exist because the canonical backlog gates those
  requirements — inventing them would violate the directive's own rule.
- Not a claim of completion (directive §9): batch closure moves task statuses,
  never domain COMPLETE states; the IMPLEMENTED / INTEGRATED / CI VERIFIED /
  REVIEWED / ACCEPTED / COMPLETE distinction is preserved exactly.
- Not 100 concurrent workers (directive §7): the capacity document measures what
  the environment actually supports; registered roles are not workers.