<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/lanzou (蓝奏云).
 *
 * Supports account/cookie/url(share) modes, doupload.php operations,
 * acw_sc__v2 JavaScript challenge calculation, share-page parsing (old and
 * 2026 /fn? layout), direct link resolution and multipart upload.
 */
final class LanzouDriver extends AbstractDriver
{
    private const UA_NT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Safari/537.36 Chrome/142.0.0.0 OpenList/425.6.30';
    private const UA_BASE = 'Mozilla/5.0 (Macintosh; Apple macOS 26_1_0) AppleWebKit/537.36 (KHTML, like Gecko) Safari/537.36 Chrome/142.0.0.0 OpenList/425.6.30';

    private const RE_IS_FILE = '~class="fileinfo"|id="file"|文件描述~';
    private const RE_IS_FOLDER = '~id="infos"~';
    private const RE_NAME_FIND = '~<title>(.+?) - 蓝奏云</title>|id="filenajax">(.+?)</div>|var filename = \'(.+?)\';|<div style="font-size.+?>([^<>].+?)</div>|<div class="filethetext".+?>([^<>]+?)</div>~';
    private const RE_SIZE_FIND = '~大小\W*([0-9.]+\s*[bkm]+)~i';
    private const RE_TIME_FIND = '~\d+\s*[秒天分小][钟时]?前|[昨前]天|\d{4}-\d{2}-\d{2}~';
    private const RE_SUB_FOLDER = '~(?:folderlink|mbxfolder).+href="/(.+?)"(?:.+filename")?>(.+?)<~i';
    private const RE_DOWN_PAGE = '~<iframe.*?src="(.+?)"~';
    private const RE_FILE_ID = '~\'/ajax(?:file|m)\.php\?file=(\d+)\'~';
    private const RE_FN_DOMAIN = '~var\s+domain[12]\s*=\s*\'([^\']*(?:ajaxfile|ajaxm)\.php\?file=(\d+)[^\']*)\'~';
    private const RE_FN_SIGN = '~var\s+wp_sign\s*=\s*\'([^\']*)\'~';
    private const RE_FN_AJAXDATA = '~var\s+ajaxdata\s*=\s*\'([^\']*)\'~';
    private const RE_FIND_DATA = '~data[:\s]+(\{[^}]+\})~';
    private const RE_FIND_KV = '~\'(.+?)\':(\'?([^\' },]*)\'?)~';
    private const RE_FUNC_GLOBAL = '~^function[^{]+~ims';
    private const RE_FUNC_ALL = '~function[^{]+~is';

    private string $type = 'cookie';
    private string $account = '';
    private string $password = '';
    private string $cookie = '';
    private string $rootFolderId = '-1';
    private string $sharePassword = '';
    private string $baseUrl = 'https://pc.woozooo.com';
    private string $shareUrl = 'https://pan.lanzoui.com';
    private string $userAgent = self::UA_NT;
    private bool $repairFileInfo = false;
    private string $uid = '';
    private string $vei = '';
    /** @var array<string,array<string,mixed>> */
    private array $shareInfoCache = [];
    /** @var array<string,bool> */
    private array $repaired = [];
    /** @var array<string,string> */
    private array $pwdCache = [];

