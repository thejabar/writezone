<article class="card">
    <div class="card-header">
        <div>
            <a class="writ-author" href="/@<?= htmlspecialchars((string)$writ->handle, ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-user-circle"></i> @<?= htmlspecialchars((string)$writ->handle, ENT_QUOTES, 'UTF-8') ?>
            </a>
            <div class="writ-meta"><i class="fa-regular fa-clock"></i> <?= htmlspecialchars((string)$writ->created_at, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
        <div class="toolbar">
            <?php if (\Core\Authentication\Auth::check()): ?>
                <?php if (!empty($isBookmarked)): ?>
                    <form method="POST" action="/bookmarks/<?= htmlspecialchars((string)$writ->public_id, ENT_QUOTES, 'UTF-8') ?>/delete">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn"><i class="fa-solid fa-bookmark"></i> Saved</button>
                    </form>
                <?php else: ?>
                    <form method="POST" action="/bookmarks/<?= htmlspecialchars((string)$writ->public_id, ENT_QUOTES, 'UTF-8') ?>">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn"><i class="fa-regular fa-bookmark"></i> Save</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="writ-content" style="font-size:1.05rem; line-height:1.8;">
        <?= \App\Services\MentionService::render((string)$writ->content) ?>
    </div>

    <div class="writ-actions" style="margin-top:1rem;">
        <span class="meta-pill"><i class="fa-solid fa-hashtag"></i> <?= htmlspecialchars((string)$writ->public_id, ENT_QUOTES, 'UTF-8') ?></span>
        <?php if (\Core\Authentication\Auth::check() && \Core\Authentication\Auth::id() === (int) $writ->user_id): ?>
            <a href="/writs/<?= htmlspecialchars((string)$writ->public_id, ENT_QUOTES, 'UTF-8') ?>/edit" class="icon-button" title="Edit writ" aria-label="Edit writ"><i class="fa-regular fa-pen-to-square"></i></a>
            <form method="POST" action="/writs/<?= htmlspecialchars((string)$writ->public_id, ENT_QUOTES, 'UTF-8') ?>/delete" data-confirm="Delete this writ permanently?">
                <?= csrf_field() ?>
                <button type="submit" class="icon-button danger" title="Delete writ" aria-label="Delete writ"><i class="fa-regular fa-trash-can"></i></button>
            </form>
        <?php endif; ?>
    </div>
</article>

<section class="card">
    <div class="section-head">
        <h2><i class="fa-solid fa-comments"></i> Discussion</h2>
    </div>
    <?php require BASE_PATH . '/resources/views/comments/form.php'; ?>
    <div style="margin-top:1rem;">
        <?php if (empty($comments)): ?>
            <div class="empty-state"><i class="fa-regular fa-comments"></i><p>No comments yet. Start the discussion.</p></div>
        <?php else: ?>
            <?php foreach ($comments as $comment): ?>
                <?php require BASE_PATH . '/resources/views/comments/item.php'; ?>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</section>
