<?php

declare(strict_types=1);

/** Mock aria2 / qBittorrent / Transmission HTTP endpoints for offline download tests. */
$stateFile = getenv('MOCK_CLIENTS_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-clients.json');
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$raw = (string) file_get_contents('php://input');
function mcState(string $file, ?array $add = null): array
{
    $d = is_file($file) ? json_decode((string) @file_get_contents($file), true) : [];
    if (!is_array($d)) {
        $d = [];
    }
    if ($add !== null) {
        $d[] = $add;
        @file_put_contents($file, json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    return $d;
}
if ($path === '/aria2/jsonrpc' && $method === 'POST') {
    $j = json_decode($raw, true);
    if (!is_array($j) || ($j['method'] ?? '') !== 'aria2.addUri') {
        header('Content-Type: application/json');
        echo json_encode(['jsonrpc' => '2.0', 'id' => $j['id'] ?? null, 'error' => ['code' => -32601, 'message' => 'bad method']]);
        exit;
    }
    $params = $j['params'] ?? [];
    if (($params[0] ?? '') !== 'token:s3') {
        header('Content-Type: application/json');
        echo json_encode(['jsonrpc' => '2.0', 'id' => $j['id'] ?? null, 'error' => ['code' => 1, 'message' => 'bad token']]);
        exit;
    }
    mcState($stateFile, ['client' => 'aria2', 'params' => $params]);
    header('Content-Type: application/json');
    echo json_encode(['jsonrpc' => '2.0', 'id' => $j['id'] ?? null, 'result' => 'gid-123']);
    exit;
}
if ($path === '/qbit/api/v2/auth/login' && $method === 'POST') {
    parse_str($raw, $f);
    if (($f['username'] ?? '') !== 'user' || ($f['password'] ?? '') !== 'pass') {
        http_response_code(403);
        echo 'Fails.';
        exit;
    }
    header('Set-Cookie: SID=abc123; Path=/');
    echo 'Ok.';
    exit;
}
if ($path === '/qbit/api/v2/torrents/add' && $method === 'POST') {
    if (!str_contains((string) ($_SERVER['HTTP_COOKIE'] ?? ''), 'SID=abc123')) {
        http_response_code(403);
        echo 'Fails.';
        exit;
    }
    mcState($stateFile, ['client' => 'qbit', 'fields' => $_POST]);
    echo 'Ok.';
    exit;
}
if ($path === '/trans/rpc' && $method === 'POST') {
    $sid = (string) ($_SERVER['HTTP_X_TRANSMISSION_SESSION_ID'] ?? '');
    if ($sid !== 'sess123') {
        http_response_code(409);
        header('X-Transmission-Session-Id: sess123');
        echo 'Conflict';
        exit;
    }
    $j = json_decode($raw, true);
    if (!is_array($j) || ($j['method'] ?? '') !== 'torrent-add') {
        header('Content-Type: application/json');
        echo json_encode(['result' => 'bad method']);
        exit;
    }
    mcState($stateFile, ['client' => 'transmission', 'args' => $j['arguments'] ?? []]);
    header('Content-Type: application/json');
    echo json_encode(['result' => 'success', 'arguments' => ['torrent-added' => ['id' => 1]]]);
    exit;
}
if ($path === '/cover.png') {
    header('Content-Type: image/png');
    echo base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2n0kAAAAASUVORK5CYII=');
    exit;
}
http_response_code(404);
header('Content-Type: text/plain');
echo 'not found';
