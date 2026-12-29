<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/azure_blob (Azure Blob Storage REST API).
 *
 * Implemented with raw Azure REST calls and Shared Key authorization:
 * container auto-create, hierarchical listing, SAS download links, virtual
 * directory markers, block blob uploads (single Put Blob / block list),
 * async copy, recursive folder operations and deletion.
 *
 * Notes:
 *  - Recursive delete issues individual Delete Blob requests instead of the
 *    Batch API (same semantics, more requests).
 *  - Copy uses Start Copy From URL with a short-lived read SAS for the source.
 */
final class AzureBlobDriver extends AbstractDriver
{
    private const API_VERSION = '2019-12-12';
    private const MAX_SINGLE_PUT = 134217728; // 128 MiB safety threshold

    private string $account = '';
    private string $endpoint = '';
    private string $accessKey = '';
    private string $decodedKey = '';
    private string $container = '';
    private int $signUrlExpire = 4;
    private string $rootFolder = '/';

    public static function info(): array
    {
        return self::metaInfo('Azure Blob Storage');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $endpoint = trim((string) ($this->addition['endpoint'] ?? ''));
        if ($endpoint === '') {
            throw new \RuntimeException('endpoint is required');
        }
        $account = $this->extractAccountName($endpoint);
        if (!preg_match('/^[a-z0-9]+$/', $account)) {
            throw new \RuntimeException('invalid storage account name: must be chars of lowercase letters or numbers only');
        }
        $this->account = $account;
        if ($account === $endpoint) {
            $endpoint = 'https://' . $account . '.blob.core.windows.net/';
        }
        if (!preg_match('#^https?://#i', $endpoint)) {
            $endpoint = 'https://' . $endpoint;
        }
        $parts = parse_url($endpoint);
        if (!is_array($parts) || empty($parts['host'])) {
            throw new \RuntimeException('invalid endpoint: ' . $endpoint);
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = (string) $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $basePath = rtrim((string) ($parts['path'] ?? ''), '/');
        $this->endpoint = $scheme . '://' . $host . $basePath;

        $accessKey = trim((string) ($this->addition['access_key'] ?? ''));
        if ($accessKey === '') {
            throw new \RuntimeException('access_key is required');
        }
        $decoded = base64_decode($accessKey, true);
        if ($decoded === false || $decoded === '') {
            throw new \RuntimeException('failed to create credential: invalid base64 access key');
        }
        $this->accessKey = $accessKey;
        $this->decodedKey = $decoded;

        $container = trim((string) ($this->addition['container_name'] ?? ''), "/ \\");
        if ($container === '') {
            throw new \RuntimeException('container name cannot be empty');
        }
        $this->container = $container;
        $expire = (int) ($this->addition['sign_url_expire'] ?? 4);
        if ($expire <= 0) {
            $expire = 4;
        }
        $this->signUrlExpire = $expire;
        $root = trim((string) ($this->addition['root_folder_path'] ?? '/'));
        $this->rootFolder = $root === '' ? '/' : Path::fixAndClean($root);

        $this->createContainerIfNotExists();
    }

    private function extractAccountName(string $endpoint): string
    {
        $endpoint = preg_replace('#^https?://#i', '', $endpoint) ?? $endpoint;
        $parts = explode('.', $endpoint);
        return strtolower((string) ($parts[0] ?? ''));
    }

    private function remotePath(string $internal): string
    {
        $internal = Path::fixAndClean('/' . ltrim($internal, '/'));
        if ($this->rootFolder === '/') {
            return $internal;
        }
        return $internal === '/' ? $this->rootFolder : Path::join($this->rootFolder, $internal);
    }

    private function internalFromRemote(string $remote): string
    {
        $remote = Path::fixAndClean('/' . ltrim($remote, '/'));
        if ($this->rootFolder === '/') {
            return $remote;
        }
        if ($remote === $this->rootFolder) {
            return '/';
        }
        if (str_starts_with($remote, $this->rootFolder . '/')) {
            return Path::fixAndClean('/' . substr($remote, strlen($this->rootFolder)));
        }
        return $remote;
    }

    private static function ensureTrailingSlash(string $path): string
    {
        return str_ends_with($path, '/') ? $path : $path . '/';
    }

    private static function encodePathPreserveTrailing(string $path): string
    {
        if ($path === '') {
            return '/';
        }
        $segments = explode('/', $path);
        return implode('/', array_map(static fn (string $s): string => rawurlencode($s), $segments));
    }

    /**
     * Build an Azure Shared Key signed request to the Blob service.
     *
     * @param string $pathNoQuery path beginning with "/" relative to the service host (includes container)
     * @param array<string,string> $query
     * @param string|null $body raw body (or null when empty/upload_file)
     * @param array<string,string> $headers
     * @param array<string,mixed> $options upload_file
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string}
     */
    private function azureRequest(string $method, string $pathNoQuery, array $query = [], ?string $body = null, array $headers = [], array $options = []): array
    {
        $encodedPath = self::encodePathPreserveTrailing($pathNoQuery);
        $querySorted = $query;
        ksort($querySorted, SORT_STRING);
        $queryString = $querySorted === [] ? '' : http_build_query($querySorted, '', '&', PHP_QUERY_RFC3986);
        $url = $this->endpoint . $encodedPath . ($queryString !== '' ? '?' . $queryString : '');

        $uploadFile = $options['upload_file'] ?? null;
        if ($uploadFile !== null) {
            $contentLength = (int) ($options['in_filesize'] ?? @filesize((string) $uploadFile));
            $bodyForSign = null;
        } else {
            $bodyForSign = $body;
            $contentLength = $body === null ? 0 : strlen($body);
        }

        $sendHeaders = $headers;
        $sendHeaders['x-ms-date'] = gmdate('D, d M Y H:i:s \G\M\T');
        $sendHeaders['x-ms-version'] = self::API_VERSION;
        if ($contentLength > 0) {
            $sendHeaders['Content-Length'] = (string) $contentLength;
        }

        $lower = [];
        foreach ($sendHeaders as $k => $v) {
            $lower[strtolower((string) $k)] = (string) $v;
        }
        $canonicalHeaders = '';
        $msNames = [];
        foreach ($lower as $k => $v) {
            if (str_starts_with($k, 'x-ms-')) {
                $msNames[] = $k;
            }
        }
        sort($msNames, SORT_STRING);
        foreach ($msNames as $name) {
            $val = trim((string) ($lower[$name] ?? ''));
            $val = preg_replace('/\s+/', ' ', $val) ?? $val;
            $canonicalHeaders .= $name . ':' . $val . "\n";
        }

        // CanonicalizedResource uses the encoded path exactly as sent.
        $canonicalResource = '/' . $this->account . $encodedPath;
        $qmap = [];
        foreach ($query as $k => $v) {
            $dk = strtolower(rawurldecode((string) $k));
            $dv = rawurldecode((string) $v);
            $qmap[$dk][] = $dv;
        }
        ksort($qmap, SORT_STRING);
        foreach ($qmap as $k => $vals) {
            sort($vals, SORT_STRING);
            $canonicalResource .= "\n" . $k . ':' . implode(',', $vals);
        }

        $contentLengthSign = $contentLength === 0 ? '' : (string) $contentLength;
        $stsParts = [
            strtoupper($method),
            $lower['content-encoding'] ?? '',
            $lower['content-language'] ?? '',
            $contentLengthSign,
            $lower['content-md5'] ?? '',
            $lower['content-type'] ?? '',
            '', // Date is empty because x-ms-date is used
            $lower['if-modified-since'] ?? '',
            $lower['if-match'] ?? '',
            $lower['if-none-match'] ?? '',
            $lower['if-unmodified-since'] ?? '',
            $lower['range'] ?? '',
        ];
        $stringToSign = implode("\n", $stsParts) . "\n" . $canonicalHeaders . $canonicalResource;
        $signature = base64_encode(hash_hmac('sha256', $stringToSign, $this->decodedKey, true));
        $sendHeaders['Authorization'] = 'SharedKey ' . $this->account . ':' . $signature;

        $opts = ['timeout' => 300, 'follow' => false];
        if ($uploadFile !== null) {
            $opts['upload_file'] = $uploadFile;
            $opts['in_filesize'] = $contentLength;
            $opts['timeout'] = 0;
        }
        $reqBody = $uploadFile !== null ? null : ($body !== null && $body !== '' ? $body : null);
        $lastRes = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $res = Http::request($method, $url, $reqBody, $sendHeaders, $opts);
            } catch (\Throwable $e) {
                if ($attempt < 2) {
                    sleep(1);
                    continue;
                }
                throw $e;
            }
            $status = (int) $res['status'];
            if (in_array($status, [429, 500, 502, 503, 504], true) && $attempt < 2) {
                $lastRes = $res;
                sleep(1);
                continue;
            }
            return $res;
        }
        return $lastRes ?? ['status' => 0, 'headers' => [], 'body' => '', 'json' => null, 'error' => 'request failed'];
    }

    /** @param array{status:int,body:string} $res */
    private function assertOk(array $res, string $action, array $allowed = []): void
    {
        $status = (int) $res['status'];
        if (in_array($status, $allowed, true)) {
            return;
        }
        if ($status >= 200 && $status < 300) {
            return;
        }
        throw new \RuntimeException($action . ' failed: HTTP ' . $status . ' ' . substr((string) $res['body'], 0, 500));
    }

    private function containerPath(): string
    {
        return '/' . $this->container;
    }

    private function blobPathRaw(string $remoteBlobPath): string
    {
        return '/' . $this->container . '/' . ltrim($remoteBlobPath, '/');
    }

    private function createContainerIfNotExists(): void
    {
        $res = $this->azureRequest('PUT', $this->containerPath(), ['restype' => 'container'], '');
        if ($res['status'] === 201 || $res['status'] === 200) {
            return;
        }
        if ($res['status'] === 409 && str_contains($res['body'], 'ContainerAlreadyExists')) {
            return;
        }
        throw new \RuntimeException('failed to create or access container [' . $this->container . ']: HTTP ' . $res['status'] . ' ' . substr($res['body'], 0, 400));
    }

    /** @return array{0:\DOMDocument,1:\DOMXPath} */
    private function loadXml(string $xml): array
    {
        $dom = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            throw new \RuntimeException('failed to parse Azure XML response');
        }
        return [$dom, new \DOMXPath($dom)];
    }

    /** @return array<int,array{name:string,size:int,modified:int,created:int,content_type:string,metadata:array<string,string>}> */
    private function flattenListBlobs(string $prefix): array
    {
        $prefix = self::ensureTrailingSlash($prefix);
        if ($prefix === '/') {
            $prefix = '';
        }
        $items = [];
        $marker = '';
        $safety = 0;
        while (true) {
            $query = [
                'restype' => 'container',
                'comp' => 'list',
                'prefix' => $prefix,
                'include' => 'metadata',
            ];
            if ($marker !== '') {
                $query['marker'] = $marker;
            }
            $res = $this->azureRequest('GET', $this->containerPath(), $query);
            $this->assertOk($res, 'list blobs');
            [, $xp] = $this->loadXml($res['body']);
            $blobNodes = $xp->query('//*[local-name()="Blobs"]/*[local-name()="Blob"]');
            if ($blobNodes !== false) {
                foreach ($blobNodes as $node) {
                    $nameNode = $xp->query('./*[local-name()="Name"]', $node)->item(0);
                    $name = $nameNode ? $nameNode->textContent : '';
                    $size = 0;
                    $modified = 0;
                    $created = 0;
                    $contentType = '';
                    $propNode = $xp->query('./*[local-name()="Properties"]', $node)->item(0);
                    if ($propNode !== null) {
                        foreach ($propNode->childNodes as $prop) {
                            if (!($prop instanceof \DOMElement)) {
                                continue;
                            }
                            $ln = strtolower($prop->localName);
                            if ($ln === 'content-length') {
                                $size = (int) trim($prop->textContent);
                            } elseif ($ln === 'last-modified') {
                                $modified = Util::parseTime(trim($prop->textContent));
                            } elseif ($ln === 'creation-time') {
                                $created = Util::parseTime(trim($prop->textContent));
                            } elseif ($ln === 'content-type') {
                                $contentType = trim($prop->textContent);
                            }
                        }
                    }
                    $metadata = [];
                    $metaNode = $xp->query('./*[local-name()="Metadata"]', $node)->item(0);
                    if ($metaNode !== null) {
                        foreach ($metaNode->childNodes as $m) {
                            if ($m instanceof \DOMElement) {
                                $metadata[strtolower($m->localName)] = $m->textContent;
                            }
                        }
                    }
                    $items[] = [
                        'name' => $name,
                        'size' => $size,
                        'modified' => $modified,
                        'created' => $created ?: $modified,
                        'content_type' => $contentType,
                        'metadata' => $metadata,
                    ];
                }
            }
            $nextNode = $xp->query('//*[local-name()="EnumerationResults"]/*[local-name()="NextMarker"]')->item(0);
            $next = $nextNode ? trim($nextNode->textContent) : '';
            if ($next === '' || ++$safety > 10000) {
                break;
            }
            $marker = $next;
        }
        return $items;
    }

    /** @param array{name:string,size:int,content_type:string,metadata:array<string,string>} $blob */
    private function isDirectoryBlob(array $blob): bool
    {
        if (str_ends_with($blob['name'], '/')) {
            return true;
        }
        $meta = $blob['metadata'];
        if (strtolower($meta['hdi_isfolder'] ?? '') === 'true') {
            return true;
        }
        if (strtolower($meta['is_directory'] ?? '') === 'true') {
            return true;
        }
        $ct = strtolower($blob['content_type']);
        if ($blob['size'] === 0 && ($ct === 'application/directory' || $ct === 'directory')) {
            return true;
        }
        return false;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $prefix = self::ensureTrailingSlash($this->remotePath($dir));
        if ($prefix === '/') {
            $prefix = '';
        }
        $out = [];
        $marker = '';
        $safety = 0;
        while (true) {
            $query = [
                'restype' => 'container',
                'comp' => 'list',
                'delimiter' => '/',
                'prefix' => $prefix,
            ];
            if ($marker !== '') {
                $query['marker'] = $marker;
            }
            $res = $this->azureRequest('GET', $this->containerPath(), $query);
            $this->assertOk($res, 'list blobs');
            [, $xp] = $this->loadXml($res['body']);
            $prefixNodes = $xp->query('//*[local-name()="Blobs"]/*[local-name()="BlobPrefix"]');
            if ($prefixNodes !== false) {
                foreach ($prefixNodes as $pn) {
                    $nameNode = $xp->query('./*[local-name()="Name"]', $pn)->item(0);
                    $raw = $nameNode ? trim($nameNode->textContent) : '';
                    $raw = rtrim($raw, '/');
                    if ($raw === '') {
                        continue;
                    }
                    $internal = $this->internalFromRemote($raw);
                    $name = Path::base($raw);
                    if ($name === '') {
                        continue;
                    }
                    $o = Obj::dir($name);
                    $o->path = $internal;
                    $o->provider = 'Azure Blob Storage';
                    $out[] = $o;
                }
            }
            $blobNodes = $xp->query('//*[local-name()="Blobs"]/*[local-name()="Blob"]');
            if ($blobNodes !== false) {
                foreach ($blobNodes as $node) {
                    $nameNode = $xp->query('./*[local-name()="Name"]', $node)->item(0);
                    $raw = $nameNode ? $nameNode->textContent : '';
                    if ($raw === '' || str_ends_with($raw, '/')) {
                        continue;
                    }
                    $size = 0;
                    $modified = 0;
                    $created = 0;
                    $propNode = $xp->query('./*[local-name()="Properties"]', $node)->item(0);
                    if ($propNode !== null) {
                        foreach ($propNode->childNodes as $prop) {
                            if (!($prop instanceof \DOMElement)) {
                                continue;
                            }
                            $ln = strtolower($prop->localName);
                            if ($ln === 'content-length') {
                                $size = (int) trim($prop->textContent);
                            } elseif ($ln === 'last-modified') {
                                $modified = Util::parseTime(trim($prop->textContent));
                            } elseif ($ln === 'creation-time') {
                                $created = Util::parseTime(trim($prop->textContent));
                            }
                        }
                    }
                    $internal = $this->internalFromRemote($raw);
                    $o = Obj::file(Path::base($raw), $size, $modified, $created ?: $modified);
                    $o->path = $internal;
                    $o->provider = 'Azure Blob Storage';
                    $out[] = $o;
                }
            }
            $nextNode = $xp->query('//*[local-name()="EnumerationResults"]/*[local-name()="NextMarker"]')->item(0);
            $next = $nextNode ? trim($nextNode->textContent) : '';
            if ($next === '' || ++$safety > 10000) {
                break;
            }
            $marker = $next;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->path = '/';
            $o->provider = 'Azure Blob Storage';
            return $o;
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        foreach ($this->list($parent) as $o) {
            if ($o->name === $name) {
                return $o;
            }
        }
        throw new \RuntimeException('object not found');
    }

    private function blobSasUrl(string $remoteBlobPath, string $permissions, int $expireHours): string
    {
        $expiry = time() + max(1, $expireHours) * 3600;
        $se = gmdate('Y-m-d\TH:i:s\Z', $expiry);
        $blobName = ltrim($remoteBlobPath, '/');
        $canonicalResource = '/blob/' . $this->account . '/' . $this->container . '/' . $blobName;
        $signedVersion = self::API_VERSION;
        $stsParts = [
            $permissions,
            '', // signedStart
            $se,
            $canonicalResource,
            '', // signedIdentifier
            '', // signedIP
            '', // signedProtocol
            $signedVersion,
            'b', // signedResource
            '', // signedSnapshotTime
            '', // rscc
            '', // rscd
            '', // rsce
            '', // rscl
            '', // rsct
        ];
        $stringToSign = implode("\n", $stsParts);
        $sig = base64_encode(hash_hmac('sha256', $stringToSign, $this->decodedKey, true));
        $encodedBlob = Path::encodePath($blobName);
        $url = $this->endpoint . '/' . rawurlencode($this->container) . '/' . $encodedBlob;
        $params = [
            'sv' => $signedVersion,
            'sr' => 'b',
            'sp' => $permissions,
            'se' => $se,
            'sig' => $sig,
        ];
        return $url . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $remote = $this->remotePath($path);
        $url = $this->blobSasUrl($remote, 'r', $this->signUrlExpire);
        return ['kind' => 'redirect', 'url' => $url];
    }

    private function mkDir(string $remoteDir): void
    {
        $dirPath = self::ensureTrailingSlash($remoteDir);
        $res = $this->azureRequest('PUT', $this->blobPathRaw($dirPath), [], '', [
            'x-ms-blob-type' => 'BlockBlob',
            'x-ms-meta-hdi_isfolder' => 'true',
        ]);
        $this->assertOk($res, 'create directory marker', [201]);
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $remote = $this->remotePath(Path::join($parentDir, $name));
        $this->mkDir($remote);
    }

    private function copyFile(string $srcRemote, string $dstRemote): void
    {
        $srcSas = $this->blobSasUrl($srcRemote, 'r', $this->signUrlExpire);
        $res = $this->azureRequest('PUT', $this->blobPathRaw($dstRemote), [], '', [
            'x-ms-copy-source' => $srcSas,
        ]);
        $this->assertOk($res, 'copy blob', [202, 200, 201]);
    }

    private function deleteBlob(string $remoteBlob, bool $ignoreNotFound): void
    {
        $res = $this->azureRequest('DELETE', $this->blobPathRaw($remoteBlob));
        $status = (int) $res['status'];
        if ($status >= 200 && $status < 300) {
            return;
        }
        if ($ignoreNotFound && $status === 404) {
            return;
        }
        if ($status === 404) {
            throw new \RuntimeException('delete blob failed: HTTP 404 ' . substr($res['body'], 0, 300));
        }
        throw new \RuntimeException('delete blob failed: HTTP ' . $status . ' ' . substr($res['body'], 0, 300));
    }

    private function deleteFolder(string $remotePrefix): void
    {
        $prefix = self::ensureTrailingSlash($remotePrefix);
        $blobs = $this->flattenListBlobs($prefix);
        $files = [];
        $dirs = [];
        foreach ($blobs as $blob) {
            if ($this->isDirectoryBlob($blob)) {
                $dirs[] = $blob['name'];
            } else {
                $files[] = $blob['name'];
            }
        }
        foreach ($files as $f) {
            $this->deleteBlob($f, true);
        }
        // Delete deeper directory markers first.
        usort($dirs, static fn (string $a, string $b): int => substr_count($b, '/') <=> substr_count($a, '/'));
        foreach ($dirs as $d) {
            $this->deleteBlob($d, true);
            if (str_ends_with($d, '/')) {
                $this->deleteBlob(rtrim($d, '/'), true);
            }
        }
        // Also try both marker forms (with and without trailing slash), ignoring 404.
        $this->deleteBlob(rtrim($prefix, '/'), true);
        $this->deleteBlob($prefix, true);
    }

    private function moveOrRenameDir(string $srcRemote, string $dstRemote, bool $deleteSource): void
    {
        $srcPrefix = self::ensureTrailingSlash($srcRemote);
        $dstBase = rtrim($dstRemote, '/');
        $blobs = $this->flattenListBlobs($srcPrefix);
        $copied = 0;
        foreach ($blobs as $blob) {
            $srcName = $blob['name'];
            if ($srcName === $srcPrefix && $this->isDirectoryBlob($blob)) {
                continue;
            }
            $rel = str_starts_with($srcName, $srcPrefix) ? substr($srcName, strlen($srcPrefix)) : $srcName;
            $itemDst = Path::join($dstBase, $rel);
            if ($this->isDirectoryBlob($blob) || str_ends_with($srcName, '/')) {
                $this->mkDir($itemDst);
            } else {
                $this->copyFile($srcName, $itemDst);
            }
            $copied++;
        }
        if ($copied === 0) {
            $this->mkDir($dstBase);
        }
        if ($deleteSource) {
            try {
                $this->deleteFolder($srcRemote);
            } catch (\Throwable) {
                try {
                    $this->deleteFolder($srcRemote);
                } catch (\Throwable) {
                }
            }
        }
    }

    private function copyDir(string $srcRemote, string $dstRemote): void
    {
        $srcPrefix = self::ensureTrailingSlash($srcRemote);
        $dstBase = rtrim($dstRemote, '/');
        $blobs = $this->flattenListBlobs($srcPrefix);
        $copied = 0;
        foreach ($blobs as $blob) {
            $srcName = $blob['name'];
            if ($srcName === $srcPrefix) {
                continue;
            }
            $rel = str_starts_with($srcName, $srcPrefix) ? substr($srcName, strlen($srcPrefix)) : $srcName;
            $itemDst = Path::join($dstBase, $rel);
            if ($this->isDirectoryBlob($blob) || str_ends_with($srcName, '/')) {
                $this->mkDir($itemDst);
            } else {
                $this->copyFile($srcName, $itemDst);
            }
            $copied++;
        }
        if ($copied === 0) {
            $this->mkDir($dstBase);
        }
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcObj = $this->get($srcPath);
        $srcRemote = $this->remotePath($srcPath);
        $name = $newName !== '' ? $newName : Path::base($srcPath);
        $dstRemote = Path::join($this->remotePath($dstDir), $name);
        if ($srcObj->isDir) {
            $this->moveOrRenameDir($srcRemote, $dstRemote, true);
        } else {
            $this->copyFile($srcRemote, $dstRemote);
            try {
                $this->deleteBlob($srcRemote, false);
            } catch (\Throwable) {
            }
        }
    }

    public function rename(string $path, string $newName): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $srcObj = $this->get($path);
        $srcRemote = $this->remotePath($path);
        $dstRemote = Path::join(Path::dir($srcRemote), $newName);
        if ($srcObj->isDir) {
            $this->moveOrRenameDir($srcRemote, $dstRemote, true);
        } else {
            $this->copyFile($srcRemote, $dstRemote);
            try {
                $this->deleteBlob($srcRemote, false);
            } catch (\Throwable) {
            }
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcObj = $this->get($srcPath);
        $srcRemote = $this->remotePath($srcPath);
        $name = $newName !== '' ? $newName : Path::base($srcPath);
        $dstRemote = Path::join($this->remotePath($dstDir), $name);
        if ($srcObj->isDir) {
            $this->copyDir($srcRemote, $dstRemote);
        } else {
            $this->copyFile($srcRemote, $dstRemote);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $remote = $this->remotePath($path);
        if ($isDir) {
            $this->deleteFolder($remote);
            return;
        }
        $this->deleteBlob($remote, false);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $remote = $this->remotePath(Path::join($dstDir, $name));
        $size = (int) filesize($sourceFile);
        $mime = 'application/octet-stream';
        if (class_exists(\finfo::class)) {
            $fi = new \finfo(FILEINFO_MIME_TYPE);
            $m = $fi->file($sourceFile);
            if (is_string($m) && $m !== '') {
                $mime = $m;
            }
        }
        $blockSize = 4 * 1024 * 1024;
        if ($size > 1024 * 1024 * 1024) {
            $blockSize = 16 * 1024 * 1024;
        } elseif ($size > 256 * 1024 * 1024) {
            $blockSize = 8 * 1024 * 1024;
        }
        if ($size <= self::MAX_SINGLE_PUT && $size <= $blockSize) {
            if ($size === 0) {
                $res = $this->azureRequest('PUT', $this->blobPathRaw($remote), [], '', [
                    'x-ms-blob-type' => 'BlockBlob',
                    'Content-Type' => $mime,
                    'x-ms-blob-content-type' => $mime,
                ]);
            } else {
                $res = $this->azureRequest('PUT', $this->blobPathRaw($remote), [], null, [
                    'x-ms-blob-type' => 'BlockBlob',
                    'Content-Type' => $mime,
                    'x-ms-blob-content-type' => $mime,
                ], [
                    'upload_file' => $sourceFile,
                    'in_filesize' => $size,
                ]);
            }
            $this->assertOk($res, 'upload blob', [201]);
            return;
        }
        // Block upload + commit block list.
        $fh = fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        $blockIds = [];
        try {
            $remaining = $size;
            $part = 0;
            while ($remaining > 0) {
                $want = min($blockSize, $remaining);
                $data = '';
                while (strlen($data) < $want) {
                    $chunk = fread($fh, $want - strlen($data));
                    if ($chunk === false || $chunk === '') {
                        throw new \RuntimeException('failed to read upload block');
                    }
                    $data .= $chunk;
                }
                $remaining -= strlen($data);
                $part++;
                $blockId = base64_encode(sprintf('%06d', $part));
                $blockIds[] = $blockId;
                $res = $this->azureRequest('PUT', $this->blobPathRaw($remote), [
                    'comp' => 'block',
                    'blockid' => $blockId,
                ], $data, ['Content-Type' => 'application/octet-stream']);
                $this->assertOk($res, 'upload block', [201]);
            }
        } finally {
            fclose($fh);
        }
        $xml = '<?xml version="1.0" encoding="utf-8"?><BlockList>';
        foreach ($blockIds as $id) {
            $xml .= '<Latest>' . $id . '</Latest>';
        }
        $xml .= '</BlockList>';
        $res = $this->azureRequest('PUT', $this->blobPathRaw($remote), ['comp' => 'blocklist'], $xml, [
            'Content-Type' => 'application/xml',
            'x-ms-blob-content-type' => $mime,
        ]);
        $this->assertOk($res, 'commit block list', [201]);
    }

    public function details(): ?array
    {
        return null;
    }
}
