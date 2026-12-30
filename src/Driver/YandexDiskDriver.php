<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/yandex_disk: Yandex Disk REST API driver.
 *
 * Supports OAuth token refresh through the online helper API (default) or
 * local OAuth client credentials, paginated listing, download/upload links,
 * mkdir, move, rename, copy and recursive remove.
 *
 * Notes:
 *  - The upstream driver stores rotated tokens through OpenList's driver
 *    storage table; this port keeps them in memory for the lifetime of the
 *    storage instance. Re-enter a fresh refresh_token if the provider rotates
 *    it and rejects the old one.
 *  - Optional hidden addition keys `api_base` / `oauth_url` override the
 *    hard-coded Yandex endpoints (useful for tests or corporate proxies).
 */
final class YandexDiskDriver extends AbstractDriver
{
    private string $apiBase = 'https://cloud-api.yandex.net/v1/disk/resources';
    private string $oauthUrl = 'https://oauth.yandex.com/token';
    private string $rootFolder = '/';
    private string $refreshToken = '';
    private string $accessToken = '';
    private string $orderBy = 'name';
    private string $orderDirection = 'asc';
    private bool $useOnlineApi = true;
    private string $apiAddress = 'https://api.oplist.org/yandexui/renewapi';
    private string $clientId = '';
    private string $clientSecret = '';

