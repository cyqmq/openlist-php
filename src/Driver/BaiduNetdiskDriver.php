<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;
use OpenList\Support\Util;

/**
 * Port of drivers/baidu_netdisk (Baidu Netdisk / xpan API).
 *
 * Features: online or local OAuth token refresh + errno-based automatic refresh
 * retry, root_folder_path mapping, paginated listing (optional video filter),
 * official/crack/crack_video download links, mkdir/move/rename/copy/delete,
 * precreate + multipart slice upload + create flow with dynamic upload domain
 * lookup and uploadid-expired restart, quota details.
 *
 * Notes:
 *  - Slice uploads run sequentially (upstream uses an errgroup with
 *    upload_thread concurrency); retry/backoff and uploadid-expired restart are
 *    preserved.
 *  - Partial upload progress (uploadid, block list, remaining slices) is saved
 *    via UploadCheckpoint and resumed across independent put() calls; stale
 *    uploadids are reset through the existing precreate restart flow.
 *  - Rotated tokens are kept in memory only.
 */
final class BaiduNetdiskDriver extends AbstractDriver
{
    private const UPLOAD_FALLBACK_API = 'https://d.pcs.baidu.com';
    private const UPLOAD_ID_EXPIRED = '__BAIDU_UPLOAD_ID_EXPIRED__';

    private string $refreshToken = '';
    private string $accessToken = '';
    private bool $useOnlineApi = true;
    private string $apiAddress = 'https://api.oplist.org/baiduyun/renewapi';
    private string $clientId = '';
    private string $clientSecret = '';
    private string $orderBy = '';
    private string $orderDirection = '';
    private string $downloadApi = 'official';
    private string $customCrackUA = 'netdisk';
    private int $uploadThread = 3;
    private int $uploadSliceTimeout = 60;
    private string $uploadApi = self::UPLOAD_FALLBACK_API;
    private bool $useDynamicUploadApi = true;
    private int $customUploadPartSize = 0;
    private bool $lowBandwidthUploadMode = false;
    private bool $onlyListVideoFile = false;
    private int $vipType = 0;
    /** @var array<string,array<string,mixed>> */
    private array $pathCache = [];

    public static function info(): array
    {
        return self::metaInfo('BaiduNetdisk');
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
        $thread = (int) $this->addStr('upload_thread', '3');
        if ($thread < 1) {
            $thread = 1;
        } elseif ($thread > 32) {
            $thread = 32;
        }
        $this->uploadThread = $thread;
        $uploadApi = trim($this->addStr('upload_api', self::UPLOAD_FALLBACK_API));
        $this->uploadApi = $uploadApi !== '' ? rtrim($uploadApi, '/') : self::UPLOAD_FALLBACK_API;
        $this->refreshToken = trim($this->addStr('refresh_token'));
        if ($this->refreshToken === '') {
            throw new \RuntimeException('refresh_token is required');
        }
        $this->accessToken = trim($this->addStr('access_token'));
        $this->orderBy = trim($this->addStr('order_by'));
        $this->orderDirection = trim($this->addStr('order_direction'));
        $dl = trim($this->addStr('download_api', 'official'));
        $this->downloadApi = in_array($dl, ['official', 'crack', 'crack_video'], true) ? $dl : 'official';
        $this->useOnlineApi = self::toBool($this->addition['use_online_api'] ?? null, true);
        $addr = trim($this->addStr('api_url_address', 'https://api.oplist.org/baiduyun/renewapi'));
        $this->apiAddress = $addr !== '' ? $addr : 'https://api.oplist.org/baiduyun/renewapi';
        $this->clientId = trim($this->addStr('client_id'));
        $this->clientSecret = trim($this->addStr('client_secret'));
        $ua = trim($this->addStr('custom_crack_ua', 'netdisk'));
        $this->customCrackUA = $ua !== '' ? $ua : 'netdisk';
        $this->uploadSliceTimeout = $this->addInt('upload_timeout', 60);
        if ($this->uploadSliceTimeout <= 0) {
            $this->uploadSliceTimeout = 60;
        }
        $this->useDynamicUploadApi = self::toBool($this->addition['use_dynamic_upload_api'] ?? null, true);
        $this->customUploadPartSize = max(0, $this->addInt('custom_upload_part_size', 0));
        $this->lowBandwidthUploadMode = self::toBool($this->addition['low_bandwith_upload_mode'] ?? null, false);
        $this->onlyListVideoFile = self::toBool($this->addition['only_list_video_file'] ?? null, false);

        $res = $this->apiGet('/xpan/nas', ['method' => 'uinfo']);
        $this->vipType = (int) ($res['vip_type'] ?? 0);
    }

