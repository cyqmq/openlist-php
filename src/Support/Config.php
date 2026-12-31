<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * Port of internal/conf/config.go (the subset of config.json that is relevant
 * for the PHP port). It can read an existing OpenList data/config.json.
 */
final class Config
{
    public string $projectRoot;
    public string $dataDir;
    public string $configFile;
    /** @var array<string,mixed> */
    public array $data;
    public string $dbPath = '';
    public string $tablePrefix;
    public string $databaseType = 'sqlite3';
    public string $dbHost = '';
    public int $dbPort = 0;
    public string $dbUser = '';
    public string $dbPassword = '';
    public string $dbName = '';
    public string $dbSslMode = '';
    public string $dbDsn = '';
    public string $distDir;
    public string $tempDir;
    public string $logFile = '';
    public bool $created = false;

    /** Map configured database type aliases (sqlite/mariadb/pgsql/...) to a dialect. */
    public static function normalizeDatabaseType(string $type): string
    {
        return SqlDialect::normalize($type);
    }

    public static function load(?string $projectRoot = null): self
    {
        $cfg = new self();
        $cfg->projectRoot = $projectRoot ?: dirname(__DIR__, 2);
        $envData = getenv('OPENLIST_DATA');
        $cfg->dataDir = $envData !== false && $envData !== ''
            ? rtrim($envData, "/\\")
            : $cfg->projectRoot . DIRECTORY_SEPARATOR . 'data';
        if (!is_dir($cfg->dataDir) && !@mkdir($cfg->dataDir, 0777, true) && !is_dir($cfg->dataDir)) {
            throw new \RuntimeException('failed to create data dir: ' . $cfg->dataDir);
        }
        $cfg->dataDir = realpath($cfg->dataDir) ?: $cfg->dataDir;
        $cfg->configFile = $cfg->dataDir . DIRECTORY_SEPARATOR . 'config.json';
        $cfg->created = !is_file($cfg->configFile);
        if ($cfg->created) {
            $cfg->data = $cfg->defaults();
            // Store absolute paths like the Go OpenList does, so both
            // implementations can open the same data directory directly.
            $cfg->data['database']['db_file'] = $cfg->dataDir . DIRECTORY_SEPARATOR . 'data.db';
            $cfg->data['temp_dir'] = $cfg->dataDir . DIRECTORY_SEPARATOR . 'temp';
            $cfg->data['log']['name'] = $cfg->dataDir . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'log.log';
            $cfg->save();
        } else {
            $raw = (string) file_get_contents($cfg->configFile);
            if (str_starts_with($raw, "\xEF\xBB\xBF")) {
                $raw = substr($raw, 3); // tolerate UTF-8 BOM written by some Windows editors
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                throw new \RuntimeException('invalid config.json: ' . $cfg->configFile);
            }
            $cfg->data = array_replace_recursive($cfg->defaults(), $decoded);
        }
        $cfg->applyEnvOverrides();
        $cfg->resolvePaths();
        \OpenList\Support\Log::init($cfg);
        return $cfg;
    }

