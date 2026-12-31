<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\Support\Config;
use OpenList\Support\Log;
use OpenList\Support\Path;
use OpenList\Support\Settings;
use OpenList\Support\Store;

/**
 * Auto update hook for the built-in FTS index (port of internal/search/build.go
 * Update + internal/op/fs.go objsUpdateHook), gated by the Go settings
 * `auto_update_index` and `handle_hook_after_writing`.
 *
 * Listing a directory always offers its current children to the hook; writes
 * additionally trigger it when handle_hook_after_writing is enabled. Updates
 * only run when search_index != none, auto_update_index=true, the index table
 * exists, an index build/update is not running and progress is done.
 */
final class SearchIndexSync
{
    private Fs $fs;
    private Store $store;
    private Settings $settings;
    private Config $config;
    private bool $busy = false;

    public function __construct(Fs $fs, Store $store, Settings $settings, Config $config)
    {
        $this->fs = $fs;
        $this->store = $store;
        $this->settings = $settings;
        $this->config = $config;
    }

    public function maybeHookList(string $path): void
    {
        if (!$this->enabled()) {
            return;
        }
        $this->syncPath(Path::fixAndClean($path), false);
    }

    public function maybeHookWrite(string $parent, bool $recursive = false): void
    {
        if (!$this->settings->getBool('handle_hook_after_writing', false) || !$this->enabled()) {
            return;
        }
        $this->syncPath(Path::fixAndClean($parent), $recursive);
    }

    private function enabled(): bool
    {
        return $this->settings->get('search_index', 'none') !== 'none'
            && $this->settings->getBool('auto_update_index', false);
    }

    private function ready(): bool
    {
        if ($this->busy || !$this->enabled()) {
            return false;
        }
        if ($this->isRunning()) {
            return false;
        }
        // Match Go: only update after an index build/update has finished.
        $raw = $this->settings->get('index_progress', '');
        if ($raw !== '') {
            $progress = json_decode($raw, true);
            if (is_array($progress) && array_key_exists('is_done', $progress) && !$progress['is_done']) {
                return false;
            }
        }
        $resolved = IndexBackend::resolve($this->config, $this->settings);
        if ($resolved['backend'] !== IndexBackend::SQLITE) {
            return true;
        }
        $pdo = $this->store->pdo();
        $st = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $st->execute([$this->config->tablePrefix . 'php_search_index']);
        return $st->fetchColumn() !== false;
    }

    private function isRunning(): bool
    {
        $fp = @fopen($this->config->dataDir . DIRECTORY_SEPARATOR . 'index.lock', 'c');
        if ($fp === false) {
            return false;
        }
        if (@flock($fp, LOCK_EX | LOCK_NB)) {
            @flock($fp, LOCK_UN);
            fclose($fp);
            return false;
        }
        fclose($fp);
        return true;
    }

    private function syncPath(string $parent, bool $recursive): void
    {
        if (!$this->ready()) {
            return;
        }
        $this->busy = true;
        try {
            $maxDepth = max(1, $this->settings->getInt('max_index_depth', 20));
            $resolved = IndexBackend::resolve($this->config, $this->settings);
            $service = IndexBackend::createService($this->config, $resolved);
            if ($service !== null) {
                $service->ensureIndex();
                $this->syncExternalOne($service, $parent, $recursive, 0, $maxDepth);
            } else {
                $this->syncOne($parent, $recursive, 0, $maxDepth);
            }
        } catch (\Throwable $e) {
            Log::debug('auto index update failed: ' . $e->getMessage());
        } finally {
            $this->busy = false;
        }
    }

