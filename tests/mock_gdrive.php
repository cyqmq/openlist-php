<?php

declare(strict_types=1);

/**
 * Minimal mock of Google Drive API v3 + token renewal + resumable upload
 * sessions for tests.
 *
 * Run with:
 *   $env:MOCK_GDRIVE_STATE="...\mock-gdrive"; php -S 127.0.0.1:5254 tests/mock_gdrive.php
 *
 * First two renew calls return EXPIRED-TOKEN (so init + the following request
 * hit 401 and force-refresh); later calls return ACCESS-TOKEN-1. Refresh tokens
 * starting with "REFRESH-TOKEN" are accepted. Chunked uploads return 308 for
 * intermediate chunks and 200 JSON metadata on completion.
 */

$stateDir = getenv('MOCK_GDRIVE_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-gdrive');
if (!is_dir($stateDir)) {
    @mkdir($stateDir, 0777, true);
}
$stateFile = $stateDir . DIRECTORY_SEPARATOR . 'state.json';

function gload(string $file): array
{
    if (!is_file($file)) {
        return ['objects' => [], 'sessions' => [], 'renew_count' => 0, 'next_id' => 100];
    }
    $d = json_decode((string) @file_get_contents($file), true);
    if (!is_array($d)) {
        return ['objects' => [], 'sessions' => [], 'renew_count' => 0, 'next_id' => 100];
    }
    $d['objects'] = is_array($d['objects'] ?? null) ? $d['objects'] : [];
    $d['sessions'] = is_array($d['sessions'] ?? null) ? $d['sessions'] : [];
    $d['renew_count'] = (int) ($d['renew_count'] ?? 0);
    $d['next_id'] = (int) ($d['next_id'] ?? 100);
    return $d;
}
function gsave(string $file, array $state): void
{
    $tmp = $file . '.tmp' . getmypid();
    file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    @rename($tmp, $file);
}
function giso(int $ts): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $ts > 0 ? $ts : time());
}
function gjson(int $status, mixed $data): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function gerror(int $status, string $message, string $reason = 'notFound'): void
{
    gjson($status, ['error' => ['code' => $status, 'message' => $message, 'errors' => [['domain' => 'global', 'reason' => $reason, 'message' => $message]]]]);
}
function gheader(string $name): string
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
function grootMeta(): array
{
    return ['id' => 'root', 'name' => 'My Drive', 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => [], 'modifiedTime' => giso(time()), 'createdTime' => giso(time())];
}
function gmeta(string $id, array $o): array
{
    $out = [
        'id' => $id,
        'name' => (string) $o['name'],
        'mimeType' => (string) ($o['mimeType'] ?? 'application/octet-stream'),
        'size' => (string) (int) ($o['size'] ?? 0),
        'modifiedTime' => giso((int) ($o['modified'] ?? time())),
        'createdTime' => giso((int) ($o['created'] ?? ($o['modified'] ?? time()))),
        'parents' => array_values((array) ($o['parents'] ?? [])),
        'thumbnailLink' => '',
    ];
    foreach (['md5Checksum', 'sha1Checksum', 'sha256Checksum'] as $k) {
        if (!empty($o[$k])) {
            $out[$k] = (string) $o[$k];
        }
    }
    return $out;
}
function grm(array &$objects, string $id): void
{
    $childIds = [];
    foreach ($objects as $oid => $o) {
        if (in_array($id, (array) ($o['parents'] ?? []), true)) {
            $childIds[] = (string) $oid;
        }
    }
    unset($objects[$id]);
    foreach ($childIds as $cid) {
        grm($objects, $cid);
    }
}
function gisdir(array $objects, string $id): bool
{
    return $id === 'root' || (isset($objects[$id]) && ($objects[$id]['mimeType'] ?? '') === 'application/vnd.google-apps.folder');
}
function gexists(array $objects, string $id): bool
{
    return $id === 'root' || isset($objects[$id]);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$rawPath = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
$query = [];
parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?: ''), $query);
$baseUrl = 'http://' . (string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:5254');
$bodyRaw = (string) file_get_contents('php://input');
$body = json_decode($bodyRaw, true);
if (!is_array($body)) {
    $body = [];
}
$state = gload($stateFile);
$objects = &$state['objects'];
$sessions = &$state['sessions'];

if ($rawPath === '/renewapi' && $method === 'GET') {
    $refresh = (string) ($query['refresh_ui'] ?? '');
    if (!str_starts_with($refresh, 'REFRESH-TOKEN')) {
        gjson(200, ['text' => 'invalid refresh token']);
    }
    $state['renew_count'] = (int) $state['renew_count'] + 1;
    gsave($stateFile, $state);
    if ($state['renew_count'] <= 2) {
        gjson(200, ['refresh_token' => $refresh, 'access_token' => 'EXPIRED-TOKEN']);
    }
    gjson(200, ['refresh_token' => $refresh, 'access_token' => 'ACCESS-TOKEN-1']);
}

if ($rawPath === '/oauth2/v4/token' && $method === 'POST') {
    parse_str($bodyRaw, $form);
    if ((string) ($form['client_id'] ?? '') === '' || (string) ($form['client_secret'] ?? '') === '' || !str_starts_with((string) ($form['refresh_token'] ?? ''), 'REFRESH-TOKEN')) {
        gjson(400, ['error' => 'invalid_grant', 'error_description' => 'Bad Request']);
    }
    gjson(200, ['access_token' => 'ACCESS-TOKEN-1', 'expires_in' => 3600, 'token_type' => 'Bearer']);
}

if (preg_match('#^/upload-session/([a-f0-9]+)$#', $rawPath, $sm) && $method === 'PUT') {
    if (gheader('Authorization') !== 'Bearer ACCESS-TOKEN-1') {
        gerror(401, 'Invalid Credentials', 'authError');
    }
    $sid = $sm[1];
    if (!isset($sessions[$sid])) {
        gerror(404, 'Upload session not found');
    }
    $sess = &$sessions[$sid];
    $range = gheader('Content-Range');
    if ($range !== '') {
        if (!preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/', $range, $rm)) {
            gerror(400, 'Invalid Content-Range', 'badRequest');
        }
        $start = (int) $rm[1];
        $end = (int) $rm[2];
        $total = (int) $rm[3];
        if (strlen($bodyRaw) !== $end - $start + 1) {
            gerror(400, 'Chunk size mismatch', 'badRequest');
        }
        $sess['chunks'][(string) $start] = base64_encode($bodyRaw);
        $sess['total'] = $total;
        if ($end + 1 < $total) {
            gsave($stateFile, $state);
            http_response_code(308);
            header('Content-Length: 0');
            exit;
        }
        $chunks = $sess['chunks'];
        ksort($chunks, SORT_NUMERIC);
        $full = '';
        foreach ($chunks as $b64) {
            $full .= base64_decode((string) $b64);
        }
    } else {
        $full = $bodyRaw;
    }
    $now = time();
    $existingId = $sess['existingId'] ?? null;
    if (is_string($existingId) && isset($objects[$existingId])) {
        $id = $existingId;
        $objects[$id]['size'] = strlen($full);
        $objects[$id]['content'] = base64_encode($full);
        $objects[$id]['modified'] = $now;
        $objects[$id]['md5Checksum'] = md5($full);
        $objects[$id]['sha1Checksum'] = sha1($full);
        $objects[$id]['sha256Checksum'] = hash('sha256', $full);
    } else {
        $id = 'gid-' . $state['next_id']++;
        $objects[$id] = [
            'id' => $id,
            'name' => (string) ($sess['name'] ?? 'unnamed'),
            'mimeType' => (string) ($sess['mimeType'] ?? 'application/octet-stream'),
            'parents' => array_values((array) ($sess['parents'] ?? ['root'])),
            'size' => strlen($full),
            'content' => base64_encode($full),
            'modified' => $now,
            'created' => $now,
            'md5Checksum' => md5($full),
            'sha1Checksum' => sha1($full),
            'sha256Checksum' => hash('sha256', $full),
        ];
    }
    unset($sessions[$sid]);
    gsave($stateFile, $state);
    gjson(200, gmeta($id, $objects[$id]));
}

if (str_starts_with($rawPath, '/drive/v3') || str_starts_with($rawPath, '/upload/drive/v3')) {
    if (gheader('Authorization') !== 'Bearer ACCESS-TOKEN-1') {
        gerror(401, 'Invalid Credentials', 'authError');
    }
    if ($rawPath === '/drive/v3/about' && $method === 'GET') {
        $used = 0;
        foreach ($objects as $o) {
            if (($o['mimeType'] ?? '') !== 'application/vnd.google-apps.folder') {
                $used += (int) ($o['size'] ?? 0);
            }
        }
        gjson(200, ['storageQuota' => ['limit' => '10737418240', 'usage' => (string) $used]]);
    }
    if ($rawPath === '/drive/v3/files' && $method === 'GET') {
        $q = (string) ($query['q'] ?? '');
        $parent = 'root';
        if (preg_match("/'([^']+)' in parents/", $q, $m)) {
            $parent = $m[1];
        }
        if (!gexists($objects, $parent) || !gisdir($objects, $parent)) {
            gjson(200, ['files' => []]);
        }
        $all = [];
        foreach ($objects as $id => $o) {
            if (in_array($parent, (array) ($o['parents'] ?? []), true)) {
                $all[] = gmeta((string) $id, $o);
            }
        }
        usort($all, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        gjson(200, ['files' => $all]);
    }
    if ($rawPath === '/drive/v3/files' && $method === 'POST') {
        $name = trim((string) ($body['name'] ?? ''));
        $parents = array_values((array) ($body['parents'] ?? ['root']));
        $mime = (string) ($body['mimeType'] ?? 'application/octet-stream');
        if ($name === '' || $parents === [] || !gisdir($objects, (string) $parents[0])) {
            gerror(400, 'Invalid folder create request', 'badRequest');
        }
        $id = 'gid-' . $state['next_id']++;
        $now = time();
        $objects[$id] = ['id' => $id, 'name' => $name, 'mimeType' => $mime, 'parents' => $parents, 'size' => 0, 'content' => '', 'modified' => $now, 'created' => $now];
        gsave($stateFile, $state);
        gjson(200, gmeta($id, $objects[$id]));
    }
    if (preg_match('#^/drive/v3/files/([^/]+)$#', $rawPath, $fm)) {
        $id = rawurldecode($fm[1]);
        if ($method === 'GET') {
            if ($id === 'root') {
                gjson(200, grootMeta());
            }
            if (!isset($objects[$id])) {
                gerror(404, 'File not found: ' . $id);
            }
            if (($query['alt'] ?? '') === 'media') {
                $content = base64_decode((string) ($objects[$id]['content'] ?? ''));
                header('Content-Type: ' . (($objects[$id]['mimeType'] ?? '') !== 'application/vnd.google-apps.folder' ? $objects[$id]['mimeType'] : 'application/octet-stream'));
                header('Content-Length: ' . strlen($content));
                echo $content;
                exit;
            }
            gjson(200, gmeta($id, $objects[$id]));
        }
        if ($method === 'PATCH') {
            if (!isset($objects[$id])) {
                gerror(404, 'File not found: ' . $id);
            }
            if (!empty($query['addParents'])) {
                $add = array_filter(explode(',', (string) $query['addParents']));
                $remove = array_filter(explode(',', (string) ($query['removeParents'] ?? '')));
                foreach ($add as $p) {
                    if (!gisdir($objects, $p)) {
                        gerror(404, 'Parent not found: ' . $p);
                    }
                }
                $parents = array_values(array_diff((array) ($objects[$id]['parents'] ?? []), $remove));
                foreach ($add as $p) {
                    if (!in_array($p, $parents, true)) {
                        $parents[] = $p;
                    }
                }
                $objects[$id]['parents'] = $parents;
            }
            if (!empty($body['name'])) {
                $objects[$id]['name'] = (string) $body['name'];
            }
            $objects[$id]['modified'] = time();
            gsave($stateFile, $state);
            gjson(200, gmeta($id, $objects[$id]));
        }
        if ($method === 'DELETE') {
            if (!isset($objects[$id])) {
                gerror(404, 'File not found: ' . $id);
            }
            grm($objects, $id);
            gsave($stateFile, $state);
            http_response_code(204);
            exit;
        }
    }
    if ($method === 'POST' && $rawPath === '/upload/drive/v3/files') {
        $name = trim((string) ($body['name'] ?? ''));
        $parents = array_values((array) ($body['parents'] ?? ['root']));
        if ($name === '' || $parents === [] || !gisdir($objects, (string) $parents[0])) {
            gerror(400, 'Invalid upload metadata', 'badRequest');
        }
        $sid = bin2hex(random_bytes(12));
        $sessions[$sid] = ['existingId' => null, 'name' => $name, 'parents' => $parents, 'mimeType' => gheader('X-Upload-Content-Type') ?: 'application/octet-stream', 'chunks' => new stdClass(), 'total' => 0];
        gsave($stateFile, $state);
        header('Location: ' . $baseUrl . '/upload-session/' . $sid);
        http_response_code(200);
        header('Content-Length: 0');
        exit;
    }
    if ($method === 'PATCH' && preg_match('#^/upload/drive/v3/files/([^/]+)$#', $rawPath, $um)) {
        $id = rawurldecode($um[1]);
        if (!isset($objects[$id])) {
            gerror(404, 'File not found: ' . $id);
        }
        $sid = bin2hex(random_bytes(12));
        $sessions[$sid] = ['existingId' => $id, 'name' => $objects[$id]['name'], 'parents' => $objects[$id]['parents'] ?? [], 'mimeType' => gheader('X-Upload-Content-Type') ?: 'application/octet-stream', 'chunks' => new stdClass(), 'total' => 0];
        gsave($stateFile, $state);
        header('Location: ' . $baseUrl . '/upload-session/' . $sid);
        http_response_code(200);
        header('Content-Length: 0');
        exit;
    }
    gerror(404, 'Unknown drive endpoint: ' . $method . ' ' . $rawPath);
}

http_response_code(404);
header('Content-Type: application/json');
echo json_encode(['error' => ['code' => 404, 'message' => 'Not found']]);
