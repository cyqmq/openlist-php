<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\Driver\DriverInterface;
use OpenList\Driver\DriverRegistry;
use OpenList\Support\Config;
use OpenList\Support\Log;
use OpenList\Support\McpEventStore;
use OpenList\Support\Path;
use OpenList\Support\Settings;
use OpenList\Support\Sign;
use OpenList\Support\Store;

/**
 * Port of internal/fs + internal/op storage resolution.
 *
 * All paths here are "virtual" (mount) paths such as "/local/photos". Raw
 * methods do not perform per-user permission checks; controllers apply the
 * meta/permission policy on top, mirroring the split in OpenList.
 */
final class Fs
{
    private Store $store;
    private Settings $settings;
    private Config $config;
    /** @var array<int,array{storage:array<string,mixed>,driver:DriverInterface}> */
    private array $instances = [];
    private bool $loaded = false;
    private int $depth = 0;
    private ?SearchIndexSync $indexSync = null;
    private bool $skipIndexHook = false;
    private const MAX_DEPTH = 8;

    public function __construct(Store $store, Settings $settings, Config $config)
    {
        $this->store = $store;
        $this->settings = $settings;
        $this->config = $config;
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;
        foreach ($this->store->enabledStorages() as $storage) {
            try {
                $driver = DriverRegistry::create($storage['driver'], $this);
                $storage['modified_ts'] = \OpenList\Support\Util::parseTime($storage['modified']);
                $driver->init($storage);
                $this->instances[] = ['storage' => $storage, 'driver' => $driver];
            } catch (\Throwable $e) {
                Log::error(sprintf('failed load storage [%s] driver [%s]: %s', $storage['mount_path'], $storage['driver'], $e->getMessage()));
            }
        }
    }

    /** @return array<int,array{storage:array<string,mixed>,driver:DriverInterface}> */
    public function instances(): array
    {
        $this->load();
        return $this->instances;
    }

    private function enter(): void
    {
        $this->depth++;
        if ($this->depth > self::MAX_DEPTH) {
            $this->depth--;
            throw new \RuntimeException('alias recursion too deep');
        }
    }

    private function leave(): void
    {
        $this->depth--;
    }

    private function indexSync(): SearchIndexSync
    {
        if ($this->indexSync === null) {
            $this->indexSync = new SearchIndexSync($this, $this->store, $this->settings, $this->config);
        }
        return $this->indexSync;
    }

    /** Sign a virtual path using the current server token/settings (used by Strm withSign). */
    public function signData(string $data): string
    {
        return (new Sign($this->settings))->sign($data);
    }

    /**
     * List for SearchIndexSync without re-triggering the list hook.
     * @return array<int,Obj>
     */
    public function rawListForIndex(string $path): array
    {
        $prev = $this->skipIndexHook;
        $this->skipIndexHook = true;
        try {
            return $this->rawList($path, false, true);
        } finally {
            $this->skipIndexHook = $prev;
        }
    }

    /** Provider (driver) name for a storage row. */
    public static function providerName(array $storage): string
    {
        return (string) ($storage['driver'] ?? '');
    }

