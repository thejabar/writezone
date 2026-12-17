# Intelligence Governance

**Delivered:** WZ-AZ-28 / batch 5 (BT5-05, WP-19). **Rule:** safety before capability — this document exists before any new intelligence capability is built, and no capability claim is made without it.

This is the governance record for every intelligence surface in WriteZone: what exists, what boundary each surface sits behind, what it may never do, and how a future capability earns its place. It is written from the delivered implementation, not from aspiration: every statement below is true of the code as of WZ-AZ-28.

---

## 1. The two intelligence boundaries

WriteZone has exactly two intelligence boundaries. There is no third, and none may be created without a recorded decision.

### 1.1 Local analysis boundary (delivered)

`App\Intelligence\Lab\IntelligenceLab` and the analyzer family (`Analysis\*Analyzer`, `Evaluation\*`, `Grammar\*`, `Summary\*`, `Language\*`) are **local, deterministic, and offline**: no external service call, no database write, no user data leaves the process. The lab surface (`/lab`, the Intelligence Studio) exposes this to signed-in users (WZ-AZ-28 / BT5-06 closed the F7 authentication gap). The language foundation (`LanguageRegistry`: 20 reserved language slots, English default/active, Urdu reserved; tokenisation and sentence boundaries tested by the A25–A27 suites) belongs to this boundary.

### 1.2 External classification boundary (constructed, gated, NO production caller)

`App\Intelligence\Remote\PythonClassificationClient` is the **only** approved external AI path: a classification service (`services/intelligence/`, Python) reachable only under the constraints below. It is fully constructed and tested (18 assertions), but **has no production caller** — the recorded finding F7 (route inventory) keeps this status: wiring a caller AND composing the gate together belongs to future approved capability work, not to a batch that has no capability requirement. Until then this boundary is built, tested, fail-closed, and unused.

Its constraints (all enforced in `PythonClassificationClientConfig::fromArray`, which returns null on any invalidity — the construction gate):

- **Transport:** HTTPS required; plain HTTP only to loopback (`localhost`/`127.0.0.1`/`::1`). No user/pass, query, fragment or path in the URL.
- **Authentication:** a 43-char base64url service token decoding to 32 bytes; key-id discipline; `active_key ∈ {current, next}`; next ≠ current; revoked keys validated and never active.
- **Function scope:** classification only (`/internal/v1/classifications`), taxonomy `wz-topics-v1`, language `en`. No generation, no embedding, no arbitrary prompts.
- **Resource limits:** text ≤ 32768 bytes and ≤ 8000 code points; connect timeout ≤ 250 ms; total deadline ≤ 5000 ms; retries ≤ 1. Out of range → invalid config → null client (fail closed).
- **Outcome discipline:** every failure mode is a first-class outcome (`feature_disabled`, `unsupported_language`, `configuration_unavailable`, text-validation failures, `total_deadline_exceeded`, retryable transport failures) — the client never throws at the boundary and never fabricates a classification.

**No other model provider exists or is approved. No unapproved paid service or spending is permitted at any point of this boundary.**

## 2. Configuration and consent

- `WRITEZONE_INTELLIGENCE_ENABLED` is the environment declaration the `intelligence.enabled` switch default reads (`config/features.php`), resolved through `FILTER_VALIDATE_BOOLEAN`.
- The switch is `fails_closed`: missing, unreadable or unparseable configuration resolves OFF. A broken switch must not silently open a door.
- `config/intelligence.php` is the fail-closed construction gate for the external boundary (invalid configuration → `PythonClassificationClientFactory::create` returns null).
- Enabling the switch is not a permission: the switch system's first rule stands — a switch never grants permission; authentication, authorisation, ownership and privacy checks run regardless of any switch.

## 3. Switch enforcement — current, honest status

- `intelligence.enabled` ("Approved AI operations through the Python service boundary") currently **gates no production path**, because the external boundary has no production caller (§1.2) and the local lab is not the Python boundary. This is recorded, not hidden: the switch's registered description scopes it to the external boundary, and gating the local lab with it would be a semantics change, deliberately not taken. Wiring the switch to a future capability entry is recorded open (F7 remediation).
- `recommendations.enabled` requires `knowledge_graph.enabled` + `intelligence.enabled`; it is off by default and has no interface (G10 names it as not-integrated rather than counting it as such).
- The local lab is behind authentication (BT5-06) and the existing rate-limit profile; it writes nothing and calls nothing external.

## 4. Content visibility and privacy restrictions

