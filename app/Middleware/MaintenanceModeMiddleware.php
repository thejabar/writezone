<?php

declare(strict_types=1);

/**
 * WZ-MASTER-ROADMAP-2027 / HC-6 · maintenance-mode middleware.
 *
 * Deny-by-default: when maintenance mode is on, only explicitly allowed request
 * methods and paths proceed. Everything else is refused with 503 and no detail.
 *
 * The allow-list is deliberately TINY — read-only health checks only. A maintenance
 * mode that permits ordinary writes is not maintenance mode.
 */

namespace App\Middleware;

use Core\Health\MaintenanceMode;

final class MaintenanceModeMiddleware
{
    /** Paths reachable during maintenance. Health first, so monitoring keeps working. */
    private const ALLOWED_PATHS = ['/healthz', '/health', '/status'];

    /** Read-only methods only. No path that mutates state is reachable. */
    private const ALLOWED_METHODS = ['GET', 'HEAD'];

    public function __construct(private readonly MaintenanceMode $mode)
    {
    }

    public static function fromEnvironment(): self
    {
        return new self(MaintenanceMode::fromEnvironment());
    }

    /**
     * True when the request may proceed.
     */
    public function allows(string $method, string $path): bool
    {
        if (!$this->mode->isEnabled()) {
            return true;
        }

        $normalisedPath = rtrim($path, '/') ?: '/';

        return in_array(strtoupper($method), self::ALLOWED_METHODS, true)
            && in_array($normalisedPath, self::ALLOWED_PATHS, true);
    }

    /**
     * The response a refused caller receives. No stack trace, no configuration
     * detail, no credential, no reason beyond "unavailable".
     */
    public function refusalBody(): array
    {
        return [
            'status' => 'unavailable',
            'message' => 'The service is temporarily unavailable.',
        ];
    }

    public function mode(): MaintenanceMode
    {
        return $this->mode;
    }
}