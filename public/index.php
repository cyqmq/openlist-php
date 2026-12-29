<?php

declare(strict_types=1);

/**
 * OpenList PHP port - front controller.
 *
 * Works with:
 *   php -S 0.0.0.0:5244 -t public public/index.php
 * Apache (.htaccess rewrites everything here) and nginx/php-fpm (see README).
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Http\Request;
use OpenList\Http\Response;

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'OpenList PHP requires PHP 8.1 or newer (running ' . PHP_VERSION . ')';
    exit;
}

try {
    $app = App::boot(dirname(__DIR__));
    $request = Request::fromGlobals($app->basePath);
    $response = $app->handle($request);
} catch (Throwable $e) {
    error_log('[openlist-php] fatal: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $response = Response::error('internal server error', 500);
}
$response->send();
