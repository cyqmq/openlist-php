<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/mopan + mopan-sdk-go v0.1.6.
 *
 * AES-ECB encrypted request/response bodies, RSA-wrapped per-request AES key,
 * device-info header, login/SMS login, token-expiry re-login retry, listing,
 * download links, batch move/copy tasks, delete-to-recycle, multipart upload
 * and quota details.
 */
final class MopanDriver extends AbstractDriver
{
    private const HOME_URL = 'https://mopan.sc.189.cn';
    private const PROXY_URL = self::HOME_URL . '/mopanproxy';
    private const UPLOAD_URL = self::PROXY_URL . '/fileupload';
    private const FAMILY_URL = self::PROXY_URL . '/family';
    private const AUTH_URL = self::PROXY_URL . '/auth';
    private const PART_SIZE = 10485760; // 10 MiB

    private const PUBLIC_KEY_V2 = "-----BEGIN PUBLIC KEY-----\n"
        . "MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAgRb5UBbJFi3DFnxMxqqWZ0waO5a+dXLih6g47tT8H0ie+uYT3L7\n"
        . "nte63Cm04KX7HRovmN6zHI60m/gg6gukvqYqUtf3R2tP0i8T3KtWSZFjGqcDFLF2yvj3ntZUwU0/O3wZT3CbxOz2YoA6YXz\n"
        . "c0MlAjc8tu/YpBxN5CsO9auiaVSODiCNiUCFqEGBiHvQiRsX08bTOfSaTPw3SEavO24tknjAUahP/++uz2JOgLTN+zY0nmh\n"
        . "RZD3ArrPM84dtrldByc7g2kCwxSU3OsCpYuBZ8Po/Q/09p+Xpz2YP9dBGNnFR3sHIQcNA2Fj/nyNLRNw7FnWAcRwOvQhl8h\n"
        . "NqC40wIDAQAB\n"
        . "-----END PUBLIC KEY-----";
    private const PUBLIC_KEY_V1 = "-----BEGIN PUBLIC KEY-----\n"
        . "MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAzDzuXrkkYjcb0N2/oiZX\n"
        . "xNNaYM0PKPZE0aXeCJWo/VBSFE3+Q/1m5u1hI7y6U6OP8Kj5w6BStHU4lqs3/OOW\n"
        . "G8GYKqGD6pz+b8Vp6m22lk8/7lL9375w2siAz+xSWwovAIKTfbMRwUsmJWoGI2vx\n"
        . "rwok6jJoWacP6GcsI335cD7fNsHSOFYTb7SCjKWvAowsHhAWu7W8oP7bB3HE3Xth\n"
        . "6Wy/gbZl/4Hp9rJU8w44/1Hc6O+uzfw4ZNtE0E4cIsK40XifW5SSokpCQkIlPNKH\n"
        . "RuzjIuGQRbCjvl682M/DixSouc4whOcOB6Rf102p2XaKvrmmT1OXCA4dFkRa5rjA\n"
        . "pQIDAQAB\n"
        . "-----END PUBLIC KEY-----";

    private string $phone = '';
    private string $password = '';
    private string $smsCode = '';
    private string $rootFolderId = '';
    private string $cloudId = '';
    private string $orderBy = 'filename';
    private string $orderDirection = 'asc';
    private int $uploadThread = 3;
    private string $authorization = '';
    private string $userID = '';
    /** @var array<string,mixed> */
    private array $deviceInfo = [];
    /** @var callable|null */
    private $relogin = null;

    public static function info(): array
    {
        return self::metaInfo('MoPan');
    }

