<?php

declare(strict_types=1);

namespace OpenList\Support;

use OpenList\App;
use OpenList\Driver\DriverRegistry;

/**
 * Portable background/manual token refresh facility.
 *
 * Analogous to OpenList-Worker /api/task/refresh and Go's driver
 * refresh-on-init: iterates all enabled storages, instantiates each driver and
 * runs init() (cloud drivers refresh/rotate tokens and persist credentials via
 * persistAddition()), optionally runs a driver's public checkCookieValid(),
 * updates the storage status in the database and writes a best-effort last-run
 * summary to <data>/cache/token_refresh_last.json.
 */
final class TokenRefreshService
{
    private App $app;
    /** @var callable|null fn(string $driver, \OpenList\Fs\Fs $fs): object */
    private $driverFactory;

    public function __construct(App $app, ?callable $driverFactory = null)
    {
        $this->app = $app;
        $this->driverFactory = $driverFactory;
    }

    /**
     * Refresh enabled (non-disabled) storages. When $storageId > 0 only that
     * enabled storage is processed.
     *
     * @return array{
     *   refreshed:int,
     *   failed:int,
     *   total:int,
     *   results:array<int,array<string,mixed>>,
     *   timestamp:string
     * }
     */
    public function run(?int $storageId = null): array
    {
        $storages = $this->app->store->enabledStorages();
        if ($storageId !== null && $storageId > 0) {
            $storages = array_values(array_filter(
                $storages,
                static fn (array $s): bool => (int) ($s['id'] ?? 0) === $storageId
            ));
        }

        $refreshed = 0;
        $failed = 0;
        $results = [];

        foreach ($storages as $storage) {
            $result = $this->refreshOne($storage);
            $id = (int) ($storage['id'] ?? 0);
            $status = (string) ($result['status'] ?? 'failed');
            if ($status === 'ok') {
                if ($id > 0) {
                    $this->app->store->setStorageStatus($id, 'work');
                }
                $refreshed++;
            } elseif ($status === 'cookie_expired') {
                if ($id > 0) {
                    $this->app->store->setStorageStatus($id, 'cookie_expired');
                }
                $failed++;
            } else {
                $error = (string) ($result['error'] ?? 'refresh failed');
                if ($error === '') {
                    $error = 'refresh failed';
                }
                if ($id > 0) {
                    $this->app->store->setStorageStatus($id, $error);
                }
                $failed++;
            }
            $results[] = $result;
        }

        $summary = [
            'refreshed' => $refreshed,
            'failed' => $failed,
            'total' => count($storages),
            'results' => $results,
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        ];

        // Best effort; diagnostics must never break the refresh run.
        $this->persistSummary($summary);

        return $summary;
    }

    /**
     * Refresh a single storage row and return its sanitized result entry.
     *
     * @param array<string,mixed> $storage
     * @return array<string,mixed>
     */
    private function refreshOne(array $storage): array
    {
        $base = [
            'id' => (int) ($storage['id'] ?? 0),
            'mount_path' => (string) ($storage['mount_path'] ?? ''),
            'driver' => (string) ($storage['driver'] ?? ''),
        ];

        try {
            $driver = $this->createDriver((string) ($storage['driver'] ?? ''));
            if (!method_exists($driver, 'init')) {
                throw new \RuntimeException('driver init unavailable');
            }
            // Same convention as AdminController::testStorage().
            $storage['modified_ts'] = Util::parseTime($storage['modified'] ?? '');
            $driver->init($storage);

            // lanzou / ctfile / 400gb style drivers may expose a public
            // credential check; only ever invoke public methods.
            if ($this->hasPublicMethod($driver, 'checkCookieValid')) {
                $check = $driver->checkCookieValid();
                if (is_array($check)) {
                    $valid = (bool) ($check['valid'] ?? false);
                    $error = (string) ($check['error'] ?? 'Cookie expired');
                } else {
                    $valid = (bool) $check;
                    $error = 'Cookie expired';
                }
                if (!$valid) {
                    if ($error === '') {
                        $error = 'Cookie expired';
                    }
                    return $base + [
                        'status' => 'cookie_expired',
                        'error' => self::sanitizeErrorMessage($error, $storage),
                    ];
                }
            }

            return $base + ['status' => 'ok'];
        } catch (\Throwable $e) {
            $message = trim($e->getMessage());
            if ($message === '') {
                $message = 'refresh failed: ' . get_class($e);
            }
            return $base + [
                'status' => 'failed',
                'error' => self::sanitizeErrorMessage($message, $storage),
            ];
        }
    }

    private function createDriver(string $name): object
    {
        if ($this->driverFactory !== null) {
            $driver = ($this->driverFactory)($name, $this->app->fs);
            if (!is_object($driver)) {
                throw new \RuntimeException('driver factory returned invalid driver');
            }
            return $driver;
        }
        return DriverRegistry::create($name, $this->app->fs);
    }

