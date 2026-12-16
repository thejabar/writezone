<h1>
    <i class="fa-solid fa-hashtag"></i>
    #<?= htmlspecialchars($tag) ?>
</h1>

<?php if (! empty($archived)): ?>
    <div class="card">
        This tag is archived: it is hidden from topic discovery, and the
        content that carries it is unchanged.
        <?php if (! empty($canModerate)): ?>
            <form method="POST" action="/tags/<?= (int) $tagId ?>/restore">
                <?= csrf_field() ?>
                <button type="submit" class="btn">Restore tag</button>
            </form>
        <?php endif; ?>
    </div>
<?php endif; ?>

<p>
    <?= count($writs) ?>
    writ<?= count($writs) === 1 ? '' : 's' ?>
    found.
    <a href="/tags">Browse all topics</a>
</p>

<?php if (! empty($archived) === false && ! empty($canModerate)): ?>
    <form method="POST" action="/tags/<?= (int) $tagId ?>/archive">
        <?= csrf_field() ?>
        <button type="submit" class="btn danger" aria-label="Archive tag <?= htmlspecialchars($tag) ?>">
            Archive tag
        </button>
    </form>
<?php endif; ?>

<hr>
<?php if (empty($writs)): ?>
    <div class="card">
        <p>
            No writs found for this hashtag.
        </p>
    </div>
<?php else: ?>
    <?php foreach ($writs as $writ): ?>
        <article class="writ-card">
            <div class="writ-header">
                <a
                    class="writ-author"
                    href="/@<?= htmlspecialchars(
                        $writ->handle
                    ) ?>"
                >
                    <i class="fa-solid fa-user"></i>
                    @<?= htmlspecialchars(
                        $writ->handle
                    ) ?>
                </a>
                <span class="writ-meta">
                    <?= htmlspecialchars(
                        $writ->created_at
                    ) ?>
                </span>
            </div>
            <div class="writ-content">
                <?= \App\Services\MentionService::render(
                    $writ->content
                ) ?>
            </div>
            <div class="writ-actions">
                <a href="/writs/<?= htmlspecialchars(
                    $writ->public_id
                ) ?>">
                    <i class="fa-solid fa-eye"></i>
                    View
                </a>
            </div>
        </article>
    <?php endforeach; ?>
<?php endif; ?>