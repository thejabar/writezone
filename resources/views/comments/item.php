<?php
$score = 0;
$userVote = 0;
if (\Core\Authentication\Auth::check()) {
    $score = \App\Models\CommentVote::score((int) $comment->id);
    $userVote = \App\Models\CommentVote::userVote((int) $comment->id, (int) \Core\Authentication\Auth::id());
}
?>
<article class="card comment-card">
    <div class="writ-header">
        <a class="writ-author" href="/@<?= htmlspecialchars((string)$comment->handle, ENT_QUOTES, 'UTF-8') ?>">
            <i class="fa-solid fa-user"></i> @<?= htmlspecialchars((string)$comment->handle, ENT_QUOTES, 'UTF-8') ?>
        </a>
        <span class="writ-meta"><i class="fa-regular fa-clock"></i> <?= htmlspecialchars((string)$comment->created_at, ENT_QUOTES, 'UTF-8') ?></span>
    </div>
    <div class="writ-content">
        <?= \App\Services\MentionService::render((string)$comment->content) ?>
    </div>

    <div class="comment-actions">
        <?php if (\Core\Authentication\Auth::check()): ?>
            <form method="POST" action="/comments/<?= (int) $comment->id ?>/upvote">
                <?= csrf_field() ?>
                <button type="submit" class="icon-button <?= $userVote === 1 ? 'active' : '' ?>" title="Upvote" aria-label="Upvote">
                    <i class="fa-solid fa-thumbs-up"></i>
                </button>
            </form>
            <span class="vote-count" aria-label="Vote score"><?= (int) $score ?></span>
            <form method="POST" action="/comments/<?= (int) $comment->id ?>/downvote">
                <?= csrf_field() ?>
                <button type="submit" class="icon-button downvote <?= $userVote === -1 ? 'active' : '' ?>" title="Downvote" aria-label="Downvote">
                    <i class="fa-solid fa-thumbs-down"></i>
                </button>
            </form>
            <button type="button" class="icon-button reply-toggle" title="Reply" aria-label="Reply">
                <i class="fa-solid fa-reply"></i>
            </button>
        <?php endif; ?>

        <?php if (\Core\Authentication\Auth::check() && \Core\Authentication\Auth::id() === (int) $comment->user_id): ?>
            <a href="/comments/<?= (int) $comment->id ?>/edit" class="icon-button" title="Edit comment" aria-label="Edit comment">
                <i class="fa-regular fa-pen-to-square"></i>
            </a>
            <form method="POST" action="/comments/<?= (int) $comment->id ?>/delete" data-confirm="Delete this comment permanently?">
                <?= csrf_field() ?>
                <button type="submit" class="icon-button danger" title="Delete comment" aria-label="Delete comment">
                    <i class="fa-regular fa-trash-can"></i>
                </button>
            </form>
        <?php endif; ?>
    </div>

    <?php foreach (\App\Models\Comment::replies((int) $comment->id) as $reply): ?>
        <div class="comment-reply">
            <div class="writ-header">
                <a class="writ-author" href="/@<?= htmlspecialchars((string)$reply->handle, ENT_QUOTES, 'UTF-8') ?>">
                    <i class="fa-solid fa-user"></i> @<?= htmlspecialchars((string)$reply->handle, ENT_QUOTES, 'UTF-8') ?>
                </a>
                <span class="writ-meta"><i class="fa-regular fa-clock"></i> <?= htmlspecialchars((string)$reply->created_at, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <div class="writ-content"><?= \App\Services\MentionService::render((string)$reply->content) ?></div>
            <?php if (\Core\Authentication\Auth::check() && \Core\Authentication\Auth::id() === (int) $reply->user_id): ?>
                <div class="comment-actions">
                    <a href="/comments/<?= (int) $reply->id ?>/edit" class="icon-button" title="Edit reply" aria-label="Edit reply">
                        <i class="fa-regular fa-pen-to-square"></i>
                    </a>
                    <form method="POST" action="/comments/<?= (int) $reply->id ?>/delete" data-confirm="Delete this reply permanently?">
                        <?= csrf_field() ?>
                        <button type="submit" class="icon-button danger" title="Delete reply" aria-label="Delete reply">
                            <i class="fa-regular fa-trash-can"></i>
                        </button>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>

    <?php if (\Core\Authentication\Auth::check()): ?>
        <div class="reply-form" style="display:none; margin-top:1rem;">
            <form method="POST" action="/comments/<?= (int) $comment->id ?>/reply">
                <?= csrf_field() ?>
                <div class="form-group">
                    <label for="reply-<?= (int) $comment->id ?>" class="sr-only">Reply</label>
                    <textarea id="reply-<?= (int) $comment->id ?>" name="content" rows="3" placeholder="Write a reply..." required></textarea>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn-primary"><i class="fa-solid fa-paper-plane"></i> Reply</button>
                </div>
            </form>
        </div>
    <?php endif; ?>
</article>
