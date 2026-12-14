<?php

/**
 * WZ-40 Stage 7: report content.
 *
 * The route and the service have existed since WZ-39, and there was no way for a
 * user to reach them. The reason is a request value, so it is a choice the user
 * makes from the closed list the service accepts, and the service validates it
 * again because it must not depend on this view staying in step.
 */

if (! \Core\Authentication\Auth::check()) {
    return;
}

$wzReportTypes = \App\Services\ModerationService::subjects();
$wzReasons = \App\Services\ReportingService::REASONS;

?>

<hr>

<h3>
    <i class="fa-solid fa-flag"></i>
    Report
</h3>

<form method="POST" action="/report/<?= htmlspecialchars((string) $writ->public_id) ?>">
    <?= csrf_field() ?>

    <input type="hidden" name="subject_type" value="writ">

    <label for="report-reason-<?= (int) $writ->id ?>">
        Reason
    </label>
    <select id="report-reason-<?= (int) $writ->id ?>" name="reason" required>
        <?php foreach ($wzReasons as $reason): ?>
            <option value="<?= htmlspecialchars($reason) ?>">
                <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $reason))) ?>
            </option>
        <?php endforeach; ?>
    </select>

    <label for="report-detail-<?= (int) $writ->id ?>">
        Details (optional)
    </label>
    <textarea
        id="report-detail-<?= (int) $writ->id ?>"
        name="detail"
        rows="2"
        maxlength="1000"
    ></textarea>

    <button type="submit" class="btn">
        Submit report
    </button>
</form>