    /**
     * Resolve a virtual path to the storage with the longest matching mount path.
     *
     * @return array{0:DriverInterface,1:string,2:array<string,mixed>} driver, actual path, storage
     * @throws \RuntimeException when no storage matches
     */
    public function resolve(string $path): array
    {
        $this->load();
        $path = Path::fixAndClean($path);
        $matches = [];
        $bestSlash = -1;
        foreach ($this->instances as $inst) {
            $mount = Path::actualMountPath((string) $inst['storage']['mount_path']);
            if (!Path::isSubPath($mount, $path)) {
                continue;
            }
            $slash = substr_count(rtrim($mount, '/') . '/', '/');
            if ($slash > $bestSlash) {
                $matches = [$inst];
                $bestSlash = $slash;
            } elseif ($slash === $bestSlash) {
                $matches[] = $inst;
            }
        }
        if ($matches === []) {
            if ($path === '/') {
                throw new \RuntimeException('please add a storage first; storage not found');
            }
            throw new \RuntimeException('rawPath: ' . $path . '; storage not found');
        }
        if (count($matches) > 1) {
            // Port of op.GetBalancedStorage: storages sharing the same actual mount
            // path (e.g. /mnt and /mnt.balance, /mnt.balance2) are selected in a
            // round-robin sequence, sorted by full mount path. The counter is
            // persisted per virtual mount so it works across PHP requests/workers.
            usort($matches, static fn (array $a, array $b): int => strcmp((string) $a['storage']['mount_path'], (string) $b['storage']['mount_path']));
            $virtual = Path::actualMountPath((string) $matches[0]['storage']['mount_path']);
            $best = $matches[$this->nextBalanceIndex($virtual, count($matches))];
        } else {
            $best = $matches[0];
        }
        $mount = Path::actualMountPath((string) $best['storage']['mount_path']);
        $rest = substr($path, strlen(rtrim($mount, '/')));
        $actual = Path::fixAndClean('/' . ltrim((string) $rest, '/'));
        return [$best['driver'], $actual, $best['storage']];
    }

    /**
     * Port of op.balanceMap: initial counter is 0, then increment before use.
     * @var array<string,int>
     */
    private static array $balanceMemory = [];

    private function nextBalanceIndex(string $virtual, int $count): int
    {
        if ($count <= 1) {
            return 0;
        }
        $dir = $this->config->dataDir . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'balance';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $file = $dir . DIRECTORY_SEPARATOR . hash('sha256', $virtual) . '.counter';
        $fp = @fopen($file, 'c+');
        if ($fp !== false) {
            try {
                if (@flock($fp, LOCK_EX)) {
                    rewind($fp);
                    $raw = stream_get_contents($fp);
                    $prev = is_string($raw) && is_numeric(trim($raw)) ? (int) trim($raw) : 0;
                    $idx = ($prev + 1) % $count;
                    ftruncate($fp, 0);
                    rewind($fp);
                    fwrite($fp, (string) $idx);
                    fflush($fp);
                    @flock($fp, LOCK_UN);
                    return $idx;
                }
            } finally {
                fclose($fp);
            }
        }
        $prev = self::$balanceMemory[$virtual] ?? 0;
        $idx = ($prev + 1) % $count;
        self::$balanceMemory[$virtual] = $idx;
        return $idx;
    }

    /** Is there a storage mounted exactly at this virtual path? */
    public function isMountRoot(string $path): bool
    {
        $path = Path::fixAndClean($path);
        foreach ($this->instances() as $inst) {
            if (Path::actualMountPath((string) $inst['storage']['mount_path']) === $path) {
                return true;
            }
        }
        return false;
    }

    /**
     * Virtual directory entries for mount points nested below $path.
     *
     * @return array<int,Obj>
     */
    public function virtualChildren(string $path, bool $withDetails = false): array
    {
        $this->load();
        $path = Path::fixAndClean($path);
        $prefix = $path === '/' ? '/' : rtrim($path, '/') . '/';
        $out = [];
        $seen = [];
        foreach ($this->instances as $inst) {
            $mount = Path::actualMountPath((string) $inst['storage']['mount_path']);
            if ($mount === '/' || $mount === $path || !str_starts_with($mount, $prefix)) {
                continue;
            }
            $rest = substr($mount, strlen($prefix));
            $first = explode('/', $rest)[0];
            if ($first === '' || isset($seen[$first])) {
                continue;
            }
            $seen[$first] = true;
            $obj = Obj::dir($first, (int) ($inst['storage']['modified_ts'] ?? 0));
            $obj->path = Path::join($path, $first);
            $obj->provider = self::providerName($inst['storage']);
            if ($withDetails && $mount === Path::join($path, $first)) {
                try {
                    $obj->details = $inst['driver']->details();
                } catch (\Throwable) {
                }
            }
            $out[] = $obj;
        }
        return $out;
    }