    private function _refreshToken(): void
    {
        if ($this->useOnlineApi && $this->apiAddress !== '') {
            $query = http_build_query([
                'refresh_ui' => $this->refreshToken,
                'server_use' => 'true',
                'driver_txt' => 'baiduyun_go',
            ], '', '&', PHP_QUERY_RFC3986);
            $url = $this->apiAddress . (str_contains($this->apiAddress, '?') ? '&' : '?') . $query;
            $res = Http::request('GET', $url, null, ['Accept: application/json'], ['timeout' => 60]);
            $json = is_array($res['json']) ? $res['json'] : [];
            $refresh = trim((string) ($json['refresh_token'] ?? ''));
            $access = trim((string) ($json['access_token'] ?? ''));
            if ($refresh === '' || $access === '') {
                $msg = trim((string) ($json['text'] ?? ($json['message'] ?? '')));
                if ($msg !== '') {
                    throw new \RuntimeException('failed to refresh token: ' . $msg);
                }
                throw new \RuntimeException('empty token returned from official API, a wrong refresh token may have been used');
            }
            $this->accessToken = $access;
            $this->refreshToken = $refresh;
            $this->persistAddition(['access_token' => $access, 'refresh_token' => $refresh]);
            return;
        }
        if ($this->clientId === '' || $this->clientSecret === '') {
            throw new \RuntimeException('empty ClientID or ClientSecret');
        }
        $query = http_build_query([
            'grant_type' => 'refresh_token',
            'refresh_token' => $this->refreshToken,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ], '', '&', PHP_QUERY_RFC3986);
        $res = Http::request('GET', 'https://openapi.baidu.com/oauth/2.0/token?' . $query, null, ['Accept: application/json'], ['timeout' => 60]);
        $json = is_array($res['json']) ? $res['json'] : [];
        if (!empty($json['error'])) {
            throw new \RuntimeException((string) $json['error'] . ' : ' . (string) ($json['error_description'] ?? ''));
        }
        $refresh = trim((string) ($json['refresh_token'] ?? ''));
        $access = trim((string) ($json['access_token'] ?? ''));
        if ($refresh === '') {
            throw new \RuntimeException('__empty_token__');
        }
        $this->accessToken = $access;
        $this->refreshToken = $refresh;
        $this->persistAddition(['access_token' => $access, 'refresh_token' => $refresh]);
    }

    private function refreshToken(): void
    {
        try {
            $this->_refreshToken();
        } catch (\Throwable $e) {
            if ($e->getMessage() === '__empty_token__') {
                $this->_refreshToken();
                return;
            }
            throw $e;
        }
    }

