<?php

use App\Models\Notification;
use Core\Authentication\Auth;

$unreadCount = 0;
if (Auth::check()) {
    $unreadCount = Notification::unreadCount((int) Auth::id());
}
?>
<nav class="navbar" aria-label="Primary navigation">
    <a href="/" class="brand" aria-label="WriteZone home">
        <i class="fa-solid fa-feather-pointed"></i>
        <span>WriteZone</span>
        <span class="brand-sub">Knowledge Hub</span>
    </a>

    <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="nav-links" aria-label="Toggle navigation">
        <i class="fa-solid fa-bars"></i>
    </button>

    <div class="nav-links" id="nav-links">
        <a href="/"><i class="fa-solid fa-house"></i> Home</a>
        <a href="/writs"><i class="fa-solid fa-newspaper"></i> Feed</a>
        <a href="/search"><i class="fa-solid fa-compass"></i> Explore</a>

        <?php if (Auth::check()): ?>
            <a href="/writs/create"><i class="fa-solid fa-pen-to-square"></i> Publish</a>
            <a href="/notifications">
                <i class="fa-solid fa-bell"></i> Notifications
                <?php if ($unreadCount > 0): ?>
                    <span class="notification-badge"><?= (int) $unreadCount ?></span>
                <?php endif; ?>
            </a>
            <a href="/bookmarks"><i class="fa-solid fa-bookmark"></i> Bookmarks</a>
            <a href="/dashboard"><i class="fa-solid fa-chart-line"></i> Dashboard</a>
            <form method="POST" action="/logout" class="nav-inline-form">
                <?= csrf_field() ?>
                <button type="submit" class="nav-btn"><i class="fa-solid fa-right-from-bracket"></i> Logout</button>
            </form>
        <?php else: ?>
            <a href="/login"><i class="fa-solid fa-right-to-bracket"></i> Login</a>
            <a href="/register" class="nav-cta"><i class="fa-solid fa-user-plus"></i> Join</a>
        <?php endif; ?>
    </div>
</nav>
