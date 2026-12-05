<div class="card empty-state" role="main">
    <i class="fa-solid fa-shield-halved"></i>
    <h1>Access denied</h1>
    <p>You don't have permission to access this resource.</p>
    <div class="toolbar" style="justify-content:center; margin-top:1rem;">
        <a class="btn-primary" href="/"><i class="fa-solid fa-house"></i> Go home</a>
        <?php if (!\Core\Authentication\Auth::check()): ?>
            <a class="btn" href="/login"><i class="fa-solid fa-right-to-bracket"></i> Sign in</a>
        <?php endif; ?>
    </div>
</div>
