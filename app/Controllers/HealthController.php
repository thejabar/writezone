<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\EventStore;
use Core\Database\Connection;
use Core\Http\Request;

/**
 * WZ-AZ-29 / batch 6 (BT6-04, WP-21): the health surface.
 *
 * A minimal, unauthenticated liveness/readiness probe for local and staging
 * operation (no production deployment claim — the Y register's boundary). It
 * reports component state only: application up, database reachable, event-queue
 * counters. It never reports user data, configuration values or anything a
 * probe consumer cannot already know — a health response is meant to be safe to
 * expose to a monitoring layer.
 *
 * Degradation is reported honestly: the database check is a real query, and a
 * failure changes the status to "degraded" with a 503, so a monitor can alert
 * on it rather than receiving a green light from a half-broken application.
 */
class HealthController
{
    public function health(Request $request): string
    {
        $components = [];
        $healthy = true;

        // Database connectivity: a real, cheap query. A failure degrades the
        // report rather than crashing the probe.
        try {
            Connection::getInstance()->query('SELECT 1');
            $components['database'] = 'ok';
        } catch (\Throwable $e) {
            $components['database'] = 'unreachable';
            $healthy = false;
        }

        // Event-queue counters (payload-free by EventStore's contract). The
        // queue is informational: pending events are normal; they only matter
        // with the dispatch CLI.
        try {
            $stats = (new EventStore())->stats();
            $components['event_queue'] = [
                'pending' => (int) ($stats['pending'] ?? 0),
                'processing' => (int) ($stats['processing'] ?? 0),
                'failed' => (int) ($stats['failed'] ?? 0),
            ];
        } catch (\Throwable $e) {
            $components['event_queue'] = 'unavailable';
        }

        http_response_code($healthy ? 200 : 503);
        header('Content-Type: application/json; charset=utf-8');

        return (string) json_encode([
            'status' => $healthy ? 'ok' : 'degraded',
            'components' => $components,
            'time' => gmdate('c'),
        ], JSON_UNESCAPED_SLASHES);
    }
}