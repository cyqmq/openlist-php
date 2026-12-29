<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/doubao (Doubao AI Space / Samantha API).
 *
 * Features: cookie authentication, path-to-ID resolution, recursive cursor
 * listing, download links via get_file_url / get_download_info (video/audio
 * play info, file urls), upload auth tokens (Alice file/image + Samantha media),
 * AWS SigV4 signing for Volcengine imagex/vod, single and multipart/resumable
 * uploads with CRC32 checks, mkdir/move/rename/delete, rate limiting.
 *
 * Notes:
 *  - Copy is not implemented upstream; here a best-effort file copy is done by
 *    downloading the file and re-uploading it (folders still throw).
 *  - Upload tokens are refreshed in memory when the API reports code 100028.
 */
final class DoubaoDriver extends AbstractDriver
{
    private const DIRECTORY_TYPE = 1;
    private const FILE_TYPE = 2;
    private const LINK_TYPE = 3;
    private const IMAGE_TYPE = 4;
    private const PAGES_TYPE = 5;
    private const VIDEO_TYPE = 6;
    private const AUDIO_TYPE = 7;
    private const MEETING_MINUTES_TYPE = 8;

    private const FILE_NODE_TYPE = [
        1 => 'directory',
        2 => 'file',
        3 => 'link',
        4 => 'image',
        5 => 'pages',
        6 => 'video',
        7 => 'audio',
        8 => 'meeting_minutes',
    ];

    private const BASE_URL = 'https://www.doubao.com';
    private const FILE_DATA_TYPE = 'file';
    private const IMAGE_DATA_TYPE = 'image';
    private const VIDEO_DATA_TYPE = 'video';
    private const DEFAULT_CHUNK_SIZE = 5242880;
    private const MAX_RETRY_ATTEMPTS = 3;
    private const UA_NT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Safari/537.36 Chrome/142.0.0.0 OpenList/425.6.30';
    private const UA_DEFAULT = 'Mozilla/5.0 (Macintosh; Apple macOS 26_1_0) AppleWebKit/537.36 (KHTML, like Gecko) Safari/537.36 Chrome/142.0.0.0 OpenList/425.6.30';
    private const REGION = 'cn-north-1';
    private const UPLOAD_TIMEOUT = 180;

    private string $rootFolderId = '0';
    private string $cookie = '';
    private int $uploadThread = 3;
    private string $downloadApi = 'get_file_url';
    private float $limitRate = 2.0;
    private string $userId = '';
    /** @var array{alice:array<string,array<string,mixed>>,samantha:array<string,mixed>} */
    private array $uploadToken = ['alice' => [], 'samantha' => []];
    /** @var array<string,array<string,mixed>> */
    private array $infoCache = [];
    private float $lastRequestAt = 0.0;

    public static function info(): array
    {
        return self::metaInfo('Doubao');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();

        $root = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        $this->rootFolderId = $root !== '' ? $root : '0';
        $this->cookie = (string) ($this->addition['cookie'] ?? '');
        $threadRaw = (string) ($this->addition['upload_thread'] ?? '3');
        if (preg_match('/^-?\d+$/', trim($threadRaw)) && (int) $threadRaw >= 1) {
            $this->uploadThread = (int) $threadRaw;
        } else {
            $this->uploadThread = 3;
            $this->addition['upload_thread'] = '3';
        }
        $api = (string) ($this->addition['download_api'] ?? 'get_file_url');
        $this->downloadApi = $api !== '' ? $api : 'get_file_url';
        if (array_key_exists('limit_rate', $this->addition) && $this->addition['limit_rate'] !== '') {
            $this->limitRate = (float) $this->addition['limit_rate'];
        } else {
            $this->limitRate = 2.0;
        }

        $userInfo = $this->getUserInfo();
        $this->userId = (string) ($userInfo['user_id'] ?? '');
        $this->uploadToken = $this->initUploadToken();
    }

    private function waitLimit(): void
    {
        if ($this->limitRate <= 0) {
            return;
        }
        $interval = 1.0 / $this->limitRate;
        $now = microtime(true);
        if ($this->lastRequestAt > 0) {
            $wait = $this->lastRequestAt + $interval - $now;
            if ($wait > 0) {
                usleep((int) ($wait * 1000000));
            }
        }
        $this->lastRequestAt = microtime(true);
    }

    private static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function randomString(): string
    {
        $charset = '0123456789abcdefghijklmnopqrstuvwxyz';
        $out = '';
        $max = strlen($charset) - 1;
        for ($i = 0; $i < 11; $i++) {
            $out .= $charset[random_int(0, $max)];
        }
        return $out;
    }

