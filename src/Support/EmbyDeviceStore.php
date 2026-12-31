<?php

declare(strict_types=1);

namespace OpenList\Support;

use OpenList\App;

/**
 * Emby client device sessions (port of model.EmbyDevice + internal/db/media_extra.go).
 *
 * The table name, columns and token hash format match Go OpenList so an
 * existing Go data.db can be shared and device tokens issued by either
 * implementation remain valid. Token format: 24 random bytes as hex; only
 * SHA-256("openlist-emby-token:" + token) is persisted.
 */
final class EmbyDeviceStore
{
    private \PDO $pdo;
    private string $p;
    /** @var array<string,bool> schema DDL only needs to run once per DB per process */
    private static array $schemaReady = [];

    public function __construct(App $app)
    {
        $this->pdo = $app->store->pdo();
        $this->p = $app->store->prefix();
        $p = $this->p;
        $schemaKey = $app->config->dbPath . '|' . $p;
        if (isset(self::$schemaReady[$schemaKey])) {
            return;
        }
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS "' . $p . 'emby_devices" (
            "id" INTEGER PRIMARY KEY AUTOINCREMENT,
            "created_at" datetime,
            "user_id" INTEGER NOT NULL,
            "device_id" TEXT DEFAULT \'\',
            "device_name" TEXT DEFAULT \'\',
            "client" TEXT DEFAULT \'\',
            "version" TEXT DEFAULT \'\',
            "token_hash" TEXT NOT NULL,
            "app_key_id" INTEGER DEFAULT 0,
            "last_seen_at" datetime
        )');
        $this->pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS "idx_' . $p . 'emby_devices_token_hash" ON "' . $p . 'emby_devices"("token_hash")');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS "idx_' . $p . 'emby_devices_user" ON "' . $p . 'emby_devices"("user_id")');
        self::$schemaReady[$schemaKey] = true;
    }

    /** Same digest as Go's media.HashToken. */
    public static function hashToken(string $token): string
    {
        return hash('sha256', 'openlist-emby-token:' . $token);
    }

    /** Same format as Go's media.NewDeviceToken (48 lowercase hex chars). */
    public static function newDeviceToken(): string
    {
        return bin2hex(random_bytes(24));
    }

    /**
     * Issue and persist a new device token for the given client metadata.
     *
     * @param array{deviceId?:string,deviceName?:string,client?:string,version?:string,appKeyId?:int} $info
     */
    public function create(int $userId, array $info = []): string
    {
        $token = self::newDeviceToken();
        $now = Util::dbTime(time());
        $st = $this->pdo->prepare('INSERT INTO "' . $this->p . 'emby_devices" '
            . '("created_at","user_id","device_id","device_name","client","version","token_hash","app_key_id","last_seen_at") '
            . 'VALUES (?,?,?,?,?,?,?,?,?)');
        $st->execute([
            $now,
            $userId,
            trim((string) ($info['deviceId'] ?? '')),
            trim((string) ($info['deviceName'] ?? '')),
            trim((string) ($info['client'] ?? '')),
            trim((string) ($info['version'] ?? '')),
            self::hashToken($token),
            max(0, (int) ($info['appKeyId'] ?? 0)),
            $now,
        ]);
        return $token;
    }

    /**
     * Resolve a plain device token and update last_seen_at.
     *
     * @return array<string,mixed>|null
     */
    public function findByToken(string $token): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'emby_devices" WHERE "token_hash" = ?');
        $st->execute([self::hashToken($token)]);
        $row = $st->fetch();
        if ($row === false) {
            return null;
        }
        $this->pdo->prepare('UPDATE "' . $this->p . 'emby_devices" SET "last_seen_at" = ? WHERE "id" = ?')
            ->execute([Util::dbTime(time()), (int) $row['id']]);
        $row['last_seen_at'] = Util::dbTime(time());
        return $this->normalize($row);
    }

    /** Delete the device session matching a token (Logout). */
    public function deleteByToken(int $userId, string $token): bool
    {
        $token = trim($token);
        if ($token === '') {
            return false;
        }
        $st = $this->pdo->prepare('DELETE FROM "' . $this->p . 'emby_devices" WHERE "user_id" = ? AND "token_hash" = ?');
        $st->execute([$userId, self::hashToken($token)]);
        return $st->rowCount() > 0;
    }

    /** Delete all sessions for a user (optionally narrowed to a DeviceId). */
    public function deleteByUserAndDevice(int $userId, string $deviceId = ''): int
    {
        if ($deviceId === '') {
            $st = $this->pdo->prepare('DELETE FROM "' . $this->p . 'emby_devices" WHERE "user_id" = ?');
            $st->execute([$userId]);
            return $st->rowCount();
        }
        $st = $this->pdo->prepare('DELETE FROM "' . $this->p . 'emby_devices" WHERE "user_id" = ? AND "device_id" = ?');
        $st->execute([$userId, $deviceId]);
        return $st->rowCount();
    }

    /** @return array<int,array<string,mixed>> */
    public function listForUser(int $userId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'emby_devices" WHERE "user_id" = ? ORDER BY "last_seen_at" DESC, "id" DESC');
        $st->execute([$userId]);
        return array_map(fn (array $r): array => $this->normalize($r), $st->fetchAll());
    }

    /** @return array<int,array<string,mixed>> */
    public function all(): array
    {
        $rows = $this->pdo->query('SELECT * FROM "' . $this->p . 'emby_devices" ORDER BY "last_seen_at" DESC, "id" DESC')->fetchAll();
        return array_map(fn (array $r): array => $this->normalize($r), $rows);
    }

    /**
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    private function normalize(array $r): array
    {
        return [
            'id' => (int) ($r['id'] ?? 0),
            'user_id' => (int) ($r['user_id'] ?? 0),
            'device_id' => (string) ($r['device_id'] ?? ''),
            'device_name' => (string) ($r['device_name'] ?? ''),
            'client' => (string) ($r['client'] ?? ''),
            'version' => (string) ($r['version'] ?? ''),
            'token_hash' => (string) ($r['token_hash'] ?? ''),
            'app_key_id' => (int) ($r['app_key_id'] ?? 0),
            'created_at' => Util::parseTime($r['created_at'] ?? ''),
            'last_seen_at' => Util::parseTime($r['last_seen_at'] ?? ''),
        ];
    }
}
