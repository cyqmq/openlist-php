<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;

/**
 * Port of drivers/febbox (FebBox OAuth2 client-credentials / refresh-token API).
 *
 * FebBox is an ID-based API (root_folder_id is the root directory fid), so
 * storage-internal paths are resolved to fids by walking directory listings.
 *
 * Notes:
 *  - Rotated refresh tokens are kept in memory only.
 *  - Upload is not supported by the upstream driver (Config.NoUpload = true).
 */
final class FebboxDriver extends AbstractDriver
{
    private string $rootId = '0';
    private string $clientId = '';
    private string $clientSecret = '';
    private string $refreshToken = '';
    private string $accessToken = '';
    private string $tokenType = 'Bearer';
    private int $tokenExpiry = 0;
    private string $sortRule = 'name_asc';
    private int $pageSize = 100;
    private string $userIp = '';
    /** @var array<string,array<int,array<string,mixed>>> */
    private array $dirFilesCache = [];
    /** @var array<string,string> */
    private array $pathIdCache = ['/' => ''];
    private const API_BASE = 'https://api.febbox.com';

    public static function info(): array
    {
        return self::metaInfo('FebBox');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $root = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        $this->rootId = $root !== '' ? $root : '0';
        $this->clientId = (string) ($this->addition['client_id'] ?? '');
        $this->clientSecret = (string) ($this->addition['client_secret'] ?? '');
        $this->refreshToken = trim((string) ($this->addition['refresh_token'] ?? ''));
        $sort = trim((string) ($this->addition['sort_rule'] ?? 'name_asc'));
        $this->sortRule = $sort !== '' ? $sort : 'name_asc';
        $page = (int) ($this->addition['page_size'] ?? 100);
        $this->pageSize = $page > 0 ? $page : 100;
        $this->userIp = trim((string) ($this->addition['user_ip'] ?? ''));
        $this->pathIdCache = ['/' => $this->rootId];
        $this->dirFilesCache = [];
        $this->getToken();
    }