    private static function buildQuery(array $query): string
    {
        $parts = [];
        foreach ($query as $k => $v) {
            if (is_array($v)) {
                foreach ($v as $item) {
                    $parts[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $item);
                }
            } else {
                if (is_bool($v)) {
                    $v = $v ? 'true' : 'false';
                }
                $parts[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
            }
        }
        return implode('&', $parts);
    }

    /**
     * Normal cookie-authenticated JSON API request.
     *
     * @return array<string,mixed>
     */
    private function request(string $path, string $method, mixed $body = null): array
    {
        $url = self::BASE_URL . $path;
        $headers = [
            'Cookie' => $this->cookie,
            'User-Agent' => self::UA_DEFAULT,
        ];
        $raw = null;
        if ($body !== null) {
            if (is_array($body) || is_object($body)) {
                $raw = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $headers['Content-Type'] = 'application/json';
            } else {
                $raw = (string) $body;
            }
        }
        $res = Http::request($method, $url, $raw, $headers, ['timeout' => 60]);
        $json = is_array($res['json']) ? $res['json'] : json_decode($res['body'], true);
        if (!is_array($json)) {
            throw new \RuntimeException('invalid json response: ' . mb_substr($res['body'], 0, 300));
        }
        $code = (int) ($json['code'] ?? 0);
        if ($code !== 0) {
            $msg = (string) ($json['message'] ?? '');
            if ($msg === '') {
                $msg = (string) ($json['msg'] ?? '');
            }
            if (isset($json['error']) && is_array($json['error']) && (string) ($json['error']['message'] ?? '') !== '') {
                $msg = (string) $json['error']['message'];
            }
            throw new \RuntimeException(sprintf('[doubao] API error (code: %d): %s', $code, $msg));
        }
        return $json;
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $dirId): array
    {
        $out = [];
        $cursor = '';
        for ($guard = 0; $guard < 10000; $guard++) {
            $body = ['node_id' => $dirId];
            if ($cursor !== '') {
                $body['cursor'] = $cursor;
                $body['size'] = 50;
            } else {
                $body['need_full_path'] = false;
            }
            $json = $this->request('/samantha/aispace/node_info', 'POST', $body);
            $data = is_array($json['data'] ?? null) ? $json['data'] : [];
            $children = is_array($data['children'] ?? null) ? $data['children'] : [];
            foreach ($children as $child) {
                if (is_array($child)) {
                    $out[] = $child;
                }
            }
            $next = (string) ($data['next_cursor'] ?? '-1');
            if ($next === '-1' || $next === '') {
                break;
            }
            $cursor = $next;
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function getUserInfo(): array
    {
        $json = $this->request('/passport/account/info/v2/', 'GET');
        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    /** @return array{alice:array<string,array<string,mixed>>,samantha:array<string,mixed>} */
    private function initUploadToken(): array
    {
        $fileToken = $this->getUploadAuthToken(self::FILE_DATA_TYPE);
        $imageToken = $this->getUploadAuthToken(self::IMAGE_DATA_TYPE);
        $mediaToken = $this->getSamantaUploadAuthToken();
        return [
            'alice' => [
                self::FILE_DATA_TYPE => $fileToken,
                self::IMAGE_DATA_TYPE => $imageToken,
            ],
            'samantha' => $mediaToken,
        ];
    }

    /** @return array<string,mixed> */
    private function getUploadAuthToken(string $dataType): array
    {
        $json = $this->request('/alice/upload/auth_token', 'POST', [
            'scene' => 'bot_chat',
            'data_type' => $dataType,
        ]);
        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    /** @return array<string,mixed> */
    private function getSamantaUploadAuthToken(): array
    {
        $json = $this->request('/samantha/media/get_upload_token', 'POST', new \stdClass());
        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath): Obj
    {
        $obj = Obj::file(
            (string) ($f['name'] ?? ''),
            (int) ($f['size'] ?? 0),
            (int) ($f['update_time'] ?? 0),
            (int) ($f['create_time'] ?? 0)
        );
        $obj->id = (string) ($f['id'] ?? '');
        $obj->isDir = (int) ($f['node_type'] ?? 0) === self::DIRECTORY_TYPE;
        $obj->path = $internalPath;
        $obj->provider = 'Doubao';
        return $obj;
    }

    /** @return array<string,mixed> */
    private function rootInfo(): array
    {
        return [
            'id' => $this->rootFolderId,
            'name' => '',
            'node_type' => self::DIRECTORY_TYPE,
            'parent_id' => '',
            'size' => 0,
            'key' => '',
            'create_time' => 0,
            'update_time' => 0,
        ];
    }

    /** @return array<string,mixed> */
    private function resolveInfo(string $internalPath): array
    {
        $internalPath = Path::fixAndClean('/' . ltrim($internalPath, '/'));
        if ($internalPath === '/') {
            return $this->rootInfo();
        }
        if (isset($this->infoCache[$internalPath])) {
            return $this->infoCache[$internalPath];
        }
        $parentId = $this->rootFolderId;
        $curPath = '/';
        $info = $this->rootInfo();
        foreach (explode('/', trim($internalPath, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $curPath = $curPath === '/' ? '/' . $seg : $curPath . '/' . $seg;
            if (isset($this->infoCache[$curPath])) {
                $info = $this->infoCache[$curPath];
                $parentId = (string) ($info['id'] ?? '');
                continue;
            }
            $found = null;
            foreach ($this->getFiles($parentId) as $row) {
                if ((string) ($row['name'] ?? '') === $seg) {
                    $found = $row;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $this->infoCache[$curPath] = $found;
            $info = $found;
            $parentId = (string) ($found['id'] ?? '');
        }
        return $info;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $this->waitLimit();
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $parent = $this->resolveInfo($dir);
        $parentId = (string) ($parent['id'] ?? $this->rootFolderId);
        $out = [];
        foreach ($this->getFiles($parentId) as $row) {
            $name = (string) ($row['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $childPath = Path::join($dir, $name);
            $this->infoCache[$childPath] = $row;
            $out[] = $this->fileToObj($row, $childPath);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootFolderId;
            $obj->provider = 'Doubao';
            return $obj;
        }
        return $this->fileToObj($this->resolveInfo($path), $path);
    }

    private function getDownloadUrl(string $id, string $key, int $nodeType): string
    {
        $url = '';
        switch ($this->downloadApi) {
            case 'get_download_info':
                $r = $this->request('/samantha/aispace/get_download_info', 'POST', [
                    'requests' => [['node_id' => $id]],
                ]);
                $url = (string) ($r['data']['download_infos'][0]['main_url'] ?? '');
                break;
            case 'get_file_url':
                if ($nodeType === self::VIDEO_TYPE || $nodeType === self::AUDIO_TYPE) {
                    $r = $this->request('/samantha/media/get_play_info', 'POST', [
                        'key' => $key,
                        'node_id' => $id,
                    ]);
                    $url = (string) ($r['data']['original_media_info']['main_url'] ?? '');
                } else {
                    $r = $this->request('/alice/message/get_file_url', 'POST', [
                        'uris' => [$key],
                        'type' => self::FILE_NODE_TYPE[$nodeType] ?? 'file',
                    ]);
                    $url = (string) ($r['data']['file_urls'][0]['main_url'] ?? '');
                }
                break;
            default:
                throw new \RuntimeException('not implement');
        }
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        return $url;
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $this->waitLimit();
        $raw = $this->resolveInfo($path);
        $id = $file->id !== '' ? $file->id : (string) ($raw['id'] ?? '');
        $key = (string) ($raw['key'] ?? '');
        $nodeType = (int) ($raw['node_type'] ?? self::FILE_TYPE);
        $name = (string) ($raw['name'] ?? $file->name);
        $url = $this->getDownloadUrl($id, $key, $nodeType);
        $size = $file->size > 0 ? $file->size : (int) ($raw['size'] ?? 0);
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => [
                'User-Agent' => self::UA_NT,
                'Content-Disposition' => ThunderSupport::contentDisposition($name),
            ],
            'contentLength' => $size,
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $this->waitLimit();
        $parent = $this->resolveInfo($parentDir);
        $this->request('/samantha/aispace/upload_node', 'POST', [
            'node_list' => [[
                'local_id' => self::uuid4(),
                'name' => $name,
                'parent_id' => (string) ($parent['id'] ?? ''),
                'node_type' => self::DIRECTORY_TYPE,
            ]],
        ]);
        $this->infoCache = [];
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $this->waitLimit();
        $src = $this->resolveInfo($srcPath);
        $dst = $this->resolveInfo($dstDir);
        $this->request('/samantha/aispace/move_node', 'POST', [
            'node_list' => [['id' => (string) ($src['id'] ?? '')]],
            'current_parent_id' => (string) ($src['parent_id'] ?? ''),
            'target_parent_id' => (string) ($dst['id'] ?? ''),
        ]);
        $this->infoCache = [];
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $this->waitLimit();
        $raw = $this->resolveInfo($path);
        $this->request('/samantha/aispace/rename_node', 'POST', [
            'node_id' => (string) ($raw['id'] ?? ''),
            'node_name' => $newName,
        ]);
        $this->infoCache = [];
    }

    public function remove(string $path, bool $isDir): void
    {
        $this->waitLimit();
        $raw = $this->resolveInfo($path);
        $this->request('/samantha/aispace/delete_node', 'POST', [
            'node_list' => [['id' => (string) ($raw['id'] ?? '')]],
        ]);
        $this->infoCache = [];
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        // Upstream Doubao has no copy API (returns NotImplement); implement a
        // best-effort file copy via download + upload.
        $src = $this->resolveInfo($srcPath);
        if ((int) ($src['node_type'] ?? 0) === self::DIRECTORY_TYPE) {
            throw new \RuntimeException('not implement');
        }
        $name = $newName !== '' ? $newName : (string) ($src['name'] ?? Path::base($srcPath));
        $url = $this->getDownloadUrl(
            (string) ($src['id'] ?? ''),
            (string) ($src['key'] ?? ''),
            (int) ($src['node_type'] ?? self::FILE_TYPE)
        );
        $tmp = tempnam(sys_get_temp_dir(), 'doubao_');
        if ($tmp === false) {
            throw new \RuntimeException('failed to create temp file');
        }
        try {
            Http::download($url, $tmp, ['User-Agent' => self::UA_NT], ['timeout' => 0]);
            $this->put($dstDir, $name, $tmp, (int) ($src['update_time'] ?? time()));
        } finally {
            @unlink($tmp);
        }
    }

    private static function detectMimeType(string $sourceFile, string $name): string
    {
        $mime = '';
        if (function_exists('finfo_open')) {
            $fi = @finfo_open(FILEINFO_MIME_TYPE);
            if ($fi !== false) {
                $detected = @finfo_file($fi, $sourceFile);
                finfo_close($fi);
                if (is_string($detected) && $detected !== '') {
                    $mime = $detected;
                }
            }
        }
        if ($mime !== '' && $mime !== 'application/octet-stream' && $mime !== 'application/zip') {
            return $mime;
        }
        $ext = strtolower(Path::ext($name));
        $video = ['mp4', 'mkv', 'avi', 'mov', 'wmv', 'flv', 'webm', 'ts', 'm4v', 'mpg', 'mpeg', '3gp', 'rmvb'];
        $audio = ['mp3', 'wav', 'flac', 'aac', 'ogg', 'm4a', 'wma', 'opus', 'ape'];
        $image = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'svg', 'heic', 'heif', 'tiff', 'tif', 'ico'];
        if (in_array($ext, $video, true)) {
            return 'video/' . ($ext === 'mkv' ? 'x-matroska' : $ext);
        }
        if (in_array($ext, $audio, true)) {
            return 'audio/' . $ext;
        }
        if (in_array($ext, $image, true)) {
            return 'image/' . $ext;
        }
        return $mime !== '' ? $mime : 'application/octet-stream';
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $this->waitLimit();
        $dst = $this->resolveInfo($dstDir);
        $dstId = (string) ($dst['id'] ?? $this->rootFolderId);
        $size = (int) @filesize($sourceFile);
        if ($size < 0) {
            $size = 0;
        }
        $mime = self::detectMimeType($sourceFile, $name);
        $dataType = self::FILE_DATA_TYPE;
        if (str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/')) {
            $dataType = self::VIDEO_DATA_TYPE;
        } elseif (str_starts_with($mime, 'image/')) {
            $dataType = self::IMAGE_DATA_TYPE;
        }
        $config = $this->getUploadConfig($dataType, $name, $size);
        if ($size <= 1048576) {
            $this->uploadSingle($config, $dstId, $name, $sourceFile, $size, $dataType, $mime);
        } else {
            $this->uploadMultipart($config, $dstId, $name, $sourceFile, $size, $dataType, $mime);
        }
        $this->infoCache = [];
    }

    /**
     * @return array<string,mixed> UploadConfig Result
     */
    private function getUploadConfig(string $dataType, string $fileName, int $size): array
    {
        $configure = function () use ($dataType, $fileName, $size): array {
            if ($dataType === self::VIDEO_DATA_TYPE) {
                $samantha = $this->uploadToken['samantha'];
                $uploadUrl = (string) ($samantha['upload_info']['video_host'] ?? '');
                $params = [
                    'Action' => 'ApplyUploadInner',
                    'Version' => '2020-11-19',
                    'SpaceName' => (string) ($samantha['upload_info']['space_name'] ?? ''),
                    'FileType' => 'video',
                    'IsInner' => '1',
                    'NeedFallback' => 'true',
                    'FileSize' => (string) $size,
                    's' => self::randomString(),
                ];
            } else {
                $alice = $this->uploadToken['alice'][$dataType] ?? [];
                $uploadUrl = 'https://' . (string) ($alice['upload_host'] ?? '');
                $ext = Path::ext($fileName);
                $fileExt = $ext === '' ? '' : '.' . $ext;
                $params = [
                    'Action' => 'ApplyImageUpload',
                    'Version' => '2018-08-01',
                    'ServiceId' => (string) ($alice['service_id'] ?? ''),
                    'NeedFallback' => 'true',
                    'FileSize' => (string) $size,
                    'FileExtension' => $fileExt,
                    's' => self::randomString(),
                ];
            }
            return [$uploadUrl, $params];
        };

        $tokenRefreshed = false;
        $lastError = new \RuntimeException('get upload_config failed');
        for ($attempt = 0; $attempt < self::MAX_RETRY_ATTEMPTS; $attempt++) {
            [$uploadUrl, $params] = $configure();
            try {
                $resp = $this->requestApi('GET', $uploadUrl, $dataType, $params, null, null);
            } catch (\Throwable $e) {
                $lastError = $e;
                usleep(200000);
                continue;
            }
            $json = $resp['json'];
            $rm = is_array($json['ResponseMetadata'] ?? null) ? $json['ResponseMetadata'] : [];
            $err = is_array($rm['Error'] ?? null) ? $rm['Error'] : [];
            $errCode = (string) ($err['Code'] ?? '');
            if ($errCode === '') {
                return is_array($json['Result'] ?? null) ? $json['Result'] : [];
            }
            $errCodeN = (int) ($err['CodeN'] ?? 0);
            if ($errCodeN === 100028 && !$tokenRefreshed) {
                $this->uploadToken = $this->initUploadToken();
                $tokenRefreshed = true;
                $lastError = new \RuntimeException('token refreshed, retry needed');
                continue;
            }
            $lastError = new \RuntimeException('get upload_config failed: ' . (string) ($err['Message'] ?? ''));
            usleep(200000);
        }
        throw $lastError;
    }

    /**
     * @param array<string,mixed> $config
     * @return array<string,mixed> created node data
     */
    private function uploadNode(array $config, string $dstDirId, string $name, int $size, string $dataType, string $mime): array
    {
        $reqUuid = self::uuid4();
        $nodes = is_array($config['InnerUploadAddress']['UploadNodes'] ?? null) ? $config['InnerUploadAddress']['UploadNodes'] : [];
        $node0 = is_array($nodes[0] ?? null) ? $nodes[0] : [];
        if ($dataType === self::VIDEO_DATA_TYPE) {
            $key = (string) ($node0['Vid'] ?? '');
            $nodeType = str_starts_with($mime, 'audio/') ? self::AUDIO_TYPE : self::VIDEO_TYPE;
        } else {
            $storeInfos = is_array($node0['StoreInfos'] ?? null) ? $node0['StoreInfos'] : [];
            $key = (string) ($storeInfos[0]['StoreUri'] ?? '');
            $nodeType = $dataType === self::IMAGE_DATA_TYPE ? self::IMAGE_TYPE : self::FILE_TYPE;
        }
        $json = $this->request('/samantha/aispace/upload_node', 'POST', [
            'node_list' => [[
                'local_id' => $reqUuid,
                'parent_id' => $dstDirId,
                'name' => $name,
                'key' => $key,
                'node_content' => new \stdClass(),
                'node_type' => $nodeType,
                'size' => $size,
            ]],
            'request_id' => $reqUuid,
        ]);
        $list = is_array($json['data']['node_list'] ?? null) ? $json['data']['node_list'] : [];
        return is_array($list[0] ?? null) ? $list[0] : [];
    }

    /**
     * @param array<string,mixed> $config
     * @return array{uploadUrl:string,storeInfo:array<string,mixed>}
     */
    private function uploadTarget(array $config): array
    {
        $nodes = is_array($config['InnerUploadAddress']['UploadNodes'] ?? null) ? $config['InnerUploadAddress']['UploadNodes'] : [];
        $node = is_array($nodes[0] ?? null) ? $nodes[0] : [];
        $storeInfos = is_array($node['StoreInfos'] ?? null) ? $node['StoreInfos'] : [];
        $storeInfo = is_array($storeInfos[0] ?? null) ? $storeInfos[0] : [];
        $uploadUrl = 'https://' . (string) ($node['UploadHost'] ?? '') . '/upload/v1/' . (string) ($storeInfo['StoreUri'] ?? '');
        return ['uploadUrl' => $uploadUrl, 'storeInfo' => $storeInfo];
    }

    /**
     * @param array<string,mixed> $storeInfo
     * @param array<string,string> $query
     * @return array<string,mixed>
     */
    private function uploadRequest(string $uploadUrl, string $method, array $storeInfo, array $query, ?string $body): array
    {
        if ($query !== []) {
            $uploadUrl .= (str_contains($uploadUrl, '?') ? '&' : '?') . self::buildQuery($query);
        }
        $host = (string) (parse_url($uploadUrl, PHP_URL_HOST) ?? '');
        $headers = [
            'Host' => $host,
            'Referer' => self::BASE_URL . '/',
            'Origin' => self::BASE_URL,
            'User-Agent' => self::UA_NT,
            'X-Storage-U' => $this->userId,
            'Authorization' => (string) ($storeInfo['Auth'] ?? ''),
        ];
        if ($method === 'POST') {
            $headers['Content-Type'] = 'text/plain;charset=UTF-8';
        }
        $res = Http::request($method, $uploadUrl, $body, $headers, ['timeout' => self::UPLOAD_TIMEOUT, 'follow' => false]);
        $json = is_array($res['json']) ? $res['json'] : json_decode($res['body'], true);
        if (!is_array($json)) {
            throw new \RuntimeException('upload request failed: invalid response: ' . mb_substr($res['body'], 0, 200));
        }
        return $json;
    }

    private function uploadPartBytes(string $uploadUrl, string $data, array $storeInfo, string $crc): array
    {
        $headers = [
            'Referer' => self::BASE_URL . '/',
            'Origin' => self::BASE_URL,
            'User-Agent' => self::UA_NT,
            'X-Storage-U' => $this->userId,
            'Authorization' => (string) ($storeInfo['Auth'] ?? ''),
            'Content-Type' => 'application/octet-stream',
            'Content-Crc32' => $crc,
            'Content-Length' => (string) strlen($data),
            'Content-Disposition' => 'attachment; filename=' . urlencode((string) ($storeInfo['StoreUri'] ?? '')),
        ];
        $res = Http::request('POST', $uploadUrl, $data, $headers, ['timeout' => self::UPLOAD_TIMEOUT, 'follow' => false]);
        $json = is_array($res['json']) ? $res['json'] : json_decode($res['body'], true);
        if (!is_array($json)) {
            throw new \RuntimeException('upload part failed: invalid response');
        }
        return $json;
    }

    /** @param array<string,mixed> $config */
    private function uploadSingle(array $config, string $dstDirId, string $name, string $sourceFile, int $size, string $dataType, string $mime): void
    {
        $data = file_get_contents($sourceFile);
        if ($data === false) {
            throw new \RuntimeException('failed to read source file');
        }
        $crc = hash('crc32b', $data);
        $target = $this->uploadTarget($config);
        $uploadUrl = $target['uploadUrl'];
        $storeInfo = $target['storeInfo'];
        $lastError = null;
        $ok = false;
        for ($attempt = 0; $attempt < self::MAX_RETRY_ATTEMPTS; $attempt++) {
            try {
                $resp = $this->uploadPartBytes($uploadUrl, $data, $storeInfo, $crc);
                if ((int) ($resp['code'] ?? 0) !== 2000) {
                    throw new \RuntimeException('upload part failed: ' . (string) ($resp['message'] ?? ''));
                }
                $respCrc = (string) ($resp['data']['crc32'] ?? '');
                if ($respCrc !== $crc) {
                    throw new \RuntimeException('upload part failed: crc32 mismatch, expected ' . $crc . ', got ' . $respCrc);
                }
                $ok = true;
                break;
            } catch (\Throwable $e) {
                $lastError = $e;
                usleep(200000);
            }
        }
        if (!$ok) {
            throw $lastError ?? new \RuntimeException('upload failed');
        }
        $this->uploadNode($config, $dstDirId, $name, $size, $dataType, $mime);
    }

    /** @param array<string,mixed> $config */
    private function uploadMultipart(array $config, string $dstDirId, string $name, string $sourceFile, int $size, string $dataType, string $mime): void
    {
        $target = $this->uploadTarget($config);
        $uploadUrl = $target['uploadUrl'];
        $storeInfo = $target['storeInfo'];

        $uploadId = '';
        $lastError = null;
        $initialized = false;
        for ($attempt = 0; $attempt < self::MAX_RETRY_ATTEMPTS; $attempt++) {
            try {
                $resp = $this->uploadRequest($uploadUrl, 'POST', $storeInfo, [
                    'uploadmode' => 'part',
                    'phase' => 'init',
                ], null);
                if ((int) ($resp['code'] ?? 0) !== 2000) {
                    throw new \RuntimeException('init upload failed: ' . (string) ($resp['message'] ?? ''));
                }
                $uploadId = (string) ($resp['data']['uploadid'] ?? '');
                $initialized = true;
                break;
            } catch (\Throwable $e) {
                $lastError = $e;
                usleep(200000);
            }
        }
        if (!$initialized) {
            throw new \RuntimeException('failed to initialize multipart upload: ' . ($lastError?->getMessage() ?? ''), 0, $lastError);
        }

        $chunkSize = self::DEFAULT_CHUNK_SIZE;
        $sliceSize = (int) ($config['InnerUploadAddress']['AdvanceOption']['SliceSize'] ?? 0);
        if ($sliceSize > 0) {
            $chunkSize = $sliceSize;
        }
        $totalParts = intdiv($size + $chunkSize - 1, $chunkSize);
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open source file');
        }
        $parts = [];
        try {
            for ($partIndex = 0; $partIndex < $totalParts; $partIndex++) {
                $partNumber = $partIndex + 1;
                $offset = $partIndex * $chunkSize;
                $len = min($chunkSize, $size - $offset);
                fseek($fh, $offset);
                $data = '';
                $remaining = $len;
                while ($remaining > 0 && !feof($fh)) {
                    $chunk = fread($fh, min($remaining, 1048576));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $data .= $chunk;
                    $remaining -= strlen($chunk);
                }
                if (strlen($data) !== $len) {
                    throw new \RuntimeException('failed to read all data: expect ' . $len . ', actual ' . strlen($data));
                }
                $crc = hash('crc32b', $data);
                $partUrl = $uploadUrl . (str_contains($uploadUrl, '?') ? '&' : '?') . self::buildQuery([
                    'uploadid' => $uploadId,
                    'part_number' => (string) $partNumber,
                    'phase' => 'transfer',
                ]);
                $partErr = null;
                $partOk = false;
                for ($attempt = 0; $attempt < self::MAX_RETRY_ATTEMPTS; $attempt++) {
                    try {
                        $resp = $this->uploadPartBytes($partUrl, $data, $storeInfo, $crc);
                        if ((int) ($resp['code'] ?? 0) !== 2000) {
                            throw new \RuntimeException('upload part failed: ' . (string) ($resp['message'] ?? ''));
                        }
                        $respCrc = (string) ($resp['data']['crc32'] ?? '');
                        if ($respCrc !== $crc) {
                            throw new \RuntimeException('upload part failed: crc32 mismatch, expected ' . $crc . ', got ' . $respCrc);
                        }
                        $parts[] = [
                            'PartNumber' => (string) $partNumber,
                            'Etag' => (string) ($resp['data']['etag'] ?? ''),
                            'Crc32' => $crc,
                        ];
                        $partOk = true;
                        break;
                    } catch (\Throwable $e) {
                        $partErr = $e;
                        usleep(200000);
                    }
                }
                if (!$partOk) {
                    throw $partErr ?? new \RuntimeException('upload part failed');
                }
            }
        } finally {
            fclose($fh);
        }

        $bodyParts = [];
        foreach ($parts as $p) {
            $bodyParts[] = $p['PartNumber'] . ':' . $p['Crc32'];
        }
        $completeBody = implode(',', $bodyParts);
        $completed = false;
        $lastError = null;
        for ($attempt = 0; $attempt < self::MAX_RETRY_ATTEMPTS; $attempt++) {
            try {
                $resp = $this->uploadRequest($uploadUrl, 'POST', $storeInfo, [
                    'uploadid' => $uploadId,
                    'phase' => 'finish',
                    'uploadmode' => 'part',
                ], $completeBody);
                $code = (int) ($resp['code'] ?? 0);
                if ($code !== 2000 && $code !== 4024) {
                    throw new \RuntimeException('finish upload failed: ' . (string) ($resp['message'] ?? ''));
                }
                $completed = true;
                break;
            } catch (\Throwable $e) {
                $lastError = $e;
                usleep(300000);
            }
        }
        if (!$completed) {
            throw new \RuntimeException('failed to complete multipart upload: ' . ($lastError?->getMessage() ?? ''), 0, $lastError);
        }

        $committed = false;
        $lastError = null;
        for ($attempt = 0; $attempt < self::MAX_RETRY_ATTEMPTS; $attempt++) {
            try {
                $this->commitMultipartUpload($config);
                $committed = true;
                break;
            } catch (\Throwable $e) {
                $lastError = $e;
                usleep(300000);
            }
        }
        if (!$committed) {
            throw new \RuntimeException('failed to commit upload: ' . ($lastError?->getMessage() ?? ''), 0, $lastError);
        }

        $nodeUploaded = false;
        $lastError = null;
        for ($attempt = 0; $attempt < self::MAX_RETRY_ATTEMPTS; $attempt++) {
            try {
                $this->uploadNode($config, $dstDirId, $name, $size, $dataType, $mime);
                $nodeUploaded = true;
                break;
            } catch (\Throwable $e) {
                $lastError = $e;
                usleep(300000);
            }
        }
        if (!$nodeUploaded) {
            throw new \RuntimeException('failed to upload node: ' . ($lastError?->getMessage() ?? ''), 0, $lastError);
        }
    }

    /** @param array<string,mixed> $config */
    private function commitMultipartUpload(array $config): void
    {
        $samantha = $this->uploadToken['samantha'];
        $uploadUrl = (string) ($samantha['upload_info']['video_host'] ?? '');
        $params = [
            'Action' => 'CommitUploadInner',
            'Version' => '2020-11-19',
            'SpaceName' => (string) ($samantha['upload_info']['space_name'] ?? ''),
        ];
        $nodes = is_array($config['InnerUploadAddress']['UploadNodes'] ?? null) ? $config['InnerUploadAddress']['UploadNodes'] : [];
        $sessionKey = (string) ($nodes[0]['SessionKey'] ?? '');
        $jsonBytes = (string) json_encode([
            'SessionKey' => $sessionKey,
            'Functions' => [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->requestApi('POST', $uploadUrl, self::VIDEO_DATA_TYPE, $params, $jsonBytes, 'application/json');
    }

    private static function urlEncode(string $s): string
    {
        return str_replace('+', '%20', urlencode($s));
    }

    /** @param array<string,string> $query */
    private static function canonicalQuery(array $query): string
    {
        if ($query === []) {
            return '';
        }
        $keys = array_keys($query);
        usort($keys, static fn ($a, $b): int => strcmp((string) $a, (string) $b));
        $parts = [];
        foreach ($keys as $k) {
            $values = is_array($query[$k]) ? $query[$k] : [$query[$k]];
            foreach ($values as $v) {
                $parts[] = self::urlEncode((string) $k) . '=' . self::urlEncode((string) $v);
            }
        }
        return implode('&', $parts);
    }

    /**
     * Volcengine/Doubao upload API request signed with AWS SigV4.
     *
     * @param array<string,string> $query
     * @return array{json:array<string,mixed>,raw:string,status:int}
     */
    private function requestApi(
        string $method,
        string $url,
        string $tokenType,
        array $query = [],
        ?string $rawBody = null,
        ?string $contentType = null
    ): array {
        if ($tokenType === self::VIDEO_DATA_TYPE) {
            $sts = $this->uploadToken['samantha']['sts_token'] ?? [];
            $accessKey = (string) ($sts['access_key_id'] ?? '');
            $secretKey = (string) ($sts['secret_access_key'] ?? '');
            $sessionToken = (string) ($sts['session_token'] ?? '');
            $service = 'vod';
        } else {
            $auth = $this->uploadToken['alice'][$tokenType]['auth'] ?? [];
            $accessKey = (string) ($auth['access_key_id'] ?? '');
            $secretKey = (string) ($auth['secret_access_key'] ?? '');
            $sessionToken = (string) ($auth['session_token'] ?? '');
            $service = 'imagex';
        }

        $now = time();
        $amzDate = gmdate('Ymd\THis\Z', $now);
        $dateStamp = gmdate('Ymd', $now);

        $headers = ['user-agent' => self::UA_NT];
        if ($method === 'POST') {
            $headers['content-type'] = $contentType ?? 'text/plain;charset=UTF-8';
        } elseif ($contentType !== null) {
            $headers['content-type'] = $contentType;
        }
        $headers['x-amz-date'] = $amzDate;
        if ($sessionToken !== '') {
            $headers['x-amz-security-token'] = $sessionToken;
        }
        if ($rawBody !== null) {
            $bodyHash = hash('sha256', $rawBody);
            $headers['x-amz-content-sha256'] = $bodyHash;
        } else {
            $bodyHash = hash('sha256', '');
        }

        $parsed = parse_url($url);
        $canonicalUri = is_array($parsed) && isset($parsed['path']) && $parsed['path'] !== '' ? (string) $parsed['path'] : '/';
        $canonicalQueryString = self::canonicalQuery($query);

        $unsignable = [
            'authorization' => true,
            'content-type' => true,
            'content-length' => true,
            'user-agent' => true,
            'presigned-expires' => true,
            'expect' => true,
            'x-amzn-trace-id' => true,
        ];
        $headerValues = [];
        foreach ($headers as $k => $v) {
            $lower = strtolower($k);
            if (count(explode("\n", (string) $v)) === 0) {
                continue;
            }
            if (str_starts_with($lower, 'x-amz-') || !isset($unsignable[$lower])) {
                $value = trim((string) $v);
                $value = preg_replace('/\s+/', ' ', $value) ?? $value;
                $headerValues[$lower] = $value;
            }
        }
        ksort($headerValues, SORT_STRING);
        $canonicalHeaders = '';
        foreach ($headerValues as $k => $v) {
            $canonicalHeaders .= $k . ':' . $v . "\n";
        }
        $signedHeaders = implode(';', array_keys($headerValues));
        $canonicalRequest = $method . "\n" . $canonicalUri . "\n" . $canonicalQueryString . "\n"
            . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $bodyHash;

        $algorithm = 'AWS4-HMAC-SHA256';
        $credentialScope = $dateStamp . '/' . self::REGION . '/' . $service . '/aws4_request';
        $stringToSign = $algorithm . "\n" . $amzDate . "\n" . $credentialScope . "\n" . hash('sha256', $canonicalRequest);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', self::REGION, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $authorization = $algorithm . ' Credential=' . $accessKey . '/' . $credentialScope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
        $headers['authorization'] = $authorization;

        $sendUrl = $url . ($canonicalQueryString !== '' ? (str_contains($url, '?') ? '&' : '?') . $canonicalQueryString : '');
        $sendHeaders = [];
        foreach ($headers as $k => $v) {
            $name = $k === 'user-agent' ? 'User-Agent' : ($k === 'content-type' ? 'Content-Type' : implode('-', array_map('ucfirst', explode('-', $k))));
            $sendHeaders[$name] = $v;
        }
        $res = Http::request($method, $sendUrl, $rawBody, $sendHeaders, ['timeout' => 60, 'follow' => false]);
        $json = is_array($res['json']) ? $res['json'] : json_decode($res['body'], true);
        if (!is_array($json)) {
            $json = [];
        }
        return ['json' => $json, 'raw' => $res['body'], 'status' => $res['status']];
    }

    public function details(): ?array
    {
        return null;
    }
}
