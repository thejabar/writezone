<h1 class="page-title">
    <?= htmlspecialchars((string) $heading) ?>
</h1>

<p class="writ-meta">
    <?= htmlspecialchars((string) $subheading) ?>
</p>

<?php if (empty($items)): ?>

    <div class="card">
        Nothing to show here yet.
    </div>

<?php else: ?>

    <?php foreach ($items as $item): ?>

        <article class="writ-card">

            <div class="writ-header">

                <a
                    class="writ-author"
                    href="/@<?= htmlspecialchars((string) $item['handle']) ?>"
                >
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
                <i class="fa-solid fa-comment"></i>
                <?= (int) $item['comment_count'] ?>
                &middot;
                <i class="fa-solid fa-heart"></i>
                <?= (int) $item['reaction_count'] ?>
            </div>

            <div class="writ-actions">

                <a href="/writs/<?= htmlspecialchars((string) $item['public_id']) ?>">

                    <i class="fa-solid fa-eye"></i>

                    View

                </a>

            </div>

        </article>

    <?php endforeach; ?>

    <?php if ($nextCursor !== null): ?>
        <form method="GET" action="" class="mt-3">
            <input type="hidden" name="cursor" value="<?= (int) $nextCursor ?>">
            <button type="submit" class="btn">Older</button>
        </form>
    <?php endif; ?>

<?php endif; ?>