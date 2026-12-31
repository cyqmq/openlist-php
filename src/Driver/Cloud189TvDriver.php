<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;
use OpenList\Support\QrCode;
use OpenList\Support\UploadCheckpoint;

/**
 * Port of drivers/189_tv (189CloudTV, EcloudTV Android TV API).
 *
 * Implements QR code login + refresh, HMAC-SHA1 session/app-key signing,
 * personal/family listing, download link resolution, mkdir/rename/move/copy/
 * remove via batch tasks, rapid + resumable old upload, and quota details.
 */
final class Cloud189TvDriver extends AbstractDriver
{
    private const TV_APP_KEY = '600100885';
    private const TV_APP_SECRET = 'fe5734c74c2f96a38157f420b32dc995';
    private const TV_VERSION = '6.5.5';
    private const ANDROID_TV = 'FAMILY_TV';
    private const TV_CHANNEL = 'home02';
    private const API_URL = 'https://api.cloud.189.cn';
    private const TV_UA = 'EcloudTV/6.5.5 (PJX110; unknown; home02) Android/35';

    private Cloud189Http $http;
    private string $rootId = '-11';
    private string $accessToken = '';
    private string $orderBy = 'filename';
    private string $orderDirection = 'asc';
    private string $type = 'personal';
    private string $familyId = '';
    private int $uploadThread = 3;
    private bool $rapidUpload = false;
    /** @var array<string,mixed>|null */
    private ?array $tokenInfo = null;
    private string $stateKey = '';

    public static function info(): array
    {
        return self::metaInfo('189CloudTV');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->http = new Cloud189Http();
        $this->type = $this->addStr('type', 'personal');
        $root = trim($this->addStr('root_folder_id'));
        if ($this->isFamily()) {
            $this->rootId = ($root === '-11' || $root === '0') ? '' : $root;
            if ($root === '') {
                $this->rootId = '';
            }
        } else {
            $this->rootId = ($root === '' || $root === '0') ? '-11' : $root;
        }
        $thread = (int) $this->addStr('upload_thread', '3');
        $this->uploadThread = ($thread < 1 || $thread > 32) ? 3 : $thread;
        $this->accessToken = trim($this->addStr('access_token'));
        $this->orderBy = $this->addStr('order_by', 'filename');
        if ($this->orderBy === '') {
            $this->orderBy = 'filename';
        }
        $this->orderDirection = $this->addStr('order_direction', 'asc');
        if ($this->orderDirection === '') {
            $this->orderDirection = 'asc';
        }
        $this->familyId = trim($this->addStr('family_id'));
        $this->rapidUpload = $this->addBool('rapid_upload', false);
        $id = (string) ($storage['id'] ?? '');
        $additionRaw = $storage['addition'] ?? '';
        if (is_array($additionRaw)) {
            $additionRaw = (string) json_encode($additionRaw);
        }
        $this->stateKey = '189tv:' . $id . ':' . md5((string) $additionRaw);

        if (!$this->isLogin() || $this->accessToken === '') {
            $this->login();
        }
        if ($this->familyId === '') {
            $this->familyId = $this->getFamilyID();
        }
    }

    private function isFamily(): bool
    {
        return $this->type === 'family';
    }

    // ------------------------------------------------------------------
    // Signing helpers
    // ------------------------------------------------------------------

    /** @return array<string,string> */
    private function clientSuffix(): array
    {
        return [
            'clientType' => self::ANDROID_TV,
            'version' => self::TV_VERSION,
            'channelId' => self::TV_CHANNEL,
            'clientSn' => 'unknown',
            'model' => 'PJX110',
            'osFamily' => 'Android',
            'osVersion' => '35',
            'networkAccessMode' => 'WIFI',
            'telecomsOperator' => '46011',
        ];
    }

    private function sessionSignature(string $secret, string $sessionKey, string $method, string $url, string $date): string
    {
        $data = sprintf(
            'SessionKey=%s&Operate=%s&RequestURI=%s&Date=%s',
            $sessionKey,
            strtoupper($method),
            Cloud189Crypto::urlPath($url),
            $date
        );
        return Cloud189Crypto::hmacSha1Hex($data, $secret, true);
    }

    private function appSignature(string $secret, string $appKey, string $method, string $url, int $timestamp): string
    {
        $data = sprintf(
            'AppKey=%s&Operate=%s&RequestURI=%s&Timestamp=%d',
            $appKey,
            strtoupper($method),
            Cloud189Crypto::urlPath($url),
            $timestamp
        );
        return Cloud189Crypto::hmacSha1Hex($data, $secret, true);
    }

