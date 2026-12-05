<div class="page-header">
    <div>
        <h1><i class="fa-solid fa-right-to-bracket"></i> Sign in</h1>
        <p class="page-sub">Welcome back to WriteZone.</p>
    </div>
</div>
<div class="card" style="max-width:560px;">
    <form method="POST" action="/login">
        <?= csrf_field() ?>
        <div class="form-group">
            <label for="email">Email</label>
            <input id="email" type="email" name="email" autocomplete="email" required>
        </div>
        <div class="form-group">
            <label for="password">Password</label>
            <input id="password" type="password" name="password" autocomplete="current-password" required>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn-primary"><i class="fa-solid fa-right-to-bracket"></i> Login</button>
            <a href="/register">Create account</a>
        </div>
    </form>
</div>
