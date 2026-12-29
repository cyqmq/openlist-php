<?php

declare(strict_types=1);

/** Transcode HLS + remote worker protocol smoke test. */
$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-transcode-fixture';
$pass = 0;
$fail = 0;
function tck(bool $cond, string $label, mixed $debug = null): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $label\n"; }
    else { $fail++; echo "  FAIL  $label\n"; if ($debug !== null) echo '        ' . (is_string($debug) ? $debug : json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n"; }
}
function tr(string $m, string $u, mixed $j = null, array $h = []): array
{
    $ch = curl_init($u);
    $list = [];
    foreach ($h as $k => $v) { $list[] = is_int($k) ? (string) $v : "$k: $v"; }
    if ($j !== null) { $list[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $list, CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int { $line = trim($line); if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $mm)) $rh = ['@status' => $mm[1]]; elseif (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $rh[strtolower(trim($k))] = trim($v); } return strlen($line) + 2; }]);
    $rh = [];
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
$login = tr('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
tck($token !== '', 'admin login');
if ($token === '') exit(1);
trm($fixture);
mkdir($fixture, 0777, true);
file_put_contents($fixture . '/movie.mkv', str_repeat('M', 2048));
file_put_contents($fixture . '/movie2.mkv', str_repeat('N', 512));
file_put_contents($fixture . '/movie3.mkv', str_repeat('O', 512));
file_put_contents($fixture . '/movie4.mkv', str_repeat('P', 512));
file_put_contents($fixture . '/movie5.mkv', str_repeat('Q', 512));
file_put_contents($fixture . '/small.txt', 'not a video');
foreach (ta('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/tc') ta('POST', '/api/admin/storage/delete?id=' . $s['id']);
}
ta('POST', '/api/admin/storage/create', ['mount_path' => '/tc', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
ta('POST', '/api/admin/setting/save', [
    ['key' => 'media_enabled', 'value' => 'true'],
    ['key' => 'transcode_enabled', 'value' => 'false'],
]);
$r = ta('POST', '/api/transcode/play', ['path' => '/tc/movie.mkv']);
tck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['transcode'] ?? true) === false && ($r['json']['data']['reason'] ?? '') === 'disabled', 'disabled transcode returns transcode=false reason=disabled', $r['json'] ?? $r['body']);
ta('POST', '/api/admin/setting/save', [
    ['key' => 'transcode_enabled', 'value' => 'true'],
    ['key' => 'transcode_run_mode', 'value' => 'remote'],
    ['key' => 'transcode_min_size_gb', 'value' => '0'],
    ['key' => 'transcode_source_extensions', 'value' => 'mkv,mp4'],
    ['key' => 'transcode_output_resolution', 'value' => '1280x720'],
    ['key' => 'transcode_output_bitrate', 'value' => '2500k'],
    ['key' => 'transcode_output_audio_bitrate', 'value' => '128k'],
    ['key' => 'transcode_segment_duration', 'value' => '6'],
    ['key' => 'transcode_worker_secret', 'value' => 'worker-secret'],
]);
$r = ta('POST', '/api/transcode/play', ['path' => '/tc/small.txt']);
tck(($r['json']['data']['transcode'] ?? true) === false && ($r['json']['data']['reason'] ?? '') === 'extension not in list', 'extension filter rejects txt without queueing', $r['json'] ?? $r['body']);
$r = ta('POST', '/api/transcode/play', ['path' => '/tc/movie.mkv']);
$d = $r['json']['data'] ?? [];
$jobId = (string) ($d['job_id'] ?? '');
$masterUrl = (string) ($d['master_url'] ?? '');
tck(($r['json']['code'] ?? 0) === 200 && ($d['transcode'] ?? false) === true && str_starts_with($jobId, 'job_') && ($d['profile'] ?? '') === '720p' && str_contains($masterUrl, '/tc/' . $jobId . '/') && str_ends_with($masterUrl, '/master.m3u8'), 'play creates pending job and returns master_url', $d);
$r2 = ta('POST', '/api/transcode/play', ['path' => '/tc/movie.mkv']);
tck(($r2['json']['data']['job_id'] ?? '') === $jobId, 'second play request for same file reuses active job', $r2['json'] ?? $r2['body']);
$r = ta('POST', '/api/transcode/play', ['path' => '/tc']);
tck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'directory'), 'play rejects directory path', $r['json'] ?? $r['body']);
$r = tr('GET', $masterUrl);
tck($r['status'] === 200 && str_contains($r['body'], '#EXTM3U') && str_contains($r['body'], 'CODECS="avc1.4D4028,mp4a.40.2"') && str_contains($r['body'], '720p/playlist.m3u8') && str_contains((string) ($r['headers']['content-type'] ?? ''), 'mpegurl'), 'master playlist lists 720p variant with codecs', $r);
preg_match('#/tc/([^/]+)/([^/]+)/master\.m3u8$#', $masterUrl, $mm);
$playToken = (string) ($mm[2] ?? '');
$bad = tr('GET', $base . '/tc/' . $jobId . '/wrongtoken/master.m3u8');
tck($bad['status'] === 404 || $bad['status'] === 403, 'bad play token rejected', $bad['status']);

