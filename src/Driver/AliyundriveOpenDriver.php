<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;
use OpenList\Support\Util;

/**
 * Port of drivers/aliyundrive_open (Aliyun Drive Open Platform API).
 *
 * Features: online API or local OAuth token refresh (with JWT sub check),
 * drive info lookup, path-to-ID resolution, paginated listing, download URLs
 * (including LIVP stream format), mkdir/move/rename/copy/duplicate cleanup,
 * trash/delete remove, create/rapid-create + multipart upload + complete,
 * quota details.
 *
 * Notes:
 *  - Rotated tokens are kept in memory only (no storage row persistence in the
 *    PHP driver interface).
 *  - Callback concurrency limiter / callback RangeReader is simplified: link()
 *    returns a direct redirect URL instead of the rate-limited proxy stream.
 */
final class AliyundriveOpenDriver extends AbstractDriver
{
    private string $apiBase = 'https://openapi.alipan.com';
    private string $driveId = '';
    private string $driveType = 'default';
    private string $rootId = 'root';
    private string $refreshToken = '';
    private string $accessToken = '';
    private string $orderBy = '';
    private string $orderDirection = '';
    private bool $useOnlineApi = true;
    private string $apiAddress = 'https://api.oplist.org/alicloud/renewapi';
    private string $alipanType = 'default';
    private string $clientId = '';
    private string $clientSecret = '';
    private string $removeWay = 'trash';
    private bool $rapidUpload = false;
    private bool $internalUpload = false;
    private string $livpDownloadFormat = 'jpeg';
    private int $callbackConcurrency = 1;
    /** @var array<string,array<string,mixed>> */
    private array $pathCache = [];

    public static function info(): array
    {
        return self::metaInfo('AliyundriveOpen');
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
        $this->requireCurl();
        $this->driveType = trim($this->addStr('drive_type', 'default'));
        if ($this->driveType === '') {
            $this->driveType = 'default';
        }
        $root = trim($this->addStr('root_folder_id', 'root'));
        $this->rootId = ($root === '' || $root === '0') ? 'root' : $root;
        $this->refreshToken = trim($this->addStr('refresh_token'));
        if ($this->refreshToken === '') {
            throw new \RuntimeException('refresh_token is required');
        }
        $this->accessToken = trim($this->addStr('access_token'));
        $this->orderBy = trim($this->addStr('order_by'));
        $this->orderDirection = trim($this->addStr('order_direction'));
        $this->useOnlineApi = self::toBool($this->addition['use_online_api'] ?? null, true);
        $addr = trim($this->addStr('api_url_address', 'https://api.oplist.org/alicloud/renewapi'));
        $this->apiAddress = $addr !== '' ? $addr : 'https://api.oplist.org/alicloud/renewapi';
        $type = trim($this->addStr('alipan_type', 'default'));
        $this->alipanType = $type === 'alipanTV' ? 'alipanTV' : 'default';
        $this->clientId = trim($this->addStr('client_id'));
        $this->clientSecret = trim($this->addStr('client_secret'));
        $way = trim($this->addStr('remove_way', 'trash'));
        $this->removeWay = $way === 'delete' ? 'delete' : 'trash';
        $this->rapidUpload = self::toBool($this->addition['rapid_upload'] ?? null, false);
        $this->internalUpload = self::toBool($this->addition['internal_upload'] ?? null, false);
        $fmt = trim($this->addStr('livp_download_format', 'jpeg'));
        $this->livpDownloadFormat = $fmt === 'mov' ? 'mov' : 'jpeg';
        $this->callbackConcurrency = max(1, $this->addInt('callback_concurrency', 1));

        $res = $this->request('POST', '/adrive/v1.0/user/getDriveInfo', null);
        $this->driveId = (string) ($res[$this->driveType . '_drive_id'] ?? '');
    }

    /** @return array<string,mixed> */
    private function headers(): array
    {
        return ['Authorization: Bearer ' . $this->accessToken];
    }

