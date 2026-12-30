<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Support\Util;

/**
 * Lightweight background task queue for the PHP port (port of the parts of
 * OpenList's tache task system used by copy/move/upload).
 *
 * Tasks live in the additive table "{prefix}php_tasks" and are executed by a
 * detached CLI worker (bin/worker.php) spawned on demand. The HTTP API mirrors
 * OpenList's /api/task/{type}/* endpoints.
 */
final class TaskService
{
    public const STATES_UNDONE = ['pending', 'running', 'canceling', 'errored', 'failing', 'waiting_retry', 'before_retry'];
    public const STATES_DONE = ['canceled', 'failed', 'succeeded'];
    public const STATES_RETRYABLE = ['failed', 'canceled'];

    /** Task groups exposed by the upstream /api/task routes. */
    public const TYPES = [
        'upload', 'copy', 'move', 'offline_download', 'offline_download_transfer',
        'decompress', 'decompress_upload', 'seed_generate', 'seed_save',
    ];

    /** Task types actually executed by the PHP worker. */
    public const RUNNABLE_TYPES = ['upload', 'copy', 'move', 'decompress', 'offline_download', 'seed_generate', 'seed_save'];

    private App $app;
    /** @var array<int,array<string,mixed>|null> */
    private array $creatorCache = [];

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    /**
     * Create a task, spawn the worker and return the stored row.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function create(string $type, string $name, int $creatorId, array $payload, int $totalBytes = 0): array
    {
        $id = Util::randomString(16);
        $row = [
            'id' => $id,
            'type' => $type,
            'name' => $name,
            'creator_id' => $creatorId,
            'state' => 'pending',
            'status' => '',
            'progress' => 0.0,
            'total_bytes' => $totalBytes,
            'error' => '',
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => time(),
            'start_time' => null,
            'end_time' => null,
        ];
        $this->app->store->createTask($row);
        $this->ensureWorker();
        return $this->app->store->taskById($id) ?? $row;
    }

    public function find(string $id): ?array
    {
        return $this->app->store->taskById($id);
    }

    /** Port of handles.TaskInfo. */
    public function toInfo(array $task): array
    {
        $creatorId = (int) ($task['creator_id'] ?? 0);
        if (!array_key_exists($creatorId, $this->creatorCache)) {
            $this->creatorCache[$creatorId] = $creatorId > 0 ? $this->app->store->userById($creatorId) : null;
        }
        $creator = $this->creatorCache[$creatorId];
        $start = $task['start_time'] ?? null;
        $end = $task['end_time'] ?? null;
        return [
            'id' => (string) $task['id'],
            'name' => (string) $task['name'],
            'creator' => $creator['username'] ?? '',
            'creator_role' => $creator !== null ? (int) $creator['role'] : -1,
            'state' => (string) $task['state'],
            'status' => (string) $task['status'],
            'progress' => (float) $task['progress'],
            'start_time' => $start !== null && (int) $start > 0 ? Util::rfc3339((int) $start) : null,
            'end_time' => $end !== null && (int) $end > 0 ? Util::rfc3339((int) $end) : null,
            'total_bytes' => (int) $task['total_bytes'],
            'error' => (string) $task['error'],
        ];
    }

    public function cancel(string $id): void
    {
        $task = $this->app->store->taskById($id);
        if ($task === null) {
            return;
        }
        if ($task['state'] === 'pending') {
            $this->app->store->updateTask($id, ['state' => 'canceled', 'end_time' => time()]);
        } elseif ($task['state'] === 'running') {
            $this->app->store->updateTask($id, ['state' => 'canceling']);
        }
    }

    public function delete(string $id): void
    {
        $task = $this->app->store->taskById($id);
        if ($task === null) {
            return;
        }
        if ($task['type'] === 'upload' && $task['state'] !== 'succeeded') {
            $payload = json_decode($task['payload'], true);
            if (is_array($payload) && isset($payload['tmp_file']) && is_file((string) $payload['tmp_file'])) {
                @unlink((string) $payload['tmp_file']);
            }
        }
        $this->app->store->deleteTask($id);
    }

