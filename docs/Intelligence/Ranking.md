# Ranking

DELIVERED as code, with the weights gate intact: `App\Ranking\Engines\RankingEngine`
orders feed candidates by deterministic recency (the approved behaviour).
Relevance ranking beyond recency requires owner-approved weights (WZP-PUB-03 /
OG-09) — the dead-stack `Weight` constants were never approved and were removed
(D-012). See the J row of the A-Z register. WZ-AZ-29 / BT6-07 (R-22).
