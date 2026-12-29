<?php

declare(strict_types=1);

/**
 * Tiny WebDAV server used only by tests/webdav_smoke.php.
 *
 * Run:
 *   MOCK_WEBDAV_ROOT=/tmp/davroot php -S 127.0.0.1:5248 tests/mock_webdav.php
 *
 * Supports: PROPFIND, GET/HEAD (with Range), PUT, MKCOL, DELETE, MOVE, COPY
 * with HTTP Basic auth (davuser / davpass).
 */

$root = getenv('MOCK_WEBDAV_ROOT') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-webdav');
if (!is_dir($root)) {
    mkdir($root, 0777, true);
}
$root = rtrim(str_replace('\\', '/', realpath($root) ?: $root), '/');

// --- Basic auth -------------------------------------------------------------
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if ($auth === '' && isset($_SERVER['PHP_AUTH_USER'])) {
    $auth = 'Basic ' . base64_encode($_SERVER['PHP_AUTH_USER'] . ':' . ($_SERVER['PHP_AUTH_PW'] ?? ''));
}
if ($auth !== 'Basic ' . base64_encode('davuser:davpass')) {
    http_response_code(401);
    header('WWW-Authenticate: Basic realm="mock-webdav"');
    echo 'Unauthorized';
    return true;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$uri = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$decoded = rawurldecode($uri);
if (!str_starts_with($decoded, '/dav')) {
    http_response_code(404);
    echo 'not under /dav';
    return true;
}
$rel = '/' . ltrim(substr($decoded, 4), '/');
if (str_contains($rel, '..')) {
    http_response_code(400);
    echo 'bad path';
    return true;
}
$full = $root . ($rel === '/' ? '' : rtrim($rel, '/'));
if ($rel === '/' && $uri !== '/dav/' && $uri === '/dav') {
    // normalize
}

$rrmdir = static function (string $dir) use (&$rrmdir): void {
    if (!file_exists($dir) && !is_link($dir)) {
        return;
    }
    if (!is_dir($dir) || is_link($dir)) {
        @unlink($dir);
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $rrmdir($dir . '/' . $e);
    }
    @rmdir($dir);
};
$rcopy = static function (string $src, string $dst) use (&$rcopy): void {
    if (is_dir($src)) {
        @mkdir($dst, 0777, true);
        foreach (scandir($src) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $rcopy($src . '/' . $e, $dst . '/' . $e);
        }
        return;
    }
    @copy($src, $dst);
};

$propXml = static function (string $href, string $fsPath): string {
    $isDir = is_dir($fsPath);
    $hrefEsc = htmlspecialchars($href, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $mtime = gmdate('D, d M Y H:i:s \G\M\T', (int) @filemtime($fsPath));
    $rt = $isDir ? '<d:collection/>' : '';
    $len = $isDir ? 0 : (int) @filesize($fsPath);
    return "<d:response><d:href>{$hrefEsc}</d:href><d:propstat><d:prop><d:resourcetype>{$rt}</d:resourcetype>"
        . "<d:getcontentlength>{$len}</d:getcontentlength><d:getlastmodified>{$mtime}</d:getlastmodified>"
        . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>';
};

if ($method === 'PROPFIND') {
    if (!file_exists($full)) {
        http_response_code(404);
        return true;
    }
    $depth = $_SERVER['HTTP_DEPTH'] ?? '1';
    $baseHref = rtrim($uri, '/');
    $isDir = is_dir($full);
    $selfHref = $baseHref . ($rel === '/' ? '/' : ($isDir ? '/' : ''));
    if ($selfHref === '') {
        $selfHref = '/';
    }
    $xml = '<?xml version="1.0" encoding="utf-8"?><d:multistatus xmlns:d="DAV:">';
    $xml .= $propXml($selfHref, $full);
    if ($isDir && $depth !== '0') {
        foreach (scandir($full) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $childPath = $full . '/' . $e;
            $childHref = $baseHref . '/' . rawurlencode($e) . (is_dir($childPath) ? '/' : '');
            $xml .= $propXml($childHref, $childPath);
        }
    }
    $xml .= '</d:multistatus>';
    http_response_code(207);
    header('Content-Type: application/xml; charset=utf-8');
    echo $xml;
    return true;
}

if ($method === 'GET' || $method === 'HEAD') {
    if (!is_file($full)) {
        http_response_code(404);
        return true;
    }
    $size = (int) filesize($full);
    $start = 0;
    $end = $size - 1;
    $status = 200;
    $range = $_SERVER['HTTP_RANGE'] ?? '';
    if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m)) {
        if ($m[1] === '') {
            $start = max(0, $size - (int) $m[2]);
        } else {
            $start = (int) $m[1];
            $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            return true;
        }
        $status = 206;
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    http_response_code($status);
    header('Content-Type: application/octet-stream');
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . max(0, $end - $start + 1));
    if ($method !== 'HEAD') {
        $fh = fopen($full, 'rb');
        fseek($fh, $start);
        $remaining = $end - $start + 1;
        while ($remaining > 0 && !feof($fh)) {
            $chunk = fread($fh, (int) min(65536, $remaining));
            echo $chunk;
            $remaining -= strlen($chunk);
        }
        fclose($fh);
    }
    return true;
}

if ($method === 'PUT') {
    $dir = dirname($full);
    if (!is_dir($dir)) {
        http_response_code(409);
        echo 'parent missing';
        return true;
    }
    $existed = file_exists($full);
    $in = fopen('php://input', 'rb');
    $out = fopen($full, 'wb');
    stream_copy_to_stream($in, $out);
    fclose($in);
    fclose($out);
    http_response_code($existed ? 204 : 201);
    return true;
}

if ($method === 'MKCOL') {
    if (file_exists($full)) {
        http_response_code(405);
        return true;
    }
    if (!is_dir(dirname($full))) {
        http_response_code(409);
        return true;
    }
    http_response_code(@mkdir($full) ? 201 : 409);
    return true;
}

if ($method === 'DELETE') {
    if (!file_exists($full)) {
        http_response_code(404);
        return true;
    }
    $rrmdir($full);
    http_response_code(204);
    return true;
}

if ($method === 'MOVE' || $method === 'COPY') {
    if (!file_exists($full)) {
        http_response_code(404);
        return true;
    }
    $dest = (string) ($_SERVER['HTTP_DESTINATION'] ?? '');
    $destPath = rawurldecode((string) parse_url($dest, PHP_URL_PATH));
    if (!str_starts_with($destPath, '/dav')) {
        http_response_code(400);
        return true;
    }
    $destRel = '/' . ltrim(substr($destPath, 4), '/');
    if (str_contains($destRel, '..')) {
        http_response_code(400);
        return true;
    }
    $destFull = $root . ($destRel === '/' ? '' : rtrim($destRel, '/'));
    $overwrite = strtoupper((string) ($_SERVER['HTTP_OVERWRITE'] ?? 'T')) !== 'F';
    if (file_exists($destFull)) {
        if (!$overwrite) {
            http_response_code(412);
            return true;
        }
        $rrmdir($destFull);
    }
    $ok = false;
    if ($method === 'MOVE') {
        $ok = @rename($full, $destFull);
        if (!$ok) {
            $rcopy($full, $destFull);
            $rrmdir($full);
            $ok = true;
        }
    } else {
        $rcopy($full, $destFull);
        $ok = true;
    }
    http_response_code($ok ? 201 : 500);
    return true;
}

http_response_code(405);
return true;
