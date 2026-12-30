<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/weiyun + weiyun-sdk-go v0.1.4.
 *
 * Implements cookie based auth, cookie-expiry refresh/retry, directory listing,
 * file/folder CRUD, download links, multi-channel chunked upload with the
 * pre-upload hash protocol, and quota details. Upload channels are processed
 * sequentially (the Go driver uses concurrent workers).
 */
final class WeiyunDriver extends AbstractDriver
{
    private string $rootFolderId = '';
    /** @var array<string,string> */
    private array $cookieMap = [];
    private string $orderBy = 'name';
    private string $orderDirection = 'asc';
    private int $uploadThread = 4;
    /** @var array<string,mixed>|null */
    private ?array $rootFolder = null;
    /** @var array<string,string> */
    private array $journal = [];

    public static function info(): array
    {
        return self::metaInfo('WeiYun');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $t = (int) ($this->addition['upload_thread'] ?? 4);
        if ($t < 4 || $t > 32) {
            $t = 4;
        }
        $this->uploadThread = $t;
        $this->rootFolderId = trim((string) ($this->addition['root_folder_id'] ?? ''));
        $this->orderBy = (string) ($this->addition['order_by'] ?? 'name');
        $this->orderDirection = (string) ($this->addition['order_direction'] ?? 'asc');
        $this->parseCookieString((string) ($this->addition['cookies'] ?? ''));
        $this->refreshCtoken();
        if ($this->rootFolderId === '') {
            $info = $this->diskUserInfoGet();
            $this->rootFolderId = (string) ($info['main_dir_key'] ?? '');
            if ($this->rootFolderId === '') {
                throw new \RuntimeException('empty main directory key');
            }
        }
        $folders = $this->libDirPathGet($this->rootFolderId);
        if ($folders === []) {
            throw new \RuntimeException('invalid directory ID');
        }
        $last = $folders[count($folders) - 1];
        if (!is_array($last)) {
            throw new \RuntimeException('invalid directory path response');
        }
        $this->rootFolder = $this->folderNodeFromRaw($last, (string) ($last['pdir_key'] ?? ''));
        $this->rootFolder['parent_pdir'] = '';
        $this->rootFolder['parent_id'] = (string) ($last['pdir_key'] ?? '');
    }

    private function parseCookieString(string $str): void
    {
        $this->cookieMap = [];
        foreach (explode(';', $str) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $pos = strpos($part, '=');
            if ($pos === false) {
                continue;
            }
            $name = trim(substr($part, 0, $pos));
            $val = trim(substr($part, $pos + 1));
            if ($name !== '') {
                $this->cookieMap[$name] = $val;
            }
        }
    }

    private function cookieString(): string
    {
        $parts = [];
        foreach ($this->cookieMap as $k => $v) {
            $parts[] = $k . '=' . $v;
        }
        return implode(';', $parts);
    }

    private function cookie(string $name): string
    {
        return $this->cookieMap[$name] ?? '';
    }

    private function setCookie(string $name, string $value): void
    {
        $this->cookieMap[$name] = $value;
        $this->addition['cookies'] = $this->cookieString();
        $this->persistAddition(['cookies' => $this->addition['cookies']]);
    }

    private function updateCookiesFromHeaders(array $headers): void
    {
        $sc = (string) ($headers['set-cookie'] ?? '');
        if ($sc === '') {
            return;
        }
        foreach (preg_split('/\r?\n/', $sc) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $first = explode(';', $line)[0];
            $pos = strpos($first, '=');
            if ($pos === false) {
                continue;
            }
            $name = trim(substr($first, 0, $pos));
            $val = trim(substr($first, $pos + 1));
            if ($name !== '') {
                $this->cookieMap[$name] = $val;
            }
        }
        $this->addition['cookies'] = $this->cookieString();
        $this->persistAddition(['cookies' => $this->addition['cookies']]);
    }

    private function loginType(): string
    {
        $wyUf = $this->cookie('wy_uf');
        $wxOpen = $this->cookie('weiyun_wx_openid');
        $qqOpen = $this->cookie('weiyun_qq_openid');
        if ($wyUf === '2' && $wxOpen !== '') {
            return 'weixin_openid';
        }
        if ($wyUf === '2' && $qqOpen !== '') {
            return 'qq_openid';
        }
        if ($wyUf === '1') {
            return 'weixin';
        }
        if ($wyUf === '0' || $wyUf === '') {
            return 'qq';
        }
        return 'unknown';
    }

    /** @return array<string,mixed> */
    private function tokenInfo(): array
    {
        switch ($this->loginType()) {
            case 'weixin':
                return [
                    'token_type' => 1,
                    'openid' => $this->cookie('openid'),
                    'open_appid' => $this->cookie('wy_appid'),
                    'access_token' => $this->cookie('access_token'),
                    'login_key_type' => 192,
                    'login_key_value' => $this->cookie('access_token'),
                ];
            case 'qq':
                return [
                    'token_type' => 0,
                    'login_key_type' => 27,
                    'login_key_value' => $this->cookie('p_skey'),
                    'openid' => '',
                ];
            case 'weixin_openid':
            case 'qq_openid':
                return ['token_type' => 3, 'login_key_type' => 1540];
            default:
                return [];
        }
    }

