<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Port of drivers/189 (189Cloud, legacy "189 old" API).
 *
 * Implements password login (logbox RSA/AES), session-key refresh on
 * InvalidSessionKey, paginated listing, legacy download link resolution,
 * mkdir/rename/move/copy/remove via open batch APIs, old multi-part upload
 * with per-slice MD5 + AES/HMAC/RSA signed upload requests, optional CAS
 * torrent generation, and quota details.
 */
final class Cloud189Driver extends AbstractDriver
{
    private const WEB_URL = 'https://cloud.189.cn';
    private const UPLOAD_URL = 'https://upload.cloud.189.cn';
    private const DEFAULT_SLICE = 10485760;

    private Cloud189Http $http;
    private string $rootId = '-11';
    private string $username = '';
    private string $password = '';
    private string $cookie = '';
    private string $sessionKey = '';
    private string $rsaPubKey = '';
    private string $rsaPkId = '';
    private int $rsaExpire = 0;

    public static function info(): array
    {
        return self::metaInfo('189Cloud');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->http = new Cloud189Http();
        $this->username = $this->addStr('username');
        $this->password = $this->addStr('password');
        $this->cookie = trim($this->addStr('cookie'));
        $root = trim($this->addStr('root_folder_id'));
        $this->rootId = ($root === '' || $root === '0') ? '-11' : $root;
        if ($this->cookie !== '') {
            foreach (explode(';', $this->cookie) as $pair) {
                $pos = strpos($pair, '=');
                if ($pos === false) {
                    continue;
                }
                $k = trim(substr($pair, 0, $pos));
                $v = trim(substr($pair, $pos + 1));
                if ($k !== '') {
                    $this->http->setCookie($k, $v, 'cloud.189.cn', '/', false);
                }
            }
        }
        $this->newLogin();
    }

    // ------------------------------------------------------------------
    // Login / auth
    // ------------------------------------------------------------------

