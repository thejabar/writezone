<?php
/**
 * WZ-AZ-29 / batch 6 (BT6-01): aggregate platform analytics.
 *
 * Authorised by the platform.admin.access permission (the route's `admin`
 * middleware). The privacy control is structural: every figure on this page is
 * a count or aggregate - no user-private data crosses the boundary. The
 * event-log read is the S register's ask: the durable log finally has an
 * analytics reader.
 */
$m = $metrics;
$queue = $m['event_queue'] ?? [];
?>
<h1 class="page-title">
    <i class="fa-solid fa-chart-column"></i>
    Platform analytics
</h1>

<p class="writ-meta">
    Aggregate platform health read from the durable event log. Counts only —
    this surface exposes no user-private data.
</p>

<div class="profile-stats">
    <span><strong><?= (int) ($m['writs_published'] ?? 0) ?></strong> Published writs</span>
    <span><strong><?= (int) ($m['users_active'] ?? 0) ?></strong> Active users</span>
    <span><strong><?= (int) ($m['reactions'] ?? 0) ?></strong> Reactions</span>
    <span><strong><?= (int) ($m['follows'] ?? 0) ?></strong> Follows</span>
</div>

<div class="profile-stats">
    <span><strong><?= (int) ($m['comments'] ?? 0) ?></strong> Comments</span>
    <span><strong><?= (int) ($m['communities'] ?? 0) ?></strong> Communities</span>
    <span><strong><?= (int) ($m['notifications'] ?? 0) ?></strong> Notifications</span>
    <span><strong><?= (int) ($m['events_total'] ?? 0) ?></strong> Recorded events</span>
</div>

<div class="card">
    <h3>Event queue health</h3>
    <table>
        <thead>
            <tr><th scope="col">Measure</th><th scope="col">Value</th></tr>
        </thead>
        <tbody>
            <tr><td>Pending</td><td><?= (int) ($queue['pending'] ?? 0) ?></td></tr>
            <tr><td>Processing</td><td><?= (int) ($queue['processing'] ?? 0) ?></td></tr>
            <tr><td>Processed</td><td><?= (int) ($queue['processed'] ?? 0) ?></td></tr>
            <tr><td>Failed</td><td><?= (int) ($queue['failed'] ?? 0) ?></td></tr>
            <tr><td>Oldest pending</td><td><?= htmlspecialchars((string) ($queue['oldest_pending'] ?? '—')) ?></td></tr>
        </tbody>
    </table>
    <p class="writ-meta">
        Queue-health counters come from the durable bus (payload-free by
        contract). Failed events are retried only by explicit operator action.
    </p>
</div>

<div class="card">
    <h3>Events by name (top 25)</h3>
    <?php if (empty($m['events_by_name'])): ?>
        <p class="writ-meta">No events recorded yet.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr><th scope="col">Event</th><th scope="col">Total</th></tr>
            </thead>
            <tbody>
                <?php foreach ($m['events_by_name'] as $name => $total): ?>
                    <tr>
                        <td><?= htmlspecialchars(str_replace('_', ' ', (string) $name)) ?></td>
                        <td><?= (int) $total ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>