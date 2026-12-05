<div class="page-header">
    <div>
        <h1><i class="fa-solid fa-bookmark"></i> Bookmarks</h1>
        <p class="page-sub">Your saved knowledge for later reading.</p>
    </div>
</div>

<?php if (empty($writs)): ?>
    <div class="card empty-state"><i class="fa-regular fa-bookmark"></i><p>No bookmarks yet. Save writs to read them later.</p><a class="btn" href="/writs">Browse writs</a></div>
<?php else: ?>
    <?php foreach ($writs as $writ): ?>
        <article class="writ-card">
            <div class="writ-header">
                <a class="writ-author" href="/@<?= htmlspecialchars((string)$writ->handle, ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-user"></i> @<?= htmlspecialchars((string)$writ->handle, ENT_QUOTES, 'UTF-8') ?></a>
                <span class="writ-meta"><i class="fa-regular fa-clock"></i> <?= htmlspecialchars((string)$writ->created_at, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <div class="writ-content"><?= \App\Services\MentionService::render((string)$writ->content) ?></div>
            <div class="writ-actions">
                <a href="/writs/<?= htmlspecialchars((string)$writ->public_id, ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-eye"></i> Read</a>
                <form method="POST" action="/bookmarks/<?= htmlspecialchars((string)$writ->public_id, ENT_QUOTES, 'UTF-8') ?>/delete" style="display:inline">
                    <?= csrf_field() ?>
                    <button type="submit" class="icon-button" title="Remove bookmark" aria-label="Remove bookmark"><i class="fa-solid fa-bookmark"></i></button>
                </form>
            </div>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
