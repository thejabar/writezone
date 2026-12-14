<h1 class="page-title">
    <?= $community === null ? 'Start a discussion' : 'Start a discussion in ' . htmlspecialchars((string) $community['name']) ?>
</h1>

<?php /* The visibility choices are the ones the service accepts. A community-scoped
         discussion cannot be private at all - the service refuses it - so the form
         does not offer a state that cannot be created. */ ?>

<form method="POST" action="<?= $community === null
    ? '/discussions'
    : '/communities/' . (int) $community['id'] . '/discussions' ?>">
    <?= csrf_field() ?>

    <label for="discussion-title">Title</label>
    <input type="text" id="discussion-title" name="title" required maxlength="200">

    <label for="discussion-body">Body</label>
    <textarea id="discussion-body" name="body" rows="6" required maxlength="10000"></textarea>

    <label for="discussion-visibility">Visibility</label>
    <select id="discussion-visibility" name="visibility">
        <?php foreach ($visibilities as $visibility): ?>
            <option value="<?= htmlspecialchars($visibility) ?>">
                <?= htmlspecialchars(ucfirst($visibility)) ?>
            </option>
        <?php endforeach; ?>
    </select>

    <button type="submit" class="btn-primary">Create discussion</button>
</form>