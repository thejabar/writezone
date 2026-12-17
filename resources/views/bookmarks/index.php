<?php
/**
 * WZ-AZ-25 / T-12: the personal Content Library - the owner's saved content.
 *
 * A bookmark is a pointer, never an access grant: every item here was listed
 * under the authoritative writ access policy (T-01), and each destination
 * re-authorises on its own route. The listing is bounded and deterministically
 * ordered (Bookmark::LIST_LIMIT); the bound is stated below rather than hidden.
 * The remove action is the owner-scoped, idempotent unsave (T-09).
 */
?>
<h1>
    <i class="fa-solid fa-bookmark"></i>
    My Library
</h1>

<p>
    Your saved content. Each item links to a destination that re-checks access
    on its own route — a bookmark never grants access to content you cannot
    otherwise read.
</p>

<?php if (empty($writs)): ?>
    <div class="card">
        <p>
            You have not saved anything yet. Use
            <strong>Save Bookmark</strong> on any writ to keep it here.
        </p>
    </div>
<?php else: ?>
    <p>
        <?= count($writs) ?>
        saved item<?= count($writs) === 1 ? '' : 's' ?>.
        <?php if (count($writs) >= \App\Models\Bookmark::LIST_LIMIT): ?>
            Showing the most recent <?= \App\Models\Bookmark::LIST_LIMIT ?>;
            the library is bounded — older saves are not listed.
        <?php endif; ?>
    </p>

    <?php foreach ($writs as $writ): ?>
        <article class="writ-card">
            <div class="writ-header">
                <a
                    class="writ-author"
                    href="/@<?= htmlspecialchars(
                        $writ->handle
                    ) ?>"
                >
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
                    View
                </a>
                <form
                    method="POST"
                    action="/bookmarks/<?= htmlspecialchars(
                        $writ->public_id
                    ) ?>/delete"
                >
                    <?= csrf_field() ?>
                    <button type="submit" aria-label="Remove <?= htmlspecialchars(
                        $writ->public_id
                    ) ?> from library">
                        Remove
                    </button>
                </form>
            </div>
        </article>
    <?php endforeach; ?>
<?php endif; ?>