    private static function uuidV4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private static function defaultDeviceInfo(): array
    {
        return [
            'deviceNo' => '1104a897925070c638d',
            'mp_remoteType' => '3',
            'mp_remoteChannel' => '100',
            'mp_version' => '1.1.202',
            'mp_version_code' => 145,
            'mp_deviceSerialNum' => str_replace('-', '', self::uuidV4()),
            'mp_manufcaturer' => 'Windows',
            'mp_model' => '',
            'mp_os' => 'windows',
            'mp_osVersion' => '31',
            'mp_osVersion2' => '12',
        ];
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $t = (int) ($this->addition['upload_thread'] ?? 3);
        if ($t < 1 || $t > 32) {
            $t = 3;
        }
        $this->uploadThread = $t;
        $this->phone = (string) ($this->addition['phone'] ?? '');
        $this->password = (string) ($this->addition['password'] ?? '');
        $this->smsCode = (string) ($this->addition['sms_code'] ?? '');
        $this->rootFolderId = (string) ($this->addition['root_folder_id'] ?? '');
        $this->cloudId = (string) ($this->addition['cloud_id'] ?? '');
        $this->orderBy = (string) ($this->addition['order_by'] ?? 'filename');
        $this->orderDirection = (string) ($this->addition['order_direction'] ?? 'asc');

        $this->deviceInfo = self::defaultDeviceInfo();
        $diRaw = trim((string) ($this->addition['device_info'] ?? ''));
        if ($diRaw !== '') {
            $decoded = json_decode($diRaw, true);
            if (is_array($decoded)) {
                $base = array_fill_keys(array_keys(self::defaultDeviceInfo()), '');
                $base['mp_version_code'] = 0;
                foreach ($base as $k => $_) {
                    $base[$k] = $decoded[$k] ?? $base[$k];
                }
                $this->deviceInfo = $base;
            }
        }
        $this->addition['device_info'] = (string) json_encode($this->deviceInfo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->relogin = function (): void {
            $this->login();
        };
        if (str_contains($this->smsCode, 'send')) {
            $this->requestRaw(self::AUTH_URL . '/through/auth/getSmsCode', ['phone' => $this->phone]);
            $this->smsCode = '';
            throw new \RuntimeException('please enter the SMS code');
        }
        $this->login();
        $this->smsCode = '';
    }

    private function login(): void
    {
        if ($this->smsCode !== '') {
            $loginData = $this->requestRaw(self::AUTH_URL . '/through/login/sms', [
                'phone' => $this->phone,
                'smsCode' => $this->smsCode,
            ]);
        } else {
            $timestamp = (int) floor(microtime(true) * 1000);
            $random = '0.' . str_pad((string) random_int(0, 999999999999999999), 20, '0', STR_PAD_LEFT);
            $sign = md5($this->phone . $this->password . $timestamp . $random);
            $loginData = $this->requestRaw(self::AUTH_URL . '/through/login/pwd', [
                'phone' => $this->phone,
                'password' => $this->password,
                'random' => $random,
                'time' => $timestamp,
                'sign' => $sign,
            ]);
        }
        $token = (string) ($loginData['token'] ?? '');
        if ($token !== '') {
            $this->setAuthorization($token);
        }
        $info = $this->requestRaw(self::FAMILY_URL . '/user/info/getUserInfo', []);
        $this->userID = (string) ($info['userId'] ?? '');
        try {
            $this->requestRaw(self::FAMILY_URL . '/cloudCircle/queryAllCloudCircleApp', ['type' => 2]);
        } catch (\Throwable) {
        }
        if ($this->rootFolderId === '') {
            $relations = $loginData['userCloudStorageRelations'] ?? [];
            if (is_array($relations)) {
                foreach ($relations as $rel) {
                    if (is_array($rel) && (string) ($rel['path'] ?? '') === '/文件') {
                        $this->rootFolderId = (string) ($rel['folderId'] ?? '');
                    }
                }
            }
        }
    }

    private function setAuthorization(string $token): void
    {
        if (!str_starts_with($token, 'Bearer')) {
            $token = 'Bearer ' . $token;
        }
        $this->authorization = $token;
    }

    private static function aesEncrypt(string $data, string $key): string
    {
        $enc = openssl_encrypt($data, 'aes-128-ecb', $key, OPENSSL_RAW_DATA, '');
        if ($enc === false) {
            throw new \RuntimeException('aes encrypt failed');
        }
        return $enc;
    }

    private static function aesDecrypt(string $data, string $key): string
    {
        $dec = openssl_decrypt($data, 'aes-128-ecb', $key, OPENSSL_RAW_DATA, '');
        if ($dec === false) {
            throw new \RuntimeException('aes decrypt failed');
        }
        return $dec;
    }

    private static function rsaEncryptBase64(string $data, string $key): string
    {
        $pub = openssl_pkey_get_public($key);
        if ($pub === false) {
            throw new \RuntimeException('invalid mopan rsa public key');
        }
        $enc = '';
        if (!openssl_public_encrypt($data, $enc, $pub, OPENSSL_PKCS1_PADDING)) {
            throw new \RuntimeException('rsa encrypt failed');
        }
        return base64_encode($enc);
    }

    /**
     * Low-level single request (no 401 retry).
     * @param array<string,mixed>|\stdClass|null $data
     * @return array<mixed>
     */
    private function requestRaw(string $url, mixed $data = null): array
    {
        $secretKey = substr(self::uuidV4(), 0, 16);
        $deviceJson = (string) json_encode($this->deviceInfo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $remoteInfo = base64_encode(self::aesEncrypt($deviceJson, $secretKey));
        $version = (string) ($this->deviceInfo['mp_version'] ?? '');
        if ($version === '') {
            $version = '1.1.202';
        }
        $useV2 = version_compare($version, '1.1.202', '>=');
        $pubKey = $useV2 ? self::PUBLIC_KEY_V2 : self::PUBLIC_KEY_V1;
        $headers = [
            'Authorization' => $this->authorization,
            'remoteInfo' => $remoteInfo,
            'encrypted-key' => self::rsaEncryptBase64($secretKey, $pubKey),
        ];
        if ($useV2) {
            $headers['version'] = $version;
        }
        $body = null;
        if ($data !== null) {
            $headers['Content-Type'] = 'application/json';
            if ($data === []) {
                $json = '{}';
            } else {
                $json = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $body = base64_encode(self::aesEncrypt($json, $secretKey));
        }
        $res = Http::request('POST', $url, $body, $headers, ['timeout' => 60]);
        $rawBody = $res['body'];
        if (str_starts_with($rawBody, '"') && str_ends_with($rawBody, '"')) {
            $b64 = trim($rawBody, '"');
            $enc = base64_decode($b64, true);
            if ($enc === false) {
                throw new \RuntimeException('invalid mopan response encoding');
            }
            $rawBody = self::aesDecrypt($enc, $secretKey);
        }
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('invalid mopan response: ' . substr($rawBody, 0, 300));
        }
        $code = (int) ($decoded['code'] ?? 0);
        if ($res['status'] === 401) {
            $code = 401;
        }
        if ($code !== 200) {
            throw new \RuntimeException('Code:' . $code . ', Message:' . (string) ($decoded['message'] ?? ''), $code);
        }
        $d = $decoded['data'] ?? [];
        return is_array($d) ? $d : [];
    }

    /**
     * Request with automatic re-login + retry on 401.
     * @param array<string,mixed>|\stdClass|null $data
     * @return array<mixed>
     */
    private function apiRequest(string $url, mixed $data = null, bool $retry = true): array
    {
        try {
            return $this->requestRaw($url, $data);
        } catch (\RuntimeException $e) {
            if ($retry && $e->getCode() === 401 && $this->relogin !== null) {
                ($this->relogin)();
                return $this->requestRaw($url, $data);
            }
            throw $e;
        }
    }

    private function family(string $path, mixed $data = null): array
    {
        return $this->apiRequest(self::FAMILY_URL . $path, $data);
    }

    private function uploadApi(string $path, mixed $data = null): array
    {
        return $this->apiRequest(self::UPLOAD_URL . $path, $data);
    }

    private static function toInt(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (int) $v;
        }
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }
        if (is_string($v)) {
            $v = trim($v, " \t\n\r\0\x0B\"");
            return is_numeric($v) ? (int) $v : 0;
        }
        return 0;
    }

