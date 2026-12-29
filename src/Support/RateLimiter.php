<?php

declare(strict_types=1);

namespace OpenList\Support;

/** Download/upload throttling and global connection slot limiter. */
final class RateLimiter
{
    public static function throttle(int $bytes, int $bytesPerSecond): void
    {
        if ($bytes <= 0 || $bytesPerSecond <= 0) {
            return;
        }
        $delay = $bytes / $bytesPerSecond;
        if ($delay > 0) {
            usleep((int) max(1, round($delay * 1000000)));
        }
    }

    /**
     * Acquire one of $max exclusive lock slots under $dir/locks. Returns a
     * resource on success, null when unlimited, or false when all slots busy.
     *
     * @return resource|null|false
     */
    public static function acquire(int $max, string $dir, string $prefix = 'conn')
    {
        if ($max <= 0) {
            return null;
        }
        $lockDir = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'locks';
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0777, true);
        }
        for ($i = 0; $i < $max; $i++) {
            $fh = @fopen($lockDir . DIRECTORY_SEPARATOR . $prefix . '-' . $i . '.lock', 'c+');
            if ($fh === false) {
                continue;
            }
            if (@flock($fh, LOCK_EX | LOCK_NB)) {
                return $fh;
            }
            fclose($fh);
        }
        return false;
    }

    /** @param resource|null $slot */
    public static function release($slot): void
    {
        if (is_resource($slot)) {
            @flock($slot, LOCK_UN);
            @fclose($slot);
        }
    }
}
