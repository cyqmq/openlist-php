<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Fs\TorrentService;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\Path;

/**
 * Port of server/handles/torrent.go (BitTorrent parse/generate and the
 * unified transfer seed API).
 */
final class TorrentController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function svc(): TorrentService
    {
        return new TorrentService($this->app);
    }

    private function basePath(): string
    {
        return (string) ($this->app->user['base_path'] ?? '/');
    }

    private function joinPath(string $path): string
    {
        return Path::fixAndClean(Path::joinBasePath($this->basePath(), $path));
    }

    private function error(string $msg, int $code = 400): Response
    {
        return Response::error($msg, $code);
    }

    // ------------------------------------------------------------------
    // Legacy torrent APIs
    // ------------------------------------------------------------------

    /** POST /api/fs/torrent/parse */
    public function torrentParse(Request $request): Response
    {
        $b64 = $request->str('torrent_data');
        if ($b64 === '') {
            return $this->error('torrent_data is required');
        }
        if (strlen($b64) > 15000000) {
            return $this->error('torrent data is too large (max 10MB)');
        }
        $raw = base64_decode($b64, true);
        if ($raw === false) {
            return $this->error('invalid base64 data');
        }
        try {
            $tor = $this->svc()->decodeTorrent($raw);
            return Response::json($this->svc()->torrentResponse($tor));
        } catch (\Throwable $e) {
            return $this->error('failed to parse torrent: ' . $e->getMessage());
        }
    }

    /** POST /api/fs/torrent/upload_parse */
    public function torrentUploadParse(Request $request): Response
    {
        $file = $_FILES['torrent'] ?? ($_FILES['file'] ?? null);
        if (!is_array($file) || ($file['error'] ?? 1) !== 0 || !is_file((string) ($file['tmp_name'] ?? ''))) {
            return $this->error('torrent file is required');
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size > 10485760) {
            return $this->error('torrent file is too large (max 10MB)');
        }
        $raw = (string) file_get_contents((string) $file['tmp_name']);
        try {
            $svc = $this->svc();
            $tor = $svc->decodeTorrent($raw);
            return Response::json([
                'info' => $svc->torrentResponse($tor),
                'torrent_data' => base64_encode($raw),
            ]);
        } catch (\Throwable $e) {
            return $this->error('failed to parse torrent: ' . $e->getMessage());
        }
    }

    /** POST /api/fs/torrent/rapid_upload */
    public function torrentRapidUpload(Request $request): Response
    {
        $b64 = $request->str('torrent_data');
        $path = $request->str('path');
        if ($b64 === '' || $path === '') {
            return $this->error('torrent_data and path are required');
        }
        $raw = base64_decode($b64, true);
        if ($raw === false) {
            return $this->error('invalid base64 data');
        }
        try {
            $tor = $this->svc()->decodeTorrent($raw);
        } catch (\Throwable $e) {
            return $this->error('failed to parse torrent: ' . $e->getMessage());
        }
        if ($tor['cas'] === null || count($tor['files']) !== 1) {
            return $this->error('this seed cannot be used for rapid upload: only a single file whose size matches its hashes is supported');
        }
        $svc = $this->svc();
        try {
            $decoded = $svc->decodeSeedBytes($raw, 'torrent');
            $seed = $decoded['seed'];
        } catch (\Throwable $e) {
            return $this->error('failed to parse torrent: ' . $e->getMessage());
        }
        if (count($seed['files'] ?? []) !== 1) {
            return $this->error('this seed cannot be used for rapid upload: only a single file whose size matches its hashes is supported');
        }
        $f = $seed['files'][0];
        $supported = false;
        try {
            [$driver] = $this->app->fs->resolve($this->joinPath($path));
            if (method_exists($driver, 'rapidHashAlgos') && method_exists($driver, 'rapidUploadByHashes')) {
                $hashes = is_array($f['hashes'] ?? null) ? $f['hashes'] : [];
                foreach ($driver->rapidHashAlgos() as $algo) {
                    if ((string) ($hashes[strtolower((string) $algo)] ?? '') !== '') {
                        $supported = true;
                        break;
                    }
                }
            }
        } catch (\Throwable) {
        }
        if (!$supported) {
            return $this->error('rapid upload is not supported by any installed storage driver');
        }
        $res = $svc->quickSave([
            'seed_data' => base64_encode($raw),
            'format' => 'torrent',
            'path' => $path,
            'overwrite' => $request->bool('overwrite', true),
        ], $this->app->user, true);
        if (($res['status'] ?? 500) !== 200) {
            return $this->error('rapid upload failed: ' . (string) ($res['error'] ?? 'unknown error'), (int) ($res['status'] ?? 400), $res['data'] ?? null);
        }
        return Response::json($res['data']);
    }

    /** POST /api/fs/torrent/generate */
    public function torrentGenerate(Request $request): Response
    {
        $path = $request->str('path');
        if ($path === '') {
            return $this->error('path is required');
        }
        $withCas = $request->bool('with_cas', false);
        try {
            $svc = $this->svc();
            $full = $this->joinPath($path);
            $data = $svc->readVirtualFile($full);
            $gen = $svc->generateTorrent($data['name'], $data['bytes'], $withCas);
            return Response::json([
                'torrent_data' => base64_encode($gen['data']),
                'info_hash' => $gen['info_hash'],
                'file_name' => $data['name'] . '.torrent',
                'size' => $gen['size'],
                'with_cas' => $withCas,
            ]);
        } catch (\Throwable $e) {
            return $this->error($e->getMessage(), str_contains($e->getMessage(), 'too large') ? 400 : 400);
        }
    }

    // ------------------------------------------------------------------
    // Unified seed APIs
    // ------------------------------------------------------------------

    /** POST /api/fs/seed/parse */
    public function seedParse(Request $request): Response
    {
        $body = $request->json();
        if ($body === []) {
            $body = $request->isForm() ? $request->form() : $request->query;
        }
        try {
            $svc = $this->svc();
            $decoded = $svc->decodeSeedRequest($body);
            return Response::json($svc->parseSeedResponse($decoded));
        } catch (\Throwable $e) {
            return $this->error($e->getMessage());
        }
    }

    /** POST /api/fs/seed/upload_parse */
    public function seedUploadParse(Request $request): Response
    {
        $file = $_FILES['seed'] ?? null;
        if (!is_array($file) || ($file['error'] ?? 1) !== 0 || !is_file((string) ($file['tmp_name'] ?? ''))) {
            return $this->error('seed file is required');
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size > TorrentService::MAX_SEED_SIZE) {
            return $this->error('seed file is too large');
        }
        $raw = (string) file_get_contents((string) $file['tmp_name']);
        try {
            $svc = $this->svc();
            $decoded = $svc->decodeSeedBytes($raw, '', (string) ($file['name'] ?? ''));
            return Response::json([
                'format' => $decoded['format'],
                'seed' => $decoded['seed'],
                'seed_data' => base64_encode($raw),
                'diagnostics' => $svc->diagnosticsFor($decoded),
            ]);
        } catch (\Throwable $e) {
            return $this->error($e->getMessage());
        }
    }

    /** POST /api/fs/seed/generate */
    public function seedGenerate(Request $request): Response
    {
        $body = $request->json();
        if ($body === []) {
            $body = $request->form();
        }
        try {
            $svc = $this->svc();
            $outPath = trim((string) (($body['output_path'] ?? '') ?: ($body['save_path'] ?? '')));
            $async = !empty($body['async']);
            $totalBytes = 0;
            if (!$async && is_array($body['paths'] ?? null) && $body['paths'] !== []) {
                $threshold = max(0, $this->app->settings->getInt('seed_async_threshold_mb', 512));
                if ($threshold > 0) {
                    try {
                        $entries = $svc->expandPaths(array_values(array_map('strval', (array) $body['paths'])), $this->basePath());
                        foreach ($entries as $e) {
                            $totalBytes += $e['obj']->size;
                        }
                        if ($totalBytes > $threshold * 1024 * 1024) {
                            $async = true;
                        }
                    } catch (\Throwable) {
                        // Let the synchronous path report detailed path errors.
                    }
                }
            }
            if ($async) {
                if ($outPath === '') {
                    return $this->error('asynchronous seed generation requires an output_path');
                }
                $uid = (int) ($this->app->user['id'] ?? 0);
                $req = $body;
                unset($req['async']);
                $name = trim((string) ($req['name'] ?? ''));
                if ($name === '') {
                    $name = $svc->deriveSeedName((array) ($req['paths'] ?? []));
                }
                $task = $this->app->tasks()->create('seed_generate', 'Generate seed ' . $name, $uid, ['request' => $req, 'user_id' => $uid], $totalBytes);
                return Response::json(['task' => $this->app->tasks()->toInfo($task), 'async' => true]);
            }
            $res = $svc->generateSeed($body, $this->app->user);
            return Response::json($res);
        } catch (\Throwable $e) {
            return $this->error($e->getMessage());
        }
    }

    /** POST /api/fs/seed/convert */
    public function seedConvert(Request $request): Response
    {
        $body = $request->json();
        if ($body === []) {
            $body = $request->form();
        }
        try {
            $svc = $this->svc();
            $decoded = $svc->decodeSeedRequest($body);
            $raw = $decoded['bytes'];
            $seed = $decoded['seed'];
            $source = $decoded['format'];
            $targets = [];
            $requested = (array) ($body['formats'] ?? []);
            if ($requested === []) {
                $tf = (string) (($body['target_format'] ?? '') ?: ($body['format'] ?? ''));
                if ($tf !== '') {
                    $requested = [$tf];
                }
            }
            foreach ($requested as $f) {
                $n = strtolower(ltrim(trim((string) $f), '.'));
                if ($n === 'bt') {
                    $n = 'torrent';
                }
                if (in_array($n, ['oss', 'torrent', 'cas'], true) && !in_array($n, $targets, true)) {
                    $targets[] = $n;
                }
            }
            if ($targets === []) {
                return $this->error('target format is required');
            }
            $selectionChanged = false;
            if (isset($body['selected_files']) && is_array($body['selected_files'])) {
                $indexes = array_map('intval', $body['selected_files']);
                if ($indexes === []) {
                    return $this->error('at least one seed file must be selected');
                }
                $max = count($seed['files']);
                foreach ($indexes as $i) {
                    if ($i < 0 || $i >= $max) {
                        return $this->error('selected_files contains an invalid index');
                    }
                }
                if (count(array_unique($indexes)) !== $max) {
                    $picked = [];
                    foreach (array_unique($indexes) as $i) {
                        $picked[] = $seed['files'][$i];
                    }
                    $seed['files'] = $picked;
                    $seed['global_pieces'] = [];
                    $selectionChanged = true;
                }
            }
            $commentChanged = array_key_exists('comment', $body) && $body['comment'] !== null && (string) $body['comment'] !== (string) ($seed['comment'] ?? '');
            $hasMatrix = isset($body['hash_matrix']) && is_array($body['hash_matrix']) && $body['hash_matrix'] !== [];
            $computeMissing = !empty($body['compute_missing']);
            // Preflight conversion feasibility.
            if (!$computeMissing) {
                foreach ($targets as $target) {
                    if ($target === $source && !$selectionChanged && !$hasMatrix) {
                        continue;
                    }
                    $diag = $svc->diagnoseConversion($seed, $target);
                    if ($diag !== []) {
                        return Response::json(['convertible' => false, 'format' => $target, 'diagnostics' => $diag]);
                    }
                }
            }
            $outputPath = trim((string) ($body['path'] ?? ''));
            $base = $this->basePath();
            $dstDir = $outputPath !== '' ? Path::joinBasePath($base, $outputPath) : '';
            $artifacts = [];
            foreach ($targets as $target) {
                $targetSeed = $seed;
                if (array_key_exists('comment', $body) && $body['comment'] !== null) {
                    $targetSeed['comment'] = (string) $body['comment'];
                }
                $diag = $svc->diagnoseConversion($targetSeed, $target);
                $data = null;
                if ($target === $source && !$selectionChanged && !$hasMatrix && !$commentChanged) {
                    $data = $raw;
                } elseif ($diag !== [] && $computeMissing) {
                    $targetSeed = $this->recomputeSeed($svc, $targetSeed, $target, $body, $base);
                    [$data] = $svc->encodeSeed($targetSeed, $target);
                } else {
                    if ($diag !== []) {
                        return Response::json(['convertible' => false, 'format' => $target, 'diagnostics' => $diag]);
                    }
                    [$data] = $svc->encodeSeed($targetSeed, $target);
                }
                $fileName = Path::base('/' . (string) $targetSeed['name']) . '.' . $target;
                $artifact = [
                    'convertible' => true, 'format' => $target, 'name' => $fileName, 'file_name' => $fileName,
                    'data' => base64_encode($data), 'seed_data' => base64_encode($data), 'size' => strlen($data),
                ];
                if ($dstDir !== '') {
                    $svc->writeVirtualFile($dstDir, $fileName, $data);
                    $artifact['path'] = Path::join($dstDir, $fileName);
                }
                $artifacts[] = $artifact;
            }
            $first = $artifacts[0];
            $result = [
                'convertible' => true, 'artifacts' => $artifacts,
                'format' => $first['format'], 'name' => $first['name'], 'data' => $first['data'],
                'seed_data' => $first['seed_data'], 'size' => $first['size'],
            ];
            if (isset($first['path'])) {
                $result['path'] = $first['path'];
            }
            return Response::json($result);
        } catch (\Throwable $e) {
            return $this->error($e->getMessage());
        }
    }

    /** Re-hash seed files from VFS sources for compute_missing conversions. */
    private function recomputeSeed(TorrentService $svc, array $seed, string $target, array $body, string $basePath): array
    {
        $pieceSize = (int) ($seed['piece_size'] ?? TorrentService::DEFAULT_PIECE_SIZE);
        $matrix = is_array($body['hash_matrix'] ?? null) ? $body['hash_matrix'] : [];
        if ($matrix === []) {
            $matrix = [
                'md5' => ['whole' => true, 'pieces' => $target === 'cas'],
                'sha1' => ['whole' => true, 'pieces' => $target === 'torrent'],
                'sha256' => ['whole' => true, 'pieces' => false],
            ];
        }
        $formats = [$target];
        $fileBase = trim((string) ($body['file_base_path'] ?? ''));
        $concat = '';
        $files = [];
        foreach ($seed['files'] as $f) {
            $full = Path::fixAndClean(Path::joinBasePath($basePath, ltrim($fileBase . '/' . $f['path'], '/')));
            $data = $svc->readVirtualFile($full);
            $h = $svc->hashFile($data['bytes'], $pieceSize, $matrix, $formats);
            $f['size'] = strlen($data['bytes']);
            $f['hashes'] = $h['hashes'];
            if ($target === 'cas') {
                $f['cas_slice_md5'] = $h['cas_slice_md5'];
                $f['cas_create_time'] = '';
            }
            $files[] = $f;
            if ($target === 'torrent') {
                $concat .= $data['bytes'];
            }
        }
        $seed['files'] = $files;
        if ($target === 'torrent') {
            $gp = [];
            for ($off = 0, $n = strlen($concat); $off < $n; $off += $pieceSize) {
                $gp[] = sha1(substr($concat, $off, $pieceSize));
            }
            if ($concat === '') {
                $gp[] = sha1('');
            }
            $seed['global_pieces'] = $gp;
        } else {
            $seed['global_pieces'] = [];
        }
        return $seed;
    }

    /** POST /api/fs/seed/diagnose */
    public function seedDiagnose(Request $request): Response
    {
        $body = $request->json();
        if ($body === []) {
            $body = $request->form();
        }
        try {
            $svc = $this->svc();
            $decoded = $svc->decodeSeedRequest($body);
            return Response::json($svc->diagnosticsFor($decoded));
        } catch (\Throwable $e) {
            return $this->error($e->getMessage());
        }
    }

    /** POST /api/fs/seed/capabilities */
    public function seedCapabilities(Request $request): Response
    {
        $body = $request->json();
        if ($body === []) {
            $body = $request->form();
        }
        $svc = $this->svc();
        $base = $this->basePath();
        $paths = array_values(array_filter(array_map('strval', (array) ($body['paths'] ?? [])), static fn ($x) => trim($x) !== ''));
        $policy = strtolower(trim((string) ($body['policy'] ?? '')));
        $globalPolicy = strtolower(trim($this->app->settings->get('seed_auto_generate_policy', 'off')));
        if ($policy === '' || $policy === 'inherit') {
            $policy = $globalPolicy;
        }
        if (!in_array($policy, ['on', 'off'], true)) {
            return $this->error('policy must be off, on, or inherit');
        }
        if ($paths !== []) {
            if (count($paths) > TorrentService::MAX_SEED_FILES) {
                return $this->error('invalid seed file count');
            }
            try {
                $entries = $svc->expandPaths($paths, $base);
            } catch (\Throwable $e) {
                return $this->error($e->getMessage());
            }
            if ($entries === []) {
                return $this->error('no files found under the selected paths');
            }
            $files = [];
            $traffic = 0;
            $existing = [];
            foreach ($entries as $e) {
                $hashAvail = [];
                foreach (['md5', 'sha1', 'sha256'] as $a) {
                    if ((string) ($e['obj']->hashInfo[$a] ?? '') !== '') {
                        $hashAvail[] = $a;
                        $existing[$a] = true;
                    }
                }
                $traffic += $e['obj']->size;
                $files[] = [
                    'path' => $e['full'], 'name' => $e['obj']->name, 'size' => $e['obj']->size,
                    'available_hashes' => $hashAvail, 'requires_download' => count($hashAvail) < 3,
                    'requires_fetch' => count($hashAvail) < 3, 'estimated_traffic' => $e['obj']->size,
                    'streamable' => true, 'share_available' => !Users::isGuest($this->app->user ?? []),
                    'direct_source_available' => false,
                ];
            }
            $existingHashes = array_values(array_filter(['md5', 'sha1', 'sha256'], static fn ($a) => !empty($existing[$a])));
            $defMatrix = json_decode($this->app->settings->get('seed_default_matrix', ''), true);
            if (!is_array($defMatrix)) {
                $defMatrix = new \stdClass();
            }
            $trackers = [];
            $rawT = trim($this->app->settings->get('seed_default_trackers', ''));
            if ($rawT !== '') {
                foreach (preg_split('/\r?\n/', $rawT) ?: [] as $line) {
                    if (trim($line) !== '') {
                        $trackers[] = trim($line);
                    }
                }
            }
            return Response::json([
                'formats' => ['oss' => true, 'torrent' => true, 'cas' => true],
                'files' => $files, 'existing_hashes' => $existingHashes,
                'estimated_traffic' => $traffic, 'default_matrix' => $defMatrix,
                'trackers' => $trackers, 'global_policy' => $globalPolicy, 'resolved_policy' => $policy,
            ]);
        }
        try {
            $decoded = $svc->decodeSeedRequest($body);
        } catch (\Throwable $e) {
            return $this->error($e->getMessage());
        }
        if ($policy === 'on' && trim((string) ($body['override'] ?? '')) === '') {
            // resolve destination policy only (path may be absent in capability preflight)
        }
        $seed = $decoded['seed'];
        $files = [];
        foreach ($seed['files'] as $f) {
            $hasHashes = ($f['hashes']['md5'] ?? '') !== '' || ($f['hashes']['sha1'] ?? '') !== '' || ($f['hashes']['sha256'] ?? '') !== '';
            $hasSource = !empty($f['sources']);
            $method = $hasHashes ? 'rapid_upload' : ($hasSource ? 'offline_download' : 'download_required');
            $files[] = ['path' => $f['path'], 'method' => $method, 'requires_download' => $method === 'download_required'];
        }
        $driverName = '';
        $rapidAlgos = [];
        $usesPieces = false;
        try {
            $dst = $this->joinPath((string) ($body['path'] ?? '/'));
            [$driver, , $storage] = $this->app->fs->resolve($dst);
            $driverName = (string) ($storage['driver'] ?? '');
            if (method_exists($driver, 'rapidHashAlgos')) {
                $rapidAlgos = array_values($driver->rapidHashAlgos());
            }
            if (method_exists($driver, 'rapidHashNeedsPieces')) {
                $usesPieces = (bool) $driver->rapidHashNeedsPieces();
            }
        } catch (\Throwable) {
        }
        return Response::json([
            'driver' => $driverName, 'global_policy' => $globalPolicy, 'resolved_policy' => $policy,
            'files' => $files,
            'driver_supports' => [
                'cas_rapid' => $rapidAlgos !== [], 'put_url' => false, 'offline_download' => true,
                'rapid_hash_algos' => $rapidAlgos, 'rapid_uses_pieces' => $usesPieces,
            ],
        ]);
    }

    /** POST /api/fs/seed/update (and update_channels) */
    public function seedUpdate(Request $request): Response
    {
        $body = $request->json();
        if ($body === []) {
            $body = $request->form();
        }
        try {
            return Response::json($this->svc()->updateSeed($body, $this->app->user));
        } catch (\Throwable $e) {
            return $this->error($e->getMessage());
        }
    }

    /** POST /api/fs/seed/quick_save|rapid_upload|offline_download */
    public function seedQuickSave(Request $request): Response
    {
        $body = $request->json();
        if ($body === []) {
            $body = $request->form();
        }
        $rapidOnly = str_ends_with($request->path, '/rapid_upload');
        $svc = $this->svc();
        $basePath = $this->basePath();
        $transit = trim((string) ($body['transit_path'] ?? ''));
        $finalPath = trim((string) ($body['path'] ?? ''));
        $saveBody = $body;
        if ($transit !== '') {
            $transitDir = Path::joinBasePath($basePath, $transit);
            try {
                if (!$this->app->fs->rawGet($transitDir)->isDir) {
                    return Response::error('not a folder', 400);
                }
            } catch (\Throwable) {
                return Response::error('not a folder', 400);
            }
            $saveBody['path'] = $transit;
        }
        $res = $svc->quickSave($saveBody, $this->app->user, $rapidOnly);
        if (($res['status'] ?? 500) !== 200) {
            return Response::error((string) ($res['error'] ?? 'failed to save seed files'), (int) ($res['status'] ?? 400), $res['data'] ?? null);
        }
        $data = $res['data'];
        if ($transit !== '' && $finalPath !== '' && $finalPath !== $transit) {
            $finalDir = Path::joinBasePath($basePath, $finalPath);
            $transitFull = Path::joinBasePath($basePath, $transit);
            try {
                $svc->ensureVirtualDir($finalDir);
            } catch (\Throwable) {
                return Response::error('failed to create destination folder', 500);
            }
            $failed = 0;
            $results = [];
            foreach ((array) ($data['results'] ?? []) as $r) {
                if (($r['method'] ?? '') === 'unavailable' || isset($r['error'])) {
                    $failed++;
                    $results[] = $r;
                    continue;
                }
                $rel = (string) ($r['path'] ?? '');
                if ($rel === '') {
                    continue;
                }
                $src = Path::join($transitFull, $rel);
                try {
                    $targetDir = Path::dir(Path::join($finalDir, $rel));
                    $svc->ensureVirtualDir($targetDir);
                    $this->app->fs->rawCopyTo($src, $targetDir, Path::base($rel));
                    $results[] = ['path' => $rel, 'name' => Path::base($rel), 'method' => 'transfer'];
                } catch (\Throwable $e) {
                    $failed++;
                    $results[] = ['path' => $rel, 'name' => Path::base($rel), 'method' => 'transfer', 'error' => $e->getMessage()];
                }
            }
            $data = ['results' => $results];
            if ($failed > 0) {
                return Response::error($failed . '/' . count($results) . ' seed files failed to transfer', 400, $data);
            }
        }
        if (!empty($body['update_channel'])) {
            try {
                $decoded = $svc->decodeSeedRequest($body);
                $seed = $decoded['seed'];
                $fmt = $decoded['format'];
                $dstDir = Path::joinBasePath($basePath, $finalPath !== '' ? $finalPath : '/');
                $driverName = '';
                $mountPath = '';
                try {
                    [, , $storage] = $this->app->fs->resolve($dstDir);
                    $driverName = (string) ($storage['driver'] ?? '');
                    $mountPath = (string) ($storage['mount_path'] ?? '');
                } catch (\Throwable) {
                }
                $successByPath = [];
                $anySuccess = false;
                foreach ((array) ($data['results'] ?? []) as $r) {
                    $rel = (string) ($r['path'] ?? '');
                    if ($rel === '') {
                        continue;
                    }
                    $ok = ($r['method'] ?? '') !== 'unavailable' && !isset($r['error']);
                    $successByPath[$rel] = $ok;
                    if ($ok) {
                        $anySuccess = true;
                    }
                }
                if ($driverName !== '' && $anySuccess) {
                    $exists = false;
                    foreach ($seed['channels'] as $ch) {
                        if (($ch['driver'] ?? '') === $driverName) {
                            $exists = true;
                            break;
                        }
                    }
                    if (!$exists) {
                        $seed['channels'][] = ['driver' => $driverName, 'mount_path' => $mountPath];
                    }
                }
                foreach ($seed['files'] as &$f) {
                    $rel = (string) ($f['path'] ?? '');
                    if (!array_key_exists($rel, $successByPath)) {
                        continue;
                    }
                    $missing = array_values((array) ($f['missing_channels'] ?? []));
                    if ($successByPath[$rel]) {
                        $missing = array_values(array_filter($missing, static fn ($x) => (string) $x !== $driverName));
                    } elseif (!in_array($driverName, $missing, true)) {
                        $missing[] = $driverName;
                    }
                    if ($missing !== []) {
                        $f['missing_channels'] = $missing;
                    } else {
                        unset($f['missing_channels']);
                    }
                }
                unset($f);
                [$encoded, $outSeed] = $svc->encodeSeed($seed, $fmt);
                $data['seed'] = $outSeed;
                $data['seed_data'] = base64_encode($encoded);
            } catch (\Throwable $e) {
                return Response::error('failed to update seed channels: ' . $e->getMessage(), 500, $data);
            }
        }
        return Response::json($data);
    }
}
