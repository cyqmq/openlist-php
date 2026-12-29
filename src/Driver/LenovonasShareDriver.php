<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/lenovonas_share: read-only Lenovo NAS share driver.
 */
final class LenovonasShareDriver extends AbstractDriver
{
    private string $shareId = '';
    private string $sharePwd = '';
    private string $host = 'https://siot-share.lenovo.com.cn';
    private bool $showRootFolder = true;
    private string $rootFolderPath = '';
    private string $stoken = '';
    private int $expireAt = 0;

    public static function info(): array
    {
        return self::metaInfo('LenovoNasShare');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->shareId = Path::base(trim((string) ($this->addition['share_id'] ?? '')));
        $this->sharePwd = (string) ($this->addition['share_pwd'] ?? '');
        $host = trim((string) ($this->addition['host'] ?? ''));
        $this->host = rtrim($host !== '' ? $host : 'https://siot-share.lenovo.com.cn', '/');
        $this->showRootFolder = self::toBool($this->addition['show_root_folder'] ?? null, true);
        $rawRoot = trim((string) ($this->addition['root_folder_path'] ?? ''));
        $this->rootFolderPath = $rawRoot === '' ? '' : Path::fixAndClean($rawRoot);
        if (!$this->showRootFolder && $rawRoot === '') {
            $items = $this->doList('/');
            if ($items !== []) {
                $this->rootFolderPath = $items[0]->id;
            }
        }
        $this->getStoken();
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

    private function remotePath(string $internal): string
    {
        $internal = Path::fixAndClean('/' . ltrim($internal, '/'));
        if ($this->rootFolderPath === '' || $this->rootFolderPath === '/') {
            $full = $internal;
        } else {
            $full = $internal === '/' ? $this->rootFolderPath : Path::join($this->rootFolderPath, $internal);
        }
        // API path always starts with a single slash and no trailing slash (except root).
        return $full === '/' ? '/' : '/' . trim($full, '/');
    }

    /**
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    private function request(string $url, array $query): array
    {
        $q = $query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $res = Http::request('GET', $url . $q, null, [
            'origin' => 'https://siot-share.lenovo.com.cn',
            'referer' => 'https://siot-share.lenovo.com.cn/',
            'user-agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) openlist-client',
            'platform' => 'web',
            'app-version' => '3',
        ], ['timeout' => 30, 'json' => true]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $result = $json['result'] ?? false;
        $ok = is_bool($result) ? $result : in_array(strtolower((string) $result), ['1', 'true'], true);
        if (!$ok) {
            $msg = (string) ($json['error']['msg'] ?? '');
            if ($msg === '') {
                $msg = 'lenovo nas share request failed, status: ' . $res['status'];
            }
            throw new \RuntimeException($msg);
        }
        return $json;
    }

    private function getStoken(): void
    {
        $json = $this->request($this->host . '/oneproxy/api/share/v1/access', [
            'code' => $this->shareId,
            'password' => $this->sharePwd,
        ]);
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $this->stoken = (string) ($data['stoken'] ?? '');
        $expires = (int) ($data['expires_in'] ?? 0);
        $this->expireAt = $expires + time() - 60;
    }

    private function checkStoken(): void
    {
        if ($this->expireAt < time()) {
            $this->getStoken();
        }
    }

    /** @return array<int,Obj> */
    private function doList(string $remotePath): array
    {
        $this->checkStoken();
        $json = $this->request($this->host . '/oneproxy/api/share/v1/files', [
            'code' => $this->shareId,
            'num' => '5000',
            'stoken' => $this->stoken,
            'path' => $remotePath,
        ]);
        $list = $json['data']['list'] ?? [];
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $src) {
            if (!is_array($src)) {
                continue;
            }
            $name = (string) ($src['name'] ?? '');
            $isDir = (string) ($src['type'] ?? '') === 'dir';
            $modified = (int) ($src['chtime'] ?? 0);
            $created = (int) ($src['time'] ?? 0);
            $obj = $isDir ? Obj::dir($name, $modified, $created) : Obj::file($name, (int) ($src['size'] ?? 0), $modified, $created);
            $obj->id = (string) ($src['path'] ?? '');
            $obj->provider = 'LenovoNasShare';
            if (!$isDir) {
                $obj->thumb = $this->host . '/oneproxy/api/share/v1/file/thumb?code=' . rawurlencode($this->shareId)
                    . '&stoken=' . rawurlencode($this->stoken) . '&path=' . rawurlencode($obj->id);
            }
            $out[] = $obj;
        }
        return $out;
    }

    public function list(string $dir): array
    {
        $remote = $this->remotePath($dir);
        $items = $this->doList($remote);
        $base = Path::fixAndClean('/' . ltrim($dir, '/'));
        foreach ($items as $item) {
            $item->path = Path::join($base, $item->name);
        }
        return $items;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->remotePath('/');
            $obj->path = '/';
            $obj->provider = 'LenovoNasShare';
            return $obj;
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        foreach ($this->doList($this->remotePath($parent)) as $item) {
            if ($item->name === $name) {
                $item->path = $path;
                return $item;
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $this->checkStoken();
        $remote = $this->remotePath($path);
        $json = $this->request($this->host . '/oneproxy/api/share/v1/file/link', [
            'code' => $this->shareId,
            'stoken' => $this->stoken,
            'path' => $remote,
        ]);
        $dtoken = (string) ($json['data']['param']['dtoken'] ?? '');
        $url = $this->host . '/oneproxy/api/share/v1/file/download?code=' . rawurlencode($this->shareId)
            . '&dtoken=' . rawurlencode($dtoken);
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => ['Referer' => 'https://siot-share.lenovo.com.cn'],
            'contentLength' => $file->size,
        ];
    }

    // Writes are not implemented upstream (read-only share).
}
