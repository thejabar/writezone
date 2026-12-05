<?php

declare(strict_types=1);

namespace Core\Http;

class Request
{
    public function method(): string
    {
        return strtoupper(
            $_SERVER['REQUEST_METHOD'] ?? 'GET'
        );
    }

    public function uri(): string
    {
        return parse_url(
            $_SERVER['REQUEST_URI'] ?? '/',
            PHP_URL_PATH
        );
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $_POST[$key] ?? $_GET[$key] ?? $default;
    }

    public function all(): array
    {
        return array_merge($_GET, $_POST);
    }

    public function header(string $name, mixed $default = null): mixed
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (array_key_exists($key, $_SERVER)) {
            return $_SERVER[$key];
        }
        if (strtolower($name) === 'content-type') {
            return $_SERVER['CONTENT_TYPE'] ?? $default;
        }
        return $default;
    }

    public function expectsJson(): bool
    {
        $accept = (string) $this->header('Accept', '');
        if (str_contains($accept, 'application/json')) {
            return true;
        }
        $xrw = (string) $this->header('X-Requested-With', '');
        return strtolower($xrw) === 'xmlhttprequest';
    }
}