    public function retry(string $id): bool
    {
        $task = $this->app->store->taskById($id);
        if ($task === null || !in_array($task['state'], self::STATES_RETRYABLE, true)) {
            return false;
        }
        $this->app->store->updateTask($id, [
            'state' => 'pending', 'status' => '', 'progress' => 0.0, 'error' => '',
            'start_time' => null, 'end_time' => null,
        ]);
        $this->ensureWorker();
        return true;
    }

    /** @param array<int,string> $states */
    public function removeByStates(string $type, ?int $creatorId, array $states): int
    {
        // Clean up temp files of deleted pending upload tasks first.
        foreach ($this->app->store->tasksByType($type, $creatorId, $states) as $task) {
            if ($task['type'] === 'upload' && $task['state'] !== 'succeeded') {
                $payload = json_decode($task['payload'], true);
                if (is_array($payload) && isset($payload['tmp_file']) && is_file((string) $payload['tmp_file'])) {
                    @unlink((string) $payload['tmp_file']);
                }
            }
        }
        return $this->app->store->deleteTasksByCondition($type, $creatorId, $states);
    }

    // ------------------------------------------------------------------
    // Worker management
    // ------------------------------------------------------------------

    /**
     * Spawn the detached CLI worker (CLI-only, no HTTP dependency).
     * Returns false when the environment disables the required spawn function;
     * tasks remain queued and can be processed by running bin/worker.php via cron.
     */
    public function ensureWorker(): bool
    {
        $worker = $this->app->config->projectRoot . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'worker.php';
        if (!is_file($worker)) {
            return false;
        }
        $cmd = escapeshellarg(PHP_BINARY);
        $ini = function_exists('php_ini_loaded_file') ? php_ini_loaded_file() : false;
        if (is_string($ini) && $ini !== '') {
            $cmd .= ' -c ' . escapeshellarg($ini);
        }
        $cmd .= ' ' . escapeshellarg($worker) . ' --data=' . escapeshellarg($this->app->config->dataDir);
        if (PHP_OS_FAMILY === 'Windows') {
            if (!function_exists('popen')) {
                error_log('[openlist-php] cannot spawn task worker: popen() is disabled; run bin/worker.php manually or via cron');
                return false;
            }
            $fp = @popen('start "" /B ' . $cmd . ' > NUL 2>&1', 'r');
            if (!is_resource($fp)) {
                error_log('[openlist-php] failed to spawn task worker via popen(); run bin/worker.php manually or via cron');
                return false;
            }
            @pclose($fp);
            return true;
        }
        if (!function_exists('exec')) {
            error_log('[openlist-php] cannot spawn task worker: exec() is disabled; run bin/worker.php manually or via cron');
            return false;
        }
        @exec($cmd . ' > /dev/null 2>&1 &');
        return true;
    }

