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

    public function __construct(?App $app = null)
    {
    }

    /** @return array<int,string> */
    public static function tools(?string $path = null): array
    {
        return [self::TOOL];
    }

    public static function normalizeTool(string $tool): string
    {
        $tool = trim($tool);
        if ($tool === '' || $tool === 'simple_http' || $tool === 'simple-http' || strcasecmp($tool, self::TOOL) === 0) {
            return self::TOOL;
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
}
