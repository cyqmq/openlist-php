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
http_response_code(404);
header('Content-Type: text/plain');
echo 'not found';
