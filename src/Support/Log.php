<?php

declare(strict_types=1);

namespace OpenList\Support;

use OpenList\Http\Request;

/**
 * Lightweight file logger with lumberjack-like rotation and Gin-style request
 * log filters, ported from internal/bootstrap/log.go and
 * server/middlewares/filtered_logger.go.
 *
 * Configuration (config.json "log"):
 *   enable, name, max_size (MB), max_backups, max_age (days), compress,
 *   filter.enable, filter.filters[{cidr, path, method}]
 */
final class Log
{
    private static bool $initialized = false;
    private static bool $enabled = true;
    private static string $file = '';
    private static int $maxSize = 50;
    private static int $maxBackups = 30;
    private static int $maxAge = 28;
    private static bool $compress = false;
    private static bool $filterEnabled = false;
    /** @var array<int,array<string,mixed>> */
    private static array $filters = [];

    public static function init(Config $config): void
    {
        $log = is_array($config->data['log'] ?? null) ? $config->data['log'] : [];
        self::$initialized = true;
        self::$enabled = self::toBool($log['enable'] ?? true, true);
        self::$file = $config->logFile !== '' ? $config->logFile : ($config->dataDir . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'log.log');
        self::$maxSize = max(0, (int) ($log['max_size'] ?? 50));
        self::$maxBackups = max(0, (int) ($log['max_backups'] ?? 30));
        self::$maxAge = max(0, (int) ($log['max_age'] ?? 28));
        self::$compress = self::toBool($log['compress'] ?? false, false);
        $filter = is_array($log['filter'] ?? null) ? $log['filter'] : [];
        self::$filters = is_array($filter['filters'] ?? null) ? array_values(array_filter($filter['filters'], 'is_array')) : [];
        self::$filterEnabled = self::toBool($filter['enable'] ?? false, false) && self::$filters !== [];

        if (self::$enabled) {
            $dir = dirname(self::$file);
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            // Route plain PHP error_log() calls (and uncaught warnings) to the same file.
            @ini_set('error_log', self::$file);
        }
    }

    public static function enabled(): bool
    {
        return self::$initialized ? self::$enabled : false;
    }

    public static function file(): string
    {
        return self::$file;
    }

    public static function info(string $message): void
    {
        self::write('INFO', $message);
    }

    public static function error(string $message): void
    {
        self::write('ERROR', $message);
    }

    public static function debug(string $message): void
    {
        self::write('DEBUG', $message);
    }

    /**
     * Log one HTTP request unless a configured filter matches all of its
     * non-empty conditions (CIDR + path + method).
     */
    public static function access(Request $request, string $method, string $path, int $status, float $startedAt): void
    {
        if (!self::$initialized || !self::$enabled) {
            return;
        }
        $ip = $request->clientIp();
        if (self::isFiltered($method, $path, $ip)) {
            return;
        }
        $ms = max(0.0, (microtime(true) - $startedAt) * 1000.0);
        $ua = trim((string) preg_replace('/[\r\n]+/', ' ', $request->header('user-agent')));
        if (strlen($ua) > 200) {
            $ua = substr($ua, 0, 200);
        }
        $line = sprintf('%s %s %d %.1fms client=%s', $method, $path, $status, $ms, $ip);
        if ($ua !== '') {
            $line .= ' ua="' . $ua . '"';
        }
        self::write('INFO', $line);
    }

    public static function isFiltered(string $method, string $path, string $ip): bool
    {
        if (!self::$filterEnabled) {
            return false;
        }
        foreach (self::$filters as $f) {
            $cidr = trim((string) ($f['cidr'] ?? ''));
            $fp = trim((string) ($f['path'] ?? ''));
            $fm = trim((string) ($f['method'] ?? ''));
            if ($cidr === '' && $fp === '' && $fm === '') {
                continue;
            }
            if ($cidr !== '' && !self::ipInCidr($ip, $cidr)) {
                continue;
            }
            if ($fp !== '') {
                if ($fp[0] === '/') {
                    if (!str_starts_with($path, $fp)) {
                        continue;
                    }
                } elseif (!str_contains($path, '/' . $fp)) {
                    continue;
                }
            }
            if ($fm !== '' && $fm !== $method) {
                continue;
            }
            return true;
        }
        return false;
    }

