<?php

declare(strict_types=1);

/**
 * Transcode chunk scheduler smoke/unit test.
 *
 * Usage:
 *   php tests/transcode_chunk_smoke.php http://127.0.0.1:5245 admin123 [dataDir] [secondaryBaseUrl]
 *
 * secondaryBaseUrl is an optional second app process sharing the same data dir;
 * on single-process PHP dev servers it is needed for the blocking tcSegment
 * wait while the worker uploads through the primary server.
 */

require_once dirname(__DIR__) . '/src/autoload.php';

use OpenList\Fs\TranscodeChunkScheduler;

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$dataDir = $argv[3] ?? (getenv('OPENLIST_DATA') ?: dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data');
$secondBase = rtrim($argv[4] ?? $base, '/');

$pass = 0;
$fail = 0;
function tck(bool $cond, string $label, mixed $debug = null): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $label\n"; }
    else { $fail++; echo "  FAIL  $label\n"; if ($debug !== null) echo '        ' . (is_string($debug) ? $debug : json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n"; }
}
function tr(string $m, string $u, mixed $j = null, array $h = [], int $timeout = 30): array
{
    $ch = curl_init($u);
    $list = [];
    foreach ($h as $k => $v) { $list[] = is_int($k) ? (string) $v : "$k: $v"; }
    if ($j !== null) { $list[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
    $rh = [];
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_HTTPHEADER => $list, CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int { $line = trim($line); if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $mm)) $rh = ['@status' => $mm[1]]; elseif (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $rh[strtolower(trim($k))] = trim($v); } return strlen($line) + 2; }]);
    $b = curl_exec($ch);
    curl_close($ch);
    return ['status' => (int) ($rh['@status'] ?? 0), 'headers' => $rh, 'body' => (string) $b, 'json' => json_decode((string) $b, true)];
}
function ta(string $m, string $p, mixed $j = null): array
{
    global $base, $token;
    return tr($m, $base . $p, $j, ['Authorization: ' . $token]);
}
function trm(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') continue;
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? trm($p) : @unlink($p);
    }
    @rmdir($dir);
}
function findJob(string $id): ?array
{
    foreach (ta('GET', '/api/admin/transcode/jobs')['json']['data'] ?? [] as $x) {
        if (($x['id'] ?? '') === $id) return $x;
    }
    return null;
}
function waitJob(string $id, array $statuses, float $timeoutSec, ?string &$workerErr = null, mixed $workerProc = null, $wpipes = null): ?array
{
    $deadline = microtime(true) + $timeoutSec;
    do {
        $j = findJob($id);
        if ($j !== null && in_array((string) ($j['status'] ?? ''), $statuses, true)) return $j;
        usleep(50000);
    } while (microtime(true) < $deadline);
    return findJob($id);
}
function spawnWorker(string $baseUrl, string $dataDir, array &$pipes, &$proc)
{
    $cmd = [PHP_BINARY, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'transcode_worker.php',
        '--url=' . $baseUrl, '--secret=worker-secret', '--data=' . $dataDir, '--once'];
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $spec, $pipes, dirname(__DIR__));
    if (!is_resource($proc)) return false;
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    return true;
}
function waitWorkerExit($proc, array &$pipes, float $timeoutSec = 8.0): void
{
    if (!is_resource($proc)) return;
    $deadline = microtime(true) + $timeoutSec;
    while (microtime(true) < $deadline) {
        $st = proc_get_status($proc);
        if (!($st['running'] ?? false)) break;
        usleep(50000);
    }
    if (is_array($pipes)) {
        foreach ([1, 2] as $k) {
            if (isset($pipes[$k]) && is_resource($pipes[$k])) { @stream_get_contents($pipes[$k]); @fclose($pipes[$k]); }
        }
    }
    @proc_close($proc);
}

