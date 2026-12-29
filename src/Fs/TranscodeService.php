<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\App;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of internal/transcode + server/handles/transcode.go.
 *
 * The Go implementation keeps jobs/workers in memory and streams HLS segments
 * from a local cache. PHP requests are short-lived, so the same protocol state
 * is persisted in <data>/transcode/state.json (flock protected) and segments
 * are written under <data>/transcode/cache/<job>/<profile>/seg-N.ts.
 */
final class TranscodeService
{
    public const PROTOCOL_VERSION = 'v1';
    public const MAX_PENDING_JOBS = 200;
    public const MAX_ACTIVE_JOBS_PER_USER = 3;
    public const MAX_SEGMENT_BYTES = 104857600;

    private App $app;
    private string $baseDir;
    private string $stateFile;
    private string $lockFile;

    public function __construct(App $app)
    {
        $this->app = $app;
        $this->baseDir = $app->config->dataDir . DIRECTORY_SEPARATOR . 'transcode';
        $this->stateFile = $this->baseDir . DIRECTORY_SEPARATOR . 'state.json';
        $this->lockFile = $this->baseDir . DIRECTORY_SEPARATOR . 'state.lock';
        if (!is_dir($this->baseDir)) {
            @mkdir($this->baseDir, 0777, true);
        }
    }

    public function enabled(): bool
    {
        return $this->app->settings->getBool('transcode_enabled');
    }

    /** @param array<string,mixed> $probe */
    public function decide(string $fileName, int $fileSize, array $probe = []): array
    {
        if (!$this->enabled()) {
            return ['need' => false, 'reason' => 'transcode disabled'];
        }
        $minGB = $this->app->settings->getInt('transcode_min_size_gb', 5);
        if ($minGB > 0 && $fileSize > 0 && $fileSize < $minGB * 1024 * 1024 * 1024) {
            return ['need' => false, 'reason' => 'size below threshold'];
        }
        $exts = $this->csv($this->app->settings->get('transcode_source_extensions'));
        if ($exts !== []) {
            $ext = strtolower(ltrim((string) pathinfo($fileName, PATHINFO_EXTENSION), '.'));
            $ok = false;
            foreach ($exts as $e) {
                if (strcasecmp(ltrim($e, '.'), $ext) === 0) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                return ['need' => false, 'reason' => 'extension not in list'];
            }
        }
        $codecs = $this->csv($this->app->settings->get('transcode_source_codecs'));
        $videoCodec = (string) ($probe['video_codec'] ?? '');
        if ($videoCodec !== '' && $codecs !== []) {
            $ok = false;
            foreach ($codecs as $c) {
                if (strcasecmp($c, $videoCodec) === 0) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                return ['need' => false, 'reason' => 'codec not in list'];
            }
        }
        $minBr = $this->app->settings->getInt('transcode_min_bitrate_mbps', 0);
        $br = (int) ($probe['video_bitrate'] ?? 0);
        if ($minBr > 0 && $br > 0 && $br < $minBr * 1000000) {
            return ['need' => false, 'reason' => 'bitrate below threshold'];
        }
        return ['need' => true, 'reason' => 'ok'];
    }

    /** @return array<string,mixed> */
    public function buildProfile(): array
    {
        $res = $this->app->settings->get('transcode_output_resolution', '1920x1080');
        $scale = '';
        $name = 'default';
        switch ($res) {
            case 'source': $name = 'source'; break;
            case '3840x2160': $scale = '3840:-2'; $name = '2160p'; break;
            case '2560x1440': $scale = '2560:-2'; $name = '1440p'; break;
            case '1920x1080': $scale = '1920:-2'; $name = '1080p'; break;
            case '1280x720': $scale = '1280:-2'; $name = '720p'; break;
            case '854x480': $scale = '854:-2'; $name = '480p'; break;
        }
        return [
            'name' => $name,
            'video_codec' => $this->app->settings->get('transcode_output_codec', 'h264'),
            'video_bitrate' => $this->app->settings->get('transcode_output_bitrate', '4000k'),
            'scale' => $scale,
            'audio_codec' => $this->app->settings->get('transcode_output_audio_codec', 'aac'),
            'audio_bitrate' => $this->app->settings->get('transcode_output_audio_bitrate', '160k'),
            'hwaccel' => $this->app->settings->get('transcode_hwaccel', 'none'),
        ];
    }

    /** @return array<string,mixed> */
    public function buildOutputSpec(): array
    {
        return [
            'format' => $this->app->settings->get('transcode_output_format', 'hls'),
            'segment_duration' => max(1, $this->app->settings->getInt('transcode_segment_duration', 6)),
        ];
    }

