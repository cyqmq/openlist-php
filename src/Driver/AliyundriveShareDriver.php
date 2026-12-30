<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/aliyundrive_share (read-only Aliyun Drive share links).
 *
 * Features: refresh token, share token (with optional share password), path
 * resolution, paginated share listing, share link download URL with Referer.
 * Write operations are intentionally unsupported (upstream NoUpload=true).
 *
 * Notes:
 *  - Rotated tokens are kept in memory only.
 *  - Rate limiter (list/link/other) is not enforced in PHP.
 */
final class AliyundriveShareDriver extends AbstractDriver
{
    private const API = 'https://api.alipan.com';
    private const CANARY = 'client=web,app=share,version=v2.3.1';

    private string $rootId = 'root';
    private string $refreshToken = '';
    private string $accessToken = '';
    private string $shareId = '';
    private string $sharePwd = '';
    private string $shareToken = '';
    private string $orderBy = '';
    private string $orderDirection = '';
    private string $driveId = '';
    /** @var array<string,array<string,mixed>> */
    private array $pathCache = [];

    public static function info(): array
    {
        return self::metaInfo('AliyundriveShare');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->requireCurl();
        $this->refreshToken = trim($this->addStr('refresh_token'));
        if ($this->refreshToken === '') {
            throw new \RuntimeException('refresh_token is required');
        }
        $this->shareId = trim($this->addStr('share_id'));
        if ($this->shareId === '') {
            throw new \RuntimeException('share_id is required');
        }
        $this->sharePwd = trim($this->addStr('share_pwd'));
        $root = trim($this->addStr('root_folder_id', 'root'));
        $this->rootId = ($root === '' || $root === '0') ? 'root' : $root;
        $this->orderBy = trim($this->addStr('order_by'));
        $this->orderDirection = trim($this->addStr('order_direction'));
        $this->refreshToken();
        $this->getShareToken();
    }