echo "== Chunk scheduler unit helpers ==\n";
tck(TranscodeChunkScheduler::normalizeChunkDuration(60, 6) === 60, 'normalize 60/6 => 60');
tck(TranscodeChunkScheduler::normalizeChunkDuration(10, 6) === 6, 'normalize 10/6 => 6 (multiple of segDur)');
tck(TranscodeChunkScheduler::normalizeChunkDuration(3, 6) === 6, 'normalize 3/6 => 6 (min segDur)');
tck(TranscodeChunkScheduler::normalizeChunkDuration(0, 6) === 6, 'normalize 0/6 => 6');
tck(TranscodeChunkScheduler::normalizeChunkDuration(7, 3) === 6, 'normalize 7/3 => 6');
tck(TranscodeChunkScheduler::totalSegments(36.0, 6) === 6, 'totalSegments 36/6 => 6');
tck(TranscodeChunkScheduler::totalSegments(36.5, 6) === 7, 'totalSegments 36.5/6 => 7');
tck(TranscodeChunkScheduler::totalSegments(5.0, 6) === 1, 'totalSegments 5/6 => 1');
tck(TranscodeChunkScheduler::totalSegments(0.0, 6) === 0, 'totalSegments 0 => 0');
$chunks = TranscodeChunkScheduler::buildChunks(36.0, 6, 12);
tck(count($chunks) === 3, 'buildChunks 36s seg6 chunk12 => 3 chunks', $chunks);
tck(($chunks[0]['start_seq'] ?? -1) === 0 && ($chunks[0]['end_seq'] ?? -1) === 2 && ($chunks[0]['start_time'] ?? -1) == 0.0 && ($chunks[0]['duration'] ?? -1) == 12.0, 'chunk 0 covers segs [0,2) at 0s', $chunks[0] ?? null);
tck(($chunks[1]['start_seq'] ?? -1) === 2 && ($chunks[1]['end_seq'] ?? -1) === 4 && ($chunks[1]['start_time'] ?? -1) == 12.0, 'chunk 1 covers segs [2,4) at 12s', $chunks[1] ?? null);
tck(($chunks[2]['start_seq'] ?? -1) === 4 && ($chunks[2]['end_seq'] ?? -1) === 6 && ($chunks[2]['start_time'] ?? -1) == 24.0, 'chunk 2 covers segs [4,6) at 24s', $chunks[2] ?? null);
$chunksTail = TranscodeChunkScheduler::buildChunks(30.5, 6, 12);
tck(count($chunksTail) === 3 && abs((float) ($chunksTail[2]['duration'] ?? 0) - 6.5) < 0.001, 'last chunk duration clipped to remaining media duration', $chunksTail[2] ?? null);
tck(TranscodeChunkScheduler::findChunkBySeq($chunks, 0) === 0 && TranscodeChunkScheduler::findChunkBySeq($chunks, 4) === 2 && TranscodeChunkScheduler::findChunkBySeq($chunks, 6) === -1, 'findChunkBySeq maps seqs and rejects out-of-range');
$ev = [
    ['index' => 0, 'state' => 'running', 'last_access' => 100.0],
    ['index' => 1, 'state' => 'running', 'last_access' => 50.0],
    ['index' => 2, 'state' => 'done', 'last_access' => 10.0],
    ['index' => 3, 'state' => 'idle', 'last_access' => 1.0],
];
tck(TranscodeChunkScheduler::chooseEviction($ev, 3) === 1, 'chooseEviction picks least recently accessed running chunk', TranscodeChunkScheduler::chooseEviction($ev, 3));
tck(TranscodeChunkScheduler::chooseEviction($ev, 1) === 0, 'chooseEviction excludes requested chunk', TranscodeChunkScheduler::chooseEviction($ev, 1));
$evNoRun = [['index' => 0, 'state' => 'done'], ['index' => 1, 'state' => 'idle']];
tck(TranscodeChunkScheduler::chooseEviction($evNoRun, 1) === null, 'chooseEviction returns null without running victims');
tck(TranscodeChunkScheduler::nearEnd(2, 2) && !TranscodeChunkScheduler::nearEnd(1, 2), 'nearEnd 75% threshold for 2-seg chunk');
tck(TranscodeChunkScheduler::nearEnd(3, 4) && !TranscodeChunkScheduler::nearEnd(2, 3) && !TranscodeChunkScheduler::nearEnd(0, 0), 'nearEnd 75% threshold general');
$st = [
    ['index' => 0, 'state' => 'done'],
    ['index' => 1, 'state' => 'running'],
    ['index' => 2, 'state' => 'killed'],
    ['index' => 3, 'state' => 'idle'],
];
tck(TranscodeChunkScheduler::lowestPendingChunk($st) === 2, 'lowestPendingChunk returns lowest idle/killed chunk');
tck(TranscodeChunkScheduler::allDone([['state' => 'done'], ['state' => 'done']]) && !TranscodeChunkScheduler::allDone([['state' => 'done'], ['state' => 'idle']]) && !TranscodeChunkScheduler::allDone([]), 'allDone requires every chunk done');

