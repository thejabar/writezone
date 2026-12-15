<?php

declare(strict_types=1);

namespace App\Services;

use Core\Http\Request;
use Core\Http\Response;

/**
 * WZ-41 Stage 9: the switch check a controller performs.
 *
 * Four controllers established the pattern during Stage 1; this is what the rest
 * of them call, so the pattern is one thing rather than one thing per controller.
 *
 * The important property: a disabled capability fails CLOSED. An unrecognised
 * switch key throws rather than defaulting to enabled, because a controller that
 * asked about a switch that does not exist has made a mistake, and silently
 * answering "on" would leave a capability reachable on the strength of a typo.
 */
final class FeatureGate
{
    /**
     * Enforce a switch, returning null when the capability is available and a
     * rendered 503 body when it is not.
     *
     * The response is a 503 rather than a 404: the resource is not gone, the
     * capability is switched off, and a caller should be able to tell those apart.
     * It is NOT permission: a user who is signed in and authorised may still meet
     * a 503, which is correct, because availability and authorisation are
     * different questions.
     */
    public static function require(string $switch, ?Request $request = null): ?string
    {
        if (FeatureSwitches::enabled($switch)) {
            return null;
        }

        http_response_code(503);
        return '<div class="card">This capability is not available right now.</div>';
    }

    /**
     * Whether the capability is available, for a caller that renders its own
     * response. Throws for an unknown key for the reason above.
     */
    public static function allows(string $switch): bool
    {
        return FeatureSwitches::enabled($switch);
    }
}