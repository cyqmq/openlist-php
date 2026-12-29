<?php

declare(strict_types=1);

/**
 * End-to-end test for online TMDB movie metadata scraping.
 * Needs tests/mock_tmdb.php on http://127.0.0.1:5257.
 * Usage: php tests/tmdb_smoke.php [base] [admin_password]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-tmdb-fixture';
$passed = 0;
$failed = 0;
function tcheck2(bool $cond, string $label, mixed $debug = null): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  PASS  $label\n"; }
    else { $failed++; echo "  FAIL  $label\n"; if ($debug !== null) echo '        ' . (is_string($debug) ? $debug : json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n"; }
}
function treq2(string $method, string $url, mixed $json = null, array $headers = []): array
{
    $ch = curl_init($url);
    $list = [];
    foreach ($headers as $k => $v) { $list[] = "$k: $v"; }
    if ($json !== null) { $list[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $list]);
    $body = curl_exec($ch);
    curl_close($ch);
    return ['body' => (string) $body, 'json' => json_decode((string) $body, true)];
}
function tapi2(string $method, string $path, mixed $json = null): array
{
    global $base, $token;
    return treq2($method, $base . $path, $json, ['Authorization' => $token]);
}
function trm2(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') continue;
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? trm2($p) : @unlink($p);
    }
    @rmdir($dir);
}

$login = treq2('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
tcheck2($token !== '', 'admin login');
if ($token === '') exit(1);

trm2($fixture);
mkdir($fixture . '/video', 0777, true);
file_put_contents($fixture . '/video/tmdb-movie.mp4', 'fake tmdb video');
foreach (tapi2('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/tmdb') tapi2('POST', '/api/admin/storage/delete?id=' . $s['id']);
}
tapi2('POST', '/api/admin/storage/create', ['mount_path' => '/tmdb', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
tapi2('POST', '/api/admin/media/scan_paths/clear');
tapi2('POST', '/api/admin/media/clear');
tapi2('POST', '/api/admin/media/scan_paths/create', ['media_type' => 'video', 'name' => 'Movies', 'path' => '/tmdb/video']);
tapi2('POST', '/api/admin/setting/save', [
    ['key' => 'media_tmdb_key', 'value' => 'tmdb-key'],
    ['key' => 'media_tmdb_api_url', 'value' => 'http://127.0.0.1:5257'],
    ['key' => 'media_scrape_language', 'value' => 'en-US'],
]);
tapi2('POST', '/api/admin/setting/save', [['key' => 'media_enabled', 'value' => 'true']]);
tapi2('POST', '/api/admin/media/scan/start', []);

$r = tapi2('POST', '/api/admin/media/scrape/start', ['media_type' => 'video']);
tcheck2(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['total'] ?? -1) === 1 && ($r['json']['data']['scraped'] ?? -1) === 1, 'TMDB scrape matches item without NFO', $r['json'] ?? $r['body']);
$r = tapi2('GET', '/api/admin/media/items?media_type=video');
$item = $r['json']['data']['content'][0] ?? [];
tcheck2(($item['title'] ?? '') === 'TMDB Title' && ($item['description'] ?? '') === 'TMDB overview' && (int) ($item['year'] ?? 0) === 2021 && abs((float) ($item['rating'] ?? 0) - 8.2) < 0.001 && ($item['poster'] ?? '') === 'https://image.tmdb.org/t/p/w500/abc.jpg', 'TMDB result updates title/description/year/rating/poster', $item);
$r = tapi2('POST', '/api/admin/setting/save', [['key' => 'media_tmdb_key', 'value' => 'wrong-key']]);
tapi2('POST', '/api/admin/media/clear_scrape', ['media_type' => 'video']);
$r = tapi2('POST', '/api/admin/media/scrape/start', ['media_type' => 'video']);
tcheck2(($r['json']['data']['scraped'] ?? -1) === 0, 'invalid TMDB key yields no scraped metadata', $r['json'] ?? $r['body']);

tapi2('POST', '/api/admin/media/scan_paths/clear');
tapi2('POST', '/api/admin/media/clear');
tapi2('POST', '/api/admin/setting/save', [['key' => 'media_tmdb_key', 'value' => ''], ['key' => 'media_tmdb_api_url', 'value' => 'api.themoviedb.org'], ['key' => 'media_enabled', 'value' => 'false']]);
foreach (tapi2('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/tmdb') tapi2('POST', '/api/admin/storage/delete?id=' . $s['id']);
}
trm2($fixture);
tcheck2(!is_dir($fixture), 'cleanup complete');
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
