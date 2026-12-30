<?php

declare(strict_types=1);

/**
 * Meilisearch search backend tests (self-contained mock Meilisearch server).
 *
 * Usage: php tests/meilisearch_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Fs\IndexService;
use OpenList\Fs\MeilisearchService;

$passed = 0;
$failed = 0;
function msck(bool $cond, string $label, mixed $debug = null): void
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

function msrm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? msrm($p) : @unlink($p);
    }
    @rmdir($dir);
}

function msHttp(string $method, string $url, mixed $json = null): array
{
    $ch = curl_init($url);
    $headers = [];
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $headers]);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'json' => json_decode($body, true), 'body' => $body];
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-meili-' . bin2hex(random_bytes(4));
$data = $tmp . '/data';
$fx = $tmp . '/fixture';
$mockState = $tmp . '/mock';
mkdir($data, 0777, true);
mkdir($fx . '/sub/deep', 0777, true);
mkdir($mockState, 0777, true);
file_put_contents($fx . '/hello.txt', 'hello world');
file_put_contents($fx . '/sub/nested.txt', 'nested payload');
file_put_contents($fx . '/sub/deep/item.txt', 'deep item');

$probe = @stream_socket_server('tcp://127.0.0.1:0', $en, $es);
if ($probe === false) {
    echo "failed to allocate port: $es\n";
    exit(1);
}
$pn = (string) stream_socket_get_name($probe, false);
$port = (int) substr($pn, strrpos($pn, ':') + 1);
fclose($probe);
$cmd = [PHP_BINARY];
$ini = php_ini_loaded_file();
if (is_string($ini) && $ini !== '') {
    $cmd[] = '-c';
    $cmd[] = $ini;
}
$cmd[] = '-S';
$cmd[] = '127.0.0.1:' . $port;
$cmd[] = __DIR__ . DIRECTORY_SEPARATOR . 'mock_meilisearch.php';
$env = getenv();
if (!is_array($env)) {
    $env = [];
}
$env['MOCK_MEILI_STATE'] = $mockState;
$log = $tmp . '/mock.log';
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
    echo "mock meilisearch failed to start\n";
    if (is_file($log)) {
        echo (string) file_get_contents($log) . "\n";
    }
    msrm($tmp);
    exit(1);
}

putenv('OPENLIST_DATA=' . $data);
$_ENV['OPENLIST_DATA'] = $data;
$_SERVER['OPENLIST_DATA'] = $data;
putenv('OPENLIST_MEILISEARCH_HOST=' . $mockBase);
putenv('OPENLIST_MEILISEARCH_API_KEY=secret-key');
putenv('OPENLIST_MEILISEARCH_INDEX=testidx');
foreach (['OPENLIST_MEILISEARCH_HOST', 'OPENLIST_MEILISEARCH_API_KEY', 'OPENLIST_MEILISEARCH_INDEX'] as $n) {
    $_ENV[$n] = (string) getenv($n);
    $_SERVER[$n] = (string) getenv($n);
}

try {
    $app = App::boot($root);
    $app->store->createStorage(['mount_path' => '/local', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fx]), 'status' => 'work', 'disabled' => false]);
    $app->settings->set('search_index', 'meilisearch');
    msck(($app->config->data['meilisearch']['host'] ?? '') === $mockBase
        && ($app->config->data['meilisearch']['index'] ?? '') === 'testidx'
        && ($app->config->data['meilisearch']['api_key'] ?? '') === 'secret-key',
        'OPENLIST_MEILISEARCH_* env overrides populate config host/index/api_key');

    $idx = new IndexService($app);
    $idx->runWorker('build', ['/'], 20);
    $progress = $idx->progress();
    msck($progress['is_done'] === true && $progress['error'] === '' && $progress['obj_count'] === 6,
        'Meilisearch build runs synchronously via runWorker and records progress (including /local mount dir)', $progress);

    $state = msHttp('GET', $mockBase . '/__state')['json'] ?? [];
    $mi = $state['indexes']['testidx'] ?? null;
    msck(is_array($mi) && ($mi['primaryKey'] ?? '') === 'id', 'Meilisearch backend creates index with primaryKey=id', $mi ? array_keys($mi) : null);
    $fa = $mi['filterable_attributes'] ?? [];
    $sa = $mi['searchable_attributes'] ?? [];
    $pg = $mi['pagination']['maxTotalHits'] ?? 0;
    msck(array_diff(['parent', 'is_dir', 'name', 'parent_hash', 'parent_path_hashes'], $fa) === []
        && $sa === ['name'] && $pg === 2147483647,
        'Meilisearch backend configures filterable/searchable attributes and maxTotalHits', ['filterable' => $fa, 'searchable' => $sa, 'max' => $pg]);
    $docs = array_values($mi['documents'] ?? []);
    $byName = [];
    foreach ($docs as $d) {
        $byName[(string) ($d['name'] ?? '')] = $d;
    }
    $helloHash = sha1('/local/hello.txt');
    $subHash = sha1('/local/sub');
    $dh = $byName['hello.txt'] ?? [];
    msck(count($docs) === 6 && isset($byName['local'], $byName['hello.txt'], $byName['nested.txt'], $byName['item.txt'], $byName['sub'], $byName['deep']),
        'build uploads all scanned files and directories as documents (including mount dir)', array_keys($byName));
    msck(($dh['id'] ?? '') === $helloHash && ($dh['parent'] ?? '') === '/local' && ($dh['is_dir'] ?? true) === false
        && ($dh['size'] ?? -1) === 11 && ($dh['parent_hash'] ?? '') === sha1('/local'),
        'document fields match Go layout (id/parent/is_dir/size/parent_hash)', $dh);
    $expectedHashes = [sha1('/'), sha1('/local')];
    msck(array_values(array_intersect($expectedHashes, $dh['parent_path_hashes'] ?? [])) === $expectedHashes
        && count($dh['parent_path_hashes'] ?? []) === 2,
        'root-level document parent_path_hashes contains hashes of / and /local', $dh['parent_path_hashes'] ?? []);
    $nd = $byName['nested.txt'] ?? [];
    msck(($nd['parent'] ?? '') === '/local/sub'
        && in_array(sha1('/local/sub'), $nd['parent_path_hashes'] ?? [], true)
        && in_array(sha1('/'), $nd['parent_path_hashes'] ?? [], true),
        'nested document carries full parent hierarchy hashes', $nd);
    $authOk = false;
    foreach ($state['history'] ?? [] as $h) {
        if (($h['auth'] ?? '') === 'Bearer secret-key') {
            $authOk = true;
            break;
        }
    }
    msck($authOk, 'Meilisearch requests include Authorization: Bearer api_key');

    $user = $app->store->userByRole(Users::ROLE_ADMIN);
    msck(is_array($user), 'admin user available for permission-aware search');
    [$nodes, $total] = $idx->search($user, '/local', 'hello', 0, 1, 10, '');
    msck($total === 1 && ($nodes[0]['name'] ?? '') === 'hello.txt' && ($nodes[0]['parent'] ?? '') === '/local' && ($nodes[0]['is_dir'] ?? true) === false,
        'Meilisearch search returns file node for keyword under /local', ['total' => $total, 'nodes' => $nodes]);
    [$nodes, $total] = $idx->search($user, '/local', 'nested', 0, 1, 10, '');
    msck($total === 1 && ($nodes[0]['name'] ?? '') === 'nested.txt' && ($nodes[0]['parent'] ?? '') === '/local/sub',
        'Meilisearch search finds descendants via parent_path_hashes filter', ['total' => $total, 'nodes' => $nodes]);
    [$nodes, $total] = $idx->search($user, '/local', 'sub', 1, 1, 10, '');
    msck($total === 1 && ($nodes[0]['name'] ?? '') === 'sub' && ($nodes[0]['is_dir'] ?? false) === true,
        'scope=1 filters to directories', ['total' => $total, 'nodes' => $nodes]);
    [$nodes, $total] = $idx->search($user, '/local', 'txt', 2, 1, 10, '');
    $allFiles = $total === 3;
    foreach ($nodes as $n) {
        if (($n['is_dir'] ?? true) !== false) {
            $allFiles = false;
        }
    }
    msck($allFiles, 'scope=2 filters to files', ['total' => $total, 'nodes' => $nodes]);
    $history = msHttp('GET', $mockBase . '/__state')['json']['history'] ?? [];
    $lastSearch = null;
    foreach ($history as $h) {
        if (($h['method'] ?? '') === 'POST' && str_ends_with((string) ($h['path'] ?? ''), '/search')) {
            $lastSearch = $h;
        }
    }
    $sbody = $lastSearch['body'] ?? [];
    msck(($sbody['attributesToSearchOn'] ?? []) === ['name'] && ($sbody['q'] ?? '') === 'txt'
        && ($sbody['filter'] ?? '') === 'is_dir = false AND parent_path_hashes = \'' . sha1('/local') . '\'',
        'search request body carries q/attributesToSearchOn/filter exactly like Go', $sbody);
    [$nodes, $total] = $idx->search($user, '/local/sub/deep', 'nested', 0, 1, 10, '');
    msck($total === 0 && $nodes === [], 'parent filter scopes search to descendants of the requested parent', $nodes);
    [$nodes, $total] = $idx->search($user, '/local', '', 0, 1, 10, '');
    msck($total === 0 && $nodes === [], 'empty keywords returns empty result without querying');

    // Update path: remove hello, add added, rerun worker update for /local.
    @unlink($fx . '/hello.txt');
    file_put_contents($fx . '/added.txt', 'added file');
    $idx->runWorker('update', ['/local'], 20);
    $mi = msHttp('GET', $mockBase . '/__state')['json']['indexes']['testidx'] ?? [];
    $names = [];
    foreach (array_values($mi['documents'] ?? []) as $d) {
        $names[] = (string) ($d['name'] ?? '');
    }
    sort($names);
    msck(in_array('added.txt', $names, true) && !in_array('hello.txt', $names, true) && count($names) === 5,
        'index update deletes prefix docs and reindexes the updated subtree', $names);
    [$nodes, $total] = $idx->search($user, '/local', 'hello', 0, 1, 10, '');
    msck($total === 0, 'removed file is no longer returned by Meilisearch search');
    [$nodes, $total] = $idx->search($user, '/local', 'added', 0, 1, 10, '');
    msck($total === 1 && ($nodes[0]['name'] ?? '') === 'added.txt', 'newly added file is searchable after update');

    // Auto update hook with Meilisearch: write hook upserts new children; list hook removes deleted ones.
    $app->settings->set('auto_update_index', 'true');
    $app->settings->set('handle_hook_after_writing', 'true');
    $srcTmp = $tmp . '/auto-src.txt';
    file_put_contents($srcTmp, 'auto indexed content');
    $app->fs->rawPut('/local', 'auto.txt', $srcTmp, time());
    $mi = msHttp('GET', $mockBase . '/__state')['json']['indexes']['testidx'] ?? [];
    $names = array_map(static fn (array $d): string => (string) ($d['name'] ?? ''), array_values($mi['documents'] ?? []));
    msck(in_array('auto.txt', $names, true), 'auto_update_index write hook upserts new file into Meilisearch immediately', $names);
    [$nodes, $total] = $idx->search($user, '/local', 'auto', 0, 1, 10, '');
    msck($total === 1 && ($nodes[0]['name'] ?? '') === 'auto.txt', 'auto-updated Meilisearch document is searchable');
    $app->fs->rawRemove('/local/auto.txt');
    $app->fs->rawList('/local', false, true);
    $mi = msHttp('GET', $mockBase . '/__state')['json']['indexes']['testidx'] ?? [];
    $names = array_map(static fn (array $d): string => (string) ($d['name'] ?? ''), array_values($mi['documents'] ?? []));
    msck(!in_array('auto.txt', $names, true), 'auto_update_index list hook deletes removed file from Meilisearch', $names);
    [$nodes, $total] = $idx->search($user, '/local', 'auto', 0, 1, 10, '');
    msck($total === 0, 'auto-removed Meilisearch document no longer returned by search');
    $app->settings->set('auto_update_index', 'false');
    $app->settings->set('handle_hook_after_writing', 'false');

    $idx->clear();
    $mi = msHttp('GET', $mockBase . '/__state')['json']['indexes']['testidx'] ?? [];
    $progress = $idx->progress();
    msck(($mi['documents'] ?? null) === [] && $progress['obj_count'] === 0 && $progress['is_done'] === true,
        'clear deletes all Meilisearch documents and resets progress', $progress);

    // Missing index uid is reported cleanly.
    $oldIndex = $app->config->data['meilisearch']['index'];
    $app->config->data['meilisearch']['index'] = '';
    $blankErr = '';
    try {
        (new MeilisearchService($app))->ensureIndex();
    } catch (\Throwable $e) {
        $blankErr = $e->getMessage();
    }
    $app->config->data['meilisearch']['index'] = $oldIndex;
    msck(str_contains($blankErr, 'meilisearch index is blank'), 'blank meilisearch index reports actionable error', $blankErr);

    $hashHierarchy = MeilisearchService::pathHierarchy('/a/b');
    msck($hashHierarchy === ['/', '/a', '/a/b'], 'pathHierarchy mirrors Go GetPathHierarchy order', $hashHierarchy);
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc);
        @proc_close($proc);
    }
    foreach (['OPENLIST_MEILISEARCH_HOST', 'OPENLIST_MEILISEARCH_API_KEY', 'OPENLIST_MEILISEARCH_INDEX'] as $n) {
        putenv($n);
        unset($_ENV[$n], $_SERVER[$n]);
    }
    msrm($tmp);
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