echo "== Worker protocol ==\n";
$r = tr('POST', $base . '/api/transcode/worker/register', ['name' => 'bad'], ['Authorization: Bearer wrong']);
tck(($r['json']['code'] ?? 0) === 401, 'worker register rejects wrong secret', $r['json'] ?? $r['body']);
$r = tr('POST', $base . '/api/transcode/worker/register', ['name' => 'test-worker', 'version' => '1.0', 'capacity' => 2, 'hwaccel' => ['nvenc'], 'codecs_decode' => ['hevc', 'h264'], 'codecs_encode' => ['h264'], 'max_resolution' => '1920x1080', 'tags' => ['test']], ['Authorization: Bearer worker-secret']);
$wd = $r['json']['data'] ?? [];
$workerId = (string) ($wd['worker_id'] ?? '');
tck(($r['json']['code'] ?? 0) === 200 && str_starts_with($workerId, 'wk_') && ($wd['heartbeat_interval'] ?? 0) === 10 && ($wd['claim_strategy'] ?? '') === 'pull' && ($wd['protocol_version'] ?? '') === 'v1', 'worker register returns id and protocol v1 contract', $wd);
$r = ta('GET', '/api/admin/transcode/workers');
$found = null;
foreach ($r['json']['data'] ?? [] as $w) { if (($w['id'] ?? '') === $workerId) $found = $w; }
tck($found !== null && ($found['name'] ?? '') === 'test-worker' && (int) ($found['free_slots'] ?? 0) === 2, 'admin workers lists registered worker', $found);
$r = tr('POST', $base . '/api/transcode/worker/claim', ['worker_id' => $workerId, 'slots' => 1, 'wait' => 0], ['Authorization: Bearer wrong']);
tck(($r['json']['code'] ?? 0) === 401, 'worker claim rejects wrong secret', $r['json'] ?? $r['body']);
$r = tr('POST', $base . '/api/transcode/worker/claim', ['worker_id' => $workerId, 'slots' => 1, 'wait' => 0], ['Authorization: Bearer worker-secret']);
$jobs = $r['json']['data']['jobs'] ?? [];
$job = $jobs[0] ?? [];
$cbToken = (string) ($job['callback_token'] ?? '');
tck(count($jobs) === 1 && ($job['id'] ?? '') === $jobId && $cbToken !== '' && str_contains((string) ($job['source_url'] ?? ''), 'movie.mkv') && !array_key_exists('play_token', $job) && !array_key_exists('owner_id', $job), 'claim returns job with callback_token but without private play_token/owner_id', $job);
$r = tr('POST', $base . '/api/transcode/worker/claim', ['worker_id' => $workerId, 'slots' => 1, 'wait' => 0], ['Authorization: Bearer worker-secret']);
tck(($r['json']['data']['jobs'] ?? ['x']) === [], 'claimed job is not handed out twice', $r['json'] ?? $r['body']);
$segBase = $base . '/api/transcode/worker/segment?job=' . rawurlencode($jobId) . '&profile=720p';
$r = tr('PUT', $segBase . '&seq=0&duration=6&final=false', null, ['Authorization: Bearer wrong', 'Content-Type: application/octet-stream']);
tck(($r['json']['code'] ?? 0) === 401, 'segment upload rejects wrong callback token', $r['json'] ?? $r['body']);
$ch = curl_init($segBase . '&seq=0&duration=6&final=false');
curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_POSTFIELDS => 'FAKETS0', CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $cbToken, 'Content-Type: application/octet-stream'], CURLOPT_RETURNTRANSFER => true]);
$body = curl_exec($ch);
$st0 = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
tck($st0 === 204, 'worker PUT segment seq-0 accepted (204)', $st0 . ' ' . $body);
$ch = curl_init($segBase . '&seq=1&duration=4&final=true');
curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_POSTFIELDS => 'FAKETS1', CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $cbToken, 'Content-Type: application/octet-stream'], CURLOPT_RETURNTRANSFER => true]);
curl_exec($ch);
$st1 = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
tck($st1 === 204, 'worker PUT final segment seq-1 accepted', $st1);
$r = ta('GET', '/api/admin/transcode/jobs');
$j = null;
foreach ($r['json']['data'] ?? [] as $x) { if (($x['id'] ?? '') === $jobId) $j = $x; }
tck($j !== null && ($j['status'] ?? '') === 'ready', 'job becomes ready after first segment', $j);