    private static function jsonEncode(mixed $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function refreshToken(): void
    {
        $raw = self::jsonEncode(['refresh_token' => $this->refreshToken, 'grant_type' => 'refresh_token']);
        $res = Http::request('POST', 'https://auth.alipan.com/v2/account/token', $raw, [
            'Content-Type: application/json',
        ], ['timeout' => 60]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $code = (string) ($json['code'] ?? '');
        if ($code !== '') {
            throw new \RuntimeException('failed to refresh token: ' . (string) ($json['message'] ?? ''));
        }
        $refresh = (string) ($json['refresh_token'] ?? '');
        $access = (string) ($json['access_token'] ?? '');
        if ($refresh === '') {
            throw new \RuntimeException('failed to refresh token: refresh token is empty');
        }
        $this->refreshToken = $refresh;
        $this->accessToken = $access;
        $this->persistAddition(['refresh_token' => $refresh, 'access_token' => $access]);
    }

    private function getShareToken(): void
    {
        $data = ['share_id' => $this->shareId];
        if ($this->sharePwd !== '') {
            $data['share_pwd'] = $this->sharePwd;
        }
        $res = Http::request('POST', self::API . '/v2/share_link/get_share_token', self::jsonEncode($data), [
            'Content-Type: application/json',
        ], ['timeout' => 60]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $code = (string) ($json['code'] ?? '');
        if ($code !== '') {
            throw new \RuntimeException((string) ($json['message'] ?? $code));
        }
        $this->shareToken = (string) ($json['share_token'] ?? '');
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array{json:array<string,mixed>,errorCode:string,errorMessage:string}
     */
    private function apiRequest(string $url, string $method, ?array $body = null, int $depth = 0): array
    {
        if ($depth > 5) {
            throw new \RuntimeException('aliyundrive share request retry limit exceeded');
        }
        $headers = [
            'content-type: application/json',
            'Authorization: Bearer' . "\t" . $this->accessToken,
            'X-Canary: ' . self::CANARY,
            'x-share-token: ' . $this->shareToken,
        ];
        $raw = $body === null ? '{}' : self::jsonEncode($body);
        $res = Http::request($method, $url, $raw, $headers, ['timeout' => 300]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $code = (string) ($json['code'] ?? '');
        if ($code !== '') {
            if ($code === 'AccessTokenInvalid') {
                $this->refreshToken();
                return $this->apiRequest($url, $method, $body, $depth + 1);
            }
            if ($code === 'ShareLinkTokenInvalid') {
                $this->getShareToken();
                return $this->apiRequest($url, $method, $body, $depth + 1);
            }
            return ['json' => $json, 'errorCode' => $code, 'errorMessage' => (string) ($json['message'] ?? $code)];
        }
        if ($res['status'] >= 400) {
            throw new \RuntimeException('request failed, status: ' . $res['status']);
        }
        return ['json' => $json, 'errorCode' => '', 'errorMessage' => ''];
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function request(string $url, string $method, ?array $body = null): array
    {
        $r = $this->apiRequest($url, $method, $body);
        if ($r['errorCode'] !== '') {
            throw new \RuntimeException($r['errorCode'] . ': ' . $r['errorMessage']);
        }
        return $r['json'];
    }

    private static function normalize(string $path): string
    {
        return Path::fixAndClean('/' . ltrim($path, '/'));
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath = ''): Obj
    {
        $obj = new Obj();
        $obj->id = (string) ($f['file_id'] ?? '');
        $obj->name = (string) ($f['name'] ?? '');
        $obj->size = (int) ($f['size'] ?? 0);
        $obj->isDir = (string) ($f['type'] ?? '') === 'folder';
        $obj->modified = Util::parseTime($f['updated_at'] ?? null);
        $obj->created = Util::parseTime($f['created_at'] ?? null);
        $obj->thumb = (string) ($f['thumbnail'] ?? '');
        $obj->path = $internalPath;
        $obj->provider = 'AliyundriveShare';
        return $obj;
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $fileId, int $depth = 0): array
    {
        if ($depth > 4) {
            throw new \RuntimeException('aliyundrive share list retry limit exceeded');
        }
        $data = [
            'image_thumbnail_process' => 'image/resize,w_160/format,jpeg',
            'image_url_process' => 'image/resize,w_1920/format/jpeg',
            'limit' => 200,
            'order_by' => $this->orderBy,
            'order_direction' => $this->orderDirection,
            'parent_file_id' => $fileId,
            'share_id' => $this->shareId,
            'video_thumbnail_process' => 'video/snapshot,t_1000,f_jpg,ar_auto,w_300',
            'marker' => 'first',
        ];
        $files = [];
        while ($data['marker'] !== '') {
            if ($data['marker'] === 'first') {
                $data['marker'] = '';
            }
            $res = Http::request('POST', self::API . '/adrive/v3/file/list', self::jsonEncode($data), [
                'Content-Type: application/json',
                'x-share-token: ' . $this->shareToken,
                'X-Canary: ' . self::CANARY,
            ], ['timeout' => 120]);
            $json = is_array($res['json']) ? $res['json'] : [];
            $code = (string) ($json['code'] ?? '');
            if ($code !== '') {
                if ($code === 'AccessTokenInvalid' || $code === 'ShareLinkTokenInvalid') {
                    $this->getShareToken();
                    return $this->getFiles($fileId, $depth + 1);
                }
                throw new \RuntimeException((string) ($json['message'] ?? $code));
            }
            $items = is_array($json['items'] ?? null) ? $json['items'] : [];
            foreach ($items as $item) {
                if (is_array($item)) {
                    $files[] = $item;
                }
            }
            $data['marker'] = (string) ($json['next_marker'] ?? '');
        }
        if ($files !== [] && $this->driveId === '') {
            $this->driveId = (string) ($files[0]['drive_id'] ?? '');
        }
        return $files;
    }

    /** @return array<string,mixed> */
    private function resolveInfo(string $path): array
    {
        $path = self::normalize($path);
        if ($path === '/') {
            return ['file_id' => $this->rootId, 'name' => 'root', 'type' => 'folder', 'size' => 0];
        }
        if (isset($this->pathCache[$path])) {
            return $this->pathCache[$path];
        }
        $parentId = $this->rootId;
        $cur = '';
        $info = null;
        foreach (explode('/', trim($path, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $cur .= '/' . $seg;
            if (isset($this->pathCache[$cur])) {
                $info = $this->pathCache[$cur];
                $parentId = (string) ($info['file_id'] ?? '');
                continue;
            }
            $found = null;
            foreach ($this->getFiles($parentId) as $f) {
                if ((string) ($f['name'] ?? '') === $seg) {
                    $found = $f;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $this->pathCache[$cur] = $found;
            $info = $found;
            $parentId = (string) ($found['file_id'] ?? '');
        }
        if ($info === null) {
            throw new \RuntimeException('object not found');
        }
        return $info;
    }

    private function resolveId(string $path): string
    {
        return (string) ($this->resolveInfo($path)['file_id'] ?? '');
    }

    public function list(string $dir): array
    {
        $dir = self::normalize($dir);
        $parentId = $dir === '/' ? $this->rootId : $this->resolveId($dir);
        $out = [];
        foreach ($this->getFiles($parentId) as $f) {
            $name = (string) ($f['name'] ?? '');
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
            $obj->id = $this->rootId;
            $obj->provider = 'AliyundriveShare';
            return $obj;
        }
        $info = $this->resolveInfo($path);
        return $this->fileToObj($info, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id !== '' ? $file->id : $this->resolveId($path);
        if ($this->driveId === '') {
            try {
                $this->getFiles($this->rootId);
            } catch (\Throwable) {
            }
        }
        $res = $this->request(self::API . '/v2/file/get_share_link_download_url', 'POST', [
            'drive_id' => $this->driveId,
            'file_id' => $id,
            'expire_sec' => 600,
            'share_id' => $this->shareId,
        ]);
        $url = (string) ($res['download_url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => ['Referer' => 'https://www.alipan.com/'],
            'contentLength' => $file->size,
        ];
    }
}
