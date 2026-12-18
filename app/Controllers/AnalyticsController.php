<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\AnalyticsService;
use App\Services\FeatureGate;
use Core\Authentication\Auth;
use Core\Http\Request;

/**
 * WZ-AZ-29 / batch 6 (BT6-01, WP-17 / T-13): the analytics surfaces.
 *
 * Two surfaces, two authorisation postures:
 *
 *   - index() (GET /analytics): the creator's OWN performance. Gated by the
 *     creator_analytics.enabled switch (fail-closed, default off - the switch
 *     finally gets its interface) and by authentication. The data is the
 *     signed-in user's own (AnalyticsService::creatorMetrics is owner-scoped),
 *     so there is no cross-user privacy surface to manage.
 *
 *   - platform() (GET /analytics/platform): aggregate platform health read from
 *     the durable event log. Authorised by the platform.admin.access permission
 *     via the existing `admin` middleware on the route (PlatformAdminMiddleware
 *     checks the permission and audits; it is this route's first attachment).
 *     The data is counts and aggregates only - no user-private data.
 *
 * Neither surface duplicates a service: both read AnalyticsService, which
 * composes the existing authoritative count queries and the durable event log.
 */
class AnalyticsController
{
    /**
     * The signed-in creator's own analytics. The switch gate precedes the data
     * read: a disabled capability fails closed (503), it does not render empty.
     */
    public function index(Request $request): string
    {
        $blocked = FeatureGate::require('creator_analytics.enabled', $request);
        if ($blocked !== null) {
            return $blocked;
        }

        $userId = (int) Auth::id();

        return view('analytics.index', [
            'metrics' => AnalyticsService::creatorMetrics($userId),
        ]);
    }

    /**
     * Aggregate platform analytics. Authorisation is the route's `admin`
     * middleware (platform.admin.access); this action reads aggregates only.
     */
    public function platform(Request $request): string
    {
        return view('analytics.platform', [
            'metrics' => AnalyticsService::platformMetrics(),
        ]);
    }

    /**
     * WZ-AZ-29 / batch 6 (BT6-10, carried from BT4-08): community-level
     * aggregates for the community's managers.
     *
     * Authorisation is the community's own boundary: the route's auth
     * middleware establishes identity, and AnalyticsService::communityMetrics
     * runs CommunityService::assertCanManage before any read - a non-manager
     * receives the service's refusal, not the data. The surface is reachable
     * from the community's manage section (no nav entry: authorisation, not
     * availability, decides who reaches it).
     */
    public function community(
        Request $request,
        string $id
    ): string {
        $userId = (int) Auth::id();

        try {
            $metrics = AnalyticsService::communityMetrics((int) $id, $userId);
        } catch (\RuntimeException $e) {
            // A non-manager sees the same redirect an invisible community
            // produces - the refusal confirms nothing about the community.
            \Core\Http\Response::redirect('/communities/' . (int) $id);
            return '';
        }

        $community = (new \App\Services\CommunityService())->find((int) $id);

        return view('analytics.community', [
            'community' => $community,
            'metrics' => $metrics,
        ]);
    }
}