    /** @return array<string,mixed> */
    private function defaults(): array
    {
        return [
            'force' => false,
            'site_url' => '',
            'cdn' => '',
            'jwt_secret' => Util::randomString(16),
            'token_expires_in' => 48,
            'database' => [
                'type' => 'sqlite3',
                'host' => '',
                'port' => 0,
                'user' => '',
                'password' => '',
                'name' => '',
                'db_file' => 'data.db',
                'table_prefix' => 'x_',
                'ssl_mode' => '',
                'dsn' => '',
            ],
            'meilisearch' => ['host' => 'http://localhost:7700', 'api_key' => '', 'index' => 'openlist'],
            'scheme' => [
                'address' => '0.0.0.0',
                'http_port' => 5244,
                'https_port' => -1,
                'force_https' => false,
                'cert_file' => '',
                'key_file' => '',
                'unix_file' => '',
                'unix_file_perm' => '',
                'enable_h2c' => false,
                'enable_h3' => false,
            ],
            'temp_dir' => '',
            'bleve_dir' => '',
            'dist_dir' => '',
            'log' => [
                'enable' => true,
                'name' => 'log/log.log',
                'max_size' => 50,
                'max_backups' => 30,
                'max_age' => 28,
                'compress' => false,
                'filter' => [
                    'enable' => false,
                    'filters' => [
                        ['path' => '/ping'],
                        ['method' => 'HEAD'],
                        ['path' => '/dav/', 'method' => 'PROPFIND'],
                    ],
                ],
            ],
            'delayed_start' => 0,
            'auto_memory_limit' => 4,
            'min_free_memory' => 0,
            'max_block_limit' => 0,
            'max_connections' => 0,
            'max_concurrency' => 64,
            'tls_insecure_skip_verify' => false,
            'tasks' => [
                'download' => ['workers' => 5, 'max_retry' => 1, 'task_persistant' => false],
                'transfer' => ['workers' => 5, 'max_retry' => 2, 'task_persistant' => false],
                'upload' => ['workers' => 5, 'max_retry' => 0, 'task_persistant' => false],
                'copy' => ['workers' => 5, 'max_retry' => 2, 'task_persistant' => false],
                'move' => ['workers' => 5, 'max_retry' => 2, 'task_persistant' => false],
                'decompress' => ['workers' => 5, 'max_retry' => 2, 'task_persistant' => false],
                'decompress_upload' => ['workers' => 5, 'max_retry' => 0, 'task_persistant' => false],
                'allow_retry_canceled' => false,
            ],
            'cors' => [
                'allow_origins' => ['*'],
                'allow_methods' => ['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS', 'PATCH', 'HEAD'],
                'allow_headers' => ['*'],
            ],
            'last_launched_version' => '',
            'proxy_address' => '',
            's3' => ['enable' => false, 'port' => 5246, 'ssl' => false, 'multipart_ttl' => '24h'],
            'ftp' => [
                'enable' => false,
                'listen' => ':5221',
                'find_pasv_port_attempts' => 50,
                'active_transfer_port_non_20' => false,
                'idle_timeout' => 900,
                'connection_timeout' => 30,
                'disable_active_mode' => false,
                'default_transfer_binary' => false,
                'enable_active_conn_ip_check' => true,
                'enable_pasv_conn_ip_check' => true,
            ],
            'sftp' => ['enable' => false, 'listen' => ':5222'],
            'mcp' => ['enable' => false],
        ];
    }

