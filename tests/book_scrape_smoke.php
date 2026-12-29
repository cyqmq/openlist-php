<?php

declare(strict_types=1);

/** Book scraping tests: Douban HTML, Google Books and Open Library fallbacks (mock on 5261). */
$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-book-fixture';
$pass = 0;
$fail = 0;
function bk(bool $cond, string $label, mixed $debug = null): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $label\n"; }
    else { $fail++; echo "  FAIL  $label\n"; if ($debug !== null) echo '        ' . (is_string($debug) ? $debug : json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n"; }
}
function br(string $m, string $u, mixed $j = null, array $h = []): array
{
    $ch = curl_init($u);
    $list = [];
    foreach ($h as $k => $v) { $list[] = is_int($k) ? (string) $v : "$k: $v"; }
    if ($j !== null) { $list[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $list]);
    $b = curl_exec($ch);
    curl_close($ch);
    return ['body' => (string) $b, 'json' => json_decode((string) $b, true)];
}
function ba(string $m, string $p, mixed $j = null): array
{
    global $base, $token;
    return br($m, $base . $p, $j, ['Authorization: ' . $token]);
}
function brm(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') continue;
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? brm($p) : @unlink($p);
    }
    @rmdir($dir);
}
$login = br('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
bk($token !== '', 'admin login');
if ($token === '') exit(1);
brm($fixture);
mkdir($fixture . '/books', 0777, true);
file_put_contents($fixture . '/books/novel.epub', 'fake epub for book scraping');
foreach (ba('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/booklib') ba('POST', '/api/admin/storage/delete?id=' . $s['id']);
}
ba('POST', '/api/admin/storage/create', ['mount_path' => '/booklib', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
ba('POST', '/api/admin/media/scan_paths/clear');
ba('POST', '/api/admin/media/clear');
ba('POST', '/api/admin/media/scan_paths/create', ['media_type' => 'book', 'name' => 'Books', 'path' => '/booklib/books']);
ba('POST', '/api/admin/setting/save', [
    ['key' => 'media_book_source', 'value' => 'douban'],
    ['key' => 'media_book_api_url', 'value' => 'http://127.0.0.1:5261'],
    ['key' => 'media_enabled', 'value' => 'true'],
]);
ba('POST', '/api/admin/media/scan/start', []);

$r = ba('POST', '/api/admin/media/scrape/start', ['media_type' => 'book']);
bk(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['scraped'] ?? -1) === 1, 'Douban scrape matches item', $r['json'] ?? $r['body']);
$item = ba('GET', '/api/admin/media/items?media_type=book')['json']['data']['content'][0] ?? [];
bk(($item['title'] ?? '') === 'Douban Book' && ($item['description'] ?? '') === 'A book found on Douban.' && (int) ($item['year'] ?? 0) === 2020 && abs((float) ($item['rating'] ?? 0) - 8.7) < 0.001 && str_contains((string) ($item['poster'] ?? ''), 's123.jpg') && str_contains((string) ($item['artist'] ?? ''), 'Douban Author'), 'Douban search + subject page updates metadata', $item);

ba('POST', '/api/admin/media/clear_scrape', ['media_type' => 'book']);
ba('POST', '/api/admin/setting/save', [['key' => 'media_book_source', 'value' => 'google'], ['key' => 'media_google_books_key', 'value' => 'google-key']]);
$r = ba('POST', '/api/admin/media/scrape/start', ['media_type' => 'book']);
$item = ba('GET', '/api/admin/media/items?media_type=book')['json']['data']['content'][0] ?? [];
bk(($r['json']['data']['scraped'] ?? -1) === 1 && ($item['title'] ?? '') === 'Google Book' && ($item['description'] ?? '') === 'Google Books description' && (int) ($item['year'] ?? 0) === 2019 && abs((float) ($item['rating'] ?? 0) - 4.5) < 0.001 && ($item['poster'] ?? '') === 'https://books.google.com/cover.jpg' && ($item['artist'] ?? '') === 'Google Author', 'Google Books source updates metadata', $item);

ba('POST', '/api/admin/media/clear_scrape', ['media_type' => 'book']);
ba('POST', '/api/admin/setting/save', [['key' => 'media_book_source', 'value' => 'google'], ['key' => 'media_google_books_key', 'value' => 'bad-key']]);
$r = ba('POST', '/api/admin/media/scrape/start', ['media_type' => 'book']);
bk(($r['json']['data']['scraped'] ?? -1) === 0, 'Google Books bad key yields no scrape', $r['json'] ?? $r['body']);

ba('POST', '/api/admin/setting/save', [['key' => 'media_book_source', 'value' => 'openlibrary']]);
$r = ba('POST', '/api/admin/media/scrape/start', ['media_type' => 'book']);
$item = ba('GET', '/api/admin/media/items?media_type=book')['json']['data']['content'][0] ?? [];
bk(($r['json']['data']['scraped'] ?? -1) === 1 && ($item['title'] ?? '') === 'OpenLibrary Book' && (int) ($item['year'] ?? 0) === 1999 && str_contains((string) ($item['poster'] ?? ''), 'covers.openlibrary.org/b/id/777-L.jpg') && ($item['artist'] ?? '') === 'OL Author', 'Open Library source updates metadata', $item);

ba('POST', '/api/admin/media/scan_paths/clear');
ba('POST', '/api/admin/media/clear');
ba('POST', '/api/admin/setting/save', [['key' => 'media_book_source', 'value' => 'douban'], ['key' => 'media_book_api_url', 'value' => ''], ['key' => 'media_google_books_key', 'value' => ''], ['key' => 'media_enabled', 'value' => 'false']]);
foreach (ba('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/booklib') ba('POST', '/api/admin/storage/delete?id=' . $s['id']);
}
brm($fixture);
bk(!is_dir($fixture), 'cleanup complete');
echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
