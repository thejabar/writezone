<h1 class="page-title">
    Communities
</h1>

<div class="mb-3">
    <a class="btn" href="/communities/create">Create a community</a>
</div>

<?php if (empty($communities) && empty($memberships)): ?>

    <div class="card">
        No communities yet.
    </div>

<?php else: ?>

    <?php foreach ($memberships as $membership): ?>
        <article class="card">
            <h2>
                <a href="/communities/<?= (int) $membership['id'] ?>">
                    <?= htmlspecialchars((string) $membership['name']) ?>
                </a>
                <span class="writ-meta"><?= htmlspecialchars((string) $membership['role']) ?></span>
            </h2>
            <?php if (! empty($membership['visibility'])): ?>
                <span class="writ-meta">
                    <?= htmlspecialchars((string) $membership['visibility']) ?>
                    &middot; <?= (int) $membership['member_count'] ?> members
                </span>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>

    <?php if (! empty($pending)): ?>
        <h3>Waiting for approval</h3>
        <?php foreach ($pending as $item): ?>
            <article class="card">
                <a href="/communities/<?= (int) $item['id'] ?>">
                    <?= htmlspecialchars((string) $item['name']) ?>
                </a>
                <span class="writ-meta">request sent</span>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php foreach ($communities as $community): ?>
        <?php if (($community['visibility'] ?? '') === 'public'): ?>
            <article class="card">
                <h2>
                    <a href="/communities/<?= (int) $community['id'] ?>">
                        <?= htmlspecialchars((string) $community['name']) ?>
                    </a>
                </h2>
                <?php if (! empty($community['description'])): ?>
                    <p><?= nl2br(htmlspecialchars((string) $community['description'])) ?></p>
                <?php endif; ?>
                <span class="writ-meta">
                    <?= (int) $community['member_count'] ?> members
                </span>
            </article>
        <?php endif; ?>
    <?php endforeach; ?>

<?php endif; ?>