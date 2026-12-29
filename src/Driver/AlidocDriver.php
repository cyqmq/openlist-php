<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/alidoc (DingTalk / Alidoc document storage).
 *
 * Features: cookie validation, path-to-dentry-UUID resolution, listing,
 * download pre-signed URLs, mkdir/move/rename/copy/recycle, and uploads via
 * uploadinfo STS credentials + Aliyun OSS Signature V1 (single PUT or
 * multipart upload) + commit.
 *
 * Notes:
 *  - OSS upload uses a hand-written OSS V1 signer matching the default
 *    aliyun-oss-go-sdk AuthVersion=V1 behaviour.
 *  - Upload progress callback is not exposed by the PHP driver interface.
 */
final class AlidocDriver extends AbstractDriver
{
    private const API_BASE = 'https://alidocs.dingtalk.com';
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36 OpenList/4.2.10';
    private const MULTIPART_THRESHOLD = 16 * 1024 * 1024;
    private const DEFAULT_PART_SIZE = 100 * 1024;
    private const MAX_PARTS = 10000;

    private string $rootFolderId = '';
    private string $cookie = '';
    /** @var array<string,array<string,mixed>> */
    private array $pathCache = [];

    public static function info(): array
    {
        return self::metaInfo('AliDoc');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->requireCurl();
        $this->cookie = trim($this->addStr('cookie'));
        $this->rootFolderId = trim($this->addStr('root_folder_id'));
        if ($this->cookie === '') {
            throw new \RuntimeException('cookie is empty');
        }
        if ($this->rootFolderId === '') {
            throw new \RuntimeException('root folder id is empty');
        }
        $this->checkCookie();
    }

    /** @return array<string,string> */
    private function apiHeaders(): array
    {
        return [
            'Cookie' => $this->cookie,
            'Accept' => 'application/json, text/plain, */*',
            'Referer' => self::API_BASE . '/',
            'Origin' => self::API_BASE,
            'User-Agent' => self::UA,
        ];
    }

    private static function errMessage(array $json): string
    {
        $m = (string) ($json['message'] ?? '');
        if ($m !== '') {
            return $m;
        }
        return (string) ($json['msg'] ?? '');
    }