    private function persistCookies(): void
    {
        $pairs = [];
        foreach ($this->http->cookies() as $c) {
            $name = (string) ($c['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $pairs[$name] = $name . '=' . (string) ($c['value'] ?? '');
        }
        if ($pairs === []) {
            return;
        }
        $cookie = implode('; ', $pairs);
        if ($cookie !== $this->cookie) {
            $this->cookie = $cookie;
            $this->persistAddition(['cookie' => $cookie]);
        }
    }

    private function newLogin(bool $retried = false): void
    {
        $url = self::WEB_URL . '/api/portal/loginUrl.action?redirectURL=https%3A%2F%2Fcloud.189.cn%2Fmain.action';
        $res = $this->http->request('GET', $url, [
            'headers' => [
                'Referer' => 'https://cloud.189.cn/',
                'Accept' => 'application/json;charset=UTF-8',
            ],
            'timeout' => 30,
        ]);
        $finalUrl = $res['finalUrl'];
        $parts = parse_url($finalUrl);
        $path = $parts['path'] ?? '';
        if ($path === '/web/main') {
            $this->persistCookies();
            return;
        }
        parse_str($parts['query'] ?? '', $q);
        $lt = (string) ($q['lt'] ?? '');
        $reqId = (string) ($q['reqId'] ?? '');
        $appId = (string) ($q['appId'] ?? '');
        if ($lt === '' || $reqId === '' || $appId === '') {
            if ($retried) {
                throw new \RuntimeException('189 login failed: missing lt/reqId/appId in redirect');
            }
            // Retry once after clearing cookies (mirrors upstream tolerance for transient redirects).
            $this->http->clearCookies();
            $this->newLogin(true);
            return;
        }
        $headers = [
            'lt' => $lt,
            'reqid' => $reqId,
            'referer' => $finalUrl,
            'origin' => 'https://open.e.189.cn',
        ];
        $res = $this->http->request('POST', 'https://open.e.189.cn/api/logbox/oauth2/appConf.do', [
            'headers' => $headers,
            'form' => [
                'version' => '2.0',
                'appKey' => $appId,
            ],
        ]);
        $appConf = $res['json'];
        if (!is_array($appConf) || (string) ($appConf['result'] ?? '') !== '0') {
            throw new \RuntimeException((string) ($appConf['msg'] ?? 'get appConf error'));
        }
        $res = $this->http->request('POST', 'https://open.e.189.cn/api/logbox/config/encryptConf.do', [
            'headers' => $headers,
            'form' => ['appId' => $appId],
        ]);
        $encryptConf = $res['json'];
        if (!is_array($encryptConf) || (int) ($encryptConf['result'] ?? -1) !== 0) {
            throw new \RuntimeException('get EncryptConf error:' . $res['body']);
        }
        $pre = (string) ($encryptConf['data']['pre'] ?? '');
        $pubKey = (string) ($encryptConf['data']['pubKey'] ?? '');
        $data = $appConf['data'] ?? [];
        $appConfData = [
            'accountType' => (string) ($data['accountType'] ?? ''),
            'returnUrl' => (string) ($data['returnUrl'] ?? ''),
            'mailSuffix' => (string) ($data['mailSuffix'] ?? ''),
            'clientType' => (string) ($data['clientType'] ?? ''),
            'isOauth2' => !empty($data['isOauth2']) ? 'true' : 'false',
            'paramId' => (string) ($data['paramId'] ?? ''),
        ];
        $loginData = [
            'version' => 'v2.0',
            'apToken' => '',
            'appKey' => $appId,
            'accountType' => $appConfData['accountType'],
            'userName' => $pre . Cloud189Crypto::rsaEncodeLegacy($this->username, $pubKey, true),
            'epd' => $pre . Cloud189Crypto::rsaEncodeLegacy($this->password, $pubKey, true),
            'captchaType' => '',
            'validateCode' => '',
            'smsValidateCode' => '',
            'captchaToken' => '',
            'returnUrl' => $appConfData['returnUrl'],
            'mailSuffix' => $appConfData['mailSuffix'],
            'dynamicCheck' => 'FALSE',
            'clientType' => $appConfData['clientType'],
            'cb_SaveName' => '3',
            'isOauth2' => $appConfData['isOauth2'],
            'state' => '',
            'paramId' => $appConfData['paramId'],
        ];
        $res = $this->http->request('POST', 'https://open.e.189.cn/api/logbox/oauth2/loginSubmit.do', [
            'headers' => $headers,
            'form' => $loginData,
        ]);
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('189 login failed: invalid response');
        }
        if ((int) ($json['result'] ?? -1) !== 0) {
            throw new \RuntimeException((string) ($json['msg'] ?? '189 login failed'));
        }
        $this->persistCookies();
    }

    private function getResKey(): array
    {
        $now = Cloud189Crypto::timestampMs();
        if ($this->rsaExpire > $now && $this->rsaPubKey !== '') {
            return [$this->rsaPubKey, $this->rsaPkId];
        }
        $json = $this->request('https://cloud.189.cn/api/security/generateRsaKey.action', 'GET');
        $pubKey = (string) ($json['pubKey'] ?? '');
        $pkId = (string) ($json['pkId'] ?? '');
        $this->rsaPubKey = $pubKey;
        $this->rsaPkId = $pkId;
        $this->rsaExpire = (int) ($json['expire'] ?? 0);
        return [$pubKey, $pkId];
    }

    private function getSessionKey(): string
    {
        $json = $this->request('https://cloud.189.cn/v2/getUserBriefInfo.action', 'GET');
        return (string) ($json['sessionKey'] ?? '');
    }

    /**
     * Signed upload API request (GET with encrypted params + HMAC signature).
     * @param array<string,string> $form
     * @return array<string,mixed>
     */
    private function uploadRequest(string $uri, array $form): array
    {
        $c = (string) Cloud189Crypto::timestampMs();
        $r = Cloud189Crypto::randomTemplate('xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx');
        $l = Cloud189Crypto::randomTemplate('xxxxxxxxxxxx4xxxyxxxxxxxxxxxxxxx');
        $randFloat = random_int(0, 999999) / 1000000.0;
        $l = substr($l, 0, 16 + (int) (16 * $randFloat));
        ksort($form);
        $pairs = [];
        foreach ($form as $k => $v) {
            $pairs[] = $k . '=' . $v;
        }
        $e = implode('&', $pairs);
        $data = Cloud189Crypto::aesEcbRaw($e, substr($l, 0, 16));
        $h = bin2hex($data);
        $signature = Cloud189Crypto::hmacSha1Hex(
            sprintf('SessionKey=%s&Operate=GET&RequestURI=%s&Date=%s&params=%s', $this->sessionKey, $uri, $c, $h),
            $l
        );
        [$pubKey, $pkId] = $this->getResKey();
        $b = base64_encode(Cloud189Crypto::rsaEncryptRaw($l, $pubKey));
        $res = $this->http->request('GET', self::UPLOAD_URL . $uri . '?params=' . $h, [
            'headers' => [
                'accept' => 'application/json;charset=UTF-8',
                'SessionKey' => $this->sessionKey,
                'Signature' => $signature,
                'X-Request-Date' => $c,
                'X-Request-ID' => $r,
                'EncryptionText' => $b,
                'PkId' => $pkId,
            ],
            'timeout' => 120,
        ]);
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException($uri . '---invalid response');
        }
        if ((string) ($json['code'] ?? '') !== 'SUCCESS') {
            throw new \RuntimeException($uri . '---' . (string) ($json['msg'] ?? ''));
        }
        return $json;
    }

