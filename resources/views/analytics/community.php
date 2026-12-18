<?php
/**
 * WZ-AZ-29 / batch 6 (BT6-10, carried from BT4-08): community analytics for
 * the community's managers.
 *
 * Authorisation is the community's own boundary (owner/admin role; a
 * non-manager was redirected before any read). The privacy control is
 * structural: community-level counts only - no member-private data.
 */
?>
<h1 class="page-title">
    <i class="fa-solid fa-chart-simple"></i>
    Community analytics
</h1>

<?php if (! empty($community)): ?>
    <p class="writ-meta">
        Aggregates for
        <a href="/communities/<?= (int) $community['id'] ?>">
            <?= htmlspecialchars((string) $community['name']) ?>
        </a>
        . Counts only — this surface exposes no member-private data.
    </p>
<?php endif; ?>

<div class="profile-stats">
    <span><strong><?= (int) ($metrics['members_active'] ?? 0) ?></strong> Active members</span>
    <span><strong><?= (int) ($metrics['requests_pending'] ?? 0) ?></strong> Pending requests</span>
    <span><strong><?= (int) ($metrics['discussions'] ?? 0) ?></strong> Discussions</span>
    <span><strong><?= (int) ($metrics['questions'] ?? 0) ?></strong> Questions</span>
</div>

<div class="card">
    <h3>Membership activity</h3>
    <p class="writ-meta">
        <?= (int) ($metrics['join_events'] ?? 0) ?> join events recorded in the
        durable event log for this community. Counts only — the event log's
        payloads never leave it.
    </p>
</div>

<p class="writ-meta">
    <a href="/communities/<?= (int) ($community['id'] ?? 0) ?>">Back to the community</a>
</p>