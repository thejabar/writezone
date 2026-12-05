<div class="page-header">
    <div>
        <h1><i class="fa-solid fa-pen-to-square"></i> Publish a Writ</h1>
        <p class="page-sub">Share knowledge, ask a question, or start a discussion with the community.</p>
    </div>
</div>

<div class="card" style="max-width:760px;">
    <form method="POST" action="/writs">
        <?= csrf_field() ?>
        <div class="form-group">
            <label for="writ-content">What's on your mind?</label>
            <textarea
                id="writ-content"
                name="content"
                rows="8"
                maxlength="1000"
                placeholder="Share knowledge, ask a question, or start a discussion..."
                required
            ></textarea>
            <p class="writ-meta" style="margin-top:.5rem;">Max 1000 characters. Use @mentions and #hashtags where relevant.</p>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn-primary"><i class="fa-solid fa-paper-plane"></i> Publish Writ</button>
            <a class="btn" href="/writs">Cancel</a>
        </div>
    </form>
</div>
