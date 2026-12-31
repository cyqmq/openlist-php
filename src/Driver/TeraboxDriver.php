<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;

/**
 * Port of drivers/terabox (TeraBox web API).
 *
 * Supports cookie login check, jsToken refresh, domain-prefix redirects,
 * paginated listing, official signed download links / crack filemetas links,
 * mkdir/move/rename/copy/delete and chunked superfile2 upload with MD5 checks.
 */
final class TeraboxDriver extends AbstractDriver
{
    private const INITIAL_CHUNK_SIZE = 4194304;         // 4 MiB
    private const INITIAL_SIZE_THRESHOLD = 4294967296;  // 4 GiB
    private const UA = 'terabox;1.37.0.7;PC;PC-Windows;10.0.22631;WindowsTeraBox';

    private string $cookie = '';
    private string $downloadApi = 'official';
    private string $orderBy = 'name';
    private string $orderDirection = 'asc';
    private string $rootFolder = '/';
    private string $jsToken = '';
    private string $baseUrl = 'https://www.terabox.com';
    private string $urlDomainPrefix = 'jp';

    public static function info(): array
    {
        return self::metaInfo('Terabox');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->cookie = trim((string) ($this->addition['cookie'] ?? ''));
        if ($this->cookie === '') {
            throw new \RuntimeException('cookie is required');
        }
        $api = trim((string) ($this->addition['download_api'] ?? ''));
        $this->downloadApi = $api !== '' ? $api : 'official';
        $ob = trim((string) ($this->addition['order_by'] ?? ''));
        $this->orderBy = $ob !== '' ? $ob : 'name';
        $od = strtolower(trim((string) ($this->addition['order_direction'] ?? 'asc')));
        $this->orderDirection = $od === 'desc' ? 'desc' : 'asc';
        $root = trim((string) ($this->addition['root_folder_path'] ?? ''));
        $this->rootFolder = $root === '' ? '/' : Path::fixAndClean($root);
        $this->baseUrl = 'https://www.terabox.com';
        $this->urlDomainPrefix = 'jp';
        $this->jsToken = '';

        $body = $this->getApi('/api/check/login', []);
        $json = json_decode($body, true);
        $errno = is_array($json) ? (int) ($json['errno'] ?? 0) : 0;
        if ($errno !== 0) {
            if ($errno === 9000) {
                throw new \RuntimeException('terabox is not yet available in this area');
            }
            throw new \RuntimeException('failed to check login status according to cookie');
        }
    }

    private function remotePath(string $internal): string
    {
        $internal = Path::fixAndClean('/' . ltrim($internal, '/'));
        if ($this->rootFolder === '/') {
            return $internal;
        }
        return $internal === '/' ? $this->rootFolder : Path::join($this->rootFolder, $internal);
    }

    private static function encodeUriComponent(string $str): string
    {
        return str_replace('%7E', '~', rawurlencode($str));
    }

    private function getStrBetween(string $raw, string $start, string $end): string
    {
        $pattern = '/' . preg_quote($start, '/') . '(.*?)' . preg_quote($end, '/') . '/s';
        if (preg_match($pattern, $raw, $m)) {
            return $m[1];
        }
        return '';
    }

    private function resetJsToken(): void
    {
        $res = Http::request('GET', $this->baseUrl, null, [
            'Cookie' => $this->cookie,
            'Accept' => 'application/json, text/plain, */*',
            'Referer' => $this->baseUrl,
            'User-Agent' => self::UA,
            'X-Requested-With' => 'XMLHttpRequest',
        ], ['timeout' => 60]);
        $html = $res['body'];
        $token = $this->getStrBetween(
            $html,
            '`function%20fn%28a%29%7Bwindow.jsToken%20%3D%20a%7D%3Bfn%28%22',
            '%22%29`'
        );
        if ($token === '') {
            throw new \RuntimeException('jsToken not found, html: ' . substr($html, 0, 500));
        }
        $this->jsToken = $token;
    }

