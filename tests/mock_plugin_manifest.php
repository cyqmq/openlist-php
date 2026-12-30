<?php

declare(strict_types=1);

/** Mock plugin manifest server for tests/plugin_api_smoke.php. */
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
if ($path === '/manifest.json') {
    header('Content-Type: application/json');
    echo json_encode([
        'id' => 'remote-plugin',
        'name' => 'Remote Plugin',
        'version' => '2.1.0',
        'description' => 'Plugin loaded from manifest URL',
        'author' => 'Manifest Author',
        'homepage' => 'https://example.test/remote',
        'repository' => 'https://github.com/example/remote-plugin',
        'icon' => 'https://example.test/remote.svg',
        'type' => 'ui',
        'entry_url' => 'https://example.test/entry.js',
        'script_content' => "console.log('remote plugin')",
        'style_content' => '.remote{color:blue}',
        'config_schema' => [['key' => 'apiKey', 'label' => 'API Key', 'type' => 'string']],
        'default_config' => ['apiKey' => '', 'mode' => 'basic'],
        'permissions' => ['fs.read'],
        'target_hooks' => ['file:menu'],
        'tags' => ['remote'],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
if ($path === '/bad-status') {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'not found']);
    exit;
}
if ($path === '/bad-json') {
    header('Content-Type: application/json');
    echo 'not-json';
    exit;
}
http_response_code(404);
header('Content-Type: application/json');
echo json_encode(['error' => 'not_found']);
