<div class="page-header">
    <div>
        <h1><i class="fa-solid fa-user-plus"></i> Join WriteZone</h1>
        <p class="page-sub">Create your account and start sharing knowledge.</p>
    </div>
</div>
<div class="card" style="max-width:560px;">
    <form method="POST" action="/register">
        <?= csrf_field() ?>
        <div class="form-group">
            <label for="username">Username</label>
            <input id="username" type="text" name="username" autocomplete="username" required>
        </div>
        <div class="form-group">
            <label for="email">Email</label>
            <input id="email" type="email" name="email" autocomplete="email" required>
        </div>
        <div class="form-group">
            <label for="password">Password</label>
            <input id="password" type="password" name="password" autocomplete="new-password" required>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn-primary"><i class="fa-solid fa-user-plus"></i> Register</button>
            <a href="/login">Sign in</a>
        </div>
    </form>
</div>
