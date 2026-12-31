<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\App;
use OpenList\Auth\MediaAppKey;
use OpenList\Auth\Users;
use OpenList\Support\Util;

/**
 * Additive storage for media annotations, media application keys and SSH
 * public keys. Table names are prefixed like the rest of the port:
 * {prefix}media_annotations, {prefix}media_app_keys, {prefix}ssh_keys.
 */
final class MediaExtraService
{
    private App $app;
    private \PDO $pdo;
    private string $p;

    public function __construct(App $app)
    {
        $this->app = $app;
        $this->pdo = $app->store->pdo();
        $this->p = $app->store->prefix();
        $p = $this->p;
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS "' . $p . 'media_annotations" (
            "id" INTEGER PRIMARY KEY AUTOINCREMENT,
            "user_id" INTEGER NOT NULL,
            "item_id" INTEGER NOT NULL,
            "remote_id" TEXT NOT NULL,
            "anchor" TEXT NOT NULL,
            "created_at" INTEGER,
            "updated_at" INTEGER,
            UNIQUE ("user_id", "item_id", "remote_id")
        )');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS "idx_' . $p . 'media_annotations_item" ON "' . $p . 'media_annotations"("user_id", "item_id")');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS "' . $p . 'media_app_keys" (
            "id" INTEGER PRIMARY KEY AUTOINCREMENT,
            "user_id" INTEGER NOT NULL,
            "name" TEXT,
            "prefix" TEXT,
            "secret" TEXT NOT NULL,
            "last_used_at" INTEGER,
            "created_at" INTEGER,
            "updated_at" INTEGER
        )');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS "idx_' . $p . 'media_app_keys_user" ON "' . $p . 'media_app_keys"("user_id")');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS "idx_' . $p . 'media_app_keys_prefix" ON "' . $p . 'media_app_keys"("prefix")');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS "' . $p . 'ssh_keys" (
            "id" INTEGER PRIMARY KEY AUTOINCREMENT,
            "user_id" INTEGER NOT NULL,
            "title" TEXT NOT NULL,
            "fingerprint" TEXT NOT NULL,
            "key_str" TEXT NOT NULL,
            "added_time" INTEGER,
            "last_used_time" INTEGER
        )');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS "idx_' . $p . 'ssh_keys_user" ON "' . $p . 'ssh_keys"("user_id")');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS "' . $p . 'media_playlists" (
            "id" INTEGER PRIMARY KEY AUTOINCREMENT,
            "user_id" INTEGER NOT NULL,
            "name" TEXT NOT NULL,
            "comment" TEXT DEFAULT \'\',
            "public" INTEGER DEFAULT 0,
            "created_at" INTEGER,
            "updated_at" INTEGER
        )');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS "' . $p . 'media_playlist_items" (
            "id" INTEGER PRIMARY KEY AUTOINCREMENT,
            "playlist_id" INTEGER NOT NULL,
            "item_id" INTEGER NOT NULL,
            "sort_order" INTEGER DEFAULT 0
        )');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS "idx_' . $p . 'media_playlist_items_pl" ON "' . $p . 'media_playlist_items"("playlist_id", "sort_order")');
    }

    // ------------------------------------------------------------------
    // Playlists
    // ------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    public function playlists(int $userId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'media_playlists" WHERE "user_id" = ? OR "public" = 1 ORDER BY "id" ASC');
        $st->execute([$userId]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[] = $this->formatPlaylist($r);
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function formatPlaylist(array $r): array
    {
        $cnt = $this->pdo->prepare('SELECT COUNT(*) FROM "' . $this->p . 'media_playlist_items" WHERE "playlist_id" = ?');
        $cnt->execute([(int) $r['id']]);
        return [
            'id' => (int) $r['id'],
            'user_id' => (int) $r['user_id'],
            'name' => (string) ($r['name'] ?? ''),
            'comment' => (string) ($r['comment'] ?? ''),
            'public' => !empty($r['public']),
            'song_count' => (int) $cnt->fetchColumn(),
            'created_at' => !empty($r['created_at']) ? Util::rfc3339((int) $r['created_at']) : null,
            'updated_at' => !empty($r['updated_at']) ? Util::rfc3339((int) $r['updated_at']) : null,
        ];
    }

    /** @return array<string,mixed>|null */
    public function playlist(int $id, ?int $userId = null): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'media_playlists" WHERE "id" = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        if ($r === false) {
            return null;
        }
        if ($userId !== null && empty($r['public']) && (int) $r['user_id'] !== $userId) {
            return null;
        }
        $pl = $this->formatPlaylist($r);
        $it = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'media_playlist_items" WHERE "playlist_id" = ? ORDER BY "sort_order" ASC, "id" ASC');
        $it->execute([$id]);
        $pl['items'] = array_map(static fn (array $x): array => ['id' => (int) $x['id'], 'item_id' => (int) $x['item_id'], 'order' => (int) $x['sort_order']], $it->fetchAll());
        return $pl;
    }

    /** @param array<int,int> $songIds */
    public function createPlaylist(int $userId, string $name, array $songIds): int
    {
        $name = trim($name);
        if ($name === '') {
            $name = 'Playlist';
        }
        $now = time();
        $st = $this->pdo->prepare('INSERT INTO "' . $this->p . 'media_playlists" ("user_id","name","comment","public","created_at","updated_at") VALUES (?,?,?,?,?,?)');
        $st->execute([$userId, $name, '', 0, $now, $now]);
        $id = (int) $this->pdo->lastInsertId();
        $ins = $this->pdo->prepare('INSERT INTO "' . $this->p . 'media_playlist_items" ("playlist_id","item_id","sort_order") VALUES (?,?,?)');
        $order = 0;
        foreach (array_unique(array_filter(array_map('intval', $songIds))) as $sid) {
            $ins->execute([$id, $sid, $order++]);
        }
        return $id;
    }

    /**
     * @param array<string,mixed> $fields name,comment,public,add_ids,remove_indexes,remove_ids
     */
    public function updatePlaylist(int $userId, int $id, array $fields, bool $isAdmin = false): bool
    {
        $pl = $this->playlist($id, null);
        if ($pl === null) {
            return false;
        }
        if (!$isAdmin && (int) $pl['user_id'] !== $userId) {
            return false;
        }
        $sets = [];
        $params = [];
        foreach (['name', 'comment'] as $k) {
            if (array_key_exists($k, $fields)) {
                $sets[] = '"' . $k . '" = ?';
                $params[] = (string) $fields[$k];
            }
        }
        if (array_key_exists('public', $fields)) {
            $sets[] = '"public" = ?';
            $params[] = !empty($fields['public']) ? 1 : 0;
        }
        if ($sets !== []) {
            $sets[] = '"updated_at" = ?';
            $params[] = time();
            $params[] = $id;
            $this->pdo->prepare('UPDATE "' . $this->p . 'media_playlists" SET ' . implode(', ', $sets) . ' WHERE "id" = ?')->execute($params);
        }
        if (!empty($fields['remove_indexes']) && is_array($fields['remove_indexes'])) {
            $rm = array_flip(array_map('intval', $fields['remove_indexes']));
            foreach ($pl['items'] as $idx => $it) {
                if (isset($rm[$idx])) {
                    $this->pdo->prepare('DELETE FROM "' . $this->p . 'media_playlist_items" WHERE "id" = ?')->execute([$it['id']]);
                }
            }
        }
        if (!empty($fields['remove_ids']) && is_array($fields['remove_ids'])) {
            foreach (array_map('intval', $fields['remove_ids']) as $rid) {
                $this->pdo->prepare('DELETE FROM "' . $this->p . 'media_playlist_items" WHERE "playlist_id" = ? AND "item_id" = ?')->execute([$id, $rid]);
            }
        }
        if (!empty($fields['add_ids']) && is_array($fields['add_ids'])) {
            $maxSt = $this->pdo->prepare('SELECT COALESCE(MAX("sort_order"), -1) FROM "' . $this->p . 'media_playlist_items" WHERE "playlist_id" = ?');
            $maxSt->execute([$id]);
            $order = (int) $maxSt->fetchColumn() + 1;
            $ins = $this->pdo->prepare('INSERT INTO "' . $this->p . 'media_playlist_items" ("playlist_id","item_id","sort_order") VALUES (?,?,?)');
            foreach (array_unique(array_filter(array_map('intval', $fields['add_ids']))) as $sid) {
                $ins->execute([$id, $sid, $order++]);
            }
        }
        return true;
    }

    public function deletePlaylist(int $userId, int $id, bool $isAdmin = false): bool
    {
        $pl = $this->playlist($id, null);
        if ($pl === null || (!$isAdmin && (int) $pl['user_id'] !== $userId)) {
            return false;
        }
        $this->pdo->prepare('DELETE FROM "' . $this->p . 'media_playlist_items" WHERE "playlist_id" = ?')->execute([$id]);
        $this->pdo->prepare('DELETE FROM "' . $this->p . 'media_playlists" WHERE "id" = ?')->execute([$id]);
        return true;
    }

    // ------------------------------------------------------------------
    // Annotations
    // ------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    public function annotationsList(int $userId, int $itemId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'media_annotations" WHERE "user_id" = ? AND "item_id" = ? ORDER BY "id" ASC');
        $st->execute([$userId, $itemId]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[] = $this->formatAnnotation($r);
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function formatAnnotation(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'item_id' => (int) $r['item_id'],
            'remote_id' => (string) $r['remote_id'],
            'anchor' => (string) $r['anchor'],
            'created_at' => !empty($r['created_at']) ? Util::rfc3339((int) $r['created_at']) : null,
            'updated_at' => !empty($r['updated_at']) ? Util::rfc3339((int) $r['updated_at']) : null,
        ];
    }

    /**
     * @param array<int,array{remote_id:string,anchor:string}> $upserts
     * @param array<int,string> $deletes
     * @return array{saved:int,deleted:int}
     */
    public function annotationsSync(int $userId, int $itemId, array $upserts, array $deletes): array
    {
        $now = time();
        $this->pdo->beginTransaction();
        try {
            $up = $this->pdo->prepare('INSERT INTO "' . $this->p . 'media_annotations" ("user_id","item_id","remote_id","anchor","created_at","updated_at") VALUES (?,?,?,?,?,?)
                ON CONFLICT("user_id","item_id","remote_id") DO UPDATE SET "anchor"=excluded."anchor","updated_at"=excluded."updated_at"');
            foreach ($upserts as $a) {
                $up->execute([$userId, $itemId, $a['remote_id'], $a['anchor'], $now, $now]);
            }
            $del = $this->pdo->prepare('DELETE FROM "' . $this->p . 'media_annotations" WHERE "user_id" = ? AND "item_id" = ? AND "remote_id" = ?');
            foreach ($deletes as $rid) {
                $del->execute([$userId, $itemId, $rid]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return ['saved' => count($upserts), 'deleted' => count($deletes)];
    }

    // ------------------------------------------------------------------
    // Media application keys
    // ------------------------------------------------------------------

    private function seed(): string
    {
        $seed = $this->app->config->jwtSecret();
        if ($seed === '') {
            $seed = $this->app->settings->get('token', '');
        }
        return $seed;
    }

    private function formatAppKey(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'user_id' => (int) $r['user_id'],
            'name' => (string) ($r['name'] ?? ''),
            'prefix' => (string) ($r['prefix'] ?? ''),
            'created_at' => !empty($r['created_at']) ? Util::rfc3339((int) $r['created_at']) : null,
            'updated_at' => !empty($r['updated_at']) ? Util::rfc3339((int) $r['updated_at']) : null,
            'last_used_at' => !empty($r['last_used_at']) ? Util::rfc3339((int) $r['last_used_at']) : null,
        ];
    }

    /** @return array<int,array<string,mixed>> */
    public function appKeys(int $userId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'media_app_keys" WHERE "user_id" = ? ORDER BY "id" ASC');
        $st->execute([$userId]);
        return array_map(fn (array $r): array => $this->formatAppKey($r), $st->fetchAll());
    }

    /** @return array{id:int,name:string,prefix:string,key:string} */
    public function createAppKey(int $userId, string $name): array
    {
        $name = trim($name);
        if ($name === '') {
            $name = 'Media Key';
        }
        $plain = MediaAppKey::newPlain();
        $prefix = MediaAppKey::prefix($plain);
        $secret = MediaAppKey::encrypt($plain, $this->seed());
        $now = time();
        $st = $this->pdo->prepare('INSERT INTO "' . $this->p . 'media_app_keys" ("user_id","name","prefix","secret","created_at","updated_at") VALUES (?,?,?,?,?,?)');
        $st->execute([$userId, $name, $prefix, $secret, $now, $now]);
        return ['id' => (int) $this->pdo->lastInsertId(), 'name' => $name, 'prefix' => $prefix, 'key' => $plain];
    }

    public function deleteAppKey(int $userId, int $id): bool
    {
        $st = $this->pdo->prepare('DELETE FROM "' . $this->p . 'media_app_keys" WHERE "id" = ? AND "user_id" = ?');
        $st->execute([$id, $userId]);
        return $st->rowCount() > 0;
    }

    public function verifySubsonicToken(int $userId, string $salt, string $token): bool
    {
        if ($salt === '' || $token === '') {
            return false;
        }
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'media_app_keys" WHERE "user_id" = ?');
        $st->execute([$userId]);
        $seed = $this->seed();
        foreach ($st->fetchAll() as $row) {
            try {
                $plain = MediaAppKey::decrypt((string) $row['secret'], $seed);
            } catch (\Throwable) {
                continue;
            }
            if (hash_equals(strtolower(md5($plain . $salt)), strtolower($token))) {
                $this->pdo->prepare('UPDATE "' . $this->p . 'media_app_keys" SET "last_used_at" = ?, "updated_at" = ? WHERE "id" = ?')
                    ->execute([time(), time(), (int) $row['id']]);
                return true;
            }
        }
        return false;
    }

    /**
     * Resolve a plain application key to its owning user; touches last_used_at.
     *
     * @return array<string,mixed>|null
     */
    public function lookupAppKey(string $key): ?array
    {
        $record = $this->lookupAppKeyRecord($key);
        return $record['user'] ?? null;
    }

    /**
     * Same as lookupAppKey(), but also returns the media_app_keys row id so
     * Emby device sessions can record which key authenticated them.
     *
     * @return array{id:int,user:array<string,mixed>}|null
     */
    public function lookupAppKeyRecord(string $key): ?array
    {
        if ($key === '' || !str_starts_with($key, 'olmp_')) {
            return null;
        }
        $prefix = MediaAppKey::prefix($key);
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'media_app_keys" WHERE "prefix" = ?');
        $st->execute([$prefix]);
        $seed = $this->seed();
        foreach ($st->fetchAll() as $row) {
            try {
                $plain = MediaAppKey::decrypt((string) $row['secret'], $seed);
            } catch (\Throwable) {
                continue;
            }
            if (!hash_equals($plain, $key)) {
                continue;
            }
            $user = $this->app->store->userById((int) $row['user_id']);
            if ($user === null || !empty($user['disabled']) || Users::isGuest($user)) {
                return null;
            }
            $this->pdo->prepare('UPDATE "' . $this->p . 'media_app_keys" SET "last_used_at" = ?, "updated_at" = ? WHERE "id" = ?')
                ->execute([time(), time(), (int) $row['id']]);
            return ['id' => (int) $row['id'], 'user' => $user];
        }
        return null;
    }

    // ------------------------------------------------------------------
    // SSH public keys
    // ------------------------------------------------------------------

    private function formatSshKey(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'title' => (string) ($r['title'] ?? ''),
            'fingerprint' => (string) ($r['fingerprint'] ?? ''),
            'added_time' => !empty($r['added_time']) ? Util::rfc3339((int) $r['added_time']) : null,
            'last_used_time' => !empty($r['last_used_time']) ? Util::rfc3339((int) $r['last_used_time']) : null,
        ];
    }

    /**
     * Validate an OpenSSH authorized_keys line and return [canonical key, SHA256 fingerprint].
     *
     * @return array{0:string,1:string}
     */
    private static function parseSshKey(string $keyStr): array
    {
        $keyStr = trim($keyStr);
        $lines = preg_split('/\r?\n/', $keyStr) ?: [];
        $line = '';
        foreach ($lines as $l) {
            $l = trim($l);
            if ($l !== '' && !str_starts_with($l, '#')) {
                $line = $l;
                break;
            }
        }
        if ($line === '' || strlen($line) > 16384) {
            throw new \RuntimeException('provided key invalid');
        }
        if (!preg_match('/^([a-z0-9@._-]+)\s+([A-Za-z0-9+\/=]+)(?:\s+.*)?$/i', $line, $m)) {
            throw new \RuntimeException('provided key invalid');
        }
        $type = $m[1];
        $allowed = ['ssh-rsa', 'ssh-ed25519', 'ssh-dss', 'ecdsa-sha2-nistp256', 'ecdsa-sha2-nistp384', 'ecdsa-sha2-nistp521', 'sk-ssh-ed25519@openssh.com', 'sk-ecdsa-sha2-nistp256@openssh.com'];
        if (!in_array($type, $allowed, true)) {
            throw new \RuntimeException('provided key invalid');
        }
        $blob = base64_decode($m[2], true);
        if ($blob === false || strlen($blob) < 4) {
            throw new \RuntimeException('provided key invalid');
        }
        $len = unpack('N', substr($blob, 0, 4))[1] ?? 0;
        if ($len <= 0 || 4 + $len > strlen($blob) || substr($blob, 4, $len) !== $type) {
            throw new \RuntimeException('provided key invalid');
        }
        $fp = 'SHA256:' . rtrim(strtr(base64_encode(hash('sha256', $blob, true)), '+/', '-_'), '=');
        return [$type . ' ' . $m[2] . (isset($m[3]) && trim($m[3]) !== '' ? ' ' . trim($m[3]) : ''), $fp];
    }

    /** @return array{content:array<int,array<string,mixed>>,total:int} */
    public function sshKeys(int $userId, int $page = 1, int $perPage = 0): array
    {
        $page = max(1, $page);
        $countSt = $this->pdo->prepare('SELECT COUNT(*) FROM "' . $this->p . 'ssh_keys" WHERE "user_id" = ?');
        $countSt->execute([$userId]);
        $total = (int) $countSt->fetchColumn();
        $limit = $perPage > 0 ? min(500, $perPage) : max(1, $total);
        $offset = ($page - 1) * $limit;
        $st = $this->pdo->prepare('SELECT * FROM "' . $this->p . 'ssh_keys" WHERE "user_id" = ? ORDER BY "id" ASC LIMIT ' . $limit . ' OFFSET ' . $offset);
        $st->execute([$userId]);
        return ['content' => array_map(fn (array $r): array => $this->formatSshKey($r), $st->fetchAll()), 'total' => $total];
    }

    public function addSshKey(int $userId, string $title, string $keyStr): int
    {
        $title = trim($title);
        if ($title === '') {
            throw new \RuntimeException('request invalid');
        }
        [$canonical, $fp] = self::parseSshKey($keyStr);
        $now = time();
        $st = $this->pdo->prepare('INSERT INTO "' . $this->p . 'ssh_keys" ("user_id","title","fingerprint","key_str","added_time","last_used_time") VALUES (?,?,?,?,?,?)');
        $st->execute([$userId, $title, $fp, $canonical, $now, null]);
        return (int) $this->pdo->lastInsertId();
    }

    public function deleteSshKey(int $id, ?int $userId = null): bool
    {
        if ($userId === null) {
            $st = $this->pdo->prepare('DELETE FROM "' . $this->p . 'ssh_keys" WHERE "id" = ?');
            $st->execute([$id]);
        } else {
            $st = $this->pdo->prepare('DELETE FROM "' . $this->p . 'ssh_keys" WHERE "id" = ? AND "user_id" = ?');
            $st->execute([$id, $userId]);
        }
        return $st->rowCount() > 0;
    }
}
