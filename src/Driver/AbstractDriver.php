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

    protected function addStr(string $key, string $default = ''): string
    {
        $v = $this->addition[$key] ?? null;
        if ($v === null) {
            return $default;
        }
        return (string) $v;
    }

    protected function addBool(string $key, bool $default = false): bool
    {
        if (!array_key_exists($key, $this->addition)) {
            return $default;
        }
        $v = $this->addition[$key];
        if (is_bool($v)) {
            return $v;
        }
        if ($v === null || $v === '') {
            return $default;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    protected function addInt(string $key, int $default = 0): int
    {
        $v = $this->addition[$key] ?? null;
        if ($v === null || $v === '') {
            return $default;
        }
        return (int) $v;
    }

    /** @return array<mixed> */
    protected function addArr(string $key): array
    {
        $v = $this->addition[$key] ?? null;
        if (is_array($v)) {
            return $v;
        }
        if (is_string($v) && $v !== '') {
            $d = json_decode($v, true);
            if (is_array($d)) {
                return $d;
            }
        }
        return [];
    }

    protected function rootPath(string $key = 'root_folder_path'): string
    {
        $p = (string) ($this->addition[$key] ?? '/');
        if ($p === '') {
            return '/';
        }
        return \OpenList\Support\Path::fixAndClean('/' . ltrim(str_replace('\\', '/', $p), '/'));
    }

    protected static function requireCurl(): void
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('curl PHP extension is required');
        }
    }

    /** Build metadata from the extracted Go reference map. */
    protected static function metaInfo(string $name): array
    {
        return DriverMeta::info($name);
    }

    /**
     * Best-effort persistence of rotated credentials/fields back into the
     * storage row (port of op.MustSaveDriverStorage). Merges only the supplied
     * keys into the current DB addition so concurrent fields are preserved.
     *
     * @param array<string,mixed> $fields
     */
    protected function persistAddition(array $fields, ?string $status = null): void
    {
        foreach ($fields as $k => $v) {
            $this->addition[$k] = $v;
        }
        $this->storage['addition'] = json_encode($this->addition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($status !== null) {
            $this->storage['status'] = $status;
        }
        $id = (int) ($this->storage['id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        try {
            $cfg = \OpenList\Support\Config::load();
            $store = new \OpenList\Support\Store($cfg);
            $row = $store->storageById($id);
            if ($row === null) {
                return;
            }
            $existing = json_decode((string) ($row['addition'] ?? '{}'), true);
            if (!is_array($existing)) {
                $existing = [];
            }
            foreach ($fields as $k => $v) {
                $existing[$k] = $v;
            }
            $row['addition'] = json_encode($existing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($status !== null) {
                $row['status'] = $status;
            }
            $store->updateStorage($row);
        } catch (\Throwable) {
            // persistence is best-effort; the in-memory token still works for this request
        }
    }

    /**
     * Seed rapid-upload capability (port of driver.SeedRapidUploader).
     *
     * @return array<int,string> lowercase hash algorithm names accepted (e.g. md5, sha1)
     */
    public function rapidHashAlgos(): array
    {
        return [];
    }

    public function rapidHashNeedsPieces(): bool
    {
        return false;
    }

    /**
     * Attempt a hash-driven rapid upload (秒传).
     *
     * @param array<string,mixed> $req name, size, whole[algo=>hex], slice_size,
     *        slice_md5s, slice_md5, slice_sha1s, source_file (?string temp path)
     * @return Obj|null uploaded object; null/throw when unsupported or not confirmed
     */
    public function rapidUploadByHashes(string $dstDir, array $req, bool $overwrite = false): ?Obj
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
