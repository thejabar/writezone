<div class="page-header">
    <div>
        <h1><i class="fa-solid fa-hashtag"></i> #<?= htmlspecialchars((string)$tag, ENT_QUOTES, 'UTF-8') ?></h1>
        <p class="page-sub"><?= count($writs) ?> writ<?= count($writs) === 1 ? '' : 's' ?> found in this topic.</p>
    </div>
    <a class="btn" href="/search?q=%23<?= urlencode((string)$tag) ?>"><i class="fa-solid fa-magnifying-glass"></i> Search topic</a>
</div>

<?php if (empty($writs)): ?>
    <div class="card empty-state"><i class="fa-solid fa-hashtag"></i><p>No writs found for this hashtag.</p></div>
<?php else: ?>
    <?php foreach ($writs as $writ): ?>
        <article class="writ-card">
            <div class="writ-header">
                <a class="writ-author" href="/@<?= htmlspecialchars((string)$writ->handle, ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-user"></i> @<?= htmlspecialchars((string)$writ->handle, ENT_QUOTES, 'UTF-8') ?></a>
                <span class="writ-meta"><i class="fa-regular fa-clock"></i> <?= htmlspecialchars((string)$writ->created_at, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <div class="writ-content"><?= \App\Services\MentionService::render((string)$writ->content) ?></div>
            <div class="writ-actions"><a href="/writs/<?= htmlspecialchars((string)$writ->public_id, ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-eye"></i> Read</a></div>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