    /** @return string */
    private function getToken(): string
    {
        if ($this->accessToken !== '' && time() < $this->tokenExpiry - 10) {
            return $this->accessToken;
        }
        $form = [];
        if ($this->refreshToken !== '') {
            $form['grant_type'] = 'refresh_token';
            $form['refresh_token'] = $this->refreshToken;
        } else {
            $form['grant_type'] = 'client_credentials';
        }
        $form['client_id'] = $this->clientId;
        $form['client_secret'] = $this->clientSecret;
        $res = Http::request('POST', self::API_BASE . '/oauth/token', $form, [], [
            'form_urlencoded' => true,
            'timeout' => 60,
        ]);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('oauth2: cannot fetch token');
        }
        $json = $res['json'];
        if ($json === null) {
            $json = json_decode($res['body'], true);
        }
        if (!is_array($json)) {
            throw new \RuntimeException('oauth2: invalid token response');
        }
        if ((int) ($json['code'] ?? 0) !== 1) {
            throw new \RuntimeException('oauth2: server response error');
        }
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $this->accessToken = (string) ($data['access_token'] ?? '');
        $this->tokenType = (string) ($data['token_type'] ?? 'Bearer');
        if ($this->tokenType === '') {
            $this->tokenType = 'Bearer';
        }
        $expiresIn = (int) ($data['expires_in'] ?? 0);
        $this->tokenExpiry = time() + $expiresIn;
        $this->refreshToken = (string) ($data['refresh_token'] ?? '');
        $this->persistAddition(['refresh_token' => $this->refreshToken, 'access_token' => $this->accessToken]);
        return $this->accessToken;
    }

    private function forceRefreshToken(): void
    {
        $this->accessToken = '';
        $this->tokenExpiry = 0;
        $this->getToken();
    }

    /**
     * Perform an API call returning decoded JSON.
     *
     * @param array<string,string> $fields multipart form fields
     * @param bool $retried
     * @return array<string,mixed>
     */
    private function request(string $url, string $method, array $fields = [], bool $retried = false): array
    {
        $accessToken = $this->getToken();
        $headers = [
            'Authorization' => $this->tokenType . ' ' . $accessToken,
            'Accept' => 'application/json',
        ];
        $body = $fields !== [] ? $fields : null;
        $options = ['timeout' => 120];
        if ($fields !== []) {
            $options['form'] = true;
        }
        $res = Http::request($method, $url, $body, $headers, $options);
        $text = $res['body'];
        $json = $res['json'];
        if ($json === null) {
            $decoded = json_decode($text, true);
            if (is_array($decoded)) {
                $json = $decoded;
            }
        }
        $e = [
            'code' => is_array($json) ? (int) ($json['code'] ?? 0) : 0,
            'msg' => is_array($json) ? (string) ($json['msg'] ?? '') : '',
            'server_runtime' => is_array($json) ? (float) ($json['server_runtime'] ?? 0) : 0.0,
            'server_name' => is_array($json) ? (string) ($json['server_name'] ?? '') : '',
        ];
        $errText = sprintf(
            'ErrorCode: %d ,Error: %s ,ServerRunTime: %f ,ServerName: %s',
            $e['code'],
            $e['msg'],
            $e['server_runtime'],
            $e['server_name']
        );
        switch ($e['code']) {
            case 0:
            case 1:
                return is_array($json) ? $json : [];
            case -10001:
                if ($e['server_name'] !== '' && !$retried) {
                    $this->forceRefreshToken();
                    return $this->request($url, $method, $fields, true);
                }
                throw new \RuntimeException($errText);
            default:
                throw new \RuntimeException($errText);
        }
    }

    /**
     * @param array<string,string> $fields
     * @return array<string,mixed>
     */
    private function api(array $fields): array
    {
        return $this->request(self::API_BASE . '/oauth', 'POST', $fields);
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $dirId, int $page, int $pageLimit): array
    {
        $res = $this->api([
            'module' => 'file_list',
            'parent_id' => $dirId,
            'page' => (string) $page,
            'pagelimit' => (string) $pageLimit,
            'order' => $this->sortRule,
        ]);
        $list = $res['data']['file_list'] ?? [];
        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    /** @return array<int,array<string,mixed>> */
    private function getFilesList(string $dirId): array
    {
        if (isset($this->dirFilesCache[$dirId])) {
            return $this->dirFilesCache[$dirId];
        }
        $limit = $this->pageSize > 0 ? $this->pageSize : 100;
        $page = 1;
        $files = [];
        $safety = 0;
        while (true) {
            $chunk = $this->getFiles($dirId, $page, $limit);
            foreach ($chunk as $f) {
                $files[] = $f;
            }
            if (count($chunk) < $limit || ++$safety > 100000) {
                break;
            }
            $page++;
        }
        $this->dirFilesCache[$dirId] = $files;
        return $files;
    }

    /** @return array<string,mixed>|null */
    private function findEntry(string $dirId, string $name): ?array
    {
        foreach ($this->getFilesList($dirId) as $f) {
            if ((string) ($f['file_name'] ?? '') === $name) {
                return $f;
            }
        }
        return null;
    }

    private function invalidateCaches(): void
    {
        $this->dirFilesCache = [];
        $this->pathIdCache = ['/' => $this->rootId];
    }

    private function resolveFolderId(string $dir): string
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        if ($dir === '/') {
            return $this->rootId;
        }
        if (isset($this->pathIdCache[$dir])) {
            return $this->pathIdCache[$dir];
        }
        $segments = explode('/', trim($dir, '/'));
        $current = $this->rootId;
        $prefix = '';
        foreach ($segments as $seg) {
            if ($seg === '') {
                continue;
            }
            $prefix .= '/' . $seg;
            if (isset($this->pathIdCache[$prefix])) {
                $current = $this->pathIdCache[$prefix];
                continue;
            }
            $entry = $this->findEntry($current, $seg);
            if ($entry === null || (int) ($entry['is_dir'] ?? 0) !== 1) {
                throw new \RuntimeException('object not found: ' . $prefix);
            }
            $current = (string) ($entry['fid'] ?? '');
            $this->pathIdCache[$prefix] = $current;
        }
        return $current;
    }

    private function resolveEntry(string $path): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return ['fid' => $this->rootId, 'file_name' => '', 'is_dir' => 1];
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        $parentId = $this->resolveFolderId($parent);
        $entry = $this->findEntry($parentId, $name);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        return $entry;
    }

    private function resolveId(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootId;
        }
        $entry = $this->resolveEntry($path);
        return (string) ($entry['fid'] ?? '');
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath): Obj
    {
        $isDir = (int) ($f['is_dir'] ?? 0) === 1;
        $size = (int) ($f['file_size'] ?? 0);
        $created = (int) ($f['file_create_time'] ?? 0);
        $modified = (int) ($f['file_update_time'] ?? 0);
        $name = (string) ($f['file_name'] ?? Path::base($internalPath));
        $obj = $isDir ? Obj::dir($name, $modified, $created) : Obj::file($name, $size, $modified, $created);
        $obj->id = (string) ($f['fid'] ?? '');
        $obj->path = $internalPath;
        $obj->thumb = (string) ($f['thumb'] ?? '');
        $hash = (string) ($f['hash'] ?? '');
        if ($hash !== '') {
            $obj->hashInfo['gcid'] = $hash;
        }
        $obj->provider = 'FebBox';
        return $obj;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $dirId = $this->resolveFolderId($dir);
        $files = $this->getFilesList($dirId);
        $out = [];
        foreach ($files as $f) {
            $name = (string) ($f['file_name'] ?? '');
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
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->id = $this->rootId;
            $o->path = '/';
            $o->provider = 'FebBox';
            return $o;
        }
        $entry = $this->resolveEntry($path);
        return $this->fileToObj($entry, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id;
        if ($id === '') {
            $id = $this->resolveId($path);
        }
        $ip = $this->userIp !== '' ? $this->userIp : (string) ($args['ip'] ?? '');
        $res = $this->api([
            'module' => 'file_get_download_url',
            'fids[]' => $id,
            'ip' => $ip,
        ]);
        $data = $res['data'] ?? [];
        if (!is_array($data) || count($data) === 0 || !is_array($data[0] ?? null)) {
            throw new \RuntimeException('can not get download link, code:' . (int) ($res['code'] ?? 0) . ', msg:' . (string) ($res['msg'] ?? ''));
        }
        $url = (string) ($data[0]['download_url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('can not get download link, code:' . (int) ($res['code'] ?? 0) . ', msg:' . (string) ($res['msg'] ?? ''));
        }
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => [],
            'contentLength' => $file->size,
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveFolderId($parentDir);
        $this->api([
            'module' => 'create_dir',
            'parent_id' => $parentId,
            'name' => $name,
        ]);
        $this->invalidateCaches();
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $srcId = $this->resolveId($srcPath);
        $dstId = $this->resolveFolderId($dstDir);
        $this->api([
            'module' => 'file_move',
            'fids[]' => $srcId,
            'to' => $dstId,
        ]);
        $this->invalidateCaches();
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $id = $this->resolveId($path);
        $this->api([
            'module' => 'file_rename',
            'fid' => $id,
            'name' => $newName,
        ]);
        $this->invalidateCaches();
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $srcId = $this->resolveId($srcPath);
        $dstId = $this->resolveFolderId($dstDir);
        $this->api([
            'module' => 'file_copy',
            'fids[]' => $srcId,
            'to' => $dstId,
        ]);
        $this->invalidateCaches();
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $id = $this->resolveId($path);
        $this->api([
            'module' => 'file_delete',
            'fids[]' => $id,
        ]);
        $this->invalidateCaches();
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        throw new \RuntimeException('not implement');
    }

    public function details(): ?array
    {
        return null;
    }
}
