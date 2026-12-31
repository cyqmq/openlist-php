<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\App;
use OpenList\Http\ApiException;
use OpenList\Support\Log;
use OpenList\Support\Path;

/**
 * SQLite FTS5 search index + admin operations, ported from internal/search
 * and server/handles/index.go. The index lives in an additive FTS5 virtual
 * table ({prefix}php_search_index) and is built by a detached CLI worker
 * (bin/indexer.php); progress is persisted in the "index_progress" setting.
 */
final class IndexService
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    public function table(): string
    {
        return $this->app->store->table('php_search_index');
    }

    public function enabled(): bool
    {
        return $this->app->settings->get('search_index', 'none') !== 'none';
    }

    public function ensureTable(): void
    {
        $table = $this->table();
        try {
            $this->app->store->pdo()->exec('CREATE VIRTUAL TABLE IF NOT EXISTS ' . $table . " USING fts5(parent, name, is_dir UNINDEXED, size UNINDEXED, tokenize='trigram')");
        } catch (\Throwable) {
            try {
                $this->app->store->pdo()->exec('CREATE VIRTUAL TABLE IF NOT EXISTS ' . $table . ' USING fts5(parent, name, is_dir UNINDEXED, size UNINDEXED)');
            } catch (\Throwable) {
                // FTS5 unavailable - index features will report errors on use
            }
        }
    }

    /**
     * @return array{obj_count:int,is_done:bool,last_done_time:?string,error:string,backend:string,engine:string,warning:string}
     */
    public function progress(): array
    {
        $raw = $this->app->settings->get('index_progress', '');
        $data = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            $out = ['obj_count' => 0, 'is_done' => true, 'last_done_time' => null, 'error' => ''];
        } else {
            $out = [
                'obj_count' => (int) ($data['obj_count'] ?? 0),
                'is_done' => (bool) ($data['is_done'] ?? true),
                'last_done_time' => $data['last_done_time'] ?? null,
                'error' => (string) ($data['error'] ?? ''),
            ];
        }
        // Additive diagnostics: expose which backend actually serves search_index
        // and an explicit warning when bleve falls back to SQLite FTS5.
        $resolved = IndexBackend::resolve($this->app);
        $out['backend'] = $resolved['backend'];
        $out['engine'] = $resolved['engine'];
        $out['warning'] = $resolved['reason'];
        return $out;
    }

    /**
     * Backend resolution for the current settings/config (backend, engine,
     * fallback flag/reason and service class).
     *
     * @return array{backend:string,search_index:string,engine:string,requested_engine:string,fallback:bool,reason:string,service:?string}
     */
    public function resolveBackend(): array
    {
        return IndexBackend::resolve($this->app);
    }

    /** @param array{obj_count?:int,is_done?:bool,last_done_time?:?string,error?:string} $progress */
    public function writeProgress(array $progress): void
    {
        $this->app->settings->set('index_progress', json_encode([
            'obj_count' => (int) ($progress['obj_count'] ?? 0),
            'is_done' => (bool) ($progress['is_done'] ?? true),
            'last_done_time' => $progress['last_done_time'] ?? null,
            'error' => (string) ($progress['error'] ?? ''),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function lockFile(): string
    {
        return $this->app->config->dataDir . DIRECTORY_SEPARATOR . 'index.lock';
    }

    private function stopFile(): string
    {
        return $this->app->config->dataDir . DIRECTORY_SEPARATOR . 'index.stop';
    }

    public function isRunning(): bool
    {
        $fp = @fopen($this->lockFile(), 'c');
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

    // ------------------------------------------------------------------
    // Admin operations (called from AdminController)
    // ------------------------------------------------------------------

    public function startBuild(): void
    {
        if ($this->isRunning()) {
            throw new ApiException('index is running', 400);
        }
        $resolved = IndexBackend::resolve($this->app);
        if ($resolved['backend'] !== IndexBackend::SQLITE) {
            $service = IndexBackend::createService($this->app, $resolved);
            if ($service === null) {
                throw new ApiException('index backend is not available', 500);
            }
            $service->ensureIndex();
            $this->writeProgress(['obj_count' => 0, 'is_done' => false, 'last_done_time' => null, 'error' => '']);
            @unlink($this->stopFile());
            $this->spawn('build', ['/'], (int) $this->app->settings->getInt('max_index_depth', 20));
            return;
        }
        if ($resolved['fallback']) {
            Log::debug($resolved['reason']);
        }
        $this->ensureTable();
        try {
            $this->app->store->pdo()->exec('DELETE FROM ' . $this->table());
        } catch (\Throwable $e) {
            throw new ApiException($e->getMessage(), 500);
        }
        $this->writeProgress(['obj_count' => 0, 'is_done' => false, 'last_done_time' => null, 'error' => '']);
        @unlink($this->stopFile());
        $this->spawn('build', ['/'], (int) $this->app->settings->getInt('max_index_depth', 20));
    }

    /** @param array<int,string> $paths */
    public function startUpdate(array $paths, int $maxDepth): void
    {
        if ($this->isRunning()) {
            throw new ApiException('index is running', 400);
        }
        if (!$this->enabled()) {
            throw new ApiException('update is not supported for current index', 400);
        }
        $clean = [];
        foreach ($paths as $p) {
            if (is_string($p) && trim($p) !== '') {
                $clean[] = Path::fixAndClean($p);
            }
        }
        if ($clean === []) {
            throw new ApiException('paths is required', 400);
        }
        $resolved = IndexBackend::resolve($this->app);
        if ($resolved['backend'] !== IndexBackend::SQLITE) {
            $service = IndexBackend::createService($this->app, $resolved);
            if ($service === null) {
                throw new ApiException('index backend is not available', 500);
            }
            $service->ensureIndex();
        } else {
            if ($resolved['fallback']) {
                Log::debug($resolved['reason']);
            }
            $this->ensureTable();
        }
        $progress = $this->progress();
        $this->writeProgress(['obj_count' => $progress['obj_count'], 'is_done' => false, 'last_done_time' => $progress['last_done_time'], 'error' => '']);
        @unlink($this->stopFile());
        $this->spawn('update', $clean, $maxDepth > 0 ? $maxDepth : (int) $this->app->settings->getInt('max_index_depth', 20));
    }

    public function requestStop(): bool
    {
        if (!$this->isRunning()) {
            return false;
        }
        @file_put_contents($this->stopFile(), '1');
        return true;
    }

    public function clear(): void
    {
        if ($this->isRunning()) {
            throw new ApiException('index is running', 400);
        }
        $resolved = IndexBackend::resolve($this->app);
        if ($resolved['backend'] !== IndexBackend::SQLITE) {
            $service = IndexBackend::createService($this->app, $resolved);
            if ($service === null) {
                throw new ApiException('index backend is not available', 500);
            }
            try {
                $service->clearAll();
            } catch (\Throwable $e) {
                throw new ApiException($e->getMessage(), 500);
            }
            $this->writeProgress(['obj_count' => 0, 'is_done' => true, 'last_done_time' => null, 'error' => '']);
            return;
        }
        if ($resolved['fallback']) {
            Log::debug($resolved['reason']);
        }
        $this->ensureTable();
        try {
            $this->app->store->pdo()->exec('DELETE FROM ' . $this->table());
        } catch (\Throwable $e) {
            throw new ApiException($e->getMessage(), 500);
        }
        $this->writeProgress(['obj_count' => 0, 'is_done' => true, 'last_done_time' => null, 'error' => '']);
    }

    private function spawn(string $mode, array $paths, int $maxDepth): void
    {
        $script = $this->app->config->projectRoot . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'indexer.php';
        if (!is_file($script)) {
            throw new ApiException('indexer worker script is missing', 500);
        }
        $cmd = escapeshellarg(PHP_BINARY);
        $ini = function_exists('php_ini_loaded_file') ? php_ini_loaded_file() : false;
        if (is_string($ini) && $ini !== '') {
            $cmd .= ' -c ' . escapeshellarg($ini);
        }
        $cmd .= ' ' . escapeshellarg($script)
            . ' --data=' . escapeshellarg($this->app->config->dataDir)
            . ' --mode=' . escapeshellarg($mode)
            . ' --paths=' . base64_encode((string) json_encode(array_values($paths), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
            . ' --max-depth=' . $maxDepth;
        if (PHP_OS_FAMILY === 'Windows') {
            $fp = @popen('start "" /B ' . $cmd . ' > NUL 2>&1', 'r');
            if (is_resource($fp)) {
                @pclose($fp);
            }
        } else {
            @exec($cmd . ' > /dev/null 2>&1 &');
        }
    }

    // ------------------------------------------------------------------
    // Indexer worker
    // ------------------------------------------------------------------

    /** @param array<int,string> $paths */
    public function runWorker(string $mode, array $paths, int $maxDepth): void
    {
        @set_time_limit(0);
        $fp = @fopen($this->lockFile(), 'c');
        if ($fp === false) {
            return;
        }
        if (!@flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);
            return;
        }
        $external = null;
        $resolved = IndexBackend::resolve($this->app);
        if ($resolved['backend'] !== IndexBackend::SQLITE) {
            $external = IndexBackend::createService($this->app, $resolved);
            if ($external === null) {
                throw new \RuntimeException('index backend is not available');
            }
        } else {
            if ($resolved['fallback']) {
                Log::debug($resolved['reason']);
            }
            $this->ensureTable();
        }
        $count = 0;
        $stopped = false;
        $error = '';
        try {
            if ($external !== null) {
                $external->ensureIndex();
            }
            $progress = $this->progress();
            $count = max(0, $progress['obj_count']);
            if ($mode === 'build') {
                if ($external !== null) {
                    $external->clearAll();
                } else {
                    $this->app->store->pdo()->exec('DELETE FROM ' . $this->table());
                }
                $count = 0;
                $paths = ['/'];
            } else {
                foreach ($paths as $p) {
                    $clean = Path::fixAndClean($p);
                    if ($external !== null) {
                        $external->deletePrefix($clean);
                    } else {
                        $this->deleteNodesUnder($clean);
                    }
                }
            }
            $this->writeProgress(['obj_count' => $count, 'is_done' => false, 'last_done_time' => null, 'error' => '']);
            $ignore = [];
            foreach (preg_split('/\r?\n/', $this->app->settings->get('ignore_paths', '')) ?: [] as $line) {
                $line = trim($line);
                if ($line !== '' && str_starts_with($line, '/')) {
                    $ignore[] = Path::fixAndClean($line);
                }
            }
            $lastUpdate = microtime(true);
            if ($external !== null) {
                $docs = [];
                $flush = static function () use (&$docs, $external): void {
                    if ($docs !== []) {
                        $external->addDocuments($docs);
                        $docs = [];
                    }
                };
                foreach ($paths as $p) {
                    $p = Path::fixAndClean($p);
                    $ok = $this->collectExternalPath($p, 0, $maxDepth, $ignore, $docs, $count, $lastUpdate, $flush);
                    if (!$ok) {
                        $stopped = true;
                        break;
                    }
                }
                $flush();
            } else {
                foreach ($paths as $p) {
                    $p = Path::fixAndClean($p);
                    if (!is_dir($p) && !$this->looksLikeDir($p)) {
                        // still try: rawList will throw for files
                    }
                    $ok = $this->indexPath($p, 0, $maxDepth, $ignore, $count, $lastUpdate);
                    if (!$ok) {
                        $stopped = true;
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        } finally {
            $this->writeProgress([
                'obj_count' => $count,
                'is_done' => true,
                'last_done_time' => gmdate('Y-m-d\TH:i:s\Z'),
                'error' => $error,
            ]);
            @unlink($this->stopFile());
            @flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /** @param array<int,string> $ignore @param array<int,array<string,mixed>> $docs */
    private function collectExternalPath(
        string $dirPath,
        int $depth,
        int $maxDepth,
        array $ignore,
        array &$docs,
        int &$count,
        float &$lastUpdate,
        callable $flush
    ): bool {
        if (file_exists($this->stopFile())) {
            return false;
        }
        try {
            $objs = $this->app->fs->rawList($dirPath, false, true);
        } catch (\Throwable) {
            return true;
        }
        foreach ($objs as $obj) {
            $childPath = Path::join($dirPath, $obj->name);
            $ignored = false;
            foreach ($ignore as $ig) {
                if ($childPath === $ig || Path::isSubPath($ig, $childPath)) {
                    $ignored = true;
                    break;
                }
            }
            if ($ignored) {
                continue;
            }
            $docs[] = MeilisearchService::makeDocument($dirPath, $obj->name, $obj->isDir, $obj->isDir ? 0 : (int) $obj->size);
            $count++;
            if (count($docs) >= 500) {
                $flush();
            }
            if ($obj->isDir && $depth + 1 < $maxDepth && file_exists($this->stopFile()) === false) {
                if (!$this->collectExternalPath($childPath, $depth + 1, $maxDepth, $ignore, $docs, $count, $lastUpdate, $flush)) {
                    return false;
                }
            }
            if (microtime(true) - $lastUpdate > 0.5) {
                $this->writeProgress(['obj_count' => $count, 'is_done' => false, 'last_done_time' => null, 'error' => '']);
                $lastUpdate = microtime(true);
            }
        }
        return true;
    }

    private function looksLikeDir(string $path): bool
    {
        try {
            return $this->app->fs->rawGet($path)->isDir;
        } catch (\Throwable) {
            return false;
        }
    }

    private function deleteNodesUnder(string $path): void
    {
        $pdo = $this->app->store->pdo();
        $table = $this->table();
        if ($path === '/') {
            $pdo->exec('DELETE FROM ' . $table);
            return;
        }
        // Remove indexed children under the path and the path's own node entry.
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $path) . '/%';
        $stmt = $pdo->prepare('DELETE FROM ' . $table . " WHERE parent LIKE ? ESCAPE '\\' OR parent = ?");
        $stmt->execute([$like, $path]);
        $stmt2 = $pdo->prepare('DELETE FROM ' . $table . ' WHERE parent = ? AND name = ?');
        $stmt2->execute([Path::dir($path), Path::base($path)]);
    }

    /** @param array<int,string> $ignore */
    private function indexPath(string $dirPath, int $depth, int $maxDepth, array $ignore, int &$count, float &$lastUpdate): bool
    {
        if (file_exists($this->stopFile())) {
            return false;
        }
        try {
            $objs = $this->app->fs->rawList($dirPath, false, true);
        } catch (\Throwable) {
            return true; // skip unreadable directories instead of failing the whole build
        }
        $insert = $this->app->store->pdo()->prepare('INSERT INTO ' . $this->table() . ' (parent, name, is_dir, size) VALUES (?,?,?,?)');
        foreach ($objs as $obj) {
            $childPath = Path::join($dirPath, $obj->name);
            $ignored = false;
            foreach ($ignore as $ig) {
                if ($childPath === $ig || Path::isSubPath($ig, $childPath)) {
                    $ignored = true;
                    break;
                }
            }
            if ($ignored) {
                continue;
            }
            $insert->execute([$dirPath, $obj->name, $obj->isDir ? 1 : 0, $obj->isDir ? 0 : (int) $obj->size]);
            $count++;
            if ($obj->isDir && $depth + 1 < $maxDepth && file_exists($this->stopFile()) === false) {
                if (!$this->indexPath($childPath, $depth + 1, $maxDepth, $ignore, $count, $lastUpdate)) {
                    return false;
                }
            }
            if (microtime(true) - $lastUpdate > 0.5) {
                $this->writeProgress(['obj_count' => $count, 'is_done' => false, 'last_done_time' => null, 'error' => '']);
                $lastUpdate = microtime(true);
            }
        }
        return true;
    }

    // ------------------------------------------------------------------
    // Search (used by FsController::search when an index is enabled)
    // ------------------------------------------------------------------

    /**
     * @param array<string,mixed> $user
     * @return array{0:array<int,array<string,mixed>>,1:int} filtered nodes (current page) and total
     */
    public function search(array $user, string $reqParent, string $keywords, int $scope, int $page, int $perPage, string $password): array
    {
        $resolved = IndexBackend::resolve($this->app);
        if ($resolved['backend'] === IndexBackend::MEILISEARCH) {
            return $this->searchMeilisearch($user, $reqParent, $keywords, $scope, $page, $perPage, $password);
        }
        if ($resolved['backend'] === IndexBackend::ELASTICSEARCH) {
            return $this->searchElasticsearch($user, $reqParent, $keywords, $scope, $page, $perPage, $password);
        }
        $this->ensureTable();
        $terms = preg_split('/\s+/u', trim($keywords), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($terms === []) {
            return [[], 0];
        }
        $table = $this->table();
        $allLong = true;
        foreach ($terms as $t) {
            $len = function_exists('mb_strlen') ? mb_strlen($t) : strlen($t);
            if ($len < 3) {
                $allLong = false;
                break;
            }
        }
        $where = [];
        $params = [];
        if ($allLong) {
            $escaped = array_map(static fn (string $t): string => '"' . str_replace('"', '""', $t) . '"', $terms);
            $where[] = '"name" MATCH ?';
            $params[] = implode(' AND ', $escaped);
        } else {
            foreach ($terms as $t) {
                $where[] = '"name" LIKE ? ESCAPE \'\\\'';
                $params[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $t) . '%';
            }
        }
        if ($scope === 1) {
            $where[] = '"is_dir" = \'1\'';
        } elseif ($scope === 2) {
            $where[] = '"is_dir" = \'0\'';
        }
        try {
            $stmt = $this->app->store->pdo()->prepare('SELECT parent, name, is_dir, size FROM ' . $table . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY name ASC LIMIT 5000');
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
        } catch (\Throwable $e) {
            throw new ApiException('search index query failed: ' . $e->getMessage(), 500);
        }
        $matched = [];
        foreach ($rows as $row) {
            $nodeParent = (string) $row['parent'];
            $name = (string) $row['name'];
            $isDir = ((int) $row['is_dir']) === 1;
            if (!Path::isSubPath($reqParent, $nodeParent)) {
                continue;
            }
            $nodePath = Path::join($nodeParent, $name);
            $metaPath = $isDir ? $nodePath : $nodeParent;
            $meta = $this->app->fs->nearestMeta($metaPath);
            if (!Policy::canAccess($user, $meta, $nodePath, $password)) {
                continue;
            }
            $matched[] = [
                'parent' => $nodeParent,
                'name' => $name,
                'is_dir' => $isDir,
                'size' => (int) $row['size'],
            ];
        }
        usort($matched, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        $total = count($matched);
        $start = ($page - 1) * $perPage;
        $slice = $start >= $total ? [] : array_slice($matched, $start, $perPage);
        return [$slice, $total];
    }

    /**
     * @param array<string,mixed> $user
     * @return array{0:array<int,array<string,mixed>>,1:int}
     */
    private function searchMeilisearch(array $user, string $reqParent, string $keywords, int $scope, int $page, int $perPage, string $password): array
    {
        if (trim($keywords) === '') {
            return [[], 0];
        }
        $reqParent = Path::fixAndClean($reqParent);
        try {
            [$nodes] = (new MeilisearchService($this->app))->search($keywords, $reqParent, $scope, 1, 5000);
        } catch (\Throwable $e) {
            throw new ApiException('search index query failed: ' . $e->getMessage(), 500);
        }
        $matched = [];
        foreach ($nodes as $node) {
            $nodeParent = (string) ($node['parent'] ?? '/');
            $name = (string) ($node['name'] ?? '');
            $isDir = (bool) ($node['is_dir'] ?? false);
            if (!Path::isSubPath($reqParent, $nodeParent)) {
                continue;
            }
            $nodePath = Path::join($nodeParent, $name);
            $metaPath = $isDir ? $nodePath : $nodeParent;
            $meta = $this->app->fs->nearestMeta($metaPath);
            if (!Policy::canAccess($user, $meta, $nodePath, $password)) {
                continue;
            }
            $matched[] = [
                'parent' => $nodeParent,
                'name' => $name,
                'is_dir' => $isDir,
                'size' => (int) ($node['size'] ?? 0),
            ];
        }
        usort($matched, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        $total = count($matched);
        $start = ($page - 1) * $perPage;
        $slice = $start >= $total ? [] : array_slice($matched, $start, $perPage);
        return [$slice, $total];
    }

    /**
     * @param array<string,mixed> $user
     * @return array{0:array<int,array<string,mixed>>,1:int}
     */
    private function searchElasticsearch(array $user, string $reqParent, string $keywords, int $scope, int $page, int $perPage, string $password): array
    {
        if (trim($keywords) === '') {
            return [[], 0];
        }
        $reqParent = Path::fixAndClean($reqParent);
        try {
            $result = (new ElasticsearchService($this->app))->search($keywords, $reqParent, $scope, 1, 5000);
            $nodes = is_array($result['content'] ?? null) ? $result['content'] : [];
        } catch (\Throwable $e) {
            throw new ApiException('search index query failed: ' . $e->getMessage(), 500);
        }
        $matched = [];
        foreach ($nodes as $node) {
            $nodeParent = (string) ($node['parent'] ?? '/');
            $name = (string) ($node['name'] ?? '');
            $isDir = (bool) ($node['is_dir'] ?? false);
            if (!Path::isSubPath($reqParent, $nodeParent)) {
                continue;
            }
            $nodePath = Path::join($nodeParent, $name);
            $metaPath = $isDir ? $nodePath : $nodeParent;
            $meta = $this->app->fs->nearestMeta($metaPath);
            if (!Policy::canAccess($user, $meta, $nodePath, $password)) {
                continue;
            }
            $matched[] = [
                'parent' => $nodeParent,
                'name' => $name,
                'is_dir' => $isDir,
                'size' => (int) ($node['size'] ?? 0),
            ];
        }
        usort($matched, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        $total = count($matched);
        $start = ($page - 1) * $perPage;
        $slice = $start >= $total ? [] : array_slice($matched, $start, $perPage);
        return [$slice, $total];
    }
}
