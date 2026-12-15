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

    <?php foreach ($related as $item): ?>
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
            </div>
        </article>
    <?php endforeach; ?>

<?php endif; ?>