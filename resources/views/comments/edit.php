<div class="page-header">
    <div>
        <h1><i class="fa-regular fa-pen-to-square"></i> Edit Comment</h1>
        <p class="page-sub">Update your comment.</p>
    </div>
</div>
<div class="card" style="max-width:760px;">
    <form method="POST" action="/comments/<?= (int) $comment->id ?>/update">
        <?= csrf_field() ?>
        <div class="form-group">
            <label for="comment-content">Comment</label>
            <textarea id="comment-content" name="content" rows="5" required><?= htmlspecialchars((string)$comment->content, ENT_QUOTES, 'UTF-8') ?></textarea>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn-primary"><i class="fa-regular fa-floppy-disk"></i> Save Changes</button>
        </div>
    </form>
</div>
