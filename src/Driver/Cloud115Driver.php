<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Port of drivers/115 ("115 Cloud"): 115 personal cloud via the cookie/web API
 * (SheltonZhu/115driver compatible).
 *
 * Features: cookie or QR uid login + check/sso, app version fetch, paginated
 * listing with multi-endpoint fallback, path->id resolution, encrypted download
 * URL API with m115 obfuscation, mkdir/move/rename/copy/delete, upload init via
 * ec115 ECDH + SHA1 rapid upload / sign_check (status 7) + OSS STS upload with
 * callback, quota details.
 *
 * Notes / simplifications:
 *  - Files larger than oss_multipart_threshold (default 10MB, matching Go) use
 *    the sequential OSS multipart uploader with callbacks; smaller files use a
 *    single OSS PutObject (up to 5GB). Hidden additions oss_endpoint /
 *    oss_multipart_threshold / oss_part_size / oss_concurrency exist for
 *    proxies and tests.
 *  - Rotated cookie/QR tokens are persisted through persistAddition(); long
 *    running multipart uploads honour sequential mode (concurrency forced to 1).
 */
final class Cloud115Driver extends AbstractDriver
{
    private const API_GET_VERSION = 'https://appversion.115.com/1/web/1.0/api/chrome';
    private const API_LOGIN_CHECK = 'https://passportapi.115.com/app/1.0/web/1.0/check/sso';
    private const API_USER_INFO = 'https://my.115.com/?ct=ajax&ac=nav';
    private const API_DIR_ADD = 'https://webapi.115.com/files/add';
    private const API_FILE_DELETE = 'https://webapi.115.com/rb/delete';
    private const API_FILE_MOVE = 'https://webapi.115.com/files/move';
    private const API_FILE_COPY = 'https://webapi.115.com/files/copy';
    private const API_FILE_RENAME = 'https://webapi.115.com/files/batch_rename';
    private const API_FILE_LIST = 'https://webapi.115.com/files';
    private const API_FILE_LIST_HTTP = 'http://web.api.115.com/files';
    private const API_FILE_INFO = 'https://webapi.115.com/files/get_info';
    private const API_FILE_INDEX_INFO = 'https://webapi.115.com/files/index_info';
    private const API_DOWNLOAD_GET_URL = 'https://proapi.115.com/app/chrome/downurl';
    private const API_UPLOAD_INFO = 'https://proapi.115.com/app/uploadinfo';
    private const API_UPLOAD_INIT = 'https://uplb.115.com/4.0/initupload.php';
    private const API_UPLOAD_OSS_TOKEN = 'https://uplb.115.com/3.0/gettoken.php';
    private const API_QRCODE_LOGIN = 'https://passportapi.115.com/app/1.0/%s/1.0/login/qrcode';
    private const MD5_SALT = 'Qclm8MGWUv59TnrR0XPg';
    private const OSS_ENDPOINT = 'cn-shenzhen.oss.aliyuncs.com';
    private const OSS_UA = 'aliyun-sdk-android/2.9.1';

    private string $cookie = '';
    private string $qrToken = '';
    private string $qrSource = 'linux';
    private int $pageSize = 1000;
    private string $rootId = '0';
    private string $appVer = '35.6.0.3';
    private string $ossEndpoint = '';
    private int $ossMultipartThreshold = 10485760;
    private int $ossPartSize = 0;
    private int $ossConcurrency = 1;

    private int $userId = 0;
    private string $userkey = '';
    /** @var array<string,mixed> */
    private array $uploadMeta = [];
    private bool $uploadInfoLoaded = false;

    private float $lastApiAt = 0.0;
    /** @var array<string,array<string,mixed>> */
    private array $fileByPath = [];
    /** @var array<string,array<int,array<string,mixed>>> */
    private array $listCache = [];

    public static function info(): array
    {
        return self::metaInfo('115 Cloud');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->cookie = trim((string) ($this->addition['cookie'] ?? ''));
        $this->qrToken = trim((string) ($this->addition['qrcode_token'] ?? ''));
        $src = trim((string) ($this->addition['qrcode_source'] ?? 'linux'));
        $this->qrSource = $src !== '' ? $src : 'linux';
        $ps = (int) ($this->addition['page_size'] ?? 1000);
        $this->pageSize = $ps > 0 ? $ps : 56;
        $root = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        $this->rootId = $root !== '' ? $root : '0';
        $ep = trim((string) ($this->addition['oss_endpoint'] ?? ''));
        $this->ossEndpoint = $ep !== '' ? $ep : 'https://' . self::OSS_ENDPOINT;
        $th = (int) ($this->addition['oss_multipart_threshold'] ?? 10485760);
        $this->ossMultipartThreshold = $th >= 0 ? $th : 10485760;
        $this->ossPartSize = max(0, (int) ($this->addition['oss_part_size'] ?? 0));
        $this->ossConcurrency = max(1, min(16, (int) ($this->addition['oss_concurrency'] ?? 1)));

        $this->appVer = $this->fetchAppVersion();
        $this->login();
    }

    // ------------------------------------------------------------------
    // HTTP
    // ------------------------------------------------------------------

