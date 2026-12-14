<h1 class="page-title">
    Edit discussion
</h1>

<form method="POST" action="/discussions/<?= (int) $discussion['id'] ?>">
    <?= csrf_field() ?>

    <label for="discussion-title">Title</label>
    <input type="text" id="discussion-title" name="title" required maxlength="200"
           value="<?= htmlspecialchars((string) $discussion['title']) ?>">

    <label for="discussion-body">Body</label>
    <textarea id="discussion-body" name="body" rows="6" required
              maxlength="10000"><?= htmlspecialchars((string) $discussion['body']) ?></textarea>

    <button type="submit" class="btn-primary">Save changes</button>
</form>