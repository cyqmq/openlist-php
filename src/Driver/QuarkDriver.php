<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;
use OpenList\Support\Util;

/**
 * Port of drivers/quark_uc (cookie based Quark / UC cloud drive).
 *
 * Supports listing, download links, optional video transcoding links,
 * mkdir/move/rename/remove, multipart upload with rapid-upload hash check,
 * cookie refresh (__puus / __pus) and storage capacity details.
 */
final class QuarkDriver extends AbstractDriver
{
    private const BASE_UA = 'Mozilla/5.0 (Macintosh; Apple macOS 26_1_0) AppleWebKit/537.36 (KHTML, like Gecko) Safari/537.36 Chrome/142.0.0.0 OpenList/425.6.30';
    private const API = 'https://drive.quark.cn/1/clouddrive';
    private const REFERER = 'https://pan.quark.cn';
    private const PR = 'ucpro';
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) quark-cloud-drive/2.5.20 Chrome/100.0.4896.160 Electron/18.3.5.4-b478491100 Safari/537.36 Channel/pckk_other_ch';

    private string $cookie = '';
    private string $rootFolderId = '0';
    private string $orderBy = 'none';
    private string $orderDirection = 'asc';
    private bool $useTranscoding = false;
    private bool $onlyListVideoFile = false;

    public static function info(): array
    {
        return self::metaInfo('Quark');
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
        $this->cookie = trim((string) ($this->addition['cookie'] ?? ''));
        if ($this->cookie === '') {
            throw new \RuntimeException('cookie is required');
        }
        $root = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        $this->rootFolderId = $root !== '' ? $root : '0';
        $this->orderBy = trim((string) ($this->addition['order_by'] ?? 'none'));
        if ($this->orderBy === '') {
            $this->orderBy = 'none';
        }
        $dir = strtolower(trim((string) ($this->addition['order_direction'] ?? 'asc')));
        $this->orderDirection = $dir === 'desc' ? 'desc' : 'asc';
        $this->useTranscoding = self::toBool($this->addition['use_transcoding_address'] ?? null, false);
        $this->onlyListVideoFile = self::toBool($this->addition['only_list_video_file'] ?? null, false);

        $this->request('/config', 'GET');

        $additionVersion = (int) ($this->addition['AdditionVersion'] ?? ($this->addition['addition_version'] ?? 0));
        if ($additionVersion !== 2) {
            $this->addition['AdditionVersion'] = 2;
            $downProxy = (string) ($storage['down_proxy_url'] ?? ($this->storage['down_proxy_url'] ?? ''));
            if (!$this->useTranscoding && $downProxy === '') {
                $this->storage['web_proxy'] = true;
                $this->storage['webdav_policy'] = 'native_proxy';
            }
            $this->persist(['AdditionVersion']);
        }
    }

    /** Persist addition/storage mutations back to SQLite when possible. */
    private function persist(array $additionKeys = []): void
    {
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
            foreach (['web_proxy', 'webdav_policy', 'status'] as $k) {
                if (array_key_exists($k, $this->storage)) {
                    $row[$k] = $this->storage[$k];
                }
            }
            $store->updateStorage($row);
        } catch (\Throwable) {
            // persistence is best-effort (in-memory driver still works)
        }
    }

    private static function setCookieValue(string $cookie, string $name, string $value): string
    {
        $parts = array_filter(array_map('trim', explode(';', $cookie)), static fn ($p) => $p !== '');
        $found = false;
        foreach ($parts as $i => $p) {
            if (str_starts_with($p, $name . '=')) {
                $parts[$i] = $name . '=' . $value;
                $found = true;
                break;
            }
        }
        if (!$found) {
            $parts[] = $name . '=' . $value;
        }
        return implode('; ', $parts);
    }

    /** @param array<string,string> $headers */
    private function handleResponseCookies(array $headers): void
    {
        $raw = (string) ($headers['set-cookie'] ?? '');
        if ($raw === '') {
            return;
        }
        $changed = false;
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            if (preg_match('/(?:^|[;,]\s*)__puus=([^;\s]+)/', $line, $m)) {
                $this->cookie = self::setCookieValue($this->cookie, '__puus', $m[1]);
                $changed = true;
            }
            if ($this->useTranscoding && preg_match('/(?:^|[;,]\s*)__pus=([^;\s]+)/', $line, $m)) {
                $this->cookie = self::setCookieValue($this->cookie, '__pus', $m[1]);
                $changed = true;
            }
        }
        if ($changed) {
            $this->addition['cookie'] = $this->cookie;
            $this->persist(['cookie']);
        }
    }

    /**
     * @param array<string,mixed>|null $body
     * @param array<string,string> $extraHeaders
     * @param array<string,string> $query
     * @return array<string,mixed>
     */
    private function request(string $pathname, string $method, ?array $body = null, array $extraHeaders = [], array $query = []): array
    {
        $url = self::API . $pathname;
        $q = array_merge(['pr' => self::PR, 'fr' => 'pc'], $query);
        $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($q);
        $headers = array_merge([
            'Cookie' => $this->cookie,
            'Accept' => 'application/json, text/plain, */*',
            'Referer' => self::REFERER,
            'User-Agent' => self::BASE_UA,
        ], $extraHeaders);
        $res = Http::request($method, $url, $body, $headers, ['timeout' => 120]);
        $this->handleResponseCookies($res['headers']);
        $json = is_array($res['json']) ? $res['json'] : (json_decode($res['body'], true) ?: []);
        $status = (int) ($json['status'] ?? 0);
        $code = (int) ($json['code'] ?? 0);
        if ($res['status'] >= 400 || $status >= 400 || $code !== 0) {
            $msg = (string) ($json['message'] ?? '');
            if ($msg === '') {
                $msg = 'request failed, status: ' . $res['status'];
            }
            throw new \RuntimeException($msg);
        }
        if (!is_array($res['json'])) {
            throw new \RuntimeException('request failed: invalid response');
        }
        return $json;
    }

    /** @return array<int,array<string,mixed>> */
    private function getRawFiles(string $parent): array
    {
        $files = [];
        $page = 1;
        $size = 100;
        $query = [
            'pdir_fid' => $parent,
            '_size' => (string) $size,
            '_fetch_total' => '1',
            'fetch_all_file' => '1',
            'fetch_risk_file_name' => '1',
        ];
        if ($this->orderBy !== 'none') {
            $query['_sort'] = 'file_type:asc,' . $this->orderBy . ':' . $this->orderDirection;
        }
        for ($guard = 0; $guard < 10000; $guard++) {
            $query['_page'] = (string) $page;
            $resp = $this->request('/file/sort', 'GET', null, [], $query);
            $list = is_array($resp['data']['list'] ?? null) ? $resp['data']['list'] : [];
            foreach ($list as $f) {
                if (is_array($f)) {
                    $files[] = $f;
                }
            }
            $total = (int) ($resp['metadata']['_total'] ?? 0);
            if ($page * $size >= $total) {
                break;
            }
            $page++;
        }
        return $files;
    }

    private static function rawFileToObj(array $f, string $path = ''): Obj
    {
        $obj = new Obj();
        $obj->id = (string) ($f['fid'] ?? '');
        $obj->name = html_entity_decode((string) ($f['file_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $obj->size = (int) ($f['size'] ?? 0);
        $obj->isDir = !((bool) ($f['file'] ?? false));
        $obj->modified = Util::parseTime($f['updated_at'] ?? 0);
        $obj->created = Util::parseTime($f['created_at'] ?? 0);
        if ($obj->created === 0) {
            $obj->created = $obj->modified;
        }
        $obj->path = $path;
        $obj->provider = 'Quark';
        return $obj;
    }

    private function getFiles(string $parent, string $dirPath = ''): array
    {
        $out = [];
        foreach ($this->getRawFiles($parent) as $f) {
            $isDir = !((bool) ($f['file'] ?? false));
            if ($this->onlyListVideoFile && !$isDir && (int) ($f['category'] ?? 0) !== 1) {
                continue;
            }
            $obj = self::rawFileToObj($f);
            if ($dirPath !== '') {
                $obj->path = Path::join($dirPath, $obj->name);
            }
            $out[] = $obj;
        }
        return $out;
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
            foreach ($this->getRawFiles($parent) as $f) {
                $name = html_entity_decode((string) ($f['file_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($name === $seg) {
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
        return $this->getFiles($parentId, $dir);
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootFolderId;
            $obj->path = '/';
            $obj->provider = 'Quark';
            return $obj;
        }
        $entry = $this->findEntry($path);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        return self::rawFileToObj($entry, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id !== '' ? $file->id : $this->resolveId($path);
        $entry = null;
        if ($this->useTranscoding && !$file->isDir && $file->size > 0) {
            $entry = $this->findEntry($path);
        }
        if ($this->useTranscoding && $entry !== null && (int) ($entry['category'] ?? 0) === 1 && $file->size > 0) {
            return $this->getTranscodingLink($id);
        }
        return $this->getDownloadLink($id, $file->size);
    }

    private function getDownloadLink(string $id, int $size): array
    {
        $resp = $this->request('/file/download', 'POST', ['fids' => [$id]], ['User-Agent' => self::UA]);
        $url = (string) ($resp['data'][0]['download_url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => [
                'Cookie' => $this->cookie,
                'Referer' => self::REFERER,
                'User-Agent' => self::UA,
            ],
            'contentLength' => $size,
        ];
    }

    private function getTranscodingLink(string $id): array
    {
        $resp = $this->request('/file/v2/play/project', 'POST', [
            'fid' => $id,
            'resolutions' => 'low,normal,high,super,2k,4k',
            'supports' => 'fmp4_av,m3u8,dolby_vision',
        ], ['User-Agent' => self::UA]);
        foreach ((array) ($resp['data']['video_list'] ?? []) as $info) {
            if (!is_array($info)) {
                continue;
            }
            $url = (string) ($info['video_info']['url'] ?? '');
            if ($url !== '') {
                return [
                    'kind' => 'remote',
                    'url' => $url,
                    'headers' => [],
                    'contentLength' => (int) ($info['video_info']['size'] ?? 0),
                ];
            }
        }
        throw new \RuntimeException('no link found');
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveId($parentDir);
        try {
            $this->request('/file', 'POST', [
                'dir_init_lock' => false,
                'dir_path' => '',
                'file_name' => $name,
                'pdir_fid' => $parentId,
            ]);
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), 'file is doloading[同名冲突]')) {
                usleep(1000000);
                throw new \RuntimeException('object already exists');
            }
            throw $e;
        }
        usleep(1000000);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcId = $this->resolveId($srcPath);
        $dstId = $this->resolveId($dstDir);
        $this->request('/file/move', 'POST', [
            'action_type' => 1,
            'exclude_fids' => [],
            'filelist' => [$srcId],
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
        $this->request('/file/rename', 'POST', [
            'fid' => $fid,
            'file_name' => $newName,
        ]);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not support');
    }

    public function remove(string $path, bool $isDir): void
    {
        $fid = $this->resolveId($path);
        $this->request('/file/delete', 'POST', [
            'action_type' => 1,
            'exclude_fids' => [],
            'filelist' => [$fid],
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
            'quark',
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
                    && (string) ($preData['task_id'] ?? '') !== ''
                    && (string) ($preData['bucket'] ?? '') !== ''
                    && (string) ($preData['obj_key'] ?? '') !== ''
                    && (string) ($preData['upload_id'] ?? '') !== ''
                    && (string) ($preData['upload_url'] ?? '') !== '') {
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
                    $pre = $this->request('/file/upload/pre', 'POST', [
                        'ccp_hash_update' => true,
                        'dir_name' => '',
                        'file_name' => $name,
                        'format_type' => $mime,
                        'l_created_at' => $nowMs,
                        'l_updated_at' => $nowMs,
                        'pdir_fid' => $parentId,
                        'size' => $size,
                    ]);
                    $taskId = (string) ($pre['data']['task_id'] ?? '');
                    $hashResp = $this->request('/file/update/hash', 'POST', [
                        'md5' => $md5,
                        'sha1' => $sha1,
                        'task_id' => $taskId,
                    ]);
                    if ((bool) ($hashResp['data']['finish'] ?? false)) {
                        $checkpoint->delete();
                        return;
                    }
                    $partSize = (int) ($pre['metadata']['part_size'] ?? 0);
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
                $uploadNums = intdiv($size + $partSize - 1, $partSize);
                $parts = [];
                if (is_array($state['parts'] ?? null)) {
                    foreach ($state['parts'] as $p) {
                        if (is_array($p) && (int) ($p['number'] ?? 0) > 0) {
                            $parts[(int) $p['number']] = (string) ($p['etag'] ?? '');
                        }
                    }
                }
                $fh = @fopen($sourceFile, 'rb');
                if ($fh === false) {
                    throw new \RuntimeException('failed to open upload file');
                }
                try {
                    for ($partIndex = 0; $partIndex < $uploadNums; $partIndex++) {
                        $partNumber = $partIndex + 1;
                        if (array_key_exists($partNumber, $parts) && $parts[$partNumber] !== '') {
                            continue;
                        }
                        $offset = $partIndex * $partSize;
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
                                $etag = $this->upPart($pre, $mime, $partNumber, $data);
                                $lastErr = null;
                                break;
                            } catch (\Throwable $e) {
                                $lastErr = $e;
                                usleep(1000000);
                            }
                        }
                        if ($lastErr !== null) {
                            throw $lastErr;
                        }
                        if ($etag === 'finish') {
                            $checkpoint->delete();
                            return;
                        }
                        $parts[$partNumber] = $etag;
                        ksort($parts);
                        $state['parts'] = [];
                        foreach ($parts as $num => $tag) {
                            $state['parts'][] = ['number' => (int) $num, 'etag' => $tag];
                        }
                        $state['pre_data'] = is_array($pre['data'] ?? null) ? $pre['data'] : [];
                        $state = UploadCheckpoint::markPartDone($state, $partNumber);
                        $checkpoint->save($state);
                    }
                } finally {
                    fclose($fh);
                }
                $md5s = [];
                for ($partNumber = 1; $partNumber <= $uploadNums; $partNumber++) {
                    if (!isset($parts[$partNumber]) || $parts[$partNumber] === '') {
                        throw new \RuntimeException('missing etag for uploaded part ' . $partNumber);
                    }
                    $md5s[] = $parts[$partNumber];
                }
                $this->upCommit($pre, $md5s);
                $this->request('/file/upload/finish', 'POST', [
                    'obj_key' => (string) ($pre['data']['obj_key'] ?? ''),
                    'task_id' => (string) ($pre['data']['task_id'] ?? ''),
                ]);
                $checkpoint->delete();
                usleep(1000000);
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

    /** @param array<string,mixed> $pre */
    private function upPart(array $pre, string $mime, int $partNumber, string $data): string
    {
        $timeStr = gmdate('D, d M Y H:i:s \G\M\T');
        $bucket = (string) ($pre['data']['bucket'] ?? '');
        $objKey = (string) ($pre['data']['obj_key'] ?? '');
        $uploadId = (string) ($pre['data']['upload_id'] ?? '');
        $authMeta = "PUT\n\n" . $mime . "\n" . $timeStr . "\n"
            . 'x-oss-date:' . $timeStr . "\n"
            . "x-oss-user-agent:aliyun-sdk-js/6.6.1 Chrome 98.0.4758.80 on Windows 10 64-bit\n"
            . '/' . $bucket . '/' . $objKey . '?partNumber=' . $partNumber . '&uploadId=' . $uploadId;
        $auth = $this->request('/file/upload/auth', 'POST', [
            'auth_info' => (string) ($pre['data']['auth_info'] ?? ''),
            'auth_meta' => $authMeta,
            'task_id' => (string) ($pre['data']['task_id'] ?? ''),
        ]);
        $authKey = (string) ($auth['data']['auth_key'] ?? '');
        $uploadUrl = (string) ($pre['data']['upload_url'] ?? '');
        $host = strlen($uploadUrl) > 7 ? substr($uploadUrl, 7) : $uploadUrl;
        $url = 'https://' . $bucket . '.' . $host . '/' . $objKey
            . '?partNumber=' . $partNumber . '&uploadId=' . rawurlencode($uploadId);
        $res = Http::request('PUT', $url, $data, [
            'Authorization' => $authKey,
            'Content-Type' => $mime,
            'Referer' => 'https://pan.quark.cn/',
            'x-oss-date' => $timeStr,
            'x-oss-user-agent' => 'aliyun-sdk-js/6.6.1 Chrome 98.0.4758.80 on Windows 10 64-bit',
        ], ['timeout' => 300]);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('up status: ' . $res['status'] . ', error: ' . substr($res['body'], 0, 500));
        }
        return (string) ($res['headers']['etag'] ?? '');
    }

    /**
     * @param array<string,mixed> $pre
     * @param array<int,string> $md5s
     */
    private function upCommit(array $pre, array $md5s): void
    {
        $timeStr = gmdate('D, d M Y H:i:s \G\M\T');
        $body = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<CompleteMultipartUpload>\n";
        foreach ($md5s as $i => $m) {
            $body .= "<Part>\n<PartNumber>" . ($i + 1) . "</PartNumber>\n<ETag>" . $m . "</ETag>\n</Part>\n";
        }
        $body .= '</CompleteMultipartUpload>';
        $contentMd5 = base64_encode(md5($body, true));
        $cb = is_array($pre['data']['callback'] ?? null) ? $pre['data']['callback'] : [];
        $callbackBytes = json_encode([
            'callbackUrl' => (string) ($cb['callbackUrl'] ?? ''),
            'callbackBody' => (string) ($cb['callbackBody'] ?? ''),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $callbackBase64 = base64_encode((string) $callbackBytes);
        $bucket = (string) ($pre['data']['bucket'] ?? '');
        $objKey = (string) ($pre['data']['obj_key'] ?? '');
        $uploadId = (string) ($pre['data']['upload_id'] ?? '');
        $authMeta = "POST\n" . $contentMd5 . "\napplication/xml\n" . $timeStr . "\n"
            . 'x-oss-callback:' . $callbackBase64 . "\n"
            . 'x-oss-date:' . $timeStr . "\n"
            . "x-oss-user-agent:aliyun-sdk-js/6.6.1 Chrome 98.0.4758.80 on Windows 10 64-bit\n"
            . '/' . $bucket . '/' . $objKey . '?uploadId=' . $uploadId;
        $auth = $this->request('/file/upload/auth', 'POST', [
            'auth_info' => (string) ($pre['data']['auth_info'] ?? ''),
            'auth_meta' => $authMeta,
            'task_id' => (string) ($pre['data']['task_id'] ?? ''),
        ]);
        $authKey = (string) ($auth['data']['auth_key'] ?? '');
        $uploadUrl = (string) ($pre['data']['upload_url'] ?? '');
        $host = strlen($uploadUrl) > 7 ? substr($uploadUrl, 7) : $uploadUrl;
        $url = 'https://' . $bucket . '.' . $host . '/' . $objKey . '?uploadId=' . rawurlencode($uploadId);
        $res = Http::request('POST', $url, $body, [
            'Authorization' => $authKey,
            'Content-MD5' => $contentMd5,
            'Content-Type' => 'application/xml',
            'Referer' => 'https://pan.quark.cn/',
            'x-oss-callback' => $callbackBase64,
            'x-oss-date' => $timeStr,
            'x-oss-user-agent' => 'aliyun-sdk-js/6.6.1 Chrome 98.0.4758.80 on Windows 10 64-bit',
        ], ['timeout' => 300]);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('up status: ' . $res['status'] . ', error: ' . substr($res['body'], 0, 500));
        }
    }

    public function details(): ?array
    {
        try {
            $resp = $this->request('/member', 'GET', null, [], [
                'fetch_subscribe' => 'false',
                '_ch' => 'home',
                'fetch_identity' => 'false',
            ]);
        } catch (\Throwable) {
            return null;
        }
        $total = (int) ($resp['data']['total_capacity'] ?? 0);
        $used = (int) ($resp['data']['use_capacity'] ?? 0);
        return [
            'total_space' => $total,
            'used_space' => $used,
            'free_space' => max(0, $total - $used),
        ];
    }
}
