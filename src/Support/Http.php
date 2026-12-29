<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * Small curl wrapper shared by HTTP based drivers.
 *
 * Keeps the whole response (status, lower-cased headers, body, decoded JSON)
 * so ports of Go resty based drivers can mirror upstream error handling.
 */
final class Http
{
    /**
     * @param mixed $body null|string|array|\CURLFile  array => JSON body (or form/multipart with options['form'])
     * @param array<string|int,mixed> $headers assoc or raw header lines
     * @param array<string,mixed> $options timeout, connect_timeout, follow, max_redirects, form, sink,
     *                                      upload_file, in_filesize, json, query, user_agent, verify
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string}
     */
    public static function request(string $method, string $url, mixed $body = null, array $headers = [], array $options = []): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('curl extension is required');
        }
        $method = strtoupper($method);
        if (!empty($options['query']) && is_array($options['query'])) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($options['query']);
        }
        $ch = curl_init($url);
        $respHeaders = [];
        $headerLines = [];
        foreach ($headers as $k => $v) {
            if (is_int($k)) {
                $headerLines[] = (string) $v;
            } elseif ($v !== null) {
                $headerLines[] = $k . ': ' . $v;
            }
        }
        $timeout = (int) ($options['timeout'] ?? 30);
        $connectTimeout = (int) ($options['connect_timeout'] ?? min(15, max(1, $timeout)));
        $follow = $options['follow'] ?? true;
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => (bool) $follow,
            CURLOPT_MAXREDIRS => (int) ($options['max_redirects'] ?? 10),
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($line, 0, $pos)));
                    $val = trim(substr($line, $pos + 1));
                    $respHeaders[$name] = isset($respHeaders[$name]) && $name !== 'set-cookie' ? $respHeaders[$name] . ', ' . $val : (isset($respHeaders[$name]) ? $respHeaders[$name] . "\n" . $val : $val);
                } elseif (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    $respHeaders = [];
                }
                return strlen($line);
            },
        ];
        if (isset($options['user_agent']) || !isset($headers['User-Agent'])) {
            $opts[CURLOPT_USERAGENT] = (string) ($options['user_agent'] ?? 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36 OpenList/4.2.10');
        }
        if (array_key_exists('verify', $options) && $options['verify'] === false) {
            $opts[CURLOPT_SSL_VERIFYPEER] = false;
            $opts[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        $sink = $options['sink'] ?? null;
        if ($sink !== null) {
            $fh = @fopen((string) $sink, 'wb');
            if ($fh === false) {
                throw new \RuntimeException('failed to open sink file: ' . $sink);
            }
            $opts[CURLOPT_RETURNTRANSFER] = false;
            $opts[CURLOPT_FILE] = $fh;
        }
        $uploadFile = $options['upload_file'] ?? null;
        if ($uploadFile !== null) {
            $fhIn = @fopen((string) $uploadFile, 'rb');
            if ($fhIn === false) {
                throw new \RuntimeException('failed to open upload file: ' . $uploadFile);
            }
            $opts[CURLOPT_UPLOAD] = true;
            $opts[CURLOPT_INFILE] = $fhIn;
            $opts[CURLOPT_INFILESIZE] = (int) ($options['in_filesize'] ?? filesize((string) $uploadFile));
            $opts[CURLOPT_TIMEOUT] = (int) ($options['timeout'] ?? 0);
        } elseif ($body !== null) {
            if (is_array($body)) {
                if (!empty($options['form'])) {
                    $opts[CURLOPT_POSTFIELDS] = $body;
                } elseif (!empty($options['form_urlencoded']) || (($options['json'] ?? true) === false)) {
                    $opts[CURLOPT_POSTFIELDS] = http_build_query($body);
                    if (!isset($headers['Content-Type']) && !self::hasHeaderLine($headerLines, 'content-type')) {
                        $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/x-www-form-urlencoded';
                    }
                } else {
                    $opts[CURLOPT_POSTFIELDS] = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if (!isset($headers['Content-Type']) && !self::hasHeaderLine($headerLines, 'content-type')) {
                        $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
                    }
                }
            } else {
                $opts[CURLOPT_POSTFIELDS] = (string) $body;
            }
        } elseif (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            // Explicit empty body for methods that usually carry one.
            $opts[CURLOPT_POSTFIELDS] = '';
        }
        if ($method === 'HEAD') {
            $opts[CURLOPT_NOBODY] = true;
            $opts[CURLOPT_CUSTOMREQUEST] = 'HEAD';
        }
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (isset($fhIn) && is_resource($fhIn)) {
            fclose($fhIn);
        }
        if (isset($fh) && is_resource($fh)) {
            fclose($fh);
        }
        if ($res === false) {
            throw new \RuntimeException('request failed: ' . $err);
        }
        $text = $sink !== null ? '' : (string) $res;
        $decoded = null;
        if ($text !== '' && (($options['json'] ?? true) !== false) && $sink === null) {
            $trim = ltrim($text);
            if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
                $decoded = json_decode($text, true);
            }
        }
        return ['status' => $status, 'headers' => $respHeaders, 'body' => $text, 'json' => $decoded, 'error' => ''];
    }

    /** @param array<int,string> $lines */
    private static function hasHeaderLine(array $lines, string $lowerName): bool
    {
        foreach ($lines as $l) {
            if (str_starts_with(strtolower($l), $lowerName . ':')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Request expecting a JSON object/array response; throws on transport/HTTP/JSON errors.
     *
     * @return array<mixed>
     */
    public static function json(string $method, string $url, mixed $body = null, array $headers = [], array $options = []): array
    {
        $res = self::request($method, $url, $body, $headers, $options);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('request failed, status: ' . $res['status'] . ', body: ' . mb_substr($res['body'], 0, 500));
        }
        if (!is_array($res['json'])) {
            throw new \RuntimeException('request failed: invalid json response: ' . mb_substr($res['body'], 0, 300));
        }
        return $res['json'];
    }

    /** Download a URL to a local file (follows redirects). Returns bytes written. */
    public static function download(string $url, string $dest, array $headers = [], array $options = []): int
    {
        self::request('GET', $url, null, $headers, array_merge(['sink' => $dest, 'timeout' => 0], $options));
        return (int) @filesize($dest);
    }
}
