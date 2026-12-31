<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;
use OpenList\Support\Util;

/**
 * Port of drivers/quark_open (Quark Open API).
 *
 * Implements request signing (x-pan-tm / x-pan-token / req_id), online token
 * refresh with retry, cursor based listing, download links, directory/file
 * operations, proof based multipart uploads plus quick-upload detection.
 */
final class QuarkOpenDriver extends AbstractDriver
{
    private const API = 'https://open-api-drive.quark.cn';
    private const UA = 'go-resty/3.0.0-beta.1 (https://resty.dev)';

    private string $rootFolderId = '0';
    private string $orderBy = 'none';
    private string $orderDirection = 'asc';
    private bool $useOnlineApi = true;
    private string $apiAddress = 'https://api.oplist.org/quarkyun/renewapi';
    private string $accessToken = '';
    private string $refreshToken = '';
    private string $appId = '';
    private string $signKey = '';
    private string $userId = '';
    private string $apiBase = self::API;

    public static function info(): array
    {
        return self::metaInfo('QuarkOpen');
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
        $this->orderBy = trim((string) ($this->addition['order_by'] ?? 'none'));
        if ($this->orderBy === '') {
            $this->orderBy = 'none';
        }
        $dir = strtolower(trim((string) ($this->addition['order_direction'] ?? 'asc')));
        $this->orderDirection = $dir === 'desc' ? 'desc' : 'asc';
        $this->useOnlineApi = self::toBool($this->addition['use_online_api'] ?? null, true);
        $addr = trim((string) ($this->addition['api_url_address'] ?? 'https://api.oplist.org/quarkyun/renewapi'));
        $this->apiAddress = $addr !== '' ? $addr : 'https://api.oplist.org/quarkyun/renewapi';
        $this->accessToken = trim((string) ($this->addition['access_token'] ?? ''));
        $this->refreshToken = trim((string) ($this->addition['refresh_token'] ?? ''));
        $this->appId = trim((string) ($this->addition['app_id'] ?? ''));
        $this->signKey = trim((string) ($this->addition['sign_key'] ?? ''));
        $base = trim((string) ($this->addition['api_base'] ?? ''));
        $this->apiBase = $base !== '' ? rtrim($base, '/') : self::API;

        $resp = $this->request('/open/v1/user/info', 'GET');
        $userId = trim((string) ($resp['data']['user_id'] ?? ''));
        if ($userId === '') {
            throw new \RuntimeException('failed to get user ID');
        }
        $this->userId = $userId;
    }

