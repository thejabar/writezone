<?php
/**
 * WZ-AZ-20 / WP-13: password recovery request.
 *
 * The response is deliberately identical whether or not the account exists:
 * the page never confirms or denies an address. The result message arrives
 * as a flash on the redirect back here, so a refresh cannot re-trigger the
 * request.
 */
?>
<h1 class="page-title">
    Forgot your password?
</h1>

<p>
    Enter the email address on your account. If it matches an account, a
    recovery link is sent to it. The link expires in one hour and works once.
</p>

<form method="POST" action="/password/forgot">
    <?= csrf_field() ?>

    <label for="forgot-email">
        Email address
    </label>
    <input
        type="email"
        id="forgot-email"
        name="email"
        required
        autocomplete="email"
    >

    <br><br>

    <button type="submit" class="btn-primary">
        Send recovery link
    </button>
</form>

<p>
    <a href="/login">Back to sign in</a>
</p>