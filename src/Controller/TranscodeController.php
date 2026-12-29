<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Fs\Policy;
use OpenList\Fs\TranscodeService;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\Path;

/**
 * Port of server/handles/transcode.go: player API (/api/transcode/play),
 * HLS delivery (/tc/...), remote worker protocol and admin management.
 */
final class TranscodeController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function svc(): TranscodeService
    {
        return new TranscodeService($this->app);
    }

    private function bearer(Request $request): string
    {
        $auth = trim($request->header('authorization'));
        if (stripos($auth, 'Bearer ') === 0) {
            return trim(substr($auth, 7));
        }
        return $auth;
    }

    /** POST /api/transcode/play (and /api/fs/transcode alias). */
    public function play(Request $request): Response
    {
        if (!$this->app->settings->getBool('media_enabled')) {
            return Response::error('media library is not enabled', 403);
        }
        $user = $this->app->user;
        if ($user === null || (Users::isGuest($user) && !empty($user['disabled']))) {
            return Response::error('Guest user is disabled, login please', 401);
        }
        $rawPath = $request->str('path');
        if ($rawPath === '') {
            return Response::error('path is required', 400);
        }
        try {
            $path = Path::joinBasePath((string) $user['base_path'], $rawPath);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 403);
        }
        $meta = $this->app->fs->nearestMeta($path);
        if (!Policy::canAccess($user, $meta, $path, (string) $request->param('password', ''))) {
            return Response::error('path is not accessible', 403);
        }
        try {
            $obj = $this->app->fs->rawGet($path);
        } catch (\Throwable $e) {
            return Response::error('failed get obj: ' . $e->getMessage(), 500);
        }
        if ($obj->isDir) {
            return Response::error('path is a directory', 400);
        }
        $svc = $this->svc();
        if (!$svc->enabled()) {
            return Response::json(['transcode' => false, 'reason' => 'disabled']);
        }
        $dec = $svc->decide($obj->name, $obj->size);
        if (!$dec['need']) {
            return Response::json(['transcode' => false, 'reason' => $dec['reason']]);
        }
        $base = rtrim($this->app->config->siteUrl(), '/');
        if (!preg_match('#^https?://#i', $base)) {
            $base = $this->app->apiUrl($request);
        }
        $local = $svc->resolveLocalFilePath($path);
        $source = $local ?? $svc->sourceUrl($path, $base);
        if (!TranscodeService::validSourceInput($source)) {
            return Response::error('unsupported transcode source', 400);
        }
        $owner = Users::isGuest($user) ? 'guest:' . $request->clientIp() : 'user:' . (int) $user['id'];
        $probe = $svc->probeSource($source);
        $res = $svc->submit($user, $path, $obj, $source, $owner, $probe);
        if (!$res['ok']) {
            return Response::error((string) ($res['error'] ?? 'transcode failed'), (int) ($res['code'] ?? 500));
        }
        $job = $res['job'];
        if (($job['status'] ?? '') === 'pending') {
            $this->spawnLocalWorker($base);
        }
        $profName = (string) ($job['profiles'][0]['name'] ?? 'default');
        $format = strtolower((string) ($job['output']['format'] ?? 'hls'));
        if ($format === 'mp4') {
            $master = $this->app->apiUrl($request) . '/tc/' . $job['id'] . '/' . $job['play_token'] . '/video.mp4';
        } elseif ($format === 'dash') {
            $master = $this->app->apiUrl($request) . '/tc/' . $job['id'] . '/' . $job['play_token'] . '/' . rawurlencode($profName) . '/manifest.mpd';
        } else {
            $master = $this->app->apiUrl($request) . '/tc/' . $job['id'] . '/' . $job['play_token'] . '/master.m3u8';
        }
        return Response::json([
            'transcode' => true,
            'job_id' => $job['id'],
            'master_url' => $master,
            'profile' => (string) ($job['profiles'][0]['name'] ?? ''),
        ]);
    }

    /** In local/hybrid run mode, start the bundled FFmpeg worker once (lock-protected in the CLI). */
    private function spawnLocalWorker(string $base): void
    {
        $mode = strtolower(trim($this->app->settings->get('transcode_run_mode', 'local')));
        if (!in_array($mode, ['local', 'hybrid'], true)) {
            return;
        }
        $script = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'transcode_worker.php';
        if (!is_file($script)) {
            return;
        }
        $args = [PHP_BINARY, $script, '--url=' . $base, '--data=' . $this->app->config->dataDir, '--once'];
        $quoted = implode(' ', array_map('escapeshellarg', $args));
        try {
            if (DIRECTORY_SEPARATOR === '\\') {
                $cmd = 'cmd /c start "" /B ' . $quoted;
                $p = @popen($cmd, 'r');
                if (is_resource($p)) {
                    @pclose($p);
                }
            } else {
                @exec('nohup ' . $quoted . ' > /dev/null 2>&1 &');
            }
        } catch (\Throwable) {
            // Playback still works through remote workers if the local spawn fails.
        }
    }

    /** GET /tc/:job/:token/master.m3u8 */
    public function tcMaster(Request $request, string $jobId, string $token): Response
    {
        $svc = $this->svc();
        $job = $svc->forPlayback($jobId, $token);
        if ($job === null) {
            return Response::raw('job not found', 'text/plain', 404);
        }
        if (empty($job['profiles'])) {
            return Response::raw('no profiles', 'text/plain', 500);
        }
        $base = $this->app->apiUrl($request) . '/tc/' . $jobId . '/' . $token;
        $body = $svc->masterPlaylist($job, $base);
        return Response::raw($body, 'application/vnd.apple.mpegurl')->withHeader('Cache-Control', 'public, max-age=3600');
    }

    /** GET /tc/:job/:token/:profile/playlist.m3u8 */
    public function tcPlaylist(Request $request, string $jobId, string $token, string $profile): Response
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $profile)) {
            return Response::raw('bad profile', 'text/plain', 400);
        }
        $svc = $this->svc();
        $job = $svc->forPlayback($jobId, $token);
        if ($job === null) {
            return Response::raw('job not found', 'text/plain', 404);
        }
        if (($job['status'] ?? '') === 'failed') {
            return Response::raw('transcode failed: ' . (string) ($job['error'] ?? ''), 'text/plain', 500);
        }
        $base = $this->app->apiUrl($request) . '/tc/' . $jobId . '/' . $token . '/' . $profile;
        $body = $svc->segmentPlaylist($job, $profile, $base);
        $finished = in_array((string) ($job['status'] ?? ''), ['finished'], true);
        $cache = ($finished || (float) ($job['probe']['duration'] ?? 0) > 0) ? 'public, max-age=3600' : 'public, max-age=2';
        return Response::raw($body, 'application/vnd.apple.mpegurl')->withHeader('Cache-Control', $cache);
    }

    /** GET /tc/:job/:token/video.mp4 (MP4 output mode) */
    public function tcVideo(Request $request, string $jobId, string $token): Response
    {
        $svc = $this->svc();
        $job = $svc->forPlayback($jobId, $token);
        if ($job === null) {
            return Response::raw('job not found', 'text/plain', 404);
        }
        $profile = (string) ($job['profiles'][0]['name'] ?? 'default');
        $path = $svc->jobFilePath($job, $profile, 'video.mp4');
        if ($path === null) {
            return Response::raw('video not ready', 'text/plain', 404);
        }
        $resp = Response::raw((string) file_get_contents($path), 'video/mp4');
        return $resp->withHeader('Cache-Control', 'public, max-age=3600');
    }

    /** GET /tc/:job/:token/:profile/manifest.mpd (DASH output mode) */
    public function tcDashManifest(Request $request, string $jobId, string $token, string $profile): Response
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $profile)) {
            return Response::raw('bad profile', 'text/plain', 400);
        }
        $svc = $this->svc();
        $job = $svc->forPlayback($jobId, $token);
        if ($job === null) {
            return Response::raw('job not found', 'text/plain', 404);
        }
        $path = $svc->jobFilePath($job, $profile, 'manifest.mpd');
        if ($path === null) {
            return Response::raw('manifest not available', 'text/plain', 404);
        }
        $resp = Response::raw((string) file_get_contents($path), 'application/dash+xml');
        return $resp->withHeader('Cache-Control', 'public, max-age=3600');
    }

    /** GET /tc/:job/:token/:profile/:file.m4s (DASH output files) */
    public function tcDashFile(Request $request, string $jobId, string $token, string $profile, string $file): Response
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $profile) || !preg_match('/^[A-Za-z0-9_-]+\.m4s$/', $file)) {
            return Response::raw('bad path', 'text/plain', 400);
        }
        $svc = $this->svc();
        $job = $svc->forPlayback($jobId, $token);
        if ($job === null) {
            return Response::raw('job not found', 'text/plain', 404);
        }
        $path = $svc->jobFilePath($job, $profile, $file);
        if ($path === null) {
            return Response::raw('file not available', 'text/plain', 404);
        }
        $resp = Response::raw((string) file_get_contents($path), 'video/iso.segment');
        return $resp->withHeader('Cache-Control', 'public, max-age=86400, immutable');
    }

    /** GET /tc/:job/:token/:profile/seg-N.ts */
    public function tcSegment(Request $request, string $jobId, string $token, string $profile, string $segment): Response
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $profile)) {
            return Response::raw('bad profile', 'text/plain', 400);
        }
        if (!preg_match('/^seg-(\d+)\.ts$/', $segment, $m)) {
            return Response::raw('bad segment name', 'text/plain', 400);
        }
        $svc = $this->svc();
        $job = $svc->forPlayback($jobId, $token);
        if ($job === null) {
            return Response::raw('job not found', 'text/plain', 404);
        }
        $path = $svc->segmentPath($job, $profile, (int) $m[1]);
        $profileFinal = !empty($job['final'][$profile]) || in_array((string) ($job['status'] ?? ''), ['finished', 'failed'], true);
        if ($path === null && !$profileFinal && in_array((string) ($job['status'] ?? ''), ['running', 'ready'], true)) {
            // Tell the chunk worker which chunk the player is waiting for, so a
            // random seek can start that chunk immediately instead of waiting
            // for linear transcoding to reach it.
            if (strtolower((string) ($job['output']['format'] ?? 'hls')) === 'hls') {
                $svc->writeSeekHint($jobId, $profile, (int) $m[1], $job);
            }
            // Upstream blocks up to 60s waiting for the worker to produce the segment.
            $deadline = microtime(true) + 30;
            while ($path === null && microtime(true) < $deadline) {
                usleep(200000);
                $fresh = $svc->job($jobId);
                if ($fresh === null || !hash_equals((string) ($fresh['play_token'] ?? ''), $token)) {
                    break;
                }
                $path = $svc->segmentPath($fresh, $profile, (int) $m[1]);
                if ($path === null && (!empty($fresh['final'][$profile]) || !in_array((string) ($fresh['status'] ?? ''), ['running', 'ready'], true))) {
                    break;
                }
            }
        }
        if ($path === null) {
            return Response::raw('segment not available', 'text/plain', 404);
        }
        $resp = Response::raw((string) file_get_contents($path), 'video/mp2t');
        return $resp->withHeader('Cache-Control', 'public, max-age=86400, immutable');
    }

    // ------------------------------------------------------------------
    // Remote worker protocol
    // ------------------------------------------------------------------

    /** POST /api/transcode/worker/register */
    public function workerRegister(Request $request): Response
    {
        if (!$this->svc()->enabled()) {
            return Response::error('transcode disabled', 403);
        }
        if (!$this->svc()->verifyWorkerSecret($this->bearer($request))) {
            return Response::error('unauthorized', 401);
        }
        $body = $request->isJson() ? $request->json() : $request->form();
        return Response::json($this->svc()->registerWorker(is_array($body) ? $body : []));
    }

    /** POST /api/transcode/worker/heartbeat */
    public function workerHeartbeat(Request $request): Response
    {
        $body = $request->isJson() ? $request->json() : $request->form();
        return Response::json($this->svc()->heartbeatWorker(is_array($body) ? $body : []));
    }

    /** POST /api/transcode/worker/claim */
    public function workerClaim(Request $request): Response
    {
        if (!$this->svc()->verifyWorkerSecret($this->bearer($request))) {
            return Response::error('unauthorized', 401);
        }
        $body = $request->isJson() ? $request->json() : $request->form();
        $workerId = (string) ($body['worker_id'] ?? '');
        $slots = max(0, (int) ($body['slots'] ?? 0));
        $wait = max(0, (int) ($body['wait'] ?? 0));
        return Response::json(['jobs' => $this->svc()->claim($workerId, $slots, $wait)]);
    }

    /** PUT /api/transcode/worker/segment?job=&profile=&seq=&duration=&final= */
    public function workerSegment(Request $request): Response
    {
        $jobId = $request->str('job');
        $profile = $request->str('profile');
        $seq = $request->int('seq', -1);
        $duration = (float) $request->str('duration', '0');
        $final = $request->bool('final', false);
        $auth = trim($request->header('authorization'));
        $token = stripos($auth, 'Bearer ') === 0 ? trim(substr($auth, 7)) : '';
        $res = $this->svc()->putSegment($jobId, $token, $profile, $seq, $duration, $request->rawBody(), $final);
        if (!$res['ok']) {
            return Response::error((string) ($res['error'] ?? 'segment upload failed'), (int) $res['code']);
        }
        return Response::raw('', 'text/plain', 204);
    }

    /** PUT /api/transcode/worker/file?job=&profile=&name= (MP4 / DASH artifacts) */
    public function workerFile(Request $request): Response
    {
        $jobId = $request->str('job');
        $profile = $request->str('profile');
        $name = $request->str('name');
        $auth = trim($request->header('authorization'));
        $token = stripos($auth, 'Bearer ') === 0 ? trim(substr($auth, 7)) : '';
        $res = $this->svc()->putJobFile($jobId, $token, $profile, $name, $request->rawBody());
        if (!$res['ok']) {
            return Response::error((string) ($res['error'] ?? 'file upload failed'), (int) $res['code']);
        }
        return Response::raw('', 'text/plain', 204);
    }

    /** POST /api/transcode/worker/job/finish */
    public function workerFinish(Request $request): Response
    {
        $body = $request->isJson() ? $request->json() : $request->form();
        $res = $this->svc()->finishJob(trim($request->header('authorization')), is_array($body) ? $body : []);
        if (!$res['ok']) {
            return Response::error((string) ($res['error'] ?? 'failed'), (int) $res['code']);
        }
        return Response::json(null);
    }

    // ------------------------------------------------------------------
    // Admin APIs
    // ------------------------------------------------------------------

    public function listWorkers(Request $request): Response
    {
        return Response::json($this->svc()->listWorkers());
    }

    public function listJobs(Request $request): Response
    {
        return Response::json($this->svc()->listJobs());
    }

    public function cancelJob(Request $request): Response
    {
        $id = $request->str('job_id');
        if ($id === '') {
            return Response::error('job_id is required', 400);
        }
        $this->svc()->cancel($id);
        return Response::json(null);
    }
}
