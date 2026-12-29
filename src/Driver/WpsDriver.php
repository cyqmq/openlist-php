<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/wps (WPS personal / business drive via kdocs API).
 */
final class WpsDriver extends AbstractDriver
{
    private const ENDPOINT_BUSINESS = 'https://365.kdocs.cn';
    private const ENDPOINT_PERSONAL = 'https://drive.wps.cn';

    private string $cookie = '';
    private string $mode = 'Personal';
    private string $customUA = '';
    private string $rootFolderPath = '/';
    /** @var array<string,mixed>|null */
    private ?array $login = null;
    private bool $personal = true;
    /** @var array<string,mixed>|null */
    private ?array $baseNode = null;

    public static function info(): array
    {
        return self::metaInfo('WPS');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->cookie = (string) ($this->addition['cookie'] ?? '');
        if (trim($this->cookie) === '') {
            throw new \RuntimeException('cookie is empty');
        }
        $this->mode = (string) ($this->addition['mode'] ?? 'Personal');
        $this->customUA = trim((string) ($this->addition['custom_ua'] ?? ''));
        $this->rootFolderPath = (string) ($this->addition['root_folder_path'] ?? '/');
        $res = Http::request('GET', 'https://account.kdocs.cn/api/v3/islogin', null, $this->baseHeaders(), ['timeout' => 30]);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('failed to check login status, status code: ' . $res['status'] . ', body: ' . substr($res['body'], 0, 300));
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $this->login = $json;
        $this->personal = !self::toBool($json['is_company_account'] ?? null, false);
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

    private function getUA(): string
    {
        if ($this->customUA !== '') {
            return $this->customUA;
        }
        return 'Mozilla/5.0 (Macintosh; Apple macOS 26_1_0) AppleWebKit/537.36 (KHTML, like Gecko) Safari/537.36 Chrome/142.0.0.0 OpenList/425.6.30';
    }

    /** @return array<int,string> */
    private function baseHeaders(): array
    {
        return [
            'Cookie: ' . $this->cookie,
            'Accept: application/json',
            'User-Agent: ' . $this->getUA(),
        ];
    }

    /** @return array<int,string> */
    private function jsonHeaders(): array
    {
        return array_merge($this->baseHeaders(), [
            'Content-Type: application/json',
            'Origin: ' . $this->driveHost(),
        ]);
    }

    private function isPersonal(): bool
    {
        if ($this->login !== null) {
            return !self::toBool($this->login['is_company_account'] ?? null, false);
        }
        return trim($this->mode) === 'Personal';
    }

    private function driveHost(): string
    {
        return $this->isPersonal() ? self::ENDPOINT_PERSONAL : self::ENDPOINT_BUSINESS;
    }

    private function drivePrefix(): string
    {
        return $this->isPersonal() ? '' : '/3rd/drive';
    }

    private function driveURL(string $path): string
    {
        return $this->driveHost() . $this->drivePrefix() . $path;
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function httpReq(string $method, string $url, ?array $body = null, bool $json = true): array
    {
        $raw = null;
        if ($body !== null) {
            $raw = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return Http::request($method, $url, $raw, $json ? $this->jsonHeaders() : $this->baseHeaders(), ['timeout' => 60]);
    }

    /** @param array<string,mixed> $json */
    private function checkAPI(int $status, array $json): void
    {
        $result = (string) ($json['result'] ?? '');
        $msg = (string) ($json['msg'] ?? '');
        if ($result !== '' && $result !== 'ok') {
            if ($msg === '') {
                $msg = 'unknown error';
            }
            throw new \RuntimeException($result . ': ' . $msg);
        }
        if ($status >= 400) {
            if ($msg !== '') {
                throw new \RuntimeException($msg);
            }
            throw new \RuntimeException('http error: ' . $status);
        }
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function getGroups(): array
    {
        if ($this->mode === 'Personal') {
            $res = Http::request('GET', $this->driveURL('/api/v3/groups'), null, $this->baseHeaders(), ['timeout' => 60]);
            $json = is_array($res['json']) ? $res['json'] : [];
            $this->checkAPI($res['status'], $json);
            $out = [];
            foreach ((array) ($json['groups'] ?? []) as $g) {
                if (is_array($g)) {
                    $out[] = [
                        'companyId' => 0,
                        'groupId' => (int) ($g['id'] ?? 0),
                        'name' => (string) ($g['name'] ?? ''),
                        'type' => '',
                    ];
                }
            }
            return $out;
        }
        if ($this->mode === 'Business') {
            $companyId = (int) ($this->login['companyid'] ?? 0);
            $url = self::ENDPOINT_BUSINESS . '/3rd/plus/groups/v1/companies/' . $companyId . '/users/self/groups/private';
            $res = Http::request('GET', $url, null, $this->baseHeaders(), ['timeout' => 60]);
            if ($res['status'] >= 400) {
                throw new \RuntimeException('http error: ' . $res['status']);
            }
            $json = is_array($res['json']) ? $res['json'] : [];
            $out = [];
            foreach ((array) ($json['groups'] ?? []) as $g) {
                if (is_array($g)) {
                    $out[] = [
                        'companyId' => (int) ($g['company_id'] ?? 0),
                        'groupId' => (int) ($g['group_id'] ?? 0),
                        'name' => (string) ($g['name'] ?? ''),
                        'type' => (string) ($g['type'] ?? ''),
                    ];
                }
            }
            return $out;
        }
        throw new \RuntimeException('unsupported mode: ' . $this->mode);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function getFiles(int $groupID, int $parentID): array
    {
        $files = [];
        $nextOffset = 0;
        for ($i = 0; $i < 50; $i++) {
            $q = http_build_query(['parentid' => (string) $parentID, 'offset' => (string) $nextOffset], '', '&', PHP_QUERY_RFC3986);
            $url = $this->driveURL('/api/v5/groups/' . $groupID . '/files') . '?' . $q;
            $res = Http::request('GET', $url, null, $this->baseHeaders(), ['timeout' => 60]);
            if ($res['status'] >= 400) {
                throw new \RuntimeException('http error: ' . $res['status']);
            }
            $json = is_array($res['json']) ? $res['json'] : [];
            foreach ((array) ($json['files'] ?? []) as $f) {
                if (is_array($f)) {
                    $files[] = $f;
                }
            }
            $next = array_key_exists('next_offset', $json) ? (int) $json['next_offset'] : -1;
            if ($next === -1) {
                break;
            }
            $nextOffset = $next;
        }
        return $files;
    }

    private function fileToNode(array $f, int $fallbackGroupId = 0): array
    {
        $type = (string) ($f['ftype'] ?? '');
        $isFolder = $type === 'folder';
        $downloadAcl = (int) ($f['file_perms_acl']['download'] ?? 0);
        $canDownload = !$isFolder && ($downloadAcl !== 0 || $this->isPersonal());
        return [
            'kind' => $isFolder ? 'folder' : 'file',
            'groupId' => (int) ($f['groupid'] ?? $fallbackGroupId),
            'fileId' => (int) ($f['id'] ?? 0),
            'hasFile' => true,
            'name' => (string) ($f['fname'] ?? ''),
            'size' => (int) ($f['fsize'] ?? 0),
            'ctime' => (int) ($f['ctime'] ?? 0),
            'mtime' => (int) ($f['mtime'] ?? 0),
            'canDownload' => $canDownload,
        ];
    }

    /** @return array<string,mixed> */
    private function baseNode(): array
    {
        if ($this->baseNode !== null) {
            return $this->baseNode;
        }
        $rootPath = trim($this->rootFolderPath);
        if ($rootPath === '' || $rootPath === '/') {
            $this->baseNode = ['kind' => 'root', 'groupId' => 0, 'fileId' => 0, 'hasFile' => false, 'name' => 'root', 'size' => 0, 'ctime' => 0, 'mtime' => 0, 'canDownload' => false];
            return $this->baseNode;
        }
        $parts = explode('/', trim($rootPath, '/'));
        $groups = $this->getGroups();
        $current = null;
        foreach ($groups as $g) {
            if ($g['name'] === $parts[0]) {
                $current = ['kind' => 'group', 'groupId' => (int) $g['groupId'], 'fileId' => 0, 'hasFile' => false, 'name' => $g['name'], 'size' => 0, 'ctime' => 0, 'mtime' => 0, 'canDownload' => false];
                break;
            }
        }
        if ($current === null) {
            throw new \RuntimeException('root path "' . $rootPath . '" not found');
        }
        $parentID = 0;
        $rest = array_slice($parts, 1);
        foreach ($rest as $name) {
            $files = $this->getFiles((int) $current['groupId'], $parentID);
            $next = null;
            foreach ($files as $f) {
                if ((string) ($f['ftype'] ?? '') === 'folder' && (string) ($f['fname'] ?? '') === $name) {
                    $next = $this->fileToNode($f, (int) $current['groupId']);
                    break;
                }
            }
            if ($next === null) {
                throw new \RuntimeException('root path "' . $rootPath . '" not found');
            }
            $current = $next;
            $parentID = (int) $current['fileId'];
        }
        $this->baseNode = $current;
        return $this->baseNode;
    }

    /** @return array<string,mixed> */
    private function resolveNode(string $path): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $current = $this->baseNode();
        if ($path === '/') {
            return $current;
        }
        foreach (explode('/', trim($path, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            if ($current['kind'] === 'root') {
                $found = null;
                foreach ($this->getGroups() as $g) {
                    if ($g['name'] === $seg) {
                        $found = ['kind' => 'group', 'groupId' => (int) $g['groupId'], 'fileId' => 0, 'hasFile' => false, 'name' => $g['name'], 'size' => 0, 'ctime' => 0, 'mtime' => 0, 'canDownload' => false];
                        break;
                    }
                }
                if ($found === null) {
                    throw new \RuntimeException('object not found');
                }
                $current = $found;
                continue;
            }
            if ($current['kind'] === 'group' || $current['kind'] === 'folder') {
                $parentID = ($current['kind'] === 'folder' && !empty($current['hasFile'])) ? (int) $current['fileId'] : 0;
                $found = null;
                foreach ($this->getFiles((int) $current['groupId'], $parentID) as $f) {
                    if ((string) ($f['fname'] ?? '') === $seg) {
                        $found = $this->fileToNode($f, (int) $current['groupId']);
                        break;
                    }
                }
                if ($found === null) {
                    throw new \RuntimeException('object not found');
                }
                $current = $found;
                continue;
            }
            throw new \RuntimeException('object not found');
        }
        return $current;
    }

    /** @param array<string,mixed> $node */
    private function nodeToObj(array $node, string $internalPath): Obj
    {
        $isDir = in_array($node['kind'] ?? '', ['root', 'group', 'folder'], true);
        $name = (string) ($node['name'] ?? Path::base($internalPath));
        if ($isDir) {
            $obj = Obj::dir($name, (int) ($node['mtime'] ?? 0), (int) ($node['ctime'] ?? 0));
            $obj->size = 0;
        } else {
            $obj = Obj::file($name, (int) ($node['size'] ?? 0), (int) ($node['mtime'] ?? 0), (int) ($node['ctime'] ?? 0));
        }
        $obj->id = isset($node['fileId']) && (int) $node['fileId'] > 0 ? (string) $node['fileId'] : (string) ($node['groupId'] ?? '');
        $obj->path = $internalPath;
        $obj->provider = 'WPS';
        return $obj;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $node = $this->resolveNode($dir);
        $out = [];
        if ($node['kind'] === 'root') {
            foreach ($this->getGroups() as $g) {
                $obj = Obj::dir($g['name']);
                $obj->id = (string) $g['groupId'];
                $obj->path = Path::join($dir, $g['name']);
                $obj->provider = 'WPS';
                $out[] = $obj;
            }
            return $out;
        }
        if ($node['kind'] === 'group' || $node['kind'] === 'folder') {
            $parentID = ($node['kind'] === 'folder' && !empty($node['hasFile'])) ? (int) $node['fileId'] : 0;
            foreach ($this->getFiles((int) $node['groupId'], $parentID) as $f) {
                $child = $this->fileToNode($f, (int) $node['groupId']);
                if ($child['name'] === '') {
                    continue;
                }
                $out[] = $this->nodeToObj($child, Path::join($dir, $child['name']));
            }
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $node = $this->resolveNode($path);
        $obj = $this->nodeToObj($node, $path);
        if ($path === '/') {
            $obj->name = 'root';
            $obj->path = '/';
        }
        return $obj;
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $node = $this->resolveNode($path);
        if (($node['kind'] ?? '') !== 'file' || empty($node['hasFile'])) {
            throw new \RuntimeException('not support');
        }
        if (empty($node['canDownload'])) {
            throw new \RuntimeException('can not download');
        }
        $url = $this->driveURL('/api/v5/groups/' . (int) $node['groupId'] . '/files/' . (int) $node['fileId'] . '/download?support_checksums=sha1');
        $res = Http::request('GET', $url, null, $this->baseHeaders(), ['timeout' => 60]);
        if ($res['status'] >= 400) {
            throw new \RuntimeException('http error: ' . $res['status']);
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $dl = (string) ($json['url'] ?? '');
        if ($dl === '') {
            throw new \RuntimeException('empty download url');
        }
        return [
            'kind' => 'remote',
            'url' => $dl,
            'headers' => [
                'User-Agent' => $this->getUA(),
                'Referer' => $this->driveHost(),
            ],
            'contentLength' => (int) ($node['size'] ?? $file->size),
        ];
    }

    /** @param array<string,mixed>|null $body */
    private function doJSON(string $method, string $url, ?array $body): void
    {
        $res = $this->httpReq($method, $url, $body, true);
        $json = is_array($res['json']) ? $res['json'] : [];
        $this->checkAPI($res['status'], $json);
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $node = $this->resolveNode($parentDir);
        if (!in_array($node['kind'] ?? '', ['group', 'folder'], true)) {
            throw new \RuntimeException('not support');
        }
        $parentID = (($node['kind'] ?? '') === 'folder' && !empty($node['hasFile'])) ? (int) $node['fileId'] : 0;
        $this->doJSON('POST', $this->driveURL('/api/v5/files/folder'), [
            'groupid' => (int) $node['groupId'],
            'name' => $name,
            'parentid' => $parentID,
        ]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $src = $this->resolveNode($srcPath);
        $dst = $this->resolveNode($dstDir);
        if (!in_array($src['kind'] ?? '', ['file', 'folder'], true)) {
            throw new \RuntimeException('not support');
        }
        if (!in_array($dst['kind'] ?? '', ['group', 'folder'], true)) {
            throw new \RuntimeException('not support');
        }
        $targetParent = (($dst['kind'] ?? '') === 'folder' && !empty($dst['hasFile'])) ? (int) $dst['fileId'] : 0;
        $body = [
            'fileids' => [(int) $src['fileId']],
            'target_groupid' => (int) $dst['groupId'],
            'target_parentid' => $targetParent,
        ];
        $url = $this->driveURL('/api/v3/groups/' . (int) $src['groupId'] . '/files/batch/move');
        $this->batchTask($url, $body);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $src = $this->resolveNode($srcPath);
        $dst = $this->resolveNode($dstDir);
        if (!in_array($src['kind'] ?? '', ['file', 'folder'], true)) {
            throw new \RuntimeException('not support');
        }
        if (!in_array($dst['kind'] ?? '', ['group', 'folder'], true)) {
            throw new \RuntimeException('not support');
        }
        $targetParent = (($dst['kind'] ?? '') === 'folder' && !empty($dst['hasFile'])) ? (int) $dst['fileId'] : 0;
        $body = [
            'fileids' => [(int) $src['fileId']],
            'groupid' => (int) $src['groupId'],
            'target_groupid' => (int) $dst['groupId'],
            'target_parentid' => $targetParent,
            'duplicated_name_model' => 1,
        ];
        $url = $this->driveURL('/api/v3/groups/' . (int) $src['groupId'] . '/files/batch/copy');
        $this->batchTask($url, $body);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    /** @param array<string,mixed> $body */
    private function batchTask(string $url, array $body): void
    {
        for ($i = 0; $i < 200; $i++) {
            $res = $this->httpReq('POST', $url, $body, true);
            $json = is_array($res['json']) ? $res['json'] : [];
            if ($res['status'] === 403 && (string) ($json['result'] ?? '') === 'fileTaskDuplicated') {
                usleep(500000);
                continue;
            }
            $this->checkAPI($res['status'], $json);
            return;
        }
        throw new \RuntimeException('fileTaskDuplicated');
    }

    public function rename(string $path, string $newName): void
    {
        $node = $this->resolveNode($path);
        if (!in_array($node['kind'] ?? '', ['file', 'folder'], true)) {
            throw new \RuntimeException('not support');
        }
        $url = $this->driveURL('/api/v3/groups/' . (int) $node['groupId'] . '/files/' . (int) $node['fileId']);
        $this->doJSON('PUT', $url, ['fname' => $newName]);
    }

    public function remove(string $path, bool $isDir): void
    {
        $node = $this->resolveNode($path);
        if (!in_array($node['kind'] ?? '', ['file', 'folder'], true)) {
            throw new \RuntimeException('not support');
        }
        $url = $this->driveURL('/api/v3/groups/' . (int) $node['groupId'] . '/files/batch/delete');
        $this->batchTask($url, ['fileids' => [(int) $node['fileId']]]);
    }

    private static function normalizeETag(string $v): string
    {
        $v = trim($v);
        if (str_starts_with($v, 'W/')) {
            $v = trim(substr($v, 2));
        }
        return trim($v, '"');
    }

    /** @param array<string,string> $headers lowercase header map */
    private static function respArg(string $arg, array $headers, string $body): string
    {
        $arg = trim($arg);
        if ($arg === '') {
            return '';
        }
        $lower = strtolower($arg);
        if (str_starts_with($lower, 'header.')) {
            $h = trim(substr($arg, 7));
            if ($h === '') {
                return '';
            }
            return trim((string) ($headers[strtolower($h)] ?? ''));
        }
        if (str_starts_with($lower, 'body.')) {
            $k = trim(substr($arg, 5));
            if ($k === '') {
                return '';
            }
            $m = json_decode($body, true);
            if (is_array($m) && isset($m[$k]) && is_string($m[$k])) {
                return trim($m[$k]);
            }
        }
        return '';
    }

    private static function extractXMLTag(string $v, string $tag): string
    {
        $s = trim($v);
        if ($s === '') {
            return '';
        }
        $lt = strtolower($tag);
        $open = '<' . $lt . '>';
        $close = '</' . $lt . '>';
        $ls = strtolower($s);
        $i = strpos($ls, $open);
        if ($i === false) {
            return '';
        }
        $i += strlen($open);
        $j = strpos($ls, $close, $i);
        if ($j === false) {
            return '';
        }
        $r = trim(substr($s, $i, $j - $i));
        $r = str_replace('&quot;', '', $r);
        return trim($r, "\"'");
    }

    private static function statusOK(int $code, array $expect): bool
    {
        if ($expect === []) {
            return $code >= 200 && $code < 300;
        }
        foreach ($expect as $v) {
            if ((int) $v === $code) {
                return true;
            }
        }
        return false;
    }

    /**
     * Stream-upload a local file with an arbitrary method and headers.
     * @param array<int,string> $headerLines
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function rawUpload(string $method, string $url, array $headerLines, string $sourceFile, int $size): array
    {
        $ch = curl_init($url);
        $respHeaders = [];
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $fh,
            CURLOPT_INFILESIZE => $size,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
        ];
        curl_setopt_array($ch, $opts);
        $result = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        fclose($fh);
        curl_close($ch);
        if ($result === false) {
            throw new \RuntimeException('upload request failed: ' . $err);
        }
        return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $result];
    }

    /**
     * @return array<string,mixed>
     */
    private function createUpload(int $groupId, int $parentId, string $name, int $size, string $sha1Hex, string $sha256Hex): array
    {
        $body = [
            'group_id' => (string) $groupId,
            'name' => $name,
            'parent_id' => (string) $parentId,
            'sha1' => $sha1Hex,
            'sha256' => $sha256Hex,
            'size' => (string) $size,
        ];
        $res = $this->httpReq('PUT', $this->driveURL('/api/v5/files/upload/create_update'), $body, true);
        $resp = is_array($res['json']) ? $res['json'] : [];
        $this->checkAPI($res['status'], $resp);
        if ((string) ($resp['url'] ?? '') === '') {
            throw new \RuntimeException('empty upload url');
        }
        return $resp;
    }

    private function commitUpload(string $etag, string $key, int $groupId, int $parentId, string $name, string $sha1Hex, int $size, string $store): void
    {
        $store = trim($store);
        if ($store === '') {
            $store = 'ks3';
        }
        $storeKey = $key !== '' ? $key : '';
        $this->doJSON('POST', $this->driveURL('/api/v5/files/file'), [
            'etag' => $etag,
            'groupid' => $groupId,
            'key' => $key,
            'name' => $name,
            'parentid' => $parentId,
            'sha1' => $sha1Hex,
            'size' => $size,
            'store' => $store,
            'storekey' => $storeKey,
        ]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $node = $this->resolveNode($dstDir);
        if (!in_array($node['kind'] ?? '', ['group', 'folder'], true)) {
            throw new \RuntimeException('not support');
        }
        $parentID = (($node['kind'] ?? '') === 'folder' && !empty($node['hasFile'])) ? (int) $node['fileId'] : 0;
        $size = (int) @filesize($sourceFile);
        $sha1Hex = (string) @sha1_file($sourceFile);
        $sha256Hex = (string) @hash_file('sha256', $sourceFile);

        $uploadName = $name;
        if (str_starts_with($name, '.')) {
            $uploadName = '_' . $name;
        }
        $info = $this->createUpload((int) $node['groupId'], $parentID, $uploadName, $size, $sha1Hex, $sha256Hex);

        $method = strtoupper(trim((string) ($info['method'] ?? '')));
        if ($method === '') {
            $method = 'PUT';
        }
        $infoUrl = (string) ($info['url'] ?? '');
        $formData = is_array($info['request']['formData'] ?? null) ? $info['request']['formData'] : [];
        $reqHeaders = is_array($info['request']['headers'] ?? null) ? $info['request']['headers'] : [];
        $headerLines = [];
        foreach ($reqHeaders as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }
        $expectCode = is_array($info['response']['expect_code'] ?? null) ? $info['response']['expect_code'] : [];
        $argsETag = (string) ($info['response']['args_etag'] ?? '');
        $argsKey = (string) ($info['response']['args_key'] ?? '');
        $store = (string) ($info['store'] ?? '');

        if ($method === 'POST' && $formData !== []) {
            // multipart upload
            $filtered = [];
            foreach ($headerLines as $line) {
                if (stripos($line, 'content-type:') === 0 || stripos($line, 'content-length:') === 0) {
                    continue;
                }
                $filtered[] = $line;
            }
            $form = [];
            foreach ($formData as $k => $v) {
                $form[(string) $k] = (string) $v;
            }
            $form['file'] = new \CURLFile($sourceFile, 'application/octet-stream', $uploadName);
            $res = Http::request('POST', $infoUrl, $form, $filtered, ['form' => true, 'timeout' => 0, 'follow' => false]);
            $status = (int) $res['status'];
            $headers = $res['headers'];
            $body = (string) $res['body'];
        } else {
            $filtered = [];
            foreach ($headerLines as $line) {
                if (stripos($line, 'content-length:') === 0) {
                    continue;
                }
                $filtered[] = $line;
            }
            $filtered[] = 'Content-Length: ' . $size;
            $r = $this->rawUpload($method, $infoUrl, $filtered, $sourceFile, $size);
            $status = $r['status'];
            $headers = $r['headers'];
            $body = $r['body'];
        }

        if (!self::statusOK($status, $expectCode)) {
            throw new \RuntimeException('http error: ' . $status);
        }
        $etag = self::normalizeETag(self::respArg($argsETag, $headers, $body));
        if ($etag === '') {
            $etag = self::normalizeETag((string) ($headers['etag'] ?? ''));
        }
        $key = trim(self::respArg($argsKey, $headers, $body));
        if ($key === '') {
            $key = trim((string) ($headers['x-obs-save-key'] ?? ''));
        }
        $sha1FromServer = '';
        $pr = json_decode($body, true);
        if (is_array($pr)) {
            $sha1FromServer = trim((string) ($pr['newfilename'] ?? ''));
            if ($sha1FromServer === '') {
                $sha1FromServer = trim((string) ($pr['sha1'] ?? ''));
            }
            if ($etag === '' && (string) ($pr['md5'] ?? '') !== '') {
                $etag = trim((string) $pr['md5']);
            }
        }
        if ($sha1FromServer === '') {
            $v = self::extractXMLTag($body, 'ETag');
            if ($v !== '') {
                $sha1FromServer = $v;
                if ($etag === '') {
                    $etag = $v;
                }
            }
        }
        if ($sha1FromServer === '' && strlen($key) === 40) {
            $sha1FromServer = $key;
        }
        if ($sha1FromServer === '') {
            $sha1FromServer = $sha1Hex;
        }
        if ($etag === '') {
            throw new \RuntimeException('empty etag');
        }
        if ($sha1FromServer === '') {
            throw new \RuntimeException('empty sha1');
        }
        $commitKey = '';
        if (trim($argsKey) !== '') {
            $commitKey = $key;
            if ($commitKey === '') {
                $commitKey = $sha1FromServer;
            }
        }
        $this->commitUpload($etag, $commitKey, (int) $node['groupId'], $parentID, $uploadName, $sha1FromServer, $size, $store);
    }

    public function details(): ?array
    {
        try {
            if ($this->isPersonal()) {
                $res = Http::request('GET', self::ENDPOINT_PERSONAL . '/api/v3/spaces', null, $this->baseHeaders(), ['timeout' => 60]);
                if ($res['status'] >= 400) {
                    throw new \RuntimeException('http error: ' . $res['status']);
                }
                $json = is_array($res['json']) ? $res['json'] : [];
                $total = (int) ($json['total'] ?? 0);
                $used = (int) ($json['used'] ?? 0);
                return ['total_space' => $total, 'used_space' => $used, 'free_space' => max(0, $total - $used)];
            }
            $companyId = (int) ($this->login['companyid'] ?? 0);
            $res = Http::request('GET', self::ENDPOINT_BUSINESS . '/3rd/plussvr/compose/v1/u/companies/batch/service-space?comp_ids=' . $companyId, null, $this->baseHeaders(), ['timeout' => 60]);
            if ($res['status'] >= 400) {
                throw new \RuntimeException('http error: ' . $res['status']);
            }
            $json = is_array($res['json']) ? $res['json'] : [];
            $info = is_array($json['info'] ?? null) ? $json['info'] : [];
            if ($info === []) {
                throw new \RuntimeException('empty service space info');
            }
            foreach ($info as $it) {
                if (is_array($it) && (int) ($it['id'] ?? 0) === $companyId) {
                    $total = (int) ($it['space_total'] ?? 0);
                    $used = (int) ($it['space_used'] ?? 0);
                    return ['total_space' => $total, 'used_space' => $used, 'free_space' => max(0, $total - $used)];
                }
            }
            throw new \RuntimeException('service space info not found for company ID: ' . $companyId);
        } catch (\Throwable) {
            return null;
        }
    }
}
