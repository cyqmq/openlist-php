<?php

declare(strict_types=1);

/**
 * End-to-end test for Emby's Series/Season/Episode, MusicAlbum/MusicArtist and
 * Playlist model backed by the lightweight media library.
 * Usage: php tests/emby_media_model_smoke.php [base] [admin_password]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-emby-media-fixture';

$passed = 0;
$failed = 0;
function ncheck(bool $cond, string $label, mixed $debug = null): void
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
function nreq(string $method, string $url, mixed $json = null, array $headers = [], bool $follow = false): array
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
function napi(string $method, string $path, mixed $json = null): array
{
    global $base, $token;
    return nreq($method, $base . $path, $json, ['Authorization' => $token]);
}
function neapi(string $method, string $path, mixed $json = null, bool $follow = false): array
{
    global $base, $embyToken;
    return nreq($method, $base . $path, $json, ['X-Emby-Token' => $embyToken], $follow);
}
function nrm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? nrm($p) : @unlink($p);
    }
    @rmdir($dir);
}
function nfind(array $items, string $key, string $value): ?array
{
    foreach ($items as $it) {
        if ((string) ($it[$key] ?? '') === $value) {
            return $it;
        }
    }
    return null;
}
function nhasType(array $items, string $type): bool
{
    foreach ($items as $it) {
        if (($it['Type'] ?? '') === $type) {
            return true;
        }
    }
    return false;
}

$login = nreq('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
ncheck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}

// Fixture
nrm($fixture);
mkdir($fixture . '/video', 0777, true);
mkdir($fixture . '/tv/My Show/Season 01', 0777, true);
mkdir($fixture . '/tvtag/Show Fallback', 0777, true);
mkdir($fixture . '/music/album', 0777, true);
file_put_contents($fixture . '/video/movie.mp4', 'fake media movie bytes');
file_put_contents($fixture . '/tv/My Show/Season 01/My Show - S01E01 - Pilot.mp4', 'episode one bytes');
file_put_contents($fixture . '/tv/My Show/Season 01/My Show - S01E02 - Second.mp4', 'episode two bytes');
file_put_contents($fixture . '/tvtag/Show Fallback/pilot.mp4', 'fallback one bytes');
file_put_contents($fixture . '/tvtag/Show Fallback/second.mp4', 'fallback two bytes');
file_put_contents($fixture . '/music/album/one.mp3', 'fake audio one');
file_put_contents($fixture . '/music/album/two.mp3', 'fake audio two');

foreach (napi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/media') {
        napi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
napi('POST', '/api/admin/storage/create', ['mount_path' => '/media', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
napi('POST', '/api/admin/media/scan_paths/clear');
napi('POST', '/api/admin/media/clear');
napi('POST', '/api/admin/media/scan_paths/create', ['media_type' => 'video', 'name' => 'Movies', 'path' => '/media/video']);
napi('POST', '/api/admin/media/scan_paths/create', ['media_type' => 'video', 'name' => 'TV Shows', 'path' => '/media/tv']);
napi('POST', '/api/admin/media/scan_paths/create', ['media_type' => 'video', 'name' => 'Fallback TV', 'path' => '/media/tvtag', 'type_tag' => 'tv']);
napi('POST', '/api/admin/media/scan_paths/create', ['media_type' => 'music', 'name' => 'Music', 'path' => '/media/music']);
napi('POST', '/api/admin/setting/save', [
    ['key' => 'media_enabled', 'value' => 'false'],
    ['key' => 'media_emby_enabled', 'value' => 'false'],
    ['key' => 'media_subsonic_enabled', 'value' => 'false'],
]);
$r = napi('POST', '/api/admin/media/scan/start', []);
ncheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['scanned'] ?? -1) === 7 && ($r['json']['data']['total'] ?? -1) === 7, 'scan indexes movie + 4 episodes + 2 music tracks', $r['json'] ?? $r['body']);
napi('POST', '/api/admin/setting/save', [
    ['key' => 'media_enabled', 'value' => 'true'],
    ['key' => 'media_emby_enabled', 'value' => 'true'],
    ['key' => 'media_subsonic_enabled', 'value' => 'true'],
]);

$r = nreq('POST', $base . '/@emby/Users/AuthenticateByName', ['Username' => 'admin', 'Pw' => $adminPassword], ['X-Emby-Authorization' => 'MediaBrowser Client="ModelTest", Device="TestDevice", DeviceId="model-dev-1", Version="4.8.0"']);
$embyToken = (string) ($r['json']['AccessToken'] ?? '');
ncheck($r['status'] === 200 && $embyToken !== '', 'Emby login for media model test', $r['json'] ?? $r['body']);
if ($embyToken === '') {
    exit(1);
}

// Clean any pre-existing Subsonic/Emby playlists so counts start from zero.
$subAuth = 'u=admin&p=' . rawurlencode($adminPassword) . '&f=json';
$existingPl = nreq('GET', $base . '/@rest/getPlaylists?' . $subAuth)['json']['subsonic-response']['playlists']['playlist'] ?? [];
foreach ($existingPl as $pl) {
    nreq('GET', $base . '/@rest/deletePlaylist?' . $subAuth . '&id=' . (int) ($pl['id'] ?? 0));
}

echo "== Music metadata via admin update ==\n";
$adminMusic = napi('GET', '/api/admin/media/items?media_type=music&page=1&page_size=100')['json']['data']['content'] ?? [];
$oneId = (int) (nfind($adminMusic, 'file_name', 'one.mp3')['id'] ?? 0);
$twoId = (int) (nfind($adminMusic, 'file_name', 'two.mp3')['id'] ?? 0);
ncheck($oneId > 0 && $twoId > 0, 'scanned music tracks found through admin API', $adminMusic);
$u1 = napi('POST', '/api/admin/media/items/update', ['id' => $oneId, 'title' => 'Track One', 'album' => 'Test Album', 'album_artist' => 'Test Artist', 'artist' => 'Test Artist', 'genre' => 'Rock']);
$u2 = napi('POST', '/api/admin/media/items/update', ['id' => $twoId, 'title' => 'Track Two', 'album' => 'Test Album', 'album_artist' => 'Test Artist', 'artist' => 'Test Artist', 'genre' => 'Rock']);
ncheck(($u1['json']['code'] ?? 0) === 200 && ($u2['json']['code'] ?? 0) === 200, 'admin item update sets album/album_artist metadata', [$u1['json'] ?? null, $u2['json'] ?? null]);

echo "== Series / Season / Episode ==\n";
$r = neapi('GET', '/@emby/Items?IncludeItemTypes=Series');
$seriesItems = $r['json']['Items'] ?? [];
$myShow = nfind($seriesItems, 'Name', 'My Show');
$fallbackShow = nfind($seriesItems, 'Name', 'Show Fallback');
$myShowSeriesId = (string) ($myShow['Id'] ?? '');
$fallbackSeriesId = (string) ($fallbackShow['Id'] ?? '');
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 2 && $myShow !== null && $fallbackShow !== null, 'Items?IncludeItemTypes=Series lists inferred + type_tag series', $r['json'] ?? $r['body']);
ncheck((bool) preg_match('/^91\d{10}$/', $myShowSeriesId) && $myShowSeriesId !== $fallbackSeriesId, 'Series uses deterministic 12-digit 91-prefixed synthetic ID', [$myShowSeriesId, $fallbackSeriesId]);
ncheck((int) ($myShow['ChildCount'] ?? 0) === 2 && ($myShow['Type'] ?? '') === 'Series' && ($myShow['IsFolder'] ?? false) === true, 'Series DTO has Type/IsFolder/ChildCount', $myShow);
ncheck((int) ($fallbackShow['ChildCount'] ?? 0) === 2 && (bool) preg_match('/^91\d{10}$/', $fallbackSeriesId) && $fallbackSeriesId !== $myShowSeriesId, 'type_tag=tv folder fallback yields another Series with 2 episodes', $fallbackShow);

$r = neapi('GET', '/@emby/Shows/' . $myShowSeriesId);
ncheck($r['status'] === 200 && ($r['json']['Id'] ?? '') === $myShowSeriesId && ($r['json']['Name'] ?? '') === 'My Show' && ($r['json']['Type'] ?? '') === 'Series' && ($r['json']['ChildCount'] ?? 0) === 2, 'GET /Shows/{syntheticSeriesId} returns real Series', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Shows/' . $myShowSeriesId . '/Seasons');
$seasons = $r['json']['Items'] ?? [];
$season = $seasons[0] ?? null;
$seasonId = (string) ($season['Id'] ?? '');
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 1 && $season !== null && ($season['Type'] ?? '') === 'Season' && ($season['Name'] ?? '') === 'Season 1' && (int) ($season['IndexNumber'] ?? -1) === 1 && ($season['SeriesId'] ?? '') === $myShowSeriesId && ($season['ParentId'] ?? '') === $myShowSeriesId && (int) ($season['ChildCount'] ?? 0) === 2, 'Shows/{id}/Seasons returns Season 1 with ChildCount 2', $r['json'] ?? $r['body']);
ncheck((bool) preg_match('/^92\d{10}$/', $seasonId), 'Season uses deterministic 12-digit 92-prefixed synthetic ID', $seasonId);

$r = neapi('GET', '/@emby/Shows/' . $myShowSeriesId . '/Episodes');
$episodes = $r['json']['Items'] ?? [];
$ep1 = $episodes[0] ?? null;
$ep2 = $episodes[1] ?? null;
$ep1Id = (string) ($ep1['Id'] ?? '');
$ep2Id = (string) ($ep2['Id'] ?? '');
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 2 && $ep1 !== null && $ep2 !== null
    && ($ep1['Type'] ?? '') === 'Episode' && ($ep1['Name'] ?? '') === 'Pilot' && (int) ($ep1['IndexNumber'] ?? 0) === 1
    && ($ep1['SeriesName'] ?? '') === 'My Show' && ($ep1['SeriesId'] ?? '') === $myShowSeriesId
    && ($ep1['SeasonId'] ?? '') === $seasonId && ($ep1['ParentId'] ?? '') === $seasonId && (int) ($ep1['ParentIndexNumber'] ?? -1) === 1
    && ($ep2['Name'] ?? '') === 'Second' && (int) ($ep2['IndexNumber'] ?? 0) === 2, 'Shows/{id}/Episodes returns ordered Episode DTOs with Series/Season links', $r['json'] ?? $r['body']);
ncheck($ep1Id !== '' && ctype_digit($ep1Id) && $ep1Id !== $ep2Id && $ep1Id !== $myShowSeriesId && (int) $ep1Id < 900000000000, 'Episode IDs are underlying numeric media item IDs', [$ep1Id, $ep2Id]);

$r = neapi('GET', '/@emby/Shows/' . $myShowSeriesId . '/Episodes?Season=1');
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 2, 'Shows/{id}/Episodes?Season=1 filters season', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Shows/' . $myShowSeriesId . '/Episodes?Season=2');
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 0 && ($r['json']['Items'] ?? null) === [], 'Shows/{id}/Episodes?Season=2 returns empty', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Shows/' . $myShowSeriesId . '/Episodes?SeasonId=' . $seasonId);
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 2 && ($r['json']['Items'][0]['Id'] ?? '') === $ep1Id, 'Shows/{id}/Episodes?SeasonId filters by synthetic season', $r['json'] ?? $r['body']);

$r = neapi('GET', '/@emby/Shows/' . $fallbackSeriesId . '/Episodes');
$fbEps = $r['json']['Items'] ?? [];
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 2 && (int) ($fbEps[0]['IndexNumber'] ?? 0) === 1 && (int) ($fbEps[1]['IndexNumber'] ?? 0) === 2 && ($fbEps[0]['SeriesName'] ?? '') === 'Show Fallback', 'type_tag=tv markerless files get sequential Season 1 episodes', $r['json'] ?? $r['body']);

$r = neapi('GET', '/@emby/Items/' . $myShowSeriesId);
ncheck($r['status'] === 200 && ($r['json']['Type'] ?? '') === 'Series' && ($r['json']['Name'] ?? '') === 'My Show', 'GET /Items/{seriesId} resolves synthetic Series', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items/' . $seasonId);
ncheck($r['status'] === 200 && ($r['json']['Type'] ?? '') === 'Season' && ($r['json']['SeriesId'] ?? '') === $myShowSeriesId, 'GET /Items/{seasonId} resolves synthetic Season', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items/' . $ep1Id);
ncheck($r['status'] === 200 && ($r['json']['Type'] ?? '') === 'Episode' && ($r['json']['Name'] ?? '') === 'Pilot' && ($r['json']['SeriesId'] ?? '') === $myShowSeriesId, 'GET /Items/{episodeId} returns Episode DTO', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Users/1/Items/' . $ep1Id);
ncheck($r['status'] === 200 && ($r['json']['Type'] ?? '') === 'Episode' && ($r['json']['Id'] ?? '') === $ep1Id, 'GET /Users/{uid}/Items/{episodeId} returns Episode DTO', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Shows/919999999999');
ncheck($r['status'] === 404, 'unknown synthetic Series ID returns 404', $r['json'] ?? $r['body']);

$r = neapi('GET', '/@emby/Items/' . $myShowSeriesId . '/Children');
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 1 && ($r['json']['Items'][0]['Type'] ?? '') === 'Season' && ($r['json']['Items'][0]['Id'] ?? '') === $seasonId, 'Items/{seriesId}/Children returns seasons', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Users/1/Items/' . $seasonId . '/Children');
$children = $r['json']['Items'] ?? [];
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 2 && ($children[0]['Id'] ?? '') === $ep1Id && ($children[1]['Id'] ?? '') === $ep2Id && ($children[0]['Type'] ?? '') === 'Episode', 'Users/{uid}/Items/{seasonId}/Children returns ordered episodes', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items?ParentId=' . $myShowSeriesId);
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 1 && ($r['json']['Items'][0]['Type'] ?? '') === 'Season', 'Items?ParentId={seriesId} returns seasons', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items?ParentId=' . $myShowSeriesId . '&IncludeItemTypes=Episode');
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 2 && ($r['json']['Items'][0]['Name'] ?? '') === 'Pilot', 'Items?ParentId={seriesId}&IncludeItemTypes=Episode returns episodes', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items?ParentId=' . $seasonId);
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 2 && ($r['json']['Items'][0]['Id'] ?? '') === $ep1Id, 'Items?ParentId={seasonId} returns episodes', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items?IncludeItemTypes=Season&SeriesId=' . $myShowSeriesId);
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 1 && ($r['json']['Items'][0]['Id'] ?? '') === $seasonId, 'Items?IncludeItemTypes=Season&SeriesId filters seasons', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items?IncludeItemTypes=Episode&SeriesId=' . $myShowSeriesId . '&SeasonId=' . $seasonId);
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 2, 'Items?IncludeItemTypes=Episode&SeriesId&SeasonId filters episodes', $r['json'] ?? $r['body']);

echo "== Episode playback / progress / NextUp ==\n";
$r = neapi('POST', '/@emby/Items/' . $ep1Id . '/PlaybackInfo', []);
$streamUrl = (string) ($r['json']['MediaSources'][0]['DirectStreamUrl'] ?? '');
$dl = $streamUrl !== '' ? nreq('GET', $streamUrl, null, [], true) : null;
ncheck($r['status'] === 200 && str_contains($streamUrl, '/p/media/tv/My%20Show/Season%2001/My%20Show%20-%20S01E01%20-%20Pilot.mp4?sign=') && $dl !== null && $dl['body'] === 'episode one bytes', 'Episode PlaybackInfo maps to underlying video signed stream', ['resp' => $r['json'] ?? $r['body'], 'url' => $streamUrl]);
$r = neapi('GET', '/@emby/Videos/' . $ep1Id . '/stream');
ncheck($r['status'] === 302 && str_contains((string) ($r['headers']['location'] ?? ''), '/p/media/tv/My%20Show/Season%2001/My%20Show%20-%20S01E01%20-%20Pilot.mp4?sign='), 'Videos/{episodeId}/stream redirects to episode file', $r['headers']);
$r = neapi('GET', '/@emby/Videos/' . $ep1Id . '/stream', null, true);
ncheck($r['status'] === 200 && $r['body'] === 'episode one bytes', 'following episode stream redirect downloads episode bytes', $r['status']);

$r = neapi('GET', '/@emby/Shows/NextUp');
$nextItems = $r['json']['Items'] ?? [];
$nextMyShow = null;
foreach ($nextItems as $ni) {
    if (($ni['SeriesName'] ?? '') === 'My Show') {
        $nextMyShow = $ni;
    }
}
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 2 && $nextMyShow !== null && ($nextMyShow['Id'] ?? '') === $ep1Id && ($nextMyShow['Type'] ?? '') === 'Episode' && nfind($nextItems, 'SeriesName', 'Show Fallback') !== null, 'Shows/NextUp lists first unplayed episode per series', $r['json'] ?? $r['body']);

$r = neapi('POST', '/@emby/Users/1/PlayingItems/' . $ep1Id, ['PositionTicks' => 500]);
ncheck($r['status'] === 200, 'PlayingItems saves progress for episode media ID', $r['status']);
$r = neapi('GET', '/@emby/Users/1/Items/' . $ep1Id . '/UserData');
ncheck($r['status'] === 200 && ($r['json']['PlaybackPositionTicks'] ?? -1) === 500 && ($r['json']['Played'] ?? true) === false, 'UserData for episode reads saved progress from media_user_data', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Users/1/Items/Resume');
$resumeItems = $r['json']['Items'] ?? [];
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 1 && ($resumeItems[0]['Id'] ?? '') === $ep1Id && ($resumeItems[0]['Type'] ?? '') === 'Episode' && ($resumeItems[0]['SeriesName'] ?? '') === 'My Show' && ($resumeItems[0]['UserData']['PlaybackPositionTicks'] ?? 0) === 500, 'Resume includes in-progress episode with Series metadata', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Shows/NextUp');
$nextMyShow = null;
foreach ($r['json']['Items'] ?? [] as $ni) {
    if (($ni['SeriesName'] ?? '') === 'My Show') {
        $nextMyShow = $ni;
    }
}
ncheck($nextMyShow !== null && ($nextMyShow['Id'] ?? '') === $ep1Id, 'NextUp prefers in-progress episode for a series', $r['json'] ?? $r['body']);

$r = neapi('POST', '/@emby/Users/1/Items/' . $ep1Id . '/UserData', ['Played' => true]);
ncheck($r['status'] === 200 && ($r['json']['Played'] ?? false) === true && ($r['json']['PlaybackPositionTicks'] ?? -1) === 0, 'episode UserData marks played and resets position', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Shows/NextUp');
$nextMyShow = null;
foreach ($r['json']['Items'] ?? [] as $ni) {
    if (($ni['SeriesName'] ?? '') === 'My Show') {
        $nextMyShow = $ni;
    }
}
ncheck($nextMyShow !== null && ($nextMyShow['Id'] ?? '') === $ep2Id && ($nextMyShow['Name'] ?? '') === 'Second' && (int) ($nextMyShow['IndexNumber'] ?? 0) === 2, 'NextUp advances to episode 2 after episode 1 is played', $r['json'] ?? $r['body']);
$r = neapi('POST', '/@emby/Users/1/PlayedItems/' . $ep2Id);
$ud = neapi('GET', '/@emby/Users/1/Items/' . $ep2Id . '/UserData');
$nu = neapi('GET', '/@emby/Shows/NextUp');
$stillMyShow = false;
foreach ($nu['json']['Items'] ?? [] as $ni) {
    if (($ni['SeriesName'] ?? '') === 'My Show') {
        $stillMyShow = true;
    }
}
ncheck($r['status'] === 200 && ($ud['json']['Played'] ?? false) === true && !$stillMyShow && ($nu['json']['TotalRecordCount'] ?? -1) === 1, 'PlayedItems marks episode watched and removes finished series from NextUp', [$ud['json'] ?? null, $nu['json'] ?? null]);

echo "== Movies / item listing / counts ==\n";
$r = neapi('GET', '/@emby/Items?IncludeItemTypes=Movie');
$movies = $r['json']['Items'] ?? [];
$movie = $movies[0] ?? null;
$movieId = (string) ($movie['Id'] ?? '');
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 1 && $movie !== null && ($movie['Type'] ?? '') === 'Movie' && ($movie['Name'] ?? '') === 'movie' && $movieId !== '' && (int) $movieId < 900000000000, 'TV metadata does not turn movies into episodes (IncludeItemTypes=Movie)', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items?IncludeItemTypes=Episode');
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 4 && nhasType($r['json']['Items'] ?? [], 'Episode'), 'IncludeItemTypes=Episode returns all TV episodes', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items?IncludeItemTypes=Video');
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 5 && nhasType($r['json']['Items'] ?? [], 'Movie') && nhasType($r['json']['Items'] ?? [], 'Episode'), 'IncludeItemTypes=Video returns movie + episodes', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items');
$allTypes = array_map(static fn (array $it): string => (string) ($it['Type'] ?? ''), $r['json']['Items'] ?? []);
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 7 && in_array('Movie', $allTypes, true) && in_array('Episode', $allTypes, true) && in_array('Audio', $allTypes, true), 'unfiltered Items lists flat media rows (movie + episodes + audio)', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items/Counts');
ncheck($r['status'] === 200 && ($r['json']['MovieCount'] ?? -1) === 1 && ($r['json']['EpisodeCount'] ?? -1) === 4 && ($r['json']['SeriesCount'] ?? -1) === 2 && ($r['json']['SongCount'] ?? -1) === 2 && ($r['json']['AlbumCount'] ?? -1) === 1 && ($r['json']['ArtistCount'] ?? -1) === 1 && ($r['json']['BookCount'] ?? -1) === 0, 'Items/Counts reflects movie/episode/series/song/album/artist counts', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Shows/' . $movieId);
ncheck($r['status'] === 200 && ($r['json']['Id'] ?? '') === $movieId && ($r['json']['Name'] ?? '') === 'movie', 'Shows/{numeric movie id} fallback behavior preserved', $r['json'] ?? $r['body']);

echo "== Artists / Albums ==\n";
$r = neapi('GET', '/@emby/Items?IncludeItemTypes=MusicAlbum');
$albums = $r['json']['Items'] ?? [];
$album = $albums[0] ?? null;
$albumId = (string) ($album['Id'] ?? '');
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 1 && $album !== null && ($album['Type'] ?? '') === 'MusicAlbum' && ($album['Name'] ?? '') === 'Test Album' && (int) ($album['ChildCount'] ?? 0) === 2 && ($album['AlbumArtist'] ?? '') === 'Test Artist', 'Items?IncludeItemTypes=MusicAlbum returns real album', $r['json'] ?? $r['body']);
ncheck((bool) preg_match('/^93\d{10}$/', $albumId), 'MusicAlbum uses deterministic 12-digit 93-prefixed synthetic ID', $albumId);
$r = neapi('GET', '/@emby/Items?IncludeItemTypes=MusicArtist');
$artists = $r['json']['Items'] ?? [];
$artist = $artists[0] ?? null;
$artistId = (string) ($artist['Id'] ?? '');
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 1 && $artist !== null && ($artist['Type'] ?? '') === 'MusicArtist' && ($artist['Name'] ?? '') === 'Test Artist' && (int) ($artist['ChildCount'] ?? 0) === 1 && (int) ($artist['AlbumCount'] ?? 0) === 1, 'Items?IncludeItemTypes=MusicArtist returns real artist', $r['json'] ?? $r['body']);
ncheck((bool) preg_match('/^94\d{10}$/', $artistId), 'MusicArtist uses deterministic 12-digit 94-prefixed synthetic ID', $artistId);
$r = neapi('GET', '/@emby/Artists');
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 1 && ($r['json']['Items'][0]['Id'] ?? '') === $artistId && ($r['json']['StartIndex'] ?? -1) === 0 && array_key_exists('Items', $r['json'] ?? []), 'GET /Artists returns real artist list in Emby query shape', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Artists/AlbumArtists');
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 1 && ($r['json']['Items'][0]['Id'] ?? '') === $artistId, 'GET /Artists/AlbumArtists returns real album artists', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items/' . $albumId);
ncheck($r['status'] === 200 && ($r['json']['Type'] ?? '') === 'MusicAlbum' && ($r['json']['Name'] ?? '') === 'Test Album', 'GET /Items/{albumId} resolves MusicAlbum', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items/' . $albumId . '/Children');
$tracks = $r['json']['Items'] ?? [];
$trackOneId = (string) ($tracks[0]['Id'] ?? '');
$trackTwoId = (string) ($tracks[1]['Id'] ?? '');
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 2 && ($tracks[0]['Type'] ?? '') === 'Audio' && ($tracks[0]['Name'] ?? '') === 'Track One' && ($tracks[1]['Name'] ?? '') === 'Track Two', 'Items/{albumId}/Children returns ordered album tracks', $r['json'] ?? $r['body']);
ncheck(($tracks[0]['AlbumId'] ?? '') === $albumId && ($tracks[0]['Album'] ?? '') === 'Test Album' && ($tracks[0]['AlbumArtist'] ?? '') === 'Test Artist' && ($tracks[0]['ArtistItems'][0]['Id'] ?? '') === $artistId, 'Audio DTOs carry AlbumId/AlbumArtist/ArtistItems links', $tracks[0] ?? null);
$r = neapi('GET', '/@emby/Items?ParentId=' . $albumId);
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 2 && ($r['json']['Items'][0]['Id'] ?? '') === $trackOneId, 'Items?ParentId={albumId} returns album tracks', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items/' . $artistId . '/Children');
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 1 && ($r['json']['Items'][0]['Type'] ?? '') === 'MusicAlbum' && ($r['json']['Items'][0]['Id'] ?? '') === $albumId, 'Items/{artistId}/Children returns artist albums', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items?IncludeItemTypes=Audio&SearchTerm=' . rawurlencode('Track One'));
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 1 && ($r['json']['Items'][0]['Id'] ?? '') === $trackOneId, 'Items?IncludeItemTypes=Audio&SearchTerm filters tracks', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Audio/' . $trackOneId . '/stream');
$loc = (string) ($r['headers']['location'] ?? '');
ncheck($r['status'] === 302 && str_contains($loc, '/p/media/music/album/one.mp3?sign='), 'Audio/{trackId}/stream redirects to signed /p URL', $r['headers']);
$r = nreq('GET', $base . '/@emby/Audio/' . $trackOneId . '/stream', null, ['X-Emby-Token' => $embyToken], true);
ncheck($r['status'] === 200 && $r['body'] === 'fake audio one', 'following audio stream redirect downloads track bytes', $r['status']);

echo "== Playlists ==\n";
$r = nreq('GET', $base . '/@rest/createPlaylist?' . $subAuth . '&name=' . rawurlencode('Road') . '&songId=' . $trackOneId . ',' . $trackTwoId);
ncheck(($r['json']['subsonic-response']['status'] ?? '') === 'ok', 'Subsonic createPlaylist seeds playlist for Emby', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Playlists');
$pls = $r['json']['Items'] ?? [];
$pl = $pls[0] ?? null;
$playlistId = (string) ($pl['Id'] ?? '');
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 1 && $pl !== null && ($pl['Type'] ?? '') === 'Playlist' && ($pl['Name'] ?? '') === 'Road' && (int) ($pl['ChildCount'] ?? 0) === 2, 'GET /Playlists lists real playlist', $r['json'] ?? $r['body']);
ncheck((bool) preg_match('/^95\d{10}$/', $playlistId), 'Playlist uses deterministic 12-digit 95-prefixed synthetic ID', $playlistId);
$r = neapi('GET', '/@emby/Playlists/' . $playlistId);
ncheck($r['status'] === 200 && ($r['json']['Type'] ?? '') === 'Playlist' && ($r['json']['Name'] ?? '') === 'Road' && ($r['json']['Id'] ?? '') === $playlistId, 'GET /Playlists/{id} returns playlist detail', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Playlists/' . $playlistId . '/Items');
$plItems = $r['json']['Items'] ?? [];
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? -1) === 2 && ($plItems[0]['Id'] ?? '') === $trackOneId && ($plItems[1]['Id'] ?? '') === $trackTwoId && ($plItems[0]['Type'] ?? '') === 'Audio', 'Playlists/{id}/Items returns ordered playlist tracks', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items?IncludeItemTypes=Playlist');
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 1 && ($r['json']['Items'][0]['Id'] ?? '') === $playlistId, 'Items?IncludeItemTypes=Playlist returns playlist', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items/' . $playlistId . '/Children');
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 2 && ($r['json']['Items'][0]['Id'] ?? '') === $trackOneId, 'Items/{playlistId}/Children returns playlist tracks', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Playlists/959999999999');
ncheck($r['status'] === 404, 'unknown Playlist ID returns 404', $r['json'] ?? $r['body']);

echo "== Latest / Search / synthetic user data ==\n";
$r = neapi('GET', '/@emby/Users/1/Items/Latest?Limit=1');
ncheck($r['status'] === 200 && count($r['json'] ?? []) === 1, 'Items/Latest still honors Limit=1', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Users/1/Items/Latest?Limit=100');
$latest = $r['json'] ?? [];
ncheck($r['status'] === 200 && is_array($latest) && nhasType($latest, 'Series') && nhasType($latest, 'MusicAlbum') && nhasType($latest, 'MusicArtist') && nhasType($latest, 'Episode'), 'Items/Latest includes episodes, Series, MusicAlbum and MusicArtist', array_map(static fn (array $it): string => (string) ($it['Type'] ?? ''), $latest));
$r = neapi('GET', '/@emby/Search/Hints?SearchTerm=' . rawurlencode('Test Album'));
$hints = $r['json']['Items'] ?? [];
ncheck($r['status'] === 200 && ($r['json']['TotalRecordCount'] ?? 0) >= 1 && nfind($hints, 'Id', $albumId) !== null, 'Search/Hints includes matching MusicAlbum', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Search/Hints?SearchTerm=movie');
ncheck($r['status'] === 200 && ($r['json']['Items'][0]['Id'] ?? '') === $movieId, 'Search/Hints keeps flat media match ordering for movie', $r['json'] ?? $r['body']);

$r = neapi('POST', '/@emby/Users/1/FavoriteItems/' . $myShowSeriesId);
ncheck($r['status'] === 200 && ($r['json']['IsFavorite'] ?? false) === true, 'FavoriteItems stores favorite on synthetic Series ID', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items/' . $myShowSeriesId);
ncheck(($r['json']['UserData']['IsFavorite'] ?? false) === true, 'Series DTO UserData reflects favorite', $r['json'] ?? $r['body']);
$r = neapi('DELETE', '/@emby/Users/1/FavoriteItems/' . $myShowSeriesId);
ncheck($r['status'] === 200 && ($r['json']['IsFavorite'] ?? true) === false, 'FavoriteItems removes favorite on synthetic Series ID', $r['json'] ?? $r['body']);

$r = neapi('GET', '/@emby/Users/1/Views');
ncheck($r['status'] === 200 && ($r['json']['Items'][0]['Id'] ?? '') === 'media' && ($r['json']['TotalRecordCount'] ?? 1) >= 1 && nfind($r['json']['Items'] ?? [], 'Id', 'media-video') !== null && nfind($r['json']['Items'] ?? [], 'Id', 'media-music') !== null, 'Views keeps media first and adds video/music library views', $r['json'] ?? $r['body']);
$r = neapi('GET', '/@emby/Items?ParentId=media-music&IncludeItemTypes=Audio');
ncheck(($r['json']['TotalRecordCount'] ?? -1) === 2, 'Items?ParentId=media-music filters music library view', $r['json'] ?? $r['body']);
$r = nreq('GET', $base . '/@rest/ping.view?f=json');
ncheck(($r['json']['subsonic-response']['status'] ?? '') === 'ok', 'Subsonic ping remains functional', $r['json'] ?? $r['body']);

// Cleanup
$existingPl = nreq('GET', $base . '/@rest/getPlaylists?' . $subAuth)['json']['subsonic-response']['playlists']['playlist'] ?? [];
foreach ($existingPl as $pl) {
    nreq('GET', $base . '/@rest/deletePlaylist?' . $subAuth . '&id=' . (int) ($pl['id'] ?? 0));
}
napi('POST', '/api/admin/media/scan_paths/clear');
napi('POST', '/api/admin/media/clear');
napi('POST', '/api/admin/setting/save', [
    ['key' => 'media_enabled', 'value' => 'false'],
    ['key' => 'media_emby_enabled', 'value' => 'false'],
    ['key' => 'media_subsonic_enabled', 'value' => 'false'],
]);
foreach (napi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/media') {
        napi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
nrm($fixture);
ncheck(!is_dir($fixture), 'cleanup complete');
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
