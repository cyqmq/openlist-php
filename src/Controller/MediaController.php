<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Fs\MediaExtraService;
use OpenList\Fs\MediaService;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\ExifReader;
use OpenList\Support\McpEventStore;
use OpenList\Support\Path;

/**
 * Media library APIs: public /api/fs/media/* (requires media_enabled) and
 * admin /api/admin/media/* (scan paths, synchronous scan, item management).
 */
final class MediaController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function service(): MediaService
    {
        return new MediaService($this->app);
    }

    /** Notify MCP subscribers after media scan paths or library contents change. */
    private function notifyMediaChanged(): void
    {
        McpEventStore::notifyResourcesUpdated($this->app->config, [
            'openlist://server/info',
            'openlist://media/scan-paths',
        ]);
    }

    private function requireEnabled(): void
    {
        if (!$this->app->settings->getBool('media_enabled')) {
            throw new ApiException('media library is not enabled', 403);
        }
    }

    private function uid(): int
    {
        return (int) ($this->app->user['id'] ?? 0);
    }

    // ------------------------------------------------------------------
    // Public media APIs
    // ------------------------------------------------------------------

    public function publicList(Request $request): Response
    {
        $this->requireEnabled();
        $res = $this->service()->items(
            $request->str('media_type'),
            $request->int('page', 1),
            $request->int('page_size', 40),
            $request->str('keyword'),
            $request->int('scan_path_id', 0),
            $request->str('folder_path')
        );
        return Response::json($res);
    }

    public function item(Request $request): Response
    {
        $this->requireEnabled();
        $item = $this->service()->item($request->int('id', 0));
        if ($item === null || $item['hidden']) {
            return Response::error('resource not found', 404);
        }
        return Response::json($item);
    }

    public function folders(Request $request): Response
    {
        $this->requireEnabled();
        return Response::json($this->service()->folders($request->str('media_type')));
    }

    public function publicScanPaths(Request $request): Response
    {
        $this->requireEnabled();
        return Response::json($this->service()->scanPaths($request->str('media_type')));
    }

    public function streamUrl(Request $request): Response
    {
        $this->requireEnabled();
        $item = $this->service()->item($request->int('id', 0));
        if ($item === null || $item['hidden']) {
            return Response::error('resource not found', 404);
        }
        $path = (string) $item['full_path'];
        $sign = $this->app->sign->sign($path);
        $url = $this->app->apiUrl($request) . '/p' . Path::encodePath($path) . '?sign=' . rawurlencode($sign);
        return Response::json(['url' => $url, 'path' => $path]);
    }

    public function userdata(Request $request): Response
    {
        $this->requireEnabled();
        $raw = $request->param('ids', '');
        if (is_string($raw)) {
            $ids = array_filter(array_map('intval', preg_split('/[,;\s]+/', $raw) ?: []));
        } elseif (is_array($raw)) {
            $ids = array_map('intval', $raw);
        } else {
            $ids = [(int) $raw];
        }
        $out = [];
        foreach ($ids as $id) {
            if ($id > 0) {
                $out[(string) $id] = $this->service()->getUserData($this->uid(), $id);
            }
        }
        return Response::json((object) $out);
    }

    public function getProgress(Request $request): Response
    {
        $this->requireEnabled();
        $id = $request->int('item_id', $request->int('id', 0));
        return Response::json($this->service()->getUserData($this->uid(), $id));
    }

    public function saveProgress(Request $request): Response
    {
        $this->requireEnabled();
        $item = $this->service()->item($request->int('item_id', $request->int('id', 0)));
        if ($item === null) {
            return Response::error('resource not found', 404);
        }
        $ticks = $request->int('playback_position_ticks', $request->int('positions', $request->int('position', 0)));
        $playedParam = $request->param('played', null);
        $played = $playedParam === null ? null : (bool) $playedParam;
        return Response::json($this->service()->saveProgress($this->uid(), (int) $item['id'], $ticks, $played));
    }

    public function favorite(Request $request): Response
    {
        $this->requireEnabled();
        $item = $this->service()->item($request->int('item_id', $request->int('id', 0)));
        if ($item === null) {
            return Response::error('resource not found', 404);
        }
        return Response::json($this->service()->setFavorite($this->uid(), (int) $item['id'], $request->bool('favorite', true)));
    }

    public function favorites(Request $request): Response
    {
        $this->requireEnabled();
        return Response::json($this->service()->favoriteItems($this->uid()));
    }

    public function resume(Request $request): Response
    {
        $this->requireEnabled();
        return Response::json($this->service()->resumeItems($this->uid()));
    }

    // ------------------------------------------------------------------
    // Admin media APIs
    // ------------------------------------------------------------------

    public function configList(Request $request): Response
    {
        $enabled = $this->app->settings->getBool('media_enabled');
        $out = [];
        foreach (MediaService::TYPES as $type) {
            $out[] = [
                'id' => array_search($type, MediaService::TYPES, true) + 1,
                'media_type' => $type,
                'enabled' => $enabled,
                'last_scan_at' => null,
                'last_scrape_at' => null,
                'scraper_config' => '',
            ];
        }
        return Response::json($out);
    }

    public function configSave(Request $request): Response
    {
        $type = $request->str('media_type');
        if (!in_array($type, MediaService::TYPES, true)) {
            return Response::error('invalid media_type', 400);
        }
        $enabled = $request->bool('enabled', false);
        $this->app->settings->set('media_enabled', $enabled ? 'true' : 'false');
        return Response::json(null);
    }

    public function scanPaths(Request $request): Response
    {
        return Response::json($this->service()->scanPaths($request->str('media_type')));
    }

    public function createScanPath(Request $request): Response
    {
        try {
            $row = $this->service()->createScanPath([
                'media_type' => $request->str('media_type', 'video'),
                'name' => $request->str('name'),
                'path' => $request->str('path', '/'),
                'path_merge' => $request->bool('path_merge', false),
                'merge_depth' => $request->int('merge_depth', 0),
                'type_tag' => $request->str('type_tag'),
                'content_tags' => $request->str('content_tags'),
                'enable_scrape' => $request->bool('enable_scrape', true),
            ]);
            $this->notifyMediaChanged();
            return Response::json($row);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
    }

    public function updateScanPath(Request $request): Response
    {
        $id = $request->int('id', 0);
        $old = $this->service()->scanPathById($id);
        if ($old === null) {
            return Response::error('record not found', 404);
        }
        $row = $this->service()->updateScanPath($id, [
            'name' => $request->str('name', $old['name']),
            'path' => $request->str('path', $old['path']),
            'path_merge' => $request->bool('path_merge', (bool) $old['path_merge']),
            'merge_depth' => $request->int('merge_depth', (int) $old['merge_depth']),
            'type_tag' => $request->str('type_tag', (string) $old['type_tag']),
            'content_tags' => $request->str('content_tags', (string) $old['content_tags']),
            'enable_scrape' => $request->bool('enable_scrape', (bool) $old['enable_scrape']),
        ]);
        $this->notifyMediaChanged();
        return Response::json($row);
    }

    public function deleteScanPath(Request $request): Response
    {
        $id = $request->int('id', 0);
        if ($this->service()->scanPathById($id) === null) {
            return Response::error('record not found', 404);
        }
        $this->service()->deleteScanPath($id);
        $this->notifyMediaChanged();
        return Response::json(null);
    }

    public function clearScanPaths(Request $request): Response
    {
        $this->service()->clearScanPaths();
        $this->notifyMediaChanged();
        return Response::json(null);
    }

    public function scanStart(Request $request): Response
    {
        $type = $request->str('media_type');
        if ($type !== '' && !in_array($type, MediaService::TYPES, true)) {
            return Response::error('invalid media_type', 400);
        }
        $start = microtime(true);
        $res = $this->service()->scan($type !== '' ? $type : null);
        $progress = [
            'scanning' => false,
            'media_type' => $type,
            'total' => $res['total'],
            'scanned' => $res['scanned'],
            'paths' => $res['paths'],
            'duration_ms' => (int) ((microtime(true) - $start) * 1000),
            'updated_at' => time(),
        ];
        $this->app->settings->set('media_scan_progress', (string) json_encode($progress, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if ($this->app->settings->getBool('media_strm_on_scan')) {
            $this->generateStrm($request);
        }
        $this->notifyMediaChanged();
        return Response::json($res);
    }

    public function scanProgress(Request $request): Response
    {
        $raw = $this->app->settings->get('media_scan_progress', '');
        $decoded = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            $decoded = ['scanning' => false, 'total' => $this->service()->countItems(null), 'scanned' => 0, 'paths' => 0];
        }
        return Response::json($decoded);
    }

    public function adminItems(Request $request): Response
    {
        $res = $this->service()->items(
            $request->str('media_type'),
            $request->int('page', 1),
            $request->int('page_size', 40),
            $request->str('keyword'),
            $request->int('scan_path_id', 0),
            $request->str('folder_path'),
            true
        );
        return Response::json($res);
    }

    public function updateItem(Request $request): Response
    {
        $id = $request->int('id', 0);
        $d = [];
        foreach (['hidden', 'scraped_name', 'title', 'description', 'year', 'rating', 'poster', 'artist', 'album', 'album_artist', 'cover', 'release_date', 'genre', 'plot'] as $k) {
            if ($request->param($k, null) !== null) {
                $d[$k] = $request->param($k);
            }
        }
        $item = $this->service()->updateItem($id, $d);
        if ($item === null) {
            return Response::error('record not found', 404);
        }
        return Response::json($item);
    }

    public function deleteItem(Request $request): Response
    {
        $this->service()->deleteItem($request->int('id', 0));
        return Response::json(null);
    }

    public function clearItems(Request $request): Response
    {
        $this->service()->clearItems();
        $this->notifyMediaChanged();
        return Response::json(null);
    }

    private function signedUrl(Request $request, string $path): string
    {
        $sign = $this->app->sign->sign($path);
        return $this->app->apiUrl($request) . '/p' . Path::encodePath($path) . '?sign=' . rawurlencode($sign);
    }

    /** GET /api/fs/media/strm?id=... */
    public function getStrm(Request $request): Response
    {
        $this->requireEnabled();
        $item = $this->service()->item($request->int('id', 0));
        if ($item === null || $item['hidden']) {
            return Response::error('resource not found', 404);
        }
        return Response::raw($this->signedUrl($request, (string) $item['full_path']) . "\n", 'text/plain; charset=utf-8');
    }

    private function ensureDir(string $path): void
    {
        $path = Path::fixAndClean($path);
        if ($path === '/') {
            return;
        }
        try {
            $node = $this->app->fs->rawGet($path);
            if ($node->isDir) {
                return;
            }
        } catch (\Throwable) {
        }
        $parent = Path::dir($path);
        if ($parent !== $path) {
            $this->ensureDir($parent);
        }
        $this->app->fs->rawMakeDir($path);
    }

    /** POST /api/admin/media/scrape/start */
    public function scrapeStart(Request $request): Response
    {
        $type = $request->str('media_type');
        $res = $this->service()->scrape($type !== '' ? $type : null, $request->int('scan_path_id', 0));
        $this->notifyMediaChanged();
        return Response::json($res);
    }

    /** GET /api/admin/media/scrape/stats */
    public function scrapeStats(Request $request): Response
    {
        $raw = $this->app->settings->get('media_scrape_stats', '');
        $d = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($d)) {
            $d = ['total' => $this->service()->countItems(null), 'scraped' => 0];
        }
        return Response::json($d);
    }

    /** POST /api/admin/media/clear_scrape */
    public function clearScrape(Request $request): Response
    {
        $type = $request->str('media_type');
        $this->service()->clearScrape($type !== '' ? $type : null);
        $this->notifyMediaChanged();
        return Response::json(null);
    }

    /** POST /api/admin/media/delete_invalid */
    public function deleteInvalid(Request $request): Response
    {
        return Response::json(['deleted' => $this->service()->deleteInvalid()]);
    }

    /** GET /api/admin/media/export (?format=zip includes covers/ and media_export.json) */
    public function exportData(Request $request): Response
    {
        $data = $this->service()->exportData();
        if (strtolower($request->str('format')) !== 'zip') {
            return Response::json($data);
        }
        if (!class_exists(\ZipArchive::class)) {
            return Response::error('zip extension is required', 500);
        }
        $data['version'] = 2;
        $data['scope'] = 'all';
        $tmp = tempnam($this->app->config->tempDir, 'olmedzip_');
        if ($tmp === false) {
            return Response::error('failed to create temp file', 500);
        }
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            return Response::error('failed to create zip', 500);
        }
        $covers = 0;
        foreach ($data['items'] as &$it) {
            $cover = (string) ($it['cover'] ?? '');
            if ($cover === '') {
                continue;
            }
            $blob = $this->coverBlob($cover);
            if ($blob === null) {
                continue;
            }
            [$bytes, $ext] = $blob;
            $name = 'item-' . (int) ($it['id'] ?? 0) . '-' . $covers . $ext;
            $zip->addFromString('covers/' . $name, $bytes);
            $it['cover'] = 'covers/' . $name;
            $covers++;
        }
        unset($it);
        $zip->addFromString('media_export.json', (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        $resp = Response::raw($bytes, 'application/zip');
        $resp->withHeader('Content-Disposition', 'attachment; filename="media_export_' . date('Ymd_His') . '.zip"');
        return $resp;
    }

    /** @return array{0:string,1:string}|null [bytes, extension] */
    private function coverBlob(string $cover): ?array
    {
        if (str_starts_with($cover, 'thumb:/')) {
            $rel = substr($cover, 7);
            if (str_contains($rel, '..') || str_contains($rel, '\\')) {
                return null;
            }
            $full = $this->app->config->dataDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($rel, '/'));
            $realBase = realpath($this->app->config->dataDir);
            $real = realpath($full);
            if ($realBase === false || $real === false || !is_file($real) || !str_starts_with($real, $realBase . DIRECTORY_SEPARATOR)) {
                return null;
            }
            $bytes = (string) file_get_contents($real);
            $ext = self::coverExt($bytes);
            return $ext === '' ? null : [$bytes, $ext];
        }
        if (preg_match('#^data:image/[a-z+.-]+;base64,(.*)$#is', $cover, $m)) {
            $bytes = base64_decode(preg_replace('/\s+/', '', $m[1]) ?? '', true);
            if ($bytes === false) {
                return null;
            }
            $ext = self::coverExt($bytes);
            return $ext === '' ? null : [$bytes, $ext];
        }
        if (preg_match('#^https?://#i', $cover)) {
            $ch = curl_init($cover);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 2, CURLOPT_USERAGENT => 'OpenList-Media/1.0']);
            $bytes = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($bytes === false || $status !== 200 || strlen((string) $bytes) > 8 * 1024 * 1024) {
                return null;
            }
            $ext = self::coverExt((string) $bytes);
            return $ext === '' ? null : [(string) $bytes, $ext];
        }
        return null;
    }

    /** POST /api/admin/media/import (JSON body or zip file field "file") */
    public function importData(Request $request): Response
    {
        try {
            $zipBytes = null;
            $file = $_FILES['file'] ?? null;
            if (is_array($file) && ($file['error'] ?? 1) === 0 && is_file((string) ($file['tmp_name'] ?? ''))) {
                $zipBytes = (string) file_get_contents((string) $file['tmp_name']);
            } else {
                $raw = $request->rawBody();
                if (str_starts_with($raw, "PK\x03\x04")) {
                    $zipBytes = $raw;
                }
            }
            if ($zipBytes !== null) {
                if (!class_exists(\ZipArchive::class)) {
                    return Response::error('zip extension is required', 500);
                }
                $tmp = tempnam($this->app->config->tempDir, 'olmedimp_');
                if ($tmp === false) {
                    return Response::error('failed to create temp file', 500);
                }
                file_put_contents($tmp, $zipBytes);
                $zip = new \ZipArchive();
                if ($zip->open($tmp) !== true) {
                    @unlink($tmp);
                    return Response::error('invalid zip archive', 400);
                }
                $json = $zip->getFromName('media_export.json');
                if (!is_string($json)) {
                    $zip->close();
                    @unlink($tmp);
                    return Response::error('media_export.json missing in zip', 400);
                }
                $data = json_decode($json, true);
                if (!is_array($data) || (int) ($data['version'] ?? 0) <= 0 || (int) ($data['version'] ?? 0) > 2) {
                    $zip->close();
                    @unlink($tmp);
                    return Response::error('invalid import payload', 400);
                }
                $dir = $this->thumbDirName();
                $root = $this->app->config->dataDir . DIRECTORY_SEPARATOR . $dir;
                if (!is_dir($root)) {
                    @mkdir($root, 0777, true);
                }
                $imported = 0;
                if (!is_array($data['items'] ?? null)) {
                    $data['items'] = [];
                }
                foreach ($data['items'] as &$it) {
                    if (!is_array($it)) {
                        continue;
                    }
                    $cover = (string) ($it['cover'] ?? '');
                    if (!str_starts_with($cover, 'covers/')) {
                        continue;
                    }
                    $entry = 'covers/' . basename(substr($cover, 7));
                    $bytes = $zip->getFromName($entry);
                    if (!is_string($bytes) || $bytes === '') {
                        continue;
                    }
                    $ext = self::coverExt($bytes);
                    if ($ext === '') {
                        continue;
                    }
                    $name = 'import-' . bin2hex(random_bytes(8)) . $ext;
                    if (@file_put_contents($root . DIRECTORY_SEPARATOR . $name, $bytes) === false) {
                        continue;
                    }
                    $it['cover'] = 'thumb:/' . $dir . '/' . $name;
                    $imported++;
                }
                unset($it);
                $zip->close();
                @unlink($tmp);
                $res = $this->service()->importData($data);
                $res['covers'] = $imported;
                return Response::json($res);
            }
            $data = json_decode($request->rawBody(), true);
            if (!is_array($data)) {
                return Response::error('invalid import payload', 400);
            }
            return Response::json($this->service()->importData($data));
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 500);
        }
    }

    /** POST /api/admin/media/strm/generate */
    public function generateStrm(Request $request): Response
    {
        $mediaType = $request->str('media_type');
        $scanPathId = $request->int('scan_path_id', 0);
        $sameDir = $this->app->settings->getBool('media_strm_same_dir');
        $outputPath = Path::fixAndClean($this->app->settings->get('media_strm_path', '/imgs') ?: '/imgs');
        $overwrite = $this->app->settings->getBool('media_strm_overwrite');
        if (!$sameDir) {
            try {
                $node = $this->app->fs->rawGet($outputPath);
                if (!$node->isDir) {
                    return Response::error('STRM output path is not a directory', 400);
                }
            } catch (\Throwable) {
                // allow creating the output directory when its parent exists
                try {
                    $this->ensureDir($outputPath);
                } catch (\Throwable) {
                    return Response::error('invalid STRM output path', 400);
                }
            }
        }
        $items = $this->service()->items($mediaType !== '' ? $mediaType : null, 1, 200, '', $scanPathId, '')['content'];
        $written = 0;
        foreach ($items as $item) {
            $full = (string) $item['full_path'];
            $baseName = pathinfo((string) $item['file_name'], PATHINFO_FILENAME) . '.strm';
            $dir = $sameDir ? (string) $item['folder_path'] : Path::join($outputPath, ltrim((string) $item['folder_path'], '/'));
            $target = Path::join($dir, $baseName);
            $exists = false;
            try {
                $this->app->fs->rawGet($target);
                $exists = true;
            } catch (\Throwable) {
            }
            if ($exists && !$overwrite) {
                continue;
            }
            $url = $this->signedUrl($request, $full);
            $template = $this->app->settings->get('media_strm_template', '');
            $content = $template !== '' ? str_replace(['{{url}}', '$url'], $url, $template) : $url;
            if (!str_ends_with($content, "\n")) {
                $content .= "\n";
            }
            $tmp = tempnam($this->app->config->tempDir, 'olstrm_');
            if ($tmp === false) {
                continue;
            }
            file_put_contents($tmp, $content);
            try {
                if (!$sameDir) {
                    $this->ensureDir(Path::dir($target));
                }
                $this->app->fs->rawPut(Path::dir($target), Path::base($target), $tmp, time());
                $written++;
            } catch (\Throwable) {
                // skip individual failures, keep generating the rest
            } finally {
                @unlink($tmp);
            }
        }
        return Response::json(['written' => $written, 'path' => $sameDir ? 'same dir as media files' : $outputPath]);
    }

    private function extra(): MediaExtraService
    {
        return new MediaExtraService($this->app);
    }

    // ------------------------------------------------------------------
    // Albums / artists / EXIF / annotations
    // ------------------------------------------------------------------

    /** GET /api/fs/media/albums */
    public function publicAlbums(Request $request): Response
    {
        $this->requireEnabled();
        $artist = array_key_exists('album_artist', $request->query) ? $request->str('album_artist') : null;
        return Response::json($this->service()->albums(
            $request->int('page', 1),
            $request->int('page_size', 40),
            $request->str('keyword'),
            $request->int('scan_path_id', 0),
            $artist,
            false
        ));
    }

    /** GET /api/fs/media/artists */
    public function publicArtists(Request $request): Response
    {
        $this->requireEnabled();
        return Response::json($this->service()->artists(
            $request->int('page', 1),
            $request->int('page_size', 40),
            $request->str('keyword'),
            $request->int('scan_path_id', 0),
            false
        ));
    }

    /** GET /api/fs/media/album?album_name=&album_artist= */
    public function publicAlbum(Request $request): Response
    {
        $this->requireEnabled();
        $albumName = $request->str('album_name');
        $albumArtist = $request->str('album_artist');
        if ($albumName === '' && $albumArtist === '') {
            return Response::error('album_name 和 album_artist 不能同时为空', 400);
        }
        return Response::json($this->service()->albumItems($albumName, $albumArtist, 0, false));
    }

    /** GET /api/fs/media/exif?id= */
    public function publicExif(Request $request): Response
    {
        $this->requireEnabled();
        $id = $request->int('id', 0);
        if ($id <= 0) {
            return Response::error('无效的ID', 400);
        }
        $item = $this->service()->item($id);
        if ($item === null || $item['hidden']) {
            return Response::error('资源不存在', 404);
        }
        if (($item['media_type'] ?? '') !== 'image') {
            return Response::error('只有图片文件支持 EXIF 信息', 400);
        }
        $bytes = $this->readMediaHead((string) $item['full_path']);
        return Response::json($bytes === null ? ['available' => false] : ExifReader::read($bytes));
    }

    private function readMediaHead(string $path, int $limit = 1048576): ?string
    {
        try {
            [$link] = $this->app->fs->rawLink($path);
        } catch (\Throwable) {
            return null;
        }
        $kind = (string) ($link['kind'] ?? '');
        if ($kind === 'local' && is_file((string) ($link['path'] ?? ''))) {
            $fh = @fopen((string) $link['path'], 'rb');
            if ($fh === false) {
                return null;
            }
            $data = (string) fread($fh, $limit);
            fclose($fh);
            return $data;
        }
        $url = (string) ($link['url'] ?? '');
        if ($url === '') {
            return null;
        }
        $headers = ['Range: bytes=0-' . ($limit - 1)];
        foreach ((array) ($link['header'] ?? ($link['headers'] ?? [])) as $k => $v) {
            if (is_string($k)) {
                $headers[] = $k . ': ' . (is_array($v) ? implode(', ', $v) : (string) $v);
            } else {
                $headers[] = (string) $v;
            }
        }
        $ch = curl_init($url);
        $raw = [];
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => true]);
        $body = curl_exec($ch);
        curl_close($ch);
        return $body === false ? null : substr((string) $body, 0, $limit);
    }

    /** GET /api/fs/media/annotations?item_id= */
    public function annotations(Request $request): Response
    {
        $this->requireEnabled();
        $user = $this->app->user;
        $itemId = $request->int('item_id', 0);
        if ($user === null || Users::isGuest($user) || $itemId <= 0) {
            return Response::json([]);
        }
        $item = $this->service()->item($itemId);
        if ($item === null || $item['hidden']) {
            return Response::json([]);
        }
        return Response::json($this->extra()->annotationsList((int) $user['id'], $itemId));
    }

    /** POST /api/fs/media/annotations */
    public function syncAnnotations(Request $request): Response
    {
        $this->requireEnabled();
        $user = $this->app->user;
        if ($user === null) {
            return Response::error('unauthorized', 401);
        }
        if (Users::isGuest($user)) {
            return Response::error('guest cannot save annotations', 403);
        }
        $body = $request->json();
        if ($body === []) {
            $body = $request->isForm() ? $request->form() : $request->query;
        }
        $itemId = (int) ($body['item_id'] ?? 0);
        if ($itemId <= 0) {
            return Response::error('invalid request', 400);
        }
        $item = $this->service()->item($itemId);
        if ($item === null || $item['hidden']) {
            return Response::error('not found', 404);
        }
        $upsertRaw = $body['upserts'] ?? [];
        $deleteRaw = $body['deletes'] ?? [];
        if (!is_array($upsertRaw) || !is_array($deleteRaw)) {
            return Response::error('invalid request', 400);
        }
        if (count($upsertRaw) > 500 || count($deleteRaw) > 500) {
            return Response::error('too many annotations', 400);
        }
        $upserts = [];
        $seen = [];
        $anchorBytes = 0;
        foreach ($upsertRaw as $p) {
            if (!is_array($p)) {
                return Response::error('invalid annotation', 400);
            }
            $rid = trim((string) ($p['remote_id'] ?? ''));
            $anchor = (string) ($p['anchor'] ?? '');
            if ($rid === '' || $anchor === '' || strlen($rid) > 128) {
                return Response::error('invalid annotation', 400);
            }
            if (isset($seen[$rid])) {
                continue;
            }
            $seen[$rid] = true;
            if (strlen($anchor) > 524288) {
                return Response::error('annotation too large', 400);
            }
            $anchorBytes += strlen($anchor);
            if ($anchorBytes > 8388608) {
                return Response::error('annotations too large', 400);
            }
            $upserts[] = ['remote_id' => $rid, 'anchor' => $anchor];
        }
        $deletes = [];
        foreach ($deleteRaw as $d) {
            $d = trim((string) $d);
            if ($d !== '' && strlen($d) <= 128) {
                $deletes[] = $d;
            }
        }
        return Response::json($this->extra()->annotationsSync((int) $user['id'], $itemId, $upserts, $deletes));
    }

    /** GET /api/admin/media/albums */
    public function adminAlbums(Request $request): Response
    {
        return Response::json($this->service()->albums(
            $request->int('page', 1),
            $request->int('page_size', 20),
            $request->str('keyword'),
            $request->int('scan_path_id', 0),
            null,
            true
        ));
    }

    /** GET /api/admin/media/album/items */
    public function adminAlbumItems(Request $request): Response
    {
        return Response::json($this->service()->albumItems(
            $request->str('album_name'),
            $request->str('album_artist'),
            $request->int('scan_path_id', 0),
            true
        ));
    }

    /** POST /api/admin/media/album/update */
    public function updateAlbum(Request $request): Response
    {
        $body = $request->json();
        if ($body === []) {
            $body = $request->form();
        }
        if (!array_key_exists('album_name', $body) && !array_key_exists('album_artist', $body)) {
            return Response::error('缺少专辑定位字段', 400);
        }
        $albumName = (string) ($body['album_name'] ?? '');
        $albumArtist = (string) ($body['album_artist'] ?? '');
        $scanPathId = (int) ($body['scan_path_id'] ?? 0);
        $items = $this->service()->albumItems($albumName, $albumArtist, $scanPathId, true);
        if ($items === []) {
            return Response::error('专辑下没有曲目', 404);
        }
        if (array_key_exists('cover', $body) && strlen((string) $body['cover']) > 12 * 1024 * 1024) {
            return Response::error('封面数据过大（上限 12MB）', 400);
        }
        $patch = [];
        foreach (['new_album_name', 'new_album_artist', 'cover', 'release_date', 'genre', 'plot', 'description'] as $k) {
            if (array_key_exists($k, $body)) {
                $patch[$k] = $body[$k];
            }
        }
        $oldCovers = [];
        if (array_key_exists('cover', $body)) {
            foreach ($items as $it) {
                if (($it['cover'] ?? '') !== (string) $body['cover']) {
                    $oldCovers[] = (string) ($it['cover'] ?? '');
                }
            }
        }
        $affected = $this->service()->updateAlbum($albumName, $albumArtist, $scanPathId, $patch);
        $newCover = array_key_exists('cover', $body) ? (string) $body['cover'] : null;
        foreach (array_unique(array_filter($oldCovers)) as $old) {
            $this->removeUploadedCover($old, $newCover);
        }
        return Response::json(['affected' => $affected]);
    }

    /** POST /api/admin/media/items/cover (multipart: id, file, deferred, discard) */
    public function uploadCover(Request $request): Response
    {
        $post = $_POST;
        $id = (int) ($post['id'] ?? $request->int('id', 0));
        if ($id <= 0) {
            return Response::error('无效的 id', 400);
        }
        $dir = $this->thumbDirName();
        $discard = (string) ($post['discard'] ?? '');
        if ($discard !== '') {
            $prefix = 'thumb:/' . $dir . '/cover-' . $id . '-';
            $name = substr($discard, strlen($prefix));
            if (!str_starts_with($discard, $prefix) || $name === '' || str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, ':')) {
                return Response::error('无效的暂存封面', 400);
            }
            $this->removeUploadedCover($discard, null);
            return Response::json(null);
        }
        $item = $this->service()->item($id);
        if ($item === null) {
            return Response::error('record not found', 404);
        }
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? 1) !== 0 || !is_file((string) ($file['tmp_name'] ?? ''))) {
            return Response::error('缺少 file 文件参数', 400);
        }
        if ((int) ($file['size'] ?? 0) > 8 * 1024 * 1024) {
            return Response::error('图片过大（上限 8MB）', 400);
        }
        $data = (string) file_get_contents((string) $file['tmp_name']);
        if ($data === '' || strlen($data) > 8 * 1024 * 1024) {
            return Response::error('图片为空或超过 8MB', 400);
        }
        $ext = self::coverExt($data);
        if ($ext === '') {
            return Response::error('不支持的图片格式（仅支持 jpg / png / gif / webp）', 400);
        }
        $name = 'cover-' . $id . '-' . time() . '-' . bin2hex(random_bytes(4)) . $ext;
        $root = $this->app->config->dataDir . DIRECTORY_SEPARATOR . $dir;
        if (!is_dir($root) && !@mkdir($root, 0777, true) && !is_dir($root)) {
            return Response::error('failed to create cover directory', 500);
        }
        if (@file_put_contents($root . DIRECTORY_SEPARATOR . $name, $data) === false) {
            return Response::error('failed to save cover', 500);
        }
        $cover = 'thumb:/' . $dir . '/' . $name;
        if (($post['deferred'] ?? '') === 'true') {
            return Response::json(['cover' => $cover]);
        }
        $old = (string) ($item['cover'] ?? '');
        $this->service()->updateItem($id, ['cover' => $cover]);
        $this->removeUploadedCover($old, $cover);
        return Response::json(['cover' => $cover]);
    }

    private function thumbDirName(): string
    {
        $dir = trim((string) $this->app->settings->get('media_thumbnail_path', '/imgs'), '/');
        return $dir !== '' ? $dir : 'imgs';
    }

    public static function coverExt(string $data): string
    {
        if (str_starts_with($data, "\xFF\xD8\xFF")) {
            return '.jpg';
        }
        if (str_starts_with($data, "\x89PNG\r\n\x1A\n")) {
            return '.png';
        }
        if (str_starts_with($data, 'GIF87a') || str_starts_with($data, 'GIF89a')) {
            return '.gif';
        }
        if (strlen($data) >= 12 && substr($data, 0, 4) === 'RIFF' && substr($data, 8, 4) === 'WEBP') {
            return '.webp';
        }
        return '';
    }

    private function removeUploadedCover(string $oldCover, ?string $newCover): void
    {
        if ($oldCover === '' || $oldCover === $newCover) {
            return;
        }
        $dir = $this->thumbDirName();
        $basePrefix = 'thumb:/' . $dir . '/';
        if (!str_starts_with($oldCover, $basePrefix)) {
            return;
        }
        $name = substr($oldCover, strlen($basePrefix));
        if (!str_starts_with($name, 'cover-') || $name === '' || str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, ':')) {
            return;
        }
        if ($this->service()->coverReferenced($oldCover)) {
            return;
        }
        $file = $this->app->config->dataDir . DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR . $name;
        if (is_file($file)) {
            @unlink($file);
        }
    }

    // ------------------------------------------------------------------
    // Media application keys (admin/self)
    // ------------------------------------------------------------------

    public function appkeyList(Request $request): Response
    {
        return Response::json($this->extra()->appKeys($this->uid()));
    }

    public function appkeyCreate(Request $request): Response
    {
        return Response::json($this->extra()->createAppKey($this->uid(), $request->str('name')));
    }

    public function appkeyDelete(Request $request): Response
    {
        $id = $request->int('id', 0);
        if ($id <= 0) {
            return Response::error('无效的ID', 400);
        }
        $this->extra()->deleteAppKey($this->uid(), $id);
        return Response::json(null);
    }
}
