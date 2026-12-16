<h1 class="page-title">
    Moderation queue
</h1>

<?php if (empty($queue)): ?>
    <div class="card">
        Nothing is waiting for review.
    </div>
<?php else: ?>
    <?php foreach ($queue as $item): ?>
        <article class="card">
            <div class="writ-meta">
                <?= htmlspecialchars((string) $item['subject_type']) ?>
                #<?= (int) $item['subject_id'] ?>
                &middot; <?= (int) $item['report_count'] ?> open
                <?= $item['restricted'] ? ' &middot; currently restricted' : '' ?>
                <?php
                // WZ-AZ-19 / WP-06: moderators review content they cannot
                // navigate to. The subject resolves through the same closed
                // registry the notification destinations use; an unresolvable
                // subject stays plain text, never a fabricated link. The
                // destination page re-checks access on its own route - this
                // link navigates, it never grants.
                $wzSubjectUrl = \App\Services\NotificationLinks::subjectUrl(
                    (string) $item['subject_type'],
                    (int) $item['subject_id']
                );
                if ($wzSubjectUrl !== null):
                    ?>
                    &middot;
                    <a href="<?= htmlspecialchars($wzSubjectUrl) ?>" aria-label="View the reported <?= htmlspecialchars((string) $item['subject_type']) ?>">
                        View content
                    </a>
                <?php endif; ?>
            </div>

            <?php foreach ($item['reports'] as $report): ?>
                <div class="mt-1">
                    <strong><?= htmlspecialchars((string) $report['reason']) ?></strong>
                    <?php if (! empty($report['detail'])): ?>
                        &mdash; <?= htmlspecialchars((string) $report['detail']) ?>
                    <?php endif; ?>
                    <div class="writ-meta">
                        reported by #<?= (int) $report['reporter_id'] ?> on
                        <?= htmlspecialchars((string) $report['created_at']) ?>
                    </div>
                </div>
            <?php endforeach; ?>

            <?php foreach (['restrict', 'dismiss', 'escalate', 'restore'] as $actionName): ?>
                <?php
                // Hoisted so the label, the field id and the button name are the
                // same readable string, and none of them is a PHP expression.
                $wzFieldId = 'moderation-reason-' . (int) $item['subject_id'] . '-' . $actionName;
                $wzFieldLabel = 'Reason for ' . $actionName . ' (required)';
                ?>
                <form method="POST" action="/moderation/<?= (int) $item['subject_id'] ?>" class="mt-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="subject_type" value="<?= htmlspecialchars((string) $item['subject_type']) ?>">
                    <input type="hidden" name="action" value="<?= htmlspecialchars($actionName) ?>">
                    <label for="<?= htmlspecialchars($wzFieldId) ?>">
                        <?= htmlspecialchars($wzFieldLabel) ?>
                    </label>
                    <input
                        type="text"
                        id="<?= htmlspecialchars($wzFieldId) ?>"
                        name="reason"
                        placeholder="Reason (required)"
                        required
                    >
                    <button type="submit" class="btn" aria-label="<?= htmlspecialchars($actionName) ?>">
                        <?= htmlspecialchars($actionName) ?>
                    </button>
                </form>
            <?php endforeach; ?>
        </article>
    <?php endforeach; ?>
<?php endif; ?>