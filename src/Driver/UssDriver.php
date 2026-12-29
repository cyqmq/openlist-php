<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/uss: Upyun object storage via the Upyun REST API v3.
 */
final class UssDriver extends AbstractDriver
{
    private string $bucket = '';
    private string $endpoint = '';
    private string $operator = '';
    private string $passwordPlain = '';
    private string $passwordMd5 = '';
    private string $antiTheftToken = '';
    private int $signUrlExpire = 4;

    public static function info(): array
    {
        return self::metaInfo('USS');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->bucket = $this->addStr('bucket');
        $this->endpoint = trim($this->addStr('endpoint'));
        $this->operator = $this->addStr('operator_name');
        $this->passwordPlain = $this->addStr('operator_password');
        $this->passwordMd5 = md5($this->passwordPlain);
        $this->antiTheftToken = $this->addStr('anti_theft_chain_token');
        $this->signUrlExpire = $this->addInt('sign_url_expire', 4);
        if ($this->bucket === '' || $this->operator === '' || $this->passwordPlain === '') {
            throw new \RuntimeException('bucket, operator_name and operator_password are required');
        }
    }

    private static function escapeUri(string $s): string
    {
        $out = '';
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            $o = ord($c);
            if (($o >= 0x30 && $o <= 0x39) || ($o >= 0x41 && $o <= 0x5A) || ($o >= 0x61 && $o <= 0x7A)
                || $c === '-' || $c === '.' || $c === '_' || $c === '~' || $c === '/' || $c === ':') {
                $out .= $c;
            } else {
                $out .= sprintf('%%%02X', $o);
            }
        }
        return $out;
    }

    private function key(string $path, bool $dir): string
    {
        $p = ltrim($path, '/');
        if ($dir) {
            $p = rtrim($p, '/');
            $p = $p === '' ? '/' : $p . '/';
        }
        return $p;
    }

    private function authHeaders(string $method, string $escUri, string $contentMd5 = ''): array
    {
        $date = gmdate('D, d M Y H:i:s') . ' GMT';
        $parts = [$method, $escUri, $date];
        if ($contentMd5 !== '') {
            $parts[] = $contentMd5;
        }
        $signStr = implode('&', $parts);
        $sign = base64_encode(hash_hmac('sha1', $signStr, $this->passwordMd5, true));
        return [
            'Date' => $date,
            'Host' => 'v0.api.upyun.com',
            'Authorization' => 'UpYun ' . $this->operator . ':' . $sign,
        ];
    }

    /**
     * @param array<string,string> $extra
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function rest(string $method, string $rawKey, array $extra = [], ?string $uploadFile = null, string $query = ''): array
    {
        $esc = '/' . $this->bucket;
        if ($rawKey !== '') {
            $esc = '/' . $this->bucket . '/' . ltrim(self::escapeUri($rawKey), '/');
        }
        if (str_ends_with($rawKey, '/') && !str_ends_with($esc, '/')) {
            $esc .= '/';
        }
        if ($query !== '') {
            $esc .= '?' . $query;
        }
        $headers = array_merge($this->authHeaders($method, $esc), $extra);
        $opts = ['timeout' => 120, 'follow' => false];
        if ($uploadFile !== null) {
            $opts['upload_file'] = $uploadFile;
            $opts['in_filesize'] = (int) filesize($uploadFile);
            $headers['Content-Length'] = (string) $opts['in_filesize'];
        }
        $res = Http::request($method, 'http://v0.api.upyun.com' . $esc, null, $headers, $opts);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('upyun request failed, status: ' . $res['status'] . ', body: ' . mb_substr($res['body'], 0, 300));
        }
        return $res;
    }

    public function list(string $dir): array
    {
        $prefix = $this->key($dir, true);
        $out = [];
        $iter = '';
        for ($guard = 0; $guard < 10000; $guard++) {
            $headers = [
                'X-UpYun-Folder' => 'true',
                'Accept' => 'application/json',
                'X-List-Limit' => '50',
            ];
            if ($iter !== '') {
                $headers['X-List-Iter'] = $iter;
            }
            $res = $this->rest('GET', $prefix, $headers);
            $data = json_decode($res['body'], true);
            if (!is_array($data)) {
                throw new \RuntimeException('upyun list invalid json');
            }
            $iter = (string) ($data['iter'] ?? '');
            $files = $data['files'] ?? [];
            if (is_array($files)) {
                foreach ($files as $f) {
                    if (!is_array($f)) {
                        continue;
                    }
                    $name = (string) ($f['name'] ?? '');
                    if ($name === '') {
                        continue;
                    }
                    $isDir = (string) ($f['type'] ?? '') === 'folder';
                    $o = new Obj();
                    $o->name = $name;
                    $o->isDir = $isDir;
                    $o->size = $isDir ? 0 : (int) ($f['length'] ?? 0);
                    $o->modified = (int) ($f['last_modified'] ?? 0);
                    $o->created = $o->modified;
                    $o->path = Path::join($dir, $name);
                    $o->provider = 'USS';
                    $out[] = $o;
                }
            }
            if ($iter === '' || $iter === 'g2gCZAAEbmV4dGQAA2VvZg') {
                break;
            }
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->path = '/';
            $o->provider = 'USS';
            return $o;
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        foreach ($this->list($parent) as $o) {
            if ($o->name === $name) {
                return $o;
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $key = $this->key($path, false);
        $host = $this->endpoint;
        if (!str_contains($host, '://')) {
            $host = 'https://' . $host;
        }
        $host = rtrim($host, '/');
        $u = $host . '/' . $key;
        $expireAt = time() + 3600 * $this->signUrlExpire;
        $tokenOrPassword = $this->antiTheftToken !== '' ? $this->antiTheftToken : $this->passwordPlain;
        $signStr = implode('&', [$tokenOrPassword, (string) $expireAt, '/' . $key]);
        $md5 = md5($signStr);
        $upt = substr($md5, 12, 8) . $expireAt;
        $upd = rawurlencode(Path::base($path));
        return ['kind' => 'redirect', 'url' => $u . '?_upd=' . $upd . '&_upt=' . $upt];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $key = $this->key(Path::join($parentDir, $name), true);
        $this->rest('POST', $key, ['folder' => 'true', 'x-upyun-folder' => 'true']);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $src = $this->key($srcPath, false);
        $dst = $this->key(Path::join($dstDir, $newName), false);
        $this->rest('PUT', $dst, ['X-Upyun-Move-Source' => '/' . $this->bucket . '/' . self::escapeUri($src)]);
    }

    public function rename(string $path, string $newName): void
    {
        $src = $this->key($path, false);
        $dst = $this->key(Path::join(Path::dir($path), $newName), false);
        $this->rest('PUT', $dst, ['X-Upyun-Move-Source' => '/' . $this->bucket . '/' . self::escapeUri($src)]);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $src = $this->key($srcPath, false);
        $dst = $this->key(Path::join($dstDir, $newName), false);
        $this->rest('PUT', $dst, ['X-Upyun-Copy-Source' => '/' . $this->bucket . '/' . self::escapeUri($src)]);
    }

    public function remove(string $path, bool $isDir): void
    {
        $key = $this->key($path, $isDir);
        $headers = [];
        if ($isDir) {
            $headers['x-upyun-folder'] = 'true';
        }
        $this->rest('DELETE', $key, $headers);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $key = $this->key(Path::join($dstDir, $name), false);
        $this->rest('PUT', $key, [], $sourceFile);
    }
}