    /** @param array<int,string> $arr */
    private function containsFold(array $arr, string $v): bool
    {
        foreach ($arr as $a) {
            if (strcasecmp($a, $v) === 0) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int,string> */
    private function csv(string $s): array
    {
        $out = [];
        foreach (explode(',', $s) as $p) {
            $p = trim($p);
            if ($p !== '') {
                $out[] = $p;
            }
        }
        return $out;
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private static function nowIso(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    /** @return array<string,mixed> */
    private function emptyState(): array
    {
        return ['jobs' => [], 'workers' => [], 'pending_cancels' => []];
    }

    /** @return array<string,mixed> */
    private function loadState(): array
    {
        if (!is_file($this->stateFile)) {
            return $this->emptyState();
        }
        $raw = @file_get_contents($this->stateFile);
        $d = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($d)) {
            return $this->emptyState();
        }
        return [
            'jobs' => is_array($d['jobs'] ?? null) ? $d['jobs'] : [],
            'workers' => is_array($d['workers'] ?? null) ? $d['workers'] : [],
            'pending_cancels' => is_array($d['pending_cancels'] ?? null) ? $d['pending_cancels'] : [],
        ];
    }

    /** @param array<string,mixed> $state */
    private function saveState(array $state): void
    {
        $tmp = $this->stateFile . '.tmp';
        @file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @rename($tmp, $this->stateFile);
    }

    /**
     * @template T
     * @param callable(array<string,mixed>&):T $fn
     * @return T
     */
    private function mutate(callable $fn)
    {
        $fh = @fopen($this->lockFile, 'c+');
        if ($fh === false) {
            throw new \RuntimeException('failed to open transcode state lock');
        }
        try {
            flock($fh, LOCK_EX);
            $state = $this->loadState();
            $result = $fn($state);
            $this->saveState($state);
            return $result;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /** @return T */
    private function read(callable $fn)
    {
        $fh = @fopen($this->lockFile, 'c+');
        if ($fh === false) {
            throw new \RuntimeException('failed to open transcode state lock');
        }
        try {
            flock($fh, LOCK_SH);
            return $fn($this->loadState());
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private static function isActive(array $j): bool
    {
        return in_array((string) ($j['status'] ?? ''), ['pending', 'running', 'ready'], true);
    }

    /** @param array<string,mixed> $state */
    private function findReusableLocked(array $state, string $owner, string $path): ?array
    {
        foreach ($state['jobs'] as $j) {
            if ((string) ($j['owner_id'] ?? '') === $owner && (string) ($j['path'] ?? '') === $path && self::isActive($j)) {
                return $j;
            }
        }
        return null;
    }

    /** @return array{ok:bool,error?:string,code?:int,job?:array<string,mixed>} */
    public function submit(array $user, string $path, Obj $obj, string $sourceUrl, string $owner, array $probe = []): array
    {
        $this->maintenance();
        $profile = $this->buildProfile();
        $output = $this->buildOutputSpec();
        $timeoutMin = max(1, $this->app->settings->getInt('transcode_job_timeout_min', 120));
        $id = 'job_' . self::uuid();
        $probe = array_merge([
            'duration' => 0.0, 'size' => $obj->size, 'video_codec' => '', 'video_bitrate' => 0,
            'width' => 0, 'height' => 0, 'audio_codec' => '', 'audio_bitrate' => 0,
        ], $probe);
        if ((int) ($probe['size'] ?? 0) <= 0) {
            $probe['size'] = $obj->size;
        }
        $job = [
            'id' => $id,
            'path' => $path,
            'source_url' => $sourceUrl,
            'probe' => $probe,
            'profiles' => [$profile],
            'output' => $output,
            'callback_token' => 'tk_' . self::uuid(),
            'play_token' => 'pt_' . self::uuid(),
            'deadline' => time() + $timeoutMin * 60,
            'owner_id' => $owner,
            'status' => 'pending',
            'worker_id' => '',
            'created_at' => self::nowIso(),
            'started_at' => '',
            'finished_at' => '',
            'last_access_at' => self::nowIso(),
            'error' => '',
            'stats' => null,
            'segments' => [],
            'final' => [],
        ];
        return $this->mutate(function (array &$state) use ($job, $owner, $path): array {
            $exist = $this->findReusableLocked($state, $owner, $path);
            if ($exist !== null) {
                return ['ok' => true, 'job' => $exist];
            }
            $pending = 0;
            $active = 0;
            foreach ($state['jobs'] as $j) {
                if (($j['status'] ?? '') === 'pending') {
                    $pending++;
                }
                if (self::isActive($j) && (string) ($j['owner_id'] ?? '') === $owner) {
                    $active++;
                }
            }
            if ($pending >= self::MAX_PENDING_JOBS) {
                return ['ok' => false, 'error' => 'transcode queue is full, try again later', 'code' => 429];
            }
            if ($active >= self::MAX_ACTIVE_JOBS_PER_USER) {
                return ['ok' => false, 'error' => 'too many active transcode jobs for this user', 'code' => 429];
            }
            $state['jobs'][$job['id']] = $job;
            return ['ok' => true, 'job' => $job];
        });
    }

    /** @return array<string,mixed>|null */
    public function job(string $id): ?array
    {
        $j = $this->read(fn (array $s) => $s['jobs'][$id] ?? null);
        return is_array($j) ? $j : null;
    }

    /** @param array<string,mixed> $job */
    public function publicJob(array $job): array
    {
        return [
            'id' => $job['id'], 'path' => $job['path'], 'source_url' => $job['source_url'],
            'probe' => $job['probe'], 'profiles' => $job['profiles'], 'output' => $job['output'],
            'callback_token' => $job['callback_token'], 'deadline' => $job['deadline'],
            'status' => $job['status'], 'worker_id' => $job['worker_id'],
            'created_at' => $job['created_at'], 'started_at' => $job['started_at'],
            'finished_at' => $job['finished_at'], 'last_access_at' => $job['last_access_at'],
            'error' => $job['error'] ?? '',
        ];
    }

    /** @return array<int,array<string,mixed>> */
    /**
     * Cancel idle active jobs and purge finished jobs/cache older than 2 hours.
     * Mirrors Manager.maintenance/sweepIdleJobs in a request-triggered form.
     */
    public function maintenance(): void
    {
        $idle = $this->app->settings->getInt('transcode_idle_timeout_sec', 90);
        $now = time();
        $purged = [];
        $this->mutate(function (array &$state) use ($idle, $now, &$purged): void {
            foreach ($state['jobs'] as $id => &$j) {
                $status = (string) ($j['status'] ?? '');
                if (self::isActive($j)) {
                    $last = strtotime((string) ($j['last_access_at'] ?? '')) ?: $now;
                    if ($idle > 0 && $now - $last > $idle) {
                        $j['status'] = 'cancelled';
                        $j['finished_at'] = self::nowIso();
                        $wid = (string) ($j['worker_id'] ?? '');
                        if ($wid !== '') {
                            $state['pending_cancels'][$wid][] = (string) $id;
                        }
                    }
                } elseif (!empty($j['finished_at'])) {
                    $fin = strtotime((string) $j['finished_at']) ?: $now;
                    if ($now - $fin > 7200) {
                        $purged[] = (string) $id;
                    }
                }
            }
            unset($j);
            foreach ($purged as $id) {
                unset($state['jobs'][$id]);
            }
        });
        foreach ($purged as $id) {
            $this->removeCacheDir($id);
        }
    }

    private function removeCacheDir(string $jobId): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $jobId)) {
            return;
        }
        $dir = $this->baseDir . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . $jobId;
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    /** Probe a source with ffprobe; returns [] on failure (same fallback as upstream). */
    public function probeSource(string $source): array
    {
        if (!self::validSourceInput($source)) {
            return [];
        }
        $ffprobe = $this->app->settings->get('transcode_ffprobe_path', 'ffprobe') ?: 'ffprobe';
        $cmd = [$ffprobe, '-v', 'error', '-protocol_whitelist', str_starts_with(strtolower(trim($source)), 'http') ? 'http,https,tcp,tls' : 'file',
            '-show_entries', 'format=duration,size,bit_rate:stream=codec_type,codec_name,bit_rate,width,height', '-of', 'json', $source];
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            return [];
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $deadline = microtime(true) + 30;
        do {
            $out .= (string) stream_get_contents($pipes[1]);
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) > $deadline) {
                @proc_terminate($proc, 9);
                break;
            }
            usleep(100000);
        } while (true);
        $out .= (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            return [];
        }
        $json = json_decode(trim($out), true);
        if (!is_array($json)) {
            return [];
        }
        $probe = [];
        $fmt = is_array($json['format'] ?? null) ? $json['format'] : [];
        if (isset($fmt['duration']) && is_numeric($fmt['duration'])) {
            $probe['duration'] = (float) $fmt['duration'];
        }
        if (isset($fmt['size']) && is_numeric($fmt['size'])) {
            $probe['size'] = (int) $fmt['size'];
        }
        foreach ((array) ($json['streams'] ?? []) as $st) {
            if (!is_array($st)) {
                continue;
            }
            $type = (string) ($st['codec_type'] ?? '');
            if ($type === 'video' && empty($probe['video_codec'])) {
                $probe['video_codec'] = (string) ($st['codec_name'] ?? '');
                $probe['video_bitrate'] = (int) ($st['bit_rate'] ?? 0);
                $probe['width'] = (int) ($st['width'] ?? 0);
                $probe['height'] = (int) ($st['height'] ?? 0);
            } elseif ($type === 'audio' && empty($probe['audio_codec'])) {
                $probe['audio_codec'] = (string) ($st['codec_name'] ?? '');
                $probe['audio_bitrate'] = (int) ($st['bit_rate'] ?? 0);
            }
        }
        return $probe;
    }

    public function listJobs(): array
    {
        return $this->read(function (array $s): array {
            $out = [];
            foreach ($s['jobs'] as $j) {
                $out[] = $this->publicJob($j) + ['stats' => $j['stats'] ?? null];
            }
            return $out;
        });
    }

    public function verifyWorkerSecret(string $token): bool
    {
        $expected = $this->app->settings->get('transcode_worker_secret', '');
        return $expected !== '' && $token !== '' && hash_equals($expected, $token);
    }

    /** @param array<string,mixed> $req */
    public function registerWorker(array $req): array
    {
        $id = 'wk_' . self::uuid();
        $capacity = max(1, (int) ($req['capacity'] ?? 1));
        $w = [
            'id' => $id,
            'name' => (string) ($req['name'] ?? ''),
            'version' => (string) ($req['version'] ?? ''),
            'capacity' => $capacity,
            'hwaccel' => array_values((array) ($req['hwaccel'] ?? [])),
            'codecs_decode' => array_values((array) ($req['codecs_decode'] ?? [])),
            'codecs_encode' => array_values((array) ($req['codecs_encode'] ?? [])),
            'max_resolution' => (string) ($req['max_resolution'] ?? ''),
            'tags' => array_values((array) ($req['tags'] ?? [])),
            'endpoint' => (string) ($req['endpoint'] ?? ''),
            'load' => 0.0,
            'running' => [],
            'free_slots' => $capacity,
            'last_seen' => self::nowIso(),
            'registered_at' => self::nowIso(),
            'local' => false,
        ];
        $this->mutate(function (array &$state) use ($w): void {
            $state['workers'][$w['id']] = $w;
        });
        return [
            'worker_id' => $id,
            'heartbeat_interval' => 10,
            'claim_strategy' => 'pull',
            'protocol_version' => self::PROTOCOL_VERSION,
        ];
    }

    /** @param array<string,mixed> $req */
    public function heartbeatWorker(array $req): array
    {
        $id = (string) ($req['worker_id'] ?? '');
        return $this->mutate(function (array &$state) use ($req, $id): array {
            if (!isset($state['workers'][$id])) {
                return ['ok' => false, 'kick' => true];
            }
            $state['workers'][$id]['last_seen'] = self::nowIso();
            $state['workers'][$id]['load'] = (float) ($req['load'] ?? 0);
            $state['workers'][$id]['running'] = array_values((array) ($req['running'] ?? []));
            $state['workers'][$id]['free_slots'] = (int) ($req['free_slots'] ?? 0);
            $cancel = $state['pending_cancels'][$id] ?? [];
            unset($state['pending_cancels'][$id]);
            $out = ['ok' => true];
            if (is_array($cancel) && $cancel !== []) {
                $out['cancel'] = array_values($cancel);
            }
            return $out;
        });
    }

    /** @return array<int,array<string,mixed>> */
    public function listWorkers(): array
    {
        return $this->read(fn (array $s): array => array_values($s['workers']));
    }

    /** @return array<int,array<string,mixed>> */
    public function claim(string $workerId, int $slots, int $wait): array
    {
        $this->maintenance();
        $deadline = microtime(true) + max(0, min(30, $wait));
        do {
            $taken = $this->mutate(function (array &$state) use ($workerId, $slots): array {
                $w = $state['workers'][$workerId] ?? null;
                if (!is_array($w) || $slots <= 0) {
                    return [];
                }
                $slots = min($slots, max(0, (int) ($w['free_slots'] ?? 0)));
                if ($slots <= 0) {
                    return [];
                }
                $pending = [];
                foreach ($state['jobs'] as $j) {
                    if (($j['status'] ?? '') === 'pending') {
                        $pending[] = $j;
                    }
                }
                usort($pending, function (array $a, array $b) use ($w): int {
                    return $this->scoreJobForWorker($b, $w) <=> $this->scoreJobForWorker($a, $w);
                });
                $out = [];
                foreach ($pending as $j) {
                    if (count($out) >= $slots) {
                        break;
                    }
                    if (!$this->workerCanRun($w, $j)) {
                        continue;
                    }
                    $state['jobs'][$j['id']]['status'] = 'running';
                    $state['jobs'][$j['id']]['worker_id'] = $workerId;
                    $state['jobs'][$j['id']]['started_at'] = self::nowIso();
                    $out[] = $this->publicJob($state['jobs'][$j['id']]);
                }
                if ($out !== []) {
                    $state['workers'][$workerId]['free_slots'] = max(0, (int) $w['free_slots'] - count($out));
                }
                return $out;
            });
            if ($taken !== [] || microtime(true) >= $deadline) {
                return $taken;
            }
            usleep(200000);
        } while (true);
    }

    private function scoreJobForWorker(array $j, array $w): float
    {
        $score = 1.0;
        $req = strtolower((string) ($j['profiles'][0]['hwaccel'] ?? ''));
        if ($req !== '' && $req !== 'none' && $req !== 'auto') {
            if ($this->containsFold(array_map('strval', (array) ($w['hwaccel'] ?? [])), $req)) {
                $score += 50;
            }
        }
        $score += ((int) ($w['free_slots'] ?? 0)) * 2;
        $score += (1 - (float) ($w['load'] ?? 0)) * 10;
        return $score;
    }

    private function workerCanRun(array $w, array $j): bool
    {
        if ((int) ($w['free_slots'] ?? 0) <= 0) {
            return false;
        }
        $codec = (string) ($j['probe']['video_codec'] ?? '');
        $decode = array_map('strval', (array) ($w['codecs_decode'] ?? []));
        if ($codec !== '' && $decode !== [] && !$this->containsFold($decode, $codec)) {
            return false;
        }
        return true;
    }

    /** @return array{ok:bool,code:int,error?:string} */
    public function putSegment(string $jobId, string $token, string $profile, int $seq, float $duration, string $body, bool $final): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $profile)) {
            return ['ok' => false, 'code' => 400, 'error' => 'invalid profile'];
        }
        if ($seq < 0 || $seq > 1000000) {
            return ['ok' => false, 'code' => 400, 'error' => 'invalid segment'];
        }
        if (strlen($body) > self::MAX_SEGMENT_BYTES) {
            return ['ok' => false, 'code' => 413, 'error' => 'segment too large'];
        }
        return $this->mutate(function (array &$state) use ($jobId, $token, $profile, $seq, $duration, $body, $final): array {
            $job = $state['jobs'][$jobId] ?? null;
            if (!is_array($job)) {
                return ['ok' => false, 'code' => 404, 'error' => 'job not found'];
            }
            if (!hash_equals((string) $job['callback_token'], $token)) {
                return ['ok' => false, 'code' => 401, 'error' => 'unauthorized'];
            }
            $hasProfile = false;
            foreach ((array) $job['profiles'] as $p) {
                if (($p['name'] ?? '') === $profile) {
                    $hasProfile = true;
                    break;
                }
            }
            if (!$hasProfile) {
                return ['ok' => false, 'code' => 400, 'error' => 'profile not declared for this job'];
            }
            $dir = $this->baseDir . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . $jobId . DIRECTORY_SEPARATOR . $profile;
            if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
                return ['ok' => false, 'code' => 500, 'error' => 'failed to create segment directory'];
            }
            $path = $dir . DIRECTORY_SEPARATOR . 'seg-' . $seq . '.ts';
            $tmp = $path . '.tmp';
            if (@file_put_contents($tmp, $body) === false || !@rename($tmp, $path)) {
                @unlink($tmp);
                return ['ok' => false, 'code' => 500, 'error' => 'failed to write segment'];
            }
            $state['jobs'][$jobId]['segments'][$profile][(string) $seq] = ['duration' => $duration, 'size' => strlen($body)];
            if ($final) {
                $state['jobs'][$jobId]['final'][$profile] = true;
            }
            if ($seq === 0 && in_array($state['jobs'][$jobId]['status'], ['pending', 'running'], true)) {
                $state['jobs'][$jobId]['status'] = 'ready';
            }
            $state['jobs'][$jobId]['last_access_at'] = self::nowIso();
            return ['ok' => true, 'code' => 204];
        });
    }

    /**
     * Store arbitrary worker output files (video.mp4 for MP4 output, manifest.mpd and
     * init/chunk .m4s files for DASH output).
     *
     * @return array{ok:bool,code:int,error?:string}
     */
    public function putJobFile(string $jobId, string $token, string $profile, string $name, string $body): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $profile)) {
            return ['ok' => false, 'code' => 400, 'error' => 'invalid profile'];
        }
        if (!preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $name) || str_contains($name, '..')) {
            return ['ok' => false, 'code' => 400, 'error' => 'invalid file name'];
        }
        if (strlen($body) > self::MAX_SEGMENT_BYTES) {
            return ['ok' => false, 'code' => 413, 'error' => 'file too large'];
        }
        return $this->mutate(function (array &$state) use ($jobId, $token, $profile, $name, $body): array {
            $job = $state['jobs'][$jobId] ?? null;
            if (!is_array($job)) {
                return ['ok' => false, 'code' => 404, 'error' => 'job not found'];
            }
            if (!hash_equals((string) $job['callback_token'], $token)) {
                return ['ok' => false, 'code' => 401, 'error' => 'unauthorized'];
            }
            $hasProfile = false;
            foreach ((array) $job['profiles'] as $p) {
                if (($p['name'] ?? '') === $profile) {
                    $hasProfile = true;
                    break;
                }
            }
            if (!$hasProfile) {
                return ['ok' => false, 'code' => 400, 'error' => 'profile not declared for this job'];
            }
            $dir = $this->baseDir . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . $jobId . DIRECTORY_SEPARATOR . $profile;
            if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
                return ['ok' => false, 'code' => 500, 'error' => 'failed to create output directory'];
            }
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            $tmp = $path . '.tmp';
            if (@file_put_contents($tmp, $body) === false || !@rename($tmp, $path)) {
                @unlink($tmp);
                return ['ok' => false, 'code' => 500, 'error' => 'failed to write output file'];
            }
            $state['jobs'][$jobId]['files'][$profile][$name] = strlen($body);
            if (($name === 'video.mp4' || $name === 'manifest.mpd') && in_array($state['jobs'][$jobId]['status'], ['pending', 'running'], true)) {
                $state['jobs'][$jobId]['status'] = 'ready';
            }
            $state['jobs'][$jobId]['last_access_at'] = self::nowIso();
            return ['ok' => true, 'code' => 204];
        });
    }

    public function jobFilePath(array $job, string $profile, string $name): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $profile) || !preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $name) || str_contains($name, '..')) {
            return null;
        }
        $path = $this->baseDir . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . $job['id'] . DIRECTORY_SEPARATOR . $profile . DIRECTORY_SEPARATOR . $name;
        return is_file($path) ? $path : null;
    }

    /** @param array<string,mixed> $req */
    public function finishJob(string $token, array $req): array
    {
        $jobId = (string) ($req['job_id'] ?? '');
        return $this->mutate(function (array &$state) use ($jobId, $token, $req): array {
            $job = $state['jobs'][$jobId] ?? null;
            if (!is_array($job)) {
                return ['ok' => false, 'code' => 404, 'error' => 'job not found'];
            }
            if (!hash_equals('Bearer ' . $job['callback_token'], $token)) {
                return ['ok' => false, 'code' => 401, 'error' => 'unauthorized'];
            }
            $status = (string) ($req['status'] ?? 'failed');
            if (!in_array($status, ['finished', 'failed', 'cancelled'], true)) {
                $status = 'failed';
            }
            $state['jobs'][$jobId]['status'] = $status;
            $state['jobs'][$jobId]['error'] = (string) ($req['error'] ?? '');
            $state['jobs'][$jobId]['stats'] = is_array($req['stats'] ?? null) ? $req['stats'] : null;
            $state['jobs'][$jobId]['finished_at'] = self::nowIso();
            return ['ok' => true, 'code' => 200];
        });
    }

    public function cancel(string $jobId): bool
    {
        return (bool) $this->mutate(function (array &$state) use ($jobId): bool {
            if (!isset($state['jobs'][$jobId])) {
                return false;
            }
            $job = &$state['jobs'][$jobId];
            if (self::isActive($job)) {
                $job['status'] = 'cancelled';
                $job['finished_at'] = self::nowIso();
            }
            $wid = (string) ($job['worker_id'] ?? '');
            if ($wid !== '') {
                $state['pending_cancels'][$wid][] = $jobId;
            }
            return true;
        });
    }

    /** Validate play token and return job, reactivating if needed. */
    public function forPlayback(string $jobId, string $token): ?array
    {
        $job = $this->job($jobId);
        if ($job === null || !hash_equals((string) $job['play_token'], $token)) {
            return null;
        }
        if (!self::isActive($job)) {
            $this->mutate(function (array &$state) use ($jobId): void {
                $j = $state['jobs'][$jobId] ?? null;
                if (!is_array($j) || self::isActive($j)) {
                    return;
                }
                $pending = 0;
                $active = 0;
                foreach ($state['jobs'] as $x) {
                    if (($x['status'] ?? '') === 'pending') {
                        $pending++;
                    }
                    if (self::isActive($x) && ($x['owner_id'] ?? '') === ($j['owner_id'] ?? '')) {
                        $active++;
                    }
                }
                if ($pending >= self::MAX_PENDING_JOBS || $active >= self::MAX_ACTIVE_JOBS_PER_USER) {
                    return;
                }
                $state['jobs'][$jobId]['status'] = 'pending';
                $state['jobs'][$jobId]['worker_id'] = '';
                $state['jobs'][$jobId]['error'] = '';
                $state['jobs'][$jobId]['finished_at'] = '';
                $state['jobs'][$jobId]['last_access_at'] = self::nowIso();
            });
            $job = $this->job($jobId);
        }
        $this->mutate(function (array &$state) use ($jobId): void {
            if (isset($state['jobs'][$jobId])) {
                $state['jobs'][$jobId]['last_access_at'] = self::nowIso();
            }
        });
        return $job;
    }

    public function masterPlaylist(array $job, string $baseUrl): string
    {
        $out = "#EXTM3U\n#EXT-X-VERSION:3\n";
        foreach ((array) $job['profiles'] as $p) {
            $bw = $this->parseBitrate((string) ($p['video_bitrate'] ?? '')) + $this->parseBitrate((string) ($p['audio_bitrate'] ?? ''));
            $codec = strtolower((string) ($p['video_codec'] ?? 'h264'));
            $video = 'avc1.4D4028';
            if ($codec === 'hevc' || $codec === 'h265') {
                $video = 'hvc1.1.6.L120.90';
            } elseif ($codec === 'av1') {
                $video = 'av01.0.05M.08';
            }
            $name = (string) ($p['name'] ?? 'default');
            $out .= '#EXT-X-STREAM-INF:BANDWIDTH=' . ($bw ?: 1000000) . ',CODECS="' . $video . ',mp4a.40.2"' . "\n";
            $out .= rtrim($baseUrl, '/') . '/' . $name . "/playlist.m3u8\n";
        }
        return $out;
    }

    private function parseBitrate(string $s): int
    {
        $s = strtolower(trim($s));
        if ($s === '') {
            return 0;
        }
        $mult = 1;
        if (str_ends_with($s, 'k')) {
            $mult = 1000;
            $s = substr($s, 0, -1);
        } elseif (str_ends_with($s, 'm')) {
            $mult = 1000000;
            $s = substr($s, 0, -1);
        }
        return (int) ((float) $s * $mult);
    }

    public function segmentPlaylist(array $job, string $profile, string $baseUrl): string
    {
        $segDur = max(1, (int) ($job['output']['segment_duration'] ?? 6));
        $totalDuration = (float) ($job['probe']['duration'] ?? 0);
        $segments = (array) ($job['segments'][$profile] ?? []);
        $final = !empty($job['final'][$profile]) || in_array((string) $job['status'], ['finished', 'failed'], true);
        $out = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:" . $segDur . "\n#EXT-X-MEDIA-SEQUENCE:0\n";
        $baseUrl = rtrim($baseUrl, '/') . '/';
        if ($totalDuration > 0) {
            $out .= "#EXT-X-PLAYLIST-TYPE:VOD\n";
            $totalSegs = (int) floor($totalDuration / $segDur);
            $lastDur = $totalDuration - $totalSegs * $segDur;
            if ($lastDur > 0.01) {
                $totalSegs++;
            }
            for ($i = 0; $i < $totalSegs; $i++) {
                $dur = $segDur;
                if ($i === $totalSegs - 1 && $lastDur > 0.01) {
                    $dur = $lastDur;
                }
                if (isset($segments[(string) $i]['duration']) && (float) $segments[(string) $i]['duration'] > 0) {
                    $dur = (float) $segments[(string) $i]['duration'];
                }
                $out .= sprintf("#EXTINF:%.3f,\n", $dur) . $baseUrl . 'seg-' . $i . ".ts\n";
            }
            $out .= "#EXT-X-ENDLIST\n";
            return $out;
        }
        $seqs = array_map('intval', array_keys($segments));
        sort($seqs);
        $out .= ($final ? '#EXT-X-PLAYLIST-TYPE:VOD' : '#EXT-X-PLAYLIST-TYPE:EVENT') . "\n";
        foreach ($seqs as $seq) {
            $dur = (float) ($segments[(string) $seq]['duration'] ?? $segDur);
            $out .= sprintf("#EXTINF:%.3f,\n", $dur) . $baseUrl . 'seg-' . $seq . ".ts\n";
        }
        if ($final) {
            $out .= "#EXT-X-ENDLIST\n";
        }
        return $out;
    }

    public function segmentPath(array $job, string $profile, int $seq): ?string
    {
        $segments = (array) ($job['segments'][$profile] ?? []);
        if (!isset($segments[(string) $seq])) {
            return null;
        }
        $path = $this->baseDir . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . $job['id'] . DIRECTORY_SEPARATOR . $profile . DIRECTORY_SEPARATOR . 'seg-' . $seq . '.ts';
        return is_file($path) ? $path : null;
    }

    /** Path of the per-(job, profile) seek hint written when a missing HLS segment is requested. */
    public function seekHintPath(string $jobId, string $profile): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $jobId) || !preg_match('/^[A-Za-z0-9_-]{1,32}$/', $profile)) {
            return null;
        }
        return $this->baseDir . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . $jobId
            . DIRECTORY_SEPARATOR . $profile . DIRECTORY_SEPARATOR . 'request.json';
    }

    /**
     * Atomically record that a player is waiting for a missing segment.
     * The worker polls this file and prioritizes the chunk covering seq.
     *
     * @param array<string,mixed>|null $job
     */
    public function writeSeekHint(string $jobId, string $profile, int $seq, ?array $job = null): bool
    {
        $path = $this->seekHintPath($jobId, $profile);
        if ($path === null || $seq < 0) {
            return false;
        }
        $chunkIndex = -1;
        if (is_array($job)) {
            $duration = (float) ($job['probe']['duration'] ?? 0);
            $segDur = max(1, (int) ($job['output']['segment_duration'] ?? 6));
            $chunkDur = $this->app->settings->getInt('transcode_chunk_duration_sec', 60);
            if ($duration > 0) {
                $chunks = TranscodeChunkScheduler::buildChunks($duration, $segDur, $chunkDur);
                $chunkIndex = TranscodeChunkScheduler::findChunkBySeq($chunks, $seq);
            }
        }
        $hint = [
            'seq' => $seq,
            'chunk_index' => $chunkIndex,
            'at' => round(microtime(true), 6),
        ];
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            return false;
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        $json = json_encode($hint, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            @unlink($tmp);
            return false;
        }
        if (!@rename($tmp, $path)) {
            @unlink($path);
            if (!@rename($tmp, $path)) {
                @unlink($tmp);
                return false;
            }
        }
        return true;
    }

    /** @return array{seq:int,chunk_index:int,at:float}|null */
    public function readSeekHint(string $jobId, string $profile): ?array
    {
        $path = $this->seekHintPath($jobId, $profile);
        if ($path === null || !is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        $d = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($d)) {
            return null;
        }
        $seq = (int) ($d['seq'] ?? -1);
        if ($seq < 0) {
            return null;
        }
        $at = $d['at'] ?? 0;
        return [
            'seq' => $seq,
            'chunk_index' => (int) ($d['chunk_index'] ?? -1),
            'at' => is_numeric($at) ? (float) $at : (float) (strtotime((string) $at) ?: 0),
        ];
    }

    /**
     * Chunk metadata for an HLS job; shared with worker/tests for hint math.
     *
     * @return array<int,array{index:int,start_seq:int,end_seq:int,start_time:float,duration:float}>
     */
    public function buildChunkMetadata(array $job): array
    {
        $duration = (float) ($job['probe']['duration'] ?? 0);
        $segDur = max(1, (int) ($job['output']['segment_duration'] ?? 6));
        $chunkDur = $this->app->settings->getInt('transcode_chunk_duration_sec', 60);
        return TranscodeChunkScheduler::buildChunks($duration, $segDur, $chunkDur);
    }

    /**
     * Resolve a Local-driver virtual path to a real file path for ffmpeg.
     */
    public function resolveLocalFilePath(string $path): ?string
    {
        try {
            [$driver, $actual, $storage] = $this->app->fs->resolve($path);
            if (($storage['driver'] ?? '') !== 'Local') {
                return null;
            }
            $addition = json_decode((string) ($storage['addition'] ?? ''), true);
            $root = is_array($addition) ? (string) ($addition['root_folder_path'] ?? '') : '';
            if ($root === '') {
                return null;
            }
            $full = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $root), DIRECTORY_SEPARATOR)
                . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($actual, '/'));
            if (!is_file($full) || is_dir($full)) {
                return null;
            }
            return $full;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function validSourceInput(string $source): bool
    {
        $s = trim($source);
        if ($s === '' || str_starts_with($s, '-')) {
            return false;
        }
        $low = strtolower($s);
        if (str_starts_with($low, 'http://') || str_starts_with($low, 'https://')) {
            return true;
        }
        return str_starts_with($s, '/') || (bool) preg_match('#^[A-Za-z]:[\\\\/]#', $s);
    }

    /** Signed internal URL for non-local drivers. */
    public function sourceUrl(string $path, string $base): string
    {
        $sign = $this->app->sign->sign($path);
        return rtrim($base, '/') . '/d' . Path::encodePath($path) . '?sign=' . rawurlencode($sign);
    }
}
