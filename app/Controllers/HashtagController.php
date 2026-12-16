<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Models\Hashtag;
use App\Services\TagService;
use Core\Http\Request;
class HashtagController
{
    public function show(
        Request $request,
        string $tag
    ): string {
        // WZ-AZ-21 / WP-07: resolving a tag page materialises the tag in the
        // canonical entity (lazy reconciliation, D-010), and the page carries
        // the tag's lifecycle state: an archived tag still resolves and still
        // lists its public content, with a notice - hidden from discovery,
        // never from its content (the tag analogue of D-002's unlisted rule).
        TagService::ensure($tag);

        // The lifecycle controls reflect the viewer's permission; the route
        // re-checks it through the moderation middleware. Hiding the button
        // is presentation, the route is protection - the same split the
        // navigation system documents, and never the other way round.
        $userId = \Core\Authentication\Auth::id();
        $canModerate = $userId !== null
            && \Core\Authorization\RbacService::userHasPermission(
                (int) $userId,
                'platform.content.moderate',
                'platform',
                null
            );

        $entity = \App\Models\Tag::where('name', $tag);

        return view(
            'hashtags.show',
            [
                'tag' => $tag,
                'tagId' => $entity !== null ? (int) $entity->id : 0,
                'writs' => Hashtag::findWrits(
                    $tag
                ),
                'archived' => TagService::statusOf($tag) === 'archived',
                'canModerate' => $canModerate,
            ]
        );
    }
}