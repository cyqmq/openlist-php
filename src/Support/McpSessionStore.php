<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * File-backed MCP session storage (port of server/mcp/handler.go session logic).
 * Go keeps sessions in memory; PHP requests are short-lived so sessions are
 * persisted under <data>/mcp_sessions.json with flock protection.
 */
final class McpSessionStore
{
    public const SESSION_TTL = 1800;
    public const MAX_SESSIONS = 128;
    public const MAX_USER_SESSIONS = 16;

    private string $file;
    private string $lockFile;

    public function __construct(Config $config)
    {
        $this->file = $config->dataDir . DIRECTORY_SEPARATOR . 'mcp_sessions.json';
        $this->lockFile = $config->dataDir . DIRECTORY_SEPARATOR . 'mcp_sessions.lock';
    }

    /**
     * @param callable(array<string,array<string,mixed>>&):mixed $fn
     */
    private function withLock(callable $fn): mixed
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $lock = @fopen($this->lockFile, 'c+');
        if ($lock === false) {
            throw new \RuntimeException('failed to open MCP session lock');
        }
        try {
            @flock($lock, LOCK_EX);
            $sessions = [];
            if (is_file($this->file)) {
                $raw = (string) @file_get_contents($this->file);
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $id => $s) {
                        if (is_string($id) && is_array($s)) {
                            $sessions[$id] = $s;
                        }
                    }
                }
            }
            $result = $fn($sessions);
            @file_put_contents($this->file, Util::jsonEncode($sessions === [] ? new \stdClass() : $sessions), LOCK_EX);
            return $result;
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function expired(array $s, int $now): bool
    {
        $last = (int) ($s['last_used_at'] ?? ($s['created_at'] ?? 0));
        return $last > 0 && ($now - $last) > self::SESSION_TTL;
    }

    private static function lastUsed(array $s): int
    {
        $last = (int) ($s['last_used_at'] ?? 0);
        return $last > 0 ? $last : (int) ($s['created_at'] ?? 0);
    }

    /** @param array<string,array<string,mixed>> $sessions */
    private static function pruneExpired(array &$sessions, int $now): void
    {
        foreach ($sessions as $id => $s) {
            if (!is_array($s) || self::expired($s, $now)) {
                unset($sessions[$id]);
            }
        }
    }

    /** @param array<string,array<string,mixed>> $sessions */
    private static function pruneLru(array &$sessions, int $count): void
    {
        for ($n = 0; $n < $count; $n++) {
            $oldestId = null;
            $oldest = PHP_INT_MAX;
            foreach ($sessions as $id => $s) {
                $t = self::lastUsed($s);
                if ($oldestId === null || $t < $oldest) {
                    $oldestId = $id;
                    $oldest = $t;
                }
            }
            if ($oldestId === null) {
                return;
            }
            unset($sessions[$oldestId]);
        }
    }

    /** @param array<string,array<string,mixed>> $sessions */
    private static function pruneUserLru(array &$sessions, int $userId, int $count): void
    {
        for ($n = 0; $n < $count; $n++) {
            $oldestId = null;
            $oldest = PHP_INT_MAX;
            foreach ($sessions as $id => $s) {
                if ((int) ($s['user_id'] ?? 0) !== $userId) {
                    continue;
                }
                $t = self::lastUsed($s);
                if ($oldestId === null || $t < $oldest) {
                    $oldestId = $id;
                    $oldest = $t;
                }
            }
            if ($oldestId === null) {
                return;
            }
            unset($sessions[$oldestId]);
        }
    }

    /**
     * Port of Server.initializeSession.
     *
     * @return array<string,mixed>
     */
    public function initialize(int $userId, string $requestedId, string $protocolVersion): array
    {
        return $this->withLock(function (array &$sessions) use ($userId, $requestedId, $protocolVersion): array {
            $now = time();
            self::pruneExpired($sessions, $now);
            if ($requestedId !== '' && isset($sessions[$requestedId]) && (int) ($sessions[$requestedId]['user_id'] ?? 0) === $userId) {
                $sessions[$requestedId]['initialized'] = false;
                $sessions[$requestedId]['protocol_version'] = $protocolVersion;
                $sessions[$requestedId]['last_used_at'] = $now;
                $sessions[$requestedId]['subscriptions'] = [];
                return $sessions[$requestedId];
            }
            $userCount = 0;
            foreach ($sessions as $s) {
                if ((int) ($s['user_id'] ?? 0) === $userId) {
                    $userCount++;
                }
            }
            self::pruneUserLru($sessions, $userId, max(0, $userCount - self::MAX_USER_SESSIONS + 1));
            self::pruneLru($sessions, max(0, count($sessions) - self::MAX_SESSIONS + 1));
            $id = Util::randomToken();
            $session = [
                'id' => $id,
                'user_id' => $userId,
                'protocol_version' => $protocolVersion,
                'initialized' => false,
                'created_at' => $now,
                'last_used_at' => $now,
                'subscriptions' => [],
            ];
            $sessions[$id] = $session;
            return $session;
        });
    }

    /** @return array<string,mixed>|null */
    public function get(string $id): ?array
    {
        if ($id === '') {
            return null;
        }
        return $this->withLock(function (array &$sessions) use ($id): ?array {
            $now = time();
            if (!isset($sessions[$id]) || !is_array($sessions[$id])) {
                return null;
            }
            if (self::expired($sessions[$id], $now)) {
                unset($sessions[$id]);
                return null;
            }
            $sessions[$id]['last_used_at'] = $now;
            return $sessions[$id];
        });
    }

    public function markInitialized(string $id): bool
    {
        return $this->withLock(function (array &$sessions) use ($id): bool {
            $now = time();
            if (!isset($sessions[$id]) || !is_array($sessions[$id])) {
                return false;
            }
            if (self::expired($sessions[$id], $now)) {
                unset($sessions[$id]);
                return false;
            }
            $sessions[$id]['initialized'] = true;
            $sessions[$id]['last_used_at'] = $now;
            return true;
        });
    }

    public function sessionInitialized(string $id): bool
    {
        return $this->withLock(function (array &$sessions) use ($id): bool {
            $now = time();
            if (!isset($sessions[$id]) || !is_array($sessions[$id])) {
                return false;
            }
            if (self::expired($sessions[$id], $now)) {
                unset($sessions[$id]);
                return false;
            }
            $sessions[$id]['last_used_at'] = $now;
            return !empty($sessions[$id]['initialized']);
        });
    }

    /** Subscribe a session to resource-updated notifications for one URI. */
    public function subscribe(string $id, string $uri): bool
    {
        if ($id === '' || $uri === '') {
            return false;
        }
        return $this->withLock(function (array &$sessions) use ($id, $uri): bool {
            $now = time();
            if (!isset($sessions[$id]) || !is_array($sessions[$id])) {
                return false;
            }
            if (self::expired($sessions[$id], $now)) {
                unset($sessions[$id]);
                return false;
            }
            $subs = [];
            if (isset($sessions[$id]['subscriptions']) && is_array($sessions[$id]['subscriptions'])) {
                foreach ($sessions[$id]['subscriptions'] as $u) {
                    if (is_string($u) && $u !== '') {
                        $subs[$u] = true;
                    }
                }
            }
            $subs[$uri] = true;
            $sessions[$id]['subscriptions'] = array_keys($subs);
            $sessions[$id]['last_used_at'] = $now;
            return true;
        });
    }

    /** Remove a resource subscription; returns true when the session exists. */
    public function unsubscribe(string $id, string $uri): bool
    {
        if ($id === '' || $uri === '') {
            return false;
        }
        return $this->withLock(function (array &$sessions) use ($id, $uri): bool {
            $now = time();
            if (!isset($sessions[$id]) || !is_array($sessions[$id])) {
                return false;
            }
            if (self::expired($sessions[$id], $now)) {
                unset($sessions[$id]);
                return false;
            }
            $subs = [];
            if (isset($sessions[$id]['subscriptions']) && is_array($sessions[$id]['subscriptions'])) {
                foreach ($sessions[$id]['subscriptions'] as $u) {
                    if (is_string($u) && $u !== '' && $u !== $uri) {
                        $subs[$u] = true;
                    }
                }
            }
            $sessions[$id]['subscriptions'] = array_keys($subs);
            $sessions[$id]['last_used_at'] = $now;
            return true;
        });
    }

    /**
     * Session ids currently subscribed to a resource URI (expired sessions
     * are pruned while scanning).
     *
     * @return array<int,string>
     */
    public function subscribers(string $uri): array
    {
        if ($uri === '' || !is_file($this->file)) {
            return [];
        }
        $res = $this->withLock(function (array &$sessions) use ($uri): array {
            $now = time();
            self::pruneExpired($sessions, $now);
            $out = [];
            foreach ($sessions as $id => $s) {
                if (!is_array($s) || empty($s['initialized'])) {
                    continue;
                }
                $subs = $s['subscriptions'] ?? [];
                if (is_array($subs) && in_array($uri, $subs, true)) {
                    $out[] = (string) $id;
                }
            }
            return $out;
        });
        return is_array($res) ? $res : [];
    }

    public function delete(string $id): void
    {
        $this->withLock(static function (array &$sessions) use ($id): void {
            unset($sessions[$id]);
        });
    }
}
