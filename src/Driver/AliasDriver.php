<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Fs;
use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Simplified port of drivers/alias.
 *
 * The addition field "paths" is a newline-separated list of "name:target"
 * entries, where target is a virtual path inside the OpenList filesystem
 * (e.g. "/local/photos"). A line without a name uses the last path segment
 * as its name. When only one key exists, the alias root maps directly to its
 * target; with multiple keys each key is exposed as a virtual folder.
 *
 * Only the "first" conflict policy is implemented: reads use the first
 * target that succeeds and writes go to the first target.
 */
final class AliasDriver extends AbstractDriver
{
    private ?Fs $fs = null;
    /** @var array<int,string> */
    private array $rootOrder = [];
    /** @var array<string,array<int,string>> */
    private array $pathMap = [];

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

    /**
     * @return array{0:array<int,string>,1:string} targets and the sub path ('' or '/a/b')
     */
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
        $key = $parts[0];
        $sub = isset($parts[1]) ? '/' . $parts[1] : '';
        return [$this->pathMap[$key] ?? [], $sub];
    }

    private function targetPath(string $target, string $sub): string
    {
        if ($sub === '' || $sub === '/') {
            return Path::fixAndClean($target);
        }
        return Path::join(Path::fixAndClean($target), $sub);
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
        foreach ($targets as $target) {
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
        foreach ($targets as $target) {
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
        foreach ($targets as $target) {
            try {
                [$link] = $this->fs()->rawLink($this->targetPath($target, $sub), $args);
                return $link;
            } catch (\Throwable $e) {
                $last = $e;
            }
        }
        throw $last;
    }

    private function firstTargetForWrite(string $actualPath): string
    {
        $actualPath = Path::fixAndClean('/' . $actualPath);
        if ($this->isMulti()) {
            $trimmed = ltrim($actualPath, '/');
            if ($trimmed === '') {
                throw new \RuntimeException('cannot write to the alias root');
            }
            $parts = explode('/', $trimmed, 2);
            $key = $parts[0];
            $sub = isset($parts[1]) ? '/' . $parts[1] : '';
        } else {
            $key = $this->rootOrder[0];
            $sub = $actualPath === '/' ? '' : $actualPath;
        }
        $targets = $this->pathMap[$key] ?? [];
        if ($targets === []) {
            throw new \RuntimeException('object not found');
        }
        return $this->targetPath($targets[0], $sub);
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $virtual = $this->firstTargetForWrite(Path::join($parentDir, $name));
        $this->fs()->rawMakeDir($virtual);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $virtualDir = $this->firstTargetForWrite($dstDir);
        $this->fs()->rawPut($virtualDir, $name, $sourceFile, $mtime);
    }

    public function remove(string $path, bool $isDir): void
    {
        $virtual = $this->firstTargetForWrite($path);
        $this->fs()->rawRemove($virtual);
    }

    public function rename(string $path, string $newName): void
    {
        $virtual = $this->firstTargetForWrite($path);
        $this->fs()->rawRename($virtual, $newName);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $virtualSrc = $this->firstTargetForWrite($srcPath);
        $virtualDstDir = $this->firstTargetForWrite($dstDir);
        $this->fs()->rawMoveTo($virtualSrc, $virtualDstDir, $newName);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $virtualSrc = $this->firstTargetForWrite($srcPath);
        $virtualDstDir = $this->firstTargetForWrite($dstDir);
        $this->fs()->rawCopyTo($virtualSrc, $virtualDstDir, $newName);
    }
}
