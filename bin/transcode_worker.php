#!/usr/bin/env php
<?php

declare(strict_types=1);

use OpenList\Fs\TranscodeChunkScheduler;

/**
 * Built-in FFmpeg transcode worker for the remote worker protocol.
 *
 * Usage:
 *   php bin/transcode_worker.php --url=http://127.0.0.1:5244 --secret=WORKER_SECRET [--once] [--data=/path/to/data]
 *
 * It registers with /api/transcode/worker/register, polls claim/heartbeat,
 * runs ffmpeg to produce HLS segments, uploads each segment with the job's
 * callback token and finishes the job. For HLS jobs with a known duration
 * longer than one chunk, multiple chunk ffmpeg processes are scheduled
 * concurrently (on-demand seek hints, prefetch, LRU eviction and idle kill).
 * The web app can also spawn it automatically in transcode_run_mode=local|hybrid.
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
$envData = getenv('OPENLIST_DATA');
$dataDir = $opts['data'] !== '' ? $opts['data'] : ($envData !== false && $envData !== '' ? $envData : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data');
$lockFh = null;
@mkdir($dataDir . DIRECTORY_SEPARATOR . 'transcode', 0777, true);
$lockFile = $dataDir . DIRECTORY_SEPARATOR . 'transcode' . DIRECTORY_SEPARATOR . 'local_worker.lock';
$lockFh = @fopen($lockFile, 'c+');
if ($lockFh === false || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "[transcode-worker] another local worker is already running\n");
    exit(0);
}
$app = null;
if (is_file(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoload.php')) {
    require_once __DIR__ . '/../src/autoload.php';
    try {
        $app = \OpenList\App::boot(dirname(__DIR__));
        $dataDir = $app->config->dataDir;
        if ($opts['secret'] === '') {
            $opts['secret'] = $app->settings->get('transcode_worker_secret', '');
        }
        $ffmpeg = $app->settings->get('transcode_ffmpeg_path', 'ffmpeg') ?: 'ffmpeg';
        $ffprobe = $app->settings->get('transcode_ffprobe_path', 'ffprobe') ?: 'ffprobe';
    } catch (\Throwable $e) {
        if ($opts['secret'] === '') {
            fwrite(STDERR, '[transcode-worker] bootstrap failed: ' . $e->getMessage() . "\n");
            exit(1);
        }
    }
}
if ($opts['secret'] === '') {
    fwrite(STDERR, "[transcode-worker] missing --secret or transcode_worker_secret\n");
    exit(1);
}
$chunkSettings = [
    'chunk_duration' => $app !== null ? $app->settings->getInt('transcode_chunk_duration_sec', 60) : 60,
    'max_concurrency' => $app !== null ? $app->settings->getInt('transcode_max_chunk_concurrency', 2) : 2,
    'idle_sec' => $app !== null ? $app->settings->getInt('transcode_chunk_idle_sec', 60) : 60,
    'prefetch' => $app !== null ? $app->settings->getBool('transcode_chunk_prefetch', true) : true,
];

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

/** Kill a process and its child tree (needed on Windows when a .cmd wrapper is used). */
function terminateProcessTree($proc): void
{
    if (!is_resource($proc)) {
        return;
    }
    $status = @proc_get_status($proc);
    $pid = (int) ($status['pid'] ?? 0);
    if (DIRECTORY_SEPARATOR === '\\' && $pid > 0) {
        @exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');
    }
    @proc_terminate($proc, 9);
}

/** Close (and optionally kill) a chunk process and its pipes. */
function closeChunkProc(array &$chunk, bool $kill): void
{
    $proc = $chunk['proc'] ?? null;
    if (is_resource($proc)) {
        if ($kill) {
            terminateProcessTree($proc);
        }
        foreach (($chunk['pipes'] ?? []) as $p) {
            if (is_resource($p)) {
                @fclose($p);
            }
        }
        @proc_close($proc);
    }
    $chunk['proc'] = null;
    $chunk['pipes'] = [];
}

