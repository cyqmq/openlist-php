<?php

declare(strict_types=1);

/**
 * Minimal mock of the Yandex Disk REST API + online token-renew API for tests.
 *
 * Run with:
 *   $env:MOCK_YANDEX_STATE="...\mock-yandex"; php -S 127.0.0.1:5250 tests/mock_yandex.php
 *
 * First renew call returns an expired access token (to exercise UnauthorizedError
 * refresh+retry); subsequent calls return ACCESS-TOKEN-1. Refresh tokens starting
 * with "REFRESH-TOKEN" are accepted.
 */

$stateDir = getenv('MOCK_YANDEX_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-yandex');
if (!is_dir($stateDir)) {
    @mkdir($stateDir, 0777, true);
}
$stateFile = $stateDir . DIRECTORY_SEPARATOR . 'state.json';

function yload(string $file): array
{
    if (!is_file($file)) {
        return ['objects' => [], 'renew_count' => 0];
    }
    $d = json_decode((string) @file_get_contents($file), true);
    if (!is_array($d)) {
        return ['objects' => [], 'renew_count' => 0];
    }
    $d['objects'] = is_array($d['objects'] ?? null) ? $d['objects'] : [];
    $d['renew_count'] = (int) ($d['renew_count'] ?? 0);
    return $d;
}
function ysave(string $file, array $state): void
{
    $tmp = $file . '.tmp' . getmypid();
    file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    @rename($tmp, $file);
}
function ynid(string $path): string
{
    return 'disk:' . $path;
}
function ynow(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}
function yresource(string $path, array $obj): array
{
    $name = $path === '/' ? 'disk' : basename($path);
    $out = [
        'name' => $name,
        'path' => ynid($path),
        'type' => $obj['type'] ?? 'file',
        'size' => (int) ($obj['size'] ?? 0),
        'created' => gmdate('Y-m-d\TH:i:s\Z', (int) ($obj['created'] ?? ($obj['modified'] ?? time()))),
        'modified' => gmdate('Y-m-d\TH:i:s\Z', (int) ($obj['modified'] ?? time())),
        'resource_id' => substr(sha1($path), 0, 16),
    ];
    if (($obj['type'] ?? 'file') === 'file') {
        $out['mime_type'] = 'application/octet-stream';
    }
    return $out;
}
function yjson(int $status, mixed $data): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function yerror(int $status, string $error, string $description): void
{
    yjson($status, ['error' => $error, 'description' => $description, 'message' => $description]);
}
function ynorm(string $path): ?string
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
function yexists(array $objects, string $path): bool
{
    return $path === '/' || isset($objects[$path]);
}
function yisDir(array $objects, string $path): bool
{
    return $path === '/' || (($objects[$path]['type'] ?? '') === 'dir');
}
function yparentExists(array $objects, string $path): bool
{
    $parent = dirname($path);
    if ($parent === '.' || $parent === '\\' || $parent === '') {
        $parent = '/';
    }
    return yexists($objects, $parent) && yisDir($objects, $parent);
}
function yheader(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$key])) {
        return trim((string) $_SERVER[$key]);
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
function yrmTree(array &$objects, string $path): void
{
    unset($objects[$path]);
    $prefix = $path . '/';
    foreach (array_keys($objects) as $p) {
        if (str_starts_with($p, $prefix)) {
            unset($objects[$p]);
        }
    }
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
$query = [];
parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?: ''), $query);
$baseUrl = 'http://' . (string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:5250');
$state = yload($stateFile);
$objects = &$state['objects'];

if ($path === '/renewapi') {
    $refresh = (string) ($query['refresh_ui'] ?? '');
    if (!str_starts_with($refresh, 'REFRESH-TOKEN')) {
        yjson(200, ['text' => 'invalid refresh token']);
    }
    $state['renew_count'] = (int) $state['renew_count'] + 1;
    ysave($stateFile, $state);
    if ($state['renew_count'] === 1) {
        yjson(200, ['refresh_token' => $refresh, 'access_token' => 'EXPIRED-TOKEN']);
    }
    yjson(200, ['refresh_token' => $refresh, 'access_token' => 'ACCESS-TOKEN-1']);
}

if ($path === '/upload-target' && $method === 'PUT') {
    $p = ynorm((string) ($query['path'] ?? ''));
    if ($p === null || $p === '/' || !yparentExists($objects, $p)) {
        yerror(409, 'DiskPathDoesntExistsError', 'Parent path does not exist');
    }
    $content = (string) file_get_contents('php://input');
    $now = time();
    $objects[$p] = ['type' => 'file', 'size' => strlen($content), 'content' => base64_encode($content), 'modified' => $now, 'created' => $now];
    ysave($stateFile, $state);
    http_response_code(201);
    exit;
}

if ($path === '/download-target' && ($method === 'GET' || $method === 'HEAD')) {
    $p = ynorm((string) ($query['path'] ?? ''));
    if ($p === null || !isset($objects[$p]) || ($objects[$p]['type'] ?? 'file') !== 'file') {
        http_response_code(404);
        exit;
    }
    $content = base64_decode((string) ($objects[$p]['content'] ?? ''));
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . strlen($content));
    if ($method === 'GET') {
        echo $content;
    }
    exit;
}

