<?php

declare(strict_types=1);

/**
 * End-to-end test for the lightweight media library APIs.
 * Usage: php tests/media_smoke.php [base] [admin_password]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-media-fixture';

$passed = 0;
$failed = 0;
function mcheck(bool $cond, string $label, mixed $debug = null): void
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
function mreq(string $method, string $url, mixed $json = null, array $headers = []): array
{
    $ch = curl_init($url);
    $list = [];
    foreach ($headers as $k => $v) {
        $list[] = "$k: $v";
    }
    if ($json !== null) {
        $list[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $list]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => (string) $body, 'json' => json_decode((string) $body, true)];
}
function mapi(string $method, string $path, mixed $json = null): array
{
    global $base, $token;
    return mreq($method, $base . $path, $json, ['Authorization' => $token]);
}
function mrm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? mrm($p) : @unlink($p);
    }
    @rmdir($dir);
}

$login = mreq('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
mcheck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}

// Fixture
mrm($fixture);
mkdir($fixture . '/video', 0777, true);
mkdir($fixture . '/music', 0777, true);
mkdir($fixture . '/images', 0777, true);
mkdir($fixture . '/books', 0777, true);
file_put_contents($fixture . '/video/movie.mp4', 'fake mp4 video data');
file_put_contents($fixture . '/video/sample.MKV', 'fake mkv video data');
file_put_contents($fixture . '/video/notes.txt', 'not a video');
file_put_contents($fixture . '/video/movie.nfo', '<?xml version="1.0" encoding="UTF-8"?><movie><title>Scraped Movie</title><plot>Plot here</plot><year>2024</year><rating>7.5</rating></movie>');
function mid3frame(string $id, string $text): string
{
    $payload = "\x03" . $text;
    return $id . pack('N', strlen($payload)) . "\x00\x00" . $payload;
}
$frames = mid3frame('TIT2', 'Song Title') . mid3frame('TPE1', 'Song Artist') . mid3frame('TALB', 'Song Album');
$sz = strlen($frames);
$id3header = 'ID3' . "\x03\x00\x00" . chr(($sz >> 21) & 0x7F) . chr(($sz >> 14) & 0x7F) . chr(($sz >> 7) & 0x7F) . chr($sz & 0x7F);
file_put_contents($fixture . '/music/song.mp3', $id3header . $frames . 'fake mp3 audio data');
file_put_contents($fixture . '/music/cover.jpg', 'fake image inside music dir');
file_put_contents($fixture . '/images/photo.png', 'fake png image');
file_put_contents($fixture . '/books/book.epub', 'fake epub book');

foreach (mapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/media') {
        mapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
$r = mapi('POST', '/api/admin/storage/create', ['mount_path' => '/media', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
mcheck(($r['json']['code'] ?? 0) === 200, 'create Local storage /media', $r['json'] ?? $r['body']);

// reset media settings/data
mapi('POST', '/api/admin/setting/save', [['key' => 'media_enabled', 'value' => 'false']]);
mapi('POST', '/api/admin/media/scan_paths/clear');
mapi('POST', '/api/admin/media/clear');

$r = mreq('GET', $base . '/api/public/media_status');
mcheck(($r['json']['data']['enabled'] ?? true) === false, 'media disabled by default', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/fs/media/list?media_type=video');
mcheck(($r['json']['code'] ?? 0) === 403, 'public media API is blocked while disabled', $r['json'] ?? $r['body']);

echo "== Scan paths and scan ==\n";
$r = mapi('POST', '/api/admin/media/scan_paths/create', ['media_type' => 'video', 'name' => 'Videos', 'path' => '/media/video']);
$vPath = (int) ($r['json']['data']['id'] ?? 0);
mcheck(($r['json']['code'] ?? 0) === 200 && $vPath > 0 && ($r['json']['data']['media_type'] ?? '') === 'video' && ($r['json']['data']['path'] ?? '') === '/media/video', 'create video scan path', $r['json'] ?? $r['body']);
$r = mapi('POST', '/api/admin/media/scan_paths/create', ['media_type' => 'music', 'path' => '/media/music']);
$mPath = (int) ($r['json']['data']['id'] ?? 0);
mcheck(($r['json']['code'] ?? 0) === 200 && $mPath > 0, 'create music scan path (name defaults to path)', $r['json'] ?? $r['body']);
$r = mapi('POST', '/api/admin/media/scan_paths/create', ['media_type' => 'invalid', 'path' => '/media']);
mcheck(($r['json']['code'] ?? 0) === 400, 'invalid media_type rejected', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/admin/media/scan_paths');
mcheck(count($r['json']['data'] ?? []) === 2, 'admin scan_paths returns 2 paths', $r['json'] ?? $r['body']);

$r = mapi('POST', '/api/admin/media/scan/start', ['media_type' => 'video']);
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['scanned'] ?? -1) === 2 && ($r['json']['data']['total'] ?? -1) === 2, 'scan video path finds mp4 + mkv and ignores txt', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/admin/media/scan/progress');
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['scanning'] ?? true) === false && ($r['json']['data']['total'] ?? -1) === 2 && ($r['json']['data']['paths'] ?? -1) === 1, 'scan progress records last result', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/admin/media/items?media_type=video');
$items = $r['json']['data']['content'] ?? [];
mcheck(count($items) === 2 && array_column($items, 'file_name') === ['movie.mp4', 'sample.MKV'] && ($r['json']['data']['total'] ?? -1) === 2, 'admin items lists scanned video files sorted by title', $r['json'] ?? $r['body']);

echo "== Public media APIs ==\n";
$r = mapi('POST', '/api/admin/media/config/save', ['media_type' => 'video', 'enabled' => true]);
mcheck(($r['json']['code'] ?? 0) === 200, 'save media config enables media library', $r['json'] ?? $r['body']);
$r = mreq('GET', $base . '/api/public/media_status');
mcheck(($r['json']['data']['enabled'] ?? false) === true && in_array('video', $r['json']['data']['types'] ?? [], true), 'public media_status reflects enabled state', $r['json'] ?? $r['body']);

$r = mapi('GET', '/api/fs/media/list?media_type=video');
$pubItems = $r['json']['data']['content'] ?? [];
mcheck(($r['json']['code'] ?? 0) === 200 && count($pubItems) === 2 && ($r['json']['data']['total'] ?? -1) === 2 && ($pubItems[0]['title'] ?? '') === 'movie' && ($pubItems[0]['file_size'] ?? 0) === strlen('fake mp4 video data'), 'public list returns scanned items with metadata', $r['json'] ?? $r['body']);
$videoId = (int) ($pubItems[0]['id'] ?? 0);

$r = mapi('GET', '/api/fs/media/item/' . $videoId);
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['full_path'] ?? '') === '/media/video/movie.mp4', 'dynamic media item/{id} endpoint returns item', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/fs/media/item/999999');
mcheck(($r['json']['code'] ?? 0) === 404, 'unknown media item returns 404', $r['json'] ?? $r['body']);

$r = mapi('GET', '/api/fs/media/folders?media_type=video');
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data'][0]['path'] ?? '') === '/media/video' && ($r['json']['data'][0]['count'] ?? 0) === 2, 'media folders returns folder with item count', $r['json'] ?? $r['body']);

$r = mapi('GET', '/api/fs/media/stream_url?id=' . $videoId);
$streamUrl = (string) ($r['json']['data']['url'] ?? '');
$dl = $streamUrl !== '' ? mreq('GET', $streamUrl) : null;
mcheck(($r['json']['code'] ?? 0) === 200 && str_contains($streamUrl, '/p/media/video/movie.mp4?sign=') && $dl !== null && $dl['status'] === 200 && $dl['body'] === 'fake mp4 video data', 'media stream_url produces signed /p link that streams the file', ['resp' => $r['json'] ?? $r['body'], 'url' => $streamUrl]);

$r = mapi('GET', '/api/fs/media/strm?id=' . $videoId);
$strmBody = trim($r['body']);
mcheck(str_contains($strmBody, '/p/media/video/movie.mp4?sign='), 'public media strm returns signed playback URL', $strmBody);

mapi('POST', '/api/admin/setting/save', [
    ['key' => 'media_strm_same_dir', 'value' => 'true'],
    ['key' => 'media_strm_overwrite', 'value' => 'true'],
]);
$r = mapi('POST', '/api/admin/media/strm/generate', ['media_type' => 'video']);
$movieStrm = @file_get_contents($fixture . '/video/movie.strm');
$sampleStrm = @file_get_contents($fixture . '/video/sample.strm');
$strmDl = ($movieStrm !== false && trim($movieStrm) !== '') ? mreq('GET', trim($movieStrm)) : null;
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['written'] ?? -1) === 2 && $movieStrm !== false && $sampleStrm !== false && str_contains((string) $movieStrm, '/p/media/video/movie.mp4?sign=') && str_contains((string) $sampleStrm, '/p/media/video/sample.MKV?sign=') && $strmDl !== null && $strmDl['body'] === 'fake mp4 video data', 'STRM generation in same-dir mode writes signed URL files next to media and they stream', ['resp' => $r['json'] ?? $r['body'], 'strm' => $movieStrm]);

mapi('POST', '/api/admin/setting/save', [['key' => 'media_strm_overwrite', 'value' => 'false']]);
$r = mapi('POST', '/api/admin/media/strm/generate', ['media_type' => 'video']);
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['written'] ?? -1) === 0, 'STRM generation skips existing files when overwrite=false', $r['json'] ?? $r['body']);

mapi('POST', '/api/admin/setting/save', [
    ['key' => 'media_strm_same_dir', 'value' => 'false'],
    ['key' => 'media_strm_path', 'value' => '/media/strmout'],
    ['key' => 'media_strm_overwrite', 'value' => 'true'],
]);
$r = mapi('POST', '/api/admin/media/strm/generate', ['media_type' => 'video']);
$outStrm = @file_get_contents($fixture . '/strmout/media/video/movie.strm');
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['written'] ?? -1) === 2 && $outStrm !== false && str_contains((string) $outStrm, '/p/media/video/movie.mp4?sign='), 'STRM generation in output-dir mode creates directories and mirrors folder path', ['resp' => $r['json'] ?? $r['body'], 'file' => $outStrm]);

$r = mreq('GET', $base . '/api/public/media_status');
mcheck(($r['json']['data']['strm_path'] ?? '') === '/media/strmout' && ($r['json']['data']['strm_same_dir'] ?? true) === false, 'media_status reflects STRM settings', $r['json'] ?? $r['body']);

echo "== Local NFO scrape ==\n";
$r = mapi('POST', '/api/admin/media/scrape/start', ['media_type' => 'video']);
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['total'] ?? -1) === 2 && ($r['json']['data']['scraped'] ?? -1) === 1, 'scrape reads sidecar .nfo and counts matched items', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/fs/media/item/' . $videoId);
mcheck(($r['json']['data']['title'] ?? '') === 'Scraped Movie' && ($r['json']['data']['scraped_name'] ?? '') === 'Scraped Movie' && ($r['json']['data']['description'] ?? '') === 'Plot here' && (int) ($r['json']['data']['year'] ?? 0) === 2024 && (float) ($r['json']['data']['rating'] ?? 0) === 7.5, 'scraped title/description/year/rating exposed by media item', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/admin/media/scrape/stats');
mcheck(($r['json']['data']['total'] ?? -1) === 2 && ($r['json']['data']['scraped'] ?? -1) === 1, 'scrape stats persisted', $r['json'] ?? $r['body']);
$r = mapi('POST', '/api/admin/media/clear_scrape', ['media_type' => 'video']);
$r2 = mapi('GET', '/api/fs/media/item/' . $videoId);
mcheck(($r['json']['code'] ?? 0) === 200 && ($r2['json']['data']['title'] ?? '') === 'movie' && ($r2['json']['data']['description'] ?? 'x') === '' && (int) ($r2['json']['data']['year'] ?? -1) === 0, 'clear_scrape resets scraped fields back to filename stem', $r2['json'] ?? $r2['body']);

echo "== Progress / favorites / resume ==\n";
$r = mapi('POST', '/api/fs/media/progress', ['item_id' => $videoId, 'playback_position_ticks' => 500]);
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['playback_position_ticks'] ?? -1) === 500 && ($r['json']['data']['played'] ?? true) === false, 'save playback progress', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/fs/media/progress?item_id=' . $videoId);
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['playback_position_ticks'] ?? -1) === 500, 'get playback progress', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/fs/media/resume');
mcheck(count($r['json']['data'] ?? []) === 1 && ($r['json']['data'][0]['id'] ?? 0) === $videoId, 'resume list contains in-progress item', $r['json'] ?? $r['body']);
$r = mapi('POST', '/api/fs/media/favorite', ['item_id' => $videoId, 'favorite' => true]);
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['is_favorite'] ?? false) === true, 'favorite item', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/fs/media/favorites');
mcheck(count($r['json']['data'] ?? []) === 1 && ($r['json']['data'][0]['id'] ?? 0) === $videoId, 'favorites list contains item', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/fs/media/userdata?ids=' . $videoId);
$key = (string) $videoId;
mcheck(($r['json']['data'][$key]['is_favorite'] ?? false) === true && ($r['json']['data'][$key]['playback_position_ticks'] ?? 0) === 500, 'batch userdata returns state for ids', $r['json'] ?? $r['body']);
mapi('POST', '/api/fs/media/progress', ['item_id' => $videoId, 'playback_position_ticks' => 0, 'played' => true]);
$r = mapi('GET', '/api/fs/media/resume');
mcheck(($r['json']['data'] ?? null) === [], 'played item leaves resume list', $r['json'] ?? $r['body']);

echo "== Scan all / hidden / delete / clear ==\n";
$r = mapi('POST', '/api/admin/media/scan/start', []);
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['paths'] ?? -1) === 2 && ($r['json']['data']['total'] ?? -1) === 3, 'scan all rescans video + music (cover.jpg ignored for music)', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/fs/media/list?media_type=music');
mcheck(array_column($r['json']['data']['content'] ?? [], 'file_name') === ['song.mp3'], 'music list contains only song.mp3', $r['json'] ?? $r['body']);

$r = mapi('POST', '/api/admin/media/scrape/start', ['media_type' => 'music']);
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['total'] ?? -1) === 1 && ($r['json']['data']['scraped'] ?? -1) === 1, 'music scrape reads ID3v2 tags', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/fs/media/list?media_type=music');
$songItem = $r['json']['data']['content'][0] ?? [];
mcheck(($songItem['title'] ?? '') === 'Song Title' && ($songItem['artist'] ?? '') === 'Song Artist' && ($songItem['album'] ?? '') === 'Song Album', 'ID3 title/artist/album exposed on music item', $songItem);
$songId2 = (int) ($songItem['id'] ?? 0);
$r = mapi('POST', '/api/admin/media/clear_scrape', ['media_type' => 'music']);
$r2 = mapi('GET', '/api/fs/media/item/' . $songId2);
mcheck(($r['json']['code'] ?? 0) === 200 && ($r2['json']['data']['title'] ?? '') === 'song' && ($r2['json']['data']['artist'] ?? 'x') === '' && ($r2['json']['data']['album'] ?? 'x') === '', 'clear_scrape resets music ID3 metadata', $r2['json'] ?? $r2['body']);
$r = mapi('GET', '/api/admin/media/export');
$exportData = $r['json']['data'] ?? [];
mcheck(($r['json']['code'] ?? 0) === 200 && ($exportData['version'] ?? 0) === 1 && count($exportData['scan_paths'] ?? []) === 2 && count($exportData['items'] ?? []) === 3, 'admin media export returns scan paths and items', $r['json'] ?? $r['body']);
mapi('POST', '/api/admin/media/scan_paths/clear');
$r = mapi('POST', '/api/admin/media/import', $exportData);
$r2 = mapi('GET', '/api/admin/media/scan_paths');
$r3 = mapi('GET', '/api/fs/media/list?media_type=video');
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['scan_paths'] ?? 0) === 2 && ($r['json']['data']['items'] ?? 0) === 3 && count($r2['json']['data'] ?? []) === 2 && ($r3['json']['data']['total'] ?? 0) === 2, 'admin media import restores scan paths and items (IDs preserved)', $r['json'] ?? $r['body']);

$r = mapi('POST', '/api/admin/media/items/update', ['id' => $videoId, 'hidden' => true, 'scraped_name' => 'Hidden Movie']);
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['hidden'] ?? false) === true && ($r['json']['data']['scraped_name'] ?? '') === 'Hidden Movie', 'admin item update sets hidden/title', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/fs/media/list?media_type=video');
mcheck(($r['json']['data']['total'] ?? -1) === 1, 'hidden item excluded from public list', $r['json'] ?? $r['body']);
$r = mapi('GET', '/api/admin/media/items?media_type=video');
mcheck(($r['json']['data']['total'] ?? -1) === 2, 'admin list still includes hidden item', $r['json'] ?? $r['body']);

$r = mapi('POST', '/api/admin/media/items/delete', ['id' => $videoId]);
$r = mapi('GET', '/api/fs/media/list?media_type=video');
mcheck(($r['json']['data']['total'] ?? -1) === 1 && ($r['json']['data']['content'][0]['file_name'] ?? '') === 'sample.MKV', 'delete item removes it from database, keeps sibling', $r['json'] ?? $r['body']);

$r = mapi('POST', '/api/admin/media/scan_paths/delete', ['id' => $mPath]);
$r = mapi('GET', '/api/fs/media/list?media_type=music');
mcheck(($r['json']['data']['total'] ?? -1) === 0, 'deleting scan path deletes its items', $r['json'] ?? $r['body']);

@unlink($fixture . '/video/sample.MKV');
$r = mapi('POST', '/api/admin/media/delete_invalid');
$r2 = mapi('GET', '/api/fs/media/list?media_type=video');
mcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['deleted'] ?? -1) === 1 && ($r2['json']['data']['total'] ?? -1) === 0, 'delete_invalid removes items whose backing file disappeared', $r['json'] ?? $r['body']);

mapi('POST', '/api/admin/media/scan_paths/clear');
mapi('POST', '/api/admin/media/clear');
mapi('POST', '/api/admin/setting/save', [['key' => 'media_enabled', 'value' => 'false']]);
foreach (mapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/media') {
        mapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
mrm($fixture);
mcheck(!is_dir($fixture), 'cleanup complete');
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
