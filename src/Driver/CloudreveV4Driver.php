<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/cloudreve_v4 (Cloudreve V4 API, /api/v4).
 *
 * Supports email/password login, token refresh/validation via JWT payload,
 * cursor-paginated file listing, folder size / thumbnail enrichment, download
 * URL generation, mkdir/move/rename/copy/remove (including lock-conflict
 * recovery), upload sessions (local, remote, OneDrive, S3 and KS3 policies),
 * empty-file creation and storage capacity details.
 *
 * Notes:
 *  - Captcha login requires an OCR endpoint. An optional hidden addition key
 *    `ocr_api` can be supplied; otherwise captcha login reports an error.
 *  - Rotated access/refresh tokens are kept in memory (there is no storage
 *    persistence hook in this runtime).
 */
final class CloudreveV4Driver extends AbstractDriver
{
    private string $address = '';
    private string $rootFolder = 'cloudreve://my';
    private string $username = '';
    private string $password = '';
    private string $accessToken = '';
    private string $refreshToken = '';
    private string $accessExpires = '';
    private string $refreshExpires = '';
    private string $customUA = '';
    private bool $enableFolderSize = false;
    private bool $enableThumb = false;
    private bool $enableVersionUpload = false;
    private bool $hideUploading = false;
    private string $orderBy = 'name';
    private string $orderDirection = 'asc';

    private const CODE_LOGIN_REQUIRED = 401;
    private const CODE_PATH_NOT_EXIST = 40016;
    private const CODE_CREDENTIAL_INVALID = 40020;
    private const CODE_OBJECT_EXISTED = 40004;
    private const ERROR_ISSUE_TOKEN = 'failed to issue token';

    public static function info(): array
    {
        return self::metaInfo('Cloudreve V4');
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
        $address = trim((string) ($this->addition['address'] ?? ''));
        if ($address === '') {
            throw new \RuntimeException('address is required');
        }
        $this->address = rtrim($address, '/');
        $root = trim((string) ($this->addition['root_folder_path'] ?? ''));
        if ($root === '' || $root === '/') {
            $root = 'cloudreve://my';
        }
        $this->rootFolder = rtrim($root, '/');
        $this->username = (string) ($this->addition['username'] ?? '');
        $this->password = (string) ($this->addition['password'] ?? '');
        $this->accessToken = trim((string) ($this->addition['access_token'] ?? ''));
        $this->refreshToken = trim((string) ($this->addition['refresh_token'] ?? ''));
        $this->customUA = trim((string) ($this->addition['custom_ua'] ?? ''));
        $this->enableFolderSize = self::toBool($this->addition['enable_folder_size'] ?? null, false);
        $this->enableThumb = self::toBool($this->addition['enable_thumb'] ?? null, false);
        $this->enableVersionUpload = self::toBool($this->addition['enable_version_upload'] ?? null, false);
        $this->hideUploading = self::toBool($this->addition['hide_uploading'] ?? null, false);
        $ob = trim((string) ($this->addition['order_by'] ?? 'name'));
        $this->orderBy = $ob !== '' ? $ob : 'name';
        $od = strtolower(trim((string) ($this->addition['order_direction'] ?? 'asc')));
        $this->orderDirection = $od === 'desc' ? 'desc' : 'asc';

        if ($this->isShare()) {
            return;
        }
        if ($this->canLogin()) {
            $this->login();
            return;
        }
        if ($this->refreshToken !== '') {
            $this->refreshToken();
            return;
        }
        if ($this->accessToken === '') {
            throw new \RuntimeException('no way to authenticate. At least AccessToken is required');
        }
        $this->parseJwt($this->accessToken);
    }

    private function getUA(): string
    {
        if ($this->customUA !== '') {
            return $this->customUA;
        }
        return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36';
    }

    private function isShare(): bool
    {
        return str_ends_with($this->rootFolder, '@share');
    }

    private function canLogin(): bool
    {
        return $this->username !== '' && $this->password !== '';
    }