    /**
     * List a directory without user permission filtering.
     *
     * @return array<int,Obj>
     */
    public function rawList(string $path, bool $withDetails = false, bool $refresh = false): array
    {
        $path = Path::fixAndClean($path);
        $this->enter();
        try {
            $virtual = $this->virtualChildren($path, $withDetails);
            $objs = [];
            $resolveError = null;
            $resolved = null;
            try {
                $resolved = $this->resolve($path);
            } catch (\Throwable $e) {
                $resolveError = $e;
            }
            if ($resolved !== null) {
                [$driver, $actual, $storage] = $resolved;
                $provider = self::providerName($storage);
                $useCache = !$refresh && !self::driverNoCache((string) ($storage['driver'] ?? ''));
                $cached = $useCache ? $this->dirCacheGet((int) $storage['id'], $actual) : null;
                if ($cached !== null) {
                    $objs = $cached;
                } else {
                    try {
                        $objs = $driver->list($actual);
                    } catch (\Throwable $e) {
                        if ($virtual === []) {
                            throw $e;
                        }
                        $objs = [];
                    }
                    foreach ($objs as $obj) {
                        if ($obj->provider === '') {
                            $obj->provider = $provider;
                        }
                    }
                    $objs = $this->sortObjs($objs, $storage);
                    if ($useCache && $objs !== []) {
                        $ttl = $this->cacheTtl($storage, $actual);
                        if ($ttl > 0) {
                            $this->dirCacheSet((int) $storage['id'], $actual, $objs, $ttl);
                        }
                    }
                }
                foreach ($objs as $obj) {
                    if ($obj->provider === '') {
                        $obj->provider = $provider;
                    }
                }
            } elseif ($virtual === []) {
                throw $resolveError ?? new \RuntimeException('storage not found');
            }
            $names = [];
            foreach ($objs as $o) {
                $names[$o->name] = true;
            }
            foreach ($virtual as $v) {
                if (!isset($names[$v->name])) {
                    $objs[] = $v;
                }
            }
            $result = array_values($objs);
            if (!$this->skipIndexHook) {
                try {
                    $this->indexSync()->maybeHookList($path);
                } catch (\Throwable) {
                    // Index hook failures must never break listing.
                }
            }
            return $result;
        } finally {
            $this->leave();
        }
    }

    // ------------------------------------------------------------------
    // Directory cache (for drivers whose config has no_cache=false), stored
    // under <data>/cache/dir_<storageId>_<sha1(actualPath)>.json
    // ------------------------------------------------------------------

    /** @var array<string,bool> */
    private static array $noCacheMap = [];

    private static function driverNoCache(string $driverName): bool
    {
        if (!isset(self::$noCacheMap[$driverName])) {
            $info = DriverRegistry::infoMap()[$driverName]['config'] ?? [];
            // Unknown drivers default to "no cache" to stay safe.
            self::$noCacheMap[$driverName] = array_key_exists('no_cache', $info) ? (bool) $info['no_cache'] : true;
        }
        return self::$noCacheMap[$driverName];
    }

    private function cacheDir(): string
    {
        $dir = $this->config->dataDir . DIRECTORY_SEPARATOR . 'cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        return $dir;
    }

    private function cacheFile(int $storageId, string $actualPath): string
    {
        return $this->cacheDir() . DIRECTORY_SEPARATOR . 'dir_' . $storageId . '_' . sha1(Path::fixAndClean($actualPath)) . '.json';
    }

