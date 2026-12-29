<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * Small curl HTTP client with a cookie jar, used by the 189 family drivers.
 * Mirrors the parts of resty/Go's http.Client behaviour the Go drivers rely on:
 * redirect following (with final URL inspection), Set-Cookie persistence,
 * form/multipart/raw bodies, file uploads with offsets and presigned PUTs.
 */
final class Cloud189Http
{
    public const BASE_UA = 'Mozilla/5.0 (Macintosh; Apple macOS 26_1_0) AppleWebKit/537.36 (KHTML, like Gecko) Safari/537.36 Chrome/142.0.0.0 OpenList/425.6.30';

    /** @var array<int,array{name:string,value:string,domain:string,path:string,hostOnly:bool}> */
    private array $cookies = [];

    public function clearCookies(): void
    {
        $this->cookies = [];
    }

    public function setCookie(string $name, string $value, string $domain = '', string $path = '/', bool $hostOnly = false): void
    {
        $this->storeCookie($name, $value, $domain, $path, $hostOnly);
    }

    /** @return array<int,array{name:string,value:string,domain:string,path:string,hostOnly:bool}> */
    public function cookies(): array
    {
        return $this->cookies;
    }

    private function storeCookie(string $name, string $value, string $domain, string $path, bool $hostOnly): void
    {
        $domain = strtolower(ltrim($domain, '.'));
        foreach ($this->cookies as $i => $c) {
            if ($c['name'] === $name && strtolower($c['domain']) === $domain && $c['path'] === $path) {
                $this->cookies[$i]['value'] = $value;
                $this->cookies[$i]['hostOnly'] = $hostOnly;
                return;
            }
        }
        $this->cookies[] = [
            'name' => $name,
            'value' => $value,
            'domain' => $domain,
            'path' => $path === '' ? '/' : $path,
            'hostOnly' => $hostOnly,
        ];
    }

    private function absorbSetCookie(string $line, string $host): void
    {
        $parts = explode(';', $line);
        $first = trim((string) array_shift($parts));
        $pos = strpos($first, '=');
        if ($pos === false) {
            return;
        }
        $name = trim(substr($first, 0, $pos));
        $value = trim(substr($first, $pos + 1));
        if ($name === '') {
            return;
        }
        $domain = $host;
        $path = '/';
        $hostOnly = true;
        foreach ($parts as $attr) {
            $attr = trim($attr);
            if ($attr === '') {
                continue;
            }
            $eq = strpos($attr, '=');
            if ($eq === false) {
                continue;
            }
            $k = strtolower(trim(substr($attr, 0, $eq)));
            $v = trim(substr($attr, $eq + 1));
            if ($k === 'domain' && $v !== '') {
                $domain = strtolower(ltrim($v, '.'));
                $hostOnly = false;
            } elseif ($k === 'path' && $v !== '') {
                $path = $v;
            }
        }
        $this->storeCookie($name, $value, $domain, $path, $hostOnly);
    }

    private function cookieHeaderFor(string $host): string
    {
        $host = strtolower($host);
        $pairs = [];
        foreach ($this->cookies as $c) {
            $d = strtolower($c['domain']);
            if ($c['hostOnly']) {
                if ($host !== $d) {
                    continue;
                }
            } elseif ($host !== $d && !str_ends_with($host, '.' . $d)) {
                continue;
            }
            $pairs[] = $c['name'] . '=' . $c['value'];
        }
        return implode('; ', $pairs);
    }

