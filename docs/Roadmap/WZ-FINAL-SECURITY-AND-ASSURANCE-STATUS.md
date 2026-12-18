# WriteZone — Final Security and Assurance Status

**WZ-AZ-29 / batch 6.** The comprehensive security assessment (directive §8). It distinguishes what is tested, what is implemented, what was audited, what was not, and what requires independent assurance. **The platform-wide object-level authorisation problem is NOT declared resolved** — the per-batch audits are scope-bounded, and the review leg is structurally absent (OG-10: no independent reviewer; 0 PR reviews programme-wide).

---

## 1. Security controls (implemented, tested, never switchable)

| Control | Implementation | Test evidence |
|---|---|---|
| CSRF | `CsrfMiddleware` on every state-changing route; session-stable tokens | `SecurityCsrfRegression`; per-suite CSRF-less refusals (PC-14b, PB suites) |
| Sessions | hardened cookies, regeneration on login, destroy on closure/epoch change | `SessionSecurityRegression`; AL-16 |
| Rate limiting | per-IP and per-user profiles (login 5/300, register, auth_action, lab, password_recovery) | `RateLimitMiddlewareRegression`, `RateLimitH4Regression`, `RateLimitRouterRegression` |
| Output escaping | `htmlspecialchars` in every view | the rendering conventions; FrontendIntegration |
| Authorisation | RBAC (roles/permissions/audit), object-level policies, the chokepoint middleware | `AuthorizationRegression`, `RbacFoundationRegression`, `RbacScopeUniquenessMigrationRegression`, `Phase3DSecurityRegression` |
| Request boundary | `RequestBoundaryMiddleware` (global) | `RequestBoundaryRegression`, `RequestBoundaryRouterRegression` |
| Target guard | `MigrationTargetGuard` (code-controlled allowlist, production blocked, local/test only) | `MigrationTargetSafetyRegression` (MTS-01…12), `MigrationDdlAuditRegression`, the PB-04c refusal |

## 2. Boundary-by-boundary assessment

| Boundary | Implemented | Audited (batch scope) | Test evidence | Status |
|---|---|---|---|---|
| Authentication | login/logout/session + epoch | yes (WZ-AZ-20) | AL-suite; PB suites | tested; the credential-stuffing surface is rate-limited, not verified-identity-hardened |
| Session invalidation | credentials-epoch + closure destroy | yes (WZ-AZ-20, re-verified batch 3/4/5/6) | AL-07/16, PC-10, PB | pass |
| Object-level authorisation (profile) | the write targets `Auth::id()` by construction | yes (batch 3) | PC-07/08 | pass for this boundary |
| Object-level authorisation (platform-wide) | policies + RBAC exist; **not every surface audited to the same depth** | partial (batch 3 scope-bounded) | per-batch suites | **OPEN — the platform-wide claim is NOT made** |
| Cross-user isolation | every write keys on `Auth::id()`; forged identifiers ignored | yes (batches 3–6) | PC-08, SJ-02c/d, KI adversarial | pass for the audited boundaries |
| Content visibility (T-01) | composed at the query level on every read surface | yes (all batches) | `ReadSurfaceInventoryRegression` (R1–R28), the per-surface suites | pass; the inventory is the completeness control |
| Community membership | `canSee`/`assertCanManage`; membership never widens content access | yes (batches 4, 6) | CT-suite, PB-03 | pass |
| Relationship manipulation | writes key on `Auth::id()`; self-follow refused; duplicates idempotent | yes (batch 4) | SJ-02, SJ-05 | pass |
| Restricted content | NOT EXISTS composition at the query level everywhere; analytics and derivation exclude it | yes (all batches) | R15, KI-01i/02e, PB | pass |
| Unlisted content | excluded from discovery by the visibility predicates | yes (batch 5/6) | KI-01g, TS-suite | pass |
| Account closure | D-008 soft closure; chokepoint; rows preserved; fan-out excludes | yes (all batches) | AL, SJ-05, KI-01c | pass |
| Search & discovery | query-level predicates; per-domain bounds | yes (batch 5/6) | TS, KI-02, CB-04 | pass |
| Bookmark/library access | never an access grant; re-authorised at read time | yes (batch 2) | BL-suite | pass |
| Event payloads | identifiers only (the contracts); no content, no secrets | yes (batches 2/5) | ER contracts, KI-01h | pass |
| Notification destinations | recipient resolution under visibility; owner re-check at render | yes (batches 4/5) | ER-04, SJ-06d | pass |
| Intelligence processing | the two governance boundaries; the consumer content gate; the fail-closed Python config | yes (batch 5/6) | GOVERNANCE, KI-01i, PythonClassificationClient | pass within the governance boundary |
| Media access | no media surface exists (upload deferred — OG-06-adjacent) | n/a | PC-11 pins the absence | deferred with the blocker |
| Administrative boundaries | `platform.admin.access` middleware; analytics is its first attachment | yes (batch 6) | PB-01d/e | pass |
| API and route enforcement | no public API (the pinned guard); route enforcement per middleware | yes | PC-15, PB-08a, SecurityComposition | pass |
| Database integrity | FK graph, CHECK constraints, generated-column uniqueness, guarded migrations, the DDL auditor | yes | MigratorRetry, RbacScopeUniqueness, DDL-audit suites | pass |
| Rate limiting | the profiles + the router | yes | RateLimit suites | pass |
| Input validation | service-boundary validation (ProfileService, ModerationService asserts, QaService, analytics bounds) | yes | PC-03, the per-service suites | pass |
| Error disclosure | the generic 500 (request-id only in debug); the 404/503 confirm-nothing discipline | yes | ErrorHandler suites; HttpJourney | pass |
| Feature-switch bypasses | G1–G10 + route enforcement | yes (all batches) | FeatureSwitch suites | pass |
| Logging redaction/rotation/retention | the R-10 remediation (BT6-03) | yes (batch 6) | the ErrorHandler path (exercised by every suite) | pass; retention ownership recorded |

