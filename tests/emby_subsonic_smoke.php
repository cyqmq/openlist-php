<?php

declare(strict_types=1);

/**
 * End-to-end test for minimal Emby (/@emby) and Subsonic (/@rest) APIs.
 * Usage: php tests/emby_subsonic_smoke.php [base] [admin_password]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-emby-fixture';

$passed = 0;
$failed = 0;
function echeck(bool $cond, string $label, mixed $debug = null): void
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
function ereq(string $method, string $url, mixed $json = null, array $headers = [], bool $follow = false): array
{
    $ch = curl_init($url);
    $rh = [];
    $list = [];
    foreach ($headers as $k => $v) {
        $list[] = "$k: $v";
    }
    if ($json !== null) {
        $list[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $list,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
            $p = strpos($line, ':');
            if ($p !== false) {
                $rh[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'headers' => $rh, 'body' => (string) $body, 'json' => json_decode((string) $body, true)];
}
function eapi(string $method, string $path, mixed $json = null): array
{
    global $base, $token;
    return ereq($method, $base . $path, $json, ['Authorization' => $token]);
}
function erm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? erm($p) : @unlink($p);
    }
    @rmdir($dir);
}

$login = ereq('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
echeck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}

// Fixture + storage + scan
erm($fixture);
mkdir($fixture . '/video', 0777, true);
mkdir($fixture . '/music', 0777, true);
file_put_contents($fixture . '/video/movie.mp4', 'fake emby movie bytes');
file_put_contents($fixture . '/music/song.mp3', 'fake subsonic song bytes');
foreach (eapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/media') {
        eapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
eapi('POST', '/api/admin/storage/create', ['mount_path' => '/media', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
eapi('POST', '/api/admin/media/scan_paths/clear');
eapi('POST', '/api/admin/media/clear');
eapi('POST', '/api/admin/media/scan_paths/create', ['media_type' => 'video', 'name' => 'Movies', 'path' => '/media/video']);
eapi('POST', '/api/admin/media/scan_paths/create', ['media_type' => 'music', 'name' => 'Music', 'path' => '/media/music']);
eapi('POST', '/api/admin/setting/save', [['key' => 'media_enabled', 'value' => 'false'], ['key' => 'media_emby_enabled', 'value' => 'false'], ['key' => 'media_subsonic_enabled', 'value' => 'false']]);
eapi('POST', '/api/admin/media/scan/start', []);

$r = ereq('GET', $base . '/@emby/System/Info/Public');
echeck($r['status'] === 404, 'Emby API disabled by default (404)', $r['body']);
$r = ereq('GET', $base . '/@rest/ping.view?f=json');
echeck(($r['json']['subsonic-response']['status'] ?? '') === 'failed', 'Subsonic API disabled by default', $r['json'] ?? $r['body']);

eapi('POST', '/api/admin/setting/save', [
    ['key' => 'media_enabled', 'value' => 'true'],
    ['key' => 'media_emby_enabled', 'value' => 'true'],
    ['key' => 'media_subsonic_enabled', 'value' => 'true'],
]);
$r = ereq('GET', $base . '/api/public/media_status');
echeck(($r['json']['data']['enabled'] ?? false) === true && ($r['json']['data']['emby_enabled'] ?? false) === true && ($r['json']['data']['subsonic_enabled'] ?? false) === true, 'media_status reflects emby/subsonic switches', $r['json'] ?? $r['body']);

echo "== Emby API ==\n";
$r = ereq('GET', $base . '/@emby/System/Info/Public');
echeck($r['status'] === 200 && ($r['json']['Version'] ?? '') === '4.8.0' && ($r['json']['ServerName'] ?? '') !== '', 'Emby public system info', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/System/Ping');
echeck($r['status'] === 200 && trim($r['body']) === 'Emby Server', 'Emby System/Ping returns Emby Server text', $r['body']);
$r = ereq('GET', $base . '/@emby/System/Endpoint');
echeck($r['status'] === 200 && ($r['json']['IsLocal'] ?? false) === true && ($r['json']['IsInNetwork'] ?? false) === true, 'Emby System/Endpoint reports local loopback request', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/Users/Public');
$pubUsers = $r['json'] ?? [];
$pubAdmin = null;
foreach ($pubUsers as $pu) {
    if (($pu['Name'] ?? '') === 'admin') {
        $pubAdmin = $pu;
    }
}
echeck($r['status'] === 200 && $pubAdmin !== null && ($pubAdmin['Policy']['EnableMediaPlayback'] ?? false) === true
    && ($pubAdmin['Policy']['IsAdministrator'] ?? false) === true && is_array($pubAdmin['Configuration'] ?? null),
    'Emby Users/Public returns complete UserDto with Policy and Configuration', $r['json'] ?? $r['body']);
$r = ereq('POST', $base . '/@emby/Users/AuthenticateByName', ['Username' => 'admin', 'Pw' => 'wrong-password']);
echeck($r['status'] === 401, 'Emby login with wrong password returns 401', $r['json'] ?? $r['body']);
$r = ereq('POST', $base . '/@emby/Users/AuthenticateByName', ['Username' => 'admin', 'Pw' => $adminPassword], ['X-Emby-Authorization' => 'MediaBrowser Client="EmbyTest", Device="TestDevice", DeviceId="dev-1", Version="4.8.0"']);
$embyToken = (string) ($r['json']['AccessToken'] ?? '');
echeck($r['status'] === 200 && strlen($embyToken) === 48 && ctype_xdigit($embyToken) && ($r['json']['User']['Name'] ?? '') === 'admin'
    && ($r['json']['User']['Policy']['EnableMediaPlayback'] ?? false) === true && ($r['json']['User']['IsAdministrator'] ?? false) === true,
    'Emby AuthenticateByName issues persisted 48-hex device token and complete UserDto', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/Users/Me', null, ['X-Emby-Token' => $embyToken]);
echeck($r['status'] === 200 && ($r['json']['Name'] ?? '') === 'admin' && ($r['json']['Id'] ?? '') === '1', 'Emby Users/Me returns current user DTO', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/Users/Query', null, ['X-Emby-Token' => $embyToken]);
echeck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? 0) >= 1 && count($r['json']['Items'] ?? []) === ($r['json']['TotalRecordCount'] ?? -1), 'Emby Users/Query returns paged user list', $r['json'] ?? $r['body']);
$guid = md5('openlist-emby-id:user-1');
$r = ereq('GET', $base . '/@emby/Users/' . $guid, null, ['X-Emby-Token' => $embyToken]);
echeck($r['status'] === 200 && ($r['json']['Name'] ?? '') === 'admin', 'Emby Users/{Go-style GUID} resolves user', $r['json'] ?? $r['body']);

$r = ereq('GET', $base . '/@emby/Users', null, ['X-Emby-Token' => $embyToken]);
echeck($r['status'] === 200 && count($r['json'] ?? []) >= 1 && ($r['json'][0]['Name'] ?? '') === 'admin', 'Emby Users list with X-Emby-Token', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/System/Info', null, ['X-Emby-Token' => $embyToken]);
echeck($r['status'] === 200 && ($r['json']['Id'] ?? '') === 'openlist-phpos' && ($r['json']['Version'] ?? '') === '4.8.0'
    && ($r['json']['HasPendingRestart'] ?? true) === false && ($r['json']['SystemArchitecture'] ?? '') !== '',
    'Emby authenticated System/Info returns full server info fields', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/Sessions', null, ['X-Emby-Token' => $embyToken]);
$sessions = $r['json'] ?? [];
$dev1 = null;
foreach ($sessions as $se) {
    if (($se['DeviceId'] ?? '') === 'dev-1') {
        $dev1 = $se;
    }
}
echeck($r['status'] === 200 && $dev1 !== null && ($dev1['UserName'] ?? '') === 'admin' && ($dev1['Client'] ?? '') === 'EmbyTest'
    && str_starts_with((string) ($dev1['Id'] ?? ''), 'emby-1-') && is_array($dev1['PlayState'] ?? null),
    'Emby GET Sessions lists persisted device session with client metadata', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/ScheduledTasks', null, ['X-Emby-Token' => $embyToken]);
echeck($r['status'] === 200 && $r['json'] === [], 'Emby ScheduledTasks returns empty list', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/Users/1/Settings', null, ['X-Emby-Token' => $embyToken]);
echeck($r['status'] === 200 && ($r['json']['HomeSections'] ?? null) === [], 'Emby user Settings returns HomeSections', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/DisplayPreferences/home', null, ['X-Emby-Token' => $embyToken]);
echeck($r['status'] === 200 && ($r['json']['SortBy'] ?? '') === 'SortName' && ($r['json']['Client'] ?? '') === 'emby', 'Emby DisplayPreferences returns defaults', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/Users/1/Views', null, ['X-Emby-Token' => $embyToken]);
echeck($r['status'] === 200 && ($r['json']['Items'][0]['Id'] ?? '') === 'media', 'Emby user Views returns Media Library view', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/Users/1/Items/Latest?Limit=1', null, ['X-Emby-Token' => $embyToken]);
echeck($r['status'] === 200 && count($r['json'] ?? []) === 1, 'Emby Items/Latest honors Limit', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/Items?api_key=' . rawurlencode($embyToken));
$items = $r['json']['Items'] ?? [];
$movie = null;
foreach ($items as $it) {
    if (($it['Type'] ?? '') === 'Movie') {
        $movie = $it;
    }
}
echeck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? 0) === 2 && $movie !== null && ($movie['Name'] ?? '') === 'movie', 'Emby Items lists scanned video + music items', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/Items/Counts', null, ['X-Emby-Token' => $embyToken]);
echeck($r['status'] === 200 && ($r['json']['MovieCount'] ?? -1) === 1 && ($r['json']['SongCount'] ?? -1) === 1 && ($r['json']['BookCount'] ?? -1) === 0, 'Emby Items/Counts summarizes library types', $r['json'] ?? $r['body']);

$movieId = (string) ($movie['Id'] ?? '0');
$r = ereq('GET', $base . '/@emby/Items/' . $movieId . '?api_key=' . rawurlencode($embyToken));
echeck($r['status'] === 200 && ($r['json']['Name'] ?? '') === 'movie' && ($r['json']['MediaSources'][0]['Container'] ?? '') === 'mp4', 'Emby item detail returns MediaSources', $r['json'] ?? $r['body']);
$r = ereq('POST', $base . '/@emby/Items/' . $movieId . '/PlaybackInfo?api_key=' . rawurlencode($embyToken), []);
$streamUrl = (string) ($r['json']['MediaSources'][0]['DirectStreamUrl'] ?? '');
$dl = $streamUrl !== '' ? ereq('GET', $streamUrl, null, [], true) : null;
echeck($r['status'] === 200 && str_contains($streamUrl, '/p/media/video/movie.mp4?sign=') && $dl !== null && $dl['body'] === 'fake emby movie bytes', 'Emby PlaybackInfo returns signed DirectStreamUrl that streams file', ['resp' => $r['json'] ?? $r['body'], 'url' => $streamUrl]);
$r = ereq('GET', $base . '/@emby/Videos/' . $movieId . '/stream?api_key=' . rawurlencode($embyToken));
echeck($r['status'] === 302 && str_contains((string) ($r['headers']['location'] ?? ''), '/p/media/video/movie.mp4?sign='), 'Emby Videos/{id}/stream redirects to signed /p URL', $r['headers']);
$r = ereq('GET', $base . '/@emby/Videos/' . $movieId . '/stream?api_key=' . rawurlencode($embyToken), null, [], true);
echeck($r['status'] === 200 && $r['body'] === 'fake emby movie bytes', 'following Emby stream redirect downloads file', $r['status']);
$r = ereq('GET', $base . '/@emby/Items?api_key=invalid-token');
echeck($r['status'] === 401, 'Emby rejects invalid token with 401', $r['json'] ?? $r['body']);

echo "== Subsonic API ==\n";
$r = ereq('GET', $base . '/@rest/ping.view?f=json');
echeck(($r['json']['subsonic-response']['status'] ?? '') === 'ok' && ($r['json']['subsonic-response']['version'] ?? '') === '1.16.1' && ($r['json']['subsonic-response']['openSubsonic'] ?? false) === true, 'Subsonic ping (JSON) without auth', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@rest/ping.view');
echeck(str_contains($r['body'], '<subsonic-response') && str_contains($r['body'], 'status="ok"'), 'Subsonic ping defaults to XML', $r['body']);
$q = 'u=admin&p=' . rawurlencode($adminPassword) . '&f=json';
$r = ereq('GET', $base . '/@rest/getMusicFolders.view?' . $q);
echeck(($r['json']['subsonic-response']['status'] ?? '') === 'ok' && ($r['json']['subsonic-response']['musicFolders']['musicFolder'][0]['name'] ?? '') === 'Music', 'Subsonic getMusicFolders returns music scan path', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@rest/ping.view?u=admin&p=wrong&f=json');
echeck(($r['json']['subsonic-response']['status'] ?? '') === 'failed' && ($r['json']['subsonic-response']['error']['code'] ?? 0) === 40, 'Subsonic wrong password returns failed code 40', $r['json'] ?? $r['body']);

$r = ereq('GET', $base . '/@rest/getAlbumList2.view?' . $q);
$albums = $r['json']['subsonic-response']['albumList2']['album'] ?? [];
$albumId = (string) ($albums[0]['id'] ?? '');
echeck(($r['json']['subsonic-response']['status'] ?? '') === 'ok' && count($albums) === 1 && ($albums[0]['name'] ?? '') === 'music' && ($albums[0]['songCount'] ?? 0) === 1, 'Subsonic getAlbumList2 groups music items by folder', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@rest/getArtists.view?' . $q);
echeck(($r['json']['subsonic-response']['artists']['index'][0]['name'] ?? '') === '#', 'Subsonic getArtists returns index', $r['json'] ?? $r['body']);

$r = ereq('GET', $base . '/api/fs/media/list?media_type=music', null, ['Authorization' => $token]);
$songId = (string) ($r['json']['data']['content'][0]['id'] ?? '0');
$r = ereq('GET', $base . '/@rest/getSong.view?' . $q . '&id=' . $songId);
echeck(($r['json']['subsonic-response']['song']['title'] ?? '') === 'song' && ($r['json']['subsonic-response']['song']['suffix'] ?? '') === 'mp3', 'Subsonic getSong returns song metadata', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@rest/stream.view?' . $q . '&id=' . $songId);
echeck($r['status'] === 302 && str_contains((string) ($r['headers']['location'] ?? ''), '/p/media/music/song.mp3?sign='), 'Subsonic stream redirects to signed /p URL', $r['headers']);
$r = ereq('GET', $base . '/@rest/stream.view?' . $q . '&id=' . $songId, null, [], true);
echeck($r['status'] === 200 && $r['body'] === 'fake subsonic song bytes', 'following Subsonic stream redirect downloads file', $r['status']);
$r = ereq('GET', $base . '/@rest/star.view?' . $q . '&id=' . $songId);
echeck(($r['json']['subsonic-response']['status'] ?? '') === 'ok', 'Subsonic star marks favorite', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@rest/getStarred2.view?' . $q);
echeck(count($r['json']['subsonic-response']['starred2']['song'] ?? []) === 1, 'Subsonic getStarred2 lists starred song', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@rest/scrobble.view?' . $q . '&id=' . $songId . '&submission=true');
echeck(($r['json']['subsonic-response']['status'] ?? '') === 'ok', 'Subsonic scrobble recorded', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@rest/getScanStatus.view?' . $q);
echeck(($r['json']['subsonic-response']['scanStatus']['count'] ?? -1) === 1, 'Subsonic getScanStatus returns media count', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@rest/getRandomSongs.view?' . $q . '&limit=5&size=5');
echeck(count($r['json']['subsonic-response']['randomSongs']['song'] ?? []) === 1 && ($r['json']['subsonic-response']['randomSongs']['song'][0]['title'] ?? '') === 'song', 'Subsonic getRandomSongs returns songs', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@rest/getMusicDirectory.view?' . $q . '&id=' . rawurlencode($albumId));
echeck(($r['json']['subsonic-response']['directory']['name'] ?? '') === 'music' && count($r['json']['subsonic-response']['directory']['child'] ?? []) === 1, 'Subsonic getMusicDirectory lists album songs', $r['json'] ?? $r['body']);

echo "== Emby resume / favorites ==\n";
$r = ereq('POST', $base . '/@emby/Users/1/PlayingItems/' . $movieId . '?api_key=' . rawurlencode($embyToken), ['PositionTicks' => 1234]);
echeck($r['status'] === 200, 'Emby PlayingItems saves playback position', $r['status']);
$r = ereq('GET', $base . '/@emby/Users/1/Items/Resume?api_key=' . rawurlencode($embyToken));
echeck($r['status'] === 200 && count($r['json']['Items'] ?? []) === 1 && ($r['json']['Items'][0]['Id'] ?? '') === $movieId, 'Emby Resume lists in-progress item', $r['json'] ?? $r['body']);
$r = ereq('POST', $base . '/@emby/Users/1/FavoriteItems/' . $movieId . '?api_key=' . rawurlencode($embyToken));
echeck($r['status'] === 200 && ($r['json']['IsFavorite'] ?? false) === true, 'Emby FavoriteItems marks item favorite', $r['json'] ?? $r['body']);
$r = ereq('DELETE', $base . '/@emby/Users/1/FavoriteItems/' . $movieId . '?api_key=' . rawurlencode($embyToken));
echeck($r['status'] === 200 && ($r['json']['IsFavorite'] ?? true) === false, 'Emby DELETE FavoriteItems removes favorite', $r['json'] ?? $r['body']);

echo "== Emby device token lifecycle ==\n";
$r = ereq('POST', $base . '/@emby/Users/1/Authenticate', ['Pw' => $adminPassword], ['X-Emby-Authorization' => 'MediaBrowser Client="Legacy", Device="OldTV", DeviceId="dev-2", Version="4.8.0"']);
$legacyToken = (string) ($r['json']['AccessToken'] ?? '');
echeck($r['status'] === 200 && strlen($legacyToken) === 48 && ctype_xdigit($legacyToken) && $legacyToken !== $embyToken, 'Emby legacy Authenticate by numeric user id issues a second device token', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/Users', null, ['X-Emby-Token' => $legacyToken]);
echeck($r['status'] === 200 && count($r['json'] ?? []) >= 1, 'device token authenticates Emby API', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/Sessions', null, ['X-Emby-Token' => $embyToken]);
$hasDev1 = false;
$hasDev2 = false;
foreach ($r['json'] ?? [] as $se) {
    if (($se['DeviceId'] ?? '') === 'dev-1') {
        $hasDev1 = true;
    }
    if (($se['DeviceId'] ?? '') === 'dev-2') {
        $hasDev2 = true;
    }
}
echeck($hasDev1 && $hasDev2, 'GET Sessions includes both logged-in devices', $r['json'] ?? $r['body']);
$r = ereq('POST', $base . '/@emby/Sessions/Logout', [], ['X-Emby-Token' => $legacyToken]);
echeck($r['status'] === 204, 'POST Sessions/Logout returns 204', $r);
$r = ereq('GET', $base . '/@emby/Users', null, ['X-Emby-Token' => $legacyToken]);
echeck($r['status'] === 401, 'logged-out device token is rejected afterwards', $r['json'] ?? $r['body']);
$r = ereq('GET', $base . '/@emby/Sessions', null, ['X-Emby-Token' => $embyToken]);
$hasDev1 = false;
$hasDev2 = false;
foreach ($r['json'] ?? [] as $se) {
    if (($se['DeviceId'] ?? '') === 'dev-1') {
        $hasDev1 = true;
    }
    if (($se['DeviceId'] ?? '') === 'dev-2') {
        $hasDev2 = true;
    }
}
echeck($hasDev1 && !$hasDev2, 'logout removes only the matching device session', $r['json'] ?? $r['body']);

// Cleanup
eapi('POST', '/api/admin/media/scan_paths/clear');
eapi('POST', '/api/admin/media/clear');
eapi('POST', '/api/admin/setting/save', [
    ['key' => 'media_enabled', 'value' => 'false'],
    ['key' => 'media_emby_enabled', 'value' => 'false'],
    ['key' => 'media_subsonic_enabled', 'value' => 'false'],
]);
foreach (eapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/media') {
        eapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
erm($fixture);
echeck(!is_dir($fixture), 'cleanup complete');
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
