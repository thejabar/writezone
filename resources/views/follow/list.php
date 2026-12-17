<?php
/**
 * WZ-AZ-27 / BT4-01: the follower/following list pages.
 *
 * Follows are public data under the existing convention (the profile has
 * always shown the counts to anyone); these pages compose no new access
 * rule. Closed accounts appear because their profiles resolve - D-008
 * preserves the account and its content - and the convention is recorded
 * in the batch report, not invented here.
 */

$handle = (string) ($user->handle ?? '');
?>
<h1>
    <i class="fa-solid fa-user"></i>
    @<?= htmlspecialchars($handle) ?>
    —
    <?= $kind === 'followers' ? 'Followers' : 'Following' ?>
</h1>

<p>
    <a href="/@<?= htmlspecialchars($handle) ?>">
        View profile
    </a>
</p>

<p class="writ-meta">
    <?= (int) $total ?>
    <?= $kind === 'followers' ? 'follower' : 'followed user' ?><?= (int) $total === 1 ? '' : 's' ?>
    total<?= (int) $total > (int) $limit ? ' — showing the ' . (int) $limit . ' most recent' : '' ?>
</p>

<?php if (empty($users)): ?>
    <p class="writ-meta">
        <?= $kind === 'followers'
            ? 'No one follows this user yet.'
            : 'This user is not following anyone yet.' ?>
    </p>
<?php else: ?>
    <ul class="follow-list">
        <?php foreach ($users as $row): ?>
            <li>
                <a href="/@<?= htmlspecialchars((string) ($row['handle'] ?? '')) ?>">
                    @<?= htmlspecialchars((string) ($row['handle'] ?? '')) ?>
                </a>
                <?php if (! empty($row['display_name'])): ?>
                    <span class="writ-meta">
                        (<?= htmlspecialchars((string) $row['display_name']) ?>)
                    </span>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>