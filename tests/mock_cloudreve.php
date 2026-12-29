<?php

declare(strict_types=1);

/**
 * Minimal mock of the Cloudreve V3 API (/api/v3) for tests.
 *
 * Run with:
 *   $env:MOCK_CLOUDREVE_STATE="...\mock-cloudreve"; php -S 127.0.0.1:5252 tests/mock_cloudreve.php
 *
 * Account: clouduser / cloudpass (session cookie VALIDCOOKIE). Upload sessions
 * use 8-byte chunks so small uploads exercise multiple chunk requests.
 */

$stateDir = getenv('MOCK_CLOUDREVE_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-cloudreve');
if (!is_dir($stateDir)) {
    @mkdir($stateDir, 0777, true);
}
$stateFile = $stateDir . DIRECTORY_SEPARATOR . 'state.json';
$validCookie = 'VALIDCOOKIE';
$chunkSize = 8;

function cload(string $file): array
{
    if (!is_file($file)) {
        return ['objects' => [], 'sessions' => [], 'login_count' => 0];
    }
    $d = json_decode((string) @file_get_contents($file), true);
    if (!is_array($d)) {
        return ['objects' => [], 'sessions' => [], 'login_count' => 0];
    }
    $d['objects'] = is_array($d['objects'] ?? null) ? $d['objects'] : [];
    $d['sessions'] = is_array($d['sessions'] ?? null) ? $d['sessions'] : [];
    $d['login_count'] = (int) ($d['login_count'] ?? 0);
    return $d;
}
function csave(string $file, array $state): void
{
    $tmp = $file . '.tmp' . getmypid();
    file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    @rename($tmp, $file);
}
function cjson(int $code, string $msg, mixed $data = null): void
{
    header('Content-Type: application/json');
    echo json_encode(['code' => $code, 'msg' => $msg, 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function cid(string $path): string
{
    return 'obj-' . substr(md5($path), 0, 16);
}
function cnorm(string $path): ?string
{
    $path = '/' . ltrim(str_replace('\\', '/', $path), '/');
    $parts = [];
    foreach (explode('/', $path) as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            return null;
        }
        $parts[] = $seg;
    }
    return '/' . implode('/', $parts);
}
function cparent(string $path): string
{
    if ($path === '/') {
        return '/';
    }
    $pos = strrpos($path, '/');
    return $pos === false || $pos === 0 ? '/' : substr($path, 0, $pos);
}
function cjoin(string $parent, string $name): string
{
    return $parent === '/' ? '/' . $name : $parent . '/' . $name;
}
function cexists(array $objects, string $path): bool
{
    return $path === '/' || isset($objects[$path]);
}
function cisdir(array $objects, string $path): bool
{
    return $path === '/' || (($objects[$path]['type'] ?? '') === 'dir');
}
function ciso(int $ts): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $ts > 0 ? $ts : time());
}
function cobjOut(string $path, array $obj): array
{
    return [
        'id' => (string) ($obj['id'] ?? cid($path)),
        'name' => (string) ($obj['name'] ?? basename($path)),
        'path' => $path,
        'pic' => (string) ($obj['pic'] ?? ''),
        'size' => (int) ($obj['size'] ?? 0),
        'type' => (string) ($obj['type'] ?? 'file'),
        'date' => ciso((int) ($obj['date'] ?? time())),
        'create_date' => ciso((int) ($obj['create_date'] ?? ($obj['date'] ?? time()))),
        'source_enabled' => true,
    ];
}
function cfindId(array $objects, string $id): ?string
{
    foreach ($objects as $p => $o) {
        if ((string) ($o['id'] ?? cid($p)) === $id) {
            return $p;
        }
    }
    return null;
}
function crm(array &$objects, string $path): void
{
    unset($objects[$path]);
    $prefix = $path . '/';
    foreach (array_keys($objects) as $p) {
        if (str_starts_with($p, $prefix)) {
            unset($objects[$p]);
        }
    }
}
function csubtree(array $objects, string $path): array
{
    $out = [];
    foreach ($objects as $p => $o) {
        if ($p === $path || str_starts_with($p, $path . '/')) {
            $out[$p] = $o;
        }
    }
    return $out;
}
function cdirSize(array $objects, string $path): int
{
    $sum = 0;
    $prefix = $path === '/' ? '/' : $path . '/';
    foreach ($objects as $p => $o) {
        if (str_starts_with($p, $prefix) && ($o['type'] ?? 'file') === 'file') {
            $sum += (int) ($o['size'] ?? 0);
        }
    }
    return $sum;
}
function cheader(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$key])) {
        return trim((string) $_SERVER[$key]);
    }
    if (strtolower($name) === 'cookie') {
        if (isset($_SERVER['HTTP_COOKIE'])) {
            return trim((string) $_SERVER['HTTP_COOKIE']);
        }
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower((string) $k) === strtolower($name)) {
                return trim((string) $v);
            }
        }
    }
    return '';
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$rawPath = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
$query = [];
parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?: ''), $query);
$baseUrl = 'http://' . (string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:5252');
$state = cload($stateFile);
$objects = &$state['objects'];
$sessions = &$state['sessions'];

if ($rawPath === '/file-target' && ($method === 'GET' || $method === 'HEAD')) {
    $id = (string) ($query['id'] ?? '');
    $path = cfindId($objects, $id);
    if ($path === null || !isset($objects[$path]) || ($objects[$path]['type'] ?? 'file') !== 'file') {
        http_response_code(404);
        exit;
    }
    $content = base64_decode((string) ($objects[$path]['content'] ?? ''));
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . strlen($content));
    if ($method === 'GET') {
        echo $content;
    }
    exit;
}
if ($rawPath === '/thumb-target' || (str_starts_with($rawPath, '/thumb-target'))) {
    header('Content-Type: image/png');
    echo base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/lK3Q6wAAAABJRU5ErkJggg==');
    exit;
}

