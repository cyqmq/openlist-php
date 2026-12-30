<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Port of drivers/115_share ("115 Share"): browse a 115 share link
 * (share_code + receive_code) through 115cdn.com's web API, with cookie or QR
 * uid login and check/sso validation. Read-only: listing and download links.
 */
final class Share115Driver extends AbstractDriver
{
    private const UA_NT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Safari/537.36 Chrome/142.0.0.0 OpenList/425.6.30';
    private const API_SHARE_SNAP = 'https://115cdn.com/webapi/share/snap';
    private const API_SHARE_DOWNURL = 'https://115cdn.com/webapi/share/downurl';
    private const API_LOGIN_CHECK = 'https://passportapi.115.com/app/1.0/web/1.0/check/sso';
    private const API_QRCODE_LOGIN = 'https://passportapi.115.com/app/1.0/%s/1.0/login/qrcode';

    private string $cookie = '';
    private string $qrToken = '';
    private string $qrSource = 'linux';
    private int $pageSize = 1000;
    private string $shareCode = '';
    private string $receiveCode = '';
    private string $rootId = '0';
    private int $userId = 0;

    /** @var array<string,array<int,array<string,mixed>>> */
    private array $listCache = [];
    /** @var array<string,array<string,mixed>> */
    private array $fileByPath = [];

    public static function info(): array
    {
        return self::metaInfo('115 Share');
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
        $this->pageSize = $ps > 0 ? $ps : 1000;
        $limitRate = (float) ($this->addition['limit_rate'] ?? 2);
        $this->shareCode = trim((string) ($this->addition['share_code'] ?? ''));
        $this->receiveCode = trim((string) ($this->addition['receive_code'] ?? ''));
        $root = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        $this->rootId = $root !== '' ? $root : '0';
        $this->login();
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,headers:array<string,mixed>,cookies:array<int,string>,body:string,json:mixed}
     */
    private function rawHttp(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $ch = curl_init($url);
        $respHeaders = [];
        $cookies = [];
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        $lines[] = 'Expect:';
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
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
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

    private static function toInt(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (int) $v;
        }
        if (is_string($v)) {
            return (int) trim($v);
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
            4100009 => 'shared link invalid',
            4100026 => 'shared link not found',
            40101032 => 'credential invalid',
            40101035 => 'you have been kicked out by multi-device login management',
            40101037 => 'session exited',
            40199002 => 'qrcode expired',
        ];
        $base = $map[$code] ?? 'unexpected error';
        return new \RuntimeException($body !== '' ? ($base . ': ' . $body) : $base);
    }

    /** @param array<string,mixed> $json */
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

