<?php

use App\Models\Notification;
use App\Services\FeatureSwitches;
use App\Services\Navigation;
use Core\Authentication\Auth;

$unreadCount = 0;

if (Auth::check() && FeatureSwitches::enabled('notifications.enabled')) {
    $unreadCount = Notification::unreadCount(
        (int) Auth::id()
    );
}

$navEntries = Navigation::entries(Auth::check());

?>

<nav class="navbar">

    <a href="/" class="brand">
        <i class="fa-solid fa-feather"></i>
        WriteZone
    </a>

    <div class="nav-links">

        <?php foreach ($navEntries as $entry): ?>

            <?php if (($entry['label'] ?? '') === 'Logout'): ?>
                <form method="POST" action="/logout">
                    <?= csrf_field() ?>
                    <button type="submit">
                        <i class="fa-solid fa-right-from-bracket"></i>
                        <?= htmlspecialchars((string) $entry['label']) ?>
                    </button>
                </form>
            <?php else: ?>
                <a href="<?= htmlspecialchars((string) $entry['href']) ?>">
                    <i class="fa-solid <?= htmlspecialchars((string) ($entry['icon'] ?? 'fa-link')) ?>"></i>
                    <?= htmlspecialchars((string) $entry['label']) ?>
                    <?php if (($entry['label'] ?? '') === 'Notifications' && $unreadCount > 0): ?>
                        <span class="notification-badge">
                            <?= $unreadCount ?>
                        </span>
                    <?php endif; ?>
                </a>
            <?php endif; ?>

        <?php endforeach; ?>

        <?php if (Auth::check()): ?>
            <form method="POST" action="/logout">
                <?= csrf_field() ?>
                <button type="submit">
                    <i class="fa-solid fa-right-from-bracket"></i>
                    Logout
                </button>
            </form>
        <?php endif; ?>

    </div>

</nav>