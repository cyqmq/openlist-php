<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * File-backed interactive driver message channel (port of internal/message.Http).
 *
 * Go keeps two unbuffered channels in memory; PHP requests are separate
 * processes, so messages are exchanged through files under <data>/messages/.
 * The admin API mirrors Go: /message/get returns "no message" (404) when the
 * outbox is empty, /message/send only succeeds when a driver is actively
 * waiting in waitReceive() (otherwise "nowhere needed", 500).
 */
final class MessageService
{
    private static function dir(?string $dataDir = null): string
    {
        if ($dataDir === null || $dataDir === '') {
            $cfg = Config::load();
            $dataDir = $cfg->dataDir;
        }
        $dir = rtrim($dataDir, "/\\") . DIRECTORY_SEPARATOR . 'messages';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    /** @param callable(array<string,mixed>&):mixed $fn */
    private static function withLock(callable $fn, ?string $dataDir = null): mixed
    {
        $dir = self::dir($dataDir);
        $lock = @fopen($dir . DIRECTORY_SEPARATOR . 'messages.lock', 'c+');
        if ($lock === false) {
            return null;
        }
        try {
            @flock($lock, LOCK_EX);
            return $fn($dir);
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<int,mixed> */
    private static function readList(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $d = json_decode((string) @file_get_contents($file), true);
        return is_array($d) ? array_values($d) : [];
    }

    /** @param array<int,mixed> $list */
    private static function writeList(string $file, array $list): void
    {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        @file_put_contents($tmp, json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @rename($tmp, $file);
    }

    /**
     * Driver → admin web (Go Http.Send / WaitSend).
     *
     * @param array<string,mixed> $message
     */
    public static function send(array $message, ?string $dataDir = null): bool
    {
        $res = self::withLock(static function (string $dir) use ($message): bool {
            $file = $dir . DIRECTORY_SEPARATOR . 'outbox.json';
            $list = self::readList($file);
            if (count($list) >= 100) {
                return false;
            }
            $list[] = $message;
            self::writeList($file, $list);
            return true;
        }, $dataDir);
        return $res === true;
    }

    /**
     * Driver waits and polls for a web reply (Go Http.WaitReceive).
     */
    public static function waitReceive(int $timeoutSec, ?string $dataDir = null): ?string
    {
        $dir = self::dir($dataDir);
        $waiter = $dir . DIRECTORY_SEPARATOR . 'inbox.waiter';
        @file_put_contents($waiter, (string) getmypid());
        $deadline = microtime(true) + max(0, $timeoutSec);
        try {
            do {
                $msg = self::withLock(static function (string $dir): ?string {
                    $file = $dir . DIRECTORY_SEPARATOR . 'inbox.json';
                    $list = self::readList($file);
                    if ($list === []) {
                        return null;
                    }
                    $first = array_shift($list);
                    self::writeList($file, $list);
                    return is_string($first) ? $first : (string) ($first['message'] ?? '');
                }, $dataDir);
                if ($msg !== null) {
                    return $msg;
                }
                if (microtime(true) >= $deadline) {
                    return null;
                }
                usleep(50000);
            } while (true);
        } finally {
            @unlink($waiter);
        }
    }

    /** Admin web → driver (Go Http.SendHandle); fails when no driver is waiting. */
    public static function webSend(string $message, ?string $dataDir = null): bool
    {
        return self::withLock(static function (string $dir) use ($message): bool {
            if (!is_file($dir . DIRECTORY_SEPARATOR . 'inbox.waiter')) {
                return false;
            }
            $file = $dir . DIRECTORY_SEPARATOR . 'inbox.json';
            $list = self::readList($file);
            $list[] = $message;
            self::writeList($file, $list);
            return true;
        }, $dataDir) === true;
    }

    /** Admin web polls driver → web queue (Go Http.GetHandle); null when empty. */
    public static function pullToWeb(?string $dataDir = null): ?array
    {
        $res = self::withLock(static function (string $dir): ?array {
            $file = $dir . DIRECTORY_SEPARATOR . 'outbox.json';
            $list = self::readList($file);
            if ($list === []) {
                return null;
            }
            $first = array_shift($list);
            self::writeList($file, $list);
            return is_array($first) ? $first : null;
        }, $dataDir);
        return is_array($res) ? $res : null;
    }
}
