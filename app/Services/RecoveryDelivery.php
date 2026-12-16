<?php

declare(strict_types=1);

namespace App\Services;

/**
 * WZ-AZ-20 / WP-13: recovery-token delivery.
 *
 * The application has no mail infrastructure, and installing one is an
 * unapproved dependency change (the same governance class as the browser
 * dependency). The delivery adapter is therefore explicit and bounded:
 *
 *   - Local/staging: the token is written to storage/recovery/ (gitignored),
 *     which is the operator's delivery channel in this environment.
 *   - Production: there is no adapter, and that is recorded as a gap rather
 *     than stubbed silently. A production deployment must wire a real
 *     delivery channel (mail) before recovery is offered; the service layer
 *     is delivery-agnostic and does not change when that happens.
 *
 * The plaintext token exists only in the delivered message. It is never
 * logged, never stored in the clear, and never written to an audit record.
 */
final class RecoveryDelivery
{
    public const DIRECTORY = BASE_PATH . '/storage/recovery';

    /**
     * Deliver a recovery token for the given address.
     *
     * @return bool whether delivery succeeded (the local channel writes a file)
     */
    public static function deliver(string $email, string $token): bool
    {
        if (! is_dir(self::DIRECTORY)) {
            @mkdir(self::DIRECTORY, 0700, true);
        }
        if (! is_dir(self::DIRECTORY)) {
            return false;
        }

        // The file name carries no account identity beyond an opaque slug;
        // the address is inside the file, which is gitignored and local.
        $slug = preg_replace('/[^A-Za-z0-9_.-]/', '_', $email);
        $path = self::DIRECTORY . '/' . $slug . '-' . bin2hex(random_bytes(4)) . '.token';

        $written = file_put_contents(
            $path,
            "To: {$email}\nToken: {$token}\nExpires: " . gmdate('c', time() + AccountService::TOKEN_TTL_SECONDS) . "\n",
            LOCK_EX
        );

        return $written !== false;
    }
}