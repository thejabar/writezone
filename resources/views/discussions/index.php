<h1 class="page-title">
    <?= htmlspecialchars((string) $heading) ?>
</h1>

<div class="mb-3">
    <a class="btn" href="/discussions/create">Start a discussion</a>
</div>

<?php if (empty($discussions)): ?>

    <div class="card">
        No discussions yet.
    </div>

<?php else: ?>

    <?php foreach ($discussions as $discussion): ?>
        <article class="card">
            <h2>
                <a href="/discussions/<?= (int) $discussion['id'] ?>">
                    <?= htmlspecialchars((string) $discussion['title']) ?>
                </a>
            </h2>
            <span class="writ-meta">
                started by
                <a href="/@<?= htmlspecialchars((string) ($discussion['handle'] ?? '')) ?>">
                    @<?= htmlspecialchars((string) ($discussion['handle'] ?? '')) ?>
                </a>
                &middot; <?= htmlspecialchars((string) ($discussion['created_at'] ?? '')) ?>
            </span>
        </article>
    <?php endforeach; ?>

<?php endif; ?>