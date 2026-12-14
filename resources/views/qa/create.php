<h1 class="page-title">
    <?= $community === null ? 'Ask a question' : 'Ask in ' . htmlspecialchars((string) $community['name']) ?>
</h1>

<?php /* The visibility choices are the ones the service accepts. A community-scoped
         question cannot be private at all, so the form does not offer it. A second
         publishing lifecycle is not being created here: WritWorkflow owns writs and
         QaService owns questions, and this form is only the surface for the latter. */ ?>

<form method="POST" action="<?= $community === null
    ? '/questions'
    : '/communities/' . (int) $community['id'] . '/questions' ?>">
    <?= csrf_field() ?>

    <label for="question-title">Title</label>
    <input type="text" id="question-title" name="title" required maxlength="200">

    <label for="question-body">Question</label>
    <textarea id="question-body" name="body" rows="5" required maxlength="10000"></textarea>

    <label for="question-topic">Topic (optional)</label>
    <input type="text" id="question-topic" name="topic" maxlength="120">

    <label for="question-visibility">Visibility</label>
    <select id="question-visibility" name="visibility">
        <?php foreach ($visibilities as $visibility): ?>
            <option value="<?= htmlspecialchars($visibility) ?>">
                <?= htmlspecialchars(ucfirst($visibility)) ?>
            </option>
        <?php endforeach; ?>
    </select>

    <button type="submit" class="btn-primary">Post question</button>
</form>