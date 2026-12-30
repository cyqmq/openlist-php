<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * File-backed spool for Emby WebSocket session events.
 *
 * The HTTP API runs in short-lived PHP requests while the standalone Emby
 * WebSocket gateway lives in bin/emby_ws_server.php. Events are written to
 * <data>/emby_events.json under an exclusive file lock and claimed exactly
 * once by the gateway on its next poll. Malformed, unknown and stale events
 * are discarded without crashing either side.
 */
final class EmbyEventQueue
{
    public const FILE_NAME = 'emby_events.json';
    public const LOCK_NAME = 'emby_events.lock';
    public const DEFAULT_TTL = 60;
    public const DEFAULT_MAX_EVENTS = 256;

    /** @var array<int,string> Emby message types this port can emit */
    public const TYPES = [
        'Sessions',
        'PlaybackStart',
        'PlaybackProgress',
        'PlaybackStopped',
        'UserDataChanged',
    ];

    private string $file;
    private string $lockFile;
    private int $ttl;
    private int $maxEvents;

    public function __construct(
        string $dataDir,
        int $ttl = self::DEFAULT_TTL,
        int $maxEvents = self::DEFAULT_MAX_EVENTS
    ) {
        $dir = rtrim($dataDir, "/\\");
        if ($dir === '') {
            throw new \InvalidArgumentException('data directory must not be empty');
        }
        if ($ttl <= 0) {
            throw new \InvalidArgumentException('event TTL must be > 0');
        }
        if ($maxEvents < 1) {
            throw new \InvalidArgumentException('max events must be >= 1');
        }
        $this->file = $dir . DIRECTORY_SEPARATOR . self::FILE_NAME;
        $this->lockFile = $dir . DIRECTORY_SEPARATOR . self::LOCK_NAME;
        $this->ttl = $ttl;
        $this->maxEvents = $maxEvents;
    }

    public function file(): string
    {
        return $this->file;
    }

    public function exists(): bool
    {
        return is_file($this->file);
    }

    /**
     * Append an event to the spool.
     *
     * @param array<string,mixed> $message complete Emby WebSocket JSON message
     * @return int|null event id, or null when rejected
     */
    public function enqueue(string $type, int $userId, array $message, ?int $now = null): ?int
    {
        if (!in_array($type, self::TYPES, true)) {
            return null;
        }
        if (!isset($message['MessageType']) || !is_string($message['MessageType'])) {
            $message['MessageType'] = $type;
        }
        if ($message['MessageType'] !== $type) {
            return null;
        }
        $now ??= time();

        try {
            return $this->withLock(function () use ($type, $userId, $message, $now): ?int {
                [$events, $nextId] = $this->readState();
                $kept = [];
                foreach ($events as $ev) {
                    $norm = $this->normalizeEvent($ev);
                    if ($norm === null) {
                        continue;
                    }
                    if ($this->isExpired($norm, time())) {
                        continue;
                    }
                    $kept[] = $norm;
                }
                $limit = max(0, $this->maxEvents - 1);
                if (count($kept) > $limit) {
                    $kept = array_slice($kept, -$limit);
                }
                if ($nextId < 1) {
                    $nextId = 1;
                }
                $event = [
                    'id' => $nextId++,
                    'type' => $type,
                    'created_at' => $now,
                    'user_id' => $userId,
                    'message' => $message,
                ];
                $kept[] = $event;
                $this->writeState(['next_id' => $nextId, 'events' => $kept]);
                return $event['id'];
            });
        } catch (\Throwable) {
            // Event delivery must never break the main HTTP request.
            return null;
        }
    }

    /**
     * Claim all currently queued, non-expired events and clear the spool.
     * Each event is returned at most once; unknown/expired/malformed entries
     * are dropped safely.
     *
     * @return array<int,array<string,mixed>>
     */
    public function consume(?int $now = null): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $now ??= time();
        try {
            return $this->withLock(function () use ($now): array {
                if (!is_file($this->file)) {
                    return [];
                }
                $raw = @file_get_contents($this->file);
                if ($raw === false || $raw === '') {
                    return [];
                }
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    // Corrupted spool: reset it instead of retrying forever.
                    $this->writeState(['next_id' => 1, 'events' => []]);
                    return [];
                }
                $nextId = max(1, (int) ($decoded['next_id'] ?? 1));
                if (!array_key_exists('events', $decoded) || !is_array($decoded['events'])) {
                    $this->writeState(['next_id' => $nextId, 'events' => []]);
                    return [];
                }
                $events = $decoded['events'];
                if ($events === []) {
                    return [];
                }
                $valid = [];
                foreach ($events as $ev) {
                    $norm = $this->normalizeEvent($ev);
                    if ($norm === null) {
                        continue;
                    }
                    if ($this->isExpired($norm, $now)) {
                        continue;
                    }
                    $valid[] = $norm;
                }
                // Always clear the claimed batch so it is never delivered twice.
                $this->writeState(['next_id' => $nextId, 'events' => []]);
                return $valid;
            });
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array{0:array<int,mixed>,1:int} */
    private function readState(): array
    {
        $events = [];
        $nextId = 1;
        if (is_file($this->file)) {
            $raw = @file_get_contents($this->file);
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    if (isset($decoded['events']) && is_array($decoded['events'])) {
                        $events = $decoded['events'];
                    }
                    $nextId = max(1, (int) ($decoded['next_id'] ?? 1));
                }
            }
        }
        return [$events, $nextId];
    }

    /** @param array<string,mixed> $state */
    private function writeState(array $state): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new \RuntimeException('failed to encode Emby event spool');
        }
        $tmp = $this->file . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            @file_put_contents($this->file, $json, LOCK_EX);
            return;
        }
        if (!@rename($tmp, $this->file)) {
            // Windows can occasionally refuse replacing an open target; fall
            // back to writing in place while still holding the spool lock.
            @unlink($tmp);
            @file_put_contents($this->file, $json, LOCK_EX);
        }
    }

    /**
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function withLock(callable $fn): mixed
    {
        $dir = dirname($this->lockFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $lock = @fopen($this->lockFile, 'c+');
        if ($lock === false) {
            throw new \RuntimeException('failed to open Emby event spool lock');
        }
        try {
            if (!@flock($lock, LOCK_EX)) {
                throw new \RuntimeException('failed to lock Emby event spool');
            }
            return $fn();
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /** @return array<string,mixed>|null */
    private function normalizeEvent(mixed $ev): ?array
    {
        if (!is_array($ev)) {
            return null;
        }
        $type = $ev['type'] ?? null;
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            return null;
        }
        $message = $ev['message'] ?? null;
        if (!is_array($message) || ($message['MessageType'] ?? null) !== $type) {
            return null;
        }
        $userId = $ev['user_id'] ?? null;
        if (is_string($userId) && ctype_digit($userId)) {
            $userId = (int) $userId;
        }
        if (!is_int($userId)) {
            return null;
        }
        $created = $ev['created_at'] ?? null;
        if (is_string($created) && is_numeric($created)) {
            $created = (int) $created;
        }
        if (!is_int($created) || $created <= 0) {
            return null;
        }
        $id = $ev['id'] ?? 0;
        if (!is_int($id)) {
            $id = is_numeric($id) ? (int) $id : 0;
        }
        return [
            'id' => $id,
            'type' => $type,
            'created_at' => $created,
            'user_id' => $userId,
            'message' => $message,
        ];
    }

    /** @param array<string,mixed> $event */
    private function isExpired(array $event, int $now): bool
    {
        return ($now - (int) $event['created_at']) > $this->ttl;
    }
}