    private function persist(): void
    {
        $this->addition['refresh_token'] = $this->refreshToken;
        $this->addition['access_token'] = $this->accessToken;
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

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** @return array{0:string,1:string,2:string} [tm, token, reqId] */
    private function generateReqSign(string $method, string $pathname, string $signKey): array
    {
        $timestamp = (string) (int) floor(microtime(true) * 1000);
        $tokenData = $method . '&' . $pathname . '&' . $timestamp . '&' . $signKey;
        $xPanToken = hash('sha256', $tokenData);
        $reqId = self::uuidV4();
        return [$timestamp, $xPanToken, $reqId];
    }

    /**
     * @param array<string,mixed>|null $body
     * @param array{0:string,1:string,2:string}|null $manualSign [tm,token,reqId]
     * @return array<string,mixed>
     */
    private function request(string $pathname, string $method, ?array $body = null, ?array $manualSign = null, bool $retried = false): array
    {
        if ($manualSign !== null) {
            [$tm, $token, $reqId] = $manualSign;
        } else {
            [$tm, $token, $reqId] = $this->generateReqSign($method, $pathname, $this->signKey);
        }
        $url = $this->apiBase . $pathname;
        $query = http_build_query(['req_id' => $reqId, 'access_token' => $this->accessToken]);
        $url .= (str_contains($url, '?') ? '&' : '?') . $query;
        $headers = [
            'Accept' => 'application/json, text/plain, */*',
            'User-Agent' => self::UA,
            'x-pan-tm' => $tm,
            'x-pan-token' => $token,
            'x-pan-client-id' => $this->appId,
        ];
        $res = Http::request($method, $url, $body, $headers, ['timeout' => 120]);
        $json = is_array($res['json']) ? $res['json'] : (json_decode($res['body'], true) ?: []);
        $status = (int) ($json['status'] ?? 0);
        $errno = (int) ($json['errno'] ?? 0);
        $errorInfo = (string) ($json['error_info'] ?? '');
        if (!$retried && $status === -1 && ($errno === 11001 || ($errno === 14001 && str_contains($errorInfo, 'access_token')))) {
            $this->refreshToken();
            return $this->request($pathname, $method, $body, null, true);
        }
        if ($status >= 400 || $errno !== 0) {
            throw new \RuntimeException($errorInfo !== '' ? $errorInfo : ('request failed, status: ' . $res['status']));
        }
        if ($res['status'] >= 400) {
            throw new \RuntimeException('request failed, status: ' . $res['status'] . ', body: ' . substr($res['body'], 0, 300));
        }
        if (!is_array($res['json'])) {
            throw new \RuntimeException('request failed: invalid json response');
        }
        return $res['json'];
    }

    private function refreshToken(): void
    {
        $lastErr = null;
        for ($i = 0; $i < 3; $i++) {
            try {
                [$refresh, $access] = $this->doRefreshToken();
                $this->refreshToken = $refresh;
                $this->accessToken = $access;
                $this->persist();
                return;
            } catch (\Throwable $e) {
                $lastErr = $e;
            }
        }
        throw $lastErr ?? new \RuntimeException('failed to refresh token');
    }

    /** @return array{0:string,1:string} */
    private function doRefreshToken(): array
    {
        if ($this->useOnlineApi && $this->apiAddress !== '') {
            $url = $this->apiAddress . (str_contains($this->apiAddress, '?') ? '&' : '?')
                . http_build_query([
                    'refresh_ui' => $this->refreshToken,
                    'server_use' => 'true',
                    'driver_txt' => 'quarkyun_oa',
                ]);
            $res = Http::request('GET', $url, null, [], ['timeout' => 30]);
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
        throw new \RuntimeException('local refresh token logic is not implemented yet, please use online API or contact the developer');
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $parent): array
    {
        $files = [];
        $cursor = ['version' => '', 'token' => ''];
        for ($guard = 0; $guard < 10000; $guard++) {
            $reqBody = [
                'parent_fid' => $parent,
                'size' => 100,
                'sort' => 'file_name:asc',
            ];
            if ($this->orderBy !== 'none') {
                $reqBody['sort'] = $this->orderBy . ':' . $this->orderDirection;
            }
            if ($cursor['token'] !== '') {
                $reqBody['query_cursor'] = $cursor;
            }
            $resp = $this->request('/open/v1/file/list', 'POST', $reqBody);
            $list = is_array($resp['data']['file_list'] ?? null) ? $resp['data']['file_list'] : [];
            foreach ($list as $f) {
                if (is_array($f)) {
                    $files[] = $f;
                }
            }
            if ((bool) ($resp['data']['last_page'] ?? false)) {
                break;
            }
            $nc = is_array($resp['data']['next_query_cursor'] ?? null) ? $resp['data']['next_query_cursor'] : [];
            $cursor = [
                'version' => (string) ($nc['version'] ?? ''),
                'token' => (string) ($nc['token'] ?? ''),
            ];
            if ($cursor['token'] === '') {
                break;
            }
        }
        return $files;
    }

    private static function fileToObj(array $f, string $path = ''): Obj
    {
        $obj = new Obj();
        $obj->id = (string) ($f['fid'] ?? '');
        $obj->name = (string) ($f['filename'] ?? '');
        $obj->size = (int) ($f['size'] ?? 0);
        $obj->modified = Util::parseTime($f['updated_at'] ?? 0);
        $obj->created = Util::parseTime($f['created_at'] ?? 0);
        $obj->isDir = ((string) ($f['file_type'] ?? '')) === '0';
        $obj->thumb = (string) ($f['thumbnail_url'] ?? '');
        $obj->path = $path;
        $obj->provider = 'QuarkOpen';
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
            foreach ($this->getFiles($parent) as $f) {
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
        foreach ($this->getFiles($parentId) as $f) {
            $name = (string) ($f['filename'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[] = self::fileToObj($f, Path::join($dir, $name));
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
            $obj->provider = 'QuarkOpen';
            return $obj;
        }
        $entry = $this->findEntry($path);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        return self::fileToObj($entry, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $fid = $file->id !== '' ? $file->id : $this->resolveId($path);
        $resp = $this->request('/open/v1/file/get_download_url', 'POST', ['fid' => $fid]);
        $url = (string) ($resp['data']['download_url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => [
                'Cookie' => $this->generateAuthCookie(),
            ],
            'contentLength' => $file->size,
        ];
    }

    private function generateAuthCookie(): string
    {
        return 'x_pan_client_id=' . $this->appId . '; x_pan_access_token=' . $this->accessToken;
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveId($parentDir);
        $this->request('/open/v1/dir', 'POST', [
            'dir_path' => $name,
            'pdir_fid' => $parentId,
        ]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcId = $this->resolveId($srcPath);
        $dstId = $this->resolveId($dstDir);
        $this->request('/open/v1/file/move', 'POST', [
            'action_type' => 1,
            'fid_list' => [$srcId],
            'to_pdir_fid' => $dstId,
        ]);
        $base = Path::base(Path::fixAndClean('/' . ltrim($srcPath, '/')));
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $fid = $this->resolveId($path);
        $this->request('/open/v1/file/rename', 'POST', [
            'fid' => $fid,
            'file_name' => $newName,
            'conflict_mode' => 'REUSE',
        ]);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not support');
    }

    public function remove(string $path, bool $isDir): void
    {
        $fid = $this->resolveId($path);
        $this->request('/open/v1/file/delete', 'POST', [
            'action_type' => 1,
            'fid_list' => [$fid],
        ]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $parentId = $this->resolveId($dstDir);
        $size = (int) filesize($sourceFile);
        $md5 = md5_file($sourceFile);
        $sha1 = sha1_file($sourceFile);
        $mime = self::detectMime($sourceFile);
        $checkpoint = UploadCheckpoint::forUpload(
            'quark_open',
            $this->storage,
            Path::join($dstDir, $name),
            $size,
            $md5 . ':' . $sha1
        );
        $saved = $checkpoint->load();
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $resumed = false;
            $state = null;
            $pre = null;
            $partSize = 0;
            if ($attempt === 1 && is_array($saved)) {
                $preData = $saved['pre_data'] ?? null;
                if (is_array($preData)
                    && (int) ($saved['file_size'] ?? -1) === $size
                    && (int) ($saved['part_size'] ?? 0) > 0
                    && (string) ($preData['task_id'] ?? '') !== '') {
                    $resumed = true;
                    $pre = ['data' => $preData];
                    $state = $saved;
                    $partSize = (int) $saved['part_size'];
                } else {
                    $checkpoint->delete();
                }
            }
            try {
                if (!$resumed) {
                    $nowMs = (int) floor(microtime(true) * 1000);
                    $path = '/open/v1/file/upload_pre';
                    [$tm, $xPanToken, $reqId] = $this->generateReqSign('POST', $path, $this->signKey);
                    $proof = $this->generateProof($sourceFile, $size, $xPanToken);
                    $pre = $this->request($path, 'POST', [
                        'file_name' => $name,
                        'size' => $size,
                        'format_type' => $mime,
                        'md5' => $md5,
                        'sha1' => $sha1,
                        'l_created_at' => $nowMs,
                        'l_updated_at' => $nowMs,
                        'pdir_fid' => $parentId,
                        'same_path_reuse' => true,
                        'proof_version' => $proof['version'],
                        'proof_seed1' => $proof['seed1'],
                        'proof_seed2' => $proof['seed2'],
                        'proof_code1' => $proof['code1'],
                        'proof_code2' => $proof['code2'],
                    ], [$tm, $xPanToken, $reqId]);
                    if ((bool) ($pre['data']['finish'] ?? false)) {
                        $checkpoint->delete();
                        return;
                    }
                    $partSize = (int) ($pre['data']['part_size'] ?? 0);
                    if ($partSize <= 0) {
                        $partSize = 4 * 1024 * 1024;
                    }
                    $state = [
                        'file_size' => $size,
                        'part_size' => $partSize,
                        'pre_data' => is_array($pre['data'] ?? null) ? $pre['data'] : [],
                        'parts' => [],
                        'done_parts' => [],
                    ];
                    $checkpoint->save($state);
                }
                $fullPartInfo = [];
                $left = $size;
                $partNumber = 1;
                while ($left > 0) {
                    $partSizeFor = $left < $partSize ? $left : $partSize;
                    $fullPartInfo[] = ['part_number' => $partNumber, 'part_size' => $partSizeFor];
                    $left -= $partSizeFor;
                    $partNumber++;
                }
                $totalParts = count($fullPartInfo);
                $parts = [];
                if (is_array($state['parts'] ?? null)) {
                    foreach ($state['parts'] as $p) {
                        if (is_array($p) && (int) ($p['number'] ?? 0) > 0) {
                            $parts[(int) $p['number']] = (string) ($p['etag'] ?? '');
                        }
                    }
                }
                $remainingInfo = [];
                $remainingNumbers = [];
                for ($pn = 1; $pn <= $totalParts; $pn++) {
                    if (array_key_exists($pn, $parts)) {
                        continue;
                    }
                    $remainingInfo[] = $fullPartInfo[$pn - 1];
                    $remainingNumbers[] = $pn;
                }
                if ($remainingInfo !== []) {
                    $urlResp = $this->request('/open/v1/file/get_upload_urls', 'POST', [
                        'task_id' => (string) ($pre['data']['task_id'] ?? ''),
                        'part_info_list' => $remainingInfo,
                    ]);
                    $upUrlInfo = is_array($urlResp['data'] ?? null) ? $urlResp['data'] : [];
                    $uploadUrls = is_array($upUrlInfo['upload_urls'] ?? null) ? $upUrlInfo['upload_urls'] : [];
                    if (count($uploadUrls) < count($remainingNumbers)) {
                        throw new \RuntimeException('missing upload urls for remaining parts');
                    }
                    $fh = @fopen($sourceFile, 'rb');
                    if ($fh === false) {
                        throw new \RuntimeException('failed to open upload file');
                    }
                    try {
                        $count = count($remainingNumbers);
                        for ($i = 0; $i < $count; $i++) {
                            $pn = $remainingNumbers[$i];
                            $offset = ($pn - 1) * $partSize;
                            $len = min($partSize, $size - $offset);
                            fseek($fh, $offset);
                            $data = $len > 0 ? (string) fread($fh, $len) : '';
                            if ($len > 0 && strlen($data) !== $len) {
                                throw new \RuntimeException('failed to read upload chunk');
                            }
                            $etag = '';
                            $lastErr = null;
                            for ($attempt2 = 0; $attempt2 < 3; $attempt2++) {
                                try {
                                    $etag = $this->upPart($upUrlInfo, $i, $data);
                                    $lastErr = null;
                                    break;
                                } catch (\Throwable $e) {
                                    $lastErr = $e;
                                    usleep(1000000);
                                }
                            }
                            if ($lastErr !== null) {
                                throw new \RuntimeException('failed to upload part ' . $i . ': ' . $lastErr->getMessage());
                            }
                            $parts[$pn] = $etag;
                            ksort($parts);
                            $state['parts'] = [];
                            foreach ($parts as $num => $tag) {
                                $state['parts'][] = ['number' => (int) $num, 'etag' => $tag];
                            }
                            $state['pre_data'] = is_array($pre['data'] ?? null) ? $pre['data'] : [];
                            $state = UploadCheckpoint::markPartDone($state, $pn);
                            $checkpoint->save($state);
                        }
                    } finally {
                        fclose($fh);
                    }
                }
                $etags = [];
                for ($pn = 1; $pn <= $totalParts; $pn++) {
                    if (!array_key_exists($pn, $parts)) {
                        throw new \RuntimeException('missing etag for uploaded part ' . $pn);
                    }
                    $etags[] = $parts[$pn];
                }
                $this->upFinish($pre, $fullPartInfo, $etags);
                $checkpoint->delete();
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

    /** @return array{version:string,seed1:string,seed2:string,code1:string,code2:string} */
    private function generateProof(string $sourceFile, int $size, string $xPanToken): array
    {
        $version = 'v1';
        $seed1 = md5($this->userId . $xPanToken);
        $seed2 = md5((string) $size);
        $code1 = $this->generateProofCode($sourceFile, $seed1, $size);
        $code2 = $this->generateProofCode($sourceFile, $seed2, $size);
        return ['version' => $version, 'seed1' => $seed1, 'seed2' => $seed2, 'code1' => $code1, 'code2' => $code2];
    }

    private function generateProofCode(string $sourceFile, string $proofSeed, int $fileSize): string
    {
        if ($fileSize <= 0) {
            return '';
        }
        $md5Hex = md5($proofSeed);
        $tmpStr = substr($md5Hex, 0, 16);
        // Compute uint64(hex) mod fileSize without overflowing PHP's signed int.
        $rem = 0;
        foreach (str_split($tmpStr) as $ch) {
            $rem = ($rem * 16 + hexdec($ch)) % $fileSize;
        }
        $start = $rem;
        $end = $start + 8;
        if ($end > $fileSize) {
            $end = $fileSize;
        }
        $length = $end - $start;
        if ($length <= 0) {
            return '';
        }
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            fseek($fh, $start);
            $buf = (string) fread($fh, $length);
        } finally {
            fclose($fh);
        }
        if (strlen($buf) !== $length) {
            throw new \RuntimeException('failed to read all proof data');
        }
        return base64_encode($buf);
    }

    /**
     * @param array<string,mixed> $upUrlInfo
     */
    private function upPart(array $upUrlInfo, int $index, string $data): string
    {
        $urls = is_array($upUrlInfo['upload_urls'] ?? null) ? $upUrlInfo['upload_urls'] : [];
        $part = is_array($urls[$index] ?? null) ? $urls[$index] : [];
        $uploadUrl = (string) ($part['upload_url'] ?? '');
        if ($uploadUrl === '') {
            throw new \RuntimeException('missing upload url');
        }
        $signature = (string) ($part['signature_info']['signature'] ?? '');
        $common = is_array($upUrlInfo['common_headers'] ?? null) ? $upUrlInfo['common_headers'] : [];
        $headers = [
            'Authorization' => $signature,
            'X-Oss-Date' => (string) ($common['X-Oss-Date'] ?? ''),
            'X-Oss-Content-Sha256' => (string) ($common['X-Oss-Content-Sha256'] ?? ''),
            'Accept-Encoding' => 'gzip',
            'User-Agent' => 'Go-http-client/1.1',
        ];
        $res = Http::request('PUT', $uploadUrl, $data, $headers, ['timeout' => 300]);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('up status: ' . $res['status'] . ', error: ' . substr($res['body'], 0, 500));
        }
        return (string) ($res['headers']['etag'] ?? '');
    }

    /**
     * @param array<string,mixed> $pre
     * @param array<int,array{part_number:int,part_size:int}> $partInfo
     * @param array<int,string> $etags
     */
    private function upFinish(array $pre, array $partInfo, array $etags): void
    {
        if (count($partInfo) !== count($etags)) {
            throw new \RuntimeException('part info count (' . count($partInfo) . ') does not match etags count (' . count($etags) . ')');
        }
        $list = [];
        foreach ($partInfo as $i => $part) {
            $list[] = [
                'part_number' => $part['part_number'],
                'part_size' => $part['part_size'],
                'etag' => $etags[$i],
            ];
        }
        $taskId = (string) ($pre['data']['task_id'] ?? '');
        $resp = $this->request('/open/v1/file/upload_finish', 'POST', [
            'task_id' => $taskId,
            'part_info_list' => $list,
        ]);
        if (!(bool) ($resp['data']['finish'] ?? false)) {
            throw new \RuntimeException('upload finish failed, task_id: ' . $taskId);
        }
    }

    public function rapidHashAlgos(): array
    {
        return ['md5', 'sha1'];
    }

    public function rapidHashNeedsPieces(): bool
    {
        return false;
    }

    /** Port of drivers/quark_open/seed_rapid.go (upPre with hash+proof). */
    public function rapidUploadByHashes(string $dstDir, array $req, bool $overwrite = false): ?Obj
    {
        $name = (string) ($req['name'] ?? '');
        $size = (int) ($req['size'] ?? 0);
        $md5 = strtolower(trim((string) ($req['whole']['md5'] ?? '')));
        $sha1 = strtolower(trim((string) ($req['whole']['sha1'] ?? '')));
        if (strlen($md5) < 32 || strlen($sha1) < 40) {
            throw new \RuntimeException('unavailable hash: md5 and sha1 required');
        }
        $sourceFile = isset($req['source_file']) && is_string($req['source_file']) ? $req['source_file'] : '';
        if ($sourceFile === '' || !is_file($sourceFile)) {
            throw new \RuntimeException('unavailable hash: content is required for Quark proof code');
        }
        if ($name === '') {
            throw new \RuntimeException('invalid name');
        }
        $parentId = $this->resolveId(Path::fixAndClean($dstDir));
        $mime = self::detectMime($sourceFile);
        $nowMs = (int) floor(microtime(true) * 1000);
        $path = '/open/v1/file/upload_pre';
        [$tm, $xPanToken, $reqId] = $this->generateReqSign('POST', $path, $this->signKey);
        $proof = $this->generateProof($sourceFile, $size, $xPanToken);
        $pre = $this->request($path, 'POST', [
            'file_name' => $name,
            'size' => $size,
            'format_type' => $mime,
            'md5' => $md5,
            'sha1' => $sha1,
            'l_created_at' => $nowMs,
            'l_updated_at' => $nowMs,
            'pdir_fid' => $parentId,
            'same_path_reuse' => true,
            'proof_version' => $proof['version'],
            'proof_seed1' => $proof['seed1'],
            'proof_seed2' => $proof['seed2'],
            'proof_code1' => $proof['code1'],
            'proof_code2' => $proof['code2'],
        ], [$tm, $xPanToken, $reqId]);
        if (!(bool) ($pre['data']['finish'] ?? false)) {
            throw new \RuntimeException('hash mismatch: rapid upload was not confirmed');
        }
        $obj = Obj::file($name, $size, time());
        $obj->id = (string) ($pre['data']['fid'] ?? '');
        $obj->provider = 'QuarkOpen';
        return $obj;
    }

    public function details(): ?array
    {
        return null;
    }
}
