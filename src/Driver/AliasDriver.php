<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Fs;
use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Port of drivers/alias with conflict policy support.
 *
 * "paths" is a newline-separated list of "name:target" entries where target is
 * a virtual path inside OpenList (e.g. "/local/photos"). Repeating the same
 * name maps one alias folder to multiple backend paths; how reads/writes pick
 * among them is controlled by:
 *   read_conflict_policy:  first (default) | random | all
 *   write_conflict_policy: disabled (default) | first | deterministic |
 *                          deterministic_or_all | all | all_strict
 *   put_conflict_policy:   same as write + random | quota | quota_strict
 */
final class AliasDriver extends AbstractDriver
{
    private const READ_POLICIES = ['first', 'random', 'all'];
    private const WRITE_POLICIES = ['disabled', 'first', 'deterministic', 'deterministic_or_all', 'all', 'all_strict'];
    private const PUT_POLICIES = ['disabled', 'first', 'deterministic', 'deterministic_or_all', 'all', 'all_strict', 'random', 'quota', 'quota_strict'];

    private ?Fs $fs = null;
    /** @var array<int,string> */
    private array $rootOrder = [];
    /** @var array<string,array<int,string>> */
    private array $pathMap = [];
    private string $readPolicy = 'first';
    private string $writePolicy = 'disabled';
    private string $putPolicy = 'disabled';

    public function __construct(?Fs $fs = null)
    {
        $this->fs = $fs;
    }

    public function setFs(Fs $fs): void
    {
        $this->fs = $fs;
    }

