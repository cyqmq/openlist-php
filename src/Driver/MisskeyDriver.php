<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/misskey: Misskey Drive API.
 */
final class MisskeyDriver extends AbstractDriver
{
    private string $endpoint = '';
    private string $accessToken = '';
    private string $rootFolder = '/';

    public static function info(): array
    {
        return self::metaInfo('Misskey');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->endpoint = rtrim($this->addStr('endpoint', 'https://misskey.io'), '/');
        $this->accessToken = $this->addStr('access_token');
        $this->rootFolder = $this->rootPath();
        if ($this->endpoint === '' || $this->accessToken === '') {
            throw new \RuntimeException('empty token');
        }
    }

    /** @param array<string,mixed>|null $body */
    private function api(string $path, string $method, ?array $body, bool $multipart = false): mixed
    {
        $url = $this->endpoint . '/api/drive' . $path;
        $headers = ['Authorization' => 'Bearer ' . $this->accessToken];
        if ($multipart) {
            $res = Http::request($method, $url, $body, $headers, ['form' => true, 'timeout' => 0]);
        } else {
            $headers['Content-Type'] = 'application/json';
            $payload = ($body === null || $body === []) ? '{}' : $body;
            $res = Http::request($method, $url, $payload, $headers, ['timeout' => 120]);
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException(mb_substr($res['body'], 0, 500));
        }
        $json = $res['json'];
        if ($json === null && trim($res['body']) !== '') {
            $json = json_decode($res['body'], true);
        }
        return $json;
    }

    private function folderBody(string $folderId): array
    {
        return $folderId === '' ? [] : ['folderId' => $folderId];
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $folderId): array
    {
        $r = $this->api('/files', 'POST', $this->folderBody($folderId));
        return is_array($r) ? array_values(array_filter($r, 'is_array')) : [];
    }

    /** @return array<int,array<string,mixed>> */
    private function getFolders(string $folderId): array
    {
        $r = $this->api('/folders', 'POST', $this->folderBody($folderId));
        return is_array($r) ? array_values(array_filter($r, 'is_array')) : [];
    }

    private function mFileToObj(array $file, string $parentDir = ''): Obj
    {
        $o = new Obj();
        $o->id = (string) ($file['id'] ?? '');
        $o->name = (string) ($file['name'] ?? '');
        $o->size = (int) ($file['size'] ?? 0);
        $o->isDir = false;
        $o->modified = Util::parseTime($file['createdAt'] ?? null);
        $o->created = $o->modified;
        $md5 = (string) ($file['md5'] ?? '');
        if ($md5 !== '') {
            $o->hashInfo = ['md5' => $md5];
        }
        $o->thumb = (string) ($file['thumbnailUrl'] ?? '');
        $o->url = (string) ($file['url'] ?? '');
        $o->path = $parentDir === '' ? $o->name : Path::join($parentDir, $o->name);
        $o->provider = 'Misskey';
        return $o;
    }

    private function mFolderToObj(array $folder, string $parentDir = ''): Obj
    {
        $o = new Obj();
        $o->id = (string) ($folder['id'] ?? '');
        $o->name = (string) ($folder['name'] ?? '');
        $o->isDir = true;
        $o->modified = Util::parseTime($folder['createdAt'] ?? null);
        $o->created = $o->modified;
        $o->path = $parentDir === '' ? $o->name : Path::join($parentDir, $o->name);
        $o->provider = 'Misskey';
        return $o;
    }

