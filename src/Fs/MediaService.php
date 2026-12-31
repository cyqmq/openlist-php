<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\App;
use OpenList\Controller\StaticController;
use OpenList\Support\ExifReader;
use OpenList\Support\MediaThumbStore;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Lightweight media library for the PHP port.
 *
 * Additive SQLite tables ({prefix}media_scan_paths / media_items / media_user_data)
 * store configured scan paths, scanned media files and per-user playback state.
 * Scraping, transcoding and STRM generation are not implemented; the scan uses
 * the same virtual filesystem as the rest of the port.
 */
final class MediaService
{
    public const TYPES = ['video', 'music', 'image', 'book'];
    public const EXTENSIONS = [
        'video' => ['mp4', 'mkv', 'avi', 'mov', 'wmv', 'flv', 'webm', 'm4v', 'ts', 'mpg', 'mpeg', 'rmvb', '3gp'],
        'music' => ['mp3', 'flac', 'wav', 'aac', 'm4a', 'ogg', 'opus', 'wma', 'ape', 'alac'],
        'image' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'avif', 'tiff'],
        'book' => ['epub', 'pdf', 'mobi', 'azw3', 'txt', 'cbz', 'cbr', 'djvu'],
    ];

    private App $app;
    private \PDO $pdo;
    private string $p;

    public function __construct(App $app)
    {
        $this->app = $app;
        $this->pdo = $app->store->pdo();
        $this->p = $app->store->prefix();
        $p = $this->p;
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS "' . $p . 'media_scan_paths" (
            "id" INTEGER PRIMARY KEY AUTOINCREMENT,
            "media_type" TEXT NOT NULL,
            "name" TEXT,
            "path" TEXT NOT NULL,
            "path_merge" INTEGER DEFAULT 0,
            "merge_depth" INTEGER DEFAULT 0,
            "type_tag" TEXT DEFAULT \'\',
            "content_tags" TEXT DEFAULT \'\',
            "enable_scrape" INTEGER DEFAULT 1,
            "last_scan_at" INTEGER,
            "created_at" INTEGER,
            "updated_at" INTEGER
        )');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS "' . $p . 'media_items" (
            "id" INTEGER PRIMARY KEY AUTOINCREMENT,
            "media_type" TEXT NOT NULL,
            "scan_path_id" INTEGER NOT NULL,
            "file_name" TEXT NOT NULL,
            "file_size" INTEGER DEFAULT 0,
            "mime_type" TEXT DEFAULT \'\',
            "hidden" INTEGER DEFAULT 0,
            "title" TEXT DEFAULT \'\',
            "description" TEXT DEFAULT \'\',
            "year" INTEGER DEFAULT 0,
            "rating" REAL DEFAULT 0,
            "poster" TEXT DEFAULT \'\',
            "artist" TEXT DEFAULT \'\',
            "album" TEXT DEFAULT \'\',
            "full_path" TEXT NOT NULL UNIQUE,
            "folder_path" TEXT NOT NULL,
            "modified" INTEGER DEFAULT 0,
            "created_at" INTEGER,
            "updated_at" INTEGER
        )');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS "idx_' . $p . 'media_items_type" ON "' . $p . 'media_items"("media_type", "folder_path")');
        // Additive columns for databases created by earlier PHP builds.
        $cols = [];
        foreach ($this->pdo->query('PRAGMA table_info("' . $p . 'media_items")')->fetchAll() as $ci) {
            $cols[(string) $ci['name']] = true;
        }
        foreach (['description' => "TEXT DEFAULT ''", 'year' => 'INTEGER DEFAULT 0', 'rating' => 'REAL DEFAULT 0', 'poster' => "TEXT DEFAULT ''", 'artist' => "TEXT DEFAULT ''", 'album' => "TEXT DEFAULT ''", 'album_artist' => "TEXT DEFAULT ''", 'cover' => "TEXT DEFAULT ''", 'release_date' => "TEXT DEFAULT ''", 'genre' => "TEXT DEFAULT ''", 'plot' => "TEXT DEFAULT ''", 'series_name' => "TEXT DEFAULT ''", 'season_number' => 'INTEGER DEFAULT 0', 'episode_number' => 'INTEGER DEFAULT 0', 'episode_title' => "TEXT DEFAULT ''"] as $col => $decl) {
            if (!isset($cols[$col])) {
                try {
                    $this->pdo->exec('ALTER TABLE "' . $p . 'media_items" ADD COLUMN "' . $col . '" ' . $decl);
                } catch (\Throwable) {
                }
            }
        }
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS "' . $p . 'media_user_data" (
            "user_id" INTEGER NOT NULL,
            "item_id" INTEGER NOT NULL,
            "playback_position_ticks" INTEGER DEFAULT 0,
            "play_count" INTEGER DEFAULT 0,
            "is_favorite" INTEGER DEFAULT 0,
            "played" INTEGER DEFAULT 0,
            "rating" INTEGER DEFAULT 0,
            "updated_at" INTEGER,
            PRIMARY KEY ("user_id", "item_id")
        )');
        $udCols = [];
        foreach ($this->pdo->query('PRAGMA table_info("' . $p . 'media_user_data")')->fetchAll() as $ci) {
            $udCols[(string) $ci['name']] = true;
        }
        if (!isset($udCols['rating'])) {
            try {
                $this->pdo->exec('ALTER TABLE "' . $p . 'media_user_data" ADD COLUMN "rating" INTEGER DEFAULT 0');
            } catch (\Throwable) {
            }
        }
    }

    private static function normalizeType(string $type): string
    {
        return in_array($type, self::TYPES, true) ? $type : '';
    }

    private function formatPath(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'media_type' => (string) $r['media_type'],
            'name' => (string) $r['name'],
            'path' => (string) $r['path'],
            'path_merge' => (bool) ($r['path_merge'] ?? false),
            'merge_depth' => (int) ($r['merge_depth'] ?? 0),
            'type_tag' => (string) ($r['type_tag'] ?? ''),
            'content_tags' => (string) ($r['content_tags'] ?? ''),
            'enable_scrape' => (bool) ($r['enable_scrape'] ?? true),
            'last_scan_at' => !empty($r['last_scan_at']) ? Util::rfc3339((int) $r['last_scan_at']) : null,
            'created_at' => Util::rfc3339((int) ($r['created_at'] ?? 0)),
            'updated_at' => Util::rfc3339((int) ($r['updated_at'] ?? 0)),
        ];
    }

    private function formatItem(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'media_type' => (string) $r['media_type'],
            'scan_path_id' => (int) $r['scan_path_id'],
            'file_name' => (string) $r['file_name'],
            'file_size' => (int) $r['file_size'],
            'mime_type' => (string) $r['mime_type'],
            'hidden' => (bool) $r['hidden'],
            'scraped_name' => (string) ($r['title'] ?? ''),
            'title' => (string) ($r['title'] ?? ''),
            'description' => (string) ($r['description'] ?? ''),
            'year' => (int) ($r['year'] ?? 0),
            'rating' => (float) ($r['rating'] ?? 0),
            'poster' => (string) ($r['poster'] ?? ''),
            'artist' => (string) ($r['artist'] ?? ''),
            'album' => (string) ($r['album'] ?? ''),
            'album_name' => (string) ($r['album'] ?? ''),
            'album_artist' => (string) ($r['album_artist'] ?? ''),
            'cover' => (string) ($r['cover'] ?? ''),
            'release_date' => (string) ($r['release_date'] ?? ''),
            'genre' => (string) ($r['genre'] ?? ''),
            'plot' => (string) ($r['plot'] ?? ''),
            'series_name' => (string) ($r['series_name'] ?? ''),
            'season_number' => (int) ($r['season_number'] ?? 0),
            'episode_number' => (int) ($r['episode_number'] ?? 0),
            'episode_title' => (string) ($r['episode_title'] ?? ''),
            'full_path' => (string) $r['full_path'],
            'folder_path' => (string) $r['folder_path'],
            'modified' => Util::rfc3339((int) ($r['modified'] ?? 0)),
            'created_at' => Util::rfc3339((int) ($r['created_at'] ?? 0)),
            'updated_at' => Util::rfc3339((int) ($r['updated_at'] ?? 0)),
            'is_folder' => false,
        ];
    }

    /** @return array<int,array<string,mixed>> */
    public function scanPaths(?string $mediaType = null): array
    {
        $sql = 'SELECT * FROM "' . $this->p . 'media_scan_paths"';
        $params = [];
        if ($mediaType !== null && $mediaType !== '') {
            $sql .= ' WHERE "media_type" = ?';
            $params[] = $mediaType;
        }
        $sql .= ' ORDER BY "id" ASC';
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return array_map(fn (array $r): array => $this->formatPath($r), $st->fetchAll());
    }

    public function scanPathById(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'media_scan_paths" WHERE "id" = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r === false ? null : $this->formatPath($r);
    }

    /** @param array<string,mixed> $d */
    public function createScanPath(array $d): array
    {
        $type = self::normalizeType((string) ($d['media_type'] ?? ''));
        if ($type === '') {
            throw new \InvalidArgumentException('invalid media_type');
        }
        $path = Path::fixAndClean((string) ($d['path'] ?? '/'));
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            $name = $path;
        }
        $now = time();
        $st = $this->pdo->prepare('INSERT INTO "' . $this->p . 'media_scan_paths" ("media_type","name","path","path_merge","merge_depth","type_tag","content_tags","enable_scrape","created_at","updated_at") VALUES (?,?,?,?,?,?,?,?,?,?)');
        $st->execute([
            $type, $name, $path,
            !empty($d['path_merge']) ? 1 : 0,
            max(0, min(16, (int) ($d['merge_depth'] ?? 0))),
            (string) ($d['type_tag'] ?? ''),
            (string) ($d['content_tags'] ?? ''),
            array_key_exists('enable_scrape', $d) && !$d['enable_scrape'] ? 0 : 1,
            $now, $now,
        ]);
        return $this->scanPathById((int) $this->pdo->lastInsertId()) ?? [];
    }

    /** @param array<string,mixed> $d */
    public function updateScanPath(int $id, array $d): ?array
    {
        if ($this->scanPathById($id) === null) {
            return null;
        }
        $st = $this->pdo->prepare('UPDATE "' . $this->p . 'media_scan_paths" SET "name" = ?, "path" = ?, "path_merge" = ?, "merge_depth" = ?, "type_tag" = ?, "content_tags" = ?, "enable_scrape" = ?, "updated_at" = ? WHERE "id" = ?');
        $st->execute([
            trim((string) ($d['name'] ?? '')),
            Path::fixAndClean((string) ($d['path'] ?? '/')),
            !empty($d['path_merge']) ? 1 : 0,
            max(0, min(16, (int) ($d['merge_depth'] ?? 0))),
            (string) ($d['type_tag'] ?? ''),
            (string) ($d['content_tags'] ?? ''),
            array_key_exists('enable_scrape', $d) && !$d['enable_scrape'] ? 0 : 1,
            time(), $id,
        ]);
        return $this->scanPathById($id);
    }

    public function deleteScanPath(int $id, bool $deleteItems = true): void
    {
        if ($deleteItems) {
            $this->pdo->prepare('DELETE FROM "' . $this->p . 'media_items" WHERE "scan_path_id" = ?')->execute([$id]);
        }
        $this->pdo->prepare('DELETE FROM "' . $this->p . 'media_scan_paths" WHERE "id" = ?')->execute([$id]);
    }

    public function clearScanPaths(): void
    {
        $this->pdo->exec('DELETE FROM "' . $this->p . 'media_items"');
        $this->pdo->exec('DELETE FROM "' . $this->p . 'media_scan_paths"');
    }

    public function clearItems(): void
    {
        $this->pdo->exec('DELETE FROM "' . $this->p . 'media_items"');
    }

    /**
     * Recursively scan configured paths synchronously.
     *
     * @return array{total:int,paths:int,scanned:int}
     */
    public function scan(?string $mediaType = null, ?int $scanPathId = null): array
    {
        $paths = $this->scanPaths($mediaType);
        if ($scanPathId !== null && $scanPathId > 0) {
            $paths = array_values(array_filter(
                $paths,
                static fn (array $sp): bool => (int) ($sp['id'] ?? 0) === $scanPathId
            ));
        }
        $totalScanned = 0;
        foreach ($paths as $sp) {
            $id = (int) $sp['id'];
            $type = (string) $sp['media_type'];
            $allowed = array_flip(self::EXTENSIONS[$type] ?? []);
            $found = [];
            $walk = function (string $dir) use (&$walk, $allowed, &$found): void {
                try {
                    $objs = $this->app->fs->rawList($dir);
                } catch (\Throwable) {
                    return;
                }
                foreach ($objs as $obj) {
                    $child = Path::join($dir, $obj->name);
                    if ($obj->isDir) {
                        $walk($child);
                        continue;
                    }
                    $ext = Path::ext($obj->name);
                    if (isset($allowed[$ext])) {
                        $found[$child] = ['name' => $obj->name, 'size' => (int) $obj->size, 'modified' => (int) $obj->modified];
                    }
                }
            };
            $walk((string) $sp['path']);
            ksort($found);
            $now = time();
            $typeTag = (string) ($sp['type_tag'] ?? '');
            $tvTag = self::isTvTypeTag($typeTag);
            $fallbackSeries = trim((string) ($sp['name'] ?? ''));
            if ($fallbackSeries === '') {
                $fallbackSeries = Path::base((string) $sp['path']);
            }
            $rootPath = rtrim((string) $sp['path'], '/');
            if ($rootPath === '') {
                $rootPath = '/';
            }
            $metaByPath = [];
            if ($type === 'video') {
                foreach ($found as $full => $f) {
                    $rel = str_starts_with((string) $full, $rootPath . '/')
                        ? substr((string) $full, strlen($rootPath) + 1)
                        : (string) $f['name'];
                    $metaByPath[$full] = self::inferEpisode($rel, (string) $f['name'], $typeTag, $fallbackSeries);
                }
                if ($tvTag) {
                    // Explicitly tagged TV libraries treat every video as an episode.
                    // Files without an episode marker get sequential numbers per series/season.
                    $used = [];
                    foreach ($metaByPath as $meta) {
                        if ($meta['episode_number'] > 0) {
                            $used[$meta['series_name'] . "\x1f" . $meta['season_number']][$meta['episode_number']] = true;
                        }
                    }
                    foreach ($metaByPath as &$meta) {
                        if ($meta['series_name'] === '') {
                            $meta['series_name'] = $fallbackSeries;
                        }
                        if ($meta['season_number'] <= 0) {
                            $meta['season_number'] = 1;
                        }
                        if ($meta['episode_number'] <= 0) {
                            $key = $meta['series_name'] . "\x1f" . $meta['season_number'];
                            $n = 1;
                            while (isset($used[$key][$n])) {
                                $n++;
                            }
                            $used[$key][$n] = true;
                            $meta['episode_number'] = $n;
                        }
                    }
                    unset($meta);
                }
            }
            $upsert = $this->pdo->prepare('INSERT INTO "' . $this->p . 'media_items" ("media_type","scan_path_id","file_name","file_size","mime_type","hidden","title","series_name","season_number","episode_number","episode_title","full_path","folder_path","modified","created_at","updated_at") VALUES (?,?,?,?,?,0,?,?,?,?,?,?,?,?,?,?)
                ON CONFLICT("full_path") DO UPDATE SET "media_type"=excluded."media_type","scan_path_id"=excluded."scan_path_id","file_name"=excluded."file_name","file_size"=excluded."file_size","mime_type"=excluded."mime_type","title"=excluded."title","series_name"=excluded."series_name","season_number"=excluded."season_number","episode_number"=excluded."episode_number","episode_title"=excluded."episode_title","folder_path"=excluded."folder_path","modified"=excluded."modified","updated_at"=excluded."updated_at"');
            foreach ($found as $full => $f) {
                $stem = (string) preg_replace('/\.[^.]+$/', '', $f['name']);
                $meta = $metaByPath[$full] ?? ['series_name' => '', 'season_number' => 0, 'episode_number' => 0, 'episode_title' => ''];
                $title = ($meta['episode_number'] > 0 && $meta['episode_title'] !== '') ? $meta['episode_title'] : $stem;
                $upsert->execute([$type, $id, $f['name'], $f['size'], StaticController::mimeType($f['name']), $title, $meta['series_name'], $meta['season_number'], $meta['episode_number'], $meta['episode_title'], $full, Path::dir($full), $f['modified'], $now, $now]);
            }
            // Remove items under this scan path that no longer exist.
            $existing = $this->pdo->prepare('SELECT "id","full_path" FROM "' . $this->p . 'media_items" WHERE "scan_path_id" = ?');
            $existing->execute([$id]);
            $del = $this->pdo->prepare('DELETE FROM "' . $this->p . 'media_items" WHERE "id" = ?');
            foreach ($existing->fetchAll() as $row) {
                if (!isset($found[(string) $row['full_path']])) {
                    $del->execute([(int) $row['id']]);
                }
            }
            $this->pdo->prepare('UPDATE "' . $this->p . 'media_scan_paths" SET "last_scan_at" = ?, "updated_at" = ? WHERE "id" = ?')->execute([$now, $now, $id]);
            $totalScanned += count($found);
        }
        return ['total' => $this->countItems(null), 'paths' => count($paths), 'scanned' => $totalScanned];
    }

    /** True when a scan path's type_tag marks the library as TV/series. */
    public static function isTvTypeTag(string $tag): bool
    {
        if (trim($tag) === '') {
            return false;
        }
        $tokens = preg_split('/[^a-z0-9]+/', strtolower($tag)) ?: [];
        foreach ($tokens as $tok) {
            if (in_array($tok, ['tv', 'series', 'tvshow', 'tvshows', 'anime'], true)) {
                return true;
            }
        }
        return false;
    }

    private static function seasonFromSegment(string $seg): ?int
    {
        $seg = trim($seg);
        if ($seg === '') {
            return null;
        }
        if (preg_match('/^(?:season|series|s)[ ._-]*(\d{1,3})$/i', $seg, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/第\s*([0-9]+|[零〇一二两三四五六七八九十]+)\s*季/u', $seg, $m)) {
            $n = self::cnNumberToInt((string) $m[1]);
            return $n > 0 ? $n : null;
        }
        return null;
    }

    private static function cnNumberToInt(string $s): int
    {
        $s = trim($s);
        if ($s === '') {
            return 0;
        }
        if (ctype_digit($s)) {
            return (int) $s;
        }
        $digits = ['零' => 0, '〇' => 0, '一' => 1, '二' => 2, '两' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9];
        if ($s === '十') {
            return 10;
        }
        if (str_contains($s, '十')) {
            [$a, $b] = explode('十', $s, 2);
            $tens = $a === '' ? 1 : ($digits[$a] ?? 0);
            $ones = $b === '' ? 0 : ($digits[$b] ?? 0);
            return $tens * 10 + $ones;
        }
        return $digits[$s] ?? 0;
    }

    /**
     * Infer TV episode metadata from a file path relative to the scan root.
     * Recognises S01E02 / s1e2, 1x02, Season 1 + Episode 2, 第1季/第1集 and
     * My Show - S01E02 - Title names. Without a marker, only a TV-tagged scan
     * path yields a (zero-numbered) episode so the scanner can number it.
     *
     * @return array{series_name:string,season_number:int,episode_number:int,episode_title:string}
     */
    public static function inferEpisode(string $relativePath, string $fileName, string $typeTag = '', string $fallbackSeries = ''): array
    {
        $empty = ['series_name' => '', 'season_number' => 0, 'episode_number' => 0, 'episode_title' => ''];
        $tvTag = self::isTvTypeTag($typeTag);
        $rel = ltrim(str_replace('\\', '/', $relativePath), '/');
        if ($rel === '') {
            $rel = $fileName;
        }
        $segments = array_values(array_filter(explode('/', $rel), static fn (string $s): bool => $s !== ''));
        if ($segments !== []) {
            array_pop($segments); // drop the file name
        }
        $dirs = $segments;
        $stem = (string) preg_replace('/\.[^.]+$/', '', $fileName);

        $folderSeason = 0;
        $seasonDirIndex = -1;
        foreach ($dirs as $i => $d) {
            $season = self::seasonFromSegment($d);
            if ($season !== null) {
                $folderSeason = $season;
                $seasonDirIndex = $i;
            }
        }
        $seriesDir = '';
        if ($seasonDirIndex > 0) {
            $seriesDir = trim($dirs[$seasonDirIndex - 1]);
        } elseif ($dirs !== []) {
            $seriesDir = trim($dirs[count($dirs) - 1]);
        }
        if ($seriesDir === '') {
            $seriesDir = trim($fallbackSeries);
        }

        $season = 0;
        $episode = 0;
        $title = '';
        $prefix = '';
        if (preg_match('/(?<![A-Za-z0-9])[Ss](\d{1,2})[ ._-]*[Ee](\d{1,3})(?![0-9])/', $stem, $m, PREG_OFFSET_CAPTURE)) {
            $full = (string) $m[0][0];
            $start = (int) $m[0][1];
            $season = (int) $m[1][0];
            $episode = (int) $m[2][0];
            $prefix = substr($stem, 0, $start);
            $title = substr($stem, $start + strlen($full));
        } elseif (preg_match('/(?<![A-Za-z0-9])(\d{1,2})[xX](\d{1,3})(?![0-9])/', $stem, $m, PREG_OFFSET_CAPTURE)) {
            $full = (string) $m[0][0];
            $start = (int) $m[0][1];
            $season = (int) $m[1][0];
            $episode = (int) $m[2][0];
            $prefix = substr($stem, 0, $start);
            $title = substr($stem, $start + strlen($full));
        } else {
            $fileSeason = self::seasonFromSegment($stem);
            if (preg_match('/第\s*([0-9]+|[零〇一二两三四五六七八九十]+)\s*[集话話]/u', $stem, $m, PREG_OFFSET_CAPTURE)) {
                $episode = self::cnNumberToInt((string) $m[1][0]);
                $prefix = substr($stem, 0, (int) $m[0][1]);
                $title = substr($stem, (int) $m[0][1] + strlen((string) $m[0][0]));
            } elseif (preg_match('/(?:^|[^A-Za-z0-9])episode[ ._-]*(\d{1,3})(?![0-9])/i', $stem, $m, PREG_OFFSET_CAPTURE)) {
                $episode = (int) $m[1][0];
                $prefix = substr($stem, 0, (int) $m[0][1]);
                $title = substr($stem, (int) $m[0][1] + strlen((string) $m[0][0]));
            } elseif (preg_match('/(?:^|[^A-Za-z0-9])ep[ ._-]*(\d{1,3})(?![0-9])/i', $stem, $m, PREG_OFFSET_CAPTURE)) {
                $episode = (int) $m[1][0];
                $prefix = substr($stem, 0, (int) $m[0][1]);
                $title = substr($stem, (int) $m[0][1] + strlen((string) $m[0][0]));
            }
            if ($episode > 0) {
                $season = $fileSeason !== null ? $fileSeason : ($folderSeason > 0 ? $folderSeason : 1);
            }
        }

        if ($episode <= 0) {
            if (!$tvTag) {
                return $empty;
            }
            return [
                'series_name' => $seriesDir !== '' ? $seriesDir : trim($fallbackSeries),
                'season_number' => $folderSeason > 0 ? $folderSeason : 1,
                'episode_number' => 0,
                'episode_title' => '',
            ];
        }

        $prefixClean = trim((string) preg_replace('/^[\s._-]+|[\s._-]+$/u', '', $prefix));
        $titleClean = trim((string) preg_replace('/^[\s._-]+|[\s._-]+$/u', '', $title));
        $seriesName = $prefixClean !== '' ? $prefixClean : $seriesDir;
        if ($seriesName === '') {
            $seriesName = trim($fallbackSeries);
        }
        if ($seriesName === '') {
            $seriesName = 'Unknown Series';
        }
        return [
            'series_name' => $seriesName,
            'season_number' => max(0, $season),
            'episode_number' => $episode,
            'episode_title' => $titleClean,
        ];
    }

    public function countItems(?string $mediaType): int
    {
        $sql = 'SELECT COUNT(*) FROM "' . $this->p . 'media_items" WHERE "hidden" = 0';
        $params = [];
        if ($mediaType !== null && $mediaType !== '') {
            $sql .= ' AND "media_type" = ?';
            $params[] = $mediaType;
        }
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return (int) $st->fetchColumn();
    }

    /**
     * @return array{content:array<int,array<string,mixed>>,total:int}
     */
    public function items(?string $mediaType = null, int $page = 1, int $pageSize = 40, string $keyword = '', int $scanPathId = 0, string $folderPath = '', bool $includeHidden = false): array
    {
        $page = max(1, $page);
        $pageSize = max(1, min(200, $pageSize));
        $where = [];
        $params = [];
        if (!$includeHidden) {
            $where[] = '"hidden" = 0';
        }
        if ($mediaType !== null && $mediaType !== '') {
            $where[] = '"media_type" = ?';
            $params[] = $mediaType;
        }
        if ($scanPathId > 0) {
            $where[] = '"scan_path_id" = ?';
            $params[] = $scanPathId;
        }
        if ($folderPath !== '') {
            $where[] = '"folder_path" = ?';
            $params[] = $folderPath;
        }
        if ($keyword !== '') {
            $where[] = '("file_name" LIKE ? OR "title" LIKE ?)';
            $params[] = '%' . $keyword . '%';
            $params[] = '%' . $keyword . '%';
        }
        $w = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $countSt = $this->pdo->prepare('SELECT COUNT(*) FROM "' . $this->p . 'media_items"' . $w);
        $countSt->execute($params);
        $total = (int) $countSt->fetchColumn();
        $offset = ($page - 1) * $pageSize;
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'media_items"' . $w . ' ORDER BY "title" COLLATE NOCASE ASC, "id" ASC LIMIT ' . $pageSize . ' OFFSET ' . $offset);
        $st->execute($params);
        return ['content' => array_map(fn (array $r): array => $this->formatItem($r), $st->fetchAll()), 'total' => $total];
    }

    /**
     * All visible (non-hidden by default) media items without paging.
     *
     * @return array<int,array<string,mixed>>
     */
    public function allItems(?string $mediaType = null, int $scanPathId = 0, bool $includeHidden = false, string $folderPath = ''): array
    {
        $where = [];
        $params = [];
        if (!$includeHidden) {
            $where[] = '"hidden" = 0';
        }
        if ($mediaType !== null && $mediaType !== '') {
            $where[] = '"media_type" = ?';
            $params[] = $mediaType;
        }
        if ($scanPathId > 0) {
            $where[] = '"scan_path_id" = ?';
            $params[] = $scanPathId;
        }
        if ($folderPath !== '') {
            $where[] = '"folder_path" = ?';
            $params[] = $folderPath;
        }
        $w = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'media_items"' . $w . ' ORDER BY "title" COLLATE NOCASE ASC, "id" ASC');
        $st->execute($params);
        return array_map(fn (array $r): array => $this->formatItem($r), $st->fetchAll());
    }

    /**
     * Episodes (video items carrying TV metadata), ordered by series/season/episode.
     *
     * @return array<int,array<string,mixed>>
     */
    public function episodes(?string $seriesName = null, ?int $season = null, bool $includeHidden = false): array
    {
        $where = ['"media_type" = \'video\'', '"episode_number" > 0', 'TRIM("series_name") <> \'\''];
        $params = [];
        if (!$includeHidden) {
            $where[] = '"hidden" = 0';
        }
        if ($seriesName !== null) {
            $where[] = 'TRIM("series_name") = ?';
            $params[] = trim($seriesName);
        }
        if ($season !== null) {
            $where[] = '"season_number" = ?';
            $params[] = (int) $season;
        }
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'media_items" WHERE ' . implode(' AND ', $where)
            . ' ORDER BY TRIM("series_name") COLLATE NOCASE ASC, "season_number" ASC, "episode_number" ASC, "file_name" ASC, "id" ASC');
        $st->execute($params);
        return array_map(fn (array $r): array => $this->formatItem($r), $st->fetchAll());
    }

    /**
     * Aggregate TV series from episode rows.
     *
     * @return array<int,array<string,mixed>>
     */
    public function seriesList(bool $includeHidden = false): array
    {
        $where = ['"media_type" = \'video\'', '"episode_number" > 0', 'TRIM("series_name") <> \'\''];
        if (!$includeHidden) {
            $where[] = '"hidden" = 0';
        }
        $sql = 'SELECT TRIM("series_name") AS series_name, COUNT(*) AS episode_count, COUNT(DISTINCT "season_number") AS season_count,'
            . ' MAX("cover") AS cover, MAX("poster") AS poster, MAX("year") AS year, MAX("rating") AS rating,'
            . ' MAX("plot") AS plot, MAX("description") AS description, MAX("genre") AS genre,'
            . ' MAX("scan_path_id") AS scan_path_id, MIN("created_at") AS created_at, MAX("updated_at") AS updated_at'
            . ' FROM "' . $this->p . 'media_items" WHERE ' . implode(' AND ', $where)
            . ' GROUP BY TRIM("series_name") ORDER BY TRIM("series_name") COLLATE NOCASE ASC, TRIM("series_name") ASC';
        $out = [];
        foreach ($this->pdo->query($sql)->fetchAll() as $r) {
            $cover = trim((string) ($r['cover'] ?? ''));
            if ($cover === '') {
                $cover = trim((string) ($r['poster'] ?? ''));
            }
            $plot = trim((string) ($r['plot'] ?? ''));
            if ($plot === '') {
                $plot = trim((string) ($r['description'] ?? ''));
            }
            $out[] = [
                'series_name' => (string) $r['series_name'],
                'episode_count' => (int) ($r['episode_count'] ?? 0),
                'season_count' => (int) ($r['season_count'] ?? 0),
                'cover' => $cover,
                'year' => (int) ($r['year'] ?? 0),
                'rating' => (float) ($r['rating'] ?? 0),
                'plot' => $plot,
                'genre' => (string) ($r['genre'] ?? ''),
                'scan_path_id' => (int) ($r['scan_path_id'] ?? 0),
                'created_at' => !empty($r['created_at']) ? Util::rfc3339((int) $r['created_at']) : null,
                'updated_at' => !empty($r['updated_at']) ? Util::rfc3339((int) $r['updated_at']) : null,
            ];
        }
        return $out;
    }

    /**
     * Aggregate seasons for a series from episode rows.
     *
     * @return array<int,array<string,mixed>>
     */
    public function seasonList(string $seriesName, bool $includeHidden = false): array
    {
        $where = ['"media_type" = \'video\'', '"episode_number" > 0', 'TRIM("series_name") = ?'];
        $params = [trim($seriesName)];
        if (!$includeHidden) {
            $where[] = '"hidden" = 0';
        }
        $sql = 'SELECT "season_number", COUNT(*) AS episode_count, MAX("cover") AS cover, MAX("poster") AS poster,'
            . ' MAX("year") AS year, MAX("plot") AS plot, MAX("description") AS description, MIN("created_at") AS created_at'
            . ' FROM "' . $this->p . 'media_items" WHERE ' . implode(' AND ', $where)
            . ' GROUP BY "season_number" ORDER BY "season_number" ASC';
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $cover = trim((string) ($r['cover'] ?? ''));
            if ($cover === '') {
                $cover = trim((string) ($r['poster'] ?? ''));
            }
            $plot = trim((string) ($r['plot'] ?? ''));
            if ($plot === '') {
                $plot = trim((string) ($r['description'] ?? ''));
            }
            $out[] = [
                'season_number' => (int) ($r['season_number'] ?? 0),
                'episode_count' => (int) ($r['episode_count'] ?? 0),
                'cover' => $cover,
                'year' => (int) ($r['year'] ?? 0),
                'plot' => $plot,
                'created_at' => !empty($r['created_at']) ? Util::rfc3339((int) $r['created_at']) : null,
            ];
        }
        return $out;
    }

    public function item(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'media_items" WHERE "id" = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r === false ? null : $this->formatItem($r);
    }

    public function updateItem(int $id, array $d): ?array
    {
        if ($this->item($id) === null) {
            return null;
        }
        $sets = [];
        $params = [];
        $fields = [
            'hidden' => null, 'title' => 'scraped_name', 'description' => null, 'year' => null, 'rating' => null,
            'poster' => null, 'artist' => null, 'album' => null, 'album_artist' => null, 'cover' => null,
            'release_date' => null, 'genre' => null, 'plot' => null,
            'series_name' => null, 'season_number' => null, 'episode_number' => null, 'episode_title' => null,
        ];
        foreach ($fields as $col => $alias) {
            $key = null;
            if (array_key_exists($col, $d)) {
                $key = $col;
            } elseif ($alias !== null && array_key_exists($alias, $d)) {
                $key = $alias;
            }
            if ($key === null) {
                continue;
            }
            $sets[] = '"' . $col . '" = ?';
            if ($col === 'hidden') {
                $params[] = !empty($d[$key]) ? 1 : 0;
            } elseif (in_array($col, ['season_number', 'episode_number'], true)) {
                $params[] = (int) $d[$key];
            } elseif (in_array($col, ['year', 'rating'], true)) {
                $params[] = $d[$key];
            } else {
                $params[] = (string) $d[$key];
            }
        }
        if ($sets !== []) {
            $sets[] = '"updated_at" = ?';
            $params[] = time();
            $params[] = $id;
            $this->pdo->prepare('UPDATE "' . $this->p . 'media_items" SET ' . implode(', ', $sets) . ' WHERE "id" = ?')->execute($params);
        }
        return $this->item($id);
    }

    /**
     * Aggregate music albums by (album, album_artist).
     *
     * @return array{content:array<int,array<string,mixed>>,total:int}
     */
    public function albums(int $page = 1, int $pageSize = 40, string $keyword = '', int $scanPathId = 0, ?string $albumArtist = null, bool $includeHidden = false): array
    {
        $page = max(1, $page);
        $pageSize = max(1, min(200, $pageSize));
        $where = ['"media_type" = \'music\''];
        $params = [];
        if (!$includeHidden) {
            $where[] = '"hidden" = 0';
        }
        if ($scanPathId > 0) {
            $where[] = '"scan_path_id" = ?';
            $params[] = $scanPathId;
        }
        if ($albumArtist !== null) {
            if ($albumArtist === '') {
                $where[] = '("album_artist" = \'\' OR "album_artist" IS NULL)';
            } else {
                $where[] = '"album_artist" = ?';
                $params[] = $albumArtist;
            }
        }
        if ($keyword !== '') {
            $where[] = '("album" LIKE ? OR "album_artist" LIKE ? OR "title" LIKE ?)';
            array_push($params, '%' . $keyword . '%', '%' . $keyword . '%', '%' . $keyword . '%');
        }
        $w = ' WHERE ' . implode(' AND ', $where);
        $countSt = $this->pdo->prepare('SELECT COUNT(*) FROM (SELECT 1 FROM "' . $this->p . 'media_items"' . $w . ' GROUP BY "album", "album_artist") t');
        $countSt->execute($params);
        $total = (int) $countSt->fetchColumn();
        $offset = ($page - 1) * $pageSize;
        $sql = 'SELECT "album" AS album_name, "album_artist", MAX("cover") AS cover, MAX("release_date") AS release_date,'
            . ' COUNT(*) AS track_count, MAX("scan_path_id") AS scan_path_id'
            . ' FROM "' . $this->p . 'media_items"' . $w
            . ' GROUP BY "album", "album_artist" ORDER BY "album" ASC, "album_artist" ASC LIMIT ' . $pageSize . ' OFFSET ' . $offset;
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[] = [
                'album_name' => (string) ($r['album_name'] ?? ''),
                'album_artist' => (string) ($r['album_artist'] ?? ''),
                'cover' => (string) ($r['cover'] ?? ''),
                'release_date' => (string) ($r['release_date'] ?? ''),
                'track_count' => (int) ($r['track_count'] ?? 0),
                'scan_path_id' => (int) ($r['scan_path_id'] ?? 0),
            ];
        }
        return ['content' => $out, 'total' => $total];
    }

    /**
     * Aggregate music artists by album_artist.
     *
     * @return array{content:array<int,array<string,mixed>>,total:int}
     */
    public function artists(int $page = 1, int $pageSize = 40, string $keyword = '', int $scanPathId = 0, bool $includeHidden = false): array
    {
        $page = max(1, $page);
        $pageSize = max(1, min(200, $pageSize));
        $where = ['"media_type" = \'music\''];
        $params = [];
        if (!$includeHidden) {
            $where[] = '"hidden" = 0';
        }
        if ($scanPathId > 0) {
            $where[] = '"scan_path_id" = ?';
            $params[] = $scanPathId;
        }
        if ($keyword !== '') {
            $where[] = '"album_artist" LIKE ?';
            $params[] = '%' . $keyword . '%';
        }
        $w = ' WHERE ' . implode(' AND ', $where);
        $countSt = $this->pdo->prepare('SELECT COUNT(*) FROM (SELECT 1 FROM "' . $this->p . 'media_items"' . $w . ' GROUP BY "album_artist") t');
        $countSt->execute($params);
        $total = (int) $countSt->fetchColumn();
        $offset = ($page - 1) * $pageSize;
        $sql = 'SELECT "album_artist" AS artist, COUNT(DISTINCT "album") AS album_count, COUNT(*) AS track_count,'
            . ' MAX("cover") AS cover, MAX("scan_path_id") AS scan_path_id'
            . ' FROM "' . $this->p . 'media_items"' . $w
            . ' GROUP BY "album_artist" ORDER BY "album_artist" ASC LIMIT ' . $pageSize . ' OFFSET ' . $offset;
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[] = [
                'artist' => (string) ($r['artist'] ?? ''),
                'album_count' => (int) ($r['album_count'] ?? 0),
                'track_count' => (int) ($r['track_count'] ?? 0),
                'cover' => (string) ($r['cover'] ?? ''),
                'scan_path_id' => (int) ($r['scan_path_id'] ?? 0),
            ];
        }
        return ['content' => $out, 'total' => $total];
    }

    /** @return array<int,array<string,mixed>> */
    public function albumItems(string $albumName, string $albumArtist, int $scanPathId = 0, bool $includeHidden = true): array
    {
        $where = ['"media_type" = \'music\''];
        $params = [];
        if (!$includeHidden) {
            $where[] = '"hidden" = 0';
        }
        if ($albumName === '') {
            $where[] = '("album" = \'\' OR "album" IS NULL)';
        } else {
            $where[] = '"album" = ?';
            $params[] = $albumName;
        }
        if ($albumArtist === '') {
            $where[] = '("album_artist" = \'\' OR "album_artist" IS NULL)';
        } else {
            $where[] = '"album_artist" = ?';
            $params[] = $albumArtist;
        }
        if ($scanPathId > 0) {
            $where[] = '"scan_path_id" = ?';
            $params[] = $scanPathId;
        }
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'media_items" WHERE ' . implode(' AND ', $where) . ' ORDER BY "file_name" ASC, "id" ASC');
        $st->execute($params);
        return array_map(fn (array $r): array => $this->formatItem($r), $st->fetchAll());
    }

    /**
     * Batch update all tracks of an album.
     *
     * @param array<string,mixed> $patch keys: new_album_name, new_album_artist, cover, release_date, genre, plot, description
     */
    public function updateAlbum(string $albumName, string $albumArtist, int $scanPathId, array $patch): int
    {
        $items = $this->albumItems($albumName, $albumArtist, $scanPathId, true);
        $mapped = [];
        if (array_key_exists('new_album_name', $patch)) {
            $mapped['album'] = (string) $patch['new_album_name'];
        }
        if (array_key_exists('new_album_artist', $patch)) {
            $mapped['album_artist'] = (string) $patch['new_album_artist'];
        }
        foreach (['cover', 'release_date', 'genre', 'plot', 'description'] as $k) {
            if (array_key_exists($k, $patch)) {
                $mapped[$k] = (string) $patch[$k];
            }
        }
        foreach ($items as $it) {
            $this->updateItem((int) $it['id'], $mapped);
        }
        return count($items);
    }

    public function coverReferenced(string $cover): bool
    {
        if ($cover === '') {
            return false;
        }
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM "' . $this->p . 'media_items" WHERE "cover" = ?');
        $st->execute([$cover]);
        return (int) $st->fetchColumn() > 0;
    }

    public function deleteItem(int $id): void
    {
        $this->pdo->prepare('DELETE FROM "' . $this->p . 'media_items" WHERE "id" = ?')->execute([$id]);
        $this->pdo->prepare('DELETE FROM "' . $this->p . 'media_user_data" WHERE "item_id" = ?')->execute([$id]);
    }

    /** Replace scan paths/items from an exported JSON payload (preserves IDs). */
    public function importData(array $data): array
    {
        $paths = is_array($data['scan_paths'] ?? null) ? $data['scan_paths'] : [];
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('DELETE FROM "' . $this->p . 'media_items"');
            $this->pdo->exec('DELETE FROM "' . $this->p . 'media_scan_paths"');
            $ps = $this->pdo->prepare('INSERT OR REPLACE INTO "' . $this->p . 'media_scan_paths" ("id","media_type","name","path","path_merge","merge_depth","type_tag","content_tags","enable_scrape","last_scan_at","created_at","updated_at") VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($paths as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $ps->execute([
                    (int) ($p['id'] ?? 0), (string) ($p['media_type'] ?? 'video'), (string) ($p['name'] ?? ''),
                    Path::fixAndClean((string) ($p['path'] ?? '/')), !empty($p['path_merge']) ? 1 : 0,
                    (int) ($p['merge_depth'] ?? 0), (string) ($p['type_tag'] ?? ''), (string) ($p['content_tags'] ?? ''),
                    array_key_exists('enable_scrape', $p) && !$p['enable_scrape'] ? 0 : 1,
                    !empty($p['last_scan_at']) ? (int) strtotime((string) $p['last_scan_at']) : null,
                    !empty($p['created_at']) ? (int) strtotime((string) $p['created_at']) : time(),
                    !empty($p['updated_at']) ? (int) strtotime((string) $p['updated_at']) : time(),
                ]);
            }
            $is = $this->pdo->prepare('INSERT OR REPLACE INTO "' . $this->p . 'media_items" ("id","media_type","scan_path_id","file_name","file_size","mime_type","hidden","title","description","year","rating","poster","artist","album","album_artist","cover","release_date","genre","plot","series_name","season_number","episode_number","episode_title","full_path","folder_path","modified","created_at","updated_at") VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($items as $it) {
                if (!is_array($it) || empty($it['full_path'])) {
                    continue;
                }
                $is->execute([
                    (int) ($it['id'] ?? 0), (string) ($it['media_type'] ?? 'video'), (int) ($it['scan_path_id'] ?? 0),
                    (string) ($it['file_name'] ?? basename((string) $it['full_path'])), (int) ($it['file_size'] ?? 0),
                    (string) ($it['mime_type'] ?? ''), !empty($it['hidden']) ? 1 : 0,
                    (string) ($it['title'] ?? ''), (string) ($it['description'] ?? ''), (int) ($it['year'] ?? 0),
                    (float) ($it['rating'] ?? 0), (string) ($it['poster'] ?? ''), (string) ($it['artist'] ?? ''),
                    (string) ($it['album'] ?? ''), (string) ($it['album_artist'] ?? ''), (string) ($it['cover'] ?? ''),
                    (string) ($it['release_date'] ?? ''), (string) ($it['genre'] ?? ''), (string) ($it['plot'] ?? ''),
                    (string) ($it['series_name'] ?? ''), (int) ($it['season_number'] ?? 0),
                    (int) ($it['episode_number'] ?? 0), (string) ($it['episode_title'] ?? ''),
                    (string) $it['full_path'], (string) ($it['folder_path'] ?? Path::dir((string) $it['full_path'])),
                    !empty($it['modified']) ? (int) strtotime((string) $it['modified']) : time(),
                    !empty($it['created_at']) ? (int) strtotime((string) $it['created_at']) : time(),
                    !empty($it['updated_at']) ? (int) strtotime((string) $it['updated_at']) : time(),
                ]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return ['scan_paths' => count($paths), 'items' => count($items)];
    }

    /** Remove media items whose backing file no longer exists. */
    public function deleteInvalid(): int
    {
        $rows = $this->pdo->query('SELECT "id","full_path" FROM "' . $this->p . 'media_items"')->fetchAll();
        $deleted = 0;
        foreach ($rows as $row) {
            $exists = false;
            try {
                $this->app->fs->rawGet((string) $row['full_path']);
                $exists = true;
            } catch (\Throwable) {
            }
            if (!$exists) {
                $this->deleteItem((int) $row['id']);
                $deleted++;
            }
        }
        return $deleted;
    }

    /** @return array<string,mixed> */
    public function exportData(): array
    {
        $rows = [];
        $st = $this->pdo->query('SELECT * FROM "' . $this->p . 'media_items" ORDER BY "id" ASC');
        foreach ($st->fetchAll() as $r) {
            $rows[] = $this->formatItem($r);
        }
        return ['version' => 1, 'export_at' => Util::rfc3339(time()), 'scan_paths' => $this->scanPaths(), 'items' => $rows];
    }

    /** @return array<int,array{path:string,count:int}> */
    public function folders(?string $mediaType = null): array
    {
        $sql = 'SELECT "folder_path", COUNT(*) AS c FROM "' . $this->p . 'media_items" WHERE "hidden" = 0';
        $params = [];
        if ($mediaType !== null && $mediaType !== '') {
            $sql .= ' AND "media_type" = ?';
            $params[] = $mediaType;
        }
        $sql .= ' GROUP BY "folder_path" ORDER BY "folder_path" ASC';
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return array_map(static fn (array $r): array => ['path' => (string) $r['folder_path'], 'count' => (int) $r['c']], $st->fetchAll());
    }

    private function readVirtualFile(string $path): ?string
    {
        try {
            [$link] = $this->app->fs->rawLink($path, []);
        } catch (\Throwable) {
            return null;
        }
        $kind = (string) ($link['kind'] ?? '');
        if ($kind === 'local' && isset($link['path']) && is_file((string) $link['path'])) {
            return (string) @file_get_contents((string) $link['path']);
        }
        $url = (string) ($link['url'] ?? '');
        if ($url === '' || !function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($url);
        $headers = [];
        foreach ((array) ($link['headers'] ?? []) as $k => $v) {
            $headers[] = $k . ': ' . $v;
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $headers]);
        $out = curl_exec($ch);
        curl_close($ch);
        return $out === false ? null : (string) $out;
    }

    /**
     * Local NFO scraping: read sidecar <name>.nfo next to each media file and
     * update title/description/year/rating. Online metadata providers are not used.
     *
     * @return array{total:int,scraped:int}
     */
    public function scrape(?string $mediaType = null, int $scanPathId = 0): array
    {
        $items = $this->items($mediaType !== null && $mediaType !== '' ? $mediaType : null, 1, 200, '', $scanPathId, '', true)['content'];
        $scraped = 0;
        $upd = $this->pdo->prepare('UPDATE "' . $this->p . 'media_items" SET "title" = ?, "description" = ?, "year" = ?, "rating" = ?, "poster" = ?, "artist" = ?, "album" = ?, "album_artist" = ?, "cover" = ?, "release_date" = ?, "genre" = ?, "series_name" = ?, "season_number" = ?, "episode_number" = ?, "episode_title" = ?, "updated_at" = ? WHERE "id" = ?');
        $tmdbKey = trim($this->app->settings->get('media_tmdb_key', ''));
        $thumbMode = $this->thumbMode();
        $thumbPath = $this->thumbPath();
        foreach ($items as $item) {
            $full = (string) $item['full_path'];
            $nfoPath = Path::join(Path::dir($full), pathinfo((string) $item['file_name'], PATHINFO_FILENAME) . '.nfo');
            $raw = $this->readVirtualFile($nfoPath);
            $title = $desc = $poster = '';
            $year = 0;
            $rating = 0.0;
            $artist = $album = $albumArtist = '';
            $seriesName = (string) ($item['series_name'] ?? '');
            $seasonNumber = (int) ($item['season_number'] ?? 0);
            $episodeNumber = (int) ($item['episode_number'] ?? 0);
            $episodeTitle = (string) ($item['episode_title'] ?? '');
            $releaseDate = $genre = '';
            $prevCover = (string) ($item['cover'] ?? '');
            $cover = $prevCover;
            $scrapedAny = false;
            $nfoShow = '';
            $nfoSeason = '';
            $nfoEpisode = '';
            if ($raw !== null && trim($raw) !== '') {
                $prev = libxml_use_internal_errors(true);
                $dom = new \DOMDocument();
                $ok = $dom->loadXML($raw, LIBXML_NONET);
                libxml_clear_errors();
                libxml_use_internal_errors($prev);
                if ($ok) {
                    $xp = new \DOMXPath($dom);
                    $get = static function (string $name) use ($xp): string {
                        $n = $xp->query('//*[local-name()="' . $name . '"]');
                        return $n !== false && $n->length > 0 ? trim($n->item(0)->textContent) : '';
                    };
                    $title = $get('title');
                    $desc = $get('plot') !== '' ? $get('plot') : $get('outline');
                    $y = $get('year');
                    if ($y !== '' && is_numeric($y)) {
                        $year = (int) $y;
                    }
                    $rt = $get('rating');
                    if ($rt !== '' && is_numeric($rt)) {
                        $rating = (float) $rt;
                    }
                    $nfoShow = $get('showtitle');
                    $nfoSeason = $get('season');
                    $nfoEpisode = $get('episode');
                    $nfoIsEpisode = $nfoShow !== ''
                        || ($nfoSeason !== '' && is_numeric($nfoSeason))
                        || ($nfoEpisode !== '' && is_numeric($nfoEpisode));
                    if ($nfoIsEpisode) {
                        if ($nfoShow !== '') {
                            $seriesName = $nfoShow;
                        }
                        if ($nfoSeason !== '' && is_numeric($nfoSeason)) {
                            $seasonNumber = (int) $nfoSeason;
                        }
                        if ($nfoEpisode !== '' && is_numeric($nfoEpisode)) {
                            $episodeNumber = (int) $nfoEpisode;
                        }
                        if ($title !== '') {
                            $episodeTitle = $title;
                        }
                    }
                    $scrapedAny = ($title !== '' || $desc !== '' || $year > 0 || $rating > 0.0 || $nfoIsEpisode);
                }
            }
            if (!$scrapedAny && ($item['media_type'] ?? '') === 'music' && $raw === null) {
                $tags = $this->readId3Tags($full);
                if ($tags !== null) {
                    $title = $tags['title'];
                    $artist = $tags['artist'];
                    $album = $tags['album'];
                    $albumArtist = $tags['album_artist'] !== '' ? $tags['album_artist'] : $tags['artist'];
                    if ($title === '') {
                        $title = (string) $item['title'];
                    }
                    $scrapedAny = $title !== '' || $artist !== '' || $album !== '';
                }
            }
            if (!$scrapedAny && $tmdbKey !== '' && ($item['media_type'] ?? '') === 'video') {
                $tmdb = $this->fetchTmdb((string) $item['title'], $tmdbKey);
                if ($tmdb !== null) {
                    $title = $tmdb['title'];
                    $desc = $tmdb['description'];
                    $year = $tmdb['year'];
                    $rating = $tmdb['rating'];
                    $poster = $tmdb['poster'];
                    $scrapedAny = true;
                }
            }
            if (!$scrapedAny && ($item['media_type'] ?? '') === 'book') {
                $book = $this->fetchBook((string) $item['title']);
                if ($book !== null) {
                    $title = $book['title'];
                    $desc = $book['description'];
                    $year = $book['year'];
                    $rating = $book['rating'];
                    $poster = $book['poster'];
                    $artist = $book['author'];
                    $scrapedAny = $title !== '' || $desc !== '';
                }
            }
            if (!$scrapedAny && ($item['media_type'] ?? '') === 'image') {
                $bytes = $this->readVirtualFile($full);
                if ($bytes !== null && $bytes !== '') {
                    // Go's ImageScraper marks the item scraped even when it only reads the image.
                    $scrapedAny = true;
                    if (!$this->app->settings->getBool('media_skip_file_metadata', false)) {
                        $exif = ExifReader::read($bytes);
                        if (!empty($exif['taken_at'])) {
                            $releaseDate = substr((string) $exif['taken_at'], 0, 10);
                        }
                        $parts = [];
                        foreach (['camera', 'aperture', 'exposure', 'focal_length'] as $k) {
                            if (!empty($exif[$k])) {
                                $parts[] = (string) $exif[$k];
                            }
                        }
                        if (!empty($exif['iso'])) {
                            $parts[] = 'ISO' . $exif['iso'];
                        }
                        if ($parts !== []) {
                            $genre = implode(',', $parts);
                        }
                        if ($rating <= 0 && !empty($exif['rating']) && is_numeric($exif['rating'])) {
                            $rating = (float) $exif['rating'];
                        }
                    }
                    $overwriteCover = $this->app->settings->getBool('media_overwrite_cover', false);
                    if ($this->app->settings->getBool('media_store_thumbnail', false) && ($prevCover === '' || $overwriteCover)) {
                        $thumb = MediaThumbStore::makeJpegThumbnail($bytes);
                        if ($thumb !== null) {
                            $saved = MediaThumbStore::save($this->app, $thumbMode, $thumbPath, $full, 'image/jpeg', $thumb);
                            if ($saved !== '') {
                                $poster = $saved;
                                $cover = $saved;
                            }
                        }
                    }
                }
            }
            if (!$scrapedAny) {
                continue;
            }
            if ($title === '') {
                $title = (string) $item['title'];
            }
            $overwriteCover = $this->app->settings->getBool('media_overwrite_cover', false);
            if ($poster !== '' && ($item['media_type'] ?? '') !== 'image'
                && preg_match('#^https?://#i', $poster)
                && $this->app->settings->getBool('media_download_cover', false)) {
                $saved = MediaThumbStore::downloadCover($this->app, $poster, $full, $thumbMode, $thumbPath);
                if ($saved !== '') {
                    $poster = $saved;
                }
            }
            if ($overwriteCover || $prevCover === '') {
                if ($poster !== '') {
                    $cover = $poster;
                }
            } else {
                $cover = $prevCover;
            }
            $releaseOut = $releaseDate !== '' ? $releaseDate : (string) ($item['release_date'] ?? '');
            $genreOut = $genre !== '' ? $genre : (string) ($item['genre'] ?? '');
            $albumArtistOut = $albumArtist !== '' ? $albumArtist : (string) ($item['album_artist'] ?? '');
            $upd->execute([$title, $desc, $year, $rating, $poster, $artist, $album, $albumArtistOut, $cover, $releaseOut, $genreOut, $seriesName, $seasonNumber, $episodeNumber, $episodeTitle, time(), (int) $item['id']]);
            $scraped++;
        }
        $res = ['total' => count($items), 'scraped' => $scraped];
        $this->app->settings->set('media_scrape_stats', (string) json_encode($res + ['updated_at' => time()]));
        return $res;
    }

    private function thumbMode(): string
    {
        return MediaThumbStore::normalizeMode($this->app->settings->get('media_thumbnail_mode', 'runtime'));
    }

    private function thumbPath(): string
    {
        return $this->app->settings->get('media_thumbnail_path', '/imgs');
    }

    /**
     * Read ID3v2.3/2.4 text frames (TIT2/TPE1/TALB/TPE2) from an audio file.
     *
     * @return array{title:string,artist:string,album:string,album_artist:string}|null
     */
    private function readId3Tags(string $path): ?array
    {
        $data = $this->readVirtualFile($path);
        if ($data === null || strlen($data) < 10 || substr($data, 0, 3) !== 'ID3') {
            return null;
        }
        $ver = ord($data[3]);
        if ($ver !== 3 && $ver !== 4) {
            return null;
        }
        $size = ((ord($data[6]) & 0x7F) << 21) | ((ord($data[7]) & 0x7F) << 14) | ((ord($data[8]) & 0x7F) << 7) | (ord($data[9]) & 0x7F);
        $end = min(strlen($data), 10 + $size);
        $pos = 10;
        $tags = ['title' => '', 'artist' => '', 'album' => '', 'album_artist' => ''];
        $wanted = ['TIT2' => 'title', 'TPE1' => 'artist', 'TALB' => 'album', 'TPE2' => 'album_artist'];
        while ($pos + 10 <= $end) {
            $id = substr($data, $pos, 4);
            if ($id === "\0\0\0\0") {
                break;
            }
            if ($ver === 4) {
                $len = ((ord($data[$pos + 4]) & 0x7F) << 21) | ((ord($data[$pos + 5]) & 0x7F) << 14) | ((ord($data[$pos + 6]) & 0x7F) << 7) | (ord($data[$pos + 7]) & 0x7F);
            } else {
                $len = unpack('N', substr($data, $pos + 4, 4))[1] ?? 0;
            }
            $pos += 10;
            if (isset($wanted[$id]) && $len > 0 && $pos + $len <= $end) {
                $payload = substr($data, $pos, $len);
                $enc = ord($payload[0]);
                $text = substr($payload, 1);
                if ($enc === 1 || $enc === 2) {
                    $converted = @mb_convert_encoding($text, 'UTF-8', 'UTF-16');
                    $text = $converted !== false ? $converted : $text;
                } elseif ($enc === 0) {
                    $text = @mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1') ?: $text;
                }
                $tags[$wanted[$id]] = trim(str_replace("\0", '', $text));
            }
            $pos += $len;
        }
        return ($tags['title'] !== '' || $tags['artist'] !== '' || $tags['album'] !== '' || $tags['album_artist'] !== '') ? $tags : null;
    }

    /**
     * Query TMDB movie search (https://{api_url}/3/search/movie).
     *
     * @return array{title:string,description:string,year:int,rating:float,poster:string}|null
     */
    private function fetchTmdb(string $query, string $apiKey): ?array
    {
        $base = trim($this->app->settings->get('media_tmdb_api_url', 'api.themoviedb.org'));
        if ($base === '') {
            return null;
        }
        if (!preg_match('#^https?://#i', $base)) {
            $base = 'https://' . $base;
        }
        $base = rtrim($base, '/');
        $lang = $this->app->settings->get('media_scrape_language', 'zh-CN');
        $url = $base . '/3/search/movie?' . http_build_query([
            'api_key' => $apiKey, 'query' => $query, 'language' => $lang,
        ], '', '&', PHP_QUERY_RFC3986);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        $out = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($out === false || $status >= 400) {
            return null;
        }
        $json = json_decode((string) $out, true);
        $first = is_array($json) ? ($json['results'][0] ?? null) : null;
        if (!is_array($first)) {
            return null;
        }
        $year = 0;
        $date = (string) ($first['release_date'] ?? '');
        if (preg_match('/^(\d{4})/', $date, $m)) {
            $year = (int) $m[1];
        }
        $poster = !empty($first['poster_path']) ? 'https://image.tmdb.org/t/p/w500' . (string) $first['poster_path'] : '';
        return [
            'title' => (string) ($first['title'] ?? $query),
            'description' => (string) ($first['overview'] ?? ''),
            'year' => $year,
            'rating' => (float) ($first['vote_average'] ?? 0),
            'poster' => $poster,
        ];
    }

    /**
     * Book metadata lookup via Google Books or Open Library (Douban online
     * scraper is not implemented). media_book_api_url overrides the endpoint
     * base for tests/proxies.
     *
     * @return array{title:string,description:string,year:int,rating:float,poster:string,author:string}|null
     */
    private function fetchBook(string $query): ?array
    {
        $source = strtolower(trim($this->app->settings->get('media_book_source', 'douban')));
        $override = trim($this->app->settings->get('media_book_api_url', ''));
        if ($source === 'douban') {
            $base = rtrim($override !== '' ? $override : 'https://www.douban.com', '/');
            $ch = curl_init();
            $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => $ua, CURLOPT_HTTPHEADER => ['Accept-Language: zh-CN,zh;q=0.9']]);
            $searchUrl = $base . '/search?' . http_build_query(['cat' => '1001', 'q' => $query], '', '&', PHP_QUERY_RFC3986);
            curl_setopt($ch, CURLOPT_URL, $searchUrl);
            $search = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($search === false || $status >= 400) {
                curl_close($ch);
                return null;
            }
            $subject = '';
            if (preg_match_all('#https?://book\.douban\.com/subject/(\d+)/?#i', (string) $search, $mm)) {
                $id = $mm[1][0] ?? '';
                if ($id !== '') {
                    $subject = $base . '/subject/' . $id . '/';
                }
            }
            if ($subject === '') {
                // Also support relative mock links such as /subject/123/.
                if (preg_match('#(?:https?://[^"\']+)?/subject/(\d+)/?#i', (string) $search, $mm)) {
                    $subject = $base . '/subject/' . $mm[1] . '/';
                }
            }
            if ($subject === '') {
                curl_close($ch);
                return null;
            }
            curl_setopt($ch, CURLOPT_URL, $subject);
            $page = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($page === false || $status >= 400) {
                return null;
            }
            $html = (string) $page;
            $pick = static function (string $pattern, string $html, string $default = ''): string {
                if (preg_match($pattern, $html, $m)) {
                    return trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                }
                return $default;
            };
            $title = $pick('#<span[^>]*property=["\']v:itemreviewed["\'][^>]*>(.*?)</span>#is', $html);
            if ($title === '') {
                $title = $pick('#<meta[^>]*property=["\']og:title["\'][^>]*content=["\']([^"\']+)#is', $html, $query);
            }
            $desc = $pick('#<div[^>]*class=["\'][^"\']*intro[^"\']*["\'][^>]*>(.*?)</div>#is', $html);
            if ($desc === '') {
                $desc = $pick('#<meta[^>]*property=["\']og:description["\'][^>]*content=["\']([^"\']*)#is', $html);
            }
            $year = 0;
            if (preg_match('#<span[^>]*class=["\']year["\'][^>]*>\((\d{4})\)#i', $html, $ym)) {
                $year = (int) $ym[1];
            } elseif (preg_match('#出版年[:：]?\s*(?:<[^>]+>\s*)*(\d{4})#u', $html, $ym)) {
                $year = (int) $ym[1];
            }
            $rating = 0.0;
            if (preg_match('#<strong[^>]*class=["\'][^"\']*rating_num[^"\']*["\'][^>]*>([\d.]+)</strong>#i', $html, $rm)) {
                $rating = (float) $rm[1];
            }
            $poster = $pick('#<meta[^>]*property=["\']og:image["\'][^>]*content=["\']([^"\']+)#is', $html);
            if ($poster === '' && preg_match('#<img[^>]*src=["\']([^"\']*doubanio\.com[^"\']+)#i', $html, $im)) {
                $poster = $im[1];
            }
            $author = $pick('#作者(?:</span>)?\s*[:：]?\s*(?:<a[^>]*>)?\s*([^<\n]+)#u', $html);
            return [
                'title' => $title !== '' ? $title : $query,
                'description' => $desc,
                'year' => $year,
                'rating' => $rating,
                'poster' => $poster,
                'author' => trim($author),
            ];
        }
        $ch = curl_init();
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        if ($source === 'google') {
            $base = rtrim($override !== '' ? $override : 'https://www.googleapis.com', '/');
            $q = ['q' => $query, 'maxResults' => 1];
            $key = trim($this->app->settings->get('media_google_books_key', ''));
            if ($key !== '') {
                $q['key'] = $key;
            }
            curl_setopt($ch, CURLOPT_URL, $base . '/books/v1/volumes?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986));
            $out = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($out === false || $status >= 400) {
                return null;
            }
            $json = json_decode((string) $out, true);
            $v = $json['items'][0]['volumeInfo'] ?? null;
            if (!is_array($v)) {
                return null;
            }
            $year = 0;
            if (preg_match('/^(\d{4})/', (string) ($v['publishedDate'] ?? ''), $m)) {
                $year = (int) $m[1];
            }
            return [
                'title' => (string) ($v['title'] ?? $query),
                'description' => (string) ($v['description'] ?? ''),
                'year' => $year,
                'rating' => (float) ($v['averageRating'] ?? 0),
                'poster' => (string) ($v['imageLinks']['thumbnail'] ?? ''),
                'author' => (string) ($v['authors'][0] ?? ''),
            ];
        }
        if ($source === 'openlibrary') {
            $base = rtrim($override !== '' ? $override : 'https://openlibrary.org', '/');
            curl_setopt($ch, CURLOPT_URL, $base . '/search.json?' . http_build_query(['q' => $query, 'limit' => 1], '', '&', PHP_QUERY_RFC3986));
            $out = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($out === false || $status >= 400) {
                return null;
            }
            $json = json_decode((string) $out, true);
            $d = $json['docs'][0] ?? null;
            if (!is_array($d)) {
                return null;
            }
            $cover = (int) ($d['cover_i'] ?? 0);
            return [
                'title' => (string) ($d['title'] ?? $query),
                'description' => '',
                'year' => (int) ($d['first_publish_year'] ?? 0),
                'rating' => 0.0,
                'poster' => $cover > 0 ? 'https://covers.openlibrary.org/b/id/' . $cover . '-L.jpg' : '',
                'author' => (string) ($d['author_name'][0] ?? ''),
            ];
        }
        curl_close($ch);
        return null;
    }

    public function clearScrape(?string $mediaType = null): void
    {
        $type = $mediaType !== null && $mediaType !== '' ? $mediaType : null;
        if ($type === null) {
            $rows = $this->pdo->query('SELECT "id","file_name","episode_title" FROM "' . $this->p . 'media_items"')->fetchAll();
        } else {
            $st = $this->pdo->prepare('SELECT "id","file_name","episode_title" FROM "' . $this->p . 'media_items" WHERE "media_type" = ?');
            $st->execute([$type]);
            $rows = $st->fetchAll();
        }
        $upd = $this->pdo->prepare('UPDATE "' . $this->p . 'media_items" SET "title" = ?, "description" = \'\', "year" = 0, "rating" = 0, "poster" = \'\', "artist" = \'\', "album" = \'\', "album_artist" = \'\', "updated_at" = ? WHERE "id" = ?');
        foreach ($rows as $r) {
            $epTitle = trim((string) ($r['episode_title'] ?? ''));
            $title = $epTitle !== '' ? $epTitle : (string) preg_replace('/\.[^.]+$/', '', (string) $r['file_name']);
            $upd->execute([$title, time(), (int) $r['id']]);
        }
    }

    // ------------------------------------------------------------------
    // User data (progress / favorites)
    // ------------------------------------------------------------------

    public function getUserData(int $userId, int $itemId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'media_user_data" WHERE "user_id" = ? AND "item_id" = ?');
        $st->execute([$userId, $itemId]);
        $r = $st->fetch();
        return [
            'playback_position_ticks' => (int) ($r['playback_position_ticks'] ?? 0),
            'play_count' => (int) ($r['play_count'] ?? 0),
            'is_favorite' => (bool) ($r['is_favorite'] ?? false),
            'played' => (bool) ($r['played'] ?? false),
            'rating' => (int) ($r['rating'] ?? 0),
            'updated_at' => !empty($r['updated_at']) ? Util::rfc3339((int) $r['updated_at']) : null,
        ];
    }

    public function setRating(int $userId, int $itemId, int $rating): array
    {
        $cur = $this->getUserData($userId, $itemId);
        $rating = max(0, min(5, $rating));
        $st = $this->pdo->prepare('INSERT INTO "' . $this->p . 'media_user_data" ("user_id","item_id","playback_position_ticks","play_count","is_favorite","played","rating","updated_at") VALUES (?,?,?,?,?,?,?,?)
            ON CONFLICT("user_id","item_id") DO UPDATE SET "rating"=excluded."rating","updated_at"=excluded."updated_at"');
        $st->execute([$userId, $itemId, $cur['playback_position_ticks'], $cur['play_count'], $cur['is_favorite'] ? 1 : 0, $cur['played'] ? 1 : 0, $rating, time()]);
        return $this->getUserData($userId, $itemId);
    }

    public function saveProgress(int $userId, int $itemId, int $ticks, ?bool $played = null): array
    {
        $cur = $this->getUserData($userId, $itemId);
        $playedVal = $played ?? (bool) $cur['played'];
        $playCount = (int) $cur['play_count'];
        if ($played === true && !$cur['played']) {
            $playCount++;
        }
        $st = $this->pdo->prepare('INSERT INTO "' . $this->p . 'media_user_data" ("user_id","item_id","playback_position_ticks","play_count","is_favorite","played","updated_at") VALUES (?,?,?,?,?,?,?)
            ON CONFLICT("user_id","item_id") DO UPDATE SET "playback_position_ticks"=excluded."playback_position_ticks","play_count"=excluded."play_count","played"=excluded."played","updated_at"=excluded."updated_at"');
        $st->execute([$userId, $itemId, max(0, $ticks), $playCount, $cur['is_favorite'] ? 1 : 0, $playedVal ? 1 : 0, time()]);
        return $this->getUserData($userId, $itemId);
    }

    public function setFavorite(int $userId, int $itemId, bool $favorite): array
    {
        $cur = $this->getUserData($userId, $itemId);
        $st = $this->pdo->prepare('INSERT INTO "' . $this->p . 'media_user_data" ("user_id","item_id","playback_position_ticks","play_count","is_favorite","played","updated_at") VALUES (?,?,?,?,?,?,?)
            ON CONFLICT("user_id","item_id") DO UPDATE SET "is_favorite"=excluded."is_favorite","updated_at"=excluded."updated_at"');
        $st->execute([$userId, $itemId, $cur['playback_position_ticks'], $cur['play_count'], $favorite ? 1 : 0, $cur['played'] ? 1 : 0, time()]);
        return $this->getUserData($userId, $itemId);
    }

    /** @return array<int,array<string,mixed>> */
    public function favoriteItems(int $userId): array
    {
        return $this->userDataItems($userId, '"is_favorite" = 1');
    }

    /** @return array<int,array<string,mixed>> */
    public function resumeItems(int $userId): array
    {
        return $this->userDataItems($userId, '"playback_position_ticks" > 0 AND "played" = 0');
    }

    /** @return array<int,array<string,mixed>> */
    private function userDataItems(int $userId, string $condition): array
    {
        $sql = 'SELECT i.*, u."playback_position_ticks", u."is_favorite", u."played", u."play_count" FROM "' . $this->p . 'media_user_data" u JOIN "' . $this->p . 'media_items" i ON i."id" = u."item_id" WHERE u."user_id" = ? AND ' . $condition . ' AND i."hidden" = 0 ORDER BY u."updated_at" DESC';
        $st = $this->pdo->prepare($sql);
        $st->execute([$userId]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $item = $this->formatItem($r);
            $item['playback_position_ticks'] = (int) $r['playback_position_ticks'];
            $item['is_favorite'] = (bool) $r['is_favorite'];
            $item['played'] = (bool) $r['played'];
            $out[] = $item;
        }
        return $out;
    }
}
