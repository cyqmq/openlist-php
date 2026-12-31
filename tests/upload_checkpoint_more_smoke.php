<?php

declare(strict_types=1);

/**
 * Self-contained smoke test for cross-request upload checkpoints:
 *  - UploadCheckpoint key derivation, TTL, delete and part-progress helpers
 *  - Open123Driver end-to-end resume across separate put() calls using a
 *    loopback mock server (no external network), including stale-session reset
 *    and checkpoint cleanup after completion.
 *
 * Usage: php tests/upload_checkpoint_more_smoke.php
 */

$dataDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-ucp-more-data-' . bin2hex(random_bytes(4));
mkdir($dataDir, 0777, true);
$dataDir = realpath($dataDir) ?: $dataDir;
putenv('OPENLIST_DATA=' . $dataDir);

require __DIR__ . '/../src/autoload.php';

use OpenList\Driver\Open123Driver;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;

$passed = 0;
$failed = 0;

function ucm_check(bool $cond, string $label, mixed $debug = null): void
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

function ucm_rm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? ucm_rm($p) : @unlink($p);
    }
    @rmdir($dir);
}

function ucm_state_load(string $file): array
{
    $raw = @file_get_contents($file);
    $d = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($d) ? $d : [];
}

function ucm_state_save(string $file, array $state): void
{
    file_put_contents($file, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-ucp-more-' . bin2hex(random_bytes(4));
mkdir($tmp, 0777, true);
$proc = null;
$workDir = '';

try {
    echo "== UploadCheckpoint key + helpers ==\n";

    $storageA = ['id' => 7, 'mount_path' => '/cloud/a'];
    $storageB = ['id' => 8, 'mount_path' => '/cloud/a'];
    $storageC = ['id' => 7, 'mount_path' => '/cloud/b'];
    $hash = strtoupper(sha1('checkpoint-content'));
    $keyA = UploadCheckpoint::keyFor('123open', $storageA, '/dir/file.bin', 123, $hash);
    $keyA2 = UploadCheckpoint::keyFor('123open', $storageA, '/dir/file.bin', 123, strtolower($hash));
    ucm_check($keyA === $keyA2, 'keyFor is deterministic and hash case-insensitive', [$keyA, $keyA2]);
    ucm_check(str_contains($keyA, '123open|7|/cloud/a|/dir/file.bin|123|'), 'keyFor embeds driver, id, mount, path, size, hash', $keyA);
    ucm_check($keyA !== UploadCheckpoint::keyFor('other', $storageA, '/dir/file.bin', 123, $hash), 'key changes with driver id');
    ucm_check($keyA !== UploadCheckpoint::keyFor('123open', $storageB, '/dir/file.bin', 123, $hash), 'key changes with storage id');
    ucm_check($keyA !== UploadCheckpoint::keyFor('123open', $storageC, '/dir/file.bin', 123, $hash), 'key changes with mount path');
    ucm_check($keyA !== UploadCheckpoint::keyFor('123open', $storageA, '/dir/other.bin', 123, $hash), 'key changes with target path');
    ucm_check($keyA !== UploadCheckpoint::keyFor('123open', $storageA, '/dir/file.bin', 124, $hash), 'key changes with file size');
    ucm_check($keyA !== UploadCheckpoint::keyFor('123open', $storageA, '/dir/file.bin', 123, sha1('different')), 'key changes with content hash');
    ucm_check(
        UploadCheckpoint::keyFor('d', $storageA, 'dir\\file.bin', 1, 'abc') === 'd|7|/cloud/a|/dir/file.bin|1|abc',
        'keyFor normalizes slashes and leading slash'
    );

    $cp = UploadCheckpoint::forUpload('123open', $storageA, '/dir/file.bin', 123, $hash, 86400, $tmp);
    ucm_check(
        str_replace('\\', '/', $cp->path()) === str_replace('\\', '/', $tmp . '/cache/upload_checkpoint/' . hash('sha256', $keyA) . '.json'),
        'forUpload path is cache/upload_checkpoint/<sha256(key)>.json',
        $cp->path()
    );
    ucm_check($cp->load() === null, 'missing checkpoint loads null');
    $cp->save(['session' => 'S1', 'done_parts' => [1]]);
    $loaded = $cp->load();
    ucm_check(
        is_array($loaded) && ($loaded['session'] ?? '') === 'S1' && ($loaded['done_parts'] ?? []) === [1] && is_int($loaded['created_at'] ?? null),
        'saved checkpoint round-trips with created_at',
        $loaded
    );
    $cp2 = UploadCheckpoint::forUpload('123open', $storageA, '/dir/file.bin', 123, sha1('different'), 86400, $tmp);
    ucm_check($cp2->load() === null && $cp2->path() !== $cp->path(), 'different content hash uses an isolated checkpoint');

    // TTL expiry removes the file.
    $ttlCp = UploadCheckpoint::forUpload('ttl', $storageA, '/x', 1, 'h', 30, $tmp);
    $ttlCp->save(['session' => 'old']);
    $raw = json_decode((string) file_get_contents($ttlCp->path()), true);
    $raw['created_at'] = time() - 120;
    file_put_contents($ttlCp->path(), json_encode($raw));
    ucm_check($ttlCp->load() === null && !is_file($ttlCp->path()), 'expired checkpoint returns null and is removed');
    $ttlCp->save(['session' => 'fresh']);
    ucm_check(($ttlCp->load()['session'] ?? '') === 'fresh', 'checkpoint rewrite works after expiry cleanup');
    $ttlCp->delete();
    ucm_check(!is_file($ttlCp->path()) && $ttlCp->load() === null, 'delete removes checkpoint');
    $ttlCp->delete();
    ucm_check(true, 'delete on missing checkpoint is a safe no-op');
    file_put_contents($cp2->path(), '{broken');
    ucm_check($cp2->load() === null && !is_file($cp2->path()), 'malformed checkpoint is removed safely');

    $state0 = [];
    ucm_check(UploadCheckpoint::partsFromState($state0) === [], 'partsFromState empty state -> []');
    $state1 = ['done_parts' => [3, 1, 3, 0, -2, '2', 'bad']];
    ucm_check(UploadCheckpoint::partsFromState($state1) === [1, 2, 3], 'partsFromState filters invalid values, de-dupes and sorts');
    $state2 = UploadCheckpoint::markPartDone($state0, 2);
    $state2 = UploadCheckpoint::markPartDone($state2, 2);
    ucm_check(($state2['done_parts'] ?? []) === [2], 'markPartDone is idempotent', $state2);
    $state2 = UploadCheckpoint::markPartDone($state2, 1);
    ucm_check(($state2['done_parts'] ?? []) === [1, 2], 'markPartDone keeps sorted order', $state2);
    ucm_check(UploadCheckpoint::isPartDone($state2, 1) && !UploadCheckpoint::isPartDone($state2, 3), 'isPartDone checks completed parts');
    ucm_check(UploadCheckpoint::nextPart($state2, 5) === 3, 'nextPart returns first missing part');
    ucm_check(UploadCheckpoint::nextPart(['done_parts' => [1, 2, 3]], 3) === 4, 'nextPart returns total+1 when all done');
    ucm_check(UploadCheckpoint::nextPart($state0, 4) === 1, 'nextPart starts at 1 for empty state');

    // Simulated resumption cycle: skip part 1, upload part 2, complete cleanup.
    $cycle = UploadCheckpoint::forUpload('cycle', $storageA, '/big.bin', 16, 'hash', 86400, $tmp);
    $cycle->save(['session' => 'S9', 'done_parts' => []]);
    $resumed = $cycle->load();
    ucm_check(!UploadCheckpoint::isPartDone($resumed, 1), 'fresh session uploads part 1');
    $resumed = UploadCheckpoint::markPartDone($resumed, 1);
    $cycle->save($resumed);
    $resumed = $cycle->load();
    ucm_check(UploadCheckpoint::isPartDone($resumed, 1), 'resumed session skips already uploaded part 1');
    ucm_check(!UploadCheckpoint::isPartDone($resumed, 2), 'resumed session uploads missing part 2');
    $resumed = UploadCheckpoint::markPartDone($resumed, 2);
    $cycle->save($resumed);
    ucm_check(UploadCheckpoint::partsFromState($cycle->load()) === [1, 2], 'all parts recorded before complete');
    $cycle->delete(); // complete cleanup
    ucm_check($cycle->load() === null && !is_file($cycle->path()), 'complete cleanup removes checkpoint');

    // Stale session reset: discard invalid state and start with a clean payload.
    $cycle->save(['session' => 'stale', 'done_parts' => [1]]);
    $stale = $cycle->load();
    $staleValid = is_array($stale) && ($stale['session'] ?? '') === 'S9';
    if (!$staleValid) {
        $cycle->delete();
        $stale = ['session' => 'fresh', 'done_parts' => []];
        $cycle->save($stale);
    }
    ucm_check(($cycle->load()['session'] ?? '') === 'fresh' && UploadCheckpoint::partsFromState($cycle->load()) === [], 'stale checkpoint reset starts clean');
    $cycle->delete();

    echo "== Open123 cross-request resume (loopback mock) ==\n";

    $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($probe === false) {
        throw new RuntimeException('failed to allocate loopback port: ' . $errstr);
    }
    $name = (string) stream_socket_get_name($probe, false);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    fclose($probe);

    $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-ucp-more-work-' . bin2hex(random_bytes(4));
    mkdir($workDir, 0777, true);
    $stateFile = $workDir . DIRECTORY_SEPARATOR . 'mock_state.json';
    ucm_state_save($stateFile, [
        'slice_size' => 8,
        'fail_slice' => 2,
        'create_calls' => 0,
        'slice_calls' => 0,
        'uploaded_slices' => [],
        'uploads' => [],
        'files' => [],
        'completed' => [],
    ]);
    $routerFile = $workDir . DIRECTORY_SEPARATOR . 'router.php';
    $routerCode = <<<'PHP'
<?php
declare(strict_types=1);
$stateFile = __STATE_FILE__;
function mload(string $f): array {
    $raw = @file_get_contents($f);
    $d = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($d) ? $d : [];
}
function msave(string $f, array $s): void {
    file_put_contents($f, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}
function mout(array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$st = mload($stateFile);
if ($path === '/health') {
    mout(['ok' => true]);
}
if ($path === '/upload/v2/file/sha1_reuse' && $method === 'POST') {
    mout(['code' => 0, 'message' => 'ok', 'data' => ['reuse' => false]]);
}
if ($path === '/upload/v2/file/create' && $method === 'POST') {
    $body = json_decode((string) file_get_contents('php://input'), true);
    $body = is_array($body) ? $body : [];
    $st['create_calls'] = (int) ($st['create_calls'] ?? 0) + 1;
    $sid = 'S' . $st['create_calls'];
    $uploads = is_array($st['uploads'] ?? null) ? $st['uploads'] : [];
    $uploads[$sid] = [
        'filename' => (string) ($body['filename'] ?? ''),
        'size' => (int) ($body['size'] ?? 0),
        'chunks' => [],
    ];
    $st['uploads'] = $uploads;
    msave($stateFile, $st);
    $baseUrl = 'http://' . (string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1');
    mout(['code' => 0, 'message' => 'ok', 'data' => [
        'fileID' => 0,
        'preuploadID' => $sid,
        'reuse' => false,
        'sliceSize' => (int) ($st['slice_size'] ?? 8),
        'servers' => [$baseUrl],
    ]]);
}
if ($path === '/upload/v2/file/slice' && $method === 'POST') {
    $sid = (string) ($_POST['preuploadID'] ?? '');
    $sliceNo = (int) ($_POST['sliceNo'] ?? 0);
    $sliceMd5 = strtolower((string) ($_POST['sliceMD5'] ?? ''));
    $st['slice_calls'] = (int) ($st['slice_calls'] ?? 0) + 1;
    $uploads = is_array($st['uploads'] ?? null) ? $st['uploads'] : [];
    if (!isset($uploads[$sid])) {
        msave($stateFile, $st);
        mout(['code' => 500, 'message' => 'upload session not found'], 500);
    }
    if ((int) ($st['fail_slice'] ?? 0) === $sliceNo) {
        msave($stateFile, $st);
        mout(['code' => 500, 'message' => 'simulated slice failure'], 500);
    }
    if (!isset($_FILES['slice']['tmp_name'])) {
        msave($stateFile, $st);
        mout(['code' => 500, 'message' => 'missing slice upload'], 500);
    }
    $chunk = (string) @file_get_contents((string) $_FILES['slice']['tmp_name']);
    if ($sliceMd5 !== '' && md5($chunk) !== $sliceMd5) {
        msave($stateFile, $st);
        mout(['code' => 500, 'message' => 'slice md5 mismatch'], 500);
    }
    $uploads[$sid]['chunks'][(string) $sliceNo] = base64_encode($chunk);
    $st['uploads'] = $uploads;
    $done = is_array($st['uploaded_slices'] ?? null) ? $st['uploaded_slices'] : [];
    $done[] = $sliceNo;
    $st['uploaded_slices'] = $done;
    msave($stateFile, $st);
    mout(['code' => 0, 'message' => 'ok', 'data' => []]);
}
if ($path === '/upload/v2/file/upload_complete' && $method === 'POST') {
    $body = json_decode((string) file_get_contents('php://input'), true);
    $body = is_array($body) ? $body : [];
    $sid = (string) ($body['preuploadID'] ?? '');
    $uploads = is_array($st['uploads'] ?? null) ? $st['uploads'] : [];
    if (!isset($uploads[$sid])) {
        msave($stateFile, $st);
        mout(['code' => 500, 'message' => 'upload session not found'], 500);
    }
    $u = $uploads[$sid];
    $chunks = is_array($u['chunks'] ?? null) ? $u['chunks'] : [];
    ksort($chunks, SORT_NUMERIC);
    $content = '';
    $expected = 1;
    foreach ($chunks as $no => $b64) {
        if ((int) $no !== $expected) {
            msave($stateFile, $st);
            mout(['code' => 500, 'message' => 'missing slice ' . $expected], 500);
        }
        $content .= (string) base64_decode((string) $b64, true);
        $expected++;
    }
    if (strlen($content) !== (int) ($u['size'] ?? 0)) {
        msave($stateFile, $st);
        mout(['code' => 500, 'message' => 'size mismatch'], 500);
    }
    $files = is_array($st['files'] ?? null) ? $st['files'] : [];
    $files[(string) ($u['filename'] ?? '')] = base64_encode($content);
    $st['files'] = $files;
    $completed = is_array($st['completed'] ?? null) ? $st['completed'] : [];
    $completed[] = $sid;
    $st['completed'] = $completed;
    unset($uploads[$sid]);
    $st['uploads'] = $uploads;
    msave($stateFile, $st);
    mout(['code' => 0, 'message' => 'ok', 'data' => ['completed' => true, 'fileID' => 42]]);
}
mout(['code' => 404, 'message' => 'not found'], 404);
PHP;
    file_put_contents($routerFile, str_replace('__STATE_FILE__', var_export($stateFile, true), $routerCode));
    $log = $workDir . DIRECTORY_SEPARATOR . 'mock.log';
    $cmd = [PHP_BINARY];
    $ini = php_ini_loaded_file();
    if (is_string($ini) && $ini !== '') {
        $cmd[] = '-c';
        $cmd[] = $ini;
    }
    $cmd[] = '-S';
    $cmd[] = '127.0.0.1:' . $port;
    $cmd[] = $routerFile;
    $proc = @proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['file', $log, 'a'],
        2 => ['file', $log, 'a'],
    ], $pipes, $workDir, null, ['bypass_shell' => true]);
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
            $st = @proc_get_status($proc);
            if (is_array($st) && empty($st['running'])) {
                break;
            }
            usleep(50000);
        }
    }
    if (!$ready) {
        $logText = is_file($log) ? (string) file_get_contents($log) : '';
        throw new RuntimeException('mock upload server failed to start: ' . $logText);
    }

    $addition = [
        'api_base' => 'http://127.0.0.1:' . $port,
        'use_online_api' => false,
        'AccessToken' => 'mock-token',
        'root_folder_id' => '0',
        'UploadThread' => 1,
    ];
    $storage = [
        'id' => 7,
        'mount_path' => '/mock',
        'addition' => json_encode($addition, JSON_UNESCAPED_SLASHES),
    ];
    $driver = new Open123Driver();
    $driver->init($storage);
    $srcDir = $workDir . DIRECTORY_SEPARATOR . 'src';
    mkdir($srcDir, 0777, true);
    $content = '0123456789abcdef'; // 16 bytes -> 2 slices of 8
    $src = $srcDir . DIRECTORY_SEPARATOR . 'file.bin';
    file_put_contents($src, $content);
    $size = strlen($content);
    $hash = sha1($content) . ':' . md5($content);
    $cp123 = UploadCheckpoint::forUpload(
        '123open',
        $storage,
        Path::join('/', 'file.bin'),
        $size,
        $hash,
        86400,
        $dataDir
    );
    // Driver and explicit helper resolve the same path.
    ucm_check(
        str_replace('\\', '/', $cp123->path()) === str_replace('\\', '/', UploadCheckpoint::forUpload('123open', $storage, '/file.bin', $size, $hash)->path()),
        'driver-facing key/path matches explicit test helper'
    );
    // Ensure the checkpoint produced by the driver is the one we inspect.
    $driverCheckpoint = UploadCheckpoint::forUpload('123open', $storage, '/file.bin', $size, $hash);
    // With OPENLIST_DATA set this points into $dataDir; prefer that actual file during assertions.
    $cpFile = $driverCheckpoint->path();

    $firstFailed = false;
    try {
        $driver->put('/', 'file.bin', $src, 1700000000);
    } catch (\Throwable $e) {
        $firstFailed = true;
    }
    $st1 = ucm_state_load($stateFile);
    ucm_check($firstFailed, 'first put fails when slice 2 is rejected');
    $cpAfterFail = $driverCheckpoint->load();
    ucm_check(
        is_array($cpAfterFail)
            && ($cpAfterFail['preupload_id'] ?? '') === 'S1'
            && UploadCheckpoint::partsFromState($cpAfterFail) === [1]
            && (int) ($cpAfterFail['slice_size'] ?? 0) === 8
            && ($cpAfterFail['upload_domain'] ?? '') !== '',
        'checkpoint saved session, domain and uploaded part 1 after partial failure',
        $cpAfterFail
    );
    ucm_check(($st1['create_calls'] ?? 0) === 1 && ($st1['uploaded_slices'] ?? []) === [1], 'mock saw create once and only slice 1 stored', $st1);

    // Clear the simulated failure and retry as an independent request.
    $st1['fail_slice'] = 0;
    ucm_state_save($stateFile, $st1);
    $driver2 = new Open123Driver();
    $driver2->init($storage);
    $driver2->put('/', 'file.bin', $src, 1700000000);
    $st2 = ucm_state_load($stateFile);
    $stored = isset($st2['files']['file.bin']) ? base64_decode((string) $st2['files']['file.bin'], true) : null;
    ucm_check($stored === $content, 'resumed upload completes with full file content', $st2['files'] ?? null);
    ucm_check(($st2['create_calls'] ?? 0) === 1, 'resume reuses saved preuploadID without creating a new session', $st2);
    ucm_check(($st2['uploaded_slices'] ?? []) === [1, 2], 'resume skips uploaded slice 1 and uploads only slice 2', $st2['uploaded_slices'] ?? null);
    ucm_check(($st2['slice_calls'] ?? 0) === 5, 'slice calls = 1 ok + 3 failed + 1 resumed ok', $st2['slice_calls'] ?? null);
    ucm_check(($st2['completed'] ?? []) === ['S1'], 'completion used saved upload session S1', $st2['completed'] ?? null);
    ucm_check($driverCheckpoint->load() === null && !is_file($cpFile), 'checkpoint removed after successful completion');

    // Stale saved session: server lost the upload session, driver must reset and
    // restart from a fresh create in the same put() call.
    $content2 = 'ABCDEFGH12345678'; // another 16 bytes -> 2 slices
    $src2 = $srcDir . DIRECTORY_SEPARATOR . 'stale.bin';
    file_put_contents($src2, $content2);
    $cpStale = UploadCheckpoint::forUpload(
        '123open',
        $storage,
        Path::join('/', 'stale.bin'),
        strlen($content2),
        sha1($content2) . ':' . md5($content2)
    );
    $stNow = ucm_state_load($stateFile);
    $stNow['fail_slice'] = 2;
    ucm_state_save($stateFile, $stNow);
    $staleFirstFailed = false;
    try {
        $driver2->put('/', 'stale.bin', $src2, 1700000000);
    } catch (\Throwable $e) {
        $staleFirstFailed = true;
    }
    $stS = ucm_state_load($stateFile);
    $cpStaleData = $cpStale->load();
    ucm_check(
        $staleFirstFailed && is_array($cpStaleData)
            && ($cpStaleData['preupload_id'] ?? '') === 'S2'
            && UploadCheckpoint::partsFromState($cpStaleData) === [1],
        'second file also checkpoints partial progress (session S2)',
        $cpStaleData
    );
    // Simulate expired server-side session S2 and clear the simulated failure.
    $stS['uploads'] = [];
    $stS['fail_slice'] = 0;
    ucm_state_save($stateFile, $stS);
    $driver3 = new Open123Driver();
    $driver3->init($storage);
    $driver3->put('/', 'stale.bin', $src2, 1700000000);
    $st3 = ucm_state_load($stateFile);
    $stored2 = isset($st3['files']['stale.bin']) ? base64_decode((string) $st3['files']['stale.bin'], true) : null;
    ucm_check($stored2 === $content2, 'stale-session retry falls back to fresh session and completes file', $st3['files'] ?? null);
    ucm_check(($st3['create_calls'] ?? 0) === 3, 'stale fallback created exactly one fresh session (S3)', $st3['create_calls'] ?? null);
    ucm_check(($st3['completed'] ?? []) === ['S1', 'S3'], 'fresh session S3 completed after stale S2 rejected', $st3['completed'] ?? null);
    ucm_check($cpStale->load() === null && !is_file($cpStale->path()), 'stale checkpoint removed after fresh completion');
} catch (\Throwable $e) {
    ucm_check(false, 'unexpected exception: ' . $e->getMessage());
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc);
        @proc_close($proc);
    }
    ucm_rm($tmp);
    ucm_rm($dataDir);
    if ($workDir !== '') {
        ucm_rm($workDir);
    }
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