    private static function toStr(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_string($v)) {
            return trim($v, '"');
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        return '';
    }

    private static function toBool(mixed $v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return $v != 0;
        }
        if (is_string($v)) {
            return in_array(strtolower(trim($v, "\" \t")), ['1', 't', 'true'], true);
        }
        return false;
    }

    private static function parseMoTime(mixed $v): int
    {
        if ($v === null || $v === '') {
            return 0;
        }
        if (is_int($v) || is_float($v)) {
            $n = (int) $v;
            if ($n <= 0) {
                return 0;
            }
            return $n > 100000000000 ? intdiv($n, 1000) : $n;
        }
        $s = trim((string) $v, "\" \t");
        if ($s === '') {
            return 0;
        }
        if (preg_match('/^-?\d+$/', $s)) {
            $n = (int) $s;
            if ($n <= 0) {
                return 0;
            }
            return $n > 100000000000 ? intdiv($n, 1000) : $n;
        }
        if (!preg_match('/([+-]\d{2}:?\d{2}|Z)$/', $s)) {
            $s .= ' +08:00';
        }
        try {
            return (new \DateTimeImmutable($s))->getTimestamp();
        } catch (\Throwable) {
            $ts = strtotime($s);
            return $ts === false ? 0 : $ts;
        }
    }

    /** @param array<string,mixed> $extra */
    private static function applyShare(array $param, string $cloudId): array
    {
        if ($cloudId !== '') {
            $param['source'] = 2;
            $param['cloudId'] = $cloudId;
        }
        return $param;
    }

    /** @return array<string,mixed> */
    private function queryFiles(string $folderId, int $page): array
    {
        $param = [
            'folderId' => $folderId,
            'pageNum' => (string) $page,
            'source' => 1,
            'type' => 1,
            'remark' => 60,
            'fileType' => 0,
            'mediaType' => 0,
            'orderBy' => $this->orderBy,
            'descending' => $this->orderDirection === 'desc',
            'pageSize' => '1024',
            'mediaAttr' => 1,
            'iconOption' => 1,
        ];
        $param = self::applyShare($param, $this->cloudId);
        return $this->family('/file/listFiles', $param);
    }

    /**
     * @return array<int,array{type:string,id:string,name:string,raw:array<string,mixed>}>
     */
    private function listEntries(string $folderId): array
    {
        $out = [];
        for ($page = 1; $page < 1000; $page++) {
            $data = $this->queryFiles($folderId, $page);
            $ao = is_array($data['fileListAO'] ?? null) ? $data['fileListAO'] : [];
            $folders = is_array($ao['folderList'] ?? null) ? $ao['folderList'] : [];
            $files = is_array($ao['fileList'] ?? null) ? $ao['fileList'] : [];
            if (count($folders) + count($files) === 0) {
                break;
            }
            foreach ($folders as $f) {
                if (is_array($f)) {
                    $out[] = ['type' => 'folder', 'id' => self::toStr($f['id'] ?? ''), 'name' => (string) ($f['name'] ?? ''), 'raw' => $f];
                }
            }
            foreach ($files as $f) {
                if (is_array($f)) {
                    $out[] = ['type' => 'file', 'id' => self::toStr($f['id'] ?? ''), 'name' => (string) ($f['name'] ?? ''), 'raw' => $f];
                }
            }
        }
        return $out;
    }

    private function resolveFolderId(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootFolderId;
        }
        $current = $this->rootFolderId;
        foreach (explode('/', trim($path, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $found = null;
            foreach ($this->listEntries($current) as $entry) {
                if ($entry['type'] === 'folder' && $entry['name'] === $seg) {
                    $found = $entry['id'];
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $current = $found;
        }
        return $current;
    }

    /**
     * @return array{type:string,id:string,name:string,raw:array<string,mixed>}
     */
    private function resolveEntry(string $path): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            throw new \RuntimeException('object not found');
        }
        $parentId = $this->resolveFolderId(Path::dir($path));
        $name = Path::base($path);
        foreach ($this->listEntries($parentId) as $entry) {
            if ($entry['name'] === $name) {
                return $entry;
            }
        }
        throw new \RuntimeException('object not found');
    }

    /** @param array<string,mixed> $raw */
    private function entryToObj(string $type, array $raw, string $internalPath): Obj
    {
        $name = (string) ($raw['name'] ?? Path::base($internalPath));
        if ($type === 'folder') {
            $obj = Obj::dir($name, self::parseMoTime($raw['lastOpTime'] ?? null), self::parseMoTime($raw['createDate'] ?? null));
            $obj->size = 0;
        } else {
            $obj = Obj::file(
                $name,
                self::toInt($raw['size'] ?? 0),
                self::parseMoTime($raw['lastOpTime'] ?? null),
                self::parseMoTime($raw['createDate'] ?? null)
            );
            $md5 = (string) ($raw['md5'] ?? '');
            if ($md5 !== '') {
                $obj->hashInfo['md5'] = $md5;
            }
            $thumb = $raw['icon']['smallUrl'] ?? '';
            if (is_string($thumb)) {
                $obj->thumb = $thumb;
            }
        }
        $obj->id = self::toStr($raw['id'] ?? '');
        $obj->path = $internalPath;
        $obj->provider = 'MoPan';
        return $obj;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $folderId = $this->resolveFolderId($dir);
        $out = [];
        foreach ($this->listEntries($folderId) as $entry) {
            if ($entry['name'] === '') {
                continue;
            }
            $out[] = $this->entryToObj($entry['type'], $entry['raw'], Path::join($dir, $entry['name']));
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
            $obj->provider = 'MoPan';
            return $obj;
        }
        $entry = $this->resolveEntry($path);
        return $this->entryToObj($entry['type'], $entry['raw'], $path);
    }

    /** @return array{0:int,1:string} status, location */
    private function noRedirectGet(string $url): array
    {
        $ch = curl_init($url);
        $headers = [];
        $opts = [
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static fn ($ch, string $data): int => strlen($data),
        ];
        curl_setopt_array($ch, $opts);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, (string) ($headers['location'] ?? '')];
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $entry = $this->resolveEntry($path);
        $fileId = $entry['id'] !== '' ? $entry['id'] : $file->id;
        $param = self::applyShare([
            'fileId' => $fileId,
            'forcedGet' => 0,
            'ifShort' => false,
            'limitRate' => '10485760',
            'source' => 1,
        ], $this->cloudId);
        $data = $this->family('/file/getFileDownloadUrl', $param);
        $url = (string) ($data['downloadUrl'] ?? '');
        $url = str_replace('&amp;', '&', $url);
        $url = preg_replace('#http://#', 'https://', $url, 1) ?? $url;
        if ($url !== '') {
            [$status, $loc] = $this->noRedirectGet($url);
            if ($status === 302 && $loc !== '') {
                $url = $loc;
            }
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveFolderId($parentDir);
        $param = self::applyShare([
            'folderName' => $name,
            'parentFolderId' => $parentId,
            'relativePath' => '/',
            'source' => 1,
        ], $this->cloudId);
        $this->family('/file/createFolder', $param);
    }

    private function renameById(string $id, bool $isDir, string $newName): void
    {
        if ($isDir) {
            $param = self::applyShare(['folderId' => $id, 'destFolderName' => $newName, 'source' => 1], $this->cloudId);
            $this->family('/file/renameFolder', $param);
        } else {
            $param = self::applyShare(['fileId' => $id, 'destFileName' => $newName, 'source' => 1], $this->cloudId);
            $this->family('/file/renameFile', $param);
        }
    }

    private function newTask(string $srcPath, string $dstDir, string $taskType): ?array
    {
        $entry = $this->resolveEntry($srcPath);
        $dstId = $this->resolveFolderId($dstDir);
        $userOrCloudID = $this->userID;
        $source = 1;
        $targetSource = 1;
        $targetUserOrCloudID = $this->userID;
        if ($this->cloudId !== '') {
            $userOrCloudID = $this->cloudId;
            $source = 2;
            $targetSource = 2;
            $targetUserOrCloudID = $this->cloudId;
        }
        $param = [
            'userOrCloudId' => $userOrCloudID,
            'source' => $source,
            'taskType' => $taskType,
            'targetUserOrCloudId' => $targetUserOrCloudID,
            'targetSource' => $targetSource,
            'targetType' => 1,
            'targetFolderId' => $dstId,
            'taskStatusDetailDTOList' => [[
                'fileId' => $entry['id'],
                'isFolder' => $entry['type'] === 'folder',
                'fileName' => $entry['name'],
            ]],
        ];
        $task = $this->family('/task/status/addTask', $param);
        $idList = $task['taskIdList'] ?? [];
        if (!is_array($idList) || !isset($idList[0])) {
            throw new \RuntimeException('add task failed: empty task id list');
        }
        $taskId = (string) $idList[0];
        $taskTypeResp = (string) ($task['taskType'] ?? $taskType);
        $taskTargetFolder = (string) ($task['targetFolderId'] ?? $dstId);
        for ($count = 0; $count < 5; $count++) {
            $stat = $this->family('/task/status/checkBatchTask', [
                'taskId' => $taskId,
                'taskType' => $taskTypeResp,
                'targetType' => 1,
                'targetFolderId' => $taskTargetFolder,
                'targetSource' => $targetSource,
                'targetUserOrCloudId' => $targetUserOrCloudID,
            ]);
            $status = (int) ($stat['taskStatus'] ?? 0);
            if ($status === 2) {
                $this->family('/task/status/cancelBatchTask', [
                    'taskId' => (string) ($stat['taskId'] ?? $taskId),
                    'taskType' => $taskTypeResp,
                ]);
                throw new \RuntimeException('file name conflict');
            }
            if ($status === 4) {
                if ($taskType === 'MOVE') {
                    return ['id' => $entry['id'], 'name' => $entry['name']];
                }
                $ids = $stat['successedFileIdList'] ?? [];
                $newId = is_array($ids) && isset($ids[0]) ? (string) $ids[0] : $entry['id'];
                return ['id' => $newId, 'name' => $entry['name']];
            }
            sleep(1);
        }
        return null;
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $entry = $this->resolveEntry($srcPath);
        $this->newTask($srcPath, $dstDir, 'MOVE');
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->renameById($entry['id'], $entry['type'] === 'folder', $newName);
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $entry = $this->resolveEntry($srcPath);
        $res = $this->newTask($srcPath, $dstDir, 'COPY');
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base && $res !== null) {
            $this->renameById($res['id'], $entry['type'] === 'folder', $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $entry = $this->resolveEntry($path);
        $this->renameById($entry['id'], $entry['type'] === 'folder', $newName);
    }

    public function remove(string $path, bool $isDir): void
    {
        $entry = $this->resolveEntry($path);
        $param = self::applyShare([
            'source' => 1,
            'type' => 1,
            'taskInfos' => [[
                'fileId' => $entry['id'],
                'isFolder' => $entry['type'] === 'folder',
                'fileName' => $entry['name'],
            ]],
        ], $this->cloudId);
        $this->family('/recycle/deleteToRecycle', $param);
    }

    /** @return string */
    private static function readExact($fh, int $len): string
    {
        if ($len <= 0) {
            return '';
        }
        $data = '';
        while (strlen($data) < $len && !feof($fh)) {
            $chunk = fread($fh, $len - strlen($data));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        return $data;
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $parentId = $this->resolveFolderId($dstDir);
        $size = (int) @filesize($sourceFile);
        $partSize = self::PART_SIZE;
        $count = $size > 0 ? intdiv($size + $partSize - 1, $partSize) : 0;
        $lastPartSize = $size % $partSize;
        if ($size > 0 && $lastPartSize === 0) {
            $lastPartSize = $partSize;
        }
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            $fileMd5 = hash_init('md5');
            $sliceHexs = [];
            $partInfos = [];
            for ($i = 1; $i <= $count; $i++) {
                $byteSize = $i === $count ? $lastPartSize : $partSize;
                $chunk = self::readExact($fh, $byteSize);
                $rawMd5 = md5($chunk, true);
                hash_update($fileMd5, $chunk);
                $sliceMd5Raw = $rawMd5;
                $sliceHexs[] = strtoupper(bin2hex($sliceMd5Raw));
                $partInfos[] = $i . '-' . base64_encode($sliceMd5Raw);
            }
            $fileMd5Hex = strtoupper(hash_final($fileMd5));
            $sliceMd5Hex = $fileMd5Hex;
            if ($size > $partSize) {
                $sliceMd5Hex = strtoupper(md5(implode("\n", $sliceHexs)));
            }
            $initParam = self::applyShare([
                'parentFolderId' => $parentId,
                'fileName' => $name,
                'fileSize' => $size,
                'fileMd5' => $fileMd5Hex,
                'sliceMd5' => $sliceMd5Hex,
                'sliceSize' => $partSize,
                'limitrate' => '10240000',
                'source' => 1,
            ], $this->cloudId);
            $init = $this->uploadApi('/service/initMultiUpload', $initParam);
            $exists = self::toBool($init['fileDataExists'] ?? false);
            $uploadFileId = (string) ($init['uploadFileId'] ?? '');
            if (!$exists) {
                $parts = $this->uploadApi('/service/getAllMultiUploadUrls', [
                    'uploadFileId' => $uploadFileId,
                    'partInfo' => implode(',', $partInfos),
                ]);
                $partsList = array_is_list($parts) ? $parts : (is_array($parts['list'] ?? null) ? $parts['list'] : []);
                foreach ($partsList as $part) {
                    if (!is_array($part)) {
                        continue;
                    }
                    $partNumber = (int) ($part['partNumber'] ?? 0);
                    $byteSize = $partNumber === $count ? $lastPartSize : $partSize;
                    $offset = ($partNumber - 1) * $partSize;
                    fseek($fh, $offset);
                    $chunk = self::readExact($fh, $byteSize);
                    $method = strtoupper((string) ($part['httpMethod'] ?? ''));
                    if ($method === '') {
                        $method = 'PUT';
                    }
                    $headers = [
                        'Content-Type: ' . (string) ($part['contentType'] ?? 'application/octet-stream'),
                        'Authorization: ' . (string) ($part['authorization'] ?? ''),
                        'Date: ' . (string) ($part['date'] ?? ''),
                        'x-amz-limit: rate=' . (string) ($part['limitrate'] ?? ''),
                        'Content-Md5: ' . (string) ($part['partMD5'] ?? ''),
                        'Content-Length: ' . $byteSize,
                    ];
                    $lastErr = null;
                    for ($attempt = 0; $attempt < 3; $attempt++) {
                        try {
                            $res = Http::request($method, (string) ($part['httpURL'] ?? ''), $chunk, $headers, ['timeout' => 0, 'follow' => false]);
                            if ($res['status'] !== 200) {
                                throw new \RuntimeException('upload err,code=' . $res['status']);
                            }
                            $lastErr = null;
                            break;
                        } catch (\Throwable $e) {
                            $lastErr = $e;
                            usleep(200000);
                        }
                    }
                    if ($lastErr !== null) {
                        throw $lastErr;
                    }
                }
            }
            $this->uploadApi('/service/commitMultiUploadFile', [
                'uploadFileId' => $uploadFileId,
                'opertype' => 3,
                'isLog' => '其他',
            ]);
        } finally {
            fclose($fh);
        }
    }

    public function details(): ?array
    {
        try {
            $quota = $this->family('/my/usedSpace', null);
            $total = self::toInt($quota['capacity'] ?? 0);
            $used = self::toInt($quota['used'] ?? 0);
            return ['total_space' => $total, 'used_space' => $used, 'free_space' => max(0, $total - $used)];
        } catch (\Throwable) {
            return null;
        }
    }
}