    /** @return array<string,string> */
    private function signatureHeader(string $url, string $method, bool $isFamily): array
    {
        $date = Cloud189Crypto::httpDate();
        $ti = $this->tokenInfo ?? [];
        $sessionKey = (string) ($isFamily ? ($ti['familySessionKey'] ?? '') : ($ti['sessionKey'] ?? ''));
        $sessionSecret = (string) ($isFamily ? ($ti['familySessionSecret'] ?? '') : ($ti['sessionSecret'] ?? ''));
        return [
            'Date' => $date,
            'SessionKey' => $sessionKey,
            'X-Request-ID' => Cloud189Crypto::uuid(),
            'Signature' => $this->sessionSignature($sessionSecret, $sessionKey, $method, $url, $date),
        ];
    }

    /** @return array<string,string> */
    private function appKeyHeader(string $url, string $method): array
    {
        $ts = Cloud189Crypto::timestampMs();
        return [
            'Timestamp' => (string) $ts,
            'X-Request-ID' => Cloud189Crypto::uuid(),
            'AppKey' => self::TV_APP_KEY,
            'AppSignature' => $this->appSignature(self::TV_APP_SECRET, self::TV_APP_KEY, $method, $url, $ts),
        ];
    }

    // ------------------------------------------------------------------
    // HTTP
    // ------------------------------------------------------------------

    /**
     * @param array<string,string> $query
     * @param array<string,string>|null $form
     * @param array<string,string> $extraHeaders
     * @return array{body:string,json:?array,status:int}
     */
    private function requestRaw(
        string $url,
        string $method,
        bool $isFamily,
        array $query = [],
        ?array $form = null,
        int $retryCount = 0,
        array $extraHeaders = []
    ): array {
        if ($this->tokenInfo === null) {
            throw new \RuntimeException('login failed');
        }
        $q = array_merge($this->clientSuffix(), $query);
        $headers = array_merge([
            'Accept' => 'application/json;charset=UTF-8',
            'User-Agent' => self::TV_UA,
        ], $this->signatureHeader($url, $method, $isFamily), $extraHeaders);
        $opts = [
            'query' => $q,
            'headers' => $headers,
            'timeout' => 60,
        ];
        if ($form !== null) {
            $opts['form'] = $form;
        }
        $res = $this->http->request($method, $url, $opts);
        $body = $res['body'];
        if (str_contains($body, 'userSessionBO is null') || str_contains($body, 'InvalidSessionKey')) {
            if ($retryCount >= 3) {
                $this->accessToken = '';
                $this->persistAddition(['access_token' => '']);
                throw new \RuntimeException('session expired after retry');
            }
            try {
                $this->refreshSession();
            } catch (\Throwable) {
                $this->accessToken = '';
                $this->persistAddition(['access_token' => '']);
                throw new \RuntimeException('session expired');
            }
            return $this->requestRaw($url, $method, $isFamily, $query, $form, $retryCount + 1, $extraHeaders);
        }
        $parsed = Cloud189Crypto::parseError($body);
        if ($parsed['error'] !== null) {
            throw $parsed['error'];
        }
        $json = $parsed['json'];
        if ($json === null) {
            $json = Cloud189Crypto::decodeJson($body);
        }
        return ['body' => $body, 'json' => $json, 'status' => $res['status']];
    }

    /**
     * @param array<string,string> $query
     * @param array<string,string>|null $form
     * @return array{body:string,json:?array,status:int}
     */
    private function appRequest(string $url, string $method, array $query = [], ?array $form = null): array
    {
        $q = array_merge($this->clientSuffix(), $query);
        $headers = array_merge([
            'Accept' => 'application/json;charset=UTF-8',
            'User-Agent' => self::TV_UA,
        ], $this->appKeyHeader($url, $method));
        $opts = [
            'query' => $q,
            'headers' => $headers,
            'timeout' => 60,
        ];
        if ($form !== null) {
            $opts['form'] = $form;
        }
        $res = $this->http->request($method, $url, $opts);
        $body = $res['body'];
        $parsed = Cloud189Crypto::parseError($body);
        if ($parsed['error'] !== null) {
            throw $parsed['error'];
        }
        $json = $parsed['json'];
        if ($json === null) {
            $json = Cloud189Crypto::decodeJson($body);
        }
        return ['body' => $body, 'json' => $json, 'status' => $res['status']];
    }

    // ------------------------------------------------------------------
    // Login / session
    // ------------------------------------------------------------------

