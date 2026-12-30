<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/dropbox (Dropbox API v2).
 *
 * Supports online/local token refresh, root namespace path-root header,
 * recursive/paginated listing, temporary download links, folder create,
 * move/rename/copy/delete and chunked upload sessions (20 MiB parts).
 */
final class DropboxDriver extends AbstractDriver
{
    private const API_BASE = 'https://api.dropboxapi.com';
    private const CONTENT_BASE = 'https://content.dropboxapi.com';
    private const PART_SIZE = 20971520;

    private string $rootFolder = '/';
    private bool $useOnlineApi = false;
    private string $apiAddress = 'https://api.oplist.org/dropboxs/renewapi';
    private string $clientId = '';
    private string $clientSecret = '';
    private string $accessToken = '';
    private string $refreshToken = '';
    private string $rootNamespaceId = '';

    public static function info(): array
    {
        return self::metaInfo('Dropbox');
    }

    private static function toBool(mixed $v, bool $default = false): bool
    {
        if ($v === null || $v === '') {
            return $default;
        }
        if (is_bool($v)) {
            return $v;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->rootFolder = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $this->useOnlineApi = self::toBool($this->addition['use_online_api'] ?? null, false);
        $addr = trim((string) ($this->addition['api_url_address'] ?? 'https://api.oplist.org/dropboxs/renewapi'));
        $this->apiAddress = $addr !== '' ? $addr : 'https://api.oplist.org/dropboxs/renewapi';
        $this->clientId = trim((string) ($this->addition['client_id'] ?? ''));
        $this->clientSecret = trim((string) ($this->addition['client_secret'] ?? ''));
        $this->refreshToken = trim((string) ($this->addition['refresh_token'] ?? ''));
        $token = $this->addition['access_token'] ?? ($this->addition['AccessToken'] ?? '');
        $this->accessToken = trim((string) $token);
        $ns = $this->addition['RootNamespaceId'] ?? ($this->addition['root_namespace_id'] ?? '');
        $this->rootNamespaceId = trim((string) $ns);

        if ($this->accessToken === '' || $this->accessToken === $this->refreshToken) {
            $this->accessToken = '';
            if ($this->refreshToken === '') {
                throw new \RuntimeException('refresh_token is required');
            }
            $this->refreshToken();
        }

        $res = $this->api('/2/check/user', 'POST', ['query' => 'foo']);
        $result = (string) ($res['json']['result'] ?? '');
        if ($result !== 'foo') {
            throw new \RuntimeException('failed to check user: ' . $res['body']);
        }
        $acc = $this->api('/2/users/get_current_account', 'POST', null);
        $nsid = (string) ($acc['json']['root_info']['root_namespace_id'] ?? '');
        if ($nsid !== '') {
            $this->rootNamespaceId = $nsid;
        }
    }

    private function refreshToken(): void
    {
        if ($this->useOnlineApi && $this->apiAddress !== '') {
            $url = $this->apiAddress . (str_contains($this->apiAddress, '?') ? '&' : '?')
                . http_build_query([
                    'refresh_ui' => $this->refreshToken,
                    'server_use' => 'true',
                    'driver_txt' => 'dropboxs_go',
                ], '', '&', PHP_QUERY_RFC3986);
            $res = Http::request('GET', $url, null, ['Accept' => 'application/json']);
            $json = is_array($res['json']) ? $res['json'] : [];
            $refresh = trim((string) ($json['refresh_token'] ?? ''));
            $access = trim((string) ($json['access_token'] ?? ''));
            if ($refresh === '' || $access === '') {
                $msg = trim((string) ($json['text'] ?? ($json['message'] ?? '')));
                if ($msg !== '') {
                    throw new \RuntimeException('failed to refresh token: ' . $msg);
                }
                throw new \RuntimeException('empty token returned from official API, a wrong refresh token may have been used');
            }
            $this->accessToken = $access;
            $this->refreshToken = $refresh;
            $this->persistAddition(['access_token' => $access, 'refresh_token' => $refresh]);
            return;
        }
        $form = http_build_query([
            'grant_type' => 'refresh_token',
            'refresh_token' => $this->refreshToken,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ], '', '&', PHP_QUERY_RFC3986);
        $res = Http::request('POST', self::API_BASE . '/oauth2/token', $form, [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ]);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('failed to refresh token: ' . $res['body']);
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $access = trim((string) ($json['access_token'] ?? ''));
        if ($access === '') {
            throw new \RuntimeException('failed to refresh token: ' . $res['body']);
        }
        $this->accessToken = $access;
        if (!empty($json['refresh_token'])) {
            $this->refreshToken = (string) $json['refresh_token'];
        }
        $this->persistAddition(['access_token' => $this->accessToken, 'refresh_token' => $this->refreshToken]);
    }

    private function pathRootHeader(): ?string
    {
        if ($this->rootNamespaceId === '') {
            return null;
        }
        return (string) json_encode(['.tag' => 'root', 'root' => $this->rootNamespaceId], JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param mixed $body array => JSON, string => raw, null => no body
     * @param array<int,string> $extraHeaders
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,text:string}
     */
    private function send(string $base, string $uri, string $method, mixed $body, array $extraHeaders = [], bool $retry = false, bool $jsonResponse = true): array
    {
        $headers = array_merge(['Authorization: Bearer ' . $this->accessToken], $extraHeaders);
        $pr = $this->pathRootHeader();
        if ($pr !== null) {
            $headers[] = 'Dropbox-API-Path-Root: ' . $pr;
        }
        $data = null;
        $isRaw = false;
        if (is_array($body)) {
            $data = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        } elseif (is_string($body)) {
            $data = $body;
            $isRaw = true;
        }
        $res = Http::request($method, $base . $uri, $data, $headers, ['timeout' => 120]);
        $status = (int) $res['status'];
        if ($status !== 200) {
            $text = (string) $res['body'];
            $needRefresh = !$retry && ($this->accessToken === ''
                || str_contains($text, 'expired_access_token')
                || str_contains($text, 'invalid_access_token')
                || str_contains($text, 'authorization'));
            if ($needRefresh) {
                $this->refreshToken();
                return $this->send($base, $uri, $method, $body, $extraHeaders, true, $jsonResponse);
            }
            $json = is_array($res['json']) ? $res['json'] : [];
            $err = $json['error'] ?? '';
            if (is_array($err)) {
                $err = (string) ($err['.tag'] ?? ($err['error'] ?? 'error'));
            }
            $summary = (string) ($json['error_summary'] ?? '');
            if ($err === '' && $summary === '') {
                throw new \RuntimeException('dropbox request failed, status: ' . $status . ($text !== '' ? ': ' . $text : ''));
            }
            throw new \RuntimeException($err . ':' . $summary);
        }
        $decoded = $res['json'];
        if ($decoded === null && $jsonResponse) {
            $decoded = json_decode((string) $res['body'], true);
        }
        $res['json'] = $decoded;
        $res['text'] = (string) $res['body'];
        return $res;
    }

    /** @return array{status:int,headers:array<string,string>,body:string,json:mixed,text:string} */
    private function api(string $uri, string $method, mixed $body = null): array
    {
        return $this->send(self::API_BASE, $uri, $method, $body);
    }

    private function remotePath(string $actual): string
    {
        $actual = Path::fixAndClean('/' . ltrim($actual, '/'));
        if ($this->rootFolder !== '/') {
            $actual = $actual === '/' ? $this->rootFolder : Path::join($this->rootFolder, $actual);
        }
        return $actual === '/' ? '' : $actual;
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath = ''): Obj
    {
        $obj = new Obj();
        $obj->id = (string) ($f['id'] ?? '');
        $obj->name = (string) ($f['name'] ?? ($internalPath !== '' ? Path::base($internalPath) : ''));
        $obj->size = (int) ($f['size'] ?? 0);
        $obj->isDir = ($f['.tag'] ?? '') === 'folder';
        $obj->modified = Util::parseTime($f['server_modified'] ?? ($f['client_modified'] ?? null));
        $obj->created = $obj->modified;
        $obj->path = $internalPath;
        $obj->provider = 'Dropbox';
        return $obj;
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $remote): array
    {
        $data = [
            'include_deleted' => false,
            'include_has_explicit_shared_members' => false,
            'include_mounted_folders' => false,
            'include_non_downloadable_files' => false,
            'limit' => 2000,
            'path' => $remote,
            'recursive' => false,
        ];
        $res = $this->api('/2/files/list_folder', 'POST', $data);
        $json = is_array($res['json']) ? $res['json'] : [];
        $out = [];
        foreach ((array) ($json['entries'] ?? []) as $e) {
            if (is_array($e)) {
                $out[] = $e;
            }
        }
        $hasMore = (bool) ($json['has_more'] ?? false);
        $cursor = (string) ($json['cursor'] ?? '');
        $guard = 0;
        while ($hasMore && $guard++ < 10000) {
            $r = $this->api('/2/files/list_folder/continue', 'POST', ['cursor' => $cursor]);
            $j = is_array($r['json']) ? $r['json'] : [];
            foreach ((array) ($j['entries'] ?? []) as $e) {
                if (is_array($e)) {
                    $out[] = $e;
                }
            }
            $cursor = (string) ($j['cursor'] ?? '');
            $hasMore = (bool) ($j['has_more'] ?? false);
        }
        return $out;
    }

    private function sourceRef(string $path): string
    {
        try {
            $obj = $this->get($path);
            if ($obj->id !== '') {
                return $obj->id;
            }
        } catch (\Throwable) {
        }
        $remote = $this->remotePath($path);
        return $remote === '' ? '' : $remote;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $remote = $this->remotePath($dir);
        $out = [];
        foreach ($this->getFiles($remote) as $f) {
            $name = (string) ($f['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[] = $this->fileToObj($f, Path::join($dir, $name));
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = 'root';
            $obj->path = '/';
            $obj->provider = 'Dropbox';
            return $obj;
        }
        $remote = $this->remotePath($path);
        try {
            $res = $this->api('/2/files/get_metadata', 'POST', ['path' => $remote]);
        } catch (\Throwable $e) {
            $m = strtolower($e->getMessage());
            if (str_contains($m, 'not_found') || str_contains($m, 'not found') || str_contains($m, 'path/not_found')) {
                throw new \RuntimeException('object not found');
            }
            throw $e;
        }
        $meta = is_array($res['json']) ? $res['json'] : [];
        if (isset($meta['metadata']) && is_array($meta['metadata'])) {
            $meta = $meta['metadata'];
        }
        return $this->fileToObj($meta, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $remote = $this->remotePath($path);
        $res = $this->api('/2/files/get_temporary_link', 'POST', ['path' => $remote]);
        $url = (string) ($res['json']['link'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('empty temporary link');
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parent = $this->remotePath($parentDir);
        $p = ($parent === '' ? '' : rtrim($parent, '/')) . '/' . $name;
        $this->api('/2/files/create_folder_v2', 'POST', [
            'autorename' => false,
            'path' => $p,
        ]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcRef = $this->sourceRef($srcPath);
        $name = $newName !== '' ? $newName : Path::base($srcPath);
        $dst = $this->remotePath($dstDir);
        $toPath = ($dst === '' ? '' : rtrim($dst, '/')) . '/' . $name;
        $this->api('/2/files/move_v2', 'POST', [
            'allow_ownership_transfer' => false,
            'allow_shared_folder' => false,
            'autorename' => false,
            'from_path' => $srcRef,
            'to_path' => $toPath,
        ]);
    }

    public function rename(string $path, string $newName): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $srcRef = $this->sourceRef($path);
        $remote = $this->remotePath($path);
        $pos = strrpos($remote, '/');
        $dir = $pos === false ? '' : substr($remote, 0, $pos);
        $toPath = $dir . '/' . $newName;
        $this->api('/2/files/move_v2', 'POST', [
            'allow_ownership_transfer' => false,
            'allow_shared_folder' => false,
            'autorename' => false,
            'from_path' => $srcRef,
            'to_path' => $toPath,
        ]);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcRef = $this->sourceRef($srcPath);
        $name = $newName !== '' ? $newName : Path::base($srcPath);
        $dst = $this->remotePath($dstDir);
        $toPath = ($dst === '' ? '' : rtrim($dst, '/')) . '/' . $name;
        $this->api('/2/files/copy_v2', 'POST', [
            'allow_ownership_transfer' => false,
            'allow_shared_folder' => false,
            'autorename' => false,
            'from_path' => $srcRef,
            'to_path' => $toPath,
        ]);
    }

    public function remove(string $path, bool $isDir): void
    {
        $ref = $this->sourceRef(Path::fixAndClean('/' . ltrim($path, '/')));
        $this->api('/2/files/delete_v2', 'POST', ['path' => $ref]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $size = (int) filesize($sourceFile);
        $session = $this->contentCall('/2/files/upload_session/start', '', [
            'Content-Type: application/octet-stream',
            'Dropbox-API-Arg: {"close":false}',
        ]);
        $sessionId = (string) ($session['json']['session_id'] ?? '');
        if ($sessionId === '') {
            throw new \RuntimeException('failed to start upload session: ' . $session['body']);
        }
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        $offset = 0;
        try {
            while ($offset < $size) {
                $len = min(self::PART_SIZE, $size - $offset);
                $data = fread($fh, $len);
                if ($data === false || strlen($data) !== $len) {
                    throw new \RuntimeException('failed to read upload part');
                }
                $arg = json_encode([
                    'close' => false,
                    'cursor' => ['offset' => $offset, 'session_id' => $sessionId],
                ], JSON_UNESCAPED_SLASHES);
                $this->contentCall('/2/files/upload_session/append_v2', $data, [
                    'Content-Type: application/octet-stream',
                    'Dropbox-API-Arg: ' . $arg,
                ]);
                $offset += $len;
            }
        } finally {
            fclose($fh);
        }
        $dst = $this->remotePath($dstDir);
        $toPath = ($dst === '' ? '' : rtrim($dst, '/')) . '/' . $name;
        $arg = json_encode([
            'commit' => [
                'autorename' => true,
                'mode' => 'add',
                'mute' => false,
                'path' => $toPath,
                'strict_conflict' => false,
            ],
            'cursor' => ['offset' => $offset, 'session_id' => $sessionId],
        ], JSON_UNESCAPED_SLASHES);
        $this->contentCall('/2/files/upload_session/finish', '', [
            'Content-Type: application/octet-stream',
            'Dropbox-API-Arg: ' . $arg,
        ]);
    }

    /**
     * @param array<int,string> $headers
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,text:string}
     */
    private function contentCall(string $uri, string $body, array $headers, bool $retry = false): array
    {
        $all = array_merge(['Authorization: Bearer ' . $this->accessToken], $headers);
        $pr = $this->pathRootHeader();
        if ($pr !== null) {
            $all[] = 'Dropbox-API-Path-Root: ' . $pr;
        }
        $res = Http::request('POST', self::CONTENT_BASE . $uri, $body, $all, ['timeout' => 0]);
        if ($res['status'] !== 200) {
            $text = (string) $res['body'];
            if (!$retry && ($this->accessToken === ''
                || str_contains($text, 'expired_access_token')
                || str_contains($text, 'invalid_access_token')
                || str_contains($text, 'authorization'))) {
                $this->refreshToken();
                return $this->contentCall($uri, $body, $headers, true);
            }
            throw new \RuntimeException('dropbox content request failed, status: ' . $res['status'] . ': ' . $text);
        }
        $json = is_array($res['json']) ? $res['json'] : json_decode((string) $res['body'], true);
        $res['json'] = $json;
        $res['text'] = (string) $res['body'];
        return $res;
    }
}