    private function refreshCtoken(): void
    {
        $url = 'https://www.weiyun.com/disk';
        $ch = curl_init($url);
        $respHeaders = [];
        $opts = [
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Cookie: ' . $this->cookieString(),
                'User-Agent: ' . self::defaultUA(),
            ],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $n = strtolower(trim(substr($line, 0, $pos)));
                    $v = trim(substr($line, $pos + 1));
                    if ($n === 'set-cookie') {
                        $respHeaders['set-cookie'] = isset($respHeaders['set-cookie'])
                            ? $respHeaders['set-cookie'] . "\n" . $v : $v;
                    } else {
                        $respHeaders[$n] = $v;
                    }
                }
                return strlen($line);
            },
        ];
        curl_setopt_array($ch, $opts);
        $result = curl_exec($ch);
        $err = curl_error($ch);
        $effective = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($result === false) {
            throw new \RuntimeException('refresh ctoken failed: ' . $err);
        }
        $this->updateCookiesFromHeaders($respHeaders);
        if ($effective !== '' && $effective !== $url) {
            throw new \RuntimeException('the login cookie is invalid, please login in again');
        }
        if ($status >= 400) {
            throw new \RuntimeException('refresh ctoken failed, status: ' . $status);
        }
    }

    private function weixinRefreshToken(): void
    {
        $q = http_build_query([
            'grant_type' => 'refresh_token',
            'appid' => $this->cookie('wy_appid'),
            'refresh_token' => $this->cookie('refresh_token'),
        ], '', '&', PHP_QUERY_RFC3986);
        $res = Http::request('GET', 'https://api.weixin.qq.com/sns/oauth2/refresh_token?' . $q, null, [
            'User-Agent: ' . self::defaultUA(),
        ], ['timeout' => 30]);
        $json = is_array($res['json']) ? $res['json'] : [];
        if ((int) ($json['errcode'] ?? 0) !== 0) {
            throw new \RuntimeException('weixin refresh token failed: ' . (string) ($json['errmsg'] ?? ''));
        }
        if (isset($json['openid'])) {
            $this->setCookie('openid', (string) $json['openid']);
        }
        if (isset($json['access_token'])) {
            $this->setCookie('access_token', (string) $json['access_token']);
        }
        if (isset($json['refresh_token'])) {
            $this->setCookie('refresh_token', (string) $json['refresh_token']);
        }
    }

    private static function defaultUA(): string
    {
        return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function apiRequest(string $protocol, string $name, int $cmd, array $data, ?string $fileBytes = null): array
    {
        $attempt = 0;
        while (true) {
            try {
                return $this->doRequest($protocol, $name, $cmd, $data, $fileBytes);
            } catch (\RuntimeException $e) {
                if ($e->getCode() === 403 && $attempt === 0) {
                    $attempt++;
                    try {
                        $this->refreshCtoken();
                        $type = $this->loginType();
                        if ($type === 'weixin' || $type === 'weixin_openid') {
                            try {
                                $this->weixinRefreshToken();
                            } catch (\Throwable) {
                            }
                            $this->refreshCtoken();
                        }
                    } catch (\Throwable $e2) {
                        throw new \RuntimeException($e->getMessage() . '; ' . $e2->getMessage(), 403);
                    }
                    continue;
                }
                throw $e;
            }
        }
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function doRequest(string $protocol, string $name, int $cmd, array $data, ?string $fileBytes = null): array
    {
        $tokenInfo = $this->tokenInfo();
        $url = 'https://www.weiyun.com/webapp/json/' . rawurlencode($protocol) . '/' . rawurlencode($name);
        if ($protocol === 'preUpload') {
            $url = 'https://www.weiyun.com/api/v3/ftn_pre_upload';
        } elseif ($protocol === 'upload') {
            $url = 'https://upload.weiyun.com/ftnup_v2/weiyun';
        }
        $sep = str_contains($url, '?') ? '&' : '?';
        $url .= $sep . 'g_tk=' . rawurlencode($this->cookie('wyctoken')) . '&cmd=' . $cmd;

        $headers = [
            'Cookie: ' . $this->cookieString(),
            'User-Agent: ' . self::defaultUA(),
        ];
        $body = '';
        if ($protocol === 'upload') {
            $boundary = '----WebKitFormBoundaryIifrOqiswelC8nfe';
            $json = json_encode(self::uploadEnvelope($name, $cmd, $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $body = '--' . $boundary . "\r\n"
                . "Content-Disposition: form-data; name=\"json\"\r\n\r\n"
                . $json;
            if ($fileBytes !== null) {
                $body .= "\r\n--" . $boundary . "\r\n"
                    . "Content-Disposition: form-data; name=\"upload\"; filename=\"blob\"\r\n"
                    . "Content-Type: application/octet-stream\r\n\r\n"
                    . $fileBytes;
            }
            $body .= "\r\n--" . $boundary . "--\r\n";
            $headers[] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
        } elseif ($protocol === 'preUpload') {
            $headers[] = 'Content-Type: application/json';
            $body = (string) json_encode(self::uploadEnvelope($name, $cmd, $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $header = [
                'seq' => time(),
                'cmd' => $cmd,
                'wx_openid' => $tokenInfo['openid'] ?? ($tokenInfo['minico_openid'] ?? null),
                'qq_openid' => $tokenInfo['qq_openid'] ?? null,
                'user_flag' => $tokenInfo['token_type'] ?? null,
                'env_id' => $tokenInfo['env_id'] ?? null,
                'type' => 1,
                'appid' => 30013,
                'version' => 3,
                'major_version' => 3,
                'minor_version' => 3,
                'fix_version' => 3,
            ];
            $reqBody = [
                'ReqMsg_body' => [
                    'ext_req_head' => [
                        'token_info' => $tokenInfo,
                        'language_info' => ['language_type' => 2052],
                    ],
                    '.weiyun.' . $name . 'MsgReq_body' => $data,
                ],
            ];
            $body = (string) json_encode([
                'req_header' => (string) json_encode($header, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'req_body' => (string) json_encode($reqBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        }
        $res = Http::request('POST', $url, $body, $headers, ['timeout' => $protocol === 'upload' ? 0 : 120]);
        $this->updateCookiesFromHeaders($res['headers']);
        if ($res['status'] !== 200) {
            if ($res['status'] === 403) {
                throw new \RuntimeException('http code 403', 403);
            }
            throw new \RuntimeException('err http code: ' . $res['status']);
        }
        $json = is_array($res['json']) ? $res['json'] : null;
        if ($json === null) {
            throw new \RuntimeException('invalid weiyun response: ' . substr($res['body'], 0, 300));
        }
        if ($protocol === 'preUpload') {
            $ret = (int) ($json['ret'] ?? 0);
            $msg = (string) ($json['msg'] ?? '');
            if ($ret !== 0) {
                throw new \RuntimeException('errcode:' . $ret . ', errmsg:' . $msg);
            }
            $result = is_array($json['result'] ?? null) ? $json['result'] : [];
            $rh = is_array($result['rsp_header'] ?? null) ? $result['rsp_header'] : [];
            $retcode = (int) ($rh['retcode'] ?? 0);
            if ($retcode !== 0) {
                throw new \RuntimeException('cmd:' . (int) ($rh['cmd'] ?? 0) . ', cmdName:' . (string) ($rh['cmdName'] ?? '') . ', seq:' . (int) ($rh['seq'] ?? 0) . ', errcode:' . $retcode . ', errmsg:' . (string) ($rh['retmsg'] ?? ''));
            }
            $rspBody = is_array($result['rsp_body'] ?? null) ? $result['rsp_body'] : [];
            $msgBody = $rspBody['RspMsg_body'] ?? [];
            if (is_string($msgBody)) {
                $msgBody = json_decode($msgBody, true) ?: [];
            }
            $inner = is_array($msgBody) ? ($msgBody['weiyunPreUploadMsgRsp_body'] ?? []) : [];
            return is_array($inner) ? $inner : [];
        }
        if ($protocol === 'upload') {
            $rh = is_array($json['rsp_header'] ?? null) ? $json['rsp_header'] : [];
            $retcode = (int) ($rh['retcode'] ?? 0);
            if ($retcode !== 0) {
                throw new \RuntimeException('cmd:' . (int) ($rh['cmd'] ?? 0) . ', cmdName:' . (string) ($rh['cmdName'] ?? '') . ', seq:' . (int) ($rh['seq'] ?? 0) . ', errcode:' . $retcode . ', errmsg:' . (string) ($rh['retmsg'] ?? ''));
            }
            $rspBody = is_array($json['rsp_body'] ?? null) ? $json['rsp_body'] : [];
            $msgBody = $rspBody['RspMsg_body'] ?? [];
            if (is_string($msgBody)) {
                $msgBody = json_decode($msgBody, true) ?: [];
            }
            $inner = is_array($msgBody) ? ($msgBody['weiyun.' . $name . 'MsgRsp_body'] ?? []) : [];
            return is_array($inner) ? $inner : [];
        }
        $ret = (int) ($json['ret'] ?? 0);
        $msg = (string) ($json['msg'] ?? '');
        $dataObj = $json['data'] ?? null;
        if ($ret !== 0) {
            throw new \RuntimeException($msg !== '' ? ('errcode:' . $ret . ', errmsg:' . $msg) : 'Unknown error, Structural changes');
        }
        if (!is_array($dataObj)) {
            throw new \RuntimeException('Unknown error, Structural changes');
        }
        $rh = is_array($dataObj['rsp_header'] ?? null) ? $dataObj['rsp_header'] : [];
        $retcode = (int) ($rh['retcode'] ?? 0);
        if ($retcode !== 0) {
            throw new \RuntimeException('cmd:' . (int) ($rh['cmd'] ?? 0) . ', cmdName:' . (string) ($rh['cmdName'] ?? '') . ', seq:' . (int) ($rh['seq'] ?? 0) . ', errcode:' . $retcode . ', errmsg:' . (string) ($rh['retmsg'] ?? ''));
        }
        $rspBody = is_array($dataObj['rsp_body'] ?? null) ? $dataObj['rsp_body'] : [];
        $msgBody = $rspBody['RspMsg_body'] ?? [];
        if (is_string($msgBody)) {
            $msgBody = json_decode($msgBody, true) ?: [];
        }
        return is_array($msgBody) ? $msgBody : [];
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function uploadEnvelope(string $name, int $cmd, array $data): array
    {
        return [
            'req_header' => [
                'cmd' => $cmd,
                'appid' => 30013,
                'major_version' => 3,
                'minor_version' => 0,
                'fix_version' => 0,
                'version' => 3,
                'user_flag' => 0,
            ],
            'req_body' => [
                'ReqMsg_body' => [
                    'weiyun.' . $name . 'MsgReq_body' => $data,
                ],
            ],
        ];
    }

    private static function parseStamp(mixed $v): int
    {
        if ($v === null || $v === '') {
            return 0;
        }
        $n = (int) $v;
        if ($n <= 0) {
            return 0;
        }
        return $n > 100000000000 ? intdiv($n, 1000) : $n;
    }

    /** @param array<string,mixed> $raw */
    private function folderNodeFromRaw(array $raw, string $pdirKey): array
    {
        return [
            'type' => 'folder',
            'id' => (string) ($raw['dir_key'] ?? ''),
            'pdir' => $pdirKey,
            'name' => (string) ($raw['dir_name'] ?? ''),
            'ctime' => self::parseStamp($raw['dir_ctime'] ?? null),
            'mtime' => self::parseStamp($raw['dir_mtime'] ?? null),
            'size' => 0,
            'sha' => '',
        ];
    }

    /** @param array<string,mixed> $raw */
    private function fileNodeFromRaw(array $raw, string $parentId, string $parentPdir): array
    {
        return [
            'type' => 'file',
            'id' => (string) ($raw['file_id'] ?? ''),
            'name' => (string) ($raw['filename'] ?? ''),
            'size' => (int) ($raw['file_size'] ?? 0),
            'sha' => (string) ($raw['file_sha'] ?? ''),
            'ctime' => self::parseStamp($raw['file_ctime'] ?? null),
            'mtime' => self::parseStamp($raw['file_mtime'] ?? null),
            'thumb' => (string) ($raw['ext_info']['thumb_url'] ?? ''),
            'parent_id' => $parentId,
            'parent_pdir' => $parentPdir,
        ];
    }

    /** @return array<string,mixed> */
    private function diskUserInfoGet(): array
    {
        return $this->apiRequest('weiyunQdiskClient', 'DiskUserInfoGet', 2201, [
            'is_get_upload_flow_flag' => false,
            'is_get_high_speed_flow_info' => false,
            'is_get_weiyun_flag' => false,
            'is_get_space_clean_info' => false,
            'is_get_user_reward_info' => false,
        ]);
    }

    /** @return array<int,array<string,mixed>> */
    private function libDirPathGet(string $dirKey): array
    {
        $data = $this->apiRequest('weiyunFileLibClient', 'LibDirPathGet', 26150, ['dir_key' => $dirKey]);
        $items = $data['items'] ?? [];
        return is_array($items) ? array_values($items) : [];
    }

    /**
     * @return array<string,mixed>
     */
    private function diskDirFileList(string $dirKey, int $start, int $count = 500, int $sortField = 1, bool $reverse = false, int $getType = 0): array
    {
        return $this->apiRequest('weiyunQdisk', 'DiskDirList', 2208, [
            'dir_key' => $dirKey,
            'start' => $start,
            'count' => $count,
            'sort_field' => $sortField,
            'reverse_order' => $reverse,
            'get_type' => $getType,
            'get_abstract_url' => false,
            'get_dir_detail_info' => false,
        ]);
    }

    private function sortField(): int
    {
        switch ($this->orderBy) {
            case 'size':
                return 3;
            case 'updated_at':
                return 2;
            case 'name':
            default:
                return 1;
        }
    }

    /**
     * Resolve storage path to a folder node.
     * @return array<string,mixed>
     */
    private function resolveFolder(string $path): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            if ($this->rootFolder === null) {
                throw new \RuntimeException('driver not initialized');
            }
            return $this->rootFolder;
        }
        $current = $this->rootFolder;
        if ($current === null) {
            throw new \RuntimeException('driver not initialized');
        }
        $segments = explode('/', trim($path, '/'));
        foreach ($segments as $seg) {
            if ($seg === '') {
                continue;
            }
            $offset = 0;
            $found = null;
            for ($guard = 0; $guard < 100000; $guard++) {
                $data = $this->diskDirFileList((string) $current['id'], $offset, 500, 1, false, 0);
                $dirs = is_array($data['dir_list'] ?? null) ? $data['dir_list'] : [];
                $files = is_array($data['file_list'] ?? null) ? $data['file_list'] : [];
                foreach ($dirs as $d) {
                    if (is_array($d) && (string) ($d['dir_key'] ?? '') !== '' && (string) ($d['dir_name'] ?? '') === $seg) {
                        $found = $d;
                        break 2;
                    }
                }
                $page = count($dirs) + count($files);
                $finish = !empty($data['finish_flag']);
                if ($finish || $page === 0) {
                    break;
                }
                $offset += $page;
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $node = $this->folderNodeFromRaw($found, (string) $current['id']);
            $node['parent_id'] = (string) $current['id'];
            $node['parent_pdir'] = (string) ($current['pdir'] ?? '');
            $current = $node;
        }
        return $current;
    }

    /**
     * Resolve a non-root path to either a file or folder node.
     * @return array<string,mixed>
     */
    private function resolveNode(string $path): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->resolveFolder('/');
        }
        $parentPath = Path::dir($path);
        $name = Path::base($path);
        $parent = $this->resolveFolder($parentPath);
        $offset = 0;
        for ($guard = 0; $guard < 100000; $guard++) {
            $data = $this->diskDirFileList((string) $parent['id'], $offset, 500, 1, false, 0);
            $dirs = is_array($data['dir_list'] ?? null) ? $data['dir_list'] : [];
            $files = is_array($data['file_list'] ?? null) ? $data['file_list'] : [];
            foreach ($dirs as $d) {
                if (is_array($d) && (string) ($d['dir_name'] ?? '') === $name) {
                    $node = $this->folderNodeFromRaw($d, (string) $parent['id']);
                    $node['parent_id'] = (string) $parent['id'];
                    $node['parent_pdir'] = (string) ($parent['pdir'] ?? '');
                    return $node;
                }
            }
            foreach ($files as $f) {
                if (is_array($f) && (string) ($f['filename'] ?? '') === $name) {
                    return $this->fileNodeFromRaw($f, (string) $parent['id'], (string) ($parent['pdir'] ?? ''));
                }
            }
            $page = count($dirs) + count($files);
            $finish = !empty($data['finish_flag']);
            if ($finish || $page === 0) {
                break;
            }
            $offset += $page;
        }
        throw new \RuntimeException('object not found');
    }

    /** @param array<string,mixed> $node */
    private function nodeToObj(array $node, string $internalPath): Obj
    {
        $isDir = ($node['type'] ?? '') === 'folder';
        $name = (string) ($node['name'] ?? Path::base($internalPath));
        if ($isDir) {
            $obj = Obj::dir($name, (int) ($node['mtime'] ?? 0), (int) ($node['ctime'] ?? 0));
        } else {
            $obj = Obj::file($name, (int) ($node['size'] ?? 0), (int) ($node['mtime'] ?? 0), (int) ($node['ctime'] ?? 0));
            if (($node['sha'] ?? '') !== '') {
                $obj->hashInfo['sha1'] = (string) $node['sha'];
            }
        }
        $obj->id = (string) ($node['id'] ?? '');
        $obj->path = $internalPath;
        $obj->provider = 'WeiYun';
        return $obj;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $folder = $this->resolveFolder($dir);
        $out = [];
        $offset = 0;
        $sort = $this->sortField();
        $reverse = $this->orderDirection === 'desc';
        for ($guard = 0; $guard < 100000; $guard++) {
            $data = $this->diskDirFileList((string) $folder['id'], $offset, 500, $sort, $reverse, 0);
            $dirs = is_array($data['dir_list'] ?? null) ? $data['dir_list'] : [];
            $files = is_array($data['file_list'] ?? null) ? $data['file_list'] : [];
            foreach ($dirs as $d) {
                if (!is_array($d)) {
                    continue;
                }
                $node = $this->folderNodeFromRaw($d, (string) $folder['id']);
                $out[] = $this->nodeToObj($node, Path::join($dir, (string) $node['name']));
            }
            foreach ($files as $f) {
                if (!is_array($f)) {
                    continue;
                }
                $node = $this->fileNodeFromRaw($f, (string) $folder['id'], (string) ($folder['pdir'] ?? ''));
                $out[] = $this->nodeToObj($node, Path::join($dir, (string) $node['name']));
            }
            $page = count($dirs) + count($files);
            $finish = !empty($data['finish_flag']);
            if ($finish || $page === 0) {
                break;
            }
            $offset += $page;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            if ($this->rootFolder === null) {
                throw new \RuntimeException('driver not initialized');
            }
            $obj = Obj::dir('root', (int) ($this->rootFolder['mtime'] ?? 0), (int) ($this->rootFolder['ctime'] ?? 0));
            $obj->id = (string) $this->rootFolder['id'];
            $obj->path = '/';
            $obj->provider = 'WeiYun';
            return $obj;
        }
        $node = $this->resolveNode($path);
        return $this->nodeToObj($node, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $node = $this->resolveNode($path);
        if (($node['type'] ?? '') !== 'file') {
            throw new \RuntimeException('not support');
        }
        $data = $this->apiRequest('weiyunQdiskClient', 'DiskFileBatchDownload', 2402, [
            'file_list' => [[
                'ppdir_key' => (string) ($node['parent_pdir'] ?? ''),
                'pdir_key' => (string) ($node['parent_id'] ?? ''),
                'file_id' => (string) $node['id'],
                'filename' => (string) $node['name'],
            ]],
            'download_type' => 0,
        ]);
        $list = is_array($data['file_list'] ?? null) ? $data['file_list'] : [];
        $first = is_array($list[0] ?? null) ? $list[0] : [];
        $url = (string) ($first['download_url'] ?? '');
        $cookie = (string) ($first['cookie_name'] ?? '') . '=' . (string) ($first['cookie_value'] ?? '');
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => ['Cookie' => $cookie],
            'contentLength' => (int) ($node['size'] ?? $file->size),
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parent = $this->resolveFolder($parentDir);
        $this->apiRequest('weiyunQdiskClient', 'DiskDirCreate', 2614, [
            'ppdir_key' => (string) ($parent['pdir'] ?? ''),
            'pdir_key' => (string) $parent['id'],
            'dir_name' => $name,
            'file_exist_option' => 2,
            'create_type' => 1,
        ]);
    }

    /** @param array<string,mixed> $node */
    private function moveNode(array $node, array $dstFolder): void
    {
        $srcParam = [
            'ppdir_key' => (string) ($node['parent_pdir'] ?? ''),
            'pdir_key' => (string) ($node['parent_id'] ?? ''),
        ];
        $param = [
            'src_ppdir_key' => $srcParam['ppdir_key'],
            'src_pdir_key' => $srcParam['pdir_key'],
            'dst_ppdir_key' => (string) ($dstFolder['pdir'] ?? ''),
            'dst_pdir_key' => (string) $dstFolder['id'],
        ];
        if (($node['type'] ?? '') === 'folder') {
            $param['dir_list'] = [[
                'ppdir_key' => $srcParam['ppdir_key'],
                'pdir_key' => $srcParam['pdir_key'],
                'dir_key' => (string) $node['id'],
                'dir_name' => (string) $node['name'],
            ]];
        } else {
            $param['file_list'] = [[
                'ppdir_key' => $srcParam['ppdir_key'],
                'pdir_key' => $srcParam['pdir_key'],
                'file_id' => (string) $node['id'],
                'filename' => (string) $node['name'],
            ]];
        }
        $this->apiRequest('weiyunQdiskClient', 'DiskDirFileBatchMove', 2618, $param);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $node = $this->resolveNode($srcPath);
        $dst = $this->resolveFolder($dstDir);
        $this->moveNode($node, $dst);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $node = $this->resolveNode($path);
        if (($node['type'] ?? '') === 'folder') {
            $this->apiRequest('weiyunQdiskClient', 'DiskDirAttrModify', 2615, [
                'ppdir_key' => (string) ($node['parent_pdir'] ?? ''),
                'pdir_key' => (string) ($node['parent_id'] ?? ''),
                'dir_key' => (string) $node['id'],
                'src_dir_name' => (string) $node['name'],
                'dst_dir_name' => $newName,
            ]);
        } else {
            $this->apiRequest('weiyunQdiskClient', 'DiskFileRename', 2605, [
                'ppdir_key' => (string) ($node['parent_pdir'] ?? ''),
                'pdir_key' => (string) ($node['parent_id'] ?? ''),
                'file_id' => (string) $node['id'],
                'src_filename' => (string) $node['name'],
                'filename' => $newName,
            ]);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $node = $this->resolveNode($path);
        if (($node['type'] ?? '') === 'folder') {
            $this->apiRequest('weiyunQdiskClient', 'DiskDirFileBatchDeleteEx', 2509, [
                'dir_list' => [[
                    'ppdir_key' => (string) ($node['parent_pdir'] ?? ''),
                    'pdir_key' => (string) ($node['parent_id'] ?? ''),
                    'dir_key' => (string) $node['id'],
                    'dir_name' => (string) $node['name'],
                ]],
            ]);
        } else {
            $this->apiRequest('weiyunQdiskClient', 'DiskDirFileBatchDeleteEx', 2509, [
                'file_list' => [[
                    'ppdir_key' => (string) ($node['parent_pdir'] ?? ''),
                    'pdir_key' => (string) ($node['parent_id'] ?? ''),
                    'file_id' => (string) $node['id'],
                    'filename' => (string) $node['name'],
                ]],
            ]);
        }
    }

    // --- SHA1 incremental state (mirrors Go's GetSha1State pre-upload hashing) ---

    /** @return array{h:array<int,int>,buf:string,len:int} */
    private static function sha1Init(): array
    {
        return ['h' => [0x67452301, 0xEFCDAB89, 0x98BADCFE, 0x10325476, 0xC3D2E1F0], 'buf' => '', 'len' => 0];
    }

    private static function rotl32(int $x, int $n): int
    {
        $x &= 0xFFFFFFFF;
        return (($x << $n) | ($x >> (32 - $n))) & 0xFFFFFFFF;
    }

    /** @param array{h:array<int,int>,buf:string,len:int} $state */
    private static function sha1Block(array &$state, string $block): void
    {
        $w = [];
        for ($i = 0; $i < 16; $i++) {
            $w[$i] = unpack('N', substr($block, $i * 4, 4))[1];
        }
        for ($i = 16; $i < 80; $i++) {
            $w[$i] = self::rotl32($w[$i - 3] ^ $w[$i - 8] ^ $w[$i - 14] ^ $w[$i - 16], 1);
        }
        [$a, $b, $c, $d, $e] = $state['h'];
        for ($i = 0; $i < 80; $i++) {
            if ($i < 20) {
                $f = ($b & $c) | ((~$b) & $d);
                $k = 0x5A827999;
            } elseif ($i < 40) {
                $f = $b ^ $c ^ $d;
                $k = 0x6ED9EBA1;
            } elseif ($i < 60) {
                $f = ($b & $c) | ($b & $d) | ($c & $d);
                $k = 0x8F1BBCDC;
            } else {
                $f = $b ^ $c ^ $d;
                $k = 0xCA62C1D6;
            }
            $temp = (self::rotl32($a, 5) + ($f & 0xFFFFFFFF) + $e + $k + $w[$i]) & 0xFFFFFFFF;
            $e = $d;
            $d = $c;
            $c = self::rotl32($b, 30);
            $b = $a;
            $a = $temp;
        }
        $h = $state['h'];
        $h[0] = ($h[0] + $a) & 0xFFFFFFFF;
        $h[1] = ($h[1] + $b) & 0xFFFFFFFF;
        $h[2] = ($h[2] + $c) & 0xFFFFFFFF;
        $h[3] = ($h[3] + $d) & 0xFFFFFFFF;
        $h[4] = ($h[4] + $e) & 0xFFFFFFFF;
        $state['h'] = $h;
    }

    /** @param array{h:array<int,int>,buf:string,len:int} $state */
    private static function sha1Update(array &$state, string $data): void
    {
        $state['len'] += strlen($data);
        $buf = $state['buf'] . $data;
        $len = strlen($buf);
        $offset = 0;
        while ($len - $offset >= 64) {
            self::sha1Block($state, substr($buf, $offset, 64));
            $offset += 64;
        }
        $state['buf'] = substr($buf, $offset);
    }

    /** Word-reversed intermediate state, matching Go GetSha1State (little-endian words). @param array{h:array<int,int>,buf:string,len:int} $state */
    private static function sha1StateBytes(array $state): string
    {
        $out = '';
        foreach ($state['h'] as $h) {
            $out .= pack('V', $h & 0xFFFFFFFF);
        }
        return $out;
    }

    /** @param array{h:array<int,int>,buf:string,len:int} $state */
    private static function sha1Digest(array $state): string
    {
        $bitLen = $state['len'] * 8;
        $buf = $state['buf'] . chr(0x80);
        while ((strlen($buf) % 64) !== 56) {
            $buf .= "\0";
        }
        $hi = intdiv($bitLen, 0x100000000);
        $lo = $bitLen & 0xFFFFFFFF;
        $buf .= pack('N', $hi) . pack('N', $lo);
        $offset = 0;
        $len = strlen($buf);
        while ($offset < $len) {
            self::sha1Block($state, substr($buf, $offset, 64));
            $offset += 64;
        }
        $out = '';
        foreach ($state['h'] as $h) {
            $out .= pack('N', $h & 0xFFFFFFFF);
        }
        return $out;
    }

    /** @return string */
    private static function readExact($fh, int $len): string
    {
        if ($len <= 0) {
            return '';
        }
        $data = '';
        while (strlen($data) < $len && !feof($fh)) {
            $chunk = fread($fh, $len - strlen($data));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        return $data;
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $folder = $this->resolveFolder($dstDir);
        $size = (int) @filesize($sourceFile);
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            $blockSize = 1048576;
            $lastBlockSize = $size;
            $checkBlockSize = 0;
            $beforeBlockSize = 0;
            if ($size > 0) {
                $lastBlockSize = $size % $blockSize;
                if ($lastBlockSize === 0) {
                    $lastBlockSize = $blockSize;
                }
                $checkBlockSize = $lastBlockSize % 128;
                if ($checkBlockSize === 0) {
                    $checkBlockSize = 128;
                }
                $beforeBlockSize = $size - $lastBlockSize;
            }
            $state = self::sha1Init();
            $blocks = [];
            for ($offset = 0; $offset < $beforeBlockSize; $offset += $blockSize) {
                $chunk = self::readExact($fh, $blockSize);
                self::sha1Update($state, $chunk);
                $blocks[] = ['sha' => bin2hex(self::sha1StateBytes($state)), 'offset' => $offset, 'size' => $blockSize];
            }
            $midLen = $lastBlockSize - $checkBlockSize;
            if ($midLen > 0) {
                $chunk = self::readExact($fh, $midLen);
                self::sha1Update($state, $chunk);
            }
            $checkSha1 = bin2hex(self::sha1StateBytes($state));
            $checkData = '';
            if ($checkBlockSize > 0) {
                $checkData = self::readExact($fh, $checkBlockSize);
                self::sha1Update($state, $checkData);
            }
            $fileHash = bin2hex(self::sha1Digest($state));
            $blocks[] = ['sha' => $fileHash, 'offset' => $beforeBlockSize, 'size' => $lastBlockSize];

            $preData = $this->apiRequest('preUpload', 'PreUpload', 247120, [
                'common_upload_req' => [
                    'ppdir_key' => (string) ($folder['pdir'] ?? ''),
                    'pdir_key' => (string) $folder['id'],
                    'file_size' => $size,
                    'filename' => $name,
                    'file_exist_option' => 1,
                    'use_mutil_channel' => true,
                ],
                'upload_scr' => 0,
                'channel_count' => 4,
                'block_size' => $blockSize,
                'check_sha' => $checkSha1,
                'check_data' => base64_encode($checkData),
                'block_info_list' => $blocks,
            ]);
            if (empty($preData['file_exist'])) {
                $channels = is_array($preData['channel_list'] ?? null) ? array_values($preData['channel_list']) : [];
                if (count($channels) < $this->uploadThread) {
                    $added = $this->apiRequest('upload', 'AddChannel', 247122, [
                        'upload_key' => (string) ($preData['upload_key'] ?? ''),
                        'ex' => (string) ($preData['ex'] ?? ''),
                        'orig_channel_count' => count($channels),
                        'dest_channel_count' => $this->uploadThread,
                        'speed' => 4303,
                    ]);
                    $newChannels = $added['channels'] ?? [];
                    if (is_array($newChannels)) {
                        foreach ($newChannels as $c) {
                            if (is_array($c)) {
                                $channels[] = $c;
                            }
                        }
                    }
                }
                foreach ($channels as $channel) {
                    if (!is_array($channel)) {
                        continue;
                    }
                    for ($guard = 0; $guard < 100000; $guard++) {
                        $offset = (int) ($channel['offset'] ?? 0);
                        $chLen = (int) ($channel['len'] ?? 0);
                        $remaining = $size - $offset;
                        $len = (int) min((float) $remaining, (float) $chLen);
                        if ($len <= 0) {
                            break;
                        }
                        fseek($fh, $offset);
                        $bytes = self::readExact($fh, $len);
                        if (strlen($bytes) < $len) {
                            throw new \RuntimeException('short read while uploading');
                        }
                        $origLen = $chLen;
                        $lastErr = null;
                        $resp = [];
                        for ($attempt = 0; $attempt < 3; $attempt++) {
                            try {
                                $resp = $this->apiRequest('upload', 'UploadPiece', 247121, [
                                    'upload_key' => (string) ($preData['upload_key'] ?? ''),
                                    'ex' => (string) ($preData['ex'] ?? ''),
                                    'channel' => $channel,
                                ], $bytes);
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
                        $newChannel = is_array($resp['channel'] ?? null) ? $resp['channel'] : $channel;
                        if ((int) ($newChannel['len'] ?? 0) === 0 && (int) ($resp['upload_state'] ?? 0) === 1) {
                            $newChannel['len'] = $origLen;
                        }
                        $channel = $newChannel;
                        if ((int) ($resp['upload_state'] ?? 0) !== 1) {
                            break;
                        }
                    }
                }
            }
        } finally {
            fclose($fh);
        }
    }

    public function details(): ?array
    {
        try {
            $info = $this->diskUserInfoGet();
            $total = (int) ($info['total_space'] ?? 0);
            $used = (int) ($info['used_space'] ?? 0);
            return ['total_space' => $total, 'used_space' => $used, 'free_space' => max(0, $total - $used)];
        } catch (\Throwable) {
            return null;
        }
    }
}
