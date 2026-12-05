<div class="page-header">
    <div>
        <h1><i class="fa-solid fa-compass"></i> Explore</h1>
        <p class="page-sub">Search writs, people, and hashtags across the Knowledge Hub.</p>
    </div>
</div>

<div class="card">
    <form method="GET" action="/search" role="search" class="kh-search">
        <label class="sr-only" for="search-q">Search</label>
        <input id="search-q" type="search" name="q" value="<?= htmlspecialchars((string)$query, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search users, writs and hashtags..." autocomplete="off">
        <button type="submit" class="btn-primary"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
    </form>
</div>

<?php if ($query !== ''): ?>
    <section class="kh-grid">
        <div class="kh-main">
            <div class="section-head"><h2><i class="fa-solid fa-newspaper"></i> Writs</h2></div>
            <?php if (empty($results['writs'])): ?>
                <div class="card empty-state"><i class="fa-regular fa-file-lines"></i><p>No writs found.</p></div>
            <?php else: ?>
                <?php foreach ($results['writs'] as $writ): ?>
                    <article class="writ-card">
                        <div class="writ-header">
                            <a class="writ-author" href="/@<?= htmlspecialchars((string)$writ->handle, ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-user"></i> @<?= htmlspecialchars((string)$writ->handle, ENT_QUOTES, 'UTF-8') ?></a>
                            <span class="writ-meta"><?= htmlspecialchars((string)$writ->created_at, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <div class="writ-content"><?= \App\Services\MentionService::render((string)$writ->content) ?></div>
                        <div class="writ-actions"><a href="/writs/<?= htmlspecialchars((string)$writ->public_id, ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-eye"></i> Read</a></div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <aside class="kh-side">
            <div class="card">
                <h3><i class="fa-solid fa-users"></i> Users</h3>
                <?php if (empty($results['users'])): ?>
                    <p>No users found.</p>
                <?php else: ?>
                    <?php foreach ($results['users'] as $user): ?>
                        <p><a href="/@<?= htmlspecialchars((string)$user->handle, ENT_QUOTES, 'UTF-8') ?>"><strong>@<?= htmlspecialchars((string)$user->handle, ENT_QUOTES, 'UTF-8') ?></strong></a><br><span class="writ-meta"><?= htmlspecialchars((string)$user->username, ENT_QUOTES, 'UTF-8') ?></span></p>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <div class="card">
                <h3><i class="fa-solid fa-hashtag"></i> Hashtags</h3>
                <?php if (empty($results['hashtags'])): ?>
                    <p>No hashtags found.</p>
                <?php else: ?>
                    <div class="toolbar">
                        <?php foreach ($results['hashtags'] as $tag): ?>
                            <a class="meta-pill" href="/hashtags/<?= urlencode((string)$tag) ?>">#<?= htmlspecialchars((string)$tag, ENT_QUOTES, 'UTF-8') ?></a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </aside>
    </section>
<?php endif; ?>
