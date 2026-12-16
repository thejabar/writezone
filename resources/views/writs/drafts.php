<?php
/**
 * WZ-AZ-24 / WP-09: the draft management surface - the owner's own drafts.
 *
 * Only the owner reaches this surface (auth + the owner-keyed listing), and
 * the listing composes the T-01 restriction convention: a restricted owner
 * draft is hidden from everyone, the owner included. The actions are the
 * workflow's lifecycle transitions (publish / archive / delete); each runs
 * through its own route, which re-checks the gate, ownership and CSRF -
 * the buttons here are presentation, the routes are protection.
 */
?>
<h1>
    <i class="fa-solid fa-file-pen"></i>
    My Drafts
</h1>

<?php if (empty($drafts)): ?>
    <div class="card">
        <p>
            No drafts yet. Save a work-in-progress from the
            <a href="/writs/create">new writ</a> form.
        </p>
    </div>
<?php else: ?>
    <?php foreach ($drafts as $draft): ?>
        <article class="writ-card">
            <div class="writ-header">
                <span class="writ-meta">
                    draft · <?= htmlspecialchars((string) $draft->updated_at) ?>
                </span>
            </div>
            <div class="writ-content">
                <?= nl2br(htmlspecialchars(mb_substr((string) $draft->content, 0, 200))) ?><?= mb_strlen((string) $draft->content) > 200 ? '...' : '' ?>
            </div>
            <div class="writ-actions">
                <a href="/writs/<?= htmlspecialchars((string) $draft->public_id) ?>/edit">
                    Edit
                </a>
                <form method="POST" action="/writs/<?= htmlspecialchars((string) $draft->public_id) ?>/publish">
                    <?= csrf_field() ?>
                    <button type="submit" aria-label="Publish draft <?= htmlspecialchars((string) $draft->public_id) ?>">
                        Publish
                    </button>
                </form>
                <form method="POST" action="/writs/<?= htmlspecialchars((string) $draft->public_id) ?>/archive">
                    <?= csrf_field() ?>
                    <button type="submit" aria-label="Archive draft <?= htmlspecialchars((string) $draft->public_id) ?>">
                        Archive
                    </button>
                </form>
                <form method="POST" action="/writs/<?= htmlspecialchars((string) $draft->public_id) ?>/delete">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn danger" aria-label="Delete draft <?= htmlspecialchars((string) $draft->public_id) ?>">
                        Delete
                    </button>
                </form>
            </div>
        </article>
    <?php endforeach; ?>
<?php endif; ?>