$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-transcode-chunk-fixture';
$fakeDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-transcode-chunk-fakes';
$workerProc = null;
$wpipes = [];
$workerErr = '';
$createdStorage = '';
$createdJobs = [];
$log = $fakeDir . DIRECTORY_SEPARATOR . 'ffmpeg.log';
$durationFile = $fakeDir . DIRECTORY_SEPARATOR . 'duration.txt';

$cleanup = static function () use (&$workerProc, &$wpipes, &$createdStorage, &$createdJobs, $fixture, $fakeDir): void {
    if (is_resource($workerProc)) {
        $st = @proc_get_status($workerProc);
        if ($st['running'] ?? false) {
            @proc_terminate($workerProc, 9);
        }
        if (is_array($wpipes)) {
            foreach ($wpipes as $p) { if (is_resource($p)) @fclose($p); }
        }
        @proc_close($workerProc);
        $workerProc = null;
    }
    foreach ($createdJobs as $jid) {
        $j = @findJob($jid);
        if ($j !== null && in_array((string) ($j['status'] ?? ''), ['pending', 'running', 'ready'], true)) {
            @ta('POST', '/api/admin/transcode/cancel', ['job_id' => $jid]);
        }
    }
    $createdJobs = [];
    if ($createdStorage !== '') {
        @ta('POST', '/api/admin/storage/delete?id=' . $createdStorage);
        $createdStorage = '';
    }
    trm($fixture);
    trm($fakeDir);
};

try {
    echo "== Fake ffmpeg/ffprobe setup ==\n";
    trm($fixture);
    trm($fakeDir);
    mkdir($fixture, 0777, true);
    mkdir($fakeDir, 0777, true);
    file_put_contents($fixture . DIRECTORY_SEPARATOR . 'chunk.mkv', str_repeat('C', 2048));
    file_put_contents($fixture . DIRECTORY_SEPARATOR . 'chunk2.mkv', str_repeat('D', 2048));
    file_put_contents($durationFile, '36');

    $fakeFfmpeg = <<<'PHP'
<?php
$args = array_slice($argv, 1);
$vals = [];
for ($i = 0; $i < count($args); $i++) {
    if (in_array($args[$i], ['-ss', '-t', '-i', '-hls_time', '-hls_segment_filename', '-start_number'], true) && isset($args[$i + 1])) {
        $vals[$args[$i]] = $args[$i + 1];
        $i++;
    }
}
$ss = isset($vals['-ss']) ? (float) $vals['-ss'] : 0.0;
$segDur = isset($vals['-hls_time']) ? max(1, (int) $vals['-hls_time']) : 6;
$dur = isset($vals['-t']) ? (float) $vals['-t'] : 0.0;
if ($dur <= 0) {
    $df = __DIR__ . DIRECTORY_SEPARATOR . 'duration.txt';
    $dur = is_file($df) ? (float) trim((string) file_get_contents($df)) : 36.0;
}
$startNum = isset($vals['-start_number']) ? (int) $vals['-start_number'] : 0;
$pattern = $vals['-hls_segment_filename'] ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'seg-%d.ts');
$count = max(1, (int) ceil($dur / $segDur - 1e-9));
$delayMs = (int) (getenv('FAKE_FFMPEG_DELAY_MS') ?: 300);
$log = getenv('FAKE_FFMPEG_LOG') ?: '';
$event = static function (string $ev) use ($log, $ss, $startNum, $count): void {
    if ($log === '') return;
    @file_put_contents($log, json_encode(['event' => $ev, 'pid' => getmypid(), 'ss' => $ss, 'start_number' => $startNum, 'segs' => $count, 'time' => microtime(true)]) . "\n", FILE_APPEND | LOCK_EX);
};
$event('start');
for ($i = 0; $i < $count; $i++) {
    if ($delayMs > 0) usleep($delayMs * 1000);
    $seq = $startNum + $i;
    @file_put_contents(sprintf($pattern, $seq), 'CHUNKSEG-' . $seq . '-SS-' . number_format($ss, 3, '.', ''));
}
$event('end');
exit(0);
PHP;
    $fakeFfprobe = <<<'PHP'
