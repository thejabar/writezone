<?php if (\Core\Authentication\Auth::check()): ?>
    <form method="POST" action="/writs/<?= htmlspecialchars((string)$writ->public_id, ENT_QUOTES, 'UTF-8') ?>/comments" class="comment-form">
        <?= csrf_field() ?>
        <div class="form-group">
            <label for="comment-content" class="sr-only">Add a comment</label>
            <textarea id="comment-content" name="content" rows="3" placeholder="Join the discussion..." required></textarea>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn-primary"><i class="fa-solid fa-comment"></i> Comment</button>
        </div>
    </form>
<?php else: ?>
    <div class="card" style="background:var(--surface-hover);">
        <p style="margin:0;"><i class="fa-solid fa-lock"></i> <a href="/login">Sign in</a> to join the discussion.</p>
    </div>
<?php endif; ?>