    // ------------------------------------------------------------------
    // Request wrapper
    // ------------------------------------------------------------------

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed>|null $form
     * @return array<string,mixed>
     */
    private function request(string $url, string $method = 'GET', array $query = [], ?array $form = null, bool $retried = false): array
    {
        $q = array_merge(['noCache' => Cloud189Crypto::randomNoCache()], $query);
        $opts = [
            'query' => $q,
            'headers' => [
                'Referer' => 'https://cloud.189.cn/',
                'Accept' => 'application/json;charset=UTF-8',
            ],
            'timeout' => 60,
        ];
        if ($form !== null) {
            $opts['form'] = $form;
        }
        $res = $this->http->request($method, $url, $opts);
        $body = $res['body'];
        $json = $res['json'];
        if (!is_array($json)) {
            $json = Cloud189Crypto::decodeJson($body) ?? [];
        }
        $errorCode = (string) ($json['errorCode'] ?? '');
        if ($errorCode === '' && isset($json['code']) && (string) $json['code'] === 'InvalidSessionKey') {
            $errorCode = 'InvalidSessionKey';
        }
        if ($errorCode === 'InvalidSessionKey' && !$retried) {
            $this->newLogin();
            return $this->request($url, $method, $query, $form, true);
        }
        if (array_key_exists('res_code', $json) && $json['res_code'] !== null) {
            $rc = $json['res_code'];
            $bad = is_int($rc) || is_float($rc) ? ((int) $rc !== 0) : ((string) $rc !== '' && (string) $rc !== '0');
            if ($bad) {
                throw new \RuntimeException((string) ($json['res_message'] ?? ('res_code: ' . (string) $rc)));
            }
        }
        if ($res['status'] >= 400 && $errorCode === '') {
            throw new \RuntimeException('request failed, status: ' . $res['status'] . ', body: ' . mb_substr($body, 0, 300));
        }
        return $json;
    }