<?php
$args = array_slice($argv, 1);
$json = false;
for ($i = 0; $i < count($args); $i++) {
    if ($args[$i] === '-of' && isset($args[$i + 1]) && $args[$i + 1] === 'json') $json = true;
}
$df = __DIR__ . DIRECTORY_SEPARATOR . 'duration.txt';
$dur = is_file($df) ? trim((string) file_get_contents($df)) : (getenv('FAKE_FFPROBE_DURATION') ?: '36');
if (is_numeric($dur) === false) $dur = '36';
if ($json) {
    echo json_encode(['format' => ['duration' => $dur, 'size' => '2048', 'bit_rate' => '1128000'], 'streams' => [
        ['codec_type' => 'video', 'codec_name' => 'h264', 'bit_rate' => '1000000', 'width' => 1280, 'height' => 720],
        ['codec_type' => 'audio', 'codec_name' => 'aac', 'bit_rate' => '128000'],
    ]]);
} else {
    echo $dur . "\n";
}
exit(0);
PHP;
    file_put_contents($fakeDir . DIRECTORY_SEPARATOR . 'fake_ffmpeg.php', $fakeFfmpeg);
    file_put_contents($fakeDir . DIRECTORY_SEPARATOR . 'fake_ffprobe.php', $fakeFfprobe);
    if (DIRECTORY_SEPARATOR === '\\') {
        $ffmpegPath = $fakeDir . DIRECTORY_SEPARATOR . 'fake_ffmpeg.cmd';
        $ffprobePath = $fakeDir . DIRECTORY_SEPARATOR . 'fake_ffprobe.cmd';
        file_put_contents($ffmpegPath, "@echo off\r\n\"" . PHP_BINARY . "\" \"" . $fakeDir . DIRECTORY_SEPARATOR . 'fake_ffmpeg.php' . "\" %*\r\n");
        file_put_contents($ffprobePath, "@echo off\r\n\"" . PHP_BINARY . "\" \"" . $fakeDir . DIRECTORY_SEPARATOR . 'fake_ffprobe.php' . "\" %*\r\n");
    } else {
        $ffmpegPath = $fakeDir . DIRECTORY_SEPARATOR . 'fake_ffmpeg.sh';
        $ffprobePath = $fakeDir . DIRECTORY_SEPARATOR . 'fake_ffprobe.sh';
        file_put_contents($ffmpegPath, "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . " " . escapeshellarg($fakeDir . '/fake_ffmpeg.php') . " \"\$@\"\n");
        file_put_contents($ffprobePath, "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . " " . escapeshellarg($fakeDir . '/fake_ffprobe.php') . " \"\$@\"\n");
        @chmod($ffmpegPath, 0755);
        @chmod($ffprobePath, 0755);
    }
    tck(is_file($ffmpegPath) && is_file($ffprobePath), 'fake ffmpeg/ffprobe wrappers created');

    $login = tr('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
    $token = (string) ($login['json']['data']['token'] ?? '');
    tck($token !== '', 'admin login');
    if ($token === '') {
        $cleanup();
        exit(1);
    }
    foreach (ta('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
        if (($s['mount_path'] ?? '') === '/tc') ta('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
    $createdStorage = 'pending';
    $cr = ta('POST', '/api/admin/storage/create', ['mount_path' => '/tc', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
    $createdStorage = (string) ($cr['json']['data']['id'] ?? '');
    ta('POST', '/api/admin/setting/save', [
        ['key' => 'media_enabled', 'value' => 'true'],
        ['key' => 'transcode_enabled', 'value' => 'true'],
        ['key' => 'transcode_run_mode', 'value' => 'remote'],
        ['key' => 'transcode_min_size_gb', 'value' => '0'],
        ['key' => 'transcode_min_bitrate_mbps', 'value' => '0'],
        ['key' => 'transcode_source_codecs', 'value' => ''],
        ['key' => 'transcode_source_extensions', 'value' => 'mkv,mp4'],
        ['key' => 'transcode_output_format', 'value' => 'hls'],
        ['key' => 'transcode_output_resolution', 'value' => '1280x720'],
        ['key' => 'transcode_output_bitrate', 'value' => '2500k'],
        ['key' => 'transcode_output_audio_bitrate', 'value' => '128k'],
        ['key' => 'transcode_segment_duration', 'value' => '6'],
        ['key' => 'transcode_chunk_duration_sec', 'value' => '12'],
        ['key' => 'transcode_max_chunk_concurrency', 'value' => '2'],
        ['key' => 'transcode_chunk_idle_sec', 'value' => '60'],
        ['key' => 'transcode_chunk_prefetch', 'value' => 'true'],
        ['key' => 'transcode_worker_secret', 'value' => 'worker-secret'],
        ['key' => 'transcode_idle_timeout_sec', 'value' => '300'],
        ['key' => 'transcode_ffmpeg_path', 'value' => $ffmpegPath],
        ['key' => 'transcode_ffprobe_path', 'value' => $ffprobePath],
    ]);

    echo "== Chunked HLS end-to-end with q seek ==\n";
    $play = ta('POST', '/api/transcode/play', ['path' => '/tc/chunk.mkv']);
    $pd = $play['json']['data'] ?? [];
    $jobId = (string) ($pd['job_id'] ?? '');
    $masterUrl = (string) ($pd['master_url'] ?? '');
    tck(($pd['transcode'] ?? false) === true && $jobId !== '' && str_ends_with($masterUrl, '/master.m3u8'), 'play queues HLS job (36s => 3 chunks)', $play['json'] ?? $play['body']);
    preg_match('#/tc/([^/]+)/([^/]+)/master\.m3u8$#', $masterUrl, $mm);
    $playToken = (string) ($mm[2] ?? '');
    $before = findJob($jobId);
    tck(($before['status'] ?? '') === 'pending', 'job starts pending in remote mode', $before);

    $realData = realpath($dataDir) ?: $dataDir;
    putenv('FAKE_FFMPEG_LOG=' . $log);
    putenv('FAKE_FFMPEG_DELAY_MS=900');
    tck(spawnWorker($base, $realData, $wpipes, $workerProc), 'worker process spawned');
    $runningJob = waitJob($jobId, ['running', 'ready', 'finished', 'failed'], 8.0, $workerErr, $workerProc, $wpipes);
    $createdJobs[] = $jobId;
    tck(in_array((string) ($runningJob['status'] ?? ''), ['running', 'ready'], true), 'worker claims and starts chunked job', $runningJob);

    // Random seek to seq 4 (chunk 2, time 24s) while chunk 0/1 are still running.
    $seekUrl = $secondBase . '/tc/' . $jobId . '/' . $playToken . '/720p/seg-4.ts';
    $seek = tr('GET', $seekUrl, null, [], 15);
    tck($seek['status'] === 200 && $seek['body'] === 'CHUNKSEG-4-SS-24.000', 'tcSegment wait returns seeked chunk-2 segment produced on demand', ['status' => $seek['status'], 'body' => $seek['body']]);

    $hintPath = $realData . DIRECTORY_SEPARATOR . 'transcode' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . $jobId . DIRECTORY_SEPARATOR . '720p' . DIRECTORY_SEPARATOR . 'request.json';
    $hint = is_file($hintPath) ? json_decode((string) file_get_contents($hintPath), true) : null;
    tck(is_array($hint) && ($hint['seq'] ?? -1) === 4 && ($hint['chunk_index'] ?? -1) === 2 && is_numeric($hint['at'] ?? null), 'server recorded seek hint {seq:4, chunk_index:2, at}', $hint);

    $doneJob = waitJob($jobId, ['finished', 'failed'], 25.0, $workerErr, $workerProc, $wpipes);
    tck(($doneJob['status'] ?? '') === 'finished', 'chunked job finishes after all chunks complete', ['job' => $doneJob, 'worker_stderr' => $workerErr]);
    tck((int) ($doneJob['stats']['chunks'] ?? 0) === 3, 'finish stats report 3 chunks', $doneJob['stats'] ?? null);

    $segBodies = [];
    for ($seq = 0; $seq < 6; $seq++) {
        $r = tr('GET', $base . '/tc/' . $jobId . '/' . $playToken . '/720p/seg-' . $seq . '.ts');
        $segBodies[$seq] = ['status' => $r['status'], 'body' => $r['body']];
    }
    $expect = [
        0 => 'CHUNKSEG-0-SS-0.000', 1 => 'CHUNKSEG-1-SS-0.000',
        2 => 'CHUNKSEG-2-SS-12.000', 3 => 'CHUNKSEG-3-SS-12.000',
        4 => 'CHUNKSEG-4-SS-24.000', 5 => 'CHUNKSEG-5-SS-24.000',
    ];
    $allSegsOk = true;
    foreach ($expect as $seq => $body) {
        if (($segBodies[$seq]['status'] ?? 0) !== 200 || ($segBodies[$seq]['body'] ?? '') !== $body) $allSegsOk = false;
    }
    tck($allSegsOk, 'all 6 segments uploaded with globally aligned numbering and chunk content', $segBodies);
    $pl = tr('GET', $base . '/tc/' . $jobId . '/' . $playToken . '/720p/playlist.m3u8');
    tck($pl['status'] === 200 && str_contains($pl['body'], '#EXT-X-ENDLIST') && substr_count($pl['body'], 'seg-') === 6, 'final VOD playlist lists all 6 segments after job finish', $pl['body']);
    // Fetching /tc endpoints for a finished job reactivates it to pending; cancel it so
    // the next scenario's worker claims the new job instead of this one.
    ta('POST', '/api/admin/transcode/cancel', ['job_id' => $jobId]);

    waitWorkerExit($workerProc, $wpipes, 8.0);
    $workerProc = null;

    $events = [];
    foreach (is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [] as $line) {
        $e = json_decode($line, true);
        if (is_array($e)) $events[] = $e;
    }
    $starts = array_values(array_filter($events, static fn (array $e): bool => ($e['event'] ?? '') === 'start'));
    $startNums = array_map(static fn (array $e): int => (int) ($e['start_number'] ?? -1), $starts);
    tck(in_array(0, $startNums, true) && in_array(2, $startNums, true) && in_array(4, $startNums, true), 'chunk ffmpeg started for chunks 0, 1 and 2 with -start_number 0/2/4', $starts);
    $chunk2Starts = array_values(array_filter($starts, static fn (array $e): bool => (int) ($e['start_number'] ?? -1) === 4));
    $chunk2Ok = $chunk2Starts !== [] && abs((float) ($chunk2Starts[0]['ss'] ?? -1) - 24.0) < 0.001;
    tck($chunk2Ok, 'seeked chunk ffmpeg used input seek -ss 24.0', $chunk2Starts[0] ?? null);
    $ends = array_values(array_filter($events, static fn (array $e): bool => ($e['event'] ?? '') === 'end'));
    $earliestEnd = null;
    foreach ($ends as $e) {
        if ((int) ($e['start_number'] ?? -1) !== 4 && ($earliestEnd === null || $e['time'] < $earliestEnd)) $earliestEnd = (float) $e['time'];
    }
    tck($chunk2Starts !== [] && $earliestEnd !== null && (float) $chunk2Starts[0]['time'] < $earliestEnd, 'seeked chunk started before other chunks finished (prioritized, not linear)', ['chunk2_start' => $chunk2Starts[0]['time'] ?? null, 'earliest_other_end' => $earliestEnd]);
    $byPid = [];
    foreach ($events as $e) {
        $pid = (int) ($e['pid'] ?? 0);
        if ($pid <= 0) continue;
        if (($e['event'] ?? '') === 'start') $byPid[$pid]['start'] = (float) $e['time'];
        if (($e['event'] ?? '') === 'end') $byPid[$pid]['end'] = (float) $e['time'];
    }
    $intervals = [];
    foreach ($byPid as $p) {
        if (isset($p['start'], $p['end'])) $intervals[] = [$p['start'], $p['end']];
    }
    $overlap = false;
    for ($i = 0; $i < count($intervals); $i++) {
        for ($j = $i + 1; $j < count($intervals); $j++) {
            if ($intervals[$i][0] < $intervals[$j][1] && $intervals[$j][0] < $intervals[$i][1]) $overlap = true;
        }
    }
    tck($overlap, 'multiple chunk ffmpeg processes ran concurrently', $intervals);

    echo "== Single-chunk fallback path ==\n";
    file_put_contents($durationFile, '6');
    $log2 = $fakeDir . DIRECTORY_SEPARATOR . 'ffmpeg-single.log';
    putenv('FAKE_FFMPEG_LOG=' . $log2);
    putenv('FAKE_FFMPEG_DELAY_MS=100');
    $play2 = ta('POST', '/api/transcode/play', ['path' => '/tc/chunk2.mkv']);
    $p2 = $play2['json']['data'] ?? [];
    $job2 = (string) ($p2['job_id'] ?? '');
    if ($job2 !== '') $createdJobs[] = $job2;
    $master2 = (string) ($p2['master_url'] ?? '');
    preg_match('#/tc/([^/]+)/([^/]+)/master\.m3u8$#', $master2, $m2);
    $playToken2 = (string) ($m2[2] ?? '');
    // Ensure the previous --once worker has released the process lock before spawning the next one.
    $lockPath = $realData . DIRECTORY_SEPARATOR . 'transcode' . DIRECTORY_SEPARATOR . 'local_worker.lock';
    $lockReady = false;
    $lockDeadline = microtime(true) + 10.0;
    do {
        $lf = @fopen($lockPath, 'c+');
        if ($lockPhp = $lf) {
            if (@flock($lf, LOCK_EX | LOCK_NB)) { @flock($lf, LOCK_UN); $lockReady = true; }
            @fclose($lf);
        }
        if ($lockReady) break;
        usleep(50000);
    } while (microtime(true) < $lockDeadline);
    tck($lockReady, 'previous worker released local_worker.lock');
    $wpipes2 = [];
    $workerProc2 = null;
    tck($job2 !== '' && spawnWorker($base, $realData, $wpipes2, $workerProc2), 'second job (6s => 1 chunk) queued and worker spawned');
    $done2 = null;
    $deadline = microtime(true) + 15.0;
    $proc2Exited = false;
    $proc2Code = null;
    do {
        $done2 = findJob($job2);
        if (in_array((string) ($done2['status'] ?? ''), ['finished', 'failed'], true)) break;
        if (is_resource($workerProc2)) {
            $st2 = proc_get_status($workerProc2);
            if (!($st2['running'] ?? false)) {
                $proc2Exited = true;
                $proc2Code = (int) ($st2['exitcode'] ?? -999);
                usleep(300000);
                $done2 = findJob($job2);
                if (!in_array((string) ($done2['status'] ?? ''), ['finished', 'failed'], true)) break;
                break;
            }
        }
        usleep(50000);
    } while (microtime(true) < $deadline);
    if (!$proc2Exited) {
        waitWorkerExit($workerProc2, $wpipes2, 5.0);
    } elseif (is_array($wpipes2)) {
        foreach ([1, 2] as $k) {
            if (isset($wpipes2[$k]) && is_resource($wpipes2[$k])) { $workerErr .= (string) stream_get_contents($wpipes2[$k]); @fclose($wpipes2[$k]); }
        }
        @proc_close($workerProc2);
    }
    $workerProc2 = null;
    tck(($done2['status'] ?? '') === 'finished', 'single-chunk job uses fallback ffmpeg path and finishes', ['job' => $done2, 'worker_stderr' => $workerErr, 'proc2_exit' => $proc2Code]);
    $r2 = tr('GET', $base . '/tc/' . $job2 . '/' . $playToken2 . '/720p/seg-0.ts');
    tck($r2['status'] === 200 && $r2['body'] === 'CHUNKSEG-0-SS-0.000', 'fallback path uploads seg-0 and marks final', ['status' => $r2['status'], 'body' => $r2['body']]);
} catch (\Throwable $e) {
    tck(false, 'unexpected exception: ' . $e->getMessage(), $e->getTraceAsString());
}

// Restore defaults expected by other smoke tests and clean up fixtures.
@ta('POST', '/api/admin/setting/save', [
    ['key' => 'transcode_enabled', 'value' => 'false'],
    ['key' => 'transcode_run_mode', 'value' => 'local'],
    ['key' => 'transcode_min_size_gb', 'value' => '5'],
    ['key' => 'transcode_min_bitrate_mbps', 'value' => '20'],
    ['key' => 'transcode_source_codecs', 'value' => 'hevc,h265,av1,vvc,vp9'],
    ['key' => 'transcode_source_extensions', 'value' => 'mkv,ts,m2ts,mov,avi,wmv,flv,rmvb,webm'],
    ['key' => 'transcode_output_format', 'value' => 'hls'],
    ['key' => 'transcode_output_resolution', 'value' => '1920x1080'],
    ['key' => 'transcode_output_bitrate', 'value' => '4000k'],
    ['key' => 'transcode_output_audio_bitrate', 'value' => '160k'],
    ['key' => 'transcode_segment_duration', 'value' => '6'],
    ['key' => 'transcode_chunk_duration_sec', 'value' => '60'],
    ['key' => 'transcode_max_chunk_concurrency', 'value' => '2'],
    ['key' => 'transcode_chunk_idle_sec', 'value' => '60'],
    ['key' => 'transcode_chunk_prefetch', 'value' => 'true'],
    ['key' => 'transcode_worker_secret', 'value' => ''],
    ['key' => 'transcode_ffmpeg_path', 'value' => 'ffmpeg'],
    ['key' => 'transcode_ffprobe_path', 'value' => 'ffprobe'],
    ['key' => 'transcode_idle_timeout_sec', 'value' => '90'],
    ['key' => 'media_enabled', 'value' => 'false'],
]);
$cleanup();
tck(!is_dir($fixture) && !is_dir($fakeDir), 'cleanup complete');
echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
