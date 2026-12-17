<?php
use Core\Authentication\Auth;
?>
<h1>
    <i class="fa-solid fa-user"></i>
    @<?= htmlspecialchars(
        $user->handle ?? $user->username
    ) ?>
</h1>
<p>
    <?= htmlspecialchars(
        $user->display_name
        ?? $user->username
    ) ?>
</p>
<?php if (! empty($user->bio)): ?>
    <p>
        <?= nl2br(htmlspecialchars((string) $user->bio)) ?>
    </p>
<?php endif; ?>
<?php if (! empty($isOwner)): ?>
    <p>
        <a href="/profile/edit">Edit profile</a>
    </p>
<?php endif; ?>
<?php if (! empty($expertise)): ?>
    <div class="profile-tags">
        <strong>Expertise</strong>
        <span class="writ-meta">(self-reported)</span>:
        <?php foreach ($expertise as $i => $tag): ?>
            <?= $i > 0 ? ', ' : '' ?><span class="tag"><?= htmlspecialchars((string) $tag) ?></span>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if (! empty($interests)): ?>
    <div class="profile-tags">
        <strong>Interests</strong>
        <span class="writ-meta">(self-reported)</span>:
        <?php foreach ($interests as $i => $tag): ?>
            <?= $i > 0 ? ', ' : '' ?><span class="tag"><?= htmlspecialchars((string) $tag) ?></span>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if (! empty($contributions)): ?>
    <div class="profile-stats">
        <span><strong><?= (int) ($contributions['writs'] ?? 0) ?></strong> Writs</span>
        <span><strong><?= (int) ($contributions['questions'] ?? 0) ?></strong> Questions</span>
        <span><strong><?= (int) ($contributions['answers'] ?? 0) ?></strong> Answers</span>
        <span><strong><?= (int) ($contributions['discussions'] ?? 0) ?></strong> Discussions</span>
    </div>
<?php endif; ?>
<?php
// WZ-AZ-27 / BT4-01: the counts become the entry to the list pages while
// the capability is on; while it is off the counts stay plain text rather
// than linking to a surface that fails closed (G4 discipline: no entry to
// a disabled capability).
$followSwitchOn = App\Services\FeatureSwitches::enabled('social.follow');
?>
<div class="profile-stats">
    <span>
        <?php if ($followSwitchOn): ?>
            <a href="/@<?= htmlspecialchars((string) ($user->handle ?? '')) ?>/followers">
                <strong>
                    <?= $followersCount ?>
                </strong>
                Followers
            </a>
        <?php else: ?>
            <strong>
                <?= $followersCount ?>
            </strong>
            Followers
        <?php endif; ?>
    </span>
    <span>
        <?php if ($followSwitchOn): ?>
            <a href="/@<?= htmlspecialchars((string) ($user->handle ?? '')) ?>/following">
                <strong>
                    <?= $followingCount ?>
                </strong>
                Following
            </a>
        <?php else: ?>
            <strong>
                <?= $followingCount ?>
            </strong>
            Following
        <?php endif; ?>
    </span>
</div>
<?php if (
    Auth::check()
    && (int) Auth::id() !== (int) $user->id
): ?>
    <?php if (! $isFollowing): ?>
        <form
            method="POST"
            action="/follow/<?= $user->id ?>"
        >
            <?= csrf_field() ?>
            <button
                type="submit"
                class="btn-primary"
            >
                <i class="fa-solid fa-user-plus"></i>
                Follow
            </button>
        </form>
    <?php else: ?>
        <?php /* WZ-40: a dead "Following" button left a follow permanent from the
                 interface. The action that actually leaves needs to be reachable. */ ?>
        <form
            method="POST"
            action="/unfollow/<?= $user->id ?>"
            data-confirm="Stop following this user?"
        >
            <?= csrf_field() ?>
            <button
                type="submit"
                class="btn-secondary"
            >
                <i class="fa-solid fa-user-check"></i>
                Following
            </button>
        </form>
    <?php endif; ?>
<?php endif; ?>
<?php if (empty($writs)): ?>
    <div class="card">
        <p>
            No writs published yet.
        </p>
    </div>
<?php else: ?>
    <?php foreach ($writs as $writ): ?>
        <article class="writ-card">
            <div class="writ-header">
                <a
                    class="writ-author"
                    href="/@<?= htmlspecialchars(
                        $writ->handle
                    ) ?>"
                >
                    <i class="fa-solid fa-user"></i>
                    @<?= htmlspecialchars(
                        $writ->handle
                    ) ?>
                </a>
                <span class="writ-meta">
                    <?= htmlspecialchars(
                        $writ->created_at
                    ) ?>
                </span>
            </div>
            <div class="writ-content">
                <?= \App\Services\MentionService::render(
    $writ->content
) ?>
            </div>
            <div class="writ-actions">
                <a href="/writs/<?= htmlspecialchars(
                    $writ->public_id
                ) ?>">
                    <i class="fa-solid fa-eye"></i>
                    View
                </a>
            </div>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