$playlistUrl = $base . '/tc/' . $jobId . '/' . $playToken . '/720p/playlist.m3u8';
$r = tr('GET', $playlistUrl);
tck($r['status'] === 200 && str_contains($r['body'], '#EXT-X-PLAYLIST-TYPE:VOD') && str_contains($r['body'], 'seg-0.ts') && str_contains($r['body'], 'seg-1.ts') && str_contains($r['body'], '#EXT-X-ENDLIST'), 'variant playlist serves final VOD segment list', $r['body']);
$r = tr('GET', $base . '/tc/' . $jobId . '/' . $playToken . '/720p/seg-0.ts');
tck($r['status'] === 200 && $r['body'] === 'FAKETS0' && str_contains((string) ($r['headers']['content-type'] ?? ''), 'video/mp2t') && str_contains((string) ($r['headers']['cache-control'] ?? ''), 'immutable'), 'segment endpoint serves uploaded bytes with video/mp2t cache headers', $r);
$r = tr('GET', $base . '/tc/' . $jobId . '/' . $playToken . '/720p/seg-9.ts');
tck($r['status'] === 404, 'missing segment returns 404', $r['status']);
$r = tr('POST', $base . '/api/transcode/worker/heartbeat', ['worker_id' => $workerId, 'load' => 0.5, 'running' => [$jobId], 'free_slots' => 1]);
tck(($r['json']['data']['ok'] ?? false) === true, 'worker heartbeat accepted', $r['json'] ?? $r['body']);
$r = tr('POST', $base . '/api/transcode/worker/job/finish', ['job_id' => $jobId, 'status' => 'finished', 'stats' => ['elapsed' => 1.2, 'fps' => 30, 'speed' => 1.0, 'bytes_out' => 14]], ['Authorization: Bearer wrong']);
tck(($r['json']['code'] ?? 0) === 401, 'job finish rejects wrong callback token', $r['json'] ?? $r['body']);
$r = tr('POST', $base . '/api/transcode/worker/job/finish', ['job_id' => $jobId, 'status' => 'finished', 'stats' => ['elapsed' => 1.2, 'fps' => 30, 'speed' => 1.0, 'bytes_out' => 14]], ['Authorization: Bearer ' . $cbToken]);
tck(($r['json']['code'] ?? 0) === 200, 'job finish accepted', $r['json'] ?? $r['body']);
$r = ta('GET', '/api/admin/transcode/jobs'); $j = null;
foreach ($r['json']['data'] ?? [] as $x) { if (($x['id'] ?? '') === $jobId) $j = $x; }
tck($j !== null && ($j['status'] ?? '') === 'finished' && (int) ($j['stats']['bytes_out'] ?? 0) === 14, 'admin jobs reports finished status and stats', $j);