    public static function ipInCidr(string $ip, string $cidr): bool
    {
        $slash = strpos($cidr, '/');
        if ($slash === false) {
            return false;
        }
        $subnet = substr($cidr, 0, $slash);
        $bitsRaw = substr($cidr, $slash + 1);
        if ($bitsRaw === '' || !ctype_digit($bitsRaw)) {
            return false;
        }
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($subnet);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $maxBits = strlen($ipBin) * 8;
        $bits = (int) $bitsRaw;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        $remaining = $bits % 8;
        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($netBin, 0, $fullBytes)) {
            return false;
        }
        if ($remaining > 0) {
            $mask = (0xFF << (8 - $remaining)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($netBin[$fullBytes]) & $mask)) {
                return false;
            }
        }
        return true;
    }

    private static function write(string $level, string $message): void
    {
        $prefix = '[' . date('Y-m-d H:i:s') . '] [' . $level . '] ';
        if (!self::$initialized) {
            \error_log('[openlist-php] ' . $message);
            return;
        }
        if (!self::$enabled) {
            // Match Go: disabled file logging still keeps logrus' default stderr output.
            if ($level === 'ERROR') {
                \error_log('[openlist-php] ' . $message);
            }
            return;
        }
        self::rotateIfNeeded();
        $line = $prefix . str_replace(["\r\n", "\r"], "\n", $message) . "\n";
        if (@file_put_contents(self::$file, $line, FILE_APPEND | LOCK_EX) === false) {
            \error_log('[openlist-php] ' . $message);
        }
    }

    private static function rotateIfNeeded(): void
    {
        if (self::$maxSize <= 0 || !is_file(self::$file)) {
            return;
        }
        clearstatcache(true, self::$file);
        $size = @filesize(self::$file);
        if ($size === false || $size < self::$maxSize * 1024 * 1024) {
            return;
        }
        $dir = dirname(self::$file);
        $base = basename(self::$file);
        $stamp = date('Y-m-d\TH-i-s');
        $suffix = '.' . $stamp . '-' . bin2hex(random_bytes(3));
        $backup = $dir . DIRECTORY_SEPARATOR . $base . $suffix . (self::$compress ? '.gz' : '');
        $ok = false;
        if (self::$compress) {
            $data = @file_get_contents(self::$file);
            if (is_string($data) && function_exists('gzencode')) {
                $gz = @gzencode($data, 6);
                if (is_string($gz) && @file_put_contents($backup, $gz, LOCK_EX) !== false) {
                    @unlink(self::$file);
                    $ok = true;
                }
            }
        } else {
            $ok = @rename(self::$file, $backup);
            if (!$ok && @copy(self::$file, $backup)) {
                @unlink(self::$file);
                $ok = true;
            }
        }
        if (!$ok) {
            return;
        }
        self::pruneBackups($dir, $base);
    }

    private static function pruneBackups(string $dir, string $base): void
    {
        $prefix = $base . '.';
        $files = [];
        foreach (scandir($dir) ?: [] as $entry) {
            if (!str_starts_with($entry, $prefix)) {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (!is_file($path)) {
                continue;
            }
            $files[] = ['path' => $path, 'time' => (int) @filemtime($path)];
        }
        usort($files, static fn (array $a, array $b): int => $a['time'] <=> $b['time']);
        $now = time();
        if (self::$maxAge > 0) {
            $cutoff = $now - self::$maxAge * 86400;
            $files = array_values(array_filter($files, static function (array $f) use ($cutoff): bool {
                if ($f['time'] < $cutoff) {
                    @unlink($f['path']);
                    return false;
                }
                return true;
            }));
        }
        if (self::$maxBackups > 0) {
            $excess = count($files) - self::$maxBackups;
            for ($i = 0; $i < $excess; $i++) {
                @unlink($files[$i]['path']);
            }
        }
    }

    private static function toBool(mixed $v, bool $default): bool
    {
        if ($v === null || $v === '') {
            return $default;
        }
        if (is_bool($v)) {
            return $v;
        }
        return in_array(strtolower((string) $v), ['1', 't', 'true', 'yes', 'y', 'on'], true);
    }
}
