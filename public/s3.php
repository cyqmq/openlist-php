<?php

declare(strict_types=1);

/**
 * Standalone S3 server front controller (port of server.InitS3 + server.S3).
 *
 * Run on a dedicated port when config.json has "s3": {"enable": true, "port": 5246}
 * (or env OPENLIST_S3_ENABLE=true OPENLIST_S3_PORT=5246):
 *
 *   php -S 0.0.0.0:5246 -t public public/s3.php
 *
 * Or point an nginx/php-fpm server block for the S3 port at this file.
 * Unlike /s3 on the main port, this entry accepts bucket paths at "/".
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Controller\S3ServerController;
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
    $request = Request::fromGlobals('');
    $response = (new S3ServerController($app))->handle($request, true);
} catch (Throwable $e) {
    error_log('[openlist-php][s3] fatal: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $response = Response::raw(
        '<?xml version="1.0" encoding="UTF-8"?><Error><Code>InternalError</Code><Message>internal server error</Message></Error>',
        'application/xml',
        500
    );
}
$response->send();