if (!str_starts_with($rawPath, '/api/v3')) {
    http_response_code(404);
    cjson(404, 'not found');
}
$sub = substr($rawPath, strlen('/api/v3'));
if ($sub === '') {
    $sub = '/';
}
$bodyRaw = (string) file_get_contents('php://input');
$body = json_decode($bodyRaw, true);
if (!is_array($body)) {
    $body = [];
}


if ($sub === '/site/config' && $method === 'GET') {
    cjson(0, '', ['loginCaptcha' => false, 'captcha_type' => 'none']);
}
if ($sub === '/user/session' && $method === 'POST') {
    $username = (string) ($body['username'] ?? '');
    $password = (string) ($body['Password'] ?? ($body['password'] ?? ''));
    if ($username !== 'clouduser' || $password !== 'cloudpass') {
        cjson(401, 'invalid credentials');
    }
    $state['login_count'] = (int) $state['login_count'] + 1;
    csave($stateFile, $state);
    header('Set-Cookie: cloudreve-session=' . $validCookie . '; Path=/; HttpOnly');
    cjson(0, '', ['id' => '1', 'email' => 'clouduser@example.com', 'nickname' => 'clouduser', 'status' => 1]);
}

// Everything else requires the session cookie.
if (cheader('Cookie') !== 'cloudreve-session=' . $validCookie) {
    cjson(401, 'Unauthorized');
}

