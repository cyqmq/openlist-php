<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/baidu_photo (Baidu Photo / youai API).
 *
 * Features: cookie based access, root album or root listing (albums and files
 * according to show_type), album/file path resolution, shared album support
 * (copy to root before download), create/join/rename/delete album, add/copy/
 * delete album files, root file delete, download dlink, and precreate + 4MB
 * slice upload + create (+ add to album).
 *
 * Notes:
 *  - Upload slices are processed sequentially (upstream uses upload_thread).
 *  - Persistent cross-request upload progress is not implemented.
 *  - Original user-agent / X-Forwarded-For forwarding from link args is
 *    supported where available.
 */
final class BaiduPhotoDriver extends AbstractDriver
{
    private const API_URL = 'https://photo.baidu.com/youai';
    private const USER_API_URL = self::API_URL . '/user/v1';
    private const ALBUM_API_URL = self::API_URL . '/album/v1';
    private const FILE_API_URL_V1 = self::API_URL . '/file/v1';
    private const FILE_API_URL_V2 = self::API_URL . '/file/v2';
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36 OpenList/4.2.10';

    private string $cookie = '';
    private string $showType = 'root';
    private string $albumIdConfig = '';
    private bool $deleteOrigin = false;
    private int $uploadThread = 3;
    private int $uk = 0;
    private string $bdstoken = '';
    /** @var array<string,array<string,mixed>> */
    private array $pathCache = [];

    public static function info(): array
    {
        return self::metaInfo('BaiduPhoto');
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
        $this->requireCurl();
        $this->cookie = trim($this->addStr('cookie'));
        if ($this->cookie === '') {
            throw new \RuntimeException('cookie is required');
        }
        $thread = (int) $this->addStr('upload_thread', '3');
        $this->uploadThread = ($thread < 1 || $thread > 32) ? 3 : $thread;
        $show = trim($this->addStr('show_type', 'root'));
        $this->showType = in_array($show, ['root', 'root_only_album', 'root_only_file'], true) ? $show : 'root';
        $this->albumIdConfig = trim($this->addStr('album_id'));
        $this->deleteOrigin = self::toBool($this->addition['delete_origin'] ?? null, false);

        if ($this->albumIdConfig !== '') {
            $albumID = explode('|', $this->albumIdConfig)[0];
            $album = $this->getAlbumDetail($albumID);
            $this->pathCache['/'] = ['kind' => 'album', 'album' => $album];
        } else {
            $this->pathCache['/'] = ['kind' => 'root'];
        }
        $info = $this->uInfo();
        $this->bdstoken = $this->getBDStoken();
        $this->uk = (int) ($info['youa_id'] ?? 0);
    }

    // ------------------------------------------------------------------
    // Low level HTTP
    // ------------------------------------------------------------------

