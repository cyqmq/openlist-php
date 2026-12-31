<?php

declare(strict_types=1);

/** Media extras test: albums/artists/annotations/exif/cover/proxy/appkeys/ssh keys. */
$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$mock = rtrim($argv[3] ?? 'http://127.0.0.1:5262', '/');
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mextra-fixture';
$pass = 0;
$fail = 0;
function mck(bool $cond, string $label, mixed $debug = null): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $label\n"; }
    else { $fail++; echo "  FAIL  $label\n"; if ($debug !== null) echo '        ' . (is_string($debug) ? $debug : json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n"; }
}
function mr(string $m, string $u, mixed $j = null, array $h = [], bool $multipart = false): array
{
    $ch = curl_init($u);
    $rh = [];
    $list = [];
    foreach ($h as $k => $v) { $list[] = is_int($k) ? (string) $v : "$k: $v"; }
    if ($multipart) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $j);
    } elseif ($j !== null) {
        $list[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $list,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
            $line = trim($line);
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $mm)) { $rh = ['@status' => $mm[1]]; }
            elseif (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $rh[strtolower(trim($k))] = trim($v); }
            return strlen($line) + 2;
        },
    ]);
    $body = curl_exec($ch);
    curl_close($ch);
    return ['status' => (int) ($rh['@status'] ?? 0), 'headers' => $rh, 'body' => (string) $body, 'json' => json_decode((string) $body, true), 'raw' => $body];
}
function ma(string $m, string $p, mixed $j = null, bool $multipart = false, string $tok = ''): array
{
    global $base, $token;
    return mr($m, $base . $p, $j, ['Authorization: ' . ($tok !== '' ? $tok : $token)], $multipart);
}
function mrm(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') continue;
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? mrm($p) : @unlink($p);
    }
    @rmdir($dir);
}
$login = mr('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
mck($token !== '', 'admin login');
if ($token === '') exit(1);
mrm($fixture);
mkdir($fixture . '/audio', 0777, true);
mkdir($fixture . '/image', 0777, true);
file_put_contents($fixture . '/audio/one.mp3', 'fake mp3 one');
file_put_contents($fixture . '/audio/two.mp3', 'fake mp3 two');
file_put_contents($fixture . '/audio/three.mp3', 'fake mp3 three');
// Minimal JPEG with inline EXIF Make/Model/Software and SOF0 dimensions 3x2.
$tiff = "II*\0" . pack('V', 8) . pack('v', 3)
    . pack('v', 0x010F) . pack('v', 2) . pack('V', 4) . "ABC\0"
    . pack('v', 0x0110) . pack('v', 2) . pack('V', 4) . "XYZ\0"
    . pack('v', 0x0131) . pack('v', 2) . pack('V', 4) . "SW1\0"
    . pack('V', 0);
$app1 = "Exif\0\0" . $tiff;
$jpeg = "\xFF\xD8" . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1
    . "\xFF\xC0" . pack('n', 11) . "\x08" . pack('n', 2) . pack('n', 3) . "\x01\x01\x11\x00" . "\xFF\xD9";
file_put_contents($fixture . '/image/exif.jpg', $jpeg);
foreach (ma('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/mextra') ma('POST', '/api/admin/storage/delete?id=' . $s['id']);
}
ma('POST', '/api/admin/storage/create', ['mount_path' => '/mextra', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
ma('POST', '/api/admin/media/scan_paths/clear');
ma('POST', '/api/admin/media/clear');
ma('POST', '/api/admin/media/scan_paths/create', ['media_type' => 'music', 'name' => 'Music', 'path' => '/mextra/audio']);
ma('POST', '/api/admin/media/scan_paths/create', ['media_type' => 'image', 'name' => 'Images', 'path' => '/mextra/image']);
ma('POST', '/api/admin/setting/save', [
    ['key' => 'media_enabled', 'value' => 'true'],
    ['key' => 'media_emby_enabled', 'value' => 'true'],
    ['key' => 'media_subsonic_enabled', 'value' => 'true'],
    ['key' => 'media_proxy_extra_hosts', 'value' => '127.0.0.1'],
    ['key' => 'media_proxy_cover', 'value' => 'true'],
]);
ma('POST', '/api/admin/media/scan/start', []);
$items = ma('GET', '/api/admin/media/items?media_type=music&page_size=100')['json']['data']['content'] ?? [];
$byName = [];
foreach ($items as $it) { $byName[$it['file_name']] = $it; }
mck(count($items) === 3, 'scanned three music items', array_keys($byName));
$idOne = (int) ($byName['one.mp3']['id'] ?? 0);
$idTwo = (int) ($byName['two.mp3']['id'] ?? 0);
$idThree = (int) ($byName['three.mp3']['id'] ?? 0);
ma('POST', '/api/admin/media/items/update', ['id' => $idOne, 'title' => 'Track One', 'album' => 'Album One', 'album_artist' => 'Artist A', 'artist' => 'Artist A', 'genre' => 'Rock']);
ma('POST', '/api/admin/media/items/update', ['id' => $idTwo, 'title' => 'Track Two', 'album' => 'Album One', 'album_artist' => 'Artist A', 'artist' => 'Artist A']);
ma('POST', '/api/admin/media/items/update', ['id' => $idThree, 'title' => 'Track Three', 'album' => 'Album Two', 'album_artist' => 'Artist B', 'artist' => 'Artist B']);

echo "== Albums / artists ==\n";
$r = ma('GET', '/api/fs/media/albums?page=1&page_size=40');
$al = $r['json']['data'] ?? [];
mck(($r['json']['code'] ?? 0) === 200 && ($al['total'] ?? -1) === 2 && ($al['content'][0]['album_name'] ?? '') === 'Album One' && ($al['content'][0]['album_artist'] ?? '') === 'Artist A' && (int) ($al['content'][0]['track_count'] ?? 0) === 2 && ($al['content'][1]['album_name'] ?? '') === 'Album Two', 'public albums aggregates tracks by album and album_artist', $al);
$r = ma('GET', '/api/fs/media/albums?album_artist=Artist%20A');
mck(($r['json']['data']['total'] ?? -1) === 1 && ($r['json']['data']['content'][0]['album_name'] ?? '') === 'Album One', 'albums filters by album_artist', $r['json']['data'] ?? $r['json']);
$r = ma('GET', '/api/fs/media/albums?keyword=Album%20Two');
mck(($r['json']['data']['total'] ?? -1) === 1 && ($r['json']['data']['content'][0]['album_name'] ?? '') === 'Album Two', 'albums keyword filter', $r['json']['data'] ?? $r['json']);
$r = ma('GET', '/api/fs/media/artists?page=1&page_size=40');
$ar = $r['json']['data'] ?? [];
mck(($r['json']['code'] ?? 0) === 200 && ($ar['total'] ?? -1) === 2 && ($ar['content'][0]['artist'] ?? '') === 'Artist A' && (int) ($ar['content'][0]['album_count'] ?? 0) === 1 && (int) ($ar['content'][0]['track_count'] ?? 0) === 2, 'public artists aggregates album/track counts', $ar);
$r = ma('GET', '/api/fs/media/album?album_name=Album%20One&album_artist=Artist%20A');
mck(count($r['json']['data'] ?? []) === 2 && ($r['json']['data'][0]['album'] ?? '') === 'Album One', 'public album detail lists tracks', $r['json']['data'] ?? $r['json']);
$r = ma('GET', '/api/fs/media/album');
mck(($r['json']['code'] ?? 0) === 400, 'album detail requires album_name or album_artist', $r['json'] ?? $r['body']);
$r = ma('GET', '/api/admin/media/albums?keyword=Album%20One');
mck(($r['json']['data']['total'] ?? -1) === 1, 'admin albums lists aggregated album', $r['json']['data'] ?? $r['json']);
$r = ma('GET', '/api/admin/media/album/items?album_name=Album%20One&album_artist=Artist%20A');
mck(count($r['json']['data'] ?? []) === 2, 'admin album items lists tracks', $r['json'] ?? $r['body']);
$r = ma('POST', '/api/admin/media/album/update', ['album_name' => 'Album One', 'album_artist' => 'Artist A', 'cover' => 'thumb:/imgs/custom.jpg', 'release_date' => '2024-01-01', 'genre' => 'Jazz', 'plot' => 'Album plot', 'description' => 'Album desc']);
mck(($r['json']['data']['affected'] ?? 0) === 2, 'album update patches all tracks', $r['json'] ?? $r['body']);
$r = ma('GET', '/api/fs/media/albums?album_artist=Artist%20A');
$a1 = $r['json']['data']['content'][0] ?? [];
mck(($a1['cover'] ?? '') === 'thumb:/imgs/custom.jpg' && ($a1['release_date'] ?? '') === '2024-01-01', 'album aggregate exposes updated cover/release_date', $a1);
$r = ma('GET', '/api/fs/media/item/' . $idOne);
mck(($r['json']['data']['genre'] ?? '') === 'Jazz' && ($r['json']['data']['plot'] ?? '') === 'Album plot' && ($r['json']['data']['description'] ?? '') === 'Album desc', 'album patch updates item detail fields', $r['json']['data'] ?? $r['json']);
$r = ma('POST', '/api/admin/media/album/update', ['album_name' => 'Album One', 'album_artist' => 'Artist A', 'new_album_name' => 'Album Renamed']);
mck(($r['json']['data']['affected'] ?? 0) === 2, 'album rename updates tracks', $r['json'] ?? $r['body']);
$r = ma('GET', '/api/fs/media/album?album_name=Album%20Renamed&album_artist=Artist%20A');
mck(count($r['json']['data'] ?? []) === 2, 'renamed album is queryable by new name', $r['json'] ?? $r['body']);
ma('POST', '/api/admin/media/album/update', ['album_name' => 'Album Renamed', 'album_artist' => 'Artist A', 'new_album_name' => 'Album One']);
$r = ma('POST', '/api/admin/media/album/update', ['album_name' => 'No Such Album', 'album_artist' => 'X']);
mck(($r['json']['code'] ?? 0) === 404, 'album update missing tracks returns 404', $r['json'] ?? $r['body']);

echo "== Annotations ==\n";
$r = ma('GET', '/api/fs/media/annotations?item_id=' . $idOne);
mck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data'] ?? null) === [], 'annotations list starts empty', $r['json'] ?? $r['body']);
$r = ma('POST', '/api/fs/media/annotations', ['item_id' => $idOne, 'upserts' => [['remote_id' => 'a1', 'anchor' => '{"page":1,"x":2}'], ['remote_id' => 'a2', 'anchor' => '{"page":2}']], 'deletes' => []]);
mck(($r['json']['data']['saved'] ?? 0) === 2 && ($r['json']['data']['deleted'] ?? -1) === 0, 'annotations sync inserts upserts', $r['json'] ?? $r['body']);
$r = ma('POST', '/api/fs/media/annotations', ['item_id' => $idOne, 'upserts' => [['remote_id' => 'a1', 'anchor' => '{"page":1,"x":9}']], 'deletes' => ['a2']]);
mck(($r['json']['data']['saved'] ?? 0) === 1 && ($r['json']['data']['deleted'] ?? 0) === 1, 'annotations sync updates and deletes', $r['json'] ?? $r['body']);
$r = ma('GET', '/api/fs/media/annotations?item_id=' . $idOne);
$ann = $r['json']['data'] ?? [];
mck(count($ann) === 1 && ($ann[0]['remote_id'] ?? '') === 'a1' && ($ann[0]['anchor'] ?? '') === '{"page":1,"x":9}' && ($ann[0]['item_id'] ?? 0) === $idOne, 'annotations list returns synced state', $ann);
$r = ma('POST', '/api/fs/media/annotations', ['item_id' => $idOne, 'upserts' => [['remote_id' => '', 'anchor' => 'x']], 'deletes' => []]);
mck(($r['json']['code'] ?? 0) === 400, 'annotation with empty remote_id rejected', $r['json'] ?? $r['body']);
$r = ma('POST', '/api/fs/media/annotations', ['item_id' => $idOne, 'upserts' => array_map(static fn ($i) => ['remote_id' => 'r' . $i, 'anchor' => '{}'], range(1, 501)), 'deletes' => []]);
mck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'too many'), 'too many annotations rejected', $r['json'] ?? $r['body']);

echo "== EXIF ==\n";
$r = ma('GET', '/api/admin/media/items?media_type=image&page_size=100');
$img = $r['json']['data']['content'][0] ?? [];
$imgId = (int) ($img['id'] ?? 0);
$r = ma('GET', '/api/fs/media/exif?id=' . $imgId);
$ex = $r['json']['data'] ?? [];
mck(($r['json']['code'] ?? 0) === 200 && ($ex['available'] ?? false) === true && ($ex['format'] ?? '') === 'jpeg' && (int) ($ex['width'] ?? 0) === 3 && (int) ($ex['height'] ?? 0) === 2 && ($ex['camera'] ?? '') === 'ABC XYZ' && ($ex['software'] ?? '') === 'SW1', 'EXIF reader extracts format/dimensions/camera/software', $ex);
$r = ma('GET', '/api/fs/media/exif?id=' . $idOne);
mck(($r['json']['code'] ?? 0) === 400, 'EXIF rejects non-image item', $r['json'] ?? $r['body']);
$r = ma('GET', '/api/fs/media/exif?id=' . $imgId, null, false, '');
$r = mr('GET', $base . '/api/fs/media/exif?id=' . $imgId);
mck(($r['json']['code'] ?? 0) === 401, 'EXIF requires authentication', $r['json'] ?? $r['body']);

echo "== Cover upload / thumb / proxy ==\n";
$coverDir = $GLOBALS['OPENLIST_DATA'] ?? '';
// upload with discard=false
$tmpPng = tempnam(sys_get_temp_dir(), 'olcov_');
$pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2n0kAAAAASUVORK5CYII=');
file_put_contents($tmpPng, $pngBytes);
$r = ma('POST', '/api/admin/media/items/cover', ['id' => (string) $idOne, 'file' => new CURLFile($tmpPng, 'image/png', 'cover.png')], true);
$cover = (string) ($r['json']['data']['cover'] ?? '');
mck(($r['json']['code'] ?? 0) === 200 && preg_match('#^thumb:/imgs/cover-' . $idOne . '-\d+-[0-9a-f]+\.png$#', $cover) === 1, 'cover upload stores thumb:/ path', $r['json'] ?? $r['body']);
$thumbPath = '/imgs/' . basename($cover);
$r = mr('GET', $base . '/api/public/media/thumb?path=' . rawurlencode($thumbPath));
mck($r['status'] === 200 && $r['body'] === $pngBytes && str_contains((string) ($r['headers']['content-type'] ?? ''), 'image/png') && ($r['headers']['x-content-type-options'] ?? '') === 'nosniff', 'public thumb serves uploaded cover with safe headers', $r['status']);
$r = ma('GET', '/api/fs/media/item/' . $idOne);
mck(($r['json']['data']['cover'] ?? '') === $cover, 'item detail exposes uploaded cover', $r['json']['data'] ?? $r['json']);
$r = ma('POST', '/api/admin/media/items/cover', ['id' => (string) $idOne, 'file' => new CURLFile($tmpPng, 'image/png', 'cover.png'), 'deferred' => 'true'], true);
$cover2 = (string) ($r['json']['data']['cover'] ?? '');
$r2 = ma('GET', '/api/fs/media/item/' . $idOne);
mck($cover2 !== '' && $cover2 !== $cover && ($r2['json']['data']['cover'] ?? '') === $cover, 'deferred cover upload does not update item', ['cover2' => $cover2]);
$r = ma('POST', '/api/admin/media/items/cover', ['id' => (string) $idOne, 'discard' => $cover2], true);
$r2 = mr('GET', $base . '/api/public/media/thumb?path=' . rawurlencode('/imgs/' . basename($cover2)));
mck(($r['json']['code'] ?? 0) === 200 && $r2['status'] === 404, 'discard deferred cover removes file', $r2['status']);
$r = ma('POST', '/api/admin/media/items/cover', ['id' => (string) $idOne, 'file' => new CURLFile($tmpPng, 'image/png', 'cover2.png')], true);
$cover3 = (string) ($r['json']['data']['cover'] ?? '');
$rOld = mr('GET', $base . '/api/public/media/thumb?path=' . rawurlencode('/imgs/' . basename($cover)));
$rNew = mr('GET', $base . '/api/public/media/thumb?path=' . rawurlencode('/imgs/' . basename($cover3)));
mck($cover3 !== '' && $cover3 !== $cover && $rOld['status'] === 404 && $rNew['status'] === 200, 'replacing cover deletes old unreferenced file', [$rOld['status'], $rNew['status']]);
$tmpTxt = tempnam(sys_get_temp_dir(), 'oltxt_');
file_put_contents($tmpTxt, 'not an image');
$r = ma('POST', '/api/admin/media/items/cover', ['id' => (string) $idOne, 'file' => new CURLFile($tmpTxt, 'text/plain', 'bad.txt')], true);
mck(($r['json']['code'] ?? 0) === 400, 'cover upload rejects non-image bytes', $r['json'] ?? $r['body']);
@unlink($tmpTxt);
$r = mr('GET', $base . '/api/public/media/thumb?path=' . rawurlencode('/imgs/../../data.db'));
mck($r['status'] === 404 || $r['status'] === 403, 'thumb blocks path traversal', $r['status']);
$r = mr('GET', $base . '/api/public/media/proxy?url=' . rawurlencode($mock . '/cover.png'));
mck($r['status'] === 200 && $r['body'] === $pngBytes && str_contains((string) ($r['headers']['content-type'] ?? ''), 'image/png') && str_contains((string) ($r['headers']['content-security-policy'] ?? ''), 'sandbox'), 'media proxy fetches allowed host image', $r['status']);
$r = mr('GET', $base . '/api/public/media/proxy?url=' . rawurlencode($mock . '/redirect-cover'));
mck($r['status'] === 200 && $r['body'] === $pngBytes, 'media proxy follows allowed redirect', $r['status']);
$r = mr('GET', $base . '/api/public/media/proxy?url=' . rawurlencode($mock . '/redirect-out'));
mck($r['status'] === 502, 'media proxy rejects redirect to disallowed host', $r['status']);
$r = mr('GET', $base . '/api/public/media/proxy?url=' . rawurlencode('http://example.com/x.png'));
mck($r['status'] === 403, 'media proxy rejects disallowed host', $r['status']);
$r = mr('GET', $base . '/api/public/media/proxy?url=' . rawurlencode($mock . '/cover-bad'));
mck($r['status'] === 415, 'media proxy rejects non-image payload', $r['status']);
$r = mr('GET', $base . '/api/public/media/proxy?url=file:///etc/passwd');
mck($r['status'] === 403, 'media proxy rejects non-http scheme', $r['status']);
$r = mr('GET', $base . '/api/public/media_status');
$ms = $r['json']['data'] ?? [];
mck(($ms['proxy_cover'] ?? false) === true && str_ends_with((string) ($ms['emby_base_url'] ?? ''), '/@emby') && str_ends_with((string) ($ms['subsonic_base_url'] ?? ''), '/@rest'), 'media_status exposes base URLs and proxy_cover', $ms);

echo "== SSH keys ==\n";
$blob = pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . random_bytes(32);
$pub = 'ssh-ed25519 ' . base64_encode($blob) . ' test@example';
$r = ma('POST', '/api/me/sshkey/add', ['title' => 'laptop', 'key' => $pub]);
mck(($r['json']['code'] ?? 0) === 200, 'add valid SSH public key', $r['json'] ?? $r['body']);
$r = ma('GET', '/api/me/sshkey/list?page=1&per_page=0');
$sshList = $r['json']['data'] ?? [];
$sshId = (int) ($sshList['content'][0]['id'] ?? 0);
mck(($r['json']['code'] ?? 0) === 200 && ($sshList['total'] ?? 0) === 1 && ($sshList['content'][0]['title'] ?? '') === 'laptop' && str_starts_with((string) ($sshList['content'][0]['fingerprint'] ?? ''), 'SHA256:') && !array_key_exists('key_str', $sshList['content'][0]), 'SSH key list returns fingerprint without private key material', $sshList);
$r = ma('POST', '/api/me/sshkey/add', ['title' => 'bad', 'key' => 'not-a-key']);
mck(($r['json']['code'] ?? 0) === 400, 'invalid SSH key rejected', $r['json'] ?? $r['body']);
$adminId = 0;
foreach (ma('GET', '/api/admin/user/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $u) {
    if (($u['username'] ?? '') === 'admin') $adminId = (int) $u['id'];
}
$r = ma('GET', '/api/admin/user/sshkey/list?uid=' . $adminId . '&page=1&per_page=0');
mck(($r['json']['data']['total'] ?? 0) === 1, 'admin lists user SSH keys', $r['json']['data'] ?? $r['json']);
$r = ma('POST', '/api/me/sshkey/delete?id=' . $sshId);
$r2 = ma('GET', '/api/me/sshkey/list?page=1&per_page=0');
mck(($r['json']['code'] ?? 0) === 200 && ($r2['json']['data']['total'] ?? -1) === 0, 'delete own SSH key', $r2['json']['data'] ?? $r2['json']);
$r = ma('POST', '/api/me/sshkey/add', ['title' => 'admin-delete', 'key' => $pub]);
$r2 = ma('GET', '/api/admin/user/sshkey/list?uid=' . $adminId . '&page=1&per_page=0');
$aid = (int) ($r2['json']['data']['content'][0]['id'] ?? 0);
$r3 = ma('POST', '/api/admin/user/sshkey/delete?id=' . $aid);
mck(($r['json']['code'] ?? 0) === 200 && ($r3['json']['code'] ?? 0) === 200 && ($r2['json']['data']['total'] ?? 0) === 1, 'admin deletes user SSH key', $r3['json'] ?? $r3['body']);

echo "== Media app keys ==\n";
$r = ma('POST', '/api/me/appkey/create', ['name' => 'Symfonium']);
$k1 = $r['json']['data'] ?? [];
$key1 = (string) ($k1['key'] ?? '');
mck(($r['json']['code'] ?? 0) === 200 && str_starts_with($key1, 'olmp_') && strlen($key1) === 45 && ($k1['prefix'] ?? '') === substr($key1, 0, 8) && ($k1['name'] ?? '') === 'Symfonium', 'create media app key returns plaintext once', $k1);
$r = ma('GET', '/api/me/appkey/list');
$list = $r['json']['data'] ?? [];
mck(($r['json']['code'] ?? 0) === 200 && count($list) === 1 && ($list[0]['prefix'] ?? '') === ($k1['prefix'] ?? 'x') && !isset($list[0]['key']) && !isset($list[0]['secret']), 'app key list hides secret/plaintext', $list);
$r = ma('POST', '/api/admin/media/appkey/create', ['name' => 'MoviePilot']);
$k2 = $r['json']['data'] ?? [];
$key2 = (string) ($k2['key'] ?? '');
mck(($r['json']['code'] ?? 0) === 200 && str_starts_with($key2, 'olmp_') && $key2 !== $key1, 'admin media appkey create works', $k2);
$r = ma('GET', '/api/admin/media/appkey/list');
mck(count($r['json']['data'] ?? []) === 2, 'admin list shows both app keys', $r['json']['data'] ?? $r['json']);
// Subsonic with app key
$r = mr('GET', $base . '/@rest/ping?f=json&apiKey=' . rawurlencode($key1));
mck(($r['json']['subsonic-response']['status'] ?? '') === 'ok', 'Subsonic accepts media app key via apiKey', $r['json'] ?? $r['body']);
$r = mr('GET', $base . '/@rest/ping?f=json&apiKey=olmp_wrong');
mck(($r['json']['subsonic-response']['status'] ?? '') === 'failed', 'Subsonic rejects wrong app key', $r['json'] ?? $r['body']);
$salt = 's123';
$r = mr('GET', $base . '/@rest/ping?f=json&u=admin&s=' . $salt . '&t=' . md5($key1 . $salt));
mck(($r['json']['subsonic-response']['status'] ?? '') === 'ok', 'Subsonic accepts t+s token derived from app key plaintext', $r['json'] ?? $r['body']);
$r = mr('GET', $base . '/@rest/ping?f=json&u=admin&s=' . $salt . '&t=' . md5('wrongkey' . $salt));
mck(($r['json']['subsonic-response']['status'] ?? '') === 'failed', 'Subsonic rejects wrong t+s token', $r['json'] ?? $r['body']);
$r = mr('GET', $base . '/@rest/ping?f=json&u=admin&p=enc%3A' . bin2hex('wrongpass'));
mck(($r['json']['subsonic-response']['status'] ?? '') === 'failed', 'Subsonic enc: hex wrong password rejected', $r['json'] ?? $r['body']);
$r = mr('GET', $base . '/@rest/ping?f=json&u=admin&p=enc%3A' . bin2hex($adminPassword));
mck(($r['json']['subsonic-response']['status'] ?? '') === 'ok', 'Subsonic enc: hex password accepted', $r['json'] ?? $r['body']);
// Emby with app key (System/Info is public in Go Emby; verify auth on protected Users)
$r = mr('GET', $base . '/@emby/Users?api_key=' . rawurlencode($key2));
mck(($r['status'] ?? 0) === 200 && is_array($r['json'] ?? null) && count($r['json']) >= 1, 'Emby accepts media app key via api_key', $r['json'] ?? $r['body']);
$r = mr('GET', $base . '/@emby/Users?api_key=olmp_wrong');
mck(($r['status'] ?? 0) === 401, 'Emby rejects wrong app key', $r['status']);
$r = ma('GET', '/api/me/appkey/list');
$used = $list[0]['last_used_at'] ?? null;
$list2 = $r['json']['data'] ?? [];
mck(($list2[0]['last_used_at'] ?? null) !== null, 'using app key updates last_used_at', $list2[0] ?? null);
// delete
$r = ma('POST', '/api/me/appkey/delete?id=' . (int) ($k1['id'] ?? 0));
$r2 = ma('POST', '/api/admin/media/appkey/delete?id=' . (int) ($k2['id'] ?? 0));
$r3 = ma('GET', '/api/me/appkey/list');
mck(($r['json']['code'] ?? 0) === 200 && ($r2['json']['code'] ?? 0) === 200 && ($r3['json']['data'] ?? null) === [], 'app key delete removes keys', $r3['json'] ?? $r3['body']);
$r = mr('GET', $base . '/@rest/ping?f=json&apiKey=' . rawurlencode($key1));
mck(($r['json']['subsonic-response']['status'] ?? '') === 'failed', 'deleted app key no longer authenticates', $r['json'] ?? $r['body']);

echo "== Subsonic extended APIs ==\n";
file_put_contents($fixture . '/audio/one.lrc', "[00:00.00]Test lyrics line");
ma('POST', '/api/admin/media/items/update', ['id' => $idTwo, 'cover' => $cover3, 'genre' => 'Jazz']);
ma('POST', '/api/admin/media/items/update', ['id' => $idThree, 'cover' => $cover3, 'genre' => 'Pop']);
$subAuth = 'f=json&u=admin&p=' . rawurlencode($adminPassword);
$r = mr('GET', $base . '/@rest/getCoverArt?' . $subAuth . '&id=' . $idOne);
mck($r['status'] === 200 && $r['body'] === $pngBytes && str_contains((string) ($r['headers']['content-type'] ?? ''), 'image/png'), 'Subsonic getCoverArt serves uploaded item cover', $r['status']);
$albumId = (string) sprintf('%u', crc32('/mextra/audio'));
$r = mr('GET', $base . '/@rest/getCoverArt?' . $subAuth . '&id=' . rawurlencode($albumId));
mck($r['status'] === 200 && $r['body'] === $pngBytes, 'Subsonic getCoverArt resolves album folder id to first song cover', $r['status']);
$r = mr('GET', $base . '/@rest/getCoverArt?' . $subAuth . '&id=999999');
mck(($r['json']['subsonic-response']['status'] ?? '') === 'failed', 'Subsonic getCoverArt missing item returns error', $r['json'] ?? $r['body']);
$r = mr('GET', $base . '/@rest/getGenres?' . $subAuth);
$genres = $r['json']['subsonic-response']['genres']['genre'] ?? [];
$gMap = [];
foreach ($genres as $g) { $gMap[$g['value'] ?? ''] = $g; }
mck(isset($gMap['Jazz'], $gMap['Pop']) && (int) ($gMap['Jazz']['songCount'] ?? 0) === 2 && (int) ($gMap['Pop']['songCount'] ?? 0) === 1 && (int) ($gMap['Jazz']['albumCount'] ?? 0) === 1, 'Subsonic getGenres aggregates song/album counts', $genres);
$r = mr('GET', $base . '/@rest/getSongsByGenre?' . $subAuth . '&genre=Jazz&count=50');
$songs = $r['json']['subsonic-response']['songsByGenre']['song'] ?? [];
mck(count($songs) === 2 && in_array('Track One', array_column($songs, 'title'), true), 'Subsonic getSongsByGenre filters by genre', $songs);
$artistId = (string) sprintf('%u', crc32('Artist A'));
$r = mr('GET', $base . '/@rest/getArtist?' . $subAuth . '&id=' . $artistId);
$artist = $r['json']['subsonic-response']['artist'] ?? [];
mck(($artist['name'] ?? '') === 'Artist A' && (int) ($artist['albumCount'] ?? 0) === 1 && ($artist['album'][0]['name'] ?? '') === 'Album One', 'Subsonic getArtist returns artist and albums', $artist);
$r = mr('GET', $base . '/@rest/getArtistInfo2?' . $subAuth . '&id=' . $artistId);
mck(($r['json']['subsonic-response']['status'] ?? '') === 'ok' && isset($r['json']['subsonic-response']['artistInfo2']), 'Subsonic getArtistInfo2 returns info structure', $r['json'] ?? $r['body']);
$r = mr('GET', $base . '/@rest/getAlbumInfo2?' . $subAuth . '&id=' . $albumId);
mck(($r['json']['subsonic-response']['status'] ?? '') === 'ok' && isset($r['json']['subsonic-response']['albumInfo']), 'Subsonic getAlbumInfo2 returns info structure', $r['json'] ?? $r['body']);
$r = mr('GET', $base . '/@rest/getLyrics?' . $subAuth . '&artist=' . rawurlencode('Artist A') . '&title=' . rawurlencode('Track One'));
mck(str_contains((string) ($r['json']['subsonic-response']['lyrics']['value'] ?? ''), 'Test lyrics line'), 'Subsonic getLyrics reads sibling .lrc', $r['json'] ?? $r['body']);
$r = mr('GET', $base . '/@rest/getLyricsList?' . $subAuth);
mck(isset($r['json']['subsonic-response']['lyricsList']), 'Subsonic getLyricsList returns structure', $r['json'] ?? $r['body']);
$r = mr('GET', $base . '/@rest/setRating?' . $subAuth . '&id=' . $idOne . '&rating=5');
mck((int) ($r['json']['subsonic-response']['userRating'] ?? -1) === 5, 'Subsonic setRating stores rating', $r['json'] ?? $r['body']);
$r = mr('GET', $base . '/@rest/getUsers?' . $subAuth);
$unames = array_column($r['json']['subsonic-response']['users']['user'] ?? [], 'username');
mck(in_array('admin', $unames, true), 'Subsonic getUsers lists users for admin', $unames);
$r = mr('GET', $base . '/@rest/getUser?' . $subAuth . '&username=admin');
mck(($r['json']['subsonic-response']['user']['username'] ?? '') === 'admin', 'Subsonic getUser returns requested user', $r['json'] ?? $r['body']);

echo "== Subsonic playlists ==\n";
$r = mr('GET', $base . '/@rest/createPlaylist?' . $subAuth . '&name=Road&songId=' . $idOne . ',' . $idTwo);
mck(($r['json']['subsonic-response']['status'] ?? '') === 'ok', 'Subsonic createPlaylist creates playlist with songs', $r['json'] ?? $r['body']);
$r = mr('GET', $base . '/@rest/getPlaylists?' . $subAuth);
$pls = $r['json']['subsonic-response']['playlists']['playlist'] ?? [];
$plId = (int) ($pls[0]['id'] ?? 0);
mck(count($pls) === 1 && ($pls[0]['name'] ?? '') === 'Road' && (int) ($pls[0]['songCount'] ?? 0) === 2 && ($pls[0]['owner'] ?? '') === 'admin', 'Subsonic getPlaylists lists created playlist', $pls);
$r = mr('GET', $base . '/@rest/getPlaylist?' . $subAuth . '&id=' . $plId);
$plEntries = array_column($r['json']['subsonic-response']['playlist']['entry'] ?? [], 'title');
mck($plEntries === ['Track One', 'Track Two'], 'Subsonic getPlaylist returns ordered entries', $plEntries);
$r = mr('GET', $base . '/@rest/updatePlaylist?' . $subAuth . '&playlistId=' . $plId . '&name=' . rawurlencode('Road Trip') . '&comment=drive&public=true&songIdToAdd=' . $idThree . '&songIndexToRemove=0');
mck(($r['json']['subsonic-response']['status'] ?? '') === 'ok', 'Subsonic updatePlaylist edits metadata/adds/removes', $r['json'] ?? $r['body']);
$r = mr('GET', $base . '/@rest/getPlaylist?' . $subAuth . '&id=' . $plId);
$pl = $r['json']['subsonic-response']['playlist'] ?? [];
$plEntries = array_column($pl['entry'] ?? [], 'title');
mck(($pl['name'] ?? '') === 'Road Trip' && ($pl['comment'] ?? '') === 'drive' && (($pl['public'] ?? null) === true || ($pl['public'] ?? '') === 'true') && $plEntries === ['Track Two', 'Track Three'], 'Subsonic getPlaylist reflects updated playlist', $pl);
$r = mr('GET', $base . '/@rest/deletePlaylist?' . $subAuth . '&id=' . $plId);
$r2 = mr('GET', $base . '/@rest/getPlaylists?' . $subAuth);
mck(($r['json']['subsonic-response']['status'] ?? '') === 'ok' && ($r2['json']['subsonic-response']['playlists']['playlist'] ?? null) === [], 'Subsonic deletePlaylist removes playlist', $r2['json'] ?? $r2['body']);

echo "== Emby images / played state ==\n";
$r = mr('GET', $base . '/@emby/Items/' . $idOne . '/Images/Primary', null, ['X-Emby-Token: ' . $token]);
mck($r['status'] === 200 && $r['body'] === $pngBytes && str_contains((string) ($r['headers']['content-type'] ?? ''), 'image/png'), 'Emby item Primary image serves uploaded cover', $r['status']);
$r = mr('GET', $base . '/@emby/Users/' . $adminId . '/Items/' . $idOne . '/Images/Primary', null, ['X-Emby-Token: ' . $token]);
mck($r['status'] === 200 && $r['body'] === $pngBytes, 'Emby user-scoped item image route serves cover', $r['status']);
$r = mr('GET', $base . '/@emby/Items/' . $idThree . '/Images/Primary', null, ['X-Emby-Token: ' . $token]);
mck($r['status'] === 200 && $r['body'] === $pngBytes, 'Emby album item image serves shared cover', $r['status']);
$r = mr('GET', $base . '/@emby/Items/' . $idOne, null, ['X-Emby-Token: ' . $token]);
mck(isset($r['json']['ImageTags']['Primary']), 'Emby item JSON advertises ImageTags.Primary', $r['json'] ?? $r['body']);
$r = mr('POST', $base . '/@emby/Users/' . $adminId . '/PlayedItems/' . $idOne, null, ['X-Emby-Token: ' . $token]);
$r1 = mr('GET', $base . '/@emby/Users/' . $adminId . '/Items/' . $idOne . '/UserData', null, ['X-Emby-Token: ' . $token]);
$r2 = mr('DELETE', $base . '/@emby/Users/' . $adminId . '/PlayedItems/' . $idOne, null, ['X-Emby-Token: ' . $token]);
$r3 = mr('GET', $base . '/@emby/Users/' . $adminId . '/Items/' . $idOne . '/UserData', null, ['X-Emby-Token: ' . $token]);
mck(($r1['json']['Played'] ?? false) === true && ($r3['json']['Played'] ?? true) === false, 'Emby PlayedItems POST/DELETE toggles played state', [$r1['json'] ?? null, $r3['json'] ?? null]);

echo "== Media export/import zip with covers ==\n";
$r = mr('GET', $base . '/api/admin/media/export?format=zip', null, ['Authorization: ' . $token]);
$zipBytes = (string) $r['raw'];
$zipTmp = tempnam(sys_get_temp_dir(), 'olmed_');
file_put_contents($zipTmp, $zipBytes);
mck($r['status'] === 200 && str_starts_with($zipBytes, "PK\x03\x04") && str_contains((string) ($r['headers']['content-type'] ?? ''), 'application/zip'), 'export format=zip returns zip archive', $r['status']);
ma('POST', '/api/admin/media/clear', []);
$r = ma('POST', '/api/admin/media/import', ['file' => new CURLFile($zipTmp, 'application/zip', 'media_export.zip')], true);
$imp = $r['json']['data'] ?? [];
mck(($r['json']['code'] ?? 0) === 200 && ($imp['items'] ?? 0) === 4 && ($imp['covers'] ?? 0) >= 1, 'zip import restores items and imported covers', $imp);
$itemsAfter = ma('GET', '/api/admin/media/items?media_type=music&page_size=100')['json']['data']['content'] ?? [];
$restored = null;
foreach ($itemsAfter as $it) { if (($it['file_name'] ?? '') === 'one.mp3') $restored = $it; }
$restoredCover = (string) ($restored['cover'] ?? '');
mck($restored !== null && str_starts_with($restoredCover, 'thumb:/imgs/import-') && ($restored['genre'] ?? '') === 'Jazz', 'zip import restores extended item metadata and local cover path', ['restored' => $restored, 'imp' => $imp, 'all' => array_map(static fn ($x) => [$x['file_name'] ?? '', $x['cover'] ?? ''], $itemsAfter)]);
if (str_starts_with($restoredCover, 'thumb:/')) {
    $r = mr('GET', $base . '/api/public/media/thumb?path=' . rawurlencode('/' . substr($restoredCover, 7)));
    mck($r['status'] === 200 && $r['body'] === $pngBytes, 'imported cover is served by public thumb endpoint', $r['status']);
} else {
    mck(false, 'imported cover is served by public thumb endpoint', $restoredCover);
}
@unlink($zipTmp);

@unlink($tmpPng);
// cleanup
ma('POST', '/api/admin/media/scan_paths/clear');
ma('POST', '/api/admin/media/clear');
ma('POST', '/api/admin/setting/save', [
    ['key' => 'media_enabled', 'value' => 'false'], ['key' => 'media_emby_enabled', 'value' => 'false'],
    ['key' => 'media_subsonic_enabled', 'value' => 'false'], ['key' => 'media_proxy_extra_hosts', 'value' => ''],
    ['key' => 'media_proxy_cover', 'value' => 'false'],
]);
foreach (ma('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/mextra') ma('POST', '/api/admin/storage/delete?id=' . $s['id']);
}
mrm($fixture);
mck(!is_dir($fixture), 'cleanup complete');
echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