    /**
     * Convert a storage-internal path into the Cloudreve URI used by the API.
     */
    private function apiUri(string $internalPath): string
    {
        $internalPath = Path::fixAndClean('/' . ltrim($internalPath, '/'));
        $root = rtrim($this->rootFolder, '/');
        if ($internalPath === '/') {
            return $root;
        }
        return $root . '/' . ltrim($internalPath, '/');
    }

    /** @return array{token_type:string,sub:string,exp:int,raw:array<string,mixed>} */
    private function parseJwt(string $token): array
    {
        $split = explode('.', $token);
        if (count($split) !== 3) {
            throw new \RuntimeException('invalid token length: ' . count($split) . ', ensure the token is a valid JWT');
        }
        $payload = strtr($split[1], '-_', '+/');
        $pad = strlen($payload) % 4;
        if ($pad > 0) {
            $payload .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode($payload, true);
        if ($raw === false) {
            throw new \RuntimeException('invalid token encoding, ensure the token is a valid JWT');
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException('invalid token content, ensure the token is a valid JWT');
        }
        return [
            'token_type' => (string) ($data['token_type'] ?? ''),
            'sub' => (string) ($data['sub'] ?? ''),
            'exp' => (int) ($data['exp'] ?? 0),
            'raw' => $data,
        ];
    }

    private function parseRfc3339(?string $value): ?int
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        // PHP's parser can be picky about nanosecond precision; trim fractional seconds.
        $normalized = preg_replace('/(\.\d{6})\d+/', '$1', $value);
        $ts = strtotime((string) $normalized);
        return $ts === false ? null : $ts;
    }

    private function isTokenExpired(): bool
    {
        if ($this->isShare()) {
            return false;
        }
        if ($this->refreshToken === '') {
            return $this->canLogin();
        }
        if ($this->accessToken === '') {
            return true;
        }
        $expires = null;
        if ($this->accessExpires !== '') {
            $expires = $this->parseRfc3339($this->accessExpires);
            if ($expires === null) {
                return false;
            }
        } else {
            try {
                $expires = $this->parseJwt($this->accessToken)['exp'];
            } catch (\Throwable) {
                return false;
            }
        }
        $ddl = time() + 600;
        if ($expires < $ddl) {
            if ($this->refreshExpires !== '') {
                $refreshExpires = $this->parseRfc3339($this->refreshExpires);
                if ($refreshExpires === null) {
                    return false;
                }
                if ($refreshExpires < time()) {
                    return $this->canLogin();
                }
            }
            return true;
        }
        return false;
    }

    /**
     * Low-level API call. Returns decoded `data` member.
     *
     * @param array<string,mixed> $query
     * @param mixed $body JSON-serialisable body or raw string when $rawBody is set
     * @return mixed
     */
    private function _requestRaw(string $method, string $path, array $query = [], mixed $body = null, array $extraHeaders = [], bool $rawBody = false): array
    {
        $url = $this->address . '/api/v4' . $path;
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        $headers = [
            'Accept' => 'application/json, text/plain, */*',
            'User-Agent' => $this->getUA(),
        ];
        if ($this->accessToken !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->accessToken;
        }
        $send = null;
        if ($rawBody) {
            $send = $body === null ? null : (string) $body;
        } elseif ($body !== null) {
            $send = $body;
        }
        foreach ($extraHeaders as $k => $v) {
            $headers[$k] = $v;
        }
        return Http::request($method, $url, $send, $headers, ['timeout' => 120]);
    }

