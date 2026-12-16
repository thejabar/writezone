<h1 class="page-title">
    <?= htmlspecialchars((string) $heading) ?>
</h1>

<div class="mb-3">
    <a class="btn" href="/questions/create">Ask a question</a>
    <?php
    // WZ-AZ-19 / WP-06: the unanswered surface existed as a route but nothing
    // linked to it; it is the Q&A module's participation entry point.
    ?>
    <a class="btn" href="/questions/unanswered">Unanswered questions</a>
</div>

<?php if (empty($questions)): ?>

    <div class="card">
        No questions yet.
    </div>

<?php else: ?>

    <?php foreach ($questions as $question): ?>
        <article class="card">
            <h2>
                <a href="/questions/<?= (int) ($question['id'] ?? 0) ?>">
                    <?= htmlspecialchars((string) ($question['title'] ?? '')) ?>
                </a>
            </h2>
            <span class="writ-meta">
                asked by
                <a href="/@<?= htmlspecialchars((string) ($question['handle'] ?? '')) ?>">
                    @<?= htmlspecialchars((string) ($question['handle'] ?? '')) ?>
                </a>
                &middot; <?= htmlspecialchars((string) ($question['created_at'] ?? '')) ?>
                <?php if (($question['status'] ?? '') === 'closed'): ?>
                    &middot; closed
                <?php endif; ?>
            </span>
        </article>
    <?php endforeach; ?>

<?php endif; ?>