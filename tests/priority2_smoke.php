<?php

declare(strict_types=1);

/**
 * End-to-end tests for priority-2 features: archive preview/extract/decompress
 * and the SQLite FTS search index (/api/admin/index/*).
 *
 * Usage: php tests/priority2_smoke.php [base_url] [admin_password] [fixture_dir]
 * Requires the /local storage from tests/smoke.php. Requires ext-zip on both
 * the server and the test runner for zip fixtures.
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$fixture = $argv[3] ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-fixture');

$passed = 0;
$failed = 0;
function pcheck(bool $cond, string $label, mixed $debug = null): void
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
function preq(string $method, string $url, mixed $json = null, array $headers = [], ?string $raw = null, bool $head = false): array
{
    $ch = curl_init($url);
    $rh = [];
    $h = $headers;
    foreach ($h as $k => $v) {
        $h[$k] = is_int($k) ? (string) $v : "$k: $v";
    }
    if ($json !== null) {
        $raw = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $h[] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => $head,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $h,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
            $p = strpos($line, ':');
            if ($p !== false) {
                $rh[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            }
            return strlen($line);
        },
    ]);
    if ($raw !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $raw);
    }
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'headers' => $rh, 'body' => (string) $body, 'json' => json_decode((string) $body, true)];
}
$token = '';
function papi(string $method, string $path, mixed $json = null, array $headers = [], ?string $raw = null): array
{
    global $base, $token;
    if ($token !== '') {
        $headers['Authorization'] = $token;
    }
    return preq($method, $base . $path, $json, $headers, $raw);
}
function prm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? prm($p) : @unlink($p);
    }
    @rmdir($dir);
}
function wtasks(string $type, int $atLeastDone, float $timeout = 25.0): array
{
    $deadline = microtime(true) + $timeout;
    do {
        $u = papi('GET', '/api/task/' . $type . '/undone')['json']['data'] ?? null;
        $d = papi('GET', '/api/task/' . $type . '/done')['json']['data'] ?? null;
        if (is_array($u) && is_array($d) && $u === [] && count($d) >= $atLeastDone) {
            return $d;
        }
        usleep(150000);
    } while (microtime(true) < $deadline);
    echo '  (wait timeout for ' . $type . ")\n";
    return papi('GET', '/api/task/' . $type . '/done')['json']['data'] ?? [];
}
function doneCount(string $type): int
{
    return count(papi('GET', '/api/task/' . $type . '/done')['json']['data'] ?? []);
}

$r = preq('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($r['json']['data']['token'] ?? '');
pcheck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}
$r = papi('POST', '/api/fs/list', ['path' => '/local', 'password' => '', 'page' => 1, 'per_page' => 0]);
pcheck(($r['json']['code'] ?? 0) === 200, 'target has /local storage (run tests/smoke.php first)', $r['body']);
if (($r['json']['code'] ?? 0) !== 200) {
    exit(1);
}

// ---------------------------------------------------------------------------
echo "== Archives: fixtures ==\n";
$archDir = $fixture . '/archives';
prm($archDir);
@mkdir($archDir, 0777, true);
if (!class_exists('ZipArchive')) {
    echo "  SKIP  ext-zip is not available in the test runner\n";
    exit(0);
}
$zip = new ZipArchive();
$zipPath = $archDir . '/sample.zip';
$zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$zip->addFromString('docs/hello.txt', 'inside hello');
$zip->addFromString('docs/sub/deep.txt', 'deep');
$zip->addFromString('root.txt', 'root file');
$zip->addEmptyDir('empty');
$zip->close();
$p = new PharData($archDir . '/sample.tar');
$p->addFromString('a/b.txt', 'tar b');
$p->addFromString('top.txt', 'tar top');
unset($p);
@unlink($archDir . '/sample.tar.gz');
(new PharData($archDir . '/sample.tar'))->compress(Phar::GZ);
@unlink($archDir . '/sample.tar');

$r = papi('GET', '/api/public/archive_extensions');
$exts = $r['json']['data'] ?? [];
pcheck(in_array('zip', $exts, true) && in_array('tar.gz', $exts, true), 'GET /api/public/archive_extensions lists supported formats', $r['body']);

echo "== Archive meta / list / extract ==\n";
$r = papi('POST', '/api/fs/archive/meta', ['path' => '/local/archives/sample.zip', 'password' => '', 'archive_pass' => '']);
$meta = $r['json']['data'] ?? [];
$byName = [];
foreach ($meta['content'] ?? [] as $n) {
    $byName[$n['name']] = $n;
}
pcheck(($r['json']['code'] ?? 0) === 200 && isset($byName['docs'], $byName['root.txt'], $byName['empty']) && $byName['docs']['is_dir'] === true && $byName['root.txt']['is_dir'] === false && $byName['root.txt']['size'] === 9, 'archive/meta returns nested tree of archive', $r['json'] ?? $r['body']);
$docsChildren = array_column($byName['docs']['children'] ?? [], null, 'name');
pcheck(isset($docsChildren['hello.txt'], $docsChildren['sub']) && isset($docsChildren['sub']['children'][0]) && $docsChildren['sub']['children'][0]['name'] === 'deep.txt', 'archive/meta tree contains nested children', $byName['docs'] ?? null);
$rawUrl = (string) ($meta['raw_url'] ?? '');
$sign = (string) ($meta['sign'] ?? '');
pcheck(str_contains($rawUrl, '/ae/local/archives/sample.zip') && $sign !== '', 'archive/meta returns /ae raw_url and archive sign', ['raw' => $rawUrl, 'sign' => $sign]);

$r = papi('POST', '/api/fs/archive/list', ['path' => '/local/archives/sample.zip', 'password' => '', 'archive_pass' => '', 'inner_path' => '/', 'page' => 1, 'per_page' => 0]);
$names = array_column($r['json']['data']['content'] ?? [], 'name');
sort($names);
pcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['total'] ?? 0) === 3 && $names === ['docs', 'empty', 'root.txt'], 'archive/list lists root children', $r['json'] ?? $r['body']);
$r = papi('POST', '/api/fs/archive/list', ['path' => '/local/archives/sample.zip', 'password' => '', 'archive_pass' => '', 'inner_path' => '/docs', 'page' => 1, 'per_page' => 0]);
$names = array_column($r['json']['data']['content'] ?? [], 'name');
sort($names);
pcheck(($r['json']['data']['total'] ?? 0) === 2 && $names === ['hello.txt', 'sub'], 'archive/list lists children of inner_path', $r['json'] ?? $r['body']);
$r = papi('POST', '/api/fs/archive/list', ['path' => '/local/archives/sample.zip', 'password' => '', 'archive_pass' => '', 'inner_path' => '/docs', 'page' => 2, 'per_page' => 1]);
pcheck(($r['json']['data']['total'] ?? 0) === 2 && count($r['json']['data']['content'] ?? []) === 1, 'archive/list pagination works', $r['json'] ?? $r['body']);

$url = $rawUrl . '?sign=' . rawurlencode($sign) . '&inner=' . rawurlencode('/docs/hello.txt');
$r = preq('GET', $url);
pcheck($r['status'] === 200 && $r['body'] === 'inside hello' && str_contains($r['headers']['content-type'] ?? '', 'text/plain'), '/ae streams inner file with signed URL', ['status' => $r['status'], 'headers' => $r['headers'], 'body' => $r['body']]);
$r = preq('HEAD', $url, null, [], null, true);
pcheck($r['status'] === 200 && $r['body'] === '' && (int) ($r['headers']['content-length'] ?? 0) === 12, '/ae HEAD returns headers only', ['status' => $r['status'], 'headers' => $r['headers']]);
$r = preq('GET', $rawUrl . '?inner=' . rawurlencode('/docs/hello.txt'));
pcheck($r['status'] === 401, '/ae without sign -> 401 html', $r['status']);
$r = preq('GET', $rawUrl . '?sign=bad:0&inner=' . rawurlencode('/docs/hello.txt'));
pcheck($r['status'] === 401, '/ae with bad sign -> 401', $r['status']);
$r = preq('GET', $rawUrl . '?sign=' . rawurlencode($sign) . '&inner=' . rawurlencode('/docs/missing.txt'));
pcheck($r['status'] === 404, '/ae missing inner file -> 404', $r['status']);

// tar.gz support (PharData)
$r = papi('POST', '/api/fs/archive/meta', ['path' => '/local/archives/sample.tar.gz', 'password' => '', 'archive_pass' => '']);
$tmeta = $r['json']['data'] ?? [];
$tnames = array_column($tmeta['content'] ?? [], 'name');
sort($tnames);
pcheck(($r['json']['code'] ?? 0) === 200 && $tnames === ['a', 'top.txt'] && ($tmeta['content'][0]['children'][0]['name'] ?? '') === 'b.txt', 'archive/meta parses tar.gz via PharData', $r['json'] ?? $r['body']);
$turl = (string) ($tmeta['raw_url'] ?? '') . '?sign=' . rawurlencode((string) ($tmeta['sign'] ?? '')) . '&inner=' . rawurlencode('/a/b.txt');
$r = preq('GET', $turl);
pcheck($r['status'] === 200 && $r['body'] === 'tar b', '/ae extracts entry from tar.gz', ['status' => $r['status'], 'body' => $r['body']]);

echo "== Archive decompress (background task) ==\n";
prm($fixture . '/out');
$before = doneCount('decompress');
$r = papi('POST', '/api/fs/archive/decompress', ['src_dir' => '/local/archives', 'dst_dir' => '/local/out', 'name' => 'sample.zip', 'archive_pass' => '', 'inner_path' => '/', 'cache_full' => true, 'put_into_new_dir' => false, 'overwrite' => true]);
$taskData = $r['json']['data']['task'] ?? [];
pcheck(($r['json']['code'] ?? 0) === 200 && count($taskData) === 1 && ($taskData[0]['id'] ?? '') !== '', 'archive/decompress creates a decompress task', $r['json'] ?? $r['body']);
$done = wtasks('decompress', $before + 1);
pcheck(($done[count($done) - 1]['state'] ?? '') === 'succeeded' && @file_get_contents($fixture . '/out/docs/hello.txt') === 'inside hello' && @file_get_contents($fixture . '/out/docs/sub/deep.txt') === 'deep' && @file_get_contents($fixture . '/out/root.txt') === 'root file' && is_dir($fixture . '/out/empty'), 'decompress task extracts zip tree into dst_dir', ['done' => $done, 'files' => @scandir($fixture . '/out')]);

prm($fixture . '/out2');
@mkdir($fixture . '/out2/sample/docs', 0777, true);
file_put_contents($fixture . '/out2/sample/docs/hello.txt', 'existing');
$before = doneCount('decompress');
$r = papi('POST', '/api/fs/archive/decompress', ['src_dir' => '/local/archives', 'dst_dir' => '/local/out2', 'name' => 'sample.zip', 'archive_pass' => '', 'inner_path' => '/docs', 'cache_full' => true, 'put_into_new_dir' => true, 'overwrite' => false]);
$done = wtasks('decompress', $before + 1);
pcheck(($r['json']['code'] ?? 0) === 200 && ($done[count($done) - 1]['state'] ?? '') === 'succeeded' && @file_get_contents($fixture . '/out2/sample/docs/hello.txt') === 'existing' && @file_get_contents($fixture . '/out2/sample/docs/sub/deep.txt') === 'deep' && !file_exists($fixture . '/out2/sample/root.txt'), 'decompress inner_path + put_into_new_dir + overwrite=false skips existing files', ['done' => $done]);

$before = doneCount('decompress');
$r = papi('POST', '/api/fs/archive/decompress', ['src_dir' => '/local/archives', 'dst_dir' => '/local/out3', 'name' => 'sample.tar.gz', 'archive_pass' => '', 'inner_path' => '/', 'put_into_new_dir' => false, 'overwrite' => true]);
$done = wtasks('decompress', $before + 1);
pcheck(($r['json']['code'] ?? 0) === 200 && ($done[count($done) - 1]['state'] ?? '') === 'succeeded' && @file_get_contents($fixture . '/out3/a/b.txt') === 'tar b' && @file_get_contents($fixture . '/out3/top.txt') === 'tar top', 'decompress task extracts tar.gz', $done);

$r = papi('POST', '/api/fs/archive/decompress', ['src_dir' => '/local/archives', 'dst_dir' => '/local/out', 'name' => 'hello.txt', 'archive_pass' => '', 'inner_path' => '/', 'put_into_new_dir' => false, 'overwrite' => true]);
pcheck(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'unsupported archive'), 'decompress rejects unsupported extension', $r['json'] ?? $r['body']);

prm($fixture . '/out');
prm($fixture . '/out2');
prm($fixture . '/out3');

echo "== Search index ==\n";
$r = papi('GET', '/api/admin/index/progress');
pcheck(($r['json']['code'] ?? 0) === 200 && isset($r['json']['data']['is_done']), 'GET /api/admin/index/progress returns progress shape', $r['json'] ?? $r['body']);
// enable built-in index
$r = papi('POST', '/api/admin/setting/save', [['key' => 'search_index', 'value' => 'database', 'type' => 'select', 'group' => 6, 'flag' => 0, 'options' => 'database,database_non_full_text,bleve,meilisearch,none']]);
pcheck(($r['json']['code'] ?? 0) === 200, 'enable search_index=database in settings', $r['json'] ?? $r['body']);
$r = papi('POST', '/api/admin/index/build');
pcheck(($r['json']['code'] ?? 0) === 200, 'POST /api/admin/index/build starts background indexer', $r['json'] ?? $r['body']);
$deadline = microtime(true) + 25;
$progress = null;
do {
    usleep(200000);
    $progress = papi('GET', '/api/admin/index/progress')['json']['data'] ?? null;
    if (is_array($progress) && ($progress['is_done'] ?? false) === true) {
        break;
    }
} while (microtime(true) < $deadline);
pcheck(is_array($progress) && $progress['is_done'] === true && $progress['obj_count'] > 5 && $progress['error'] === '' && $progress['last_done_time'] !== null, 'index build completes with obj_count and no error', $progress);

$r = papi('POST', '/api/fs/search', ['parent' => '/local', 'keywords' => 'hello', 'scope' => 0, 'page' => 1, 'per_page' => 10, 'password' => '']);
$found = $r['json']['data']['content'] ?? [];
pcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['total'] ?? 0) >= 1 && in_array('hello.txt', array_column($found, 'name'), true) && in_array('/local', array_column($found, 'parent'), true), 'indexed search finds hello.txt via FTS', $r['json'] ?? $r['body']);
$r = papi('POST', '/api/fs/search', ['parent' => '/local', 'keywords' => 'nested', 'scope' => 0, 'page' => 1, 'per_page' => 10, 'password' => '']);
$item = $r['json']['data']['content'][0] ?? [];
pcheck(($item['name'] ?? '') === 'nested.txt' && ($item['parent'] ?? '') === '/local/subdir' && ($item['type'] ?? 0) === 4, 'indexed search returns nested node with parent/type', $r['json']['data'] ?? $r['body']);
$r = papi('POST', '/api/fs/search', ['parent' => '/local', 'keywords' => 'subdir', 'scope' => 1, 'page' => 1, 'per_page' => 10, 'password' => '']);
pcheck(array_column($r['json']['data']['content'] ?? [], 'name') === ['subdir'] && ($r['json']['data']['content'][0]['is_dir'] ?? null) === true, 'indexed search scope=1 returns only dirs', $r['json']['data'] ?? $r['body']);
$r = papi('POST', '/api/fs/search', ['parent' => '/local', 'keywords' => 'hello', 'scope' => 2, 'page' => 1, 'per_page' => 10, 'password' => '']);
pcheck(in_array('hello.txt', array_column($r['json']['data']['content'] ?? [], 'name'), true) && !in_array('subdir', array_column($r['json']['data']['content'] ?? [], 'name'), true), 'indexed search scope=2 returns only files', $r['json']['data'] ?? $r['body']);
$r = papi('POST', '/api/fs/search', ['parent' => '/local', 'keywords' => 'ell', 'scope' => 0, 'page' => 1, 'per_page' => 10, 'password' => '']);
pcheck(in_array('hello.txt', array_column($r['json']['data']['content'] ?? [], 'name'), true), 'indexed search supports substring keywords (trigram/FTS)', $r['json']['data'] ?? $r['body']);
$r = papi('POST', '/api/fs/search', ['parent' => '/local', 'keywords' => '', 'scope' => 0, 'page' => 1, 'per_page' => 10, 'password' => '']);
pcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['total'] ?? -1) === 0, 'indexed search empty keywords -> empty result', $r['json']['data'] ?? $r['body']);

// update: stale index does not see a newly added file until update is run for that path
$marker = $fixture . '/fresh_index_marker.txt';
file_put_contents($marker, 'fresh');
$r = papi('POST', '/api/fs/search', ['parent' => '/local', 'keywords' => 'fresh_index_marker', 'scope' => 0, 'page' => 1, 'per_page' => 10, 'password' => '']);
pcheck(($r['json']['data']['total'] ?? -1) === 0, 'before update the index is a snapshot (new file not found)', $r['json']['data'] ?? $r['body']);
$deadline = microtime(true) + 25;
$r = papi('POST', '/api/admin/index/update', ['paths' => ['/local'], 'max_depth' => 20]);
pcheck(($r['json']['code'] ?? 0) === 200, 'POST /api/admin/index/update starts update for /local', $r['json'] ?? $r['body']);
do {
    usleep(200000);
    $progress = papi('GET', '/api/admin/index/progress')['json']['data'] ?? null;
    if (is_array($progress) && ($progress['is_done'] ?? false) === true) {
        break;
    }
} while (microtime(true) < $deadline);
$r = papi('POST', '/api/fs/search', ['parent' => '/local', 'keywords' => 'fresh_index_marker', 'scope' => 0, 'page' => 1, 'per_page' => 10, 'password' => '']);
pcheck(($progress['is_done'] ?? false) === true && ($progress['error'] ?? 'x') === '' && ($r['json']['data']['total'] ?? 0) === 1 && ($r['json']['data']['content'][0]['name'] ?? '') === 'fresh_index_marker.txt', 'index update picks up new file under updated path', ['progress' => $progress, 'search' => $r['json']['data'] ?? $r['body']]);
@unlink($marker);

$r = papi('POST', '/api/admin/index/stop');
pcheck(($r['json']['code'] ?? 0) === 400 && ($r['json']['message'] ?? '') === 'index is not running', 'index/stop when idle -> 400 index is not running', $r['json'] ?? $r['body']);
$r = papi('POST', '/api/admin/index/update', ['paths' => [], 'max_depth' => 0]);
pcheck(($r['json']['code'] ?? 0) === 400, 'index/update without paths -> 400', $r['json'] ?? $r['body']);
$r = papi('POST', '/api/admin/index/clear');
pcheck(($r['json']['code'] ?? 0) === 200, 'POST /api/admin/index/clear clears index', $r['json'] ?? $r['body']);
$r = papi('GET', '/api/admin/index/progress');
pcheck(($r['json']['data']['obj_count'] ?? -1) === 0 && ($r['json']['data']['is_done'] ?? false) === true, 'progress reset after clear', $r['json'] ?? $r['body']);
$r = papi('POST', '/api/fs/search', ['parent' => '/local', 'keywords' => 'hello', 'scope' => 0, 'page' => 1, 'per_page' => 10, 'password' => '']);
pcheck(($r['json']['data']['total'] ?? -1) === 0, 'search uses (empty) index while search_index is enabled', $r['json']['data'] ?? $r['body']);

// also verify tar archives can be indexed/decompressed? covered above. Restore search_index=none
$r = papi('POST', '/api/admin/setting/save', [['key' => 'search_index', 'value' => 'none', 'type' => 'select', 'group' => 6, 'flag' => 0, 'options' => 'database,database_non_full_text,bleve,meilisearch,none']]);
$r = papi('POST', '/api/fs/search', ['parent' => '/local', 'keywords' => 'hello', 'scope' => 0, 'page' => 1, 'per_page' => 10, 'password' => '']);
pcheck(($r['json']['data']['total'] ?? 0) >= 1, 'with search_index=none search falls back to live traversal', $r['json']['data'] ?? $r['body']);

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
