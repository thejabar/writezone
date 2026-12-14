<h1 class="page-title">
    Notifications
</h1>

<?php if (! empty($notifications)): ?>
    <form method="POST" action="/notifications/read" class="mb-3">
        <?= csrf_field() ?>
        <button type="submit" class="btn">Mark all read</button>
    </form>
<?php endif; ?>
<?php if (empty($notifications)): ?>
    <div class="card">
        No notifications yet.
    </div>
<?php else: ?>
    <?php foreach (
        $notifications as $notification
    ): ?>
        <article class="card">
            <div class="writ-content">
                <?php if (
                    $notification->type === 'reply_created'
                ): ?>
                    <strong>
                        @<?= htmlspecialchars(
                            $notification->handle
                            ?? $notification->username
                        ) ?>
                    </strong>
                    replied to your comment.
                <?php elseif (
                    $notification->type === 'user_followed'
                ): ?>
                    <strong>
                        @<?= htmlspecialchars(
                            $notification->handle
                            ?? $notification->username
                        ) ?>
                    </strong>
                    followed you.
                <?php elseif (
    $notification->type === 'mention_writ'
): ?>
    <strong>
        @<?= htmlspecialchars(
            $notification->handle
            ?? $notification->username
        ) ?>
    </strong>
    mentioned you in a writ.
<?php elseif (
    $notification->type === 'mention_comment'
): ?>
    <strong>
        @<?= htmlspecialchars(
            $notification->handle
            ?? $notification->username
        ) ?>
    </strong>
    mentioned you in a comment.
<?php elseif (
    $notification->type === 'mention_reply'
): ?>
    <strong>
        @<?= htmlspecialchars(
            $notification->handle
            ?? $notification->username
        ) ?>
    </strong>
    mentioned you in a reply.
<?php elseif (
    $notification->type === 'mention_created'
): ?>
    <strong>
        @<?= htmlspecialchars(
            $notification->handle
            ?? $notification->username
        ) ?>
    </strong>
    mentioned you.
<?php elseif (
    $notification->type === 'comment_created'
): ?>
    <strong>
        @<?= htmlspecialchars(
            $notification->handle
            ?? $notification->username
        ) ?>
    </strong>
    commented on your writ.
<?php elseif (
    $notification->type === 'writ_published'
): ?>
    <strong>
        @<?= htmlspecialchars(
            $notification->handle
            ?? $notification->username
        ) ?>
    </strong>
    published something you follow.
<?php elseif (
    $notification->type === 'question_asked'
): ?>
    <strong>
        @<?= htmlspecialchars(
            $notification->handle
            ?? $notification->username
        ) ?>
    </strong>
    asked a question.
<?php elseif (
    $notification->type === 'answer_submitted'
): ?>
    <strong>
        @<?= htmlspecialchars(
            $notification->handle
            ?? $notification->username
        ) ?>
    </strong>
    answered your question.
<?php elseif (
    $notification->type === 'answer_accepted'
): ?>
    <strong>
        @<?= htmlspecialchars(
            $notification->handle
            ?? $notification->username
        ) ?>
    </strong>
    accepted your answer.
<?php elseif (
    $notification->type === 'community_joined'
): ?>
    <strong>
        @<?= htmlspecialchars(
            $notification->handle
            ?? $notification->username
        ) ?>
    </strong>
    joined your community.
<?php elseif (
    $notification->type === 'writ_bookmarked'
): ?>
    <strong>
        @<?= htmlspecialchars(
            $notification->handle
            ?? $notification->username
        ) ?>
    </strong>
    bookmarked your writ.
<?php else: ?>
    Notification received.
<?php endif; ?>
            </div>
            <div class="writ-meta">
                <?= htmlspecialchars(
                    $notification->created_at
                ) ?>
            </div>
        </article>
    <?php endforeach; ?>
<?php endif; ?>