    /** @param array<string,mixed> $json */
    private function checkResp(array $res, array $json): void
    {
        if ($res['status'] >= 400) {
            $msg = self::errMessage($json);
            throw new \RuntimeException($msg !== '' ? $msg : ('http error: ' . $res['status']));
        }
        $status = (int) ($json['status'] ?? 0);
        $ok = !empty($json['isSuccess']);
        if (!$ok || $status !== 200) {
            $msg = self::errMessage($json);
            throw new \RuntimeException($msg !== '' ? $msg : 'request failed');
        }
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed>|null $jsonBody
     * @return array{status:int,headers:array<string,string>,body:string,json:array<string,mixed>}
     */
    private function api(string $method, string $path, array $query = [], ?array $jsonBody = null): array
    {
        $url = self::API_BASE . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = $this->apiHeaders();
        $raw = null;
        if ($jsonBody !== null) {
            $raw = (string) json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers['Content-Type'] = 'application/json';
        }
        $res = Http::request($method, $url, $raw, $headers, ['timeout' => 120]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $this->checkResp($res, $json);
        return ['status' => $res['status'], 'headers' => $res['headers'], 'body' => $res['body'], 'json' => $json];
    }

    /** @param array<string,mixed> $body */
    private function postJson(string $path, array $body): array
    {
        return $this->api('POST', $path, [], $body)['json'];
    }

    private function checkCookie(): void
    {
        $this->api('GET', '/portal/api/v1/mine/info');
    }

    /** @return array<int,array<string,mixed>> */
    private function listItems(string $dentryUuid): array
    {
        $json = $this->api('GET', '/box/api/v2/dentry/list', [
            'dentryUuid' => $dentryUuid,
            'withParentAncestors' => 'true',
            'orderType' => 'SORT_KEY',
            'sortType' => 'desc',
            'listDentrySource' => '2',
            'pageSize' => '1000',
        ])['json'];
        $children = $json['data']['children'] ?? [];
        return is_array($children) ? $children : [];
    }

    /** @return array<int,string> */
    private function downloadUrls(string $dentryUuid): array
    {
        $json = $this->api('GET', '/box/api/v2/file/download', [
            'dentryUuid' => $dentryUuid,
            'version' => '1',
            'supportDownloadTypes' => 'URL_PRE_SIGNATURE,HTTP_TO_CENTER',
            'downloadType' => 'URL_PRE_SIGNATURE',
        ])['json'];
        $urls = $json['data']['ossUrlPreSignatureInfo']['preSignUrls'] ?? [];
        return is_array($urls) ? array_values($urls) : [];
    }

    private static function msToTime(mixed $v): int
    {
        $ms = (int) $v;
        return $ms <= 0 ? 0 : intdiv($ms, 1000);
    }

    /** @param array<string,mixed> $item */
    private function toObj(array $item, string $internalPath = ''): Obj
    {
        $obj = new Obj();
        $obj->id = (string) ($item['dentryUuid'] ?? '');
        $obj->name = (string) ($item['name'] ?? '');
        $obj->size = (int) ($item['fileSize'] ?? 0);
        $obj->isDir = (string) ($item['dentryType'] ?? '') === 'folder';
        $obj->modified = self::msToTime($item['updatedTime'] ?? 0);
        $obj->created = self::msToTime($item['createdTime'] ?? 0);
        $obj->path = $internalPath;
        $obj->provider = 'AliDoc';
        return $obj;
    }

    private static function normalize(string $path): string
    {
        return Path::fixAndClean('/' . ltrim($path, '/'));
    }

    /** @return array<string,mixed> */
    private function resolveInfo(string $path): array
    {
        $path = self::normalize($path);
        if ($path === '/') {
            return ['dentryUuid' => $this->rootFolderId, 'name' => 'root', 'dentryType' => 'folder', 'fileSize' => 0];
        }
        if (isset($this->pathCache[$path])) {
            return $this->pathCache[$path];
        }
        $parentId = $this->rootFolderId;
        $cur = '';
        $info = null;
        foreach (explode('/', trim($path, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $cur .= '/' . $seg;
            if (isset($this->pathCache[$cur])) {
                $info = $this->pathCache[$cur];
                $parentId = (string) ($info['dentryUuid'] ?? '');
                continue;
            }
            $found = null;
            foreach ($this->listItems($parentId) as $item) {
                if (is_array($item) && (string) ($item['name'] ?? '') === $seg && trim((string) ($item['dentryUuid'] ?? '')) !== '') {
                    $found = $item;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $this->pathCache[$cur] = $found;
            $info = $found;
            $parentId = (string) ($found['dentryUuid'] ?? '');
        }
        if ($info === null) {
            throw new \RuntimeException('object not found');
        }
        return $info;
    }

    private function resolveId(string $path): string
    {
        return (string) ($this->resolveInfo($path)['dentryUuid'] ?? '');
    }

    public function list(string $dir): array
    {
        $dir = self::normalize($dir);
        $uuid = $dir === '/' ? $this->rootFolderId : $this->resolveId($dir);
        $out = [];
        foreach ($this->listItems($uuid) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = trim((string) ($item['dentryUuid'] ?? ''));
            $name = trim((string) ($item['name'] ?? ''));
            if ($id === '' || $name === '') {
                continue;
            }
            $child = Path::join($dir, $name);
            $this->pathCache[$child] = $item;
            $out[] = $this->toObj($item, $child);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = self::normalize($path);
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootFolderId;
            $obj->provider = 'AliDoc';
            return $obj;
        }
        return $this->toObj($this->resolveInfo($path), $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        if ($file->isDir) {
            throw new \RuntimeException('alidoc does not support directory links');
        }
        $id = $file->id !== '' ? $file->id : $this->resolveId($path);
        $urls = $this->downloadUrls($id);
        if ($urls === [] || $urls[0] === '') {
            throw new \RuntimeException('empty download url');
        }
        return [
            'kind' => 'remote',
            'url' => (string) $urls[0],
            'headers' => [
                'User-Agent' => self::UA,
                'Referer' => self::API_BASE . '/',
            ],
            'contentLength' => $file->size,
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveId($parentDir);
        $this->postJson('/box/api/v2/dentry/createfolder', [
            'dentryType' => 'folder',
            'name' => $name,
            'parentDentryUuid' => $parentId,
            'conflictHandleStrategy' => 'auto_rename',
        ]);
        $this->pathCache = [];
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = self::normalize($srcPath);
        $srcId = $this->resolveId($srcPath);
        $dstId = $this->resolveId($dstDir);
        $this->postJson('/box/api/v2/dentry/move', [
            'targetParentDentryUuid' => $dstId,
            'sourceDentryUuid' => $srcId,
            'operateFrom' => 1,
        ]);
        $this->pathCache = [];
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $id = $this->resolveId($path);
        $this->postJson('/box/api/v2/dentry/rename', [
            'dentryUuid' => $id,
            'name' => $newName,
        ]);
        $this->pathCache = [];
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = self::normalize($srcPath);
        $srcId = $this->resolveId($srcPath);
        $dstId = $this->resolveId($dstDir);
        $this->postJson('/box/api/v2/dentry/copy', [
            'sourceDentryUuid' => $srcId,
            'targetParentDentryUuid' => $dstId,
            'operateFrom' => 1,
            'onlyCopyMeta' => false,
        ]);
        $this->pathCache = [];
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $id = $this->resolveId($path);
        $this->postJson('/box/api/v1/dentry/recycle', ['dentryUuid' => $id]);
        $this->pathCache = [];
    }

    // ------------------------------------------------------------------
    // Upload (uploadinfo -> OSS -> commit)
    // ------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function getUploadInfo(string $parentUuid, string $name, int $fileSize, bool $multipart): array
    {
        $json = $this->postJson('/box/api/v2/file/uploadinfo', [
            'uploadType' => 'STS_SIGNATURE',
            'supportUploadTypes' => ['STS_SIGNATURE', 'HTTP_TO_CENTER'],
            'parentDentryUuid' => $parentUuid,
            'fileSize' => $fileSize,
            'name' => $name,
            'multipart' => $multipart,
        ]);
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $bucket = trim((string) ($data['stsSignatureInfo']['bucket'] ?? ''));
        if ($bucket === '') {
            throw new \RuntimeException('empty upload bucket');
        }
        return $data;
    }

    private function commitUpload(string $parentUuid, string $name, int $fileSize, string $uploadKey): void
    {
        $uploadKey = trim($uploadKey);
        if ($uploadKey === '') {
            throw new \RuntimeException('empty upload key');
        }
        $this->postJson('/box/api/v2/file/commit', [
            'parentDentryUuid' => $parentUuid,
            'uploadKey' => $uploadKey,
            'fileSize' => $fileSize,
            'name' => $name,
            'toPrevDentryUuid' => null,
            'toNextDentryUuid' => null,
            'batchId' => self::uuidv4(),
            'batchUploadType' => 1,
            'batchParentDentryUuid' => $parentUuid,
        ]);
    }

    private static function uuidv4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private static function calcPartSize(int $fileSize, int $minPartSize): int
    {
        $partSize = $minPartSize > 0 ? $minPartSize : self::DEFAULT_PART_SIZE;
        if ($fileSize <= 0) {
            return $partSize;
        }
        $minRequired = (int) ceil($fileSize / self::MAX_PARTS);
        if ($minRequired > $partSize) {
            $partSize = $minRequired;
        }
        return $partSize;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function ossConfig(array $data): array
    {
        $sts = is_array($data['stsSignatureInfo'] ?? null) ? $data['stsSignatureInfo'] : [];
        $objectKey = trim((string) ($sts['objectKey'] ?? ''));
        if ($objectKey === '') {
            $objectKey = trim((string) ($data['uploadKey'] ?? ''));
        }
        if ($objectKey === '') {
            throw new \RuntimeException('empty upload object key');
        }
        $endpoint = '';
        $useCname = false;
        if (($ep = trim((string) ($sts['endPoint'] ?? ''))) !== '') {
            $endpoint = $ep;
        } elseif (($ep = trim((string) ($sts['cname'] ?? ''))) !== '') {
            $endpoint = $ep;
            $useCname = true;
        } elseif (($ep = trim((string) ($sts['accelerateCname'] ?? ''))) !== '') {
            $endpoint = $ep;
            $useCname = true;
        }
        if ($endpoint === '') {
            throw new \RuntimeException('empty upload endpoint');
        }
        if (!str_starts_with($endpoint, 'http://') && !str_starts_with($endpoint, 'https://')) {
            $endpoint = 'https://' . $endpoint;
        }
        $parts = parse_url($endpoint);
        $scheme = (string) ($parts['scheme'] ?? 'https');
        $host = (string) ($parts['host'] ?? '');
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        if ($host === '') {
            throw new \RuntimeException('invalid upload endpoint');
        }
        $bucket = trim((string) ($sts['bucket'] ?? ''));
        $requestHost = $useCname ? ($host . $port) : ($bucket . '.' . $host . $port);
        return [
            'scheme' => $scheme,
            'host' => $requestHost,
            'bucket' => $bucket,
            'objectKey' => $objectKey,
            'accessKeyId' => (string) ($sts['accessKeyId'] ?? ''),
            'accessKeySecret' => (string) ($sts['accessKeySecret'] ?? ''),
            'securityToken' => (string) ($sts['accessToken'] ?? ''),
        ];
    }

    private static function encodeObjectKey(string $key): string
    {
        $segments = explode('/', ltrim($key, '/'));
        return implode('/', array_map('rawurlencode', $segments));
    }

    /**
     * Perform a signed Aliyun OSS V1 request.
     *
     * @param array<string,mixed> $oss
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function ossRequest(array $oss, string $method, string $subResource, ?string $body, string $contentType, float $timeout = 300): array
    {
        $path = '/' . self::encodeObjectKey((string) $oss['objectKey']);
        $query = $subResource !== '' ? '?' . $subResource : '';
        $url = $oss['scheme'] . '://' . $oss['host'] . $path . $query;
        $date = gmdate('D, d M Y H:i:s') . ' GMT';
        $headers = [
            'Date' => $date,
            'x-oss-security-token' => (string) $oss['securityToken'],
        ];
        if ($contentType !== '') {
            $headers['Content-Type'] = $contentType;
        }
        $lower = [];
        foreach ($headers as $k => $v) {
            $lower[strtolower($k)] = $v;
        }
        ksort($lower, SORT_STRING);
        $canonicalHeaders = '';
        foreach ($lower as $k => $v) {
            if (str_starts_with($k, 'x-oss-')) {
                $canonicalHeaders .= $k . ':' . $v . "\n";
            }
        }
        $resource = '/' . $oss['bucket'] . '/' . $oss['objectKey'] . ($subResource !== '' ? '?' . $subResource : '');
        $stringToSign = $method . "\n" . "\n" . $contentType . "\n" . $date . "\n" . $canonicalHeaders . $resource;
        $signature = base64_encode(hash_hmac('sha1', $stringToSign, (string) $oss['accessKeySecret'], true));
        $sendHeaders = [
            'Date: ' . $date,
            'x-oss-security-token: ' . $oss['securityToken'],
            'Authorization: OSS ' . $oss['accessKeyId'] . ':' . $signature,
        ];
        if ($contentType !== '') {
            $sendHeaders[] = 'Content-Type: ' . $contentType;
        }
        return Http::request($method, $url, $body, $sendHeaders, ['timeout' => $timeout, 'follow' => false]);
    }

    private static function checkOssStatus(array $res, string $what): void
    {
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException($what . ' failed (HTTP ' . $res['status'] . '): ' . mb_substr($res['body'], 0, 300));
        }
    }

    /** @param array<string,mixed> $oss */
    private function singleUpload(string $sourceFile, int $size, array $oss): void
    {
        $data = file_get_contents($sourceFile);
        if ($data === false) {
            throw new \RuntimeException('failed to read upload file');
        }
        $res = $this->ossRequest($oss, 'PUT', '', $data, 'application/octet-stream');
        self::checkOssStatus($res, 'oss put object');
    }

    /** @param array<string,mixed> $oss */
    private function multipartUpload(string $sourceFile, int $size, array $oss, int $partSize): void
    {
        $init = $this->ossRequest($oss, 'POST', 'uploads', '', '');
        self::checkOssStatus($init, 'oss initiate multipart');
        if (!preg_match('/<UploadId>([^<]+)<\/UploadId>/', $init['body'], $m)) {
            throw new \RuntimeException('oss initiate multipart: missing UploadId');
        }
        $uploadId = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
        $partNum = (int) ceil($size / $partSize);
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        $parts = [];
        try {
            $offset = 0;
            for ($partNumber = 1; $partNumber <= $partNum; $partNumber++) {
                $length = min($partSize, $size - $offset);
                if ($length <= 0) {
                    break;
                }
                fseek($fh, $offset);
                $chunk = fread($fh, $length);
                if ($chunk === false || strlen($chunk) !== $length) {
                    throw new \RuntimeException('failed to read upload chunk');
                }
                $sub = 'partNumber=' . $partNumber . '&uploadId=' . rawurlencode($uploadId);
                $lastErr = null;
                $etag = '';
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    try {
                        $res = $this->ossRequest($oss, 'PUT', $sub, $chunk, 'application/octet-stream');
                        self::checkOssStatus($res, 'oss upload part');
                        $etag = (string) ($res['headers']['etag'] ?? '');
                        if ($etag === '') {
                            throw new \RuntimeException('oss upload part: missing ETag');
                        }
                        $lastErr = null;
                        break;
                    } catch (\Throwable $e) {
                        $lastErr = $e;
                        if ($attempt < 2) {
                            usleep(1000000);
                        }
                    }
                }
                if ($lastErr !== null) {
                    throw $lastErr;
                }
                $parts[] = ['number' => $partNumber, 'etag' => $etag];
                $offset += $length;
            }
        } finally {
            fclose($fh);
        }
        $xml = '<CompleteMultipartUpload>';
        foreach ($parts as $p) {
            $xml .= '<Part><PartNumber>' . $p['number'] . '</PartNumber><ETag>'
                . htmlspecialchars($p['etag'], ENT_QUOTES | ENT_XML1, 'UTF-8')
                . '</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';
        $res = $this->ossRequest($oss, 'POST', 'uploadId=' . rawurlencode($uploadId), $xml, 'application/xml');
        self::checkOssStatus($res, 'oss complete multipart');
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $parentUuid = $this->resolveId($dstDir);
        $size = (int) @filesize($sourceFile);
        $useMultipart = $size > self::MULTIPART_THRESHOLD;
        $info = $this->getUploadInfo($parentUuid, $name, $size, $useMultipart);
        $minPart = (int) ($info['fileUploadProtocolConfig']['minPartSize'] ?? 0);
        if ($size > 0) {
            $partSize = self::calcPartSize($size, $minPart);
            if ($size > $partSize && !$useMultipart) {
                $useMultipart = true;
                $info = $this->getUploadInfo($parentUuid, $name, $size, true);
            }
        }
        $oss = $this->ossConfig($info);
        if ($useMultipart) {
            $minPart = (int) ($info['fileUploadProtocolConfig']['minPartSize'] ?? 0);
            $partSize = self::calcPartSize($size, $minPart);
            $this->multipartUpload($sourceFile, $size, $oss, $partSize);
        } else {
            $this->singleUpload($sourceFile, $size, $oss);
        }
        $this->commitUpload($parentUuid, $name, $size, (string) ($info['uploadKey'] ?? ''));
        $this->pathCache = [];
    }
}
