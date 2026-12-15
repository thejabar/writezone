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
 * The restriction rule is enforced inside `KnowledgeGraphService::relatedContent()`,
 * not here. A controller that filtered after retrieval would be a second
 * visibility decision, which is the thing the read-surface inventory exists to
 * prevent.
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

        $writ = Writ::findByPublicId($id);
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