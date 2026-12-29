<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;

/**
 * Port of drivers/kodbox (KodBox / KodExplorer API).
 */
final class KodboxDriver extends AbstractDriver
{
    private string $address = '';
    private string $rootFolder = '';
    private string $userName = '';
    private string $password = '';
    private string $authorization = '';

    public static function info(): array
    {
        return self::metaInfo('KodBox');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->address = rtrim($this->addStr('address'), '/');
        if ($this->address === '') {
            throw new \RuntimeException('address is required');
        }
        $this->rootFolder = ltrim(Path::fixAndClean($this->addStr('root_folder_path', '/')), '/');
        $this->userName = $this->addStr('username');
        $this->password = $this->addStr('password');
        $this->getToken();
    }

    private function apiPath(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($this->rootFolder === '') {
            return $path;
        }
        if ($path === '/') {
            return '/' . $this->rootFolder;
        }
        return '/' . trim($this->rootFolder, '/') . $path;
    }

    public function apiPathPublic(string $path): string
    {
        return $this->apiPath($path);
    }

    private function getToken(): void
    {
        $url = $this->address . '/?user/index/loginSubmit&' . http_build_query([
            'name' => $this->userName,
            'password' => $this->password,
        ]);
        $res = Http::request('POST', $url, null, [], ['follow' => false, 'timeout' => 30]);
        if ($res['status'] >= 400) {
            throw new \RuntimeException('get token failed: ' . $res['body']);
        }
        $data = $res['json'];
        if (!is_array($data)) {
            throw new \RuntimeException('get token failed: ' . $res['body']);
        }
        $code = $data['code'] ?? null;
        if ($code === false || $code === 'false') {
            throw new \RuntimeException('get token failed: ' . $res['body']);
        }
        $info = $data['info'] ?? '';
        $this->authorization = is_scalar($info) ? (string) $info : '';
        if ($this->authorization === '') {
            throw new \RuntimeException('get token failed: empty token');
        }
    }

    /**
     * @param array<string,string> $form
     * @param array<string,mixed>|null $filePart ['field'=>..., 'path'=>sourceFile, 'name'=>filename]
     * @return array{body:string,data:array<string,mixed>|null}
     */
    private function request(string $method, string $pathname, array $form = [], bool $noRedirect = false, ?array $filePart = null): array
    {
        $full = str_starts_with($pathname, 'http') ? $pathname : $this->address . $pathname;
        $resp = null;
        $data = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $fields = array_merge(['accessToken' => $this->authorization], $form);
            if ($filePart !== null) {
                $fields[$filePart['field']] = new \CURLFile($filePart['path'], '', $filePart['name']);
                $res = Http::request($method, $full, $fields, [], ['form' => true, 'follow' => !$noRedirect, 'timeout' => 0]);
            } else {
                $res = Http::request($method, $full, $fields, [], ['form_urlencoded' => true, 'follow' => !$noRedirect, 'timeout' => 120]);
            }
            $resp = $res;
            $decoded = $res['json'];
            if (!is_array($decoded)) {
                $decoded = json_decode($res['body'], true);
            }
            if (!is_array($decoded)) {
                throw new \RuntimeException('kodbox invalid response: ' . mb_substr($res['body'], 0, 300));
            }
            $data = $decoded;
            $code = $decoded['code'] ?? null;
            if (is_string($code) && $code === '10001') {
                $this->getToken();
                continue;
            }
            break;
        }
        $code = $data['code'] ?? null;
        if ($code === false || $code === 'false' || $code === 0) {
            $err = is_scalar($data['data'] ?? null) ? (string) $data['data'] : (string) ($resp['body'] ?? '');
            throw new \RuntimeException('request failed: ' . $err);
        }
        if (($resp['status'] ?? 0) >= 400) {
            $err = is_scalar($data['data'] ?? null) ? (string) $data['data'] : (string) ($resp['body'] ?? '');
            throw new \RuntimeException('request failed: ' . $err);
        }
        return ['body' => (string) ($resp['body'] ?? ''), 'data' => $data];
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $res = $this->request('POST', '/?explorer/list/path', ['path' => $this->apiPath($dir)], true);
        $listData = $res['data']['data'] ?? null;
        if (is_string($listData)) {
            $listData = json_decode($listData, true);
        }
        if (!is_array($listData)) {
            return [];
        }
        $items = array_merge((array) ($listData['folderList'] ?? []), (array) ($listData['fileList'] ?? []));
        $out = [];
        foreach ($items as $f) {
            if (!is_array($f)) {
                continue;
            }
            $name = (string) ($f['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $o = new Obj();
            $o->name = $name;
            $o->path = Path::join($dir, $name);
            $o->size = (int) ($f['size'] ?? 0);
            $o->isDir = (string) ($f['type'] ?? '') === 'folder';
            $o->modified = (int) ($f['modifyTime'] ?? 0);
            $o->created = (int) ($f['createTime'] ?? 0);
            $o->provider = 'KodBox';
            $out[] = $o;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->path = '/';
            $o->provider = 'KodBox';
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
        $p = $this->apiPath($path);
        $url = sprintf(
            '%s/?explorer/index/fileOut&path=%s&download=1&accessToken=%s',
            $this->address,
            $p,
            $this->authorization
        );
        return ['kind' => 'redirect', 'url' => $url];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $newPath = Path::join($this->apiPath($parentDir), $name);
        $this->request('POST', '/?explorer/index/mkdir', ['path' => $newPath]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcName = Path::base($srcPath);
        $this->request('POST', '/?explorer/index/pathCuteTo', [
            'dataArr' => sprintf('[{"path": "%s", "name": "%s"}]', $this->apiPath($srcPath), $srcName),
            'path' => $this->apiPath($dstDir),
        ], true);
        if ($newName !== '' && $newName !== $srcName) {
            $this->rename(Path::join($dstDir, $srcName), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $this->request('POST', '/?explorer/index/pathRename', [
            'path' => $this->apiPath($path),
            'newName' => $newName,
        ], true);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $this->request('POST', '/?explorer/index/pathCopyTo', [
            'dataArr' => sprintf('[{"path": "%s", "name": "%s"}]', $this->apiPath($srcPath), Path::base($srcPath)),
            'path' => $this->apiPath($dstDir),
        ]);
        if ($newName !== '' && $newName !== Path::base($srcPath)) {
            $this->rename(Path::join($dstDir, Path::base($srcPath)), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $this->request('POST', '/?explorer/index/pathDelete', [
            'dataArr' => sprintf('[{"path": "%s", "name": "%s"}]', $this->apiPath($path), Path::base($path)),
            'shiftDelete' => '1',
        ]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $this->request('POST', '/?explorer/upload/fileUpload', [
            'path' => $this->apiPath($dstDir),
        ], false, ['field' => 'file', 'path' => $sourceFile, 'name' => $name]);
    }
}
