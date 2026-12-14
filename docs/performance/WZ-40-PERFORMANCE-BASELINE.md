# WZ-40 Performance Baseline

**Measured:** 2026-12-14, in the isolated test database, by
`tests/PerformanceBaselineRegression.php`.
**This is a baseline, not a result.** No before-and-after pair exists yet, so no
improvement is claimed. These are the figures WZ-41 starts from.

## Measured surfaces

| Surface | Baseline (clean database) | Baseline (accumulated database) |
|---|---|---|
| Following timeline (20 items) | 2.2 ms | 2.2 ms |
| Discover timeline (20 items) | 1.5 ms | 1.7 ms |
| Unified search (all domains) | 7.2 ms | 11.2 ms |
| Legacy writ search | 1.1 ms | 1.6 ms |
| Knowledge graph traversal (depth 2) | 9.8 ms | 11.4 ms |
| Notification centre page | 1.9 ms | 0.7 ms |
| Moderation queue | 4.3 ms | 2.6 ms |
| Profile registry | 2.3 ms | 1.3 ms |
| **Graph derivation** | **102 ms** | **167 ms** |

The clean-database figures come from a fresh run; the accumulated figures from a
database carrying earlier cycles' rows. The difference is itself a finding: most
surfaces are insensitive to table size at this scale, and derivation is not.

## The finding that matters

`deriveHashtagEdges` is two orders of magnitude slower than every other surface,
and it is the only one whose cost grows with the number of peer writs: it reads
peer content and re-parses hashtags in PHP, bounded at 200 peers. At 54 published
writs it takes 102 ms; at 282 it takes 167 ms.

**That is acceptable at this scale and it is the ceiling.** The measured bound is
the peer cap, not the algorithm: raise the cap and the cost rises linearly. The
directive's instruction was not to replace it with a more complex service without
evidence, so the evidence is recorded here and the decision belongs to WZ-41.

Recommended WZ-41 starting point, in order:
1. Move tag extraction out of the per-peer PHP parse: extract a writ's tags once,
   when it is written, into a table, and derive edges by joining tags rather than
   re-reading content. This is a design change with a clear before-and-after
   measurement available.
2. Only if (1) is insufficient, consider a stored derivation table refreshed on
   write.

Do not optimise anything else on this evidence. Every other surface is single-
digit milliseconds at this scale, and there is no measurement showing a problem.

## Query counts

Not measured this cycle: `Connection` does not count queries, and adding a counter
to a shared class to satisfy a report would be a change without evidence. WZ-41
may add a counter as part of a measured change.

## Reproduce

```
bash scripts/test/run-isolated.sh
```

The suite prints `BASELINE {...}` and asserts no surface exceeds its ceiling, so a
regression is caught by the suite rather than noticed by a user.