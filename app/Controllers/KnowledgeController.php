<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Writ;
use App\Services\FeatureGate;
use App\Services\KnowledgeGraphService;
use App\Services\Subjects;
use Core\Authentication\Auth;
use Core\Http\Request;

/**
 * WZ-41 continuation: knowledge-graph navigation as a read surface.
 *
 * Traversal existed since WZ-38 and returned identifiers only, so it was not a
 * surface a user could read through. This is that surface, and it inherits
 * `knowledge_graph.enabled` like every other capability: a disabled graph returns
 * 503 rather than an empty panel, because an empty panel is indistinguishable
 * from a writ with no related content.
 *
 * The restriction rule for the related items is enforced inside
 * `KnowledgeGraphService::relatedContent()`, not here. A controller that
 * filtered after retrieval would be a second visibility decision, which is the
 * thing the read-surface inventory exists to prevent.
 *
 * WZ-AZ-06 / T-01: the ORIGIN writ is resolved through the one authoritative
 * writ access policy, so a related panel for content the viewer cannot read
 * does not confirm that the content exists. This is the same policy the detail
 * page uses - not a second decision - and the 404 uses the existing
 * privacy-preserving knowledge.missing view.
 */
class KnowledgeController
{
    public function related(
        Request $request,
        string $id
    ): string {
        $blocked = FeatureGate::require('knowledge_graph.enabled', $request);
        if ($blocked !== null) {
            return $blocked;
        }

        $writ = Writ::viewableByPublicId($id, (int) Auth::id());
        if (! $writ) {
            http_response_code(404);
            return view('knowledge.missing', []);
        }

        $related = KnowledgeGraphService::relatedContent(
            Subjects::WRIT,
            (int) $writ->id,
            2,
            20
        );

        return view(
            'knowledge.related',
            [
                'writ' => $writ,
                'related' => $related,
            ]
        );
    }
}