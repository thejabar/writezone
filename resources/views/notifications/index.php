<div class="page-header">
    <div>
        <h1><i class="fa-solid fa-bell"></i> Notifications</h1>
        <p class="page-sub">Stay up to date with replies, mentions, and follows.</p>
    </div>
    <?php if (!empty($notifications)): ?>
        <form method="POST" action="/notifications/read">
            <?= csrf_field() ?>
            <button type="submit" class="btn"><i class="fa-solid fa-check-double"></i> Mark all read</button>
        </form>
    <?php endif; ?>
</div>

<?php if (empty($notifications)): ?>
    <div class="card empty-state"><i class="fa-regular fa-bell"></i><p>No notifications yet.</p></div>
<?php else: ?>
    <?php foreach ($notifications as $notification): ?>
        <?php $destination = \App\Models\Notification::destination($notification); $isUnread = (int) ($notification->is_read ?? 0) === 0; ?>
        <article class="card <?= $isUnread ? 'notification-unread' : '' ?>">
            <div class="writ-content">
                <?php
                $actor = htmlspecialchars((string) ($notification->handle ?? $notification->username ?? 'someone'), ENT_QUOTES, 'UTF-8');
                $text = 'Notification received.';
                if ($notification->type === 'reply_created') $text = "<strong>@{$actor}</strong> replied to your comment.";
                elseif ($notification->type === 'user_followed') $text = "<strong>@{$actor}</strong> followed you.";
                elseif ($notification->type === 'mention_writ') $text = "<strong>@{$actor}</strong> mentioned you in a writ.";
                elseif ($notification->type === 'mention_comment') $text = "<strong>@{$actor}</strong> mentioned you in a comment.";
                elseif ($notification->type === 'mention_reply') $text = "<strong>@{$actor}</strong> mentioned you in a reply.";
                ?>
                <?php if ($destination): ?>
                    <a href="<?= htmlspecialchars($destination, ENT_QUOTES, 'UTF-8') ?>"><?= $text ?></a>
                <?php else: ?>
                    <?= $text ?>
                <?php endif; ?>
            </div>
            <div class="writ-meta">
                <i class="fa-regular fa-clock"></i> <?= htmlspecialchars((string) $notification->created_at, ENT_QUOTES, 'UTF-8') ?>
                <?php if ($isUnread): ?><span class="badge">Unread</span><?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
