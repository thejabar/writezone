<?php
declare(strict_types=1);

namespace Core\Error;

use ErrorException;
use Throwable;

final class ErrorHandler
{
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        set_error_handler(
            static function (
                int $severity,
                string $message,
                string $file,
                int $line
            ): bool {
                if (!(error_reporting() & $severity)) {
                    return false;
                }

                throw new ErrorException(
                    $message,
                    0,
                    $severity,
                    $file,
                    $line
                );
            }
        );

        set_exception_handler(
            static function (Throwable $exception): void {
                self::handleThrowable($exception);
            }
        );

        register_shutdown_function(
            static function (): void {
                self::handleShutdown();
            }
        );
    }

    public static function handleThrowable(Throwable $exception): void
    {
        self::log($exception);

        if (headers_sent()) {
            return;
        }

        $config = self::config();
        $debug = (bool) ($config['debug'] ?? false);

        http_response_code(500);
        if (!headers_sent()) {
            header('X-Content-Type-Options: nosniff');
            header('X-Frame-Options: SAMEORIGIN');
            header('Referrer-Policy: strict-origin-when-cross-origin');
            header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; font-src 'self' https://cdnjs.cloudflare.com data:; img-src 'self' data:; connect-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
            header('Content-Type: text/plain; charset=utf-8');
        }

        $requestId = self::requestId();
        if ($debug) {
            echo "Internal Server Error\nRequest-Id: {$requestId}\n";
            return;
        }

        echo 'Internal Server Error.';
    }

    private static function handleShutdown(): void
    {
        $error = error_get_last();

        if (! is_array($error)) {
            return;
        }

        $fatalTypes = [
            E_ERROR,
            E_PARSE,
            E_CORE_ERROR,
            E_COMPILE_ERROR,
        ];

        if (! in_array((int) ($error['type'] ?? 0), $fatalTypes, true)) {
            return;
        }

        $message = (string) ($error['message'] ?? 'Fatal error');
        $file = (string) ($error['file'] ?? 'unknown');
        $line = (int) ($error['line'] ?? 0);

        self::logMessage(
            'Fatal PHP error',
            $message,
            $file,
            $line
        );

        if (headers_sent()) {
            return;
        }

        http_response_code(500);
        if (!headers_sent()) {
            header('X-Content-Type-Options: nosniff');
            header('X-Frame-Options: SAMEORIGIN');
            header('Referrer-Policy: strict-origin-when-cross-origin');
            header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; font-src 'self' https://cdnjs.cloudflare.com data:; img-src 'self' data:; connect-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo 'Internal Server Error.';
    }

    private static function log(Throwable $exception): void
    {
        self::logMessage(
            get_class($exception),
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine()
        );
    }

    private static function logMessage(
        string $type,
        string $message,
        string $file,
        int $line
    ): void {
        $config = self::config();
        $logFile = (string) ($config['log_file'] ?? '');

        if ($logFile === '') {
            return;
        }

        $directory = dirname($logFile);

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        // WZ-AZ-29 / batch 6 (BT6-03): the R-10 remediation. Redaction scrubs
        // credential-shaped values out of the message before anything reaches
        // the file; rotation caps the active log's size and retains a bounded
        // number of rotated files; created files are owner-readable only.
        self::rotate($logFile, $config);

        $requestId = self::requestId();

        $entry = sprintf(
            "[%s] %s [request_id=%s]: %s in %s:%d\n",
            date('c'),
            $type,
            $requestId,
            self::redact($message),
            $file,
            $line
        );

        error_log($entry, 3, $logFile);

        $permissions = (int) ($config['log_permissions'] ?? 0600);
        @chmod($logFile, $permissions);
    }

    /**
     * Redact credential-shaped values from a log message (R-10): key/value
     * pairs whose key names a credential are replaced with a redaction marker,
     * and a bare long hex token (the platform's session/token shapes) is
     * masked. The message stays useful for diagnosis; the secret does not
     * reach the file.
     */
    private static function redact(string $message): string
    {
        $message = preg_replace(
            "/((?:password|pass|token|secret|authorization|api[_-]?key|db_password)['\"]?\s*[:=]\s*)(['\"][^'\"]*['\"]|[^\s&,;}]+)/i",
            '$1[REDACTED]',
            $message
        ) ?? $message;

        // A bare token-shaped run (32+ hex chars) is masked to its first four
        // characters, so correlation is still possible.
        $message = preg_replace_callback(
            '/\b[0-9a-f]{32,128}\b/i',
            static fn (array $m): string => substr($m[0], 0, 4) . '[REDACTED]',
            $message
        ) ?? $message;

        return $message;
    }

    /**
     * Rotate the log when it exceeds the configured size cap, retaining a
     * bounded number of rotated files (R-10's rotation and retention
     * ownership). Rotation happens before the write, so the active file stays
     * bounded.
     */
    private static function rotate(string $logFile, array $config): void
    {
        $maxBytes = (int) ($config['log_max_bytes'] ?? 1048576);
        $keep = max(1, (int) ($config['log_keep'] ?? 3));

        if ($maxBytes <= 0 || ! is_file($logFile) || filesize($logFile) < $maxBytes) {
            return;
        }

        // app.log.N -> app.log.(N+1) from the oldest; the oldest beyond the
        // retention count is deleted by the shift itself.
        for ($i = $keep; $i >= 1; $i--) {
            $from = $i === 1 ? $logFile : $logFile . '.' . ($i - 1);
            $to = $logFile . '.' . $i;
            if (is_file($from)) {
                if ($i === $keep && is_file($to)) {
                    @unlink($to);
                }
                @rename($from, $to);
            }
        }
    }

    private static function requestId(): string
    {
        $value = $_SERVER['HTTP_X_REQUEST_ID'] ?? '';

        if (! is_string($value)) {
            return 'generated';
        }

        $value = preg_replace(
            '/[^A-Za-z0-9._-]/',
            '',
            substr($value, 0, 64)
        );

        if (! is_string($value) || $value === '') {
            return 'generated';
        }

        return $value;
    }

    private static function config(): array
    {
        if (! defined('BASE_PATH')) {
            return [];
        }

        $file = BASE_PATH . '/config/errors.php';

        if (! is_file($file)) {
            return [];
        }

        $config = require $file;

        return is_array($config) ? $config : [];
    }
}
