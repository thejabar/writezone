# WP-16 — Reputation: Abuse-Resistance Design

**Status:** DESIGN DELIVERED — surface implementation GATED pending design review (the register's own test requirement: "design review + implementation tests"; no REVIEWED claim is made).
**Constraint (register, verbatim):** "abuse resistance before recognition — the register's own constraint."
**Delivered in:** WZ-AZ-29 / batch 6 (BT6-02). This document precedes any surface, as the register requires.
**Data substrate:** the durable event log (`domain_events`) + the count tables — no new store is proposed (D-013's no-second-infrastructure discipline applies here too).

---

## 1. Why this design leads with abuse resistance

A reputation system is an attack surface before it is a feature. Every signal
it displays becomes a target: accounts publish, react and follow to farm it;
collusion rings trade it; sock puppets multiply it. The register's constraint
exists because the failure mode of reputation-on-a-young-platform is not
"boring scores" — it is **a trust signal that liars win**.

This design therefore specifies the abuse-resistance controls FIRST, and the
recognition surfaces only as what remains defensible after them.

## 2. Design preconditions (recorded honestly — some are unmet)

| # | Precondition | Status in the platform today | Consequence for reputation |
|---|---|---|---|
| 1 | **Account identity verification** (email verification) | **NOT PRESENT** — mail infrastructure is unapproved (the OG-05-adjacent governance class; no verified delivery channel exists) | An unverified account can be created at will by a sybil farm. Any reputation that accrues to bare accounts is farmable at scale. **This is the binding constraint on the whole design.** |
| 2 | Account lifecycle | DELIVERED (D-008 soft closure; WP-13 chokepoint) | Closed accounts are refused at every authenticated surface; reputation must treat closed accounts as non-accruing. |
| 3 | Content moderation | DELIVERED (moderated_subjects, T-01 composition) | Restricted content must contribute nothing. |
| 4 | Rate limiting | DELIVERED (per-IP and per-user profiles) | Reused for recognition-action throttling. |
| 5 | Auditable decisions | DELIVERED (authorization_audit_log, moderation_actions, event log) | Every recognition computation must be reconstructible from the log. |
| 6 | Independent reviewer / Trust & Safety authority | **UNASSIGNED** (OG-10, OG-08/OG-11) | Nobody exists to review this design or adjudicate reputation abuse. The gate is real, not ceremonial. |

**The binding conclusion of §2:** without precondition 1 (verified identity)
and precondition 6 (an authority to review), a displayed reputation score would
be farmable and unpoliced. The design below therefore separates what is safe to
build now from what must wait for the preconditions.

## 3. Signal inventory (from the delivered platform only)

Available, event-log-derived, content-gated signals:

| Signal | Source | Gameability |
|---|---|---|
| Published public writs | `writ.published` (public+unrestricted at read time) | Low — production is lifecycle-gated and self-owned |
| Accepted answers | `answer.accepted` (the asker's own acceptance) | Medium — self-dealing pairs can trade acceptances |
| Restriction events against the account's content | `moderation.action` / `moderated_subjects` | Negative signal; hard to fake upward |
| Reactions received | `reaction.added` | **High** — trivially self-dealt or ring-traded |
| Followers | `user.followed` | **High** — trivially self-dealt or ring-traded |
| Bookmarks received | `writ.bookmarked` | **High** — trivially self-dealt |
| Knowledge edges derived | `knowledge.edge.created` | Low-medium — derivation is content-gated and idempotent |
| Account standing | `account_lifecycle_audit`, closed/active state | Not gameable upward |

The gameability column is the design's sorting principle: **only the low-
gameability signals are eligible for any displayed recognition**, and even
those only behind the §4 controls. High-gameability signals (reactions,
followers, bookmarks as counts) are explicitly excluded from any displayed
reputation in every phase.

## 4. The design

### 4.1 Phase 0 (buildable under today's preconditions): recognition as DISPLAYED FACTS, not scores

The only reputation surface defensible without verified identity is one that
**shows auditable facts instead of computed scores**:

- The profile already displays contribution counts (`ProfileService::
  contributionCounts` — public-scope, query-level, restriction-excluded).
  These ARE the recognition surface: they are facts of the event log, they
  cannot be inflated by a ring without the underlying content existing and
  surviving moderation, and they are already abuse-gated by the T-01 policy.
- **No numeric reputation score, level, badge tier or ranking is displayed.**
  A score computed from gameable signals (or even from low-gameability signals
  without verified identity) would be a trust oracle that liars win. The
  product decision this design records: facts now, scores never-until-
  preconditions.

This phase requires NO new code beyond what is delivered (the profile
contribution summary IS the Phase 0 surface), and the design's contribution is
the explicit decision that nothing more should be displayed until §4.2's
preconditions are met.

### 4.2 Phase 1 (gated behind preconditions 1 + 6): earned recognition

Only after verified identity AND an assigned Trust & Safety authority:

- **Eligibility gate:** an account accrues recognition only while `active`
  (WP-13 chokepoint), older than a configured minimum age, and with zero
  active restrictions on its content.
- **Eligible signals:** low-gameability signals only (§3), each weighted by a
  weight table that is **owner-approved** (the OG-09 discipline applies — this
  design proposes no weights; weights without an owner decision are the
  WZ-AZ-13-era mistake the dead-stack removal taught).
- **Anti-gaming controls:**
  - **Rate caps:** accrual per signal per account per day is capped.
  - **Diminishing returns:** recognition from a single recipient toward a
    single account is capped per period (defeats one-big-fan and pairs).
  - **Moderation subtraction:** a restriction on an account's content
    subtracts the recognition that content earned (recomputable from the log).
  - **Decay:** signals age; recognition is recomputed from the event log, so
    the computation is reconstructible and auditable (D-013's single-source
    discipline: no parallel reputation store — the event log IS the store).
  - **No cross-account transfer:** recognition is never transferable,
    tradeable or delegable by any mechanism.
- **Auditability:** every recomputation is derivable from `domain_events`;
  a recognition figure can always be explained as the sum of its logged
  causes.

### 4.3 Explicitly out of scope (recorded, not forgotten)

- Public leaderboards, ranking by reputation, or reputation-weighted feeds —
  OG-09-adjacent (opaque ranking forbidden; weights need owner approval).
- Badges, levels or tiers — a product decision for a later owner cycle.
- Reputation-based permissions or trust escalation — NEVER: a switch or a
  reputation figure never grants permission (the switch register's first rule,
  generalized).
- Penalty/penalisation systems — the moderation machinery already owns the
  negative axis; a parallel penalty system would be a second moderation
  authority, which the boundary story forbids.

## 5. Implementation gate (recorded)

1. This design is the FIRST deliverable of BT6-02 and precedes any surface
   (the register's constraint, honoured).
2. The Phase 0 surface (displayed facts on the profile) is DELIVERED — it is
   the existing profile contribution summary, whose abuse-resistance
   properties (public-scope counts, restriction exclusion, owner-scoped reads)
   are pinned by `ProfileCompletionRegression` (PC-05/PC-13) and the
   read-surface inventory.
3. Any Phase 1 implementation is GATED on: (a) precondition 1 (verified
   identity) — an owner decision on mail infrastructure; (b) precondition 6 —
   Trust & Safety authority assigned (OG-08/OG-11); (c) an owner-approved
   weight table (OG-09 discipline); (d) **design review** of this document by
   the appointed authority.
4. Until those gates open, the P domain's status is: design delivered,
   recognition surface = displayed facts (Phase 0), no score computed.

## 6. What this design deliberately does NOT do

- It does not create a reputation table, score cache or ranking store
  (D-013: no second store; the event log is the source of truth).
- It does not introduce a switch for reputation (D-010's discipline: no new
  switch without a genuine requirement; the display of facts is not
  capability-gated — it is the profile's existing read surface).
- It does not treat the fan-out (D-011) or derivation (BT5-01) consumers as
  reputation inputs — they deliver notifications and edges; reputation is a
  later read over the same log, defined by an owner-approved weight table it
  does not yet have.