<?php

declare(strict_types=1);

/**
 * Opt-in real-environment integration harness.
 *
 * Normal invocation performs no network/external calls and exits 0 with SKIP
 * lines. Enable sections explicitly via environment variables:
 *
 *   OPENLIST_LIVE_FFMPEG=1
 *       Requires ffmpeg + ffprobe from settings transcode_ffmpeg_path /
 *       transcode_ffprobe_path (or PATH; OPENLIST_FFMPEG / OPENLIST_FFPROBE
 *       override). Generates a 2s test video, probes it via TranscodeService
 *       and transcodes it to HLS with ffmpeg.
 *
 *   OPENLIST_LIVE_ARCHIVE=1
 *       Requires real 7z/unrar (OPENLIST_7Z / OPENLIST_UNRAR or PATH).
 *       Creates a small .7z archive (or uses OPENLIST_LIVE_ARCHIVE_PATH for an
 *       existing .7z/.rar archive) and lists/extracts it via ExternalArchive.
 *
 *   OPENLIST_LIVE_S3_ENDPOINT, OPENLIST_LIVE_S3_ACCESS_KEY,
 *   OPENLIST_LIVE_S3_SECRET_KEY, OPENLIST_LIVE_S3_BUCKET
 *       Optional: OPENLIST_LIVE_S3_REGION (default us-east-1),
 *       OPENLIST_LIVE_S3_FORCE_PATH_STYLE (default true),
 *       OPENLIST_LIVE_S3_SESSION_TOKEN.
 *       Runs PUT/HEAD/GET(presigned)/list/delete through src/Driver/S3Driver.php.
 *
 *   OPENLIST_LIVE_MEILISEARCH_HOST [, OPENLIST_LIVE_MEILISEARCH_API_KEY]
 *       Uses MeilisearchService with a temporary index: create/add/search/
 *       delete/clear, then deletes the temp index over REST.
 *
 * Usage:
 *   php tests/live_integration_smoke.php
 *   OPENLIST_LIVE_MEILISEARCH_HOST=http://127.0.0.1:7700 php tests/live_integration_smoke.php
 *
 * Exit code is 1 only when an enabled section fails.
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Driver\S3Driver;
use OpenList\Fs\MeilisearchService;
use OpenList\Fs\TranscodeService;
use OpenList\Support\ExternalArchive;

$passed = 0;
$failed = 0;
$skipped = 0;

function liveCheck(bool $cond, string $label, mixed $debug = null): void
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

function liveSkip(string $label): void
{
    global $skipped;
    $skipped++;
    echo "  SKIP  $label\n";
}

function liveEnv(string $name): string
{
    $v = getenv($name);
    return $v === false ? '' : trim((string) $v);
}

function liveEnvBool(string $name): bool
{
    return in_array(strtolower(liveEnv($name)), ['1', 'true', 'yes', 'on'], true);
}

function liveRm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? liveRm($p) : @unlink($p);
    }
    @rmdir($dir);
}

function liveFindExe(string $name): ?string
{
    $name = trim(trim($name), '"');
    if ($name === '') {
        return null;
    }
    if (str_contains($name, '/') || str_contains($name, '\\') || is_file($name)) {
        return is_file($name) ? $name : null;
    }
    $pathEnv = getenv('PATH');
    if ($pathEnv === false || $pathEnv === '') {
        $pathEnv = (string) ($_SERVER['PATH'] ?? '');
    }
    $dirs = array_filter(explode(PATH_SEPARATOR, (string) $pathEnv), static fn (string $d): bool => $d !== '');
    $isWin = DIRECTORY_SEPARATOR === '\\';
    $names = [$name];
    if ($isWin && !preg_match('/\.(exe|bat|cmd)$/i', $name)) {
        $names[] = $name . '.exe';
        $names[] = $name . '.bat';
        $names[] = $name . '.cmd';
    }
    foreach ($dirs as $dir) {
        foreach (array_unique($names) as $n) {
            $candidate = rtrim($dir, "/\\") . DIRECTORY_SEPARATOR . $n;
            if (is_file($candidate) && ($isWin || is_executable($candidate))) {
                return $candidate;
            }
        }
    }
    return null;
}

/**
 * @param array<int,string> $cmd
 * @return array{code:int,out:string,err:string}
 */
