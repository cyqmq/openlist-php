<?php

declare(strict_types=1);

/**
 * Self-contained smoke test for remaining cloud driver upload checkpoints and
 * rotated-credential writeback:
 *  - UploadCheckpoint offset/expiry/part helpers
 *  - static/reflection checks that selected drivers use UploadCheckpoint and
 *    persistAddition for rotated credentials
 *  - reflection DB persistence test for Cloud189Pc persistState()
 *  - loopback mock-server test for GoogleDrive resumable upload resume, stale
 *    session fallback and expired-checkpoint reset (no external network)
 *
 * Usage: php tests/driver_checkpoint_token_smoke.php
 */

$dataDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-dcts-data-' . bin2hex(random_bytes(4));
mkdir($dataDir, 0777, true);
$dataDir = realpath($dataDir) ?: $dataDir;
putenv('OPENLIST_DATA=' . $dataDir);
$_ENV['OPENLIST_DATA'] = $dataDir;
$_SERVER['OPENLIST_DATA'] = $dataDir;

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Driver\AbstractDriver;
use OpenList\Driver\Cloud189Crypto;
use OpenList\Driver\Cloud189PcDriver;
use OpenList\Driver\Cloud189TvDriver;
use OpenList\Driver\DoubaoNewDriver;
use OpenList\Driver\GoogleDriveDriver;
use OpenList\Driver\MediafireDriver;
use OpenList\Driver\OneDriveDriver;
use OpenList\Driver\OnedriveAppDriver;
use OpenList\Driver\TeambitionDriver;
use OpenList\Driver\TeldriveDriver;
use OpenList\Driver\TeraboxDriver;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;

$passed = 0;
$failed = 0;

function dcts_check(bool $cond, string $label, mixed $debug = null): void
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

function dcts_rm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? dcts_rm($p) : @unlink($p);
    }
    @rmdir($dir);
}

function dcts_state_load(string $file): array
{
    $raw = @file_get_contents($file);
    $d = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($d) ? $d : [];
}

