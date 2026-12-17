<?php
/**
 * WZ-AZ-28 / batch 5 (BT5-02): the related surface, extended to second-hop
 * navigation. The traversal machinery (KnowledgeGraphService::related) always
 * existed; the UI gap was that a related item offered only "View" - reaching
 * the NEXT hop meant detouring through the item's writ page. Every item now
 * carries its own "Related" entry, so the graph can be traversed directly:
 * from this surface, any related item's related surface is one click away.
 *
 * No new access rule: the "Related" entry is the existing /writs/{id}/related
 * route, which resolves its origin through the authoritative T-01 policy (a
 * hidden origin is a 404, the R18 pattern) and whose hydration composes the
 * published-public-restriction rule. A graph relationship still never grants
 * access to the connected content.
 */

$firstHop = array_values(array_filter(
    $related,
    static fn (array $item): bool => (int) ($item['distance'] ?? 0) === 1
));
$secondHop = array_values(array_filter(
    $related,
    static fn (array $item): bool => (int) ($item['distance'] ?? 0) >= 2
));
?>
<h1 class="page-title">
    Related knowledge
</h1>

<p class="writ-meta">
    Content connected to
    <a href="/writs/<?= htmlspecialchars((string) $writ->public_id) ?>">
        <?= htmlspecialchars((string) $writ->public_id) ?>
    </a>
    through the knowledge graph.
</p>

<?php if (empty($related)): ?>

    <div class="card">
        <p>Nothing is connected to this content yet.</p>
    </div>

<?php else: ?>

    <?php
    // WZ-AZ-28 / BT5-02: the hop structure is stated, not left implicit -
    // a reader can see how far the graph reached for each item.
    $renderSection = static function (string $heading, array $items): void {
        if ($items === []) {
            return;
        }
        ?>
        <h2 class="page-title">
            <?= htmlspecialchars($heading) ?>
        </h2>
        <?php foreach ($items as $item): ?>
            <article class="card">
                <div class="writ-header">
                    <a class="writ-author" href="/@<?= htmlspecialchars((string) $item['handle']) ?>">
                        <i class="fa-solid fa-user"></i>
                        @<?= htmlspecialchars((string) $item['handle']) ?>
                    </a>
                    <span class="writ-meta">
                        <?= htmlspecialchars((string) $item['created_at']) ?>
                    </span>
                </div>

                <div class="writ-content">
                    <?= nl2br(htmlspecialchars((string) $item['content'])) ?>
                </div>

                <div class="writ-meta">
                    <?php /* The reason the graph reached this content is stated rather than
                             left implicit: a reader should be able to see why something is
                             related rather than trusting a score. */ ?>
                    <?= (int) $item['distance'] === 1 ? 'Directly connected' : 'Connected through a neighbour' ?>
                    &middot;
                    <?= htmlspecialchars(str_replace('_', ' ', (string) $item['via'])) ?>
                </div>

                <div class="writ-actions">
                    <a href="/writs/<?= htmlspecialchars((string) $item['public_id']) ?>">
                        <i class="fa-solid fa-eye"></i>
                        View
                    </a>
                    <?php // WZ-AZ-28 / BT5-02: the second hop - this item's own related
                          // surface, one click away. No switch check is needed here: this
                          // surface only renders when knowledge_graph.enabled is on (the
                          // controller's gate is the authority - off means 503, and these
                          // items never render). The entry is the existing route, which
                          // resolves its origin through the T-01 policy. ?>
                    <a href="/writs/<?= htmlspecialchars((string) $item['public_id']) ?>/related">
                        <i class="fa-solid fa-diagram-project"></i>
                        Related
                    </a>
                </div>
            </article>
        <?php endforeach; ?>
        <?php
    };

    $renderSection('First hop', $firstHop);
    $renderSection('Second hop', $secondHop);

    ?>
    <p class="writ-meta">
        Each item links to its own related surface: the graph can be traversed
        hop by hop. Connections never grant access - a related item the viewer
        cannot read is simply absent.
    </p>

<?php endif; ?>