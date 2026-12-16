<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\EventDispatcher;
use Core\Database\Connection;

/**
 * WP-01 / D-006: the compatibility facade.
 *
 * WritWorkflow is the single authoritative publishing boundary (decision D-006,
 * approved 2026-12-16). This class exists only so that existing callers keep
 * working during the migration: it holds no lifecycle logic, performs no direct
 * database writes, and delegates every business operation to the workflow.
 *
 * Behaviour preserved for callers (asserted by WritPublicationEventRegression
 * and PublishingPipelineRegression):
 *   - the constructor signature (EventDispatcher) is unchanged;
 *   - publish($authorId, $content) returns ['id', 'public_id', ...] exactly as
 *     before (the extra keys are additive);
 *   - mention notification still fires (the workflow does not do this; the
 *     facade keeps it for its callers, in the original order: create, notify,
 *     publish-then-emit);
 *   - exactly one WritPublished event is emitted (by the workflow's publish;
 *     the facade never dispatches a second one).
 *
 * The end state of a facade publish is identical to the pre-facade behaviour:
 * a published, public writ - the workflow creates it as a draft (with its
 * version-1 record) and publishes it in the same transaction.
 */
final class WritPublisher
{
    public function __construct(
        private readonly EventDispatcher $events
    ) {
    }

    /**
     * Create and publish a writ, preserving the legacy call contract.
     *
     * @return array{id:int, public_id:string, status:string, visibility:string, version:int}
     */
    public function publish(
        int $authorId,
        string $content
    ): array {
        $workflow = new WritWorkflow($this->events);

        // One transaction for the whole legacy operation: draft creation and
        // publishing succeed or fail together, so a caller can never observe a
        // half-published writ. The workflow's own transaction calls nest inside
        // this one (withTransaction is nesting-safe).
        $pdo = Connection::getInstance();
        $pdo->beginTransaction();
        try {
            $draft = $workflow->createDraft($authorId, $content);
            $writId = (int) $draft['id'];

            // Mention notification, in the original order (after creation,
            // before the publication event).
            MentionService::notifyMentions(
                $content,
                $authorId,
                'mention_writ',
                $writId
            );

            $published = $workflow->publish($writId, $authorId);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'id'         => $writId,
            'public_id'  => (string) $published['public_id'],
            'status'     => (string) $published['status'],
            'visibility' => (string) $published['visibility'],
            'version'    => 1,
        ];
    }
}