    /**
     * Execute an API request, refreshing the token on auth errors and returning
     * API-level error codes instead of throwing.
     *
     * @param array<string,mixed>|string|null $body
     * @return array{json:array<string,mixed>,errorCode:string,errorMessage:string}
     */
    private function apiRequest(string $method, string $uri, mixed $body = null, bool $retry = false): array
    {
        $raw = null;
        if ($body !== null) {
            $raw = is_string($body) ? $body : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $headers = $this->headers();
        if ($method === 'POST') {
            $headers[] = 'Content-Type: application/json';
        }
        $res = Http::request($method, $this->apiBase . $uri, $raw, $headers, ['timeout' => 300]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $code = (string) ($json['code'] ?? '');
        if ($code !== '') {
            if (!$retry && (in_array($code, ['AccessTokenInvalid', 'AccessTokenExpired', 'I400JD'], true) || $this->accessToken === '')) {
                $this->refreshToken();
                return $this->apiRequest($method, $uri, $body, true);
            }
            return ['json' => $json, 'errorCode' => $code, 'errorMessage' => (string) ($json['message'] ?? '')];
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            if ($res['status'] >= 400) {
                throw new \RuntimeException('request failed, status: ' . $res['status'] . ', body: ' . mb_substr($res['body'], 0, 500));
            }
        }
        return ['json' => $json, 'errorCode' => '', 'errorMessage' => ''];
    }

    /**
     * @param array<string,mixed>|string|null $body
     * @return array<string,mixed>
     */
    private function request(string $method, string $uri, mixed $body = null): array
    {
        $r = $this->apiRequest($method, $uri, $body);
        if ($r['errorCode'] !== '') {
            throw new \RuntimeException($r['errorCode'] . ':' . $r['errorMessage']);
        }
        return $r['json'];
    }

    private function refreshToken(): void
    {
        $lastErr = null;
        $refresh = '';
        $access = '';
        for ($i = 0; $i < 4; $i++) {
            try {
                [$refresh, $access] = $this->doRefreshToken();
                $lastErr = null;
                break;
            } catch (\Throwable $e) {
                $lastErr = $e;
            }
        }
        if ($lastErr !== null) {
            throw $lastErr;
        }
        $this->refreshToken = $refresh;
        $this->accessToken = $access;
        $this->persistAddition(['refresh_token' => $refresh, 'access_token' => $access]);
    }

    /** @return array{0:string,1:string} */
    private function doRefreshToken(): array
    {
        if ($this->useOnlineApi && $this->apiAddress !== '') {
            $driverTxt = $this->alipanType === 'alipanTV' ? 'alicloud_tv' : 'alicloud_qr';
            $query = http_build_query([
                'refresh_ui' => $this->refreshToken,
                'server_use' => 'true',
                'driver_txt' => $driverTxt,
            ], '', '&', PHP_QUERY_RFC3986);
            $url = $this->apiAddress . (str_contains($this->apiAddress, '?') ? '&' : '?') . $query;
            $res = Http::request('GET', $url, null, ['Accept: application/json'], ['timeout' => 60]);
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
            return [$refresh, $access];
        }
        if ($this->clientId === '' || $this->clientSecret === '') {
            throw new \RuntimeException('empty ClientID or ClientSecret');
        }
        $url = $this->apiBase . '/oauth/access_token';
        $body = (string) json_encode([
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'grant_type' => 'refresh_token',
            'refresh_token' => $this->refreshToken,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $res = Http::request('POST', $url, $body, ['Content-Type: application/json'], ['timeout' => 60]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $code = (string) ($json['code'] ?? '');
        if ($code !== '') {
            throw new \RuntimeException('failed to refresh token: ' . (string) ($json['message'] ?? ''));
        }
        $refresh = trim((string) ($json['refresh_token'] ?? ''));
        $access = trim((string) ($json['access_token'] ?? ''));
        if ($refresh === '') {
            throw new \RuntimeException('failed to refresh token: refresh token is empty, resp: ' . $res['body']);
        }
        $curSub = $this->getSub($this->refreshToken);
        $newSub = $this->getSub($refresh);
        if ($curSub !== $newSub) {
            throw new \RuntimeException('failed to refresh token: sub not match');
        }
        return [$refresh, $access];
    }

    private function getSub(string $token): string
    {
        $segments = explode('.', $token);
        if (count($segments) !== 3) {
            throw new \RuntimeException('not a jwt token because of invalid segments');
        }
        $b64 = strtr($segments[1], '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $bs = base64_decode($b64, true);
        if ($bs === false) {
            throw new \RuntimeException('failed to decode jwt token');
        }
        $json = json_decode($bs, true);
        return is_array($json) ? (string) ($json['sub'] ?? '') : '';
    }

    private static function normalize(string $path): string
    {
        return Path::fixAndClean('/' . ltrim($path, '/'));
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath = ''): Obj
    {
        $obj = new Obj();
        $obj->id = (string) ($f['file_id'] ?? '');
        $name = (string) ($f['name'] ?? '');
        if ($name === '') {
            $name = (string) ($f['file_name'] ?? '');
        }
        $obj->name = $name;
        $obj->size = (int) ($f['size'] ?? 0);
        $obj->isDir = (string) ($f['type'] ?? '') === 'folder';
        $obj->modified = Util::parseTime($f['updated_at'] ?? null);
        $obj->created = Util::parseTime($f['created_at'] ?? null);
        $hash = (string) ($f['content_hash'] ?? '');
        if ($hash !== '') {
            $obj->hashInfo['sha1'] = $hash;
        }
        $obj->thumb = (string) ($f['thumbnail'] ?? '');
        $obj->path = $internalPath;
        $obj->provider = 'AliyundriveOpen';
        return $obj;
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $fileId): array
    {
        $marker = 'first';
        $out = [];
        for ($guard = 0; $guard < 1000 && $marker !== ''; $guard++) {
            if ($marker === 'first') {
                $marker = '';
            }
            $data = [
                'drive_id' => $this->driveId,
                'limit' => 200,
                'marker' => $marker,
                'order_by' => $this->orderBy,
                'order_direction' => $this->orderDirection,
                'parent_file_id' => $fileId,
            ];
            $resp = $this->request('POST', '/adrive/v1.0/openFile/list', $data);
            $items = is_array($resp['items'] ?? null) ? $resp['items'] : [];
            foreach ($items as $item) {
                if (is_array($item)) {
                    $out[] = $item;
                }
            }
            $marker = (string) ($resp['next_marker'] ?? '');
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function resolveInfo(string $path): array
    {
        $path = self::normalize($path);
        if ($path === '/') {
            return ['file_id' => $this->rootId, 'name' => 'root', 'type' => 'folder', 'size' => 0];
        }
        if (isset($this->pathCache[$path])) {
            return $this->pathCache[$path];
        }
        $parentId = $this->rootId;
        $cur = '';
        $info = null;
        foreach (explode('/', trim($path, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $cur .= '/' . $seg;
            if (isset($this->pathCache[$cur])) {
                $info = $this->pathCache[$cur];
                $parentId = (string) ($info['file_id'] ?? '');
                continue;
            }
            $found = null;
            foreach ($this->getFiles($parentId) as $f) {
                if ((string) ($f['name'] ?? ($f['file_name'] ?? '')) === $seg) {
                    $found = $f;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $this->pathCache[$cur] = $found;
            $info = $found;
            $parentId = (string) ($found['file_id'] ?? '');
        }
        if ($info === null) {
            throw new \RuntimeException('object not found');
        }
        return $info;
    }

    private function resolveId(string $path): string
    {
        return (string) ($this->resolveInfo($path)['file_id'] ?? '');
    }

    public function list(string $dir): array
    {
        $dir = self::normalize($dir);
        $parentId = $dir === '/' ? $this->rootId : $this->resolveId($dir);
        $out = [];
        foreach ($this->getFiles($parentId) as $f) {
            $name = (string) ($f['name'] ?? ($f['file_name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $child = Path::join($dir, $name);
            $this->pathCache[$child] = $f;
            $out[] = $this->fileToObj($f, $child);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = self::normalize($path);
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootId;
            $obj->provider = 'AliyundriveOpen';
            return $obj;
        }
        $info = $this->resolveInfo($path);
        return $this->fileToObj($info, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id !== '' ? $file->id : $this->resolveId($path);
        $res = $this->request('POST', '/adrive/v1.0/openFile/getDownloadUrl', [
            'drive_id' => $this->driveId,
            'file_id' => $id,
            'expire_sec' => 14400,
        ]);
        $url = (string) ($res['url'] ?? '');
        if ($url === '') {
            if (strtolower(Path::ext($file->name)) !== 'livp') {
                throw new \RuntimeException('get download url failed: ' . (string) json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            $streams = is_array($res['streamsUrl'] ?? null) ? $res['streamsUrl'] : [];
            $url = (string) ($streams[$this->livpDownloadFormat] ?? '');
        }
        if ($url === '') {
            throw new \RuntimeException('get download url failed');
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveId($parentDir);
        $this->request('POST', '/adrive/v1.0/openFile/create', [
            'drive_id' => $this->driveId,
            'parent_file_id' => $parentId,
            'name' => $name,
            'type' => 'folder',
            'check_name_mode' => 'refuse',
        ]);
        $this->pathCache = [];
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = self::normalize($srcPath);
        $srcId = $this->resolveId($srcPath);
        $dstId = $this->resolveId($dstDir);
        $this->request('POST', '/adrive/v1.0/openFile/move', [
            'drive_id' => $this->driveId,
            'file_id' => $srcId,
            'to_parent_file_id' => $dstId,
            'check_name_mode' => 'ignore',
        ]);
        $this->pathCache = [];
        $base = Path::base($srcPath);
        $destPath = Path::join($dstDir, $base);
        if ($newName !== '' && $newName !== $base) {
            $this->rename($destPath, $newName);
            $destPath = Path::join($dstDir, $newName);
            $base = $newName;
        }
        try {
            $this->removeDuplicateFiles($dstDir, $base, $srcId);
        } catch (\Throwable) {
        }
        unset($destPath);
    }

    public function rename(string $path, string $newName): void
    {
        $path = self::normalize($path);
        $info = $this->resolveInfo($path);
        $id = (string) ($info['file_id'] ?? '');
        $newFile = $this->request('POST', '/adrive/v1.0/openFile/update', [
            'drive_id' => $this->driveId,
            'file_id' => $id,
            'name' => $newName,
        ]);
        $this->pathCache = [];
        $parentPath = Path::dir($path);
        $newId = (string) ($newFile['file_id'] ?? $id);
        try {
            $this->removeDuplicateFiles($parentPath, $newName, $newId);
        } catch (\Throwable) {
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = self::normalize($srcPath);
        $info = $this->resolveInfo($srcPath);
        $srcId = (string) ($info['file_id'] ?? '');
        $srcName = (string) ($info['name'] ?? Path::base($srcPath));
        $dstId = $this->resolveId($dstDir);
        $resp = $this->request('POST', '/adrive/v1.0/openFile/copy', [
            'drive_id' => $this->driveId,
            'file_id' => $srcId,
            'to_parent_file_id' => $dstId,
            'auto_rename' => false,
        ]);
        $newId = (string) ($resp['file_id'] ?? '');
        $this->pathCache = [];
        $finalName = $srcName;
        if ($newName !== '' && $newName !== $srcName) {
            $this->rename(Path::join($dstDir, $srcName), $newName);
            $finalName = $newName;
            try {
                $newId = $this->resolveId(Path::join($dstDir, $newName));
            } catch (\Throwable) {
            }
        }
        try {
            $this->removeDuplicateFiles($dstDir, $finalName, $newId);
        } catch (\Throwable) {
        }
    }

    private function removeById(string $id): void
    {
        $uri = $this->removeWay === 'delete' ? '/adrive/v1.0/openFile/delete' : '/adrive/v1.0/openFile/recyclebin/trash';
        $this->request('POST', $uri, [
            'drive_id' => $this->driveId,
            'file_id' => $id,
        ]);
    }

    private function removeDuplicateFiles(string $parentPath, string $fileName, string $skipId): void
    {
        if ($parentPath === '') {
            $parentPath = '/';
        }
        foreach ($this->list($parentPath) as $child) {
            if ($child->name === $fileName && $child->id !== $skipId) {
                $this->removeById($child->id);
            }
        }
        $this->pathCache = [];
    }

    public function remove(string $path, bool $isDir): void
    {
        $id = $this->resolveId($path);
        $this->removeById($id);
        $this->pathCache = [];
    }

    private static function calPartSize(int $fileSize): int
    {
        $gb = 1024 * 1024 * 1024;
        $tb = 1024 * $gb;
        $partSize = 20 * 1024 * 1024;
        if ($fileSize > $partSize) {
            if ($fileSize > $tb) {
                $partSize = 5 * $gb;
            } elseif ($fileSize > 768 * $gb) {
                $partSize = 109951163;
            } elseif ($fileSize > 512 * $gb) {
                $partSize = 82463373;
            } elseif ($fileSize > 384 * $gb) {
                $partSize = 54975582;
            } elseif ($fileSize > 256 * $gb) {
                $partSize = 41231687;
            } elseif ($fileSize > 128 * $gb) {
                $partSize = 27487791;
            }
        }
        return $partSize;
    }

    /** @return array<int,array<string,int>> */
    private static function makePartInfos(int $count): array
    {
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = ['part_number' => 1 + $i];
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function getUploadUrl(int $count, string $fileId, string $uploadId): array
    {
        $resp = $this->request('POST', '/adrive/v1.0/openFile/getUploadUrl', [
            'drive_id' => $this->driveId,
            'file_id' => $fileId,
            'part_info_list' => self::makePartInfos($count),
            'upload_id' => $uploadId,
        ]);
        return is_array($resp['part_info_list'] ?? null) ? $resp['part_info_list'] : [];
    }

    /**
     * Aliyun proof code: md5(access_token) first 16 hex chars modulo file size,
     * then 8 bytes at that offset base64-encoded.
     */
    private function calProofCode(string $sourceFile, int $size): string
    {
        if ($size === 0) {
            return '';
        }
        $hex = substr(md5($this->accessToken), 0, 16);
        $index = 0;
        for ($i = 0; $i < strlen($hex); $i++) {
            $index = ($index * 16 + hexdec($hex[$i])) % $size;
        }
        $end = min($index + 8, $size);
        $len = $end - $index;
        if ($len <= 0) {
            return '';
        }
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            fseek($fh, $index);
            $buf = fread($fh, $len);
        } finally {
            fclose($fh);
        }
        if ($buf === false) {
            throw new \RuntimeException('failed to read proof data');
        }
        return base64_encode($buf);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $parentId = $this->resolveId($dstDir);
        $size = (int) @filesize($sourceFile);
        $partSize = self::calPartSize($size);
        $count = $partSize > 0 ? (int) ceil($size / $partSize) : 0;
        $ts = $mtime > 0 ? $mtime : time();
        $dateStr = gmdate('Y-m-d\TH:i:s.000\Z', $ts);
        $fullHash = (string) sha1_file($sourceFile);
        $checkpoint = UploadCheckpoint::forUpload(
            'aliyundrive_open',
            $this->storage,
            Path::join($dstDir, $name),
            $size,
            $fullHash
        );
        $saved = $checkpoint->load();
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $resumed = false;
            $state = null;
            $fileId = '';
            $uploadId = '';
            $partInfos = [];
            $rapidUploaded = false;
            if ($attempt === 1 && is_array($saved)) {
                $savedFileId = (string) ($saved['file_id'] ?? '');
                $savedUploadId = (string) ($saved['upload_id'] ?? '');
                $savedSize = (int) ($saved['file_size'] ?? -1);
                $savedPartSize = (int) ($saved['part_size'] ?? 0);
                if ($savedFileId !== '' && $savedUploadId !== ''
                    && $savedSize === $size && $savedPartSize === $partSize) {
                    $resumed = true;
                    $fileId = $savedFileId;
                    $uploadId = $savedUploadId;
                    $state = $saved;
                } else {
                    $checkpoint->delete();
                }
            }
            try {
                if ($resumed) {
                    // Refresh signed part URLs for the saved upload session.
                    if ($count > 0) {
                        $partInfos = $this->getUploadUrl(max(1, $count), $fileId, $uploadId);
                    }
                } else {
                    $createData = [
                        'drive_id' => $this->driveId,
                        'parent_file_id' => $parentId,
                        'name' => $name,
                        'type' => 'file',
                        'check_name_mode' => 'ignore',
                        'local_modified_at' => $dateStr,
                        'local_created_at' => $dateStr,
                        'part_info_list' => self::makePartInfos($count),
                    ];
                    $rapid = $size > 100 * 1024 && $this->rapidUpload;
                    if ($rapid) {
                        $fh = @fopen($sourceFile, 'rb');
                        if ($fh === false) {
                            throw new \RuntimeException('failed to open upload file');
                        }
                        $head = fread($fh, min(1024, max(1, $size)));
                        fclose($fh);
                        $createData['size'] = $size;
                        $createData['pre_hash'] = sha1($head === false ? '' : $head);
                    }
                    $r = $this->apiRequest('POST', '/adrive/v1.0/openFile/create', $createData);
                    if ($r['errorCode'] !== '') {
                        if ($r['errorCode'] !== 'PreHashMatched' || !$rapid) {
                            throw new \RuntimeException($r['errorCode'] . ':' . $r['errorMessage']);
                        }
                        unset($createData['pre_hash']);
                        $createData['proof_version'] = 'v1';
                        $createData['content_hash_name'] = 'sha1';
                        $createData['content_hash'] = $fullHash;
                        $createData['proof_code'] = $this->calProofCode($sourceFile, $size);
                        $r2 = $this->apiRequest('POST', '/adrive/v1.0/openFile/create', $createData);
                        if ($r2['errorCode'] !== '') {
                            throw new \RuntimeException($r2['errorCode'] . ':' . $r2['errorMessage']);
                        }
                        $createResp = $r2['json'];
                    } else {
                        $createResp = $r['json'];
                    }
                    $fileId = (string) ($createResp['file_id'] ?? '');
                    $uploadId = (string) ($createResp['upload_id'] ?? '');
                    $rapidUploaded = !empty($createResp['rapid_upload']);
                    $partInfos = !$rapidUploaded && is_array($createResp['part_info_list'] ?? null)
                        ? $createResp['part_info_list']
                        : [];
                    $state = [
                        'file_id' => $fileId,
                        'upload_id' => $uploadId,
                        'part_size' => $partSize,
                        'file_size' => $size,
                        'done_parts' => [],
                    ];
                    if ($fileId !== '' && $uploadId !== '') {
                        $checkpoint->save($state);
                    }
                }
                if ($rapidUploaded) {
                    $checkpoint->delete();
                    $this->pathCache = [];
                    return;
                }
                $partCount = count($partInfos);
                $preTime = time();
                for ($i = 0; $i < $partCount; $i++) {
                    $partNumber = (int) ($partInfos[$i]['part_number'] ?? ($i + 1));
                    if (UploadCheckpoint::isPartDone($state, $partNumber)) {
                        continue;
                    }
                    if (time() - $preTime > 50 * 60) {
                        $partInfos = $this->getUploadUrl(max(1, $count), $fileId, $uploadId);
                        $partCount = count($partInfos);
                        $preTime = time();
                    }
                    $offset = ($partNumber - 1) * $partSize;
                    $length = min($partSize, $size - $offset);
                    if ($length <= 0) {
                        break;
                    }
                    $uploadUrl = (string) ($partInfos[$i]['upload_url'] ?? '');
                    if ($uploadUrl === '') {
                        throw new \RuntimeException('empty upload url');
                    }
                    if ($this->internalUpload) {
                        $uploadUrl = str_replace(
                            'https://cn-beijing-data.aliyundrive.net/',
                            'http://ccp-bj29-bj-1592982087.oss-cn-beijing-internal.aliyuncs.com/',
                            $uploadUrl
                        );
                    }
                    $fh = @fopen($sourceFile, 'rb');
                    if ($fh === false) {
                        throw new \RuntimeException('failed to open upload file');
                    }
                    fseek($fh, $offset);
                    $chunk = fread($fh, $length);
                    fclose($fh);
                    if ($chunk === false || strlen($chunk) !== $length) {
                        throw new \RuntimeException('failed to read upload chunk');
                    }
                    $lastErr = null;
                    $ok = false;
                    for ($attempt2 = 0; $attempt2 < 3; $attempt2++) {
                        try {
                            $res = Http::request('PUT', $uploadUrl, $chunk, ['Content-Length: ' . $length], ['timeout' => 0, 'connect_timeout' => 30, 'follow' => false]);
                            if ($res['status'] === 200 || $res['status'] === 409) {
                                $ok = true;
                                break;
                            }
                            $lastErr = new \RuntimeException('upload status: ' . $res['status']);
                        } catch (\Throwable $e) {
                            $lastErr = $e;
                        }
                        if ($attempt2 < 2) {
                            usleep(1000000);
                        }
                    }
                    if (!$ok) {
                        throw $lastErr ?? new \RuntimeException('upload part failed');
                    }
                    $state = UploadCheckpoint::markPartDone($state, $partNumber);
                    $checkpoint->save($state);
                }
                $this->completeUpload($fileId, $uploadId);
                $checkpoint->delete();
                $this->pathCache = [];
                return;
            } catch (\Throwable $e) {
                if ($resumed && $attempt < 2) {
                    $checkpoint->delete();
                    continue;
                }
                throw $e;
            }
        }
        throw new \RuntimeException('upload failed');
    }

    private function completeUpload(string $fileId, string $uploadId): void
    {
        $this->request('POST', '/adrive/v1.0/openFile/complete', [
            'drive_id' => $this->driveId,
            'file_id' => $fileId,
            'upload_id' => $uploadId,
        ]);
    }

    public function rapidHashAlgos(): array
    {
        return ['sha1'];
    }

    public function rapidHashNeedsPieces(): bool
    {
        return false;
    }

    /** Port of drivers/aliyundrive_open/seed_rapid.go. */
    public function rapidUploadByHashes(string $dstDir, array $req, bool $overwrite = false): ?Obj
    {
        $name = (string) ($req['name'] ?? '');
        $size = (int) ($req['size'] ?? 0);
        $sha1 = strtolower(trim((string) ($req['whole']['sha1'] ?? '')));
        if (strlen($sha1) < 40) {
            throw new \RuntimeException('unavailable hash: sha1');
        }
        $sourceFile = isset($req['source_file']) && is_string($req['source_file']) ? $req['source_file'] : '';
        if ($sourceFile === '' || !is_file($sourceFile)) {
            throw new \RuntimeException('unavailable hash: content is required for Aliyun proof code');
        }
        if ($name === '') {
            throw new \RuntimeException('invalid name');
        }
        $parentId = $this->resolveId(Path::fixAndClean($dstDir));
        $proofCode = $this->calProofCode($sourceFile, $size);
        $r = $this->apiRequest('POST', '/adrive/v1.0/openFile/create', [
            'drive_id' => $this->driveId,
            'parent_file_id' => $parentId,
            'name' => $name,
            'type' => 'file',
            'check_name_mode' => 'auto_rename',
            'size' => $size,
            'content_hash' => $sha1,
            'content_hash_name' => 'sha1',
            'proof_version' => 'v1',
            'proof_code' => $proofCode,
        ]);
        if ($r['errorCode'] !== '') {
            throw new \RuntimeException($r['errorCode'] . ':' . $r['errorMessage']);
        }
        $resp = $r['json'];
        if (empty($resp['rapid_upload'])) {
            throw new \RuntimeException('hash mismatch: rapid upload was not confirmed');
        }
        $fileId = (string) ($resp['file_id'] ?? '');
        $uploadId = (string) ($resp['upload_id'] ?? '');
        if ($fileId !== '') {
            try {
                $this->completeUpload($fileId, $uploadId);
            } catch (\Throwable) {
                // Rapid uploads may already be complete; do not fail on duplicate complete.
            }
        }
        $this->pathCache = [];
        $obj = Obj::file($name, $size, time());
        $obj->id = $fileId;
        $obj->provider = 'AliyundriveOpen';
        return $obj;
    }

    public function details(): ?array
    {
        try {
            $res = $this->request('POST', '/adrive/v1.0/user/getSpaceInfo', null);
        } catch (\Throwable) {
            return null;
        }
        $info = is_array($res['personal_space_info'] ?? null) ? $res['personal_space_info'] : [];
        $total = (int) ($info['total_size'] ?? 0);
        $used = (int) ($info['used_size'] ?? 0);
        return ['total_space' => $total, 'used_space' => $used, 'free_space' => max(0, $total - $used)];
    }
}