/** Build the ffmpeg command for one chunk (input seek + global segment numbering). */
function buildChunkCommand(string $ffmpeg, array $profile, string $source, int $segDur, array $chunk, string $tmpDir): array
{
    $startTime = (float) ($chunk['start_time'] ?? 0.0);
    $duration = (float) ($chunk['duration'] ?? 0.0);
    $startSeq = (int) ($chunk['start_seq'] ?? 0);
    $segDur = max(1, $segDur);
    $vcodec = encoderFor((string) ($profile['video_codec'] ?? 'h264'));
    $acodec = strtolower((string) ($profile['audio_codec'] ?? 'aac'));

    $cmd = [$ffmpeg, '-y', '-hide_banner', '-loglevel', 'error'];
    if ($startTime > 0.001) {
        $cmd[] = '-ss';
        $cmd[] = sprintf('%.3f', $startTime);
    }
    $cmd[] = '-i';
    $cmd[] = $source;
    if ($duration > 0.001) {
        $cmd[] = '-t';
        $cmd[] = sprintf('%.3f', $duration);
    }
    $cmd[] = '-c:v';
    $cmd[] = $vcodec;
    $cmd[] = '-preset';
    $cmd[] = 'veryfast';
    $cmd[] = '-b:v';
    $cmd[] = (string) ($profile['video_bitrate'] ?? '4000k');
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
    $gop = max(1, $segDur * 25);
    $cmd[] = '-g';
    $cmd[] = (string) $gop;
    $cmd[] = '-keyint_min';
    $cmd[] = (string) $gop;
    $cmd[] = '-sc_threshold';
    $cmd[] = '0';
    $cmd[] = '-force_key_frames';
    $cmd[] = 'expr:gte(t,n_forced*' . $segDur . ')';
    if ($startTime > 0.001) {
        $cmd[] = '-output_ts_offset';
        $cmd[] = sprintf('%.3f', $startTime);
    }
    $cmd[] = '-f';
    $cmd[] = 'hls';
    $cmd[] = '-hls_time';
    $cmd[] = (string) $segDur;
    $cmd[] = '-hls_playlist_type';
    $cmd[] = 'vod';
    $cmd[] = '-hls_flags';
    $cmd[] = 'independent_segments+temp_file';
    $cmd[] = '-hls_segment_filename';
    $cmd[] = $tmpDir . DIRECTORY_SEPARATOR . 'seg-%d.ts';
    $cmd[] = '-start_number';
    $cmd[] = (string) $startSeq;
    $cmd[] = $tmpDir . DIRECTORY_SEPARATOR . '_chunk_' . (int) ($chunk['index'] ?? 0) . '.m3u8';
    return $cmd;
}

/**
 * Run a chunked HLS job: start chunk 0 immediately, respect max concurrency
 * (LRU eviction for seek requests), poll seek hints, prefetch sequentially,
 * idle-kill quiet chunks, upload segments as they stabilize, and only mark the
 * last global segment final after every chunk has completed.
 *
 * @param array<int,array<string,mixed>> $chunks
 * @param array<string,mixed> $chunkSettings
 * @param array<int,bool> $uploaded
 * @return array{segments:int,bytes_out:int}
 */
