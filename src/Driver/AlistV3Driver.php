<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/alist_v3: mounts a remote AList V3 / OpenList instance as a
 * storage through its HTTP API. Works against both Go OpenList and this PHP port.
 */
class AlistV3Driver extends AbstractDriver
{
    protected string $providerName = 'AList V3';
    private string $base = '';
    private string $rootFolder = '/';
    private string $username = '';
    private string $password = '';
    private string $token = '';
    private string $metaPassword = '';
    private bool $passIp = true;
    private bool $passUa = true;

    public static function info(): array
    {
        return self::makeInfo('AList V3', [
            'local_sort' => true,
            'default_root' => '/',
            'proxy_range_option' => true,
        ], [
            ['name' => 'root_folder_path', 'type' => 'string', 'default' => '/', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'url', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => 'The address of the AList V3 / OpenList server, e.g. https://example.com'],
            ['name' => 'meta_password', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'username', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'password', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'token', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'pass_ip_to_upsteam', 'type' => 'bool', 'default' => 'true', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'pass_ua_to_upsteam', 'type' => 'bool', 'default' => 'true', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'forward_archive_requests', 'type' => 'bool', 'default' => 'true', 'options' => '', 'required' => false, 'help' => ''],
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

    /** Port of AList V3 / OpenList ResolveLinkCacheMode. */
    public function resolveLinkCacheMode(string $path): int
    {
        $mode = 0;
        if ($this->passIp) {
            $mode |= 1; // LinkCacheIP
        }
        if ($this->passUa) {
            $mode |= 2; // LinkCacheUA
        }
        return $mode;
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The curl PHP extension is required for the AList V3 driver');
        }
        $url = trim((string) ($this->addition['url'] ?? ''));
        if ($url === '') {
            throw new \RuntimeException('url is required');
        }
        $this->base = rtrim($url, '/');
        $this->rootFolder = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $this->username = (string) ($this->addition['username'] ?? '');
        $this->password = (string) ($this->addition['password'] ?? '');
        $this->token = (string) ($this->addition['token'] ?? '');
        $this->metaPassword = (string) ($this->addition['meta_password'] ?? '');
        $this->passIp = self::toBool($this->addition['pass_ip_to_upsteam'] ?? null, true);
        $this->passUa = self::toBool($this->addition['pass_ua_to_upsteam'] ?? null, true);

        $me = $this->request('/me', 'GET');
        if ($this->username !== '' && (string) ($me['username'] ?? '') !== $this->username) {
            $this->login();
            $me = $this->request('/me', 'GET');
        }
        $roles = $me['role'] ?? [];
        if (!is_array($roles)) {
            $roles = [$roles];
        }
        $roles = array_map('intval', $roles);
        if (in_array(1, $roles, true)) { // guest
            $res = $this->http('GET', $this->base . '/api/public/settings');
            $mounted = $res['json']['data']['allow_mounted'] ?? null;
            if ((string) $mounted !== 'true' && $mounted !== true) {
                throw new \RuntimeException('the site does not allow mounted');
            }
        }
    }

    private function login(): void
    {
        if ($this->username === '') {
            return;
        }
        // Auth header intentionally empty for the login request itself.
        $saved = $this->token;
        $this->token = '';
        try {
            $data = $this->request('/auth/login', 'POST', ['username' => $this->username, 'password' => $this->password]);
        } catch (\Throwable $e) {
            $this->token = $saved;
            throw $e;
        }
        $this->token = (string) ($data['token'] ?? '');
    }

    /**
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function http(string $method, string $url, ?string $body = null, array $headers = [], ?string $uploadFile = null): array
    {
        $ch = curl_init($url);
        $respHeaders = [];
        $respHeadersList = [];
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
        ];
        if ($uploadFile !== null) {
            $fh = @fopen($uploadFile, 'rb');
            if ($fh === false) {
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
        $res = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($uploadFile !== null && isset($fh)) {
            fclose($fh);
        }
        curl_close($ch);
        if ($res === false) {
            throw new \RuntimeException('request failed: ' . $err);
        }
        $decoded = json_decode((string) $res, true);
        return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $res, 'json' => $decoded];
    }

    /**
     * @param array<string,mixed>|null $body
     * @param array<int,string> $headers extra raw header lines
     */
    private function request(string $api, string $method = 'POST', ?array $body = null, array $headers = [], bool $retry = false): array
    {
        $url = $this->base . '/api' . $api;
        $h = array_merge($headers, ['Authorization: ' . $this->token]);
        $raw = null;
        if ($body !== null) {
            $raw = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $h[] = 'Content-Type: application/json';
        }
        $res = $this->http($method, $url, $raw, $h);
        if ($res['status'] >= 400) {
            throw new \RuntimeException('request failed, status: ' . $res['status']);
        }
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('request failed: invalid response');
        }
        $code = (int) ($json['code'] ?? 0);
        if ($code !== 200) {
            if (($code === 401 || $code === 403) && !$retry && $api !== '/auth/login') {
                $this->login();
                return $this->request($api, $method, $body, $headers, true);
            }
            throw new \RuntimeException('request failed,code: ' . $code . ', message: ' . (string) ($json['message'] ?? ''));
        }
        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    private function upstreamPath(string $actual): string
    {
        $actual = Path::fixAndClean('/' . ltrim($actual, '/'));
        if ($this->rootFolder === '/') {
            return $actual;
        }
        return $actual === '/' ? $this->rootFolder : Path::join($this->rootFolder, $actual);
    }

    private static function parseHashInfo(string $hashInfo): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $hashInfo) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$algo, $val] = explode(':', $line, 2);
            if ($algo !== '' && $val !== '') {
                $out[strtolower(trim($algo))] = trim($val);
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $data */
    private function objFrom(array $data, string $fallbackName = ''): Obj
    {
        $obj = new Obj();
        $obj->name = (string) ($data['name'] ?? $fallbackName);
        $obj->size = (int) ($data['size'] ?? 0);
        $obj->isDir = (bool) ($data['is_dir'] ?? false);
        $obj->modified = Util::parseTime($data['modified'] ?? null);
        $obj->created = Util::parseTime($data['created'] ?? ($data['modified'] ?? null));
        $obj->thumb = (string) ($data['thumb'] ?? '');
        $obj->hashInfo = self::parseHashInfo((string) ($data['hashinfo'] ?? ''));
        $obj->provider = $this->providerName;
        return $obj;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $data = $this->request('/fs/list', 'POST', [
            'page' => 1, 'per_page' => 0, 'path' => $this->upstreamPath($dir),
            'password' => $this->metaPassword, 'refresh' => false,
        ]);
        $out = [];
        foreach ((array) ($data['content'] ?? []) as $f) {
            if (is_array($f)) {
                $out[] = $this->objFrom($f);
            }
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->provider = $this->providerName;
            return $obj;
        }
        try {
            $data = $this->request('/fs/get', 'POST', ['path' => $this->upstreamPath($path), 'password' => $this->metaPassword]);
        } catch (\Throwable $e) {
            if (str_contains(strtolower($e->getMessage()), 'not found') || str_contains($e->getMessage(), 'not exist')) {
                throw new \RuntimeException('object not found');
            }
            throw $e;
        }
        return $this->objFrom($data, Path::base($path));
    }

    public function exists(string $path): bool
    {
        try {
            $this->get($path);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $headers = [];
        if ($this->passUa && !empty($args['user_agent'])) {
            $headers[] = 'User-Agent: ' . $args['user_agent'];
        }
        if ($this->passIp && !empty($args['ip'])) {
            $headers[] = 'X-Forwarded-For: ' . $args['ip'];
            $headers[] = 'X-Real-Ip: ' . $args['ip'];
        }
        $data = $this->request('/fs/get', 'POST', ['path' => $this->upstreamPath($path), 'password' => $this->metaPassword], $headers);
        $url = (string) ($data['raw_url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('empty raw_url from upstream');
        }
        if (str_starts_with($url, '/')) {
            $url = $this->base . $url;
        }
        return ['kind' => 'redirect', 'url' => $url, 'headers' => []];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $this->request('/fs/mkdir', 'POST', ['path' => Path::join($this->upstreamPath($parentDir), $name)]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $upstream = Path::join($this->upstreamPath($dstDir), $name);
        $this->putRaw($upstream, $sourceFile, false);
    }

    private function putRaw(string $upstreamPath, string $sourceFile, bool $retry): void
    {
        $headers = [
            'Authorization: ' . $this->token,
            'File-Path: ' . $upstreamPath,
            'Password: ' . $this->metaPassword,
            'Overwrite: true',
            'Content-Type: application/octet-stream',
        ];
        $res = $this->http('PUT', $this->base . '/api/fs/put', null, $headers, $sourceFile);
        $decoded = $res['json'];
        if (!is_array($decoded)) {
            // Some servers reply text/plain for path errors
            $decoded = json_decode($res['body'], true);
        }
        $code = is_array($decoded) ? (int) ($decoded['code'] ?? 0) : 0;
        if ($res['status'] >= 400 && !is_array($decoded)) {
            throw new \RuntimeException('request failed, status: ' . $res['status']);
        }
        if ($code !== 200) {
            if (($code === 401 || $code === 403) && !$retry) {
                $this->login();
                $this->putRaw($upstreamPath, $sourceFile, true);
                return;
            }
            throw new \RuntimeException('request failed,code: ' . $code . ', message: ' . (string) (is_array($decoded) ? ($decoded['message'] ?? '') : $res['body']));
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $this->request('/fs/remove', 'POST', [
            'dir' => $this->upstreamPath(Path::dir($path)),
            'names' => [Path::base($path)],
        ]);
    }

    public function rename(string $path, string $newName): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $this->request('/fs/rename', 'POST', ['path' => $this->upstreamPath($path), 'name' => $newName]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $this->transfer('/fs/move', $srcPath, $dstDir, $newName);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $this->transfer('/fs/copy', $srcPath, $dstDir, $newName);
    }

    private function transfer(string $api, string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $baseName = Path::base($srcPath);
        $this->request($api, 'POST', [
            'src_dir' => $this->upstreamPath(Path::dir($srcPath)),
            'dst_dir' => $this->upstreamPath($dstDir),
            'names' => [$baseName],
        ]);
        if ($newName !== '' && $newName !== $baseName) {
            $this->rename(Path::join($dstDir, $baseName), $newName);
        }
    }
}
