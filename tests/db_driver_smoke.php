<?php

declare(strict_types=1);

/**
 * MySQL / PostgreSQL dialect-translation layer tests + SQLite Store regression.
 * Self-contained, no database server required.
 *
 * Usage: php tests/db_driver_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\Support\Config;
use OpenList\Support\PluginStore;
use OpenList\Support\SqlCompatPdo;
use OpenList\Support\Store;

$passed = 0;
$failed = 0;
function dbck(bool $cond, string $label, mixed $debug = null): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS  $label\n";
    } else {
        $failed++;
        echo "  FAIL  $label\n";
        if ($debug !== null) {
            echo '        ' . (is_string($debug) ? $debug : json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n";
        }
    }
}

function dbrm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? dbrm($p) : @unlink($p);
    }
    @rmdir($dir);
}

function dbtx(string $sql, string $dialect): string
{
    return SqlCompatPdo::translate($sql, $dialect);
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-dbdriver-' . bin2hex(random_bytes(4));
$dataDir = $tmp . '/data';
mkdir($dataDir, 0777, true);
$oldDataEnv = getenv('OPENLIST_DATA');
putenv('OPENLIST_DATA=' . $dataDir);

try {
    echo "== Config normalization & DSN ==\n";
    dbck(Config::normalizeDatabaseType('sqlite') === 'sqlite3'
        && Config::normalizeDatabaseType('SQLite3') === 'sqlite3'
        && Config::normalizeDatabaseType('mysql') === 'mysql'
        && Config::normalizeDatabaseType('MariaDB') === 'mysql'
        && Config::normalizeDatabaseType('postgres') === 'postgres'
        && Config::normalizeDatabaseType('PostgreSQL') === 'postgres'
        && Config::normalizeDatabaseType('pgsql') === 'postgres', 'Config::normalizeDatabaseType maps aliases');
    dbck(Store::normalizeDatabaseType('mariadb') === 'mysql'
        && Store::normalizeDatabaseType('pgsql') === 'postgres'
        && Store::normalizeDatabaseType('sqlite') === 'sqlite3', 'Store::normalizeDatabaseType delegates');

    dbck(Store::buildDsn('sqlite3', ['db_file' => '/tmp/a.db']) === 'sqlite:/tmp/a.db', 'SQLite DSN builder');
    dbck(Store::buildDsn('mysql', ['host' => 'db.local', 'port' => 3307, 'name' => 'openlist'])
        === 'mysql:host=db.local;port=3307;dbname=openlist;charset=utf8mb4', 'MySQL DSN builder');
    dbck(Store::buildDsn('mariadb', ['host' => 'h', 'port' => 0, 'name' => 'n'])
        === 'mysql:host=h;port=3306;dbname=n;charset=utf8mb4', 'MariaDB alias + default port DSN builder');
    dbck(Store::buildDsn('mysql', ['dsn' => 'mysql:unix_socket=/run/mysql.sock;dbname=x', 'host' => 'ignored', 'name' => 'ignored'])
        === 'mysql:unix_socket=/run/mysql.sock;dbname=x', 'MySQL custom DSN wins');
    dbck(Store::buildDsn('postgres', ['host' => 'pg.local', 'port' => 5433, 'name' => 'openlist', 'ssl_mode' => 'require'])
        === 'pgsql:host=pg.local;port=5433;dbname=openlist;sslmode=require', 'PostgreSQL DSN builder with sslmode');
    dbck(Store::buildDsn('pgsql', ['host' => 'h', 'port' => 0, 'name' => 'n'])
        === 'pgsql:host=h;port=5432;dbname=n', 'PostgreSQL alias + default port DSN builder');
    dbck(Store::buildDsn('postgres', ['dsn' => 'pgsql:host=custom;dbname=x', 'host' => 'ignored'])
        === 'pgsql:host=custom;dbname=x', 'PostgreSQL custom DSN wins');

    // Non-SQLite Config::load must not resolve or create a local dbPath.
    $mysqlData = $tmp . '/mysql_data';
    mkdir($mysqlData, 0777, true);
    file_put_contents($mysqlData . '/config.json', json_encode([
        'database' => [
            'type' => 'MariaDB',
            'host' => 'db.example',
            'port' => 3307,
            'user' => 'ol',
            'password' => 'secret',
            'name' => 'openlist',
            'db_file' => 'should-not-be-created.db',
            'table_prefix' => 't_',
            'ssl_mode' => 'disable',
            'dsn' => '',
        ],
        'log' => ['enable' => false, 'name' => $mysqlData . '/log/log.log'],
    ], JSON_PRETTY_PRINT));
    putenv('OPENLIST_DATA=' . $mysqlData);
    $mcfg = Config::load($root);
    dbck($mcfg->databaseType === 'mysql' && $mcfg->dbPath === ''
        && $mcfg->dbHost === 'db.example' && $mcfg->dbPort === 3307 && $mcfg->dbUser === 'ol'
        && $mcfg->dbPassword === 'secret' && $mcfg->dbName === 'openlist'
        && $mcfg->dbSslMode === 'disable' && $mcfg->dbDsn === '' && $mcfg->tablePrefix === 't_',
        'Config::load keeps mysql connection fields and leaves dbPath empty', [
            'type' => $mcfg->databaseType, 'dbPath' => $mcfg->dbPath,
        ]);
    dbck(!is_file($mysqlData . '/should-not-be-created.db'), 'mysql config does not create local db_file');
    $mDesc = Store::describeConfig($mcfg);
    dbck($mDesc['dialect'] === 'mysql' && $mDesc['driver'] === 'mysql'
        && $mDesc['dsn'] === 'mysql:host=db.example;port=3307;dbname=openlist;charset=utf8mb4'
        && $mDesc['host'] === 'db.example' && $mDesc['database'] === 'openlist' && $mDesc['user'] === 'ol'
        && !str_contains(json_encode($mDesc), 'secret'), 'Store::describeConfig describes mysql safely', $mDesc);

    $pgData = $tmp . '/pg_data';
    mkdir($pgData, 0777, true);
    file_put_contents($pgData . '/config.json', json_encode([
        'database' => [
            'type' => 'PostgreSQL',
            'host' => 'pg.example',
            'port' => 5433,
            'user' => 'ol',
            'password' => 'secret',
            'name' => 'openlist',
            'ssl_mode' => 'require',
            'table_prefix' => 'x_',
            'dsn' => '',
        ],
        'log' => ['enable' => false, 'name' => $pgData . '/log/log.log'],
    ], JSON_PRETTY_PRINT));
    putenv('OPENLIST_DATA=' . $pgData);
    $pcfg = Config::load($root);
    dbck($pcfg->databaseType === 'postgres' && $pcfg->dbPath === '' && $pcfg->dbSslMode === 'require'
        && Store::describeConfig($pcfg)['dsn'] === 'pgsql:host=pg.example;port=5433;dbname=openlist;sslmode=require',
        'Config::load resolves PostgreSQL fields and DSN', Store::describeConfig($pcfg));

    putenv('OPENLIST_DATA=' . $dataDir);

    echo "== SQLite Store regression ==\n";
    $cfg = Config::load($root);
    dbck($cfg->databaseType === 'sqlite3' && $cfg->dbPath !== '' && str_ends_with($cfg->dbPath, 'data.db'),
        'default Config resolves sqlite3 dbPath', $cfg->dbPath);
    $store = new Store($cfg);
    dbck($store->pdo() instanceof PDO && $store->pdo() instanceof SqlCompatPdo, 'Store::pdo returns PDO subclass');
    dbck($store->dialect() === 'sqlite3' && $store->dsn() === 'sqlite:' . $cfg->dbPath, 'Store dialect/dsn accessors');
    $desc = $store->describeConnection();
    dbck($desc['dialect'] === 'sqlite3' && $desc['driver'] === 'sqlite'
        && $desc['dsn'] === 'sqlite:' . $cfg->dbPath && $desc['table_prefix'] === 'x_',
        'Store::describeConnection on SQLite', $desc);
    dbck(dbtx('SELECT sqlite_version()', 'sqlite3') === 'SELECT sqlite_version()'
        && dbtx('BEGIN IMMEDIATE', 'sqlite3') === 'BEGIN IMMEDIATE', 'SQLite translation is identity');

    // Settings
    $store->saveSetting(['key' => 'site_title', 'value' => 'A', 'type' => 'string', 'group' => 1, 'flag' => 0, 'index' => 2]);
    $store->saveSetting(['key' => 'site_title', 'value' => 'B', 'type' => 'string', 'group' => 1, 'flag' => 0, 'index' => 2]);
    $store->saveSettings([
        ['key' => 'k1', 'value' => 'v1', 'type' => 'string', 'group' => 2, 'flag' => 0, 'index' => 0],
        ['key' => 'k2', 'value' => 'v2', 'type' => 'string', 'group' => 2, 'flag' => 0, 'index' => 1],
    ]);
    $map = $store->settingsMap();
    dbck(($map['site_title']['value'] ?? '') === 'B' && ($map['k1']['value'] ?? '') === 'v1'
        && ($map['k2']['value'] ?? '') === 'v2', 'settings upsert/saveSettings/settingsMap');
    dbck(count($store->settingsByGroups([2])) === 2, 'settingsByGroups filters by group');
    $store->deleteSetting('k2');
    dbck(!isset($store->settingsMap()['k2']), 'deleteSetting');

    // Users
    $uid = $store->createUser([
        'username' => 'alice', 'pwd_hash' => 'hash', 'pwd_ts' => 123, 'salt' => 's',
        'password' => 'p', 'base_path' => '/alice', 'role' => 1, 'disabled' => false,
        'permission' => 7, 'otp_secret' => '', 'sso_id' => '', 'authn' => '[]', 'allow_ldap' => true,
    ]);
    $u = $store->userByName('alice');
    dbck($uid > 0 && is_array($u) && $u['id'] === $uid && $u['role'] === 1 && $u['base_path'] === '/alice'
        && $u['allow_ldap'] === true, 'createUser/userByName');
    $u['role'] = 0;
    $u['allow_ldap'] = false;
    $store->updateUser($u);
    $u2 = $store->userById($uid);
    dbck(is_array($u2) && $u2['role'] === 0 && $u2['allow_ldap'] === false, 'updateUser/userById');
    [$userRows, $userTotal] = $store->users(1, 10);
    dbck($userTotal === 1 && count($userRows) === 1 && $userRows[0]['username'] === 'alice', 'users pagination');
    $store->deleteUser($uid);
    dbck($store->userById($uid) === null, 'deleteUser');

    // Storages
    $sid = $store->createStorage([
        'mount_path' => '/local', 'order' => 1, 'driver' => 'Local', 'cache_expiration' => 30,
        'status' => 'work', 'addition' => ['root_folder_path' => $root], 'remark' => '', 'modified' => '',
        'disabled' => false, 'disable_index' => false, 'enable_sign' => false, 'seed_policy' => 'inherit',
        'order_by' => 'name', 'order_direction' => 'asc', 'extract_folder' => '',
    ]);
    $st = $store->storageByMountPath('/local');
    dbck($sid > 0 && is_array($st) && $st['id'] === $sid && $st['driver'] === 'Local'
        && $st['addition'] === '{"root_folder_path":"' . addslashes($root) . '"}'
        && count($store->enabledStorages()) === 1, 'createStorage/storageByMountPath/enabledStorages', $st);
    $st['remark'] = 'updated';
    $store->updateStorage($st);
    $store->setStorageStatus($sid, 'disabled');
    $st2 = $store->storageById($sid);
    dbck(is_array($st2) && $st2['remark'] === 'updated' && $st2['status'] === 'disabled', 'updateStorage/setStorageStatus');
    [$storageRows, $storageTotal] = $store->storages(1, 10);
    dbck($storageTotal === 1 && count($storageRows) === 1, 'storages pagination');
    $store->deleteStorage($sid);
    dbck($store->storageById($sid) === null, 'deleteStorage');

    // Metas
    $mid = $store->saveMeta([
        'path' => '/docs', 'read_users' => [1, 2], 'read_users_sub' => true,
        'write_users' => [], 'write_users_sub' => false, 'password' => '', 'p_sub' => false,
        'write' => true, 'w_sub' => false, 'hide' => '', 'h_sub' => false, 'readme' => 'hi',
        'r_sub' => true, 'header' => '', 'header_sub' => false,
    ]);
    $meta = $store->metaByPath('/docs');
    dbck($mid > 0 && is_array($meta) && $meta['id'] === $mid && $meta['read_users'] === [1, 2]
        && $meta['write'] === true && $meta['r_sub'] === true, 'saveMeta/metaByPath');
    $meta['readme'] = 'updated';
    $store->saveMeta($meta);
    dbck(($store->metaById($mid)['readme'] ?? '') === 'updated' && count($store->metas()) === 1, 'update meta/metaById');
    $store->deleteMeta($mid);
    dbck($store->metaById($mid) === null, 'deleteMeta');

    // Sharings
    $store->insertSharing([
        'id' => 'share1', 'files_raw' => '["/a"]', 'expires' => null, 'pwd' => '', 'accessed' => 0,
        'max_accessed' => 2, 'creator_id' => 1, 'disabled' => false, 'remark' => '', 'readme' => '',
        'header' => '', 'order_by' => '', 'order_direction' => '', 'extract_folder' => '',
    ]);
    dbck(($store->findSharing('share1')['id'] ?? '') === 'share1', 'insertSharing/findSharing');
    dbck($store->incrementSharingAccessed('share1') === true && $store->incrementSharingAccessed('share1') === true
        && $store->incrementSharingAccessed('share1') === false, 'incrementSharingAccessed limit');
    $sh = $store->findSharing('share1');
    $sh['remark'] = 'edited';
    $store->updateSharing($sh);
    $store->renameSharingId('share1', 'share2');
    dbck(($store->findSharing('share2')['remark'] ?? '') === 'edited' && $store->findSharing('share1') === null,
        'updateSharing/renameSharingId');
    [$shareRows, $shareTotal] = $store->sharingsPage(1, 10, 1);
    dbck($shareTotal === 1 && count($shareRows) === 1 && count($store->sharingsByCreator(1)) === 1, 'sharingsPage/sharingsByCreator');
    $store->deleteSharing('share2');
    dbck($store->findSharing('share2') === null, 'deleteSharing');

    // Tasks
    $store->createTask(['id' => 't1', 'type' => 'upload', 'name' => 'first', 'creator_id' => 1, 'state' => 'pending', 'payload' => ['a' => 1], 'created_at' => 100]);
    $store->createTask(['id' => 't2', 'type' => 'upload', 'name' => 'second', 'creator_id' => 1, 'state' => 'pending', 'payload' => [], 'created_at' => 101]);
    $claimed = $store->claimNextPendingTask();
    dbck(is_array($claimed) && $claimed['id'] === 't1' && $claimed['state'] === 'running' && is_int($claimed['start_time']),
        'claimNextPendingTask claims oldest pending', $claimed);
    $store->updateTask('t1', ['progress' => 0.5, 'status' => 'working']);
    $t1 = $store->taskById('t1');
    dbck(is_array($t1) && abs($t1['progress'] - 0.5) < 0.0001 && $t1['status'] === 'working', 'updateTask/taskById');
    dbck(count($store->tasksByType('upload', 1, ['running'])) === 1, 'tasksByType filters state');
    $deleted = $store->deleteTasksByCondition('upload', 1, ['running']);
    dbck($deleted === 1 && $store->taskById('t1') === null && $store->taskById('t2') !== null, 'deleteTasksByCondition');
    $store->deleteTask('t2');
    dbck($store->taskById('t2') === null, 'deleteTask');

    // PluginStore additive table (uses ORDER BY rowid)
    $plugins = new PluginStore($store);
    $plugins->install(['id' => 'p1', 'name' => 'Plugin One', 'version' => '1.2.3']);
    $plugins->install(['id' => 'p2', 'name' => 'Plugin Two']);
    $all = $plugins->all();
    dbck(array_column($all, 'id') === ['p1', 'p2'] && ($plugins->get('p1')['name'] ?? '') === 'Plugin One',
        'PluginStore additive table works on SQLite', $all);
    $plugins->delete('p1');
    dbck(array_column($plugins->all(true), 'id') === ['p2'], 'PluginStore delete/toggle query');

    echo "== SQL translation: MySQL ==\n";
    $createUsers = <<<'SQL'
CREATE TABLE IF NOT EXISTS "x_users" (
    "id" integer PRIMARY KEY AUTOINCREMENT,
    "username" text,
    "role" integer,
    "allow_ldap" numeric DEFAULT true,
    "seed_policy" text DEFAULT "inherit",
    CONSTRAINT "uni_x_users_username" UNIQUE ("username")
)
SQL;
    $my = dbtx($createUsers, 'mysql');
    dbck(str_contains($my, 'AUTO_INCREMENT PRIMARY KEY') && !str_contains(strtoupper($my), 'AUTOINCREMENT')
        && stripos($my, 'varchar(512)') !== false
        && stripos($my, '"seed_policy" LONGTEXT') !== false
        && !str_contains($my, "DEFAULT 'inherit'") && str_contains($my, 'DEFAULT "inherit"') === false,
        'MySQL: CREATE TABLE AUTOINCREMENT/TEXT unique/LONGTEXT literal default dropped', $my);

    $myPlugins = dbtx('CREATE TABLE IF NOT EXISTS "x_plugins" ("id" TEXT PRIMARY KEY, "name" TEXT DEFAULT \'\', "script_content" TEXT DEFAULT \'\', "style_content" TEXT DEFAULT \'\', "enabled" INTEGER DEFAULT 1)', 'mysql');
    dbck(stripos($myPlugins, '"id" VARCHAR(512) PRIMARY KEY') !== false
        && preg_match('/"script_content"\s+LONGTEXT/i', $myPlugins) === 1
        && preg_match('/"style_content"\s+LONGTEXT/i', $myPlugins) === 1
        && stripos($myPlugins, 'VARCHAR(255)') === false
        && stripos($myPlugins, 'TEXT DEFAULT') === false,
        'MySQL: plugin script/style TEXT DEFAULT become LONGTEXT without bounded VARCHAR', $myPlugins);
    $myMedia = dbtx('CREATE TABLE IF NOT EXISTS "x_media_items" ("id" integer PRIMARY KEY AUTOINCREMENT, "title" TEXT DEFAULT \'\', "description" TEXT DEFAULT \'\', "poster" TEXT DEFAULT \'\', "plot" TEXT DEFAULT \'\', "full_path" TEXT NOT NULL UNIQUE)', 'mysql');
    dbck(preg_match('/"poster"\s+LONGTEXT/i', $myMedia) === 1
        && preg_match('/"plot"\s+LONGTEXT/i', $myMedia) === 1
        && preg_match('/"description"\s+LONGTEXT/i', $myMedia) === 1
        && preg_match('/"full_path"\s+VARCHAR\(512\)\s+NOT NULL UNIQUE/i', $myMedia) === 1
        && stripos($myMedia, 'VARCHAR(255)') === false
        && stripos($myMedia, 'TEXT DEFAULT') === false,
        'MySQL: media poster/plot/description become LONGTEXT while unique full_path stays bounded', $myMedia);
    $myIndexedDefault = dbtx('CREATE TABLE IF NOT EXISTS "x_short" ("id" TEXT PRIMARY KEY, "slug" TEXT DEFAULT \'x\' UNIQUE)', 'mysql');
    dbck(preg_match('/"id"\s+VARCHAR\(512\)\s+PRIMARY KEY/i', $myIndexedDefault) === 1
        && preg_match('/"slug"\s+VARCHAR\(512\)\s+DEFAULT \'x\' UNIQUE/i', $myIndexedDefault) === 1
        && stripos($myIndexedDefault, 'LONGTEXT') === false,
        'MySQL: indexed TEXT columns with defaults stay bounded VARCHAR', $myIndexedDefault);
    dbck(dbtx('ALTER TABLE "x_media_items" ADD COLUMN "plot" TEXT DEFAULT \'\'', 'mysql')
        === 'ALTER TABLE "x_media_items" ADD COLUMN "plot" LONGTEXT', 'MySQL: ALTER TABLE TEXT DEFAULT -> LONGTEXT with default dropped');
    dbck(dbtx('ALTER TABLE "x_media_items" ADD COLUMN "poster" TEXT NOT NULL DEFAULT \'\'', 'mysql')
        === 'ALTER TABLE "x_media_items" ADD COLUMN "poster" LONGTEXT NOT NULL', 'MySQL: ALTER TABLE TEXT NOT NULL DEFAULT -> LONGTEXT NOT NULL');
    dbck(dbtx('CREATE INDEX IF NOT EXISTS "idx_x_plugins_name" ON "x_plugins"("name")', 'mysql')
        === 'CREATE INDEX "idx_x_plugins_name" ON "x_plugins"("name")', 'MySQL: CREATE INDEX IF NOT EXISTS strips clause');
    $myIndexWithSchema = SqlCompatPdo::translate(
        'CREATE INDEX IF NOT EXISTS "idx_x_media_app_keys_prefix" ON "x_media_app_keys"("prefix")',
        'mysql',
        ['x_media_app_keys' => ['prefix' => 'text']]
    );
    dbck($myIndexWithSchema === 'CREATE INDEX "idx_x_media_app_keys_prefix" ON "x_media_app_keys"("prefix"(191))',
        'MySQL: CREATE INDEX on known TEXT column adds prefix length', $myIndexWithSchema);

    $myReplace = dbtx('INSERT OR REPLACE INTO "x_media_items" ("id","file_name","full_path") VALUES (?,?,?)', 'mysql');
    dbck($myReplace === 'REPLACE INTO "x_media_items" ("id","file_name","full_path") VALUES (?,?,?)', 'MySQL: INSERT OR REPLACE -> REPLACE INTO', $myReplace);

    $myUpsert = dbtx('INSERT INTO "x_setting_items" ("key","value","help") VALUES (?,?,?) ON CONFLICT("key") DO UPDATE SET "value"=excluded."value", "help"=excluded."help"', 'mysql');
    dbck(str_contains($myUpsert, 'ON DUPLICATE KEY UPDATE')
        && str_contains($myUpsert, '`value`=VALUES(`value`)')
        && str_contains($myUpsert, '`help`=VALUES(`help`)')
        && !str_contains($myUpsert, 'ON CONFLICT') && !str_contains($myUpsert, 'excluded'),
        'MySQL: ON CONFLICT DO UPDATE -> ON DUPLICATE KEY UPDATE', $myUpsert);
    $myDoNothing = dbtx('INSERT INTO "x_t" ("key","value") VALUES (?,?) ON CONFLICT("key") DO NOTHING', 'mysql');
    dbck($myDoNothing === 'INSERT INTO "x_t" ("key","value") VALUES (?,?) ON DUPLICATE KEY UPDATE `key`=`key`',
        'MySQL: ON CONFLICT DO NOTHING -> no-op duplicate update', $myDoNothing);

    dbck(dbtx('BEGIN IMMEDIATE', 'mysql') === 'START TRANSACTION', 'MySQL: BEGIN IMMEDIATE -> START TRANSACTION');
    $myPragma = dbtx('PRAGMA table_info("x_media_items")', 'mysql');
    dbck(str_contains($myPragma, 'information_schema.columns') && str_contains($myPragma, 'table_schema = DATABASE()')
        && str_contains($myPragma, "table_name = 'x_media_items'") && stripos($myPragma, 'AS name') !== false
        && !str_contains(strtoupper($myPragma), 'PRAGMA'), 'MySQL: PRAGMA table_info -> information_schema', $myPragma);
    $myTableInfo = dbtx("PRAGMA table_info('x_media_items')", 'mysql');
    dbck(str_contains($myTableInfo, "table_name = 'x_media_items'"), 'MySQL: PRAGMA table_info single-quoted argument');

    $sm = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?";
    $mySm = dbtx($sm, 'mysql');
    dbck(str_contains($mySm, 'information_schema.tables') && str_contains($mySm, 'DATABASE()')
        && !str_contains($mySm, 'sqlite_master') && str_contains($mySm, "WHERE type = 'table' AND name = ?"),
        'MySQL: sqlite_master -> information_schema.tables', $mySm);
    $mySm1 = dbtx("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'x_users'", 'mysql');
    dbck(str_contains($mySm1, 'information_schema.tables') && !str_contains($mySm1, 'sqlite_master'), 'MySQL: SELECT 1 FROM sqlite_master', $mySm1);

    dbck(dbtx('SELECT sqlite_version() AS v', 'mysql') === 'SELECT VERSION() AS v', 'MySQL: sqlite_version -> VERSION');
    $myCollate = dbtx('SELECT * FROM "x_media_items" ORDER BY "title" COLLATE NOCASE ASC, "id" ASC', 'mysql');
    dbck(str_contains($myCollate, 'ORDER BY LOWER("title") ASC, "id" ASC')
        && stripos($myCollate, 'NOCASE') === false && stripos($myCollate, 'COLLATE') === false,
        'MySQL: COLLATE NOCASE -> LOWER()', $myCollate);
    dbck(stripos(dbtx('SELECT * FROM "x_media_items" WHERE "title" = ? COLLATE NOCASE', 'mysql'), 'NOCASE') === false,
        'MySQL: comparison COLLATE NOCASE removed');
    dbck(dbtx('SELECT * FROM "x_plugins" ORDER BY rowid ASC', 'mysql') === 'SELECT * FROM "x_plugins" ORDER BY "id" ASC',
        'MySQL: rowid -> "id"');

    $fts = 'CREATE VIRTUAL TABLE IF NOT EXISTS "x_php_search_index" USING fts5(parent, name, is_dir UNINDEXED, size UNINDEXED, tokenize=\'trigram\')';
    $myFts = dbtx($fts, 'mysql');
    dbck($myFts === 'CREATE TABLE IF NOT EXISTS "x_php_search_index" ("parent" TEXT, "name" TEXT, "is_dir" INTEGER, "size" INTEGER)',
        'MySQL: FTS5 virtual table -> plain table fallback', $myFts);

    echo "== SQL translation: PostgreSQL ==\n";
    $pg = dbtx($createUsers, 'postgres');
    dbck(str_contains($pg, 'SERIAL PRIMARY KEY') && stripos($pg, 'AUTOINCREMENT') === false
        && str_contains($pg, 'DEFAULT 1') && stripos($pg, 'DEFAULT true') === false
        && str_contains($pg, "DEFAULT 'inherit'") && str_contains($pg, '"username" text'),
        'PostgreSQL: CREATE TABLE AUTOINCREMENT -> SERIAL, DEFAULT true/literal', $pg);

    $pgPlugins = dbtx('CREATE TABLE IF NOT EXISTS "x_plugins" ("id" TEXT PRIMARY KEY, "name" TEXT DEFAULT \'\', "enabled" INTEGER DEFAULT 1)', 'postgres');
    dbck(str_contains($pgPlugins, '"id" TEXT PRIMARY KEY') && str_contains($pgPlugins, '"name" TEXT DEFAULT \'\''),
        'PostgreSQL: TEXT PRIMARY KEY / TEXT DEFAULT kept', $pgPlugins);
    dbck(dbtx('CREATE INDEX IF NOT EXISTS "idx_x" ON "x_t"("a")', 'postgres')
        === 'CREATE INDEX IF NOT EXISTS "idx_x" ON "x_t"("a")', 'PostgreSQL: CREATE INDEX IF NOT EXISTS kept');

    $pgReplace = dbtx('INSERT OR REPLACE INTO "x_media_items" ("id","file_name","full_path") VALUES (?,?,?)', 'postgres');
    dbck(str_starts_with($pgReplace, 'INSERT INTO "x_media_items"')
        && str_contains($pgReplace, 'ON CONFLICT ("id") DO UPDATE SET')
        && str_contains($pgReplace, '"file_name"=excluded."file_name"')
        && str_contains($pgReplace, '"full_path"=excluded."full_path"')
        && !str_contains($pgReplace, '"id"=excluded."id"'),
        'PostgreSQL: INSERT OR REPLACE -> INSERT ... ON CONFLICT ("id") DO UPDATE', $pgReplace);
    $pgReplaceNoId = dbtx('INSERT OR REPLACE INTO "x_kv" ("k","v") VALUES (?,?)', 'postgres');
    dbck(str_contains($pgReplaceNoId, 'ON CONFLICT DO NOTHING'), 'PostgreSQL: INSERT OR REPLACE without id uses DO NOTHING', $pgReplaceNoId);

    $pgUpsertIn = 'INSERT INTO "x_setting_items" ("key","value","help") VALUES (?,?,?) ON CONFLICT("key") DO UPDATE SET "value"=excluded."value", "help"=excluded."help"';
    dbck(dbtx($pgUpsertIn, 'postgres') === $pgUpsertIn, 'PostgreSQL: ON CONFLICT DO UPDATE unchanged');
    dbck(dbtx('BEGIN IMMEDIATE', 'postgres') === 'BEGIN', 'PostgreSQL: BEGIN IMMEDIATE -> BEGIN');
    $pgPragma = dbtx('PRAGMA table_info("x_media_items")', 'postgres');
    dbck(str_contains($pgPragma, 'information_schema.columns') && str_contains($pgPragma, 'current_schema()')
        && str_contains($pgPragma, "table_name = 'x_media_items'") && stripos($pgPragma, 'AS name') !== false
        && !str_contains(strtoupper($pgPragma), 'PRAGMA'), 'PostgreSQL: PRAGMA table_info -> information_schema', $pgPragma);

    $pgSm = dbtx($sm, 'postgres');
    dbck(str_contains($pgSm, 'information_schema.tables') && str_contains($pgSm, 'current_schema()')
        && !str_contains($pgSm, 'sqlite_master'), 'PostgreSQL: sqlite_master -> information_schema.tables', $pgSm);
    dbck(dbtx('SELECT sqlite_version() AS v', 'postgres') === "SELECT current_setting('server_version') AS v",
        'PostgreSQL: sqlite_version -> current_setting(server_version)');
    $pgCollate = dbtx('SELECT * FROM "x_media_items" ORDER BY "title" COLLATE NOCASE ASC, "id" ASC', 'postgres');
    dbck(str_contains($pgCollate, 'ORDER BY LOWER("title") ASC')
        && stripos($pgCollate, 'NOCASE') === false && stripos($pgCollate, 'COLLATE') === false,
        'PostgreSQL: COLLATE NOCASE -> LOWER()', $pgCollate);
    dbck(dbtx('SELECT * FROM "x_plugins" ORDER BY rowid ASC', 'postgres') === 'SELECT * FROM "x_plugins" ORDER BY "id" ASC',
        'PostgreSQL: rowid -> "id"');
    $pgFts = dbtx($fts, 'postgres');
    dbck($pgFts === 'CREATE TABLE IF NOT EXISTS "x_php_search_index" ("parent" TEXT, "name" TEXT, "is_dir" INTEGER, "size" INTEGER)',
        'PostgreSQL: FTS5 virtual table -> plain table fallback', $pgFts);

    // Multi-statement DDL (Store initSchema php_tasks block).
    $multi = 'CREATE TABLE IF NOT EXISTS "x_php_tasks" ("id" varchar(32) PRIMARY KEY, "type" text, "state" text); CREATE INDEX IF NOT EXISTS "idx_x_php_tasks_type_state" ON "x_php_tasks"("type", "state")';
    $myMulti = dbtx($multi, 'mysql');
    dbck(str_contains($myMulti, 'CREATE TABLE IF NOT EXISTS "x_php_tasks"')
        && str_contains($myMulti, 'CREATE INDEX "idx_x_php_tasks_type_state"')
        && !str_contains($myMulti, 'IF NOT EXISTS "idx_'), 'MySQL: multi-statement DDL translated as separate statements', $myMulti);
    $pgMulti = dbtx($multi, 'postgres');
    dbck(str_contains($pgMulti, 'CREATE TABLE IF NOT EXISTS "x_php_tasks"')
        && str_contains($pgMulti, 'CREATE INDEX IF NOT EXISTS "idx_x_php_tasks_type_state"'),
        'PostgreSQL: multi-statement DDL translated', $pgMulti);

    echo "== Missing extension handling ==\n";
    $makeCfg = static function (string $type, string $name): Config {
        $c = new Config();
        $c->projectRoot = dirname(__DIR__);
        $c->dataDir = sys_get_temp_dir();
        $c->configFile = sys_get_temp_dir() . '/unused-config.json';
        $c->distDir = '';
        $c->tempDir = sys_get_temp_dir();
        $c->tablePrefix = 'x_';
        $c->dbPath = '';
        $c->databaseType = $type;
        $c->data = ['database' => [
            'type' => $type, 'host' => '127.0.0.1', 'port' => 1, 'user' => 'u',
            'password' => 'p', 'name' => $name, 'db_file' => 'unused.db',
            'table_prefix' => 'x_', 'ssl_mode' => '', 'dsn' => '',
        ]];
        return $c;
    };
    foreach ([['mysql', 'pdo_mysql'], ['postgres', 'pdo_pgsql']] as [$type, $ext]) {
        $threw = false;
        $msg = '';
        try {
            new Store($makeCfg($type, 'openlist_test'));
        } catch (\RuntimeException $e) {
            $threw = true;
            $msg = $e->getMessage();
        }
        if (!extension_loaded($ext)) {
            dbck($threw && str_contains($msg, $ext) && str_contains($msg, $type),
                "$type without $ext throws clear RuntimeException", $msg);
        } else {
            dbck($threw && (str_contains($msg, 'connect') || str_contains($msg, $type) || str_contains(strtolower($type), 'postgres') || stripos($msg, 'mysql') !== false || stripos($msg, 'postgres') !== false),
                "$type connection failure is wrapped in RuntimeException", $msg);
        }
    }

    echo "\nResult: $passed passed, $failed failed\n";
} finally {
    unset($plugins, $store, $cfg, $mcfg, $pcfg, $mDesc);
    gc_collect_cycles();
    if ($oldDataEnv === false) {
        putenv('OPENLIST_DATA');
    } else {
        putenv('OPENLIST_DATA=' . $oldDataEnv);
    }
    dbrm($tmp);
}
exit($failed === 0 ? 0 : 1);