function runHlsChunkSchedule(
    string $base,
    string $ffmpeg,
    string $jobId,
    string $token,
    array $profile,
    string $profileName,
    string $source,
    string $tmpDir,
    int $segDur,
    array $chunks,
    array $chunkSettings,
    string $dataDir,
    callable $uploadSeg,
    array &$uploaded,
    int &$bytesOut
): array {
    $maxConc = (int) ($chunkSettings['max_concurrency'] ?? 2);
    if ($maxConc < 1) {
        $maxConc = 2;
    }
    $idleSec = (int) ($chunkSettings['idle_sec'] ?? 60);
    if ($idleSec <= 0) {
        $idleSec = 60;
    }
    $prefetch = (bool) ($chunkSettings['prefetch'] ?? true);
    $maxAttempts = 3;

    foreach ($chunks as &$c) {
        $c += [
            'state' => 'idle',
            'proc' => null,
            'pipes' => [],
            'attempts' => 0,
            'started_at' => 0.0,
            'last_access' => 0.0,
            'last_output_at' => 0.0,
            'error' => '',
            'stderr' => '',
            'playlist' => $tmpDir . DIRECTORY_SEPARATOR . '_chunk_' . (int) $c['index'] . '.m3u8',
        ];
    }
    unset($c);

    $totalSegs = 0;
    foreach ($chunks as $c) {
        $totalSegs = max($totalSegs, (int) $c['end_seq']);
    }
    $hintFile = $dataDir !== ''
        ? $dataDir . DIRECTORY_SEPARATOR . 'transcode' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR
            . $jobId . DIRECTORY_SEPARATOR . $profileName . DIRECTORY_SEPARATOR . 'request.json'
        : '';
    $lastHintAt = -1.0;
    $lastHintSeq = -1;
    $sizes = [];

    $startChunk = function (int $idx) use (&$chunks, $ffmpeg, $profile, $source, $segDur, $tmpDir, $maxConc, $maxAttempts): void {
        if (!isset($chunks[$idx])) {
            return;
        }
        $c = &$chunks[$idx];
        $state = (string) ($c['state'] ?? 'idle');
        if ($state === 'running' || $state === 'done') {
            unset($c);
            return;
        }
        if ($state === 'failed' && (int) ($c['attempts'] ?? 0) >= $maxAttempts) {
            unset($c);
            return;
        }
        $running = 0;
        foreach ($chunks as $ck) {
            if (($ck['state'] ?? '') === 'running') {
                $running++;
            }
        }
        if ($running >= $maxConc) {
            $victim = TranscodeChunkScheduler::chooseEviction($chunks, $idx);
            if ($victim === null) {
                unset($c);
                return;
            }
            $v = &$chunks[$victim];
            closeChunkProc($v, true);
            $v['state'] = 'killed';
            @unlink((string) ($v['playlist'] ?? ''));
            unset($v);
        }
        $cmd = buildChunkCommand($ffmpeg, $profile, $source, $segDur, $c, $tmpDir);
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open($cmd, $spec, $pipes);
        $c['attempts'] = (int) ($c['attempts'] ?? 0) + 1;
        $now = microtime(true);
        if (!is_resource($proc)) {
            $c['state'] = 'failed';
            $c['error'] = 'failed to start ffmpeg';
            $c['proc'] = null;
            $c['pipes'] = [];
            unset($c);
            return;
        }
        @fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $c['state'] = 'running';
        $c['proc'] = $proc;
        $c['pipes'] = $pipes;
        $c['started_at'] = $now;
        $c['last_access'] = $now;
        $c['last_output_at'] = $now;
        $c['error'] = '';
        $c['stderr'] = '';
        unset($c);
    };

    try {
        // First chunk starts immediately so the beginning of the playlist is ready.
        $startChunk(0);
        $deadline = microtime(true) + 6 * 3600;
        while (true) {
            $now = microtime(true);

            // 1. Poll seek hint written by the server when a player requests a missing segment.
            if ($hintFile !== '') {
                $raw = @file_get_contents($hintFile);
                $hint = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
                if (is_array($hint) && isset($hint['seq'])) {
                    $seqHint = (int) $hint['seq'];
                    $atRaw = $hint['at'] ?? 0;
                    $at = is_numeric($atRaw) ? (float) $atRaw : (float) (strtotime((string) $atRaw) ?: 0);
                    $fresh = $at > $lastHintAt + 1e-9
                        || ($seqHint !== $lastHintSeq && $at >= $lastHintAt - 1e-9);
                    if ($seqHint >= 0 && $fresh) {
                        $lastHintAt = max($lastHintAt, $at);
                        $lastHintSeq = $seqHint;
                        $idx = TranscodeChunkScheduler::findChunkBySeq($chunks, $seqHint);
                        if ($idx < 0 && isset($hint['chunk_index'])) {
                            $ci = (int) $hint['chunk_index'];
                            if (isset($chunks[$ci])) {
                                $idx = $ci;
                            }
                        }
                        if ($idx >= 0 && isset($chunks[$idx])) {
                            $chunks[$idx]['last_access'] = $now;
                            $st = (string) ($chunks[$idx]['state'] ?? 'idle');
                            if ($st !== 'running' && $st !== 'done') {
                                $startChunk($idx);
                            }
                        }
                    }
                }
            }

            // 2. Poll all running chunk processes for exit.
            foreach ($chunks as $idx => &$c) {
                if (($c['state'] ?? '') !== 'running') {
                    continue;
                }
                $proc = $c['proc'] ?? null;
                if (!is_resource($proc)) {
                    $c['state'] = 'failed';
                    $c['error'] = 'process handle lost';
                    $c['proc'] = null;
                    $c['pipes'] = [];
                    continue;
                }
                $pipes = $c['pipes'] ?? [];
                if (isset($pipes[1]) && is_resource($pipes[1])) {
                    @stream_get_contents($pipes[1]);
                }
                if (isset($pipes[2]) && is_resource($pipes[2])) {
                    $c['stderr'] = (string) ($c['stderr'] ?? '') . (string) stream_get_contents($pipes[2]);
                }
                $status = @proc_get_status($proc);
                if (!is_array($status)) {
                    $status = ['running' => false, 'exitcode' => -1];
                }
                if (!($status['running'] ?? false)) {
                    if (isset($pipes[2]) && is_resource($pipes[2])) {
                        $c['stderr'] = (string) ($c['stderr'] ?? '') . (string) stream_get_contents($pipes[2]);
                    }
                    foreach ([1, 2] as $k) {
                        if (isset($pipes[$k]) && is_resource($pipes[$k])) {
                            @fclose($pipes[$k]);
                        }
                    }
                    $exitCode = (int) ($status['exitcode'] ?? -1);
                    $closeCode = @proc_close($proc);
                    $code = $exitCode >= 0 ? $exitCode : $closeCode;
                    $c['proc'] = null;
                    $c['pipes'] = [];
                    if ($code === 0) {
                        $c['state'] = 'done';
                        $c['last_access'] = $now;
                    } else {
                        $c['state'] = 'failed';
                        $c['error'] = substr(trim((string) ($c['stderr'] ?? '')), -512);
                    }
                    @unlink((string) ($c['playlist'] ?? ''));
                }
            }
            unset($c);

            // 3. Upload newly produced stable segments from all active/finished chunks.
            foreach ($chunks as $idx => &$c) {
                $st = (string) ($c['state'] ?? 'idle');
                if ($st === 'idle') {
                    continue;
                }
                $runningChunk = $st === 'running';
                $changed = false;
                for ($seq = (int) $c['start_seq']; $seq < (int) $c['end_seq']; $seq++) {
                    if (isset($uploaded[$seq])) {
                        continue;
                    }
                    $f = $tmpDir . DIRECTORY_SEPARATOR . 'seg-' . $seq . '.ts';
                    if (!is_file($f)) {
                        continue;
                    }
                    $size = @filesize($f) ?: 0;
                    if ($size <= 0) {
                        continue;
                    }
                    $prev = $sizes[$seq] ?? -1;
                    $sizes[$seq] = $size;
                    if (!$runningChunk || $prev === $size) {
                        $uploadSeg($seq, $f, false);
                        $changed = true;
                    }
                }
                if ($changed) {
                    $c['last_access'] = $now;
                    $c['last_output_at'] = $now;
                }
            }
            unset($c);

            // 4. Kill chunks that have neither been accessed nor produced output for idleSec.
            if ($idleSec > 0) {
                foreach ($chunks as $idx => &$c) {
                    if (($c['state'] ?? '') === 'running' && ($now - (float) ($c['last_access'] ?? $now)) > $idleSec) {
                        closeChunkProc($c, true);
                        $c['state'] = 'killed';
                        @unlink((string) ($c['playlist'] ?? ''));
                    }
                }
                unset($c);
            }

            // 5. Terminal failure / bounded retry of failed chunks.
            $anyFailedExhausted = false;
            $failedError = '';
            foreach ($chunks as $c) {
                if (($c['state'] ?? '') === 'failed') {
                    if ((int) ($c['attempts'] ?? 0) >= $maxAttempts) {
                        $anyFailedExhausted = true;
                        $failedError = (string) ($c['error'] ?? '');
                        break;
                    }
                }
            }
            if ($anyFailedExhausted) {
                throw new \RuntimeException('chunk ffmpeg failed: ' . ($failedError !== '' ? $failedError : 'unknown error'));
            }
            $running = 0;
            foreach ($chunks as $c) {
                if (($c['state'] ?? '') === 'running') {
                    $running++;
                }
            }
            if ($running < $maxConc) {
                foreach ($chunks as $idx => $c) {
                    if ($running >= $maxConc) {
                        break;
                    }
                    if (($c['state'] ?? '') === 'failed' && (int) ($c['attempts'] ?? 0) < $maxAttempts) {
                        $startChunk($idx);
                        $running++;
                    }
                }
            }

            // 6. Completion check.
            if (TranscodeChunkScheduler::allDone($chunks)) {
                break;
            }

            // 7. Prefetch: near-end next chunk, or fill spare slots with lowest pending chunk.
            $running = 0;
            foreach ($chunks as $c) {
                if (($c['state'] ?? '') === 'running') {
                    $running++;
                }
            }
            if ($prefetch && $running < $maxConc) {
                $target = null;
                foreach ($chunks as $idx => $c) {
                    $next = $idx + 1;
                    if (!isset($chunks[$next])) {
                        continue;
                    }
                    $ns = (string) ($chunks[$next]['state'] ?? 'idle');
                    if ($ns !== 'idle' && $ns !== 'killed') {
                        continue;
                    }
                    $st = (string) ($c['state'] ?? 'idle');
                    if ($st !== 'running' && $st !== 'done') {
                        continue;
                    }
                    $ready = TranscodeChunkScheduler::countReadyInRange($uploaded, (int) $c['start_seq'], (int) $c['end_seq']);
                    $total = (int) $c['end_seq'] - (int) $c['start_seq'];
                    if ($st === 'done' || TranscodeChunkScheduler::nearEnd($ready, $total)) {
                        $target = $next;
                        break;
                    }
                }
                if ($target === null) {
                    $target = TranscodeChunkScheduler::lowestPendingChunk($chunks);
                }
                if ($target !== null) {
                    $startChunk($target);
                }
            }

            if (microtime(true) > $deadline) {
                throw new \RuntimeException('chunk transcode timed out');
            }
            usleep(150000);
        }

        // 8. Final sweep: upload any remaining segments, then mark only the last global segment final.
        for ($seq = 0; $seq < $totalSegs; $seq++) {
            $f = $tmpDir . DIRECTORY_SEPARATOR . 'seg-' . $seq . '.ts';
            if (isset($uploaded[$seq])) {
                continue;
            }
            if (!is_file($f) || (@filesize($f) ?: 0) <= 0) {
                throw new \RuntimeException('chunk transcoding did not produce segment ' . $seq);
            }
            $uploadSeg($seq, $f, false);
        }
        $lastSeq = $totalSegs - 1;
        $lastFile = $tmpDir . DIRECTORY_SEPARATOR . 'seg-' . $lastSeq . '.ts';
        if ($lastSeq < 0 || !is_file($lastFile) || (@filesize($lastFile) ?: 0) <= 0) {
            throw new \RuntimeException('chunk transcoding did not produce final segment');
        }
        $uploadSeg($lastSeq, $lastFile, true, true);
        return ['segments' => $totalSegs, 'bytes_out' => $bytesOut];
    } finally {
        foreach ($chunks as $idx => &$c) {
            if (is_resource($c['proc'] ?? null)) {
                closeChunkProc($c, true);
            }
            @unlink((string) ($c['playlist'] ?? ''));
        }
        unset($c);
    }
}

