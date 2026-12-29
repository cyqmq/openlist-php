<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/ilanzou (iLanzou / 蓝奏云优享版 API).
 *
 * Implements AES-128-ECB request signing (mopan-sdk-go AesEncrypt), cookie jar
 * handling, login/token retry, CDN challenge retry, listing, encrypted
 * redirect link resolution with CDN size probe, folder/file operations,
 * Qiniu uploads (single + multipart) with result polling and quota details.
 */
final class IlanzouDriver extends AbstractDriver
{
    private const BASE = 'https://apis.ilanzou.com';
    private const SECRET = 'lanZouY-disk-app';
    private const BUCKET = 'wpanstore-lanzou';
    private const UNPROVED = 'unproved';
    private const PROVED = 'proved';
    private const DEV_VERSION = '125';
    private const SITE = 'https://www.ilanzou.com';
    private const DEFAULT_PART_SIZE = 8388608;

    private string $rootFolderId = '0';
    private string $username = '';
    private string $password = '';
    private string $ip = '';
    private string $token = '';
    private string $uuid = '';
    private string $userId = '';
    private string $account = '';
    private string $base = self::BASE;
    private string $secret = self::SECRET;
    private string $bucket = self::BUCKET;
    private string $unproved = self::UNPROVED;
    private string $proved = self::PROVED;
    private string $devVersion = self::DEV_VERSION;
    private string $site = self::SITE;
    /** @var array<string,array<string,string>> domain => [name => value] */
    private array $cookies = [];

    public static function info(): array
    {
        return self::metaInfo('ILanZou');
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
        $root = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        $this->rootFolderId = $root !== '' ? $root : '0';
        $this->username = (string) ($this->addition['username'] ?? '');
        $this->password = (string) ($this->addition['password'] ?? '');
        $this->ip = (string) ($this->addition['ip'] ?? '');
        $this->token = trim((string) ($this->addition['Token'] ?? ($this->addition['token'] ?? '')));
        $this->uuid = trim((string) ($this->addition['UUID'] ?? ($this->addition['uuid'] ?? '')));
        $this->cookies = [];

        if ($this->uuid === '') {
            $res = $this->unproved('/getUuid', 'GET');
            $this->uuid = (string) ($res['uuid'] ?? '');
            $this->persist();
        }
        $res = $this->proved('/user/account/map', 'GET');
        $map = is_array($res['map'] ?? null) ? $res['map'] : [];
        $this->userId = (string) ($map['userId'] ?? '');
        $this->account = (string) ($map['account'] ?? '');
    }

