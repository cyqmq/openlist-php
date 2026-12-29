<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * Virtual path helpers, ported from pkg/utils/path.go and internal/fs.
 * Virtual paths are always POSIX-style, start with "/" and are cleaned.
 */
final class Path
{
    public static function fixAndClean(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }
        return self::clean($path);
    }

    /** POSIX path.Clean semantics on absolute paths. */
    public static function clean(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $absolute = str_starts_with($path, '/');
        $parts = explode('/', $path);
        $stack = [];
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($stack !== []) {
                    array_pop($stack);
                }
                continue;
            }
            $stack[] = $part;
        }
        $result = implode('/', $stack);
        return $absolute ? '/' . $result : ($result === '' ? '.' : $result);
    }

    public static function join(string ...$parts): string
    {
        $filtered = [];
        foreach ($parts as $p) {
            if ($p !== '') {
                $filtered[] = $p;
            }
        }
        if ($filtered === []) {
            return '';
        }
        return self::clean(implode('/', $filtered));
    }

    /** Directory part of a virtual path (POSIX dirname). */
    public static function dir(string $path): string
    {
        $path = self::fixAndClean($path);
        if ($path === '/') {
            return '/';
        }
        $pos = strrpos($path, '/');
        if ($pos === false || $pos === 0) {
            return '/';
        }
        return substr($path, 0, $pos);
    }

    /** Base name of a virtual path. */
    public static function base(string $path): string
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $pos = strrpos($path, '/');
        return $pos === false ? $path : substr($path, $pos + 1);
    }

    public static function ext(string $path): string
    {
        $base = self::base($path);
        $pos = strrpos($base, '.');
        if ($pos === false || $pos === 0) {
            return '';
        }
        return strtolower(substr($base, $pos + 1));
    }

    /**
     * Port of utils.JoinBasePath: resolves a user-supplied path against the
     * user's base path, rejecting any path that contains "..".
     *
     * @throws \InvalidArgumentException with the upstream error text
     */
    public static function joinBasePath(string $basePath, string $reqPath): string
    {
        if (str_contains($reqPath, '..')) {
            throw new \InvalidArgumentException('using relative path is not allowed');
        }
        $reqPath = self::fixAndClean($reqPath);
        return self::clean(self::fixAndClean($basePath) . '/' . ltrim($reqPath, '/'));
    }

    public static function pathEqual(string $a, string $b): bool
    {
        return self::fixAndClean($a) === self::fixAndClean($b);
    }

    public static function isSubPath(string $parent, string $child): bool
    {
        $parent = self::fixAndClean($parent);
        $child = self::fixAndClean($child);
        if ($parent === $child) {
            return true;
        }
        $prefix = $parent === '/' ? '/' : $parent . '/';
        return str_starts_with($child, $prefix);
    }

    /** Remove the ".balance..." suffix used for load balanced mount points. */
    public static function actualMountPath(string $mountPath): string
    {
        $idx = strrpos($mountPath, '.balance');
        $mountPath = $idx === false ? $mountPath : substr($mountPath, 0, $idx);
        $mountPath = str_replace('\\', '/', $mountPath);
        $trimmed = rtrim($mountPath, '/');
        return $trimmed === '' ? '/' : $trimmed;
    }

    public static function isSystemFile(string $name): bool
    {
        if (in_array($name, ['.DS_Store', 'desktop.ini', 'Thumbs.db', '@eaDir'], true)) {
            return true;
        }
        return str_starts_with($name, '._');
    }

    /** Encode each segment of a path for URLs (slashes preserved). */
    public static function encodePath(string $path): string
    {
        $segments = explode('/', $path);
        return implode('/', array_map('rawurlencode', $segments));
    }
}