    /**
     * @param array<string,string> $headers
     * @return array{status:int,headers:array<string,mixed>,cookies:array<int,string>,body:string,json:mixed}
     */
    private function rawHttp(string $method, string $url, array $headers = [], ?string $body = null, ?string $uploadFile = null): array
    {
        $ch = curl_init($url);
        $respHeaders = [];
        $cookies = [];
        $lines = [];
        $hasUa = false;
        $hasExpect = false;
        foreach ($headers as $k => $v) {
            $lk = strtolower((string) $k);
            if ($lk === 'user-agent') {
                $hasUa = true;
            }
            if ($lk === 'expect') {
                $hasExpect = true;
            }
            $lines[] = $k . ': ' . $v;
        }
        if (!$hasExpect) {
            $lines[] = 'Expect:';
        }
        $opts = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders, &$cookies): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($line, 0, $pos)));
                    $val = trim(substr($line, $pos + 1));
                    if ($name === 'set-cookie') {
                        $cookies[] = $val;
                        $respHeaders[$name] = $val;
                    } else {
                        $respHeaders[$name] = $val;
                    }
                } elseif (preg_match('#^HTTP/\S+\s+(\d{3})#', $line)) {
                    $respHeaders = [];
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
        } elseif (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'], true)) {
            $opts[CURLOPT_POSTFIELDS] = '';
        }
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (isset($fh) && is_resource($fh)) {
            fclose($fh);
        }
        curl_close($ch);
        if ($res === false) {
            throw new \RuntimeException('115 request failed: ' . $err);
        }
        $text = (string) $res;
        $json = null;
        $trim = ltrim($text);
        if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
            $json = json_decode($text, true);
        }
        return ['status' => $status, 'headers' => $respHeaders, 'cookies' => $cookies, 'body' => $text, 'json' => $json];
    }

    private function getUA(): string
    {
        return 'Mozilla/5.0 115Browser/' . $this->appVer;
    }

    /** @return array<string,string> */
    private function baseHeaders(): array
    {
        $headers = ['User-Agent' => $this->getUA()];
        if ($this->cookie !== '') {
            $headers['Cookie'] = $this->cookie;
        }
        return $headers;
    }

    /**
     * @param array<string,mixed> $extra
     * @return array{status:int,headers:array<string,mixed>,cookies:array<int,string>,body:string,json:mixed}
     */
    private function apiRequest(string $method, string $url, ?string $body = null, array $extra = []): array
    {
        $headers = $this->baseHeaders();
        foreach ($extra as $k => $v) {
            $headers[$k] = $v;
        }
        $res = $this->rawHttp($method, $url, $headers, $body);
        if ($res['json'] === null) {
            throw new \RuntimeException('115 response is not valid json: ' . mb_substr($res['body'], 0, 300));
        }
        return $res;
    }

    private static function toInt(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (int) $v;
        }
        if (is_string($v)) {
            $v = trim($v);
            if ($v === '') {
                return 0;
            }
            return (int) $v;
        }
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }
        return 0;
    }

    private static function getErr(int $code, string $body = ''): \RuntimeException
    {
        $map = [
            99 => 'user not login',
            990001 => 'user not login',
            20004 => 'target already exists',
            21003 => 'target already exists',
            50028 => 'target file is too big to download',
            70005 => 'target file does not exist or has deleted',
            231011 => 'target file does not exist or has deleted',
            91002 => 'cyclic copy',
            800006 => 'cyclic move',
            40101009 => 'password incorrect',
            40101010 => 'requires two-step verification',
            40101017 => 'failed to login',
            40100000 => 'wrong parameters',
            40101030 => 'account not binds mobile',
            40101032 => 'credential invalid',
            40101033 => 'repeat login',
            40101035 => 'you have been kicked out by multi-device login management',
            40101037 => 'session exited',
            40101038 => 'repeat login',
            40199002 => 'qrcode expired',
            1001 => 'wrong parameters',
            200900 => 'wrong parameters',
            990002 => 'wrong parameters',
            4100009 => 'shared link invalid',
            4100026 => 'shared link not found',
            50003 => 'pickcode does not exist',
            50001 => 'empty pickcode',
            50015 => 'pickcode is not exist or has deleted',
            402 => 'userid/filesize/target/pickcode/ invalid',
            400 => 'sig invalid',
        ];
        $base = $map[$code] ?? 'unexpected error';
        return new \RuntimeException($body !== '' ? ($base . ': ' . $body) : $base);
    }

    /**
     * Port of BasicResp.Err: succeeds when state is true.
     *
     * @param array<string,mixed> $json
     */
    private static function checkBasic(array $json, string $rawBody = ''): void
    {
        if (!empty($json['state'])) {
            return;
        }
        $code = self::toInt($json['errno'] ?? 0);
        if ($code === 0) {
            $code = self::toInt($json['errNo'] ?? 0);
        }
        throw self::getErr($code, $rawBody);
    }

    private function fetchAppVersion(): string
    {
        try {
            $res = $this->rawHttp('GET', self::API_GET_VERSION, [
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
            ]);
            $json = $res['json'];
            if (is_array($json)) {
                if (!empty($json['error'])) {
                    return '35.6.0.3';
                }
                $ver = (string) ($json['data']['win']['version_code'] ?? '');
                if ($ver !== '') {
                    return $ver;
                }
            }
        } catch (\Throwable) {
        }
        return '35.6.0.3';
    }

    private function login(): void
    {
        if ($this->qrToken !== '') {
            $uid = '';
            $cid = '';
            $seid = '';
            $kid = '';
            $app = $this->qrSource;
            $url = sprintf(self::API_QRCODE_LOGIN, $app);
            $body = http_build_query(['account' => $this->qrToken, 'app' => $app]);
            $res = $this->rawHttp('POST', $url, [
                'User-Agent' => $this->getUA(),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ], $body);
            $json = $res['json'];
            if (!is_array($json)) {
                throw new \RuntimeException('failed to login by qrcode: invalid response');
            }
            if ((int) ($json['state'] ?? 0) !== 1) {
                throw self::getErr((int) ($json['code'] ?? 0), $res['body']);
            }
            $ck = is_array($json['data']['cookie'] ?? null) ? $json['data']['cookie'] : [];
            $uid = (string) ($ck['UID'] ?? '');
            $cid = (string) ($ck['CID'] ?? '');
            $seid = (string) ($ck['SEID'] ?? '');
            $kid = (string) ($ck['KID'] ?? '');
            $this->cookie = 'UID=' . $uid . ';CID=' . $cid . ';SEID=' . $seid . ';KID=' . $kid;
            $this->qrToken = '';
            $this->persistAddition(['cookie' => $this->cookie, 'qrcode_token' => '']);
        } elseif ($this->cookie !== '') {
            $parsed = self::parseCookie($this->cookie);
            $this->cookie = 'UID=' . $parsed['UID'] . ';CID=' . $parsed['CID'] . ';SEID=' . $parsed['SEID'] . ';KID=' . $parsed['KID'];
            if ((string) ($this->addition['cookie'] ?? '') !== $this->cookie) {
                $this->persistAddition(['cookie' => $this->cookie]);
            }
        } else {
            throw new \RuntimeException('missing cookie or qrcode account');
        }

        $url = self::API_LOGIN_CHECK . '?_=' . (string) (int) (microtime(true) * 1000);
        $res = $this->apiRequest('GET', $url);
        $json = is_array($res['json']) ? $res['json'] : [];
        if ((int) ($json['state'] ?? 0) !== 0) {
            throw self::getErr((int) ($json['code'] ?? 0), $res['body']);
        }
        $this->userId = self::toInt($json['data']['user_id'] ?? 0);
    }

    /** @return array{UID:string,CID:string,SEID:string,KID:string} */
    private static function parseCookie(string $cookie): array
    {
        $items = explode(';', $cookie);
        if (count($items) < 3) {
            throw new \RuntimeException('failed to login by cookies: bad cookie: number of cookie paris < 3');
        }
        $map = [];
        foreach ($items as $item) {
            $pairs = explode('=', trim($item));
            if (count($pairs) !== 2) {
                throw new \RuntimeException('failed to login by cookies: bad cookie');
            }
            $map[strtoupper($pairs[0])] = $pairs[1];
        }
        $uid = $map['UID'] ?? '';
        $cid = $map['CID'] ?? '';
        $seid = $map['SEID'] ?? '';
        $kid = $map['KID'] ?? '';
        if ($cid === '' || $uid === '' || $seid === '') {
            throw new \RuntimeException('failed to login by cookies: bad cookie, miss UID, CID or SEID');
        }
        return ['UID' => $uid, 'CID' => $cid, 'SEID' => $seid, 'KID' => $kid];
    }

    // ------------------------------------------------------------------
    // Listing / resolution
    // ------------------------------------------------------------------

    /**
     * @return array<int,array<string,mixed>>
     */
    private function getFiles(string $dirId): array
    {
        if ($dirId === '') {
            $dirId = '0';
        }
        if (isset($this->listCache[$dirId])) {
            return $this->listCache[$dirId];
        }
        $limit = $this->pageSize;
        if ($limit <= 0) {
            $limit = 56;
        }
        if ($limit > 1150) {
            $limit = 1150;
        }
        $urls = [self::API_FILE_LIST, self::API_FILE_LIST_HTTP];
        $files = [];
        $offset = 0;
        for ($i = 0; $i < 100000; $i++) {
            $apiUrl = $urls[$i % count($urls)];
            $query = [
                'aid' => '1',
                'cid' => $dirId,
                'o' => 'user_ptime',
                'asc' => '1',
                'offset' => (string) $offset,
                'show_dir' => '1',
                'limit' => (string) $limit,
                'snap' => '0',
                'natsort' => '0',
                'record_open_time' => '1',
                'format' => 'json',
                'fc_mix' => '0',
            ];
            $res = $this->apiRequest('GET', $apiUrl . '?' . http_build_query($query), null, ['Accept' => 'application/json;charset=UTF-8']);
            $json = is_array($res['json']) ? $res['json'] : [];
            self::checkBasic($json, $res['body']);
            if (self::toInt($json['cid'] ?? '') !== self::toInt($dirId)) {
                // Upstream returns an empty result in this case.
                $this->listCache[$dirId] = [];
                return [];
            }
            $rows = is_array($json['data'] ?? null) ? $json['data'] : [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $files[] = self::mapFileInfo($row);
            }
            $count = self::toInt($json['count'] ?? 0);
            $offset = self::toInt($json['offset'] ?? $offset) + $limit;
            if ($offset >= $count || $rows === []) {
                break;
            }
        }
        $this->listCache[$dirId] = $files;
        return $files;
    }

    /**
     * @param array<string,mixed> $fi
     * @return array<string,mixed>
     */
    private static function mapFileInfo(array $fi): array
    {
        $fid = (string) ($fi['fid'] ?? '');
        $cid = (string) ($fi['cid'] ?? '');
        $isDir = $fid === '';
        $fileId = $isDir ? $cid : $fid;
        if ($isDir) {
            $modified = self::toInt($fi['t'] ?? 0);
        } else {
            $t = (string) ($fi['t'] ?? '');
            $modified = 0;
            if ($t !== '') {
                try {
                    $dt = new \DateTimeImmutable($t, new \DateTimeZone('Asia/Shanghai'));
                    $modified = $dt->getTimestamp();
                } catch (\Throwable) {
                    $modified = self::toInt($t);
                }
            }
        }
        return [
            'id' => $fileId,
            'name' => (string) ($fi['n'] ?? ''),
            'size' => self::toInt($fi['s'] ?? 0),
            'isDir' => $isDir,
            'modified' => $modified,
            'created' => self::toInt($fi['tp'] ?? 0),
            'thumb' => (string) ($fi['u'] ?? ''),
            'sha1' => (string) ($fi['sha'] ?? ''),
            'pc' => (string) ($fi['pc'] ?? ''),
            'raw' => $fi,
        ];
    }

    /** @return array<string,mixed> */
    private function rootMeta(): array
    {
        return [
            'id' => $this->rootId,
            'name' => '',
            'size' => 0,
            'isDir' => true,
            'modified' => 0,
            'created' => 0,
            'thumb' => '',
            'sha1' => '',
            'pc' => '',
            'raw' => [],
        ];
    }

    /** @return array<string,mixed> */
    private function resolveRaw(string $path): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootMeta();
        }
        if (isset($this->fileByPath[$path])) {
            return $this->fileByPath[$path];
        }
        $segments = explode('/', trim($path, '/'));
        $parentId = $this->rootId;
        $cur = '';
        $found = null;
        foreach ($segments as $seg) {
            $cur .= '/' . $seg;
            if (isset($this->fileByPath[$cur])) {
                $found = $this->fileByPath[$cur];
                $parentId = (string) $found['id'];
                continue;
            }
            $matched = null;
            foreach ($this->getFiles($parentId) as $row) {
                if ((string) $row['name'] === $seg) {
                    $matched = $row;
                    break;
                }
            }
            if ($matched === null) {
                throw new \RuntimeException('object not found');
            }
            $this->fileByPath[$cur] = $matched;
            $found = $matched;
            $parentId = (string) $matched['id'];
        }
        return $found ?? $this->rootMeta();
    }

    /** @param array<string,mixed> $meta */
    private function metaToObj(array $meta, string $path): Obj
    {
        if (!empty($meta['isDir'])) {
            $obj = Obj::dir((string) $meta['name'], (int) $meta['modified'], (int) $meta['created']);
        } else {
            $obj = Obj::file((string) $meta['name'], (int) $meta['size'], (int) $meta['modified'], (int) $meta['created']);
        }
        $obj->id = (string) $meta['id'];
        $obj->thumb = (string) $meta['thumb'];
        $obj->path = $path;
        $obj->provider = '115 Cloud';
        if (!empty($meta['sha1'])) {
            $obj->hashInfo['sha1'] = (string) $meta['sha1'];
        }
        return $obj;
    }

    private function clearCache(): void
    {
        $this->fileByPath = [];
        $this->listCache = [];
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        if ($dir === '/') {
            $id = $this->rootId;
        } else {
            $meta = $this->resolveRaw($dir);
            $id = (string) $meta['id'];
        }
        $out = [];
        foreach ($this->getFiles($id) as $row) {
            $name = (string) $row['name'];
            if ($name === '') {
                continue;
            }
            $childPath = Path::join($dir, $name);
            $this->fileByPath[$childPath] = $row;
            $out[] = $this->metaToObj($row, $childPath);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootId;
            $obj->provider = '115 Cloud';
            return $obj;
        }
        $meta = $this->resolveRaw($path);
        return $this->metaToObj($meta, $path);
    }

    /** @param array<string,mixed> $args */
    private static function argUserAgent(array $args): string
    {
        if (isset($args['user_agent']) && is_string($args['user_agent']) && $args['user_agent'] !== '') {
            return $args['user_agent'];
        }
        foreach (['header', 'headers'] as $hk) {
            if (!isset($args[$hk])) {
                continue;
            }
            if (is_string($args[$hk])) {
                if (preg_match('/user-agent\s*:\s*([^\r\n]+)/i', $args[$hk], $m)) {
                    return trim($m[1]);
                }
            } elseif (is_array($args[$hk])) {
                foreach ($args[$hk] as $k => $v) {
                    if (is_string($k) && strtolower($k) === 'user-agent') {
                        return is_array($v) ? (string) ($v[0] ?? '') : (string) $v;
                    }
                }
            }
        }
        return '';
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $meta = $this->resolveRaw($path);
        $pickCode = (string) ($meta['pc'] ?? '');
        if ($pickCode === '') {
            throw new \RuntimeException('empty pickcode');
        }
        $ua = self::argUserAgent($args);
        return $this->downloadWithUA($pickCode, $ua, (int) $file->size);
    }

    /** @return array{kind:string,url:string,headers:array<string,string>,contentLength:int} */
    private function downloadWithUA(string $pickCode, string $ua, int $fallbackSize): array
    {
        $keyHex = Cookie115Crypto::generateKey();
        $params = (string) json_encode(['pickcode' => $pickCode], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $data = Cookie115Crypto::m115Encode($params, $keyHex);
        $body = http_build_query(['data' => $data]);
        $headers = [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ];
        if ($ua !== '') {
            $headers['User-Agent'] = $ua;
        }
        if ($this->cookie !== '') {
            $headers['Cookie'] = $this->cookie;
        }
        $url = self::API_DOWNLOAD_GET_URL . '?t=' . time();
        $res = $this->rawHttp('POST', $url, $headers, $body);
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('invalid download response: ' . mb_substr($res['body'], 0, 300));
        }
        self::checkBasic($json, $res['body']);
        $encoded = (string) ($json['data'] ?? '');
        if ($encoded === '') {
            throw new \RuntimeException('empty download data');
        }
        $decoded = Cookie115Crypto::m115Decode($encoded, $keyHex);
        $downloadData = json_decode($decoded, true);
        if (!is_array($downloadData)) {
            throw new \RuntimeException('invalid decoded download data');
        }
        $info = null;
        foreach ($downloadData as $entry) {
            if (is_array($entry)) {
                $info = $entry;
                break;
            }
        }
        if ($info === null) {
            throw new \RuntimeException('unexpected error');
        }
        $size = self::toInt($info['file_size'] ?? $fallbackSize);
        if ($size < 0) {
            throw new \RuntimeException('can not get download URL');
        }
        $url = (string) ($info['url']['url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('can not get download URL');
        }
        $linkHeaders = [];
        if ($ua !== '') {
            $linkHeaders['User-Agent'] = $ua;
        }
        if ($this->cookie !== '') {
            $linkHeaders['Cookie'] = $this->cookie;
        }
        if ($res['cookies'] !== []) {
            $extra = implode('; ', $res['cookies']);
            if (isset($linkHeaders['Cookie'])) {
                $linkHeaders['Cookie'] .= '; ' . $extra;
            } else {
                $linkHeaders['Cookie'] = $extra;
            }
        }
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => $linkHeaders,
            'contentLength' => $size,
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    /** @param array<string,string> $form */
    private function postForm(string $url, array $form): array
    {
        $body = http_build_query($form);
        $res = $this->apiRequest('POST', $url, $body, [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]);
        $json = is_array($res['json']) ? $res['json'] : [];
        self::checkBasic($json, $res['body']);
        return $json;
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = (string) $this->resolveRaw($parentDir)['id'];
        $this->postForm(self::API_DIR_ADD, ['pid' => $parentId, 'cname' => $name]);
        $this->clearCache();
    }

    private function renameById(string $fileId, string $newName): void
    {
        $this->postForm(self::API_FILE_RENAME, [
            'fid' => $fileId,
            'file_name' => $newName,
            'files_new_name[' . $fileId . ']' => $newName,
        ]);
    }

    public function rename(string $path, string $newName): void
    {
        $meta = $this->resolveRaw($path);
        $this->renameById((string) $meta['id'], $newName);
        $this->clearCache();
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $meta = $this->resolveRaw($srcPath);
        $srcId = (string) $meta['id'];
        $dstId = (string) $this->resolveRaw($dstDir)['id'];
        $this->postForm(self::API_FILE_MOVE, ['pid' => $dstId, 'fid[0]' => $srcId]);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->renameById($srcId, $newName);
        }
        $this->clearCache();
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstId = (string) $this->resolveRaw($dstDir)['id'];
        $meta = $this->resolveRaw($srcPath);
        $srcId = (string) $meta['id'];
        $this->postForm(self::API_FILE_COPY, ['pid' => $dstId, 'fid[0]' => $srcId]);
        $this->clearCache();
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $destPath = Path::join($dstDir, $base);
            try {
                $destMeta = $this->resolveRaw($destPath);
                $this->renameById((string) $destMeta['id'], $newName);
            } catch (\Throwable) {
            }
            $this->clearCache();
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $meta = $this->resolveRaw($path);
        $this->postForm(self::API_FILE_DELETE, ['fid[0]' => (string) $meta['id']]);
        $this->clearCache();
    }

    private function ensureUploadInfo(): void
    {
        if ($this->uploadInfoLoaded) {
            return;
        }
        $res = $this->rawHttp('POST', self::API_UPLOAD_INFO, $this->baseHeaders());
        $json = is_array($res['json']) ? $res['json'] : null;
        if ($json === null) {
            throw new \RuntimeException('invalid upload info response');
        }
        self::checkBasic($json, $res['body']);
        $this->userId = self::toInt($json['user_id'] ?? $this->userId);
        $this->userkey = (string) ($json['userkey'] ?? '');
        $metaKeys = ['size_limit', 'size_limit_yun', 'upload_allowed', 'upload_allowed_msg', 'app_id', 'app_version', 'max_dir_level', 'max_file_num', 'isp_type'];
        $this->uploadMeta = [];
        foreach ($metaKeys as $k) {
            if (array_key_exists($k, $json)) {
                $this->uploadMeta[$k] = $json[$k];
            }
        }
        $this->uploadInfoLoaded = true;
    }

    private function generateSignature(string $fileId, string $target): string
    {
        $uid = (string) $this->userId;
        $sh1 = sha1($uid . $fileId . $target . '0');
        $sigStr = $this->userkey . $sh1 . '000000';
        return strtoupper(sha1($sigStr));
    }

    private function generateToken(string $fileId, string $preId, string $timeStamp, string $fileSize, string $signKey, string $signVal): string
    {
        $uid = (string) $this->userId;
        $uidMd5 = md5($uid);
        return md5(self::MD5_SALT . $fileId . $fileSize . $signKey . $signVal . $uid . $timeStamp . $uidMd5 . $this->appVer);
    }

    /** @return array<string,mixed> */
    private function rapidUpload(int $fileSize, string $fileName, string $dirId, string $preId, string $fileId, string $sourceFile): array
    {
        $cipher = Cookie115Crypto::newEcCipher();
        $this->ensureUploadInfo();
        $target = 'U_1_' . $dirId;
        $fileSizeStr = (string) $fileSize;
        $uid = (string) $this->userId;
        $form = [
            'appid' => '0',
            'appversion' => $this->appVer,
            'userid' => $uid,
            'filename' => $fileName,
            'filesize' => $fileSizeStr,
            'fileid' => $fileId,
            'target' => $target,
            'sig' => $this->generateSignature($fileId, $target),
        ];
        $signKey = '';
        $signVal = '';
        $decryptRetry = 0;
        $result = [];
        for ($guard = 0; $guard < 12; $guard++) {
            $t = (string) (int) (microtime(true) * 1000);
            $encodedToken = Cookie115Crypto::ecEncodeToken($cipher, (int) $t);
            $form['t'] = $t;
            $form['token'] = $this->generateToken($fileId, $preId, $t, $fileSizeStr, $signKey, $signVal);
            if ($signKey !== '' && $signVal !== '') {
                $form['sign_key'] = $signKey;
                $form['sign_val'] = $signVal;
            }
            ksort($form, SORT_STRING);
            $plain = http_build_query($form, '', '&', PHP_QUERY_RFC1738);
            $encrypted = Cookie115Crypto::ecEncrypt($cipher, $plain);
            $url = self::API_UPLOAD_INIT . '?k_ec=' . rawurlencode($encodedToken);
            $headers = $this->baseHeaders();
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            $res = $this->rawHttp('POST', $url, $headers, $encrypted);
            try {
                $decrypted = Cookie115Crypto::ecDecrypt($cipher, $res['body']);
            } catch (\Throwable $e) {
                $decryptRetry++;
                if ($decryptRetry < 3) {
                    continue;
                }
                throw $e;
            }
            $decoded = json_decode($decrypted, true);
            if (!is_array($decoded)) {
                throw new \RuntimeException('invalid decrypted upload init response');
            }
            $result = $decoded;
            $errCode = self::toInt($decoded['statuscode'] ?? 0);
            if ($errCode !== 0 && $errCode !== 701) {
                throw self::getErr($errCode, (string) ($decoded['statusmsg'] ?? ''));
            }
            $status = self::toInt($decoded['status'] ?? 0);
            if ($status === 7) {
                $signKey = (string) ($decoded['sign_key'] ?? '');
                $signVal = $this->uploadDigestRange($sourceFile, (string) ($decoded['sign_check'] ?? ''));
                continue;
            }
            break;
        }
        $result['__sha1'] = $fileId;
        return $result;
    }

    private function uploadDigestRange(string $sourceFile, string $rangeSpec): string
    {
        if (!preg_match('/^(\d+)-(\d+)$/', trim($rangeSpec), $m)) {
            throw new \RuntimeException('invalid sign_check range: ' . $rangeSpec);
        }
        $start = (int) $m[1];
        $end = (int) $m[2];
        if ($end < $start) {
            throw new \RuntimeException('invalid sign_check range: ' . $rangeSpec);
        }
        $len = $end - $start + 1;
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            fseek($fh, $start);
            $data = '';
            $remain = $len;
            while ($remain > 0 && !feof($fh)) {
                $chunk = fread($fh, min(1048576, $remain));
                if ($chunk === false) {
                    break;
                }
                $data .= $chunk;
                $remain -= strlen($chunk);
            }
            return strtoupper(sha1($data));
        } finally {
            fclose($fh);
        }
    }

    /** @return array<string,mixed> */
    private function getOssToken(): array
    {
        $res = $this->apiRequest('GET', self::API_UPLOAD_OSS_TOKEN);
        $json = is_array($res['json']) ? $res['json'] : [];
        $statusCode = (string) ($json['StatusCode'] ?? '');
        if ($statusCode !== '200') {
            throw new \RuntimeException('failed to get 115 OSS token: ' . mb_substr($res['body'], 0, 300));
        }
        return $json;
    }

    /** @param array<string,mixed> $params */
    private function uploadByOss(array $params, string $sourceFile, int $size): void
    {
        if ($this->ossMultipartThreshold >= 0 && $size > $this->ossMultipartThreshold) {
            $this->uploadByOssMultipart($params, $sourceFile, $size);
            return;
        }
        if ($size > 5368709120) {
            throw new \RuntimeException('file too large for single PUT OSS upload (>5GB)');
        }
        $bucket = (string) ($params['bucket'] ?? '');
        $object = (string) ($params['object'] ?? '');
        $cb = is_array($params['callback'] ?? null) ? $params['callback'] : [];
        $callback = (string) ($cb['callback'] ?? '');
        $callbackVar = (string) ($cb['callback_var'] ?? '');
        if ($bucket === '' || $object === '') {
            throw new \RuntimeException('invalid OSS upload params');
        }
        $token = $this->getOssToken();
        $ak = (string) ($token['AccessKeyID'] ?? '');
        $sk = (string) ($token['AccessKeySecret'] ?? '');
        $sec = (string) ($token['SecurityToken'] ?? '');
        $date = gmdate('D, d M Y H:i:s \G\M\T');
        $md5b64 = base64_encode((string) md5_file($sourceFile, true));
        $cbB64 = base64_encode($callback);
        $cbvB64 = base64_encode($callbackVar);
        $ossHeaders = 'x-oss-callback:' . $cbB64 . "\n"
            . 'x-oss-callback-var:' . $cbvB64 . "\n"
            . 'x-oss-security-token:' . $sec . "\n";
        $resource = '/' . $bucket . '/' . $object;
        $stringToSign = "PUT\n" . $md5b64 . "\n" . "\n" . $date . "\n" . $ossHeaders . $resource;
        $sig = base64_encode(hash_hmac('sha1', $stringToSign, $sk, true));
        $url = \OpenList\Support\OssMultipartUploader::objectUrl($this->ossEndpoint, $bucket, $object);
        $urlParts = parse_url($url);
        $hostHeader = (string) ($urlParts['host'] ?? '');
        if (isset($urlParts['port'])) {
            $hostHeader .= ':' . (int) $urlParts['port'];
        }
        $headers = [
            'Host' => $hostHeader,
            'Date' => $date,
            'Content-MD5' => $md5b64,
            'Content-Length' => (string) $size,
            'x-oss-callback' => $cbB64,
            'x-oss-callback-var' => $cbvB64,
            'x-oss-security-token' => $sec,
            'Authorization' => 'OSS ' . $ak . ':' . $sig,
            'User-Agent' => self::OSS_UA,
            'Expect' => '',
        ];
        $res = $this->rawHttp('PUT', $url, $headers, null, $sourceFile);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('115 OSS upload failed, status: ' . $res['status'] . ', body: ' . mb_substr($res['body'], 0, 300));
        }
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('invalid OSS callback response: ' . mb_substr($res['body'], 0, 300));
        }
        self::checkBasic($json, $res['body']);
    }

    /**
     * Multipart upload for large files (port of drivers/115/util.go UploadByMultipart).
     * Uses sequential OSS multipart + SHA1 initiate + callback headers on complete.
     *
     * @param array<string,mixed> $params
     */
    private function uploadByOssMultipart(array $params, string $sourceFile, int $size): void
    {
        $bucket = (string) ($params['bucket'] ?? '');
        $object = ltrim((string) ($params['object'] ?? ''), '/');
        $cb = is_array($params['callback'] ?? null) ? $params['callback'] : [];
        $callback = (string) ($cb['callback'] ?? '');
        $callbackVar = (string) ($cb['callback_var'] ?? '');
        if ($bucket === '' || $object === '') {
            throw new \RuntimeException('invalid OSS upload params');
        }
        $token = $this->getOssToken();
        $uploader = new \OpenList\Support\OssMultipartUploader([
            'endpoint' => $this->ossEndpoint,
            'bucket' => $bucket,
            'object' => $object,
            'access_key_id' => (string) ($token['AccessKeyID'] ?? ''),
            'access_key_secret' => (string) ($token['AccessKeySecret'] ?? ''),
            'security_token' => (string) ($token['SecurityToken'] ?? ''),
            'user_agent' => self::OSS_UA,
            'callback' => $callback,
            'callback_var' => $callbackVar,
            'sequential' => true,
            'enable_sha1' => true,
            'concurrency' => $this->ossConcurrency,
            'part_size' => $this->ossPartSize,
            'resume_key' => '115cloud|' . (int) ($this->storage['id'] ?? 0) . '|' . $bucket . '|' . $object . '|' . $size,
            'token_refresher' => function (): array {
                $t = $this->getOssToken();
                return [
                    'access_key_id' => (string) ($t['AccessKeyID'] ?? ''),
                    'access_key_secret' => (string) ($t['AccessKeySecret'] ?? ''),
                    'security_token' => (string) ($t['SecurityToken'] ?? ''),
                ];
            },
        ]);
        $res = $uploader->upload($sourceFile);
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('invalid OSS callback response: ' . mb_substr((string) $res['body'], 0, 300));
        }
        self::checkBasic($json, (string) $res['body']);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dirId = (string) $this->resolveRaw($dstDir)['id'];
        $this->ensureUploadInfo();
        $size = (int) filesize($sourceFile);
        if (isset($this->uploadMeta['size_limit']) && (int) $this->uploadMeta['size_limit'] > 0 && $size > (int) $this->uploadMeta['size_limit']) {
            throw new \RuntimeException('upload reach the limit');
        }
        $hashSize = min($size, 128 * 1024);
        $preData = '';
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        if ($hashSize > 0) {
            $preData = (string) fread($fh, $hashSize);
        }
        fclose($fh);
        $preHash = strtoupper(sha1($preData));
        $fullHash = strtoupper((string) sha1_file($sourceFile));

        // Reuse the init response across independent requests so the same OSS
        // object/uploadId can resume (multipart state lives in OssMultipartUploader).
        $checkpoint = new \OpenList\Support\UploadCheckpoint(
            '115cloud|' . (int) ($this->storage['id'] ?? 0) . '|' . $dirId . '|' . $name . '|' . $size . '|' . $fullHash . '|' . $preHash
        );
        $saved = $checkpoint->load();
        if (is_array($saved) && (string) ($saved['bucket'] ?? '') !== '' && (string) ($saved['object'] ?? '') !== '') {
            $fastInfo = [
                'status' => 1,
                'bucket' => (string) $saved['bucket'],
                'object' => (string) $saved['object'],
                'callback' => [
                    'callback' => (string) ($saved['callback'] ?? ''),
                    'callback_var' => (string) ($saved['callback_var'] ?? ''),
                ],
            ];
        } else {
            $fastInfo = $this->rapidUpload($size, $name, $dirId, $preHash, $fullHash, $sourceFile);
            $status = self::toInt($fastInfo['status'] ?? 0);
            if ($status === 2) {
                $checkpoint->delete();
                $this->clearCache();
                return;
            }
            if ($status !== 1) {
                throw new \RuntimeException('unexpected error');
            }
            $cbSave = is_array($fastInfo['callback'] ?? null) ? $fastInfo['callback'] : [];
            $checkpoint->save([
                'bucket' => (string) ($fastInfo['bucket'] ?? ''),
                'object' => (string) ($fastInfo['object'] ?? ''),
                'callback' => (string) ($cbSave['callback'] ?? ''),
                'callback_var' => (string) ($cbSave['callback_var'] ?? ''),
            ]);
        }
        $this->uploadByOss($fastInfo, $sourceFile, $size);
        $checkpoint->delete();
        $this->clearCache();
    }

    public function details(): ?array
    {
        try {
            $res = $this->apiRequest('GET', self::API_FILE_INDEX_INFO);
            $json = is_array($res['json']) ? $res['json'] : [];
            self::checkBasic($json, $res['body']);
            $space = $json['data']['space_info'] ?? [];
            $total = self::parseSpaceSize($space['all_total']['size'] ?? 0);
            $used = self::parseSpaceSize($space['all_use']['size'] ?? 0);
            return [
                'total_space' => $total,
                'used_space' => $used,
                'free_space' => max(0, $total - $used),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    private static function parseSpaceSize(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (int) $v;
        }
        if (is_string($v)) {
            $v = trim($v);
            if ($v === '') {
                return 0;
            }
            if (str_contains($v, '.')) {
                return (int) floor((float) $v);
            }
            return (int) $v;
        }
        return 0;
    }

    // ------------------------------------------------------------------
    // Seed rapid upload (port of drivers/115/seed_rapid.go)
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
        $fullHash = strtoupper(trim((string) ($whole['sha1'] ?? '')));
        if (strlen($fullHash) !== 40) {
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
        $preHash = strtoupper(sha1($preData));

        $dstId = (string) ($this->resolveRaw($dstDir)['id'] ?? '');
        if ($dstId === '') {
            throw new \RuntimeException('invalid destination directory');
        }
        $fastInfo = $this->rapidUpload($size, $name, $dstId, $preHash, $fullHash, $sourceFile);
        $status = self::toInt($fastInfo['status'] ?? 0);
        if ($status !== 2) {
            throw new \RuntimeException('rapid upload failed: file hash mismatch');
        }
        $pickCode = (string) ($fastInfo['pickcode'] ?? '');
        if ($pickCode === '') {
            throw new \RuntimeException('rapid upload failed: missing pickcode');
        }
        $this->clearCache();
        return $this->getNewFileByPickCode($pickCode, Path::join($dstDir, $name));
    }

    /** @return array<string,mixed> */
    private function getFileInfoByPickCode(string $pickCode): array
    {
        $url = self::API_FILE_INFO . '?' . http_build_query(['pick_code' => $pickCode]);
        $res = $this->apiRequest('GET', $url, null, ['Accept' => 'application/json;charset=UTF-8']);
        $json = is_array($res['json']) ? $res['json'] : [];
        self::checkBasic($json, $res['body']);
        $rows = is_array($json['data'] ?? null) ? $json['data'] : [];
        if ($rows === [] || !is_array($rows[0] ?? null)) {
            throw new \RuntimeException('failed to get file info by pickcode');
        }
        return self::mapFileInfo($rows[0]);
    }

    private function getNewFileByPickCode(string $pickCode, string $path): Obj
    {
        $meta = $this->getFileInfoByPickCode($pickCode);
        return $this->metaToObj($meta, $path);
    }

    // ------------------------------------------------------------------
    // Offline download (115 Cloud)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function offlineTools(): array
    {
        return ['115 Cloud'];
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
        $dstId = (string) ($this->resolveRaw($dstDir)['id'] ?? '');
        if ($dstId === '') {
            throw new \RuntimeException('invalid destination directory');
        }
        if ($this->userId <= 0) {
            $this->ensureUploadInfo();
        }
        $params = [
            'ac' => 'add_task_urls',
            'wp_path_id' => $dstId,
            'app_ver' => $this->appVer,
            'uid' => (string) $this->userId,
        ];
        foreach ($uris as $i => $u) {
            $params['url[' . $i . ']'] = $u;
        }
        ksort($params, SORT_STRING);
        $jsonParams = (string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $keyHex = Cookie115Crypto::generateKey();
        $data = Cookie115Crypto::m115Encode($jsonParams, $keyHex);
        $url = 'https://lixian.115.com/lixianssp/?ac=add_task_urls&t=' . time();
        $headers = [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ];
        $res = $this->rawHttp('POST', $url, array_merge($this->baseHeaders(), $headers), http_build_query(['data' => $data]));
        $json = is_array($res['json']) ? $res['json'] : [];
        self::checkBasic($json, $res['body']);
        $encoded = (string) ($json['data'] ?? '');
        if ($encoded === '') {
            throw new \RuntimeException('failed to add offline download task: empty response data');
        }
        $decodedRaw = Cookie115Crypto::m115Decode($encoded, $keyHex);
        $decoded = json_decode($decodedRaw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('failed to add offline download task: invalid response');
        }
        $results = is_array($decoded['result'] ?? null) ? $decoded['result'] : [];
        $hash = '';
        foreach ($results as $item) {
            if (is_array($item) && trim((string) ($item['info_hash'] ?? '')) !== '') {
                $hash = trim((string) $item['info_hash']);
                break;
            }
        }
        if ($hash === '') {
            throw new \RuntimeException('failed to add offline download task: no info_hash returned');
        }
        return ['task_id' => $hash, 'status' => 'queued', 'raw' => $decoded];
    }

    /**
     * @return array{percent:float,status:int|string,done:bool,failed:bool,message:string,raw:mixed}
     */
    public function offlineDownloadStatus(string $taskId): array
    {
        $url = 'https://lixian.115.com/lixian/?ct=lixian&ac=task_lists&page=0';
        $res = $this->rawHttp('POST', $url, array_merge($this->baseHeaders(), ['Accept' => 'application/json']));
        $json = is_array($res['json']) ? $res['json'] : [];
        self::checkBasic($json, $res['body']);
        $tasks = is_array($json['tasks'] ?? null) ? $json['tasks'] : [];
        foreach ($tasks as $t) {
            if (!is_array($t)) {
                continue;
            }
            if ((string) ($t['info_hash'] ?? '') !== $taskId) {
                continue;
            }
            $status = self::toInt($t['status'] ?? 0);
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
        $url = 'https://lixian.115.com/lixian/?ct=lixian&ac=task_del';
        $body = http_build_query(['hash' => $taskId, 'flag' => '0']);
        $res = $this->rawHttp('POST', $url, array_merge($this->baseHeaders(), [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ]), $body);
        $json = is_array($res['json']) ? $res['json'] : [];
        self::checkBasic($json, $res['body']);
    }
}