function dcts_state_save(string $file, array $state): void
{
    file_put_contents($file, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-dcts-' . bin2hex(random_bytes(4));
mkdir($tmp, 0777, true);
$workDir = '';
$proc = null;

try {
    echo "== UploadCheckpoint shared helpers ==\n";

    $storage = ['id' => 31, 'mount_path' => '/cloud/x'];
    $hash = strtoupper(hash('sha256', 'payload-1'));
    $key1 = UploadCheckpoint::keyFor('google_drive', $storage, '/dir/file.bin', 4096, $hash);
    $key2 = UploadCheckpoint::keyFor('google_drive', $storage, 'dir\\file.bin', 4096, strtolower($hash));
    dcts_check($key1 === $key2, 'keyFor deterministic across slash and hash case', [$key1, $key2]);
    dcts_check(str_starts_with($key1, 'google_drive|31|/cloud/x|/dir/file.bin|4096|'), 'keyFor embeds driver, storage, path, size, hash', $key1);
    dcts_check($key1 !== UploadCheckpoint::keyFor('other_driver', $storage, '/dir/file.bin', 4096, $hash), 'key changes with driver id');
    dcts_check($key1 !== UploadCheckpoint::keyFor('google_drive', ['id' => 32, 'mount_path' => '/cloud/x'], '/dir/file.bin', 4096, $hash), 'key changes with storage id');
    dcts_check($key1 !== UploadCheckpoint::keyFor('google_drive', $storage, '/dir/other.bin', 4096, $hash), 'key changes with target path');
    dcts_check($key1 !== UploadCheckpoint::keyFor('google_drive', $storage, '/dir/file.bin', 4097, $hash), 'key changes with file size');
    dcts_check($key1 !== UploadCheckpoint::keyFor('google_drive', $storage, '/dir/file.bin', 4096, hash('sha256', 'payload-2')), 'key changes with content hash');

    $cp = UploadCheckpoint::forUpload('google_drive', $storage, '/dir/file.bin', 4096, $hash, 86400, $tmp);
    dcts_check($cp->load() === null, 'missing checkpoint loads null');
    $cp->save(['upload_url' => 'http://127.0.0.1/session/1', 'offset' => 1024, 'expires_at' => time() + 600]);
    $loaded = $cp->load();
    dcts_check(is_array($loaded) && ($loaded['offset'] ?? -1) === 1024 && is_int($loaded['created_at'] ?? null), 'checkpoint round-trips payload and created_at', $loaded);

    dcts_check(UploadCheckpoint::offsetFromState(['offset' => 1024], 4096) === 1024, 'offsetFromState accepts in-range int');
    dcts_check(UploadCheckpoint::offsetFromState(['offset' => '2048'], 4096) === 2048, 'offsetFromState accepts numeric string');
    dcts_check(UploadCheckpoint::offsetFromState(['offset' => -1], 4096) === 0, 'offsetFromState rejects negative offset');
    dcts_check(UploadCheckpoint::offsetFromState(['offset' => 5000], 4096) === 0, 'offsetFromState rejects out-of-range offset');
    dcts_check(UploadCheckpoint::offsetFromState(['offset' => 4096], 4096) === 4096, 'offsetFromState allows completed offset boundary');
    dcts_check(UploadCheckpoint::offsetFromState(['offset' => 'bad'], 4096) === 0, 'offsetFromState rejects malformed offset');

    $future = time() + 300;
    $past = time() - 120;
    dcts_check(UploadCheckpoint::parseExpiresAt($future) === $future, 'parseExpiresAt handles int timestamp');
    dcts_check(UploadCheckpoint::parseExpiresAt(gmdate('Y-m-d\TH:i:s\Z', $future)) === $future, 'parseExpiresAt parses ISO-8601 date');
    dcts_check(UploadCheckpoint::parseExpiresAt('not-a-date') === 0, 'parseExpiresAt returns 0 for invalid date');
    dcts_check(!UploadCheckpoint::isSessionExpired(['expires_at' => 0]), 'unknown expiry is not treated as expired');
    dcts_check(UploadCheckpoint::isSessionExpired(['expires_at' => $past]), 'past expires_at is expired');
    dcts_check(UploadCheckpoint::isSessionExpired(['expires_at' => time() + 10], 30), 'expiry respects safety skew');
    dcts_check(!UploadCheckpoint::isSessionExpired(['expires_at' => $future], 30), 'future expiry is valid');

    $partsState = UploadCheckpoint::markPartDone(['done_parts' => []], 2);
    $partsState = UploadCheckpoint::markPartDone($partsState, 1);
    $partsState = UploadCheckpoint::markPartDone($partsState, 2);
    dcts_check(UploadCheckpoint::partsFromState($partsState) === [1, 2], 'markPartDone de-dupes and sorts parts', $partsState);
    dcts_check(UploadCheckpoint::isPartDone($partsState, 1) && !UploadCheckpoint::isPartDone($partsState, 3), 'isPartDone checks part membership');
    dcts_check(UploadCheckpoint::nextPart($partsState, 4) === 3, 'nextPart returns first missing part');

    echo "== Driver checkpoint and credential writeback static checks ==\n";

    $srcDir = dirname(__DIR__) . '/src/Driver';
    $mustCheckpoint = [
        OneDriveDriver::class => 'OneDriveDriver.php',
        OnedriveAppDriver::class => 'OnedriveAppDriver.php',
        GoogleDriveDriver::class => 'GoogleDriveDriver.php',
        MediafireDriver::class => 'MediafireDriver.php',
        TeraboxDriver::class => 'TeraboxDriver.php',
        TeldriveDriver::class => 'TeldriveDriver.php',
        TeambitionDriver::class => 'TeambitionDriver.php',
        Cloud189PcDriver::class => 'Cloud189PcDriver.php',
        Cloud189TvDriver::class => 'Cloud189TvDriver.php',
    ];
    $rcAbstract = new ReflectionClass(AbstractDriver::class);
    dcts_check($rcAbstract->hasMethod('persistAddition'), 'AbstractDriver exposes persistAddition');
    $rmPersist = $rcAbstract->getMethod('persistAddition');
    dcts_check($rmPersist->isProtected(), 'persistAddition is protected on AbstractDriver');

    foreach ($mustCheckpoint as $class => $file) {
        $rc = new ReflectionClass($class);
        $source = (string) file_get_contents($srcDir . '/' . $file);
        dcts_check($rc->isSubclassOf(AbstractDriver::class), basename($class) . ' extends AbstractDriver');
        dcts_check($rc->hasMethod('put') && $rc->getMethod('put')->getDeclaringClass()->getName() === $class, basename($class) . ' implements put()');
        dcts_check(str_contains($source, 'UploadCheckpoint::forUpload('), basename($class) . ' uses UploadCheckpoint::forUpload()');
        dcts_check(str_contains($source, '->delete()'), basename($class) . ' deletes completed/expired checkpoints');
    }

    $mustPersist = [
        OneDriveDriver::class => 'OneDriveDriver.php',
        GoogleDriveDriver::class => 'GoogleDriveDriver.php',
        MediafireDriver::class => 'MediafireDriver.php',
        Cloud189PcDriver::class => 'Cloud189PcDriver.php',
        Cloud189TvDriver::class => 'Cloud189TvDriver.php',
        DoubaoNewDriver::class => 'DoubaoNewDriver.php',
    ];
    foreach ($mustPersist as $class => $file) {
        $source = (string) file_get_contents($srcDir . '/' . $file);
        dcts_check(str_contains($source, 'persistAddition('), basename($class) . ' writes rotated credentials via persistAddition()');
    }
    $cloudPcSource = (string) file_get_contents($srcDir . '/Cloud189PcDriver.php');
    dcts_check(str_contains($cloudPcSource, 'stateLoad($this->stateKey)') && str_contains($cloudPcSource, 'stateSave($this->stateKey'), 'Cloud189PcDriver keeps legacy temp state file read/write fallback');
    $doubaoSource = (string) file_get_contents($srcDir . '/DoubaoNewDriver.php');
    dcts_check(str_contains($doubaoSource, "persistAddition(['cookie' => \$this->cookie])"), 'DoubaoNewDriver persists rotated cookie authorization token');

    echo "== Cloud189Pc persistState reflection DB writeback ==\n";

    $app = App::boot(dirname(__DIR__));
    $storageId = $app->store->createStorage([
        'mount_path' => '/pc189',
        'order' => 0,
        'driver' => '189CloudPC',
        'addition' => json_encode(['keep_me' => 'yes', 'root_folder_id' => '0']),
        'status' => 'work',
    ]);
    dcts_check($storageId > 0, 'temp data dir creates storage row for Cloud189Pc reflection test', $storageId);
    $row = $app->store->storageById($storageId);
    $pc = new Cloud189PcDriver();
    $rpStorage = new ReflectionProperty(AbstractDriver::class, 'storage');
    $rpStorage->setAccessible(true);
    $rpAddition = new ReflectionProperty(AbstractDriver::class, 'addition');
    $rpAddition->setAccessible(true);
    $rpStateKey = new ReflectionProperty(Cloud189PcDriver::class, 'stateKey');
    $rpStateKey->setAccessible(true);
    $stateKey = '189pc:test:' . bin2hex(random_bytes(4));
    $rpStorage->setValue($pc, $row);
    $rpAddition->setValue($pc, json_decode((string) $row['addition'], true));
    $rpStateKey->setValue($pc, $stateKey);
    $rmPersistState = new ReflectionMethod(Cloud189PcDriver::class, 'persistState');
    $rmPersistState->setAccessible(true);
    $rmPersistState->invoke($pc, ['access_token' => 'PC-ACCESS-2', 'refresh_token' => 'PC-REFRESH-2'], ['access_token' => 'PC-ACCESS-2', 'refresh_token' => 'PC-REFRESH-2']);
    $rowAfter = $app->store->storageById($storageId);
    $addAfter = json_decode((string) ($rowAfter['addition'] ?? '{}'), true);
    dcts_check(
        ($addAfter['access_token'] ?? '') === 'PC-ACCESS-2'
            && ($addAfter['refresh_token'] ?? '') === 'PC-REFRESH-2'
            && ($addAfter['keep_me'] ?? '') === 'yes',
        'Cloud189Pc persistState writes rotated tokens to storage addition and keeps other fields',
        $addAfter
    );
    $legacyState = Cloud189Crypto::stateLoad($stateKey);
    dcts_check(
        is_array($legacyState)
            && ($legacyState['access_token'] ?? '') === 'PC-ACCESS-2'
            && ($legacyState['refresh_token'] ?? '') === 'PC-REFRESH-2',
        'Cloud189Pc persistState also maintains legacy temp state file fallback',
        $legacyState
    );
    Cloud189Crypto::stateClear($stateKey);

    echo "== GoogleDrive cross-request resumable resume (loopback mock) ==\n";

    $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($probe === false) {
        throw new RuntimeException('failed to allocate loopback port: ' . $errstr);
    }
    $sockName = (string) stream_socket_get_name($probe, false);
    $port = (int) substr($sockName, strrpos($sockName, ':') + 1);
    fclose($probe);

    $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-dcts-work-' . bin2hex(random_bytes(4));
    mkdir($workDir, 0777, true);
    $stateFile = $workDir . DIRECTORY_SEPARATOR . 'mock_state.json';
    dcts_state_save($stateFile, [
        'create_calls' => 0,
        'fail_start' => null,
        'sessions' => [],
        'completed' => [],
        'requests' => [],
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
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = (string) parse_url($uri, PHP_URL_PATH);
$st = mload($stateFile);
$st['requests'][] = ['method' => $method, 'path' => $path, 'status' => null];
$reqIdx = count($st['requests']) - 1;
if ($path === '/health') {
    mout(['ok' => true]);
}
if ($path === '/oauth2/v4/token' && $method === 'POST') {
    mout(['access_token' => 'AT-1', 'refresh_token' => 'ROTATED-REFRESH', 'expires_in' => 3600, 'token_type' => 'Bearer']);
}
if ($path === '/drive/v3/files' && $method === 'GET') {
    msave($stateFile, $st);
    mout(['files' => []]);
}
if ($path === '/upload/drive/v3/files' && $method === 'POST') {
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $q);
    if (($q['uploadType'] ?? '') !== 'resumable') {
        $st['requests'][$reqIdx]['status'] = 400;
        msave($stateFile, $st);
        mout(['error' => ['code' => 400, 'message' => 'not resumable']], 400);
    }
    $st['create_calls'] = (int) ($st['create_calls'] ?? 0) + 1;
    $sid = 'S' . $st['create_calls'];
    $sessions = is_array($st['sessions'] ?? null) ? $st['sessions'] : [];
    $sessions[$sid] = [
        'chunks' => new stdClass(),
        'total' => (int) (string) ($_SERVER['HTTP_X_UPLOAD_CONTENT_LENGTH'] ?? '0'),
    ];
    $st['sessions'] = $sessions;
    $st['requests'][$reqIdx]['status'] = 200;
    $st['requests'][$reqIdx]['sid'] = $sid;
    msave($stateFile, $st);
    $baseUrl = 'http://' . (string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1');
    http_response_code(200);
    header('Content-Type: application/json');
    header('Location: ' . $baseUrl . '/upload-session/' . $sid);
    echo '{}';
    exit;
}
if (preg_match('#^/upload-session/([A-Za-z0-9_]+)$#', $path, $sm) && $method === 'PUT') {
    $sid = $sm[1];
    $sessions = is_array($st['sessions'] ?? null) ? $st['sessions'] : [];
    if (!isset($sessions[$sid])) {
        $st['requests'][$reqIdx]['status'] = 404;
        $msg = ['error' => ['code' => 404, 'message' => 'Upload session not found']];
        msave($stateFile, $st);
        mout($msg, 404);
    }
    $body = (string) file_get_contents('php://input');
    $range = (string) ($_SERVER['HTTP_CONTENT_RANGE'] ?? '');
    if (!preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/', $range, $rm)) {
        $st['requests'][$reqIdx]['status'] = 400;
        msave($stateFile, $st);
        mout(['error' => ['code' => 400, 'message' => 'Invalid Content-Range']], 400);
    }
    $start = (int) $rm[1];
    $end = (int) $rm[2];
    $total = (int) $rm[3];
    if (strlen($body) !== ($end - $start + 1)) {
        $st['requests'][$reqIdx]['status'] = 400;
        msave($stateFile, $st);
        mout(['error' => ['code' => 400, 'message' => 'Chunk size mismatch']], 400);
    }
    $st['requests'][$reqIdx]['start'] = $start;
    if (($st['fail_start'] ?? null) !== null && (int) $st['fail_start'] === $start) {
        $st['requests'][$reqIdx]['status'] = 500;
        msave($stateFile, $st);
        mout(['error' => ['code' => 500, 'message' => 'simulated chunk failure']], 500);
    }
    $chunks = is_array($sessions[$sid]['chunks'] ?? null) ? $sessions[$sid]['chunks'] : [];
    $chunks[(string) $start] = base64_encode($body);
    $sessions[$sid]['chunks'] = $chunks;
    $sessions[$sid]['total'] = $total;
    $st['sessions'] = $sessions;
    if ($end + 1 < $total) {
        $st['requests'][$reqIdx]['status'] = 308;
        msave($stateFile, $st);
        http_response_code(308);
        header('Range: bytes=0-' . $end);
        header('Content-Length: 0');
        exit;
    }
    ksort($chunks, SORT_NUMERIC);
    $full = '';
    $expectedStart = 0;
    foreach ($chunks as $startKey => $b64) {
        if ((int) $startKey !== $expectedStart) {
            $st['requests'][$reqIdx]['status'] = 400;
            msave($stateFile, $st);
            mout(['error' => ['code' => 400, 'message' => 'chunk gap']], 400);
        }
        $part = (string) base64_decode((string) $b64, true);
        $full .= $part;
        $expectedStart += strlen($part);
    }
    if (strlen($full) !== $total) {
        $st['requests'][$reqIdx]['status'] = 400;
        msave($stateFile, $st);
        mout(['error' => ['code' => 400, 'message' => 'size mismatch']], 400);
    }
    $completed = is_array($st['completed'] ?? null) ? $st['completed'] : [];
    $completed[$sid] = base64_encode($full);
    $st['completed'] = $completed;
    $st['requests'][$reqIdx]['status'] = 200;
    msave($stateFile, $st);
    mout(['id' => 'file-' . $sid, 'name' => 'uploaded', 'size' => $total]);
}
$st['requests'][$reqIdx]['status'] = 404;
msave($stateFile, $st);
mout(['error' => ['code' => 404, 'message' => 'not found']], 404);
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
            $stProc = @proc_get_status($proc);
            if (is_array($stProc) && empty($stProc['running'])) {
                break;
            }
            usleep(50000);
        }
    }
    if (!$ready) {
        $logText = is_file($log) ? (string) file_get_contents($log) : '';
        throw new RuntimeException('mock gdrive server failed to start: ' . $logText);
    }

    $mockBase = 'http://127.0.0.1:' . $port;
    $gStorage = [
        'id' => 0,
        'mount_path' => '/mock',
        'addition' => json_encode([
            'api_base' => $mockBase,
            'use_online_api' => false,
            'client_id' => 'cid',
            'client_secret' => 'csec',
            'refresh_token' => 'REFRESH-TOKEN-1',
            'root_folder_id' => 'root',
            'chunk_size' => 1,
        ], JSON_UNESCAPED_SLASHES),
    ];
    $srcWork = $workDir . DIRECTORY_SEPARATOR . 'src';
    mkdir($srcWork, 0777, true);
    $chunkBytes = 1024 * 1024;
    $content1 = str_repeat('A', $chunkBytes) . str_repeat('B', 300000);
    $src1 = $srcWork . DIRECTORY_SEPARATOR . 'big1.bin';
    file_put_contents($src1, $content1);
    $size1 = strlen($content1);
    $hash1 = md5($content1);
    $cp1 = UploadCheckpoint::forUpload('google_drive', $gStorage, '/big1.bin', $size1, $hash1);

    $drv1 = new GoogleDriveDriver();
    $drv1->init($gStorage);
    dcts_check(($drv1->addition()['refresh_token'] ?? '') === 'ROTATED-REFRESH', 'GoogleDrive init persists rotated refresh_token in addition', $drv1->addition());

    $st1 = dcts_state_load($stateFile);
    $st1['fail_start'] = $chunkBytes;
    dcts_state_save($stateFile, $st1);
    $firstFailed = false;
    try {
        $drv1->put('/', 'big1.bin', $src1, 1700000000);
    } catch (\Throwable $e) {
        $firstFailed = true;
    }
    $cp1Data = $cp1->load();
    dcts_check($firstFailed, 'first chunked GoogleDrive put fails when second chunk is rejected');
    dcts_check(
        is_array($cp1Data)
            && str_ends_with((string) ($cp1Data['upload_url'] ?? ''), '/upload-session/S1')
            && (int) ($cp1Data['offset'] ?? -1) === $chunkBytes
            && (int) ($cp1Data['file_size'] ?? -1) === $size1,
        'checkpoint stores session URI and offset after partial failure',
        $cp1Data
    );
    $cp1Raw = (string) file_get_contents($cp1->path());
    dcts_check(
        !str_contains($cp1Raw, 'ROTATED-REFRESH') && !str_contains($cp1Raw, 'REFRESH-TOKEN-1') && !str_contains($cp1Raw, 'AT-1'),
        'checkpoint payload contains no permanent raw credentials',
        $cp1Raw
    );
    $stAfterFail = dcts_state_load($stateFile);
    dcts_check(($stAfterFail['create_calls'] ?? 0) === 1, 'mock created exactly one upload session before resume', $stAfterFail['create_calls'] ?? null);

    $stResume = dcts_state_load($stateFile);
    $stResume['fail_start'] = null;
    dcts_state_save($stateFile, $stResume);
    $drv2 = new GoogleDriveDriver();
    $drv2->init($gStorage);
    $drv2->put('/', 'big1.bin', $src1, 1700000000);
    $st2 = dcts_state_load($stateFile);
    $done1 = isset($st2['completed']['S1']) ? base64_decode((string) $st2['completed']['S1'], true) : null;
    dcts_check($done1 === $content1, 'resumed GoogleDrive upload completes with full file content', $st2['completed'] ?? null);
    dcts_check(($st2['create_calls'] ?? 0) === 1, 'resume reuses saved session URI without creating a new session', $st2['create_calls'] ?? null);
    $resumeStarts = [];
    foreach ((array) ($st2['requests'] ?? []) as $req) {
        if (($req['path'] ?? '') === '/upload-session/S1' && isset($req['start'])) {
            $resumeStarts[] = (int) $req['start'];
        }
    }
    dcts_check($resumeStarts === [0, $chunkBytes, $chunkBytes], 'resume skips already stored first chunk and retries from saved offset', $resumeStarts);
    dcts_check($cp1->load() === null && !is_file($cp1->path()), 'checkpoint removed after successful completion');

    // Stale saved session: server lost S2 -> 404, driver must reset and retry fresh once.
    $content2 = str_repeat('C', $chunkBytes) . str_repeat('D', 250000);
    $src2 = $srcWork . DIRECTORY_SEPARATOR . 'big2.bin';
    file_put_contents($src2, $content2);
    $size2 = strlen($content2);
    $cp2 = UploadCheckpoint::forUpload('google_drive', $gStorage, '/big2.bin', $size2, md5($content2));
    $stPre2 = dcts_state_load($stateFile);
    $stPre2['fail_start'] = $chunkBytes;
    dcts_state_save($stateFile, $stPre2);
    $drv3 = new GoogleDriveDriver();
    $drv3->init($gStorage);
    $secondFailed = false;
    try {
        $drv3->put('/', 'big2.bin', $src2, 1700000000);
    } catch (\Throwable $e) {
        $secondFailed = true;
    }
    $cp2Data = $cp2->load();
    dcts_check(
        $secondFailed && is_array($cp2Data) && str_ends_with((string) ($cp2Data['upload_url'] ?? ''), '/upload-session/S2'),
        'second file checkpoints partial progress in session S2',
        $cp2Data
    );
    $stStale = dcts_state_load($stateFile);
    unset($stStale['sessions']['S2']);
    $stStale['fail_start'] = null;
    dcts_state_save($stateFile, $stStale);
    $drv4 = new GoogleDriveDriver();
    $drv4->init($gStorage);
    $drv4->put('/', 'big2.bin', $src2, 1700000000);
    $st3 = dcts_state_load($stateFile);
    $done2 = isset($st3['completed']['S3']) ? base64_decode((string) $st3['completed']['S3'], true) : null;
    dcts_check($done2 === $content2, 'stale session retry falls back to fresh session and completes file', $st3['completed'] ?? null);
    dcts_check(($st3['create_calls'] ?? 0) === 3, 'stale fallback created exactly one fresh session (S3)', $st3['create_calls'] ?? null);
    dcts_check($cp2->load() === null && !is_file($cp2->path()), 'stale checkpoint removed after fresh completion');
    $staleRequested = false;
    foreach ((array) ($st3['requests'] ?? []) as $req) {
        if (($req['path'] ?? '') === '/upload-session/S2') {
            $staleRequested = true;
            break;
        }
    }
    dcts_check($staleRequested, 'driver probed saved stale session URI before falling back');

    // Expired checkpoint: must be discarded before any request to saved URL.
    $content3 = str_repeat('E', $chunkBytes) . str_repeat('F', 200000);
    $src3 = $srcWork . DIRECTORY_SEPARATOR . 'expired.bin';
    file_put_contents($src3, $content3);
    $size3 = strlen($content3);
    $cp3 = UploadCheckpoint::forUpload('google_drive', $gStorage, '/expired.bin', $size3, md5($content3));
    $cp3->save([
        'upload_url' => $mockBase . '/upload-session/EXPIRED',
        'offset' => $chunkBytes,
        'file_size' => $size3,
        'expires_at' => time() - 120,
        'done_parts' => [],
    ]);
    $drv5 = new GoogleDriveDriver();
    $drv5->init($gStorage);
    $drv5->put('/', 'expired.bin', $src3, 1700000000);
    $st4 = dcts_state_load($stateFile);
    $done3 = isset($st4['completed']['S4']) ? base64_decode((string) $st4['completed']['S4'], true) : null;
    dcts_check($done3 === $content3, 'expired checkpoint restarts fresh and completes in new session S4', $st4['completed'] ?? null);
    dcts_check(($st4['create_calls'] ?? 0) === 4, 'expired session was not reused for fresh create', $st4['create_calls'] ?? null);
    $expiredTouched = false;
    foreach ((array) ($st4['requests'] ?? []) as $req) {
        if (($req['path'] ?? '') === '/upload-session/EXPIRED') {
            $expiredTouched = true;
            break;
        }
    }
    dcts_check(!$expiredTouched, 'expired checkpoint URL was discarded without probing server');
    dcts_check($cp3->load() === null && !is_file($cp3->path()), 'expired checkpoint removed after completion');
} catch (\Throwable $e) {
    dcts_check(false, 'unexpected exception: ' . $e->getMessage());
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc);
        @proc_close($proc);
    }
    dcts_rm($tmp);
    dcts_rm($dataDir);
    if ($workDir !== '') {
        dcts_rm($workDir);
    }
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
