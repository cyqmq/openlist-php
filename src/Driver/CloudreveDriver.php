<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/cloudreve (Cloudreve V3 API, /api/v3).
 *
 * Supports cookie/session login, directory listing, thumbnail/folder-size
 * enrichment, download links, mkdir, move/rename/copy/remove, upload sessions
 * (local, remote and S3 policies; OneDrive policy uses chunk PUT + callback),
 * empty-file creation and storage usage details.
 *
 * Notes:
 *  - Login captcha (site config loginCaptcha=true) is not supported (upstream
 *    relies on an external OCR API setting).
 *  - Optional hidden addition key `candidate_policy` is not used; policy type is
 *    read from the directory response like upstream.
 */
final class CloudreveDriver extends AbstractDriver
{
    private string $address = '';
    private string $rootFolder = '/';
    private string $username = '';
    private string $password = '';
    private string $cookie = '';
    private string $customUA = '';
    private bool $enableThumbAndFolderSize = false;

    public static function info(): array
    {
        return self::makeInfo('Cloudreve', [
            'local_sort' => true,
            'default_root' => '/',
        ], [
            ['name' => 'root_folder_path', 'type' => 'string', 'default' => '/', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'address', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => 'Cloudreve site address, e.g. https://cloud.example.com'],
            ['name' => 'username', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'password', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'cookie', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'cloudreve-session cookie value (optional, skips login until expired)'],
            ['name' => 'custom_ua', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'enable_thumb_and_folder_size', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => 'Fetch thumbnails and folder sizes (extra API requests)'],
        ]);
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
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The curl PHP extension is required for the Cloudreve driver');
        }
        $address = trim((string) ($this->addition['address'] ?? ''));
        if ($address === '') {
            throw new \RuntimeException('address is required');
        }
        $this->address = rtrim($address, '/');
        $this->rootFolder = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $this->username = (string) ($this->addition['username'] ?? '');
        $this->password = (string) ($this->addition['password'] ?? '');
        $this->cookie = trim((string) ($this->addition['cookie'] ?? ''));
        $this->customUA = trim((string) ($this->addition['custom_ua'] ?? ''));
        $this->enableThumbAndFolderSize = self::toBool($this->addition['enable_thumb_and_folder_size'] ?? null, false);
        if ($this->cookie !== '') {
            return;
        }
        $this->login();
    }

    private function getUA(): string
    {
        return $this->customUA !== '' ? $this->customUA
            : 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36';
    }

    private function remotePath(string $actual): string
    {
        $actual = Path::fixAndClean('/' . ltrim($actual, '/'));
        if ($this->rootFolder === '/') {
            return $actual;
        }
        return $actual === '/' ? $this->rootFolder : Path::join($this->rootFolder, $actual);
    }

    /**
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function http(string $method, string $url, array $headers = [], ?string $body = null, ?string $uploadFile = null, bool $follow = false): array
    {
        $ch = curl_init($url);
        $respHeaders = [];
        $setCookies = [];
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders, &$setCookies): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($line, 0, $pos)));
                    $val = trim(substr($line, $pos + 1));
                    $respHeaders[$name] = $val;
                    if ($name === 'set-cookie') {
                        $setCookies[] = $val;
                    }
                }
                return strlen($line);
            },
        ];
        if ($uploadFile !== null) {
            $fh = @fopen($uploadFile, 'rb');
            if ($fh === false) {
                curl_close($ch);
                throw new \RuntimeException('failed to open upload file');
            }
            $opts[CURLOPT_UPLOAD] = true;
            $opts[CURLOPT_INFILE] = $fh;
            $opts[CURLOPT_INFILESIZE] = (int) filesize($uploadFile);
            $opts[CURLOPT_TIMEOUT] = 0;
        } elseif ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $result = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($uploadFile !== null && isset($fh)) {
            fclose($fh);
        }
        curl_close($ch);
        if ($result === false) {
            throw new \RuntimeException('cloudreve request failed: ' . $error);
        }
        $cookieChanged = false;
        foreach ($setCookies as $sc) {
            if (preg_match('/(?:^|;\s*)cloudreve-session=([^;]+)/', $sc, $m)) {
                if ($m[1] !== $this->cookie) {
                    $this->cookie = $m[1];
                    $cookieChanged = true;
                }
            }
        }
        if ($cookieChanged && $this->cookie !== '' && isset($this->addition)) {
            $this->persistAddition(['cookie' => $this->cookie]);
        }
        $decoded = json_decode((string) $result, true);
        return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $result, 'json' => $decoded];
    }

    /**
     * @param mixed $body JSON-serialisable request body (arrays/objects)
     */
    private function request(string $method, string $path, mixed $body = null, bool $retry = false): mixed
    {
        $url = $this->address . '/api/v3' . $path;
        $headers = [
            'Cookie: cloudreve-session=' . $this->cookie,
            'Accept: application/json, text/plain, */*',
            'User-Agent: ' . $this->getUA(),
        ];
        $raw = null;
        if ($body !== null) {
            $raw = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        }
        $res = $this->http($method, $url, $headers, $raw);
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException($res['status'] >= 400 ? 'request failed, status: ' . $res['status'] : ($res['body'] !== '' ? $res['body'] : 'invalid response'));
        }
        $code = (int) ($json['code'] ?? 0);
        if ($code !== 0) {
            if ($code === 401 && $path !== '/user/session' && $this->username !== '' && $this->password !== '' && !$retry) {
                $this->login();
                return $this->request($method, $path, $body, true);
            }
            throw new \RuntimeException((string) ($json['msg'] ?? ('request failed, code: ' . $code)));
        }
        if ($res['status'] >= 400) {
            throw new \RuntimeException('request failed, status: ' . $res['status']);
        }
        return $json['data'] ?? null;
    }

    private function login(): void
    {
        $cfg = $this->request('GET', '/site/config');
        if (is_array($cfg) && !empty($cfg['loginCaptcha'])) {
            throw new \RuntimeException('Cloudreve login captcha is enabled; use a session cookie or disable captcha');
        }
        $old = $this->cookie;
        $this->cookie = '';
        try {
            $this->request('POST', '/user/session', [
                'username' => $this->username,
                'Password' => $this->password,
                'captchaCode' => '',
            ]);
        } catch (\Throwable $e) {
            $this->cookie = $old;
            throw $e;
        }
        if ($this->cookie === '') {
            $this->cookie = $old;
            throw new \RuntimeException('cloudreve login failed: no session cookie returned');
        }
    }

    /**
     * @param array<string,mixed> $src
     */
    private function objFrom(array $src, string $internalPath, string $thumb = ''): Obj
    {
        $obj = new Obj();
        $obj->id = (string) ($src['id'] ?? '');
        $obj->name = (string) ($src['name'] ?? Path::base($internalPath));
        $obj->size = (int) ($src['size'] ?? 0);
        $obj->isDir = (string) ($src['type'] ?? '') === 'dir';
        $obj->modified = Util::parseTime($src['date'] ?? ($src['create_date'] ?? null));
        $obj->created = Util::parseTime($src['create_date'] ?? ($src['date'] ?? null));
        $obj->thumb = $thumb;
        $obj->path = $internalPath;
        $obj->provider = 'Cloudreve';
        return $obj;
    }

    /** @return array<string,mixed> */
    private function directoryData(string $remote): array
    {
        $path = $remote === '/' ? '/' : Path::encodePath($remote);
        $data = $this->request('GET', '/directory' . $path);
        if (!is_array($data)) {
            throw new \RuntimeException('invalid directory response');
        }
        return $data;
    }

    /** @return array<string,mixed> */
    private function getRawObject(string $internalPath): array
    {
        $internalPath = Path::fixAndClean('/' . ltrim($internalPath, '/'));
        if ($internalPath === '/') {
            return ['id' => 'root', 'name' => '', 'type' => 'dir', 'size' => 0, 'date' => null, 'create_date' => null];
        }
        $remote = $this->remotePath($internalPath);
        $parentInternal = Path::dir($internalPath);
        $parentRemote = $this->remotePath($parentInternal);
        $name = Path::base($internalPath);
        try {
            $data = $this->directoryData($parentRemote);
        } catch (\Throwable) {
            throw new \RuntimeException('object not found');
        }
        foreach ((array) ($data['objects'] ?? []) as $o) {
            if (is_array($o) && (string) ($o['name'] ?? '') === $name) {
                return $o;
            }
        }
        throw new \RuntimeException('object not found');
    }

    private function getThumbUrl(string $id): string
    {
        if (!$this->enableThumbAndFolderSize || $id === '') {
            return '';
        }
        try {
            $res = $this->http('GET', $this->address . '/api/v3/file/thumb/' . rawurlencode($id), [
                'Cookie: cloudreve-session=' . $this->cookie,
                'Accept: image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8',
                'User-Agent: ' . $this->getUA(),
            ]);
            return (string) ($res['headers']['location'] ?? '');
        } catch (\Throwable) {
            return '';
        }
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $remote = $this->remotePath($dir);
        $data = $this->directoryData($remote);
        $out = [];
        foreach ((array) ($data['objects'] ?? []) as $src) {
            if (!is_array($src)) {
                continue;
            }
            $name = (string) ($src['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $id = (string) ($src['id'] ?? '');
            $thumb = $this->getThumbUrl($id);
            if (($src['type'] ?? '') === 'dir' && $this->enableThumbAndFolderSize && $id !== '') {
                try {
                    $prop = $this->request('GET', '/object/property/' . rawurlencode($id) . '?is_folder=true');
                    if (is_array($prop) && isset($prop['size'])) {
                        $src['size'] = (int) $prop['size'];
                    }
                } catch (\Throwable) {
                }
            }
            $out[] = $this->objFrom($src, Path::join($dir, $name), $thumb);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->provider = 'Cloudreve';
            return $obj;
        }
        $src = $this->getRawObject($path);
        $thumb = $this->getThumbUrl((string) ($src['id'] ?? ''));
        return $this->objFrom($src, $path, $thumb);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id;
        if ($id === '') {
            $id = (string) ($this->getRawObject($path)['id'] ?? '');
        }
        if ($id === '') {
            throw new \RuntimeException('missing object id');
        }
        $url = $this->request('PUT', '/file/download/' . rawurlencode($id));
        $url = trim((string) $url);
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        if (str_starts_with($url, '/api')) {
            $url = $this->address . $url;
        }
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => [
                'Referer' => $this->address,
                'User-Agent' => $this->getUA(),
            ],
            'contentLength' => $file->size,
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $path = $this->remotePath(Path::join($parentDir, $name));
        $this->request('PUT', '/directory', ['path' => $path]);
    }

    /**
     * @return array{dirs:array<int,string>,items:array<int,string>}
     */
    private function srcRef(string $id, bool $isDir): array
    {
        return $isDir ? ['dirs' => [$id], 'items' => []] : ['dirs' => [], 'items' => [$id]];
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $obj = $this->getRawObject($srcPath);
        $id = (string) ($obj['id'] ?? '');
        $isDir = ($obj['type'] ?? '') === 'dir';
        $remoteSrc = $this->remotePath($srcPath);
        $remoteDstDir = $this->remotePath($dstDir);
        $this->request('PATCH', '/object', [
            'action' => 'move',
            'src_dir' => Path::dir($remoteSrc),
            'dst' => $remoteDstDir,
            'src' => $this->srcRef($id, $isDir),
        ]);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $obj = $this->getRawObject($path);
        $id = (string) ($obj['id'] ?? '');
        $isDir = ($obj['type'] ?? '') === 'dir';
        $this->request('PATCH', '/object/rename', [
            'action' => 'rename',
            'new_name' => $newName,
            'src' => $this->srcRef($id, $isDir),
        ]);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $obj = $this->getRawObject($srcPath);
        $id = (string) ($obj['id'] ?? '');
        $isDir = ($obj['type'] ?? '') === 'dir';
        $remoteSrc = $this->remotePath($srcPath);
        $remoteDstDir = $this->remotePath($dstDir);
        $this->request('POST', '/object/copy', [
            'src_dir' => Path::dir($remoteSrc),
            'dst' => $remoteDstDir,
            'src' => $this->srcRef($id, $isDir),
        ]);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $obj = $this->getRawObject($path);
        $id = (string) ($obj['id'] ?? '');
        $this->request('DELETE', '/object', $this->srcRef($id, $isDir));
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $remoteDir = $this->remotePath($dstDir);
        $remoteFile = $this->remotePath(Path::join($dstDir, $name));
        $size = (int) filesize($sourceFile);
        if ($size === 0) {
            $this->request('POST', '/file/create', ['path' => $remoteFile]);
            return;
        }
        $dirData = $this->directoryData($remoteDir);
        $policy = is_array($dirData['policy'] ?? null) ? $dirData['policy'] : [];
        $policyType = (string) ($policy['type'] ?? 'local');
        $uploadBody = [
            'path' => $remoteDir,
            'size' => $size,
            'name' => $name,
            'policy_id' => (string) ($policy['id'] ?? ''),
            'last_modified' => $mtime > 0 ? $mtime * 1000 : (int) (microtime(true) * 1000),
        ];
        $upload = $this->request('PUT', '/file/upload', $uploadBody);
        if (!is_array($upload)) {
            throw new \RuntimeException('invalid upload session response');
        }
        $sessionId = (string) ($upload['sessionID'] ?? '');
        $chunkSize = (int) ($upload['chunkSize'] ?? 0);
        if ($sessionId === '' || $chunkSize <= 0) {
            throw new \RuntimeException('invalid upload session');
        }
        try {
            if ($policyType === 'local') {
                $this->upLocal($sourceFile, $size, $upload, $chunkSize);
            } elseif ($policyType === 'remote') {
                $this->upRemote($sourceFile, $size, $upload, $chunkSize);
            } elseif ($policyType === 'onedrive') {
                $this->upOneDrive($sourceFile, $size, $upload, $chunkSize);
            } elseif ($policyType === 's3') {
                $this->upS3($sourceFile, $size, $upload, $chunkSize);
            } else {
                throw new \RuntimeException('not implement');
            }
        } catch (\Throwable $e) {
            try {
                $this->request('DELETE', '/file/upload/' . rawurlencode($sessionId));
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /**
     * @param array<string,mixed> $upload
     * @return resource
     */
    private function readChunks(string $sourceFile, int $size, int $chunkSize)
    {
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        return $fh;
    }

    /** @param array<string,mixed> $upload */
    private function upLocal(string $sourceFile, int $size, array $upload, int $chunkSize): void
    {
        $sessionId = (string) $upload['sessionID'];
        $fh = $this->readChunks($sourceFile, $size, $chunkSize);
        try {
            $finish = 0;
            $chunk = 0;
            while ($finish < $size) {
                $len = min($chunkSize, $size - $finish);
                $data = fread($fh, $len);
                if ($data === false || strlen($data) !== $len) {
                    throw new \RuntimeException('failed to read upload chunk');
                }
                $url = $this->address . '/api/v3/file/upload/' . rawurlencode($sessionId) . '/' . $chunk;
                $res = $this->http('POST', $url, [
                    'Cookie: cloudreve-session=' . $this->cookie,
                    'Accept: application/json, text/plain, */*',
                    'User-Agent: ' . $this->getUA(),
                    'Content-Type: application/octet-stream',
                    'Content-Length: ' . $len,
                    'Expect:',
                ], $data);
                $json = $res['json'];
                if (!is_array($json) || (int) ($json['code'] ?? -1) !== 0) {
                    $msg = is_array($json) ? (string) ($json['msg'] ?? 'upload chunk failed') : ('upload chunk failed, status: ' . $res['status']);
                    throw new \RuntimeException($msg);
                }
                $finish += $len;
                $chunk++;
            }
        } finally {
            fclose($fh);
        }
    }

    /** @param array<string,mixed> $upload */
    private function upRemote(string $sourceFile, int $size, array $upload, int $chunkSize): void
    {
        $urls = (array) ($upload['uploadURLs'] ?? []);
        $uploadUrl = (string) ($urls[0] ?? '');
        if ($uploadUrl === '') {
            throw new \RuntimeException('empty upload url');
        }
        $credential = (string) ($upload['credential'] ?? '');
        $fh = $this->readChunks($sourceFile, $size, $chunkSize);
        try {
            $finish = 0;
            $chunk = 0;
            while ($finish < $size) {
                $len = min($chunkSize, $size - $finish);
                $data = fread($fh, $len);
                if ($data === false || strlen($data) !== $len) {
                    throw new \RuntimeException('failed to read upload chunk');
                }
                $sep = str_contains($uploadUrl, '?') ? '&' : '?';
                $res = $this->http('POST', $uploadUrl . $sep . 'chunk=' . $chunk, [
                    'Authorization: ' . $credential,
                    'User-Agent: ' . $this->getUA(),
                    'Content-Length: ' . $len,
                    'Expect:',
                ], $data);
                $json = $res['json'];
                if ($res['status'] !== 200 || !is_array($json) || (int) ($json['code'] ?? -1) !== 0) {
                    throw new \RuntimeException('remote upload chunk failed, status: ' . $res['status']);
                }
                $finish += $len;
                $chunk++;
            }
        } finally {
            fclose($fh);
        }
    }

    /** @param array<string,mixed> $upload */
    private function upOneDrive(string $sourceFile, int $size, array $upload, int $chunkSize): void
    {
        $urls = (array) ($upload['uploadURLs'] ?? []);
        $uploadUrl = (string) ($urls[0] ?? '');
        if ($uploadUrl === '') {
            throw new \RuntimeException('empty upload url');
        }
        $fh = $this->readChunks($sourceFile, $size, $chunkSize);
        try {
            $finish = 0;
            while ($finish < $size) {
                $len = min($chunkSize, $size - $finish);
                $data = fread($fh, $len);
                if ($data === false || strlen($data) !== $len) {
                    throw new \RuntimeException('failed to read upload chunk');
                }
                $res = $this->http('PUT', $uploadUrl, [
                    'Content-Range: bytes ' . $finish . '-' . ($finish + $len - 1) . '/' . $size,
                    'User-Agent: ' . $this->getUA(),
                    'Content-Length: ' . $len,
                    'Expect:',
                ], $data);
                if (!in_array($res['status'], [200, 201, 202], true)) {
                    throw new \RuntimeException('onedrive upload chunk failed, status: ' . $res['status']);
                }
                $finish += $len;
            }
        } finally {
            fclose($fh);
        }
        $this->request('POST', '/callback/onedrive/finish/' . rawurlencode((string) $upload['sessionID']), new \stdClass());
    }

    /** @param array<string,mixed> $upload */
    private function upS3(string $sourceFile, int $size, array $upload, int $chunkSize): void
    {
        $urls = array_values((array) ($upload['uploadURLs'] ?? []));
        $fh = $this->readChunks($sourceFile, $size, $chunkSize);
        $etags = [];
        try {
            $finish = 0;
            $chunk = 0;
            while ($finish < $size) {
                $len = min($chunkSize, $size - $finish);
                $data = fread($fh, $len);
                if ($data === false || strlen($data) !== $len) {
                    throw new \RuntimeException('failed to read upload chunk');
                }
                $url = (string) ($urls[$chunk] ?? '');
                if ($url === '') {
                    throw new \RuntimeException('missing s3 chunk upload url');
                }
                $res = $this->http('PUT', $url, [
                    'User-Agent: ' . $this->getUA(),
                    'Content-Length: ' . $len,
                    'Expect:',
                ], $data);
                $etag = (string) ($res['headers']['etag'] ?? '');
                if ($res['status'] !== 200 || $etag === '') {
                    throw new \RuntimeException('s3 upload chunk failed, status: ' . $res['status']);
                }
                $etags[] = $etag;
                $finish += $len;
                $chunk++;
            }
        } finally {
            fclose($fh);
        }
        $xml = '<CompleteMultipartUpload>';
        foreach ($etags as $i => $etag) {
            $xml .= '<Part><PartNumber>' . ($i + 1) . '</PartNumber><ETag>' . $etag . '</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';
        $completeUrl = (string) ($upload['completeURL'] ?? '');
        if ($completeUrl === '') {
            throw new \RuntimeException('missing complete url');
        }
        $res = $this->http('POST', $completeUrl, ['Content-Type: application/xml', 'User-Agent: ' . $this->getUA()], $xml);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('s3 complete upload failed, status: ' . $res['status']);
        }
        $this->request('GET', '/callback/s3/' . rawurlencode((string) $upload['sessionID']));
    }

    public function details(): ?array
    {
        try {
            $data = $this->request('GET', '/user/storage');
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($data)) {
            return null;
        }
        $total = (int) ($data['total'] ?? 0);
        $used = (int) ($data['used'] ?? 0);
        $free = isset($data['free']) ? (int) $data['free'] : max(0, $total - $used);
        return ['total_space' => $total, 'used_space' => $used, 'free_space' => $free];
    }
}
