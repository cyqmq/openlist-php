<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/openlist_share: mounts a public share from an OpenList /
 * AList-compatible server using the share API (/api/fs/list).
 *
 * Read-only driver (upstream NoUpload = true): listing, lookup and share
 * download link (/sd/<sid>/<path>?pwd=...). Archive forwarding endpoints are
 * not part of this runtime's driver interface.
 */
final class OpenlistShareDriver extends AbstractDriver
{
    private string $address = '';
    private string $shareId = '';
    private string $pwd = '';
    private bool $forwardArchiveReq = true;
    private string $rootFolder = '/';
    private bool $serverArchivePreview = false;

    public static function info(): array
    {
        return self::metaInfo('OpenListShare');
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
        $address = trim((string) ($this->addition['url'] ?? ''));
        if ($address === '') {
            throw new \RuntimeException('url is required');
        }
        $this->address = rtrim($address, '/');
        $this->shareId = trim((string) ($this->addition['sid'] ?? ''));
        if ($this->shareId === '') {
            throw new \RuntimeException('sid is required');
        }
        $this->pwd = (string) ($this->addition['pwd'] ?? '');
        $this->forwardArchiveReq = self::toBool($this->addition['forward_archive_requests'] ?? null, true);
        $root = trim((string) ($this->addition['root_folder_path'] ?? ''));
        $this->rootFolder = $root === '' ? '/' : Path::fixAndClean($root);

        $json = $this->request('/public/settings', 'GET');
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $flag = $data['share_archive_preview'] ?? '';
        $this->serverArchivePreview = $flag === true || $flag === 'true';
    }

    private function remotePath(string $internal): string
    {
        $internal = Path::fixAndClean('/' . ltrim($internal, '/'));
        if ($this->rootFolder === '/') {
            return $internal;
        }
        return $internal === '/' ? $this->rootFolder : Path::join($this->rootFolder, $internal);
    }

    /** @return array<string,mixed> */
    private function request(string $api, string $method, mixed $body = null): array
    {
        $url = $this->address . '/api' . $api;
        $headers = ['Accept' => 'application/json'];
        $res = Http::request($method, $url, $body, $headers, ['timeout' => 60]);
        if ($res['status'] >= 400) {
            throw new \RuntimeException('request failed, status: ' . $res['status']);
        }
        $json = $res['json'];
        if ($json === null) {
            $decoded = json_decode($res['body'], true);
            $json = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($json)) {
            throw new \RuntimeException('request failed, invalid response');
        }
        $code = (int) ($json['code'] ?? 0);
        if ($code !== 200) {
            throw new \RuntimeException('request failed, code: ' . $code . ', message: ' . (string) ($json['message'] ?? ''));
        }
        return $json;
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

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $sharePath = Path::join('/@s/' . $this->shareId, $this->remotePath($dir));
        $resp = $this->request('/fs/list', 'POST', [
            'page' => 1,
            'per_page' => 0,
            'path' => $sharePath,
            'password' => $this->pwd,
            'refresh' => false,
        ]);
        $content = $resp['data']['content'] ?? [];
        if (!is_array($content)) {
            return [];
        }
        $out = [];
        foreach ($content as $f) {
            if (!is_array($f)) {
                continue;
            }
            $name = (string) ($f['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $isDir = !empty($f['is_dir']);
            $size = (int) ($f['size'] ?? 0);
            $modified = Util::parseTime($f['modified'] ?? null);
            $created = Util::parseTime($f['created'] ?? null);
            $obj = $isDir ? Obj::dir($name, $modified, $created) : Obj::file($name, $size, $modified, $created);
            $obj->path = Path::join($dir, $name);
            $obj->thumb = (string) ($f['thumb'] ?? '');
            $obj->hashInfo = self::parseHashInfo((string) ($f['hashinfo'] ?? ''));
            $obj->provider = 'OpenListShare';
            $out[] = $obj;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->path = '/';
            $o->provider = 'OpenListShare';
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
        $joined = Path::fixAndClean(Path::join($this->shareId, $this->remotePath($path)));
        $url = $this->address . '/sd' . $joined . '?pwd=' . $this->pwd;
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => [],
            'contentLength' => $file->size,
        ];
    }

    public function details(): ?array
    {
        return null;
    }

    /** @return array<string,mixed>|null */
    public function getArchiveMeta(string $path, string $archivePass = ''): ?array
    {
        if (!$this->serverArchivePreview || !$this->forwardArchiveReq) {
            throw new \RuntimeException('not implement');
        }
        $sharePath = Path::join('/@s/' . $this->shareId, $this->remotePath($path));
        try {
            $resp = $this->request('/fs/archive/meta', 'POST', [
                'archive_pass' => $archivePass,
                'password' => $this->pwd,
                'path' => $sharePath,
                'refresh' => false,
            ]);
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'code: 202')) {
                throw new \RuntimeException('wrong archive password');
            }
            throw $e;
        }
        return is_array($resp['data'] ?? null) ? $resp['data'] : null;
    }
}