    /**
     * @param array<string,string> $params
     * @param array<string,string>|null $form
     * @return array<string,mixed>
     */
    private function request(string $furl, string $method, array $params = [], ?array $form = null): array
    {
        $lastErr = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($attempt > 0) {
                usleep((int) (1000000 * (1 << ($attempt - 1))));
            }
            $query = ['access_token' => $this->accessToken];
            foreach ($params as $k => $v) {
                $query[$k] = $v;
            }
            $url = $furl . (str_contains($furl, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            $headers = [];
            $body = null;
            if ($method === 'POST' && $form !== null) {
                $body = http_build_query($form, '', '&', PHP_QUERY_RFC3986);
                $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            }
            $res = Http::request($method, $url, $body, $headers, ['timeout' => 300]);
            $json = is_array($res['json']) ? $res['json'] : [];
            $errno = (int) ($json['errno'] ?? 0);
            if ($errno !== 0) {
                if (in_array($errno, [111, -6, 20016, 20017], true)) {
                    try {
                        $this->refreshToken();
                    } catch (\Throwable $e) {
                        throw $e;
                    }
                    $lastErr = new \RuntimeException(sprintf('req: [%s] ,errno: %d, refer to https://pan.baidu.com/union/doc/', $furl, $errno));
                    continue;
                }
                if ($errno === 31023 && $this->downloadApi === 'crack_video') {
                    return $json;
                }
                $lastErr = new \RuntimeException(sprintf('req: [%s] ,errno: %d, refer to https://pan.baidu.com/union/doc/', $furl, $errno));
                continue;
            }
            return $json;
        }
        throw $lastErr ?? new \RuntimeException('baidu request failed');
    }

    /** @return array<string,mixed> */
    private function apiGet(string $pathname, array $params = []): array
    {
        return $this->request('https://pan.baidu.com/rest/2.0' . $pathname, 'GET', $params);
    }

    /** @return array<string,mixed> */
    private function postForm(string $pathname, array $params, array $form): array
    {
        return $this->request('https://pan.baidu.com/rest/2.0' . $pathname, 'POST', $params, $form);
    }

    private static function normalize(string $path): string
    {
        return Path::fixAndClean('/' . ltrim($path, '/'));
    }

    private function remotePath(string $internal): string
    {
        $internal = self::normalize($internal);
        $root = $this->rootPath();
        if ($root === '/' || $root === '') {
            return $internal;
        }
        return $internal === '/' ? $root : Path::join($root, $internal);
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath = ''): Obj
    {
        $path = (string) ($f['path'] ?? '');
        $name = (string) ($f['server_filename'] ?? '');
        if ($name === '') {
            $name = Path::base($path);
        }
        $mod = (int) ($f['server_mtime'] ?? 0);
        if ($mod === 0) {
            $mod = (int) ($f['mtime'] ?? 0);
        }
        $ctime = (int) ($f['server_ctime'] ?? 0);
        if ($ctime === 0) {
            $ctime = (int) ($f['ctime'] ?? 0);
        }
        $obj = new Obj();
        $obj->id = (string) ($f['fs_id'] ?? '');
        $obj->name = $name;
        $obj->size = (int) ($f['size'] ?? 0);
        $obj->isDir = (int) ($f['isdir'] ?? 0) === 1;
        $obj->modified = $mod;
        $obj->created = $ctime;
        $obj->thumb = (string) ($f['thumbs']['url3'] ?? '');
        $obj->path = $internalPath;
        $obj->provider = 'BaiduNetdisk';
        return $obj;
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $dir): array
    {
        $start = 0;
        $limit = 1000;
        $params = [
            'method' => 'list',
            'dir' => $dir,
            'web' => 'web',
        ];
        if ($this->orderBy !== '') {
            $params['order'] = $this->orderBy;
            if ($this->orderDirection === 'desc') {
                $params['desc'] = '1';
            }
        }
        $out = [];
        for ($guard = 0; $guard < 10000; $guard++) {
            $params['start'] = (string) $start;
            $params['limit'] = (string) $limit;
            $resp = $this->apiGet('/xpan/file', $params);
            $list = is_array($resp['list'] ?? null) ? $resp['list'] : [];
            if ($list === []) {
                break;
            }
            foreach ($list as $file) {
                if (!is_array($file)) {
                    continue;
                }
                if ($this->onlyListVideoFile) {
                    if ((int) ($file['isdir'] ?? 0) !== 1 && (int) ($file['category'] ?? 0) !== 1) {
                        continue;
                    }
                }
                $out[] = $file;
            }
            if (count($list) < $limit) {
                break;
            }
            $start += $limit;
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function resolveInfo(string $path): array
    {
        $path = self::normalize($path);
        if ($path === '/') {
            return ['path' => $this->remotePath('/'), 'isdir' => 1, 'server_filename' => 'root', 'size' => 0, 'fs_id' => 0];
        }
        if (isset($this->pathCache[$path])) {
            return $this->pathCache[$path];
        }
        $parentRemote = $this->remotePath('/');
        $cur = '';
        $info = null;
        foreach (explode('/', trim($path, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $cur .= '/' . $seg;
            if (isset($this->pathCache[$cur])) {
                $info = $this->pathCache[$cur];
                $parentRemote = (string) ($info['path'] ?? $parentRemote);
                continue;
            }
            $found = null;
            foreach ($this->getFiles($parentRemote) as $f) {
                $name = (string) ($f['server_filename'] ?? '');
                if ($name === '') {
                    $name = Path::base((string) ($f['path'] ?? ''));
                }
                if ($name === $seg) {
                    $found = $f;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $this->pathCache[$cur] = $found;
            $info = $found;
            $parentRemote = (string) ($found['path'] ?? Path::join($parentRemote, $seg));
        }
        if ($info === null) {
            throw new \RuntimeException('object not found');
        }
        return $info;
    }

    public function list(string $dir): array
    {
        $dir = self::normalize($dir);
        $remote = $this->remotePath($dir);
        $out = [];
        foreach ($this->getFiles($remote) as $f) {
            $name = (string) ($f['server_filename'] ?? '');
            if ($name === '') {
                $name = Path::base((string) ($f['path'] ?? ''));
            }
            if ($name === '') {
                continue;
            }
            $child = Path::join($dir, $name);
            $this->pathCache[$child] = $f;
            $out[] = $this->fileToObj($f, $child);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = self::normalize($path);
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = '0';
            $obj->provider = 'BaiduNetdisk';
            return $obj;
        }
        return $this->fileToObj($this->resolveInfo($path), $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        if ($this->downloadApi === 'crack') {
            return $this->linkCrack($path, $file);
        }
        if ($this->downloadApi === 'crack_video') {
            return $this->linkCrackVideo($path, $file);
        }
        return $this->linkOfficial($path, $file);
    }

    /** @return array{kind:string,url:string,headers:array<string,string>,contentLength:int} */
    private function linkOfficial(string $path, Obj $file): array
    {
        $id = $file->id !== '' ? $file->id : (string) ($this->resolveInfo($path)['fs_id'] ?? '');
        if ($id === '') {
            throw new \RuntimeException('missing fs_id');
        }
        $resp = $this->apiGet('/xpan/multimedia', [
            'method' => 'filemetas',
            'fsids' => '[' . $id . ']',
            'dlink' => '1',
        ]);
        $list = is_array($resp['list'] ?? null) ? $resp['list'] : [];
        $dlink = (string) ($list[0]['dlink'] ?? '');
        if ($dlink === '') {
            throw new \RuntimeException('empty dlink');
        }
        $u = $dlink . '&access_token=' . $this->accessToken;
        $res = Http::request('HEAD', $u, null, ['User-Agent: pan.baidu.com'], ['follow' => false, 'timeout' => 60]);
        $location = (string) ($res['headers']['location'] ?? '');
        if ($location === '') {
            $location = $u;
        }
        return [
            'kind' => 'remote',
            'url' => $location,
            'headers' => ['User-Agent' => 'pan.baidu.com'],
            'contentLength' => $file->size,
        ];
    }

    /** @return array{kind:string,url:string,headers:array<string,string>,contentLength:int} */
    private function linkCrack(string $path, Obj $file): array
    {
        $remote = $this->remotePath($path);
        $resp = $this->request('https://pan.baidu.com/api/filemetas', 'GET', [
            'target' => (string) json_encode([$remote], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'dlink' => '1',
            'web' => '5',
            'origin' => 'dlna',
        ]);
        $info = is_array($resp['info'] ?? null) ? $resp['info'] : [];
        $dlink = (string) ($info[0]['dlink'] ?? '');
        if ($dlink === '') {
            throw new \RuntimeException('empty dlink');
        }
        return [
            'kind' => 'remote',
            'url' => $dlink,
            'headers' => ['User-Agent' => $this->customCrackUA],
            'contentLength' => $file->size,
        ];
    }

    /** @return array{kind:string,url:string,headers:array<string,string>,contentLength:int} */
    private function linkCrackVideo(string $path, Obj $file): array
    {
        $id = $file->id !== '' ? $file->id : (string) ($this->resolveInfo($path)['fs_id'] ?? '');
        $resp = $this->request('https://pan.baidu.com/api/mediainfo', 'GET', [
            'type' => 'VideoURL',
            'path' => $this->remotePath($path),
            'fs_id' => $id,
            'devuid' => '0%1',
            'clienttype' => '1',
            'channel' => 'android_15_25010PN30C_bd-netdisk_1523a',
            'nom3u8' => '1',
            'dlink' => '1',
            'media' => '1',
            'origin' => 'dlna',
        ]);
        $info = is_array($resp['info'] ?? null) ? $resp['info'] : [];
        $dlink = (string) ($info['dlink'] ?? '');
        if ($dlink === '') {
            throw new \RuntimeException('empty dlink');
        }
        return [
            'kind' => 'remote',
            'url' => $dlink,
            'headers' => ['User-Agent' => $this->customCrackUA],
            'contentLength' => $file->size,
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $path = $this->remotePath(Path::join($parentDir, $name));
        $this->create($path, 0, 1, '', '', 0, 0);
        $this->pathCache = [];
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = self::normalize($srcPath);
        $data = [[
            'path' => $this->remotePath($srcPath),
            'dest' => $this->remotePath($dstDir),
            'newname' => Path::base($srcPath),
        ]];
        $this->manage('move', $data);
        $this->pathCache = [];
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $data = [[
            'path' => $this->remotePath($path),
            'newname' => $newName,
        ]];
        $this->manage('rename', $data);
        $this->pathCache = [];
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = self::normalize($srcPath);
        $base = Path::base($srcPath);
        $data = [[
            'path' => $this->remotePath($srcPath),
            'dest' => $this->remotePath($dstDir),
            'newname' => $base,
        ]];
        $this->manage('copy', $data);
        $this->pathCache = [];
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $this->manage('delete', [$this->remotePath($path)]);
        $this->pathCache = [];
    }

    /** @param array<int,mixed> $filelist */
    private function manage(string $opera, array $filelist): void
    {
        $params = [
            'method' => 'filemanager',
            'opera' => $opera,
        ];
        $form = [
            'async' => '0',
            'filelist' => (string) json_encode($filelist, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'ondup' => 'fail',
        ];
        $this->postForm('/xpan/file', $params, $form);
    }

    private function create(string $path, int $size, int $isdir, string $uploadid, string $blockList, int $mtime, int $ctime): array
    {
        $form = [
            'path' => $path,
            'size' => (string) $size,
            'isdir' => (string) $isdir,
            'rtype' => '3',
        ];
        if ($mtime !== 0 && $ctime !== 0) {
            self::joinTime($form, $ctime, $mtime);
        }
        if ($uploadid !== '') {
            $form['uploadid'] = $uploadid;
        }
        if ($blockList !== '') {
            $form['block_list'] = $blockList;
        }
        return $this->postForm('/xpan/file', ['method' => 'create'], $form);
    }

    /** @param array<string,string> $form */
    private static function joinTime(array &$form, int $ctime, int $mtime): void
    {
        $form['local_mtime'] = (string) $mtime;
        $form['local_ctime'] = (string) $ctime;
    }

    private function getSliceSize(int $filesize): int
    {
        $default = 4 * 1024 * 1024;
        $vip = 16 * 1024 * 1024;
        $svip = 32 * 1024 * 1024;
        $maxSliceNum = 2048;
        $step = 1024 * 1024;
        if ($this->vipType === 0) {
            return $default;
        }
        if ($this->customUploadPartSize !== 0) {
            if ($this->customUploadPartSize < $default) {
                return $default;
            }
            if ($this->vipType === 1 && $this->customUploadPartSize > $vip) {
                return $vip;
            }
            if ($this->vipType === 2 && $this->customUploadPartSize > $svip) {
                return $svip;
            }
            return $this->customUploadPartSize;
        }
        $maxSliceSize = $default;
        if ($this->vipType === 1) {
            $maxSliceSize = $vip;
        } elseif ($this->vipType === 2) {
            $maxSliceSize = $svip;
        }
        if ($this->lowBandwidthUploadMode) {
            $size = $default;
            while ($size <= $maxSliceSize) {
                if ($filesize <= $maxSliceNum * $size) {
                    return $size;
                }
                $size += $step;
            }
        }
        return $maxSliceSize;
    }

    private function getUploadUrl(string $path, string $uploadId): string
    {
        if (!$this->useDynamicUploadApi || $uploadId === '') {
            return $this->uploadApi;
        }
        try {
            return $this->requestForUploadUrl($path, $uploadId);
        } catch (\Throwable) {
            return $this->uploadApi;
        }
    }

    private function requestForUploadUrl(string $path, string $uploadId): string
    {
        $resp = $this->request('https://d.pcs.baidu.com/rest/2.0/pcs/file', 'GET', [
            'method' => 'locateupload',
            'appid' => '250528',
            'path' => $path,
            'uploadid' => $uploadId,
            'upload_version' => '2.0',
        ]);
        $uploadUrl = '';
        if (!empty($resp['servers'][0]['server'])) {
            $uploadUrl = (string) $resp['servers'][0]['server'];
        } elseif (!empty($resp['bak_servers'][0]['server'])) {
            $uploadUrl = (string) $resp['bak_servers'][0]['server'];
        }
        if ($uploadUrl === '') {
            throw new \RuntimeException('upload URL is empty');
        }
        return rtrim($uploadUrl, '/');
    }

    /**
     * @return array<string,mixed>
     */
    private function precreate(string $path, int $streamSize, string $blockListStr, string $contentMd5, string $sliceMd5, int $ctime, int $mtime): array
    {
        $params = ['method' => 'precreate'];
        $form = [
            'path' => $path,
            'size' => (string) $streamSize,
            'isdir' => '0',
            'autoinit' => '1',
            'rtype' => '3',
            'block_list' => $blockListStr,
        ];
        if ($contentMd5 !== '' && $sliceMd5 !== '') {
            $form['content-md5'] = $contentMd5;
            $form['slice-md5'] = $sliceMd5;
        }
        self::joinTime($form, $ctime, $mtime);
        $resp = $this->postForm('/xpan/file', $params, $form);
        $returnType = (int) ($resp['return_type'] ?? 0);
        $blockList = [];
        if (is_array($resp['block_list'] ?? null)) {
            foreach ($resp['block_list'] as $b) {
                $blockList[] = (int) $b;
            }
        }
        return [
            'return_type' => $returnType,
            'path' => (string) ($resp['path'] ?? $path),
            'uploadid' => (string) ($resp['uploadid'] ?? ''),
            'block_list' => $blockList,
            'file' => is_array($resp['info'] ?? null) ? $resp['info'] : [],
            'upload_url' => '',
        ];
    }

    private function uploadSlice(string $uploadUrl, array $params, string $fileName, string $data): void
    {
        $boundary = '----OpenListBaidu' . bin2hex(random_bytes(12));
        $safeName = str_replace(['"', "\r", "\n"], '', $fileName);
        $body = '--' . $boundary . "\r\n"
            . 'Content-Disposition: form-data; name="file"; filename="' . $safeName . '"' . "\r\n"
            . "Content-Type: application/octet-stream\r\n\r\n"
            . $data . "\r\n"
            . '--' . $boundary . "--\r\n";
        $url = rtrim($uploadUrl, '/') . '/rest/2.0/pcs/superfile2?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $res = Http::request('POST', $url, $body, [
            'Content-Type: multipart/form-data; boundary=' . $boundary,
            'Content-Length: ' . strlen($body),
            'Expect:',
        ], ['timeout' => $this->uploadSliceTimeout > 0 ? $this->uploadSliceTimeout : 60, 'follow' => false]);
        $respStr = $res['body'];
        $lower = strtolower($respStr);
        if (str_contains($lower, 'uploadid')
            && (str_contains($lower, 'invalid') || str_contains($lower, 'expired') || str_contains($lower, 'not found'))) {
            throw new \RuntimeException(self::UPLOAD_ID_EXPIRED);
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $errCode = (int) ($json['error_code'] ?? 0);
        $errNo = (int) ($json['errno'] ?? 0);
        if ($errCode !== 0 || $errNo !== 0) {
            throw new \RuntimeException('error uploading to baidu, response=' . $respStr);
        }
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $size = (int) @filesize($sourceFile);
        if ($size < 1) {
            throw new \RuntimeException('empty files are not allowed by baidu netdisk');
        }
        $sliceSize = $this->getSliceSize($size);
        $count = 1;
        if ($size > $sliceSize) {
            $count = (int) ceil($size / $sliceSize);
        }
        $lastBlockSize = $size % $sliceSize;
        if ($lastBlockSize === 0) {
            $lastBlockSize = $sliceSize;
        }
        $contentMd5 = (string) md5_file($sourceFile);
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        $sliceMd5 = '';
        $blockMd5List = [];
        try {
            $first = fread($fh, min(256 * 1024, $size));
            $sliceMd5 = md5($first === false ? '' : $first);
            for ($i = 0; $i < $count; $i++) {
                $len = ($i === $count - 1) ? $lastBlockSize : $sliceSize;
                fseek($fh, $i * $sliceSize);
                $chunk = fread($fh, $len);
                if ($chunk === false || strlen($chunk) !== $len) {
                    throw new \RuntimeException('failed to read upload file slice');
                }
                $blockMd5List[] = md5($chunk);
            }
        } finally {
            fclose($fh);
        }
        $blockListStr = (string) json_encode($blockMd5List, JSON_UNESCAPED_SLASHES);
        $path = $this->remotePath(Path::join($dstDir, $name));
        $ts = $mtime > 0 ? $mtime : time();
        $mtime = $ts;
        $ctime = $ts;

        $checkpoint = UploadCheckpoint::forUpload(
            'baidu_netdisk',
            $this->storage,
            Path::join($dstDir, $name),
            $size,
            $contentMd5
        );
        $pre = null;
        $doneParts = [];
        $saved = $checkpoint->load();
        if (is_array($saved)) {
            $savedPath = (string) ($saved['path'] ?? '');
            $savedUploadId = (string) ($saved['upload_id'] ?? '');
            $savedBlockList = $saved['block_list'] ?? null;
            if ($savedPath === $path && $savedUploadId !== '' && is_array($savedBlockList)
                && count($savedBlockList) === $count) {
                $savedBlocks = [];
                foreach ($savedBlockList as $b) {
                    $savedBlocks[] = (int) $b;
                }
                $doneParts = UploadCheckpoint::partsFromState($saved);
                foreach ($doneParts as $donePart) {
                    $idx = $donePart - 1;
                    if (isset($savedBlocks[$idx])) {
                        $savedBlocks[$idx] = -1;
                    }
                }
                $pre = [
                    'return_type' => 0,
                    'path' => $savedPath,
                    'uploadid' => $savedUploadId,
                    'block_list' => $savedBlocks,
                    'file' => [],
                    'upload_url' => (string) ($saved['upload_url'] ?? ''),
                ];
            } else {
                $checkpoint->delete();
            }
        }
        if ($pre === null) {
            $pre = $this->precreate($path, $size, $blockListStr, $contentMd5, $sliceMd5, $ctime, $mtime);
            if ($pre['return_type'] === 2) {
                $checkpoint->delete();
                $this->pathCache = [];
                return;
            }
            foreach ($pre['block_list'] as $idx => $p) {
                if ((int) $p < 0) {
                    $doneParts[] = (int) $idx + 1;
                }
            }
        }

        $saveProgress = static function (array $pre, string $uploadUrl, array $blockList, array $doneParts) use ($checkpoint, $path, $size): void {
            $checkpoint->save([
                'path' => $path,
                'file_size' => $size,
                'upload_id' => (string) ($pre['uploadid'] ?? ''),
                'upload_url' => $uploadUrl,
                'block_list' => array_map('intval', $blockList),
                'done_parts' => array_values($doneParts),
            ]);
        };

        $done = false;
        $lastErr = null;
        for ($loop = 0; $loop < 2 && !$done; $loop++) {
            if ($pre['upload_url'] === '') {
                $pre['upload_url'] = $this->getUploadUrl($path, $pre['uploadid']);
            }
            $uploadUrl = (string) $pre['upload_url'];
            $blockList = $pre['block_list'];
            $saveProgress($pre, $uploadUrl, $blockList, $doneParts);
            $loopOk = true;
            foreach ($blockList as $idx => $partseq) {
                $partseq = (int) $partseq;
                if ($partseq < 0) {
                    continue;
                }
                $offset = $partseq * $sliceSize;
                $len = ($partseq + 1 === $count) ? $lastBlockSize : $sliceSize;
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
                $params = [
                    'method' => 'upload',
                    'access_token' => $this->accessToken,
                    'type' => 'tmpfile',
                    'path' => $path,
                    'uploadid' => $pre['uploadid'],
                    'partseq' => (string) $partseq,
                ];
                $partOk = false;
                $partErr = null;
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    try {
                        $this->uploadSlice($uploadUrl, $params, $name, $chunk);
                        $partOk = true;
                        break;
                    } catch (\Throwable $e) {
                        $partErr = $e;
                        if ($e->getMessage() === self::UPLOAD_ID_EXPIRED) {
                            break;
                        }
                        if ($attempt < 2) {
                            usleep((int) (1000000 * (1 << $attempt)));
                        }
                    }
                }
                if (!$partOk) {
                    $lastErr = $partErr;
                    $loopOk = false;
                    break;
                }
                $blockList[$idx] = -1;
                $doneParts = UploadCheckpoint::markPartDone(['done_parts' => $doneParts], (int) $idx + 1)['done_parts'];
                $saveProgress($pre, $uploadUrl, $blockList, $doneParts);
            }
            if ($loopOk) {
                $done = true;
                break;
            }
            if ($lastErr !== null && $lastErr->getMessage() === self::UPLOAD_ID_EXPIRED) {
                $checkpoint->delete();
                $newPre = $this->precreate($path, $size, $blockListStr, '', '', $ctime, $mtime);
                if ($newPre['return_type'] === 2) {
                    $this->pathCache = [];
                    return;
                }
                $pre = $newPre;
                $pre['upload_url'] = '';
                $doneParts = [];
                foreach ($pre['block_list'] as $idx => $p) {
                    if ((int) $p < 0) {
                        $doneParts[] = (int) $idx + 1;
                    }
                }
                continue;
            }
            throw $lastErr ?? new \RuntimeException('upload failed');
        }
        if (!$done) {
            throw $lastErr ?? new \RuntimeException('upload failed');
        }

        $this->create($path, $size, 0, $pre['uploadid'], $blockListStr, $mtime, $ctime);
        $checkpoint->delete();
        $this->pathCache = [];
    }

    public function rapidHashAlgos(): array
    {
        return ['md5'];
    }

    public function rapidHashNeedsPieces(): bool
    {
        return false;
    }

    /** Port of drivers/baidu_netdisk/seed_rapid.go PutRapid. */
    public function rapidUploadByHashes(string $dstDir, array $req, bool $overwrite = false): ?Obj
    {
        $name = (string) ($req['name'] ?? '');
        $size = (int) ($req['size'] ?? 0);
        $md5 = strtolower(trim((string) ($req['whole']['md5'] ?? '')));
        if (strlen($md5) < 32) {
            throw new \RuntimeException('unavailable hash: md5');
        }
        if ($name === '') {
            throw new \RuntimeException('invalid name');
        }
        $path = $this->remotePath(Path::join(Path::fixAndClean($dstDir), $name));
        $ts = time();
        $blockList = (string) json_encode([$md5], JSON_UNESCAPED_SLASHES);
        $res = $this->create($path, $size, 0, '', $blockList, $ts, $ts);
        $this->pathCache = [];
        $info = is_array($res['info'] ?? null) ? $res['info'] : $res;
        $obj = $this->fileToObj(is_array($info) ? $info : [], Path::join(Path::fixAndClean($dstDir), $name));
        if ($obj->name === '') {
            $obj->name = $name;
        }
        if ($obj->size === 0) {
            $obj->size = $size;
        }
        if ($obj->modified === 0) {
            $obj->modified = $ts;
        }
        $obj->provider = 'BaiduNetdisk';
        return $obj;
    }

    public function details(): ?array
    {
        try {
            $resp = $this->request('https://pan.baidu.com/api/quota', 'GET');
        } catch (\Throwable) {
            return null;
        }
        $total = (int) ($resp['total'] ?? 0);
        $used = (int) ($resp['used'] ?? 0);
        return ['total_space' => $total, 'used_space' => $used, 'free_space' => max(0, $total - $used)];
    }
}