    /**
     * Core request method mirroring the upstream request() with jsToken refresh
     * and Url-Domain-Prefix redirect handling.
     *
     * @param array<string,string> $query extra query params
     * @param mixed $body
     * @param array<string,mixed> $options Http options
     */
    private function request(string $rurl, string $method, array $query = [], mixed $body = null, array $options = [], bool $noRetry = false, int $depth = 0): string
    {
        $headers = array_merge([
            'Cookie' => $this->cookie,
            'Accept' => 'application/json, text/plain, */*',
            'Referer' => $this->baseUrl,
            'User-Agent' => self::UA,
            'X-Requested-With' => 'XMLHttpRequest',
        ], is_array($options['headers'] ?? null) ? $options['headers'] : []);
        $httpOptions = $options;
        unset($httpOptions['headers']);
        $httpOptions = array_merge(['timeout' => 120], $httpOptions);
        $params = [
            'app_id' => '250528',
            'web' => '1',
            'channel' => 'dubox',
            'clienttype' => '0',
            'jsToken' => $this->jsToken,
        ];
        foreach ($query as $k => $v) {
            $params[(string) $k] = (string) $v;
        }
        $fullUrl = str_starts_with($rurl, 'https://') ? $rurl : $this->baseUrl . $rurl;
        $fullUrl .= (str_contains($fullUrl, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $res = Http::request($method, $fullUrl, $body, $headers, $httpOptions);
        $json = json_decode($res['body'], true);
        $errno = is_array($json) ? (int) ($json['errno'] ?? 0) : 0;
        if (($errno === 4000023 || $errno === 450016)) {
            $this->resetJsToken();
            if (!$noRetry && $depth < 3) {
                return $this->request($rurl, $method, $query, $body, $options, true, $depth + 1);
            }
        } elseif ($errno === -6) {
            $prefix = (string) ($res['headers']['url-domain-prefix'] ?? '');
            if ($prefix !== '') {
                $this->urlDomainPrefix = $prefix;
                $this->baseUrl = 'https://' . $prefix . '.terabox.com';
                if ($depth < 3) {
                    return $this->request($rurl, $method, $query, $body, $options, $noRetry, $depth + 1);
                }
            }
        }
        return $res['body'];
    }

    /** @param array<string,string> $params */
    private function getApi(string $pathname, array $params = []): string
    {
        return $this->request($pathname, 'GET', $params);
    }

    /** @param array<string,string> $params */
    private function post(string $pathname, array $params, string $rawBody): string
    {
        return $this->request($pathname, 'POST', $params, $rawBody, [
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
        ]);
    }

    /**
     * @param array<string,string> $params
     * @param array<string,string> $data
     */
    private function postForm(string $pathname, array $params, array $data): string
    {
        return $this->request($pathname, 'POST', $params, $data, ['form_urlencoded' => true]);
    }

    /**
     * @param array<string,string> $params
     */
    private function postMultipart(string $pathname, array $params, string $fileField, string $fileName, string $tempFile): string
    {
        return $this->request($pathname, 'POST', $params, [
            $fileField => new \CURLFile($tempFile, 'application/octet-stream', $fileName),
        ], ['form' => true, 'timeout' => 120]);
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $dir): array
    {
        $page = 1;
        $num = 100;
        $params = ['dir' => $dir];
        if ($this->orderBy !== '') {
            $params['order'] = $this->orderBy;
            if ($this->orderDirection === 'desc') {
                $params['desc'] = '1';
            }
        }
        $result = [];
        $safety = 0;
        while (true) {
            $params['page'] = (string) $page;
            $params['num'] = (string) $num;
            $body = $this->getApi('/api/list', $params);
            $json = json_decode($body, true);
            if (!is_array($json)) {
                throw new \RuntimeException('invalid list response');
            }
            $errno = (int) ($json['errno'] ?? 0);
            if ($errno === 9000) {
                throw new \RuntimeException('terabox is not yet available in this area');
            }
            $list = $json['list'] ?? [];
            if (!is_array($list) || count($list) === 0) {
                break;
            }
            foreach ($list as $f) {
                if (is_array($f)) {
                    $result[] = $f;
                }
            }
            if (++$safety > 100000) {
                break;
            }
            $page++;
        }
        return $result;
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f): Obj
    {
        $isDir = (int) ($f['isdir'] ?? 0) === 1;
        $name = (string) ($f['server_filename'] ?? '');
        $size = (int) ($f['size'] ?? 0);
        $modified = (int) ($f['server_mtime'] ?? 0);
        $obj = $isDir ? Obj::dir($name, $modified, $modified) : Obj::file($name, $size, $modified, $modified);
        $obj->id = (string) ($f['fs_id'] ?? '');
        $thumb = $f['thumbs']['url3'] ?? '';
        $obj->thumb = (string) $thumb;
        $obj->provider = 'Terabox';
        return $obj;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $files = $this->getFiles($this->remotePath($dir));
        $out = [];
        foreach ($files as $f) {
            $obj = $this->fileToObj($f);
            if ($obj->name === '') {
                continue;
            }
            $obj->path = Path::join($dir, $obj->name);
            $out[] = $obj;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->path = '/';
            $o->provider = 'Terabox';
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

    /** @param array{server_mtime?:int,fs_id?:int} $f */
    private function genSign(): string
    {
        $body = $this->getApi('/api/home/info', []);
        $json = json_decode($body, true);
        $data = is_array($json) && is_array($json['data'] ?? null) ? $json['data'] : [];
        $sign1 = (string) ($data['sign1'] ?? '');
        $sign3 = (string) ($data['sign3'] ?? '');
        return $this->sign($sign3, $sign1);
    }

    private function sign(string $s1, string $s2): string
    {
        $v = strlen($s1);
        if ($v === 0) {
            return '';
        }
        $a = [];
        $p = [];
        for ($q = 0; $q < 256; $q++) {
            $a[$q] = ord($s1[$q % $v]);
            $p[$q] = $q;
        }
        $u = 0;
        for ($q = 0; $q < 256; $q++) {
            $u = ($u + $p[$q] + $a[$q]) % 256;
            $tmp = $p[$q];
            $p[$q] = $p[$u];
            $p[$u] = $tmp;
        }
        $o = '';
        $i = 0;
        $u = 0;
        $len = strlen($s2);
        for ($q = 0; $q < $len; $q++) {
            $i = ($i + 1) % 256;
            $u = ($u + $p[$i]) % 256;
            $tmp = $p[$i];
            $p[$i] = $p[$u];
            $p[$u] = $tmp;
            $k = $p[($p[$i] + $p[$u]) % 256];
            $o .= chr(ord($s2[$q]) ^ $k);
        }
        return base64_encode($o);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        if ($this->downloadApi === 'crack') {
            return $this->linkCrack($path, $file);
        }
        return $this->linkOfficial($path, $file);
    }

    private function linkOfficial(string $path, Obj $file): array
    {
        $signString = $this->genSign();
        $body = $this->getApi('/api/download', [
            'type' => 'dlink',
            'fidlist' => '[' . $file->id . ']',
            'sign' => $signString,
            'vip' => '2',
            'timestamp' => (string) time(),
        ]);
        $json = json_decode($body, true);
        $dlink = is_array($json) ? ($json['dlink'] ?? []) : [];
        if (!is_array($dlink) || count($dlink) === 0 || !is_array($dlink[0] ?? null) || (string) ($dlink[0]['dlink'] ?? '') === '') {
            $errno = is_array($json) ? (int) ($json['errno'] ?? 0) : 0;
            throw new \RuntimeException('fid ' . $file->id . ' no dlink found, errno: ' . $errno);
        }
        $first = (string) $dlink[0]['dlink'];
        $res = Http::request('GET', $first, null, [
            'Cookie' => $this->cookie,
            'User-Agent' => self::UA,
        ], ['follow' => false, 'timeout' => 60]);
        $location = (string) ($res['headers']['location'] ?? '');
        if ($location === '') {
            $location = $first;
        }
        return [
            'kind' => 'remote',
            'url' => $location,
            'headers' => ['User-Agent' => self::UA],
            'contentLength' => $file->size,
        ];
    }

    private function linkCrack(string $path, Obj $file): array
    {
        $target = '["' . $this->remotePath($path) . '"]';
        $body = $this->getApi('/api/filemetas', [
            'target' => $target,
            'dlink' => '1',
            'origin' => 'dlna',
        ]);
        $json = json_decode($body, true);
        $info = is_array($json) ? ($json['info'] ?? []) : [];
        $url = is_array($info) && is_array($info[0] ?? null) ? (string) ($info[0]['dlink'] ?? '') : '';
        if ($url === '') {
            throw new \RuntimeException('fid ' . $file->id . ' no dlink found');
        }
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => ['User-Agent' => self::UA],
            'contentLength' => $file->size,
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $remote = $this->remotePath(Path::join($parentDir, $name));
        $this->postForm('/api/create', ['a' => 'commit'], [
            'path' => $remote,
            'isdir' => '1',
            'block_list' => '[]',
        ]);
    }

    /** @param mixed $filelist */
    private function manage(string $opera, mixed $filelist): void
    {
        $json = json_encode($filelist, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $data = 'async=0&filelist=' . self::encodeUriComponent($json === false ? '[]' : $json) . '&ondup=newcopy';
        $this->post('/api/filemanager', ['onnest' => 'fail', 'opera' => $opera], $data);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $new = $newName !== '' ? $newName : Path::base($srcPath);
        $this->manage('move', [[
            'path' => $this->remotePath($srcPath),
            'dest' => $this->remotePath($dstDir),
            'newname' => $new,
        ]]);
    }

    public function rename(string $path, string $newName): void
    {
        $this->manage('rename', [[
            'path' => $this->remotePath($path),
            'newname' => $newName,
        ]]);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $new = $newName !== '' ? $newName : Path::base($srcPath);
        $this->manage('copy', [[
            'path' => $this->remotePath($srcPath),
            'dest' => $this->remotePath($dstDir),
            'newname' => $new,
        ]]);
    }

    public function remove(string $path, bool $isDir): void
    {
        $this->manage('delete', [$this->remotePath($path)]);
    }

    private static function calculateChunkSize(int $streamSize): int
    {
        $chunkSize = self::INITIAL_CHUNK_SIZE;
        $sizeThreshold = self::INITIAL_SIZE_THRESHOLD;
        if ($streamSize < $chunkSize) {
            return $streamSize;
        }
        while ($streamSize > $sizeThreshold) {
            $chunkSize <<= 1;
            $sizeThreshold <<= 1;
        }
        return $chunkSize;
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $locRes = Http::request('GET', 'https://' . $this->urlDomainPrefix . '-data.terabox.com/rest/2.0/pcs/file?method=locateupload', null, [], ['timeout' => 60]);
        $locJson = json_decode($locRes['body'], true);
        $host = is_array($locJson) ? (string) ($locJson['host'] ?? '') : '';
        if ($host === '') {
            throw new \RuntimeException('failed to locate upload host');
        }
        $size = (int) filesize($sourceFile);
        $rawPath = $this->remotePath(Path::join($dstDir, $name));
        $encodedPath = self::encodeUriComponent($rawPath);
        $precreateBlocks = $size > self::INITIAL_CHUNK_SIZE
            ? '["5910a591dd8fc18c32a8f3df4fdc1761","a5fc157d78e6ad1c7e114b056c92821e"]'
            : '["5910a591dd8fc18c32a8f3df4fdc1761"]';
        $targetPath = $this->remotePath($dstDir);
        $localMtime = (string) ($mtime > 0 ? $mtime : time());
        $chunkSize = self::calculateChunkSize($size);
        $count = $chunkSize > 0 ? (int) ceil($size / $chunkSize) : 0;
        $contentHash = (string) md5_file($sourceFile);
        $checkpoint = $count > 0
            ? UploadCheckpoint::forUpload(
                'terabox',
                $this->storage,
                Path::fixAndClean(Path::join($dstDir, $name)),
                $size,
                $contentHash
            )
            : null;
        $saved = $checkpoint?->load();
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $resumed = false;
            $uploadId = '';
            $doneParts = [];
            if ($attempt === 1 && is_array($saved) && $checkpoint !== null) {
                $candidate = trim((string) ($saved['upload_id'] ?? ''));
                $valid = $candidate !== ''
                    && (int) ($saved['file_size'] ?? -1) === $size
                    && (int) ($saved['chunk_size'] ?? 0) === $chunkSize
                    && (int) ($saved['total_parts'] ?? -1) === $count
                    && !UploadCheckpoint::isSessionExpired($saved);
                if ($valid) {
                    $resumed = true;
                    $uploadId = $candidate;
                    $doneParts = UploadCheckpoint::partsFromState($saved);
                } else {
                    $checkpoint->delete();
                }
            }
            try {
                if (!$resumed) {
                    $body = $this->postForm('/api/precreate', [], [
                        'path' => $rawPath,
                        'autoinit' => '1',
                        'target_path' => $targetPath,
                        'block_list' => $precreateBlocks,
                        'local_mtime' => $localMtime,
                        'file_limit_switch_v34' => 'true',
                    ]);
                    $pre = json_decode($body, true);
                    $pre = is_array($pre) ? $pre : [];
                    $errno = (int) ($pre['errno'] ?? 0);
                    if ($errno !== 0) {
                        throw new \RuntimeException('[terabox] failed to precreate file, errno: ' . $errno);
                    }
                    if ((int) ($pre['return_type'] ?? 0) === 2) {
                        $checkpoint?->delete();
                        return;
                    }
                    $uploadId = (string) ($pre['uploadid'] ?? '');
                    if ($uploadId === '') {
                        throw new \RuntimeException('[terabox] failed to precreate file, missing uploadid');
                    }
                    $doneParts = [];
                    $checkpoint?->save([
                        'upload_id' => $uploadId,
                        'file_size' => $size,
                        'chunk_size' => $chunkSize,
                        'total_parts' => $count,
                        'done_parts' => [],
                    ]);
                }
                $uploadBlockList = [];
                $fh = fopen($sourceFile, 'rb');
                if ($fh === false) {
                    throw new \RuntimeException('failed to open upload file');
                }
                try {
                    for ($partseq = 0; $partseq < $count; $partseq++) {
                        $byteSize = min($chunkSize, $size - $partseq * $chunkSize);
                        $data = '';
                        while (strlen($data) < $byteSize) {
                            $part = fread($fh, $byteSize - strlen($data));
                            if ($part === false || $part === '') {
                                throw new \RuntimeException('failed to read upload chunk');
                            }
                            $data .= $part;
                        }
                        $localMd5 = md5($data);
                        $uploadBlockList[] = $localMd5;
                        $partNo = $partseq + 1;
                        if (in_array($partNo, $doneParts, true)) {
                            continue;
                        }
                        $tmp = tempnam(sys_get_temp_dir(), 'terabox_');
                        if ($tmp === false) {
                            throw new \RuntimeException('failed to create temp upload file');
                        }
                        file_put_contents($tmp, $data);
                        $params = [
                            'method' => 'upload',
                            'path' => $encodedPath,
                            'uploadid' => $uploadId,
                            'partseq' => (string) $partseq,
                        ];
                        $uploadUrl = 'https://' . $host . '/rest/2.0/pcs/superfile2';
                        $lastErr = null;
                        $ok = false;
                        try {
                            for ($putAttempt = 0; $putAttempt < 5; $putAttempt++) {
                                try {
                                    $upBody = $this->postMultipart($uploadUrl, $params, 'file', $name, $tmp);
                                    $upJson = json_decode($upBody, true);
                                    $rspMd5 = is_array($upJson) ? (string) ($upJson['md5'] ?? '') : '';
                                    if ($rspMd5 === $localMd5) {
                                        $ok = true;
                                        break;
                                    }
                                    $lastErr = new \RuntimeException('MD5 mismatch');
                                } catch (\Throwable $e) {
                                    $lastErr = $e;
                                }
                                usleep(200000);
                            }
                        } finally {
                            @unlink($tmp);
                        }
                        if (!$ok) {
                            throw new \RuntimeException($lastErr !== null ? $lastErr->getMessage() : 'chunk upload failed');
                        }
                        if ($checkpoint !== null) {
                            $state = [
                                'upload_id' => $uploadId,
                                'file_size' => $size,
                                'chunk_size' => $chunkSize,
                                'total_parts' => $count,
                                'done_parts' => $doneParts,
                            ];
                            $state = UploadCheckpoint::markPartDone($state, $partNo);
                            $doneParts = UploadCheckpoint::partsFromState($state);
                            $checkpoint->save($state);
                        } else {
                            $doneParts[] = $partNo;
                        }
                    }
                } finally {
                    fclose($fh);
                }
                $blockListJson = json_encode($uploadBlockList, JSON_UNESCAPED_SLASHES);
                $createBody = $this->postForm('/api/create', ['isdir' => '0', 'rtype' => '1'], [
                    'path' => $rawPath,
                    'size' => (string) $size,
                    'uploadid' => $uploadId,
                    'target_path' => $targetPath,
                    'block_list' => $blockListJson === false ? '[]' : $blockListJson,
                    'local_mtime' => $localMtime,
                ]);
                $createJson = json_decode($createBody, true);
                $createErrno = is_array($createJson) ? (int) ($createJson['errno'] ?? 0) : 0;
                if ($createErrno !== 0) {
                    throw new \RuntimeException('[terabox] failed to create file, errno: ' . $createErrno);
                }
                $checkpoint?->delete();
                return;
            } catch (\Throwable $e) {
                if ($resumed && $attempt === 1) {
                    $checkpoint?->delete();
                    $saved = null;
                    continue;
                }
                throw $e;
            }
        }
        throw new \RuntimeException('[terabox] upload failed');
    }

    public function details(): ?array
    {
        return null;
    }
}
