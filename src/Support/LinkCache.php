<?php

declare(strict_types=1);

namespace OpenList\Support;

/** Small file-backed link cache for Fs::rawLink (enabled via setting link_cache_ttl). */
final class LinkCache
{
    private static function dir(string $dataDir): string
    {
        return rtrim($dataDir, '/\\') . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'links';
    }

    private static function file(string $dataDir, string $key): string
    {
        return self::dir($dataDir) . DIRECTORY_SEPARATOR . sha1($key) . '.json';
    }

    /** @return array<string,mixed>|null */
    public static function get(string $dataDir, string $key): ?array
    {
        $f = self::file($dataDir, $key);
        if (!is_file($f)) {
            return null;
        }
        $d = json_decode((string) @file_get_contents($f), true);
        if (!is_array($d) || (int) ($d['expires'] ?? 0) < time()) {
            if (is_file($f)) {
                @unlink($f);
            }
            return null;
        }
        return is_array($d['entry'] ?? null) ? $d['entry'] : null;
    }

    /** @param array<string,mixed> $entry */
    public static function set(string $dataDir, string $key, array $entry, int $ttl): void
    {
        $dir = self::dir($dataDir);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        @file_put_contents(self::file($dataDir, $key), json_encode(['expires' => time() + max(1, $ttl), 'entry' => $entry], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** Remove all cached links for one storage id (files are prefixed by storage key). */
    public static function invalidateStorage(string $dataDir, int $storageId): void
    {
        $dir = self::dir($dataDir);
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
            $d = json_decode((string) @file_get_contents($file), true);
            if (is_array($d) && (int) ($d['entry']['storage_id'] ?? 0) === $storageId) {
                @unlink($file);
            }
        }
    }

    public static function clear(string $dataDir): void
    {
        $dir = self::dir($dataDir);
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
            @unlink($file);
        }
    }
}
