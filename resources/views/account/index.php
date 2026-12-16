<?php
/**
 * WZ-AZ-20 / WP-13: the account surface.
 *
 * Account status, password change, and account closure. Closure is explicit,
 * password-confirmed, one-way for the user (D-008): content is preserved for
 * ownership and audit integrity, and there is no self-service restoration.
 */
?>
<h1 class="page-title">
    Account
</h1>

<div class="card">
    <strong><?= htmlspecialchars((string) ($user->handle ?? '')) ?></strong>
    <span class="writ-meta">
        <?= htmlspecialchars((string) ($user->display_name ?? $user->username ?? '')) ?>
    </span>
</div>

<hr>

<h2>
    Change password
</h2>

<form method="POST" action="/account/password">
    <?= csrf_field() ?>

    <label for="current-password">
        Current password
    </label>
    <input
        type="password"
        id="current-password"
        name="current_password"
        required
        autocomplete="current-password"
    >

    <br><br>

    <label for="new-password">
        New password
    </label>
    <input
        type="password"
        id="new-password"
        name="new_password"
        minlength="8"
        required
        autocomplete="new-password"
    >

    <br><br>

    <button type="submit" class="btn">
        Change password
    </button>
</form>

<hr>

<h2>
    Close account
</h2>

<p>
    Closing your account signs you out and prevents future sign-in. Your
    content is preserved under your name for ownership and audit integrity.
    Closing is final: there is no self-service restoration.
</p>

<form method="POST" action="/account/close" data-confirm="Close your account permanently? This cannot be undone.">
    <?= csrf_field() ?>

    <label for="close-password">
        Confirm with your current password
    </label>
    <input
        type="password"
        id="close-password"
        name="current_password"
        required
        autocomplete="current-password"
    >

    <br><br>

    <button type="submit" class="btn danger" aria-label="Close account">
        Close account
    </button>
</form>