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

<?php if (! empty($community['rules'])): ?>
    <div class="card">
        <h3>Community rules</h3>
        <?= nl2br(htmlspecialchars((string) $community['rules'])) ?>
    </div>
<?php endif; ?>

<span class="writ-meta">
    <?= (int) $community['member_count'] ?> members
</span>

<hr>

<?php if (\Core\Authentication\Auth::check()): ?>

    <?php if ($membership === null || ($membership['status'] ?? '') === 'left'
        || ($membership['status'] ?? '') === 'declined'): ?>

        <form method="POST" action="/communities/<?= (int) $community['id'] ?>/join">
            <?= csrf_field() ?>
            <button type="submit" class="btn-primary">
                <?= ($community['visibility'] ?? '') === 'private' ? 'Request membership' : 'Join' ?>
            </button>
        </form>

    <?php elseif (($membership['status'] ?? '') === 'requested'): ?>

        <span class="writ-meta">Your request is waiting for approval.</span>

    <?php elseif (($membership['status'] ?? '') === 'rejected'): ?>

        <span class="writ-meta">A previous request was declined.</span>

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
    <?php foreach ($members as $member): ?>
        <article class="card">
            <a href="/@<?= htmlspecialchars((string) $member['handle']) ?>">
                @<?= htmlspecialchars((string) $member['handle']) ?>
            </a>
            <span class="writ-meta"><?= htmlspecialchars((string) $member['role']) ?></span>

            <?php if (($member['role'] ?? '') !== 'owner'): ?>
                <form method="POST" action="/communities/<?= (int) $community['id'] ?>/role" style="display:inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="user" value="<?= (int) $member['user_id'] ?>">
                    <select name="role">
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
                    <input type="hidden" name="user" value="<?= (int) $member['user_id'] ?>">
                    <button type="submit" class="btn-secondary">Remove</button>
                </form>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>

<?php endif; ?>