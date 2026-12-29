<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/quark_uc_tv (Quark TV API, read only).
 *
 * Implements the TV request signing (md5(req_id) + sha256(x-pan-token)),
 * QR-code login flow via query_token, refresh-token exchange, listing,
 * download links and optional video streaming links.
 */
final class QuarkTvDriver extends AbstractDriver
{
    private const API = 'https://open-api-drive.quark.cn';
    private const CLIENT_ID = 'd3194e61504e493eb6222857bccfed94';
    private const SIGN_KEY = 'kw2dvtd7p4t3pjl2d9ed9yc8yej8kw2d';
    private const APP_VER = '1.8.2.2';
    private const CHANNEL = 'GENERAL';
    private const CODE_API = 'http://api.extscreen.com/quarkdrive';
    private const USER_AGENT = 'Mozilla/5.0 (Linux; U; Android 13; zh-cn; M2004J7AC Build/UKQ1.231108.001) AppleWebKit/533.1 (KHTML, like Gecko) Mobile Safari/533.1';
    private const DEVICE_BRAND = 'Xiaomi';
    private const PLATFORM = 'tv';
    private const DEVICE_NAME = 'M2004J7AC';
    private const DEVICE_MODEL = 'M2004J7AC';
    private const BUILD_DEVICE = 'M2004J7AC';
    private const BUILD_PRODUCT = 'M2004J7AC';
    private const DEVICE_GPU = 'Adreno (TM) 550';
    private const ACTIVITY_RECT = '{}';

    private string $rootFolderId = '0';
    private string $orderBy = 'updated_at';
    private string $orderDirection = 'desc';
    private string $refreshToken = '';
    private string $deviceId = '';
    private string $queryToken = '';
    private string $linkMethod = 'download';
    private string $accessToken = '';
    private string $apiBase = self::API;

    public static function info(): array
    {
        return self::metaInfo('QuarkTV');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $root = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        $this->rootFolderId = $root !== '' ? $root : '0';
        $ob = trim((string) ($this->addition['order_by'] ?? 'updated_at'));
        $this->orderBy = $ob !== '' ? $ob : 'updated_at';
        $od = strtolower(trim((string) ($this->addition['order_direction'] ?? 'desc')));
        $this->orderDirection = $od === 'asc' ? 'asc' : 'desc';
        $this->refreshToken = trim((string) ($this->addition['refresh_token'] ?? ''));
        $this->deviceId = trim((string) ($this->addition['device_id'] ?? ''));
        $this->queryToken = trim((string) ($this->addition['query_token'] ?? ''));
        $lm = trim((string) ($this->addition['link_method'] ?? 'download'));
        $this->linkMethod = $lm === 'streaming' ? 'streaming' : 'download';
        $base = trim((string) ($this->addition['api_base'] ?? ''));
        $this->apiBase = $base !== '' ? rtrim($base, '/') : self::API;

        if ($this->deviceId === '') {
            $this->deviceId = md5((string) microtime(true));
            $this->addition['device_id'] = $this->deviceId;
            $this->persist();
        }

        if ($this->refreshToken === '') {
            if ($this->queryToken === '') {
                $qrData = $this->getLoginCode();
                $html = "<body>\n        <img src=\"data:image/jpeg;base64," . $qrData . "\"/>\n    </body>";
                throw new \RuntimeException("need verify: \n" . $html);
            }
            $code = $this->getCode();
            $this->getRefreshTokenByTV($code, false);
        }
        if ($this->accessToken === '') {
            $this->getRefreshTokenByTV($this->refreshToken, true);
        }
        $this->isLogin();
    }