    // ------------------------------------------------------------------
    // Path resolution / objects
    // ------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $fileId): array
    {
        $out = [];
        for ($pageNum = 1; $pageNum <= 10000; $pageNum++) {
            $json = $this->request('https://cloud.189.cn/api/open/file/listFiles.action', 'GET', [
                'pageSize' => '60',
                'pageNum' => (string) $pageNum,
                'mediaType' => '0',
                'folderId' => $fileId,
                'iconOption' => '5',
                'orderBy' => 'lastOpTime',
                'descending' => 'true',
            ]);
            $ao = is_array($json['fileListAO'] ?? null) ? $json['fileListAO'] : [];
            if ((int) ($ao['count'] ?? 0) === 0) {
                break;
            }
            foreach ((array) ($ao['folderList'] ?? []) as $folder) {
                if (!is_array($folder)) {
                    continue;
                }
                $ts = Cloud189Crypto::parseTime($folder['lastOpTime'] ?? '');
                $out[] = [
                    'id' => (string) ($folder['id'] ?? ''),
                    'name' => (string) ($folder['name'] ?? ''),
                    'isDir' => true,
                    'size' => 0,
                    'modified' => $ts,
                    'created' => $ts,
                    'thumb' => '',
                    'md5' => '',
                ];
            }
            foreach ((array) ($ao['fileList'] ?? []) as $file) {
                if (!is_array($file)) {
                    continue;
                }
                $ts = Cloud189Crypto::parseTime($file['lastOpTime'] ?? '');
                $out[] = [
                    'id' => (string) ($file['id'] ?? ''),
                    'name' => (string) ($file['name'] ?? ''),
                    'isDir' => false,
                    'size' => (int) ($file['size'] ?? 0),
                    'modified' => $ts,
                    'created' => $ts,
                    'thumb' => (string) ($file['icon']['smallUrl'] ?? ''),
                    'md5' => (string) ($file['md5'] ?? ''),
                ];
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
        foreach (explode('/', trim($path, '/')) as $segment) {
            if ($segment === '') {
                continue;
            }
            $found = null;
            foreach ($this->getFiles($cur) as $entry) {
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
        foreach ($this->getFiles($parentId) as $entry) {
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
        foreach ($this->getFiles($folderId) as $entry) {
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
        $json = $this->request('https://cloud.189.cn/api/portal/getFileInfo.action', 'GET', ['fileId' => $id]);
        $downloadUrl = (string) ($json['downloadUrl'] ?? '');
        $firstUrl = 'https:' . $downloadUrl;
        $res = $this->http->request('GET', $firstUrl, [
            'follow' => false,
            'headers' => ['User-Agent' => Cloud189Http::BASE_UA],
            'cookies' => false,
            'timeout' => 30,
        ]);
        if ($res['status'] === 302) {
            $linkUrl = (string) ($res['headers']['location'] ?? '');
            if ($linkUrl !== '') {
                try {
                    $this->http->request('GET', $linkUrl, [
                        'headers' => ['User-Agent' => Cloud189Http::BASE_UA],
                        'cookies' => false,
                        'timeout' => 30,
                    ]);
                } catch (\Throwable) {
                }
            }
        } else {
            $linkUrl = $downloadUrl;
        }
        $pos = strpos($linkUrl, 'http://');
        if ($pos !== false) {
            $linkUrl = substr_replace($linkUrl, 'https://', $pos, 7);
        }
        return ['kind' => 'redirect', 'url' => $linkUrl];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveDirId($parentDir);
        $this->request('https://cloud.189.cn/api/open/file/createFolder.action', 'POST', [], [
            'parentFolderId' => $parentId,
            'folderName' => $name,
        ]);
    }

    public function rename(string $path, string $newName): void
    {
        $entry = $this->resolveEntry($path);
        $isDir = !empty($entry['isDir']);
        $url = $isDir
            ? 'https://cloud.189.cn/api/open/file/renameFolder.action'
            : 'https://cloud.189.cn/api/open/file/renameFile.action';
        $idKey = $isDir ? 'folderId' : 'fileId';
        $nameKey = $isDir ? 'destFolderName' : 'destFileName';
        $this->request($url, 'POST', [], [
            $idKey => (string) $entry['id'],
            $nameKey => $newName,
        ]);
    }

    /** @param array<string,mixed> $entry */
    private function createBatch(string $type, string $targetFolderId, array $entry): void
    {
        $taskInfos = [[
            'fileId' => (string) $entry['id'],
            'fileName' => (string) $entry['name'],
            'isFolder' => !empty($entry['isDir']) ? 1 : 0,
        ]];
        $json = $this->request('https://cloud.189.cn/api/open/batch/createBatchTask.action', 'POST', [], [
            'type' => $type,
            'targetFolderId' => $targetFolderId,
            'taskInfos' => (string) json_encode($taskInfos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $taskId = (string) ($json['taskId'] ?? '');
        if ($taskId !== '' && in_array($type, ['MOVE', 'COPY'], true)) {
            for ($i = 0; $i < 60; $i++) {
                try {
                    $state = $this->request('https://cloud.189.cn/api/open/batch/checkBatchTask.action', 'POST', [], [
                        'type' => $type,
                        'taskId' => $taskId,
                    ]);
                } catch (\Throwable) {
                    break;
                }
                $status = (int) ($state['taskStatus'] ?? 0);
                if ($status === 4) {
                    break;
                }
                if ($status === 2) {
                    throw new \RuntimeException('there is a conflict with the target object');
                }
                usleep(400000);
            }
        }
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean($srcPath);
        $dstDir = Path::fixAndClean($dstDir);
        $entry = $this->resolveEntry($srcPath);
        $dstId = $this->resolveDirId($dstDir);
        $this->createBatch('MOVE', $dstId, $entry);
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
        $this->createBatch('COPY', $dstId, $entry);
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
        $taskInfos = [[
            'fileId' => (string) $entry['id'],
            'fileName' => (string) $entry['name'],
            'isFolder' => !empty($entry['isDir']) ? 1 : 0,
        ]];
        $this->request('https://cloud.189.cn/api/open/batch/createBatchTask.action', 'POST', [], [
            'type' => 'DELETE',
            'targetFolderId' => '',
            'taskInfos' => (string) json_encode($taskInfos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstId = $this->resolveDirId($dstDir);
        $this->newUpload($sourceFile, $name, $dstId);
    }

    private function newUpload(string $sourceFile, string $name, string $dstDirId): void
    {
        $this->sessionKey = $this->getSessionKey();
        $fileSize = (int) filesize($sourceFile);
        $slice = self::DEFAULT_SLICE;
        $count = $fileSize > 0 ? (int) ceil($fileSize / $slice) : 0;

        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        $fullCtx = hash_init('md5');
        $md5s = [];
        $pieceSha1 = '';
        $first = true;
        try {
            while (!feof($fh)) {
                $chunk = fread($fh, $slice);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $first = false;
                hash_update($fullCtx, $chunk);
                $md5s[] = strtoupper(md5($chunk));
                $pieceSha1 .= sha1($chunk, true);
            }
        } finally {
            fclose($fh);
        }
        if ($first) {
            $md5s[] = strtoupper(md5(''));
        }
        $fileMd5Hex = hash_final($fullCtx);
        $sliceMd5Hex = ($fileSize > $slice && count($md5s) > 0)
            ? md5(implode("\n", $md5s))
            : $fileMd5Hex;

        $init = $this->uploadRequest('/person/initMultiUpload', [
            'parentFolderId' => $dstDirId,
            'fileName' => urlencode($name),
            'fileSize' => (string) $fileSize,
            'sliceSize' => (string) $slice,
            'fileMd5' => $fileMd5Hex,
            'sliceMd5' => $sliceMd5Hex,
        ]);
        $data = is_array($init['data'] ?? null) ? $init['data'] : [];
        $uploadFileId = (string) ($data['uploadFileId'] ?? '');
        $fileDataExists = (int) ($data['fileDataExists'] ?? 0);
        if ($fileDataExists === 1) {
            $this->uploadRequest('/person/commitMultiUploadFile', [
                'uploadFileId' => $uploadFileId,
                'fileMd5' => $fileMd5Hex,
                'sliceMd5' => $sliceMd5Hex,
                'lazyCheck' => '1',
                'opertype' => '3',
            ]);
            return;
        }

        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            for ($i = 1; $i <= $count; $i++) {
                $chunk = fread($fh, $slice);
                if ($chunk === false) {
                    throw new \RuntimeException('failed to read upload chunk');
                }
                $md5Raw = md5($chunk, true);
                $md5Base64 = base64_encode($md5Raw);
                $resp = $this->uploadRequest('/person/getMultiUploadUrls', [
                    'partInfo' => $i . '-' . $md5Base64,
                    'uploadFileId' => $uploadFileId,
                ]);
                $urls = is_array($resp['uploadUrls'] ?? null) ? $resp['uploadUrls'] : [];
                $uploadData = is_array($urls['partNumber_' . $i] ?? null) ? $urls['partNumber_' . $i] : null;
                if ($uploadData === null) {
                    throw new \RuntimeException('get upload url failed for part ' . $i);
                }
                $requestURL = (string) ($uploadData['requestURL'] ?? '');
                $requestHeader = rawurldecode((string) ($uploadData['requestHeader'] ?? ''));
                $headers = Cloud189Crypto::parseHeaderString($requestHeader);
                $this->http->request('PUT', $requestURL, [
                    'headers' => $headers,
                    'body' => $chunk,
                    'cookies' => false,
                    'timeout' => 300,
                ]);
            }
        } finally {
            fclose($fh);
        }

        $this->uploadRequest('/person/commitMultiUploadFile', [
            'uploadFileId' => $uploadFileId,
            'fileMd5' => $fileMd5Hex,
            'sliceMd5' => $sliceMd5Hex,
            'lazyCheck' => '1',
            'opertype' => '3',
        ]);

        // Upstream asynchronously generates a CAS torrent and uploads it via the web upload endpoint.
        try {
            $torrent = Cloud189Crypto::generateTorrent($name, $fileSize, $fileMd5Hex, $md5s, $slice, $pieceSha1);
            $this->oldUpload($dstDirId, $name . '.cas.torrent', $torrent);
        } catch (\Throwable) {
        }
    }

    private function oldUpload(string $parentId, string $fileName, string $data): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ol189_');
        if ($tmp === false) {
            throw new \RuntimeException('failed to create temp file');
        }
        try {
            file_put_contents($tmp, $data);
            $res = $this->http->request('POST', 'https://hb02.upload.cloud.189.cn/v1/DCIWebUploadAction', [
                'headers' => ['Referer' => 'https://cloud.189.cn/'],
                'multipart' => [
                    'parentId' => $parentId,
                    'sessionKey' => '??',
                    'opertype' => '1',
                    'fname' => $fileName,
                    'Filedata' => new \CURLFile($tmp, 'application/x-bittorrent', $fileName),
                ],
                'cookies' => false,
                'timeout' => 120,
            ]);
            $json = $res['json'];
            if (is_array($json) && (string) ($json['MD5'] ?? '') !== '') {
                return;
            }
            throw new \RuntimeException('old upload failed: ' . $res['body']);
        } finally {
            @unlink($tmp);
        }
    }

    public function details(): ?array
    {
        try {
            $json = $this->request('https://cloud.189.cn/api/portal/getUserSizeInfo.action', 'GET');
        } catch (\Throwable) {
            return null;
        }
        $cap = is_array($json['cloudCapacityInfo'] ?? null) ? $json['cloudCapacityInfo'] : [];
        $total = (int) ($cap['totalSize'] ?? 0);
        $used = (int) ($cap['usedSize'] ?? 0);
        return [
            'total_space' => $total,
            'used_space' => $used,
            'free_space' => max(0, $total - $used),
        ];
    }
}
