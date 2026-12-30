<?php

declare(strict_types=1);

namespace OpenList\Support;

use OpenList\App;
use OpenList\Support\Path;

/**
 * Cover / thumbnail storage modes ported from internal/media/scraper/thumb_store.go:
 *   base64  - data:<mime>;base64,<bytes>
 *   runtime - <data>/<thumbnail_path>/<sha1(rawPath)>.jpg -> thumb:/<path>/<name>
 *   local   - VFS <thumbnail_path>/<name> -> signed /d/<path>?sign=...
 *   samedir - VFS <rawPath>.<jpg|png|webp|gif> -> signed /d/<path>?sign=...
 */
final class MediaThumbStore
{
    public static function normalizeMode(string $mode): string
    {
        $m = strtolower(trim($mode));
        if ($m === 'base64') {
            return 'base64';
        }
        if ($m === 'local' || $m === 'vfs') {
            return 'local';
        }
        if ($m === 'samedir' || $m === 'same_dir') {
            return 'samedir';
        }
        return 'runtime';
    }

    public static function runtimeRoot(Config $config, string $thumbPath): string
    {
        $dir = trim($thumbPath, "/\\ ");
        if ($dir === '') {
            $dir = 'imgs';
        }
        return $config->dataDir . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $dir);
    }

    public static function thumbName(string $rawPath): string
    {
        return sha1($rawPath) . '.jpg';
    }

    /**
     * Save image bytes according to media_thumbnail_mode and return the cover
     * value to store in media_items.cover/poster, or '' on failure.
     */
    public static function save(App $app, string $mode, string $thumbPath, string $rawPath, string $mimeType, string $data): string
    {
        if ($data === '') {
            return '';
        }
        $mode = self::normalizeMode($mode);
        $mime = trim(explode(';', $mimeType)[0]);
        if ($mime === '' || !str_starts_with($mime, 'image/')) {
            $mime = 'image/jpeg';
        }
        if ($mode === 'base64') {
            return 'data:' . $mime . ';base64,' . base64_encode($data);
        }
        if ($mode === 'runtime') {
            $dir = trim($thumbPath, "/\\ ");
            if ($dir === '') {
                $dir = 'imgs';
            }
            $name = self::thumbName($rawPath);
            $root = self::runtimeRoot($app->config, $dir);
            if (!is_dir($root) && !@mkdir($root, 0777, true) && !is_dir($root)) {
                return '';
            }
            if (@file_put_contents($root . DIRECTORY_SEPARATOR . $name, $data, LOCK_EX) === false) {
                return '';
            }
            return 'thumb:/' . trim(str_replace('\\', '/', $dir), '/') . '/' . $name;
        }
        if ($mode === 'samedir') {
            $vfsFile = Path::dir($rawPath) . '/' . Path::base($rawPath) . self::extForMime($mime);
            if (!$app->settings->getBool('media_overwrite_cover', false)) {
                try {
                    if ($app->fs->rawExists($vfsFile)) {
                        return self::signedUrl($app, $vfsFile);
                    }
                } catch (\Throwable) {
                }
            }
            return self::writeVfs($app, $vfsFile, $data) ? self::signedUrl($app, $vfsFile) : '';
        }
        // local / VFS mode
        $dir = trim(str_replace('\\', '/', $thumbPath), '/');
        if ($dir === '') {
            $dir = 'imgs';
        }
        $vfsFile = '/' . $dir . '/' . self::thumbName($rawPath);
        return self::writeVfs($app, $vfsFile, $data) ? self::signedUrl($app, $vfsFile) : '';
    }

    public static function signedUrl(App $app, string $vfsFile): string
    {
        $vfsFile = Path::fixAndClean($vfsFile);
        return '/d' . Path::encodePath($vfsFile) . '?sign=' . rawurlencode($app->fs->signData($vfsFile));
    }

    public static function extForMime(string $mimeType): string
    {
        $mime = strtolower(trim(explode(';', $mimeType)[0]));
        return match ($mime) {
            'image/png' => '.png',
            'image/webp' => '.webp',
            'image/gif' => '.gif',
            default => '.jpg',
        };
    }

    /**
     * Download a remote poster URL and store it using the configured mode.
     * Mirrors Go DownloadCoverToStorage: fails over to wsrv.nl image gateway.
     */
    public static function downloadCover(App $app, string $imageUrl, string $rawPath, string $mode, string $thumbPath): string
    {
        $imageUrl = trim($imageUrl);
        if ($imageUrl === '' || !preg_match('#^https?://#i', $imageUrl)) {
            return '';
        }
        $fetched = self::fetchImage($imageUrl);
        if ($fetched === null) {
            $gateway = 'https://wsrv.nl/?url=' . rawurlencode((string) preg_replace('#^https?://#i', '', $imageUrl));
            $fetched = self::fetchImage($gateway);
        }
        if ($fetched === null) {
            return '';
        }
        return self::save($app, $mode, $thumbPath, $rawPath, $fetched['mime'], $fetched['data']);
    }

    /** @return array{data:string,mime:string}|null */
    private static function fetchImage(string $url): ?array
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($url);
        $respMime = '';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; OpenList-Media/1.0)',
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respMime): int {
                $pos = strpos($line, ':');
                if ($pos !== false && strcasecmp(trim(substr($line, 0, $pos)), 'content-type') === 0) {
                    $respMime = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
        ]);
        $out = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($out === false || $status !== 200) {
            return null;
        }
        $data = (string) $out;
        if ($data === '' || strlen($data) > 10 * 1024 * 1024) {
            return null;
        }
        $mime = strtolower(trim(explode(';', $respMime)[0]));
        if ($mime === '') {
            $info = @getimagesizefromstring($data);
            $mime = is_array($info) && isset($info['mime']) ? (string) $info['mime'] : 'image/jpeg';
        }
        if (!str_starts_with($mime, 'image/')) {
            return null;
        }
        return ['data' => $data, 'mime' => $mime];
    }

    private static function writeVfs(App $app, string $vfsFile, string $data): bool
    {
        $vfsFile = Path::fixAndClean($vfsFile);
        $dir = Path::dir($vfsFile);
        $name = Path::base($vfsFile);
        try {
            self::ensureDir($app, $dir);
            $tmp = tempnam($app->config->tempDir, 'olphp_thumb_');
            if ($tmp === false) {
                return false;
            }
            if (@file_put_contents($tmp, $data) === false) {
                @unlink($tmp);
                return false;
            }
            try {
                $app->fs->rawPut($dir, $name, $tmp, time());
            } finally {
                @unlink($tmp);
            }
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function ensureDir(App $app, string $dir): void
    {
        $dir = Path::fixAndClean($dir);
        if ($dir === '/' || $app->fs->rawExists($dir)) {
            return;
        }
        $parent = Path::dir($dir);
        if ($parent !== $dir) {
            self::ensureDir($app, $parent);
        }
        try {
            $app->fs->rawMakeDir($dir);
        } catch (\Throwable) {
            // may already exist / concurrent creation
        }
    }

    /**
     * Resize image bytes to a JPEG thumbnail bounded by $maxWidth x $maxWidth
     * (preserving aspect, no upscaling). Returns null when GD support cannot
     * decode the input.
     */
    public static function makeJpegThumbnail(string $data, int $maxWidth = 300, int $quality = 75): ?string
    {
        if ($data === '' || !function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return null;
        }
        $src = @imagecreatefromstring($data);
        if ($src === false) {
            return null;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        if ($w <= 0 || $h <= 0) {
            imagedestroy($src);
            return null;
        }
        $scale = min(1.0, $maxWidth / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        if ($dst === false) {
            imagedestroy($src);
            return null;
        }
        // Preserve transparency when converting source truecolor with alpha.
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefilledrectangle($dst, 0, 0, $nw, $nh, $transparent);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        $ok = imagejpeg($dst, null, $quality);
        $out = (string) ob_get_clean();
        imagedestroy($dst);
        imagedestroy($src);
        return $ok && $out !== '' ? $out : null;
    }
}
