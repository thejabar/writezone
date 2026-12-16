<?php
/**
 * WZ-AZ-20 / WP-13: password recovery completion.
 *
 * The token arrives in the link; an expired, used or unknown token is the
 * same generic failure on submission - the page never explains which.
 */
?>
<h1 class="page-title">
    Choose a new password
</h1>

<form method="POST" action="/password/reset">
    <?= csrf_field() ?>
    <input type="hidden" name="token" value="<?= htmlspecialchars((string) $token) ?>">

    <label for="reset-password">
        New password
    </label>
    <input
        type="password"
        id="reset-password"
        name="password"
        minlength="8"
        required
        autocomplete="new-password"
    >

    <br><br>

    <button type="submit" class="btn-primary">
        Reset password
    </button>
</form>

<p>
    <a href="/password/forgot">Request a new recovery link</a>
</p>