    public static function info(): array
    {
        return self::makeInfo('Alias', [
            'local_sort' => true,
            'no_cache' => true,
            'default_root' => '/',
            'proxy_range_option' => true,
        ], [
            ['name' => 'paths', 'type' => 'text', 'default' => '', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'read_conflict_policy', 'type' => 'select', 'default' => 'first', 'options' => 'first,random,all', 'required' => false, 'help' => ''],
            ['name' => 'write_conflict_policy', 'type' => 'select', 'default' => 'disabled', 'options' => 'disabled,first,deterministic,deterministic_or_all,all,all_strict', 'required' => false, 'help' => 'How the driver handles identical backend paths when renaming, removing, or making directories.'],
            ['name' => 'put_conflict_policy', 'type' => 'select', 'default' => 'disabled', 'options' => 'disabled,first,deterministic,deterministic_or_all,all,all_strict,random,quota,quota_strict', 'required' => false, 'help' => 'How the driver handles identical backend paths when uploading, copying, moving, or decompressing.'],
            ['name' => 'file_consistency_check', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'download_concurrency', 'type' => 'number', 'default' => '0', 'options' => '', 'required' => false, 'help' => 'Need to enable proxy'],
            ['name' => 'download_part_size', 'type' => 'number', 'default' => '0', 'options' => '', 'required' => false, 'help' => 'Need to enable proxy. Unit: KB'],
            ['name' => 'provider_pass_through', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'details_pass_through', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => ''],
        ]);
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $paths = (string) ($this->addition['paths'] ?? '');
        $this->rootOrder = [];
        $this->pathMap = [];
        foreach (preg_split('/\r?\n/', $paths) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos !== false && $pos > 0 && !str_contains(substr($line, 0, $pos), '/')) {
                $name = substr($line, 0, $pos);
                $target = substr($line, $pos + 1);
            } else {
                $name = Path::base($line);
                $target = $line;
            }
            $name = trim($name);
            $target = trim($target);
            if ($name === '' || $target === '') {
                continue;
            }
            if (!isset($this->pathMap[$name])) {
                $this->rootOrder[] = $name;
                $this->pathMap[$name] = [];
            }
            $this->pathMap[$name][] = Path::fixAndClean($target);
        }
        if ($this->rootOrder === []) {
            throw new \RuntimeException('paths is required');
        }
        $read = (string) ($this->addition['read_conflict_policy'] ?? 'first');
        $this->readPolicy = in_array($read, self::READ_POLICIES, true) ? $read : 'first';
        $write = (string) ($this->addition['write_conflict_policy'] ?? 'disabled');
        $this->writePolicy = in_array($write, self::WRITE_POLICIES, true) ? $write : 'disabled';
        $put = (string) ($this->addition['put_conflict_policy'] ?? 'disabled');
        $this->putPolicy = in_array($put, self::PUT_POLICIES, true) ? $put : 'disabled';
    }

    private function fs(): Fs
    {
        if ($this->fs === null) {
            throw new \RuntimeException('alias driver is not bound to the filesystem');
        }
        return $this->fs;
    }

    private function isMulti(): bool
    {
        return count($this->rootOrder) > 1;
    }

    /** @return array{0:array<int,string>,1:string} targets and the sub path ('' or '/a/b') */
    private function resolve(string $actualPath): array
    {
        $actualPath = Path::fixAndClean('/' . $actualPath);
        if (!$this->isMulti()) {
            $sub = $actualPath === '/' ? '' : $actualPath;
            return [$this->pathMap[$this->rootOrder[0]], $sub];
        }
        $trimmed = ltrim($actualPath, '/');
        if ($trimmed === '') {
            return [[], ''];
        }
        $parts = explode('/', $trimmed, 2);
        return [$this->pathMap[$parts[0]] ?? [], isset($parts[1]) ? '/' . $parts[1] : ''];
    }

    private function targetPath(string $target, string $sub): string
    {
        if ($sub === '' || $sub === '/') {
            return Path::fixAndClean($target);
        }
        return Path::join(Path::fixAndClean($target), $sub);
    }

    /** @param array<int,string> $targets @return array<int,string> */
    private function orderForRead(array $targets): array
    {
        if ($this->readPolicy === 'random' && count($targets) > 1) {
            shuffle($targets);
        }
        return array_values($targets);
    }

    // ------------------------------------------------------------------
    // Read operations
    // ------------------------------------------------------------------

    /** Port of Alias ResolveLinkCacheMode: delegate to the first resolved backend. */
    public function resolveLinkCacheMode(string $path): int
    {
        if ($this->fs === null) {
            return 0;
        }
        [$targets, $sub] = $this->resolve($path);
        foreach ($targets as $target) {
            try {
                $virtual = $this->targetPath($target, $sub);
                [$driver, $actual, $storage] = $this->fs->resolve($virtual);
                if ($driver === $this) {
                    continue;
                }
                return Fs::linkCacheModeFor($storage, $driver, $actual);
            } catch (\Throwable) {
                continue;
            }
        }
        return 0;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . $dir);
        if ($this->isMulti() && $dir === '/') {
            $out = [];
            $modified = (int) ($this->storage['modified_ts'] ?? 0);
            foreach ($this->rootOrder as $key) {
                $out[] = Obj::dir($key, $modified);
            }
            return $out;
        }
        [$targets, $sub] = $this->resolve($dir);
        if ($targets === []) {
            throw new \RuntimeException('object not found');
        }
        $last = new \RuntimeException('object not found');
        if ($this->readPolicy === 'all' && count($targets) > 1) {
            $merged = [];
            $seen = [];
            foreach ($targets as $target) {
                try {
                    foreach ($this->fs()->rawList($this->targetPath($target, $sub)) as $obj) {
                        if (!isset($seen[$obj->name])) {
                            $seen[$obj->name] = true;
                            $merged[] = $obj;
                        }
                    }
                } catch (\Throwable $e) {
                    $last = $e;
                }
            }
            if ($merged !== []) {
                return $merged;
            }
            throw $last;
        }
        foreach ($this->orderForRead($targets) as $target) {
            try {
                return $this->fs()->rawList($this->targetPath($target, $sub));
            } catch (\Throwable $e) {
                $last = $e;
            }
        }
        throw $last;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . $path);
        if ($this->isMulti() && $path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->path = '/';
            $obj->id = '/';
            $obj->provider = 'Alias';
            return $obj;
        }
        [$targets, $sub] = $this->resolve($path);
        if ($targets === []) {
            throw new \RuntimeException('object not found');
        }
        $last = new \RuntimeException('object not found');
        foreach ($this->orderForRead($targets) as $target) {
            try {
                return $this->fs()->rawGet($this->targetPath($target, $sub));
            } catch (\Throwable $e) {
                $last = $e;
            }
        }
        throw $last;
    }

    public function exists(string $path): bool
    {
        try {
            $this->get($path);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        [$targets, $sub] = $this->resolve($path);
        $last = new \RuntimeException('object not found');
        foreach ($this->orderForRead($targets) as $target) {
            try {
                [$link] = $this->fs()->rawLink($this->targetPath($target, $sub), $args);
                return $link;
            } catch (\Throwable $e) {
                $last = $e;
            }
        }
        throw $last;
    }

    // ------------------------------------------------------------------
    // Write target selection
    // ------------------------------------------------------------------

    /**
     * Pick backend targets for a write operation according to the configured
     * conflict policy.
     *
     * @param array<int,string> $targets
     * @param string $sub sub path relative to the target root for the new/affected object
     * @param string $name child name (hash key for deterministic policies)
     * @return array{0:array<int,string>,1:bool} chosen targets and whether errors must be strict
     */
    private function selectWriteTargets(array $targets, string $sub, string $name, bool $forPut, int $requiredBytes = 0): array
    {
        $count = count($targets);
        if ($count <= 1) {
            return [$targets, true];
        }
        $policy = $forPut ? $this->putPolicy : $this->writePolicy;
        switch ($policy) {
            case 'disabled':
                throw new \RuntimeException('path conflict: conflict policy is disabled');
            case 'first':
                return [[$targets[0]], true];
            case 'random':
                return [[$targets[array_rand($targets)]], true];
            case 'deterministic':
                return [[$targets[crc32($name) % $count]], true];
            case 'deterministic_or_all':
                $det = $targets[crc32($name) % $count];
                if ($this->fs()->rawExists($this->targetPath($det, $sub))) {
                    return [[$det], true];
                }
                return [$targets, false];
            case 'all':
                return [$targets, false];
            case 'all_strict':
                return [$targets, true];
            case 'quota':
            case 'quota_strict':
                $best = null;
                $bestFree = -1;
                $any = false;
                foreach ($targets as $target) {
                    $details = $this->fs()->rawDetails($target);
                    if ($details === null) {
                        continue;
                    }
                    $free = (int) ($details['free_space'] ?? 0);
                    if ($policy === 'quota_strict' && $free < $requiredBytes) {
                        continue;
                    }
                    $any = true;
                    if ($free > $bestFree) {
                        $bestFree = $free;
                        $best = $target;
                    }
                }
                if ($policy === 'quota_strict' && !$any) {
                    throw new \RuntimeException('none of same-name dirs has enough space');
                }
                return [[$best ?? $targets[0]], true];
        }
        throw new \RuntimeException('path conflict: unknown conflict policy');
    }

    /**
     * Apply $fn to each target, with tolerant error handling unless $strict.
     *
     * @param array<int,string> $targets
     * @param callable(string):void $fn
     */
    private function applyToTargets(array $targets, bool $strict, callable $fn): void
    {
        $last = null;
        $ok = 0;
        foreach ($targets as $target) {
            try {
                $fn($target);
                $ok++;
            } catch (\Throwable $e) {
                $last = $e;
                if ($strict) {
                    throw $e;
                }
            }
        }
        if ($ok === 0 && $last !== null) {
            throw $last;
        }
    }

    // ------------------------------------------------------------------
    // Write operations
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        [$targets, $parentSub] = $this->resolve($parentDir);
        if ($targets === []) {
            throw new \RuntimeException('object not found');
        }
        $sub = Path::join($parentSub === '' ? '/' : $parentSub, $name);
        [$chosen, $strict] = $this->selectWriteTargets($targets, $sub, $name, false);
        $this->applyToTargets($chosen, $strict, function (string $target) use ($parentSub, $name): void {
            $dirVirtual = $this->targetPath($target, $parentSub);
            $this->fs()->rawMakeDir(Path::join($dirVirtual, $name));
        });
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        [$targets, $parentSub] = $this->resolve($dstDir);
        if ($targets === []) {
            throw new \RuntimeException('object not found');
        }
        $sub = Path::join($parentSub === '' ? '/' : $parentSub, $name);
        $size = (int) @filesize($sourceFile);
        [$chosen, $strict] = $this->selectWriteTargets($targets, $sub, $name, true, $size);
        $this->applyToTargets($chosen, $strict, function (string $target) use ($parentSub, $name, $sourceFile, $mtime): void {
            $dirVirtual = $this->targetPath($target, $parentSub);
            $this->fs()->rawPut($dirVirtual, $name, $sourceFile, $mtime);
        });
    }

    public function remove(string $path, bool $isDir): void
    {
        [$targets, $sub] = $this->resolve($path);
        if ($targets === []) {
            throw new \RuntimeException('object not found');
        }
        $name = Path::base($sub === '' ? (string) $path : $sub);
        [$chosen, $strict] = $this->selectWriteTargets($targets, $sub, $name, false);
        $this->applyToTargets($chosen, $strict, function (string $target) use ($sub): void {
            $this->fs()->rawRemove($this->targetPath($target, $sub));
        });
    }

    public function rename(string $path, string $newName): void
    {
        [$targets, $sub] = $this->resolve($path);
        if ($targets === []) {
            throw new \RuntimeException('object not found');
        }
        $name = Path::base($sub === '' ? (string) $path : $sub);
        [$chosen, $strict] = $this->selectWriteTargets($targets, $sub, $name, false);
        $this->applyToTargets($chosen, $strict, function (string $target) use ($sub, $newName): void {
            $this->fs()->rawRename($this->targetPath($target, $sub), $newName);
        });
    }

    /** Find the first existing backend path for a read source. */
    private function firstExisting(string $actualPath): array
    {
        [$targets, $sub] = $this->resolve($actualPath);
        $last = new \RuntimeException('object not found');
        foreach ($this->orderForRead($targets) as $target) {
            $virtual = $this->targetPath($target, $sub);
            try {
                $this->fs()->rawGet($virtual);
                return [$virtual, $sub];
            } catch (\Throwable $e) {
                $last = $e;
            }
        }
        throw $last;
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        [$srcVirtual, $srcSub] = $this->firstExisting($srcPath);
        [$dstTargets, $dstParentSub] = $this->resolve($dstDir);
        if ($dstTargets === []) {
            throw new \RuntimeException('object not found');
        }
        $dstSub = Path::join($dstParentSub === '' ? '/' : $dstParentSub, $newName);
        [$chosen, $strict] = $this->selectWriteTargets($dstTargets, $dstSub, $newName, true, 0);
        if (count($chosen) > 1) {
            throw new \RuntimeException('cannot move fewer objs to more paths, please try copying');
        }
        $dstVirtualDir = $this->targetPath($chosen[0], $dstParentSub);
        $this->fs()->rawMoveTo($srcVirtual, $dstVirtualDir, $newName);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        [$srcVirtual] = $this->firstExisting($srcPath);
        [$dstTargets, $dstParentSub] = $this->resolve($dstDir);
        if ($dstTargets === []) {
            throw new \RuntimeException('object not found');
        }
        $dstSub = Path::join($dstParentSub === '' ? '/' : $dstParentSub, $newName);
        [$chosen, $strict] = $this->selectWriteTargets($dstTargets, $dstSub, $newName, true, 0);
        $this->applyToTargets($chosen, $strict, function (string $target) use ($srcVirtual, $dstParentSub, $newName): void {
            $dstVirtualDir = $this->targetPath($target, $dstParentSub);
            $this->fs()->rawCopyTo($srcVirtual, $dstVirtualDir, $newName);
        });
    }
}
