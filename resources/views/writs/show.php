<p>
    <a href="/@<?= htmlspecialchars($writ->handle) ?>">
        <i class="fa-regular fa-user"></i>
        @<?= htmlspecialchars($writ->handle) ?>
    </a>
</p>
<p>
    <?= \App\Services\MentionService::render(
    $writ->content
) ?>
</p>
<?php require BASE_PATH . '/resources/views/partials/reactions.php'; ?>
<?php
// WZ-AZ-19 / WP-06: the related-content surface existed as a route and view
// but nothing linked to it. The link is gated by the same switch the route
// enforces, so the entry and the refusal cannot drift apart.
if (\App\Services\FeatureSwitches::enabled('knowledge_graph.enabled')):
    ?>
    <p>
        <a href="/writs/<?= htmlspecialchars(
            $writ->public_id
        ) ?>/related" aria-label="Related content">
            <i class="fa-solid fa-diagram-project"></i>
            Related content
        </a>
    </p>
<?php endif; ?>
<?php require BASE_PATH . '/resources/views/partials/report-form.php'; ?>
<hr>
<?php if (
    \Core\Authentication\Auth::check()
): ?>
    <?php // WZ-AZ-25 / T-09: the saved state decides the control - remove a
          // bookmark where one exists, offer one where it does not. Both are
          // plain POST forms (the app is form-driven), owner-scoped at the
          // route, and the detail page re-authorises the writ itself (T-01):
          // the bookmark control never changes what this page may show. ?>
    <?php if (! empty($bookmarked)): ?>
        <form
            method="POST"
            action="/bookmarks/<?= htmlspecialchars(
                $writ->public_id
            ) ?>/delete"
        >
            <?= csrf_field() ?>
            <button type="submit" aria-label="Remove bookmark">
                <i class="fa-solid fa-bookmark"></i>
                Remove Bookmark
            </button>
        </form>
    <?php else: ?>
        <form
            method="POST"
            action="/bookmarks/<?= htmlspecialchars(
                $writ->public_id
            ) ?>"
        >
            <?= csrf_field() ?>
            <button type="submit" aria-label="Save bookmark">
                <i class="fa-regular fa-bookmark"></i>
                Save Bookmark
            </button>
        </form>
    <?php endif; ?>
    <hr>
<?php endif; ?>
<h2>
    <i class="fa-solid fa-comments"></i>
    Discussion
</h2>
<?php require BASE_PATH
    . '/resources/views/comments/form.php'; ?>
<br>
<?php if (empty($comments)): ?>
    <div class="card">
        <p>
            No comments yet.
        </p>
    </div>
<?php else: ?>
    <?php foreach ($comments as $comment): ?>
        <?php require BASE_PATH
            . '/resources/views/comments/item.php'; ?>
        <br>
    <?php endforeach; ?>
<?php endif; ?>
<hr>
<small>
    <i class="fa-solid fa-hashtag"></i>
    <a href="/writs/<?= htmlspecialchars(
        $writ->public_id
    ) ?>">
        <?= htmlspecialchars(
            $writ->public_id
        ) ?>
    </a>
</small>
<?php if (
    \Core\Authentication\Auth::check()
    && \Core\Authentication\Auth::id()
        === (int) $writ->user_id
): ?>
    <hr>
    <div class="writ-actions">
        <a
            href="/writs/<?= htmlspecialchars(
                $writ->public_id
            ) ?>/edit"
            class="icon-button"
            title="Edit writ"
            aria-label="Edit writ"
        >
            <i class="fa-regular fa-pen-to-square"></i>
        </a>
        <form
            method="POST"
            action="/writs/<?= htmlspecialchars(
                $writ->public_id
            ) ?>/delete"
            data-confirm="Delete this writ permanently?"
        >
            <?= csrf_field() ?>
            <button
                type="submit"
                class="icon-button danger"
                title="Delete writ"
                aria-label="Delete writ"
            >
                <i class="fa-regular fa-trash-can"></i>
            </button>
        </form>
    </div>
<?php endif; ?>