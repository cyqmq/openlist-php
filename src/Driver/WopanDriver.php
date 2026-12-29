<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/wopan (including the relevant parts of wopan-sdk-go v0.1.5):
 * AES-CBC encrypted dispatcher requests, token refresh, personal/family spaces,
 * file listing/CRUD, download links, upload2C (8MB parts) and quota details.
 */
final class WopanDriver extends AbstractDriver
{
    private const CLIENT_ID = '1001000021';
    private const CLIENT_SECRET = 'XFmi9GS2hzk98jGX';
    private const APP_ID = '10000001';
    private const BASE_URL = 'https://panservice.mail.wo.cn';
    private const DEFAULT_ZONE_URL = 'https://tjupload.pan.wo.cn';
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/114.0.0.0 Safari/537.36 Edg/114.0.1823.37';
    private const IV = 'wNSOYIB1k1DjY5lA';
    private const CH_USER = 'api-user';
    private const CH_HOME = 'wohome';
    private const CH_CLOUD = 'wocloud';
    private const PART_SIZE = 8388608; // 8 MiB
    private const SPACE_PERSONAL = '0';
    private const SPACE_FAMILY = '1';

    private string $rootFolderId = '0';
    private string $accessToken = '';
    private string $refreshToken = '';
    private string $familyId = '';
    private string $sortRule = 'name_asc';
    private string $defaultFamilyId = '';
    private string $phone = '';
    private string $zoneUrl = '';
    /** @var array<string,mixed>|null */
    private ?array $classifyRule = null;

    public static function info(): array
    {
        return self::metaInfo('WoPan');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $root = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        $this->rootFolderId = $root !== '' ? $root : '0';
        $this->accessToken = (string) ($this->addition['access_token'] ?? '');
        $this->refreshToken = (string) ($this->addition['refresh_token'] ?? '');
        $this->familyId = trim((string) ($this->addition['family_id'] ?? ''));
        $this->sortRule = (string) ($this->addition['sort_rule'] ?? 'name_asc');

        if (strlen($this->accessToken) < 16) {
            if ($this->refreshToken === '') {
                throw new \RuntimeException('an access token of at least 16 characters or a refresh token is required');
            }
            $this->refreshToken();
            if (strlen($this->accessToken) < 16) {
                throw new \RuntimeException('refresh access token: the server returned an invalid access token');
            }
        }
        // wohome request first: it triggers token refresh on rsp_code != 0000.
        $fml = $this->request(self::CH_HOME, 'FamilyUserCurrentEncode', ['clientId' => self::CLIENT_ID], ['secret' => true]);
        $this->defaultFamilyId = (string) ($fml['defaultHomeId'] ?? '');
        $this->initData();
    }

    private function initData(): void
    {
        if ($this->accessToken === '' && $this->refreshToken !== '') {
            $this->refreshToken();
        }
        if ($this->phone === '') {
            $resp = $this->request(self::CH_USER, 'AppQueryUser', ['accessToken' => $this->accessToken], ['clientId' => self::CLIENT_ID, 'secret' => true]);
            $this->phone = (string) ($resp['userId'] ?? '');
        }
        if ($this->classifyRule === null) {
            $this->classifyRule = $this->request(self::CH_HOME, 'ClassifyRule', [], ['secret' => true]);
        }
        if ($this->zoneUrl === '') {
            $resp = $this->request(self::CH_HOME, 'GetZoneInfo', ['appId' => self::APP_ID], ['secret' => true]);
            $this->zoneUrl = (string) ($resp['url'] ?? '');
        }
    }

    private function channelKey(string $channel): string
    {
        if ($channel === self::CH_USER) {
            return self::CLIENT_SECRET;
        }
        return substr($this->accessToken, 0, 16);
    }

    private static function aesEncrypt(string $plain, string $key): string
    {
        $enc = openssl_encrypt($plain, 'aes-128-cbc', $key, OPENSSL_RAW_DATA, self::IV);
        if ($enc === false) {
            throw new \RuntimeException('aes encrypt failed');
        }
        return $enc;
    }

