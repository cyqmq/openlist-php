<?php

declare(strict_types=1);

/**
 * OPENLIST_* env mapping + file logger + log filter tests (no servers).
 *
 * Usage: php tests/config_env_log_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\Http\Request;
use OpenList\Support\Config;
use OpenList\Support\Log;

$passed = 0;
$failed = 0;
function cel(bool $cond, string $label, mixed $debug = null): void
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

function crm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? crm($p) : @unlink($p);
    }
    @rmdir($dir);
}

function setDataEnv(string $dir): void
{
    putenv('OPENLIST_DATA=' . $dir);
    $_ENV['OPENLIST_DATA'] = $dir;
    $_SERVER['OPENLIST_DATA'] = $dir;
}

function normPath(string $p): string
{
    return str_replace('\\', '/', $p);
}

$root = dirname(__DIR__);
$baseTmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-cfg-' . bin2hex(random_bytes(4));
mkdir($baseTmp, 0777, true);

$envNames = [
    'OPENLIST_SITE_URL', 'OPENLIST_CDN', 'OPENLIST_JWT_SECRET', 'OPENLIST_TOKEN_EXPIRES_IN',
    'OPENLIST_DB_TYPE', 'OPENLIST_DB_HOST', 'OPENLIST_DB_PORT', 'OPENLIST_DB_USER', 'OPENLIST_DB_PASS',
    'OPENLIST_DB_NAME', 'OPENLIST_DB_FILE', 'OPENLIST_DB_TABLE_PREFIX', 'OPENLIST_DB_SSL_MODE', 'OPENLIST_DB_DSN',
    'OPENLIST_MEILISEARCH_HOST', 'OPENLIST_MEILISEARCH_API_KEY', 'OPENLIST_MEILISEARCH_INDEX',
    'OPENLIST_SCHEME_ADDR', 'OPENLIST_SCHEME_HTTP_PORT', 'OPENLIST_SCHEME_HTTPS_PORT', 'OPENLIST_SCHEME_FORCE_HTTPS',
    'OPENLIST_LOG_ENABLE', 'OPENLIST_LOG_NAME', 'OPENLIST_LOG_MAX_SIZE', 'OPENLIST_LOG_MAX_BACKUPS',
    'OPENLIST_LOG_MAX_AGE', 'OPENLIST_LOG_COMPRESS', 'OPENLIST_LOG_FILTER_ENABLE',
    'OPENLIST_CORS_ALLOW_ORIGINS', 'OPENLIST_CORS_ALLOW_METHODS', 'OPENLIST_CORS_ALLOW_HEADERS',
    'OPENLIST_TASKS_COPY_WORKERS', 'OPENLIST_TASKS_COPY_MAX_RETRY', 'OPENLIST_TASKS_COPY_TASK_PERSISTANT',
    'OPENLIST_TASKS_ALLOW_RETRY_CANCELED', 'OPENLIST_S3_ENABLE', 'OPENLIST_S3_PORT', 'OPENLIST_S3_SSL',
    'OPENLIST_S3_MULTIPART_TTL', 'OPENLIST_FTP_ENABLE', 'OPENLIST_FTP_LISTEN', 'OPENLIST_FTP_ENABLE_ACTIVE_CONN_IP_CHECK',
    'OPENLIST_FTP_IDLE_TIMEOUT', 'OPENLIST_SFTP_ENABLE', 'OPENLIST_SFTP_LISTEN', 'OPENLIST_MCP_ENABLE',
    'OPENLIST_PROXY_ADDRESS', 'OPENLIST_TLS_INSECURE_SKIP_VERIFY', 'OPENLIST_MAX_CONCURRENCY', 'OPENLIST_DELAYED_START',
];
$clearEnv = static function () use ($envNames): void {
    foreach ($envNames as $n) {
        putenv($n);
        unset($_ENV[$n], $_SERVER[$n]);
    }
};

try {
    // ---------------------------------------------------------------
    // 1. Full OPENLIST_* env mapping (overrides config.json values in memory).
    // ---------------------------------------------------------------
    $tmp1 = $baseTmp . '/env';
    mkdir($tmp1 . '/logs', 0777, true);
    setDataEnv($tmp1);
    // Seed a config.json with non-default values that env must override.
    file_put_contents($tmp1 . '/config.json', json_encode([
        'site_url' => 'https://old.example',
        'token_expires_in' => 24,
        'database' => ['host' => 'old-db', 'port' => 3306],
        'log' => ['name' => $tmp1 . '/logs/old.log', 'max_size' => 50, 'filters' => []],
        's3' => ['enable' => false, 'port' => 5246],
    ], JSON_PRETTY_PRINT));
    $env = [
        'OPENLIST_SITE_URL' => 'https://new.example',
        'OPENLIST_CDN' => 'https://cdn.example',
        'OPENLIST_JWT_SECRET' => 'env-secret',
        'OPENLIST_TOKEN_EXPIRES_IN' => '72',
        'OPENLIST_DB_TYPE' => 'postgres',
        'OPENLIST_DB_HOST' => 'db.local',
        'OPENLIST_DB_PORT' => '5432',
        'OPENLIST_DB_USER' => 'oluser',
        'OPENLIST_DB_PASS' => 'olpass',
        'OPENLIST_DB_NAME' => 'oldb',
        'OPENLIST_DB_FILE' => $tmp1 . '/env.db',
        'OPENLIST_DB_TABLE_PREFIX' => 'env_',
        'OPENLIST_DB_SSL_MODE' => 'require',
        'OPENLIST_DB_DSN' => 'pgsql:host=db.local',
        'OPENLIST_MEILISEARCH_HOST' => 'http://meili.local:7700',
        'OPENLIST_MEILISEARCH_API_KEY' => 'meili-key',
        'OPENLIST_MEILISEARCH_INDEX' => 'envindex',
        'OPENLIST_SCHEME_ADDR' => '127.0.0.1',
        'OPENLIST_SCHEME_HTTP_PORT' => '6100',
        'OPENLIST_SCHEME_HTTPS_PORT' => '6443',
        'OPENLIST_SCHEME_FORCE_HTTPS' => 'true',
        'OPENLIST_LOG_ENABLE' => '1',
        'OPENLIST_LOG_NAME' => $tmp1 . '/logs/env.log',
        'OPENLIST_LOG_MAX_SIZE' => '7',
        'OPENLIST_LOG_MAX_BACKUPS' => '3',
        'OPENLIST_LOG_MAX_AGE' => '9',
        'OPENLIST_LOG_COMPRESS' => 'false',
        'OPENLIST_LOG_FILTER_ENABLE' => 'true',
        'OPENLIST_CORS_ALLOW_ORIGINS' => 'https://a.test, https://b.test',
        'OPENLIST_CORS_ALLOW_METHODS' => 'GET,POST',
        'OPENLIST_CORS_ALLOW_HEADERS' => 'Authorization, Content-Type',
        'OPENLIST_TASKS_COPY_WORKERS' => '9',
        'OPENLIST_TASKS_COPY_MAX_RETRY' => '4',
        'OPENLIST_TASKS_COPY_TASK_PERSISTANT' => '1',
        'OPENLIST_TASKS_ALLOW_RETRY_CANCELED' => 'yes',
        'OPENLIST_S3_ENABLE' => 'true',
        'OPENLIST_S3_PORT' => '5999',
        'OPENLIST_S3_SSL' => '1',
        'OPENLIST_S3_MULTIPART_TTL' => '12h',
        'OPENLIST_FTP_ENABLE' => '1',
        'OPENLIST_FTP_LISTEN' => ':5229',
        'OPENLIST_FTP_ENABLE_ACTIVE_CONN_IP_CHECK' => '0',
        'OPENLIST_FTP_IDLE_TIMEOUT' => '600',
        'OPENLIST_SFTP_ENABLE' => 'on',
        'OPENLIST_SFTP_LISTEN' => ':5230',
        'OPENLIST_MCP_ENABLE' => 'yes',
        'OPENLIST_PROXY_ADDRESS' => 'http://proxy.local:8080',
        'OPENLIST_TLS_INSECURE_SKIP_VERIFY' => 'TRUE',
        'OPENLIST_MAX_CONCURRENCY' => '12',
        'OPENLIST_DELAYED_START' => 'not-an-int',
    ];
    foreach ($env as $k => $v) {
        putenv($k . '=' . $v);
        $_ENV[$k] = $v;
        $_SERVER[$k] = $v;
    }
    $cfg = Config::load($root);
    cel($cfg->siteUrl() === 'https://new.example' && $cfg->cdn() === 'https://cdn.example', 'top-level env overrides site_url/cdn');
    cel($cfg->jwtSecret() === 'env-secret' && $cfg->tokenExpiresIn() === 72, 'top-level env overrides jwt_secret/token_expires_in');
    cel($cfg->data['database']['type'] === 'postgres'
        && $cfg->data['database']['host'] === 'db.local'
        && $cfg->data['database']['port'] === 5432
        && $cfg->data['database']['user'] === 'oluser'
        && $cfg->data['database']['password'] === 'olpass'
        && $cfg->data['database']['name'] === 'oldb'
        && $cfg->data['database']['table_prefix'] === 'env_'
        && $cfg->data['database']['ssl_mode'] === 'require'
        && $cfg->data['database']['dsn'] === 'pgsql:host=db.local', 'DB_* env maps type/host/port/user/pass/name/table_prefix/ssl_mode/dsn', $cfg->data['database'] ?? null);
    cel(normPath($cfg->dbPath) === normPath($tmp1 . '/env.db') && $cfg->tablePrefix === 'env_', 'OPENLIST_DB_FILE and table prefix feed resolved Store config', ['db' => $cfg->dbPath, 'prefix' => $cfg->tablePrefix]);
    cel($cfg->data['meilisearch']['host'] === 'http://meili.local:7700'
        && $cfg->data['meilisearch']['api_key'] === 'meili-key'
        && $cfg->data['meilisearch']['index'] === 'envindex', 'MEILISEARCH_* env maps host/api_key/index');
    cel($cfg->data['scheme']['address'] === '127.0.0.1'
        && $cfg->data['scheme']['http_port'] === 6100
        && $cfg->data['scheme']['https_port'] === 6443
        && $cfg->data['scheme']['force_https'] === true, 'SCHEME_* env maps address/ports/force_https', $cfg->data['scheme'] ?? null);
    cel($cfg->data['log']['enable'] === true
        && $cfg->data['log']['max_size'] === 7
        && $cfg->data['log']['max_backups'] === 3
        && $cfg->data['log']['max_age'] === 9
        && $cfg->data['log']['compress'] === false
        && $cfg->data['log']['filter']['enable'] === true, 'LOG_* env maps enable/rotation/filter enable', $cfg->data['log'] ?? null);
    cel(normPath($cfg->logFile) === normPath($tmp1 . '/logs/env.log') && Log::file() === $cfg->logFile, 'OPENLIST_LOG_NAME sets resolved log file and initializes logger', ['cfg' => $cfg->logFile, 'log' => Log::file()]);
    cel($cfg->data['cors']['allow_origins'] === ['https://a.test', 'https://b.test']
        && $cfg->data['cors']['allow_methods'] === ['GET', 'POST']
        && $cfg->data['cors']['allow_headers'] === ['Authorization', 'Content-Type'], 'CORS_* env parses comma-separated lists and trims values', $cfg->data['cors'] ?? null);
    cel($cfg->data['tasks']['copy']['workers'] === 9
        && $cfg->data['tasks']['copy']['max_retry'] === 4
        && $cfg->data['tasks']['copy']['task_persistant'] === true
        && $cfg->data['tasks']['allow_retry_canceled'] === true, 'TASKS_* env maps nested workers/max_retry/persistant/allow_retry', $cfg->data['tasks']['copy'] ?? null);
    cel($cfg->data['s3']['enable'] === true && $cfg->data['s3']['port'] === 5999 && $cfg->data['s3']['ssl'] === true && $cfg->data['s3']['multipart_ttl'] === '12h', 'S3_* env maps enable/port/ssl/multipart_ttl');
    cel($cfg->data['ftp']['enable'] === true
        && $cfg->data['ftp']['listen'] === ':5229'
        && $cfg->data['ftp']['enable_active_conn_ip_check'] === false
        && $cfg->data['ftp']['idle_timeout'] === 600, 'FTP_* env maps enable/listen/ip_check/idle_timeout');
    cel($cfg->data['sftp']['enable'] === true && $cfg->data['sftp']['listen'] === ':5230' && $cfg->data['mcp']['enable'] === true, 'SFTP_* and MCP_ENABLE env mapped');
    cel($cfg->data['proxy_address'] === 'http://proxy.local:8080' && $cfg->data['tls_insecure_skip_verify'] === true && $cfg->data['max_concurrency'] === 12, 'PROXY_ADDRESS/TLS_INSECURE_SKIP_VERIFY/MAX_CONCURRENCY env mapped');
    cel($cfg->data['delayed_start'] === 0, 'non-numeric integer env is ignored (keeps default)', $cfg->data['delayed_start'] ?? null);
    // Env must not persist overrides into config.json.
    $disk = json_decode((string) file_get_contents($tmp1 . '/config.json'), true);
    cel(($disk['site_url'] ?? '') === 'https://old.example' && ($disk['log']['name'] ?? '') !== $cfg->logFile, 'env overrides are runtime-only and do not rewrite config.json');
    $clearEnv();

    // ---------------------------------------------------------------
    // 2. Log filter semantics (path prefix / relative path / method / CIDR).
    // ---------------------------------------------------------------
    $tmp2 = $baseTmp . '/log';
    mkdir($tmp2 . '/logs', 0777, true);
    setDataEnv($tmp2);
    $log2 = $tmp2 . '/logs/app.log';
    file_put_contents($tmp2 . '/config.json', json_encode([
        'log' => [
            'enable' => true,
            'name' => $log2,
            'max_size' => 1,
            'max_backups' => 2,
            'max_age' => 0,
            'compress' => false,
            'filter' => [
                'enable' => true,
                'filters' => [
                    ['path' => '/ping'],
                    ['method' => 'HEAD'],
                    ['path' => '/dav/', 'method' => 'PROPFIND'],
                    ['cidr' => '127.0.0.0/8', 'method' => 'GET', 'path' => '/api/secret'],
                    ['cidr' => 'bad-cidr', 'path' => '/never'],
                    ['cidr' => '::1/128', 'method' => 'POST', 'path' => 'ipv6rel'],
                    ['path' => 'relative'],
                ],
            ],
        ],
    ], JSON_PRETTY_PRINT));
    $cfg2 = Config::load($root);
    cel($cfg2->logFile === $log2 && Log::file() === $log2, 'config.json log.name/rotation loaded and logger initialized', [$cfg2->logFile, Log::file(), $log2]);
    cel(Log::isFiltered('GET', '/ping', '10.0.0.1') === true && Log::isFiltered('POST', '/ping', '10.0.0.1') === true, 'path=/ping filter matches any method (prefix)');
    cel(Log::isFiltered('HEAD', '/api/fs/list', '10.0.0.1') === true && Log::isFiltered('GET', '/api/fs/list', '10.0.0.1') === false, 'method=HEAD filter matches only HEAD');
    cel(Log::isFiltered('PROPFIND', '/dav/movie', '10.0.0.1') === true && Log::isFiltered('GET', '/dav/movie', '10.0.0.1') === false, 'path+/method filter requires both conditions');
    cel(Log::isFiltered('GET', '/api/secret', '127.0.0.5') === true && Log::isFiltered('GET', '/api/secret', '10.0.0.5') === false, 'CIDR filter matches 127.0.0.0/8 and rejects other IPs');
    cel(Log::isFiltered('POST', '/api/secret', '127.0.0.5') === false, 'CIDR filter with method mismatch does not filter');
    cel(Log::isFiltered('POST', '/x/ipv6rel/y', '::1') === true && Log::isFiltered('POST', '/x/ipv6rel/y', '::2') === false, 'relative path substring + IPv6 CIDR filter works');
    cel(Log::isFiltered('GET', '/x/relative/y', '10.0.0.1') === true && Log::isFiltered('GET', '/relative', '10.0.0.1') === true && Log::isFiltered('GET', '/myrelative', '10.0.0.1') === false, 'relative path filter matches "/<path>" substring only');
    cel(Log::isFiltered('GET', '/never', '127.0.0.1') === false, 'invalid CIDR filter is skipped safely');
    cel(Log::ipInCidr('192.168.1.99', '192.168.1.0/24') === true
        && Log::ipInCidr('192.168.2.1', '192.168.1.0/24') === false
        && Log::ipInCidr('10.1.2.3', '10.1.2.3/32') === true
        && Log::ipInCidr('10.1.2.4', '10.1.2.3/32') === false, 'IPv4 CIDR matching handles /24 and /32 boundaries');
    cel(Log::ipInCidr('2001:db8::1', '2001:db8::/32') === true
        && Log::ipInCidr('2001:db9::1', '2001:db8::/32') === false
        && Log::ipInCidr('127.0.0.1', '127.0.0.0/33') === false
        && Log::ipInCidr('127.0.0.1', '127.0.0.1') === false, 'IPv6 CIDR matching and invalid prefix rejection');

    // ---------------------------------------------------------------
    // 3. Access logs, error logs, filtered skips, rotation and gzip.
    // ---------------------------------------------------------------
    $req = new Request();
    $req->method = 'GET';
    $req->path = '/api/hello';
    $req->rawPath = '/api/hello';
    $req->query = [];
    $req->headers = ['user-agent' => "Agent/1.0\r\nInjected"];
    $req->remoteAddr = '127.0.0.5';
    Log::access($req, 'GET', '/api/hello', 200, microtime(true) - 0.02);
    $content = is_file($log2) ? (string) file_get_contents($log2) : '';
    cel(str_contains($content, 'GET /api/hello 200') && str_contains($content, 'client=127.0.0.5'), 'access log writes method/path/status/duration/client IP', $content);
    cel(str_contains($content, 'ua="Agent/1.0 Injected"') && !str_contains($content, "Injected\n"), 'access log sanitizes CR/LF in User-Agent');
    $before = strlen($content);
    Log::access($req, 'GET', '/ping', 200, microtime(true));
    Log::access($req, 'HEAD', '/api/hello', 200, microtime(true));
    Log::access($req, 'GET', '/api/secret', 200, microtime(true));
    clearstatcache(true, $log2);
    cel(filesize($log2) === $before, 'filtered requests are not appended to the access log');
    Log::error('boom test');
    $content = (string) file_get_contents($log2);
    cel(str_contains($content, '[ERROR] boom test'), 'Log::error writes structured error line');

    // Uncompressed rotation: prefill beyond 1 MiB, next write rotates and prunes to max_backups=2.
    file_put_contents($log2, str_repeat('x', 1024 * 1024 + 10));
    Log::info('after rotate 1');
    clearstatcache();
    $backups = glob($tmp2 . '/logs/app.log.*') ?: [];
    $rotated = count($backups) === 1 && str_contains((string) file_get_contents($log2), 'after rotate 1') && !str_contains((string) file_get_contents($log2), 'xxxxxxxx');
    cel($rotated, 'log file rotates when exceeding max_size megabytes and new file gets the new line', ['backups' => array_map('basename', $backups)]);
    for ($i = 0; $i < 3; $i++) {
        file_put_contents($log2, str_repeat('y', 1024 * 1024 + 10));
        Log::info('rotation round ' . $i);
    }
    clearstatcache();
    $backups = glob($tmp2 . '/logs/app.log.*') ?: [];
    cel(count($backups) === 2, 'max_backups prunes older rotated files', array_map('basename', $backups));

    // Compressed rotation in a separate config.
    $tmp3 = $baseTmp . '/loggz';
    mkdir($tmp3 . '/logs', 0777, true);
    setDataEnv($tmp3);
    $log3 = $tmp3 . '/logs/gz.log';
    file_put_contents($tmp3 . '/config.json', json_encode([
        'log' => ['enable' => true, 'name' => $log3, 'max_size' => 1, 'max_backups' => 1, 'max_age' => 0, 'compress' => true],
    ], JSON_PRETTY_PRINT));
    Config::load($root);
    file_put_contents($log3, str_repeat('Z', 1024 * 1024 + 5) . 'GZ-MARKER');
    Log::info('after compressed rotate');
    clearstatcache();
    $gz = glob($tmp3 . '/logs/gz.log.*.gz') ?: [];
    $decoded = $gz !== [] ? @gzdecode((string) file_get_contents($gz[0])) : false;
    cel(count($gz) === 1 && is_string($decoded) && str_contains($decoded, 'GZ-MARKER') && str_contains((string) file_get_contents($log3), 'after compressed rotate'), 'compress=true stores rotated log as gzip and starts a fresh active file');

    // Log disable: no file writes, error still falls back to PHP error_log.
    $tmp4 = $baseTmp . '/logoff';
    mkdir($tmp4 . '/logs', 0777, true);
    setDataEnv($tmp4);
    $log4 = $tmp4 . '/logs/off.log';
    file_put_contents($tmp4 . '/config.json', json_encode(['log' => ['enable' => false, 'name' => $log4]], JSON_PRETTY_PRINT));
    Config::load($root);
    Log::info('should not exist');
    Log::access($req, 'GET', '/api/hello', 200, microtime(true));
    cel(!is_file($log4) || !str_contains((string) file_get_contents($log4), 'should not exist'), 'disabled log does not write access/info lines to the configured file');
    cel(Log::enabled() === false, 'Log::enabled reflects config log.enable=false');
} finally {
    $clearEnv();
    @rmdir($baseTmp);
    crm($baseTmp);
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
