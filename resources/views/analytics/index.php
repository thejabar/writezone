<?php
/**
 * WZ-AZ-29 / batch 6 (BT6-01): the creator's own analytics.
 *
 * The signed-in user's own performance: contribution counts (which exclude
 * restricted and inaccessible content via ProfileService's query-level rules),
 * audience, engagement received, and their activity in the durable event log.
 * Privacy by construction: every figure is the viewer's own - there is no
 * cross-user surface here. The self-reported claim labels follow the profile
 * convention (metrics are facts of the event log, not endorsements).
 */
$m = $metrics;
?>
<h1 class="page-title">
    <i class="fa-solid fa-chart-line"></i>
    Your analytics
</h1>

<p class="writ-meta">
    Your own contribution, audience and activity figures from the platform's
    event log. Counts never include content the viewer may not see.
</p>

<div class="profile-stats">
    <span><strong><?= (int) ($m['contributions']['writs'] ?? 0) ?></strong> Writs</span>
    <span><strong><?= (int) ($m['contributions']['questions'] ?? 0) ?></strong> Questions</span>
    <span><strong><?= (int) ($m['contributions']['answers'] ?? 0) ?></strong> Answers</span>
    <span><strong><?= (int) ($m['contributions']['discussions'] ?? 0) ?></strong> Discussions</span>
</div>

<div class="profile-stats">
    <span><strong><?= (int) ($m['followers'] ?? 0) ?></strong> Followers</span>
    <span><strong><?= (int) ($m['following'] ?? 0) ?></strong> Following</span>
    <span><strong><?= (int) ($m['reactions_received'] ?? 0) ?></strong> Reactions received</span>
    <span><strong><?= (int) ($m['bookmarks_received'] ?? 0) ?></strong> Bookmarks received</span>
</div>

<div class="card">
    <h3>Your activity in the event log</h3>
    <?php if (empty($m['event_activity'])): ?>
        <p class="writ-meta">No recorded activity yet. Publish, discuss and react — your activity appears here as event-log counts.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr><th scope="col">Event</th><th scope="col">Total</th></tr>
            </thead>
            <tbody>
                <?php foreach ($m['event_activity'] as $name => $total): ?>
                    <tr>
                        <td><?= htmlspecialchars(str_replace('_', ' ', (string) $name)) ?></td>
                        <td><?= (int) $total ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<p class="writ-meta">
    Total recorded activity: <?= (int) ($m['event_activity_total'] ?? 0) ?> events.
</p>