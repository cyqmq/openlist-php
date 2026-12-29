#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Built-in FFmpeg transcode worker for the remote worker protocol.
 *
 * Usage:
 *   php bin/transcode_worker.php --url=http://127.0.0.1:5244 --secret=WORKER_SECRET [--once] [--data=/path/to/data]
 *
 * It registers with /api/transcode/worker/register, polls claim/heartbeat,
 * runs ffmpeg to produce HLS segments, uploads each segment with the job's
 * callback token and finishes the job. The web app can also spawn it
 * automatically in transcode_run_mode=local|hybrid.
 */

$opts = ['url' => 'http://127.0.0.1:5244', 'secret' => '', 'once' => false, 'data' => '', 'name' => 'openlist-php-local'];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--url=')) $opts['url'] = rtrim(substr($arg, 6), '/');
    elseif (str_starts_with($arg, '--secret=')) $opts['secret'] = substr($arg, 9);
    elseif (str_starts_with($arg, '--data=')) $opts['data'] = substr($arg, 7);
    elseif (str_starts_with($arg, '--name=')) $opts['name'] = substr($arg, 7);
    elseif ($arg === '--once') $opts['once'] = true;
}
if ($opts['data'] !== '') {
    putenv('OPENLIST_DATA=' . $opts['data']);
    $_ENV['OPENLIST_DATA'] = $opts['data'];
    $_SERVER['OPENLIST_DATA'] = $opts['data'];
}
$ffmpeg = getenv('OPENLIST_FFMPEG') ?: 'ffmpeg';
$ffprobe = getenv('OPENLIST_FFPROBE') ?: 'ffprobe';
$lockFh = null;
$dataDir = $opts['data'] !== '' ? $opts['data'] : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data';
@mkdir($dataDir . DIRECTORY_SEPARATOR . 'transcode', 0777, true);
$lockFile = $dataDir . DIRECTORY_SEPARATOR . 'transcode' . DIRECTORY_SEPARATOR . 'local_worker.lock';
$lockFh = @fopen($lockFile, 'c+');
if ($lockFh === false || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "[transcode-worker] another local worker is already running\n");
    exit(0);
}
if ($opts['secret'] === '' && is_file(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoload.php')) {
    require __DIR__ . '/../src/autoload.php';
    try {
        $app = \OpenList\App::boot(dirname(__DIR__));
        $opts['secret'] = $app->settings->get('transcode_worker_secret', '');
        $ffmpeg = $app->settings->get('transcode_ffmpeg_path', 'ffmpeg') ?: 'ffmpeg';
        $ffprobe = $app->settings->get('transcode_ffprobe_path', 'ffprobe') ?: 'ffprobe';
    } catch (\Throwable $e) {
        fwrite(STDERR, '[transcode-worker] bootstrap failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
if ($opts['secret'] === '') {
    fwrite(STDERR, "[transcode-worker] missing --secret or transcode_worker_secret\n");
    exit(1);
}

/** @return array{status:int,body:string,json:mixed} */
function httpJson(string $method, string $url, mixed $json = null, array $headers = []): array
{
    $ch = curl_init($url);
    $list = $headers;
    foreach ($list as $k => $v) {
        if (!is_int($k)) {
            unset($list[$k]);
            $list[] = "$k: $v";
        }
    }
    if ($json !== null) {
        $list[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $list]);
    $b = curl_exec($ch);
    $st = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $st, 'body' => (string) $b, 'json' => json_decode((string) $b, true)];
}

function runProcess(array $cmd, int $timeoutSec, ?string &$stdout = null, ?string &$stderr = null): int
{
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($cmd, $spec, $pipes);
    if (!is_resource($proc)) {
        $stderr = 'failed to start process';
        return 127;
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $err = '';
    $deadline = microtime(true) + $timeoutSec;
    while (true) {
        $status = proc_get_status($proc);
        $out .= (string) stream_get_contents($pipes[1]);
        $err .= (string) stream_get_contents($pipes[2]);
        if (!$status['running']) {
            break;
        }
        if (microtime(true) > $deadline) {
            proc_terminate($proc, 9);
            $err .= "\n[timeout]";
            break;
        }
        usleep(100000);
    }
    $out .= (string) stream_get_contents($pipes[1]);
    $err .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $stdout = $out;
    $stderr = $err;
    return $code;
}

function probeDuration(string $ffprobe, string $source): float
{
    $out = '';
    $err = '';
    $code = runProcess([$ffprobe, '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $source], 30, $out, $err);
    if ($code !== 0) {
        return 0.0;
    }
    $v = trim($out);
    return is_numeric($v) ? max(0.0, (float) $v) : 0.0;
}

function encoderFor(string $codec): string
{
    return match (strtolower($codec)) {
        'hevc', 'h265' => 'libx265',
        'av1' => 'libaom-av1',
        default => 'libx264',
    };
}

function processJob(array $job, string $base, string $secret, string $ffmpeg, string $ffprobe): void
{
    $jobId = (string) $job['id'];
    $token = (string) $job['callback_token'];
    $profile = (array) ($job['profiles'][0] ?? []);
    $profileName = (string) ($profile['name'] ?? 'default');
    $out = (array) ($job['output'] ?? []);
    $segDur = max(1, (int) ($out['segment_duration'] ?? 6));
    $source = (string) ($job['source_url'] ?? '');
    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ol_tc_' . $jobId . '_' . bin2hex(random_bytes(4));
    @mkdir($tmpDir, 0777, true);
    $started = microtime(true);
    $stderr = '';
    $code = 1;
    try {
        $duration = (is_file($source) || preg_match('#^https?://#i', $source)) ? probeDuration($ffprobe, $source) : 0.0;
        $vcodec = encoderFor((string) ($profile['video_codec'] ?? 'h264'));
        $acodec = strtolower((string) ($profile['audio_codec'] ?? 'aac'));
        $cmd = [$ffmpeg, '-y', '-hide_banner', '-loglevel', 'error', '-i', $source,
            '-c:v', $vcodec, '-preset', 'veryfast', '-b:v', (string) ($profile['video_bitrate'] ?? '4000k')];
        $scale = trim((string) ($profile['scale'] ?? ''));
        if ($scale !== '') {
            $cmd[] = '-vf';
            $cmd[] = 'scale=' . $scale;
        }
        if ($acodec === 'copy') {
            $cmd[] = '-c:a';
            $cmd[] = 'copy';
        } else {
            $amap = ['aac' => 'aac', 'mp3' => 'libmp3lame', 'opus' => 'libopus'];
            $cmd[] = '-c:a';
            $cmd[] = $amap[$acodec] ?? 'aac';
            $cmd[] = '-b:a';
            $cmd[] = (string) ($profile['audio_bitrate'] ?? '160k');
        }
        $cmd[] = '-f';
        $cmd[] = 'hls';
        $cmd[] = '-hls_time';
        $cmd[] = (string) $segDur;
        $cmd[] = '-hls_playlist_type';
        $cmd[] = 'event';
        $cmd[] = '-hls_segment_filename';
        $cmd[] = $tmpDir . DIRECTORY_SEPARATOR . 'seg-%d.ts';
        $cmd[] = $tmpDir . DIRECTORY_SEPARATOR . 'playlist.m3u8';
        $code = runProcess($cmd, 6 * 3600, $stdout, $stderr);
        if ($code !== 0) {
            throw new \RuntimeException('ffmpeg failed: ' . substr(trim((string) $stderr), -1500));
        }
        $files = glob($tmpDir . DIRECTORY_SEPARATOR . 'seg-*.ts') ?: [];
        $segs = [];
        foreach ($files as $f) {
            if (preg_match('/seg-(\d+)\.ts$/', $f, $m)) {
                $segs[(int) $m[1]] = $f;
            }
        }
        ksort($segs);
        if ($segs === []) {
            throw new \RuntimeException('ffmpeg produced no segments');
        }
        $bytesOut = 0;
        $last = max(array_keys($segs));
        foreach ($segs as $seq => $path) {
            $data = (string) file_get_contents($path);
            $bytesOut += strlen($data);
            $isFinal = $seq === $last ? '1' : '0';
            $url = $base . '/api/transcode/worker/segment?job=' . rawurlencode($jobId) . '&profile=' . rawurlencode($profileName)
                . '&seq=' . $seq . '&duration=' . $segDur . '&final=' . $isFinal;
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_POSTFIELDS => $data, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/octet-stream']]);
            $res = curl_exec($ch);
            $st = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($st !== 204) {
                throw new \RuntimeException('segment upload failed: HTTP ' . $st . ' ' . (string) $res);
            }
        }
        $elapsed = microtime(true) - $started;
        httpJson('POST', $base . '/api/transcode/worker/job/finish', [
            'job_id' => $jobId, 'status' => 'finished', 'stats' => [
                'elapsed' => $elapsed, 'fps' => $elapsed > 0 ? count($segs) / $elapsed : 0,
                'speed' => $duration > 0 && $elapsed > 0 ? $duration / $elapsed : 0, 'bytes_out' => $bytesOut,
            ],
        ], ['Authorization' => 'Bearer ' . $token]);
    } catch (\Throwable $e) {
        httpJson('POST', $base . '/api/transcode/worker/job/finish', [
            'job_id' => $jobId, 'status' => 'failed', 'error' => $e->getMessage(),
            'stats' => ['elapsed' => microtime(true) - $started, 'fps' => 0, 'speed' => 0, 'bytes_out' => 0],
        ], ['Authorization' => 'Bearer ' . $token]);
        fwrite(STDERR, "[transcode-worker] job $jobId failed: " . $e->getMessage() . "\n");
    } finally {
        foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($tmpDir);
    }
}

$reg = httpJson('POST', $opts['url'] . '/api/transcode/worker/register', [
    'name' => $opts['name'], 'version' => 'php-1.0', 'capacity' => 1,
    'hwaccel' => ['none'], 'codecs_decode' => ['h264', 'hevc', 'av1', 'vp9', 'aac', 'mp3', 'opus'],
    'codecs_encode' => ['h264', 'hevc', 'av1'], 'max_resolution' => '3840x2160', 'tags' => ['local'],
], ['Authorization' => 'Bearer ' . $opts['secret']]);
$workerId = (string) ($reg['json']['data']['worker_id'] ?? '');
if ($workerId === '') {
    fwrite(STDERR, "[transcode-worker] register failed: HTTP {$reg['status']} {$reg['body']}\n");
    exit(1);
}
$idleUntil = time() + 30;
while (true) {
    $hb = httpJson('POST', $opts['url'] . '/api/transcode/worker/heartbeat', [
        'worker_id' => $workerId, 'load' => 0.0, 'running' => [], 'free_slots' => 1,
    ]);
    if (!($hb['json']['data']['ok'] ?? false)) {
        break;
    }
    $claim = httpJson('POST', $opts['url'] . '/api/transcode/worker/claim', [
        'worker_id' => $workerId, 'slots' => 1, 'wait' => 5,
    ], ['Authorization' => 'Bearer ' . $opts['secret']]);
    $jobs = (array) ($claim['json']['data']['jobs'] ?? []);
    if ($jobs !== []) {
        $idleUntil = time() + 30;
        foreach ($jobs as $job) {
            processJob((array) $job, $opts['url'], $opts['secret'], $ffmpeg, $ffprobe);
            if ($opts['once']) {
                break 2;
            }
        }
    } elseif ($opts['once'] || time() > $idleUntil) {
        break;
    }
}
if ($lockFh !== null) {
    flock($lockFh, LOCK_UN);
    fclose($lockFh);
}