These rules are non-negotiable at every intelligence surface:

1. **No private, draft, restricted or inaccessible content may reach intelligence processing merely because an internal service can retrieve it.** Retrieval capability is not authorisation. The derivation content gate is the model: published + public + unrestricted, composed at the query level (the same rule every read surface makes; `KnowledgeGraphService::deriveHashtagEdges` peers query + `relatedContent` hydration).
2. **A graph relationship never grants access to the connected content.** Traversal returns identifiers; hydration composes the authoritative T-01 policy (R15/R16/R18 patterns); a restricted or invisible subject simply does not appear.
3. **No sensitive user data is sent to an external provider without an existing approved basis.** The classification contract carries text + language only; payloads are minimised; size caps bound them. User identity, handles, emails and private content are outside every external payload.
4. **Event payloads stay minimal:** domain-event contracts carry identifiers, never content (the writ events' contracts are `{writ_id, author_id, ...}` by construction).
5. **Closed accounts are not intelligence subjects:** their content follows the ordinary visibility rules (published + public + unrestricted), and their sessions are refused at every authenticated surface (WP-13 chokepoint).

## 5. Event-driven intelligence

Intelligence consumers ride the durable event bus (WP-02/WP-05) and nothing else:

- Mapping expansion is an explicit, recorded decision under the WP-05 discipline (the D-011 precedent; BT5-01's derivation consumer is the second recorded expansion).
- Durable recording, atomic claiming, idempotent consumption, bounded processing, explicit failure outcomes, bounded explicit retry (never automatic), stale-claim recovery: all inherited unchanged from the event bus.
- No second event bus, queue or dispatcher exists or may be created (see the T-14 queue decision, D-013).
- Historical events are never replayed without an existing approved procedure.

## 6. Resource and execution limits

The platform has no queue infrastructure (capacity record, WZ-AZ-23). Every bounded mechanism is a recorded policy, not an accident:

| Mechanism | Bound |
|---|---|
| Derivation peer scan | 200 peers per publication (id-ordered, deterministic) |
| Fan-out audience (D-011) | 500 recipients per event, oldest follow first |
| Graph traversal | MAX_DEPTH 3; MAX_RESULTS 200; relatedContent limit ≤ 50 |
| Dispatch run | limit capped at 500 |
| Stale-claim recovery | 120 s (dispatch CLI) |
| Bounded retry | operator-only, attempt ceiling (default 3) |
| External classification | 32768 bytes / 8000 code points / 250 ms connect / 5000 ms total / 1 retry |

**No claim of production-grade asynchronous processing is made anywhere:** all processing is bounded synchronous or existing event-reader processing, invoked by operators.

## 7. Stub resolution record (BT5-05)

The 13 zero-byte files under `App\Intelligence\` (six analyzer/report stub pairs — Academic, Argument, Humanization, Seo, Style, Tone — plus `Signals\QualitySignal.php`) were resolved deliberately in WZ-AZ-28: **removed**, with the census re-verified per file before removal (zero references anywhere in `app/`, `tests/`, `scripts/`, `core/`, `routes/`, `services/`, `bootstrap/` — R-22's no-blanket-deletion rule satisfied by per-file verification, not by assumption).

Rationale per stub: no canonical specification exists for any of the six capability pairs; none appears in the approved A–Z scope; the live analysis family (Content/Grammar/Punctuation/Readability/Sentence/Vocabulary/Word) plus the Evaluation and Summary engines cover the delivered capability. `Signals\QualitySignal` was orphaned beside the live `FreshnessSignal`/`RelationshipSignal` pair.

**Governance rule going forward:** a future intelligence capability starts from a specification and a governance assessment — not from a stub. A stub with no specification is not a plan; it is a placeholder that obscures the boundary story (the dead-engine-stack finding, D-012, is the same lesson in a different directory).

## 8. Scheduled work governance (T-14)

See D-013: the durable event store is the platform's work queue; the consumer framework and dispatch CLI are the durable job runner; scheduled work is operator-invoked, bounded, target-guarded, with explicit retry. No daemon scheduler exists; a scheduler would be a separate owner-approved decision.

## 9. What this governance does NOT approve

- No generation, no embedding, no semantic search, no ranking weights (owner-gated: WZP-PUB-03 / OG-09).
- No new model provider, no paid service, no spending.
- No processing of private, draft, restricted or inaccessible content at any boundary.
- No claim that the platform-wide authorisation problem is resolved (it remains open; R13D-07 remains owner-side).