    private static function aesDecrypt(string $b64, string $key): string
    {
        $raw = base64_decode($b64, true);
        if ($raw === false) {
            throw new \RuntimeException('invalid base64 response data');
        }
        $dec = openssl_decrypt($raw, 'aes-128-cbc', $key, OPENSSL_RAW_DATA, self::IV);
        if ($dec === false) {
            throw new \RuntimeException('aes decrypt failed');
        }
        return $dec;
    }

    private function refreshToken(): void
    {
        $resp = $this->request(
            self::CH_USER,
            'AppRefreshToken',
            ['refreshToken' => $this->refreshToken, 'clientSecret' => self::CLIENT_SECRET],
            ['clientId' => self::CLIENT_ID, 'secret' => true]
        );
        $access = (string) ($resp['access_token'] ?? '');
        $refresh = (string) ($resp['refresh_token'] ?? '');
        $this->accessToken = $access;
        $this->refreshToken = $refresh;
        // save rotated tokens back into storage info when possible
        $this->addition['access_token'] = $access;
        $this->addition['refresh_token'] = $refresh;
    }

    /**
     * @param array<string,mixed>|null $param
     * @param array<string,mixed> $other
     * @return array<string,mixed>
     */
    private function request(string $channel, string $key, ?array $param, array $other, bool $retry = true): array
    {
        $headers = [
            'Origin: https://pan.wo.cn',
            'Referer: https://pan.wo.cn/',
            'User-Agent: ' . self::UA,
            'Content-Type: application/json',
        ];
        if ($this->accessToken !== '') {
            $headers[] = 'Accesstoken: ' . $this->accessToken;
        }
        $resTime = (int) floor(microtime(true) * 1000);
        $reqSeq = random_int(100000, 108998);
        $sign = md5($key . $resTime . $reqSeq . $channel . '');
        $header = [
            'key' => $key,
            'resTime' => $resTime,
            'reqSeq' => $reqSeq,
            'channel' => $channel,
            'sign' => $sign,
            'version' => '',
        ];
        $body = $other;
        if ($param !== null) {
            $json = json_encode($param === [] ? new \stdClass() : $param, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $encrypted = base64_encode(self::aesEncrypt((string) $json, $this->channelKey($channel)));
            $body['param'] = $encrypted;
        }
        $payload = json_encode(['header' => $header, 'body' => $body], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $res = Http::request('POST', self::BASE_URL . '/' . $channel . '/dispatcher', (string) $payload, $headers, ['timeout' => 60]);
        if ($res['status'] >= 400) {
            throw new \RuntimeException('request failed with status: ' . $res['status']);
        }
        $json = is_array($res['json']) ? $res['json'] : null;
        if ($json === null) {
            throw new \RuntimeException('invalid dispatcher response: ' . substr($res['body'], 0, 300));
        }
        $status = (string) ($json['STATUS'] ?? '');
        $msg = (string) ($json['MSG'] ?? '');
        if ($status !== '200') {
            throw new \RuntimeException('request failed with status: ' . $status . ', msg: ' . $msg);
        }
        $rsp = is_array($json['RSP'] ?? null) ? $json['RSP'] : [];
        $rspCode = (string) ($rsp['RSP_CODE'] ?? '');
        if ($rspCode !== '0000') {
            if ($channel !== self::CH_USER && $retry) {
                $this->refreshToken();
                return $this->request($channel, $key, $param, $other, false);
            }
            throw new \RuntimeException('request failed with rsp_code: ' . $rspCode . ',rep_desc: ' . (string) ($rsp['RSP_DESC'] ?? ''));
        }
        $data = $rsp['DATA'] ?? null;
        if (is_string($data)) {
            $plain = self::aesDecrypt($data, $this->channelKey($channel));
            $decoded = json_decode($plain, true);
            return is_array($decoded) ? $decoded : [];
        }
        return is_array($data) ? $data : [];
    }

    private function getSpaceType(): string
    {
        return $this->familyId === '' ? self::SPACE_PERSONAL : self::SPACE_FAMILY;
    }

    private function getFileType(string $filename): string
    {
        $ext = Path::ext($filename);
        if ($ext === '') {
            return '5';
        }
        if ($this->classifyRule === null) {
            try {
                $this->classifyRule = $this->request(self::CH_HOME, 'ClassifyRule', [], ['secret' => true]);
            } catch (\Throwable) {
                return '5';
            }
        }
        $types = $this->classifyRule['fileTypes'] ?? [];
        if (is_array($types) && isset($types[$ext]) && is_array($types[$ext]) && isset($types[$ext]['type'])) {
            return (string) $types[$ext]['type'];
        }
        return '5';
    }

    private static function parseTime(string $str): int
    {
        $str = trim($str);
        if ($str === '') {
            return 0;
        }
        $dt = \DateTimeImmutable::createFromFormat('YmdHis', $str, new \DateTimeZone('+08:00'));
        if ($dt === false) {
            return 0;
        }
        return $dt->getTimestamp();
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function listById(string $parentId): array
    {
        $out = [];
        $spaceType = $this->getSpaceType();
        for ($page = 0; $page < 1000; $page++) {
            $param = [
                'spaceType' => $spaceType,
                'parentDirectoryId' => $parentId,
                'pageNum' => $page,
                'pageSize' => 100,
                'sortRule' => 0,
                'clientId' => self::CLIENT_ID,
            ];
            if ($spaceType === self::SPACE_FAMILY) {
                $param['familyId'] = $this->familyId;
            }
            $data = $this->request(self::CH_HOME, 'QueryAllFiles', $param, ['secret' => true]);
            $files = is_array($data['files'] ?? null) ? $data['files'] : [];
            foreach ($files as $f) {
                if (is_array($f)) {
                    $out[] = $f;
                }
            }
            if (count($files) < 100) {
                break;
            }
        }
        return $out;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function resolveEntry(string $path): ?array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return null;
        }
        $segments = explode('/', trim($path, '/'));
        $parentId = $this->rootFolderId;
        $entry = null;
        $count = count($segments);
        foreach ($segments as $i => $seg) {
            $entry = null;
            foreach ($this->listById($parentId) as $f) {
                if ((string) ($f['name'] ?? '') === $seg) {
                    $entry = $f;
                    break;
                }
            }
            if ($entry === null) {
                throw new \RuntimeException('object not found');
            }
            if ($i < $count - 1) {
                if ((int) ($entry['type'] ?? 0) !== 0) {
                    throw new \RuntimeException('not a directory');
                }
                $parentId = (string) ($entry['id'] ?? '');
            }
        }
        return $entry;
    }

    private function resolveDirId(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootFolderId;
        }
        $entry = $this->resolveEntry($path);
        if ($entry === null || (int) ($entry['type'] ?? 0) !== 0) {
            throw new \RuntimeException('not a directory');
        }
        return (string) ($entry['id'] ?? '');
    }

    /**
     * @param array<string,mixed> $f
     */
    private function fileToObj(array $f, string $internalPath): Obj
    {
        $name = (string) ($f['name'] ?? Path::base($internalPath));
        $isDir = (int) ($f['type'] ?? 0) === 0;
        $size = (int) ($f['size'] ?? 0);
        $t = self::parseTime((string) ($f['createTime'] ?? ''));
        $obj = $isDir ? Obj::dir($name, $t) : Obj::file($name, $size, $t);
        $obj->id = (string) ($f['id'] ?? '');
        $obj->path = $internalPath;
        $obj->thumb = (string) ($f['thumbUrl'] ?? '');
        $obj->provider = 'WoPan';
        return $obj;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $dirId = $this->resolveDirId($dir);
        $out = [];
        foreach ($this->listById($dirId) as $f) {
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
            $obj->id = $this->rootFolderId;
            $obj->path = '/';
            $obj->provider = 'WoPan';
            return $obj;
        }
        $entry = $this->resolveEntry($path);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        return $this->fileToObj($entry, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $entry = $this->resolveEntry($path);
        $fid = (string) ($entry['fid'] ?? '');
        if ($fid === '') {
            throw new \RuntimeException('unable to convert file to Object');
        }
        $data = $this->request(
            self::CH_HOME,
            'GetDownloadUrlV2',
            ['type' => '1', 'fidList' => [$fid], 'clientId' => self::CLIENT_ID],
            ['secret' => true]
        );
        $url = (string) ($data['list'][0]['downloadUrl'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveDirId($parentDir);
        $familyID = $this->familyId !== '' ? $this->familyId : $this->defaultFamilyId;
        $this->request(self::CH_HOME, 'CreateDirectory', [
            'spaceType' => $this->getSpaceType(),
            'familyId' => $familyID,
            'parentDirectoryId' => $parentId,
            'directoryName' => $name,
            'clientId' => self::CLIENT_ID,
        ], ['secret' => true]);
    }

    private function moveOrCopy(string $key, string $srcPath, string $dstDir): void
    {
        $entry = $this->resolveEntry($srcPath);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        $dstId = $this->resolveDirId($dstDir);
        $dirList = [];
        $fileList = [];
        if ((int) ($entry['type'] ?? 0) === 0) {
            $dirList[] = (string) ($entry['id'] ?? '');
        } else {
            $fileList[] = (string) ($entry['id'] ?? '');
        }
        $spaceType = $this->getSpaceType();
        $param = [
            'targetDirId' => $dstId,
            'sourceType' => $spaceType,
            'targetType' => $spaceType,
            'dirList' => $dirList,
            'fileList' => $fileList,
            'secret' => false,
            'clientId' => self::CLIENT_ID,
        ];
        if ($spaceType === self::SPACE_FAMILY) {
            $param['fromFamilyId'] = $this->familyId;
            $param['familyId'] = $this->familyId;
        }
        $this->request(self::CH_HOME, $key, $param, ['secret' => true]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $this->moveOrCopy('MoveFile', $srcPath, $dstDir);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $this->moveOrCopy('CopyFile', $srcPath, $dstDir);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $entry = $this->resolveEntry($path);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        $isDir = (int) ($entry['type'] ?? 0) === 0;
        $type = $isDir ? 0 : 1;
        $fileType = $isDir ? '0' : $this->getFileType($newName);
        $param = [
            'spaceType' => $this->getSpaceType(),
            'type' => $type,
            'fileType' => $fileType,
            'id' => (string) ($entry['id'] ?? ''),
            'name' => $newName,
            'clientId' => self::CLIENT_ID,
        ];
        if ($this->getSpaceType() === self::SPACE_FAMILY) {
            $param['familyId'] = $this->familyId;
        }
        $this->request(self::CH_HOME, 'RenameFileOrDirectory', $param, ['secret' => true]);
    }

    public function remove(string $path, bool $isDir): void
    {
        $entry = $this->resolveEntry($path);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        $dirList = [];
        $fileList = [];
        if ((int) ($entry['type'] ?? 0) === 0) {
            $dirList[] = (string) ($entry['id'] ?? '');
        } else {
            $fileList[] = (string) ($entry['id'] ?? '');
        }
        $this->request(self::CH_HOME, 'DeleteFile', [
            'spaceType' => $this->getSpaceType(),
            'vipLevel' => '0',
            'dirList' => $dirList,
            'fileList' => $fileList,
            'clientId' => self::CLIENT_ID,
        ], ['secret' => true]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $parentId = $this->resolveDirId($dstDir);
        if ($this->zoneUrl === '') {
            $this->initData();
        }
        $zoneURL = $this->zoneUrl !== '' ? $this->zoneUrl : self::DEFAULT_ZONE_URL;
        $size = (int) @filesize($sourceFile);
        $spaceType = $this->getSpaceType();
        $batchNo = date('YmdHis');
        $fileInfo = [
            'spaceType' => $spaceType,
            'directoryId' => $parentId,
            'batchNo' => $batchNo,
            'fileName' => $name,
            'fileSize' => $size,
            'fileType' => $this->getFileType($name),
        ];
        if ($spaceType === self::SPACE_FAMILY) {
            $fileInfo['familyId'] = $this->familyId;
        }
        $fileInfoStr = base64_encode(self::aesEncrypt(
            (string) json_encode($fileInfo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $this->channelKey(self::CH_HOME)
        ));
        $uploadURL = $zoneURL . '/openapi/client/upload2C';
        $totalPart = intdiv($size, self::PART_SIZE);
        if ($totalPart === 0) {
            $totalPart = 1;
        }
        $formBase = [
            'uniqueId' => (string) (int) floor(microtime(true) * 1000),
            'accessToken' => $this->accessToken,
            'fileName' => $name,
            'psToken' => 'undefined',
            'fileSize' => (string) $size,
            'totalPart' => (string) $totalPart,
            'channel' => self::CH_CLOUD,
            'directoryId' => $parentId,
            'fileInfo' => $fileInfoStr,
        ];
        $mime = self::mimeOf($sourceFile);
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            $finished = 0;
            for ($partIndex = 1; $partIndex <= $totalPart; $partIndex++) {
                $partSize = $partIndex === $totalPart ? $size - $finished : self::PART_SIZE;
                if ($partSize < 0) {
                    $partSize = 0;
                }
                $tmp = tempnam(sys_get_temp_dir(), 'wopan_');
                if ($tmp === false) {
                    throw new \RuntimeException('failed to create temp file');
                }
                try {
                    $out = fopen($tmp, 'wb');
                    if ($out === false) {
                        throw new \RuntimeException('failed to open temp file');
                    }
                    if ($partSize > 0) {
                        fseek($fh, $finished);
                        stream_copy_to_stream($fh, $out, $partSize);
                    }
                    fclose($out);
                    $form = $formBase;
                    $form['partSize'] = (string) $partSize;
                    $form['partIndex'] = (string) $partIndex;
                    $form['file'] = new \CURLFile($tmp, $mime, $name);
                    $res = Http::request('POST', $uploadURL, $form, [
                        'Origin: https://pan.wo.cn',
                        'Referer: https://pan.wo.cn/',
                        'User-Agent: ' . self::UA,
                    ], ['form' => true, 'timeout' => 0]);
                    if ($res['status'] < 200 || $res['status'] >= 300) {
                        throw new \RuntimeException("partIndex: {$partIndex}, failed to upload2C with http status: {$res['status']}, body: " . substr($res['body'], 0, 300));
                    }
                    $json = is_array($res['json']) ? $res['json'] : [];
                    $code = (string) ($json['code'] ?? '');
                    if ($code !== '0000') {
                        throw new \RuntimeException("partIndex: {$partIndex}, failed to upload2C with code: {$code}, msg: " . (string) ($json['msg'] ?? ''));
                    }
                } finally {
                    @unlink($tmp);
                }
                $finished += $partSize;
            }
        } finally {
            fclose($fh);
        }
    }

    private static function mimeOf(string $file): string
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

    public function details(): ?array
    {
        try {
            if ($this->phone === '') {
                $resp = $this->request(self::CH_USER, 'AppQueryUser', ['accessToken' => $this->accessToken], ['clientId' => self::CLIENT_ID, 'secret' => true]);
                $this->phone = (string) ($resp['userId'] ?? '');
            }
            $quota = $this->request(self::CH_HOME, 'QueryCloudUsageInfo', [
                'phoneNum' => $this->phone,
                'clientId' => self::CLIENT_ID,
            ], ['secret' => true]);
            $info = is_array($quota['usageInfo'] ?? null) ? $quota['usageInfo'] : [];
            $totalStr = (string) ($info['byteTotalSize'] ?? '');
            if (!is_numeric($totalStr)) {
                return null;
            }
            $total = (int) $totalStr;
            $used = (int) ($info['byteUsedSize'] ?? 0);
            return ['total_space' => $total, 'used_space' => $used, 'free_space' => max(0, $total - $used)];
        } catch (\Throwable) {
            return null;
        }
    }
}