    private function login(): void
    {
        if ($this->accessToken === '') {
            $state = Cloud189Crypto::stateLoad($this->stateKey) ?? [];
            $tempUuid = (string) ($state['temp_uuid'] ?? '');
            if ($tempUuid === '') {
                $url = self::API_URL . '/family/manage/getQrCodeUUID.action';
                $res = $this->appRequest($url, 'GET');
                $uuid = (string) ($res['json']['uuid'] ?? '');
                if ($uuid === '') {
                    throw new \RuntimeException('uuidInfo is empty');
                }
                $state['temp_uuid'] = $uuid;
                Cloud189Crypto::stateSave($this->stateKey, $state);
                try {
                    $qrUrl = QrCode::svgDataUrl($uuid);
                } catch (\Throwable) {
                    $qrUrl = '';
                }
                $html = '<body>' . ($qrUrl !== '' ? '<img src="' . htmlspecialchars($qrUrl, ENT_QUOTES) . '"/>' : '')
                    . '<br>Or Click here: <a href="' . htmlspecialchars($uuid, ENT_QUOTES) . '">'
                    . htmlspecialchars($uuid, ENT_QUOTES) . '</a><br>uuid: '
                    . htmlspecialchars($uuid, ENT_QUOTES) . '</body>';
                throw new \RuntimeException('need verify: ' . "\n" . $html);
            }
            $url = self::API_URL . '/family/manage/qrcodeLoginResult.action';
            $res = $this->appRequest($url, 'GET', ['uuid' => $tempUuid]);
            $accessToken = (string) ($res['json']['accessToken'] ?? '');
            if ($accessToken === '') {
                throw new \RuntimeException('E189AccessToken is empty');
            }
            $this->accessToken = $accessToken;
            $this->persistAddition(['access_token' => $accessToken]);
            unset($state['temp_uuid']);
            Cloud189Crypto::stateSave($this->stateKey, $state);
        }
        $this->loginFamilyMerge();
        $this->persistAddition(['access_token' => $this->accessToken]);
    }

