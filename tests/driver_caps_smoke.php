<?php

declare(strict_types=1);

/**
 * Non-network capability tests for cloud offline-download drivers, seed rapid
 * hash contracts, direct upload tools and FsController::getDirectUploadInfo.
 *
 * Usage: php tests/driver_caps_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Controller\FsController;
use OpenList\Driver\Cloud115Driver;
use OpenList\Driver\GuangyapanDriver;
use OpenList\Driver\OneDriveDriver;
use OpenList\Driver\OnedriveAppDriver;
use OpenList\Driver\OnedriveSharelinkDriver;
use OpenList\Driver\Open115Driver;
use OpenList\Driver\Open123Driver;
use OpenList\Driver\Pan123Driver;
use OpenList\Driver\PikpakDriver;
use OpenList\Driver\S3Driver;
use OpenList\Driver\ThunderBrowserDriver;
use OpenList\Driver\ThunderDriver;
use OpenList\Driver\ThunderXDriver;
use OpenList\Fs\OfflineDownloadService;
use OpenList\Http\Request;

$passed = 0;
$failed = 0;

function capCheck(bool $cond, string $label, mixed $debug = null): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS  $label\n";
    } else {
        $failed++;
        echo "  FAIL  $label\n";
        if ($debug !== null) {
            echo '        ' . (is_string($debug) ? $debug : json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n";
        }
    }
}

function capRmDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? capRmDir($p) : @unlink($p);
    }
    @rmdir($dir);
}

function capJson(\OpenList\Http\Response $r): array
{
    $j = json_decode($r->body, true);
    return is_array($j) ? $j : [];
}

function capMakeRequest(array $params, array $headers = []): Request
{
    $r = new Request();
    $r->method = 'POST';
    $r->path = '/api/fs/get_direct_upload_info';
    $r->rawPath = $r->path;
    $r->query = $params;
    $r->headers = [];
    foreach ($headers as $k => $v) {
        $r->headers[strtolower((string) $k)] = (string) $v;
    }
    $r->remoteAddr = '127.0.0.1';
    return $r;
}

echo "== Cloud driver capability names ==\n";

$expected = [
    Cloud115Driver::class => ['tool' => '115 Cloud', 'algo' => 'sha1'],
    Open115Driver::class => ['tool' => '115 Open', 'algo' => 'sha1'],
    Pan123Driver::class => ['tool' => '123Pan', 'algo' => 'md5'],
    Open123Driver::class => ['tool' => '123 Open', 'algo' => 'sha1'],
    GuangyapanDriver::class => ['tool' => 'GuangYaPan', 'algo' => null],
    PikpakDriver::class => ['tool' => 'PikPak', 'algo' => 'gcid'],
    ThunderDriver::class => ['tool' => 'Thunder', 'algo' => 'gcid'],
    ThunderXDriver::class => ['tool' => 'ThunderX', 'algo' => 'gcid'],
    ThunderBrowserDriver::class => ['tool' => 'ThunderBrowser', 'algo' => 'gcid'],
];

foreach ($expected as $class => $spec) {
    $driver = new $class();
    $tools = method_exists($driver, 'offlineTools') ? $driver->offlineTools() : null;
    capCheck($tools === [$spec['tool']], basename(str_replace('\\', '/', $class)) . ' offlineTools() = [' . $spec['tool'] . ']', $tools);
    capCheck(method_exists($driver, 'offlineDownload'), basename(str_replace('\\', '/', $class)) . ' implements offlineDownload()');
    if ($spec['algo'] !== null) {
        capCheck(method_exists($driver, 'rapidHashAlgos') && $driver->rapidHashAlgos() === [$spec['algo']], basename(str_replace('\\', '/', $class)) . ' rapidHashAlgos() = [' . $spec['algo'] . ']', method_exists($driver, 'rapidHashAlgos') ? $driver->rapidHashAlgos() : null);
        capCheck(method_exists($driver, 'rapidHashNeedsPieces') && $driver->rapidHashNeedsPieces() === false, basename(str_replace('\\', '/', $class)) . ' rapidHashNeedsPieces() = false');
        capCheck(method_exists($driver, 'rapidUploadByHashes'), basename(str_replace('\\', '/', $class)) . ' implements rapidUploadByHashes()');
    }
}

$seedDrivers = [Cloud115Driver::class, Open115Driver::class, Pan123Driver::class, Open123Driver::class, PikpakDriver::class, ThunderDriver::class, ThunderXDriver::class, ThunderBrowserDriver::class];
foreach ($seedDrivers as $class) {
    $driver = new $class();
    $threw = false;
    try {
        $driver->rapidUploadByHashes('/', ['name' => 'x', 'size' => 1, 'whole' => []], false);
    } catch (\RuntimeException $e) {
        $threw = true;
    } catch (\Throwable $e) {
        $threw = true;
    }
    capCheck($threw, basename(str_replace('\\', '/', $class)) . ' rapidUploadByHashes rejects missing hash');
}

echo "== OfflineDownloadService tool normalization ==\n";

capCheck(OfflineDownloadService::normalizeTool('') === 'Simple HTTP', 'empty tool normalizes to Simple HTTP');
capCheck(OfflineDownloadService::normalizeTool('simple_http') === 'Simple HTTP', 'simple_http alias');
capCheck(OfflineDownloadService::normalizeTool('aria2') === 'aria2', 'aria2 alias');
capCheck(OfflineDownloadService::normalizeTool('qbit') === 'qBittorrent', 'qbit alias');
capCheck(OfflineDownloadService::normalizeTool('transmission') === 'Transmission', 'transmission alias');
foreach (OfflineDownloadService::CLOUD_TOOLS as $tool) {
    capCheck(OfflineDownloadService::normalizeTool($tool) === $tool, 'cloud tool exact name: ' . $tool);
    capCheck(OfflineDownloadService::normalizeTool(strtolower($tool)) === $tool, 'cloud tool lowercase: ' . $tool);
    capCheck(OfflineDownloadService::isCloudTool($tool), 'isCloudTool: ' . $tool);
}
capCheck(OfflineDownloadService::normalizeTool('115cloud') === '115 Cloud', '115cloud alias');
capCheck(OfflineDownloadService::normalizeTool('thunder_browser') === 'ThunderBrowser', 'thunder_browser alias');
$threw = false;
try {
    OfflineDownloadService::normalizeTool('does-not-exist');
} catch (\RuntimeException $e) {
    $threw = str_contains($e->getMessage(), 'tool not found');
}
capCheck($threw, 'unknown tool rejected');
capCheck(OfflineDownloadService::tools(null) === ['Simple HTTP'], 'tools(null) returns Simple HTTP only', OfflineDownloadService::tools(null));

echo "== Direct upload tool capabilities ==\n";

$s3 = new S3Driver();
$s3->init(['addition' => json_encode([
    'bucket' => 'bkt',
    'endpoint' => 'https://s3.example.com',
    'access_key_id' => 'AKIAEXAMPLE',
    'secret_access_key' => 'secret-example',
    'root_folder_path' => '/',
    'enable_direct_upload' => true,
    'sign_url_expire' => 4,
])]);
capCheck($s3->directUploadTools() === ['HttpDirect'], 'S3 directUploadTools enabled', $s3->directUploadTools());
$info = $s3->directUploadInfo('/dir', 'file.txt', 5, 'HttpDirect', 'text/plain');
capCheck(is_array($info)
    && str_starts_with((string) ($info['upload_url'] ?? ''), 'https://bkt.s3.example.com/dir/file.txt?')
    && str_contains((string) ($info['upload_url'] ?? ''), 'X-Amz-Algorithm=AWS4-HMAC-SHA256')
    && str_contains((string) ($info['upload_url'] ?? ''), 'X-Amz-Signature=')
    && ($info['method'] ?? '') === 'PUT'
    && ($info['chunk_size'] ?? -1) === 0
    && ($info['headers']['Content-Type'] ?? '') === 'text/plain', 'S3 directUploadInfo returns presigned PUT info with content type', $info);

$s3Disabled = new S3Driver();
$s3Disabled->init(['addition' => json_encode([
    'bucket' => 'bkt',
    'endpoint' => 'https://s3.example.com',
    'access_key_id' => 'AKIAEXAMPLE',
    'secret_access_key' => 'secret-example',
    'root_folder_path' => '/',
    'enable_direct_upload' => false,
])]);
capCheck($s3Disabled->directUploadTools() === [], 'S3 directUploadTools empty when disabled');
$threw = false;
try {
    $s3Disabled->directUploadInfo('/dir', 'file.txt', 5, 'HttpDirect');
} catch (\RuntimeException $e) {
    $threw = true;
}
capCheck($threw, 'S3 directUploadInfo rejects when disabled');

foreach ([OneDriveDriver::class, OnedriveAppDriver::class, OnedriveSharelinkDriver::class] as $class) {
    $driver = new $class();
    $rp = new ReflectionProperty($class, 'enableDirectUpload');
    $rp->setAccessible(true);
    capCheck($driver->directUploadTools() === [], basename(str_replace('\\', '/', $class)) . ' directUploadTools empty by default');
    $rp->setValue($driver, true);
    capCheck($driver->directUploadTools() === ['HttpDirect'], basename(str_replace('\\', '/', $class)) . ' directUploadTools enabled', $driver->directUploadTools());
    capCheck(method_exists($driver, 'directUploadInfo'), basename(str_replace('\\', '/', $class)) . ' implements directUploadInfo()');
}
$share = new OnedriveSharelinkDriver();
$rp = new ReflectionProperty(OnedriveSharelinkDriver::class, 'enableDirectUpload');
$rp->setAccessible(true);
$rp->setValue($share, false);
$threw = false;
try {
    $share->directUploadInfo('/dir', 'f.txt', 5, 'HttpDirect');
} catch (\RuntimeException $e) {
    $threw = true;
}
capCheck($threw, 'OnedriveSharelink directUploadInfo rejects when disabled');

echo "== FsController getDirectUploadInfo (Local storage) ==\n";

$root = dirname(__DIR__);
$tmpBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-caps-' . bin2hex(random_bytes(4));
$dataDir = $tmpBase . DIRECTORY_SEPARATOR . 'data';
$fixture = $tmpBase . DIRECTORY_SEPARATOR . 'fixture';
@mkdir($dataDir, 0777, true);
@mkdir($fixture . DIRECTORY_SEPARATOR . 'up', 0777, true);
file_put_contents($fixture . DIRECTORY_SEPARATOR . 'up' . DIRECTORY_SEPARATOR . 'exist.txt', 'hello');

putenv('OPENLIST_DATA=' . $dataDir);
$_ENV['OPENLIST_DATA'] = $dataDir;
$_SERVER['OPENLIST_DATA'] = $dataDir;
putenv('OPENLIST_ADMIN_PASSWORD=admin-test');
$_ENV['OPENLIST_ADMIN_PASSWORD'] = 'admin-test';

try {
    $app = App::boot($root);
    $admin = $app->store->userByName('admin');
    if ($admin === null) {
        throw new RuntimeException('admin user missing');
    }
    $app->user = $admin;
    $app->store->createStorage([
        'mount_path' => '/local',
        'order' => 0,
        'driver' => 'Local',
        'status' => 'work',
        'addition' => json_encode([
            'root_folder_path' => str_replace('\\', '/', $fixture),
            'show_hidden' => true,
            'mkdir_perm' => '777',
        ]),
        'modified' => date('c'),
        'disabled' => false,
    ]);
    $controller = new FsController($app);

    $tools = OfflineDownloadService::tools($app, '/local');
    capCheck($tools === ['Simple HTTP'], 'tools(app, /local) lists only Simple HTTP for Local storage', $tools);

    $r = $controller->getDirectUploadInfo(capMakeRequest([
        'path' => '/local/up',
        'file_name' => 'direct.bin',
        'file_size' => 5,
        'content_type' => 'text/plain',
    ]));
    $j = capJson($r);
    capCheck(($j['code'] ?? 0) === 200 && array_key_exists('data', $j) && $j['data'] === null, 'getDirectUploadInfo returns null for Local driver', $j);

    $r = $controller->getDirectUploadInfo(capMakeRequest([
        'path' => '/local/up',
        'file_name' => '../evil',
        'file_size' => 5,
    ]));
    $j = capJson($r);
    capCheck(($j['code'] ?? 0) === 403, 'getDirectUploadInfo rejects traversal filename', $j);

    $r = $controller->getDirectUploadInfo(capMakeRequest([
        'path' => '/local/up',
        'file_name' => 'exist.txt',
        'file_size' => 5,
    ], ['Overwrite' => 'false']));
    $j = capJson($r);
    capCheck(($j['code'] ?? 0) === 403, 'getDirectUploadInfo overwrite=false rejects existing file', $j);

    $r = $controller->getDirectUploadInfo(capMakeRequest([
        'path' => '/local/up',
        'file_name' => 'new.txt',
        'file_size' => 5,
        'content_type' => 'not a mime type',
    ]));
    $j = capJson($r);
    capCheck(($j['code'] ?? 0) === 400, 'getDirectUploadInfo rejects invalid content_type', $j);
} catch (\Throwable $e) {
    capCheck(false, 'local FsController direct-upload test setup: ' . $e->getMessage());
} finally {
    capRmDir($tmpBase);
    putenv('OPENLIST_DATA');
    unset($_ENV['OPENLIST_DATA'], $_SERVER['OPENLIST_DATA']);
    putenv('OPENLIST_ADMIN_PASSWORD');
    unset($_ENV['OPENLIST_ADMIN_PASSWORD']);
}

echo "\nResult: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
