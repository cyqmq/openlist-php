<?php

declare(strict_types=1);

/** Static source server used by seed transfer quick_save tests (port 5262). */
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
if ($path === '/d/hello.txt') {
    header('Content-Type: text/plain');
    echo 'seed transfer content';
    exit;
}
if ($path === '/d/nested/data.bin') {
    header('Content-Type: application/octet-stream');
    echo "\x00\x01SEEDBIN";
    exit;
}
$tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2n0kAAAAASUVORK5CYII=');
if ($path === '/cover.png') {
    header('Content-Type: image/png');
    echo $tinyPng;
    exit;
}
if ($path === '/redirect-cover') {
    header('Location: /cover.png', true, 302);
    exit;
}
if ($path === '/redirect-out') {
    header('Location: http://example.com/cover.png', true, 302);
    exit;
}
if ($path === '/cover-bad') {
    header('Content-Type: text/html');
    echo '<html>not an image</html>';
    exit;
}
http_response_code(404);
header('Content-Type: text/plain');
echo 'not found';