echo "== Cancel / thresholds / cleanup ==\n";
$r = ta('POST', '/api/transcode/play', ['path' => '/tc/movie2.mkv']);
$job2 = (string) ($r['json']['data']['job_id'] ?? '');
$r = ta('POST', '/api/admin/transcode/cancel', ['job_id' => $job2]);
tck(($r['json']['code'] ?? 0) === 200, 'admin cancel accepted', $r['json'] ?? $r['body']);
$r = ta('GET', '/api/admin/transcode/jobs'); $j2 = null;
foreach ($r['json']['data'] ?? [] as $x) { if (($x['id'] ?? '') === $job2) $j2 = $x; }
tck($j2 !== null && ($j2['status'] ?? '') === 'cancelled', 'cancelled job has cancelled status', $j2);
$r = ta('POST', '/api/transcode/play', ['path' => '/tc/movie2.mkv']);
tck(($r['json']['data']['transcode'] ?? false) === true, 'new active job after previous finished/cancelled', $r['json'] ?? $r['body']);
$r = ta('POST', '/api/transcode/play', ['path' => '/tc/movie3.mkv']);
tck(($r['json']['data']['transcode'] ?? false) === true, 'second active job accepted', $r['json'] ?? $r['body']);
$r = ta('POST', '/api/transcode/play', ['path' => '/tc/movie4.mkv']);
tck(($r['json']['data']['transcode'] ?? false) === true, 'third active job accepted', $r['json'] ?? $r['body']);
$r = ta('POST', '/api/transcode/play', ['path' => '/tc/movie5.mkv']);
tck(($r['json']['code'] ?? 0) === 429, 'per-user quota rejects fourth active job (429)', $r['json'] ?? $r['body']);
foreach (ta('GET', '/api/admin/transcode/jobs')['json']['data'] ?? [] as $x) {
    if (in_array($x['status'] ?? '', ['pending', 'running', 'ready'], true)) ta('POST', '/api/admin/transcode/cancel', ['job_id' => $x['id']]);
}
echo "== MP4 / DASH outputs ==\n";
tr('POST', $base . '/api/transcode/worker/heartbeat', ['worker_id' => $workerId, 'load' => 0, 'running' => [], 'free_slots' => 1]);
ta('POST', '/api/admin/setting/save', [['key' => 'transcode_output_format', 'value' => 'mp4']]);
$r = ta('POST', '/api/transcode/play', ['path' => '/tc/movie5.mkv']);
$mp4Master = (string) ($r['json']['data']['master_url'] ?? '');
$mp4Job = (string) ($r['json']['data']['job_id'] ?? '');
tck(($r['json']['data']['transcode'] ?? false) === true && str_ends_with($mp4Master, '/video.mp4'), 'mp4 output format returns video.mp4 master_url', $r['json'] ?? $r['body']);
$r = tr('POST', $base . '/api/transcode/worker/claim', ['worker_id' => $workerId, 'slots' => 1, 'wait' => 0], ['Authorization: Bearer worker-secret']);
$mp4Tok = (string) ($r['json']['data']['jobs'][0]['callback_token'] ?? '');
$tmpBody = 'FAKE-MP4-DATA';
$ch = curl_init($base . '/api/transcode/worker/file?job=' . rawurlencode($mp4Job) . '&profile=720p&name=video.mp4');
curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_POSTFIELDS => $tmpBody, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $mp4Tok]]);
curl_exec($ch);
$stFile = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$r = tr('GET', $mp4Master);
tck($stFile === 204 && $r['status'] === 200 && $r['body'] === $tmpBody && str_contains((string) ($r['headers']['content-type'] ?? ''), 'video/mp4'), 'worker file upload stores MP4 and playback serves video/mp4', $r['status']);
$r = tr('POST', $base . '/api/transcode/worker/job/finish', ['job_id' => $mp4Job, 'status' => 'finished', 'stats' => []], ['Authorization: Bearer ' . $mp4Tok]);
tck(($r['json']['code'] ?? 0) === 200, 'finish MP4 job accepted', $r['json'] ?? $r['body']);
ta('POST', '/api/admin/setting/save', [['key' => 'transcode_output_format', 'value' => 'dash']]);
$r = ta('POST', '/api/transcode/play', ['path' => '/tc/movie5.mkv']);
$dashMaster = (string) ($r['json']['data']['master_url'] ?? '');
$dashJob = (string) ($r['json']['data']['job_id'] ?? '');
tck(($r['json']['data']['transcode'] ?? false) === true && str_ends_with($dashMaster, '/720p/manifest.mpd'), 'dash output format returns manifest.mpd master_url', $r['json'] ?? $r['body']);
tr('POST', $base . '/api/transcode/worker/heartbeat', ['worker_id' => $workerId, 'load' => 0, 'running' => [], 'free_slots' => 1]);
$r = tr('POST', $base . '/api/transcode/worker/claim', ['worker_id' => $workerId, 'slots' => 1, 'wait' => 0], ['Authorization: Bearer worker-secret']);
$dashTok = (string) ($r['json']['data']['jobs'][0]['callback_token'] ?? '');
$r = tr('PUT', $base . '/api/transcode/worker/file?job=' . rawurlencode($dashJob) . '&profile=720p&name=manifest.mpd', null, ['Authorization: Bearer wrong']);
tck(($r['json']['code'] ?? 0) === 401, 'worker file upload rejects wrong callback token', $r['json'] ?? $r['body']);
$r = tr('PUT', $base . '/api/transcode/worker/file?job=' . rawurlencode($dashJob) . '&profile=720p&name=../evil.mpd', null, ['Authorization: Bearer ' . $dashTok]);
tck(($r['json']['code'] ?? 0) === 400, 'worker file upload rejects path traversal name', $r['json'] ?? $r['body']);
foreach (['manifest.mpd' => '<MPD>test</MPD>', 'chunk-stream0-00001.m4s' => 'FAKEM4S'] as $name => $body) {
    $ch = curl_init($base . '/api/transcode/worker/file?job=' . rawurlencode($dashJob) . '&profile=720p&name=' . rawurlencode($name));
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $dashTok]]);
    curl_exec($ch);
    curl_close($ch);
}
$r = tr('GET', $dashMaster);
tck($r['status'] === 200 && $r['body'] === '<MPD>test</MPD>' && str_contains((string) ($r['headers']['content-type'] ?? ''), 'dash+xml'), 'DASH manifest is served with application/dash+xml', $r['status']);
$r2 = tr('GET', str_replace('manifest.mpd', 'chunk-stream0-00001.m4s', $dashMaster));
tck($r2['status'] === 200 && $r2['body'] === 'FAKEM4S', 'DASH segment file is served', $r2['status']);
tr('POST', $base . '/api/transcode/worker/job/finish', ['job_id' => $dashJob, 'status' => 'finished', 'stats' => []], ['Authorization: Bearer ' . $dashTok]);
ta('POST', '/api/admin/setting/save', [['key' => 'transcode_output_format', 'value' => 'hls']]);