    private function applyEnvOverrides(): void
    {
        // Mirrors the OPENLIST_* env mapping generated by Go struct tags in
        // internal/conf/config.go (nested envPrefix + field env).
        $map = [
            ['OPENLIST_FORCE', ['force'], 'bool'],
            ['OPENLIST_SITE_URL', ['site_url'], 'str'],
            ['OPENLIST_CDN', ['cdn'], 'str'],
            ['OPENLIST_JWT_SECRET', ['jwt_secret'], 'str'],
            ['OPENLIST_TOKEN_EXPIRES_IN', ['token_expires_in'], 'int'],
            ['OPENLIST_DB_TYPE', ['database', 'type'], 'str'],
            ['OPENLIST_DB_HOST', ['database', 'host'], 'str'],
            ['OPENLIST_DB_PORT', ['database', 'port'], 'int'],
            ['OPENLIST_DB_USER', ['database', 'user'], 'str'],
            ['OPENLIST_DB_PASS', ['database', 'password'], 'str'],
            ['OPENLIST_DB_NAME', ['database', 'name'], 'str'],
            ['OPENLIST_DB_FILE', ['database', 'db_file'], 'str'],
            ['OPENLIST_DB_TABLE_PREFIX', ['database', 'table_prefix'], 'str'],
            ['OPENLIST_DB_SSL_MODE', ['database', 'ssl_mode'], 'str'],
            ['OPENLIST_DB_DSN', ['database', 'dsn'], 'str'],
            ['OPENLIST_MEILISEARCH_HOST', ['meilisearch', 'host'], 'str'],
            ['OPENLIST_MEILISEARCH_API_KEY', ['meilisearch', 'api_key'], 'str'],
            ['OPENLIST_MEILISEARCH_INDEX', ['meilisearch', 'index'], 'str'],
            ['OPENLIST_SCHEME_ADDR', ['scheme', 'address'], 'str'],
            ['OPENLIST_SCHEME_HTTP_PORT', ['scheme', 'http_port'], 'int'],
            ['OPENLIST_SCHEME_HTTPS_PORT', ['scheme', 'https_port'], 'int'],
            ['OPENLIST_SCHEME_FORCE_HTTPS', ['scheme', 'force_https'], 'bool'],
            ['OPENLIST_SCHEME_CERT_FILE', ['scheme', 'cert_file'], 'str'],
            ['OPENLIST_SCHEME_KEY_FILE', ['scheme', 'key_file'], 'str'],
            ['OPENLIST_SCHEME_UNIX_FILE', ['scheme', 'unix_file'], 'str'],
            ['OPENLIST_SCHEME_UNIX_FILE_PERM', ['scheme', 'unix_file_perm'], 'str'],
            ['OPENLIST_SCHEME_ENABLE_H2C', ['scheme', 'enable_h2c'], 'bool'],
            ['OPENLIST_SCHEME_ENABLE_H3', ['scheme', 'enable_h3'], 'bool'],
            ['OPENLIST_TEMP_DIR', ['temp_dir'], 'str'],
            ['OPENLIST_BLEVE_DIR', ['bleve_dir'], 'str'],
            ['OPENLIST_LOG_ENABLE', ['log', 'enable'], 'bool'],
            ['OPENLIST_LOG_NAME', ['log', 'name'], 'str'],
            ['OPENLIST_LOG_MAX_SIZE', ['log', 'max_size'], 'int'],
            ['OPENLIST_LOG_MAX_BACKUPS', ['log', 'max_backups'], 'int'],
            ['OPENLIST_LOG_MAX_AGE', ['log', 'max_age'], 'int'],
            ['OPENLIST_LOG_COMPRESS', ['log', 'compress'], 'bool'],
            ['OPENLIST_LOG_FILTER_ENABLE', ['log', 'filter', 'enable'], 'bool'],
            ['OPENLIST_DELAYED_START', ['delayed_start'], 'int'],
            ['OPENLIST_AUTO_MEMORY_LIMIT', ['auto_memory_limit'], 'int'],
            ['OPENLIST_MIN_FREE_MEMORY', ['min_free_memory'], 'int'],
            ['OPENLIST_MAX_BLOCK_LIMIT', ['max_block_limit'], 'int'],
            ['OPENLIST_MAX_CONNECTIONS', ['max_connections'], 'int'],
            ['OPENLIST_MAX_CONCURRENCY', ['max_concurrency'], 'int'],
            ['OPENLIST_TLS_INSECURE_SKIP_VERIFY', ['tls_insecure_skip_verify'], 'bool'],
            ['OPENLIST_TASKS_DOWNLOAD_WORKERS', ['tasks', 'download', 'workers'], 'int'],
            ['OPENLIST_TASKS_DOWNLOAD_MAX_RETRY', ['tasks', 'download', 'max_retry'], 'int'],
            ['OPENLIST_TASKS_DOWNLOAD_TASK_PERSISTANT', ['tasks', 'download', 'task_persistant'], 'bool'],
            ['OPENLIST_TASKS_TRANSFER_WORKERS', ['tasks', 'transfer', 'workers'], 'int'],
            ['OPENLIST_TASKS_TRANSFER_MAX_RETRY', ['tasks', 'transfer', 'max_retry'], 'int'],
            ['OPENLIST_TASKS_TRANSFER_TASK_PERSISTANT', ['tasks', 'transfer', 'task_persistant'], 'bool'],
            ['OPENLIST_TASKS_UPLOAD_WORKERS', ['tasks', 'upload', 'workers'], 'int'],
            ['OPENLIST_TASKS_UPLOAD_MAX_RETRY', ['tasks', 'upload', 'max_retry'], 'int'],
            ['OPENLIST_TASKS_UPLOAD_TASK_PERSISTANT', ['tasks', 'upload', 'task_persistant'], 'bool'],
            ['OPENLIST_TASKS_COPY_WORKERS', ['tasks', 'copy', 'workers'], 'int'],
            ['OPENLIST_TASKS_COPY_MAX_RETRY', ['tasks', 'copy', 'max_retry'], 'int'],
            ['OPENLIST_TASKS_COPY_TASK_PERSISTANT', ['tasks', 'copy', 'task_persistant'], 'bool'],
            ['OPENLIST_TASKS_MOVE_WORKERS', ['tasks', 'move', 'workers'], 'int'],
            ['OPENLIST_TASKS_MOVE_MAX_RETRY', ['tasks', 'move', 'max_retry'], 'int'],
            ['OPENLIST_TASKS_MOVE_TASK_PERSISTANT', ['tasks', 'move', 'task_persistant'], 'bool'],
            ['OPENLIST_TASKS_DECOMPRESS_WORKERS', ['tasks', 'decompress', 'workers'], 'int'],
            ['OPENLIST_TASKS_DECOMPRESS_MAX_RETRY', ['tasks', 'decompress', 'max_retry'], 'int'],
            ['OPENLIST_TASKS_DECOMPRESS_TASK_PERSISTANT', ['tasks', 'decompress', 'task_persistant'], 'bool'],
            ['OPENLIST_TASKS_DECOMPRESS_UPLOAD_WORKERS', ['tasks', 'decompress_upload', 'workers'], 'int'],
            ['OPENLIST_TASKS_DECOMPRESS_UPLOAD_MAX_RETRY', ['tasks', 'decompress_upload', 'max_retry'], 'int'],
            ['OPENLIST_TASKS_DECOMPRESS_UPLOAD_TASK_PERSISTANT', ['tasks', 'decompress_upload', 'task_persistant'], 'bool'],
            ['OPENLIST_TASKS_ALLOW_RETRY_CANCELED', ['tasks', 'allow_retry_canceled'], 'bool'],
            ['OPENLIST_CORS_ALLOW_ORIGINS', ['cors', 'allow_origins'], 'list'],
            ['OPENLIST_CORS_ALLOW_METHODS', ['cors', 'allow_methods'], 'list'],
            ['OPENLIST_CORS_ALLOW_HEADERS', ['cors', 'allow_headers'], 'list'],
            ['OPENLIST_S3_ENABLE', ['s3', 'enable'], 'bool'],
            ['OPENLIST_S3_PORT', ['s3', 'port'], 'int'],
            ['OPENLIST_S3_SSL', ['s3', 'ssl'], 'bool'],
            ['OPENLIST_S3_MULTIPART_TTL', ['s3', 'multipart_ttl'], 'str'],
            ['OPENLIST_FTP_ENABLE', ['ftp', 'enable'], 'bool'],
            ['OPENLIST_FTP_LISTEN', ['ftp', 'listen'], 'str'],
            ['OPENLIST_FTP_FIND_PASV_PORT_ATTEMPTS', ['ftp', 'find_pasv_port_attempts'], 'int'],
            ['OPENLIST_FTP_ACTIVE_TRANSFER_PORT_NON_20', ['ftp', 'active_transfer_port_non_20'], 'bool'],
            ['OPENLIST_FTP_IDLE_TIMEOUT', ['ftp', 'idle_timeout'], 'int'],
            ['OPENLIST_FTP_CONNECTION_TIMEOUT', ['ftp', 'connection_timeout'], 'int'],
            ['OPENLIST_FTP_DISABLE_ACTIVE_MODE', ['ftp', 'disable_active_mode'], 'bool'],
            ['OPENLIST_FTP_DEFAULT_TRANSFER_BINARY', ['ftp', 'default_transfer_binary'], 'bool'],
            ['OPENLIST_FTP_ENABLE_ACTIVE_CONN_IP_CHECK', ['ftp', 'enable_active_conn_ip_check'], 'bool'],
            ['OPENLIST_FTP_ENABLE_PASV_CONN_IP_CHECK', ['ftp', 'enable_pasv_conn_ip_check'], 'bool'],
            ['OPENLIST_SFTP_ENABLE', ['sftp', 'enable'], 'bool'],
            ['OPENLIST_SFTP_LISTEN', ['sftp', 'listen'], 'str'],
            ['OPENLIST_MCP_ENABLE', ['mcp', 'enable'], 'bool'],
            ['OPENLIST_PROXY_ADDRESS', ['proxy_address'], 'str'],
        ];
        foreach ($map as [$env, $path, $type]) {
            $raw = getenv($env);
            if ($raw === false) {
                continue;
            }
            $raw = trim((string) $raw);
            if ($raw === '') {
                continue;
            }
            $value = match ($type) {
                'bool' => self::parseEnvBool($raw),
                'int' => is_numeric($raw) ? (int) $raw : null,
                'list' => array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $v): bool => $v !== '')),
                default => $raw,
            };
            if ($value === null) {
                continue;
            }
            self::setPath($this->data, $path, $value);
        }
    }

    private static function parseEnvBool(string $raw): ?bool
    {
        $v = strtolower($raw);
        if (in_array($v, ['1', 't', 'true', 'yes', 'y', 'on'], true)) {
            return true;
        }
        if (in_array($v, ['0', 'f', 'false', 'no', 'n', 'off'], true)) {
            return false;
        }
        return null;
    }

    /**
     * @param array<string,mixed> $arr
     * @param array<int,string> $path
     */
    private static function setPath(array &$arr, array $path, mixed $value): void
    {
        $cur = &$arr;
        foreach ($path as $key) {
            if (!isset($cur[$key]) || !is_array($cur[$key])) {
                $cur[$key] = [];
            }
            $cur = &$cur[$key];
        }
        $cur = $value;
    }

    private function resolvePaths(): void
    {
        $db = $this->data['database'] ?? [];
        if (!is_array($db)) {
            $db = [];
        }
        $prefix = (string) ($db['table_prefix'] ?? 'x_');
        $this->tablePrefix = $prefix;

        $this->databaseType = SqlDialect::normalize((string) ($db['type'] ?? 'sqlite3'));
        $this->dbHost = (string) ($db['host'] ?? '');
        $this->dbPort = (int) ($db['port'] ?? 0);
        $this->dbUser = (string) ($db['user'] ?? '');
        $this->dbPassword = (string) ($db['password'] ?? '');
        $this->dbName = (string) ($db['name'] ?? '');
        $this->dbSslMode = (string) ($db['ssl_mode'] ?? '');
        $this->dbDsn = (string) ($db['dsn'] ?? '');

        // Only SQLite has a local database file; MySQL/PostgreSQL keep the
        // connection fields and leave dbPath empty so nothing touches disk.
        if ($this->databaseType === SqlDialect::SQLITE) {
            $dbFile = (string) ($db['db_file'] ?? 'data.db');
            if ($dbFile === '') {
                $dbFile = 'data.db';
            }
            if (!self::isAbsolutePath($dbFile)) {
                $candidates = [];
                if (str_contains(str_replace('\\', '/', $dbFile), '/')) {
                    // e.g. upstream default "data/data.db" relative to the project root
                    $candidates[] = $this->projectRoot . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $dbFile);
                }
                $candidates[] = $this->dataDir . DIRECTORY_SEPARATOR . basename($dbFile);
                $chosen = null;
                foreach ($candidates as $candidate) {
                    if (is_file($candidate)) {
                        $chosen = $candidate;
                        break;
                    }
                }
                if ($chosen === null) {
                    // Prefer a plain filename inside the data directory when it was written by this port.
                    $chosen = str_contains(str_replace('\\', '/', $dbFile), '/') && $this->created
                        ? $candidates[0]
                        : $this->dataDir . DIRECTORY_SEPARATOR . basename($dbFile);
                }
                $dbFile = $chosen;
            }
            $dir = dirname($dbFile);
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            $this->dbPath = $dbFile;
        } else {
            $this->dbPath = '';
        }

        $tempDir = (string) ($this->data['temp_dir'] ?? '');
        if ($tempDir === '') {
            $this->tempDir = $this->dataDir . DIRECTORY_SEPARATOR . 'temp';
        } elseif (self::isAbsolutePath($tempDir)) {
            $this->tempDir = $tempDir;
        } else {
            $this->tempDir = $this->projectRoot . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $tempDir);
        }
        if (!is_dir($this->tempDir)) {
            @mkdir($this->tempDir, 0777, true);
        }

        $distDir = (string) ($this->data['dist_dir'] ?? '');
        if ($distDir === '') {
            $this->distDir = $this->projectRoot . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'dist';
        } elseif (self::isAbsolutePath($distDir)) {
            $this->distDir = $distDir;
        } else {
            $this->distDir = $this->projectRoot . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $distDir);
        }

        $logName = trim((string) ($this->data['log']['name'] ?? ''));
        if ($logName === '') {
            $this->logFile = $this->dataDir . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'log.log';
        } elseif (self::isAbsolutePath($logName)) {
            $this->logFile = $logName;
        } else {
            // Keep compatibility with Go's convertAbsPath (relative to pwd/project root),
            // while fresh PHP configs store an absolute path inside data/log.
            $this->logFile = $this->projectRoot . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $logName);
        }
        $this->data['log']['name'] = $this->logFile;
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || (bool) preg_match('/^[A-Za-z]:[\/\\\\]/', $path);
    }

    public function save(): void
    {
        $json = json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        file_put_contents($this->configFile, $json . "\n", LOCK_EX);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    /** Site URL without trailing slash, or '' when not configured. */
    public function siteUrl(): string
    {
        return rtrim((string) ($this->data['site_url'] ?? ''), '/');
    }

    public function jwtSecret(): string
    {
        return (string) ($this->data['jwt_secret'] ?? '');
    }

    public function tokenExpiresIn(): int
    {
        $v = (int) ($this->data['token_expires_in'] ?? 48);
        return $v > 0 ? $v : 48;
    }

    public function cdn(): string
    {
        return rtrim((string) ($this->data['cdn'] ?? ''), '/');
    }
}
