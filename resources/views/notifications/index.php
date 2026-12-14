<h1 class="page-title">
    Notifications
</h1>

<?php if (! empty($notifications)): ?>
    <div class="mb-3" style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:center">
        <form method="POST" action="/notifications/read">
            <?= csrf_field() ?>
            <button type="submit" class="btn">Mark all read</button>
        </form>
        <a class="btn" href="/notifications/preferences">Preferences</a>
    </div>

    <div class="mb-3" style="display:flex;gap:.5rem;flex-wrap:wrap">
        <a class="btn" href="/notifications" style="<?= $category === '' ? 'font-weight:700' : '' ?>">All</a>
        <?php foreach ($categories as $slug => $type): ?>
            <a class="btn" href="/notifications?category=<?= urlencode($slug) ?>"
               style="<?= $category === $slug ? 'font-weight:700' : '' ?>">
                <?= htmlspecialchars(ucwords(str_replace('_', ' ', $slug))) ?>
            </a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if (empty($notifications)): ?>
    <div class="card">
        <?php if ($category !== ''): ?>
            Nothing in this category yet.
        <?php else: ?>
            No notifications yet.
        <?php endif; ?>
    </div>
<?php else: ?>
    <?php foreach ($notifications as $notification): ?>
        <article class="card" style="<?= $notification['is_read'] ? '' : 'border-left:3px solid currentColor' ?>">
            <div class="writ-content">
                <?php if ($notification['url'] !== null): ?>
                    <a href="<?= htmlspecialchars((string) $notification['url']) ?>">
                        <?= htmlspecialchars((string) $notification['label']) ?>
                    </a>
                <?php else: ?>
                    <?= htmlspecialchars((string) $notification['label']) ?>
                <?php endif; ?>
            </div>
            <div class="writ-meta">
                <?= htmlspecialchars((string) $notification['created_at']) ?>
                <?php if (! $notification['is_read']): ?>
                    &middot; <strong>unread</strong>
                    <form method="POST" action="/notifications/<?= (int) $notification['id'] ?>/read" style="display:inline">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn">Mark read</button>
                    </form>
                <?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>

    <?php if ($nextCursor !== null): ?>
        <form method="GET" action="/notifications" class="mt-3">
            <input type="hidden" name="cursor" value="<?= (int) $nextCursor ?>">
            <?php if ($category !== ''): ?>
                <input type="hidden" name="category" value="<?= htmlspecialchars($category) ?>">
            <?php endif; ?>
            <button type="submit" class="btn">Older notifications</button>
        </form>
    <?php endif; ?>
<?php endif; ?>