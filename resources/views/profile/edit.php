<?php
/**
 * WZ-AZ-26 / WP-15: the owner's profile edit surface.
 *
 * Edits the authenticated user's OWN profile (the route targets Auth::id()).
 * Expertise and interests are self-reported claims, comma-separated; they are
 * not verified credentials and carry no permissions. Validation errors are
 * stated above the form; the submitted values are preserved so nothing the
 * user typed is lost.
 */
?>
<h1 class="page-title">
    Edit Profile
</h1>

<?php if (! empty($errors)): ?>
    <div class="flash-error" role="alert">
        <ul>
            <?php foreach ($errors as $error): ?>
                <li><?= htmlspecialchars((string) $error) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<form method="POST" action="/profile/edit">
    <?= csrf_field() ?>

    <p>
        <label for="display-name">
            Display name
        </label>
        <input
            type="text"
            id="display-name"
            name="display_name"
            value="<?= htmlspecialchars((string) ($values['display_name'] ?? '')) ?>"
            maxlength="100"
            autocomplete="name"
        >
    </p>

    <p>
        <label for="bio">
            Bio
        </label>
        <textarea
            id="bio"
            name="bio"
            rows="4"
            maxlength="2000"
        ><?= htmlspecialchars((string) ($values['bio'] ?? '')) ?></textarea>
    </p>

    <p>
        <label for="expertise">
            Expertise
            <small>(comma-separated; self-reported, not verified)</small>
        </label>
        <input
            type="text"
            id="expertise"
            name="expertise"
            value="<?= htmlspecialchars((string) ($values['expertise'] ?? '')) ?>"
            placeholder="e.g. PHP, Security, Distributed systems"
        >
    </p>

    <p>
        <label for="interests">
            Interests
            <small>(comma-separated; self-reported)</small>
        </label>
        <input
            type="text"
            id="interests"
            name="interests"
            value="<?= htmlspecialchars((string) ($values['interests'] ?? '')) ?>"
            placeholder="e.g. Knowledge graphs, Urban planning"
        >
    </p>

    <p>
        <button type="submit" class="btn-primary">
            Save Profile
        </button>
        <a href="/@<?= htmlspecialchars((string) ($user->handle ?? '')) ?>">
            Cancel
        </a>
    </p>
</form>