<h1 class="page-title">
    Notification preferences
</h1>

<p class="writ-meta">
    A preference decides what is delivered to you. It never grants access to
    anything, and it does not change what is recorded.
</p>

<form method="POST" action="/notifications/preferences">
    <?= csrf_field() ?>

    <?php foreach ($preferences as $type => $enabled): ?>
        <label class="card" style="display:flex;gap:.75rem;align-items:flex-start">
            <input type="checkbox" name="pref_<?= htmlspecialchars((string) $type) ?>" value="1"
                <?= $enabled ? 'checked' : '' ?>>
            <span>
                <strong><?= htmlspecialchars(str_replace('_', ' ', (string) $type)) ?></strong>
                <div class="writ-meta">
                    <?= htmlspecialchars(ucwords(str_replace('_', ' ', \App\Services\NotificationLinks::category((string) $type)))) ?>
                </div>
            </span>
        </label>
    <?php endforeach; ?>

    <button type="submit" class="btn">Save preferences</button>
</form>