    /**
     * @param array<string,mixed> $opts
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,finalUrl:string,setCookies:array<int,array{name:string,value:string}>,error:string}
     */
    public function request(string $method, string $url, array $opts = []): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('curl PHP extension is required');
        }
        $method = strtoupper($method);
        if (!empty($opts['query']) && is_array($opts['query'])) {
            $q = $opts['query'];
            ksort($q);
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($q, '', '&');
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        $headerLines = [];
        $headers = $opts['headers'] ?? [];
        $hasUA = false;
        $hasCookie = false;
        $hasContentType = false;
        foreach ($headers as $k => $v) {
            if (is_int($k)) {
                $line = (string) $v;
                $lower = strtolower($line);
                if (str_starts_with($lower, 'user-agent:')) {
                    $hasUA = true;
                } elseif (str_starts_with($lower, 'cookie:')) {
                    $hasCookie = true;
                } elseif (str_starts_with($lower, 'content-type:')) {
                    $hasContentType = true;
                }
                $headerLines[] = $line;
            } elseif ($v !== null) {
                $lower = strtolower((string) $k);
                if ($lower === 'user-agent') {
                    $hasUA = true;
                } elseif ($lower === 'cookie') {
                    $hasCookie = true;
                } elseif ($lower === 'content-type') {
                    $hasContentType = true;
                }
                $headerLines[] = $k . ': ' . $v;
            }
        }
        if (!$hasUA) {
            $headerLines[] = 'User-Agent: ' . (string) ($opts['user_agent'] ?? self::BASE_UA);
        }
        if (!$hasCookie && ($opts['cookies'] ?? true) !== false && $this->cookies !== []) {
            $cookieLine = $this->cookieHeaderFor($host);
            if ($cookieLine !== '') {
                $headerLines[] = 'Cookie: ' . $cookieLine;
            }
        }

        $respHeaders = [];
        $parsedCookies = [];
        $currentHost = $host;
        $self = $this;
        $ch = curl_init($url);
        $curlOpts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => (bool) ($opts['follow'] ?? true),
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => (int) ($opts['connect_timeout'] ?? 15),
            CURLOPT_TIMEOUT => (int) ($opts['timeout'] ?? 30),
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders, &$parsedCookies, &$currentHost, $self): int {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    return strlen($line);
                }
                if (preg_match('#^HTTP/\S+\s+\d{3}#', $trimmed)) {
                    $respHeaders = [];
                    return strlen($line);
                }
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($line, 0, $pos)));
                    $val = trim(substr($line, $pos + 1));
                    if ($name === 'set-cookie') {
                        $self->absorbSetCookie($val, $currentHost);
                        $first = trim(explode(';', $val, 2)[0]);
                        $eq = strpos($first, '=');
                        if ($eq !== false) {
                            $parsedCookies[] = [
                                'name' => trim(substr($first, 0, $eq)),
                                'value' => trim(substr($first, $eq + 1)),
                            ];
                        }
                    } elseif ($name === 'location' && !str_starts_with($val, '/')) {
                        $locHost = parse_url($val, PHP_URL_HOST);
                        if (is_string($locHost) && $locHost !== '') {
                            $currentHost = strtolower($locHost);
                        }
                    }
                    $respHeaders[$name] = isset($respHeaders[$name]) && $name !== 'set-cookie'
                        ? $respHeaders[$name] . ', ' . $val
                        : $val;
                }
                return strlen($line);
            },
        ];

        if (($opts['verify'] ?? true) === false) {
            $curlOpts[CURLOPT_SSL_VERIFYPEER] = false;
            $curlOpts[CURLOPT_SSL_VERIFYHOST] = 0;
        }

        $fhIn = null;
        $sinkFh = null;
        if (isset($opts['sink'])) {
            $sinkFh = @fopen((string) $opts['sink'], 'wb');
            if ($sinkFh === false) {
                curl_close($ch);
                throw new \RuntimeException('failed to open sink file: ' . $opts['sink']);
            }
            $curlOpts[CURLOPT_RETURNTRANSFER] = false;
            $curlOpts[CURLOPT_FILE] = $sinkFh;
        }

        if (isset($opts['upload_file'])) {
            $fhIn = @fopen((string) $opts['upload_file'], 'rb');
            if ($fhIn === false) {
                if ($sinkFh !== null) {
                    fclose($sinkFh);
                }
                curl_close($ch);
                throw new \RuntimeException('failed to open upload file');
            }
            $offset = (int) ($opts['offset'] ?? 0);
            if ($offset > 0) {
                fseek($fhIn, $offset);
            }
            $length = $opts['length'] ?? null;
            if ($length === null) {
                $length = max(0, (int) filesize((string) $opts['upload_file']) - $offset);
            }
            $curlOpts[CURLOPT_UPLOAD] = true;
            $curlOpts[CURLOPT_CUSTOMREQUEST] = $method;
            $curlOpts[CURLOPT_INFILE] = $fhIn;
            $curlOpts[CURLOPT_INFILESIZE] = (int) $length;
            $curlOpts[CURLOPT_TIMEOUT] = (int) ($opts['timeout'] ?? 0);
            if (!isset($opts['headers']) || !self::hasHeader($headerLines, 'expect')) {
                $headerLines[] = 'Expect:';
                $curlOpts[CURLOPT_HTTPHEADER] = $headerLines;
            }
        } elseif (isset($opts['multipart'])) {
            $curlOpts[CURLOPT_POSTFIELDS] = $opts['multipart'];
        } elseif (isset($opts['json'])) {
            $raw = (string) json_encode($opts['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!$hasContentType) {
                $headerLines[] = 'Content-Type: application/json';
                $curlOpts[CURLOPT_HTTPHEADER] = $headerLines;
            }
            $curlOpts[CURLOPT_POSTFIELDS] = $raw;
        } elseif (isset($opts['form']) && is_array($opts['form'])) {
            if (!$hasContentType) {
                $headerLines[] = 'Content-Type: application/x-www-form-urlencoded';
                $curlOpts[CURLOPT_HTTPHEADER] = $headerLines;
            }
            $curlOpts[CURLOPT_POSTFIELDS] = http_build_query($opts['form'], '', '&');
        } elseif (array_key_exists('body', $opts) && $opts['body'] !== null) {
            $curlOpts[CURLOPT_POSTFIELDS] = is_string($opts['body']) ? $opts['body'] : (string) $opts['body'];
            $curlOpts[CURLOPT_TIMEOUT] = (int) ($opts['timeout'] ?? 0);
        } elseif (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $curlOpts[CURLOPT_POSTFIELDS] = '';
        }

        curl_setopt_array($ch, $curlOpts);
        $result = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $finalUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);
        if ($fhIn !== null && is_resource($fhIn)) {
            fclose($fhIn);
        }
        if ($sinkFh !== null && is_resource($sinkFh)) {
            fclose($sinkFh);
        }
        if ($result === false) {
            throw new \RuntimeException('request failed: ' . $error);
        }

        $body = $sinkFh !== null ? '' : (string) $result;
        $json = null;
        if ($body !== '') {
            $trim = ltrim($body);
            if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
                $json = json_decode($body, true);
            }
        }
        return [
            'status' => $status,
            'headers' => $respHeaders,
            'body' => $body,
            'json' => $json,
            'finalUrl' => $finalUrl,
            'setCookies' => $parsedCookies,
            'error' => '',
        ];
    }

    /** @param array<int,string> $lines */
    private static function hasHeader(array $lines, string $lowerName): bool
    {
        foreach ($lines as $l) {
            if (str_starts_with(strtolower($l), $lowerName . ':')) {
                return true;
            }
        }
        return false;
    }
}
