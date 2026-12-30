<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Driver\DriverRegistry;
use OpenList\Fs\Fs;
use OpenList\Fs\Policy;
use OpenList\Fs\SharingService;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\Path;

/**
 * Port of server/handles/down.go + sharing downloads (/d, /p, /sd).
 */
final class DownController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    // ------------------------------------------------------------------
    // /d/{path} and /p/{path}
    // ------------------------------------------------------------------

    public function download(Request $request, string $mode, string $rawPath): Response
    {
        $path = Path::fixAndClean($rawPath);
        $meta = $this->app->fs->nearestMeta($path);
        $this->app->meta = $meta;

        if ($this->needSign($meta, $path)) {
            $sign = rtrim((string) ($request->query['sign'] ?? ''), '/');
            try {
                $this->app->sign->verify($path, $sign);
            } catch (\Throwable $e) {
                return Response::htmlError($e->getMessage(), 401);
            }
        }
        try {
            [, , $storage] = $this->app->fs->resolve($path);
        } catch (\Throwable $e) {
            return Response::htmlError('failed get storage: ' . $e->getMessage(), 500);
        }
        $filename = Path::base($path);
        try {
            $obj = $this->app->fs->rawGet($path);
        } catch (\Throwable $e) {
            return Response::htmlError($e->getMessage(), 500);
        }
        if ($obj->isDir) {
            return Response::htmlError('not a file', 500);
        }
        $link = null;
        try {
            [$link] = $this->app->fs->rawLink($path, [
                'type' => (string) ($request->query['type'] ?? ''),
                'ip' => $request->clientIp(),
                'user_agent' => $request->header('user-agent'),
                'header' => $request->headers,
            ]);
        } catch (\Throwable $e) {
            return Response::htmlError($e->getMessage(), 500);
        }
        $kind = (string) ($link['kind'] ?? '');
        $hasHeaders = !empty($link['headers']);
        $url = (string) ($link['url'] ?? '');
        $needsProxy = $this->shouldProxy($storage, $filename) || $kind === 'local' || ($kind === 'remote' && ($hasHeaders || $url === ''));
        if ($mode === 'd') {
            if ($needsProxy) {
                return $this->serveLink($request, $link, $filename, !empty($storage['proxy_range']));
            }
            return $this->redirectToLink($request, $url);
        }
        // mode "p"
        if (isset($request->query['force']) || $this->canProxy($storage, $filename) || $kind === 'local' || ($kind === 'remote' && ($hasHeaders || $url === ''))) {
            return $this->serveLink($request, $link, $filename, !empty($storage['proxy_range']));
        }
        return Response::htmlError('proxy not allowed', 403);
    }

    private function needSign(?array $meta, string $path): bool
    {
        if ($this->app->settings->getBool('sign_all')) {
            return true;
        }
        if (Policy::isStorageSignEnabled($this->app->fs, $path)) {
            return true;
        }
        if ($meta === null || (string) $meta['password'] === '') {
            return false;
        }
        if (empty($meta['p_sub']) && !Fs::metaCoversPath((string) $meta['path'], $path, false)) {
            return false;
        }
        return true;
    }

    private function driverConfig(array $storage): array
    {
        $map = DriverRegistry::infoMap();
        return $map[$storage['driver']]['config'] ?? [];
    }

    private function shouldProxy(array $storage, string $filename): bool
    {
        $cfg = $this->driverConfig($storage);
        if (!empty($cfg['only_proxy']) || !empty($cfg['no_link_url']) || !empty($storage['web_proxy'])) {
            return true;
        }
        $ext = Path::ext($filename);
        return in_array($ext, $this->app->settings->csv('proxy_types'), true);
    }

    private function canProxy(array $storage, string $filename): bool
    {
        if ($this->shouldProxy($storage, $filename)) {
            return true;
        }
        if ((string) ($storage['webdav_policy'] ?? '') === 'use_proxy_url') {
            return true;
        }
        $ext = Path::ext($filename);
        if (in_array($ext, $this->app->settings->csv('proxy_types'), true)) {
            return true;
        }
        return in_array($ext, $this->app->settings->csv('text_types'), true);
    }

    private function redirectToLink(Request $request, string $url): Response
    {
        if ($url === '') {
            return Response::htmlError('empty link url', 500);
        }
        if ($this->app->settings->getBool('forward_direct_link_params')) {
            $url = $this->mergeQuery($url, $request->query, array_filter(explode(',', $this->app->settings->get('ignore_direct_link_params'))));
        }
        return Response::redirect($url)->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'max-age=0, no-cache, no-store, must-revalidate');
    }

    /** @param array<string,mixed> $query @param array<int,string> $exclude */
    private function mergeQuery(string $url, array $query, array $exclude): string
    {
        $exclude = array_map('trim', $exclude);
        foreach ($exclude as $k) {
            unset($query[$k]);
        }
        if ($query === []) {
            return $url;
        }
        $fragment = '';
        if (($pos = strpos($url, '#')) !== false) {
            $fragment = substr($url, $pos);
            $url = substr($url, 0, $pos);
        }
        $sep = str_contains($url, '?') ? '&' : '?';
        return $url . $sep . http_build_query($query) . $fragment;
    }

    private function proxy(Request $request, string $path, array $storage): Response
    {
        $args = [
            'type' => (string) ($request->query['type'] ?? ''),
            'ip' => $request->clientIp(),
            'user_agent' => $request->header('user-agent'),
            'header' => $request->headers,
        ];
        try {
            [$link, $obj] = $this->app->fs->rawLink($path, $args);
        } catch (\Throwable $e) {
            return Response::htmlError($e->getMessage(), 500);
        }
        return $this->serveLink($request, $link, Path::base($path), !empty($storage['proxy_range']));
    }

    /** @param array<string,mixed> $link */
    public function serveLink(Request $request, array $link, string $filename, bool $proxyRange = false): Response
    {
        $maxConn = (int) $this->app->config->get('max_connections', 0);
        $slot = \OpenList\Support\RateLimiter::acquire($maxConn, $this->app->config->dataDir);
        if ($slot === false) {
            return Response::htmlError('too many connections', 503);
        }
        if (is_resource($slot)) {
            register_shutdown_function(static function () use ($slot): void {
                \OpenList\Support\RateLimiter::release($slot);
            });
        }
        $kind = (string) ($link['kind'] ?? '');
        if ($kind === 'local' && isset($link['path']) && is_file((string) $link['path'])) {
            return $this->serveLocalFile((string) $link['path'], $filename, $request);
        }
        if ($kind === 'stream' && isset($link['stream']) && is_callable($link['stream'])) {
            return $this->serveStreamLink($request, $link, $filename);
        }
        $url = (string) ($link['url'] ?? '');
        if ($url === '') {
            return Response::htmlError('empty link', 500);
        }
        return $this->serveRemoteUrl($request, $url, (array) ($link['headers'] ?? []), $filename);
    }

    /**
     * Serve a driver-provided generated stream (e.g. Virtual/Chunk/Crypt drivers).
     * Link fields: kind=stream, size=int, stream=callable(int $start, int $length, callable $emit): void.
     *
     * @param array<string,mixed> $link
     */
    private function serveStreamLink(Request $request, array $link, string $filename): Response
    {
        $size = max(0, (int) ($link['size'] ?? 0));
        $start = 0;
        $end = $size - 1;
        $status = 200;
        $rangeHeader = trim($request->header('range'));
        if ($rangeHeader !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $rangeHeader, $m) && ($m[1] !== '' || $m[2] !== '')) {
            if ($m[1] === '') {
                $start = max(0, $size - (int) $m[2]);
            } else {
                $start = (int) $m[1];
                $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
            }
            if ($start > $end || $start >= $size || $start < 0) {
                return Response::htmlError('range not satisfiable', 416)->withHeader('Content-Range', 'bytes */' . $size);
            }
            $status = 206;
        }
        $length = $size === 0 ? 0 : ($end - $start + 1);
        $resp = new Response();
        $resp->status = $status;
        $resp->headers['Content-Type'] = (string) ($link['contentType'] ?? StaticController::mimeType($filename));
        $resp->headers['Accept-Ranges'] = 'bytes';
        $resp->headers['Content-Length'] = (string) $length;
        if ($status === 206) {
            $resp->headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $size;
        }
        if ($request->method === 'HEAD' || $length === 0) {
            return $resp;
        }
        $callback = $link['stream'];
        $rate = (int) $this->app->settings->get('stream_max_client_download_speed', '-1');
        $resp->stream = static function () use ($callback, $start, $length, $rate): void {
            $callback($start, $length, static function (string $chunk) use ($rate): void {
                if ($chunk === '') {
                    return;
                }
                echo $chunk;
                \OpenList\Support\RateLimiter::throttle(strlen($chunk), $rate);
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                @flush();
            });
        };
        return $resp;
    }

    private function serveLocalFile(string $file, string $filename, Request $request): Response
    {
        $size = (int) filesize($file);
        $start = 0;
        $end = $size - 1;
        $status = 200;
        $rangeHeader = trim($request->header('range'));
        if ($rangeHeader !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $rangeHeader, $m) && ($m[1] !== '' || $m[2] !== '')) {
            if ($m[1] === '') {
                // suffix range
                $suffix = (int) $m[2];
                $start = max(0, $size - $suffix);
                $end = $size - 1;
            } else {
                $start = (int) $m[1];
                $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
            }
            if ($start > $end || $start >= $size || $start < 0) {
                return Response::htmlError('range not satisfiable', 416)->withHeader('Content-Range', 'bytes */' . $size);
            }
            $status = 206;
        }
        if ($size === 0) {
            $start = 0;
            $end = -1;
        }
        $length = $end - $start + 1;
        $resp = new Response();
        $resp->status = $status;
        $resp->headers['Content-Type'] = StaticController::mimeType($filename);
        $resp->headers['Accept-Ranges'] = 'bytes';
        $resp->headers['Content-Length'] = (string) max(0, $length);
        if ($status === 206) {
            $resp->headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $size;
        }
        if ($request->method === 'HEAD') {
            return $resp;
        }
        $rate = (int) $this->app->settings->get('stream_max_client_download_speed', '-1');
        $resp->stream = static function () use ($file, $start, $length, $rate): void {
            $fh = fopen($file, 'rb');
            if ($fh === false) {
                return;
            }
            fseek($fh, $start);
            $remaining = $length;
            while ($remaining > 0 && !feof($fh)) {
                $chunk = fread($fh, (int) min(65536, $remaining));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                \OpenList\Support\RateLimiter::throttle(strlen($chunk), $rate);
                $remaining -= strlen($chunk);
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                @flush();
                if (connection_aborted()) {
                    break;
                }
            }
            fclose($fh);
        };
        return $resp;
    }

    /** @param array<string,string> $upHeaders */
    private function serveRemoteUrl(Request $request, string $url, array $upHeaders, string $filename): Response
    {
        $resp = new Response();
        $resp->headers['Content-Type'] = StaticController::mimeType($filename);
        $resp->headers['Accept-Ranges'] = 'bytes';
        $requestRange = $request->header('range');
        $isHead = $request->method === 'HEAD';
        $rate = (int) $this->app->settings->get('stream_max_client_download_speed', '-1');
        $resp->stream = static function () use ($url, $upHeaders, $requestRange, $isHead, $rate): void {
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                $reqHeaders = [];
                foreach ($upHeaders as $k => $v) {
                    $reqHeaders[] = $k . ': ' . $v;
                }
                if ($requestRange !== '') {
                    $reqHeaders[] = 'Range: ' . $requestRange;
                }
                $reqHeaders[] = 'Expect:';
                $respHeaders = [];
                $status = 200;
                $headerSent = false;
                curl_setopt_array($ch, [
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_CONNECTTIMEOUT => 15,
                    CURLOPT_TIMEOUT => 0,
                    CURLOPT_HTTPHEADER => $reqHeaders,
                    CURLOPT_NOBODY => $isHead,
                    CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders, &$status, &$headerSent): int {
                        $len = strlen($line);
                        $trim = trim($line);
                        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $trim, $m)) {
                            $respHeaders = [];
                            $status = (int) $m[1];
                            return $len;
                        }
                        if ($trim === '') {
                            if (!$headerSent && !headers_sent()) {
                                http_response_code($status);
                                foreach ($respHeaders as $k => $v) {
                                    if (in_array($k, ['content-type', 'content-length', 'content-range', 'accept-ranges', 'etag', 'last-modified', 'content-disposition'], true)) {
                                        header($k . ': ' . $v);
                                    }
                                }
                            }
                            $headerSent = true;
                            return $len;
                        }
                        $pos = strpos($line, ':');
                        if ($pos !== false) {
                            $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                        }
                        return $len;
                    },
                    CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use ($rate): int {
                        echo $data;
                        \OpenList\Support\RateLimiter::throttle(strlen($data), $rate);
                        if (ob_get_level() > 0) {
                            @ob_flush();
                        }
                        @flush();
                        return connection_aborted() ? 0 : strlen($data);
                    },
                ]);
                curl_exec($ch);
                curl_close($ch);
                return;
            }
            // No curl: fall back to a simple stream copy (no Range forwarding for upstream).
            $headers = '';
            foreach ($upHeaders as $k => $v) {
                $headers .= $k . ': ' . $v . "\r\n";
            }
            if ($requestRange !== '') {
                $headers .= 'Range: ' . $requestRange . "\r\n";
            }
            $ctx = stream_context_create(['http' => ['header' => $headers, 'timeout' => 60, 'ignore_errors' => true]]);
            $in = @fopen($url, 'rb', false, $ctx);
            if ($in === false) {
                return;
            }
            if (!$isHead) {
                while (!feof($in)) {
                    $chunk = fread($in, 65536);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                    \OpenList\Support\RateLimiter::throttle(strlen($chunk), $rate);
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    @flush();
                    if (connection_aborted()) {
                        break;
                    }
                }
            }
            fclose($in);
        };
        return $resp;
    }

    // ------------------------------------------------------------------
    // /sd/{sid}[/{path}]
    // ------------------------------------------------------------------

    public function sharedDownload(Request $request, string $sid, string $rest): Response
    {
        $path = Path::fixAndClean('/' . $rest);
        $pwd = (string) ($request->query['pwd'] ?? '');
        $service = new SharingService($this->app->store, $this->app->fs, $this->app->config);
        try {
            $s = $service->access($sid, $pwd, $request->clientIp());
        } catch (ApiException $e) {
            return Response::htmlError($e->getMessage(), $e->apiCode === 403 ? 403 : 500);
        }
        if (count($s['files']) !== 1 && $path === '/') {
            return Response::htmlError('cannot get sharing root link', 500);
        }
        try {
            $unwrap = $service->unwrapPath($s, $path);
        } catch (\Throwable $e) {
            return Response::htmlError('failed get sharing unwrap path', 500);
        }
        try {
            [, , $storage] = $this->app->fs->resolve($unwrap);
        } catch (\Throwable $e) {
            return Response::htmlError('failed get sharing link', 500);
        }
        $forceProxy = $this->app->settings->getBool('share_force_proxy');
        if ($forceProxy || $this->shouldProxy($storage, Path::base($unwrap))) {
            try {
                [$link, $obj] = $this->app->fs->rawLink($unwrap, [
                'type' => (string) ($request->query['type'] ?? ''),
                'ip' => $request->clientIp(),
                'user_agent' => $request->header('user-agent'),
                'header' => $request->headers,
            ]);
            } catch (\Throwable $e) {
                return Response::htmlError('failed get sharing link', 500);
            }
            return $this->serveLink($request, $link, Path::base($unwrap), !empty($storage['proxy_range']));
        }
        try {
            [$link] = $this->app->fs->rawLink($unwrap, [
                'redirect' => true,
                'type' => (string) ($request->query['type'] ?? ''),
                'ip' => $request->clientIp(),
                'user_agent' => $request->header('user-agent'),
                'header' => $request->headers,
            ]);
        } catch (\Throwable $e) {
            return Response::htmlError('failed get sharing link', 500);
        }
        $url = (string) ($link['url'] ?? '');
        if ($url === '') {
            return Response::htmlError('failed get sharing link', 500);
        }
        return Response::redirect($url)->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'max-age=0, no-cache, no-store, must-revalidate');
    }
}