    private function persist(): void
    {
        $this->addition['Token'] = $this->token;
        $this->addition['UUID'] = $this->uuid;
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

    // ------------------------------------------------------------------
    // Cookie jar
    // ------------------------------------------------------------------

    /** @param array<string,string> $headers */
    private function storeCookies(string $host, array $headers): void
    {
        $raw = (string) ($headers['set-cookie'] ?? '');
        if ($raw === '') {
            return;
        }
        $host = strtolower($host);
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $first = trim(explode(';', $line, 2)[0]);
            if ($first === '' || !str_contains($first, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $first, 2);
            $domain = $host;
            if (preg_match('/;\s*domain=([^;]+)/i', $line, $m)) {
                $domain = strtolower(ltrim(trim($m[1]), '.'));
            }
            $this->cookies[$domain][trim($name)] = trim($value);
        }
    }

    private function cookieHeaderFor(string $host): string
    {
        $host = strtolower($host);
        $pairs = [];
        foreach ($this->cookies as $domain => $map) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                foreach ($map as $name => $value) {
                    $pairs[] = $name . '=' . $value;
                }
            }
        }
        return implode('; ', $pairs);
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string}
     */
    private function apiHttp(string $method, string $url, mixed $body, array $headers, bool $follow = true, int $timeout = 120): array
    {
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        $cookie = $this->cookieHeaderFor($host);
        if ($cookie !== '') {
            $headers['Cookie'] = isset($headers['Cookie']) && $headers['Cookie'] !== ''
                ? $headers['Cookie'] . '; ' . $cookie
                : $cookie;
        }
        $res = Http::request($method, $url, $body, $headers, ['follow' => $follow, 'timeout' => $timeout]);
        $this->storeCookies($host, $res['headers']);
        return $res;
    }

    // ------------------------------------------------------------------
    // Crypto / signing helpers
    // ------------------------------------------------------------------

    private static function aesEncrypt(string $data, string $key): string
    {
        $enc = openssl_encrypt($data, 'AES-128-ECB', $key, OPENSSL_RAW_DATA);
        if ($enc === false) {
            throw new \RuntimeException('AES encrypt failed');
        }
        return $enc;
    }

    /** @return array{0:int,1:string} [timestamp ms, hex encrypted timestamp] */
    private function getTimestamp(): array
    {
        $ts = (int) floor(microtime(true) * 1000);
        $enc = self::aesEncrypt((string) $ts, $this->secret);
        return [$ts, bin2hex($enc)];
    }

    private static function appTokenQueryValue(string $token): string
    {
        return str_replace('%3A', ':', rawurlencode($token));
    }

    /**
     * @param array<string,mixed>|null $body
     * @param array<string,string> $extraQuery
     * @return array<string,mixed>
     */
    private function request(
        string $pathname,
        string $method,
        ?array $body = null,
        bool $proved = false,
        bool $retry = false,
        array $extraQuery = []
    ): array {
        [, $timestamp] = $this->getTimestamp();
        $params = [
            'uuid=' . rawurlencode($this->uuid),
            'devType=6',
            'devCode=' . rawurlencode($this->uuid),
            'devModel=chrome',
            'devVersion=' . rawurlencode($this->devVersion),
            'appVersion=',
            'timestamp=' . $timestamp,
        ];
        if ($proved) {
            $params[] = 'appToken=' . self::appTokenQueryValue($this->token);
        }
        $params[] = 'extra=2';
        $query = implode('&', $params);
        if ($extraQuery !== []) {
            ksort($extraQuery);
            $query .= '&' . http_build_query($extraQuery);
        }
        $url = $this->base . $pathname . '?' . $query;
        $headers = [
            'Origin' => $this->site,
            'Referer' => $this->site . '/',
            'Accept-Encoding' => 'gzip',
            'Accept-Language' => 'zh-CN,zh;q=0.9,en-US;q=0.8,en;q=0.8',
        ];
        if ($this->ip !== '') {
            $headers['X-Forwarded-For'] = $this->ip;
        }
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        $res = $this->apiHttp($method, $url, $body, $headers, true, 120);
        $status = (int) $res['status'];
        $ct = strtolower((string) ($res['headers']['content-type'] ?? ''));
        if ($status === 409 && str_contains($ct, 'text/html') && str_contains((string) $res['body'], '403')) {
            if (!$retry) {
                return $this->request($pathname, $method, $body, $proved, true, $extraQuery);
            }
            throw new \RuntimeException('iLanzou CDN rejected ' . $pathname . ' with HTML 403; retry later or delete from the console');
        }
        $json = is_array($res['json']) ? $res['json'] : (json_decode((string) $res['body'], true) ?: []);
        $code = (int) ($json['code'] ?? 0);
        $msg = (string) ($json['msg'] ?? '');
        if ($code !== 200) {
            if (!$retry && $proved && (in_array($code, [-1, -2], true) || $this->token === '')) {
                $this->login();
                return $this->request($pathname, $method, $body, $proved, true, $extraQuery);
            }
            throw new \RuntimeException($code . ': ' . $msg);
        }
        return $json;
    }

    /** @param array<string,mixed>|null $body @return array<string,mixed> */
    private function unproved(string $pathname, string $method, ?array $body = null): array
    {
        return $this->request('/' . $this->unproved . $pathname, $method, $body, false);
    }

    /** @param array<string,mixed>|null $body @return array<string,mixed> */
    private function proved(string $pathname, string $method, ?array $body = null, array $extraQuery = []): array
    {
        return $this->request('/' . $this->proved . $pathname, $method, $body, true, false, $extraQuery);
    }

    private function login(): void
    {
        $res = $this->unproved('/login', 'POST', [
            'loginName' => $this->username,
            'loginPwd' => $this->password,
        ]);
        $token = (string) ($res['data']['appToken'] ?? '');
        if ($token === '') {
            throw new \RuntimeException('failed to login: token is empty, resp: ' . json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $this->token = $token;
        $this->persist();
    }

    // ------------------------------------------------------------------
    // Path / item helpers
    // ------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    private function fetchItems(string $folderId): array
    {
        $items = [];
        $offset = 1;
        for ($guard = 0; $guard < 10000; $guard++) {
            $resp = $this->proved('/record/file/list', 'GET', null, [
                'offset' => (string) $offset,
                'limit' => '60',
                'folderId' => $folderId,
                'type' => '0',
            ]);
            $list = is_array($resp['list'] ?? null) ? $resp['list'] : [];
            foreach ($list as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
            $cur = (int) ($resp['offset'] ?? 0);
            $totalPage = (int) ($resp['totalPage'] ?? 0);
            if ($cur < $totalPage) {
                $offset++;
            } else {
                break;
            }
        }
        return $items;
    }

    private static function parseUpdTime(string $s): int
    {
        if ($s === '') {
            return 0;
        }
        try {
            $dt = new \DateTimeImmutable($s);
            return $dt->getTimestamp();
        } catch (\Throwable) {
            return 0;
        }
    }

    private static function itemToObj(array $f, string $path = ''): Obj
    {
        $upd = self::parseUpdTime((string) ($f['updTime'] ?? ''));
        if ((int) ($f['fileType'] ?? 0) === 2) {
            $obj = Obj::dir((string) ($f['folderName'] ?? ''), $upd);
            $obj->id = (string) ((int) ($f['folderId'] ?? 0));
            $obj->size = 0;
        } else {
            $obj = Obj::file(
                (string) ($f['fileName'] ?? ''),
                ((int) ($f['fileSize'] ?? 0)) * 1024,
                $upd
            );
            $obj->id = (string) ((int) ($f['fileId'] ?? 0));
        }
        $obj->path = $path;
        $obj->provider = 'ILanZou';
        return $obj;
    }

    private function resolveEntry(string $path): ?array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return null;
        }
        $current = $this->rootFolderId;
        $segments = explode('/', trim($path, '/'));
        $last = count($segments) - 1;
        $entry = null;
        foreach ($segments as $i => $seg) {
            $found = null;
            foreach ($this->fetchItems($current) as $item) {
                $isDir = (int) ($item['fileType'] ?? 0) === 2;
                $name = $isDir ? (string) ($item['folderName'] ?? '') : (string) ($item['fileName'] ?? '');
                if ($name === $seg) {
                    $found = $item;
                    break;
                }
            }
            if ($found === null) {
                return null;
            }
            $entry = $found;
            if ($i !== $last) {
                if ((int) ($found['fileType'] ?? 0) !== 2) {
                    return null;
                }
                $current = (string) ((int) ($found['folderId'] ?? 0));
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
        $entry = $this->resolveEntry($path);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        if ((int) ($entry['fileType'] ?? 0) === 2) {
            return (string) ((int) ($entry['folderId'] ?? 0));
        }
        return (string) ((int) ($entry['fileId'] ?? 0));
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        if ($dir === '/') {
            $folderId = $this->rootFolderId;
        } else {
            $entry = $this->resolveEntry($dir);
            if ($entry === null) {
                throw new \RuntimeException('object not found');
            }
            $folderId = (string) ((int) ($entry['folderId'] ?? 0));
        }
        $out = [];
        foreach ($this->fetchItems($folderId) as $item) {
            $obj = self::itemToObj($item);
            if ($obj->name !== '') {
                $obj->path = Path::join($dir, $obj->name);
                $out[] = $obj;
            }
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
            $obj->provider = 'ILanZou';
            return $obj;
        }
        $entry = $this->resolveEntry($path);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        return self::itemToObj($entry, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id !== '' ? $file->id : $this->resolveId($path);
        [$ts, $tsStr] = $this->getTimestamp();
        $params = [
            'uuid=' . rawurlencode($this->uuid),
            'devType=6',
            'devCode=' . rawurlencode($this->uuid),
            'devModel=chrome',
            'devVersion=' . rawurlencode($this->devVersion),
            'appVersion=',
            'timestamp=' . $tsStr,
            'appToken=' . self::appTokenQueryValue($this->token),
            'enable=1',
        ];
        $downloadId = bin2hex(self::aesEncrypt($id . '|' . $this->userId, $this->secret));
        $params[] = 'downloadId=' . rawurlencode($downloadId);
        $auth = bin2hex(self::aesEncrypt($id . '|' . $ts, $this->secret));
        $params[] = 'auth=' . rawurlencode($auth);
        $realUrl = $this->base . '/' . $this->unproved . '/file/redirect?' . implode('&', $params);
        $headers = [
            'Origin' => $this->site,
            'Referer' => $this->site . '/',
            'Accept-Encoding' => 'gzip',
            'Accept-Language' => 'zh-CN,zh;q=0.9,en-US;q=0.8,en;q=0.8',
        ];
        if ($this->ip !== '') {
            $headers['X-Forwarded-For'] = $this->ip;
        }
        $res = $this->apiHttp('GET', $realUrl, null, $headers, false, 60);
        $status = (int) $res['status'];
        $location = (string) ($res['headers']['location'] ?? '');
        $json = is_array($res['json']) ? $res['json'] : (json_decode((string) $res['body'], true) ?: []);
        $msg = (string) ($json['msg'] ?? '');
        if ($location !== '' && in_array($status, [301, 302, 303, 307, 308], true)) {
            $realUrl = $location;
        } elseif ($status === 200 && $location !== '') {
            $realUrl = $location;
        } elseif ($status === 200) {
            $url = (string) ($json['url'] ?? '');
            if ($url === '') {
                $url = (string) ($json['data']['url'] ?? '');
            }
            if ($url === '') {
                throw new \RuntimeException('download resolver returned no URL: ' . $msg);
            }
            $realUrl = $url;
        } else {
            throw new \RuntimeException('redirect failed, status: ' . $status . ', location: ' . $location . ', msg: ' . $msg);
        }
        $contentLength = 0;
        try {
            $head = $this->apiHttp('HEAD', $realUrl, null, [], true, 5);
            if ((int) $head['status'] >= 200 && (int) $head['status'] < 300) {
                $cl = (string) ($head['headers']['content-length'] ?? '');
                if ($cl !== '' && (int) $cl > 0) {
                    $contentLength = (int) $cl;
                }
            }
        } catch (\Throwable) {
        }
        return [
            'kind' => 'remote',
            'url' => $realUrl,
            'headers' => [],
            'contentLength' => $contentLength,
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveId($parentDir);
        $this->proved('/file/folder/save', 'POST', [
            'folderDesc' => '',
            'folderId' => $parentId,
            'folderName' => $name,
        ]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $src = $this->resolveEntry($srcPath);
        if ($src === null) {
            throw new \RuntimeException('object not found');
        }
        $isDir = (int) ($src['fileType'] ?? 0) === 2;
        $srcId = $isDir ? (string) ((int) ($src['folderId'] ?? 0)) : (string) ((int) ($src['fileId'] ?? 0));
        $dstId = $this->resolveId($dstDir);
        $folderIds = $isDir ? $srcId : '';
        $fileIds = $isDir ? '' : $srcId;
        $this->proved('/file/folder/move', 'POST', [
            'folderIds' => $folderIds,
            'fileIds' => $fileIds,
            'targetId' => $dstId,
        ]);
        $base = Path::base(Path::fixAndClean('/' . ltrim($srcPath, '/')));
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $src = $this->resolveEntry($path);
        if ($src === null) {
            throw new \RuntimeException('object not found');
        }
        $isDir = (int) ($src['fileType'] ?? 0) === 2;
        if ($isDir) {
            $this->proved('/file/folder/edit', 'POST', [
                'folderDesc' => '',
                'folderId' => (string) ((int) ($src['folderId'] ?? 0)),
                'folderName' => $newName,
            ]);
        } else {
            $this->proved('/file/edit', 'POST', [
                'fileDesc' => '',
                'fileId' => (string) ((int) ($src['fileId'] ?? 0)),
                'fileName' => $newName,
            ]);
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function remove(string $path, bool $isDir): void
    {
        $entry = $this->resolveEntry($path);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        $isDirReal = (int) ($entry['fileType'] ?? 0) === 2;
        $id = $isDirReal ? (string) ((int) ($entry['folderId'] ?? 0)) : (string) ((int) ($entry['fileId'] ?? 0));
        $this->proved('/file/delete', 'POST', [
            'folderIds' => $isDirReal ? $id : '',
            'fileIds' => $isDirReal ? '' : $id,
            'status' => 0,
        ]);
    }

    private static function detectMime(string $file): string
    {
        if (function_exists('finfo_open')) {
            $fi = @finfo_open(FILEINFO_MIME_TYPE);
            if ($fi !== false) {
                $m = @finfo_file($fi, $file);
                finfo_close($fi);
                if (is_string($m) && $m !== '') {
                    return $m;
                }
            }
        }
        return 'application/octet-stream';
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $size = (int) filesize($sourceFile);
        if ($size < 0) {
            throw new \RuntimeException('failed to read upload file');
        }
        $etag = md5_file($sourceFile);
        if ($etag === false) {
            throw new \RuntimeException('failed to hash upload file');
        }
        $folderId = $this->resolveId($dstDir);
        $fileSizeKiB = intdiv($size + 1023, 1024);
        if ($fileSizeKiB < 1) {
            $fileSizeKiB = 1;
        }
        $res = $this->proved('/7n/getUpToken', 'POST', [
            'fileId' => '',
            'fileName' => $name,
            'fileSize' => $fileSizeKiB,
            'folderId' => $folderId,
            'md5' => $etag,
            'type' => 1,
        ]);
        $upToken = (string) ($res['upToken'] ?? '');
        if ($upToken === '-1') {
            // instant upload (rapid)
            return;
        }
        $key = sprintf('disk/%04d/%02d/%02d/%s/%d.rar', (int) date('Y'), (int) date('m'), (int) date('d'), $this->account, (int) floor(microtime(true) * 1000));
        $token = '';
        if ($size <= self::DEFAULT_PART_SIZE) {
            $mime = self::detectMime($sourceFile);
            $upload = Http::request('POST', 'https://upload.qiniup.com/', [
                'token' => $upToken,
                'key' => $key,
                'fname' => $name,
                'file' => new \CURLFile($sourceFile, $mime, $name),
            ], [], ['form' => true, 'timeout' => 600]);
            $json = is_array($upload['json']) ? $upload['json'] : (json_decode((string) $upload['body'], true) ?: []);
            $token = (string) ($json['token'] ?? '');
        } else {
            $keyBase64 = strtr(base64_encode($key), '+/', '-_');
            $init = Http::request('POST', 'https://upload.qiniup.com/buckets/' . $this->bucket . '/objects/' . $keyBase64 . '/uploads', null, [
                'Authorization' => 'UpToken ' . $upToken,
            ], ['timeout' => 120]);
            $initJson = is_array($init['json']) ? $init['json'] : (json_decode((string) $init['body'], true) ?: []);
            $uploadId = (string) ($initJson['uploadId'] ?? '');
            if ($uploadId === '') {
                throw new \RuntimeException('qiniu initiate multipart failed');
            }
            $partNum = intdiv($size + self::DEFAULT_PART_SIZE - 1, self::DEFAULT_PART_SIZE);
            $parts = [];
            $fh = @fopen($sourceFile, 'rb');
            if ($fh === false) {
                throw new \RuntimeException('failed to open upload file');
            }
            try {
                for ($i = 1; $i <= $partNum; $i++) {
                    $len = min(self::DEFAULT_PART_SIZE, $size - ($i - 1) * self::DEFAULT_PART_SIZE);
                    $data = (string) fread($fh, $len);
                    if (strlen($data) !== $len) {
                        throw new \RuntimeException('failed to read upload chunk');
                    }
                    $url = 'https://upload.qiniup.com/buckets/' . $this->bucket . '/objects/' . $keyBase64 . '/uploads/' . $uploadId . '/' . $i;
                    $partRes = Http::request('PUT', $url, $data, [
                        'Authorization' => 'UpToken ' . $upToken,
                    ], ['timeout' => 600]);
                    $pj = is_array($partRes['json']) ? $partRes['json'] : (json_decode((string) $partRes['body'], true) ?: []);
                    $parts[] = [
                        'partNumber' => $i,
                        'etag' => (string) ($pj['etag'] ?? ''),
                    ];
                }
            } finally {
                fclose($fh);
            }
            $completeRes = Http::request('POST', 'https://upload.qiniup.com/buckets/' . $this->bucket . '/objects/' . $keyBase64 . '/uploads/' . $uploadId, [
                'fnmae' => $name,
                'parts' => $parts,
            ], [
                'Authorization' => 'UpToken ' . $upToken,
            ], ['timeout' => 120]);
            $cj = is_array($completeRes['json']) ? $completeRes['json'] : (json_decode((string) $completeRes['body'], true) ?: []);
            $token = (string) ($cj['token'] ?? '');
        }
        $respList = [];
        for ($i = 0; $i < 10; $i++) {
            $tokenTime = date('D M d Y H:i:s') . ' GMT' . date('O') . ' (' . date('T') . ')';
            $res = $this->request('/' . $this->unproved . '/7n/results', 'POST', null, false, false, [
                'tokenList' => $token,
                'tokenTime' => $tokenTime,
            ]);
            $respList = is_array($res['list'] ?? null) ? $res['list'] : [];
            if (count($respList) === 0) {
                throw new \RuntimeException('upload failed, empty response');
            }
            if ((int) ($respList[0]['status'] ?? 0) === 1) {
                break;
            }
            usleep(1000000);
        }
        $status = (int) ($respList[0]['status'] ?? 0);
        if ($status !== 1) {
            throw new \RuntimeException('upload failed, status: ' . $status);
        }
    }

    public function details(): ?array
    {
        try {
            $res = $this->proved('/user/account/map', 'GET');
        } catch (\Throwable) {
            return null;
        }
        $map = is_array($res['map'] ?? null) ? $res['map'] : [];
        $vip = ((int) ($map['vipSize'] ?? 0)) * 1024;
        $total = ((int) ($map['totalSize'] ?? 0)) * 1024;
        $reward = ((int) ($map['rewardSize'] ?? 0)) * 1024;
        $used = ((int) ($map['usedSize'] ?? 0)) * 1024;
        $totalSpace = $total + $reward + $vip;
        return [
            'total_space' => $totalSpace,
            'used_space' => $used,
            'free_space' => max(0, $totalSpace - $used),
        ];
    }
}
