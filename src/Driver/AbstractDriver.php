<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;

/**
 * Default implementations: read/write operations throw "not implement"
 * unless the concrete driver overrides them.
 */
abstract class AbstractDriver implements DriverInterface
{
    /** @var array<string,mixed> */
    protected array $storage = [];
    /** @var array<string,mixed> */
    protected array $addition = [];

    public function init(array $storage): void
    {
        $this->storage = $storage;
        $decoded = json_decode((string) ($storage['addition'] ?? '{}'), true);
        $this->addition = is_array($decoded) ? $decoded : [];
    }

    public function storage(): array
    {
        return $this->storage;
    }

    /** @return array<string,mixed> */
    public function addition(): array
    {
        return $this->addition;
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

    public function makeDir(string $parentDir, string $name): void
    {
        throw new \RuntimeException('not implement');
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        throw new \RuntimeException('not implement');
    }

    public function remove(string $path, bool $isDir): void
    {
        throw new \RuntimeException('not implement');
    }

    public function rename(string $path, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function details(): ?array
    {
        return null;
    }

    /** Build the driver metadata common to all drivers. */
    protected static function makeInfo(string $name, array $config, array $additional): array
    {
        $defaults = [
            'name' => $name,
            'local_sort' => false,
            'only_proxy' => false,
            'no_cache' => false,
            'no_upload' => false,
            'need_ms' => false,
            'default_root' => '',
            'alert' => '',
            'only_indices' => false,
            'prefer_proxy' => false,
        ];
        return [
            'name' => $name,
            'config' => array_merge($defaults, $config),
            'additional' => $additional,
        ];
    }
}
