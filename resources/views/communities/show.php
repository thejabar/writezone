<h1 class="page-title">
    <?= htmlspecialchars((string) $community['name']) ?>
    <span class="writ-meta"><?= htmlspecialchars((string) $community['visibility']) ?></span>
</h1>

<?php if (! empty($community['description'])): ?>
    <p><?= nl2br(htmlspecialchars((string) $community['description'])) ?></p>
<?php endif; ?>

<?php if (! empty($community['topic'])): ?>
    <span class="writ-meta">
        <i class="fa-solid fa-hashtag"></i>
        <?= htmlspecialchars((string) $community['topic']) ?>
    </span>
<?php endif; ?>

<?php
// WZ-AZ-27 / BT4-06: the rules card is always present now. A community with
// rules publishes them; a community without them shows the absence honestly
// instead of hiding the surface. Display is not enforcement - the column is
// the declaration, and enforcement is the platform moderation boundary and
// membership management (the recorded scope note, WZP-PUB-02).
?>
<div class="card">
    <h3>Community rules</h3>
    <?php if (! empty($community['rules'])): ?>
        <?= nl2br(htmlspecialchars((string) $community['rules'])) ?>
    <?php else: ?>
        <p class="writ-meta">This community has not published rules yet.</p>
    <?php endif; ?>
</div>

<span class="writ-meta">
    <?= (int) $community['member_count'] ?> members
</span>

<?php
// WZ-AZ-17 / WP-04: the community's timeline is the route to its actual
// content (discussions and questions), now that it is implemented.
?>
<p>
    <a href="/communities/<?= (int) $community['id'] ?>/timeline" aria-label="Community timeline">
        <i class="fa-solid fa-stream"></i>
        View the community timeline
    </a>
</p>

<?php
// WZ-AZ-19 / WP-06: the community's discussion and question surfaces (lists +
// creation) existed as routes but the community page linked to none of them.
// Signed-in members only, and each entry carries the switch its route enforces,
// so navigation and refusal cannot drift apart.
if (\Core\Authentication\Auth::check()):
    if (\App\Services\FeatureSwitches::enabled('discussions.enabled')):
        ?>
        <p>
            <a href="/communities/<?= (int) $community['id'] ?>/discussions" aria-label="Community discussions">
                <i class="fa-solid fa-comments"></i>
                Discussions
            </a>
            &middot;
            <a href="/communities/<?= (int) $community['id'] ?>/discussions/create">Start a discussion</a>
        </p>
    <?php endif; ?>
    <?php if (\App\Services\FeatureSwitches::enabled('qa.enabled')): ?>
        <p>
            <a href="/communities/<?= (int) $community['id'] ?>/questions" aria-label="Community questions">
                <i class="fa-solid fa-circle-question"></i>
                Questions
            </a>
            &middot;
            <a href="/communities/<?= (int) $community['id'] ?>/questions/create">Ask a question</a>
        </p>
    <?php endif; ?>
<?php endif; ?>

<hr>

<?php
// WZ-41: hoisted so the button's accessible name is real text rather than a PHP
// expression a screen reader (and a static check) cannot read through.
$wzJoinLabel = ($community['visibility'] ?? '') === 'private'
    ? 'Request membership'
    : 'Join this community';
$wzMemberId = (int) ($member['user_id'] ?? 0);
$wzRequestId = (int) ($item['subject_id'] ?? $item['user_id'] ?? 0);
?>

<?php if (\Core\Authentication\Auth::check()): ?>

    <?php if ($membership === null || ($membership['status'] ?? '') === 'left'
        || ($membership['status'] ?? '') === 'declined'): ?>

        <form method="POST" action="/communities/<?= (int) $community['id'] ?>/join">
            <?= csrf_field() ?>
            <button type="submit" class="btn-primary" aria-label="<?= htmlspecialchars($wzJoinLabel) ?>">
                <?= htmlspecialchars($wzJoinLabel) ?>
            </button>
        </form>

    <?php elseif (($membership['status'] ?? '') === 'requested'): ?>

        <span class="writ-meta">Your request is waiting for approval.</span>

    <?php elseif (($membership['status'] ?? '') === 'declined' && ($membership['decline_reason'] ?? '') === 'request_rejected'): ?>

        <span class="writ-meta">A previous request was declined by the community.</span>

    <?php else: ?>

        <?php if (($membership['role'] ?? '') !== 'owner'): ?>
            <form method="POST" action="/communities/<?= (int) $community['id'] ?>/leave"
                  data-confirm="Leave this community?">
                <?= csrf_field() ?>
                <button type="submit" class="btn-secondary">Leave</button>
            </form>
        <?php endif; ?>

    <?php endif; ?>

<?php else: ?>

    <a class="btn" href="/login">Sign in to join</a>

<?php endif; ?>

<?php if ($canManage): ?>

    <hr>

    <h3>Manage</h3>

    <div class="writ-actions">
        <a class="btn" href="/communities/<?= (int) $community['id'] ?>/edit">Edit community</a>
        <?php // WZ-AZ-29 / BT6-10: community analytics for managers. The
              // community's own boundary (assertCanManage) decides access;
              // the link is only rendered to managers, and the route refuses
              // non-managers with the same redirect an invisible community
              // produces. ?>
        <a class="btn" href="/communities/<?= (int) $community['id'] ?>/analytics">Analytics</a>
    </div>

    <?php if (! empty($requests)): ?>
        <h4>Membership requests</h4>
        <?php foreach ($requests as $request): ?>
            <article class="card">
                <strong>@<?= htmlspecialchars((string) $request['handle']) ?></strong>
                <form method="POST" action="/communities/<?= (int) $community['id'] ?>/approve" style="display:inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="user" value="<?= (int) $request['user_id'] ?>">
                    <button type="submit" class="btn-primary">Approve</button>
                </form>
                <form method="POST" action="/communities/<?= (int) $community['id'] ?>/reject" style="display:inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="user" value="<?= (int) $request['user_id'] ?>">
                    <button type="submit" class="btn-secondary">Decline</button>
                </form>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>

    <h4>Members</h4>

    <?php if (empty($members)): ?>
        <div class="card">
            <p>This community has no members yet.</p>
        </div>
    <?php else: ?>
        <?php foreach ($members as $member): ?>
            <?php $wzMemberId = (int) ($member['user_id'] ?? 0); ?>
            <article class="card">
                <a href="/@<?= htmlspecialchars((string) $member['handle']) ?>">
                    @<?= htmlspecialchars((string) $member['handle']) ?>
                </a>
                <span class="writ-meta"><?= htmlspecialchars((string) $member['role']) ?></span>

                <?php if (($member['role'] ?? '') !== 'owner'): ?>
                    <form method="POST" action="/communities/<?= (int) $community['id'] ?>/role" style="display:inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="user" value="<?= $wzMemberId ?>">
                        <label for="community-role-<?= $wzMemberId ?>">
                            Role for @<?= htmlspecialchars((string) $member['handle']) ?>
                        </label>
                        <select id="community-role-<?= $wzMemberId ?>" name="role">
                            <?php foreach (['admin','moderator','member'] as $role): ?>
                                <option value="<?= htmlspecialchars($role) ?>"
                                    <?= ($member['role'] ?? '') === $role ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($role) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn">Set role</button>
                    </form>
                    <form method="POST" action="/communities/<?= (int) $community['id'] ?>/remove"
                          data-confirm="Remove this member?" style="display:inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="user" value="<?= $wzMemberId ?>">
                        <button type="submit" class="btn-secondary">Remove</button>
                    </form>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>

<?php endif; ?>