    private function persist(): void
    {
        $this->addition['refresh_token'] = $this->refreshToken;
        $this->addition['query_token'] = $this->queryToken;
        $this->addition['device_id'] = $this->deviceId;
        $this->storage['addition'] = json_encode($this->addition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $id = (int) ($this->storage['id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        try {
            $cfg = \OpenList\Support\Config::load();
            $store = new \OpenList\Support\Store($cfg);
            $row = $store->storageById($id);
            if ($row === null) {
                return;
            }
            $row['addition'] = $this->storage['addition'];
            $store->updateStorage($row);
        } catch (\Throwable) {
        }
    }

    /** @return array{0:string,1:string,2:string} [tm, xPanToken, reqId] */
    private function generateReqSign(string $method, string $pathname, string $key): array
    {
        $timestamp = (string) (int) floor(microtime(true) * 1000);
        if ($this->deviceId === '') {
            $this->deviceId = md5($timestamp);
            $this->addition['device_id'] = $this->deviceId;
            $this->persist();
        }
        $reqId = md5($this->deviceId . $timestamp);
        $tokenData = $method . '&' . $pathname . '&' . $timestamp . '&' . $key;
        $xPanToken = hash('sha256', $tokenData);
        return [$timestamp, $xPanToken, $reqId];
    }

    /**
     * @param array<string,string> $extraQuery
     * @return array<string,mixed>
     */
    private function request(string $pathname, string $method, array $extraQuery = [], bool $retried = false): array
    {
        [$tm, $token, $reqId] = $this->generateReqSign($method, $pathname, self::SIGN_KEY);
        $query = array_merge([
            'req_id' => $reqId,
            'access_token' => $this->accessToken,
            'app_ver' => self::APP_VER,
            'device_id' => $this->deviceId,
            'device_brand' => self::DEVICE_BRAND,
            'platform' => self::PLATFORM,
            'device_name' => self::DEVICE_NAME,
            'device_model' => self::DEVICE_MODEL,
            'build_device' => self::BUILD_DEVICE,
            'build_product' => self::BUILD_PRODUCT,
            'device_gpu' => self::DEVICE_GPU,
            'activity_rect' => self::ACTIVITY_RECT,
            'channel' => self::CHANNEL,
        ], $extraQuery);
        $url = $this->apiBase . $pathname . '?' . http_build_query($query);
        $headers = [
            'Accept' => 'application/json, text/plain, */*',
            'User-Agent' => self::USER_AGENT,
            'x-pan-tm' => $tm,
            'x-pan-token' => $token,
            'x-pan-client-id' => self::CLIENT_ID,
        ];
        $res = Http::request($method, $url, null, $headers, ['timeout' => 60]);
        $json = is_array($res['json']) ? $res['json'] : (json_decode($res['body'], true) ?: []);
        $status = (int) ($json['status'] ?? 0);
        $errno = (int) ($json['errno'] ?? 0);
        $errorInfo = (string) ($json['error_info'] ?? '');
        $errInfoLower = strtolower(trim($errorInfo));
        $maybeTokenInvalid = ($status === -1 && ($errno === 10001 || $errno === 11001))
            || ($errInfoLower !== '' && (str_contains($errInfoLower, 'access token')
                || str_contains($errInfoLower, 'access_token')
                || str_contains($errInfoLower, 'token无效')
                || str_contains($errInfoLower, 'token 无效')));
        if ($maybeTokenInvalid && !$retried) {
            $this->getRefreshTokenByTV($this->refreshToken, true);
            return $this->request($pathname, $method, $extraQuery, true);
        }
        if ($status >= 400 || $errno !== 0) {
            throw new \RuntimeException($errorInfo !== '' ? $errorInfo : 'request failed, status: ' . $res['status']);
        }
        if ($res['status'] >= 400) {
            throw new \RuntimeException('request failed, status: ' . $res['status']);
        }
        if (!is_array($res['json'])) {
            throw new \RuntimeException('request failed: invalid json response');
        }
        return $res['json'];
    }

    private function getLoginCode(): string
    {
        $resp = $this->request('/oauth/authorize', 'GET', [
            'auth_type' => 'code',
            'client_id' => self::CLIENT_ID,
            'scope' => 'netdisk',
            'qrcode' => '1',
            'qr_width' => '460',
            'qr_height' => '460',
        ]);
        $queryToken = (string) ($resp['query_token'] ?? '');
        if ($queryToken !== '') {
            $this->queryToken = $queryToken;
            $this->addition['query_token'] = $queryToken;
            $this->persist();
        }
        return (string) ($resp['qr_data'] ?? '');
    }

    private function getCode(): string
    {
        $resp = $this->request('/oauth/code', 'GET', [
            'client_id' => self::CLIENT_ID,
            'scope' => 'netdisk',
            'query_token' => $this->queryToken,
        ]);
        return (string) ($resp['code'] ?? '');
    }

    private function getRefreshTokenByTV(string $code, bool $isRefresh): void
    {
        [, , $reqId] = $this->generateReqSign('POST', '/token', self::SIGN_KEY);
        $body = [
            'req_id' => $reqId,
            'app_ver' => self::APP_VER,
            'device_id' => $this->deviceId,
            'device_brand' => self::DEVICE_BRAND,
            'platform' => self::PLATFORM,
            'device_name' => self::DEVICE_NAME,
            'device_model' => self::DEVICE_MODEL,
            'build_device' => self::BUILD_DEVICE,
            'build_product' => self::BUILD_PRODUCT,
            'device_gpu' => self::DEVICE_GPU,
            'activity_rect' => self::ACTIVITY_RECT,
            'channel' => self::CHANNEL,
        ];
        if ($isRefresh) {
            $body['refresh_token'] = $code;
        } else {
            $body['code'] = $code;
        }
        $res = Http::request('POST', self::CODE_API . '/token', $body, [
            'Content-Type' => 'application/json',
        ], ['timeout' => 60]);
        $json = is_array($res['json']) ? $res['json'] : (json_decode($res['body'], true) ?: []);
        $respCode = (int) ($json['code'] ?? 0);
        if ($respCode !== 200) {
            throw new \RuntimeException((string) ($json['message'] ?? ('token request failed, code: ' . $respCode)));
        }
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $newRefresh = (string) ($data['refresh_token'] ?? '');
        if ($newRefresh === '') {
            throw new \RuntimeException('refresh token is empty');
        }
        $this->refreshToken = $newRefresh;
        $this->addition['refresh_token'] = $newRefresh;
        $this->accessToken = (string) ($data['access_token'] ?? '');
        $this->persist();
    }

    private function isLogin(): void
    {
        $this->request('/user', 'GET', ['method' => 'user_info']);
    }

    /** @return array<int,array<string,mixed>> */
    private function listRaw(string $parentId, int $pageIndex): array
    {
        $desc = $this->orderDirection === 'asc' ? '0' : '1';
        $orderBy = $this->orderBy === 'file_name' ? '1' : '3';
        $resp = $this->request('/file', 'GET', [
            'method' => 'list',
            'parent_fid' => $parentId,
            'order_by' => $orderBy,
            'desc' => $desc,
            'category' => '',
            'source' => '',
            'ex_source' => '',
            'list_all' => '0',
            'page_size' => '100',
            'page_index' => (string) $pageIndex,
        ]);
        return is_array($resp['data']['files'] ?? null) ? $resp['data']['files'] : [];
    }

    /** @return array<int,array<string,mixed>> */
    private function getAllRaw(string $parentId): array
    {
        $out = [];
        $pageSize = 100;
        for ($pageIndex = 0; $pageIndex < 10000; $pageIndex++) {
            $resp = $this->request('/file', 'GET', [
                'method' => 'list',
                'parent_fid' => $parentId,
                'order_by' => $this->orderBy === 'file_name' ? '1' : '3',
                'desc' => $this->orderDirection === 'asc' ? '0' : '1',
                'category' => '',
                'source' => '',
                'ex_source' => '',
                'list_all' => '0',
                'page_size' => (string) $pageSize,
                'page_index' => (string) $pageIndex,
            ]);
            $files = is_array($resp['data']['files'] ?? null) ? $resp['data']['files'] : [];
            foreach ($files as $f) {
                if (is_array($f)) {
                    $out[] = $f;
                }
            }
            $total = (int) ($resp['data']['total_count'] ?? 0);
            if ($pageIndex * $pageSize >= $total) {
                break;
            }
        }
        return $out;
    }

    private static function rawToObj(array $f, string $path = ''): Obj
    {
        $obj = new Obj();
        $obj->id = (string) ($f['fid'] ?? '');
        $obj->name = (string) ($f['filename'] ?? '');
        $obj->size = (int) ($f['size'] ?? 0);
        $obj->isDir = (int) ($f['isdir'] ?? 0) === 1;
        $obj->modified = Util::parseTime($f['updated_at'] ?? 0);
        $obj->created = Util::parseTime($f['created_at'] ?? 0);
        if ($obj->created === 0) {
            $obj->created = $obj->modified;
        }
        $obj->thumb = (string) ($f['thumbnail_url'] ?? '');
        $obj->path = $path;
        $obj->provider = 'QuarkTV';
        return $obj;
    }

    /** @return array<string,mixed>|null */
    private function findEntry(string $path): ?array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return null;
        }
        $parent = $this->rootFolderId;
        $segments = explode('/', trim($path, '/'));
        $last = count($segments) - 1;
        $entry = null;
        foreach ($segments as $i => $seg) {
            $found = null;
            foreach ($this->getAllRaw($parent) as $f) {
                if ((string) ($f['filename'] ?? '') === $seg) {
                    $found = $f;
                    break;
                }
            }
            if ($found === null) {
                return null;
            }
            $entry = $found;
            if ($i !== $last) {
                $parent = (string) ($found['fid'] ?? '');
            }
        }
        return $entry;
    }

