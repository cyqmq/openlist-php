<?php

declare(strict_types=1);

namespace OpenList\Support;

use PDO;

/**
 * SQLite persistence layer.
 *
 * The table names and columns follow OpenList's GORM schema (x_users,
 * x_storages, x_settings, x_metas, x_sharings) so the PHP port can open an
 * existing OpenList data.db directly.
 */
final class Store
{
    private PDO $pdo;
    private string $prefix;
    private Config $config;
    private string $databaseType;
    /** @var array<string,mixed> */
    private array $databaseConfig;
    private string $dsn;

    public function __construct(Config $config)
    {
        $this->config = $config;
        $this->prefix = $config->tablePrefix;
        $this->databaseConfig = is_array($config->data['database'] ?? null) ? $config->data['database'] : [];
        $configuredType = (string) ($this->databaseConfig['type'] ?? ($config->databaseType !== '' ? $config->databaseType : 'sqlite3'));
        if ($configuredType === '') {
            $configuredType = 'sqlite3';
        }
        $this->databaseType = SqlDialect::normalize($configuredType);

        if ($this->databaseType === SqlDialect::SQLITE) {
            if (!extension_loaded('pdo_sqlite')) {
                throw new \RuntimeException('The pdo_sqlite PHP extension is required for database type "sqlite3"');
            }
            $this->dsn = 'sqlite:' . $config->dbPath;
            $this->pdo = new SqlCompatPdo($this->dsn, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ], SqlDialect::SQLITE);
            $this->pdo->exec('PRAGMA busy_timeout = 10000');
            try {
                $this->pdo->exec('PRAGMA journal_mode = WAL');
            } catch (\Throwable) {
                // ignore, some filesystems do not support WAL
            }
            $this->pdo->exec('PRAGMA foreign_keys = OFF');
            $this->initSchema();
            return;
        }