if ($method === 'GET' && preg_match('#^/directory(?:/(.*))?$#', $sub, $m)) {
    $path = cnorm(isset($m[1]) ? rawurldecode('/' . $m[1]) : '/');
    if ($path === null || !cexists($objects, $path) || !cisdir($objects, $path)) {
        cjson(404, 'directory not exist');
    }
    $children = [];
    foreach ($objects as $p => $o) {
        if (cparent($p) === $path) {
            $children[] = cobjOut($p, $o);
        }
    }
    usort($children, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
    cjson(0, '', [
        'parent' => $path,
        'objects' => $children,
        'policy' => ['id' => 'policy-local', 'name' => 'local', 'type' => 'local', 'max_size' => 0, 'file_type' => []],
    ]);
}

if ($method === 'PUT' && $sub === '/directory') {
    $path = cnorm((string) ($body['path'] ?? ''));
    if ($path === null || $path === '/') {
        cjson(400, 'invalid path');
    }
    if (!cexists($objects, cparent($path)) || !cisdir($objects, cparent($path))) {
        cjson(404, 'parent not exist');
    }
    if (isset($objects[$path])) {
        cjson(409, 'object exists');
    }
    if (str_contains($path, '/')) {
        $parent = cparent($path);
        if (!cexists($objects, $parent)) {
            cjson(404, 'parent not exist');
        }
    }
    $now = time();
    $objects[$path] = ['id' => cid($path), 'name' => basename($path), 'type' => 'dir', 'size' => 0, 'content' => '', 'date' => $now, 'create_date' => $now];
    csave($stateFile, $state);
    cjson(0, '', null);
}

if ($method === 'POST' && $sub === '/file/create') {
    $path = cnorm((string) ($body['path'] ?? ''));
    if ($path === null || $path === '/' || !cexists($objects, cparent($path)) || !cisdir($objects, cparent($path))) {
        cjson(404, 'parent not exist');
    }
    $now = time();
    $objects[$path] = ['id' => cid($path), 'name' => basename($path), 'type' => 'file', 'size' => 0, 'content' => '', 'date' => $now, 'create_date' => $now];
    csave($stateFile, $state);
    cjson(0, '', null);
}

if ($method === 'PUT' && $sub === '/file/upload') {
    $dir = cnorm((string) ($body['path'] ?? '/'));
    $name = trim((string) ($body['name'] ?? ''));
    if ($dir === null || !cexists($objects, $dir) || !cisdir($objects, $dir)) {
        cjson(404, 'directory not exist');
    }
    if ($name === '' || str_contains($name, '/')) {
        cjson(400, 'invalid name');
    }
    $sid = bin2hex(random_bytes(12));
    $sessions[$sid] = [
        'dir' => $dir,
        'name' => $name,
        'size' => (int) ($body['size'] ?? 0),
        'last_modified' => (int) ($body['last_modified'] ?? 0),
        'chunks' => [],
    ];
    csave($stateFile, $state);
    cjson(0, '', [
        'sessionID' => $sid,
        'chunkSize' => $chunkSize,
        'expires' => time() + 3600,
        'uploadURLs' => [],
        'credential' => '',
    ]);
}

if ($method === 'POST' && preg_match('#^/file/upload/([a-f0-9]+)/(\d+)$#', $sub, $m)) {
    $sid = $m[1];
    $idx = (int) $m[2];
    if (!isset($sessions[$sid])) {
        cjson(404, 'upload session not exist');
    }
    $chunks = (array) ($sessions[$sid]['chunks'] ?? []);
    $chunks[(string) $idx] = base64_encode($bodyRaw);
    $sessions[$sid]['chunks'] = $chunks;
    $received = 0;
    foreach ($chunks as $c) {
        $received += strlen(base64_decode((string) $c));
    }
    $size = (int) $sessions[$sid]['size'];
    if ($received >= $size) {
        ksort($chunks, SORT_NUMERIC);
        $full = '';
        foreach ($chunks as $c) {
            $full .= base64_decode((string) $c);
        }
        $path = cjoin((string) $sessions[$sid]['dir'], (string) $sessions[$sid]['name']);
        $lm = (int) $sessions[$sid]['last_modified'];
        $date = $lm > 1000000000000 ? intdiv($lm, 1000) : ($lm > 0 ? $lm : time());
        $now = time();
        $existing = $objects[$path] ?? null;
        $objects[$path] = [
            'id' => $existing['id'] ?? cid($path),
            'name' => basename($path),
            'type' => 'file',
            'size' => strlen($full),
            'content' => base64_encode($full),
            'date' => $date,
            'create_date' => $existing['create_date'] ?? $now,
        ];
        unset($sessions[$sid]);
        csave($stateFile, $state);
        cjson(0, '', null);
    }
    csave($stateFile, $state);
    cjson(0, '', null);
}

if ($method === 'DELETE' && preg_match('#^/file/upload/([a-f0-9]+)$#', $sub, $m)) {
    unset($sessions[$m[1]]);
    csave($stateFile, $state);
    cjson(0, '', null);
}

if ($method === 'PUT' && preg_match('#^/file/download/([^/]+)$#', $sub, $m)) {
    $id = rawurldecode($m[1]);
    $path = cfindId($objects, $id);
    if ($path === null || ($objects[$path]['type'] ?? 'file') !== 'file') {
        cjson(404, 'object not found');
    }
    cjson(0, '', $baseUrl . '/file-target?id=' . rawurlencode($id));
}

if ($method === 'GET' && preg_match('#^/file/thumb/([^/]+)$#', $sub, $m)) {
    $id = rawurldecode($m[1]);
    $path = cfindId($objects, $id);
    if ($path === null) {
        cjson(404, 'object not found');
    }
    header('Location: ' . $baseUrl . '/thumb-target?id=' . rawurlencode($id));
    http_response_code(302);
    exit;
}

if ($method === 'GET' && preg_match('#^/object/property/([^/]+)$#', $sub, $m)) {
    $id = rawurldecode($m[1]);
    $path = cfindId($objects, $id);
    if ($path === null) {
        cjson(404, 'object not found');
    }
    $size = cisdir($objects, $path) ? cdirSize($objects, $path) : (int) ($objects[$path]['size'] ?? 0);
    cjson(0, '', ['size' => $size]);
}

if ($method === 'PATCH' && $sub === '/object') {
    if (($body['action'] ?? '') !== 'move') {
        cjson(400, 'unsupported action');
    }
    $dst = cnorm((string) ($body['dst'] ?? '/'));
    if ($dst === null || !cexists($objects, $dst) || !cisdir($objects, $dst)) {
        cjson(404, 'destination not exist');
    }
    $src = is_array($body['src'] ?? null) ? $body['src'] : [];
    $ids = array_merge((array) ($src['dirs'] ?? []), (array) ($src['items'] ?? []));
    foreach ($ids as $id) {
        $path = cfindId($objects, (string) $id);
        if ($path === null) {
            cjson(404, 'source not found');
        }
        $destPath = cjoin($dst, basename($path));
        if ($destPath === $path) {
            continue;
        }
        if (cexists($objects, $destPath)) {
            crm($objects, $destPath);
        }
        $tree = csubtree($objects, $path);
        foreach ($tree as $p => $o) {
            unset($objects[$p]);
        }
        foreach ($tree as $p => $o) {
            $objects[$destPath . substr($p, strlen($path))] = $o;
        }
    }
    csave($stateFile, $state);
    cjson(0, '', null);
}

if ($method === 'PATCH' && $sub === '/object/rename') {
    $src = is_array($body['src'] ?? null) ? $body['src'] : [];
    $ids = array_merge((array) ($src['dirs'] ?? []), (array) ($src['items'] ?? []));
    $newName = trim((string) ($body['new_name'] ?? ''));
    if ($newName === '' || str_contains($newName, '/')) {
        cjson(400, 'invalid name');
    }
    foreach ($ids as $id) {
        $path = cfindId($objects, (string) $id);
        if ($path === null) {
            cjson(404, 'source not found');
        }
        $destPath = cjoin(cparent($path), $newName);
        if ($destPath === $path) {
            continue;
        }
        if (cexists($objects, $destPath)) {
            cjson(409, 'destination exists');
        }
        $tree = csubtree($objects, $path);
        foreach ($tree as $p => $o) {
            unset($objects[$p]);
        }
        foreach ($tree as $p => $o) {
            $newPath = $destPath . substr($p, strlen($path));
            if ($p === $path) {
                $o['name'] = $newName;
            }
            $objects[$newPath] = $o;
        }
    }
    csave($stateFile, $state);
    cjson(0, '', null);
}

if ($method === 'POST' && $sub === '/object/copy') {
    $dst = cnorm((string) ($body['dst'] ?? '/'));
    if ($dst === null || !cexists($objects, $dst) || !cisdir($objects, $dst)) {
        cjson(404, 'destination not exist');
    }
    $src = is_array($body['src'] ?? null) ? $body['src'] : [];
    $ids = array_merge((array) ($src['dirs'] ?? []), (array) ($src['items'] ?? []));
    foreach ($ids as $id) {
        $path = cfindId($objects, (string) $id);
        if ($path === null) {
            cjson(404, 'source not found');
        }
        $destPath = cjoin($dst, basename($path));
        if (str_starts_with($destPath . '/', $path . '/')) {
            cjson(400, 'cannot copy into itself');
        }
        if (cexists($objects, $destPath)) {
            crm($objects, $destPath);
        }
        $tree = csubtree($objects, $path);
        foreach ($tree as $p => $o) {
            $newPath = $destPath . substr($p, strlen($path));
            $o['id'] = cid($newPath);
            $objects[$newPath] = $o;
        }
    }
    csave($stateFile, $state);
    cjson(0, '', null);
}

if ($method === 'DELETE' && $sub === '/object') {
    // Cloudreve's remove body is the source reference itself: {"dirs":[],"items":[]}.
    $src = $body;
    $ids = array_merge((array) ($src['dirs'] ?? []), (array) ($src['items'] ?? []));
    foreach ($ids as $id) {
        $path = cfindId($objects, (string) $id);
        if ($path !== null) {
            crm($objects, $path);
        }
    }
    csave($stateFile, $state);
    cjson(0, '', null);
}

if ($method === 'GET' && $sub === '/user/storage') {
    $used = cdirSize($objects, '/');
    $total = 10 * 1024 * 1024 * 1024;
    cjson(0, '', ['used' => $used, 'free' => $total - $used, 'total' => $total]);
}

if (preg_match('#^/callback/(onedrive/finish|s3)/#', $sub)) {
    cjson(0, '', null);
}

cjson(404, 'unknown endpoint: ' . $sub);
