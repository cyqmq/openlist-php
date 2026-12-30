<?php

declare(strict_types=1);

/**
 * Plugin management API tests (OpenList-Worker compatible endpoints + frontend
 * /api/public/plugins). Self-contained: starts temporary app and manifest mock.
 *
 * Usage: php tests/plugin_api_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Support\Config;
use OpenList\Support\PluginStore;
use OpenList\Support\Store;

$passed = 0;
$failed = 0;
function plck(bool $cond, string $label, mixed $debug = null): void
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

function plrm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? plrm($p) : @unlink($p);
    }
    @rmdir($dir);
}

function plPort(): int
{
    $s = @stream_socket_server('tcp://127.0.0.1:0', $en, $es);
    if ($s === false) {
        throw new RuntimeException('port allocation failed: ' . $es);
    }
    $name = (string) stream_socket_get_name($s, false);
    fclose($s);
    return (int) substr($name, strrpos($name, ':') + 1);
}

function plStart(string $root, string $script, int $port, array $env, string $log): mixed
{
    $cmd = [PHP_BINARY];
    $ini = php_ini_loaded_file();
    if (is_string($ini) && $ini !== '') {
        $cmd[] = '-c';
        $cmd[] = $ini;
    }
    $cmd[] = '-S';
    $cmd[] = '127.0.0.1:' . $port;
    $cmd[] = $script;
    $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $root, $env, ['bypass_shell' => true]);
    if (is_resource($proc) && isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }
    for ($i = 0; $i < 100; $i++) {
        $c = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
        if (is_resource($c)) {
            fclose($c);
            return $proc;
        }
        usleep(50000);
    }
    return $proc;
}

function plReq(string $method, string $url, mixed $json = null, array $headers = []): array
{
    $ch = curl_init($url);
    $h = [];
    foreach ($headers as $k => $v) {
        $h[] = $k . ': ' . $v;
    }
    if ($json !== null) {
        $h[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $h]);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'json' => json_decode($body, true), 'body' => $body];
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-plugin-' . bin2hex(random_bytes(4));
$data = $tmp . '/data';
mkdir($data, 0777, true);
$appPort = plPort();
$manifestPort = plPort();
$base = 'http://127.0.0.1:' . $appPort;
$manifestBase = 'http://127.0.0.1:' . $manifestPort;
$env = getenv();
if (!is_array($env)) {
    $env = [];
}
$appEnv = $env;
$appEnv['OPENLIST_DATA'] = $data;
$appEnv['OPENLIST_ADMIN_PASSWORD'] = 'admin123';
$manifestEnv = $env;
$log = $tmp . '/server.log';
$procApp = plStart($root, $root . '/public/index.php', $appPort, $appEnv, $tmp . '/app.log');
$procMock = plStart($root, $root . '/tests/mock_plugin_manifest.php', $manifestPort, $manifestEnv, $tmp . '/mock.log');

try {
    $login = plReq('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', 'admin123-https://github.com/alist-org/alist')]);
    $token = (string) ($login['json']['data']['token'] ?? '');
    $auth = ['Authorization' => $token];
    plck($token !== '', 'admin login');

    $r = plReq('GET', $base . '/api/admin/plugin/list');
    plck(($r['json']['code'] ?? 0) !== 200, 'admin plugin list requires authentication', $r);
    $r = plReq('GET', $base . '/api/public/plugins');
    plck(($r['status'] ?? 0) === 200 && ($r['json']['code'] ?? 0) === 200 && ($r['json']['data'] ?? null) === [], 'public plugins initially returns empty list', $r['json'] ?? $r['body']);
    $r = plReq('GET', $base . '/api/admin/plugin/list', null, $auth);
    plck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['content'] ?? null) === [] && ($r['json']['data']['total'] ?? -1) === 0, 'admin plugin list initially empty', $r['json'] ?? $r['body']);

    $demo = [
        'id' => 'demo', 'name' => 'Demo Plugin', 'version' => '1.0.0', 'description' => 'Demo desc',
        'author' => 'Tester', 'homepage' => 'https://example.test/demo', 'repository' => 'https://github.com/example/demo',
        'icon' => 'https://example.test/demo.svg', 'type' => 'ui', 'enabled' => true, 'high_privilege' => false,
        'permissions' => ['fs.read', 'ui.widget'], 'entry_url' => '', 'script_content' => "console.log('demo')",
        'style_content' => '.demo{color:red}', 'config_schema' => [['key' => 'mode', 'label' => 'Mode', 'type' => 'select', 'options' => ['a', 'b'], 'defaultValue' => 'a']],
        'config_values' => ['mode' => 'b'], 'target_hooks' => ['global', 'file:menu'], 'is_builtin' => false, 'tags' => ['test'],
    ];
    $r = plReq('POST', $base . '/api/admin/plugin/install', $demo, $auth);
    $d = $r['json']['data'] ?? [];
    plck(($r['json']['code'] ?? 0) === 200 && ($r['json']['message'] ?? '') === 'Plugin installed successfully'
        && ($d['id'] ?? '') === 'demo' && ($d['name'] ?? '') === 'Demo Plugin' && ($d['permissions'] ?? []) === ['fs.read', 'ui.widget']
        && ($d['config_values']['mode'] ?? '') === 'b' && ($d['target_hooks'] ?? []) === ['global', 'file:menu']
        && ($d['tags'] ?? []) === ['test'] && ($d['style_content'] ?? '') === '.demo{color:red}',
        'install stores full plugin record and returns normalized plugin', $d);

    $r = plReq('POST', $base . '/api/admin/plugin/install', ['id' => 'defaults', 'name' => 'Defaults'], $auth);
    $def = $r['json']['data'] ?? [];
    plck(($r['json']['code'] ?? 0) === 200 && ($def['version'] ?? '') === '1.0.0' && ($def['author'] ?? '') === 'Unknown'
        && ($def['type'] ?? '') === 'ui' && ($def['enabled'] ?? false) === true && ($def['high_privilege'] ?? true) === false
        && ($def['permissions'] ?? null) === [] && ($def['entry_url'] ?? 'x') === '' && ($def['script_content'] ?? 'x') === ''
        && ($def['style_content'] ?? 'x') === '' && ($def['config_schema'] ?? null) === [] && ($def['config_values'] ?? ['x']) === []
        && ($def['target_hooks'] ?? []) === ['global'] && ($def['is_builtin'] ?? true) === false && ($def['tags'] ?? null) === []
        && ($def['created_at'] ?? '') !== '' && ($def['updated_at'] ?? '') !== '',
        'install applies OpenList-Worker defaults for missing fields', $def);

    $r = plReq('GET', $base . '/api/admin/plugin/list', null, $auth);
    plck(($r['json']['data']['total'] ?? -1) === 2 && count($r['json']['data']['content'] ?? []) === 2, 'plugin list returns total and content in insertion order', $r['json']['data'] ?? null);
    $r = plReq('GET', $base . '/api/admin/plugin/get?id=demo', null, $auth);
    plck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['id'] ?? '') === 'demo', 'plugin get returns plugin by id', $r['json'] ?? $r['body']);
    $r = plReq('GET', $base . '/api/admin/plugin/get', null, $auth);
    plck(($r['json']['code'] ?? 0) === 400 && ($r['json']['message'] ?? '') === 'id is required', 'plugin get without id returns 400 id is required', $r['json'] ?? $r['body']);
    $r = plReq('GET', $base . '/api/admin/plugin/get?id=missing', null, $auth);
    plck(($r['json']['code'] ?? 0) === 404 && ($r['json']['message'] ?? '') === 'Plugin not found', 'plugin get unknown id returns 404 Plugin not found', $r['json'] ?? $r['body']);

    // Public endpoint exposes only enabled plugins with frontend fields.
    $r = plReq('GET', $base . '/api/public/plugins');
    $pub = $r['json']['data'] ?? [];
    $pubIds = array_column($pub, 'id');
    plck(($r['json']['code'] ?? 0) === 200 && $pubIds === ['demo', 'defaults'] && isset($pub[0]['script_content'], $pub[0]['config_values']),
        'public plugins returns enabled plugins in order with script/style/config fields', $pub);

    // Re-install same id replaces fields, preserves created_at/default_config fallback.
    $before = plReq('GET', $base . '/api/admin/plugin/get?id=demo', null, $auth)['json']['data'] ?? [];
    $demo2 = $demo;
    unset($demo2['config_values']);
    $demo2['name'] = 'Demo Updated';
    $demo2['version'] = '1.1.0';
    $demo2['default_config'] = ['k' => 'v'];
    $r = plReq('POST', $base . '/api/admin/plugin/install', $demo2, $auth);
    $d2 = $r['json']['data'] ?? [];
    plck(($r['json']['code'] ?? 0) === 200 && ($d2['name'] ?? '') === 'Demo Updated' && ($d2['version'] ?? '') === '1.1.0'
        && ($d2['config_values']['k'] ?? '') === 'v' && ($d2['created_at'] ?? '') === ($before['created_at'] ?? ''),
        're-install replaces plugin, preserves created_at, falls back to default_config', [$before, $d2]);
    $r = plReq('GET', $base . '/api/admin/plugin/list', null, $auth);
    plck(($r['json']['data']['total'] ?? -1) === 2, 're-install does not duplicate plugin list');

    // Toggle.
    $r = plReq('POST', $base . '/api/admin/plugin/toggle', ['id' => 'defaults', 'enabled' => false], $auth);
    plck(($r['json']['code'] ?? 0) === 200 && ($r['json']['message'] ?? '') === 'Plugin disabled' && ($r['json']['data']['enabled'] ?? true) === false,
        'toggle explicit enabled=false returns Plugin disabled', $r['json'] ?? $r['body']);
    $pubIds = array_column(plReq('GET', $base . '/api/public/plugins')['json']['data'] ?? [], 'id');
    plck($pubIds === ['demo'], 'disabled plugin hidden from public plugins');
    $r = plReq('POST', $base . '/api/admin/plugin/toggle', ['id' => 'defaults'], $auth);
    plck(($r['json']['code'] ?? 0) === 200 && ($r['json']['message'] ?? '') === 'Plugin enabled' && ($r['json']['data']['enabled'] ?? false) === true,
        'toggle without enabled flips state and returns Plugin enabled', $r['json'] ?? $r['body']);
    $r = plReq('POST', $base . '/api/admin/plugin/toggle', [], $auth);
    plck(($r['json']['code'] ?? 0) === 400 && ($r['json']['message'] ?? '') === 'Plugin id is required', 'toggle without id returns 400');
    $r = plReq('POST', $base . '/api/admin/plugin/toggle', ['id' => 'missing'], $auth);
    plck(($r['json']['code'] ?? 0) === 404 && ($r['json']['message'] ?? '') === 'Plugin not found', 'toggle unknown id returns 404');

    // Update config values / privileges / enabled.
    $r = plReq('POST', $base . '/api/admin/plugin/update', ['id' => 'demo', 'config_values' => ['mode' => 'a'], 'high_privilege' => true, 'enabled' => false], $auth);
    $up = $r['json']['data'] ?? [];
    plck(($r['json']['code'] ?? 0) === 200 && ($r['json']['message'] ?? '') === 'Plugin updated successfully'
        && ($up['config_values']['mode'] ?? '') === 'a' && ($up['high_privilege'] ?? false) === true && ($up['enabled'] ?? true) === false
        && ($up['name'] ?? '') === 'Demo Updated' && ($up['created_at'] ?? '') === ($before['created_at'] ?? ''),
        'plugin update merges config/privilege/enabled fields', $up);
    $pubIds = array_column(plReq('GET', $base . '/api/public/plugins')['json']['data'] ?? [], 'id');
    plck($pubIds === ['defaults'], 'update disabled demo plugin and public list reflects it', $pubIds);
    $r = plReq('POST', $base . '/api/admin/plugin/update', ['name' => 'No Id'], $auth);
    plck(($r['json']['code'] ?? 0) === 400 && ($r['json']['message'] ?? '') === 'Plugin id is required', 'update without id returns 400');
    $r = plReq('POST', $base . '/api/admin/plugin/update', ['id' => 'missing'], $auth);
    plck(($r['json']['code'] ?? 0) === 404 && ($r['json']['message'] ?? '') === 'Plugin not found', 'update unknown id returns 404');

    // Install by manifest URL (manifest + body overrides).
    $r = plReq('POST', $base . '/api/admin/plugin/install', ['manifest_url' => $manifestBase . '/manifest.json', 'high_privilege' => true, 'permissions' => ['fs.write']], $auth);
    $rm = $r['json']['data'] ?? [];
    plck(($r['json']['code'] ?? 0) === 200 && ($rm['id'] ?? '') === 'remote-plugin' && ($rm['name'] ?? '') === 'Remote Plugin'
        && ($rm['version'] ?? '') === '2.1.0' && ($rm['entry_url'] ?? '') === 'https://example.test/entry.js'
        && ($rm['script_content'] ?? '') === "console.log('remote plugin')" && ($rm['high_privilege'] ?? false) === true
        && ($rm['permissions'] ?? []) === ['fs.write'] && ($rm['config_values']['mode'] ?? '') === 'basic'
        && ($rm['target_hooks'] ?? []) === ['file:menu'],
        'manifest_url install fetches manifest and applies request overrides', $rm);
    $pubIds = array_column(plReq('GET', $base . '/api/public/plugins')['json']['data'] ?? [], 'id');
    plck(in_array('remote-plugin', $pubIds, true) && !in_array('demo', $pubIds, true), 'manifest-installed plugin is enabled and public', $pubIds);

    $r = plReq('POST', $base . '/api/admin/plugin/install', ['manifest_url' => $manifestBase . '/bad-status'], $auth);
    plck(($r['json']['code'] ?? 0) === 400 && ($r['json']['message'] ?? '') === 'Failed to fetch plugin manifest from URL: HTTP 404',
        'manifest URL non-2xx returns Worker-compatible 400 error', $r['json'] ?? $r['body']);
    $r = plReq('POST', $base . '/api/admin/plugin/install', ['manifest_url' => $manifestBase . '/bad-json'], $auth);
    plck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'Network error fetching plugin manifest'),
        'manifest URL invalid JSON returns 400 network/parse error', $r['json'] ?? $r['body']);
    $r = plReq('POST', $base . '/api/admin/plugin/install', ['name' => 'No Id'], $auth);
    plck(($r['json']['code'] ?? 0) === 400 && ($r['json']['message'] ?? '') === 'Plugin id and name are required', 'install missing id returns 400');
    $r = plReq('POST', $base . '/api/admin/plugin/install', ['id' => 'only-id'], $auth);
    plck(($r['json']['code'] ?? 0) === 400 && ($r['json']['message'] ?? '') === 'Plugin id and name are required', 'install missing name returns 400');

    // Batch save raw array and {"plugins": [...]}, invalid shape.
    $list = plReq('GET', $base . '/api/admin/plugin/list', null, $auth)['json']['data']['content'] ?? [];
    $batch = [];
    foreach ($list as $p) {
        if (($p['id'] ?? '') === 'remote-plugin') {
            $p['name'] = 'Remote Batch';
            $p['enabled'] = true;
            $batch[] = $p;
        }
    }
    $batch[] = array_merge($demo, ['id' => 'batch1', 'name' => 'Batch Plugin', 'enabled' => true, 'high_privilege' => false, 'config_values' => ['mode' => 'b']]);
    $r = plReq('POST', $base . '/api/admin/plugin/batch_save', $batch, $auth);
    plck(($r['json']['code'] ?? 0) === 200 && ($r['json']['message'] ?? '') === 'Plugins saved successfully' && ($r['json']['data']['count'] ?? -1) === 2,
        'batch_save raw array replaces all plugins and returns count', $r['json'] ?? $r['body']);
    $list2 = plReq('GET', $base . '/api/admin/plugin/list', null, $auth)['json']['data']['content'] ?? [];
    plck(array_column($list2, 'id') === ['remote-plugin', 'batch1'] && ($list2[0]['name'] ?? '') === 'Remote Batch' && ($list2[1]['config_values']['mode'] ?? '') === 'b',
        'batch_save preserves order and imported fields', $list2);
    $r = plReq('POST', $base . '/api/admin/plugin/batch_save', ['plugins' => [$batch[1]]], $auth);
    $list3 = plReq('GET', $base . '/api/admin/plugin/list', null, $auth)['json']['data']['content'] ?? [];
    plck(($r['json']['code'] ?? 0) === 200 && array_column($list3, 'id') === ['batch1'], 'batch_save wrapped {"plugins":[...]} form works', $list3);
    $r = plReq('POST', $base . '/api/admin/plugin/batch_save', ['foo' => 1], $auth);
    plck(($r['json']['code'] ?? 0) === 400 && ($r['json']['message'] ?? '') === 'plugins array is required', 'batch_save invalid shape returns 400');

    // Delete via query id, body id, missing, unknown.
    $r = plReq('POST', $base . '/api/admin/plugin/delete?id=batch1', null, $auth);
    plck(($r['json']['code'] ?? 0) === 200 && ($r['json']['message'] ?? '') === 'Plugin deleted successfully' && array_key_exists('data', $r['json'] ?? []) && $r['json']['data'] === null,
        'delete by query id removes plugin', $r['json'] ?? $r['body']);
    $r = plReq('POST', $base . '/api/admin/plugin/delete?id=batch1', null, $auth);
    plck(($r['json']['code'] ?? 0) === 404 && ($r['json']['message'] ?? '') === 'Plugin not found', 'delete unknown id returns 404');
    $r = plReq('POST', $base . '/api/admin/plugin/delete', [], $auth);
    plck(($r['json']['code'] ?? 0) === 400 && ($r['json']['message'] ?? '') === 'Plugin id is required', 'delete without id returns 400');
    plReq('POST', $base . '/api/admin/plugin/install', $demo, $auth);
    plReq('POST', $base . '/api/admin/plugin/install', ['id' => 'persist', 'name' => 'Persist Plugin'], $auth);
    $r = plReq('POST', $base . '/api/admin/plugin/delete', ['id' => 'demo'], $auth);
    plck(($r['json']['code'] ?? 0) === 200, 'delete via JSON body id works and leaves persist plugin', $r['json'] ?? $r['body']);

    // Persistence in x_plugins table across a fresh Store/Config/PluginStore instance.
    putenv('OPENLIST_DATA=' . $data);
    $_ENV['OPENLIST_DATA'] = $data;
    $_SERVER['OPENLIST_DATA'] = $data;
    $cfg = Config::load($root);
    $fresh = new PluginStore(new Store($cfg));
    $freshAll = $fresh->all();
    $freshIds = array_column($freshAll, 'id');
    $r = plReq('GET', $base . '/api/admin/plugin/list', null, $auth);
    plck($freshIds === ['persist'] && $freshIds === array_column($r['json']['data']['content'] ?? [], 'id') && count($freshIds) === 1,
        'plugins persist in additive x_plugins table across Store instances', $freshIds);
    $cols = [];
    foreach ((new Store($cfg))->pdo()->query('PRAGMA table_info("' . $cfg->tablePrefix . 'plugins")')->fetchAll() as $ci) {
        $cols[] = (string) $ci['name'];
    }
    plck(array_diff(['id', 'name', 'version', 'enabled', 'high_privilege', 'permissions', 'entry_url', 'script_content', 'style_content', 'config_schema', 'config_values', 'target_hooks', 'is_builtin', 'tags', 'created_at', 'updated_at'], $cols) === [],
        'x_plugins schema matches OpenList-Worker plugin columns', $cols);
} finally {
    foreach ([$procApp, $procMock] as $p) {
        if (is_resource($p)) {
            @proc_terminate($p);
            @proc_close($p);
        }
    }
    putenv('OPENLIST_DATA');
    unset($_ENV['OPENLIST_DATA'], $_SERVER['OPENLIST_DATA']);
    plrm($tmp);
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