ta('POST', '/api/admin/setting/save', [['key' => 'transcode_min_size_gb', 'value' => '5']]);
ta('POST', '/api/admin/setting/save', [['key' => 'transcode_worker_secret', 'value' => 'worker-secret']]);
$r = ta('POST', '/api/transcode/play', ['path' => '/tc/movie.mkv']);
tck(($r['json']['data']['transcode'] ?? true) === false && ($r['json']['data']['reason'] ?? '') === 'size below threshold', 'size threshold returns size below threshold', $r['json'] ?? $r['body']);
ta('POST', '/api/admin/setting/save', [['key' => 'transcode_enabled', 'value' => 'false']]);
$r = tr('POST', $base . '/api/transcode/worker/register', ['name' => 'x'], ['Authorization: Bearer worker-secret']);
tck(($r['json']['code'] ?? 0) === 403, 'worker register disabled when transcode off', $r['json'] ?? $r['body']);
ta('POST', '/api/admin/setting/save', [
    ['key' => 'transcode_min_size_gb', 'value' => '5'], ['key' => 'transcode_source_extensions', 'value' => 'mkv,ts,m2ts,mov,avi,wmv,flv,rmvb,webm'],
    ['key' => 'transcode_worker_secret', 'value' => ''], ['key' => 'transcode_output_resolution', 'value' => '1920x1080'],
    ['key' => 'transcode_output_bitrate', 'value' => '4000k'], ['key' => 'transcode_output_audio_bitrate', 'value' => '160k'], ['key' => 'media_enabled', 'value' => 'false'],
]);
foreach (ta('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/tc') ta('POST', '/api/admin/storage/delete?id=' . $s['id']);
}
trm($fixture);
tck(!is_dir($fixture), 'cleanup complete');
echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