    public static function info(): array
    {
        return self::makeInfo('YandexDisk', [
            'default_root' => '/',
        ], [
            ['name' => 'root_folder_path', 'type' => 'string', 'default' => '/', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'refresh_token', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => 'OAuth refresh token'],
            ['name' => 'order_by', 'type' => 'select', 'default' => 'name', 'options' => 'name,path,created,modified,size', 'required' => false, 'help' => ''],
            ['name' => 'order_direction', 'type' => 'select', 'default' => 'asc', 'options' => 'asc,desc', 'required' => false, 'help' => ''],
            ['name' => 'use_online_api', 'type' => 'bool', 'default' => 'true', 'options' => '', 'required' => false, 'help' => 'Refresh token through the online API (no client id/secret needed)'],
            ['name' => 'api_url_address', 'type' => 'string', 'default' => 'https://api.oplist.org/yandexui/renewapi', 'options' => '', 'required' => false, 'help' => 'Token renewal API address'],
            ['name' => 'client_id', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'Yandex OAuth client id (local refresh mode)'],
            ['name' => 'client_secret', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'Yandex OAuth client secret (local refresh mode)'],
        ]);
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
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The curl PHP extension is required for the YandexDisk driver');
        }
        $this->refreshToken = trim((string) ($this->addition['refresh_token'] ?? ''));
        if ($this->refreshToken === '') {
            throw new \RuntimeException('refresh_token is required');
        }
        $this->rootFolder = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $orderBy = trim((string) ($this->addition['order_by'] ?? 'name'));
        $this->orderBy = in_array($orderBy, ['name', 'path', 'created', 'modified', 'size'], true) ? $orderBy : 'name';
        $dir = strtolower(trim((string) ($this->addition['order_direction'] ?? 'asc')));
        $this->orderDirection = $dir === 'desc' ? 'desc' : 'asc';
        $this->useOnlineApi = self::toBool($this->addition['use_online_api'] ?? null, true);
        $addr = trim((string) ($this->addition['api_url_address'] ?? 'https://api.oplist.org/yandexui/renewapi'));
        $this->apiAddress = $addr !== '' ? $addr : 'https://api.oplist.org/yandexui/renewapi';
        $this->clientId = trim((string) ($this->addition['client_id'] ?? ''));
        $this->clientSecret = trim((string) ($this->addition['client_secret'] ?? ''));
        $apiBase = trim((string) ($this->addition['api_base'] ?? ''));
        if ($apiBase !== '') {
            $this->apiBase = rtrim($apiBase, '/');
        }
        $oauthUrl = trim((string) ($this->addition['oauth_url'] ?? ''));
        if ($oauthUrl !== '') {
            $this->oauthUrl = $oauthUrl;
        }
        $this->refreshToken();
    }

    private function remotePath(string $actual): string
    {
        $actual = Path::fixAndClean('/' . ltrim($actual, '/'));
        if ($this->rootFolder === '/') {
            return $actual;
        }
        return $actual === '/' ? $this->rootFolder : Path::join($this->rootFolder, $actual);
    }

    /**
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function http(string $method, string $url, ?string $body = null, array $headers = [], ?string $uploadFile = null): array
    {
        $ch = curl_init($url);
        $respHeaders = [];
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
        ];
        if ($uploadFile !== null) {
            $fh = @fopen($uploadFile, 'rb');
            if ($fh === false) {
                curl_close($ch);
                throw new \RuntimeException('failed to open upload file');
            }
            $opts[CURLOPT_UPLOAD] = true;
            $opts[CURLOPT_INFILE] = $fh;
            $opts[CURLOPT_INFILESIZE] = (int) filesize($uploadFile);
            $opts[CURLOPT_TIMEOUT] = 0;
        } elseif ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $result = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($uploadFile !== null && isset($fh)) {
            fclose($fh);
        }
        curl_close($ch);
        if ($result === false) {
            throw new \RuntimeException('yandex request failed: ' . $error);
        }
        $decoded = json_decode((string) $result, true);
        return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $result, 'json' => $decoded];
    }

    private function refreshToken(): void
    {
        if ($this->useOnlineApi && $this->apiAddress !== '') {
            $url = $this->apiAddress . (str_contains($this->apiAddress, '?') ? '&' : '?')
                . http_build_query([
                    'refresh_ui' => $this->refreshToken,
                    'server_use' => 'true',
                    'driver_txt' => 'yandexui_go',
                ], '', '&', PHP_QUERY_RFC3986);
            $res = $this->http('GET', $url, null, ['Accept: application/json']);
            $json = is_array($res['json']) ? $res['json'] : [];
            $access = trim((string) ($json['access_token'] ?? ''));
            $refresh = trim((string) ($json['refresh_token'] ?? ''));
            if ($access === '' || $refresh === '') {
                $msg = trim((string) ($json['text'] ?? ($json['message'] ?? '')));
                if ($msg !== '') {
                    throw new \RuntimeException('failed to refresh token: ' . $msg);
                }
                throw new \RuntimeException('empty token returned from official API , a wrong refresh token may have been used');
            }
            $this->accessToken = $access;
            $this->refreshToken = $refresh;
            $this->persistAddition(['refresh_token' => $refresh]);
            return;
        }
        if ($this->clientId === '' || $this->clientSecret === '') {
            throw new \RuntimeException('empty ClientID or ClientSecret');
        }
        $form = http_build_query([
            'grant_type' => 'refresh_token',
            'refresh_token' => $this->refreshToken,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ], '', '&', PHP_QUERY_RFC3986);
        $res = $this->http('POST', $this->oauthUrl, $form, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json']);
        $json = is_array($res['json']) ? $res['json'] : [];
        if (!empty($json['error'])) {
            throw new \RuntimeException((string) $json['error'] . ' : ' . (string) ($json['error_description'] ?? ''));
        }
        $access = trim((string) ($json['access_token'] ?? ''));
        $refresh = trim((string) ($json['refresh_token'] ?? ''));
        if ($access === '' || $refresh === '') {
            throw new \RuntimeException('failed to refresh token: empty response');
        }
        $this->accessToken = $access;
        $this->refreshToken = $refresh;
        $this->persistAddition(['refresh_token' => $refresh]);
    }

    /**
     * @param array<string,string|int> $query
     * @return array<string,mixed>
     */
    private function request(string $pathname, string $method, array $query = [], bool $retried = false): array
    {
        $url = $this->apiBase . $pathname;
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = [
            'Authorization: OAuth ' . $this->accessToken,
            'Accept: application/json',
        ];
        $res = $this->http($method, $url, null, $headers);
        $json = $res['json'];
        $err = is_array($json) ? (string) ($json['error'] ?? '') : '';
        if ($err !== '' || $res['status'] >= 400) {
            if ($err === 'UnauthorizedError' || ($res['status'] === 401 && $err === '')) {
                if (!$retried) {
                    $this->refreshToken();
                    return $this->request($pathname, $method, $query, true);
                }
            }
            if (is_array($json)) {
                $desc = (string) ($json['description'] ?? ($json['message'] ?? $err));
                if ($desc === '') {
                    $desc = 'request failed, status: ' . $res['status'];
                }
                throw new \RuntimeException($desc);
            }
            throw new \RuntimeException('request failed, status: ' . $res['status']);
        }
        return is_array($json) ? $json : [];
    }

    /** @param array<string,mixed> $src */
    private function objFrom(array $src, string $fallbackName = '', string $path = ''): Obj
    {
        $obj = new Obj();
        $obj->name = (string) ($src['name'] ?? $fallbackName);
        $obj->size = (int) ($src['size'] ?? 0);
        $obj->isDir = (string) ($src['type'] ?? '') === 'dir';
        $obj->modified = Util::parseTime($src['modified'] ?? ($src['created'] ?? null));
        $obj->created = Util::parseTime($src['created'] ?? ($src['modified'] ?? null));
        $obj->path = $path;
        $obj->id = $path;
        $obj->provider = 'YandexDisk';
        return $obj;
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $remote): array
    {
        $limit = 100;
        $page = 1;
        $items = [];
        for ($guard = 0; $guard < 10000; $guard++) {
            $offset = ($page - 1) * $limit;
            $query = [
                'path' => $remote,
                'limit' => $limit,
                'offset' => $offset,
            ];
            if ($this->orderBy !== '') {
                $query['sort'] = ($this->orderDirection === 'desc' ? '-' : '') . $this->orderBy;
            }
            $resp = $this->request('', 'GET', $query);
            $embedded = is_array($resp['_embedded'] ?? null) ? $resp['_embedded'] : [];
            $pageItems = is_array($embedded['items'] ?? null) ? $embedded['items'] : [];
            foreach ($pageItems as $it) {
                if (is_array($it)) {
                    $items[] = $it;
                }
            }
            $total = (int) ($embedded['total'] ?? 0);
            $count = count($pageItems);
            if ($total <= $offset + $limit || $count === 0) {
                break;
            }
            $page++;
        }
        return $items;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $remote = $this->remotePath($dir);
        $out = [];
        foreach ($this->getFiles($remote) as $src) {
            $name = (string) ($src['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[] = $this->objFrom($src, $name, Path::join($dir, $name));
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->provider = 'YandexDisk';
            return $obj;
        }
        $remote = $this->remotePath($path);
        try {
            $data = $this->request('', 'GET', ['path' => $remote]);
        } catch (\Throwable $e) {
            if (str_contains(strtolower($e->getMessage()), 'not found')) {
                throw new \RuntimeException('object not found');
            }
            throw $e;
        }
        if ($data === [] || !isset($data['type'])) {
            throw new \RuntimeException('object not found');
        }
        return $this->objFrom($data, Path::base($path), $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $remote = $this->remotePath($path);
        $data = $this->request('/download', 'GET', ['path' => $remote]);
        $href = trim((string) ($data['href'] ?? ''));
        if ($href === '') {
            throw new \RuntimeException('empty download href');
        }
        return ['kind' => 'redirect', 'url' => $href];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $remote = $this->remotePath(Path::join($parentDir, $name));
        $this->request('', 'PUT', ['path' => $remote]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $from = $this->remotePath($srcPath);
        $to = $this->remotePath(Path::join($dstDir, $newName));
        $this->request('/move', 'POST', ['from' => $from, 'path' => $to, 'overwrite' => 'true']);
    }

    public function rename(string $path, string $newName): void
    {
        $from = $this->remotePath($path);
        $to = Path::join(Path::dir($from), $newName);
        $this->request('/move', 'POST', ['from' => $from, 'path' => $to, 'overwrite' => 'true']);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $from = $this->remotePath($srcPath);
        $to = $this->remotePath(Path::join($dstDir, $newName));
        $this->request('/copy', 'POST', ['from' => $from, 'path' => $to, 'overwrite' => 'true']);
    }

    public function remove(string $path, bool $isDir): void
    {
        $remote = $this->remotePath($path);
        $this->request('', 'DELETE', ['path' => $remote]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $remote = $this->remotePath(Path::join($dstDir, $name));
        $info = $this->request('/upload', 'GET', ['path' => $remote, 'overwrite' => 'true']);
        $href = trim((string) ($info['href'] ?? ''));
        $method = strtoupper(trim((string) ($info['method'] ?? 'PUT')));
        if ($href === '') {
            throw new \RuntimeException('empty upload href');
        }
        if ($method === '') {
            $method = 'PUT';
        }
        $res = $this->http($method, $href, null, [
            'Content-Type: application/octet-stream',
            'Content-Length: ' . (int) filesize($sourceFile),
            'Expect:',
        ], $sourceFile);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('yandex upload failed, status: ' . $res['status']);
        }
    }
}
