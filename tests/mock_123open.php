<?php

declare(strict_types=1);

/**
 * Minimal mock of the 123 Cloud Drive Open Platform API for tests.
 *
 * Run with:
 *   $env:MOCK_123OPEN_STATE="...\mock-123open"; php -S 127.0.0.1:5253 tests/mock_123open.php
 *
 * First renew call returns EXPIRED-TOKEN (API replies code 401 -> driver force
 * refreshes and retries); subsequent calls return ACCESS-TOKEN-1. Mock upload
 * sessions use 8-byte slices to exercise multipart slice uploads.
 */

$stateDir = getenv('MOCK_123OPEN_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-123open');
if (!is_dir($stateDir)) {
    @mkdir($stateDir, 0777, true);
}
$stateFile = $stateDir . DIRECTORY_SEPARATOR . 'state.json';
$sliceSize = 8;

function tload(string $file): array
{
    if (!is_file($file)) {
        return ['objects' => [], 'uploads' => [], 'renew_count' => 0, 'next_id' => 100];
    }
    $d = json_decode((string) @file_get_contents($file), true);
    if (!is_array($d)) {
        return ['objects' => [], 'uploads' => [], 'renew_count' => 0, 'next_id' => 100];
    }
    $d['objects'] = is_array($d['objects'] ?? null) ? $d['objects'] : [];
    $d['uploads'] = is_array($d['uploads'] ?? null) ? $d['uploads'] : [];
    $d['renew_count'] = (int) ($d['renew_count'] ?? 0);
    $d['next_id'] = (int) ($d['next_id'] ?? 100);
    return $d;
}
function tsave(string $file, array $state): void
{
    $tmp = $file . '.tmp' . getmypid();
    file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    @rename($tmp, $file);
}
function tjson(int $code, string $message, mixed $data = null): void
{
    header('Content-Type: application/json');
    echo json_encode(['code' => $code, 'message' => $message, 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function theader(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$key])) {
        return trim((string) $_SERVER[$key]);
    }
    if (strtolower($name) === 'content-type' && isset($_SERVER['CONTENT_TYPE'])) {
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
function tnow(): string
{
    return gmdate('Y-m-d H:i:s', time() + 8 * 3600);
}
function tremoveTree(array &$objects, int $id): void
{
    $childIds = [];
    foreach ($objects as $oid => $o) {
        if ((int) ($o['parentFileId'] ?? 0) === $id) {
            $childIds[] = (int) $oid;
        }
    }
    unset($objects[(string) $id]);
    foreach ($childIds as $cid) {
        tremoveTree($objects, $cid);
    }
}
function tfindChild(array $objects, int $parentId, string $name): ?array
{
    foreach ($objects as $o) {
        if ((int) ($o['parentFileId'] ?? 0) === $parentId && (string) ($o['filename'] ?? '') === $name && (int) ($o['trashed'] ?? 0) === 0) {
            return $o;
        }
    }
    return null;
}
function tisdir(array $objects, int $id): bool
{
    return $id === 0 || (isset($objects[(string) $id]) && (int) ($objects[(string) $id]['type'] ?? 2) === 1);
}
function tout(array $o, ?array $upload = null): array
{
    return [
        'fileId' => (int) $o['fileId'],
        'filename' => (string) $o['filename'],
        'size' => (int) ($o['size'] ?? 0),
        'type' => (int) ($o['type'] ?? 2),
        'etag' => (string) ($o['etag'] ?? ''),
        'sha1' => (string) ($o['sha1'] ?? ''),
        's3KeyFlag' => (string) ($o['s3KeyFlag'] ?? ''),
        'parentFileId' => (int) ($o['parentFileId'] ?? 0),
        'category' => 0,
        'status' => 0,
        'trashed' => (int) ($o['trashed'] ?? 0),
        'createAt' => (string) ($o['createAt'] ?? tnow()),
        'updateAt' => (string) ($o['updateAt'] ?? tnow()),
    ];
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$rawPath = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
$query = [];
parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?: ''), $query);
$baseUrl = 'http://' . (string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:5253');
$ctype = theader('Content-Type');
$bodyRaw = str_contains(strtolower($ctype), 'multipart/form-data') ? '' : (string) file_get_contents('php://input');
$body = json_decode($bodyRaw, true);
if (!is_array($body)) {
    $body = [];
}
$state = tload($stateFile);
$objects = &$state['objects'];
$uploads = &$state['uploads'];

if ($rawPath === '/renewapi' && $method === 'GET') {
    header('Content-Type: application/json');
    $refresh = (string) ($query['refresh_ui'] ?? '');
    if (!str_starts_with($refresh, 'REFRESH-TOKEN')) {
        echo json_encode(['error' => 'invalid_grant', 'text' => 'invalid refresh token']);
        exit;
    }
    $state['renew_count'] = (int) $state['renew_count'] + 1;
    tsave($stateFile, $state);
    if ($state['renew_count'] <= 2) {
        echo json_encode(['access_token' => 'EXPIRED-TOKEN', 'refresh_token' => $refresh, 'expires_in' => 3600]);
        exit;
    }
    echo json_encode(['access_token' => 'ACCESS-TOKEN-1', 'refresh_token' => $refresh, 'expires_in' => 3600]);
    exit;
}

if ($rawPath === '/api/v1/access_token' && $method === 'POST') {
    if (trim((string) ($body['clientID'] ?? '')) === '' || trim((string) ($body['clientSecret'] ?? '')) === '') {
        tjson(401, 'invalid client credentials');
    }
    tjson(0, '', ['accessToken' => 'ACCESS-TOKEN-1', 'expiredAt' => gmdate('Y-m-d\TH:i:sP', time() + 3600)]);
}

if ($rawPath === '/download-target' && ($method === 'GET' || $method === 'HEAD')) {
    $id = (string) ($query['id'] ?? '');
    if (!isset($objects[$id]) || (int) ($objects[$id]['type'] ?? 2) !== 2) {
        http_response_code(404);
        exit;
    }
    $content = base64_decode((string) ($objects[$id]['content'] ?? ''));
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . strlen($content));
    if ($method === 'GET') {
        echo $content;
    }
    exit;
}

if (theader('Authorization') !== 'Bearer ACCESS-TOKEN-1') {
    tjson(401, 'unauthorized');
}

if ($method === 'GET' && $rawPath === '/api/v1/user/info') {
    $used = 0;
    foreach ($objects as $o) {
        if ((int) ($o['type'] ?? 2) === 2) {
            $used += (int) ($o['size'] ?? 0);
        }
    }
    tjson(0, '', ['uid' => 12345, 'spaceUsed' => $used, 'spacePermanent' => 10 * 1024 * 1024 * 1024, 'spaceTemp' => 0]);
}

if ($method === 'GET' && $rawPath === '/api/v2/file/list') {
    $parent = (int) ($query['parentFileId'] ?? 0);
    $limit = max(1, (int) ($query['limit'] ?? 100));
    $last = (int) ($query['lastFileId'] ?? 0);
    $all = [];
    foreach ($objects as $o) {
        if ((int) ($o['parentFileId'] ?? 0) === $parent && (int) ($o['trashed'] ?? 0) === 0) {
            if ($last > 0 && (int) $o['fileId'] <= $last) {
                continue;
            }
            $all[] = $o;
        }
    }
    usort($all, static fn (array $a, array $b): int => ((int) $a['fileId']) <=> ((int) $b['fileId']));
    $page = array_slice($all, 0, $limit);
    $next = count($all) > $limit && $page !== [] ? (int) $page[count($page) - 1]['fileId'] : -1;
    tjson(0, '', ['lastFileId' => $next, 'fileList' => array_map(static fn (array $o): array => tout($o), $page)]);
}

if ($method === 'GET' && ($rawPath === '/api/v1/file/download_info' || $rawPath === '/api/v1/direct-link/url')) {
    $id = (string) ($query['fileId'] ?? ($query['fileID'] ?? ''));
    if (!isset($objects[$id]) || (int) ($objects[$id]['type'] ?? 2) !== 2) {
        tjson(500, 'file not found');
    }
    $url = $baseUrl . '/download-target?id=' . rawurlencode($id);
    if ($rawPath === '/api/v1/direct-link/url') {
        tjson(0, '', ['url' => $url]);
    }
    tjson(0, '', ['downloadUrl' => $url]);
}

if ($method === 'POST' && $rawPath === '/upload/v1/file/mkdir') {
    $parent = (int) ($body['parentID'] ?? 0);
    $name = trim((string) ($body['name'] ?? ''));
    if (!tisdir($objects, $parent)) {
        tjson(500, 'parent not exist');
    }
    if ($name === '' || tfindChild($objects, $parent, $name) !== null) {
        tjson(500, 'file exists or invalid name');
    }
    $id = (int) $state['next_id']++;
    $objects[(string) $id] = ['fileId' => $id, 'filename' => $name, 'type' => 1, 'size' => 0, 'parentFileId' => $parent, 'etag' => '', 'sha1' => '', 'trashed' => 0, 'createAt' => tnow(), 'updateAt' => tnow(), 'content' => ''];
    tsave($stateFile, $state);
    tjson(0, '', new stdClass());
}

if ($method === 'POST' && $rawPath === '/api/v1/file/move') {
    $dst = (int) ($body['toParentFileID'] ?? 0);
    if (!tisdir($objects, $dst)) {
        tjson(500, 'destination not exist');
    }
    foreach ((array) ($body['fileIDs'] ?? []) as $fid) {
        $id = (string) $fid;
        if (!isset($objects[$id])) {
            tjson(500, 'file not found');
        }
        $existing = tfindChild($objects, $dst, (string) $objects[$id]['filename']);
        if ($existing !== null && (int) $existing['fileId'] !== (int) $fid) {
            tremoveTree($objects, (int) $existing['fileId']);
        }
        $objects[$id]['parentFileId'] = $dst;
        $objects[$id]['updateAt'] = tnow();
    }
    tsave($stateFile, $state);
    tjson(0, '', new stdClass());
}

if ($method === 'PUT' && $rawPath === '/api/v1/file/name') {
    $id = (string) ($body['fileId'] ?? '');
    $name = trim((string) ($body['fileName'] ?? ''));
    if (!isset($objects[$id]) || $name === '') {
        tjson(500, 'file not found or invalid name');
    }
    $existing = tfindChild($objects, (int) $objects[$id]['parentFileId'], $name);
    if ($existing !== null && (int) $existing['fileId'] !== (int) $id) {
        tjson(500, 'name exists');
    }
    $objects[$id]['filename'] = $name;
    $objects[$id]['updateAt'] = tnow();
    tsave($stateFile, $state);
    tjson(0, '', new stdClass());
}

if ($method === 'POST' && $rawPath === '/api/v1/file/trash') {
    foreach ((array) ($body['fileIDs'] ?? []) as $fid) {
        $id = (int) $fid;
        if (isset($objects[(string) $id])) {
            tremoveTree($objects, $id);
        }
    }
    tsave($stateFile, $state);
    tjson(0, '', new stdClass());
}

if ($method === 'POST' && $rawPath === '/upload/v2/file/sha1_reuse') {
    tjson(0, '', ['fileID' => 0, 'reuse' => false]);
}

if ($method === 'POST' && $rawPath === '/upload/v2/file/create') {
    $parent = (int) ($body['parentFileId'] ?? 0);
    $name = trim((string) ($body['filename'] ?? ''));
    $etag = strtolower(trim((string) ($body['etag'] ?? '')));
    $size = (int) ($body['size'] ?? 0);
    if (!tisdir($objects, $parent) || $name === '') {
        tjson(500, 'invalid upload target');
    }
    // Rapid upload / copy path: reuse content from an existing identical file.
    if ($etag !== '') {
        foreach ($objects as $o) {
            if ((int) ($o['type'] ?? 2) === 2 && strtolower((string) ($o['etag'] ?? '')) === $etag && (int) ($o['size'] ?? 0) === $size) {
                $existing = tfindChild($objects, $parent, $name);
                if ($existing !== null) {
                    tremoveTree($objects, (int) $existing['fileId']);
                }
                $id = (int) $state['next_id']++;
                $now = tnow();
                $objects[(string) $id] = ['fileId' => $id, 'filename' => $name, 'type' => 2, 'size' => $size, 'parentFileId' => $parent, 'etag' => $etag, 'sha1' => (string) ($o['sha1'] ?? ''), 'trashed' => 0, 'createAt' => $now, 'updateAt' => $now, 'content' => (string) ($o['content'] ?? '')];
                tsave($stateFile, $state);
                tjson(0, '', ['fileID' => $id, 'preuploadID' => '', 'reuse' => true, 'sliceSize' => 0, 'servers' => []]);
            }
        }
    }
    $existing = tfindChild($objects, $parent, $name);
    if ($existing !== null) {
        tremoveTree($objects, (int) $existing['fileId']);
    }
    $sid = bin2hex(random_bytes(12));
    $uploads[$sid] = ['parentFileId' => $parent, 'filename' => $name, 'etag' => $etag, 'size' => $size, 'chunks' => []];
    tsave($stateFile, $state);
    tjson(0, '', ['fileID' => 0, 'preuploadID' => $sid, 'reuse' => false, 'sliceSize' => $sliceSize, 'servers' => [$baseUrl]]);
}

if ($method === 'POST' && $rawPath === '/upload/v2/file/slice') {
    $preuploadId = (string) ($_POST['preuploadID'] ?? '');
    $sliceNo = (int) ($_POST['sliceNo'] ?? 0);
    $sliceMd5 = strtolower((string) ($_POST['sliceMD5'] ?? ''));
    if (!isset($uploads[$preuploadId]) || $sliceNo <= 0 || !isset($_FILES['slice'])) {
        tjson(500, 'invalid slice upload');
    }
    $chunk = (string) @file_get_contents((string) $_FILES['slice']['tmp_name']);
    if ($sliceMd5 !== '' && md5($chunk) !== $sliceMd5) {
        tjson(500, 'slice md5 mismatch');
    }
    $uploads[$preuploadId]['chunks'][(string) $sliceNo] = base64_encode($chunk);
    tsave($stateFile, $state);
    tjson(0, '', new stdClass());
}

if ($method === 'POST' && $rawPath === '/upload/v2/file/upload_complete') {
    $preuploadId = (string) ($body['preuploadID'] ?? '');
    if (!isset($uploads[$preuploadId])) {
        tjson(500, 'upload session not found');
    }
    $u = $uploads[$preuploadId];
    $chunks = (array) ($u['chunks'] ?? []);
    ksort($chunks, SORT_NUMERIC);
    $full = '';
    foreach ($chunks as $b64) {
        $full .= base64_decode((string) $b64);
    }
    $id = (int) $state['next_id']++;
    $now = tnow();
    $objects[(string) $id] = [
        'fileId' => $id,
        'filename' => (string) $u['filename'],
        'type' => 2,
        'size' => strlen($full),
        'parentFileId' => (int) $u['parentFileId'],
        'etag' => md5($full),
        'sha1' => sha1($full),
        'trashed' => 0,
        'createAt' => $now,
        'updateAt' => $now,
        'content' => base64_encode($full),
    ];
    unset($uploads[$preuploadId]);
    tsave($stateFile, $state);
    tjson(0, '', ['completed' => true, 'fileID' => $id]);
}

tjson(404, 'unknown endpoint: ' . $method . ' ' . $rawPath);
