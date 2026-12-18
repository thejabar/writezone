# Relationship

DELIVERED as code: `App\Intelligence\Processors\RelationshipProcessor` scores
feed candidates by the viewer's follow relationships (the live pipeline stage;
the superseded `App\Engines\Feed\RelationshipEngine` was removed in D-012).
The social-graph boundary itself is the G domain (`FollowController`, the
durable bus's fan-out consumer). WZ-AZ-29 / BT6-07 (R-22).
