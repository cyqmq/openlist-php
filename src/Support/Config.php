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
    public string $dbPath;
    public string $tablePrefix;
    public string $distDir;
    public string $tempDir;
    public bool $created = false;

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
            'log' => ['enable' => true, 'name' => 'log/log.log', 'max_size' => 50, 'max_backups' => 30, 'max_age' => 28, 'compress' => false],
            'delayed_start' => 0,
            'auto_memory_limit' => 4,
            'min_free_memory' => 0,
            'max_block_limit' => 0,
            'max_connections' => 0,
            'max_concurrency' => 64,
            'tls_insecure_skip_verify' => false,
            'cors' => [
                'allow_origins' => ['*'],
                'allow_methods' => ['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS', 'PATCH', 'HEAD'],
                'allow_headers' => ['*'],
            ],
            'last_launched_version' => '',
            'proxy_address' => '',
            's3' => ['enable' => false, 'port' => 5246, 'ssl' => false, 'multipart_ttl' => '24h'],
            'mcp' => ['enable' => false],
        ];
    }

    private function applyEnvOverrides(): void
    {
        $enable = getenv('OPENLIST_S3_ENABLE');
        if ($enable !== false && $enable !== '') {
            $this->data['s3']['enable'] = in_array(strtolower(trim($enable)), ['1', 'true', 'yes', 'on'], true);
        }
        $port = getenv('OPENLIST_S3_PORT');
        if ($port !== false && $port !== '' && is_numeric($port)) {
            $this->data['s3']['port'] = (int) $port;
        }
        $ttl = getenv('OPENLIST_S3_MULTIPART_TTL');
        if ($ttl !== false && $ttl !== '') {
            $this->data['s3']['multipart_ttl'] = $ttl;
        }
        $mcpEnable = getenv('OPENLIST_MCP_ENABLE');
        if ($mcpEnable !== false && $mcpEnable !== '') {
            $this->data['mcp']['enable'] = in_array(strtolower(trim($mcpEnable)), ['1', 'true', 'yes', 'on'], true);
        }
    }

    private function resolvePaths(): void
    {
        $db = $this->data['database'] ?? [];
        $prefix = (string) ($db['table_prefix'] ?? 'x_');
        $this->tablePrefix = $prefix;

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
