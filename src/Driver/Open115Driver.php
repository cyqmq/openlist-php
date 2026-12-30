<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/115_open (115 Open Platform API + Aliyun OSS upload).
 * Uses pure curl; token refresh on code 99 / 401*, root_folder_id path
 * resolution, paginated listing, download URLs, folder/delete/move/copy/rename,
 * rapid upload (status=2), two-way sign_check (status 6/7/8) and OSS upload:
 * by default files use sequential OSS multipart with callback headers (Go
 * parity); hidden additions api_base/auth_base override https://proapi.115.com
 * and https://passportapi.115.com, and oss_multipart_threshold / oss_part_size /
 * oss_concurrency tune the multipart path for tests/proxies.
 */
final class Open115Driver extends AbstractDriver
{
    private string $apiBase = 'https://proapi.115.com';
    private string $authBase = 'https://passportapi.115.com';
    private string $rootId = '0';
    private string $orderBy = '';
    private string $orderDirection = 'asc';
    private float $limitRate = 1.0;
    private int $pageSize = 200;
    private string $accessToken = '';
    private string $refreshToken = '';
    private int $lastRequestAt = 0;
    private int $ossMultipartThreshold = 0;
    private int $ossPartSize = 0;
    private int $ossConcurrency = 1;
    /** @var array<string,array<string,mixed>> */
    private array $infoCache = [];

