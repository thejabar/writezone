<?php use Core\Authentication\Auth; ?>
<div class="page-header">
    <div>
        <h1><i class="fa-solid fa-user-circle"></i> @<?= htmlspecialchars((string)($user->handle ?? $user->username), ENT_QUOTES, 'UTF-8') ?></h1>
        <p class="page-sub"><?= htmlspecialchars((string)($user->display_name ?? $user->username), ENT_QUOTES, 'UTF-8') ?></p>
    </div>
    <?php if (Auth::check() && (int) Auth::id() !== (int) $user->id): ?>
        <?php if (! $isFollowing): ?>
            <form method="POST" action="/follow/<?= (int) $user->id ?>">
                <?= csrf_field() ?>
                <button type="submit" class="btn-primary"><i class="fa-solid fa-user-plus"></i> Follow</button>
            </form>
        <?php else: ?>
            <form method="POST" action="/unfollow/<?= (int) $user->id ?>">
                <?= csrf_field() ?>
                <button type="submit" class="btn-secondary"><i class="fa-solid fa-user-minus"></i> Unfollow</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</div>

<div class="stat-grid">
    <div class="stat-card"><div class="stat-label">Followers</div><div class="stat-value"><?= (int) $followersCount ?></div></div>
    <div class="stat-card"><div class="stat-label">Following</div><div class="stat-value"><?= (int) $followingCount ?></div></div>
    <div class="stat-card"><div class="stat-label">Writs</div><div class="stat-value"><?= count($writs) ?></div></div>
</div>

<div class="section-head"><h2><i class="fa-solid fa-newspaper"></i> Published Writs</h2></div>
<?php if (empty($writs)): ?>
    <div class="card empty-state"><i class="fa-regular fa-file-lines"></i><p>No writs published yet.</p></div>
<?php else: ?>
    <?php foreach ($writs as $writ): ?>
        <article class="writ-card">
            <div class="writ-header">
                <a class="writ-author" href="/@<?= htmlspecialchars((string)$writ->handle, ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-user"></i> @<?= htmlspecialchars((string)$writ->handle, ENT_QUOTES, 'UTF-8') ?></a>
                <span class="writ-meta"><i class="fa-regular fa-clock"></i> <?= htmlspecialchars((string)$writ->created_at, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <div class="writ-content"><?= \App\Services\MentionService::render((string)$writ->content) ?></div>
            <div class="writ-actions"><a href="/writs/<?= htmlspecialchars((string)$writ->public_id, ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-eye"></i> Read</a></div>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
