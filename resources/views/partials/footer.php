<footer class="footer">
    <div class="footer-inner">
        <div>
            <strong><i class="fa-solid fa-feather-pointed"></i> WriteZone</strong>
            <span class="footer-muted">Knowledge Hub</span>
        </div>
        <div class="footer-links">
            <a href="/writs">Feed</a>
            <a href="/search">Explore</a>
            <?php if (\Core\Authentication\Auth::check()): ?>
                <a href="/dashboard">Dashboard</a>
            <?php else: ?>
                <a href="/login">Login</a>
            <?php endif; ?>
        </div>
        <p class="footer-muted">&copy; <?= date('Y') ?> WriteZone. All rights reserved.</p>
    </div>
</footer>
