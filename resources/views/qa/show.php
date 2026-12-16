<h1 class="page-title">
    <?= htmlspecialchars((string) $question['title']) ?>
</h1>

<span class="writ-meta">
    asked by
    <a href="/@<?= htmlspecialchars((string) ($question['handle'] ?? '')) ?>">
        @<?= htmlspecialchars((string) ($question['handle'] ?? '')) ?>
    </a>
    &middot; <?= htmlspecialchars((string) ($question['created_at'] ?? '')) ?>
    <?php if (($question['status'] ?? '') === 'closed'): ?>
        &middot; <strong>answered and accepted</strong>
    <?php endif; ?>
</span>

<?php /* WZ-AZ-08 / T-16: the author's edit link, shown only for an open
         question - the form and the service both refuse the others, so the
         interface does not offer what the backend will not do. */ ?>
<?php if ($isAuthor && ($question['status'] ?? '') === 'open'): ?>
    <span class="writ-meta">
        &middot; <a href="/questions/<?= (int) $question['id'] ?>/edit">Edit question</a>
    </span>
<?php endif; ?>

<?php if (! empty($question['topic'])): ?>
    <span class="writ-meta">
        <i class="fa-solid fa-hashtag"></i>
        <?= htmlspecialchars((string) $question['topic']) ?>
    </span>
<?php endif; ?>

<p>
    <?= \App\Services\MentionService::render((string) $question['body']) ?>
</p>

<hr>

<?php require BASE_PATH . '/resources/views/partials/report-form.php'; ?>

<hr>

<h2>
    <i class="fa-solid fa-lightbulb"></i>
    Answers
</h2>

<?php if (\Core\Authentication\Auth::check() && ($question['status'] ?? '') !== 'closed'): ?>

    <form method="POST" action="/questions/<?= (int) $question['id'] ?>/answer">
        <?= csrf_field() ?>
        <label for="answer-body">Your answer</label>
        <textarea id="answer-body" name="body" rows="5" required maxlength="10000"></textarea>
        <button type="submit" class="btn-primary">Submit answer</button>
    </form>

<?php else: ?>

    <a class="btn" href="/login">Sign in to answer</a>

<?php endif; ?>

<?php if (empty($answers)): ?>

    <div class="card">
        <p>No answers yet.</p>
    </div>

<?php else: ?>

    <?php foreach ($answers as $answer): ?>
        <?php $accepted = (int) ($question['accepted_answer_id'] ?? 0) === (int) ($answer['id'] ?? 0); ?>
        <article class="card" style="<?= $accepted ? 'border-left:3px solid currentColor' : '' ?>">
            <?php if ($accepted): ?>
                <span class="writ-meta"><strong>Accepted answer</strong></span>
            <?php endif; ?>
            <div class="writ-meta">
                <a href="/@<?= htmlspecialchars((string) ($answer['handle'] ?? '')) ?>">
                    @<?= htmlspecialchars((string) ($answer['handle'] ?? '')) ?>
                </a>
                &middot; <?= htmlspecialchars((string) ($answer['created_at'] ?? '')) ?>
            </div>
            <div class="writ-content">
                <?= \App\Services\MentionService::render((string) ($answer['body'] ?? '')) ?>
            </div>

            <?php /* Only the question's author accepts, and the service authorises it
                     against the question rather than against the route. */ ?>
            <?php if ($isAuthor && ! $accepted && ($question['status'] ?? '') !== 'closed'): ?>
                <form method="POST" action="/questions/<?= (int) $question['id'] ?>/accept">
                    <?= csrf_field() ?>
                    <input type="hidden" name="answer" value="<?= (int) ($answer['id'] ?? 0) ?>">
                    <button type="submit" class="btn-primary">Accept this answer</button>
                </form>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>

<?php endif; ?>