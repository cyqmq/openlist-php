<?php

declare(strict_types=1);

namespace OpenList\Http;

use OpenList\Support\Path;

final class Request
{
    public string $method;
    /** Decoded request path without base path, always starts with "/". */
    public string $path;
    /** Raw (still percent-encoded) request path without base path. */
    public string $rawPath;
    /** @var array<string,mixed> */
    public array $query;
    /** @var array<string,string> */
    public array $headers;
    /** Raw body; only loaded on demand so large uploads are never buffered twice. */
    private ?string $body = null;
    /** @var array<string,mixed>|null */
    private ?array $parsedBody = null;
    /** @var array<string,mixed>|null */
    private ?array $formBody = null;
    private string $basePath;
    public string $remoteAddr;

    public static function fromGlobals(string $basePath = ''): self
    {
        $r = new self();
        $r->method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $rawPath = parse_url($uri, PHP_URL_PATH);
        $rawPath = is_string($rawPath) ? $rawPath : '/';
        $r->basePath = rtrim($basePath, '/');
        $r->rawPath = self::stripPrefix($rawPath, $r->basePath);
        $r->path = rawurldecode($r->rawPath);
        if ($r->path === '' || $r->path[0] !== '/') {
            $r->path = '/' . $r->path;
        }
        $r->query = $_GET;
        $r->headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $r->headers[$name] = (string) $value;
            }
        }
        // getallheaders() gives the original header names on most SAPIs
        if (function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                $r->headers[strtolower((string) $name)] = (string) $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $r->headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        if (isset($_SERVER['CONTENT_LENGTH'])) {
            $r->headers['content-length'] = (string) $_SERVER['CONTENT_LENGTH'];
        }
        $r->body = null;
        $r->remoteAddr = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        return $r;
    }

    /** Lazily read php://input as a string (for JSON / urlencoded / small API bodies). */
    public function rawBody(): string
    {
        if ($this->body === null) {
            $this->body = (string) file_get_contents('php://input');
        }
        return $this->body;
    }

    public function setRawBody(string $body): void
    {
        $this->body = $body;
        $this->parsedBody = null;
        $this->formBody = null;
    }

    private static function stripPrefix(string $path, string $basePath): string
    {
        if ($basePath === '') {
            return $path;
        }
        if ($path === $basePath) {
            return '/';
        }
        if (str_starts_with($path, $basePath . '/')) {
            return substr($path, strlen($basePath));
        }
        return $path;
    }

    /** Parse a JSON request body. */
    public function json(): array
    {
        if ($this->parsedBody === null) {
            $data = json_decode($this->rawBody(), true);
            $this->parsedBody = is_array($data) ? $data : [];
        }
        return $this->parsedBody;
    }

    /** Parse multipart/form-data or urlencoded body (only when the content type matches). */
    public function form(): array
    {
        if ($this->formBody === null) {
            $this->formBody = [];
            if ($this->isForm()) {
                foreach ($_POST as $k => $v) {
                    $this->formBody[(string) $k] = $v;
                }
            }
        }
        return $this->formBody;
    }

    public function isJson(): bool
    {
        return str_contains(strtolower($this->header('content-type')), 'json');
    }

    public function isForm(): bool
    {
        $ct = strtolower($this->header('content-type'));
        return str_contains($ct, 'application/x-www-form-urlencoded') || str_contains($ct, 'multipart/form-data');
    }

    /** Parameter lookup across JSON body, form body and query string (body wins). */
    public function param(string $name, mixed $default = null): mixed
    {
        if ($this->isJson()) {
            $body = $this->json();
            if (array_key_exists($name, $body)) {
                return $body[$name];
            }
        } elseif ($this->isForm()) {
            $form = $this->form();
            if (array_key_exists($name, $form)) {
                return $form[$name];
            }
        }
        if (array_key_exists($name, $this->query)) {
            return $this->query[$name];
        }
        return $default;
    }

    public function str(string $name, string $default = ''): string
    {
        $v = $this->param($name, $default);
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        return $default;
    }

    public function int(string $name, int $default = 0): int
    {
        $v = $this->param($name, $default);
        if (is_numeric($v)) {
            return (int) $v;
        }
        return $default;
    }

    public function bool(string $name, bool $default = false): bool
    {
        $v = $this->param($name, $default);
        if (is_bool($v)) {
            return $v;
        }
        if (is_string($v)) {
            return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
        }
        return (bool) $v;
    }

    /** @return array<int,string> */
    public function strList(string $name): array
    {
        $v = $this->param($name, []);
        if (!is_array($v)) {
            return [];
        }
        return array_values(array_map(static fn ($x) => is_string($x) ? $x : (string) $x, $v));
    }

    public function header(string $name, string $default = ''): string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function bearerToken(): string
    {
        return trim($this->header('authorization'));
    }

    public function cookie(string $name, string $default = ''): string
    {
        $v = $_COOKIE[$name] ?? $default;
        return is_string($v) ? $v : $default;
    }

    /** @return array<string,string> */
    public function cookies(): array
    {
        $out = [];
        foreach ($_COOKIE as $k => $v) {
            if (is_string($v)) {
                $out[(string) $k] = $v;
            }
        }
        return $out;
    }

    /** Client IP, preferring proxy headers when present (same as Gin's ClientIP for common setups). */
    public function clientIp(): string
    {
        $xff = $this->header('x-forwarded-for');
        if ($xff !== '') {
            $first = trim(explode(',', $xff)[0]);
            if ($first !== '' && filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }
        $real = $this->header('x-real-ip');
        if ($real !== '' && filter_var($real, FILTER_VALIDATE_IP)) {
            return $real;
        }
        return $this->remoteAddr;
    }

    public function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower($this->header('x-forwarded-proto')) === 'https';
    }

    /** The externally reachable base URL (no trailing slash), honouring site_url & proxy headers. */
    public function apiUrl(string $siteUrl = ''): string
    {
        if (preg_match('#^https?://#i', $siteUrl)) {
            return rtrim($siteUrl, '/');
        }
        $proto = $this->isHttps() ? 'https' : 'http';
        $host = $this->header('x-forwarded-host');
        if ($host === '') {
            $host = $this->header('host');
        }
        if ($host === '') {
            $host = 'localhost';
        }
        $prefix = trim($siteUrl, '/');
        return rtrim($proto . '://' . $host . ($prefix !== '' ? '/' . $prefix : ''), '/');
    }

    /** Base path derived from config site_url (may be empty). */
    public static function basePathFromSiteUrl(string $siteUrl): string
    {
        if (!preg_match('#^https?://#i', $siteUrl)) {
            return rtrim($siteUrl, '/');
        }
        $p = parse_url($siteUrl, PHP_URL_PATH);
        return is_string($p) ? rtrim($p, '/') : '';
    }

    /** Normalized virtual path for a request path like "/d/foo/bar" -> "/foo/bar". */
    public static function virtualPathFrom(string $path): string
    {
        return Path::fixAndClean($path);
    }
}