    private function _request(string $method, string $path, array $query = [], mixed $body = null, array $extraHeaders = [], bool $rawBody = false): mixed
    {
        $res = $this->_requestRaw($method, $path, $query, $body, $extraHeaders, $rawBody);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException($res['body'] !== '' ? $res['body'] : ('request failed, status: ' . $res['status']));
        }
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('invalid response: ' . substr($res['body'], 0, 300));
        }
        $code = (int) ($json['code'] ?? 0);
        if ($code !== 0) {
            if ($code === self::CODE_LOGIN_REQUIRED && $this->canLogin() && $path !== '/session/token/refresh') {
                $this->login();
                return $this->requestWithTokenCheck($method, $path, $query, $body, $extraHeaders, $rawBody);
            }
            if ($code === self::CODE_CREDENTIAL_INVALID) {
                throw new \RuntimeException(self::ERROR_ISSUE_TOKEN);
            }
            if ($code === self::CODE_PATH_NOT_EXIST) {
                throw new \RuntimeException('object not found');
            }
            if ($code === self::CODE_OBJECT_EXISTED) {
                throw new \RuntimeException('object already exists');
            }
            throw new \RuntimeException($code . ': ' . (string) ($json['msg'] ?? ''));
        }
        return $json['data'] ?? null;
    }

    private function requestWithTokenCheck(string $method, string $path, array $query, mixed $body, array $extraHeaders, bool $rawBody): mixed
    {
        if ($this->isTokenExpired()) {
            $this->refreshToken();
        }
        return $this->_request($method, $path, $query, $body, $extraHeaders, $rawBody);
    }

    private function request(string $method, string $path, array $query = [], mixed $body = null, array $extraHeaders = [], bool $rawBody = false): mixed
    {
        if ($this->isTokenExpired()) {
            $this->refreshToken();
        }
        return $this->_request($method, $path, $query, $body, $extraHeaders, $rawBody);
    }

    private function login(): void
    {
        $site = $this->_request('GET', '/site/config/login');
        $needCaptcha = is_array($site) && !empty($site['login_captcha']);
        $prepare = $this->_request('GET', '/session/prepare', ['email' => $this->username]);
        if (!is_array($prepare)) {
            throw new \RuntimeException('invalid prepare login response');
        }
        if (empty($prepare['password_enabled'])) {
            throw new \RuntimeException('password not enabled');
        }
        if (!empty($prepare['webauthn_enabled'])) {
            throw new \RuntimeException('webauthn not support');
        }
        $lastError = null;
        for ($i = 0; $i < 5; $i++) {
            try {
                $this->doLogin($needCaptcha);
                return;
            } catch (\Throwable $e) {
                $lastError = $e;
                if ($e->getMessage() !== 'CAPTCHA not match.') {
                    break;
                }
            }
        }
        throw $lastError ?? new \RuntimeException('login failed');
    }

    private function doLogin(bool $needCaptcha): void
    {
        $loginBody = [
            'email' => $this->username,
            'password' => $this->password,
        ];
        if ($needCaptcha) {
            $config = $this->_request('GET', '/site/config/basic');
            $captchaType = is_array($config) ? (string) ($config['captcha_type'] ?? '') : '';
            if ($captchaType !== 'normal') {
                throw new \RuntimeException('captcha type ' . $captchaType . ' not support');
            }
            $captcha = $this->_request('GET', '/site/captcha');
            $image = is_array($captcha) ? (string) ($captcha['image'] ?? '') : '';
            $ticket = is_array($captcha) ? (string) ($captcha['ticket'] ?? '') : '';
            if (!str_starts_with($image, 'data:image/png;base64,')) {
                throw new \RuntimeException('can not get captcha');
            }
            $ocrApi = trim((string) ($this->addition['ocr_api'] ?? ''));
            if ($ocrApi === '') {
                throw new \RuntimeException('captcha enabled and ocr_api is not configured');
            }
            $comma = strpos($image, ',');
            $png = base64_decode(substr($image, $comma === false ? 0 : $comma + 1));
            if ($png === false) {
                throw new \RuntimeException('can not decode captcha');
            }
            $tmp = tempnam(sys_get_temp_dir(), 'crv4_cap_');
            if ($tmp === false) {
                throw new \RuntimeException('failed to create temp file for captcha');
            }
            file_put_contents($tmp, $png);
            try {
                $ocr = Http::request('POST', $ocrApi, [
                    'image' => new \CURLFile($tmp, 'image/png', 'validateCode.png'),
                ], ['Accept' => 'application/json'], ['form' => true, 'timeout' => 60]);
            } finally {
                @unlink($tmp);
            }
            $oj = $ocr['json'];
            if (!is_array($oj) || (int) ($oj['status'] ?? 0) !== 200) {
                throw new \RuntimeException('ocr error:' . (is_array($oj) ? (string) ($oj['msg'] ?? '') : $ocr['body']));
            }
            $captchaCode = is_array($oj) ? (string) ($oj['result'] ?? '') : '';
            if ($captchaCode === '') {
                throw new \RuntimeException('ocr error: empty result');
            }
            $loginBody['ticket'] = $ticket;
            $loginBody['captcha'] = $captchaCode;
        }
        $token = $this->_request('POST', '/session/token', [], $loginBody);
        if (!is_array($token) || !isset($token['token']) || !is_array($token['token'])) {
            throw new \RuntimeException('invalid token response');
        }
        $t = $token['token'];
        $this->accessToken = (string) ($t['access_token'] ?? '');
        $this->refreshToken = (string) ($t['refresh_token'] ?? '');
        $this->accessExpires = (string) ($t['access_expires'] ?? '');
        $this->refreshExpires = (string) ($t['refresh_expires'] ?? '');
        $this->persistAddition(['access_token' => $this->accessToken, 'refresh_token' => $this->refreshToken]);
    }

    private function refreshToken(): void
    {
        if ($this->refreshToken === '') {
            if ($this->canLogin()) {
                try {
                    $this->login();
                } catch (\Throwable $e) {
                    throw new \RuntimeException('cannot login to get refresh token, error: ' . $e->getMessage());
                }
            }
            return;
        }
        try {
            $this->parseJwt($this->refreshToken);
        } catch (\Throwable $e) {
            if ($this->canLogin()) {
                $this->login();
                return;
            }
            throw new \RuntimeException('invalid refresh token: ' . $e->getMessage());
        }
        try {
            $token = $this->_request('POST', '/session/token/refresh', [], ['refresh_token' => $this->refreshToken]);
        } catch (\Throwable $e) {
            if ($e->getMessage() === self::ERROR_ISSUE_TOKEN) {
                if ($this->canLogin()) {
                    $this->login();
                    return;
                }
                throw new \RuntimeException(self::ERROR_ISSUE_TOKEN);
            }
            throw $e;
        }
        if (!is_array($token)) {
            throw new \RuntimeException('invalid refresh token response');
        }
        $this->accessToken = (string) ($token['access_token'] ?? '');
        $this->refreshToken = (string) ($token['refresh_token'] ?? '');
        $this->accessExpires = (string) ($token['access_expires'] ?? '');
        $this->refreshExpires = (string) ($token['refresh_expires'] ?? '');
        $this->persistAddition(['access_token' => $this->accessToken, 'refresh_token' => $this->refreshToken]);
    }

    /** @param array<string,mixed> $file */
    private function fileToObj(array $file, string $internalPath): Obj
    {
        $type = (int) ($file['type'] ?? 0);
        $obj = new Obj();
        $obj->id = (string) ($file['id'] ?? '');
        $obj->name = (string) ($file['name'] ?? Path::base($internalPath));
        $obj->size = (int) ($file['size'] ?? 0);
        $obj->isDir = $type === 1;
        $obj->modified = Util::parseTime($file['updated_at'] ?? null);
        $obj->created = Util::parseTime($file['created_at'] ?? null);
        $obj->path = $internalPath;
        $obj->provider = 'Cloudreve V4';
        return $obj;
    }

    /** @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string} */
    private function fileList(string $uri, int $pageSize, string $orderBy, string $orderDir, string $page = '0', string $nextToken = ''): array
    {
        $query = [
            'page_size' => (string) $pageSize,
            'uri' => $uri,
            'order_by' => $orderBy,
            'order_direction' => $orderDir,
            'page' => $page,
        ];
        if ($nextToken !== '') {
            $query['next_page_token'] = $nextToken;
        }
        $res = $this->_requestRaw('GET', '/file', $query);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException($res['body'] !== '' ? $res['body'] : ('request failed, status: ' . $res['status']));
        }
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('invalid response');
        }
        $code = (int) ($json['code'] ?? 0);
        if ($code !== 0) {
            if ($code === self::CODE_LOGIN_REQUIRED && $this->canLogin()) {
                $this->login();
                return $this->fileList($uri, $pageSize, $orderBy, $orderDir, $page, $nextToken);
            }
            if ($code === self::CODE_CREDENTIAL_INVALID) {
                throw new \RuntimeException(self::ERROR_ISSUE_TOKEN);
            }
            if ($code === self::CODE_PATH_NOT_EXIST) {
                throw new \RuntimeException('object not found');
            }
            throw new \RuntimeException($code . ': ' . (string) ($json['msg'] ?? ''));
        }
        $data = $json['data'] ?? [];
        return is_array($data) ? $data : [];
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $uri = $this->apiUri($dir);
        if ($this->isTokenExpired()) {
            $this->refreshToken();
        }
        $pageSize = 100;
        $files = [];
        $nextToken = '';
        while (true) {
            $r = $this->fileList($uri, $pageSize, $this->orderBy, $this->orderDirection, '0', $nextToken);
            foreach ((array) ($r['files'] ?? []) as $f) {
                if (is_array($f)) {
                    $files[] = $f;
                }
            }
            $next = (string) ($r['pagination']['next_token'] ?? '');
            if ($next === '' || count((array) ($r['files'] ?? [])) < $pageSize) {
                break;
            }
            $nextToken = $next;
        }
        if ($this->hideUploading) {
            $files = array_values(array_filter($files, static function (array $src): bool {
                $meta = $src['metadata'] ?? null;
                return !is_array($meta) || !array_key_exists('sys:upload_session_id', $meta) || $meta['sys:upload_session_id'] === null;
            }));
        }
        $out = [];
        foreach ($files as $src) {
            $name = (string) ($src['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $type = (int) ($src['type'] ?? 0);
            if ($this->enableFolderSize && $type === 1) {
                try {
                    $ds = $this->request('GET', '/file/info', ['uri' => (string) ($src['path'] ?? ''), 'folder_summary' => 'true']);
                    if (is_array($ds) && (int) ($ds['folder_summary']['size'] ?? 0) > 0) {
                        $src['size'] = (int) $ds['folder_summary']['size'];
                    }
                } catch (\Throwable) {
                }
            }
            $thumb = '';
            $meta = $src['metadata'] ?? null;
            $thumbDisabled = is_array($meta) && array_key_exists('thumb:disabled', $meta) && (string) $meta['thumb:disabled'] !== '';
            if ($this->enableThumb && $type === 0 && !$thumbDisabled) {
                try {
                    $t = $this->request('GET', '/file/thumb', ['uri' => (string) ($src['path'] ?? '')]);
                    if (is_array($t) && (string) ($t['url'] ?? '') !== '') {
                        $thumb = (string) $t['url'];
                    }
                } catch (\Throwable) {
                }
            }
            $obj = $this->fileToObj($src, Path::join($dir, $name));
            $obj->thumb = $thumb;
            $out[] = $obj;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->provider = 'Cloudreve V4';
            $obj->path = '/';
            return $obj;
        }
        $info = $this->request('GET', '/file/info', ['uri' => $this->apiUri($path)]);
        if (!is_array($info) || (string) ($info['name'] ?? '') === '') {
            throw new \RuntimeException('object not found');
        }
        return $this->fileToObj($info, $path);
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
        $uri = $this->apiUri($path);
        $res = $this->request('POST', '/file/url', [], ['uris' => [$uri], 'download' => true]);
        $urls = is_array($res) ? ($res['urls'] ?? []) : [];
        if (!is_array($urls) || count($urls) === 0) {
            throw new \RuntimeException('server returns no url');
        }
        $url = (string) ($urls[0]['url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('server returns no url');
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

    public function makeDir(string $parentDir, string $name): void
    {
        $this->request('POST', '/file/create', [], [
            'type' => 'folder',
            'uri' => $this->apiUri(Path::join($parentDir, $name)),
            'error_on_conflict' => true,
        ]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $this->request('POST', '/file/move', [], [
            'uris' => [$this->apiUri($srcPath)],
            'dst' => $this->apiUri($dstDir),
            'copy' => false,
        ]);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $this->request('POST', '/file/rename', [], [
            'new_name' => $newName,
            'uri' => $this->apiUri($path),
        ]);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $this->request('POST', '/file/move', [], [
            'uris' => [$this->apiUri($srcPath)],
            'dst' => $this->apiUri($dstDir),
            'copy' => true,
        ]);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $body = [
            'uris' => [$this->apiUri($path)],
            'unlink' => false,
            'skip_soft_delete' => true,
        ];
        $res = $this->_requestRaw('DELETE', '/file', [], $body);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException($res['body'] !== '' ? $res['body'] : ('request failed, status: ' . $res['status']));
        }
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('invalid response');
        }
        $code = (int) ($json['code'] ?? 0);
        if ($code === 0) {
            return;
        }
        $msg = (string) ($json['msg'] ?? '');
        if ($code === 40073 && $msg === 'Lock conflict' && isset($json['data']) && is_array($json['data']) && count($json['data']) > 0) {
            $tokens = [];
            foreach ($json['data'] as $item) {
                if (is_array($item) && isset($item['token'])) {
                    $tokens[] = (string) $item['token'];
                }
            }
            $this->request('DELETE', '/file/lock', [], ['tokens' => $tokens]);
            $this->request('DELETE', '/file', [], $body);
            return;
        }
        throw new \RuntimeException($msg !== '' ? $msg : ('request failed, code: ' . $code));
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $size = (int) filesize($sourceFile);
        if ($size === 0) {
            $this->request('POST', '/file/create', [], [
                'type' => 'file',
                'uri' => $this->apiUri(Path::join($dstDir, $name)),
                'error_on_conflict' => true,
            ]);
            return;
        }
        $dirUri = $this->apiUri($dstDir);
        $r = $this->fileList($dirUri, 10, 'created_at', 'asc', '0');
        $policy = is_array($r['storage_policy'] ?? null) ? $r['storage_policy'] : [];
        $body = [
            'uri' => $this->apiUri(Path::join($dstDir, $name)),
            'size' => $size,
            'policy_id' => (string) ($policy['id'] ?? ''),
            'last_modified' => $mtime > 0 ? $mtime * 1000 : (int) round(microtime(true) * 1000),
            'mime_type' => '',
        ];
        if ($this->enableVersionUpload) {
            $body['entity_type'] = 'version';
        }
        $u = $this->request('PUT', '/file/upload', [], $body);
        if (!is_array($u)) {
            throw new \RuntimeException('invalid upload session response');
        }
        try {
            $storagePolicy = is_array($u['storage_policy'] ?? null) ? $u['storage_policy'] : [];
            $type = (string) ($storagePolicy['type'] ?? 'local');
            $relay = !empty($storagePolicy['relay']);
            if ($relay || $type === 'local') {
                $this->upLocal($sourceFile, $size, $u);
            } elseif ($type === 'remote') {
                $this->upRemote($sourceFile, $size, $u);
            } elseif ($type === 'onedrive') {
                $this->upOneDrive($sourceFile, $size, $u);
            } elseif ($type === 's3' || $type === 'ks3') {
                $this->upS3($sourceFile, $size, $u, $type);
            } else {
                throw new \RuntimeException('not implement');
            }
        } catch (\Throwable $e) {
            try {
                $this->request('DELETE', '/file/upload', [], [
                    'id' => (string) ($u['session_id'] ?? ''),
                    'uri' => (string) ($u['uri'] ?? ''),
                ]);
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /** @param array<string,mixed> $u */
    private function upLocal(string $sourceFile, int $size, array $u): void
    {
        $sessionId = (string) ($u['session_id'] ?? '');
        $default = (int) ($u['chunk_size'] ?? 0);
        if ($default <= 0) {
            $default = $size;
        }
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            $finish = 0;
            $chunk = 0;
            while ($finish < $size) {
                $byteSize = min($default, $size - $finish);
                $data = '';
                while (strlen($data) < $byteSize) {
                    $part = fread($fh, $byteSize - strlen($data));
                    if ($part === false || $part === '') {
                        throw new \RuntimeException('failed to read upload chunk');
                    }
                    $data .= $part;
                }
                $ok = false;
                $lastErr = '';
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    try {
                        $this->request('POST', '/file/upload/' . rawurlencode($sessionId) . '/' . $chunk, [], $data, [
                            'Content-Type' => 'application/octet-stream',
                            'Content-Length' => (string) $byteSize,
                        ], true);
                        $ok = true;
                        break;
                    } catch (\Throwable $e) {
                        $lastErr = $e->getMessage();
                    }
                }
                if (!$ok) {
                    throw new \RuntimeException($lastErr !== '' ? $lastErr : 'upload chunk failed');
                }
                $finish += $byteSize;
                $chunk++;
            }
        } finally {
            fclose($fh);
        }
    }

    /** @param array<string,mixed> $u */
    private function upRemote(string $sourceFile, int $size, array $u): void
    {
        $uploadUrls = (array) ($u['upload_urls'] ?? []);
        $uploadUrl = (string) ($uploadUrls[0] ?? '');
        if ($uploadUrl === '') {
            throw new \RuntimeException('empty upload url');
        }
        $credential = (string) ($u['credential'] ?? '');
        $default = (int) ($u['chunk_size'] ?? 0);
        if ($default <= 0) {
            $default = $size;
        }
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            $finish = 0;
            $chunk = 0;
            while ($finish < $size) {
                $byteSize = min($default, $size - $finish);
                $data = '';
                while (strlen($data) < $byteSize) {
                    $part = fread($fh, $byteSize - strlen($data));
                    if ($part === false || $part === '') {
                        throw new \RuntimeException('failed to read upload chunk');
                    }
                    $data .= $part;
                }
                $sep = str_contains($uploadUrl, '?') ? '&' : '?';
                $url = $uploadUrl . $sep . 'chunk=' . $chunk;
                $lastErr = '';
                $ok = false;
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    try {
                        $res = Http::request('POST', $url, $data, [
                            'Authorization' => $credential,
                            'User-Agent' => $this->getUA(),
                            'Content-Length' => (string) $byteSize,
                        ], ['timeout' => 120]);
                        if ($res['status'] !== 200 || !is_array($res['json']) || (int) ($res['json']['code'] ?? -1) !== 0) {
                            throw new \RuntimeException('remote upload chunk failed, status: ' . $res['status']);
                        }
                        $ok = true;
                        break;
                    } catch (\Throwable $e) {
                        $lastErr = $e->getMessage();
                        usleep(500000 * ($attempt + 1));
                    }
                }
                if (!$ok) {
                    throw new \RuntimeException($lastErr);
                }
                $finish += $byteSize;
                $chunk++;
            }
        } finally {
            fclose($fh);
        }
    }

    /** @param array<string,mixed> $u */
    private function upOneDrive(string $sourceFile, int $size, array $u): void
    {
        $uploadUrls = (array) ($u['upload_urls'] ?? []);
        $uploadUrl = (string) ($uploadUrls[0] ?? '');
        if ($uploadUrl === '') {
            throw new \RuntimeException('empty upload url');
        }
        $default = (int) ($u['chunk_size'] ?? 0);
        if ($default <= 0) {
            $default = $size;
        }
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            $finish = 0;
            while ($finish < $size) {
                $byteSize = min($default, $size - $finish);
                $data = '';
                while (strlen($data) < $byteSize) {
                    $part = fread($fh, $byteSize - strlen($data));
                    if ($part === false || $part === '') {
                        throw new \RuntimeException('failed to read upload chunk');
                    }
                    $data .= $part;
                }
                $ok = false;
                $lastErr = '';
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    try {
                        $res = Http::request('PUT', $uploadUrl, $data, [
                            'Content-Range' => 'bytes ' . $finish . '-' . ($finish + $byteSize - 1) . '/' . $size,
                            'User-Agent' => $this->getUA(),
                            'Content-Length' => (string) $byteSize,
                        ], ['timeout' => 120]);
                        if (!in_array($res['status'], [200, 201, 202], true)) {
                            if ($res['status'] >= 500 && $res['status'] <= 504) {
                                throw new \RuntimeException('server error: ' . $res['status']);
                            }
                            throw new \RuntimeException($res['body'] !== '' ? $res['body'] : ('onedrive upload chunk failed, status: ' . $res['status']));
                        }
                        $ok = true;
                        break;
                    } catch (\Throwable $e) {
                        $lastErr = $e->getMessage();
                        if (!str_starts_with($lastErr, 'server error:')) {
                            break;
                        }
                        usleep(500000 * ($attempt + 1));
                    }
                }
                if (!$ok) {
                    throw new \RuntimeException($lastErr);
                }
                $finish += $byteSize;
            }
        } finally {
            fclose($fh);
        }
        $this->request('POST', '/callback/onedrive/' . rawurlencode((string) ($u['session_id'] ?? '')) . '/' . rawurlencode((string) ($u['callback_secret'] ?? '')), [], new \stdClass());
    }

    /** @param array<string,mixed> $u */
    private function upS3(string $sourceFile, int $size, array $u, string $s3Type): void
    {
        $uploadUrls = array_values((array) ($u['upload_urls'] ?? []));
        $default = (int) ($u['chunk_size'] ?? 0);
        if ($default <= 0) {
            $default = $size;
        }
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        $etags = [];
        try {
            $finish = 0;
            $chunk = 0;
            while ($finish < $size) {
                $byteSize = min($default, $size - $finish);
                $data = '';
                while (strlen($data) < $byteSize) {
                    $part = fread($fh, $byteSize - strlen($data));
                    if ($part === false || $part === '') {
                        throw new \RuntimeException('failed to read upload chunk');
                    }
                    $data .= $part;
                }
                $url = (string) ($uploadUrls[$chunk] ?? '');
                if ($url === '') {
                    throw new \RuntimeException('missing s3 chunk upload url');
                }
                $ok = false;
                $lastErr = '';
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    try {
                        $headers = [
                            'User-Agent' => $this->getUA(),
                            'Content-Length' => (string) $byteSize,
                        ];
                        if ($s3Type === 'ks3') {
                            $headers['Content-Type'] = 'application/octet-stream';
                        }
                        $res = Http::request('PUT', $url, $data, $headers, ['timeout' => 120]);
                        $etag = (string) ($res['headers']['etag'] ?? '');
                        if ($res['status'] !== 200) {
                            throw new \RuntimeException('server error: ' . $res['status']);
                        }
                        if ($etag === '') {
                            throw new \RuntimeException('failed to get ETag from header');
                        }
                        $etags[] = $etag;
                        $ok = true;
                        break;
                    } catch (\Throwable $e) {
                        $lastErr = $e->getMessage();
                        usleep(500000 * ($attempt + 1));
                    }
                }
                if (!$ok) {
                    throw new \RuntimeException($lastErr);
                }
                $finish += $byteSize;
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
        $completeUrl = (string) ($u['completeURL'] ?? '');
        if ($completeUrl === '') {
            throw new \RuntimeException('missing complete url');
        }
        $res = Http::request('POST', $completeUrl, $xml, [
            'Content-Type' => $s3Type === 'ks3' ? 'application/octet-stream' : 'application/xml',
            'User-Agent' => $this->getUA(),
        ], ['timeout' => 120]);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('up status: ' . $res['status'] . ', error: ' . $res['body']);
        }
        $this->request('GET', '/callback/' . $s3Type . '/' . rawurlencode((string) ($u['session_id'] ?? '')) . '/' . rawurlencode((string) ($u['callback_secret'] ?? '')));
    }

    public function details(): ?array
    {
        try {
            $r = $this->request('GET', '/user/capacity');
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($r)) {
            return null;
        }
        $total = (int) ($r['total'] ?? 0);
        $used = (int) ($r['used'] ?? 0);
        return [
            'total_space' => $total,
            'used_space' => $used,
            'free_space' => max(0, $total - $used),
        ];
    }
}
