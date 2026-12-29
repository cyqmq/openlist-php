<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/netease_music: NetEase Cloud Music cloud-disk driver.
 *
 * Implements weapi / eapi / linuxapi request signing, RSA+AES crypto, song list
 * and lyric lookup, download links, deletion and cloud upload.
 *
 * Simplifications:
 *  - Lyrics are served directly as a stream (upstream redirects non-parsed
 *    requests through the server's signed proxy URL).
 *  - Audio tag reading only handles ID3v2 TIT2/TPE1/TALB; otherwise filename
 *    and default album/artist strings are used.
 *  - Uploads keep source file contents in memory while posting.
 */
final class NeteaseMusicDriver extends AbstractDriver
{
    private const LINUXAPI_KEY = 'rFgB&h%2?^eDg:Q';
    private const EAPI_KEY = 'e82ckenh8dichen8';
    private const IV = '0102030405060708';
    private const PRESET_KEY = '0CoJUm6Qyw8W8jud';
    private const PUBLIC_KEY = "-----BEGIN PUBLIC KEY-----\n"
        . "MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQDgtQn2JZ34ZC28NWYpAUd98iZ37BUrX/aKzmFbt7clFSs6sXqHauqKWqdtLkF2KexO40H1YTX8z2lSgBBOAxLsvaklV8k4cBFK9snQXE9/DDaFt6Rr7iVZMldczhC0JNgTz+SHXT6CBHuX3e9SdB1Ua44oncaTWz7OBGLbCiK45wIDAQAB\n"
        . "-----END PUBLIC KEY-----";
    private const STD_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    private string $cookie = '';
    private int $songLimit = 200;
    private string $csrfToken = '';
    private string $musicU = '';
    /** @var array<string,array<string,mixed>> */
    private array $fileMapByName = [];
    /** @var array<string,string> */
    private array $lyricCache = [];

    public static function info(): array
    {
        return self::metaInfo('NeteaseMusic');
    }

    private function getCookieValue(string $name): string
    {
        if (preg_match('/' . preg_quote($name, '/') . '=([^(;|$]+)/', $this->cookie, $m)) {
            return $m[1];
        }
        return '';
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->cookie = (string) ($this->addition['cookie'] ?? '');
        $limit = (int) ($this->addition['song_limit'] ?? 200);
        $this->songLimit = $limit > 0 ? $limit : 200;
        $this->csrfToken = $this->getCookieValue('__csrf');
        $this->musicU = $this->getCookieValue('MUSIC_U');
        if ($this->csrfToken === '' || $this->musicU === '') {
            throw new \RuntimeException('empty token');
        }
    }

    // ------------------------------------------------------------------
    // Crypto
    // ------------------------------------------------------------------

    private static function aesKeyPending(string $key): string
    {
        $k = strlen($key);
        if ($k <= 16) {
            return str_pad($key, 16, "\0");
        }
        if ($k <= 24) {
            return str_pad($key, 24, "\0");
        }
        if ($k <= 32) {
            return str_pad($key, 32, "\0");
        }
        return substr($key, 0, 32);
    }

    private static function aesCbcEncrypt(string $src, string $key, string $iv): string
    {
        $key = self::aesKeyPending($key);
        $bits = strlen($key) * 8;
        $enc = openssl_encrypt($src, 'aes-' . $bits . '-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($enc === false) {
            throw new \RuntimeException('aes-cbc encrypt failed');
        }
        return $enc;
    }

    private static function aesEcbEncrypt(string $src, string $key): string
    {
        $key = self::aesKeyPending($key);
        $bits = strlen($key) * 8;
        $enc = openssl_encrypt($src, 'aes-' . $bits . '-ecb', $key, OPENSSL_RAW_DATA, '');
        if ($enc === false) {
            throw new \RuntimeException('aes-ecb encrypt failed');
        }
        return $enc;
    }

    private static function rsaEncrypt(string $secretKey, string $pem): string
    {
        $pub = openssl_pkey_get_public($pem);
        if ($pub === false) {
            throw new \RuntimeException('invalid netease public key');
        }
        // Go implementation: 128-byte buffer with 112 leading zero bytes + 16-byte key,
        // then raw RSA public operation (no padding), strip leading zeros on hex.
        $block = str_repeat("\0", 112) . $secretKey;
        $out = '';
        if (!openssl_public_encrypt($block, $out, $pub, OPENSSL_NO_PADDING)) {
            throw new \RuntimeException('rsa encrypt failed');
        }
        $out = ltrim($out, "\0");
        return $out === '' ? '0' : bin2hex($out);
    }

    /** @param array<string,mixed> $data @return array<string,string> */
    private static function weapi(array $data): array
    {
        $text = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $key = '';
        for ($i = 0; $i < 16; $i++) {
            $key .= self::STD_CHARS[random_int(0, 61)];
        }
        $reversed = strrev($key);
        $params = base64_encode(self::aesCbcEncrypt($text, self::PRESET_KEY, self::IV));
        $params = base64_encode(self::aesCbcEncrypt($params, $reversed, self::IV));
        return [
            'params' => $params,
            'encSecKey' => self::rsaEncrypt($key, self::PUBLIC_KEY),
        ];
    }

    /** @param array<string,mixed> $data @return array<string,string> */
    private static function eapi(string $url, array $data): array
    {
        $text = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $msg = 'nobody' . $url . 'use' . $text . 'md5forencrypt';
        $digest = md5($msg);
        $params = $url . '-36cd479b6b5-' . $text . '-36cd479b6b5-' . $digest;
        return ['params' => bin2hex(self::aesEcbEncrypt($params, self::EAPI_KEY))];
    }

    /** @param array<string,mixed> $data @return array<string,string> */
    private static function linuxapi(array $data): array
    {
        $text = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return ['eparams' => strtoupper(bin2hex(self::aesEcbEncrypt($text, self::LINUXAPI_KEY)))];
    }

    /** @return array<string,string> */
    private function characteristic(): array
    {
        $now = time();
        return [
            'osver' => '',
            'deviceId' => '',
            'mobilename' => '',
            'appver' => '6.1.1',
            'versioncode' => '140',
            'buildver' => (string) $now,
            'resolution' => '1920x1080',
            'os' => 'android',
            'channel' => '',
            'requestId' => (string) ($now * 1000 + random_int(0, 999)),
            'MUSIC_U' => $this->musicU,
        ];
    }

    // ------------------------------------------------------------------
    // HTTP request layer
    // ------------------------------------------------------------------

    /**
     * @param array{crypto?:string,data?:array<string,mixed>,cookies?:array<string,string>,headers?:array<string,string>,stream_file?:string} $opt
     */
    private function request(string $url, string $method, array $opt = []): string
    {
        $data = $opt['data'] ?? [];
        $extraCookies = $opt['cookies'] ?? [];
        $hdrs = $opt['headers'] ?? [];
        $streamFile = $opt['stream_file'] ?? null;
        $crypto = $opt['crypto'] ?? '';
        $origUrl = $url;

        if ($crypto === 'weapi') {
            $data = self::weapi($data);
            $url = preg_replace('#/\w*api/#', '/weapi/', $url) ?? $url;
        } elseif ($crypto === 'eapi') {
            $ch = $this->characteristic();
            foreach ($ch as $k => $v) {
                $extraCookies[$k] = $v;
            }
            $merged = $data;
            $merged['header'] = $ch;
            $data = self::eapi($origUrl, $merged);
            $url = preg_replace('#/\w*api/#', '/eapi/', $url) ?? $url;
        } elseif ($crypto === 'linuxapi') {
            $method = strtoupper($method);
            $data = self::linuxapi([
                'url' => preg_replace('#/\w*api/#', '/api/', $url) ?? $url,
                'method' => $method,
                'params' => $data,
            ]);
            $hdrs['User-Agent'] = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/60.0.3112.90 Safari/537.36';
            $url = 'https://music.163.com/api/linux/forward';
        }

        $cookie = $this->cookie;
        foreach ($extraCookies as $k => $v) {
            $cookie .= ($cookie === '' ? '' : '; ') . $k . '=' . (string) $v;
        }
        $headerLines = ['Cookie: ' . $cookie];
        if (str_contains($url, 'music.163.com')) {
            $headerLines[] = 'Referer: https://music.163.com';
        }
        foreach ($hdrs as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }

        $method = strtoupper($method);
        if ($method === 'POST') {
            if ($streamFile !== null) {
                $body = file_get_contents($streamFile);
                if ($body === false) {
                    throw new \RuntimeException('failed to read upload file');
                }
                $res = \OpenList\Support\Http::request('POST', $url, $body, $headerLines, ['timeout' => 0, 'json' => false]);
                return $res['body'];
            }
            $form = [];
            foreach ($data as $k => $v) {
                $form[(string) $k] = is_scalar($v) ? (string) $v : (string) json_encode($v);
            }
            $res = \OpenList\Support\Http::request('POST', $url, $form, $headerLines, ['form_urlencoded' => true, 'timeout' => 60]);
            return $res['body'];
        }
        if ($method === 'GET') {
            $res = \OpenList\Support\Http::request('GET', $url, null, $headerLines, ['timeout' => 60]);
            return $res['body'];
        }
        throw new \RuntimeException('not implement');
    }

    private static function scalarString(mixed $v): string
    {
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        return '';
    }

    private static function toBoolValue(mixed $v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return $v != 0;
        }
        if (is_string($v)) {
            return in_array(strtolower($v), ['1', 'true', 'yes'], true);
        }
        return false;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    /** @return array<int,Obj> */
    private function getSongObjs(): array
    {
        $body = $this->request('https://music.163.com/weapi/v1/cloud/get', 'POST', [
            'crypto' => 'weapi',
            'data' => ['limit' => (string) $this->songLimit, 'offset' => '0'],
            'cookies' => ['os' => 'pc'],
        ]);
        $json = json_decode($body, true);
        if (!is_array($json)) {
            throw new \RuntimeException('invalid song list response');
        }
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $this->fileMapByName = [];
        $files = [];
        foreach ($data as $f) {
            if (!is_array($f)) {
                continue;
            }
            $name = (string) ($f['fileName'] ?? '');
            if ($name === '') {
                continue;
            }
            $size = (int) ($f['fileSize'] ?? 0);
            $songId = (string) ($f['songId'] ?? '');
            $addTime = (int) ($f['addTime'] ?? 0);
            $modified = $addTime > 100000000000 ? intdiv($addTime, 1000) : $addTime;
            $thumb = (string) ($f['simpleSong']['al']['picUrl'] ?? '');
            $obj = Obj::file($name, $size, $modified, 0);
            $obj->id = $songId;
            $obj->thumb = $thumb;
            $obj->path = Path::join('/', $name);
            $obj->provider = 'NeteaseMusic';
            $this->fileMapByName[$name] = [
                'type' => 'song',
                'id' => $songId,
                'name' => $name,
                'size' => $size,
                'modified' => $modified,
                'thumb' => $thumb,
                'path' => Path::join('/', $name),
            ];
            $files[] = $obj;
            $lrcName = explode('.', $name)[0] . '.lrc';
            $this->fileMapByName[$lrcName] = [
                'type' => 'lrc',
                'id' => $songId,
                'name' => $lrcName,
                'size' => 0,
                'modified' => 0,
                'thumb' => '',
                'path' => Path::join('/', $lrcName),
            ];
        }
        return $files;
    }

    private function ensureSongMap(): void
    {
        if ($this->fileMapByName === []) {
            $this->getSongObjs();
        }
    }

    private function getLyricObj(string $name, array $entry): Obj
    {
        $body = $this->request('https://music.163.com/api/song/lyric?_nmclfl=1', 'POST', [
            'data' => [
                'id' => (string) $entry['id'],
                'tv' => '-1',
                'lv' => '-1',
                'rv' => '-1',
                'kv' => '-1',
            ],
            'cookies' => ['os' => 'ios'],
        ]);
        $json = json_decode($body, true);
        $lyric = '';
        if (is_array($json)) {
            $lyric = (string) ($json['lrc']['lyric'] ?? '');
        }
        $this->lyricCache[$name] = $lyric;
        $obj = Obj::file((string) $entry['name'], strlen($lyric), 0, 0);
        $obj->id = (string) $entry['id'];
        $obj->path = (string) $entry['path'];
        $obj->provider = 'NeteaseMusic';
        return $obj;
    }

    private function entryName(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $trim = trim($path, '/');
        if ($trim === '') {
            return '';
        }
        $parts = explode('/', $trim);
        return $parts[0];
    }

    public function list(string $dir): array
    {
        return $this->getSongObjs();
    }

    public function get(string $path): Obj
    {
        $clean = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($clean === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->path = '/';
            $obj->provider = 'NeteaseMusic';
            return $obj;
        }
        $name = $this->entryName($path);
        if ($name === '') {
            throw new \RuntimeException('object not found');
        }
        $this->ensureSongMap();
        if (str_ends_with($name, '.lrc')) {
            $entry = $this->fileMapByName[$name] ?? null;
            if ($entry === null) {
                throw new \RuntimeException('object not found');
            }
            if (isset($this->lyricCache[$name])) {
                $obj = Obj::file($name, strlen($this->lyricCache[$name]), 0, 0);
                $obj->id = (string) $entry['id'];
                $obj->path = Path::fixAndClean('/' . ltrim($path, '/'));
                $obj->provider = 'NeteaseMusic';
                return $obj;
            }
            return $this->getLyricObj($name, $entry);
        }
        $entry = $this->fileMapByName[$name] ?? null;
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        $obj = Obj::file((string) $entry['name'], (int) $entry['size'], (int) $entry['modified'], 0);
        $obj->id = (string) $entry['id'];
        $obj->thumb = (string) ($entry['thumb'] ?? '');
        $obj->path = Path::fixAndClean('/' . ltrim($path, '/'));
        $obj->provider = 'NeteaseMusic';
        return $obj;
    }

    private function getSongLink(Obj $file): array
    {
        $body = $this->request('https://music.163.com/api/song/enhance/player/url', 'POST', [
            'crypto' => 'linuxapi',
            'data' => [
                'ids' => '[' . $file->id . ']',
                'br' => '999000',
            ],
            'cookies' => ['os' => 'pc'],
        ]);
        $json = json_decode($body, true);
        if (!is_array($json) || !is_array($json['data'] ?? null) || count($json['data']) < 1) {
            throw new \RuntimeException('object not found');
        }
        $url = (string) ($json['data'][0]['url'] ?? '');
        return ['kind' => 'redirect', 'url' => $url];
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $name = $this->entryName($path);
        if ($name === '') {
            $name = $file->name;
        }
        if (str_ends_with($name, '.lrc')) {
            if (!isset($this->lyricCache[$name])) {
                $entry = $this->fileMapByName[$name] ?? null;
                if ($entry === null) {
                    $this->ensureSongMap();
                    $entry = $this->fileMapByName[$name] ?? null;
                }
                if ($entry !== null) {
                    $this->getLyricObj($name, $entry);
                }
            }
            $lyric = $this->lyricCache[$name] ?? '';
            $size = strlen($lyric);
            return [
                'kind' => 'stream',
                'size' => $size,
                'stream' => static function (int $start, int $length, callable $emit) use ($lyric, $size): void {
                    if ($start < 0) {
                        $start = 0;
                    }
                    if ($start >= $size) {
                        return;
                    }
                    if ($length <= 0 || $start + $length > $size) {
                        $length = $size - $start;
                    }
                    $emit(substr($lyric, $start, $length));
                },
            ];
        }
        if ($file->id === '') {
            $this->ensureSongMap();
            $entry = $this->fileMapByName[$name] ?? null;
            if ($entry !== null) {
                $file->id = (string) $entry['id'];
            }
        }
        return $this->getSongLink($file);
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function remove(string $path, bool $isDir): void
    {
        $obj = $this->get($path);
        $this->request('http://music.163.com/weapi/cloud/del', 'POST', [
            'crypto' => 'weapi',
            'data' => ['songIds' => '[' . $obj->id . ']'],
        ]);
    }

    /** @return string[] [title, artist, album] */
    private static function readId3Tags(string $file): array
    {
        $r = ['', '', ''];
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            return $r;
        }
        try {
            $hdr = fread($fh, 10);
            if ($hdr === false || strlen($hdr) < 10 || substr($hdr, 0, 3) !== 'ID3') {
                return $r;
            }
            $verMajor = ord($hdr[3]);
            $size = ((ord($hdr[6]) & 0x7F) << 21) | ((ord($hdr[7]) & 0x7F) << 14)
                | ((ord($hdr[8]) & 0x7F) << 7) | (ord($hdr[9]) & 0x7F);
            if ($size <= 0 || $size > 4 * 1024 * 1024) {
                return $r;
            }
            $data = fread($fh, $size);
            if ($data === false) {
                return $r;
            }
            $pos = 0;
            $len = strlen($data);
            $map = ['TIT2' => 0, 'TPE1' => 1, 'TALB' => 2];
            while ($pos + 10 <= $len) {
                $fid = substr($data, $pos, 4);
                if ($verMajor === 2) {
                    $fid = substr($data, $pos, 3) . ' ';
                }
                if (strpos($fid, "\0") !== false) {
                    break;
                }
                $fidTrim = trim($fid);
                $fsize = 0;
                if ($verMajor === 4) {
                    $fsize = ((ord($data[$pos + 4]) & 0x7F) << 21) | ((ord($data[$pos + 5]) & 0x7F) << 14)
                        | ((ord($data[$pos + 6]) & 0x7F) << 7) | (ord($data[$pos + 7]) & 0x7F);
                } else {
                    $u = unpack('N', substr($data, $pos + 4, 4));
                    $fsize = $u[1] ?? 0;
                }
                $pos += 10;
                if ($fsize <= 0 || $fsize > $len - $pos) {
                    break;
                }
                $frame = substr($data, $pos, $fsize);
                $pos += $fsize;
                if (!isset($map[$fidTrim])) {
                    continue;
                }
                if ($frame === '') {
                    continue;
                }
                $encoding = ord($frame[0]);
                $text = substr($frame, 1);
                if ($encoding === 0) {
                    $text = ($text);
                } elseif ($encoding === 1) {
                    if (function_exists('mb_convert_encoding')) {
                        $text = @mb_convert_encoding($text, 'UTF-8', 'UTF-16');
                    } elseif (function_exists('iconv')) {
                        $text = @iconv('UTF-16', 'UTF-8//IGNORE', $text) ?: '';
                    }
                } elseif ($encoding === 2) {
                    if (function_exists('mb_convert_encoding')) {
                        $text = @mb_convert_encoding($text, 'UTF-8', 'UTF-16BE');
                    } elseif (function_exists('iconv')) {
                        $text = @iconv('UTF-16BE', 'UTF-8//IGNORE', $text) ?: '';
                    }
                }
                $text = trim(str_replace("\0", '', $text));
                if ($text !== '') {
                    $r[$map[$fidTrim]] = $text;
                }
            }
        } catch (\Throwable) {
        } finally {
            fclose($fh);
        }
        return $r;
    }

    /**
     * @return array{resourceId:string,objectKey:string,token:string}
     */
    private function allocToken(string $md5, string $ext, string $filename, string $bucket = ''): array
    {
        $body = $this->request('https://music.163.com/weapi/nos/token/alloc', 'POST', [
            'crypto' => 'weapi',
            'data' => [
                'bucket' => $bucket,
                'local' => 'false',
                'type' => 'audio',
                'nos_product' => '3',
                'filename' => $filename,
                'md5' => $md5,
                'ext' => $ext,
            ],
        ]);
        $json = json_decode($body, true);
        $res = is_array($json) && is_array($json['result'] ?? null) ? $json['result'] : [];
        return [
            'resourceId' => self::scalarString($res['resourceId'] ?? ''),
            'objectKey' => self::scalarString($res['objectKey'] ?? ''),
            'token' => self::scalarString($res['token'] ?? ''),
        ];
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $size = (int) @filesize($sourceFile);
        $md5 = (string) @md5_file($sourceFile);
        $ext = 'mp3';
        $lower = strtolower($name);
        if (str_ends_with($lower, '.flac')) {
            $ext = 'flac';
        } elseif (function_exists('finfo_open')) {
            $fi = @finfo_open(FILEINFO_MIME_TYPE);
            if ($fi !== false) {
                $mime = (string) @finfo_file($fi, $sourceFile);
                finfo_close($fi);
                if (str_contains($mime, 'flac')) {
                    $ext = 'flac';
                }
            }
        }
        [$title, $artist, $album] = self::readId3Tags($sourceFile);
        if ($title === '') {
            $title = $name;
        }
        if ($album === '') {
            $album = '未知专辑';
        }
        if ($artist === '') {
            $artist = '未知艺术家';
        }

        // check if already exists
        $checkBody = $this->request('https://interface.music.163.com/api/cloud/upload/check', 'POST', [
            'crypto' => 'weapi',
            'data' => [
                'ext' => '',
                'songId' => '0',
                'version' => '1',
                'bitrate' => '999000',
                'length' => (string) $size,
                'md5' => $md5,
            ],
            'cookies' => ['os' => 'pc', 'appver' => '2.9.7'],
        ]);
        $checkJson = json_decode($checkBody, true);
        $songId = '';
        $needUpload = false;
        if (is_array($checkJson)) {
            $songId = self::scalarString($checkJson['songId'] ?? '');
            $needUpload = self::toBoolValue($checkJson['needUpload'] ?? false);
        }

        $token = $this->allocToken($md5, $ext, $name);

        if ($needUpload) {
            $bucket = 'jd-musicrep-privatecloud-audio-public';
            $tok = $this->allocToken($md5, $ext, $name, $bucket);
            $lbsBody = $this->request('https://wanproxy.127.net/lbs?version=1.0&bucketname=' . $bucket, 'GET', []);
            $lbs = json_decode($lbsBody, true);
            $uploadHosts = is_array($lbs['upload'] ?? null) ? $lbs['upload'] : [];
            $host = (string) ($uploadHosts[0] ?? '');
            if ($host === '') {
                throw new \RuntimeException('empty nos upload host');
            }
            $objectKey = str_replace('/', '%2F', $tok['objectKey']);
            $uploadUrl = $host . '/' . $bucket . '/' . $objectKey . '?offset=0&complete=true&version=1.0';
            $this->request($uploadUrl, 'POST', [
                'stream_file' => $sourceFile,
                'headers' => [
                    'x-nos-token' => $tok['token'],
                    'Content-Type' => 'audio/mpeg',
                    'Content-Length' => (string) $size,
                    'Content-MD5' => $md5,
                ],
            ]);
        }

        $infoBody = $this->request('https://music.163.com/api/upload/cloud/info/v2', 'POST', [
            'crypto' => 'weapi',
            'data' => [
                'md5' => $md5,
                'filename' => $name,
                'song' => $title,
                'album' => $album,
                'artist' => $artist,
                'songid' => $songId,
                'resourceId' => $token['resourceId'],
                'bitrate' => '999000',
            ],
        ]);
        $infoJson = json_decode($infoBody, true);
        $newSongId = is_array($infoJson) ? self::scalarString($infoJson['songId'] ?? '') : '';
        $this->request('https://interface.music.163.com/api/cloud/pub/v2', 'POST', [
            'crypto' => 'weapi',
            'data' => ['songid' => $newSongId],
        ]);
    }

    public function makeDir(string $parentDir, string $name): void
    {
        throw new \RuntimeException('not support');
    }

    public function rename(string $path, string $newName): void
    {
        throw new \RuntimeException('not support');
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not support');
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not support');
    }
}