    private static function buildUrl(string $url, array $query = []): string
    {
        if ($query === []) {
            return $url;
        }
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** @param array<string,mixed> $json */
    private function checkErrnor(array $json): void
    {
        $errno = (int) ($json['errno'] ?? 0);
        switch ($errno) {
            case 0:
                return;
            case 50805:
                throw new \RuntimeException('you have joined album');
            case 50820:
                throw new \RuntimeException('no shared albums found');
            case 50100:
                throw new \RuntimeException('illegal title, only supports 50 characters');
            default:
                throw new \RuntimeException('errno: ' . $errno . ', refer to https://photo.baidu.com/union/doc');
        }
    }

    /** @return array{status:int,headers:array<string,string>,body:string,json:mixed} */
    private function rawRequest(string $method, string $url, array $query, mixed $body, array $headers, array $options): array
    {
        $h = ['Cookie: ' . $this->cookie];
        foreach ($headers as $k => $v) {
            if (is_int($k)) {
                $h[] = (string) $v;
            } else {
                $h[] = $k . ': ' . $v;
            }
        }
        $res = Http::request($method, self::buildUrl($url, $query), $body, $h, $options);
        return $res;
    }

    /** @return array<string,mixed> */
    private function apiGet(string $url, array $query = [], array $extraHeaders = []): array
    {
        $res = $this->rawRequest('GET', $url, $query, null, $extraHeaders, ['timeout' => 120]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $this->checkErrnor($json);
        return $json;
    }

    /** @return array<string,mixed> */
    private function apiPostForm(string $url, array $query, array $form, array $extraHeaders = []): array
    {
        $res = $this->rawRequest('POST', $url, $query, $form, $extraHeaders, ['timeout' => 120, 'form_urlencoded' => true]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $this->checkErrnor($json);
        return $json;
    }

    /** @return array<string,mixed> */
    private function apiPostEmpty(string $url, array $query): array
    {
        $res = $this->rawRequest('POST', $url, $query, '', [], ['timeout' => 120]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $this->checkErrnor($json);
        return $json;
    }

    // ------------------------------------------------------------------
    // API methods
    // ------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function uInfo(): array
    {
        return $this->apiGet(self::USER_API_URL . '/getuinfo');
    }

    private function getBDStoken(): string
    {
        $res = $this->rawRequest('GET', 'https://pan.baidu.com/api/gettemplatevariable?fields=[%22bdstoken%22,%22token%22,%22uk%22]', [], null, [], ['timeout' => 120]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $this->checkErrnor($json);
        return (string) ($json['result']['bdstoken'] ?? '');
    }

    /** @return array<int,array<string,mixed>> */
    private function getAllFile(): array
    {
        $cursor = '';
        $files = [];
        for ($guard = 0; $guard < 10000; $guard++) {
            $json = $this->apiGet(self::FILE_API_URL_V1 . '/list', [
                'need_thumbnail' => '1',
                'need_filter_hidden' => '0',
                'cursor' => $cursor,
            ]);
            $list = is_array($json['list'] ?? null) ? $json['list'] : [];
            foreach ($list as $f) {
                if (is_array($f)) {
                    $files[] = $f;
                }
            }
            if ((int) ($json['has_more'] ?? 0) !== 1) {
                break;
            }
            $cursor = (string) ($json['cursor'] ?? '');
        }
        return $files;
    }

    /** @return array<int,array<string,mixed>> */
    private function getAllAlbum(): array
    {
        $cursor = '';
        $albums = [];
        for ($guard = 0; $guard < 10000; $guard++) {
            $json = $this->apiGet(self::ALBUM_API_URL . '/list', [
                'need_amount' => '1',
                'limit' => '100',
                'cursor' => $cursor,
            ]);
            $list = is_array($json['list'] ?? null) ? $json['list'] : [];
            foreach ($list as $a) {
                if (is_array($a)) {
                    $albums[] = $a;
                }
            }
            if ((int) ($json['has_more'] ?? 0) !== 1) {
                break;
            }
            $cursor = (string) ($json['cursor'] ?? '');
        }
        return $albums;
    }

    /** @param array<string,mixed> $album @return array<int,array<string,mixed>> */
    private function getAllAlbumFile(array $album, string $passwd = ''): array
    {
        $cursor = '';
        $files = [];
        for ($guard = 0; $guard < 10000; $guard++) {
            $json = $this->apiGet(self::ALBUM_API_URL . '/listfile', [
                'album_id' => (string) ($album['album_id'] ?? ''),
                'need_amount' => '1',
                'limit' => '1000',
                'passwd' => $passwd,
                'cursor' => $cursor,
            ]);
            $list = is_array($json['list'] ?? null) ? $json['list'] : [];
            foreach ($list as $f) {
                if (is_array($f)) {
                    $files[] = $f;
                }
            }
            if ((int) ($json['has_more'] ?? 0) !== 1) {
                break;
            }
            $cursor = (string) ($json['cursor'] ?? '');
        }
        return $files;
    }

    /** @return array<string,mixed> */
    private function getAlbumDetail(string $albumId): array
    {
        $json = $this->apiGet(self::ALBUM_API_URL . '/detail', ['album_id' => $albumId]);
        if (!isset($json['album_id']) && is_array($json['data'] ?? null)) {
            return $json['data'];
        }
        return $json;
    }

    private function createAlbum(string $name): void
    {
        $json = $this->apiPostEmpty(self::ALBUM_API_URL . '/create', [
            'title' => $name,
            'tid' => self::getTid(),
            'source' => '0',
        ]);
        $albumId = (string) ($json['album_id'] ?? '');
        if ($albumId !== '') {
            $this->getAlbumDetail($albumId);
        }
    }

    /** @param array<string,mixed> $album */
    private function setAlbumName(array $album, string $name): void
    {
        $this->apiPostForm(self::ALBUM_API_URL . '/settitle', [], [
            'title' => $name,
            'album_id' => (string) ($album['album_id'] ?? ''),
            'tid' => (string) ($album['tid'] ?? ''),
        ]);
    }

    /** @param array<string,mixed> $album */
    private function deleteAlbum(array $album): void
    {
        $this->apiPostForm(self::ALBUM_API_URL . '/delete', [], [
            'album_id' => (string) ($album['album_id'] ?? ''),
            'tid' => (string) ($album['tid'] ?? ''),
            'delete_origin_image' => $this->deleteOrigin ? '1' : '0',
        ]);
    }

    /** @param array<string,mixed> $file */
    private function deleteAlbumFile(array $file): void
    {
        $list = (string) json_encode([['fsid' => (int) ($file['fsid'] ?? 0), 'uk' => (int) ($file['uk'] ?? 0)]], JSON_UNESCAPED_SLASHES);
        $this->apiPostForm(self::ALBUM_API_URL . '/delfile', [], [
            'album_id' => (string) ($file['album_id'] ?? ''),
            'tid' => (string) ($file['tid'] ?? ''),
            'list' => $list,
            'del_origin' => $this->deleteOrigin ? '1' : '0',
        ]);
    }

    /** @param array<string,mixed> $file */
    private function deleteFile(array $file): void
    {
        $this->apiGet(self::FILE_API_URL_V1 . '/delete', [
            'fsid_list' => '[' . (int) ($file['fsid'] ?? 0) . ']',
        ]);
    }

    /** @param array<string,mixed> $album @param array<string,mixed> $file */
    private function addAlbumFile(array $album, array $file): void
    {
        $this->apiGet(self::ALBUM_API_URL . '/addfile', [
            'album_id' => (string) ($album['album_id'] ?? ''),
            'tid' => (string) ($album['tid'] ?? ''),
            'list' => self::fsidsFormatNotUk((int) ($file['fsid'] ?? 0)),
        ]);
    }

    /** @param array<string,mixed> $file @return array<string,mixed> */
    private function copyAlbumFile(array $file): array
    {
        $list = self::fsidsFormatNotUk((int) ($file['fsid'] ?? 0));
        $json = $this->apiPostForm(self::ALBUM_API_URL . '/copyfile', [], [
            'album_id' => (string) ($file['album_id'] ?? ''),
            'tid' => (string) ($file['tid'] ?? ''),
            'uk' => (string) ($file['uk'] ?? ''),
            'list' => $list,
        ]);
        $items = is_array($json['list'] ?? null) ? $json['list'] : [];
        if (!isset($items[0]) || !is_array($items[0])) {
            throw new \RuntimeException('copyfile returned empty list');
        }
        $cf = $items[0];
        $ctime = (int) ($cf['ctime'] ?? 0);
        return [
            'fsid' => (int) ($cf['fsid'] ?? 0),
            'path' => (string) ($cf['path'] ?? ''),
            'size' => (int) ($file['size'] ?? 0),
            'ctime' => $ctime,
            'mtime' => $ctime,
            'thumburl' => is_array($file['thumburl'] ?? null) ? $file['thumburl'] : [],
        ];
    }

    private function joinAlbum(string $code): void
    {
        $inv = $this->apiGet(self::ALBUM_API_URL . '/querypcode', [
            'pcode' => $code,
            'web' => '1',
        ]);
        $inviteCode = (string) ($inv['pdata']['invite_code'] ?? '');
        $join = $this->apiGet(self::ALBUM_API_URL . '/join', ['invite_code' => $inviteCode]);
        $albumId = (string) ($join['album_id'] ?? '');
        if ($albumId !== '') {
            $this->getAlbumDetail($albumId);
        }
    }

    // ------------------------------------------------------------------
    // Object mapping / resolution
    // ------------------------------------------------------------------

    private static function normalize(string $path): string
    {
        return Path::fixAndClean('/' . ltrim($path, '/'));
    }

    private static function getFileName(string $path): string
    {
        $pos = strrpos($path, '/');
        return $pos === false ? $path : substr($path, $pos + 1);
    }

    private static function fsidsFormatNotUk(int $fsid): string
    {
        return '[{"fsid":' . $fsid . '}]';
    }

    private static function getTid(): string
    {
        return '3' . time() . random_int(1000000, 9999999);
    }

    /** @param array<string,mixed> $album */
    private function albumToObj(array $album, string $path): Obj
    {
        $obj = new Obj();
        $obj->id = 'album:' . (string) ($album['album_id'] ?? '');
        $obj->name = (string) ($album['title'] ?? '');
        $obj->isDir = true;
        $obj->size = 0;
        $obj->modified = (int) ($album['mtime'] ?? 0);
        $obj->created = (int) ($album['create_time'] ?? 0);
        $obj->path = $path;
        $obj->provider = 'BaiduPhoto';
        return $obj;
    }

    /** @param array<string,mixed> $file */
    private function fileToObj(array $file, string $path, bool $albumFile = false): Obj
    {
        $obj = new Obj();
        $fsid = (string) ($file['fsid'] ?? '');
        $obj->id = $albumFile ? ('afile:' . $fsid) : $fsid;
        $name = self::getFileName((string) ($file['path'] ?? ''));
        $obj->name = $name !== '' ? $name : $fsid;
        $obj->size = (int) ($file['size'] ?? 0);
        $obj->isDir = false;
        $obj->modified = (int) ($file['mtime'] ?? 0);
        $obj->created = (int) ($file['ctime'] ?? 0);
        $thumbs = $file['thumburl'] ?? [];
        if (is_array($thumbs) && isset($thumbs[0])) {
            $obj->thumb = (string) $thumbs[0];
        }
        $obj->path = $path;
        $obj->provider = 'BaiduPhoto';
        return $obj;
    }

    /** @return array<string,mixed> */
    private function metaToObj(array $meta, string $path): Obj
    {
        $kind = (string) ($meta['kind'] ?? '');
        if ($kind === 'root') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = 'root';
            $obj->path = $path;
            $obj->provider = 'BaiduPhoto';
            return $obj;
        }
        if ($kind === 'album') {
            return $this->albumToObj(is_array($meta['album'] ?? null) ? $meta['album'] : [], $path);
        }
        if ($kind === 'file') {
            return $this->fileToObj(is_array($meta['file'] ?? null) ? $meta['file'] : [], $path, false);
        }
        if ($kind === 'albumfile') {
            return $this->fileToObj(is_array($meta['file'] ?? null) ? $meta['file'] : [], $path, true);
        }
        throw new \RuntimeException('object not found');
    }

    /** @return array<string,mixed> */
    private function resolveMeta(string $path): array
    {
        $path = self::normalize($path);
        if (isset($this->pathCache[$path])) {
            return $this->pathCache[$path];
        }
        if ($path === '/') {
            if ($this->albumIdConfig !== '') {
                $album = $this->getAlbumDetail(explode('|', $this->albumIdConfig)[0]);
                $this->pathCache['/'] = ['kind' => 'album', 'album' => $album];
            } else {
                $this->pathCache['/'] = ['kind' => 'root'];
            }
            return $this->pathCache['/'];
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        $parentMeta = $this->resolveMeta($parent);
        $kind = (string) ($parentMeta['kind'] ?? '');
        if ($kind !== 'root' && $kind !== 'album') {
            throw new \RuntimeException('object not found');
        }
        $this->list($parent);
        if (isset($this->pathCache[$path])) {
            return $this->pathCache[$path];
        }
        // Names in Baidu Photo are derived from paths; search cached children by name.
        foreach ($this->pathCache as $p => $meta) {
            if ($p !== '/' && str_starts_with($p, rtrim($parent, '/') . '/') && Path::base($p) === $name) {
                return $meta;
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function list(string $dir): array
    {
        $dir = self::normalize($dir);
        $meta = $this->resolveMeta($dir);
        $kind = (string) ($meta['kind'] ?? '');
        $out = [];
        if ($kind === 'root') {
            if ($this->showType !== 'root_only_file') {
                foreach ($this->getAllAlbum() as $album) {
                    $title = (string) ($album['title'] ?? '');
                    if ($title === '') {
                        $title = (string) ($album['album_id'] ?? '');
                    }
                    if ($title === '') {
                        continue;
                    }
                    $child = Path::join($dir, $title);
                    $this->pathCache[$child] = ['kind' => 'album', 'album' => $album];
                    $out[] = $this->albumToObj($album, $child);
                }
            }
            if ($this->showType !== 'root_only_album') {
                foreach ($this->getAllFile() as $file) {
                    $name = self::getFileName((string) ($file['path'] ?? ''));
                    if ($name === '') {
                        $name = (string) ($file['fsid'] ?? '');
                    }
                    if ($name === '') {
                        continue;
                    }
                    $child = Path::join($dir, $name);
                    $this->pathCache[$child] = ['kind' => 'file', 'file' => $file];
                    $out[] = $this->fileToObj($file, $child, false);
                }
            }
            return $out;
        }
        if ($kind === 'album') {
            $album = is_array($meta['album'] ?? null) ? $meta['album'] : [];
            foreach ($this->getAllAlbumFile($album, '') as $file) {
                $name = self::getFileName((string) ($file['path'] ?? ''));
                if ($name === '') {
                    $name = (string) ($file['fsid'] ?? '');
                }
                if ($name === '') {
                    continue;
                }
                $child = Path::join($dir, $name);
                $this->pathCache[$child] = ['kind' => 'albumfile', 'file' => $file, 'album' => $album];
                $out[] = $this->fileToObj($file, $child, true);
            }
            return $out;
        }
        throw new \RuntimeException('not a directory');
    }

    public function get(string $path): Obj
    {
        $path = self::normalize($path);
        return $this->metaToObj($this->resolveMeta($path), $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $meta = $this->resolveMeta($path);
        $kind = (string) ($meta['kind'] ?? '');
        if ($kind === 'file') {
            return $this->linkFile(is_array($meta['file'] ?? null) ? $meta['file'] : [], $file, $args);
        }
        if ($kind === 'albumfile') {
            $afile = is_array($meta['file'] ?? null) ? $meta['file'] : [];
            if ((int) ($afile['uk'] ?? 0) !== $this->uk) {
                $rootFile = $this->copyAlbumFile($afile);
                return $this->linkFile($rootFile, $file, $args);
            }
            return $this->linkFile($afile, $file, $args);
        }
        throw new \RuntimeException('not a file');
    }

    /**
     * @param array<string,mixed> $file
     * @return array{kind:string,url:string,headers:array<string,string>,contentLength:int}
     */
    private function linkFile(array $file, Obj $obj, array $args): array
    {
        $ua = self::UA;
        $hdr = $args['header'] ?? [];
        if (is_array($hdr)) {
            foreach ($hdr as $k => $v) {
                if (strtolower((string) $k) === 'user-agent' && is_string($v) && $v !== '') {
                    $ua = $v;
                    break;
                }
            }
        }
        $headers = ['User-Agent' => $ua];
        $ip = trim((string) ($args['ip'] ?? ''));
        if ($ip !== '' && !in_array($ip, ['127.0.0.1', '::1'], true)) {
            $headers['X-Forwarded-For'] = $ip;
        }
        $json = $this->apiGet(self::FILE_API_URL_V2 . '/download', [
            'fsid' => (string) (int) ($file['fsid'] ?? 0),
        ], $headers);
        $dlink = (string) ($json['dlink'] ?? '');
        if ($dlink === '') {
            throw new \RuntimeException('empty download url');
        }
        return [
            'kind' => 'remote',
            'url' => $dlink,
            'headers' => [
                'User-Agent' => $ua,
                'Referer' => 'https://photo.baidu.com/',
            ],
            'contentLength' => $obj->size,
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $meta = $this->resolveMeta($parentDir);
        if (($meta['kind'] ?? '') !== 'root') {
            throw new \RuntimeException('not support');
        }
        if (preg_match('/join:([\S]*)/i', $name, $m)) {
            $this->joinAlbum($m[1]);
        } else {
            $this->createAlbum($name);
        }
        $this->pathCache = $this->rebuildRootCache();
    }

    /** @return array<string,array<string,mixed>> */
    private function rebuildRootCache(): array
    {
        if ($this->albumIdConfig !== '') {
            return ['/' => ['kind' => 'album', 'album' => $this->getAlbumDetail(explode('|', $this->albumIdConfig)[0])]];
        }
        return ['/' => ['kind' => 'root']];
    }

    public function rename(string $path, string $newName): void
    {
        $meta = $this->resolveMeta($path);
        if (($meta['kind'] ?? '') !== 'album') {
            throw new \RuntimeException('not support');
        }
        $this->setAlbumName(is_array($meta['album'] ?? null) ? $meta['album'] : [], $newName);
        $this->pathCache = $this->rebuildRootCache();
    }

    public function remove(string $path, bool $isDir): void
    {
        $meta = $this->resolveMeta($path);
        $kind = (string) ($meta['kind'] ?? '');
        if ($kind === 'file') {
            $this->deleteFile(is_array($meta['file'] ?? null) ? $meta['file'] : []);
        } elseif ($kind === 'albumfile') {
            $this->deleteAlbumFile(is_array($meta['file'] ?? null) ? $meta['file'] : []);
        } elseif ($kind === 'album') {
            $this->deleteAlbum(is_array($meta['album'] ?? null) ? $meta['album'] : []);
        } else {
            throw new \RuntimeException('not support');
        }
        $this->pathCache = $this->rebuildRootCache();
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $src = $this->resolveMeta($srcPath);
        $dst = $this->resolveMeta($dstDir);
        $sk = (string) ($src['kind'] ?? '');
        $dk = (string) ($dst['kind'] ?? '');
        if ($sk === 'file') {
            if ($dk === 'album') {
                $this->addAlbumFile(is_array($dst['album'] ?? null) ? $dst['album'] : [], is_array($src['file'] ?? null) ? $src['file'] : []);
            } else {
                throw new \RuntimeException('not support');
            }
        } elseif ($sk === 'albumfile') {
            $afile = is_array($src['file'] ?? null) ? $src['file'] : [];
            if ($dk === 'root') {
                $this->copyAlbumFile($afile);
            } elseif ($dk === 'album') {
                $rootFile = $this->copyAlbumFile($afile);
                $this->addAlbumFile(is_array($dst['album'] ?? null) ? $dst['album'] : [], $rootFile);
            } else {
                throw new \RuntimeException('not support');
            }
        } else {
            throw new \RuntimeException('not support');
        }
        $this->pathCache = $this->rebuildRootCache();
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $src = $this->resolveMeta($srcPath);
        $dst = $this->resolveMeta($dstDir);
        if (($src['kind'] ?? '') !== 'albumfile') {
            throw new \RuntimeException('not support');
        }
        if (!in_array((string) ($dst['kind'] ?? ''), ['album', 'root'], true)) {
            throw new \RuntimeException('not support');
        }
        $afile = is_array($src['file'] ?? null) ? $src['file'] : [];
        if ((string) $dst['kind'] === 'root') {
            $this->copyAlbumFile($afile);
        } else {
            $rootFile = $this->copyAlbumFile($afile);
            $this->addAlbumFile(is_array($dst['album'] ?? null) ? $dst['album'] : [], $rootFile);
        }
        try {
            $this->deleteAlbumFile($afile);
        } catch (\Throwable) {
        }
        $this->pathCache = $this->rebuildRootCache();
    }

    private static function uploadMultipart(string $url, array $query, string $fileName, string $data): array
    {
        $boundary = '----OpenListBaiduPhoto' . bin2hex(random_bytes(12));
        $safeName = str_replace(['"', "\r", "\n"], '', $fileName);
        $body = '--' . $boundary . "\r\n"
            . 'Content-Disposition: form-data; name="file"; filename="' . $safeName . '"' . "\r\n"
            . "Content-Type: application/octet-stream\r\n\r\n"
            . $data . "\r\n"
            . '--' . $boundary . "--\r\n";
        return ['url' => self::buildUrl($url, $query), 'body' => $body, 'contentType' => 'multipart/form-data; boundary=' . $boundary];
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $size = (int) @filesize($sourceFile);
        if ($size === 0) {
            throw new \RuntimeException('file size cannot be zero');
        }
        $default = 1 << 22;
        $sliceSize = 1 << 18;
        $count = 1;
        if ($size > $default) {
            $count = (int) ceil($size / $default);
        }
        $lastBlockSize = $size % $default;
        if ($lastBlockSize === 0) {
            $lastBlockSize = $default;
        }
        $contentMd5 = (string) md5_file($sourceFile);
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        $sliceMd5List = [];
        $sliceMd5 = '';
        try {
            $first = fread($fh, min($sliceSize, $size));
            $sliceMd5 = md5($first === false ? '' : $first);
            for ($i = 0; $i < $count; $i++) {
                $len = ($i === $count - 1) ? $lastBlockSize : $default;
                fseek($fh, $i * $default);
                $chunk = fread($fh, $len);
                if ($chunk === false || strlen($chunk) !== $len) {
                    throw new \RuntimeException('failed to read upload file slice');
                }
                $sliceMd5List[] = md5($chunk);
            }
        } finally {
            fclose($fh);
        }
        $blockListStr = (string) json_encode($sliceMd5List, JSON_UNESCAPED_SLASHES);
        $params = [
            'autoinit' => '1',
            'isdir' => '0',
            'rtype' => '1',
            'ctype' => '11',
            'path' => '/' . $name,
            'size' => (string) $size,
            'slice-md5' => $sliceMd5,
            'content-md5' => $contentMd5,
            'block_list' => $blockListStr,
        ];
        $pre = $this->apiPostForm(self::FILE_API_URL_V1 . '/precreate', ['bdstoken' => $this->bdstoken], $params);
        $returnType = (int) ($pre['return_type'] ?? 0);
        if ($returnType !== 1 && $returnType !== 2 && $returnType !== 3) {
            throw new \RuntimeException('not support');
        }
        if ($returnType === 1) {
            $uploadId = (string) ($pre['uploadid'] ?? '');
            $blockList = is_array($pre['block_list'] ?? null) ? $pre['block_list'] : [];
            foreach ($blockList as $partseq) {
                $partseq = (int) $partseq;
                if ($partseq < 0) {
                    continue;
                }
                $offset = $partseq * $default;
                $len = ($partseq + 1 === $count) ? $lastBlockSize : $default;
                $fh = @fopen($sourceFile, 'rb');
                if ($fh === false) {
                    throw new \RuntimeException('failed to open upload file');
                }
                try {
                    fseek($fh, $offset);
                    $chunk = fread($fh, $len);
                } finally {
                    fclose($fh);
                }
                if ($chunk === false || strlen($chunk) !== $len) {
                    throw new \RuntimeException('failed to read upload slice');
                }
                $uploadParams = [
                    'method' => 'upload',
                    'path' => $params['path'],
                    'partseq' => (string) $partseq,
                    'uploadid' => $uploadId,
                    'app_id' => '16051585',
                ];
                $mp = self::uploadMultipart('https://c3.pcs.baidu.com/rest/2.0/pcs/superfile2', $uploadParams, $name, $chunk);
                $lastErr = null;
                $ok = false;
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    try {
                        $res = $this->rawRequest('POST', $mp['url'], [], $mp['body'], [
                            'Content-Type' => $mp['contentType'],
                            'Content-Length: ' . strlen($mp['body']),
                            'Expect:',
                        ], ['timeout' => 300, 'follow' => false]);
                        $json = is_array($res['json']) ? $res['json'] : [];
                        $this->checkErrnor($json);
                        $ok = true;
                        break;
                    } catch (\Throwable $e) {
                        $lastErr = $e;
                        if ($attempt < 2) {
                            usleep((int) (1000000 * (1 << $attempt)));
                        }
                    }
                }
                if (!$ok) {
                    throw $lastErr ?? new \RuntimeException('upload part failed');
                }
            }
            $params['uploadid'] = $uploadId;
            $create = $this->apiPostForm(self::FILE_API_URL_V1 . '/create', ['bdstoken' => $this->bdstoken], $params);
            $rootFile = self::uploadDataToFile(is_array($create['data'] ?? null) ? $create['data'] : []);
        } elseif ($returnType === 2) {
            $params['uploadid'] = (string) ($pre['uploadid'] ?? '');
            $create = $this->apiPostForm(self::FILE_API_URL_V1 . '/create', ['bdstoken' => $this->bdstoken], $params);
            $rootFile = self::uploadDataToFile(is_array($create['data'] ?? null) ? $create['data'] : []);
        } else {
            $rootFile = self::uploadDataToFile(is_array($pre['data'] ?? null) ? $pre['data'] : []);
        }
        $dst = $this->resolveMeta($dstDir);
        if (($dst['kind'] ?? '') === 'album') {
            $this->addAlbumFile(is_array($dst['album'] ?? null) ? $dst['album'] : [], $rootFile);
        }
        $this->pathCache = $this->rebuildRootCache();
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private static function uploadDataToFile(array $data): array
    {
        return [
            'fsid' => (int) ($data['fs_id'] ?? ($data['fsid'] ?? 0)),
            'path' => (string) ($data['path'] ?? ''),
            'size' => (int) ($data['size'] ?? 0),
            'ctime' => (int) ($data['ctime'] ?? 0),
            'mtime' => (int) ($data['mtime'] ?? 0),
            'thumburl' => [],
        ];
    }
}