function liveRun(array $cmd, int $timeout = 60, ?string $cwd = null): array
{
    if (!function_exists('proc_open')) {
        return ['code' => -1, 'out' => '', 'err' => 'proc_open is unavailable'];
    }
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($cmd, $spec, $pipes, $cwd, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) {
        return ['code' => -1, 'out' => '', 'err' => 'failed to start process'];
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $err = '';
    $code = -1;
    $deadline = microtime(true) + $timeout;
    while (true) {
        $out .= (string) stream_get_contents($pipes[1]);
        $err .= (string) stream_get_contents($pipes[2]);
        $st = proc_get_status($proc);
        if (!$st['running']) {
            $code = (int) $st['exitcode'];
            break;
        }
        if (microtime(true) > $deadline) {
            @proc_terminate($proc, 9);
            $code = -2;
            $err .= "\nprocess timed out after {$timeout}s";
            break;
        }
        usleep(50000);
    }
    $out .= (string) stream_get_contents($pipes[1]);
    $err .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closed = proc_close($proc);
    if ($code === -1) {
        $code = $closed;
    }
    return ['code' => $code, 'out' => $out, 'err' => $err];
}

function liveWaitFor(callable $fn, float $timeout = 15.0, float $interval = 0.25): bool
{
    $deadline = microtime(true) + $timeout;
    do {
        try {
            if ($fn()) {
                return true;
            }
        } catch (\Throwable) {
            // keep polling until timeout
        }
        if (microtime(true) >= $deadline) {
            break;
        }
        usleep((int) ($interval * 1000000));
    } while (true);
    return false;
}

// ---------------------------------------------------------------------------
// Real ffmpeg / ffprobe
// ---------------------------------------------------------------------------

function liveSectionFfmpeg(App $app, string $tmp): void
{
    echo "== Real ffmpeg / ffprobe ==\n";
    if (!liveEnvBool('OPENLIST_LIVE_FFMPEG')) {
        liveSkip('real ffmpeg/ffprobe (set OPENLIST_LIVE_FFMPEG=1 to enable)');
        return;
    }
    $ffmpegSetting = (string) ($app->settings->get('transcode_ffmpeg_path', 'ffmpeg') ?: 'ffmpeg');
    $ffprobeSetting = (string) ($app->settings->get('transcode_ffprobe_path', 'ffprobe') ?: 'ffprobe');
    $ffmpeg = liveFindExe(liveEnv('OPENLIST_FFMPEG') !== '' ? liveEnv('OPENLIST_FFMPEG') : $ffmpegSetting);
    $ffprobe = liveFindExe(liveEnv('OPENLIST_FFPROBE') !== '' ? liveEnv('OPENLIST_FFPROBE') : $ffprobeSetting);
    if ($ffmpeg === null || $ffprobe === null) {
        liveSkip('real ffmpeg/ffprobe (binary not found via settings/PATH; set transcode_ffmpeg_path/transcode_ffprobe_path or OPENLIST_FFMPEG/OPENLIST_FFPROBE)');
        return;
    }
    $ver = liveRun([$ffmpeg, '-version'], 15);
    liveCheck($ver['code'] === 0, 'ffmpeg -version succeeds', $ver['err']);
    if ($ver['code'] !== 0) {
        return;
    }

    $dir = $tmp . '/ffmpeg';
    @mkdir($dir, 0777, true);
    $src = $dir . '/sample.mp4';
    $gen = liveRun([
        $ffmpeg, '-y', '-hide_banner', '-loglevel', 'error',
        '-f', 'lavfi', '-i', 'testsrc=size=320x240:rate=15',
        '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=44100',
        '-t', '2', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-shortest',
        $src,
    ], 90);
    $generated = $gen['code'] === 0 && is_file($src) && (int) filesize($src) > 0;
    liveCheck($generated, 'ffmpeg generates a 2s colour-bar test video with audio', $gen['err']);
    if (!$generated) {
        return;
    }

    $svc = new TranscodeService($app);
    $probe = $svc->probeSource($src);
    liveCheck(
        ($probe['duration'] ?? 0) > 1.0
            && ($probe['width'] ?? 0) === 320
            && ($probe['height'] ?? 0) === 240
            && ($probe['video_codec'] ?? '') !== '',
        'TranscodeService::probeSource probes the generated video via ffprobe',
        $probe
    );

    // Basic HLS transcode using the profile produced by TranscodeService.
    $app->settings->set('transcode_output_resolution', 'source');
    $profile = $svc->buildProfile();
    $vcodec = match (strtolower((string) ($profile['video_codec'] ?? 'h264'))) {
        'hevc' => 'libx265',
        'av1' => 'libsvtav1',
        default => 'libx264',
    };
    $acodec = match (strtolower((string) ($profile['audio_codec'] ?? 'aac'))) {
        'mp3' => 'libmp3lame',
        'opus' => 'libopus',
        default => 'aac',
    };
    $out = $dir . '/hls';
    @mkdir($out, 0777, true);
    $cmd = [
        $ffmpeg, '-y', '-hide_banner', '-loglevel', 'error', '-i', $src,
        '-c:v', $vcodec, '-preset', 'ultrafast', '-b:v', (string) ($profile['video_bitrate'] ?? '4000k'),
        '-c:a', $acodec, '-b:a', (string) ($profile['audio_bitrate'] ?? '160k'),
        '-f', 'hls', '-hls_time', '1', '-hls_playlist_type', 'vod',
        '-hls_segment_filename', $out . '/seg-%03d.ts', $out . '/index.m3u8',
    ];
    $tr = liveRun($cmd, 120);
    $playlist = $out . '/index.m3u8';
    $segments = glob($out . '/seg-*.ts') ?: [];
    $hlsOk = $tr['code'] === 0 && is_file($playlist)
        && str_contains((string) file_get_contents($playlist), '.ts') && $segments !== [];
    liveCheck($hlsOk, 'ffmpeg transcodes the sample to an HLS playlist with segments', $tr['err']);
    if ($segments !== []) {
        $segProbe = $svc->probeSource($segments[0]);
        liveCheck(($segProbe['video_codec'] ?? '') !== '' && ($segProbe['width'] ?? 0) > 0,
            'transcoded HLS segment is probeable via TranscodeService::probeSource', $segProbe);
    }
}

// ---------------------------------------------------------------------------
// Real 7z / unrar
// ---------------------------------------------------------------------------

function liveSectionArchive(string $tmp): void
{
    echo "== Real 7z / unrar ==\n";
    if (!liveEnvBool('OPENLIST_LIVE_ARCHIVE')) {
        liveSkip('real 7z/unrar (set OPENLIST_LIVE_ARCHIVE=1 to enable)');
        return;
    }
    $seven = ExternalArchive::find7z();
    $unrar = ExternalArchive::findUnrar();
    if ($seven === null && $unrar === null) {
        liveSkip('real 7z/unrar (no 7z/unrar binary found via OPENLIST_7Z/OPENLIST_UNRAR or PATH)');
        return;
    }
    liveCheck(true, 'ExternalArchive discovers 7z/unrar from OPENLIST_7Z/OPENLIST_UNRAR or PATH');

    $archive = '';
    $kind = '';
    $expected = [];
    $envArchive = liveEnv('OPENLIST_LIVE_ARCHIVE_PATH');
    if ($envArchive !== '') {
        if (!is_file($envArchive)) {
            liveCheck(false, 'OPENLIST_LIVE_ARCHIVE_PATH points to an existing archive file', $envArchive);
            return;
        }
        $archive = $envArchive;
        $ext = strtolower((string) pathinfo($archive, PATHINFO_EXTENSION));
        $kind = $ext === 'rar' ? 'rar' : '7z';
        if (!ExternalArchive::available($kind)) {
            liveSkip('real ' . $kind . ' archive (no installed tool supports ' . $kind . ')');
            return;
        }
    } else {
        if ($seven === null) {
            liveSkip('real 7z archive creation (7z is not installed)');
            return;
        }
        $dir = $tmp . '/archive';
        @mkdir($dir . '/src/sub', 0777, true);
        file_put_contents($dir . '/src/hello.txt', 'hello from live 7z');
        file_put_contents($dir . '/src/sub/nested.txt', 'nested live payload');
        $archive = $dir . '/sample.7z';
        $add = liveRun([$seven, 'a', '-t7z', '-y', $archive, 'hello.txt', 'sub'], 60, $dir . '/src');
        $created = $add['code'] === 0 && is_file($archive);
        liveCheck($created, 'real 7z creates a small test archive', $add['err'] . $add['out']);
        if (!$created) {
            return;
        }
        $kind = '7z';
        $expected = ['hello.txt' => 'hello from live 7z', 'sub/nested.txt' => 'nested live payload'];
    }

    $entries = [];
    $listErr = '';
    try {
        $entries = ExternalArchive::listEntries($kind, $archive);
    } catch (\Throwable $e) {
        $listErr = $e->getMessage();
    }
    liveCheck($entries !== [] && $listErr === '', 'ExternalArchive lists entries from real ' . $kind . ' archive', $listErr !== '' ? $listErr : $entries);
    if ($entries === []) {
        return;
    }

    $byPath = [];
    foreach ($entries as $entry) {
        $byPath[(string) $entry['path']] = $entry;
    }
    if ($expected !== []) {
        liveCheck(isset($byPath['hello.txt'], $byPath['sub/nested.txt']),
            'real 7z listing contains expected file paths', array_keys($byPath));
    }

    $targetPath = '';
    foreach ($entries as $entry) {
        if (!$entry['is_dir']) {
            $targetPath = (string) $entry['path'];
            break;
        }
    }
    if ($expected !== []) {
        $targetPath = 'hello.txt';
    }
    if ($targetPath === '') {
        liveSkip('archive has no file entries to extract');
        return;
    }
    $content = '';
    $extractErr = '';
    try {
        $content = ExternalArchive::extractEntry($kind, $archive, $targetPath, '');
    } catch (\Throwable $e) {
        $extractErr = $e->getMessage();
    }
    if ($expected !== [] && isset($expected[$targetPath])) {
        liveCheck($extractErr === '' && $content === $expected[$targetPath],
            'ExternalArchive extracts ' . $targetPath . ' from real ' . $kind . ' archive',
            $extractErr !== '' ? $extractErr : $content);
        $nested = '';
        $nestedErr = '';
        try {
            $nested = ExternalArchive::extractEntry($kind, $archive, 'sub/nested.txt', '');
        } catch (\Throwable $e) {
            $nestedErr = $e->getMessage();
        }
        liveCheck($nestedErr === '' && $nested === $expected['sub/nested.txt'],
            'ExternalArchive extracts nested entry from real ' . $kind . ' archive',
            $nestedErr !== '' ? $nestedErr : $nested);
    } else {
        $wantSize = isset($byPath[$targetPath]) ? (int) $byPath[$targetPath]['size'] : -1;
        liveCheck($extractErr === '' && ($wantSize < 0 || strlen($content) === $wantSize),
            'ExternalArchive extracts ' . $targetPath . ' from ' . $kind . ' archive (size matches listing)',
            ['error' => $extractErr, 'got_bytes' => strlen($content), 'listed_size' => $wantSize]);
    }
}

// ---------------------------------------------------------------------------
// Real S3 / S3-compatible object storage
// ---------------------------------------------------------------------------

function liveSectionS3(string $tmp): void
{
    echo "== Real S3 ==\n";
    $endpoint = liveEnv('OPENLIST_LIVE_S3_ENDPOINT');
    $accessKey = liveEnv('OPENLIST_LIVE_S3_ACCESS_KEY');
    $secretKey = liveEnv('OPENLIST_LIVE_S3_SECRET_KEY');
    $bucket = liveEnv('OPENLIST_LIVE_S3_BUCKET');
    if ($endpoint === '' || $accessKey === '' || $secretKey === '' || $bucket === '') {
        liveSkip('real S3 (set OPENLIST_LIVE_S3_ENDPOINT, OPENLIST_LIVE_S3_ACCESS_KEY, OPENLIST_LIVE_S3_SECRET_KEY, OPENLIST_LIVE_S3_BUCKET)');
        return;
    }
    if (!class_exists(S3Driver::class)) {
        liveSkip('real S3 (S3Driver class is missing)');
        return;
    }
    $forceEnv = liveEnv('OPENLIST_LIVE_S3_FORCE_PATH_STYLE');
    $forcePathStyle = $forceEnv === ''
        ? true
        : in_array(strtolower($forceEnv), ['1', 'true', 'yes', 'on'], true);
    $addition = [
        'bucket' => $bucket,
        'endpoint' => $endpoint,
        'region' => liveEnv('OPENLIST_LIVE_S3_REGION') !== '' ? liveEnv('OPENLIST_LIVE_S3_REGION') : 'us-east-1',
        'access_key_id' => $accessKey,
        'secret_access_key' => $secretKey,
        'force_path_style' => $forcePathStyle,
        'root_folder_path' => '/',
    ];
    if (liveEnv('OPENLIST_LIVE_S3_SESSION_TOKEN') !== '') {
        $addition['session_token'] = liveEnv('OPENLIST_LIVE_S3_SESSION_TOKEN');
    }
    $driver = new S3Driver();
    try {
        $driver->init([
            'mount_path' => '/live-s3',
            'order' => 0,
            'driver' => 'S3',
            'addition' => json_encode($addition, JSON_UNESCAPED_SLASHES),
            'status' => 'work',
            'disabled' => false,
            'modified_ts' => time(),
        ]);
    } catch (\Throwable $e) {
        liveCheck(false, 'S3Driver initializes with live endpoint/credentials', $e->getMessage());
        return;
    }
    liveCheck(true, 'S3Driver initializes with live endpoint/credentials');

    $prefix = '/openlist-live-' . bin2hex(random_bytes(4));
    $name = 'probe.txt';
    $path = $prefix . '/' . $name;
    $content = 'openlist live s3 probe ' . bin2hex(random_bytes(6));
    $file = $tmp . '/s3-probe.txt';
    file_put_contents($file, $content);
    try {
        $driver->put($prefix, $name, $file, time());
        liveCheck(true, 'S3Driver put uploads a small object to the live bucket');

        $obj = $driver->get($path);
        liveCheck($obj->size === strlen($content), 'S3Driver get (HEAD) reports the uploaded object size', ['size' => $obj->size]);

        $listed = $driver->list($prefix);
        $names = array_map(static fn ($o): string => (string) $o->name, $listed);
        liveCheck(in_array($name, $names, true), 'S3Driver list shows the uploaded object', $names);

        $link = $driver->link($path, $obj);
        $url = (string) ($link['url'] ?? '');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        liveCheck($status === 200 && $body === $content, 'presigned S3 URL GET returns the uploaded content', ['status' => $status, 'error' => $err, 'body' => $body]);

        $driver->remove($path, false);
        $missing = false;
        try {
            $driver->get($path);
        } catch (\Throwable) {
            $missing = true;
        }
        liveCheck($missing, 'S3Driver remove deletes the uploaded object', $path);
    } catch (\Throwable $e) {
        liveCheck(false, 'S3 live PUT/HEAD/GET/list/delete sequence', $e->getMessage());
    }
}

// ---------------------------------------------------------------------------
// Real Meilisearch
// ---------------------------------------------------------------------------

function liveSectionMeilisearch(App $app): void
{
    echo "== Real Meilisearch ==\n";
    $host = liveEnv('OPENLIST_LIVE_MEILISEARCH_HOST');
    if ($host === '') {
        liveSkip('real Meilisearch (set OPENLIST_LIVE_MEILISEARCH_HOST [, OPENLIST_LIVE_MEILISEARCH_API_KEY])');
        return;
    }
    $host = rtrim($host, '/');
    $apiKey = liveEnv('OPENLIST_LIVE_MEILISEARCH_API_KEY');
    $index = 'openlist_live_' . bin2hex(random_bytes(4));

    $cfg = clone $app->config;
    $cfg->data['meilisearch'] = ['host' => $host, 'api_key' => $apiKey, 'index' => $index];
    $svc = new MeilisearchService($cfg);
    $created = false;
    try {
        $svc->ensureIndex();
        $created = true;
        liveCheck(true, 'MeilisearchService::ensureIndex creates temporary index ' . $index);

        $svc->addNodes([
            ['parent' => '/live', 'name' => 'hello.txt', 'is_dir' => false, 'size' => 5],
            ['parent' => '/live', 'name' => 'sub', 'is_dir' => true, 'size' => 0],
            ['parent' => '/live/sub', 'name' => 'nested.txt', 'is_dir' => false, 'size' => 6],
        ]);

        $found = liveWaitFor(static function () use ($svc): bool {
            [$nodes, $total] = $svc->search('hello', '/live', 0, 1, 10);
            return $total >= 1 && in_array('hello.txt', array_column($nodes, 'name'), true);
        });
        liveCheck($found, 'MeilisearchService addNodes + search finds the new live document');

        $docs = [];
        $docsOk = liveWaitFor(static function () use ($svc, &$docs): bool {
            $docs = $svc->getDocumentsByParent('/live');
            return count($docs) >= 2;
        });
        liveCheck($docsOk, 'MeilisearchService getDocumentsByParent returns the live parent children', array_column($docs, 'name'));

        $svc->deletePrefix('/live/hello.txt');
        $deleted = liveWaitFor(static function () use ($svc): bool {
            [, $total] = $svc->search('hello', '/live', 0, 1, 10);
            return $total === 0;
        });
        liveCheck($deleted, 'MeilisearchService deletePrefix removes the document from live search');

        $svc->clearAll();
        $cleared = liveWaitFor(static function () use ($svc): bool {
            [, $total] = $svc->search('nested', '/live', 0, 1, 10);
            return $total === 0;
        });
        liveCheck($cleared, 'MeilisearchService clearAll empties the live index');
    } catch (\Throwable $e) {
        liveCheck(false, 'live Meilisearch create/add/search/delete/clear sequence', $e->getMessage());
    } finally {
        $ch = curl_init($host . '/indexes/' . rawurlencode($index));
        $headers = $apiKey !== '' ? ['Authorization: Bearer ' . $apiKey] : [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'DELETE',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        liveCheck(($status >= 200 && $status < 300) || $status === 404 || $created === false,
            'cleanup deletes temporary Meilisearch index',
            ['status' => $status, 'error' => $err, 'body' => $body]);
    }
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-live-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0777, true);
$prevData = getenv('OPENLIST_DATA');
putenv('OPENLIST_DATA=' . $tmp . '/data');
$_ENV['OPENLIST_DATA'] = $tmp . '/data';
$_SERVER['OPENLIST_DATA'] = $tmp . '/data';

try {
    $app = App::boot($root);
    liveSectionFfmpeg($app, $tmp);
    liveSectionArchive($tmp);
    liveSectionS3($tmp);
    liveSectionMeilisearch($app);
} finally {
    if ($prevData === false) {
        putenv('OPENLIST_DATA');
        unset($_ENV['OPENLIST_DATA'], $_SERVER['OPENLIST_DATA']);
    } else {
        putenv('OPENLIST_DATA=' . $prevData);
        $_ENV['OPENLIST_DATA'] = $prevData;
        $_SERVER['OPENLIST_DATA'] = $prevData;
    }
    liveRm($tmp);
}

echo "\nSummary: $passed passed, $failed failed, $skipped skipped\n";
exit($failed === 0 ? 0 : 1);