    public static function info(): array
    {
        return self::metaInfo('Lanzou');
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
        $this->type = trim((string) ($this->addition['type'] ?? 'cookie'));
        if ($this->type === '') {
            $this->type = 'cookie';
        }
        $this->account = (string) ($this->addition['account'] ?? '');
        $this->password = (string) ($this->addition['password'] ?? '');
        $this->cookie = trim((string) ($this->addition['cookie'] ?? ''));
        $root = trim((string) ($this->addition['root_folder_id'] ?? ''));
        $this->rootFolderId = $root !== '' ? $root : '';
        $this->sharePassword = (string) ($this->addition['share_password'] ?? '');
        $base = trim((string) ($this->addition['baseUrl'] ?? 'https://pc.woozooo.com'));
        $this->baseUrl = rtrim($base !== '' ? $base : 'https://pc.woozooo.com', '/');
        $share = trim((string) ($this->addition['shareUrl'] ?? 'https://pan.lanzoui.com'));
        $this->shareUrl = rtrim($share !== '' ? $share : 'https://pan.lanzoui.com', '/');
        $ua = trim((string) ($this->addition['user_agent'] ?? ''));
        $this->userAgent = $ua !== '' ? $ua : self::UA_NT;
        $this->repairFileInfo = self::toBool($this->addition['repair_file_info'] ?? false, false);

        if ($this->type === 'account') {
            $this->login();
        }
        if ($this->type === 'account' || $this->type === 'cookie') {
            if ($this->rootFolderId === '') {
                $this->rootFolderId = '-1';
            }
            [$this->vei, $this->uid] = $this->getVeiAndUid();
        }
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
                $row['status'] = (string) $this->storage['status'];
            }
            $store->updateStorage($row);
        } catch (\Throwable) {
        }
    }

    private function isCookie(): bool
    {
        return $this->type === 'cookie';
    }

    private function isAccount(): bool
    {
        return $this->type === 'account';
    }

    // ------------------------------------------------------------------
    // Helpers ported from lanzou/help.go
    // ------------------------------------------------------------------

    private static function mustParseTime(string $str): int
    {
        $str = trim($str);
        if ($str === '') {
            return time();
        }
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $str, new \DateTimeZone('+08:00'));
        if ($dt !== false) {
            return $dt->getTimestamp();
        }
        $now = time();
        if (preg_match('~([0-9.]*)\s*([\x{4e00}-\x{9fa5}]+)~u', $str, $m)) {
            $i = (int) $m[1];
            switch ($m[2]) {
                case '秒前':
                    return $now - $i;
                case '分钟前':
                    return $now - $i * 60;
                case '小时前':
                    return $now - $i * 3600;
                case '天前':
                    return $now - $i * 84600;
                case '昨天':
                    return $now - 84600;
                case '前天':
                    return $now - 84600 * 2;
            }
        }
        return $now;
    }

    private static function sizeStrToInt64(string $size): int
    {
        if (!preg_match('~([0-9.]+)\s*([bkm]+)~i', $size, $m)) {
            return 0;
        }
        $s = (float) $m[1];
        switch (strtoupper($m[2])) {
            case 'B':
                return (int) $s;
            case 'K':
                return (int) ($s * (1 << 10));
            case 'M':
                return (int) ($s * (1 << 20));
        }
        return 0;
    }

    private static function removeNotes(string $html): string
    {
        return (string) preg_replace_callback('~<!--.*?-->|[^:]//.*|/\*.*?\*/~', static function (array $m): string {
            $b = $m[0];
            if (substr($b, 1, 2) === '//') {
                return substr($b, 0, 1);
            }
            return "\n";
        }, $html);
    }

    private static function removeJSComment(string $data): string
    {
        $result = '';
        $len = strlen($data);
        $inComment = false;
        $inSingleLine = false;
        for ($i = 0; $i < $len; $i++) {
            $v = $data[$i];
            if ($inSingleLine && ($v === "\n" || $v === "\r")) {
                $inSingleLine = false;
                $result .= $v;
                continue;
            }
            if ($inComment && $v === '*' && $i + 1 < $len && $data[$i + 1] === '/') {
                $inComment = false;
                $i++;
                continue;
            }
            if ($inComment || $inSingleLine) {
                continue;
            }
            if ($v === '/' && $i + 1 < $len) {
                $next = $data[$i + 1];
                if ($next === '*') {
                    $inComment = true;
                    $i++;
                    continue;
                }
                if ($next === '/') {
                    $inSingleLine = true;
                    $i++;
                    continue;
                }
            }
            $result .= $v;
        }
        return $result;
    }

    private static function calcAcwScV2(string $htmlContent): string
    {
        if (!preg_match('~arg1=\'([0-9A-Z]+)\'~', $htmlContent, $m)) {
            throw new \RuntimeException('无法匹配到 arg1 参数');
        }
        $arg1 = $m[1];
        $mask = '3000176000856006061501533003690027800375';
        return self::hexXor(self::unbox($arg1), $mask);
    }

    private static function unbox(string $hex): string
    {
        $box = [6, 28, 34, 31, 33, 18, 30, 23, 9, 8, 19, 38, 17, 24, 0, 5, 32, 21, 10, 22, 25, 14, 15, 3, 16, 27, 13, 35, 2, 29, 11, 26, 4, 36, 1, 39, 37, 7, 20, 12];
        $len = strlen($hex);
        $newBox = str_repeat("\0", $len);
        foreach ($box as $i => $j) {
            if ($len > $j) {
                $newBox[$j] = $hex[$i];
            }
        }
        return $newBox;
    }

    private static function hexXor(string $hex1, string $hex2): string
    {
        $b1 = @hex2bin($hex1);
        if ($b1 === false) {
            throw new \RuntimeException('解码 hex1 失败');
        }
        $b2 = @hex2bin($hex2);
        if ($b2 === false) {
            throw new \RuntimeException('解码 hex2 失败');
        }
        $min = min(strlen($b1), strlen($b2));
        $out = '';
        for ($i = 0; $i < $min; $i++) {
            $out .= $b1[$i] ^ $b2[$i];
        }
        return bin2hex($out);
    }

    private static function findJSVarFunc(string $key, string $data): string
    {
        $re = '~var\s+' . preg_quote($key, '~') . '\s*=\s*[\'"]?([^\'"]*)[\'"]?\s*;~';
        if (!preg_match_all($re, $data, $m)) {
            return '';
        }
        $vals = $m[1];
        for ($i = count($vals) - 1; $i >= 0; $i--) {
            if ($vals[$i] !== '') {
                return $vals[$i];
            }
        }
        return $vals[count($vals) - 1];
    }

    /** @return array<int,array{0:int,1:int}> */
    private static function findJSFunctionIndex(string $data, bool $all): array
    {
        $re = $all ? self::RE_FUNC_ALL : self::RE_FUNC_GLOBAL;
        if (!preg_match_all($re, $data, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $indexes = [];
        $len = strlen($data);
        foreach ($m[0] as $match) {
            $start = (int) $match[1];
            $end = $start + strlen($match[0]);
            $count = 0;
            for ($i = $end; $i < $len; $i++) {
                $v = $data[$i];
                if ($v === ' ' && $count === 0) {
                    continue;
                }
                if ($v === '{') {
                    $count++;
                }
                if ($v === '}') {
                    $count--;
                }
                if ($count === 0) {
                    $indexes[] = [$start, $i + 1];
                    break;
                }
            }
        }
        return $indexes;
    }

    private static function getJSFunctionByName(string $html, string $name): string
    {
        foreach (self::findJSFunctionIndex($html, true) as [$start, $end]) {
            $chunk = substr($html, $start, $end - $start);
            if (preg_match('~function\s+' . preg_quote($name, '~') . '[()\s]+{~', $chunk)) {
                return $chunk;
            }
        }
        throw new \RuntimeException('not find ' . $name . ' function');
    }

    private static function isNumber(string $str): bool
    {
        return preg_match('/^[0-9]*$/', $str) === 1;
    }

    /** @return array<string,string> */
    private static function jsonToMap(string $data, string $html): array
    {
        $param = [];
        if (preg_match_all(self::RE_FIND_KV, $data, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL)) {
            foreach ($matches as $kv) {
                $k = (string) ($kv[1] ?? '');
                $full = (string) ($kv[2] ?? '');
                $v = (string) ($kv[3] ?? '');
                if ($v === '' || str_contains($full, "'") || self::isNumber($full)) {
                    $param[$k] = $v;
                } else {
                    $param[$k] = self::findJSVarFunc($v, $html);
                }
            }
        }
        return $param;
    }

    /** @return array<string,string> */
    private static function htmlJsonToMap(string $html): array
    {
        if (!preg_match(self::RE_FIND_DATA, $html, $m)) {
            throw new \RuntimeException('not find data');
        }
        return self::jsonToMap($m[1], $html);
    }

    /**
     * @return array{0:string,1:array<string,string>}|null
     */
    private static function parseFnPage(string $pageData): ?array
    {
        if (!preg_match(self::RE_FN_DOMAIN, $pageData, $m) || count($m) < 3) {
            return null;
        }
        if (!preg_match(self::RE_FN_SIGN, $pageData, $sign) || !preg_match(self::RE_FN_AJAXDATA, $pageData, $ajaxdata)) {
            return null;
        }
        return [$m[1], [
            'action' => 'downprocess',
            'websignkey' => $ajaxdata[1],
            'signs' => $ajaxdata[1],
            'sign' => $sign[1],
            'websign' => '2',
            'kd' => '1',
            'ves' => '1',
        ]];
    }

    private static function cookieToString(string $setCookieHeader): string
    {
        $pairs = [];
        foreach (preg_split('/\r?\n/', $setCookieHeader) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $first = trim(explode(';', $line, 2)[0]);
            if ($first !== '' && str_contains($first, '=')) {
                $pairs[] = $first;
            }
        }
        return implode(';', $pairs);
    }

    // ------------------------------------------------------------------
    // HTTP layer
    // ------------------------------------------------------------------

    /** @param array<string,string> $cookies */
    private static function mergeCookies(string $cookie, array $cookies): string
    {
        $map = [];
        foreach (explode(';', $cookie) as $part) {
            $part = trim($part);
            if ($part === '' || !str_contains($part, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $part, 2);
            $map[trim($k)] = trim($v);
        }
        foreach ($cookies as $k => $v) {
            $map[$k] = $v;
        }
        $out = [];
        foreach ($map as $k => $v) {
            $out[] = $k . '=' . $v;
        }
        return implode('; ', $out);
    }

    /**
     * @param array<string,string>|null $form
     * @param array<string|int,mixed>|null $multipart
     * @param array<string,string> $extraHeaders
     * @param array<string,string> $addCookies
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string}
     */
    private function rawRequest(
        string $method,
        string $url,
        ?array $form = null,
        ?array $multipart = null,
        bool $up = false,
        array $extraHeaders = [],
        array $addCookies = [],
        ?string $cookieOverride = null,
        bool $follow = true
    ): array {
        $vs = '';
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $headers = array_merge([
                'Referer' => 'https://pc.woozooo.com',
                'User-Agent' => $this->userAgent,
            ], $extraHeaders);
            if ($cookieOverride !== null) {
                $cookie = $cookieOverride;
            } elseif (str_contains($url, '/file/')) {
                $cookie = $this->cookie;
                if ($cookie !== '') {
                    $cookie .= '; ';
                }
                $cookie .= 'down_ip=1';
            } elseif ($this->cookie !== '') {
                $cookie = $this->cookie;
            } else {
                $cookie = '';
            }
            if ($addCookies !== []) {
                $cookie = self::mergeCookies($cookie, $addCookies);
            }
            if ($vs !== '') {
                $cookie = self::mergeCookies($cookie, ['acw_sc__v2' => $vs]);
            }
            if ($cookie !== '') {
                $headers['Cookie'] = $cookie;
            }
            $options = ['timeout' => $up ? 120 : 30, 'follow' => $follow];
            $body = null;
            if ($multipart !== null) {
                $body = $multipart;
                $options['form'] = true;
            } elseif ($form !== null) {
                $body = $form;
                $options['form_urlencoded'] = true;
            }
            $res = Http::request($method, $url, $body, $headers, $options);
            $bodyStr = (string) $res['body'];
            if (str_contains($bodyStr, 'acw_sc__v2')) {
                $vs = self::calcAcwScV2($bodyStr);
                continue;
            }
            return $res;
        }
        throw new \RuntimeException('acw_sc__v2 validation error');
    }

    /** @param array<string,string> $query */
    private function httpGet(string $url, array $query = []): string
    {
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        return $this->rawRequest('GET', $url)['body'];
    }

    /**
     * @param array<string,string>|null $form
     * @param array<string|int,mixed>|null $multipart
     * @param array<string,string> $addCookies
     * @return array<string,mixed>
     */
    private function doPostRaw(
        string $url,
        ?array $form,
        bool $up = false,
        ?string $cookieOverride = null,
        array $addCookies = [],
        ?array $multipart = null
    ): array {
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $res = $this->rawRequest('POST', $url, $form, $multipart, $up, [], $addCookies, $cookieOverride);
            $body = (string) $res['body'];
            $json = json_decode($body, true);
            $json = is_array($json) ? $json : [];
            $zt = (int) ($json['zt'] ?? 0);
            if ($zt === 4) {
                if ($attempt < 3) {
                    usleep(1000000);
                    continue;
                }
                return $json;
            }
            if ($zt === 1 || $zt === 2) {
                return $json;
            }
            if ($zt === 9) {
                throw new \RuntimeException('cookie expiration', 401);
            }
            $info = (string) ($json['inf'] ?? ($json['info'] ?? ''));
            throw new \RuntimeException($info !== '' ? $info : substr($body, 0, 200));
        }
        throw new \RuntimeException('request failed');
    }

    /**
     * @param array<string,string>|null $form
     * @return array<string,mixed>
     */
    private function post(string $url, ?array $form = null): array
    {
        try {
            return $this->doPostRaw($url, $form);
        } catch (\RuntimeException $e) {
            if ($e->getCode() === 401 && $this->isAccount()) {
                try {
                    $this->login();
                } catch (\Throwable $loginErr) {
                    $this->storage['status'] = $e->getMessage() . "\n" . $loginErr->getMessage();
                    $this->persist();
                    throw new \RuntimeException($this->storage['status'], 0, $loginErr);
                }
                return $this->doPostRaw($url, $form);
            }
            throw $e;
        }
    }

    /**
     * @param array<string,string> $form
     * @return array<string,mixed>
     */
    private function doupload(array $form): array
    {
        $url = $this->baseUrl . '/doupload.php?' . http_build_query(['uid' => $this->uid, 'vei' => $this->vei]);
        return $this->post($url, $form);
    }

    private function login(): string
    {
        $vs = '';
        for ($retry = 0; $retry < 3; $retry++) {
            $headers = ['User-Agent' => self::UA_BASE];
            if ($vs !== '') {
                $headers['Cookie'] = 'acw_sc__v2=' . $vs;
            }
            $res = Http::request('POST', 'https://up.woozooo.com/mlogin.php', [
                'task' => '3',
                'uid' => $this->account,
                'pwd' => $this->password,
                'setSessionId' => '',
                'setSig' => '',
                'setScene' => '',
                'setTocen' => '',
                'formhash' => '',
            ], $headers, ['form_urlencoded' => true, 'follow' => false, 'timeout' => 30]);
            $body = (string) $res['body'];
            if (str_contains($body, 'acw_sc__v2')) {
                $vs = self::calcAcwScV2($body);
                continue;
            }
            $json = json_decode($body, true);
            $zt = is_array($json) ? (int) ($json['zt'] ?? 0) : 0;
            if ($zt !== 1) {
                throw new \RuntimeException('login err: ' . $body);
            }
            $this->cookie = self::cookieToString((string) ($res['headers']['set-cookie'] ?? ''));
            $this->addition['cookie'] = $this->cookie;
            $this->persist();
            return $this->cookie;
        }
        throw new \RuntimeException('acw_sc__v2 validation error');
    }

    private function getVeiAndUid(): array
    {
        $body = $this->httpGet('https://pc.woozooo.com/mydisk.php', ['item' => 'files', 'action' => 'index']);
        if (!preg_match('~uid=([^\'"&;]+)~', $body, $m)) {
            throw new \RuntimeException('uid variable not find');
        }
        $uid = $m[1];
        $html = self::removeNotes($body);
        $data = self::htmlJsonToMap($html);
        $vei = (string) ($data['vei'] ?? '');
        return [$vei, $uid];
    }

    // ------------------------------------------------------------------
    // Cookie/account operations
    // ------------------------------------------------------------------

    private function mapFileOrFolder(array $f, string $path = ''): Obj
    {
        $isDir = (string) ($f['fol_id'] ?? '') !== '';
        $name = $isDir ? (string) ($f['name'] ?? '') : (string) ($f['name_all'] ?? '');
        $id = $isDir ? (string) ($f['fol_id'] ?? '') : (string) ($f['id'] ?? '');
        $obj = $isDir
            ? Obj::dir($name, self::mustParseTime((string) ($f['time'] ?? '')))
            : Obj::file($name, self::sizeStrToInt64((string) ($f['size'] ?? '')), self::mustParseTime((string) ($f['time'] ?? '')));
        $obj->id = $id;
        $obj->path = $path;
        $obj->provider = 'Lanzou';
        return $obj;
    }

    /** @return array<int,array<string,mixed>> */
    private function getFolders(string $folderId): array
    {
        $resp = $this->doupload(['task' => '47', 'folder_id' => $folderId]);
        $text = $resp['text'] ?? [];
        return is_array($text) ? array_values(array_filter($text, 'is_array')) : [];
    }

    /** @return array<int,array<string,mixed>> */
    private function getAccountFiles(string $folderId): array
    {
        $files = [];
        for ($pg = 1; $pg < 10000; $pg++) {
            $resp = $this->doupload(['task' => '5', 'folder_id' => $folderId, 'pg' => (string) $pg]);
            $text = $resp['text'] ?? [];
            if (!is_array($text) || count($text) === 0) {
                break;
            }
            foreach ($text as $f) {
                if (is_array($f)) {
                    $files[] = $f;
                }
            }
        }
        return $files;
    }

    /** @return array<int,Obj> */
    private function getAllFiles(string $folderId): array
    {
        $out = [];
        foreach ($this->getFolders($folderId) as $folder) {
            $out[] = $this->mapFileOrFolder($folder);
        }
        foreach ($this->getAccountFiles($folderId) as $file) {
            $out[] = $this->mapFileOrFolder($file);
        }
        return $out;
    }

    private function getFileShareUrlByID(string $fileID): array
    {
        $resp = $this->doupload(['task' => '22', 'file_id' => $fileID]);
        return is_array($resp['info'] ?? null) ? $resp['info'] : [];
    }

    // ------------------------------------------------------------------
    // Share URL operations
    // ------------------------------------------------------------------

    private function getShareUrlHtml(string $shareID): string
    {
        $vs = '';
        for ($i = 0; $i < 3; $i++) {
            $add = $vs !== '' ? ['acw_sc__v2' => $vs] : [];
            $res = $this->rawRequest('GET', $this->shareUrl . '/' . $shareID, null, null, false, [], $add);
            $data = self::removeNotes((string) $res['body']);
            if (str_contains($data, '取消分享')) {
                throw new \RuntimeException('file sharing cancellation');
            }
            if (str_contains($data, '文件不存在')) {
                throw new \RuntimeException('file does not exist');
            }
            if (str_contains($data, 'acw_sc__v2')) {
                $vs = self::calcAcwScV2($data);
                continue;
            }
            return $data;
        }
        throw new \RuntimeException('acw_sc__v2 validation error');
    }

    /**
     * @return array<string,mixed>
     */
    private function getFilesByShareUrl(string $shareID, string $pwd, ?string $sharePageData = null): array
    {
        if ($sharePageData === null) {
            $sharePageData = $this->getShareUrlHtml($shareID);
        }
        $pageData = self::removeJSComment(self::removeNotes($sharePageData));
        $file = [
            'id' => $shareID,
            'name_all' => '',
            'size' => '',
            'time' => '',
            'url' => '',
            'pwd' => $pwd,
            'is_folder' => false,
        ];
        $baseUrl = '';
        $downloadUrl = '';
        if (str_contains($pageData, 'pwdload') || str_contains($pageData, 'passwddiv')) {
            $func = self::getJSFunctionByName($pageData, 'down_p');
            $param = self::htmlJsonToMap($func);
            $param['p'] = $pwd;
            if (!preg_match(self::RE_FILE_ID, $func, $m)) {
                throw new \RuntimeException('not find file id');
            }
            $ajaxPath = substr($m[0], 1, -1);
            $ajaxUrl = $this->shareUrl . $ajaxPath;
            $resp = $this->post($ajaxUrl, $param);
            $file['name_all'] = (string) ($resp['inf'] ?? '');
            $file['pwd'] = $pwd;
            $baseUrl = (string) ($resp['dom'] ?? '') . '/file';
            $downloadUrl = $baseUrl . '/' . (string) ($resp['url'] ?? '');
        } else {
            if (!preg_match(self::RE_DOWN_PAGE, $pageData, $m) || count($m) < 2) {
                throw new \RuntimeException('not find file page param');
            }
            $next = $this->rawRequest('GET', $this->shareUrl . $m[1])['body'];
            $nextPageData = self::removeNotes((string) $next);
            $resp = null;
            if (preg_match(self::RE_FILE_ID, $nextPageData, $m2)) {
                $param = self::htmlJsonToMap($nextPageData);
                $ajaxUrl = $this->shareUrl . substr($m2[0], 1, -1);
                $resp = $this->post($ajaxUrl, $param);
            } else {
                $fn = self::parseFnPage($nextPageData);
                if ($fn === null) {
                    throw new \RuntimeException('not find file id');
                }
                $resp = $this->post($fn[0], $fn[1]);
            }
            $baseUrl = (string) ($resp['dom'] ?? '') . '/file';
            $downloadUrl = $baseUrl . '/' . (string) ($resp['url'] ?? '');
            if (preg_match(self::RE_NAME_FIND, $pageData, $names)) {
                for ($i = 1; $i < count($names); $i++) {
                    if (($names[$i] ?? '') !== '') {
                        $file['name_all'] = $names[$i];
                        break;
                    }
                }
            }
        }
        if (preg_match(self::RE_SIZE_FIND, $pageData, $sm)) {
            $file['size'] = $sm[1];
        }
        $file['id'] = $shareID;
        if (preg_match(self::RE_TIME_FIND, $pageData, $tm)) {
            $file['time'] = $tm[0];
        }

        // Redirect to get the real download link.
        $vs = '';
        $res = null;
        $bodyStr = '';
        for ($i = 0; $i < 3; $i++) {
            $cookie = 'down_ip=1';
            if ($vs !== '') {
                $cookie .= '; acw_sc__v2=' . $vs;
            }
            try {
                $res = Http::request('GET', $downloadUrl, null, [
                    'accept-language' => 'zh-CN,zh;q=0.9,en;q=0.8,en-GB;q=0.7,en-US;q=0.6',
                    'Referer' => $baseUrl,
                    'User-Agent' => self::UA_BASE,
                    'Cookie' => $cookie,
                ], ['follow' => false, 'timeout' => 30]);
            } catch (\Throwable $e) {
                throw new \RuntimeException($e->getMessage(), 0, $e);
            }
            if ((int) $res['status'] === 302) {
                break;
            }
            $bodyStr = (string) $res['body'];
            if (str_contains($bodyStr, 'acw_sc__v2')) {
                $vs = self::calcAcwScV2($bodyStr);
                continue;
            }
            break;
        }
        if ($res === null) {
            throw new \RuntimeException('download request failed');
        }
        $file['url'] = (string) ($res['headers']['location'] ?? '');
        if ((int) $res['status'] !== 302) {
            $param = self::htmlJsonToMap($bodyStr);
            $param['el'] = '2';
            sleep(2);
            $data = null;
            for ($i = 0; $i < 3; $i++) {
                $add = $vs !== '' ? ['acw_sc__v2' => $vs] : [];
                try {
                    $respJson = $this->doPostRaw($baseUrl . '/ajax.php', $param, false, 'down_ip=1', $add);
                } catch (\Throwable $e) {
                    throw new \RuntimeException($e->getMessage(), 0, $e);
                }
                $data = $respJson;
                break;
            }
            $file['url'] = (string) ($data['url'] ?? '');
        }
        return $file;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function getFolderByShareUrl(string $pwd, string $sharePageData): array
    {
        $from = self::htmlJsonToMap($sharePageData);
        $files = [];
        if (preg_match_all(self::RE_SUB_FOLDER, $sharePageData, $folders, PREG_SET_ORDER)) {
            foreach ($folders as $folder) {
                if (count($folder) === 3) {
                    $files[] = [
                        'id' => $folder[1],
                        'name_all' => $folder[2],
                        'is_folder' => true,
                        'pwd' => '',
                        'size' => '',
                        'time' => '',
                    ];
                }
            }
        }
        $from['pwd'] = $pwd;
        for ($page = 1; $page < 10000; $page++) {
            $from['pg'] = (string) $page;
            $resp = $this->post($this->shareUrl . '/filemoreajax.php', $from);
            $text = $resp['text'] ?? [];
            if (!is_array($text)) {
                break;
            }
            if (count($text) === 0) {
                break;
            }
            foreach ($text as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $item['pwd'] = $pwd;
                $item['is_folder'] = false;
                $files[] = $item;
            }
            sleep(1);
        }
        return $files;
    }

    /** @return array<int,array<string,mixed>> */
    private function getFileOrFolderByShareUrl(string $shareID, string $pwd): array
    {
        $pageData = $this->getShareUrlHtml($shareID);
        if (!preg_match(self::RE_IS_FILE, $pageData)) {
            return $this->getFolderByShareUrl($pwd, $pageData);
        }
        return [$this->getFilesByShareUrl($shareID, $pwd, $pageData)];
    }

    private function mapShareFile(array $f, string $path = ''): Obj
    {
        $isDir = (bool) ($f['is_folder'] ?? false);
        $name = (string) ($f['name_all'] ?? '');
        $id = (string) ($f['id'] ?? '');
        $modified = self::mustParseTime((string) ($f['time'] ?? ''));
        $obj = $isDir ? Obj::dir($name, $modified) : Obj::file($name, self::sizeStrToInt64((string) ($f['size'] ?? '')), $modified);
        $obj->id = $id;
        $obj->path = $path;
        $obj->provider = 'Lanzou';
        $pwd = (string) ($f['pwd'] ?? '');
        $this->pwdCache[$id] = $pwd;
        return $obj;
    }

    /** @return array<int,Obj> */
    private function listById(string $id): array
    {
        if ($this->isCookie() || $this->isAccount()) {
            return $this->getAllFiles($id);
        }
        $files = $this->getFileOrFolderByShareUrl($id, $this->sharePassword);
        $out = [];
        foreach ($files as $f) {
            $out[] = $this->mapShareFile($f);
        }
        return $out;
    }

    private function resolveId(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootFolderId;
        }
        $current = $this->rootFolderId;
        foreach (explode('/', trim($path, '/')) as $seg) {
            $found = null;
            foreach ($this->listById($current) as $obj) {
                if ($obj->name === $seg) {
                    $found = $obj;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $current = $found->id;
        }
        return $current;
    }

    private function resolveObj(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootFolderId;
            $obj->path = '/';
            $obj->provider = 'Lanzou';
            return $obj;
        }
        $segments = explode('/', trim($path, '/'));
        $parentPath = '/';
        $currentId = $this->rootFolderId;
        $obj = null;
        foreach ($segments as $i => $seg) {
            $found = null;
            foreach ($this->listById($currentId) as $item) {
                if ($item->name === $seg) {
                    $found = $item;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $newPath = Path::join($parentPath, $seg);
            $found->path = $newPath;
            $obj = $found;
            if ($i < count($segments) - 1) {
                if (!$found->isDir) {
                    throw new \RuntimeException('object not found');
                }
                $currentId = $found->id;
                $parentPath = $newPath;
            }
        }
        return $obj ?? throw new \RuntimeException('object not found');
    }

    private function getFileRealInfo(string $downURL): ?array
    {
        try {
            $res = Http::request('HEAD', $downURL, null, [], ['timeout' => 30, 'follow' => true]);
        } catch (\Throwable) {
            return null;
        }
        $size = (int) ($res['headers']['content-length'] ?? 0);
        $lm = (string) ($res['headers']['last-modified'] ?? '');
        $ts = $lm !== '' ? strtotime($lm) : false;
        return [$size, $ts === false ? 0 : $ts];
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $id = $dir === '/' ? $this->rootFolderId : $this->resolveId($dir);
        $out = [];
        foreach ($this->listById($id) as $obj) {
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
        $id = $file->id !== '' ? $file->id : $this->resolveId($path);
        if ($this->isCookie() || $this->isAccount()) {
            $share = $this->shareInfoCache[$id] ?? null;
            if ($share === null) {
                $share = $this->getFileShareUrlByID($id);
                $this->shareInfoCache[$id] = $share;
            }
            $fid = (string) ($share['f_id'] ?? '');
            $pwd = (string) ($share['pwd'] ?? '');
            if ($fid === '') {
                throw new \RuntimeException('not find file share id');
            }
            $dfile = $this->getFilesByShareUrl($fid, $pwd);
        } else {
            $pwd = $this->pwdCache[$id] ?? $this->sharePassword;
            $dfile = $this->getFilesByShareUrl($id, $pwd);
        }
        if ($this->repairFileInfo && !isset($this->repaired[$id])) {
            $info = $this->getFileRealInfo((string) ($dfile['url'] ?? ''));
            if ($info !== null) {
                $file->size = $info[0];
                if ($info[1] > 0) {
                    $file->modified = $info[1];
                }
                $this->repaired[$id] = true;
            }
        }
        $url = (string) ($dfile['url'] ?? '');
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => ['User-Agent' => $this->userAgent],
            'contentLength' => $file->size,
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        if (!$this->isCookie() && !$this->isAccount()) {
            throw new \RuntimeException('not support');
        }
        $parentId = $this->resolveId($parentDir);
        $this->doupload([
            'task' => '2',
            'parent_id' => $parentId,
            'folder_name' => $name,
            'folder_description' => '',
        ]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        if (!$this->isCookie() && !$this->isAccount()) {
            throw new \RuntimeException('not support');
        }
        $src = $this->resolveObj($srcPath);
        if ($src->isDir) {
            throw new \RuntimeException('not support');
        }
        $dstId = $this->resolveId($dstDir);
        $this->doupload([
            'task' => '20',
            'folder_id' => $dstId,
            'file_id' => $src->id,
        ]);
        $base = Path::base(Path::fixAndClean('/' . ltrim($srcPath, '/')));
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        if (!$this->isCookie() && !$this->isAccount()) {
            throw new \RuntimeException('not support');
        }
        $src = $this->resolveObj($path);
        if ($src->isDir) {
            throw new \RuntimeException('not support');
        }
        $this->doupload([
            'task' => '46',
            'file_id' => $src->id,
            'file_name' => $newName,
            'type' => '2',
        ]);
    }

    public function remove(string $path, bool $isDir): void
    {
        if (!$this->isCookie() && !$this->isAccount()) {
            throw new \RuntimeException('not support');
        }
        $obj = $this->resolveObj($path);
        if ($obj->isDir) {
            $this->doupload(['task' => '3', 'folder_id' => $obj->id]);
        } else {
            $this->doupload(['task' => '6', 'file_id' => $obj->id]);
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not support');
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        if (!$this->isCookie() && !$this->isAccount()) {
            throw new \RuntimeException('not support');
        }
        $dstId = $this->resolveId($dstDir);
        $mime = self::detectMime($sourceFile);
        $multipart = [
            'task' => '1',
            'vie' => '2',
            've' => '2',
            'id' => 'WU_FILE_0',
            'name' => $name,
            'folder_id_bb_n' => $dstId,
            'upload_file' => new \CURLFile($sourceFile, $mime, $name),
        ];
        $resp = $this->doPostRaw($this->baseUrl . '/html5up.php', null, true, null, [], $multipart);
        $text = $resp['text'] ?? [];
        if (!is_array($text) || count($text) === 0) {
            throw new \RuntimeException('upload failed');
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
