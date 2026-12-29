<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\Auth\Users;
use OpenList\Support\Path;
use OpenList\Support\Store;

/**
 * Port of server/common/check.go.
 */
final class Policy
{
    /** @param array<string,mixed>|null $meta */
    public static function canRead(?array $user, ?array $meta, string $path): bool
    {
        if ($user === null) {
            return true;
        }
        if ($meta !== null && !empty($meta['read_users']) && !in_array((int) $user['id'], array_map('intval', $meta['read_users']), true)
            && Fs::metaCoversPath((string) $meta['path'], $path, (bool) $meta['read_users_sub'])) {
            return false;
        }
        return true;
    }

    /** @param array<string,mixed>|null $meta */
    public static function canWrite(?array $user, ?array $meta, string $path): bool
    {
        if ($user === null) {
            return true;
        }
        if ($meta !== null && !empty($meta['write_users']) && !in_array((int) $user['id'], array_map('intval', $meta['write_users']), true)
            && Fs::metaCoversPath((string) $meta['path'], $path, (bool) $meta['write_users_sub'])) {
            return false;
        }
        return true;
    }

    /** @param array<string,mixed>|null $meta */
    public static function canWriteContentBypassUserPerms(?array $meta, string $path): bool
    {
        if ($meta === null || empty($meta['write'])) {
            return false;
        }
        if (Path::pathEqual((string) $meta['path'], $path)) {
            return true;
        }
        return Path::isSubPath((string) $meta['path'], $path) && !empty($meta['w_sub']);
    }

    /** @param array<string,mixed>|null $meta */
    public static function canAccess(array $user, ?array $meta, string $reqPath, string $password): bool
    {
        if ($meta !== null && !Users::canSeeHides($user) && $meta['hide'] !== ''
            && Fs::metaCoversPath((string) $meta['path'], Path::dir($reqPath), (bool) $meta['h_sub'])) {
            foreach (preg_split('/\r?\n/', (string) $meta['hide']) ?: [] as $pattern) {
                $pattern = trim($pattern);
                if ($pattern === '') {
                    continue;
                }
                $re = '~' . str_replace('~', '\~', $pattern) . '~u';
                if (@preg_match($re, Path::base($reqPath)) === 1) {
                    return false;
                }
            }
        }
        if (!self::canRead($user, $meta, $reqPath)) {
            return false;
        }
        if (Users::canAccessWithoutPassword($user)) {
            return true;
        }
        if ($meta === null || (string) $meta['password'] === '') {
            return true;
        }
        if (!Fs::metaCoversPath((string) $meta['path'], $reqPath, (bool) $meta['p_sub'])) {
            return true;
        }
        return hash_equals((string) $meta['password'], $password);
    }

    public static function isStorageSignEnabled(Fs $fs, string $path): bool
    {
        try {
            [, , $storage] = $fs->resolve($path);
            return !empty($storage['enable_sign']);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether the listed content at $path should hide entries matching meta.Hide.
     *
     * @param array<string,mixed>|null $meta
     */
    public static function shouldHideByMeta(array $user, ?array $meta, string $path): bool
    {
        if (Users::canSeeHides($user)) {
            return false;
        }
        if ($meta === null || (string) $meta['hide'] === '') {
            return false;
        }
        return Fs::metaCoversPath((string) $meta['path'], $path, (bool) $meta['h_sub']);
    }

    public static function matchesHide(string $name, string $hideRegex): bool
    {
        foreach (preg_split('/\r?\n/', $hideRegex) ?: [] as $pattern) {
            $pattern = trim($pattern);
            if ($pattern === '') {
                continue;
            }
            $re = '~' . str_replace('~', '\~', $pattern) . '~u';
            if (@preg_match($re, $name) === 1) {
                return true;
            }
        }
        return false;
    }
}
