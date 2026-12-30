<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * Persistent audit log store (OpenList-Worker internal/model/audit.ts).
 *
 * Worker keeps the latest 1000 entries in memory and up to 10000 in KV. In PHP
 * the same log shape is appended as NDJSON to <data>/audit_logs.ndjson, with
 * query/stats/cleanup semantics matching the Worker admin API.
 */
final class AuditLogStore
{
    private string $file;
    private const MAX_LOGS = 10000;

    public function __construct(Config $config)
    {
        $this->file = $config->dataDir . DIRECTORY_SEPARATOR . 'audit_logs.ndjson';
    }

    public function file(): string
    {
        return $this->file;
    }

    /** @param array<string,mixed> $entry */
    public function record(array $entry): void
    {
        $log = [
            'id' => self::genId(),
            'timestamp' => (string) ($entry['timestamp'] ?? self::nowIso()),
            'user_id' => $entry['user_id'] ?? null,
            'username' => (string) ($entry['username'] ?? 'anonymous'),
            'ip' => (string) ($entry['ip'] ?? 'unknown'),
            'action' => (string) ($entry['action'] ?? ''),
            'resource' => (string) ($entry['resource'] ?? ''),
            'method' => strtoupper((string) ($entry['method'] ?? '')),
            'status' => ((string) ($entry['status'] ?? 'success')) === 'failure' ? 'failure' : 'success',
            'status_code' => (int) ($entry['status_code'] ?? 200),
            'details' => (string) ($entry['details'] ?? ''),
            'user_agent' => (string) ($entry['user_agent'] ?? ''),
            'duration_ms' => (int) ($entry['duration_ms'] ?? 0),
        ];
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $line = json_encode($log, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($line === false) {
            return;
        }
        @file_put_contents($this->file, $line . "\n", FILE_APPEND | LOCK_EX);
        clearstatcache(true, $this->file);
        $size = @filesize($this->file);
        if ($size !== false && $size > 4 * 1024 * 1024) {
            $this->compact();
        }
    }

    /**
     * Worker query filters: username/action/method/status/start_date/end_date/limit.
     * Returns newest-first slice (last N of chronological matches).
     *
     * @param array<string,mixed> $filters
     * @return array<int,array<string,mixed>>
     */
    public function query(array $filters = []): array
    {
        $logs = $this->readAll();
        $username = (string) ($filters['username'] ?? '');
        $action = (string) ($filters['action'] ?? '');
        $method = strtoupper((string) ($filters['method'] ?? ''));
        $status = (string) ($filters['status'] ?? '');
        $start = (string) ($filters['start_date'] ?? '');
        $end = (string) ($filters['end_date'] ?? '');
        $limit = (int) ($filters['limit'] ?? 100);
        if ($limit <= 0) {
            $limit = 100;
        }
        if ($limit > 1000) {
            $limit = 1000;
        }
        $out = [];
        foreach ($logs as $log) {
            if ($username !== '' && (string) ($log['username'] ?? '') !== $username) {
                continue;
            }
            if ($action !== '' && !str_contains((string) ($log['action'] ?? ''), $action)) {
                continue;
            }
            if ($method !== '' && strtoupper((string) ($log['method'] ?? '')) !== $method) {
                continue;
            }
            if ($status !== '' && (string) ($log['status'] ?? '') !== $status) {
                continue;
            }
            $ts = (string) ($log['timestamp'] ?? '');
            if ($start !== '' && $ts < $start) {
                continue;
            }
            if ($end !== '' && $ts > $end) {
                continue;
            }
            $out[] = $log;
        }
        $out = array_slice($out, -$limit);
        return array_reverse($out);
    }

    /**
     * @return array{total:int,success:int,failure:int,uniqueUsers:int,recentActions:array<int,array{action:string,count:int}>}
     */
    public function stats(): array
    {
        $logs = $this->readAll();
        $total = count($logs);
        $success = 0;
        $failure = 0;
        $users = [];
        $actions = [];
        foreach ($logs as $log) {
            if (($log['status'] ?? '') === 'failure') {
                $failure++;
            } else {
                $success++;
            }
            $users[(string) ($log['username'] ?? '')] = true;
            $action = (string) ($log['action'] ?? '');
            $actions[$action] = ($actions[$action] ?? 0) + 1;
        }
        $recent = [];
        foreach ($actions as $action => $count) {
            $recent[] = ['action' => (string) $action, 'count' => (int) $count];
        }
        usort($recent, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        return [
            'total' => $total,
            'success' => $success,
            'failure' => $failure,
            'uniqueUsers' => count($users),
            'recentActions' => array_slice($recent, 0, 10),
        ];
    }

    /** Remove entries older than $retentionDays; returns number removed. */
    public function cleanup(int $retentionDays = 30): int
    {
        $cutoff = gmdate('Y-m-d\TH:i:s.000\Z', time() - $retentionDays * 86400);
        $logs = $this->readAll();
        $kept = [];
        $removed = 0;
        foreach ($logs as $log) {
            if ((string) ($log['timestamp'] ?? '') >= $cutoff) {
                $kept[] = $log;
            } else {
                $removed++;
            }
        }
        $this->writeAll($kept);
        return $removed;
    }

    /** @return array<int,array<string,mixed>> */
    private function readAll(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $raw = @file_get_contents($this->file);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $out = [];
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $d = json_decode($line, true);
            if (is_array($d)) {
                $out[] = $d;
            }
        }
        return $out;
    }

    /** @param array<int,array<string,mixed>> $logs */
    private function writeAll(array $logs): void
    {
        $buf = '';
        foreach ($logs as $log) {
            $line = json_encode($log, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($line !== false) {
                $buf .= $line . "\n";
            }
        }
        $tmp = $this->file . '.tmp' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $buf, LOCK_EX) !== false) {
            @rename($tmp, $this->file);
            if (is_file($tmp)) {
                @unlink($tmp);
                @file_put_contents($this->file, $buf, LOCK_EX);
            }
        } else {
            @file_put_contents($this->file, $buf, LOCK_EX);
        }
    }

    private function compact(): void
    {
        $logs = $this->readAll();
        if (count($logs) > self::MAX_LOGS) {
            $logs = array_slice($logs, -self::MAX_LOGS);
        }
        $this->writeAll($logs);
    }

    private static function nowIso(): string
    {
        $ms = (int) floor((microtime(true) - floor(microtime(true))) * 1000);
        return gmdate('Y-m-d\TH:i:s') . sprintf('.%03dZ', $ms);
    }

    private static function genId(): string
    {
        return base_convert((string) time(), 10, 36) . '-' . bin2hex(random_bytes(4));
    }
}
