# WriteZone Batch Capacity and Parallelism

**Programme:** WZ-MASTER-ROADMAP-2027 · **Established:** WZ-AZ-23 (2026-12-16)
**Companion to:** `WZ-MASTER-EXECUTION-BATCHES.md` + `WZ-MASTER-TASK-REGISTER.md`
+ `WZ-BATCH-DEPENDENCY-GRAPH.md`.
**Rule (directive §7):** capacity is measured, never assumed; registered roles are
not workers; concurrency increases only against evidence.

---

## 1. Measured environment (2026-12-16, the batch programme's host)

| Resource | Measured | Implication |
|---|---|---|
| CPU | 4 logical cores | The aggregate runner is single-process serial; parallel test execution would contend for cores with no throughput gain on DB-bound suites. |
| Memory | 7.9 GB total, **0.8 GB free at measurement** | The binding constraint. Each HTTP suite spawns a `php -S` server + PHP worker; two concurrent suites plus the DB plus the editor/tooling already approach the free headroom. Concurrency beyond ~2 processes is not safe on this host. |
| Disk (D:) | 32.1 GB free | Adequate for isolated test databases + logs; the aggregate provisions and drops one disposable database per run (the established isolation pattern). |
| MySQL | max_connections 20; InnoDB buffer pool 64 MB | Connection headroom exists, but the buffer pool is small — concurrent heavy suites would thrash it; serial execution keeps cache behaviour deterministic (and the suites' assertions depend on deterministic state). |
| Queue / scheduler | none (`config/queue.php` is 0 bytes; T-14 not started) | No background capacity exists; every task is interactive. The T-14 runner (BT5-07) will add the first — its capacity plan belongs to that task. |

**Honest conclusion:** the effective parallelism of this environment is
**two concurrent work processes** (e.g., one implementation session on a feature
branch + one verification run), and the aggregate verification gate is **serial by
design**. The directive's warning applies exactly: the WZP-01.4 matrix registers
17 role slots, all specialist roles UNASSIGNED — the available workforce for
delivery is the delegated-authority session plus the owner's decision capacity.
Batches are therefore planned as **sequential execution with parallel
preparation**, not as a parallel workforce.

## 2. What may run in parallel (and what may not)

**May proceed concurrently (independent boundaries, contracts stable):**

- Implementation work on separate branches/worktrees whose files do not overlap
  (e.g., BT3-09 authorisation audit ∥ BT1-xx draft surface — different
  controllers/views/services; BT4-01 follower lists ∥ BT4-06 rules display).
- Documentation/traceability work (BT1-12, BT2-08, …) — separate files, no runtime
  interaction.
- Test AUTHORING for a batch while a different batch's tests execute (writing
  tests touches no shared runtime state).
- Reading/reconciling sources (the planning work this stage performed).

**May NOT run concurrently:**

- **Two aggregate runs** — one disposable database per run is the isolation model;
  two runs would provision colliding state and muddy the evidence.
- **Work touching the same shared boundary** — the reconciliation's cautions
  (dependency-graph doc §4): `domain_events` consumers, the publishing workflow,
  account-deletion integrity, security boundaries, and any single migration-
  bearing task each have ONE owner at a time.
- **Test execution against the same local DB target** — the suites create/delete
  their own rows but share the target; concurrent execution risks the exact
  cross-suite interference the isolation pattern exists to prevent (the WP-08
  rate-limit incident is the cautionary example: shared per-IP limiter state).
- **Switch-state experiments** — feature-switch state is per-environment and
  shared; two suites toggling the same key concurrently would corrupt each
  other's assertions.

## 3. Branch and integration strategy

- Each batch executes on the authorised feature branch (`feature/wz38-knowledge-network`)
  through the established stage/handover rhythm; parallel PREPARATION may use
  isolated worktrees (`tools.opencode.worktree_create` or `git worktree`), but
  integration is through controlled commits on the feature branch — no
  force-push, no history rewrite, no branch-protection bypass.
- Shared contracts are agreed BEFORE parallel implementation: a batch's task
  register rows name the boundaries each task touches; two tasks sharing a
  boundary are sequenced, never parallelised (dependency-graph doc §4).
- Migrations have single coordinated ownership per batch (the additive-guarded-
  re-runnable pattern; DDL audit pin moves under its own discipline).

## 4. Concurrency increase rule

Concurrency increases only when ALL of the following are measured and recorded:

1. Free memory ≥ 2 GB at planning time (the current 0.8 GB does not support it).
2. The aggregate's serial runtime shows no idle-capacity opportunity (it does not —
   suites are DB-bound and stateful).
3. The shared-boundary list is updated for the batch in flight.
4. The owner is informed (the directive's capacity-measurement requirement).

Until then: **serial execution, parallel preparation, one owner per boundary.**
This is the honest capacity of the programme's environment, and planning beyond
it would violate the directive's own rule.

## 5. Per-batch capacity notes

| Batch | Concurrency posture |
|---|---|
| 1 (WP-09) | Serial. The draft surface is one coherent package; BT1-03..06 are parallelisable as CODE but verified serially (one suite). |
| 2 (T-09/T-12) | Serial; the two layers (delete, library) are independently testable but share the bookmark boundary — one owner. |
| 3 (WP-15 + audit) | BT3-09 (authorisation audit) may run in PARALLEL with BT3-01..08 (different surfaces) — the one genuine parallel opportunity in batches 1–3, with BT3-09 owning authorisation hardening exclusively in its window. |
| 4 (fan-out + social) | BT4-01/02/06/07 are independent of BT4-04/05 — preparable in parallel; verified serially (consumer mapping has one owner). |
| 5 (knowledge/intel) | BT5-04 (dead-engine decision) and BT5-05/06 (governance) are independent of BT5-01/02 (derivation/2-hop) — parallel preparation; derivation depends on batch 4's mapping discipline. |
| 6 (platform/debt) | BT6-06/07/09 (debt/docs) are independent of BT6-01..05 (platform) — parallel preparation; analytics/reputation depend on batch 4. |