    private function login(): void
    {
        // Upstream validates the share before importing credentials (UA empty, no cookie).
        $this->fetchShareSnap($this->shareCode, $this->receiveCode, '', 20, 0, '', '');

        if ($this->qrToken !== '') {
            $app = $this->qrSource;
            $url = sprintf(self::API_QRCODE_LOGIN, $app);
            $body = http_build_query(['account' => $this->qrToken, 'app' => $app]);
            $res = $this->rawHttp('POST', $url, [
                'User-Agent' => self::UA_NT,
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
            $this->cookie = 'UID=' . (string) ($ck['UID'] ?? '')
                . ';CID=' . (string) ($ck['CID'] ?? '')
                . ';SEID=' . (string) ($ck['SEID'] ?? '')
                . ';KID=' . (string) ($ck['KID'] ?? '');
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
        $res = $this->rawHttp('GET', $url, [
            'User-Agent' => self::UA_NT,
            'Cookie' => $this->cookie,
            'Accept' => 'application/json;charset=UTF-8',
        ]);
        $json = is_array($res['json']) ? $res['json'] : null;
        if ($json === null) {
            throw new \RuntimeException('115 login check failed: invalid response');
        }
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

    private static function buildReferer(string $shareCode, string $receiveCode): string
    {
        return 'https://115cdn.com/s/' . $shareCode . '?password=' . $receiveCode . '&';
    }

    /** @return array{count:int,list:array<int,array<string,mixed>>} */
    private function fetchShareSnap(string $shareCode, string $receiveCode, string $dirId, int $limit, int $offset, string $ua, string $cookie): array
    {
        $query = http_build_query([
            'share_code' => $shareCode,
            'receive_code' => $receiveCode,
            'cid' => $dirId,
            'limit' => (string) $limit,
            'asc' => '0',
            'offset' => (string) $offset,
            'format' => 'json',
        ]);
        $headers = [
            'referer' => self::buildReferer($shareCode, $receiveCode),
            'Accept' => 'application/json;charset=UTF-8',
        ];
        if ($ua !== '') {
            $headers['User-Agent'] = $ua;
        }
        if ($cookie !== '') {
            $headers['Cookie'] = $cookie;
        }
        $res = $this->rawHttp('GET', self::API_SHARE_SNAP . '?' . $query, $headers);
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('invalid share snap response: ' . mb_substr($res['body'], 0, 300));
        }
        self::checkBasic($json, $res['body']);
        $list = is_array($json['data']['list'] ?? null) ? $json['data']['list'] : [];
        return ['count' => self::toInt($json['data']['count'] ?? 0), 'list' => $list];
    }

    /** @return array<int,array<string,mixed>> */
    private function getShareFiles(string $dirId, bool $useUaForFirstPage): array
    {
        $cacheKey = $dirId . ($useUaForFirstPage ? '|ua' : '');
        if (isset($this->listCache[$cacheKey])) {
            return $this->listCache[$cacheKey];
        }
        $ua = $useUaForFirstPage ? self::UA_NT : '';
        $resp = $this->fetchShareSnap($this->shareCode, $this->receiveCode, $dirId, $this->pageSize, 0, $ua, $this->cookie);
        $files = $resp['list'];
        $total = $resp['count'];
        $count = count($files);
        for ($guard = 0; $total > $count && $guard < 100000; $guard++) {
            $resp = $this->fetchShareSnap($this->shareCode, $this->receiveCode, $dirId, $this->pageSize, $count, '', $this->cookie);
            $batch = $resp['list'];
            if ($batch === []) {
                break;
            }
            foreach ($batch as $row) {
                $files[] = $row;
            }
            $count += count($batch);
            if (isset($resp['count']) && $resp['count'] > $total) {
                $total = $resp['count'];
            }
        }
        $this->listCache[$cacheKey] = $files;
        return $files;
    }

    /** @param array<string,mixed> $sf */
    private function rawToObj(array $sf, string $internalPath): Obj
    {
        $isDir = self::toInt($sf['fc'] ?? 0) === 0;
        $fileId = $isDir ? (string) ($sf['cid'] ?? '') : (string) ($sf['fid'] ?? '');
        $modified = self::toInt($sf['t'] ?? 0);
        $name = (string) ($sf['n'] ?? '');
        if ($isDir) {
            $obj = Obj::dir($name, $modified, $modified);
        } else {
            $obj = Obj::file($name, self::toInt($sf['s'] ?? 0), $modified, $modified);
        }
        $obj->id = $fileId;
        $obj->thumb = (string) ($sf['u'] ?? '');
        $sha1 = (string) ($sf['sha'] ?? '');
        if ($sha1 !== '') {
            $obj->hashInfo['sha1'] = $sha1;
        }
        $obj->path = $internalPath;
        $obj->provider = '115 Share';
        return $obj;
    }

    /** @return array{id:string,isDir:bool,raw:array<string,mixed>} */
    private function rootMeta(): array
    {
        return ['id' => $this->rootId, 'isDir' => true, 'raw' => []];
    }

    /** @return array{id:string,isDir:bool,raw:array<string,mixed>} */
    private function resolveMeta(string $path): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootMeta();
        }
        if (isset($this->fileByPath[$path])) {
            $raw = $this->fileByPath[$path];
            return [
                'id' => self::toInt($raw['fc'] ?? 0) === 0 ? (string) ($raw['cid'] ?? '') : (string) ($raw['fid'] ?? ''),
                'isDir' => self::toInt($raw['fc'] ?? 0) === 0,
                'raw' => $raw,
            ];
        }
        $segments = explode('/', trim($path, '/'));
        $parentId = $this->rootId;
        $cur = '';
        $found = null;
        foreach ($segments as $seg) {
            $cur .= '/' . $seg;
            if (isset($this->fileByPath[$cur])) {
                $raw = $this->fileByPath[$cur];
                $found = $raw;
                $isDir = self::toInt($raw['fc'] ?? 0) === 0;
                $parentId = $isDir ? (string) ($raw['cid'] ?? '') : (string) ($raw['fid'] ?? '');
                continue;
            }
            $matched = null;
            foreach ($this->getShareFiles($parentId, true) as $row) {
                if ((string) ($row['n'] ?? '') === $seg) {
                    $matched = $row;
                    break;
                }
            }
            if ($matched === null) {
                throw new \RuntimeException('object not found');
            }
            $this->fileByPath[$cur] = $matched;
            $found = $matched;
            $isDir = self::toInt($matched['fc'] ?? 0) === 0;
            $parentId = $isDir ? (string) ($matched['cid'] ?? '') : (string) ($matched['fid'] ?? '');
        }
        if ($found === null) {
            return $this->rootMeta();
        }
        $isDir = self::toInt($found['fc'] ?? 0) === 0;
        return [
            'id' => $isDir ? (string) ($found['cid'] ?? '') : (string) ($found['fid'] ?? ''),
            'isDir' => $isDir,
            'raw' => $found,
        ];
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $meta = $this->resolveMeta($dir);
        $files = $this->getShareFiles($meta['id'], true);
        $out = [];
        foreach ($files as $sf) {
            if (!is_array($sf)) {
                continue;
            }
            $name = (string) ($sf['n'] ?? '');
            if ($name === '') {
                continue;
            }
            $childPath = Path::join($dir, $name);
            $this->fileByPath[$childPath] = $sf;
            $out[] = $this->rawToObj($sf, $childPath);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootId;
            $obj->provider = '115 Share';
            return $obj;
        }
        $meta = $this->resolveMeta($path);
        return $this->rawToObj($meta['raw'], $path);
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
        $ua = self::argUserAgent($args);
        $meta = $this->resolveMeta($path);
        $fileId = isset($meta['raw']['fid']) && (string) $meta['raw']['fid'] !== ''
            ? (string) $meta['raw']['fid']
            : $file->id;
        $query = http_build_query([
            'share_code' => $this->shareCode,
            'receive_code' => $this->receiveCode,
            'file_id' => $fileId,
            'dl' => '1',
        ]);
        $headers = [
            'referer' => self::buildReferer($this->shareCode, $this->receiveCode),
            'Accept' => 'application/json;charset=UTF-8',
        ];
        if ($ua !== '') {
            $headers['User-Agent'] = $ua;
        }
        if ($this->cookie !== '') {
            $headers['Cookie'] = $this->cookie;
        }
        $res = $this->rawHttp('GET', self::API_SHARE_DOWNURL . '?' . $query, $headers);
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('invalid share download response: ' . mb_substr($res['body'], 0, 300));
        }
        self::checkBasic($json, $res['body']);
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $url = (string) ($data['url']['url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        $size = self::toInt($data['fs'] ?? $file->size);
        $linkHeaders = [];
        if ($ua !== '') {
            $linkHeaders['User-Agent'] = $ua;
        }
        $link = ['kind' => 'remote', 'url' => $url, 'headers' => $linkHeaders];
        if ($size > 0) {
            $link['contentLength'] = $size;
        }
        return $link;
    }
}
