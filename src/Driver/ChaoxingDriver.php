<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/chaoxing (ChaoXing group cloud drive / 超星小组网盘).
 *
 * Implements AES-CBC login (passport2.chaoxing.com/fanyalogin), cookie storage,
 * listing files/folders, download link resolution, mkdir/move/rename/remove
 * and multipart upload with yunpan resource registration.
 */
final class ChaoxingDriver extends AbstractDriver
{
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) quark-cloud-drive/2.5.20 Chrome/100.0.4896.160 Electron/18.3.5.4-b478491100 Safari/537.36 Channel/pckk_other_ch';
    private const REFERER = 'https://chaoxing.com/';
    private const API = 'https://groupweb.chaoxing.com';
    private const DOWNLOAD_API = 'https://noteyd.chaoxing.com';
    private const AES_KEY = 'u2oh6Vu^HWe4_AES';

    private string $userName = '';
    private string $password = '';
    private string $bbsid = '';
    private string $rootFolderId = '-1';
    private string $cookie = '';

    public static function info(): array
    {
        return self::metaInfo('ChaoXingGroupDrive');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->userName = (string) ($this->addition['user_name'] ?? '');
        $this->password = (string) ($this->addition['password'] ?? '');
        $this->bbsid = (string) ($this->addition['bbsid'] ?? '');
        $root = trim((string) ($this->addition['root_folder_id'] ?? ''));
        $this->rootFolderId = $root !== '' ? $root : '-1';
        $this->cookie = (string) ($this->addition['cookie'] ?? '');
        $this->refreshCookie();
    }

    private function persist(): void
    {
        $this->addition['cookie'] = $this->cookie;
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
            if (array_key_exists('status', $this->storage)) {
                $row['status'] = $this->storage['status'];
            }
            $store->updateStorage($row);
        } catch (\Throwable) {
        }
    }

    private function refreshCookie(): void
    {
        try {
            $cookie = $this->login();
            $this->cookie = $cookie;
            $this->addition['cookie'] = $cookie;
            $this->persist();
        } catch (\Throwable $e) {
            $this->storage['status'] = $e->getMessage();
            $this->persist();
        }
    }

    private static function encryptByAES(string $message, string $key): string
    {
        $keyLen = strlen($key);
        $blockSize = 16;
        if ($keyLen !== 16 && $keyLen !== 24 && $keyLen !== 32) {
            throw new \RuntimeException('invalid AES key length');
        }
        $iv = substr($key, 0, $blockSize);
        $alg = $keyLen === 16 ? 'AES-128-CBC' : ($keyLen === 24 ? 'AES-192-CBC' : 'AES-256-CBC');
        $cipher = openssl_encrypt($message, $alg, $key, OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            throw new \RuntimeException('AES encrypt failed');
        }
        return base64_encode($cipher);
    }

    private function login(): string
    {
        $uname = self::encryptByAES($this->userName, self::AES_KEY);
        $password = self::encryptByAES($this->password, self::AES_KEY);
        $res = Http::request('POST', 'https://passport2.chaoxing.com/fanyalogin', [
            'uname' => $uname,
            'password' => $password,
            't' => 'true',
        ], ['User-Agent' => 'Go-http-client/1.1'], ['form' => true, 'timeout' => 30]);
        $setCookies = (string) ($res['headers']['set-cookie'] ?? '');
        $pairs = [];
        foreach (preg_split('/\r?\n/', $setCookies) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $first = explode(';', $line, 2)[0];
            $first = trim($first);
            if ($first !== '' && str_contains($first, '=')) {
                $pairs[] = $first;
            }
        }
        return implode('; ', $pairs);
    }

    /**
     * @param array<string,string> $query
     * @return array<string,mixed>
     */
    private function request(string $pathname, string $method, array $query = [], array $extraHeaders = [], string $base = self::API, array $form = []): array
    {
        $u = (str_contains($pathname, 'getUploadConfig') || str_starts_with($pathname, 'http://') || str_starts_with($pathname, 'https://'))
            ? $pathname
            : $base . $pathname;
        if ($query !== []) {
            $u .= (str_contains($u, '?') ? '&' : '?') . http_build_query($query);
        }
        $headers = array_merge([
            'Cookie' => $this->cookie,
            'Accept' => 'application/json, text/plain, */*',
            'Referer' => self::REFERER,
            'User-Agent' => 'Go-http-client/1.1',
        ], $extraHeaders);
        $options = ['timeout' => 120];
        $body = null;
        if ($form !== []) {
            $body = $form;
            $options['form'] = true;
            $options['form_urlencoded'] = false;
        }
        $res = Http::request($method, $u, $body, $headers, $options);
        $json = is_array($res['json']) ? $res['json'] : [];
        if ($json === [] && trim($res['body']) !== '') {
            $decoded = json_decode($res['body'], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return $json;
    }

    /** @return array<string,mixed> */
    private function requestDownload(string $pathname, string $method, array $extraHeaders = []): array
    {
        return $this->request($pathname, $method, [], $extraHeaders, self::DOWNLOAD_API);
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $parent): array
    {
        $files = [];
        $query = [
            'bbsid' => $this->bbsid,
            'folderId' => $parent,
            'recType' => '1',
        ];
        $resp = $this->request('/pc/resource/getResourceList', 'GET', $query);
        $result = (int) ($resp['result'] ?? 0);
        if ($result !== 1) {
            throw new \RuntimeException('error code is:' . $result);
        }
        if (!empty($resp['list']) && is_array($resp['list'])) {
            foreach ($resp['list'] as $f) {
                if (is_array($f)) {
                    $files[] = $f;
                }
            }
        }
        $resp2 = $this->request('/pc/resource/getResourceList', 'GET', [
            'bbsid' => $this->bbsid,
            'folderId' => $parent,
            'recType' => '2',
        ]);
        $list2 = is_array($resp2['list'] ?? null) ? $resp2['list'] : [];
        foreach ($list2 as $file) {
            if (!is_array($file)) {
                continue;
            }
            $content = is_array($file['content'] ?? null) ? $file['content'] : [];
            if ((string) ($content['fileId'] ?? '') === '') {
                $content['fileId'] = (string) ($content['objectId'] ?? '');
                $file['content'] = $content;
            }
            $files[] = $file;
        }
        return $files;
    }

    private static function parseUploadDate(mixed $value): int
    {
        if (is_int($value) || is_float($value)) {
            $n = (int) $value;
            return $n > 100000000000 ? intdiv($n, 1000) : $n;
        }
        $s = trim((string) $value, "\" \t\r\n");
        if ($s === '') {
            return 0;
        }
        if (preg_match('/^-?\d+$/', $s)) {
            $n = (int) $s;
            return $n > 100000000000 ? intdiv($n, 1000) : $n;
        }
        $utc = new \DateTimeZone('UTC');
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i'] as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat($fmt, $s, $utc);
            if ($dt !== false) {
                return $dt->getTimestamp();
            }
        }
        return 0;
    }

    private static function fileToObj(array $f): Obj
    {
        $content = is_array($f['content'] ?? null) ? $f['content'] : [];
        $folderName = (string) ($content['folderName'] ?? '');
        if ($folderName !== '') {
            $obj = Obj::dir($folderName, Util::parseTime($f['inserttime'] ?? 0));
            $obj->id = (string) ($f['id'] ?? '');
            $obj->provider = 'ChaoXingGroupDrive';
            return $obj;
        }
        $obj = Obj::file(
            (string) ($content['name'] ?? ''),
            (int) ($content['size'] ?? 0),
            self::parseUploadDate($content['uploadDate'] ?? '')
        );
        $obj->id = (string) ($f['id'] ?? '') . '$' . (string) ($content['fileId'] ?? '');
        $obj->provider = 'ChaoXingGroupDrive';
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
                $obj = self::fileToObj($f);
                if ($obj->name === $seg) {
                    $found = $f;
                    break;
                }
            }
            if ($found === null) {
                return null;
            }
            $entry = $found;
            if ($i !== $last) {
                $obj = self::fileToObj($found);
                if (!$obj->isDir) {
                    return null;
                }
                $parent = $obj->id;
            }
        }
        return $entry;
    }

    private function resolveObj(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootFolderId;
            $obj->path = '/';
            $obj->provider = 'ChaoXingGroupDrive';
            return $obj;
        }
        $entry = $this->findEntry($path);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        $obj = self::fileToObj($entry);
        $obj->path = $path;
        return $obj;
    }

    private function resolveId(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootFolderId;
        }
        return $this->resolveObj($path)->id;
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
            $obj = self::fileToObj($f);
            $obj->path = Path::join($dir, $obj->name);
            $out[] = $obj;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        return $this->resolveObj($path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $obj = $file;
        if ($obj->id === '') {
            $obj = $this->resolveObj($path);
        }
        $parts = explode('$', $obj->id);
        $fileId = $parts[1] ?? '';
        $resp = $this->requestDownload('/screen/note_note/files/status/' . $fileId, 'POST', [
            'User-Agent' => self::UA,
        ]);
        $url = (string) ($resp['download'] ?? '');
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
            'contentLength' => $obj->size,
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveId($parentDir);
        $resp = $this->request('/pc/resource/addResourceFolder', 'GET', [
            'bbsid' => $this->bbsid,
            'name' => $name,
            'pid' => $parentId,
        ]);
        if ((int) ($resp['result'] ?? 0) !== 1) {
            throw new \RuntimeException('error:' . (string) ($resp['msg'] ?? ''));
        }
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $src = $this->resolveObj($srcPath);
        $dstId = $this->resolveId($dstDir);
        if ($src->isDir) {
            $query = [
                'bbsid' => $this->bbsid,
                'folderIds' => $src->id,
                'targetId' => $dstId,
            ];
        } else {
            $query = [
                'bbsid' => $this->bbsid,
                'recIds' => explode('$', $src->id)[0],
                'targetId' => $dstId,
            ];
        }
        $resp = $this->request('/pc/resource/moveResource', 'GET', $query);
        if (empty($resp['status'])) {
            throw new \RuntimeException('error:' . (string) ($resp['msg'] ?? ''));
        }
        $base = Path::base(Path::fixAndClean('/' . ltrim($srcPath, '/')));
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $src = $this->resolveObj($path);
        if (!$src->isDir) {
            throw new \RuntimeException('此网盘不支持修改文件名');
        }
        $resp = $this->request('/pc/resource/updateResourceFolderName', 'GET', [
            'bbsid' => $this->bbsid,
            'folderId' => $src->id,
            'name' => $newName,
        ]);
        if ((int) ($resp['result'] ?? 0) !== 1) {
            throw new \RuntimeException('error:' . (string) ($resp['msg'] ?? ''));
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function remove(string $path, bool $isDir): void
    {
        $obj = $this->resolveObj($path);
        if ($obj->isDir) {
            $resp = $this->request('/pc/resource/deleteResourceFolder', 'GET', [
                'bbsid' => $this->bbsid,
                'folderIds' => $obj->id,
            ]);
        } else {
            $resp = $this->request('/pc/resource/deleteResourceFile', 'GET', [
                'bbsid' => $this->bbsid,
                'recIds' => explode('$', $obj->id)[0],
            ]);
        }
        if ((int) ($resp['result'] ?? 0) !== 1) {
            throw new \RuntimeException('error:' . (string) ($resp['msg'] ?? ''));
        }
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstId = $this->resolveId($dstDir);
        $resp = $this->request('https://noteyd.chaoxing.com/pc/files/getUploadConfig', 'GET');
        if ((int) ($resp['result'] ?? 0) !== 1) {
            throw new \RuntimeException('get upload data error');
        }
        $token = (string) ($resp['msg']['token'] ?? '');
        $puid = (int) ($resp['msg']['puid'] ?? 0);

        $mime = self::detectMime($sourceFile);
        $res = Http::request('POST', 'https://pan-yz.chaoxing.com/upload', [
            'file' => new \CURLFile($sourceFile, $mime, $name),
            '_token' => $token,
            'puid' => (string) $puid,
        ], ['User-Agent' => 'Go-http-client/1.1'], ['form' => true, 'timeout' => 0]);
        $fileRsp = is_array($res['json']) ? $res['json'] : (json_decode($res['body'], true) ?: []);
        $uploadMsg = (string) ($fileRsp['msg'] ?? '');
        if ($uploadMsg !== 'success') {
            throw new \RuntimeException($uploadMsg !== '' ? $uploadMsg : 'upload failed');
        }
        $objectId = (string) ($fileRsp['objectId'] ?? '');
        $data = is_array($fileRsp['data'] ?? null) ? $fileRsp['data'] : [];
        $param = [
            'disableOpt' => (bool) ($data['disableOpt'] ?? false),
            'resid' => (int) ($data['resid'] ?? 0),
            'crc' => (string) ($data['crc'] ?? ''),
            'puid' => (int) ($data['puid'] ?? 0),
            'isfile' => (bool) ($data['isfile'] ?? false),
            'pantype' => (string) ($data['pantype'] ?? ''),
            'size' => (int) ($data['size'] ?? 0),
            'name' => (string) ($data['name'] ?? ''),
            'objectId' => (string) ($data['objectId'] ?? ''),
            'restype' => (string) ($data['restype'] ?? ''),
            'uploadDate' => (int) ($data['uploadDate'] ?? 0),
            'modifyDate' => (int) ($data['modifyDate'] ?? 0),
            'uploadDateFormat' => (string) ($data['uploadDateFormat'] ?? ''),
            'residstr' => (string) ($data['residstr'] ?? ''),
            'suffix' => (string) ($data['suffix'] ?? ''),
            'preview' => (string) ($data['preview'] ?? ''),
            'thumbnail' => (string) ($data['thumbnail'] ?? ''),
            'creator' => (int) ($data['creator'] ?? 0),
            'duration' => (int) ($data['duration'] ?? 0),
            'isImg' => (bool) ($data['isImg'] ?? false),
            'previewUrl' => (string) ($data['previewUrl'] ?? ''),
            'filetype' => (string) ($data['filetype'] ?? ''),
            'filepath' => (string) ($data['filepath'] ?? ''),
            'sort' => (int) ($data['sort'] ?? 0),
            'topsort' => (int) ($data['topsort'] ?? 0),
            'resTypeValue' => (int) ($data['resTypeValue'] ?? 0),
            'extinfo' => (string) ($data['extinfo'] ?? ''),
        ];
        $done = [
            'cataid' => '100000019',
            'key' => $objectId,
            'param' => $param,
        ];
        $paramsJson = '[' . json_encode($done, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ']';
        $respd = $this->request('/pc/resource/addResource', 'GET', [
            'bbsid' => $this->bbsid,
            'pid' => $dstId,
            'type' => 'yunpan',
            'params' => rawurlencode($paramsJson),
        ]);
        if ((int) ($respd['result'] ?? 0) !== 1) {
            throw new \RuntimeException('error:' . (string) ($respd['msg'] ?? ''));
        }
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

    public function details(): ?array
    {
        return null;
    }
}
