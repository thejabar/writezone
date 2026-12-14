<h1 class="page-title">
    <?= htmlspecialchars((string) $discussion['title']) ?>
</h1>

<span class="writ-meta">
    started by
    <a href="/@<?= htmlspecialchars((string) ($discussion['handle'] ?? '')) ?>">
        @<?= htmlspecialchars((string) ($discussion['handle'] ?? '')) ?>
    </a>
    &middot; <?= htmlspecialchars((string) ($discussion['created_at'] ?? '')) ?>
</span>

<p>
    <?= \App\Services\MentionService::render((string) $discussion['body']) ?>
</p>

<hr>

<?php if (\Core\Authentication\Auth::check()
    && (int) \Core\Authentication\Auth::id() === (int) $discussion['author_id']): ?>
    <a class="btn" href="/discussions/<?= (int) $discussion['id'] ?>/edit">Edit</a>
    <hr>
<?php endif; ?>

<?php require BASE_PATH . '/resources/views/partials/report-form.php'; ?>

<hr>

<h2>
    <i class="fa-solid fa-comments"></i>
    Replies
</h2>

<?php if (\Core\Authentication\Auth::check()): ?>

    <form method="POST" action="/discussions/<?= (int) $discussion['id'] ?>/reply">
        <?= csrf_field() ?>
        <label for="reply-body">Reply</label>
        <textarea id="reply-body" name="body" rows="3" required maxlength="5000"></textarea>
        <button type="submit" class="btn-primary">Post reply</button>
    </form>

<?php else: ?>

    <a class="btn" href="/login">Sign in to reply</a>

<?php endif; ?>

<?php if (empty($replies)): ?>

    <div class="card">
        <p>No replies yet.</p>
    </div>

<?php else: ?>

    <?php foreach ($replies as $reply): ?>
        <article class="card" style="margin-left:<?= (int) $reply['depth'] * 24 ?>px">
            <div class="writ-meta">
                <a href="/@<?= htmlspecialchars((string) ($reply['handle'] ?? '')) ?>">
                    @<?= htmlspecialchars((string) ($reply['handle'] ?? '')) ?>
                </a>
                &middot; <?= htmlspecialchars((string) ($reply['created_at'] ?? '')) ?>
            </div>
            <div class="writ-content">
                <?= \App\Services\MentionService::render((string) $reply['body']) ?>
            </div>

            <?php if (\Core\Authentication\Auth::check()): ?>
                <?php $wzReplyId = (int) ($reply['id'] ?? 0); ?>
                <details>
                    <summary>Reply to this</summary>
                    <form method="POST" action="/discussions/<?= (int) $discussion['id'] ?>/reply">
                        <?= csrf_field() ?>
                        <input type="hidden" name="parent" value="<?= $wzReplyId ?>">
                        <label for="reply-to-<?= $wzReplyId ?>">
                            Your reply to @<?= htmlspecialchars((string) ($reply['handle'] ?? '')) ?>
                        </label>
                        <textarea id="reply-to-<?= $wzReplyId ?>" name="body" rows="2" required
                                  maxlength="5000"></textarea>
                        <button type="submit" class="btn">Reply</button>
                    </form>
                </details>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>

<?php endif; ?>