function processJob(array $job, string $base, string $secret, string $ffmpeg, string $ffprobe, string $dataDir = '', array $chunkSettings = []): void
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
    $uploaded = [];
    $bytesOut = 0;
    $uploadSeg = function (int $seq, string $path, bool $final, bool $force = false) use (&$uploaded, &$bytesOut, $base, $jobId, $profileName, $token, $segDur): void {
        if (isset($uploaded[$seq]) && !$force) {
            return;
        }
        $data = (string) file_get_contents($path);
        $bytesOut += strlen($data);
        $url = $base . '/api/transcode/worker/segment?job=' . rawurlencode($jobId) . '&profile=' . rawurlencode($profileName)
            . '&seq=' . $seq . '&duration=' . $segDur . '&final=' . ($final ? '1' : '0');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_POSTFIELDS => $data, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/octet-stream']]);
        $res = curl_exec($ch);
        $st = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($st !== 204) {
            throw new \RuntimeException('segment upload failed: HTTP ' . $st . ' ' . (string) $res);
        }
        $uploaded[$seq] = true;
    };
    try {
        $duration = (is_file($source) || preg_match('#^https?://#i', $source)) ? probeDuration($ffprobe, $source) : 0.0;
        $vcodec = encoderFor((string) ($profile['video_codec'] ?? 'h264'));
        $acodec = strtolower((string) ($profile['audio_codec'] ?? 'aac'));
        $format = strtolower((string) ($out['format'] ?? 'hls'));

        // HLS with a known duration spanning multiple chunks: use chunk scheduler.
        if ($format === 'hls' && $duration > 0) {
            $chunkDur = (int) ($chunkSettings['chunk_duration'] ?? 60);
            $chunks = TranscodeChunkScheduler::buildChunks($duration, $segDur, $chunkDur);
            if (count($chunks) > 1) {
                $stats = runHlsChunkSchedule(
                    $base,
                    $ffmpeg,
                    $jobId,
                    $token,
                    $profile,
                    $profileName,
                    $source,
                    $tmpDir,
                    $segDur,
                    $chunks,
                    $chunkSettings,
                    $dataDir,
                    $uploadSeg,
                    $uploaded,
                    $bytesOut
                );
                $elapsed = microtime(true) - $started;
                httpJson('POST', $base . '/api/transcode/worker/job/finish', [
                    'job_id' => $jobId, 'status' => 'finished', 'stats' => [
                        'elapsed' => $elapsed,
                        'fps' => $elapsed > 0 ? (int) $stats['segments'] / $elapsed : 0,
                        'speed' => $duration > 0 && $elapsed > 0 ? $duration / $elapsed : 0,
                        'bytes_out' => (int) $stats['bytes_out'],
                        'chunks' => count($chunks),
                    ],
                ], ['Authorization' => 'Bearer ' . $token]);
                return;
            }
        }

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
        if ($format === 'mp4') {
            $cmd[] = '-movflags';
            $cmd[] = '+faststart';
            $cmd[] = '-f';
            $cmd[] = 'mp4';
            $cmd[] = $tmpDir . DIRECTORY_SEPARATOR . 'video.mp4';
            $code = runProcess($cmd, 6 * 3600, $stdout, $stderr);
            if ($code !== 0) {
                throw new \RuntimeException('ffmpeg failed: ' . substr(trim((string) $stderr), -1500));
            }
            $video = $tmpDir . DIRECTORY_SEPARATOR . 'video.mp4';
            if (!is_file($video) || filesize($video) === 0) {
                throw new \RuntimeException('ffmpeg produced no mp4 output');
            }
            $data = (string) file_get_contents($video);
            $url = $base . '/api/transcode/worker/file?job=' . rawurlencode($jobId) . '&profile=' . rawurlencode($profileName) . '&name=video.mp4';
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_POSTFIELDS => $data, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 300, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/octet-stream']]);
            $res = curl_exec($ch);
            $st = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($st !== 204) {
                throw new \RuntimeException('mp4 upload failed: HTTP ' . $st . ' ' . (string) $res);
            }
            $elapsed = microtime(true) - $started;
            httpJson('POST', $base . '/api/transcode/worker/job/finish', [
                'job_id' => $jobId, 'status' => 'finished', 'stats' => [
                    'elapsed' => $elapsed, 'fps' => 0, 'speed' => $duration > 0 && $elapsed > 0 ? $duration / $elapsed : 0, 'bytes_out' => strlen($data),
                ],
            ], ['Authorization' => 'Bearer ' . $token]);
            return;
        }
        if ($format === 'dash') {
            $cmd[] = '-f';
            $cmd[] = 'dash';
            $cmd[] = '-seg_duration';
            $cmd[] = (string) $segDur;
            $cmd[] = '-use_template';
            $cmd[] = '0';
            $cmd[] = '-use_timeline';
            $cmd[] = '1';
            $cmd[] = '-init_seg_name';
            $cmd[] = 'init-stream$RepresentationID$.m4s';
            $cmd[] = '-media_seg_name';
            $cmd[] = 'chunk-stream$RepresentationID$-$Number%05d$.m4s';
            $cmd[] = $tmpDir . DIRECTORY_SEPARATOR . 'manifest.mpd';
            $code = runProcess($cmd, 6 * 3600, $stdout, $stderr);
            if ($code !== 0) {
                throw new \RuntimeException('ffmpeg failed: ' . substr(trim((string) $stderr), -1500));
            }
            $files = glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [];
            $uploadedCount = 0;
            foreach ($files as $f) {
                $name = basename($f);
                if ($name === 'manifest.mpd' || str_ends_with($name, '.m4s')) {
                    $data = (string) file_get_contents($f);
                    $bytesOut += strlen($data);
                    $url = $base . '/api/transcode/worker/file?job=' . rawurlencode($jobId) . '&profile=' . rawurlencode($profileName) . '&name=' . rawurlencode($name);
                    $ch = curl_init($url);
                    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_POSTFIELDS => $data, CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT => 300, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/octet-stream']]);
                    $res = curl_exec($ch);
                    $st = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    curl_close($ch);
                    if ($st !== 204) {
                        throw new \RuntimeException('dash upload failed: HTTP ' . $st . ' ' . (string) $res);
                    }
                    $uploadedCount++;
                }
            }
            if ($uploadedCount === 0) {
                throw new \RuntimeException('ffmpeg produced no dash files');
            }
            $elapsed = microtime(true) - $started;
            httpJson('POST', $base . '/api/transcode/worker/job/finish', [
                'job_id' => $jobId, 'status' => 'finished', 'stats' => [
                    'elapsed' => $elapsed, 'fps' => 0, 'speed' => $duration > 0 && $elapsed > 0 ? $duration / $elapsed : 0, 'bytes_out' => $bytesOut,
                ],
            ], ['Authorization' => 'Bearer ' . $token]);
            return;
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
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            throw new \RuntimeException('failed to start ffmpeg');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $segs = [];
        $sizes = [];
        $deadline = microtime(true) + 6 * 3600;
        $running = true;
        while (true) {
            $stderr .= (string) stream_get_contents($pipes[2]);
            (string) stream_get_contents($pipes[1]);
            $status = proc_get_status($proc);
            $running = $status['running'];
            $files = glob($tmpDir . DIRECTORY_SEPARATOR . 'seg-*.ts') ?: [];
            foreach ($files as $f) {
                if (!preg_match('/seg-(\d+)\.ts$/', $f, $m)) {
                    continue;
                }
                $seq = (int) $m[1];
                $segs[$seq] = $f;
                if (isset($uploaded[$seq])) {
                    continue;
                }
                $size = @filesize($f) ?: 0;
                $stable = isset($sizes[$seq]) && $sizes[$seq] === $size && $size > 0;
                if (!$running || $stable) {
                    $sizes[$seq] = $size;
                    if ($stable || !$running) {
                        $uploadSeg($seq, $f, false);
                    }
                } else {
                    $sizes[$seq] = $size;
                }
            }
            if (!$running) {
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                $stderr .= "\n[timeout]";
                break;
            }
            usleep(150000);
        }
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0 && trim($stderr) !== '') {
            throw new \RuntimeException('ffmpeg failed: ' . substr(trim($stderr), -1500));
        }
        ksort($segs);
        if ($segs === []) {
            throw new \RuntimeException('ffmpeg produced no segments');
        }
        $last = max(array_keys($segs));
        foreach ($segs as $seq => $path) {
            $isLast = (int) $seq === $last;
            $uploadSeg((int) $seq, $path, $isLast, $isLast);
        }
        if ($code !== 0) {
            // Non-zero exit without stderr: still fail if no segment could be produced.
            throw new \RuntimeException('ffmpeg failed with exit code ' . $code);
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
            'stats' => ['elapsed' => microtime(true) - $started, 'fps' => 0, 'speed' => 0, 'bytes_out' => $bytesOut],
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
            processJob((array) $job, $opts['url'], $opts['secret'], $ffmpeg, $ffprobe, $dataDir, $chunkSettings);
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
