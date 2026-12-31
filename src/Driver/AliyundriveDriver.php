<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;
use OpenList\Support\Util;

/**
 * Port of the deprecated legacy drivers/aliyundrive (api.alipan.com v2/v3).
 *
 * Features: refresh token, device session creation with secp256k1 signatures
 * (pure PHP bcmath implementation), path-to-ID resolution, paginated listing,
 * download URL with Referer header, folder create, batch move/copy, rename,
 * trash, create/rapid-create + 10MB multipart upload + complete, quota.
 *
 * Notes:
 *  - Token rotation is kept in memory only.
 *  - The device state/signature is shared per user_id within the PHP process
 *    (equivalent to upstream's global state map); signatures are valid until
 *    the process exits and refreshed on AccessTokenInvalid /
 *    DeviceSessionSignatureInvalid responses.
 */
final class AliyundriveDriver extends AbstractDriver
{
    private const API = 'https://api.alipan.com';
    private const SECP_APP_ID = '5dde4e1bdf9e4966b387ba58f4b3fdc3';

    /** @var array<string,array{deviceID:string,signature:string,retry:int,privateKey:string}> */
    private static array $states = [];

    private string $rootId = 'root';
    private string $refreshToken = '';
    private string $accessToken = '';
    private string $orderBy = '';
    private string $orderDirection = '';
    private bool $rapidUpload = false;
    private bool $internalUpload = false;
    private string $driveId = '';
    private string $userId = '';
    /** @var array<string,array<string,mixed>> */
    private array $pathCache = [];

    public static function info(): array
    {
        return self::metaInfo('Aliyundrive');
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
        $root = trim($this->addStr('root_folder_id', 'root'));
        $this->rootId = ($root === '' || $root === '0') ? 'root' : $root;
        $this->refreshToken = trim($this->addStr('refresh_token'));
        if ($this->refreshToken === '') {
            throw new \RuntimeException('refresh_token is required');
        }
        $this->orderBy = trim($this->addStr('order_by'));
        $this->orderDirection = trim($this->addStr('order_direction'));
        $this->rapidUpload = self::toBool($this->addition['rapid_upload'] ?? null, false);
        $this->internalUpload = self::toBool($this->addition['internal_upload'] ?? null, false);

        $this->refreshToken();
        $res = $this->request(self::API . '/v2/user/get', 'POST', null);
        $this->driveId = (string) ($res['default_drive_id'] ?? '');
        $this->userId = (string) ($res['user_id'] ?? '');
        if (!isset(self::$states[$this->userId])) {
            $deviceID = hash('sha256', $this->userId);
            self::$states[$this->userId] = [
                'deviceID' => $deviceID,
                'signature' => '',
                'retry' => 0,
                'privateKey' => $deviceID,
            ];
            $this->sign();
        }
    }

    /** @return array{deviceID:string,signature:string,retry:int,privateKey:string} */
    private function state(): array
    {
        if (!isset(self::$states[$this->userId])) {
            throw new \RuntimeException("can't load user state, user_id: " . $this->userId);
        }
        return self::$states[$this->userId];
    }

    private function sign(): void
    {
        $state = $this->state();
        $singdata = sprintf('%s:%s:%s:%d', self::SECP_APP_ID, $state['deviceID'], $this->userId, 0);
        $hash = hash('sha256', $singdata, true);
        $sig = AliyundriveSecp256k1::sign($hash, $state['privateKey']);
        self::$states[$this->userId]['signature'] = bin2hex($sig);
    }

    private function createSession(int $depth = 0): void
    {
        $state = self::state();
        $this->sign();
        $state = $this->state();
        $state['retry']++;
        if ($state['retry'] > 3) {
            self::$states[$this->userId]['retry'] = 0;
            throw new \RuntimeException('createSession failed after three retries');
        }
        self::$states[$this->userId]['retry'] = $state['retry'];
        $pubKey = AliyundriveSecp256k1::publicKeyHex($state['privateKey']);
        $body = [
            'deviceName' => 'samsung',
            'modelName' => 'SM-G9810',
            'nonce' => 0,
            'pubKey' => $pubKey,
            'refreshToken' => $this->refreshToken,
        ];
        $r = $this->apiRequest(self::API . '/users/v1/users/device/create_session', 'POST', $body, $depth + 1);
        if ($r['errorCode'] === '') {
            self::$states[$this->userId]['retry'] = 0;
            return;
        }
        throw new \RuntimeException($r['errorMessage'] !== '' ? $r['errorMessage'] : $r['errorCode']);
    }

