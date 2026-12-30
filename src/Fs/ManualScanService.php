<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\App;
use OpenList\Support\Path;

/**
 * Background manual recursive scan (port of internal/op/recursive_list.go).
 *
 * State/progress is persisted in <data>/manual_scan.json so HTTP requests can
 * poll and cancel; the actual walk runs in the detached bin/manual_scan.php
 * worker process (PHP has no goroutines).
 */
final class ManualScanService
{
    private App $app;
    private string $dataDir;
    private string $stateFile;
    private string $lockFile;
    private string $cancelFile;

    public function __construct(App $app)
    {
        $this->app = $app;
        $this->dataDir = $app->config->dataDir;
        $this->stateFile = $this->dataDir . DIRECTORY_SEPARATOR . 'manual_scan.json';
        $this->lockFile = $this->dataDir . DIRECTORY_SEPARATOR . 'manual_scan.lock';
        $this->cancelFile = $this->dataDir . DIRECTORY_SEPARATOR . 'manual_scan.cancel';
    }

    /** @return array<string,mixed> */
    private function defaults(): array
    {
        return [
            'running' => false, 'cancel' => false, 'obj_count' => 0, 'is_done' => true,
            'path' => '', 'limit' => 0.0, 'started_at' => 0, 'updated_at' => 0,
            'finished_at' => 0, 'error' => null,
        ];
    }

