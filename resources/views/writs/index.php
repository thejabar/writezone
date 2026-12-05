<div class="page-header">
    <div>
        <h1><i class="fa-solid fa-newspaper"></i> Knowledge Feed</h1>
        <p class="page-sub">Latest writs from the WriteZone community. Read, discuss, and discover new knowledge.</p>
    </div>
    <?php if (\Core\Authentication\Auth::check()): ?>
        <a class="btn-primary" href="/writs/create"><i class="fa-solid fa-pen-to-square"></i> Publish Writ</a>
    <?php endif; ?>
</div>

<?php if (empty($writs)): ?>
    <div class="card empty-state">
        <i class="fa-solid fa-feather-pointed"></i>
        <p>No writs published yet.</p>
    </div>
<?php else: ?>
    <?php foreach ($writs as $candidate): ?>
        <?php $item = $candidate->item(); ?>
        <article class="writ-card">
            <div class="writ-header">
                <a class="writ-author" href="/@<?= htmlspecialchars((string)$item->handle, ENT_QUOTES, 'UTF-8') ?>">
                    <i class="fa-solid fa-user"></i> @<?= htmlspecialchars((string)$item->handle, ENT_QUOTES, 'UTF-8') ?>
                </a>
                <span class="writ-meta"><i class="fa-regular fa-clock"></i> <?= htmlspecialchars((string)$item->created_at, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <div class="writ-content">
                <?= \App\Services\MentionService::render((string)$item->content) ?>
            </div>
            <div class="writ-actions">
                <a href="/writs/<?= htmlspecialchars((string)$item->public_id, ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-eye"></i> Read</a>
            </div>
        </article>
        <?php require BASE_PATH . '/resources/views/partials/intelligence-panel.php'; ?>
    <?php endforeach; ?>
<?php endif; ?>
