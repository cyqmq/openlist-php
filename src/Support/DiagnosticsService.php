<?php

declare(strict_types=1);

namespace OpenList\Support;

use OpenList\App;

/**
 * PHP-specific debug / diagnostic profile collector.
 *
 * Inspired by OpenList-Worker's /api/debug/info, but tailored to the PHP port:
 * SAPI, extensions, limits, OPcache, writable paths, external tools, SQLite
 * state, task/plugin/MCP/token-refresh summaries. Secrets are never included.
 */
final class DiagnosticsService
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    public static function isoNow(): string
    {
        $now = microtime(true);
        $ms = (int) floor(($now - floor($now)) * 1000);
        return gmdate('Y-m-d\TH:i:s') . sprintf('.%03dZ', $ms);
    }

    public static function runtimeString(): string
    {
        return 'PHP ' . PHP_VERSION . ' (' . PHP_SAPI . '; ' . PHP_OS_FAMILY . ')';
    }

    /** Worker-compatible store status map (no paths or secrets). */
    public function storeStatus(): array
    {
        $connected = true;
        $error = null;
        $serverVersion = null;
        $dbSize = null;
        $dialect = $this->app->store->dialect();
        $driver = SqlDialect::driverName($dialect);
        $platform = $driver;
        try {
            $pdo = $this->app->store->pdo();
            $versionSql = match ($dialect) {
                SqlDialect::MYSQL => 'SELECT VERSION() AS v',
                SqlDialect::POSTGRES => "SELECT current_setting('server_version') AS v",
                default => 'SELECT sqlite_version() AS v',
            };
            $row = $pdo->query($versionSql)->fetch();
            if (is_array($row)) {
                $serverVersion = (string) ($row['v'] ?? '');
            } elseif (is_string($row)) {
                $serverVersion = $row;
            }
            if ($serverVersion === '') {
                $serverVersion = null;
            }
            $pdo->query('SELECT 1');
            if ($dialect === SqlDialect::SQLITE) {
                clearstatcache(true, $this->app->config->dbPath);
                $size = @filesize($this->app->config->dbPath);
                $dbSize = $size !== false ? (int) $size : null;
            }
        } catch (\Throwable $e) {
            $connected = false;
            $error = $e->getMessage();
        }
        return [
            'driver' => $driver,
            'dialect' => $dialect,
            'format' => 'sql',
            'available' => $connected,
            'connected' => $connected,
            'persistent' => true,
            'mode' => $connected ? $platform : 'unavailable',
            'platform' => $platform,
            'error' => $error,
            'sqlite_version' => $dialect === SqlDialect::SQLITE ? $serverVersion : null,
            'server_version' => $serverVersion,
            'db_size_bytes' => $dbSize,
            'table_prefix' => $this->app->config->tablePrefix,
        ];
    }

    /** Public-safe PHP summary; full detail only in admin diagnostics. */
    public function phpSummary(): array
    {
        $opcache = extension_loaded('Zend OPcache');
        if ($opcache && function_exists('opcache_get_status')) {
            $st = @opcache_get_status(false);
            if (is_array($st)) {
                $opcache = !empty($st['opcache_enabled']);
            }
        }
        return [
            'version' => PHP_VERSION,
            'version_id' => PHP_VERSION_ID,
            'sapi' => PHP_SAPI,
            'os' => PHP_OS,
            'os_family' => PHP_OS_FAMILY,
            'int_size' => PHP_INT_SIZE,
            'timezone' => date_default_timezone_get(),
            'memory_usage' => memory_get_usage(true),
            'memory_peak' => memory_get_peak_usage(true),
            'memory_limit' => (string) ini_get('memory_limit'),
            'max_execution_time' => (string) ini_get('max_execution_time'),
            'post_max_size' => (string) ini_get('post_max_size'),
            'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
            'opcache_enabled' => $opcache,
        ];
    }

    /** @return array<string,bool> required extension => loaded */
    public function requiredExtensions(): array
    {
        $out = [];
        $dialect = SqlDialect::normalize($this->app->store->dialect());
        $exts = ['pdo', SqlDialect::extension($dialect), 'json'];
        foreach (array_unique($exts) as $ext) {
            $out[$ext] = extension_loaded($ext);
        }
        return $out;
    }

    /** @return array<string,bool> recommended extension => loaded */
    public function recommendedExtensions(): array
    {
        $out = [];
        foreach (['curl', 'openssl', 'bcmath', 'fileinfo', 'mbstring', 'zip', 'gd', 'intl', 'sodium'] as $ext) {
            $out[$ext] = extension_loaded($ext);
        }
        return $out;
    }

    public function phpDetails(): array
    {
        $data = $this->phpSummary();
        $loaded = get_loaded_extensions();
        sort($loaded, SORT_STRING);
        $opcache = ['loaded' => extension_loaded('Zend OPcache'), 'enabled' => false];
        if ($opcache['loaded'] && function_exists('opcache_get_status')) {
            $st = @opcache_get_status(false);
            if (is_array($st)) {
                $opcache['enabled'] = !empty($st['opcache_enabled']);
                $mem = $st['memory_usage'] ?? [];
                if (is_array($mem)) {
                    $opcache['used_memory'] = (int) ($mem['used_memory'] ?? 0);
                    $opcache['free_memory'] = (int) ($mem['free_memory'] ?? 0);
                    $opcache['wasted_memory'] = (int) ($mem['wasted_memory'] ?? 0);
                }
                $stats = $st['opcache_statistics'] ?? [];
                if (is_array($stats)) {
                    $opcache['cached_scripts'] = (int) ($stats['cached_scripts'] ?? 0);
                    $opcache['hits'] = (int) ($stats['hits'] ?? 0);
                    $opcache['misses'] = (int) ($stats['misses'] ?? 0);
                }
            }
        }
        $data['architecture'] = php_uname('m') ?: '';
        $data['max_input_time'] = (string) ini_get('max_input_time');
        $data['max_input_vars'] = (string) ini_get('max_input_vars');
        $data['max_file_uploads'] = (string) ini_get('max_file_uploads');
        $data['default_socket_timeout'] = (string) ini_get('default_socket_timeout');
        $data['display_errors'] = (string) ini_get('display_errors');
        $data['error_reporting'] = error_reporting();
        $data['ini_loaded_file'] = php_ini_loaded_file() ?: null;
        $data['extensions'] = [
            'count' => count($loaded),
            'loaded' => $loaded,
            'required' => $this->requiredExtensions(),
            'recommended' => $this->recommendedExtensions(),
        ];
        $data['opcache'] = $opcache;
        return $data;
    }

    public function capabilities(): array
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $isEnabled = static function (string $fn) use ($disabled): bool {
            return function_exists($fn) && !in_array($fn, $disabled, true);
        };
        return [
            'curl' => extension_loaded('curl'),
            'openssl' => extension_loaded('openssl'),
            'gd' => extension_loaded('gd'),
            'zip' => class_exists(\ZipArchive::class),
            'bcmath' => extension_loaded('bcmath'),
            'exif' => extension_loaded('exif'),
            'pcntl' => extension_loaded('pcntl'),
            'sqlite' => extension_loaded('pdo_sqlite'),
            'pdo_mysql' => extension_loaded('pdo_mysql'),
            'pdo_pgsql' => extension_loaded('pdo_pgsql'),
            'proc_open' => $isEnabled('proc_open'),
            'popen' => $isEnabled('popen'),
            'exec' => $isEnabled('exec'),
            'shell_exec' => $isEnabled('shell_exec'),
            'allow_url_fopen' => (bool) ini_get('allow_url_fopen'),
            'xdebug' => extension_loaded('xdebug'),
            'ffi' => extension_loaded('FFI'),
        ];
    }

    private function pathInfo(string $path, bool $isDir = false): array
    {
        $exists = $isDir ? is_dir($path) : is_file($path);
        $writable = $exists ? @is_writable($path) : false;
        if (!$exists) {
            $parent = dirname($path);
            $writable = is_dir($parent) ? @is_writable($parent) : false;
        }
        return [
            'path' => $path,
            'exists' => $exists,
            'readable' => $exists ? @is_readable($path) : false,
            'writable' => $writable,
        ];
    }

    public function paths(): array
    {
        $cfg = $this->app->config;
        $logFile = $cfg->logFile !== '' ? $cfg->logFile : ($cfg->dataDir . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'log.log');
        $free = @disk_free_space($cfg->dataDir);
        $total = @disk_total_space($cfg->dataDir);
        $out = [
            'project_root' => $this->pathInfo($cfg->projectRoot, true),
            'data_dir' => $this->pathInfo($cfg->dataDir, true),
            'config_file' => $this->pathInfo($cfg->configFile),
            'temp_dir' => $this->pathInfo($cfg->tempDir, true),
            'db_file' => $cfg->databaseType === SqlDialect::SQLITE
                ? $this->pathInfo($cfg->dbPath)
                : ['path' => '', 'exists' => false, 'readable' => false, 'writable' => false, 'remote' => true],
            'log_file' => $this->pathInfo($logFile),
            'dist_dir' => $this->pathInfo($cfg->distDir, true),
            'disk_free_bytes' => $free !== false ? (int) $free : null,
            'disk_total_bytes' => $total !== false ? (int) $total : null,
        ];
        return $out;
    }

    private static function findInPath(string $name): ?string
    {
        $name = trim($name, " \t\n\r\0\x0B\"'");
        if ($name === '') {
            return null;
        }
        if (is_file($name)) {
            return $name;
        }
        $pathEnv = getenv('PATH');
        if ($pathEnv === false || $pathEnv === '') {
            $pathEnv = (string) ($_SERVER['PATH'] ?? '');
        }
        $isWin = DIRECTORY_SEPARATOR === '\\';
        $names = [$name];
        if ($isWin && !str_contains(strtolower($name), '.exe')) {
            $names[] = $name . '.exe';
            $names[] = $name . '.bat';
            $names[] = $name . '.cmd';
        }
        foreach (array_filter(explode(PATH_SEPARATOR, $pathEnv), static fn (string $d): bool => $d !== '') as $dir) {
            foreach (array_unique($names) as $candidateName) {
                $candidate = rtrim($dir, "/\\") . DIRECTORY_SEPARATOR . $candidateName;
                if (is_file($candidate) && ($isWin || is_executable($candidate))) {
                    return $candidate;
                }
            }
        }
        return null;
    }

    public function tools(): array
    {
        $ffmpegSetting = (string) ($this->app->settings->get('transcode_ffmpeg_path', 'ffmpeg') ?: 'ffmpeg');
        $ffprobeSetting = (string) ($this->app->settings->get('transcode_ffprobe_path', 'ffprobe') ?: 'ffprobe');
        $ffmpeg = self::findInPath($ffmpegSetting);
        $ffprobe = self::findInPath($ffprobeSetting);
        $sevenZip = ExternalArchive::find7z();
        $unrar = ExternalArchive::findUnrar();
        return [
            'ffmpeg' => ['configured' => $ffmpegSetting, 'available' => $ffmpeg !== null, 'path' => $ffmpeg],
            'ffprobe' => ['configured' => $ffprobeSetting, 'available' => $ffprobe !== null, 'path' => $ffprobe],
            '7z' => ['available' => $sevenZip !== null, 'path' => $sevenZip],
            'unrar' => ['available' => $unrar !== null, 'path' => $unrar],
        ];
    }

    public function tableExists(string $name): bool
    {
        try {
            $pdo = $this->app->store->pdo();
            $table = $this->app->store->prefix() . $name;
            $dialect = SqlDialect::normalize($this->app->store->dialect());
            if ($dialect === SqlDialect::MYSQL) {
                $st = $pdo->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
            } elseif ($dialect === SqlDialect::POSTGRES) {
                $st = $pdo->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?');
            } else {
                $st = $pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?");
            }
            $st->execute([$table]);
            return $st->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    public function tableCount(string $name): ?int
    {
        if (!$this->tableExists($name)) {
            return null;
        }
        try {
            return (int) $this->app->store->pdo()->query('SELECT COUNT(*) FROM ' . $this->app->store->table($name))->fetchColumn();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Worker debug/info db_state fields plus PHP-port extras. */
    public function dbState(): array
    {
        $state = [
            'storages_count' => $this->tableCount('storages') ?? 0,
            'enabled_storages_count' => count($this->app->store->enabledStorages()),
            'users_count' => $this->tableCount('users') ?? 0,
            'metas_count' => $this->tableCount('meta') ?? 0,
            'settings_count' => $this->tableCount('setting_items') ?? 0,
            'shares_count' => $this->tableCount('sharing_dbs') ?? 0,
            'plugins_count' => $this->tableCount('plugins') ?? 0,
            'tasks_count' => $this->tableCount('php_tasks') ?? 0,
            'media_items_count' => $this->tableCount('media_items'),
            'media_scan_paths_count' => $this->tableCount('media_scan_paths'),
            'emby_devices_count' => $this->tableCount('emby_devices'),
            's3_versioned_objects' => null,
        ];
        try {
            $dir = $this->app->config->dataDir . DIRECTORY_SEPARATOR . 's3_versions';
            if (is_dir($dir)) {
                $n = 0;
                foreach (scandir($dir) ?: [] as $entry) {
                    if ($entry !== '.' && $entry !== '..' && is_dir($dir . DIRECTORY_SEPARATOR . $entry)) {
                        $n++;
                    }
                }
                $state['s3_versioned_objects'] = $n;
            }
        } catch (\Throwable) {
        }
        return $state;
    }

    public function taskSummary(): array
    {
        $out = ['total' => 0, 'by_state' => []];
        if (!$this->tableExists('php_tasks')) {
            return $out;
        }
        try {
            $rows = $this->app->store->pdo()->query(
                'SELECT "state", COUNT(*) AS "c" FROM ' . $this->app->store->table('php_tasks') . ' GROUP BY "state" ORDER BY "state"'
            )->fetchAll();
            foreach ($rows as $row) {
                $state = (string) ($row['state'] ?? '');
                $count = (int) ($row['c'] ?? 0);
                $out['by_state'][$state] = $count;
                $out['total'] += $count;
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    public function pluginSummary(): array
    {
        $out = ['total' => 0, 'enabled' => 0];
        if (!$this->tableExists('plugins')) {
            return $out;
        }
        try {
            $pdo = $this->app->store->pdo();
            $t = $this->app->store->table('plugins');
            $out['total'] = (int) $pdo->query('SELECT COUNT(*) FROM ' . $t)->fetchColumn();
            $out['enabled'] = (int) $pdo->query('SELECT COUNT(*) FROM ' . $t . ' WHERE "enabled" = 1')->fetchColumn();
        } catch (\Throwable) {
        }
        return $out;
    }

    public function auditSummary(): array
    {
        $file = $this->app->config->dataDir . DIRECTORY_SEPARATOR . 'audit_logs.ndjson';
        if (!is_file($file)) {
            return ['exists' => false, 'total' => 0, 'success' => 0, 'failure' => 0, 'size_bytes' => 0];
        }
        try {
            $stats = (new AuditLogStore($this->app->config))->stats();
            clearstatcache(true, $file);
            return [
                'exists' => true,
                'total' => (int) ($stats['total'] ?? 0),
                'success' => (int) ($stats['success'] ?? 0),
                'failure' => (int) ($stats['failure'] ?? 0),
                'unique_users' => (int) ($stats['uniqueUsers'] ?? 0),
                'size_bytes' => (int) (@filesize($file) ?: 0),
            ];
        } catch (\Throwable) {
            return ['exists' => true, 'total' => 0, 'success' => 0, 'failure' => 0, 'error' => 'failed to read audit log'];
        }
    }

    public function mcpSummary(): array
    {
        $cfg = $this->app->config->get('mcp', []);
        $enabled = is_array($cfg) && !empty($cfg['enable']);
        $out = [
            'enabled' => $enabled,
            'sessions_file_exists' => false,
            'sessions_total' => 0,
            'sessions_initialized' => 0,
            'subscriptions_total' => 0,
            'event_files' => 0,
        ];
        $sessionsFile = $this->app->config->dataDir . DIRECTORY_SEPARATOR . 'mcp_sessions.json';
        if (is_file($sessionsFile)) {
            $out['sessions_file_exists'] = true;
            $decoded = json_decode((string) @file_get_contents($sessionsFile), true);
            if (is_array($decoded)) {
                foreach ($decoded as $s) {
                    if (!is_array($s)) {
                        continue;
                    }
                    $out['sessions_total']++;
                    if (!empty($s['initialized'])) {
                        $out['sessions_initialized']++;
                    }
                    if (isset($s['subscriptions']) && is_array($s['subscriptions'])) {
                        $out['subscriptions_total'] += count($s['subscriptions']);
                    }
                }
            }
        }
        $eventsDir = $this->app->config->dataDir . DIRECTORY_SEPARATOR . 'mcp_events';
        if (is_dir($eventsDir)) {
            foreach (scandir($eventsDir) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..' && is_file($eventsDir . DIRECTORY_SEPARATOR . $entry)) {
                    $out['event_files']++;
                }
            }
        }
        return $out;
    }

    public function mediaSummary(): array
    {
        $out = ['enabled' => false, 'emby_enabled' => false, 'subsonic_enabled' => false, 'counts' => []];
        try {
            $out['enabled'] = $this->app->settings->getBool('media_enabled');
            $out['emby_enabled'] = $this->app->settings->getBool('media_emby_enabled');
            $out['subsonic_enabled'] = $this->app->settings->getBool('media_subsonic_enabled');
        } catch (\Throwable) {
        }
        if ($this->tableExists('media_items')) {
            try {
                $rows = $this->app->store->pdo()->query(
                    'SELECT "media_type", COUNT(*) AS "c" FROM ' . $this->app->store->table('media_items') . ' GROUP BY "media_type" ORDER BY "media_type"'
                )->fetchAll();
                foreach ($rows as $row) {
                    $out['counts'][(string) ($row['media_type'] ?? '')] = (int) ($row['c'] ?? 0);
                }
            } catch (\Throwable) {
            }
        }
        return $out;
    }

    /** Last result written by bin/refresh_tokens.php / TokenRefreshService. */
    public function lastTokenRefresh(): ?array
    {
        $file = $this->app->config->dataDir . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'token_refresh_last.json';
        if (!is_file($file)) {
            return null;
        }
        $decoded = json_decode((string) @file_get_contents($file), true);
        if (!is_array($decoded)) {
            return null;
        }
        $out = [
            'timestamp' => $decoded['timestamp'] ?? null,
            'refreshed' => (int) ($decoded['refreshed'] ?? 0),
            'failed' => (int) ($decoded['failed'] ?? 0),
            'total' => (int) ($decoded['total'] ?? 0),
            'results' => [],
        ];
        foreach ((array) ($decoded['results'] ?? []) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $out['results'][] = [
                'id' => (int) ($r['id'] ?? 0),
                'mount_path' => (string) ($r['mount_path'] ?? ''),
                'driver' => (string) ($r['driver'] ?? ''),
                'status' => (string) ($r['status'] ?? ''),
                'error' => isset($r['error']) ? (string) $r['error'] : null,
            ];
        }
        return $out;
    }

    public function configSummary(): array
    {
        $cfg = $this->app->config;
        $s3 = $cfg->get('s3', []);
        $mcp = $cfg->get('mcp', []);
        $meili = $cfg->get('meilisearch', []);
        return [
            'config_file_exists' => is_file($cfg->configFile),
            'jwt_secret_configured' => $cfg->jwtSecret() !== '',
            'site_url_configured' => $cfg->siteUrl() !== '',
            'database_type' => (string) ($cfg->data['database']['type'] ?? 'sqlite3'),
            'table_prefix' => $cfg->tablePrefix,
            'log_enabled' => (bool) ($cfg->data['log']['enable'] ?? true),
            's3_enabled' => is_array($s3) && !empty($s3['enable']),
            's3_port' => is_array($s3) ? (int) ($s3['port'] ?? 5246) : 5246,
            'mcp_enabled' => is_array($mcp) && !empty($mcp['enable']),
            'meilisearch_configured' => is_array($meili) && trim((string) ($meili['host'] ?? '')) !== '',
            'search_index' => $this->app->settings->get('search_index', 'none'),
            'auto_update_index' => $this->app->settings->getBool('auto_update_index'),
            'transcode_enabled' => $this->app->settings->getBool('transcode_enabled'),
            'link_cache_ttl' => $this->app->settings->getInt('link_cache_ttl', 0),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    public function issues(): array
    {
        $issues = [];
        $store = $this->storeStatus();
        if (empty($store['connected'])) {
            $dialect = (string) ($store['dialect'] ?? 'sqlite3');
            $ext = SqlDialect::extension($dialect);
            $issues[] = [
                'level' => 'error',
                'code' => 'DATABASE_UNAVAILABLE',
                'message' => ucfirst(SqlDialect::driverName($dialect)) . ' database is not reachable: ' . (string) ($store['error'] ?? 'unknown error'),
                'suggestion' => $dialect === SqlDialect::SQLITE
                    ? 'Check that the data directory is writable and pdo_sqlite is enabled.'
                    : 'Check the database connection settings and that ' . $ext . ' is enabled.',
            ];
        }
        foreach ($this->requiredExtensions() as $ext => $loaded) {
            if (!$loaded) {
                $issues[] = [
                    'level' => 'error',
                    'code' => 'EXTENSION_MISSING',
                    'message' => 'Required PHP extension is missing: ' . $ext,
                    'suggestion' => 'Enable the ' . $ext . ' extension in php.ini.',
                ];
            }
        }
        foreach ($this->recommendedExtensions() as $ext => $loaded) {
            if (!$loaded) {
                $issues[] = [
                    'level' => 'warning',
                    'code' => 'EXTENSION_RECOMMENDED_MISSING',
                    'message' => 'Recommended PHP extension is missing: ' . $ext,
                    'suggestion' => 'Install/enable ' . $ext . ' to unlock the related features.',
                ];
            }
        }
        $data = $this->pathInfo($this->app->config->dataDir, true);
        if (!is_dir($this->app->config->dataDir) || !$data['writable']) {
            $issues[] = [
                'level' => 'error',
                'code' => 'DATA_DIR_NOT_WRITABLE',
                'message' => 'Data directory is not writable.',
                'suggestion' => 'Grant write permission on the data directory to the PHP process user.',
            ];
        }
        $temp = $this->pathInfo($this->app->config->tempDir, true);
        if (!is_dir($this->app->config->tempDir) || !$temp['writable']) {
            $issues[] = [
                'level' => 'warning',
                'code' => 'TEMP_DIR_NOT_WRITABLE',
                'message' => 'Temporary directory is missing or not writable.',
                'suggestion' => 'Create the temp directory or grant write permission.',
            ];
        }
        if (trim($this->app->config->jwtSecret()) === '') {
            $issues[] = [
                'level' => 'warning',
                'code' => 'JWT_SECRET_MISSING',
                'message' => 'jwt_secret is empty.',
                'suggestion' => 'Set a random jwt_secret in config.json or OPENLIST_JWT_SECRET.',
            ];
        }
        $caps = $this->capabilities();
        if (!$caps['proc_open'] || !$caps['popen']) {
            $issues[] = [
                'level' => 'warning',
                'code' => 'PROCESS_FUNCTIONS_DISABLED',
                'message' => 'proc_open or popen is disabled.',
                'suggestion' => 'Background tasks, external archives and transcoding require proc_open/popen (or cron execution).',
            ];
        }
        return $issues;
    }

    public function diagnostics(): array
    {
        return [
            'timestamp' => self::isoNow(),
            'runtime' => self::runtimeString(),
            'runtime_type' => 'php',
            'php' => $this->phpDetails(),
            'capabilities' => $this->capabilities(),
            'paths' => $this->paths(),
            'tools' => $this->tools(),
            'store' => $this->storeStatus(),
            'db_state' => $this->dbState(),
            'config' => $this->configSummary(),
            'tasks' => $this->taskSummary(),
            'plugins' => $this->pluginSummary(),
            'audit' => $this->auditSummary(),
            'mcp' => $this->mcpSummary(),
            'media' => $this->mediaSummary(),
            'last_token_refresh' => $this->lastTokenRefresh(),
            'issues' => $this->issues(),
        ];
    }

    /** Tail the configured log file with best-effort secret redaction. */
    public function logTail(int $lines = 100): array
    {
        $lines = max(1, min(200, $lines));
        $cfg = $this->app->config;
        $file = $cfg->logFile !== '' ? $cfg->logFile : ($cfg->dataDir . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'log.log');
        $out = ['path' => $file, 'exists' => is_file($file), 'lines' => [], 'size_bytes' => 0, 'truncated' => false];
        if (!is_file($file)) {
            return $out;
        }
        clearstatcache(true, $file);
        $size = (int) (@filesize($file) ?: 0);
        $out['size_bytes'] = $size;
        $maxBytes = 128 * 1024;
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            return $out;
        }
        try {
            if ($size > $maxBytes) {
                @fseek($fh, -$maxBytes, SEEK_END);
                $out['truncated'] = true;
                @fgets($fh); // discard partial first line
            }
            $raw = (string) stream_get_contents($fh);
        } finally {
            fclose($fh);
        }
        $all = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $all = array_values(array_filter($all, static fn (string $l): bool => $l !== ''));
        $slice = array_slice($all, -$lines);
        if (count($all) > count($slice)) {
            $out['truncated'] = true;
        }
        foreach ($slice as $line) {
            $out['lines'][] = self::redactLine($line);
        }
        return $out;
    }

    public static function redactLine(string $line): string
    {
        $line = preg_replace('/\b(Bearer\s+)[A-Za-z0-9._~+\/-]+/i', '$1***', $line) ?? $line;
        $line = preg_replace('/\b(eyJ[A-Za-z0-9_-]{8,})\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/', '***JWT***', $line) ?? $line;
        $line = preg_replace('/\bolmp_[A-Za-z0-9_-]{8,}\b/', 'olmp_***', $line) ?? $line;
        $line = preg_replace('/((?:access_token|refresh_token|token|api[_-]?key|password|passwd|secret|cookie|authorization|sign)\s*[=:]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s&,;]+)/i', '$1***', $line) ?? $line;
        $line = preg_replace('/([?&](?:token|sign|api_key|password|secret)=)[^&\s]+/i', '$1***', $line) ?? $line;
        return $line;
    }
}
