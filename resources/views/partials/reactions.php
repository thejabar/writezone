<?php

/**
 * WZ-40 Stage 4: the reaction control on a writ.
 *
 * ReactionService and POST /writs/{id}/react have existed since WZ-38 Stage 3
 * with counts, toggling and a no-stacking rule, and no surface showed them. This
 * partial is the control, and it is a plain form submit rather than scripted
 * submission: the backend is the authority and the form works with scripting
 * unavailable.
 *
 * The counts are rendered from the same query the timeline uses, so a count here
 * and a count on the timeline cannot disagree.
 */

use App\Services\FeatureSwitches;
use App\Services\ReactionService;

if (! FeatureSwitches::enabled('reactions.enabled')) {
    return;
}

$wzId = (int) ($writ->id ?? 0);
$reactionCounts = ReactionService::counts(ReactionService::WRIT, $wzId);
$myReaction = \Core\Authentication\Auth::check()
    ? ReactionService::userReaction(ReactionService::WRIT, $wzId, (int) \Core\Authentication\Auth::id())
    : null;
$totalReactions = array_sum($reactionCounts);

?>

<hr>

<div class="reactions" data-writ-id="<?= $wzId ?>">

    <?php if (\Core\Authentication\Auth::check()): ?>

        <form
            method="POST"
            action="/writs/<?= htmlspecialchars((string) $writ->public_id) ?>/react"
            class="reaction-form"
        >
            <?= csrf_field() ?>

            <?php foreach (ReactionService::KINDS as $kind): ?>

                <button
                    type="submit"
                    name="kind"
                    value="<?= htmlspecialchars($kind) ?>"
                    class="reaction-button <?= $myReaction === $kind ? 'active' : '' ?>"
                    aria-pressed="<?= $myReaction === $kind ? 'true' : 'false' ?>"
                    aria-label="<?= htmlspecialchars(ucfirst($kind)) ?> this writ"
                >
                    <i class="fa-<?= $kind === 'like' ? 'solid fa-heart' : 'regular fa-face-smile' ?>"></i>
                    <?= htmlspecialchars(ucfirst($kind)) ?>
                    <span class="reaction-count">
                        <?= $reactionCounts[$kind] ?? 0 ?>
                    </span>
                </button>

            <?php endforeach; ?>

        </form>

    <?php endif; ?>

    <span class="writ-meta">
        <?= $totalReactions ?> <?= $totalReactions === 1 ? 'reaction' : 'reactions' ?>
    </span>

</div>