    /**
     * Worker main loop. Serialised across processes with an exclusive lock on
     * data/worker.lock; polls briefly for new tasks before exiting.
     */
    public function runWorkerLoop(): void
    {
        @set_time_limit(0);
        $lockFile = $this->app->config->dataDir . DIRECTORY_SEPARATOR . 'worker.lock';
        $fp = @fopen($lockFile, 'c');
        if ($fp === false) {
            return;
        }
        $locked = false;
        for ($i = 0; $i < 14; $i++) {
            if (@flock($fp, LOCK_EX | LOCK_NB)) {
                $locked = true;
                break;
            }
            usleep(250000);
        }
        if (!$locked) {
            fclose($fp);
            return;
        }
        try {
            $idle = 0;
            $processed = 0;
            while ($idle < 6 && $processed < 200) {
                $task = $this->app->store->claimNextPendingTask();
                if ($task === null) {
                    $idle++;
                    usleep(150000);
                    continue;
                }
                $idle = 0;
                $processed++;
                $this->runTask($task);
            }
        } finally {
            @flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /** @param array<string,mixed> $task */
    private function runTask(array $task): void
    {
        $id = (string) $task['id'];
        $type = (string) $task['type'];
        $store = $this->app->store;
        $payload = json_decode((string) $task['payload'], true);
        if (!is_array($payload)) {
            $payload = [];
        }
        $statusText = match ($type) {
            'copy' => 'copying',
            'move' => 'moving',
            'decompress' => 'decompressing',
            'offline_download' => 'downloading',
            'seed_generate' => 'generating seed',
            'seed_save' => 'saving seed',
            default => 'uploading',
        };
        $store->updateTask($id, ['status' => $statusText, 'state' => 'running', 'error' => '']);
        try {
            $fresh = $store->taskById($id);
            if ($fresh === null) {
                return;
            }
            if (in_array($fresh['state'], ['canceling', 'canceled'], true)) {
                $store->updateTask($id, ['state' => 'canceled', 'status' => '', 'end_time' => time()]);
                return;
            }
            switch ($type) {
                case 'copy':
                    $this->app->fs->rawCopyTo((string) $payload['src'], (string) $payload['dst_dir'], (string) ($payload['name'] ?? ''));
                    break;
                case 'move':
                    $this->app->fs->rawMoveTo((string) $payload['src'], (string) $payload['dst_dir'], (string) ($payload['name'] ?? ''));
                    break;
                case 'upload':
                    try {
                        $this->app->fs->rawPut((string) $payload['dir'], (string) $payload['name'], (string) $payload['tmp_file'], (int) ($payload['mtime'] ?? time()));
                    } finally {
                        if (isset($payload['tmp_file']) && is_file((string) $payload['tmp_file'])) {
                            @unlink((string) $payload['tmp_file']);
                        }
                    }
                    break;
                case 'decompress':
                    (new ArchiveService($this->app))->decompress(
                        (string) $payload['src'],
                        (string) $payload['dst_dir'],
                        (string) ($payload['inner_path'] ?? '/'),
                        !empty($payload['put_into_new_dir']),
                        !empty($payload['overwrite']),
                        (string) ($payload['archive_pass'] ?? '')
                    );
                    break;
                case 'offline_download':
                    (new OfflineDownloadService($this->app))->download($this->app, $payload, static function (float $pct, int $received) use ($store, $id): void {
                        $store->updateTask($id, ['progress' => max(0.0, min(100.0, $pct)), 'total_bytes' => $received, 'status' => 'downloading']);
                    });
                    break;
                case 'seed_generate':
                    $creatorId = (int) ($payload['user_id'] ?? $task['creator_id'] ?? 0);
                    $user = $this->app->store->userById($creatorId);
                    if ($user === null) {
                        throw new \RuntimeException('seed creator not found');
                    }
                    $req = is_array($payload['request'] ?? null) ? $payload['request'] : $payload;
                    unset($req['user_id'], $req['creator_id'], $req['async']);
                    (new TorrentService($this->app))->generateSeed($req, $user);
                    break;
                case 'seed_save':
                    $creatorId = (int) ($payload['user_id'] ?? $task['creator_id'] ?? 0);
                    $user = $this->app->store->userById($creatorId);
                    if ($user === null) {
                        throw new \RuntimeException('seed creator not found');
                    }
                    $req = is_array($payload['request'] ?? null) ? $payload['request'] : $payload;
                    unset($req['user_id'], $req['creator_id']);
                    $rapidOnly = !empty($payload['rapid_only']);
                    $res = (new TorrentService($this->app))->quickSave($req, $user, $rapidOnly);
                    if (($res['status'] ?? 500) !== 200) {
                        throw new \RuntimeException((string) ($res['error'] ?? 'failed to save seed files'));
                    }
                    break;
                default:
                    throw new \RuntimeException('task type not supported by the PHP port: ' . $type);
            }
            $fresh = $store->taskById($id);
            if ($fresh === null) {
                return;
            }
            if (in_array($fresh['state'], ['canceling', 'canceled'], true)) {
                $store->updateTask($id, ['state' => 'canceled', 'status' => '', 'end_time' => time()]);
            } else {
                $store->updateTask($id, ['state' => 'succeeded', 'status' => '', 'progress' => 100.0, 'end_time' => time(), 'error' => '']);
            }
        } catch (\Throwable $e) {
            $fresh = $store->taskById($id);
            if ($fresh === null) {
                return;
            }
            if (in_array($fresh['state'], ['canceling', 'canceled'], true)) {
                $store->updateTask($id, ['state' => 'canceled', 'status' => '', 'end_time' => time(), 'error' => $e->getMessage()]);
            } else {
                $store->updateTask($id, ['state' => 'failed', 'status' => '', 'error' => $e->getMessage(), 'end_time' => time()]);
            }
        }
    }
}