    private function loginFamilyMerge(): void
    {
        $url = self::API_URL . '/family/manage/loginFamilyMerge.action';
        $res = $this->appRequest($url, 'GET', ['e189AccessToken' => $this->accessToken]);
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('login failed: invalid response');
        }
        if (isset($json['res_code']) && (int) $json['res_code'] !== 0) {
            throw new \RuntimeException((string) ($json['res_message'] ?? 'login failed'));
        }
        $this->tokenInfo = $json;
    }

    private function refreshSession(): void
    {
        $url = self::API_URL . '/family/manage/loginFamilyMerge.action';
        $res = $this->appRequest($url, 'GET', ['e189AccessToken' => $this->accessToken]);
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('refresh session failed');
        }
        if (isset($json['res_code']) && (int) $json['res_code'] !== 0) {
            throw new \RuntimeException((string) ($json['res_message'] ?? 'refresh session failed'));
        }
        $this->tokenInfo = $json;
    }

    private function isLogin(): bool
    {
        if ($this->tokenInfo === null) {
            return false;
        }
        try {
            $this->requestRaw(self::API_URL . '/getUserInfo.action', 'GET', false);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    // ------------------------------------------------------------------
    // Path resolution / raw files
    // ------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $fileId, bool $isFamily): array
    {
        $fullUrl = self::API_URL . ($isFamily ? '/family/file' : '') . '/listFiles.action';
        $pageSize = 130;
        $out = [];
        for ($pageNum = 1; $pageNum <= 10000; $pageNum++) {
            $query = [
                'folderId' => $fileId,
                'fileType' => '0',
                'mediaAttr' => '0',
                'iconOption' => '5',
                'pageNum' => (string) $pageNum,
                'pageSize' => (string) $pageSize,
            ];
            if ($isFamily) {
                $query['familyId'] = $this->familyId;
                $query['orderBy'] = self::toFamilyOrderBy($this->orderBy);
                $query['descending'] = self::toDesc($this->orderDirection);
            } else {
                $query['recursive'] = '0';
                $query['orderBy'] = $this->orderBy;
                $query['descending'] = self::toDesc($this->orderDirection);
            }
            $json = $this->requestRaw($fullUrl, 'GET', $isFamily, $query)['json'] ?? [];
            $ao = is_array($json['fileListAO'] ?? null) ? $json['fileListAO'] : [];
            if ((int) ($ao['count'] ?? 0) === 0) {
                break;
            }
            $folders = is_array($ao['folderList'] ?? null) ? $ao['folderList'] : [];
            $files = is_array($ao['fileList'] ?? null) ? $ao['fileList'] : [];
            foreach ($folders as $folder) {
                if (!is_array($folder)) {
                    continue;
                }
                $ts = Cloud189Crypto::parseTime($folder['lastOpTime'] ?? '');
                $created = Cloud189Crypto::parseTime($folder['createDate'] ?? '');
                $out[] = [
                    'id' => (string) ($folder['id'] ?? ''),
                    'name' => (string) ($folder['name'] ?? ''),
                    'isDir' => true,
                    'size' => 0,
                    'modified' => $ts,
                    'created' => $created,
                    'thumb' => '',
                    'md5' => '',
                ];
            }
            foreach ($files as $file) {
                if (!is_array($file)) {
                    continue;
                }
                $ts = Cloud189Crypto::parseTime($file['lastOpTime'] ?? '');
                $created = Cloud189Crypto::parseTime($file['createDate'] ?? '');
                $out[] = [
                    'id' => (string) ($file['id'] ?? ''),
                    'name' => (string) ($file['name'] ?? ''),
                    'isDir' => false,
                    'size' => (int) ($file['size'] ?? 0),
                    'modified' => $ts,
                    'created' => $created,
                    'thumb' => (string) ($file['icon']['smallUrl'] ?? ''),
                    'md5' => (string) ($file['md5'] ?? ''),
                ];
            }
            if (count($folders) + count($files) < $pageSize) {
                break;
            }
        }
        return $out;
    }

    private function resolveDirId(string $path): string
    {
        $path = Path::fixAndClean($path);
        if ($path === '/') {
            return $this->rootId;
        }
        $cur = $this->rootId;
        $isFamily = $this->isFamily();
        foreach (explode('/', trim($path, '/')) as $segment) {
            if ($segment === '') {
                continue;
            }
            $found = null;
            foreach ($this->getFiles($cur, $isFamily) as $entry) {
                if ($entry['isDir'] && $entry['name'] === $segment) {
                    $found = $entry;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found: ' . $path);
            }
            $cur = $found['id'];
        }
        return $cur;
    }

    /** @return array<string,mixed> */
    private function resolveEntry(string $path): array
    {
        $path = Path::fixAndClean($path);
        if ($path === '/') {
            return [
                'id' => $this->rootId,
                'name' => '',
                'isDir' => true,
                'size' => 0,
                'modified' => 0,
                'created' => 0,
                'thumb' => '',
                'md5' => '',
                'parentId' => '',
            ];
        }
        $parent = Path::dir($path);
        $base = Path::base($path);
        $parentId = $this->resolveDirId($parent);
        foreach ($this->getFiles($parentId, $this->isFamily()) as $entry) {
            if ($entry['name'] === $base) {
                $entry['parentId'] = $parentId;
                return $entry;
            }
        }
        throw new \RuntimeException('object not found: ' . $path);
    }

    /** @param array<string,mixed> $entry */
    private function entryToObj(array $entry, string $path): Obj
    {
        if (!empty($entry['isDir'])) {
            $obj = Obj::dir((string) $entry['name'], (int) $entry['modified'], (int) $entry['created']);
        } else {
            $obj = Obj::file((string) $entry['name'], (int) $entry['size'], (int) $entry['modified'], (int) $entry['created']);
        }
        $obj->id = (string) $entry['id'];
        $obj->path = $path;
        $obj->thumb = (string) $entry['thumb'];
        if (!empty($entry['md5'])) {
            $obj->hashInfo = ['md5' => (string) $entry['md5']];
        }
        return $obj;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean($dir);
        $folderId = $this->resolveDirId($dir);
        $out = [];
        foreach ($this->getFiles($folderId, $this->isFamily()) as $entry) {
            $out[] = $this->entryToObj($entry, Path::join($dir, (string) $entry['name']));
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean($path);
        if ($path === '/') {
            $obj = Obj::dir('root');
            $obj->id = $this->rootId;
            $obj->path = '/';
            return $obj;
        }
        $entry = $this->resolveEntry($path);
        return $this->entryToObj($entry, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id;
        if ($id === '') {
            $id = (string) ($this->resolveEntry($path)['id'] ?? '');
        }
        $isFamily = $this->isFamily();
        $fullUrl = self::API_URL . ($isFamily ? '/family/file' : '') . '/getFileDownloadUrl.action';
        $query = ['fileId' => $id];
        if ($isFamily) {
            $query['familyId'] = $this->familyId;
        } else {
            $query['dt'] = '3';
            $query['flag'] = '1';
        }
        $json = $this->requestRaw($fullUrl, 'GET', $isFamily, $query)['json'] ?? [];
        $url = (string) ($json['fileDownloadUrl'] ?? '');
        $url = str_replace('&amp;', '&', $url);
        $pos = strpos($url, 'http://');
        if ($pos !== false) {
            $url = substr_replace($url, 'https://', $pos, 7);
        }
        $res = $this->http->request('GET', $url, [
            'follow' => false,
            'headers' => ['User-Agent' => Cloud189Http::BASE_UA],
            'cookies' => false,
            'timeout' => 30,
        ]);
        if ($res['status'] === 302) {
            $loc = (string) ($res['headers']['location'] ?? '');
            if ($loc !== '') {
                $url = $loc;
            }
        }
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => ['User-Agent' => Cloud189Http::BASE_UA],
            'contentLength' => $file->size,
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $isFamily = $this->isFamily();
        $parentId = $this->resolveDirId($parentDir);
        $fullUrl = self::API_URL . ($isFamily ? '/family/file' : '') . '/createFolder.action';
        $query = [
            'folderName' => $name,
            'relativePath' => '',
        ];
        if ($isFamily) {
            $query['familyId'] = $this->familyId;
            $query['parentId'] = $parentId;
        } else {
            $query['parentFolderId'] = $parentId;
        }
        $this->requestRaw($fullUrl, 'POST', $isFamily, $query);
    }

    public function rename(string $path, string $newName): void
    {
        $entry = $this->resolveEntry($path);
        $isFamily = $this->isFamily();
        $fullUrl = self::API_URL;
        $method = 'POST';
        $query = [];
        if ($isFamily) {
            $fullUrl .= '/family/file';
            $method = 'GET';
            $query['familyId'] = $this->familyId;
        }
        if (!empty($entry['isDir'])) {
            $fullUrl .= '/renameFolder.action';
            $query['folderId'] = (string) $entry['id'];
            $query['destFolderName'] = $newName;
        } else {
            $fullUrl .= '/renameFile.action';
            $query['fileId'] = (string) $entry['id'];
            $query['destFileName'] = $newName;
        }
        $this->requestRaw($fullUrl, $method, $isFamily, $query);
    }

    /**
     * @param array<string,mixed> $other
     * @param array<int,array<string,mixed>> $taskInfos
     * @return array<string,mixed>
     */
    private function createBatchTask(string $type, string $familyID, string $targetFolderId, array $other, array $taskInfos): array
    {
        $form = [
            'type' => $type,
            'taskInfos' => (string) json_encode($taskInfos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        if ($targetFolderId !== '') {
            $form['targetFolderId'] = $targetFolderId;
        }
        if ($familyID !== '') {
            $form['familyId'] = $familyID;
        }
        foreach ($other as $k => $v) {
            $form[$k] = $v;
        }
        $json = $this->requestRaw(self::API_URL . '/batch/createBatchTask.action', 'POST', $familyID !== '', [], $form)['json'] ?? [];
        return $json;
    }

    /** @return array<string,mixed> */
    private function checkBatchTask(string $type, string $taskId): array
    {
        $json = $this->requestRaw(self::API_URL . '/batch/checkBatchTask.action', 'POST', false, [], [
            'type' => $type,
            'taskId' => $taskId,
        ])['json'] ?? [];
        return $json;
    }

    private function waitBatchTask(string $type, string $taskId, int $sleepMicros): void
    {
        for ($i = 0; $i < 600; $i++) {
            $state = $this->checkBatchTask($type, $taskId);
            $status = (int) ($state['taskStatus'] ?? 0);
            if ($status === 2) {
                throw new \RuntimeException('there is a conflict with the target object');
            }
            if ($status === 4) {
                return;
            }
            usleep($sleepMicros);
        }
        throw new \RuntimeException('wait batch task timeout');
    }

    /** @param array<string,mixed> $entry */
    private function batchInfo(array $entry): array
    {
        return [
            'fileId' => (string) $entry['id'],
            'fileName' => (string) $entry['name'],
            'isFolder' => !empty($entry['isDir']) ? 1 : 0,
        ];
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean($srcPath);
        $dstDir = Path::fixAndClean($dstDir);
        $entry = $this->resolveEntry($srcPath);
        $dstId = $this->resolveDirId($dstDir);
        $isFamily = $this->isFamily();
        $other = ['targetFileName' => Path::base($dstDir)];
        $resp = $this->createBatchTask('MOVE', $isFamily ? $this->familyId : '', $dstId, $other, [$this->batchInfo($entry)]);
        $taskId = (string) ($resp['taskId'] ?? '');
        if ($taskId !== '') {
            $this->waitBatchTask('MOVE', $taskId, 400000);
        }
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean($srcPath);
        $dstDir = Path::fixAndClean($dstDir);
        $entry = $this->resolveEntry($srcPath);
        $dstId = $this->resolveDirId($dstDir);
        $isFamily = $this->isFamily();
        $other = ['targetFileName' => Path::base($dstDir)];
        $resp = $this->createBatchTask('COPY', $isFamily ? $this->familyId : '', $dstId, $other, [$this->batchInfo($entry)]);
        $taskId = (string) ($resp['taskId'] ?? '');
        if ($taskId !== '') {
            $this->waitBatchTask('COPY', $taskId, 1000000);
        }
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $path = Path::fixAndClean($path);
        $entry = $this->resolveEntry($path);
        if ($isDir) {
            $entry['isDir'] = true;
        }
        $isFamily = $this->isFamily();
        $resp = $this->createBatchTask('DELETE', $isFamily ? $this->familyId : '', '', [], [$this->batchInfo($entry)]);
        $taskId = (string) ($resp['taskId'] ?? '');
        if ($taskId !== '') {
            $this->waitBatchTask('DELETE', $taskId, 200000);
        }
    }

    // ------------------------------------------------------------------
    // Upload
    // ------------------------------------------------------------------

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstDir = Path::fixAndClean($dstDir);
        $targetPath = Path::fixAndClean(Path::join($dstDir, $name));
        $isFamily = $this->isFamily();
        $parentId = $this->resolveDirId($dstDir);
        if ($this->rapidUpload) {
            try {
                $this->rapidUploadFile($sourceFile, $name, $parentId, $isFamily, true);
                $size = (int) filesize($sourceFile);
                $md5 = (string) md5_file($sourceFile);
                if ($size >= 0 && $md5 !== '') {
                    UploadCheckpoint::forUpload('189cloud_tv', $this->storage, $targetPath, $size, $md5)->delete();
                }
                return;
            } catch (\Throwable) {
            }
        }
        $this->oldUpload($sourceFile, $name, $parentId, $isFamily, true, $targetPath);
    }

    private function rapidUploadFile(string $sourceFile, string $name, string $parentId, bool $isFamily, bool $overwrite): void
    {
        $md5 = (string) md5_file($sourceFile);
        if (strlen($md5) < 32) {
            throw new \RuntimeException('invalid hash');
        }
        $size = (string) filesize($sourceFile);
        $info = $this->oldUploadCreate($parentId, $md5, $name, $size, $isFamily);
        if ((int) ($info['fileDataExists'] ?? 0) !== 1) {
            throw new \RuntimeException('rapid upload fail');
        }
        $this->oldUploadCommit((string) $info['fileCommitUrl'], (string) $info['uploadFileId'], $isFamily, $overwrite);
    }

    private function oldUpload(string $sourceFile, string $name, string $parentId, bool $isFamily, bool $overwrite, string $targetPath = ''): void
    {
        $md5 = (string) md5_file($sourceFile);
        $fileSize = (int) filesize($sourceFile);
        if ($targetPath === '') {
            $targetPath = Path::fixAndClean(Path::join('/', $name));
        }
        $checkpoint = UploadCheckpoint::forUpload('189cloud_tv', $this->storage, $targetPath, $fileSize, $md5);
        $saved = $checkpoint->load();
        $statusUrl = self::API_URL . ($isFamily ? '/family/file/getFamilyFileStatus.action' : '/getUploadFileStatus.action');
        for ($outer = 1; $outer <= 2; $outer++) {
            $resumed = false;
            $info = [];
            if ($outer === 1 && is_array($saved)) {
                $candidate = trim((string) ($saved['upload_file_id'] ?? ''));
                $valid = $candidate !== ''
                    && (string) ($saved['upload_kind'] ?? 'old') === 'old'
                    && (int) ($saved['file_size'] ?? -1) === $fileSize
                    && !UploadCheckpoint::isSessionExpired($saved);
                if ($valid) {
                    $resumed = true;
                    $info = [
                        'uploadFileId' => $candidate,
                        'fileUploadUrl' => (string) ($saved['file_upload_url'] ?? ''),
                        'fileCommitUrl' => (string) ($saved['file_commit_url'] ?? ''),
                        'fileDataExists' => 0,
                    ];
                } else {
                    $checkpoint->delete();
                }
            }
            try {
                if (!$resumed) {
                    $info = $this->oldUploadCreate($parentId, $md5, $name, (string) $fileSize, $isFamily);
                }
                $status = [
                    'uploadFileId' => (string) ($info['uploadFileId'] ?? ''),
                    'fileUploadUrl' => (string) ($info['fileUploadUrl'] ?? ''),
                    'fileCommitUrl' => (string) ($info['fileCommitUrl'] ?? ''),
                    'fileDataExists' => (int) ($info['fileDataExists'] ?? 0),
                    'dataSize' => 0,
                    'size' => 0,
                ];
                if ($resumed) {
                    $query = [
                        'uploadFileId' => $status['uploadFileId'],
                        'resumePolicy' => '1',
                    ];
                    if ($isFamily) {
                        $query['familyId'] = $this->familyId;
                    }
                    $json = $this->requestRaw($statusUrl, 'GET', $isFamily, $query)['json'] ?? [];
                    if (!is_array($json) || ((string) ($json['uploadFileId'] ?? '') === ''
                        && !array_key_exists('dataSize', $json)
                        && !array_key_exists('fileDataExists', $json))) {
                        throw new \RuntimeException('stale 189 upload session');
                    }
                    foreach (['uploadFileId', 'fileUploadUrl', 'fileCommitUrl', 'fileDataExists', 'dataSize', 'size'] as $k) {
                        if (array_key_exists($k, $json)) {
                            $status[$k] = $json[$k];
                        }
                    }
                    $status['uploadFileId'] = (string) $status['uploadFileId'];
                    $status['fileDataExists'] = (int) $status['fileDataExists'];
                    $status['dataSize'] = (int) $status['dataSize'];
                    $status['size'] = (int) $status['size'];
                }
                $checkpoint->save([
                    'upload_kind' => 'old',
                    'upload_file_id' => $status['uploadFileId'],
                    'file_upload_url' => $status['fileUploadUrl'],
                    'file_commit_url' => $status['fileCommitUrl'],
                    'file_size' => $fileSize,
                    'offset' => $status['dataSize'] + $status['size'],
                    'done_parts' => [],
                ]);
                $offset = $status['dataSize'] + $status['size'];
                $guard = 0;
                $stalled = 0;
                $lastOffset = $offset;
                while ($offset < $fileSize && $status['fileDataExists'] !== 1) {
                    if (++$guard > 10000) {
                        throw new \RuntimeException('189 upload stalled');
                    }
                    $headers = [
                        'ResumePolicy' => '1',
                        'Expect' => '100-continue',
                    ];
                    if ($isFamily) {
                        $headers['FamilyId'] = $this->familyId;
                        $headers['UploadFileId'] = (string) $status['uploadFileId'];
                    } else {
                        $headers['Edrive-UploadFileId'] = (string) $status['uploadFileId'];
                    }
                    try {
                        $this->putUpload((string) $status['fileUploadUrl'], $headers, true, $isFamily, $sourceFile, $offset, max(0, $fileSize - $offset));
                    } catch (Cloud189RespError $e) {
                        if ($e->apiCode !== 'InputStreamReadError') {
                            throw $e;
                        }
                    } catch (\RuntimeException $e) {
                        if (!str_contains($e->getMessage(), 'put fail,err:')) {
                            throw $e;
                        }
                    }
                    $query = [
                        'uploadFileId' => (string) $status['uploadFileId'],
                        'resumePolicy' => '1',
                    ];
                    if ($isFamily) {
                        $query['familyId'] = $this->familyId;
                    }
                    $json = $this->requestRaw($statusUrl, 'GET', $isFamily, $query)['json'] ?? [];
                    foreach (['uploadFileId', 'fileUploadUrl', 'fileCommitUrl', 'fileDataExists', 'dataSize', 'size'] as $k) {
                        if (array_key_exists($k, $json)) {
                            $status[$k] = $json[$k];
                        }
                    }
                    $status['dataSize'] = (int) $status['dataSize'];
                    $status['size'] = (int) $status['size'];
                    $status['fileDataExists'] = (int) $status['fileDataExists'];
                    $offset = $status['dataSize'] + $status['size'];
                    if ($offset <= $lastOffset) {
                        $stalled++;
                        if ($stalled >= 3) {
                            throw new \RuntimeException('189 upload stalled');
                        }
                    } else {
                        $stalled = 0;
                    }
                    $lastOffset = $offset;
                    $checkpoint->save([
                        'upload_kind' => 'old',
                        'upload_file_id' => (string) $status['uploadFileId'],
                        'file_upload_url' => (string) $status['fileUploadUrl'],
                        'file_commit_url' => (string) $status['fileCommitUrl'],
                        'file_size' => $fileSize,
                        'offset' => $offset,
                        'done_parts' => [],
                    ]);
                }
                $this->oldUploadCommit((string) $status['fileCommitUrl'], (string) $status['uploadFileId'], $isFamily, $overwrite);
                $checkpoint->delete();
                return;
            } catch (\Throwable $e) {
                if ($resumed && $outer === 1) {
                    $checkpoint->delete();
                    $saved = null;
                    continue;
                }
                throw $e;
            }
        }
        throw new \RuntimeException('189 upload failed');
    }

    /**
     * @return array<string,mixed>
     */
    private function oldUploadCreate(string $parentID, string $fileMd5, string $fileName, string $fileSize, bool $isFamily): array
    {
        $fullUrl = self::API_URL . ($isFamily ? '/family/file/createFamilyFile.action' : '/createUploadFile.action');
        if ($isFamily) {
            $json = $this->requestRaw($fullUrl, 'POST', $isFamily, [
                'familyId' => $this->familyId,
                'parentId' => $parentID,
                'fileMd5' => $fileMd5,
                'fileName' => $fileName,
                'fileSize' => $fileSize,
                'resumePolicy' => '1',
            ])['json'] ?? [];
        } else {
            $json = $this->requestRaw($fullUrl, 'POST', $isFamily, [], [
                'parentFolderId' => $parentID,
                'fileName' => $fileName,
                'size' => $fileSize,
                'md5' => $fileMd5,
                'opertype' => '3',
                'flag' => '1',
                'resumePolicy' => '1',
                'isLog' => '0',
            ])['json'] ?? [];
        }
        return $json;
    }

    private function oldUploadCommit(string $fileCommitUrl, string $uploadFileId, bool $isFamily, bool $overwrite): void
    {
        if ($isFamily) {
            $headers = [
                'ResumePolicy' => '1',
                'UploadFileId' => $uploadFileId,
                'FamilyId' => $this->familyId,
            ];
            $this->requestRaw($fileCommitUrl, 'POST', $isFamily, [], null, 0, $headers);
        } else {
            $this->requestRaw($fileCommitUrl, 'POST', $isFamily, [], [
                'opertype' => $overwrite ? '3' : '1',
                'resumePolicy' => '1',
                'uploadFileId' => $uploadFileId,
                'isLog' => '0',
            ]);
        }
    }

    /**
     * Signed PUT upload used by the old upload flow (adds clientSuffix query params).
     * @param array<string,string> $headers
     */
    private function putUpload(string $url, array $headers, bool $sign, bool $isFamily, string $sourceFile, int $offset, int $length): void
    {
        $parts = parse_url($url);
        $existing = [];
        if (isset($parts['query']) && $parts['query'] !== '') {
            foreach (explode('&', (string) $parts['query']) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $kv = explode('=', $pair, 2);
                $existing[urldecode($kv[0])] = isset($kv[1]) ? urldecode($kv[1]) : '';
            }
        }
        $query = array_merge($existing, $this->clientSuffix());
        ksort($query);
        $base = $url;
        if (isset($parts['query'])) {
            $base = substr($url, 0, -(strlen($parts['query']) + 1));
        }
        $base = preg_replace('/\?$/', '', $base) ?? $base;
        $finalUrl = $base . '?' . http_build_query($query, '', '&');
        if ($sign) {
            $headers = array_merge($headers, $this->signatureHeader($url, 'PUT', $isFamily));
        }
        $res = $this->http->request('PUT', $finalUrl, [
            'headers' => $headers,
            'upload_file' => $sourceFile,
            'offset' => $offset,
            'length' => $length,
            'cookies' => false,
            'timeout' => 0,
        ]);
        $body = $res['body'];
        $parsed = Cloud189Crypto::parseError($body);
        if ($parsed['error'] !== null) {
            throw $parsed['error'];
        }
        if ($res['status'] !== 200) {
            throw new \RuntimeException('put fail,err:' . $body);
        }
    }

    // ------------------------------------------------------------------
    // Family / capacity
    // ------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    private function getFamilyInfoList(): array
    {
        $json = $this->requestRaw(self::API_URL . '/family/manage/getFamilyList.action', 'GET', true)['json'] ?? [];
        $list = $json['familyInfoResp'] ?? [];
        return is_array($list) ? $list : [];
    }

    private function getFamilyID(): string
    {
        $infos = $this->getFamilyInfoList();
        if (count($infos) === 0) {
            throw new \RuntimeException('cannot get automatically,please input family_id');
        }
        $loginName = (string) ($this->tokenInfo['loginName'] ?? '');
        foreach ($infos as $info) {
            if (!is_array($info)) {
                continue;
            }
            if (str_contains($loginName, (string) ($info['remarkName'] ?? ''))) {
                return (string) ($info['familyId'] ?? '');
            }
        }
        $first = $infos[0] ?? [];
        return is_array($first) ? (string) ($first['familyId'] ?? '') : '';
    }

    public function rapidHashAlgos(): array
    {
        return ['md5'];
    }

    public function rapidHashNeedsPieces(): bool
    {
        return false;
    }

    /** Port of drivers/189_tv/seed_rapid.go. */
    public function rapidUploadByHashes(string $dstDir, array $req, bool $overwrite = false): ?Obj
    {
        $name = (string) ($req['name'] ?? '');
        $size = (int) ($req['size'] ?? 0);
        $md5 = strtolower(trim((string) ($req['whole']['md5'] ?? '')));
        if (strlen($md5) < 32) {
            throw new \RuntimeException('unavailable hash: md5');
        }
        if ($name === '') {
            throw new \RuntimeException('invalid name');
        }
        $parentId = $this->resolveDirId(Path::fixAndClean($dstDir));
        $isFamily = $this->isFamily();
        $info = $this->oldUploadCreate($parentId, $md5, $name, (string) $size, $isFamily);
        if ((int) ($info['fileDataExists'] ?? 0) !== 1) {
            throw new \RuntimeException('rapid upload failed: the file does not exist in the cloud');
        }
        $this->oldUploadCommit((string) ($info['fileCommitUrl'] ?? ''), (string) ($info['uploadFileId'] ?? ''), $isFamily, $overwrite);
        $obj = Obj::file($name, $size, time());
        $obj->provider = '189CloudTV';
        return $obj;
    }

    public function details(): ?array
    {
        try {
            $json = $this->requestRaw(self::API_URL . '/portal/getUserSizeInfo.action', 'GET', false)['json'] ?? [];
        } catch (\Throwable) {
            return null;
        }
        if ($this->isFamily()) {
            $cap = is_array($json['familyCapacityInfo'] ?? null) ? $json['familyCapacityInfo'] : [];
        } else {
            $cap = is_array($json['cloudCapacityInfo'] ?? null) ? $json['cloudCapacityInfo'] : [];
        }
        $total = (int) ($cap['totalSize'] ?? 0);
        $used = (int) ($cap['usedSize'] ?? 0);
        return [
            'total_space' => $total,
            'used_space' => $used,
            'free_space' => max(0, $total - $used),
        ];
    }

    private static function toFamilyOrderBy(string $o): string
    {
        return match ($o) {
            'filename' => '1',
            'filesize' => '2',
            'lastOpTime' => '3',
            default => '1',
        };
    }

    private static function toDesc(string $o): string
    {
        return $o === 'desc' ? 'true' : 'false';
    }
}
