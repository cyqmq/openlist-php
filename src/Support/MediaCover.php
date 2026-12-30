<?php

declare(strict_types=1);

namespace OpenList\Support;

use OpenList\App;
use OpenList\Http\Response;

/** Cover image response helper for Emby / Subsonic image endpoints. */
final class MediaCover
{
    /** @param array<string,mixed> $item */
    public static function response(App $app, array $item): ?Response
    {
        $cover = trim((string) ($item['cover'] ?? ''));
        if ($cover === '') {
            $cover = trim((string) ($item['poster'] ?? ''));
        }
        if ($cover === '') {
            return null;
        }
        if (preg_match('#^thumb:/(.+)$#', $cover, $m)) {
            $rel = str_replace('\\', '/', $m[1]);
            $segments = explode('/', $rel);
            if ($segments === [] || in_array('..', $segments, true) || in_array('.', $segments, true) || in_array('', $segments, true)) {
                return null;
            }
            $base = $app->config->dataDir;
            $full = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $realBase = realpath($base);
            $real = realpath($full);
            if ($realBase === false || $real === false || !is_file($real) || !str_starts_with($real, $realBase . DIRECTORY_SEPARATOR)) {
                return null;
            }
            $mimes = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
            $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
            if (!isset($mimes[$ext])) {
                return null;
            }
            return Response::raw((string) file_get_contents($real), $mimes[$ext]);
        }
        if (preg_match('#^data:image/(jpeg|png|gif|webp);base64,(.+)$#is', $cover, $m)) {
            $bytes = base64_decode(preg_replace('/\s+/', '', $m[2]) ?? '', true);
            if ($bytes === false || $bytes === '') {
                return null;
            }
            $mime = ['jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'][strtolower($m[1])];
            $resp = Response::raw($bytes, $mime);
            $resp->withHeader('X-Content-Type-Options', 'nosniff');
            return $resp;
        }
        if (str_starts_with($cover, '/d/')) {
            return Response::redirect($cover, 302);
        }
        if (preg_match('#^https?://#i', $cover)) {
            return Response::redirect($cover, 302);
        }
        return null;
    }
}
