<h1 class="page-title">
    Edit <?= htmlspecialchars((string) $community['name']) ?>
</h1>

<form method="POST" action="/communities/<?= (int) $community['id'] ?>">
    <?= csrf_field() ?>

    <label for="community-name">Name</label>
    <input type="text" id="community-name" name="name" required maxlength="120"
           value="<?= htmlspecialchars((string) $community['name']) ?>">

    <label for="community-description">Description</label>
    <textarea id="community-description" name="description" rows="3"
              maxlength="2000"><?= htmlspecialchars((string) ($community['description'] ?? '')) ?></textarea>

    <label for="community-topic">Topic</label>
    <input type="text" id="community-topic" name="topic" maxlength="120"
           value="<?= htmlspecialchars((string) ($community['topic'] ?? '')) ?>">

    <label for="community-rules">Rules</label>
    <textarea id="community-rules" name="rules" rows="5"
              maxlength="4000"><?= htmlspecialchars((string) ($community['rules'] ?? '')) ?></textarea>

    <?php /* Visibility is offered only to a manager, and the two values are the ones
             the service decides on. Making a public community private does not remove
             existing members; the service says so and this form does not promise more. */ ?>
    <label for="community-visibility">Visibility</label>
    <select id="community-visibility" name="visibility">
        <option value="public" <?= ($community['visibility'] ?? '') === 'public' ? 'selected' : '' ?>>
            Public — anyone may join
        </option>
        <option value="private" <?= ($community['visibility'] ?? '') === 'private' ? 'selected' : '' ?>>
            Private — membership requires approval
        </option>
    </select>

    <button type="submit" class="btn-primary">Save changes</button>
</form>