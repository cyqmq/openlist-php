<?php

declare(strict_types=1);

/**
 * Media thumbnail/cover storage modes test (base64/runtime/local/samedir),
 * remote cover download via Google Books mock and image thumbnail generation.
 *
 * Usage: php tests/media_thumb_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Fs\MediaService;
use OpenList\Support\MediaCover;
use OpenList\Support\MediaThumbStore;

$passed = 0;
$failed = 0;
function mtck(bool $cond, string $label, mixed $debug = null): void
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

function mtrm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? mtrm($p) : @unlink($p);
    }
    @rmdir($dir);
}

function makeJpeg(string $path, int $w, int $h): void
{
    $im = imagecreatetruecolor($w, $h);
    $bg = imagecolorallocate($im, 40, 120, 200);
    imagefilledrectangle($im, 0, 0, $w, $h, $bg);
    imagejpeg($im, $path, 85);
    imagedestroy($im);
}

if (!function_exists('imagecreatetruecolor')) {
    echo "GD extension is required for media_thumb_smoke.php\n";
    exit(1);
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-mthumb-' . bin2hex(random_bytes(4));
$data = $tmp . '/data';
$fx = $tmp . '/fixture';
mkdir($data, 0777, true);
mkdir($fx . '/video', 0777, true);
mkdir($fx . '/books', 0777, true);
mkdir($fx . '/photos', 0777, true);
mkdir($fx . '/vfsimgs', 0777, true);

$coverBytes = '';
$coverFixture = $tmp . '/cover-source.jpg';
makeJpeg($coverFixture, 32, 24);
$coverBytes = (string) file_get_contents($coverFixture);
makeJpeg($fx . '/photos/photo.jpg', 640, 480);
file_put_contents($fx . '/video/movie.mp4', 'fake video');
file_put_contents($fx . '/books/book.epub', 'fake epub');

// Start mock Google Books + cover image server.
$probe = @stream_socket_server('tcp://127.0.0.1:0', $en, $es);
if ($probe === false) {
    echo "failed to allocate port: $es\n";
    exit(1);
}
$pn = (string) stream_socket_get_name($probe, false);
$port = (int) substr($pn, strrpos($pn, ':') + 1);
fclose($probe);
$log = $tmp . '/mock.log';
$cmd = [PHP_BINARY];
$ini = php_ini_loaded_file();
if (is_string($ini) && $ini !== '') {
    $cmd[] = '-c';
    $cmd[] = $ini;
}
$cmd[] = '-S';
$cmd[] = '127.0.0.1:' . $port;
$cmd[] = __DIR__ . DIRECTORY_SEPARATOR . 'mock_media_cover.php';
$env = getenv();
if (!is_array($env)) {
    $env = [];
}
$env['MOCK_MEDIA_COVER_IMAGE'] = $coverFixture;
$proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $root, $env, ['bypass_shell' => true]);
$mockBase = 'http://127.0.0.1:' . $port;
$ready = false;
if (is_resource($proc)) {
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }
    for ($i = 0; $i < 100; $i++) {
        $c = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
        if (is_resource($c)) {
            fclose($c);
            $ready = true;
            break;
        }
        usleep(50000);
    }
}
if (!$ready) {
    echo "mock media server failed to start\n";
    if (is_file($log)) {
        echo (string) file_get_contents($log) . "\n";
    }
    mtrm($tmp);
    exit(1);
}

putenv('OPENLIST_DATA=' . $data);
$_ENV['OPENLIST_DATA'] = $data;
$_SERVER['OPENLIST_DATA'] = $data;

try {
    $app = App::boot($root);
    $app->store->createStorage(['mount_path' => '/local', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fx]), 'status' => 'work', 'disabled' => false]);
    $app->store->createStorage(['mount_path' => '/imgs', 'order' => 1, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fx . '/vfsimgs']), 'status' => 'work', 'disabled' => false]);
    $app->settings->set('media_enabled', 'true');
    $app->settings->set('media_book_source', 'google');
    $app->settings->set('media_google_books_key', 'mock-key');
    $app->settings->set('media_book_api_url', $mockBase);
    $app->settings->set('media_thumbnail_path', '/imgs');
    $app->settings->set('media_download_cover', 'true');
    $app->settings->set('media_thumbnail_mode', 'runtime');
    $app->settings->set('media_store_thumbnail', 'false');
    $app->settings->set('media_overwrite_cover', 'false');

    $ms = new MediaService($app);
    $ms->createScanPath(['media_type' => 'video', 'name' => 'Videos', 'path' => '/local/video']);
    $ms->createScanPath(['media_type' => 'book', 'name' => 'Books', 'path' => '/local/books']);
    $ms->createScanPath(['media_type' => 'image', 'name' => 'Photos', 'path' => '/local/photos']);
    $scan = $ms->scan(null);
    $imgItems = $ms->items('image')['content'];
    $img = $imgItems[0] ?? [];
    mtck(count($imgItems) === 1 && ($img['file_name'] ?? '') === 'photo.jpg', 'scan indexes image/video/book items', $scan);

    // 1. store_thumbnail=false: image scrape reads bytes but leaves cover empty.
    $r = $ms->scrape('image');
    $img = $ms->items('image')['content'][0] ?? [];
    mtck(($r['scraped'] ?? -1) === 1 && ($img['cover'] ?? 'x') === '' && ($img['poster'] ?? 'x') === '', 'image scrape with media_store_thumbnail=false leaves cover empty (Go behavior)', $img);
    mtck(!is_file($data . '/imgs/' . sha1('/local/photos/photo.jpg') . '.jpg'), 'store=false does not write runtime thumbnail file');

    // 2. runtime mode: 640x480 JPEG -> 300x225 JPEG thumbnail in data/imgs.
    $app->settings->set('media_store_thumbnail', 'true');
    $app->settings->set('media_thumbnail_mode', 'runtime');
    $app->settings->set('media_overwrite_cover', 'true');
    $ms->scrape('image');
    $img = $ms->items('image')['content'][0] ?? [];
    $hash = sha1('/local/photos/photo.jpg');
    $cover = (string) ($img['cover'] ?? '');
    $thumbFile = $data . '/imgs/' . $hash . '.jpg';
    $info = is_file($thumbFile) ? @getimagesize($thumbFile) : false;
    mtck($cover === 'thumb:/imgs/' . $hash . '.jpg' && ($img['poster'] ?? '') === $cover, 'runtime mode stores thumb:/<path>/<sha1>.jpg in poster and cover', $cover);
    mtck(is_array($info) && $info[0] === 300 && $info[1] === 225 && $info['mime'] === 'image/jpeg', 'image thumbnail is resized to 300x225 JPEG preserving aspect ratio', $info);

    // 3. base64 mode: data URI stored in DB + MediaCover serves it.
    $idImg = (int) ($img['id'] ?? 0);
    $ms->updateItem($idImg, ['cover' => '', 'poster' => '']);
    $app->settings->set('media_thumbnail_mode', 'base64');
    $ms->scrape('image');
    $img = $ms->item($idImg) ?? [];
    $cover = (string) ($img['cover'] ?? '');
    $b64 = '';
    if (preg_match('#^data:image/jpeg;base64,(.+)$#s', $cover, $m)) {
        $b64 = base64_decode($m[1], true) ?: '';
    }
    $bi = $b64 !== '' ? @getimagesizefromstring($b64) : false;
    mtck($b64 !== '' && is_array($bi) && $bi[0] === 300 && $bi[1] === 225, 'base64 mode stores JPEG data URI resized to 300x225', is_array($bi) ? $bi : $cover);
    $resp = MediaCover::response($app, $img);
    mtck($resp !== null && $resp->status === 200 && $resp->body === $b64 && str_contains((string) ($resp->headers['Content-Type'] ?? ''), 'image/jpeg'), 'MediaCover::response decodes base64 cover for Emby/Subsonic endpoints');

    // 4. local VFS mode: /imgs/hash.jpg + signed /d URL.
    $ms->updateItem($idImg, ['cover' => '', 'poster' => '']);
    $app->settings->set('media_thumbnail_mode', 'local');
    $ms->scrape('image');
    $img = $ms->item($idImg) ?? [];
    $cover = (string) ($img['cover'] ?? '');
    $sign = '';
    $vfsName = '';
    if (preg_match('#^/d/imgs/([0-9a-f]{40})\.jpg\?sign=(.+)$#', $cover, $m)) {
        $vfsName = $m[1];
        $sign = rawurldecode($m[2]);
    }
    $signOk = false;
    $signErr = '';
    if ($vfsName !== '') {
        try {
            $app->sign->verify('/imgs/' . $vfsName . '.jpg', $sign);
            $signOk = true;
        } catch (\Throwable $e) {
            $signErr = $e->getMessage();
        }
    }
    mtck($vfsName === $hash && is_file($fx . '/vfsimgs/' . $vfsName . '.jpg') && $signOk, 'local mode writes VFS /imgs/<sha1>.jpg and returns signed /d URL', ['cover' => $cover, 'signErr' => $signErr]);
    $resp = MediaCover::response($app, $img);
    mtck($resp !== null && $resp->status === 302 && ($resp->headers['Location'] ?? '') === $cover, 'MediaCover::response redirects signed local-mode cover URLs', $resp ? [$resp->status, $resp->headers['Location'] ?? ''] : null);

    // 5. samedir mode: photo.jpg -> photo.jpg.jpg beside the source; overwrite flag protects existing file.
    $ms->updateItem($idImg, ['cover' => '', 'poster' => '']);
    $app->settings->set('media_thumbnail_mode', 'samedir');
    $app->settings->set('media_overwrite_cover', 'false');
    $ms->scrape('image');
    $img = $ms->item($idImg) ?? [];
    $cover = (string) ($img['cover'] ?? '');
    $sameFile = $fx . '/photos/photo.jpg.jpg';
    $sameSignOk = false;
    if (preg_match('#^/d/local/photos/photo\.jpg\.jpg\?sign=(.+)$#', $cover, $m)) {
        try {
            $app->sign->verify('/local/photos/photo.jpg.jpg', rawurldecode($m[1]));
            $sameSignOk = true;
        } catch (\Throwable) {
        }
    }
    mtck($sameSignOk && is_file($sameFile) && @getimagesize($sameFile) !== false, 'samedir mode writes <source>.<ext> beside the media file and signs its URL', $cover);
    $beforeSame = (string) file_get_contents($sameFile);
    $urlKeep = MediaThumbStore::save($app, 'samedir', '/imgs', '/local/photos/photo.jpg', 'image/jpeg', 'NEW-BYTES');
    mtck($urlKeep === $cover && (string) file_get_contents($sameFile) === $beforeSame, 'samedir mode preserves existing thumbnail when overwrite_cover=false');
    $app->settings->set('media_overwrite_cover', 'true');
    $urlNew = MediaThumbStore::save($app, 'samedir', '/imgs', '/local/photos/photo.jpg', 'image/jpeg', 'NEW-BYTES');
    mtck($urlNew === $cover && (string) file_get_contents($sameFile) === 'NEW-BYTES', 'samedir mode overwrites existing thumbnail when overwrite_cover=true');

    // 6. remote cover download from mocked Google Books into runtime mode.
    $app->settings->set('media_thumbnail_mode', 'runtime');
    $app->settings->set('media_download_cover', 'true');
    $app->settings->set('media_overwrite_cover', 'true');
    $r = $ms->scrape('book');
    $book = $ms->items('book')['content'][0] ?? [];
    $bookHash = sha1('/local/books/book.epub');
    $bookFile = $data . '/imgs/' . $bookHash . '.jpg';
    mtck(($r['scraped'] ?? -1) === 1 && ($book['title'] ?? '') === 'Google Mock Book', 'book scrape fetches mocked Google Books metadata', $book);
    mtck(($book['poster'] ?? '') === 'thumb:/imgs/' . $bookHash . '.jpg' && ($book['cover'] ?? '') === ($book['poster'] ?? '') && is_file($bookFile) && (string) file_get_contents($bookFile) === $coverBytes, 'media_download_cover downloads remote poster and stores it via runtime mode', ['poster' => $book['poster'] ?? null, 'cover' => $book['cover'] ?? null]);
    $resp = MediaCover::response($app, $book);
    mtck($resp !== null && $resp->status === 200 && $resp->body === $coverBytes, 'runtime thumb:/ cover is served by MediaCover::response with downloaded bytes');

    // 7. invalid inputs are handled safely.
    mtck(MediaThumbStore::save($app, 'base64', '/imgs', '/local/x.jpg', 'image/jpeg', '') === '', 'saving empty image bytes returns empty string');
    mtck(MediaThumbStore::downloadCover($app, 'not-a-url', '/local/x.jpg', 'base64', '/imgs') === '', 'downloadCover rejects non-http URLs without network access');
    mtck(MediaThumbStore::makeJpegThumbnail('not an image') === null, 'makeJpegThumbnail returns null for undecodable bytes');
    mtck(MediaThumbStore::normalizeMode('vfs') === 'local' && MediaThumbStore::normalizeMode('same_dir') === 'samedir' && MediaThumbStore::normalizeMode('unknown') === 'runtime', 'thumbnail mode aliases normalize like Go');
    mtck(MediaThumbStore::extForMime('image/png') === '.png' && MediaThumbStore::extForMime('image/webp') === '.webp' && MediaThumbStore::extForMime('image/jpeg') === '.jpg', 'samedir extension mapping matches MIME types');

    // 8. corrupt image file does not crash scraping and leaves cover empty.
    @unlink($sameFile);
    file_put_contents($fx . '/photos/bad.jpg', 'this is not a valid jpeg');
    $ms->scan(null);
    $app->settings->set('media_store_thumbnail', 'true');
    $app->settings->set('media_thumbnail_mode', 'base64');
    $app->settings->set('media_overwrite_cover', 'true');
    $r = $ms->scrape('image');
    $bad = null;
    foreach ($ms->items('image')['content'] as $it) {
        if (($it['file_name'] ?? '') === 'bad.jpg') {
            $bad = $it;
        }
    }
    mtck(($r['total'] ?? 0) === 2 && $bad !== null && ($bad['cover'] ?? 'x') === '', 'corrupt image is counted as scraped but produces no cover and no crash', ['r' => $r, 'bad' => $bad]);
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc);
        @proc_close($proc);
    }
    mtrm($tmp);
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
