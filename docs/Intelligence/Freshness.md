# Freshness

DELIVERED as code, not a document: `App\Intelligence\Processors\FreshnessProcessor`
runs in the live feed pipeline, and `App\Ranking\Scorers\FreshnessScorer` scores
candidates by recency (the approved behaviour — ranking weights are owner-gated,
OG-09). This stub previously claimed documentation that did not exist; it now
records the delivered facts. WZ-AZ-29 / BT6-07 (R-22).
