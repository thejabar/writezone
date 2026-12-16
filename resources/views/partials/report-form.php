<?php

/**
 * WZ-40 Stage 7: report content. WZ-AZ-19 / WP-06: generic subject resolution.
 *
 * The route and the service have existed since WZ-39, and there was no way for a
 * user to reach them. The reason is a request value, so it is a choice the user
 * makes from the closed list the service accepts, and the service validates it
 * again because it must not depend on this view staying in step.
 *
 * WP-06 fix: the partial previously read $writ unconditionally, so on the
 * question and discussion pages - where the host view provides $question /
 * $discussion - the form posted to an empty route with the subject type
 * hardcoded to "writ". The subject is now resolved from whichever host variable
 * the page actually carries. Writs resolve through their public identifier (the
 * controller's anti-forgery lookup); discussion and question subjects carry the
 * numeric identifier their own pages use, and the service validates existence.
 */

if (! \Core\Authentication\Auth::check()) {
    return;
}

$wzReportTypes = \App\Services\ModerationService::subjects();
$wzReasons = \App\Services\ReportingService::REASONS;

$wzSubjectType = 'writ';
$wzSubjectId = 0;
$wzSubjectRef = '';
$wzSubjectKey = 0;

$wzRead = static function (mixed $subject, string $field): mixed {
    if (is_array($subject)) {
        return $subject[$field] ?? null;
    }
    if (is_object($subject)) {
        return $subject->{$field} ?? null;
    }
    return null;
};

if (isset($writ)) {
    $wzSubjectType = 'writ';
    $wzSubjectId = (int) $wzRead($writ, 'id');
    $wzSubjectRef = (string) $wzRead($writ, 'public_id');
} elseif (isset($question)) {
    $wzSubjectType = 'question';
    $wzSubjectId = (int) $wzRead($question, 'id');
    $wzSubjectRef = (string) $wzSubjectId;
} elseif (isset($discussion)) {
    $wzSubjectType = 'discussion';
    $wzSubjectId = (int) $wzRead($discussion, 'id');
    $wzSubjectRef = (string) $wzSubjectId;
}

$wzSubjectKey = $wzSubjectId;

if ($wzSubjectId <= 0) {
    return;
}

?>

<hr>

<h3>
    <i class="fa-solid fa-flag"></i>
    Report
</h3>

<form method="POST" action="/report/<?= htmlspecialchars($wzSubjectRef) ?>">
    <?= csrf_field() ?>

    <input type="hidden" name="subject_type" value="<?= htmlspecialchars($wzSubjectType) ?>">

    <label for="report-reason-<?= $wzSubjectKey ?>">
        Reason
    </label>
    <select id="report-reason-<?= $wzSubjectKey ?>" name="reason" required>
        <?php foreach ($wzReasons as $reason): ?>
            <option value="<?= htmlspecialchars($reason) ?>">
                <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $reason))) ?>
            </option>
        <?php endforeach; ?>
    </select>

    <label for="report-detail-<?= $wzSubjectKey ?>">
        Details (optional)
    </label>
    <textarea
        id="report-detail-<?= $wzSubjectKey ?>"
        name="detail"
        rows="2"
        maxlength="1000"
    ></textarea>

    <button type="submit" class="btn">
        Submit report
    </button>
</form>