    private function resolveFolderId(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $segments = [];
        if ($this->rootFolder !== '/' && $this->rootFolder !== '') {
            foreach (explode('/', trim($this->rootFolder, '/')) as $s) {
                if ($s !== '') {
                    $segments[] = $s;
                }
            }
        }
        if ($path !== '/') {
            foreach (explode('/', trim($path, '/')) as $s) {
                if ($s !== '') {
                    $segments[] = $s;
                }
            }
        }
        $id = '';
        foreach ($segments as $seg) {
            $found = null;
            foreach ($this->getFolders($id) as $f) {
                if ((string) ($f['name'] ?? '') === $seg) {
                    $found = (string) ($f['id'] ?? '');
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $id = $found;
        }
        return $id;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $folderId = $this->resolveFolderId($dir);
        $out = [];
        foreach ($this->getFiles($folderId) as $f) {
            $out[] = $this->mFileToObj($f, $dir);
        }
        foreach ($this->getFolders($folderId) as $f) {
            $out[] = $this->mFolderToObj($f, $dir);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->id = $this->resolveFolderId('/');
            $o->path = '/';
            $o->provider = 'Misskey';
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
        $id = $file->id !== '' ? $file->id : $this->get($path)->id;
        $mFile = $this->api('/files/show', 'POST', ['fileId' => $id]);
        $url = is_array($mFile) ? (string) ($mFile['url'] ?? '') : '';
        if ($url === '') {
            throw new \RuntimeException('misskey file url missing');
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveFolderId($parentDir);
        $this->api('/folders/create', 'POST', [
            'parentId' => $parentId === '' ? null : $parentId,
            'name' => $name,
        ]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $src = $this->get($srcPath);
        $dstId = $this->resolveFolderId($dstDir);
        if ($src->isDir) {
            $this->api('/folders/update', 'POST', [
                'folderId' => $src->id,
                'parentId' => $dstId === '' ? null : $dstId,
            ]);
        } else {
            $this->api('/files/update', 'POST', [
                'fileId' => $src->id,
                'folderId' => $dstId === '' ? null : $dstId,
            ]);
        }
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $src = $this->get($path);
        if ($src->isDir) {
            $this->api('/folders/update', 'POST', ['folderId' => $src->id, 'name' => $newName]);
        } else {
            $this->api('/files/update', 'POST', ['fileId' => $src->id, 'name' => $newName]);
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $src = $this->get($srcPath);
        $dstId = $this->resolveFolderId($dstDir);
        $name = $newName !== '' ? $newName : $src->name;
        if ($src->isDir) {
            $folder = $this->api('/folders/create', 'POST', [
                'parentId' => $dstId === '' ? null : $dstId,
                'name' => $name,
            ]);
            $newId = is_array($folder) ? (string) ($folder['id'] ?? '') : '';
            if ($newId === '') {
                throw new \RuntimeException('misskey create folder failed');
            }
            $this->copyFolderContents($src->id, $newId);
        } else {
            $link = $this->link($srcPath, $src, []);
            $this->api('/files/upload-from-url', 'POST', [
                'url' => $link['url'],
                'folderId' => $dstId === '' ? null : $dstId,
            ]);
        }
    }

    private function copyFolderContents(string $srcFolderId, string $dstFolderId): void
    {
        foreach ($this->getFiles($srcFolderId) as $f) {
            $show = $this->api('/files/show', 'POST', ['fileId' => (string) ($f['id'] ?? '')]);
            $url = is_array($show) ? (string) ($show['url'] ?? '') : '';
            if ($url !== '') {
                $this->api('/files/upload-from-url', 'POST', ['url' => $url, 'folderId' => $dstFolderId]);
            }
        }
        foreach ($this->getFolders($srcFolderId) as $f) {
            $folder = $this->api('/folders/create', 'POST', [
                'parentId' => $dstFolderId,
                'name' => (string) ($f['name'] ?? ''),
            ]);
            $newId = is_array($folder) ? (string) ($folder['id'] ?? '') : '';
            if ($newId !== '') {
                $this->copyFolderContents((string) ($f['id'] ?? ''), $newId);
            }
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $obj = $this->get($path);
        if ($obj->isDir) {
            $this->api('/folders/delete', 'POST', ['folderId' => $obj->id]);
        } else {
            $this->api('/files/delete', 'POST', ['fileId' => $obj->id]);
        }
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstId = $this->resolveFolderId($dstDir);
        $fields = [
            'name' => $name,
            'comment' => '',
            'isSensitive' => 'false',
            'force' => 'false',
            'file' => new \CURLFile($sourceFile, '', $name),
        ];
        if ($dstId !== '') {
            $fields['folderId'] = $dstId;
        }
        $this->api('/files/create', 'POST', $fields, true);
    }
}
