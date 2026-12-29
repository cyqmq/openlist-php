<?php

declare(strict_types=1);

/**
 * Minimal mock of Microsoft Graph OneDrive API + online token renewal + upload
 * sessions for tests.
 *
 * Run with:
 *   $env:MOCK_ONEDRIVE_STATE="...\mock-onedrive"; php -S 127.0.0.1:5251 tests/mock_onedrive.php
 *
 * First renew call returns EXPIRED-TOKEN (Graph rejects it with
 * InvalidAuthenticationToken -> driver refreshes and retries); subsequent calls
 * return ACCESS-TOKEN-1. Refresh tokens starting with "REFRESH-TOKEN" are accepted.
 */

$stateDir = getenv('MOCK_ONEDRIVE_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-onedrive');
if (!is_dir($stateDir)) {
    @mkdir($stateDir, 0777, true);
}
$stateFile = $stateDir . DIRECTORY_SEPARATOR . 'state.json';

function oload(string $file): array
{
    if (!is_file($file)) {
        return ['objects' => [], 'sessions' => [], 'renew_count' => 0];
    }
    $d = json_decode((string) @file_get_contents($file), true);
    if (!is_array($d)) {
        return ['objects' => [], 'sessions' => [], 'renew_count' => 0];
    }
    $d['objects'] = is_array($d['objects'] ?? null) ? $d['objects'] : [];
    $d['sessions'] = is_array($d['sessions'] ?? null) ? $d['sessions'] : [];
    $d['renew_count'] = (int) ($d['renew_count'] ?? 0);
    return $d;
}
function osave(string $file, array $state): void
{
    $tmp = $file . '.tmp' . getmypid();
    file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    @rename($tmp, $file);
}
function oid(string $path): string
{
    return $path === '/' ? 'root' : 'id-' . substr(md5($path), 0, 16);
}
function onorm(string $path): ?string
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
function oparent(string $path): string
{
    if ($path === '/') {
        return '/';
    }
    $pos = strrpos($path, '/');
    return $pos === false || $pos === 0 ? '/' : substr($path, 0, $pos);
}
function ojoin(string $parent, string $name): string
{
    return $parent === '/' ? '/' . $name : $parent . '/' . $name;
}
function oiso(int $ts): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $ts > 0 ? $ts : time());
}
function oitem(string $path, array $objects, string $baseUrl): array
{
    $isRoot = $path === '/';
    $obj = $isRoot ? ['type' => 'dir', 'modified' => time(), 'created' => time()] : $objects[$path];
    $modified = (int) ($obj['modified'] ?? time());
    $created = (int) ($obj['created'] ?? $modified);
    $parent = oparent($path);
    $out = [
        'id' => oid($path),
        'name' => $isRoot ? 'root' : basename($path),
        'size' => (int) ($obj['size'] ?? 0),
        'fileSystemInfo' => [
            'createdDateTime' => oiso($created),
            'lastModifiedDateTime' => oiso($modified),
        ],
        'parentReference' => [
            'driveId' => 'drive1',
            'id' => oid($parent),
            'path' => '/drive/root:' . ($parent === '/' ? '' : $parent),
        ],
        'thumbnails' => [],
    ];
    if (($obj['type'] ?? 'file') === 'dir') {
        $out['folder'] = new stdClass();
    } else {
        $out['file'] = ['mimeType' => 'application/octet-stream'];
        $out['@microsoft.graph.downloadUrl'] = $baseUrl . '/download-target?path=' . rawurlencode($path);
    }
    return $out;
}
function ojson(int $status, mixed $data): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function oerror(int $status, string $code, string $message): void
{
    ojson($status, ['error' => ['code' => $code, 'message' => $message]]);
}
function oheader(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$key])) {
        return trim((string) $_SERVER[$key]);
    }
    if ($name === 'Content-Type' && isset($_SERVER['CONTENT_TYPE'])) {
        return trim((string) $_SERVER['CONTENT_TYPE']);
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
function ormTree(array &$objects, string $path): void
{
    unset($objects[$path]);
    $prefix = $path . '/';
    foreach (array_keys($objects) as $p) {
        if (str_starts_with($p, $prefix)) {
            unset($objects[$p]);
        }
    }
}
function ocopyTree(array &$objects, string $from, string $to): void
{
    $entries = [];
    foreach ($objects as $p => $o) {
        if ($p === $from || str_starts_with($p, $from . '/')) {
            $entries[$p] = $o;
        }
    }
    foreach ($entries as $p => $o) {
        $newPath = $to . substr($p, strlen($from));
        $objects[$newPath] = $o;
    }
}
function oidToPath(array $objects, string $id): ?string
{
    if ($id === 'root') {
        return '/';
    }
    foreach ($objects as $p => $o) {
        if (oid($p) === $id) {
            return $p;
        }
    }
    return null;
}
function opathExists(array $objects, string $path): bool
{
    return $path === '/' || isset($objects[$path]);
}
function oisDir(array $objects, string $path): bool
{
    return $path === '/' || (($objects[$path]['type'] ?? '') === 'dir');
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$rawPath = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
$query = [];
parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?: ''), $query);
$baseUrl = 'http://' . (string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:5251');
$state = oload($stateFile);
$objects = &$state['objects'];
$sessions = &$state['sessions'];

if ($rawPath === '/renewapi') {
    $refresh = (string) ($query['refresh_ui'] ?? '');
    if (!str_starts_with($refresh, 'REFRESH-TOKEN')) {
        ojson(200, ['text' => 'invalid refresh token']);
    }
    $state['renew_count'] = (int) $state['renew_count'] + 1;
    osave($stateFile, $state);
    if ($state['renew_count'] === 1) {
        ojson(200, ['refresh_token' => $refresh, 'access_token' => 'EXPIRED-TOKEN']);
    }
    ojson(200, ['refresh_token' => $refresh, 'access_token' => 'ACCESS-TOKEN-1']);
}

if ($rawPath === '/common/oauth2/v2.0/token' && $method === 'POST') {
    parse_str((string) file_get_contents('php://input'), $form);
    $refresh = (string) ($form['refresh_token'] ?? '');
    if (($form['grant_type'] ?? '') !== 'refresh_token' || !str_starts_with($refresh, 'REFRESH-TOKEN') || (string) ($form['client_id'] ?? '') === '' || (string) ($form['client_secret'] ?? '') === '') {
        ojson(400, ['error' => 'invalid_grant', 'error_description' => 'Invalid refresh token or client credentials']);
    }
    ojson(200, ['access_token' => 'ACCESS-TOKEN-1', 'refresh_token' => $refresh, 'token_type' => 'Bearer', 'expires_in' => 3600]);
}

if ($rawPath === '/download-target' && ($method === 'GET' || $method === 'HEAD')) {
    $p = onorm((string) ($query['path'] ?? ''));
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

if (preg_match('#^/upload-session/([a-f0-9]+)$#', $rawPath, $um) && $method === 'PUT') {
    $sid = $um[1];
    if (!isset($sessions[$sid])) {
        oerror(404, 'itemNotFound', 'Upload session not found');
    }
    $range = oheader('Content-Range');
    if (!preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/', $range, $rm)) {
        oerror(400, 'invalidRequest', 'Missing or invalid Content-Range');
    }
    $start = (int) $rm[1];
    $end = (int) $rm[2];
    $total = (int) $rm[3];
    $data = (string) file_get_contents('php://input');
    if (strlen($data) !== $end - $start + 1) {
        oerror(400, 'invalidRequest', 'Chunk size mismatch');
    }
    $sessions[$sid]['chunks'][(string) $start] = base64_encode($data);
    $sessions[$sid]['total'] = $total;
    if ($end + 1 >= $total) {
        $chunks = $sessions[$sid]['chunks'];
        ksort($chunks, SORT_NUMERIC);
        $full = '';
        foreach ($chunks as $b64) {
            $full .= base64_decode((string) $b64);
        }
        $path = (string) $sessions[$sid]['path'];
        if (!opathExists($objects, oparent($path)) || !oisDir($objects, oparent($path))) {
            unset($sessions[$sid]);
            osave($stateFile, $state);
            oerror(409, 'itemNotFound', 'Parent folder does not exist');
        }
        $now = time();
        $objects[$path] = ['type' => 'file', 'size' => strlen($full), 'content' => base64_encode($full), 'modified' => $now, 'created' => $now];
        unset($sessions[$sid]);
        osave($stateFile, $state);
        ojson(201, oitem($path, $objects, $baseUrl));
    }
    osave($stateFile, $state);
    ojson(202, ['expirationDateTime' => oiso(time() + 3600), 'nextExpectedRanges' => [($end + 1) . '-' . $total]]);
}

if (str_starts_with($rawPath, '/v1.0/me/drive')) {
    if (oheader('Authorization') !== 'Bearer ACCESS-TOKEN-1') {
        oerror(401, 'InvalidAuthenticationToken', 'Access token has expired or is invalid.');
    }
    if ($rawPath === '/v1.0/me/drive' && $method === 'GET') {
        $used = 0;
        foreach ($objects as $o) {
            if (($o['type'] ?? 'file') === 'file') {
                $used += (int) ($o['size'] ?? 0);
            }
        }
        $total = 10 * 1024 * 1024 * 1024;
        ojson(200, ['id' => 'drive1', 'driveType' => 'personal', 'quota' => ['total' => $total, 'used' => $used, 'remaining' => $total - $used, 'state' => 'normal']]);
    }
    if (preg_match('#^/v1\.0/me/drive/root(?::(.*?):)?(/children|/content|/createUploadSession|/copy)?$#', $rawPath, $m)) {
        $itemPath = isset($m[1]) && $m[1] !== '' ? onorm(rawurldecode('/' . ltrim($m[1], '/'))) : '/';
        $suffix = $m[2] ?? '';
        if ($itemPath === null) {
            oerror(400, 'invalidRequest', 'Invalid path');
        }
        $bodyRaw = (string) file_get_contents('php://input');
        $body = json_decode($bodyRaw, true);
        if (!is_array($body)) {
            $body = [];
        }
        if ($suffix === '/children') {
            if (!opathExists($objects, $itemPath) || !oisDir($objects, $itemPath)) {
                oerror(404, 'itemNotFound', 'Folder not found');
            }
            if ($method === 'GET') {
                $children = [];
                foreach ($objects as $p => $o) {
                    if (oparent($p) === $itemPath) {
                        $children[] = oitem($p, $objects, $baseUrl);
                    }
                }
                usort($children, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
                ojson(200, ['value' => $children]);
            }
            if ($method === 'POST') {
                $name = trim((string) ($body['name'] ?? ''));
                if ($name === '' || str_contains($name, '/')) {
                    oerror(400, 'invalidRequest', 'Invalid name');
                }
                $dest = ojoin($itemPath, $name);
                if (isset($objects[$dest])) {
                    if (($body['@microsoft.graph.conflictBehavior'] ?? '') === 'rename') {
                        $stem = pathinfo($name, PATHINFO_FILENAME);
                        $ext = pathinfo($name, PATHINFO_EXTENSION);
                        for ($i = 1; $i < 1000; $i++) {
                            $cand = $stem . ' ' . $i . ($ext !== '' ? '.' . $ext : '');
                            $dest = ojoin($itemPath, $cand);
                            if (!isset($objects[$dest])) {
                                break;
                            }
                        }
                    } else {
                        oerror(409, 'nameAlreadyExists', 'Name already exists');
                    }
                }
                $now = time();
                $isFolder = array_key_exists('folder', $body);
                $objects[$dest] = ['type' => $isFolder ? 'dir' : 'file', 'size' => 0, 'content' => '', 'modified' => $now, 'created' => $now];
                osave($stateFile, $state);
                ojson(201, oitem($dest, $objects, $baseUrl));
            }
        }
        if ($suffix === '/content' && $method === 'PUT') {
            if (!opathExists($objects, oparent($itemPath)) || !oisDir($objects, oparent($itemPath))) {
                oerror(404, 'itemNotFound', 'Parent folder not found');
            }
            if (isset($objects[$itemPath]) && ($objects[$itemPath]['type'] ?? '') === 'dir') {
                oerror(400, 'invalidRequest', 'Cannot upload content to a folder');
            }
            $now = time();
            $objects[$itemPath] = ['type' => 'file', 'size' => strlen($bodyRaw), 'content' => base64_encode($bodyRaw), 'modified' => $now, 'created' => $objects[$itemPath]['created'] ?? $now];
            osave($stateFile, $state);
            ojson(201, oitem($itemPath, $objects, $baseUrl));
        }
        if ($suffix === '/createUploadSession' && $method === 'POST') {
            if (!opathExists($objects, oparent($itemPath)) || !oisDir($objects, oparent($itemPath))) {
                oerror(404, 'itemNotFound', 'Parent folder not found');
            }
            $sid = bin2hex(random_bytes(12));
            $sessions[$sid] = ['path' => $itemPath, 'chunks' => new stdClass(), 'total' => 0];
            osave($stateFile, $state);
            ojson(200, ['uploadUrl' => $baseUrl . '/upload-session/' . $sid, 'expirationDateTime' => oiso(time() + 3600)]);
        }
        if ($suffix === '/copy' && $method === 'POST') {
            if (!opathExists($objects, $itemPath)) {
                oerror(404, 'itemNotFound', 'Source item not found');
            }
            $parentId = (string) ($body['parentReference']['id'] ?? '');
            $parentPath = oidToPath($objects, $parentId);
            if ($parentPath === null || !oisDir($objects, $parentPath)) {
                oerror(404, 'itemNotFound', 'Destination folder not found');
            }
            $name = trim((string) ($body['name'] ?? basename($itemPath)));
            if ($name === '') {
                $name = basename($itemPath);
            }
            $dest = ojoin($parentPath, $name);
            if (opathExists($objects, $dest)) {
                ormTree($objects, $dest);
            }
            ocopyTree($objects, $itemPath, $dest);
            osave($stateFile, $state);
            ojson(202, ['id' => oid($dest)]);
        }
        if ($suffix === '') {
            if ($method === 'GET') {
                if (!opathExists($objects, $itemPath)) {
                    oerror(404, 'itemNotFound', 'Item not found');
                }
                ojson(200, oitem($itemPath, $objects, $baseUrl));
            }
            if ($method === 'PATCH') {
                if (!opathExists($objects, $itemPath)) {
                    oerror(404, 'itemNotFound', 'Item not found');
                }
                if ($itemPath === '/') {
                    oerror(400, 'invalidRequest', 'Cannot modify root');
                }
                $parentId = (string) ($body['parentReference']['id'] ?? '');
                $newParent = oparent($itemPath);
                if ($parentId !== '') {
                    $resolved = oidToPath($objects, $parentId);
                    if ($resolved === null || !oisDir($objects, $resolved)) {
                        oerror(404, 'itemNotFound', 'Parent folder not found');
                    }
                    $newParent = $resolved;
                }
                $name = trim((string) ($body['name'] ?? basename($itemPath)));
                if ($name === '' || str_contains($name, '/')) {
                    oerror(400, 'invalidRequest', 'Invalid name');
                }
                $newPath = ojoin($newParent, $name);
                if ($newPath !== $itemPath) {
                    if (opathExists($objects, $newPath)) {
                        ormTree($objects, $newPath);
                    }
                    $entries = [];
                    foreach ($objects as $p => $o) {
                        if ($p === $itemPath || str_starts_with($p, $itemPath . '/')) {
                            $entries[$p] = $o;
                        }
                    }
                    foreach ($entries as $p => $o) {
                        unset($objects[$p]);
                    }
                    foreach ($entries as $p => $o) {
                        $objects[$newPath . substr($p, strlen($itemPath))] = $o;
                    }
                    $itemPath = $newPath;
                }
                $fsi = is_array($body['fileSystemInfo'] ?? null) ? $body['fileSystemInfo'] : [];
                if (!empty($fsi['lastModifiedDateTime'])) {
                    $ts = strtotime((string) $fsi['lastModifiedDateTime']);
                    if ($ts !== false) {
                        $objects[$itemPath]['modified'] = $ts;
                    }
                }
                if (!empty($fsi['createdDateTime'])) {
                    $ts = strtotime((string) $fsi['createdDateTime']);
                    if ($ts !== false) {
                        $objects[$itemPath]['created'] = $ts;
                    }
                }
                osave($stateFile, $state);
                ojson(200, oitem($itemPath, $objects, $baseUrl));
            }
            if ($method === 'DELETE') {
                if (!opathExists($objects, $itemPath)) {
                    oerror(404, 'itemNotFound', 'Item not found');
                }
                if ($itemPath === '/') {
                    oerror(400, 'invalidRequest', 'Cannot delete root');
                }
                ormTree($objects, $itemPath);
                osave($stateFile, $state);
                http_response_code(204);
                exit;
            }
        }
    }
    oerror(404, 'itemNotFound', 'Not found: ' . $rawPath);
}

http_response_code(404);
header('Content-Type: application/json');
echo json_encode(['error' => ['code' => 'itemNotFound', 'message' => 'Not found']]);