        if ($this->databaseType === SqlDialect::MYSQL) {
            if (!extension_loaded('pdo_mysql')) {
                throw new \RuntimeException('The pdo_mysql PHP extension is required for database type "mysql"');
            }
            $this->dsn = SqlDialect::buildDsn(SqlDialect::MYSQL, $this->databaseConfig);
            $user = (string) ($this->databaseConfig['user'] ?? '');
            $password = (string) ($this->databaseConfig['password'] ?? '');
            $name = (string) ($this->databaseConfig['name'] ?? '');
            try {
                $this->pdo = new SqlCompatPdo($this->dsn, $user, $password, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ], SqlDialect::MYSQL);
            } catch (\Throwable $e) {
                throw new \RuntimeException(
                    'Failed to connect to MySQL database "' . $name . '": ' . $e->getMessage(),
                    0,
                    $e
                );
            }
            try {
                $this->pdo->exec('SET NAMES utf8mb4');
            } catch (\Throwable $e) {
                throw new \RuntimeException('Failed to initialize MySQL connection: ' . $e->getMessage(), 0, $e);
            }
            try {
                // ANSI_QUOTES lets the SQLite-style double-quoted identifiers work.
                $this->pdo->exec("SET SESSION sql_mode = CONCAT(@@sql_mode, ',ANSI_QUOTES')");
            } catch (\Throwable) {
                // best effort: older servers / restricted accounts may reject sql_mode changes
            }
            try {
                $this->pdo->query('SELECT 1')->fetchColumn();
            } catch (\Throwable $e) {
                throw new \RuntimeException('MySQL connection ping failed: ' . $e->getMessage(), 0, $e);
            }
            $this->initSchema();
            return;
        }

        if ($this->databaseType === SqlDialect::POSTGRES) {
            if (!extension_loaded('pdo_pgsql')) {
                throw new \RuntimeException('The pdo_pgsql PHP extension is required for database type "postgres"');
            }
            $this->dsn = SqlDialect::buildDsn(SqlDialect::POSTGRES, $this->databaseConfig);
            $user = (string) ($this->databaseConfig['user'] ?? '');
            $password = (string) ($this->databaseConfig['password'] ?? '');
            $name = (string) ($this->databaseConfig['name'] ?? '');
            try {
                $this->pdo = new SqlCompatPdo($this->dsn, $user, $password, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ], SqlDialect::POSTGRES);
            } catch (\Throwable $e) {
                throw new \RuntimeException(
                    'Failed to connect to PostgreSQL database "' . $name . '": ' . $e->getMessage(),
                    0,
                    $e
                );
            }
            try {
                $this->pdo->query('SELECT 1')->fetchColumn();
            } catch (\Throwable $e) {
                throw new \RuntimeException('PostgreSQL connection ping failed: ' . $e->getMessage(), 0, $e);
            }
            $this->initSchema();
            return;
        }

        throw new \RuntimeException(
            'Unsupported database type "' . $configuredType . '"; supported types are sqlite3, mysql and postgres'
        );
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    /** Normalized dialect: sqlite3, mysql or postgres. */
    public function dialect(): string
    {
        return $this->databaseType;
    }

    /** Effective PDO DSN (may include credentials for custom DSNs; use describeConnection() for output). */
    public function dsn(): string
    {
        return $this->dsn;
    }

    /** @return array<string,mixed> */
    public function describeConnection(): array
    {
        return self::describeConfig($this->config);
    }

    public static function normalizeDatabaseType(string $type): string
    {
        return SqlDialect::normalize($type);
    }

    /** @param array<string,mixed> $database */
    public static function buildDsn(string $dialect, array $database): string
    {
        return SqlDialect::buildDsn($dialect, $database);
    }

    public static function dialectForConfig(Config $config): string
    {
        $db = is_array($config->data['database'] ?? null) ? $config->data['database'] : [];
        $type = (string) ($db['type'] ?? ($config->databaseType !== '' ? $config->databaseType : 'sqlite3'));
        return SqlDialect::normalize($type === '' ? 'sqlite3' : $type);
    }

    /** @return array<string,mixed> Safe connection description without secrets. */
    public static function describeConfig(Config $config): array
    {
        $db = is_array($config->data['database'] ?? null) ? $config->data['database'] : [];
        $dialect = self::dialectForConfig($config);
        $dsn = $dialect === SqlDialect::SQLITE
            ? 'sqlite:' . $config->dbPath
            : SqlDialect::buildDsn($dialect, $db);
        return [
            'dialect' => $dialect,
            'driver' => SqlDialect::driverName($dialect),
            'dsn' => SqlDialect::redactDsn($dsn),
            'host' => (string) ($db['host'] ?? ''),
            'port' => (int) ($db['port'] ?? 0),
            'database' => (string) ($db['name'] ?? ''),
            'user' => (string) ($db['user'] ?? ''),
            'ssl_mode' => (string) ($db['ssl_mode'] ?? ''),
            'path' => $dialect === SqlDialect::SQLITE ? $config->dbPath : null,
            'table_prefix' => $config->tablePrefix,
        ];
    }

    public function table(string $name): string
    {
        return Util::quoteIdent($this->prefix . $name);
    }

    private function initSchema(): void
    {
        $p = $this->prefix;
        // DDL below mirrors the tables created by OpenList v4.2.10 (GORM, SingularTable=true).
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS "{$p}users" (
    "id" integer PRIMARY KEY AUTOINCREMENT,
    "username" text,
    "pwd_hash" text,
    "pwd_ts" integer,
    "salt" text,
    "password" text,
    "base_path" text,
    "role" integer,
    "disabled" numeric,
    "permission" integer,
    "otp_secret" text,
    "sso_id" text,
    "authn" text,
    "allow_ldap" numeric DEFAULT true,
    CONSTRAINT "uni_{$p}users_username" UNIQUE ("username")
);
SQL);
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS "{$p}storages" (
    "id" integer PRIMARY KEY AUTOINCREMENT,
    "mount_path" text,
    "order" integer,
    "driver" text,
    "cache_expiration" integer,
    "custom_cache_policies" text,
    "status" text,
    "addition" text,
    "remark" text,
    "modified" datetime,
    "disabled" numeric,
    "disable_index" numeric,
    "enable_sign" numeric,
    "seed_policy" text DEFAULT "inherit",
    "order_by" text,
    "order_direction" text,
    "extract_folder" text,
    "web_proxy" numeric,
    "webdav_policy" text,
    "proxy_range" numeric,
    "down_proxy_url" text,
    "disable_proxy_sign" numeric,
    CONSTRAINT "uni_{$p}storages_mount_path" UNIQUE ("mount_path")
);
SQL);
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS "{$p}setting_items" (
    "key" text,
    "value" text,
    "help" text,
    "type" text,
    "options" text,
    "group" integer,
    "flag" integer,
    "index" integer,
    PRIMARY KEY ("key")
);
SQL);
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS "{$p}meta" (
    "id" integer PRIMARY KEY AUTOINCREMENT,
    "path" text,
    "read_users" text,
    "read_users_sub" numeric,
    "write_users" text,
    "write_users_sub" numeric,
    "password" text,
    "p_sub" numeric,
    "write" numeric,
    "w_sub" numeric,
    "hide" text,
    "h_sub" numeric,
    "readme" text,
    "r_sub" numeric,
    "header" text,
    "header_sub" numeric,
    CONSTRAINT "uni_{$p}meta_path" UNIQUE ("path")
);
SQL);
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS "{$p}sharing_dbs" (
    "id" varchar(64),
    "files_raw" text,
    "expires" datetime,
    "pwd" text,
    "accessed" integer,
    "max_accessed" integer,
    "creator_id" integer,
    "disabled" numeric,
    "remark" text,
    "readme" text,
    "header" text,
    "order_by" text,
    "order_direction" text,
    "extract_folder" text,
    PRIMARY KEY ("id")
);
SQL);
        // Additive table for the PHP port's background task queue. The Go
        // OpenList keeps tasks in memory (with x_task_items persistence) and
        // ignores unknown tables, so this does not affect data compatibility.
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS "{$p}php_tasks" (
    "id" varchar(32) PRIMARY KEY,
    "type" text,
    "name" text,
    "creator_id" integer,
    "state" text,
    "status" text,
    "progress" real DEFAULT 0,
    "total_bytes" integer DEFAULT 0,
    "error" text,
    "payload" text,
    "created_at" integer,
    "start_time" integer,
    "end_time" integer
);
CREATE INDEX IF NOT EXISTS "idx_{$p}php_tasks_type_state" ON "{$p}php_tasks"("type", "state");
SQL);
    }

    // ---------------------------------------------------------------------
    // Settings
    // ---------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    public function allSettings(): array
    {
        $rows = $this->pdo->query('SELECT * FROM ' . $this->table('setting_items') . ' ORDER BY "index" ASC')->fetchAll();
        return array_map(fn (array $r) => self::normalizeSetting($r), $rows);
    }

    /** @return array<string,array<string,mixed>> keyed by setting key */
    public function settingsMap(): array
    {
        $map = [];
        foreach ($this->allSettings() as $item) {
            $map[(string) $item['key']] = $item;
        }
        return $map;
    }

    /** @return array<int,array<string,mixed>> */
    public function settingsByGroups(array $groups): array
    {
        if ($groups === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($groups), '?'));
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('setting_items') . ' WHERE "group" IN (' . $in . ') ORDER BY "index" ASC');
        $stmt->execute(array_map('intval', $groups));
        return array_map(fn (array $r) => self::normalizeSetting($r), $stmt->fetchAll());
    }

    public function saveSetting(array $item): void
    {
        $cols = ['key', 'value', 'help', 'type', 'options', 'group', 'flag', 'index'];
        $sql = 'INSERT INTO ' . $this->table('setting_items') . ' ("key","value","help","type","options","group","flag","index") VALUES (?,?,?,?,?,?,?,?) '
            . 'ON CONFLICT("key") DO UPDATE SET "value"=excluded."value", "help"=excluded."help", "type"=excluded."type", '
            . '"options"=excluded."options", "group"=excluded."group", "flag"=excluded."flag", "index"=excluded."index"';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            (string) ($item['key'] ?? ''),
            (string) ($item['value'] ?? ''),
            (string) ($item['help'] ?? ''),
            (string) ($item['type'] ?? 'string'),
            (string) ($item['options'] ?? ''),
            (int) ($item['group'] ?? 0),
            (int) ($item['flag'] ?? 0),
            (int) ($item['index'] ?? 0),
        ]);
    }

    public function saveSettings(array $items): void
    {
        $this->pdo->beginTransaction();
        try {
            foreach ($items as $item) {
                $this->saveSetting($item);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function deleteSetting(string $key): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM ' . $this->table('setting_items') . ' WHERE "key" = ?');
        $stmt->execute([$key]);
    }

    private static function normalizeSetting(array $r): array
    {
        return [
            'key' => (string) ($r['key'] ?? ''),
            'value' => (string) ($r['value'] ?? ''),
            'help' => (string) ($r['help'] ?? ''),
            'type' => (string) ($r['type'] ?? 'string'),
            'options' => (string) ($r['options'] ?? ''),
            'group' => (int) ($r['group'] ?? 0),
            'flag' => (int) ($r['flag'] ?? 0),
            'index' => (int) ($r['index'] ?? 0),
        ];
    }

    // ---------------------------------------------------------------------
    // Users
    // ---------------------------------------------------------------------

    private static function normalizeUser(array $r): array
    {
        return [
            'id' => (int) ($r['id'] ?? 0),
            'username' => (string) ($r['username'] ?? ''),
            'pwd_hash' => (string) ($r['pwd_hash'] ?? ''),
            'pwd_ts' => (int) ($r['pwd_ts'] ?? 0),
            'salt' => (string) ($r['salt'] ?? ''),
            'password' => (string) ($r['password'] ?? ''),
            'base_path' => (string) ($r['base_path'] ?? '/'),
            'role' => (int) ($r['role'] ?? 0),
            'disabled' => (bool) ($r['disabled'] ?? false),
            'permission' => (int) ($r['permission'] ?? 0),
            'otp_secret' => (string) ($r['otp_secret'] ?? ''),
            'sso_id' => (string) ($r['sso_id'] ?? ''),
            'authn' => (string) ($r['authn'] ?? '[]'),
            'allow_ldap' => (bool) ($r['allow_ldap'] ?? true),
        ];
    }

    public function userByName(string $username): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('users') . ' WHERE "username" = ? LIMIT 1');
        $stmt->execute([$username]);
        $row = $stmt->fetch();
        return $row ? self::normalizeUser($row) : null;
    }

    public function userById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('users') . ' WHERE "id" = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? self::normalizeUser($row) : null;
    }

    public function userByRole(int $role): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('users') . ' WHERE "role" = ? ORDER BY "id" ASC LIMIT 1');
        $stmt->execute([$role]);
        $row = $stmt->fetch();
        return $row ? self::normalizeUser($row) : null;
    }

    /** @return array{0:array<int,array<string,mixed>>,1:int} */
    public function users(int $page, int $perPage): array
    {
        $total = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->table('users'))->fetchColumn();
        $offset = max(0, ($page - 1) * $perPage);
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('users') . ' ORDER BY "id" ASC LIMIT ? OFFSET ?');
        $stmt->bindValue(1, $perPage, PDO::PARAM_INT);
        $stmt->bindValue(2, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = array_map(fn (array $r) => self::normalizeUser($r), $stmt->fetchAll());
        return [$rows, $total];
    }

    public function createUser(array $u): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO ' . $this->table('users')
            . ' ("username","pwd_hash","pwd_ts","salt","password","base_path","role","disabled","permission","otp_secret","sso_id","authn","allow_ldap")'
            . ' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([
            $u['username'] ?? '',
            $u['pwd_hash'] ?? '',
            (int) ($u['pwd_ts'] ?? 0),
            $u['salt'] ?? '',
            $u['password'] ?? '',
            $u['base_path'] ?? '/',
            (int) ($u['role'] ?? 0),
            empty($u['disabled']) ? 0 : 1,
            (int) ($u['permission'] ?? 0),
            $u['otp_secret'] ?? '',
            $u['sso_id'] ?? '',
            $u['authn'] ?? '[]',
            array_key_exists('allow_ldap', $u) && !$u['allow_ldap'] ? 0 : 1,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function updateUser(array $u): void
    {
        $stmt = $this->pdo->prepare('UPDATE ' . $this->table('users') . ' SET "username"=?, "pwd_hash"=?, "pwd_ts"=?, "salt"=?, "password"=?, "base_path"=?, "role"=?, "disabled"=?, "permission"=?, "otp_secret"=?, "sso_id"=?, "authn"=?, "allow_ldap"=? WHERE "id"=?');
        $stmt->execute([
            $u['username'] ?? '',
            $u['pwd_hash'] ?? '',
            (int) ($u['pwd_ts'] ?? 0),
            $u['salt'] ?? '',
            $u['password'] ?? '',
            $u['base_path'] ?? '/',
            (int) ($u['role'] ?? 0),
            empty($u['disabled']) ? 0 : 1,
            (int) ($u['permission'] ?? 0),
            $u['otp_secret'] ?? '',
            $u['sso_id'] ?? '',
            $u['authn'] ?? '[]',
            array_key_exists('allow_ldap', $u) && !$u['allow_ldap'] ? 0 : 1,
            (int) ($u['id'] ?? 0),
        ]);
    }

    public function deleteUser(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM ' . $this->table('users') . ' WHERE "id" = ?');
        $stmt->execute([$id]);
    }

    // ---------------------------------------------------------------------
    // Storages
    // ---------------------------------------------------------------------

    public static function normalizeStorage(array $r): array
    {
        return [
            'id' => (int) ($r['id'] ?? 0),
            'mount_path' => (string) ($r['mount_path'] ?? '/'),
            'order' => (int) ($r['order'] ?? 0),
            'driver' => (string) ($r['driver'] ?? ''),
            'cache_expiration' => (int) ($r['cache_expiration'] ?? 0),
            'custom_cache_policies' => (string) ($r['custom_cache_policies'] ?? ''),
            'status' => (string) ($r['status'] ?? ''),
            'addition' => (string) ($r['addition'] ?? '{}'),
            'remark' => (string) ($r['remark'] ?? ''),
            'modified' => (string) ($r['modified'] ?? ''),
            'disabled' => (bool) ($r['disabled'] ?? false),
            'disable_index' => (bool) ($r['disable_index'] ?? false),
            'enable_sign' => (bool) ($r['enable_sign'] ?? false),
            'seed_policy' => (string) ($r['seed_policy'] ?? 'inherit'),
            'order_by' => (string) ($r['order_by'] ?? ''),
            'order_direction' => (string) ($r['order_direction'] ?? ''),
            'extract_folder' => (string) ($r['extract_folder'] ?? ''),
            'web_proxy' => (bool) ($r['web_proxy'] ?? false),
            'webdav_policy' => (string) ($r['webdav_policy'] ?? ''),
            'proxy_range' => (bool) ($r['proxy_range'] ?? false),
            'down_proxy_url' => (string) ($r['down_proxy_url'] ?? ''),
            'disable_proxy_sign' => (bool) ($r['disable_proxy_sign'] ?? false),
        ];
    }

    /** @return array{0:array<int,array<string,mixed>>,1:int} */
    public function storages(int $page, int $perPage): array
    {
        $total = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->table('storages'))->fetchColumn();
        $offset = max(0, ($page - 1) * $perPage);
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('storages') . ' ORDER BY "order" ASC, "id" ASC LIMIT ? OFFSET ?');
        $stmt->bindValue(1, $perPage, PDO::PARAM_INT);
        $stmt->bindValue(2, $offset, PDO::PARAM_INT);
        $stmt->execute();
        return [array_map([self::class, 'normalizeStorage'], $stmt->fetchAll()), $total];
    }

    /** @return array<int,array<string,mixed>> */
    public function enabledStorages(): array
    {
        $rows = $this->pdo->query('SELECT * FROM ' . $this->table('storages') . ' WHERE "disabled" = 0 OR "disabled" IS NULL ORDER BY "order" ASC, "id" ASC')->fetchAll();
        return array_map([self::class, 'normalizeStorage'], $rows);
    }

    public function storageById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('storages') . ' WHERE "id" = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? self::normalizeStorage($row) : null;
    }

    public function storageByMountPath(string $mountPath): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('storages') . ' WHERE "mount_path" = ? LIMIT 1');
        $stmt->execute([$mountPath]);
        $row = $stmt->fetch();
        return $row ? self::normalizeStorage($row) : null;
    }

    public function createStorage(array $s): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO ' . $this->table('storages')
            . ' ("mount_path","order","driver","cache_expiration","custom_cache_policies","status","addition","remark","modified","disabled","disable_index","enable_sign","seed_policy","order_by","order_direction","extract_folder","web_proxy","webdav_policy","proxy_range","down_proxy_url","disable_proxy_sign")'
            . ' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute($this->storageParams($s));
        return (int) $this->pdo->lastInsertId();
    }

    public function updateStorage(array $s): void
    {
        $stmt = $this->pdo->prepare('UPDATE ' . $this->table('storages') . ' SET "mount_path"=?,"order"=?,"driver"=?,"cache_expiration"=?,"custom_cache_policies"=?,"status"=?,"addition"=?,"remark"=?,"modified"=?,"disabled"=?,"disable_index"=?,"enable_sign"=?,"seed_policy"=?,"order_by"=?,"order_direction"=?,"extract_folder"=?,"web_proxy"=?,"webdav_policy"=?,"proxy_range"=?,"down_proxy_url"=?,"disable_proxy_sign"=? WHERE "id"=?');
        $params = $this->storageParams($s);
        $params[] = (int) ($s['id'] ?? 0);
        $stmt->execute($params);
    }

    private function storageParams(array $s): array
    {
        return [
            (string) ($s['mount_path'] ?? '/'),
            (int) ($s['order'] ?? 0),
            (string) ($s['driver'] ?? ''),
            (int) ($s['cache_expiration'] ?? 0),
            (string) ($s['custom_cache_policies'] ?? ''),
            (string) ($s['status'] ?? ''),
            is_string($s['addition'] ?? null) ? $s['addition'] : json_encode($s['addition'] ?? []),
            (string) ($s['remark'] ?? ''),
            (string) ($s['modified'] ?? ''),
            empty($s['disabled']) ? 0 : 1,
            empty($s['disable_index']) ? 0 : 1,
            empty($s['enable_sign']) ? 0 : 1,
            (string) ($s['seed_policy'] ?? 'inherit'),
            (string) ($s['order_by'] ?? ''),
            (string) ($s['order_direction'] ?? ''),
            (string) ($s['extract_folder'] ?? ''),
            empty($s['web_proxy']) ? 0 : 1,
            (string) ($s['webdav_policy'] ?? ''),
            empty($s['proxy_range']) ? 0 : 1,
            (string) ($s['down_proxy_url'] ?? ''),
            empty($s['disable_proxy_sign']) ? 0 : 1,
        ];
    }

    public function deleteStorage(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM ' . $this->table('storages') . ' WHERE "id" = ?');
        $stmt->execute([$id]);
    }

    public function setStorageStatus(int $id, string $status): void
    {
        $stmt = $this->pdo->prepare('UPDATE ' . $this->table('storages') . ' SET "status" = ? WHERE "id" = ?');
        $stmt->execute([$status, $id]);
    }

    // ---------------------------------------------------------------------
    // Metas
    // ---------------------------------------------------------------------

    public static function normalizeMeta(array $r): array
    {
        $list = static function (mixed $v): array {
            if (is_string($v) && $v !== '') {
                $d = json_decode($v, true);
                return is_array($d) ? array_values(array_map('intval', $d)) : [];
            }
            return [];
        };
        return [
            'id' => (int) ($r['id'] ?? 0),
            'path' => (string) ($r['path'] ?? ''),
            'read_users' => $list($r['read_users'] ?? '[]'),
            'read_users_sub' => (bool) ($r['read_users_sub'] ?? false),
            'write_users' => $list($r['write_users'] ?? '[]'),
            'write_users_sub' => (bool) ($r['write_users_sub'] ?? false),
            'password' => (string) ($r['password'] ?? ''),
            'p_sub' => (bool) ($r['p_sub'] ?? false),
            'write' => (bool) ($r['write'] ?? false),
            'w_sub' => (bool) ($r['w_sub'] ?? false),
            'hide' => (string) ($r['hide'] ?? ''),
            'h_sub' => (bool) ($r['h_sub'] ?? false),
            'readme' => (string) ($r['readme'] ?? ''),
            'r_sub' => (bool) ($r['r_sub'] ?? false),
            'header' => (string) ($r['header'] ?? ''),
            'header_sub' => (bool) ($r['header_sub'] ?? false),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    public function metas(): array
    {
        $rows = $this->pdo->query('SELECT * FROM ' . $this->table('meta') . ' ORDER BY "id" ASC')->fetchAll();
        return array_map([self::class, 'normalizeMeta'], $rows);
    }

    public function metaById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('meta') . ' WHERE "id" = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? self::normalizeMeta($row) : null;
    }

    public function metaByPath(string $path): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('meta') . ' WHERE "path" = ? LIMIT 1');
        $stmt->execute([$path]);
        $row = $stmt->fetch();
        return $row ? self::normalizeMeta($row) : null;
    }

    public function saveMeta(array $m): int
    {
        $params = [
            (string) ($m['path'] ?? '/'),
            json_encode(array_values(array_map('intval', $m['read_users'] ?? []))),
            empty($m['read_users_sub']) ? 0 : 1,
            json_encode(array_values(array_map('intval', $m['write_users'] ?? []))),
            empty($m['write_users_sub']) ? 0 : 1,
            (string) ($m['password'] ?? ''),
            empty($m['p_sub']) ? 0 : 1,
            empty($m['write']) ? 0 : 1,
            empty($m['w_sub']) ? 0 : 1,
            (string) ($m['hide'] ?? ''),
            empty($m['h_sub']) ? 0 : 1,
            (string) ($m['readme'] ?? ''),
            empty($m['r_sub']) ? 0 : 1,
            (string) ($m['header'] ?? ''),
            empty($m['header_sub']) ? 0 : 1,
        ];
        $id = (int) ($m['id'] ?? 0);
        if ($id > 0) {
            $stmt = $this->pdo->prepare('UPDATE ' . $this->table('meta') . ' SET "path"=?,"read_users"=?,"read_users_sub"=?,"write_users"=?,"write_users_sub"=?,"password"=?,"p_sub"=?,"write"=?,"w_sub"=?,"hide"=?,"h_sub"=?,"readme"=?,"r_sub"=?,"header"=?,"header_sub"=? WHERE "id"=?');
            $params[] = $id;
            $stmt->execute($params);
            return $id;
        }
        $stmt = $this->pdo->prepare('INSERT INTO ' . $this->table('meta') . ' ("path","read_users","read_users_sub","write_users","write_users_sub","password","p_sub","write","w_sub","hide","h_sub","readme","r_sub","header","header_sub") VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute($params);
        return (int) $this->pdo->lastInsertId();
    }

    public function deleteMeta(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM ' . $this->table('meta') . ' WHERE "id" = ?');
        $stmt->execute([$id]);
    }

    // ---------------------------------------------------------------------
    // Sharings
    // ---------------------------------------------------------------------

    public function findSharing(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('sharing_dbs') . ' WHERE "id" = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** @return array<int,array<string,mixed>> */
    public function sharingsByCreator(int $creatorId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('sharing_dbs') . ' WHERE "creator_id" = ? ORDER BY "id" ASC');
        $stmt->execute([$creatorId]);
        return $stmt->fetchAll();
    }

    public function insertSharing(array $s): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO ' . $this->table('sharing_dbs') . ' ("id","files_raw","expires","pwd","accessed","max_accessed","creator_id","disabled","remark","readme","header","order_by","order_direction","extract_folder") VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([
            (string) ($s['id'] ?? ''),
            (string) ($s['files_raw'] ?? '[]'),
            $s['expires'] ?? null,
            (string) ($s['pwd'] ?? ''),
            (int) ($s['accessed'] ?? 0),
            (int) ($s['max_accessed'] ?? 0),
            (int) ($s['creator_id'] ?? 0),
            empty($s['disabled']) ? 0 : 1,
            (string) ($s['remark'] ?? ''),
            (string) ($s['readme'] ?? ''),
            (string) ($s['header'] ?? ''),
            (string) ($s['order_by'] ?? ''),
            (string) ($s['order_direction'] ?? ''),
            (string) ($s['extract_folder'] ?? ''),
        ]);
    }

    public function updateSharing(array $s): void
    {
        $stmt = $this->pdo->prepare('UPDATE ' . $this->table('sharing_dbs') . ' SET "files_raw"=?,"expires"=?,"pwd"=?,"accessed"=?,"max_accessed"=?,"disabled"=?,"remark"=?,"readme"=?,"header"=?,"order_by"=?,"order_direction"=?,"extract_folder"=? WHERE "id"=?');
        $stmt->execute([
            (string) ($s['files_raw'] ?? '[]'),
            $s['expires'] ?? null,
            (string) ($s['pwd'] ?? ''),
            (int) ($s['accessed'] ?? 0),
            (int) ($s['max_accessed'] ?? 0),
            empty($s['disabled']) ? 0 : 1,
            (string) ($s['remark'] ?? ''),
            (string) ($s['readme'] ?? ''),
            (string) ($s['header'] ?? ''),
            (string) ($s['order_by'] ?? ''),
            (string) ($s['order_direction'] ?? ''),
            (string) ($s['extract_folder'] ?? ''),
            (string) ($s['id'] ?? ''),
        ]);
    }

    public function deleteSharing(string $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM ' . $this->table('sharing_dbs') . ' WHERE "id" = ?');
        $stmt->execute([$id]);
    }

    /** @return array{0:array<int,array<string,mixed>>,1:int} */
    public function sharingsPage(int $page, int $perPage, ?int $creatorId = null): array
    {
        $where = $creatorId !== null ? ' WHERE "creator_id" = ?' : '';
        $params = $creatorId !== null ? [$creatorId] : [];
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->table('sharing_dbs') . $where);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $offset = max(0, ($page - 1) * $perPage);
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('sharing_dbs') . $where . ' ORDER BY "id" ASC LIMIT ? OFFSET ?');
        $i = 1;
        foreach ($params as $p) {
            $stmt->bindValue($i++, $p, PDO::PARAM_INT);
        }
        $stmt->bindValue($i++, $perPage, PDO::PARAM_INT);
        $stmt->bindValue($i, $offset, PDO::PARAM_INT);
        $stmt->execute();
        return [$stmt->fetchAll(), $total];
    }

    /** Atomically take one access slot; returns false when the limit is already reached. */
    public function incrementSharingAccessed(string $id): bool
    {
        $stmt = $this->pdo->prepare('UPDATE ' . $this->table('sharing_dbs') . ' SET "accessed" = COALESCE("accessed", 0) + 1 WHERE "id" = ? AND ("max_accessed" IS NULL OR "max_accessed" <= 0 OR "accessed" < "max_accessed")');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    public function renameSharingId(string $oldId, string $newId): void
    {
        $stmt = $this->pdo->prepare('UPDATE ' . $this->table('sharing_dbs') . ' SET "id" = ? WHERE "id" = ?');
        $stmt->execute([$newId, $oldId]);
    }

    // ---------------------------------------------------------------------
    // Background tasks (PHP port extension: x_php_tasks)
    // ---------------------------------------------------------------------

    private static function normalizeTask(array $r): array
    {
        return [
            'id' => (string) ($r['id'] ?? ''),
            'type' => (string) ($r['type'] ?? ''),
            'name' => (string) ($r['name'] ?? ''),
            'creator_id' => (int) ($r['creator_id'] ?? 0),
            'state' => (string) ($r['state'] ?? 'pending'),
            'status' => (string) ($r['status'] ?? ''),
            'progress' => (float) ($r['progress'] ?? 0),
            'total_bytes' => (int) ($r['total_bytes'] ?? 0),
            'error' => (string) ($r['error'] ?? ''),
            'payload' => (string) ($r['payload'] ?? '{}'),
            'created_at' => (int) ($r['created_at'] ?? 0),
            'start_time' => $r['start_time'] !== null ? (int) $r['start_time'] : null,
            'end_time' => $r['end_time'] !== null ? (int) $r['end_time'] : null,
        ];
    }

    public function createTask(array $t): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO ' . $this->table('php_tasks') . ' ("id","type","name","creator_id","state","status","progress","total_bytes","error","payload","created_at","start_time","end_time") VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([
            (string) $t['id'],
            (string) $t['type'],
            (string) $t['name'],
            (int) ($t['creator_id'] ?? 0),
            (string) ($t['state'] ?? 'pending'),
            (string) ($t['status'] ?? ''),
            (float) ($t['progress'] ?? 0),
            (int) ($t['total_bytes'] ?? 0),
            (string) ($t['error'] ?? ''),
            is_string($t['payload'] ?? null) ? $t['payload'] : json_encode($t['payload'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            (int) ($t['created_at'] ?? time()),
            $t['start_time'] ?? null,
            $t['end_time'] ?? null,
        ]);
    }

    public function taskById(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('php_tasks') . ' WHERE "id" = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? self::normalizeTask($row) : null;
    }

    /** @return array<int,array<string,mixed>> */
    public function tasksByType(string $type, ?int $creatorId, ?array $states = null): array
    {
        $sql = 'SELECT * FROM ' . $this->table('php_tasks') . ' WHERE "type" = ?';
        $params = [$type];
        if ($creatorId !== null) {
            $sql .= ' AND "creator_id" = ?';
            $params[] = $creatorId;
        }
        if ($states !== null && $states !== []) {
            $sql .= ' AND "state" IN (' . implode(',', array_fill(0, count($states), '?')) . ')';
            foreach ($states as $s) {
                $params[] = (string) $s;
            }
        }
        $sql .= ' ORDER BY "created_at" ASC, rowid ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map([self::class, 'normalizeTask'], $stmt->fetchAll());
    }

    /** @param array<string,mixed> $fields */
    public function updateTask(string $id, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        $allowed = ['state', 'status', 'progress', 'total_bytes', 'error', 'payload', 'start_time', 'end_time'];
        $sets = [];
        $params = [];
        foreach ($fields as $k => $v) {
            if (in_array($k, $allowed, true)) {
                $sets[] = '"' . $k . '" = ?';
                $params[] = $v;
            }
        }
        if ($sets === []) {
            return;
        }
        $params[] = $id;
        $stmt = $this->pdo->prepare('UPDATE ' . $this->table('php_tasks') . ' SET ' . implode(', ', $sets) . ' WHERE "id" = ?');
        $stmt->execute($params);
    }

    public function deleteTask(string $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM ' . $this->table('php_tasks') . ' WHERE "id" = ?');
        $stmt->execute([$id]);
    }

    /** @param array<int,string> $states */
    public function deleteTasksByCondition(string $type, ?int $creatorId, array $states): int
    {
        $sql = 'DELETE FROM ' . $this->table('php_tasks') . ' WHERE "type" = ? AND "state" IN (' . implode(',', array_fill(0, count($states), '?')) . ')';
        $params = array_merge([$type], array_values($states));
        if ($creatorId !== null) {
            $sql .= ' AND "creator_id" = ?';
            $params[] = $creatorId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /**
     * Atomically claim the oldest pending task (sets it to running).
     *
     * @return array<string,mixed>|null
     */
    public function claimNextPendingTask(): ?array
    {
        $pdo = $this->pdo;
        $table = $this->table('php_tasks');
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $row = $pdo->query('SELECT * FROM ' . $table . " WHERE \"state\" = 'pending' ORDER BY \"created_at\" ASC, rowid ASC LIMIT 1")->fetch();
            if (!$row) {
                $pdo->exec('COMMIT');
                return null;
            }
            $now = time();
            $upd = $pdo->prepare('UPDATE ' . $table . " SET \"state\" = 'running', \"start_time\" = ?, \"end_time\" = NULL, \"error\" = '' WHERE \"id\" = ? AND \"state\" = 'pending'");
            $upd->execute([$now, $row['id']]);
            $pdo->exec('COMMIT');
            $row['state'] = 'running';
            $row['start_time'] = $now;
            $row['end_time'] = null;
            $row['error'] = '';
            return self::normalizeTask($row);
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            throw $e;
        }
    }
}