    private function resolveId(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootFolderId;
        }
        $entry = $this->findEntry($path);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        return (string) ($entry['fid'] ?? '');
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $parentId = $dir === '/' ? $this->rootFolderId : $this->resolveId($dir);
        $out = [];
        foreach ($this->getAllRaw($parentId) as $f) {
            $name = (string) ($f['filename'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[] = self::rawToObj($f, Path::join($dir, $name));
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootFolderId;
            $obj->path = '/';
            $obj->provider = 'QuarkTV';
            return $obj;
        }
        $entry = $this->findEntry($path);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        return self::rawToObj($entry, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id !== '' ? $file->id : $this->resolveId($path);
        if ($this->linkMethod === 'streaming' && !$file->isDir && $file->size > 0) {
            $entry = $this->findEntry($path);
            if ($entry !== null && (int) ($entry['category'] ?? 0) === 1) {
                return $this->getTranscodingLink($id);
            }
        }
        return $this->getDownloadLink($id, $file->size);
    }

    private function getTranscodingLink(string $id): array
    {
        $resp = $this->request('/file', 'GET', [
            'method' => 'streaming',
            'group_by' => 'source',
            'fid' => $id,
            'resolution' => 'low,normal,high,super,2k,4k',
            'support' => 'dolby_vision',
        ]);
        foreach ((array) ($resp['data']['video_info'] ?? []) as $info) {
            if (!is_array($info)) {
                continue;
            }
            $url = (string) ($info['url'] ?? '');
            if ($url !== '') {
                return [
                    'kind' => 'remote',
                    'url' => $url,
                    'headers' => [],
                    'contentLength' => (int) ($info['size'] ?? 0),
                ];
            }
        }
        throw new \RuntimeException('no link found');
    }

    private function getDownloadLink(string $id, int $size): array
    {
        $resp = $this->request('/file', 'GET', [
            'method' => 'download',
            'group_by' => 'source',
            'fid' => $id,
            'resolution' => 'low,normal,high,super,2k,4k',
            'support' => 'dolby_vision',
        ]);
        $url = (string) ($resp['data']['download_url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => [],
            'contentLength' => $size,
        ];
    }

    // ------------------------------------------------------------------
    // Write (upstream is read-only)
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        throw new \RuntimeException('not implement');
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        throw new \RuntimeException('not implement');
    }

    public function remove(string $path, bool $isDir): void
    {
        throw new \RuntimeException('not implement');
    }

    public function rename(string $path, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function details(): ?array
    {
        return null;
    }
}
