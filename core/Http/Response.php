<?php

declare(strict_types=1);

namespace Core\Http;

final class Response
{
    /**
     * Apply baseline security headers for all response types.
     * CSP is staged to be compatible with current assets (Font Awesome CDN, local scripts).
     */
    public static function securityHeaders(): void
    {
        if (headers_sent()) {
            return;
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; font-src 'self' https://cdnjs.cloudflare.com data:; img-src 'self' data:; connect-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
    }

    /**
     * Send a plain text or HTML response.
     */
    public static function send(
        string $content,
        int $status = 200
    ): void {
        self::securityHeaders();
        http_response_code($status);

        echo $content;
    }

    /**
     * Send a JSON response.
     *
     * @param array<string,mixed> $data
     */
    public static function json(
        array $data,
        int $status = 200
    ): never {
        self::securityHeaders();
        http_response_code($status);

        header(
            'Content-Type: application/json; charset=utf-8'
        );

        echo json_encode(
            $data,
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
        );

        exit;
    }

    /**
     * Redirect to another URL.
     */
    public static function redirect(
        string $url,
        int $status = 302
    ): never {
        self::securityHeaders();
        http_response_code($status);
        header("Location: {$url}");

        exit;
    }
}