    /**
     * @template T
     * @param callable(array<string,mixed>&):T $fn
     * @return T
     */
    private function withLock(callable $fn): mixed
    {
        $lock = @fopen($this->lockFile, 'c+');
        if ($lock === false) {
            $s = $this->defaults();
            return $fn($s);
        }
        try {
            @flock($lock, LOCK_EX);
            $s = $this->defaults();
            if (is_file($this->stateFile)) {
                $d = json_decode((string) @file_get_contents($this->stateFile), true);
                if (is_array($d)) {
                    $s = array_merge($s, $d);
                }
            }
            $res = $fn($s);
            $tmp = $this->stateFile . '.tmp';
            @file_put_contents($tmp, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
            @rename($tmp, $this->stateFile);
            return $res;
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{obj_count:int,is_done:bool} */
    public function progress(): array
    {
        return $this->withLock(static function (array &$s): array {
            return ['obj_count' => max(0, (int) ($s['obj_count'] ?? 0)), 'is_done' => empty($s['running'])];
        });
    }

    public function start(string $path, float $limit): void
    {
        $path = Path::fixAndClean($path === '' ? '/' : $path);
        $busy = $this->withLock(static function (array &$s): bool {
            if (empty($s['running'])) {
                return false;
            }
            $updated = (int) ($s['updated_at'] ?? 0);
            // Recover state left behind by a crashed worker.
            return $updated <= 0 || (time() - $updated) < 120;
        });
        if ($busy) {
            throw new \RuntimeException('manual scan is running, please try later');
        }
        @unlink($this->cancelFile);
        $this->withLock(static function (array &$s) use ($path, $limit): void {
            $s = [
                'running' => true, 'cancel' => false, 'obj_count' => 0, 'is_done' => false,
                'path' => $path, 'limit' => $limit, 'started_at' => time(), 'updated_at' => time(),
                'finished_at' => 0, 'error' => null,
            ];
        });
        try {
            $this->spawnWorker($path, $limit);
        } catch (\Throwable $e) {
            $this->withLock(static function (array &$s) use ($e): void {
                $s['running'] = false;
                $s['is_done'] = true;
                $s['cancel'] = true;
                $s['finished_at'] = time();
                $s['updated_at'] = time();
                $s['error'] = $e->getMessage();
            });
            throw $e;
        }
    }

    public function stop(): bool
    {
        $stopped = $this->withLock(static function (array &$s): bool {
            if (empty($s['running'])) {
                return false;
            }
            $s['running'] = false;
            $s['is_done'] = true;
            $s['cancel'] = true;
            $s['finished_at'] = time();
            $s['updated_at'] = time();
            return true;
        });
        if ($stopped) {
            @file_put_contents($this->cancelFile, (string) time());
        }
        return $stopped;
    }

    private function spawnWorker(string $path, float $limit): void
    {
        $worker = $this->app->config->projectRoot . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'manual_scan.php';
        if (!is_file($worker)) {
            throw new \RuntimeException('manual scan worker not found');
        }
        $cmd = escapeshellarg(PHP_BINARY);
        $ini = function_exists('php_ini_loaded_file') ? php_ini_loaded_file() : false;
        if (is_string($ini) && $ini !== '') {
            $cmd .= ' -c ' . escapeshellarg($ini);
        }
        $cmd .= ' ' . escapeshellarg($worker)
            . ' --data=' . escapeshellarg($this->dataDir)
            . ' --path=' . escapeshellarg($path)
            . ' --limit=' . escapeshellarg((string) $limit);
        if (PHP_OS_FAMILY === 'Windows') {
            if (!function_exists('popen')) {
                throw new \RuntimeException('manual scan worker cannot start: popen() is disabled');
            }
            $fp = @popen('start "" /B ' . $cmd . ' > NUL 2>&1', 'r');
            if (!is_resource($fp)) {
                throw new \RuntimeException('failed to start manual scan worker');
            }
            @pclose($fp);
            return;
        }
        if (!function_exists('exec')) {
            throw new \RuntimeException('manual scan worker cannot start: exec() is disabled');
        }
        @exec($cmd . ' > /dev/null 2>&1 &');
    }

    /** Worker main loop: recursively refresh-list $path and update progress. */
    public function runWorker(string $path, float $limit): void
    {
        @set_time_limit(0);
        $started = microtime(true);
        $count = 0;
        $lastWrite = 0.0;
        $lastCount = 0;
        $cancelled = false;

        $update = function (int $count, bool $force = false) use (&$lastWrite, &$lastCount, $started, $limit): bool {
            $now = microtime(true);
            if (!$force && ($now - $lastWrite) < 0.2 && ($count - $lastCount) < 50) {
                return true;
            }
            $lastWrite = $now;
            $lastCount = $count;
            return $this->withLock(static function (array &$s) use ($count): bool {
                if (!empty($s['cancel']) || empty($s['running'])) {
                    return false;
                }
                $s['obj_count'] = $count;
                $s['updated_at'] = time();
                return true;
            });
        };

        $walk = function (string $dir) use (&$walk, &$count, &$cancelled, $update, $limit, $started): void {
            if ($cancelled || is_file($this->cancelFile)) {
                $cancelled = true;
                return;
            }
            try {
                $objs = $this->app->fs->rawList($dir, false, true);
            } catch (\Throwable) {
                return;
            }
            foreach ($objs as $obj) {
                if ($cancelled || is_file($this->cancelFile)) {
                    $cancelled = true;
                    return;
                }
                $count++;
                if ($limit > 0) {
                    $target = $count / $limit;
                    $elapsed = microtime(true) - $started;
                    if ($target > $elapsed) {
                        $sleep = $target - $elapsed;
                        if ($sleep > 1.0) {
                            $sleep = 1.0;
                        }
                        usleep((int) ($sleep * 1000000));
                    }
                }
                if (!$update($count)) {
                    $cancelled = true;
                    return;
                }
                if ($obj->isDir) {
                    $walk(Path::join($dir, $obj->name));
                    if ($cancelled) {
                        return;
                    }
                }
            }
        };

        $walk($path);
        if ($cancelled) {
            return; // stop() already marked state is_done/cancelled
        }
        $update($count, true);
        $this->withLock(static function (array &$s) use ($count): void {
            if (!empty($s['cancel'])) {
                return;
            }
            $s['obj_count'] = $count;
            $s['running'] = false;
            $s['is_done'] = true;
            $s['finished_at'] = time();
            $s['updated_at'] = time();
        });
        @unlink($this->cancelFile);
    }
}