## 3. Findings

| Finding | Severity | Status |
|---|---|---|
| R13D-07 (the exposure review) | HIGH | **OPEN — owner-side.** Retains its specialist-review and independent-assurance requirements. Never self-closed; not touched by any batch. |
| Platform-wide object-level authorisation | (programme-level) | **OPEN by scope** — five batch-scoped audits (profile, social/community, intelligence/knowledge, analytics/ops) pass their boundaries; the platform-wide claim requires the review leg (OG-10) and a decided audit scope. |
| F7 (intelligence switch not wired to a caller) | recorded | OPEN by design — capability-first ruled out by the governance document. |
| Private-join HTTP seam | recorded | OPEN — needs an owner-confirmed design (recorded batch 4). |
| Unverified identity (no mail) | structural | OPEN — the reputation precondition and an A-domain hardening gap (governance class, owner decision). |
| R-10 (logging) | Medium | **CLOSED — batch 6** (redaction/rotation/retention/permissions). |
| R-21 (schema snapshot) | Low | **CLOSED — batch 6** (regenerated, reproducible). |
| R-22 (zero-byte stubs) | Low | **CLOSED — batch 6** (140 → 1 deliberate file, the pinned no-API guard). |

## 4. Independent assurance (the structural gap)

- **No independent reviewer exists** (OG-10): every REVIEWED/ACCEPTED claim in the programme is blocked. 0 PR reviews across all batches.
- **No specialist authority is appointed** (OG-11): Trust & Safety, accessibility, performance review — all unassigned.
- **R13D-07** keeps its specialist-review and independent-assurance requirements; it is not closable by self-review.
- **The honest assurance statement:** the platform's security posture is **implemented and self-tested** (84 suites, adversarial journeys per batch, the read-surface inventory, the fail-closed guard), with five scope-bounded authorisation audits delivered. It is **not independently assured**. Production exposure before independent assurance would be a governance violation, not an engineering milestone.

## 5. What a reviewer should start with

1. The read-surface inventory (every surface + its visibility rule) — the completeness control for authorisation.
2. The per-batch authorisation audits (batches 3–6 stage reports) — the adversarial journeys and their refusals.
3. The chokepoint + closure discipline (WP-13, D-008) and the fan-out/derivation content gates (D-011, BT5-01).
4. The switch register (G1–G10) and the target guard (MTS) — the fail-closed foundations.
5. R13D-07 — the open HIGH finding and its assurance requirements.