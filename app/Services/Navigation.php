<?php

declare(strict_types=1);

namespace App\Services;

/**
 * WZ-41 Stage 9: navigation that respects the feature switches.
 *
 * The switches have worked correctly at the system level since WZ-39, and no
 * interface read them: a user saw a link to a capability that returns 503 when
 * followed, or worse, one that still worked while its switch said off. Navigation
 * is where "the capability is unavailable" has to become visible.
 *
 * Three rules this exists to hold:
 *
 *   1. Hiding a nav entry is presentation, not protection. Every entry here is
 *      backed by the same switch the controller enforces, so hiding and blocking
 *      cannot drift apart - the entry disappears because the controller refuses,
 *      not instead of it.
 *   2. A switch never grants permission. An entry's presence says the capability
 *      is switched on, not that this user may use it; authorisation stays with
 *      the controller and the service behind it.
 *   3. `Auth::check()` is asked here, and it is not a substitute for
 *      authorisation either: it decides whether to show the signed-in entries,
 *      which is a different question from whether the user may act.
 */
final class Navigation
{
    /**
     * The primary navigation entries, in display order.
     *
     * Each entry carries the switch that governs it, so the list is the single
     * place availability and enforcement are decided together. An entry with no
     * switch is one no switch governs - home, and the writs list, which is the
     * product's core.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function entries(bool $signedIn): array
    {
        $entries = [
            ['label' => 'Home', 'href' => '/', 'icon' => 'fa-house', 'switch' => null],
            ['label' => 'Writs', 'href' => '/writs', 'icon' => 'fa-pen', 'switch' => 'publishing.enabled'],
        ];

        if (! $signedIn) {
            $entries[] = ['label' => 'Login', 'href' => '/login', 'icon' => 'fa-right-to-bracket', 'switch' => null];
            $entries[] = ['label' => 'Register', 'href' => '/register', 'icon' => 'fa-user-plus', 'switch' => null];
            return $entries;
        }

        $entries[] = ['label' => 'New Writ', 'href' => '/writs/create', 'icon' => 'fa-square-plus', 'switch' => 'publishing.enabled'];
        // WZ-AZ-24 / WP-09: the draft management surface. The entry carries
        // the switch its controller enforces (G4/G5 discipline): with
        // publishing off, the entry is absent AND the surface refuses.
        $entries[] = ['label' => 'Drafts', 'href' => '/writs/drafts', 'icon' => 'fa-file-pen', 'switch' => 'publishing.enabled'];
        $entries[] = ['label' => 'Search', 'href' => '/search', 'icon' => 'fa-magnifying-glass', 'switch' => 'search.enabled'];
        $entries[] = ['label' => 'Communities', 'href' => '/communities', 'icon' => 'fa-users', 'switch' => 'communities.enabled'];
        $entries[] = ['label' => 'Discussions', 'href' => '/discussions', 'icon' => 'fa-comments', 'switch' => 'discussions.enabled'];
        $entries[] = ['label' => 'Questions', 'href' => '/questions', 'icon' => 'fa-circle-question', 'switch' => 'qa.enabled'];
        $entries[] = ['label' => 'Timeline', 'href' => '/timeline', 'icon' => 'fa-timeline', 'switch' => 'timelines.personal'];
        // WZ-AZ-19 / WP-06: the bookmark list was a dead-end route - saving a
        // writ offered no way to the saved list. No switch governs bookmarks
        // (the W-4 governance gap is recorded), so the entry carries none; the
        // route's own auth middleware is the gate, as before.
        $entries[] = ['label' => 'Bookmarks', 'href' => '/bookmarks', 'icon' => 'fa-bookmark', 'switch' => null];
        // WZ-AZ-21 / WP-07: topic discovery over the canonical tag entity.
        // No switch governs tags (D-010: the existing governed surfaces keep
        // governing, no new switch without a genuine requirement); the entry
        // carries none, as Bookmarks does.
        $entries[] = ['label' => 'Tags', 'href' => '/tags', 'icon' => 'fa-tags', 'switch' => null];
        // WZ-AZ-20 / WP-13: the account surface (status, password, closure).
        // Auth-gated by its route; no switch governs it.
        $entries[] = ['label' => 'Account', 'href' => '/account', 'icon' => 'fa-user-gear', 'switch' => null];
        // WZ-AZ-29 / BT6-01: the creator's own analytics. The entry carries the
        // switch its controller enforces (G4/G5 discipline): with
        // creator_analytics off (its registered default), the entry is absent
        // AND the surface refuses. Platform analytics (/analytics/platform) is
        // a separate, admin-authorised surface - the `admin` middleware is its
        // gate, and no nav entry is offered for it here (authorisation, not
        // availability, decides who reaches it).
        $entries[] = ['label' => 'Analytics', 'href' => '/analytics', 'icon' => 'fa-chart-simple', 'switch' => 'creator_analytics.enabled'];

        if (FeatureSwitches::enabled('notifications.enabled')) {
            $entries[] = ['label' => 'Notifications', 'href' => '/notifications', 'icon' => 'fa-bell', 'switch' => 'notifications.enabled'];
        }
        if (FeatureSwitches::enabled('moderation.enabled')) {
            $entries[] = ['label' => 'Moderation', 'href' => '/moderation', 'icon' => 'fa-shield', 'switch' => 'moderation.enabled'];
        }
        if (FeatureSwitches::enabled('admin.enabled')) {
            $entries[] = ['label' => 'Dashboard', 'href' => '/dashboard', 'icon' => 'fa-chart-line', 'switch' => 'admin.enabled'];
        }

        // Every entry is filtered through its own switch, so an entry for a
        // disabled capability is absent from navigation AND its controller refuses
        // the route. Filtering here rather than omitting entries one by one is
        // what keeps the two from drifting apart: a new entry cannot be added and
        // left ungated.
        return array_values(array_filter(
            $entries,
            static fn (array $entry): bool => self::available($entry['switch'] ?? null)
        ));
    }

    /**
     * Whether one entry should be shown. Every entry is filtered through its own
     * switch, so an entry whose switch is off is absent from navigation and its
     * controller refuses the route - the same decision, made twice, from one
     * source.
     */
    public static function available(?string $switch): bool
    {
        if ($switch === null || $switch === '') {
            return true;
        }
        return FeatureSwitches::enabled($switch);
    }
}