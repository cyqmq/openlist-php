<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\App;

/**
 * Built-in HTTP offline download tool for the PHP port.
 *
 * The Go original delegates offline downloads to external tools (aria2,
 * qBittorrent, Transmission, cloud-native tools). This port provides a pure-PHP
 * "Simple HTTP" tool that downloads http(s) URLs to a temporary file in a
 * worker process and then stores the result through Fs::rawPut into the target
 * directory (any writable storage driver works).
 */
final class OfflineDownloadService
{
    public const TOOL = 'Simple HTTP';

    /** Native cloud offline-download tool names (must match the drivers' offlineTools()). */
    public const CLOUD_TOOLS = [
        '115 Cloud',
        '115 Open',
        '123Pan',
        '123 Open',
        'GuangYaPan',
        'PikPak',
        'Thunder',
        'ThunderX',
        'ThunderBrowser',
    ];

    public function __construct(?App $app = null)
    {
    }

    public static function isCloudTool(string $tool): bool
    {
        return in_array($tool, self::CLOUD_TOOLS, true);
    }

    /** @return array<int,string> */
    public static function tools(?App $app = null, ?string $path = null): array
    {
        $out = [self::TOOL];
        if ($app !== null) {
            if (trim($app->settings->get('aria2_uri', '')) !== '') {
                $out[] = 'aria2';
            }
            if (trim($app->settings->get('qbittorrent_url', '')) !== '') {
                $out[] = 'qBittorrent';
            }
            if (trim($app->settings->get('transmission_uri', '')) !== '') {
                $out[] = 'Transmission';
            }
        }
        $cloud = [];
        if ($app !== null) {
            $addFromDriver = static function (mixed $driver) use (&$cloud): void {
                if (!is_object($driver) || !method_exists($driver, 'offlineTools')) {
                    return;
                }
                try {
                    foreach ((array) $driver->offlineTools() as $name) {
                        $name = trim((string) $name);
                        if ($name !== '') {
                            $cloud[$name] = true;
                        }
                    }
                } catch (\Throwable) {
                }
            };
            $targetResolved = false;
            if ($path !== null && trim($path) !== '') {
                try {
                    [$driver] = $app->fs->resolve($path);
                    $addFromDriver($driver);
                    $targetResolved = true;
                } catch (\Throwable) {
                }
            }
            if (!$targetResolved) {
                try {
                    foreach ($app->fs->instances() as $inst) {
                        $addFromDriver($inst['driver'] ?? null);
                    }
                } catch (\Throwable) {
                }
            }
        }
        foreach (array_keys($cloud) as $name) {
            if (!in_array($name, $out, true)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    public static function normalizeTool(string $tool): string
    {
        $tool = trim($tool);
        if ($tool === '' || in_array(strtolower($tool), ['simple_http', 'simple-http', 'simple http', 'http', 'simple'], true)) {
            return self::TOOL;
        }
        $lower = strtolower($tool);
        if ($lower === 'aria2') {
            return 'aria2';
        }
        if (in_array($lower, ['qbittorrent', 'qbit'], true)) {
            return 'qBittorrent';
        }
        if ($lower === 'transmission') {
            return 'Transmission';
        }
        $cloudAliases = [
            '115 cloud' => '115 Cloud',
            '115cloud' => '115 Cloud',
            '115_cloud' => '115 Cloud',
            '115 open' => '115 Open',
            '115open' => '115 Open',
            '115_open' => '115 Open',
            '123pan' => '123Pan',
            '123 pan' => '123Pan',
            '123 open' => '123 Open',
            '123open' => '123 Open',
            '123_open' => '123 Open',
            'guangyapan' => 'GuangYaPan',
            'guang ya pan' => 'GuangYaPan',
            'guang_ya_pan' => 'GuangYaPan',
            'pikpak' => 'PikPak',
            'thunder' => 'Thunder',
            'thunderx' => 'ThunderX',
            'thunder x' => 'ThunderX',
            'thunder_x' => 'ThunderX',
            'thunderbrowser' => 'ThunderBrowser',
            'thunder browser' => 'ThunderBrowser',
            'thunder_browser' => 'ThunderBrowser',
        ];
        if (isset($cloudAliases[$lower])) {
            return $cloudAliases[$lower];
        }
        throw new \RuntimeException('tool not found: ' . $tool);
    }

    public static function filenameFromUrl(string $url): string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $name = rawurldecode(basename($path));
        $name = str_replace(['/', '\\', "\0"], '_', $name);
        $name = trim($name);
        if ($name === '' || $name === '.' || $name === '..') {
            $name = 'download_' . time();
        }
        return $name;
    }

    /**
     * Download a URL to a temp file and upload it into dstDir.
     *
     * @param array<string,mixed> $payload
     * @param callable(float,int):void|null $progress receives (percent, receivedBytes)
     */
    public function download(App $app, array $payload, ?callable $progress = null): void
    {
        $url = trim((string) ($payload['url'] ?? ''));
        $dstDir = \OpenList\Support\Path::fixAndClean((string) ($payload['dst_dir'] ?? '/'));
        if ($url === '') {
            throw new \RuntimeException('empty url');
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $tool = self::normalizeTool((string) ($payload['tool'] ?? self::TOOL));
        if (self::isCloudTool($tool)) {
            $this->downloadWithCloud($app, $tool, $url, $dstDir, $payload, $progress);
            return;
        }
        if ($tool !== self::TOOL) {
            $this->downloadWithExternal($app, $tool, $url, $dstDir, $payload, $progress);
            return;
        }
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \RuntimeException('only http/https URLs are supported by the Simple HTTP offline download tool');
        }
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The curl PHP extension is required for offline downloads');
        }
        try {
            $node = $app->fs->rawGet($dstDir);
            if (!$node->isDir) {
                throw new \RuntimeException('destination is not a directory: ' . $dstDir);
            }
        } catch (\Throwable $e) {
            if (str_contains(strtolower($e->getMessage()), 'not found')) {
                throw new \RuntimeException('destination directory does not exist: ' . $dstDir);
            }
            throw $e;
        }
        $name = self::filenameFromUrl($url);
        $tmp = tempnam($app->config->tempDir, 'olhttp_');
        if ($tmp === false) {
            throw new \RuntimeException('failed to create temp file');
        }
        $fh = @fopen($tmp, 'wb');
        if ($fh === false) {
            @unlink($tmp);
            throw new \RuntimeException('failed to open temp file');
        }
        $contentLength = 0;
        $received = 0;
        $lastReport = 0.0;
        $ch = curl_init($url);
        try {
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_TIMEOUT => 0,
                CURLOPT_USERAGENT => 'OpenList-PHP-OfflineDownload/1.0',
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$contentLength): int {
                    $pos = strpos($line, ':');
                    if ($pos !== false) {
                        $key = strtolower(trim(substr($line, 0, $pos)));
                        $val = trim(substr($line, $pos + 1));
                        if ($key === 'content-length' && is_numeric($val)) {
                            $contentLength = (int) $val;
                        }
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use ($fh, &$received, &$contentLength, $progress, &$lastReport): int {
                    $len = strlen($data);
                    if ($len === 0) {
                        return 0;
                    }
                    $written = fwrite($fh, $data);
                    if ($written === false) {
                        return 0;
                    }
                    $received += $written;
                    if ($progress !== null) {
                        $pct = $contentLength > 0 ? min(99.0, $received * 100.0 / $contentLength) : 0.0;
                        if ($pct - $lastReport >= 1.0 || ($contentLength > 0 && $received >= $contentLength)) {
                            $lastReport = $pct;
                            $progress($pct, $received);
                        }
                    }
                    return $written;
                },
            ]);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            if ($ok === false) {
                throw new \RuntimeException('download failed: ' . $err);
            }
            if ($status >= 400 || $status === 0) {
                throw new \RuntimeException('download failed, upstream status: ' . $status);
            }
        } finally {
            curl_close($ch);
            fclose($fh);
        }
        if ($progress !== null) {
            $progress(100.0, $received);
        }
        try {
            $app->fs->rawPut($dstDir, $name, $tmp, time());
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** @param array<string,mixed> $payload @param callable(float,int):void|null $progress */
    private function downloadWithCloud(App $app, string $tool, string $url, string $dstDir, array $payload, ?callable $progress): void
    {
        [$driver, $actualDir, $storage] = $app->fs->resolve($dstDir);
        $tools = method_exists($driver, 'offlineTools') ? (array) $driver->offlineTools() : [];
        if (!method_exists($driver, 'offlineDownload') || !in_array($tool, $tools, true)) {
            throw new \RuntimeException('unsupported storage driver for offline download, only ' . $tool . ' is supported');
        }
        try {
            $node = $app->fs->rawGet($dstDir);
            if (!$node->isDir) {
                throw new \RuntimeException('destination is not a directory: ' . $dstDir);
            }
        } catch (\RuntimeException $e) {
            $msg = strtolower($e->getMessage());
            if (str_contains($msg, 'not found') || str_contains($msg, 'not exist')) {
                throw new \RuntimeException('destination directory does not exist: ' . $dstDir);
            }
            throw $e;
        }
        $options = [
            'url' => $url,
            'dst_dir' => $dstDir,
            'delete_policy' => (string) ($payload['delete_policy'] ?? 'delete_on_upload_succeed'),
        ];
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name !== '') {
            $options['file_name'] = $name;
        }
        $callback = trim((string) ($payload['callback_url'] ?? ''));
        if ($callback === '') {
            $callback = trim($app->settings->get('pan123_open_offline_download_callback_url', ''));
        }
        if ($callback !== '') {
            $options['callback_url'] = $callback;
        }
        if (isset($payload['uris']) && is_array($payload['uris'])) {
            $options['uris'] = array_values($payload['uris']);
        }
        if ($progress !== null) {
            $progress(0.0, 0);
        }
        $result = $driver->offlineDownload($actualDir, $url, $options);
        if (!is_array($result)) {
            throw new \RuntimeException('failed to add offline download task: invalid driver response');
        }
        $taskId = trim((string) ($result['task_id'] ?? ''));
        if ($taskId === '') {
            throw new \RuntimeException('failed to add offline download task: empty task id');
        }
        if (!method_exists($driver, 'offlineDownloadStatus')) {
            if ($progress !== null) {
                $progress(100.0, 0);
            }
            return;
        }
        if ($progress !== null && is_numeric($result['percent'] ?? null)) {
            $progress(max(0.0, min(100.0, (float) $result['percent'])), 0);
        }
        $timeout = 1800;
        if (isset($payload['timeout']) && is_numeric($payload['timeout'])) {
            $timeout = (int) $payload['timeout'];
        } else {
            $configured = $app->settings->getInt('offline_download_timeout', 1800);
            if ($configured > 0) {
                $timeout = $configured;
            }
        }
        if ($timeout <= 0) {
            $timeout = 1800;
        }
        $intervalMs = 3000;
        if (isset($payload['poll_interval_ms']) && is_numeric($payload['poll_interval_ms'])) {
            $intervalMs = max(10, (int) $payload['poll_interval_ms']);
        }
        $startedAt = microtime(true);
        $errors = 0;
        $lastPct = -1.0;
        while (true) {
            try {
                $status = $driver->offlineDownloadStatus($taskId);
                $errors = 0;
            } catch (\Throwable $e) {
                $errors++;
                if ($errors > 5) {
                    throw new \RuntimeException('failed to get offline download status after retries: ' . $e->getMessage(), 0, $e);
                }
                usleep($intervalMs * 1000);
                continue;
            }
            if (!is_array($status)) {
                $status = [];
            }
            $pct = max(0.0, min(100.0, (float) ($status['percent'] ?? 0)));
            if ($progress !== null && ($pct !== $lastPct || !empty($status['done']) || !empty($status['failed']))) {
                $progress($pct, 0);
                $lastPct = $pct;
            }
            if (!empty($status['done'])) {
                if ($progress !== null) {
                    $progress(100.0, 0);
                }
                return;
            }
            $failed = !empty($status['failed']);
            if (!$failed && isset($status['status']) && is_string($status['status'])) {
                $upper = strtoupper($status['status']);
                if (in_array($upper, ['PHASE_TYPE_ERROR', 'PHASE_TYPE_FAILED', 'FAILED', 'ERROR', 'CANCELED', 'CANCELLED', 'DELETED'], true)) {
                    $failed = true;
                }
            }
            if ($failed) {
                $message = (string) ($status['message'] ?? (is_scalar($status['status'] ?? null) ? (string) $status['status'] : 'unknown error'));
                throw new \RuntimeException('offline download failed: ' . $message);
            }
            if (microtime(true) - $startedAt >= $timeout) {
                throw new \RuntimeException('offline download timeout after ' . $timeout . ' seconds');
            }
            usleep($intervalMs * 1000);
        }
    }

    private function localDirFor(App $app, string $virtualDir): string
    {
        try {
            [$driver, $actual, $storage] = $app->fs->resolve($virtualDir);
            if (($storage['driver'] ?? '') === 'Local') {
                $addition = json_decode((string) ($storage['addition'] ?? ''), true);
                $root = is_array($addition) ? (string) ($addition['root_folder_path'] ?? '') : '';
                if ($root !== '') {
                    $full = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $root), DIRECTORY_SEPARATOR)
                        . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($actual, '/'));
                    if (is_dir($full)) {
                        return $full;
                    }
                }
            }
        } catch (\Throwable) {
        }
        return $virtualDir;
    }

    /** @param array<string,mixed> $payload @param callable(float,int):void|null $progress */
    private function downloadWithExternal(App $app, string $tool, string $url, string $dstDir, array $payload, ?callable $progress): void
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The curl PHP extension is required for offline downloads');
        }
        $localDir = $this->localDirFor($app, $dstDir);
        if ($tool === 'aria2') {
            $rpc = trim($app->settings->get('aria2_uri', ''));
            if ($rpc === '') {
                throw new \RuntimeException('aria2 is not configured');
            }
            $secret = trim($app->settings->get('aria2_secret', ''));
            $params = [];
            if ($secret !== '') {
                $params[] = 'token:' . $secret;
            }
            $options = ['dir' => $localDir];
            $name = (string) ($payload['name'] ?? '');
            if ($name !== '') {
                $options['out'] = $name;
            }
            $params[] = [$url];
            $params[] = $options;
            $ch = curl_init($rpc);
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 'openlist', 'method' => 'aria2.addUri', 'params' => $params], JSON_UNESCAPED_SLASHES),
            ]);
            $out = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($out === false || $status >= 400) {
                throw new \RuntimeException('aria2 RPC failed: ' . ($err !== '' ? $err : ('HTTP ' . $status)));
            }
            $j = json_decode((string) $out, true);
            if (!is_array($j) || isset($j['error'])) {
                throw new \RuntimeException('aria2 RPC error: ' . (string) ($j['error']['message'] ?? $out));
            }
        } elseif ($tool === 'qBittorrent') {
            $raw = trim($app->settings->get('qbittorrent_url', ''));
            if ($raw === '') {
                throw new \RuntimeException('qBittorrent is not configured');
            }
            $u = parse_url($raw);
            if (!is_array($u) || empty($u['host'])) {
                throw new \RuntimeException('invalid qBittorrent url');
            }
            $scheme = (string) ($u['scheme'] ?? 'http');
            $base = $scheme . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
            $prefix = rtrim((string) ($u['path'] ?? ''), '/');
            if ($prefix !== '' && $prefix !== '/') {
                $base .= $prefix;
            }
            $user = isset($u['user']) ? rawurldecode((string) $u['user']) : '';
            $pass = isset($u['pass']) ? rawurldecode((string) $u['pass']) : '';
            $cookies = [];
            if ($user !== '' || $pass !== '') {
                $ch = curl_init($base . '/api/v2/auth/login');
                curl_setopt_array($ch, [
                    CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
                    CURLOPT_POSTFIELDS => http_build_query(['username' => $user, 'password' => $pass]),
                    CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$cookies): int {
                        if (stripos($line, 'Set-Cookie:') === 0) {
                            $cookies[] = trim(substr($line, 11));
                        }
                        return strlen($line);
                    },
                ]);
                $out = curl_exec($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_close($ch);
                if ($out === false || $status >= 400 || stripos((string) $out, 'Ok') === false) {
                    throw new \RuntimeException('qBittorrent login failed');
                }
            }
            $ch = curl_init($base . '/api/v2/torrents/add');
            $headers = $cookies !== [] ? ['Cookie: ' . implode('; ', array_map(static fn ($c) => explode(';', $c, 2)[0], $cookies))] : [];
            $fields = ['urls' => $url, 'savepath' => $localDir, 'autoTMM' => 'false'];
            $seedtime = trim($app->settings->get('qbittorrent_seedtime', ''));
            if ($seedtime !== '' && is_numeric($seedtime) && (int) $seedtime > 0) {
                $fields['seedtime'] = (string) (int) $seedtime;
            }
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => $fields]);
            $out = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($out === false || $status >= 400 || stripos((string) $out, 'Fails') !== false) {
                throw new \RuntimeException('qBittorrent add failed: ' . (string) $out);
            }
        } elseif ($tool === 'Transmission') {
            $raw = trim($app->settings->get('transmission_uri', ''));
            if ($raw === '') {
                throw new \RuntimeException('Transmission is not configured');
            }
            $u = parse_url($raw);
            if (!is_array($u) || empty($u['host'])) {
                throw new \RuntimeException('invalid Transmission url');
            }
            $endpoint = $raw;
            if (!str_ends_with(rtrim($endpoint, '/'), '/rpc') && !str_ends_with(rtrim($endpoint, '/'), '/transmission/rpc')) {
                $endpoint = rtrim($endpoint, '/') . '/transmission/rpc';
            }
            $payloadJson = json_encode(['method' => 'torrent-add', 'arguments' => ['filename' => $url, 'download-dir' => $localDir]], JSON_UNESCAPED_SLASHES);
            $basic = '';
            if (isset($u['user'])) {
                $basic = (string) $u['user'] . ':' . (string) ($u['pass'] ?? '');
            }
            $sessionId = '';
            for ($try = 0; $try < 2; $try++) {
                $headers = ['Content-Type: application/json'];
                if ($basic !== '') {
                    $headers[] = 'Authorization: Basic ' . base64_encode($basic);
                }
                if ($sessionId !== '') {
                    $headers[] = 'X-Transmission-Session-Id: ' . $sessionId;
                }
                $ch = curl_init($endpoint);
                $rh = [];
                curl_setopt_array($ch, [
                    CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
                    CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => $payloadJson,
                    CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
                        if (stripos($line, 'X-Transmission-Session-Id:') === 0) {
                            $rh['session'] = trim(substr($line, strlen('X-Transmission-Session-Id:')));
                        }
                        return strlen($line);
                    },
                ]);
                $out = curl_exec($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_close($ch);
                if ($status === 409 && !empty($rh['session']) && $try === 0) {
                    $sessionId = $rh['session'];
                    continue;
                }
                $j = json_decode((string) $out, true);
                if ($out === false || $status >= 400 || !is_array($j) || ($j['result'] ?? '') !== 'success') {
                    throw new \RuntimeException('Transmission RPC failed: ' . (string) ($j['result'] ?? ('HTTP ' . $status)));
                }
                break;
            }
        } else {
            throw new \RuntimeException('tool not found: ' . $tool);
        }
        if ($progress !== null) {
            $progress(100.0, 0);
        }
    }
}
