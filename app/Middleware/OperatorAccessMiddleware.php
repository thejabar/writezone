<?php

declare(strict_types=1);

/**
 * WZ-MASTER-ROADMAP-2027 next execution wave, work package B · operator surface.
 *
 * The single enforcement point for every operator capability. Written on the
 * RBAC foundation the repository already has — `RbacService::userHasPermission` and
 * its audit trail — rather than on a parallel mechanism, because a second
 * authorisation implementation is how the two drift apart.
 *
 * SECURITY PROPERTIES, each covered by a negative test:
 *   * deny by default — a route with no declared capability is REFUSED, not allowed;
 *   * server-side only — no navigation, template or client-side value is consulted;
 *   * the capability is checked on THIS route, not carried from a prior middleware;
 *   * a denial is audited, so a blocked operator action leaves evidence;
 *   * the refusal body carries no capability name, no reason, and no user detail.
 *
 * WHAT IT DOES NOT DO, stated so it is not over-read: this enforces platform-scoped
 * capability. It does not implement organisation-scoped or resource-scoped operator
 * roles — `scope_type` and `scope_id` are accepted so a future org-scoped surface can
 * use the same class, but nothing in this package populates them.
 */

namespace App\Middleware;

use Core\Authentication\Auth;
use Core\Authorization\RbacService;
use Core\Http\Middleware\MiddlewareInterface;
use Core\Http\Request;

final class OperatorAccessMiddleware implements MiddlewareInterface
{
    /**
     * @param array<int,string> $capabilities Every capability required. When empty, the
     *        route is refused — an operator route with no declared capability must not
     *        exist, and if one does, refusing is the safe failure.
     */
    public function __construct(private readonly array $capabilities)
    {
    }

    /**
     * @param array<int,string> $capabilities
     */
    public static function requiring(array $capabilities): self
    {
        return new self($capabilities);
    }

    public function handle(Request $request, callable $next): mixed
    {
        $stage = $this->stage();

        if ($stage === 'deny') {
            return $this->refusal();
        }

        if ($stage === 'allow') {
            return $next($request);
        }

        return $stage;
    }

    /**
     * The decision, as a value a test can assert on without an HTTP layer.
     * Returns 'allow', 'deny', or a refusal payload array.
     */
    public function stage(): string|array
    {
        // Deny by default. An empty capability list is a defect in the route
        // definition, and the safe response to a defect is refusal.
        if ($this->capabilities === []) {
            return $this->refusal();
        }

        $userId = Auth::id();
        if ($userId === null) {
            return $this->refusal();
        }

        $uid = (int) $userId;

        foreach ($this->capabilities as $capability) {
            if (!RbacService::userHasPermission($uid, $capability, 'platform', null)) {
                RbacService::audit(
                    $uid,
                    'operator.access.deny',
                    'capability',
                    null,
                    'platform',
                    null,
                    'deny',
                    ['capability' => $capability]
                );

                return $this->refusal();
            }
        }

        RbacService::audit(
            $uid,
            'operator.access.allow',
            'capability',
            null,
            'platform',
            null,
            'allow',
            ['capabilities' => $this->capabilities]
        );

        return 'allow';
    }

    /**
     * A refusal that carries nothing. No capability name, no reason, no user id,
     * no stack frame. The audit trail records the detail; the response must not.
     */
    private function refusal(): array
    {
        return [
            'status' => 403,
            'body' => ['error' => 'Forbidden'],
        ];
    }
}