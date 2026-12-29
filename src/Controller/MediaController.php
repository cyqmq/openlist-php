<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Fs\MediaService;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;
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
        return Response::json($row);
    }

    public function deleteScanPath(Request $request): Response
    {
        $id = $request->int('id', 0);
        if ($this->service()->scanPathById($id) === null) {
            return Response::error('record not found', 404);
        }
        $this->service()->deleteScanPath($id);
        return Response::json(null);
    }

    public function clearScanPaths(Request $request): Response
    {
        $this->service()->clearScanPaths();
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
        if ($request->param('hidden', null) !== null) {
            $d['hidden'] = $request->bool('hidden');
        }
        if ($request->param('scraped_name', $request->param('title', null)) !== null) {
            $d['scraped_name'] = $request->str('scraped_name', $request->str('title'));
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
        return Response::json(null);
    }

    /** POST /api/admin/media/delete_invalid */
    public function deleteInvalid(Request $request): Response
    {
        return Response::json(['deleted' => $this->service()->deleteInvalid()]);
    }

    /** GET /api/admin/media/export */
    public function exportData(Request $request): Response
    {
        return Response::json($this->service()->exportData());
    }

    /** POST /api/admin/media/import */
    public function importData(Request $request): Response
    {
        $data = json_decode($request->rawBody(), true);
        if (!is_array($data)) {
            return Response::error('invalid import payload', 400);
        }
        try {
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
}