    public static function info(): array
    {
        return self::makeInfo('115 Open', [
            'default_root' => '0',
        ], [
            ['name' => 'root_folder_id', 'type' => 'string', 'default' => '0', 'options' => '', 'required' => false, 'help' => 'Root folder ID, 0 is the drive root'],
            ['name' => 'order_by', 'type' => 'select', 'default' => '', 'options' => 'file_name,file_size,user_utime,file_type', 'required' => false, 'help' => ''],
            ['name' => 'order_direction', 'type' => 'select', 'default' => 'asc', 'options' => 'asc,desc', 'required' => false, 'help' => ''],
            ['name' => 'limit_rate', 'type' => 'float', 'default' => '1', 'options' => '', 'required' => false, 'help' => 'limit all api request rate ([limit]r/1s)'],
            ['name' => 'page_size', 'type' => 'number', 'default' => '200', 'options' => '', 'required' => false, 'help' => 'list api per page size of 115open driver'],
            ['name' => 'access_token', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'refresh_token', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => ''],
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
            throw new \RuntimeException('The curl PHP extension is required for the 115 Open driver');
        }
        foreach (['api_base' => 'apiBase', 'auth_base' => 'authBase'] as $key => $prop) {
            $v = trim((string) ($this->addition[$key] ?? ''));
            if ($v !== '') {
                $this->{$prop} = rtrim($v, '/');
            }
        }
        $root = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        $this->rootId = $root !== '' ? $root : '0';
        $this->orderBy = trim((string) ($this->addition['order_by'] ?? ''));
        $dir = strtolower(trim((string) ($this->addition['order_direction'] ?? 'asc')));
        $this->orderDirection = $dir === 'desc' ? 'desc' : 'asc';
        $this->limitRate = (float) ($this->addition['limit_rate'] ?? 1);
        $ps = (int) ($this->addition['page_size'] ?? 200);
        if ($ps <= 0) {
            $ps = 200;
        } elseif ($ps > 1150) {
            $ps = 1150;
        }
        $this->pageSize = $ps;
        $this->accessToken = trim((string) ($this->addition['access_token'] ?? ''));
        $this->refreshToken = trim((string) ($this->addition['refresh_token'] ?? ''));
        $th = (int) ($this->addition['oss_multipart_threshold'] ?? 0);
        $this->ossMultipartThreshold = $th >= 0 ? $th : 0;
        $this->ossPartSize = max(0, (int) ($this->addition['oss_part_size'] ?? 0));
        $this->ossConcurrency = max(1, min(16, (int) ($this->addition['oss_concurrency'] ?? 1)));
        if ($this->accessToken === '' && $this->refreshToken === '') {
            throw new \RuntimeException('access token or refresh token is required');
        }
        if ($this->accessToken === '') {
            $this->refreshToken();
        }
        // Validate token and trigger a refresh on 401/99.
        $this->authRequest('GET', '/open/user/info');
    }

    /**
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function http(string $method, string $url, array $headers = [], ?string $body = null, ?string $uploadFile = null): array
    {
        $ch = curl_init($url);
        $rh = [];
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $rh[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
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
        $out = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($uploadFile !== null && isset($fh)) {
            fclose($fh);
        }
        curl_close($ch);
        if ($out === false) {
            throw new \RuntimeException('115 request failed: ' . $err);
        }
        return ['status' => $status, 'headers' => $rh, 'body' => (string) $out, 'json' => json_decode((string) $out, true)];
    }

    private function throttle(): void
    {
        if ($this->limitRate <= 0) {
            return;
        }
        $interval = 1.0 / $this->limitRate;
        $now = microtime(true);
        $wait = $this->lastRequestAt + $interval - $now;
        if ($wait > 0) {
            usleep((int) ($wait * 1000000));
        }
        $this->lastRequestAt = microtime(true);
    }

    private function refreshToken(): void
    {
        $resp = $this->http('POST', $this->authBase . '/open/refreshToken', [
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
        ], http_build_query(['refresh_token' => $this->refreshToken], '', '&', PHP_QUERY_RFC3986));
        $json = is_array($resp['json']) ? $resp['json'] : [];
        $code = (int) ($json['code'] ?? -1);
        if ($code !== 0 || !empty($json['error'])) {
            throw new \RuntimeException('refresh token failed: ' . (string) ($json['message'] ?? ($json['error'] ?? 'unknown error')));
        }
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $access = trim((string) ($data['access_token'] ?? ''));
        $refresh = trim((string) ($data['refresh_token'] ?? ''));
        if ($access === '' || $refresh === '') {
            throw new \RuntimeException('invalid refresh token response');
        }
        $this->accessToken = $access;
        $this->refreshToken = $refresh;
        $this->persistAddition(['access_token' => $access, 'refresh_token' => $refresh]);
    }

    /**
     * @param array<string,string|int> $form
     * @param array<string,string|int> $query
     * @return array<string,mixed> full response (state/code/message/data)
     */
    private function authRequest(string $method, string $path, array $form = [], array $query = [], bool $retried = false): array
    {
        $this->throttle();
        $url = $this->apiBase . $path;
        $query = array_filter($query, static fn ($v): bool => $v !== '' && $v !== null);
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = ['Authorization: Bearer ' . $this->accessToken, 'Accept: application/json'];
        $body = null;
        if ($form !== []) {
            $form = array_filter($form, static fn ($v): bool => $v !== '' && $v !== null);
            $body = http_build_query($form, '', '&', PHP_QUERY_RFC3986);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $res = $this->http($method, $url, $headers, $body);
        $json = is_array($res['json']) ? $res['json'] : [];
        $state = !empty($json['state']);
        $code = (int) ($json['code'] ?? -1);
        if (!$state) {
            $codeStr = (string) $code;
            if (!$retried && ($code === 99 || str_starts_with($codeStr, '401'))) {
                $this->refreshToken();
                return $this->authRequest($method, $path, $form, $query, true);
            }
            throw new \RuntimeException((string) ($json['message'] ?? ('115 api error, code: ' . $code)) . ' (' . $code . ')');
        }
        return $json;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function getFiles(string $cid): array
    {
        $out = [];
        $offset = 0;
        for ($guard = 0; $guard < 10000; $guard++) {
            $resp = $this->authRequest('GET', '/open/ufile/files', [], [
                'cid' => $cid,
                'limit' => $this->pageSize,
                'offset' => $offset,
                'asc' => $this->orderDirection === 'desc' ? '0' : '1',
                'o' => $this->orderBy,
                'show_dir' => '1',
            ]);
            $rows = is_array($resp['data'] ?? null) ? $resp['data'] : [];
            foreach ($rows as $f) {
                if (is_array($f)) {
                    $out[] = $f;
                }
            }
            $count = (int) ($resp['count'] ?? 0);
            $offset += $this->pageSize;
            if (count($out) >= $count || count($rows) === 0) {
                break;
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath = ''): Obj
    {
        $obj = new Obj();
        $obj->id = (string) ($f['fid'] ?? '');
        $obj->name = (string) ($f['fn'] ?? '');
        $obj->size = (int) ($f['fs'] ?? 0);
        $obj->isDir = (string) ($f['fc'] ?? '1') === '0';
        $obj->modified = (int) ($f['upt'] ?? 0);
        $obj->created = (int) ($f['uppt'] ?? ($f['upt'] ?? 0));
        $obj->thumb = (string) ($f['thumb'] ?? '');
        $sha1 = strtolower((string) ($f['sha1'] ?? ''));
        if (preg_match('/^[0-9a-f]{40}$/', $sha1)) {
            $obj->hashInfo['sha1'] = $sha1;
        }
        $obj->path = $internalPath;
        $obj->provider = '115 Open';
        return $obj;
    }

    /** @return array<string,mixed> */
    private function resolveInfo(string $internalPath): array
    {
        $internalPath = Path::fixAndClean('/' . ltrim($internalPath, '/'));
        if ($internalPath === '/') {
            return ['fid' => $this->rootId, 'fn' => '', 'fc' => '0', 'fs' => 0, 'pid' => ''];
        }
        if (isset($this->infoCache[$internalPath])) {
            return $this->infoCache[$internalPath];
        }
        $parent = $this->rootId;
        $curPath = '';
        $info = null;
        foreach (explode('/', trim($internalPath, '/')) as $seg) {
            $curPath .= '/' . $seg;
            if (isset($this->infoCache[$curPath])) {
                $info = $this->infoCache[$curPath];
                $parent = (string) $info['fid'];
                continue;
            }
            $found = null;
            foreach ($this->getFiles($parent) as $f) {
                if ((string) ($f['fn'] ?? '') === $seg) {
                    $found = $f;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $this->infoCache[$curPath] = $found;
            $info = $found;
            $parent = (string) $found['fid'];
        }
        return $info ?? ['fid' => $this->rootId, 'fn' => '', 'fc' => '0', 'fs' => 0, 'pid' => ''];
    }

    private function resolveId(string $internalPath): string
    {
        return (string) ($this->resolveInfo($internalPath)['fid'] ?? '');
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        if ($dir === '/') {
            $parent = $this->rootId;
        } else {
            $info = $this->resolveInfo($dir);
            if ((string) ($info['fc'] ?? '1') !== '0') {
                throw new \RuntimeException('not a directory');
            }
            $parent = (string) $info['fid'];
        }
        $out = [];
        foreach ($this->getFiles($parent) as $f) {
            $name = (string) ($f['fn'] ?? '');
            if ($name === '') {
                continue;
            }
            $childPath = Path::join($dir, $name);
            $this->infoCache[$childPath] = $f;
            $out[] = $this->fileToObj($f, $childPath);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootId;
            $obj->provider = '115 Open';
            return $obj;
        }
        return $this->fileToObj($this->resolveInfo($path), $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $info = $this->resolveInfo($path);
        $fid = (string) ($info['fid'] ?? '');
        $pc = (string) ($info['pc'] ?? '');
        if ($fid === '' || $pc === '') {
            throw new \RuntimeException('missing pick_code');
        }
        $ua = trim((string) ($args['user_agent'] ?? ''));
        if ($ua === '') {
            $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36';
        }
        $resp = $this->authRequest('POST', '/open/ufile/downurl', ['pick_code' => $pc]);
        $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        $entry = is_array($data[$fid] ?? null) ? $data[$fid] : (is_array(reset($data)) ? reset($data) : []);
        $url = (string) ($entry['url']['url'] ?? ($entry['url'] ?? ''));
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        return ['kind' => 'remote', 'url' => $url, 'headers' => ['User-Agent' => $ua], 'contentLength' => (int) ($info['fs'] ?? $file->size)];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $pid = $this->resolveId($parentDir);
        $this->authRequest('POST', '/open/folder/add', ['pid' => $pid, 'file_name' => $name]);
        $this->infoCache = [];
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $src = $this->resolveInfo($srcPath);
        $to = $this->resolveId($dstDir);
        $this->authRequest('POST', '/open/ufile/move', ['file_ids' => (string) $src['fid'], 'to_cid' => $to]);
        $this->infoCache = [];
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $id = $this->resolveId($path);
        $this->authRequest('POST', '/open/ufile/update', ['file_id' => $id, 'file_name' => $newName]);
        $this->infoCache = [];
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcId = $this->resolveId($srcPath);
        $dstId = $this->resolveId($dstDir);
        $this->authRequest('POST', '/open/ufile/copy', ['pid' => $dstId, 'file_id' => $srcId, 'no_dupli' => '1']);
        $this->infoCache = [];
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $info = $this->resolveInfo($path);
        $this->authRequest('POST', '/open/ufile/delete', [
            'file_ids' => (string) $info['fid'],
            'parent_id' => (string) ($info['pid'] ?? ''),
        ]);
        $this->infoCache = [];
    }

    /** @return array{callback:string,callback_var:string} */
    private static function callbackOf(array $data): array
    {
        $cb = $data['callback'] ?? [];
        if (is_array($cb) && array_is_list($cb)) {
            $cb = $cb[0] ?? [];
        }
        if (!is_array($cb)) {
            $cb = [];
        }
        return ['callback' => (string) ($cb['callback'] ?? ''), 'callback_var' => (string) ($cb['callback_var'] ?? '')];
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstId = $this->resolveId($dstDir);
        $size = (int) filesize($sourceFile);
        $sha1 = strtoupper((string) sha1_file($sourceFile));
        $hashSize = min($size, 128 * 1024);
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        $preData = $hashSize > 0 ? (string) fread($fh, $hashSize) : '';
        fclose($fh);
        $preSha1 = strtoupper((string) sha1($preData));
        $useMultipart = $this->ossMultipartThreshold >= 0 && $size > $this->ossMultipartThreshold;
        $checkpoint = null;
        $data = null;
        $resumed = false;
        if ($useMultipart) {
            // Reuse a previous upload/init for the same file+target so the
            // multipart uploader can resume the same OSS object across requests.
            $checkpoint = new \OpenList\Support\UploadCheckpoint(
                '115open|' . (int) ($this->storage['id'] ?? 0) . '|' . $dstId . '|' . $name . '|' . $size . '|' . $sha1 . '|' . $preSha1
            );
            $saved = $checkpoint->load();
            if (is_array($saved) && (string) ($saved['bucket'] ?? '') !== '' && (string) ($saved['object'] ?? '') !== '') {
                $data = [
                    'bucket' => (string) $saved['bucket'],
                    'object' => (string) $saved['object'],
                    'callback' => [
                        'callback' => (string) ($saved['callback'] ?? ''),
                        'callback_var' => (string) ($saved['callback_var'] ?? ''),
                    ],
                ];
                $resumed = true;
            }
        }
        if ($data === null) {
            $initArgs = [
                'file_name' => $name, 'file_size' => $size, 'target' => 'U_1_' . $dstId,
                'fileid' => $sha1, 'preid' => $preSha1, 'pick_code' => '', 'topupload' => '',
                'sign_key' => '', 'sign_val' => '',
            ];
            $init = $this->authRequest('POST', '/open/upload/init', $initArgs);
            $data = is_array($init['data'] ?? null) ? $init['data'] : [];
            $status = (int) ($data['status'] ?? 0);
            if ($status === 2) {
                $this->infoCache = [];
                return;
            }
            if (in_array($status, [6, 7, 8], true)) {
                $range = explode('-', (string) ($data['sign_check'] ?? ''));
                if (count($range) === 2 && is_numeric($range[0]) && is_numeric($range[1])) {
                    $start = (int) $range[0];
                    $len = (int) $range[1] - $start + 1;
                    $sfh = @fopen($sourceFile, 'rb');
                    if ($sfh === false) {
                        throw new \RuntimeException('failed to open upload file');
                    }
                    fseek($sfh, $start);
                    $signData = $len > 0 ? (string) fread($sfh, $len) : '';
                    fclose($sfh);
                    $initArgs['sign_key'] = (string) ($data['sign_key'] ?? '');
                    $initArgs['sign_val'] = strtoupper((string) sha1($signData));
                    $init = $this->authRequest('POST', '/open/upload/init', $initArgs);
                    $data = is_array($init['data'] ?? null) ? $init['data'] : [];
                    if ((int) ($data['status'] ?? 0) === 2) {
                        $this->infoCache = [];
                        return;
                    }
                }
            }
        }
        $tokenResp = $this->authRequest('GET', '/open/upload/get_token');
        $tok = is_array($tokenResp['data'] ?? null) ? $tokenResp['data'] : [];
        $endpoint = rtrim((string) ($tok['endpoint'] ?? ''), '/');
        $ak = (string) ($tok['AccessKeyId'] ?? '');
        $sk = (string) ($tok['AccessKeySecret'] ?? '');
        $sec = (string) ($tok['SecurityToken'] ?? '');
        $bucket = (string) ($data['bucket'] ?? '');
        $object = ltrim((string) ($data['object'] ?? ''), '/');
        if ($endpoint === '' || $ak === '' || $sk === '' || $object === '') {
            throw new \RuntimeException('invalid OSS upload token/init response');
        }
        $cbUpload = self::callbackOf($data);
        if ($useMultipart) {
            if (!$resumed && $checkpoint !== null) {
                $checkpoint->save([
                    'bucket' => $bucket,
                    'object' => $object,
                    'callback' => $cbUpload['callback'],
                    'callback_var' => $cbUpload['callback_var'],
                ]);
            }
            $uploader = new \OpenList\Support\OssMultipartUploader([
                'endpoint' => $endpoint,
                'bucket' => $bucket,
                'object' => $object,
                'access_key_id' => $ak,
                'access_key_secret' => $sk,
                'security_token' => $sec,
                'callback' => $cbUpload['callback'],
                'callback_var' => $cbUpload['callback_var'],
                'sequential' => true,
                'enable_sha1' => false,
                'concurrency' => $this->ossConcurrency,
                'part_size' => $this->ossPartSize,
                'resume_key' => '115open|' . (int) ($this->storage['id'] ?? 0) . '|' . $bucket . '|' . $object . '|' . $size,
                'token_refresher' => function () use ($endpoint): array {
                    $tr = $this->authRequest('GET', '/open/upload/get_token');
                    $nt = is_array($tr['data'] ?? null) ? $tr['data'] : [];
                    return [
                        'access_key_id' => (string) ($nt['AccessKeyId'] ?? ''),
                        'access_key_secret' => (string) ($nt['AccessKeySecret'] ?? ''),
                        'security_token' => (string) ($nt['SecurityToken'] ?? ''),
                        'endpoint' => (string) ($nt['endpoint'] ?? $endpoint),
                    ];
                },
            ]);
            $uploader->upload($sourceFile);
            if ($checkpoint !== null) {
                $checkpoint->delete();
            }
            $this->infoCache = [];
            return;
        }
        $date = gmdate('D, d M Y H:i:s \G\M\T');
        $md5b64 = base64_encode((string) md5_file($sourceFile, true));
        $ctype = 'application/octet-stream';
        $cb = self::callbackOf($data);
        // Aliyun V1 CanonicalizedOSSHeaders includes callback headers too.
        $ossHeaders = '';
        if ($cb['callback'] !== '') {
            $ossHeaders .= 'x-oss-callback:' . base64_encode($cb['callback']) . "\n";
            if ($cb['callback_var'] !== '') {
                $ossHeaders .= 'x-oss-callback-var:' . base64_encode($cb['callback_var']) . "\n";
            }
        }
        $ossHeaders .= 'x-oss-security-token:' . $sec . "\n";
        $resource = '/' . $bucket . '/' . $object;
        $sts = "PUT\n" . $md5b64 . "\n" . $ctype . "\n" . $date . "\n" . $ossHeaders . $resource;
        $sig = base64_encode(hash_hmac('sha1', $sts, $sk, true));
        $headers = [
            'Authorization: OSS ' . $ak . ':' . $sig,
            'Date: ' . $date,
            'Content-MD5: ' . $md5b64,
            'Content-Type: ' . $ctype,
            'Content-Length: ' . $size,
            'x-oss-security-token: ' . $sec,
            'Expect:',
        ];
        if ($cb['callback'] !== '') {
            $headers[] = 'x-oss-callback: ' . base64_encode($cb['callback']);
            if ($cb['callback_var'] !== '') {
                $headers[] = 'x-oss-callback-var: ' . base64_encode($cb['callback_var']);
            }
        }
        $putUrl = \OpenList\Support\OssMultipartUploader::objectUrl($endpoint, $bucket, $object);
        $res = $this->http('PUT', $putUrl, $headers, null, $sourceFile);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('115 OSS upload failed, status: ' . $res['status'] . ' body: ' . substr($res['body'], 0, 200));
        }
        $this->infoCache = [];
    }

    public function details(): ?array
    {
        try {
            $resp = $this->authRequest('GET', '/open/user/info');
        } catch (\Throwable) {
            return null;
        }
        $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        $total = (int) ($data['rt_space_info']['all_total']['size'] ?? 0);
        $used = (int) ($data['rt_space_info']['all_use']['size'] ?? 0);
        if ($total <= 0) {
            return null;
        }
        return ['total_space' => $total, 'used_space' => $used, 'free_space' => max(0, $total - $used)];
    }

    // ------------------------------------------------------------------
    // Seed rapid upload (port of drivers/115_open/seed_rapid.go)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function rapidHashAlgos(): array
    {
        return ['sha1'];
    }

    public function rapidHashNeedsPieces(): bool
    {
        return false;
    }

    /**
     * @param array<string,mixed> $req
     */
    public function rapidUploadByHashes(string $dstDir, array $req, bool $overwrite = false): ?Obj
    {
        $whole = is_array($req['whole'] ?? null) ? $req['whole'] : [];
        $sha1Hash = strtoupper(trim((string) ($whole['sha1'] ?? '')));
        if (strlen($sha1Hash) !== 40) {
            throw new \RuntimeException('unavailable hash: sha1 is required');
        }
        $sourceFile = $req['source_file'] ?? null;
        if (!is_string($sourceFile) || $sourceFile === '' || !is_file($sourceFile)) {
            throw new \RuntimeException('unavailable hash: source file is required for 115 pre-hash');
        }
        $name = (string) ($req['name'] ?? '');
        $size = (int) ($req['size'] ?? 0);
        if ($size < 0) {
            $size = 0;
        }
        $hashSize = min($size > 0 ? $size : (int) filesize($sourceFile), 128 * 1024);
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open source file');
        }
        $preData = $hashSize > 0 ? (string) fread($fh, $hashSize) : '';
        fclose($fh);
        $preSha1 = strtoupper(sha1($preData));
        $dstId = $this->resolveId($dstDir);
        $init = $this->authRequest('POST', '/open/upload/init', [
            'file_name' => $name,
            'file_size' => $size,
            'target' => 'U_1_' . $dstId,
            'fileid' => $sha1Hash,
            'preid' => $preSha1,
            'pick_code' => '',
            'topupload' => '',
            'sign_key' => '',
            'sign_val' => '',
        ]);
        $data = is_array($init['data'] ?? null) ? $init['data'] : [];
        $status = (int) ($data['status'] ?? 0);
        if ($status !== 2) {
            throw new \RuntimeException('rapid upload failed: file hash mismatch');
        }
        $this->infoCache = [];
        $obj = Obj::file($name, $size, time(), time());
        $obj->id = (string) ($data['file_id'] ?? ($data['pick_code'] ?? ''));
        $path = Path::join($dstDir, $name);
        $obj->path = $path;
        $obj->provider = '115 Open';
        $obj->hashInfo['sha1'] = strtolower($sha1Hash);
        return $obj;
    }

    // ------------------------------------------------------------------
    // Offline download (115 Open)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function offlineTools(): array
    {
        return ['115 Open'];
    }

    /**
     * @param array<string,mixed> $options
     * @return array{task_id:string,status:string,raw:mixed}
     */
    public function offlineDownload(string $dstDir, string $uri, array $options = []): array
    {
        $uris = [];
        if (isset($options['uris']) && is_array($options['uris'])) {
            foreach ($options['uris'] as $u) {
                $u = trim((string) $u);
                if ($u !== '') {
                    $uris[] = $u;
                }
            }
        }
        if ($uris === []) {
            $uri = trim($uri);
            if ($uri === '') {
                throw new \RuntimeException('uris is empty');
            }
            $uris[] = $uri;
        }
        $dstId = $this->resolveId($dstDir);
        $resp = $this->authRequest('POST', '/open/offline/add_task_urls', [
            'urls' => implode("\n", $uris),
            'wp_path_id' => $dstId,
        ]);
        $rows = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        $hash = '';
        $failedMsg = '';
        foreach ($rows as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (!empty($item['state']) && trim((string) ($item['info_hash'] ?? '')) !== '') {
                $hash = trim((string) $item['info_hash']);
                break;
            }
            if ($failedMsg === '') {
                $failedMsg = trim((string) ($item['message'] ?? ''));
            }
        }
        if ($hash === '') {
            throw new \RuntimeException('failed to add offline download task' . ($failedMsg !== '' ? ': ' . $failedMsg : ''));
        }
        return ['task_id' => $hash, 'status' => 'queued', 'raw' => $rows];
    }

    /**
     * @return array{percent:float,status:int|string,done:bool,failed:bool,message:string,raw:mixed}
     */
    public function offlineDownloadStatus(string $taskId): array
    {
        $resp = $this->authRequest('GET', '/open/offline/get_task_list', [], ['page' => 1]);
        $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        $tasks = is_array($data['tasks'] ?? null) ? $data['tasks'] : [];
        foreach ($tasks as $t) {
            if (!is_array($t)) {
                continue;
            }
            if ((string) ($t['info_hash'] ?? '') !== $taskId) {
                continue;
            }
            $status = (int) ($t['status'] ?? 0);
            $percent = (float) ($t['percentDone'] ?? 0);
            $done = $status === 2;
            $failed = $status === -1;
            $message = match ($status) {
                0 => 'Ready to start offline download',
                1 => 'Offline task downloading',
                2 => 'Offline download completed',
                -1 => 'Offline download failed',
                default => 'Unknown status: ' . $status,
            };
            return [
                'percent' => $percent,
                'status' => $status,
                'done' => $done,
                'failed' => $failed,
                'message' => $message,
                'raw' => $t,
            ];
        }
        return [
            'percent' => 0.0,
            'status' => 'deleted',
            'done' => false,
            'failed' => true,
            'message' => 'the task has been deleted',
            'raw' => null,
        ];
    }

    public function offlineDownloadRemove(string $taskId): void
    {
        $this->authRequest('POST', '/open/offline/del_task', [
            'info_hash' => $taskId,
            'del_source_file' => '0',
        ]);
    }
}
