<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\FeatureGate;
use App\Services\UnifiedSearchService;
use Core\Authentication\Auth;
use Core\Http\Request;

/**
 * WZ-AZ-16 / WP-03: the search surface is the unified search service.
 *
 * Before this stage the live /search route used the legacy three-domain
 * SearchService while the visibility-correct UnifiedSearchService (seven
 * domains, per-domain access rules, moderation-restriction filters, viewer-
 * aware community and private visibility) was used by tests only. The
 * controller now delegates to the authoritative service for every request;
 * the legacy service is retired (its only production caller was this
 * controller, and its test callers were migrated).
 *
 * The search switch gates the whole route exactly as before (E27): a disabled
 * search returns 503, not an empty page. The optional type filter narrows the
 * domains and is validated against the service's own domain list - an unknown
 * value is ignored, never passed through to the query layer.
 */
class SearchController
{
    public function index(
        Request $request
    ): string {
        // WZ-41 Stage 9: search is a switchable capability, and the results it
        // returns are a read surface. A disabled search returns 503 rather than an
        // empty result page, because an empty page is indistinguishable from a
        // search that found nothing.
        $blocked = FeatureGate::require('search.enabled', $request);
        if ($blocked !== null) {
            return $blocked;
        }

        $query = trim(
            (string) $request->input('q')
        );
        $domains = self::requestedDomains($request);

        // WP-03: the viewer is part of the query. The unified service resolves
        // every domain's visibility for this viewer at the query level, before
        // counting and bounding - search never resolves access more permissively
        // than the page a result leads to (T-01/D-002 preserved).
        $results = UnifiedSearchService::search(
            $query,
            (int) Auth::id(),
            $domains
        );

        return view(
            'search.index',
            [
                'query'   => $query,
                'results' => $results,
                'domains' => $domains ?? UnifiedSearchService::DOMAINS,
            ]
        );
    }

    /**
     * The optional type filter, validated against the authoritative domain list.
     * Unknown values are ignored; an empty or unknown-only selection means all
     * domains. The filter narrows what is searched - it can never widen it.
     *
     * @return string[]|null null = every domain
     */
    private static function requestedDomains(
        Request $request
    ): ?array {
        $type = trim(
            (string) $request->input('type', '')
        );
        if ($type === '' || $type === 'all') {
            return null;
        }

        $requested = array_values(
            array_filter(
                array_map('trim', explode(',', $type)),
                static fn (string $d): bool => $d !== '' && in_array($d, UnifiedSearchService::DOMAINS, true)
            )
        );

        return $requested === [] ? null : $requested;
    }
}