    /** @return array<int,Obj>|null */
    private function dirCacheGet(int $storageId, string $actualPath): ?array
    {
        $file = $this->cacheFile($storageId, $actualPath);
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || (int) ($data['expires'] ?? 0) <= time() || !is_array($data['objs'] ?? null)) {
            return null;
        }
        $out = [];
        foreach ($data['objs'] as $props) {
            if (!is_array($props)) {
                continue;
            }
            $obj = new Obj();
            foreach ($props as $k => $v) {
                if (property_exists($obj, (string) $k)) {
                    $obj->{$k} = $v;
                }
            }
            $out[] = $obj;
        }
        return $out;
    }

    /** @param array<int,Obj> $objs */
    private function dirCacheSet(int $storageId, string $actualPath, array $objs, int $ttlSeconds): void
    {
        $file = $this->cacheFile($storageId, $actualPath);
        $payload = ['expires' => time() + $ttlSeconds, 'objs' => array_map(static fn (Obj $o) => get_object_vars($o), $objs)];
        @file_put_contents($file, json_encode($payload), LOCK_EX);
    }

    /** TTL in seconds from cache_expiration (minutes) and custom_cache_policies (pattern:minutes lines). */
    private function cacheTtl(array $storage, string $actualPath): int
    {
        $minutes = (int) ($storage['cache_expiration'] ?? 0);
        $custom = (string) ($storage['custom_cache_policies'] ?? '');
        if ($custom !== '') {
            foreach (preg_split('/\r?\n/', $custom) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $pos = strrpos($line, ':');
                if ($pos === false) {
                    continue;
                }
                $pattern = trim(substr($line, 0, $pos));
                $ttlStr = trim(substr($line, $pos + 1));
                if ($pattern !== '' && is_numeric($ttlStr) && self::globMatch($pattern, $actualPath)) {
                    $minutes = (int) $ttlStr;
                    break;
                }
            }
        }
        return $minutes > 0 ? $minutes * 60 : 0;
    }

    /** doublestar-like glob (*, **, ?) matched against the actual path. */
    private static function globMatch(string $pattern, string $path): bool
    {
        $quoted = preg_quote($pattern, '~');
        $quoted = str_replace(['\*\*', '\*', '\?'], ['.*', '[^/]*', '[^/]'], $quoted);
        return @preg_match('~^' . $quoted . '$~', $path) === 1;
    }

    private function clearDirCache(int $storageId): void
    {
        $dir = $this->config->dataDir . DIRECTORY_SEPARATOR . 'cache';
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . DIRECTORY_SEPARATOR . 'dir_' . $storageId . '_*.json') ?: [] as $file) {
            @unlink($file);
        }
    }

    private function invalidateStorageCache(?array $storage): void
    {
        if ($storage !== null && isset($storage['id'])) {
            $this->clearDirCache((int) $storage['id']);
            \OpenList\Support\LinkCache::invalidateStorage($this->config->dataDir, (int) $storage['id']);
        }
    }

    /**
     * Best-effort MCP resource notifications for changed virtual paths.
     * Never throws: filesystem mutations must not fail because of MCP state.
     *
     * @param array<int,string> $extraPaths
     */
    private function notifyFsPathChanged(string $path, array $extraPaths = []): void
    {
        try {
            McpEventStore::notifyFsPathChanged($this->config, $path, $extraPaths);
        } catch (\Throwable) {
        }
    }

    /**
     * Sort and organise objects according to storage sort settings.
     *
     * @param array<int,Obj> $objs
     * @return array<int,Obj>
     */
    private function sortObjs(array $objs, array $storage): array
    {
        $orderBy = (string) ($storage['order_by'] ?? '');
        $desc = strtolower((string) ($storage['order_direction'] ?? '')) === 'desc';
        if ($orderBy !== '') {
            usort($objs, static function (Obj $a, Obj $b) use ($orderBy, $desc): int {
                $cmp = 0;
                if ($orderBy === 'name') {
                    $cmp = strnatcasecmp($a->name, $b->name);
                } elseif ($orderBy === 'size') {
                    $cmp = $a->size <=> $b->size;
                } elseif ($orderBy === 'modified') {
                    $cmp = $a->modified <=> $b->modified;
                }
                return $desc ? -$cmp : $cmp;
            });
        }
        $extract = (string) ($storage['extract_folder'] ?? '');
        if ($extract === 'front' || $extract === 'back') {
            $front = $extract === 'front';
            $dirs = [];
            $files = [];
            foreach ($objs as $o) {
                if ($o->isDir) {
                    $dirs[] = $o;
                } else {
                    $files[] = $o;
                }
            }
            $objs = $front ? array_merge($dirs, $files) : array_merge($files, $dirs);
        }
        return $objs;
    }

    /** Get a single object without user permission filtering. */
    public function rawGet(string $path, bool $withDetails = false): Obj
    {
        $path = Path::fixAndClean($path);
        $this->enter();
        try {
            if ($path !== '/') {
                foreach ($this->virtualChildren(Path::dir($path), $withDetails) as $v) {
                    if ($v->name === Path::base($path)) {
                        return $v;
                    }
                }
            }
            try {
                [$driver, $actual, $storage] = $this->resolve($path);
            } catch (\Throwable $e) {
                if ($path === '/') {
                    $obj = Obj::dir('root', 0);
                    $obj->path = '/';
                    $obj->id = '/';
                    return $obj;
                }
                throw $e;
            }
            $obj = $driver->get($actual);
            if ($obj->provider === '') {
                $obj->provider = self::providerName($storage);
            }
            if ($withDetails && $obj->details === null) {
                $mount = Path::actualMountPath((string) $storage['mount_path']);
                if ($path === $mount || $path === '/') {
                    try {
                        $obj->details = $driver->details();
                    } catch (\Throwable) {
                    }
                }
            }
            return $obj;
        } finally {
            $this->leave();
        }
    }

    public function rawExists(string $path): bool
    {
        try {
            $this->rawGet($path);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Disk usage details of the storage behind a virtual path, if supported. */
    public function rawDetails(string $path): ?array
    {
        try {
            [$driver] = $this->resolve($path);
            return $driver->details();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Resolve effective LinkCacheMode flags for a driver/path (Go LinkCacheMode). */
    public static function linkCacheModeFor(array $storage, DriverInterface $driver, string $actual): int
    {
        $name = (string) ($storage['driver'] ?? '');
        $mode = 0;
        if ($name !== '') {
            try {
                $mode = (int) (\OpenList\Driver\DriverMeta::info($name)['config']['link_cache_mode'] ?? 0);
            } catch (\Throwable) {
                $mode = 0;
            }
        }
        if ($mode === -1 && method_exists($driver, 'resolveLinkCacheMode')) {
            $mode = (int) $driver->resolveLinkCacheMode($actual);
        }
        return $mode;
    }

    /**
     * Type/identity part of the link cache key, mirroring Go op.Link:
     * "proxy|redirect / type [/ ip] [/ user-agent]" based on LinkCacheMode flags.
     *
     * @param array<string,mixed> $args
     */
    public static function linkCacheTypeKey(int $mode, array $args): string
    {
        $type = (string) ($args['type'] ?? '');
        $key = !empty($args['redirect']) ? 'redirect/' . $type : 'proxy/' . $type;
        if (($mode & 1) !== 0) { // LinkCacheIP
            $key .= '/' . (string) ($args['ip'] ?? '');
        }
        if (($mode & 2) !== 0) { // LinkCacheUA
            $ua = (string) ($args['user_agent'] ?? '');
            if ($ua === '' && !empty($args['header']) && is_array($args['header'])) {
                foreach ($args['header'] as $hk => $hv) {
                    if (strcasecmp((string) $hk, 'user-agent') === 0) {
                        $ua = is_array($hv) ? implode(', ', $hv) : (string) $hv;
                        break;
                    }
                }
            }
            $key .= '/' . $ua;
        }
        return $key;
    }

    /**
     * @param array<string,mixed> $args
     * @return array{0:array<string,mixed>,1:Obj,2:array<string,mixed>} link, file obj, storage
     */
    public function rawLink(string $path, array $args = []): array
    {
        $path = Path::fixAndClean($path);
        $this->enter();
        try {
            [$driver, $actual, $storage] = $this->resolve($path);
            $ttl = (int) $this->settings->getInt('link_cache_ttl', 0);
            $cacheKey = null;
            if ($ttl > 0 && empty($args['no_cache']) && empty($args['refresh'])) {
                $mode = self::linkCacheModeFor($storage, $driver, $actual);
                $typeKey = self::linkCacheTypeKey($mode, $args);
                $cacheKey = 'link|' . (int) $storage['id'] . '|' . $actual . '|' . $typeKey;
                $cached = \OpenList\Support\LinkCache::get($this->config->dataDir, $cacheKey);
                if ($cached !== null && is_array($cached['link'] ?? null) && is_array($cached['obj'] ?? null)) {
                    $obj = new Obj();
                    foreach ($cached['obj'] as $k => $v) {
                        if (property_exists($obj, (string) $k)) {
                            $obj->{$k} = $v;
                        }
                    }
                    return [$cached['link'], $obj, $storage];
                }
            }
            $obj = $driver->get($actual);
            $link = $driver->link($actual, $obj, $args);
            if ($cacheKey !== null && (($link['kind'] ?? 'local') !== 'local')) {
                \OpenList\Support\LinkCache::set($this->config->dataDir, $cacheKey, [
                    'storage_id' => (int) $storage['id'],
                    'link' => $link,
                    'obj' => get_object_vars($obj),
                ], $ttl);
            }
            return [$link, $obj, $storage];
        } finally {
            $this->leave();
        }
    }

    public function rawMakeDir(string $path): void
    {
        $path = Path::fixAndClean($path);
        $name = Path::base($path);
        self::assertValidName($name);
        $parent = Path::dir($path);
        [$driver, $actualParent, $storage] = $this->resolve($parent);
        $driver->makeDir($actualParent, $name);
        $this->invalidateStorageCache($storage);
        $this->notifyFsPathChanged($path);
    }

    public function rawPut(string $dirPath, string $name, string $sourceFile, int $mtime = 0): void
    {
        self::assertValidName($name);
        [$driver, $actualDir, $storage] = $this->resolve($dirPath);
        $driver->put($actualDir, $name, $sourceFile, $mtime);
        $this->invalidateStorageCache($storage);
        $this->notifyFsPathChanged(Path::join(Path::fixAndClean($dirPath), $name));
        $this->indexSync()->maybeHookWrite($dirPath, false);
    }

    public function rawRemove(string $path): void
    {
        $path = Path::fixAndClean($path);
        if ($path === '/' || $this->isMountRoot($path)) {
            throw new \RuntimeException('cannot remove a storage mount point');
        }
        $this->enter();
        try {
            [$driver, $actual, $storage] = $this->resolve($path);
            $obj = $driver->get($actual);
            $driver->remove($actual, $obj->isDir);
            $this->invalidateStorageCache($storage);
            $this->notifyFsPathChanged($path);
        } finally {
            $this->leave();
        }
    }

    public function rawRename(string $path, string $newName): void
    {
        self::assertValidName($newName);
        $path = Path::fixAndClean($path);
        if ($path === '/' || $this->isMountRoot($path)) {
            throw new \RuntimeException('cannot rename a storage mount point');
        }
        [$driver, $actual, $storage] = $this->resolve($path);
        $wasDir = false;
        try {
            $wasDir = $driver->get($actual)->isDir;
        } catch (\Throwable) {
        }
        $driver->rename($actual, $newName);
        $this->invalidateStorageCache($storage);
        $this->notifyFsPathChanged($path, [Path::join(Path::dir($path), $newName)]);
        $this->indexSync()->maybeHookWrite(Path::dir($path), $wasDir);
    }

    public function rawMove(string $srcPath, string $dstDirPath): void
    {
        $this->rawMoveTo($srcPath, $dstDirPath, Path::base(Path::fixAndClean($srcPath)));
    }

    public function rawCopy(string $srcPath, string $dstDirPath): void
    {
        $this->rawCopyTo($srcPath, $dstDirPath, Path::base(Path::fixAndClean($srcPath)));
    }

    public function rawMoveTo(string $srcPath, string $dstDirPath, string $newName = ''): void
    {
        $srcPath = Path::fixAndClean($srcPath);
        $dstDirPath = Path::fixAndClean($dstDirPath);
        $name = $newName === '' ? Path::base($srcPath) : $newName;
        self::assertValidName($name);
        $this->enter();
        try {
            if ($srcPath === '/' || $this->isMountRoot($srcPath)) {
                throw new \RuntimeException('cannot move a storage mount point');
            }
            [$srcDriver, $srcActual, $srcStorage] = $this->resolve($srcPath);
            [$dstDriver, $dstActualDir, $dstStorage] = $this->resolve($dstDirPath);
            $srcObj = $srcDriver->get($srcActual);
            $dstPath = Path::join($dstDirPath, $name);
            if ($srcObj->isDir && Path::isSubPath($srcPath, $dstPath)) {
                throw new \RuntimeException('the destination folder is a subfolder of the source folder');
            }
            if ($srcDriver === $dstDriver) {
                $srcDriver->move($srcActual, $dstActualDir, $name);
            } else {
                $this->crossCopy($srcDriver, $srcActual, $srcObj, $dstDriver, $dstActualDir, $name);
                $srcDriver->remove($srcActual, $srcObj->isDir);
            }
            $this->invalidateStorageCache($srcStorage);
            $this->invalidateStorageCache($dstStorage);
            $this->notifyFsPathChanged($srcPath, [$dstPath]);
            $sync = $this->indexSync();
            $sync->maybeHookWrite(Path::dir($srcPath), false);
            $sync->maybeHookWrite($dstDirPath, false);
            if ($srcObj->isDir) {
                $sync->maybeHookWrite($dstPath, true);
            }
        } finally {
            $this->leave();
        }
    }

    public function rawCopyTo(string $srcPath, string $dstDirPath, string $newName = ''): void
    {
        $srcPath = Path::fixAndClean($srcPath);
        $dstDirPath = Path::fixAndClean($dstDirPath);
        $name = $newName === '' ? Path::base($srcPath) : $newName;
        self::assertValidName($name);
        $this->enter();
        try {
            if ($srcPath === '/' || $this->isMountRoot($srcPath)) {
                throw new \RuntimeException('cannot copy a storage mount point');
            }
            [$srcDriver, $srcActual, $srcStorage] = $this->resolve($srcPath);
            [$dstDriver, $dstActualDir, $dstStorage] = $this->resolve($dstDirPath);
            $srcObj = $srcDriver->get($srcActual);
            $dstPath = Path::join($dstDirPath, $name);
            if ($srcObj->isDir && Path::isSubPath($srcPath, $dstPath)) {
                throw new \RuntimeException('the destination folder is a subfolder of the source folder');
            }
            if ($srcDriver === $dstDriver) {
                $srcDriver->copy($srcActual, $dstActualDir, $name);
            } else {
                $this->crossCopy($srcDriver, $srcActual, $srcObj, $dstDriver, $dstActualDir, $name);
            }
            $this->invalidateStorageCache($dstStorage);
            $this->notifyFsPathChanged($dstPath);
            $sync = $this->indexSync();
            $sync->maybeHookWrite($dstDirPath, false);
            if ($srcObj->isDir) {
                $sync->maybeHookWrite($dstPath, true);
            }
        } finally {
            $this->leave();
        }
    }

    /** Copy between different drivers: materialise through a temp file. */
    private function crossCopy(DriverInterface $srcDriver, string $srcActual, Obj $srcObj, DriverInterface $dstDriver, string $dstActualDir, string $dstName): void
    {
        if ($srcObj->isDir) {
            $dstDriver->makeDir($dstActualDir, $dstName);
            $children = $srcDriver->list($srcActual);
            $childDstDir = Path::join($dstActualDir, $dstName);
            foreach ($children as $child) {
                $this->crossCopy($srcDriver, Path::join($srcActual, $child->name), $child, $dstDriver, $childDstDir, $child->name);
            }
            return;
        }
        $tmp = $this->materialize($srcDriver, $srcActual, $srcObj);
        try {
            $dstDriver->put($dstActualDir, $dstName, $tmp, $srcObj->modified);
        } finally {
            @unlink($tmp);
        }
    }

    /** Ensure the content of a source file is available as a local temp file. */
    private function materialize(DriverInterface $srcDriver, string $srcActual, Obj $srcObj): string
    {
        $link = $srcDriver->link($srcActual, $srcObj, []);
        if (($link['kind'] ?? '') === 'local' && isset($link['path']) && is_file($link['path'])) {
            $tmp = tempnam($this->config->tempDir, 'olphp_');
            if ($tmp === false || !@copy($link['path'], $tmp)) {
                throw new \RuntimeException('failed to copy source file to temp');
            }
            return $tmp;
        }
        $url = (string) ($link['url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('source driver returned no link');
        }
        return $this->downloadToTemp($url, (array) ($link['headers'] ?? []));
    }

    private function downloadToTemp(string $url, array $headers = []): string
    {
        $tmp = tempnam($this->config->tempDir, 'olphp_');
        if ($tmp === false) {
            throw new \RuntimeException('failed to create temp file');
        }
        $out = fopen($tmp, 'wb');
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $headerLines = [];
            foreach ($headers as $k => $v) {
                $headerLines[] = $k . ': ' . $v;
            }
            curl_setopt_array($ch, [
                CURLOPT_FILE => $out,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 0,
                CURLOPT_HTTPHEADER => $headerLines,
            ]);
            $ok = curl_exec($ch);
            $err = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            fclose($out);
            if ($ok === false || $status >= 400) {
                @unlink($tmp);
                throw new \RuntimeException('failed to download source: ' . ($err !== '' ? $err : 'status ' . $status));
            }
            return $tmp;
        }
        $ctx = stream_context_create(['http' => ['header' => implode("\r\n", array_map(static fn ($k, $v) => "$k: $v", array_keys($headers), $headers)), 'timeout' => 60]]);
        $in = @fopen($url, 'rb', false, $ctx);
        if ($in === false) {
            fclose($out);
            @unlink($tmp);
            throw new \RuntimeException('failed to download source');
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        return $tmp;
    }

    public static function assertValidName(string $name): void
    {
        if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, '\\')) {
            throw new \RuntimeException('using relative path is not allowed');
        }
    }

    // ------------------------------------------------------------------
    // Metadata lookup
    // ------------------------------------------------------------------

    public function nearestMeta(string $path): ?array
    {
        $path = Path::fixAndClean($path);
        $metas = $this->store->metas();
        $cur = $path;
        while (true) {
            foreach ($metas as $m) {
                if (strcasecmp((string) $m['path'], $cur) === 0) {
                    return $m;
                }
            }
            if ($cur === '/') {
                return null;
            }
            $cur = Path::dir($cur);
        }
    }

    public static function metaCoversPath(string $metaPath, string $reqPath, bool $applyToSub): bool
    {
        $metaPath = Path::fixAndClean($metaPath);
        $reqPath = Path::fixAndClean($reqPath);
        if (strcasecmp($metaPath, $reqPath) === 0) {
            return true;
        }
        if (!$applyToSub) {
            return false;
        }
        while ($reqPath !== '/') {
            $reqPath = Path::dir($reqPath);
            if (strcasecmp($metaPath, $reqPath) === 0) {
                return true;
            }
        }
        return false;
    }
}