    private function hasPublicMethod(object $driver, string $method): bool
    {
        if (!method_exists($driver, $method)) {
            return false;
        }
        try {
            $ref = new \ReflectionMethod($driver, $method);
            return $ref->isPublic() && !$ref->isAbstract();
        } catch (\ReflectionException) {
            return false;
        }
    }

    /**
     * Redact credential/token-like values from an error message before it is
     * stored in the storage status or returned in a summary.
     *
     * @param array<string,mixed> $storage
     */
    public static function sanitizeErrorMessage(string $message, array $storage = []): string
    {
        $secrets = [];
        $addition = $storage['addition'] ?? null;
        if (is_string($addition)) {
            $decoded = json_decode($addition, true);
            if (is_array($decoded)) {
                $addition = $decoded;
            }
        }
        if (is_array($addition)) {
            self::collectSensitiveValues($addition, $secrets);
        }

        $secrets = array_values(array_unique(array_filter(
            $secrets,
            static fn (mixed $v): bool => is_string($v) && strlen($v) >= 4
        )));
        usort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($secrets as $secret) {
            $message = str_replace($secret, '***', $message);
            $raw = rawurlencode($secret);
            if ($raw !== '' && $raw !== $secret) {
                $message = str_replace($raw, '***', $message);
            }
            $url = urlencode($secret);
            if ($url !== '' && $url !== $secret && $url !== $raw) {
                $message = str_replace($url, '***', $message);
            }
        }

        $message = preg_replace('/\b(Bearer\s+)[A-Za-z0-9._~+\/=-]+/i', '$1***', $message) ?? $message;
        $message = preg_replace('/\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*\b/', '***', $message) ?? $message;
        $message = preg_replace(
            '/((?:access[_-]?token|refresh[_-]?token|token|secret|password|passwd|pwd|cookie|session|authorization|api[_-]?key|client[_-]?secret)\s*[=:]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s&,;]+)/i',
            '$1***',
            $message
        ) ?? $message;
        $message = preg_replace('/\s+/', ' ', trim($message)) ?? $message;
        if ($message === '') {
            $message = 'refresh failed';
        }
        if (function_exists('mb_substr')) {
            if (mb_strlen($message, 'UTF-8') > 500) {
                $message = mb_substr($message, 0, 500, 'UTF-8') . '...';
            }
        } elseif (strlen($message) > 500) {
            $message = substr($message, 0, 500) . '...';
        }
        return $message;
    }

    /**
     * @param array<int,string> $out
     */
    private static function collectSensitiveValues(mixed $value, array &$out): void
    {
        if (is_string($value)) {
            $trim = trim($value);
            if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
                $decoded = json_decode($trim, true);
                if (is_array($decoded)) {
                    self::collectSensitiveValues($decoded, $out);
                }
            }
            return;
        }
        if (!is_array($value)) {
            return;
        }
        foreach ($value as $key => $item) {
            $keyStr = (string) $key;
            $sensitive = (bool) preg_match(
                '/(token|secret|passw|passwd|pwd|cookie|session|authoriz|credential|api[_-]?key|access[_-]?key|private[_-]?key|sign|(^|[_-])code($|[_-]))/i',
                $keyStr
            );
            if ($sensitive && is_string($item) && strlen(trim($item)) >= 4) {
                $out[] = $item;
                $out[] = trim($item);
            }
            if (is_array($item)) {
                self::collectSensitiveValues($item, $out);
            } elseif (is_string($item) && strlen($item) > 1 && ($item[0] === '{' || $item[0] === '[')) {
                self::collectSensitiveValues($item, $out);
            }
        }
    }

    public function lastResultPath(): string
    {
        return rtrim($this->app->config->dataDir, "/\\")
            . DIRECTORY_SEPARATOR . 'cache'
            . DIRECTORY_SEPARATOR . 'token_refresh_last.json';
    }

    /**
     * Atomically persist the last run summary (best effort).
     *
     * @param array<string,mixed> $summary
     */
    public function persistSummary(array $summary): bool
    {
        try {
            $path = $this->lastResultPath();
            $dir = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
                return false;
            }
            $json = json_encode(
                $summary,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
            );
            if (!is_string($json)) {
                return false;
            }
            $json .= "\n";
            $tmp = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
                @unlink($tmp);
                return false;
            }
            if (!@rename($tmp, $path)) {
                @unlink($path);
                if (!@rename($tmp, $path)) {
                    @unlink($tmp);
                    return false;
                }
            }
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Read the last persisted summary for diagnostics, if any. */
    public function lastResult(): ?array
    {
        $path = $this->lastResultPath();
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}