if (str_starts_with($path, '/v1/disk/resources')) {
    $auth = yheader('Authorization');
    if ($auth !== 'OAuth ACCESS-TOKEN-1') {
        yerror(401, 'UnauthorizedError', 'Unauthorized');
    }
    $sub = substr($path, strlen('/v1/disk/resources'));
    if ($sub === '/download' && $method === 'GET') {
        $p = ynorm((string) ($query['path'] ?? ''));
        if ($p === null || !isset($objects[$p]) || ($objects[$p]['type'] ?? 'file') !== 'file') {
            yerror(404, 'DiskNotFoundError', 'Resource not found');
        }
        yjson(200, ['href' => $baseUrl . '/download-target?path=' . rawurlencode($p), 'method' => 'GET', 'templated' => false]);
    }
    if ($sub === '/upload' && $method === 'GET') {
        $p = ynorm((string) ($query['path'] ?? ''));
        if ($p === null || $p === '/') {
            yerror(400, 'DiskPathInvalidError', 'Invalid path');
        }
        if (isset($objects[$p]) && ($query['overwrite'] ?? '') !== 'true') {
            yerror(409, 'DiskPathPointsToExistentDirectoryError', 'Resource already exists');
        }
        if (!yparentExists($objects, $p)) {
            yerror(409, 'DiskPathDoesntExistsError', 'Parent path does not exist');
        }
        yjson(200, ['href' => $baseUrl . '/upload-target?path=' . rawurlencode($p), 'method' => 'PUT', 'templated' => false]);
    }
    if (($sub === '/move' || $sub === '/copy') && $method === 'POST') {
        $from = ynorm((string) ($query['from'] ?? ''));
        $to = ynorm((string) ($query['path'] ?? ''));
        if ($from === null || $to === null || $from === '/' || !isset($objects[$from])) {
            yerror(404, 'DiskNotFoundError', 'Resource not found');
        }
        if (!yparentExists($objects, $to) || $to === $from) {
            yerror(409, 'DiskPathDoesntExistsError', 'Parent path does not exist');
        }
        if (isset($objects[$to]) && ($query['overwrite'] ?? '') !== 'true') {
            yerror(409, 'DiskPathPointsToExistentDirectoryError', 'Resource already exists');
        }
        $prefix = $from . '/';
        $moved = [];
        foreach ($objects as $p => $o) {
            if ($p === $from || str_starts_with($p, $prefix)) {
                $moved[substr($p, strlen($from))] = $o;
            }
        }
        if (isset($objects[$to])) {
            yrmTree($objects, $to);
        }
        foreach ($moved as $suffix => $o) {
            $newPath = $to . $suffix;
            if ($sub === '/copy') {
                $newPath = $to . $suffix;
            }
            $objects[$newPath] = $o;
            if ($sub === '/move') {
                unset($objects[$from . $suffix]);
            }
        }
        ysave($stateFile, $state);
        yjson(202, ['operation_id' => bin2hex(random_bytes(6))]);
    }
    if ($sub === '' && $method === 'GET') {
        $p = ynorm((string) ($query['path'] ?? '/'));
        if ($p === null || !yexists($objects, $p)) {
            yerror(404, 'DiskNotFoundError', 'Resource not found');
        }
        if (isset($query['limit']) || isset($query['offset']) || isset($query['sort']) || isset($query['fields'])) {
            if (!yisDir($objects, $p)) {
                yerror(409, 'DiskResourceNotDirectoryError', 'Resource is not a directory');
            }
            $prefix = $p === '/' ? '/' : $p . '/';
            $children = [];
            foreach ($objects as $op => $o) {
                if (!str_starts_with($op, $prefix)) {
                    continue;
                }
                $rel = substr($op, strlen($prefix));
                if ($rel === '' || str_contains($rel, '/')) {
                    continue;
                }
                $children[$rel] = [$op, $o];
            }
            $sort = (string) ($query['sort'] ?? 'name');
            $desc = str_starts_with($sort, '-');
            $field = ltrim($sort, '-');
            uasort($children, static function (array $a, array $b) use ($field): int {
                $av = $field === 'size' ? (int) ($a[1]['size'] ?? 0) : ($field === 'modified' || $field === 'created' ? (int) ($a[1]['modified'] ?? 0) : $a[0]);
                $bv = $field === 'size' ? (int) ($b[1]['size'] ?? 0) : ($field === 'modified' || $field === 'created' ? (int) ($b[1]['modified'] ?? 0) : $b[0]);
                return $av <=> $bv;
            });
            if ($desc) {
                $children = array_reverse($children, true);
            }
            $total = count($children);
            $limit = isset($query['limit']) ? max(0, (int) $query['limit']) : 100;
            $offset = isset($query['offset']) ? max(0, (int) $query['offset']) : 0;
            $slice = array_slice($children, $offset, $limit, true);
            $items = [];
            foreach ($slice as [$op, $o]) {
                $items[] = yresource($op, $o);
            }
            $dirObj = $p === '/' ? ['type' => 'dir', 'modified' => time()] : $objects[$p];
            $resp = yresource($p, $dirObj);
            $resp['_embedded'] = [
                'sort' => $sort,
                'items' => $items,
                'limit' => $limit,
                'offset' => $offset,
                'path' => ynid($p),
                'total' => $total,
            ];
            yjson(200, $resp);
        }
        if ($p === '/') {
            yjson(200, yresource('/', ['type' => 'dir', 'modified' => time()]));
        }
        yjson(200, yresource($p, $objects[$p]));
    }
    if ($sub === '' && $method === 'PUT') {
        $p = ynorm((string) ($query['path'] ?? ''));
        if ($p === null || $p === '/') {
            yerror(400, 'DiskPathInvalidError', 'Invalid path');
        }
        if (!yparentExists($objects, $p)) {
            yerror(409, 'DiskPathDoesntExistsError', 'Parent path does not exist');
        }
        if (isset($objects[$p])) {
            yerror(409, 'DiskPathPointsToExistentDirectoryError', 'Resource already exists');
        }
        $now = time();
        $objects[$p] = ['type' => 'dir', 'size' => 0, 'modified' => $now, 'created' => $now];
        ysave($stateFile, $state);
        yjson(201, yresource($p, $objects[$p]));
    }
    if ($sub === '' && $method === 'DELETE') {
        $p = ynorm((string) ($query['path'] ?? ''));
        if ($p === null || $p === '/' || !isset($objects[$p])) {
            yerror(404, 'DiskNotFoundError', 'Resource not found');
        }
        yrmTree($objects, $p);
        ysave($stateFile, $state);
        http_response_code(204);
        exit;
    }
    yerror(404, 'DiskNotFoundError', 'Unknown resource operation');
}

http_response_code(404);
header('Content-Type: application/json');
echo json_encode(['error' => 'NotFound', 'description' => 'Not found: ' . $path, 'message' => 'Not found']);