    private function refreshToken(): void
    {
        $url = 'https://auth.alipan.com/v2/account/token';
        $raw = (string) json_encode(['refresh_token' => $this->refreshToken, 'grant_type' => 'refresh_token'], JSON_UNESCAPED_SLASHES);
        $res = Http::request('POST', $url, $raw, ['Content-Type: application/json'], ['timeout' => 60]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $code = (string) ($json['code'] ?? '');
        if ($code !== '') {
            throw new \RuntimeException('failed to refresh token: ' . (string) ($json['message'] ?? ''));
        }
        $refresh = trim((string) ($json['refresh_token'] ?? ''));
        $access = trim((string) ($json['access_token'] ?? ''));
        if ($refresh === '') {
            throw new \RuntimeException('failed to refresh token: refresh token is empty');
        }
        $this->refreshToken = $refresh;
        $this->accessToken = $access;
        $this->persistAddition(['refresh_token' => $refresh, 'access_token' => $access]);
    }

    private static function uuidv4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array{json:array<string,mixed>,errorCode:string,errorMessage:string}
     */
    private function apiRequest(string $url, string $method, ?array $body = null, int $depth = 0): array
    {
        if ($depth > 6) {
            throw new \RuntimeException('aliyundrive request retry limit exceeded');
        }
        $state = self::$states[$this->userId] ?? ['deviceID' => '', 'signature' => '', 'retry' => 0, 'privateKey' => ''];
        if (!isset(self::$states[$this->userId]) && $url !== self::API . '/v2/user/get') {
            throw new \RuntimeException("can't load user state, user_id: " . $this->userId);
        }
        $headers = [
            'Authorization: Bearer' . "\t" . $this->accessToken,
            'content-type: application/json',
            'origin: https://www.alipan.com',
            'Referer: https://alipan.com/',
            'X-Signature: ' . $state['signature'],
            'x-request-id: ' . self::uuidv4(),
            'X-Canary: client=Android,app=adrive,version=v4.1.0',
            'X-Device-Id: ' . $state['deviceID'],
        ];
        $raw = $body === null ? '{}' : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $res = Http::request($method, $url, $raw, $headers, ['timeout' => 300]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $code = (string) ($json['code'] ?? '');
        if ($code !== '') {
            if ($code === 'AccessTokenInvalid') {
                $this->refreshToken();
                return $this->apiRequest($url, $method, $body, $depth + 1);
            }
            if ($code === 'DeviceSessionSignatureInvalid') {
                $this->createSession($depth);
                return $this->apiRequest($url, $method, $body, $depth + 1);
            }
            return ['json' => $json, 'errorCode' => $code, 'errorMessage' => (string) ($json['message'] ?? $code)];
        }
        if ($res['status'] >= 400) {
            throw new \RuntimeException('bad status code ' . $res['status']);
        }
        return ['json' => $json, 'errorCode' => '', 'errorMessage' => ''];
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function request(string $url, string $method, ?array $body = null): array
    {
        $r = $this->apiRequest($url, $method, $body);
        if ($r['errorCode'] !== '') {
            throw new \RuntimeException($r['errorMessage'] !== '' ? $r['errorMessage'] : $r['errorCode']);
        }
        return $r['json'];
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
        $obj->name = (string) ($f['name'] ?? '');
        $obj->size = (int) ($f['size'] ?? 0);
        $obj->isDir = (string) ($f['type'] ?? '') === 'folder';
        $obj->modified = Util::parseTime($f['updated_at'] ?? null);
        $obj->thumb = (string) ($f['thumbnail'] ?? '');
        $obj->path = $internalPath;
        $obj->provider = 'Aliyundrive';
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
                'fields' => '*',
                'image_thumbnail_process' => 'image/resize,w_400/format,jpeg',
                'image_url_process' => 'image/resize,w_1920/format,jpeg',
                'limit' => 200,
                'marker' => $marker,
                'order_by' => $this->orderBy,
                'order_direction' => $this->orderDirection,
                'parent_file_id' => $fileId,
                'video_thumbnail_process' => 'video/snapshot,t_0,f_jpg,ar_auto,w_300',
                'url_expire_sec' => 14400,
            ];
            $resp = $this->request(self::API . '/v2/file/list', 'POST', $data);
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
                if ((string) ($f['name'] ?? '') === $seg) {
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
            $name = (string) ($f['name'] ?? '');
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
            $obj->provider = 'Aliyundrive';
            return $obj;
        }
        $info = $this->resolveInfo($path);
        return $this->fileToObj($info, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id !== '' ? $file->id : $this->resolveId($path);
        $res = $this->request(self::API . '/v2/file/get_download_url', 'POST', [
            'drive_id' => $this->driveId,
            'file_id' => $id,
            'expire_sec' => 14400,
        ]);
        $url = (string) ($res['url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => ['Referer' => 'https://www.alipan.com/'],
            'contentLength' => $file->size,
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveId($parentDir);
        $this->request(self::API . '/adrive/v2/file/createWithFolders', 'POST', [
            'check_name_mode' => 'refuse',
            'drive_id' => $this->driveId,
            'name' => $name,
            'parent_file_id' => $parentId,
            'type' => 'folder',
        ]);
        $this->pathCache = [];
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = self::normalize($srcPath);
        $srcId = $this->resolveId($srcPath);
        $dstId = $this->resolveId($dstDir);
        $this->batch($srcId, $dstId, '/file/move');
        $this->pathCache = [];
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $path = self::normalize($path);
        $id = $this->resolveId($path);
        $this->request(self::API . '/v3/file/update', 'POST', [
            'check_name_mode' => 'refuse',
            'drive_id' => $this->driveId,
            'file_id' => $id,
            'name' => $newName,
        ]);
        $this->pathCache = [];
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = self::normalize($srcPath);
        $srcId = $this->resolveId($srcPath);
        $dstId = $this->resolveId($dstDir);
        $this->batch($srcId, $dstId, '/file/copy');
        $this->pathCache = [];
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $id = $this->resolveId($path);
        $this->request(self::API . '/v2/recyclebin/trash', 'POST', [
            'drive_id' => $this->driveId,
            'file_id' => $id,
        ]);
        $this->pathCache = [];
    }

    private function batch(string $srcId, string $dstId, string $url): void
    {
        $res = $this->request(self::API . '/v3/batch', 'POST', [
            'requests' => [
                [
                    'headers' => ['Content-Type' => 'application/json'],
                    'method' => 'POST',
                    'id' => $srcId,
                    'body' => [
                        'drive_id' => $this->driveId,
                        'file_id' => $srcId,
                        'to_drive_id' => $this->driveId,
                        'to_parent_file_id' => $dstId,
                    ],
                    'url' => $url,
                ],
            ],
            'resource' => 'file',
        ]);
        $responses = is_array($res['responses'] ?? null) ? $res['responses'] : [];
        $status = (int) ($responses[0]['status'] ?? 0);
        if ($status >= 100 && $status < 400) {
            return;
        }
        throw new \RuntimeException((string) json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function calProofCode(string $sourceFile, int $size): string
    {
        if ($size <= 0) {
            return '';
        }
        $hex = substr(md5($this->accessToken), 0, 16);
        $index = 0;
        for ($i = 0; $i < strlen($hex); $i++) {
            $index = ($index * 16 + hexdec($hex[$i])) % $size;
        }
        $len = min(8, $size - $index);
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
        return base64_encode($buf === false ? '' : $buf);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $parentId = $this->resolveId($dstDir);
        $size = (int) @filesize($sourceFile);
        $default = 10485760;
        $count = (int) ceil($size / $default);
        $fullHash = (string) sha1_file($sourceFile);
        $checkpoint = UploadCheckpoint::forUpload(
            'aliyundrive',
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
            if ($attempt === 1 && is_array($saved)) {
                $savedFileId = (string) ($saved['file_id'] ?? '');
                $savedUploadId = (string) ($saved['upload_id'] ?? '');
                $savedParts = $saved['part_info_list'] ?? null;
                $savedSize = (int) ($saved['file_size'] ?? -1);
                $savedPartSize = (int) ($saved['part_size'] ?? 0);
                if ($savedFileId !== '' && $savedUploadId !== '' && is_array($savedParts)
                    && $savedSize === $size && $savedPartSize === $default
                    && ($size === 0 || count($savedParts) > 0)) {
                    $resumed = true;
                    $fileId = $savedFileId;
                    $uploadId = $savedUploadId;
                    $partInfos = $savedParts;
                    $state = $saved;
                } else {
                    $checkpoint->delete();
                }
            }
            try {
                if (!$resumed) {
                    $partInfoList = [];
                    for ($i = 1; $i <= $count; $i++) {
                        $partInfoList[] = ['part_number' => $i];
                    }
                    $reqBody = [
                        'check_name_mode' => 'overwrite',
                        'drive_id' => $this->driveId,
                        'name' => $name,
                        'parent_file_id' => $parentId,
                        'part_info_list' => $partInfoList,
                        'size' => $size,
                        'type' => 'file',
                    ];
                    if ($this->rapidUpload) {
                        $fh = @fopen($sourceFile, 'rb');
                        if ($fh === false) {
                            throw new \RuntimeException('failed to open upload file');
                        }
                        $head = fread($fh, 1024);
                        fclose($fh);
                        $reqBody['pre_hash'] = sha1($head === false ? '' : $head);
                    } else {
                        $reqBody['content_hash_name'] = 'none';
                        $reqBody['proof_version'] = 'v1';
                    }
                    $r = $this->apiRequest(self::API . '/adrive/v2/file/createWithFolders', 'POST', $reqBody);
                    if ($r['errorCode'] !== '' && $r['errorCode'] !== 'PreHashMatched') {
                        throw new \RuntimeException($r['errorMessage'] !== '' ? $r['errorMessage'] : $r['errorCode']);
                    }
                    $resp = $r['json'];
                    if ($this->rapidUpload && $r['errorCode'] === 'PreHashMatched') {
                        unset($reqBody['pre_hash']);
                        $reqBody['content_hash'] = $fullHash;
                        $reqBody['content_hash_name'] = 'sha1';
                        $reqBody['proof_version'] = 'v1';
                        $reqBody['proof_code'] = $this->calProofCode($sourceFile, $size);
                        $r2 = $this->apiRequest(self::API . '/adrive/v2/file/createWithFolders', 'POST', $reqBody);
                        if ($r2['errorCode'] !== '' && $r2['errorCode'] !== 'PreHashMatched') {
                            throw new \RuntimeException($r2['errorMessage'] !== '' ? $r2['errorMessage'] : $r2['errorCode']);
                        }
                        $resp = $r2['json'];
                        if (!empty($resp['rapid_upload'])) {
                            $checkpoint->delete();
                            $this->pathCache = [];
                            return;
                        }
                    }
                    $fileId = (string) ($resp['file_id'] ?? '');
                    $uploadId = (string) ($resp['upload_id'] ?? '');
                    $partInfos = is_array($resp['part_info_list'] ?? null) ? $resp['part_info_list'] : [];
                    $state = [
                        'file_id' => $fileId,
                        'upload_id' => $uploadId,
                        'part_info_list' => $partInfos,
                        'part_size' => $default,
                        'file_size' => $size,
                        'done_parts' => [],
                    ];
                    if ($fileId !== '' && $uploadId !== '') {
                        $checkpoint->save($state);
                    }
                }
                $fh = null;
                if ($size > 0) {
                    $fh = @fopen($sourceFile, 'rb');
                    if ($fh === false) {
                        throw new \RuntimeException('failed to open upload file');
                    }
                }
                try {
                    foreach ($partInfos as $idx => $partInfo) {
                        $partNumber = (int) ($partInfo['part_number'] ?? ($idx + 1));
                        $offset = ($partNumber - 1) * $default;
                        $length = min($default, $size - $offset);
                        if ($length <= 0) {
                            break;
                        }
                        if (UploadCheckpoint::isPartDone($state, $partNumber)) {
                            continue;
                        }
                        $url = $this->internalUpload
                            ? (string) ($partInfo['internal_upload_url'] ?? '')
                            : (string) ($partInfo['upload_url'] ?? '');
                        if ($url === '') {
                            throw new \RuntimeException('empty upload url');
                        }
                        fseek($fh, $offset);
                        $chunk = fread($fh, $length);
                        if ($chunk === false || strlen($chunk) !== $length) {
                            throw new \RuntimeException('failed to read upload chunk');
                        }
                        $res = Http::request('PUT', $url, $chunk, ['Content-Length: ' . $length], ['timeout' => 0, 'connect_timeout' => 30, 'follow' => false]);
                        if ($res['status'] < 200 || $res['status'] >= 300) {
                            throw new \RuntimeException('upload part ' . $partNumber . ' failed, status: ' . $res['status']);
                        }
                        $state = UploadCheckpoint::markPartDone($state, $partNumber);
                        $checkpoint->save($state);
                    }
                } finally {
                    if (is_resource($fh)) {
                        fclose($fh);
                    }
                }
                $r3 = $this->apiRequest(self::API . '/v2/file/complete', 'POST', [
                    'drive_id' => $this->driveId,
                    'file_id' => $fileId,
                    'upload_id' => $uploadId,
                ]);
                if ($r3['errorCode'] !== '' && $r3['errorCode'] !== 'PreHashMatched') {
                    throw new \RuntimeException($r3['errorMessage'] !== '' ? $r3['errorMessage'] : $r3['errorCode']);
                }
                $resp2 = $r3['json'];
                if ((string) ($resp2['file_id'] ?? '') === $fileId) {
                    $checkpoint->delete();
                    $this->pathCache = [];
                    return;
                }
                throw new \RuntimeException((string) json_encode($resp2, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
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

    public function details(): ?array
    {
        try {
            $res = $this->request('https://api.aliyundrive.com/adrive/v1/user/driveCapacityDetails', 'POST', null);
        } catch (\Throwable) {
            return null;
        }
        $used = (int) ($res['drive_used_size'] ?? 0);
        $total = (int) ($res['drive_total_size'] ?? 0);
        return ['total_space' => $total, 'used_space' => $used, 'free_space' => max(0, $total - $used)];
    }
}