    private function syncExternalOne(MeilisearchService|ElasticsearchService $ms, string $parent, bool $recursive, int $depth, int $maxDepth): void
    {
        if ($this->isIgnored($parent)) {
            return;
        }
        try {
            $objs = $this->fs->rawListForIndex($parent);
        } catch (\Throwable) {
            return;
        }
        $old = [];
        foreach ($ms->getDocumentsByParent($parent) as $doc) {
            $name = (string) ($doc['name'] ?? '');
            if ($name !== '') {
                $old[$name] = ['is_dir' => (bool) ($doc['is_dir'] ?? false)];
            }
        }
        $now = [];
        $nodes = [];
        foreach ($objs as $obj) {
            $child = Path::join($parent, $obj->name);
            if ($this->isIgnored($child)) {
                continue;
            }
            $now[$obj->name] = $obj;
            $nodes[] = [
                'parent' => $parent,
                'name' => $obj->name,
                'is_dir' => $obj->isDir,
                'size' => (int) $obj->size,
            ];
            if (isset($old[$obj->name]) && $old[$obj->name]['is_dir'] && !$obj->isDir) {
                $ms->deletePrefix($child);
            }
        }
        if ($nodes !== []) {
            $ms->addNodes($nodes);
        }
        foreach ($old as $name => $row) {
            if (isset($now[$name])) {
                continue;
            }
            $child = Path::join($parent, (string) $name);
            if ($this->fs->isMountRoot($child)) {
                continue;
            }
            // deletePrefix removes the node document and any old descendants.
            $ms->deletePrefix($child);
        }
        if ($recursive && $depth + 1 < $maxDepth) {
            foreach ($now as $name => $obj) {
                if ($obj->isDir) {
                    $this->syncExternalOne($ms, Path::join($parent, (string) $name), true, $depth + 1, $maxDepth);
                }
            }
        }
    }

    private function syncOne(string $parent, bool $recursive, int $depth, int $maxDepth): void
    {
        if ($this->isIgnored($parent)) {
            return;
        }
        try {
            $objs = $this->fs->rawListForIndex($parent);
        } catch (\Throwable) {
            return;
        }
        $pdo = $this->store->pdo();
        $table = $this->store->table('php_search_index');
        $st = $pdo->prepare('SELECT name, is_dir, size FROM ' . $table . ' WHERE parent = ?');
        $st->execute([$parent]);
        $old = [];
        foreach ($st->fetchAll() as $row) {
            $old[(string) $row['name']] = ['is_dir' => (int) $row['is_dir'], 'size' => (int) $row['size']];
        }
        $now = [];
        $insert = $pdo->prepare('INSERT INTO ' . $table . ' (parent, name, is_dir, size) VALUES (?,?,?,?)');
        $update = $pdo->prepare('UPDATE ' . $table . ' SET is_dir = ?, size = ? WHERE parent = ? AND name = ?');
        foreach ($objs as $obj) {
            $child = Path::join($parent, $obj->name);
            if ($this->isIgnored($child)) {
                continue;
            }
            $now[$obj->name] = $obj;
            $isDir = $obj->isDir ? 1 : 0;
            $size = $obj->isDir ? 0 : (int) $obj->size;
            if (!isset($old[$obj->name])) {
                $insert->execute([$parent, $obj->name, $isDir, $size]);
            } else {
                $prev = $old[$obj->name];
                if ($prev['is_dir'] !== $isDir || $prev['size'] !== $size) {
                    $update->execute([$isDir, $size, $parent, $obj->name]);
                    if ($prev['is_dir'] === 1 && $isDir === 0) {
                        $this->deleteSubtree($child);
                    }
                }
            }
        }
        // Delete entries that no longer exist, including descendants of removed dirs.
        $deleteOne = $pdo->prepare('DELETE FROM ' . $table . ' WHERE parent = ? AND name = ?');
        foreach ($old as $name => $row) {
            if (isset($now[$name])) {
                continue;
            }
            $child = Path::join($parent, (string) $name);
            if ($this->fs->isMountRoot($child)) {
                continue;
            }
            $deleteOne->execute([$parent, (string) $name]);
            if ($row['is_dir'] === 1) {
                $this->deleteSubtree($child);
            }
        }
        if ($recursive && $depth + 1 < $maxDepth) {
            foreach ($now as $name => $obj) {
                if ($obj->isDir) {
                    $this->syncOne(Path::join($parent, (string) $name), true, $depth + 1, $maxDepth);
                }
            }
        }
    }

    private function deleteSubtree(string $path): void
    {
        if ($path === '/' || $path === '') {
            return;
        }
        $pdo = $this->store->pdo();
        $table = $this->store->table('php_search_index');
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $path) . '/%';
        $st = $pdo->prepare('DELETE FROM ' . $table . " WHERE parent = ? OR parent LIKE ? ESCAPE '\\'");
        $st->execute([$path, $like]);
    }

    private function isIgnored(string $path): bool
    {
        $raw = $this->settings->get('ignore_paths', '');
        if (trim($raw) === '') {
            return false;
        }
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || !str_starts_with($line, '/')) {
                continue;
            }
            $ig = Path::fixAndClean($line);
            if ($path === $ig || Path::isSubPath($ig, $path)) {
                return true;
            }
        }
        return false;
    }
}
