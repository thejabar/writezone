<div class="page-header">
    <div>
        <h1><i class="fa-regular fa-pen-to-square"></i> Edit Writ</h1>
        <p class="page-sub">Update your knowledge contribution.</p>
    </div>
</div>
<div class="card" style="max-width:760px;">
    <form method="POST" action="/writs/<?= htmlspecialchars((string)$writ->public_id, ENT_QUOTES, 'UTF-8') ?>/update">
        <?= csrf_field() ?>
        <div class="form-group">
            <label for="writ-content">Content</label>
            <textarea id="writ-content" name="content" rows="8" maxlength="1000" required><?= htmlspecialchars((string)$writ->content, ENT_QUOTES, 'UTF-8') ?></textarea>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn-primary"><i class="fa-regular fa-floppy-disk"></i> Save Changes</button>
            <a class="btn" href="/writs/<?= htmlspecialchars((string)$writ->public_id, ENT_QUOTES, 'UTF-8') ?>">Cancel</a>
        </div>
    </form>
</div>
