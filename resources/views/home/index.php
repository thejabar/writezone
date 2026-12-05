<section class="kh-hero">
    <div class="kh-hero-inner">
        <p class="kh-eyebrow"><i class="fa-solid fa-feather-pointed"></i> Knowledge Hub</p>
        <h1>Discover, publish, and discuss knowledge.</h1>
        <p class="kh-lead">A knowledge network for ideas, writs, discussions, and communities of practice. Explore what people are learning and share what you know.</p>
        <form class="kh-search" action="/search" method="get" role="search">
            <label class="sr-only" for="kh-q">Search knowledge</label>
            <input id="kh-q" name="q" type="search" placeholder="Search writs, people, and topics..." maxlength="120">
            <button type="submit" class="btn-primary"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
        </form>
        <div class="kh-hero-actions">
            <?php if (\Core\Authentication\Auth::check()): ?>
                <a class="btn-primary" href="/writs/create"><i class="fa-solid fa-pen-to-square"></i> Publish a Writ</a>
                <a class="btn" href="/dashboard"><i class="fa-solid fa-chart-line"></i> Dashboard</a>
            <?php else: ?>
                <a class="btn-primary" href="/register"><i class="fa-solid fa-user-plus"></i> Join WriteZone</a>
                <a class="btn" href="/login"><i class="fa-solid fa-right-to-bracket"></i> Sign in</a>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="kh-grid">
    <div class="kh-main">
        <div class="section-head">
            <h2><i class="fa-solid fa-stream"></i> Latest Knowledge</h2>
            <a href="/writs" class="section-link">View all writs</a>
        </div>

        <?php if (empty($writs)): ?>
            <div class="card">
                <p>No writs published yet. Be the first to share knowledge.</p>
                <?php if (\Core\Authentication\Auth::check()): ?>
                    <a class="btn-primary" href="/writs/create">Publish a Writ</a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <?php foreach ($writs as $candidate): ?>
                <?php $item = $candidate->item(); ?>
                <article class="writ-card">
                    <div class="writ-header">
                        <a class="writ-author" href="/@<?= htmlspecialchars((string)$item->handle, ENT_QUOTES, 'UTF-8') ?>">
                            <i class="fa-solid fa-user"></i>
                            @<?= htmlspecialchars((string)$item->handle, ENT_QUOTES, 'UTF-8') ?>
                        </a>
                        <span class="writ-meta"><?= htmlspecialchars((string)$item->created_at, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="writ-content">
                        <?= nl2br(htmlspecialchars((string)$item->content, ENT_QUOTES, 'UTF-8')) ?>
                    </div>
                    <div class="writ-actions">
                        <a href="/writs/<?= htmlspecialchars((string)$item->public_id, ENT_QUOTES, 'UTF-8') ?>">
                            <i class="fa-solid fa-eye"></i> Read
                        </a>
                    </div>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <aside class="kh-side">
        <div class="card">
            <h3><i class="fa-solid fa-compass"></i> Explore</h3>
            <p>Find writs, people, and conversations across the Knowledge Hub.</p>
            <a class="btn" href="/search"><i class="fa-solid fa-magnifying-glass"></i> Open Search</a>
        </div>
        <div class="card">
            <h3><i class="fa-solid fa-pen-nib"></i> Publish</h3>
            <p>Share insights, questions, and lessons learned as a writ.</p>
            <a class="btn" href="<?= \Core\Authentication\Auth::check() ? '/writs/create' : '/register' ?>"><i class="fa-solid fa-square-plus"></i> Start Writing</a>
        </div>
        <div class="card">
            <h3><i class="fa-solid fa-shield-halved"></i> Trust & Quality</h3>
            <p>WriteZone is evolving toward a trusted knowledge network with clear attribution, moderation controls, and permission-aware intelligence.</p>
        </div>
    </aside>
</section>
