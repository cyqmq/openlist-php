<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * File-backed MCP server-to-client notification queue and SSE stream markers.
 *
 * PHP requests are short-lived and the built-in server is single-threaded, so
 * queued notifications are persisted under <data>/mcp_events/<sha256(sid)>.json
 * and drained by GET /mcp SSE streams. Session deletion removes both the queue
 * and the active stream marker.
 */
final class McpEventStore
{
    public const MAX_EVENTS = 100;
    public const MAX_BATCH = 50;

    private string $dir;

    public function __construct(Config $config)
    {
        $this->dir = rtrim($config->dataDir, "/\\") . DIRECTORY_SEPARATOR . 'mcp_events';
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0777, true);
        }
    }

    private function key(string $sid): string
    {
        return hash('sha256', $sid);
    }

    private function queueFile(string $sid): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . $this->key($sid) . '.json';
    }

    private function lockFile(string $sid): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . $this->key($sid) . '.lock';
    }

    private function streamFile(string $sid): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . $this->key($sid) . '.stream';
    }

    /**
     * @param callable(array<int,mixed>&):mixed $fn
     */
    private function withLock(string $sid, callable $fn): mixed
    {
        if ($sid === '') {
            return null;
        }
        $this->ensureDir();
        $lock = @fopen($this->lockFile($sid), 'c+');
        if ($lock === false) {
            return null;
        }
        try {
            @flock($lock, LOCK_EX);
            $file = $this->queueFile($sid);
            $events = [];
            clearstatcache(true, $file);
            if (is_file($file)) {
                $decoded = json_decode((string) @file_get_contents($file), true);
                if (is_array($decoded)) {
                    foreach ($decoded as $event) {
                        if (is_string($event) || is_array($event)) {
                            $events[] = $event;
                        }
                    }
                }
            }
            $result = $fn($events);
            $this->writeEvents($sid, $events);
            return $result;
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param array<int,mixed> $events */
    private function writeEvents(string $sid, array $events): void
    {
        $file = $this->queueFile($sid);
        if ($events === []) {
            @unlink($file);
            return;
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, Util::jsonEncode(array_values($events)), LOCK_EX) !== false) {
            if (!@rename($tmp, $file)) {
                @unlink($tmp);
            }
        } else {
            @unlink($tmp);
        }
    }

    /**
     * Queue a JSON-RPC notification payload (array or pre-encoded JSON string).
     *
     * @param array<string,mixed>|string $notification
     */
    public function enqueue(string $sid, array|string $notification): bool
    {
        if ($sid === '') {
            return false;
        }
        if (is_array($notification)) {
            $json = json_encode($notification, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                return false;
            }
            $notification = $json;
        }
        $res = $this->withLock($sid, static function (array &$events) use ($notification): bool {
            if (count($events) >= self::MAX_EVENTS) {
                $events = array_slice($events, count($events) - self::MAX_EVENTS + 1);
            }
            $events[] = $notification;
            return true;
        });
        return $res === true;
    }

    /**
     * Pop up to $limit queued notifications as encoded JSON strings.
     *
     * @return array<int,string>
     */
    public function drain(string $sid, int $limit = self::MAX_BATCH): array
    {
        if ($sid === '' || $limit < 1) {
            return [];
        }
        $file = $this->queueFile($sid);
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return [];
        }
        $res = $this->withLock($sid, static function (array &$events) use ($limit): array {
            $out = [];
            while ($events !== [] && count($out) < $limit) {
                $event = array_shift($events);
                if (is_array($event)) {
                    $json = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if ($json !== false) {
                        $out[] = $json;
                    }
                } elseif (is_string($event)) {
                    $out[] = $event;
                }
            }
            return $out;
        });
        return is_array($res) ? $res : [];
    }

    public function markStream(string $sid): void
    {
        if ($sid === '') {
            return;
        }
        $this->ensureDir();
        @file_put_contents($this->streamFile($sid), getmypid() . ' ' . time());
    }

    public function clearStream(string $sid): void
    {
        if ($sid !== '') {
            @unlink($this->streamFile($sid));
        }
    }

    public function hasStream(string $sid): bool
    {
        if ($sid === '') {
            return false;
        }
        $file = $this->streamFile($sid);
        clearstatcache(true, $file);
        return is_file($file);
    }

    /** Remove all per-session queue/stream state (called when a session is deleted). */
    public function clear(string $sid): void
    {
        if ($sid === '') {
            return;
        }
        $this->withLock($sid, static function (array &$events): void {
            $events = [];
        });
        @unlink($this->streamFile($sid));
        @unlink($this->lockFile($sid));
    }

    /**
     * Queue notifications/resources/updated for every initialized session
     * subscribed to $uri. Best effort: failures are swallowed so mutations of
     * storages/media never fail because of MCP state.
     */
    public static function notifyResourceUpdated(Config $config, string $uri): int
    {
        if ($uri === '') {
            return 0;
        }
        try {
            $sessions = new McpSessionStore($config);
            $ids = $sessions->subscribers($uri);
            if ($ids === []) {
                return 0;
            }
            $events = new self($config);
            $notification = [
                'jsonrpc' => '2.0',
                'method' => 'notifications/resources/updated',
                'params' => ['uri' => $uri],
            ];
            $sent = 0;
            foreach ($ids as $sid) {
                if ($events->enqueue($sid, $notification)) {
                    $sent++;
                }
            }
            return $sent;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Notify multiple resource URIs at once (for example storages + server/info
     * + a storage/N resource after one storage mutation).
     *
     * @param array<int,string> $uris
     */
    public static function notifyResourcesUpdated(Config $config, array $uris): void
    {
        foreach (array_values(array_unique($uris)) as $uri) {
            self::notifyResourceUpdated($config, $uri);
        }
    }

    /**
     * Notify subscribers of openlist://fs/<path> resources after a virtual
     * filesystem mutation (put/mkdir/remove/rename/move/copy).
     *
     * Notifications cover the mutated path, every ancestor directory up to
     * openlist://fs (root), and any extra old/new paths, using both the plain
     * cleaned URI and its URL-encoded variant when they differ. Best effort:
     * returns immediately when MCP has never been used (no sessions file) and
     * swallows all failures so file mutations never fail because of MCP.
     *
     * @param array<int,string> $extraPaths
     */
    public static function notifyFsPathChanged(Config $config, string $path, array $extraPaths = []): void
    {
        try {
            $sessionsFile = rtrim($config->dataDir, "/\\") . DIRECTORY_SEPARATOR . 'mcp_sessions.json';
            clearstatcache(true, $sessionsFile);
            if (!is_file($sessionsFile)) {
                return;
            }
            $paths = [];
            foreach (array_merge([$path], $extraPaths) as $p) {
                if (!is_string($p) || $p === '') {
                    continue;
                }
                $cur = Path::fixAndClean($p);
                while (true) {
                    $paths[$cur] = true;
                    if ($cur === '/') {
                        break;
                    }
                    $cur = Path::dir($cur);
                }
            }
            if ($paths === []) {
                return;
            }
            $uris = [];
            foreach (array_keys($paths) as $p) {
                if ($p === '/') {
                    $uris['openlist://fs'] = true;
                    continue;
                }
                $uris['openlist://fs' . $p] = true;
                $encoded = Path::encodePath($p);
                if ($encoded !== $p) {
                    $uris['openlist://fs' . $encoded] = true;
                }
            }
            $sessions = new McpSessionStore($config);
            $events = null;
            foreach (array_keys($uris) as $uri) {
                $ids = $sessions->subscribers($uri);
                if ($ids === []) {
                    continue;
                }
                if ($events === null) {
                    $events = new self($config);
                }
                $notification = [
                    'jsonrpc' => '2.0',
                    'method' => 'notifications/resources/updated',
                    'params' => ['uri' => $uri],
                ];
                foreach ($ids as $sid) {
                    $events->enqueue($sid, $notification);
                }
            }
        } catch (\Throwable) {
        }
    }

    /** Remove stale event files left behind by crashed processes or expired sessions. */
    public function pruneExpired(int $maxAge = McpSessionStore::SESSION_TTL): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        $now = time();
        foreach (scandir($this->dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $this->dir . DIRECTORY_SEPARATOR . $entry;
            if (!is_file($path)) {
                continue;
            }
            $mtime = @filemtime($path);
            if ($mtime !== false && ($now - $mtime) > $maxAge) {
                @unlink($path);
            }
        }
    }
}
