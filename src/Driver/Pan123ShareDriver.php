<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;

/**
 * Port of drivers/123_share: browse a 123Pan share link (sharekey +
 * sharepassword) using the web API, with optional shared login token.
 * Read-only: listing and download link resolution.
 */
final class Pan123ShareDriver extends AbstractDriver
{
    private const MAIN_API = 'https://yun.123pan.com/b/api';
    private const API_SIGN_IN = 'https://login.123pan.com/api/user/sign_in';

    private string $shareKey = '';
    private string $sharePwd = '';
    private string $rootId = '0';
    private string $accessToken = '';

    /** @var array<string,array<string,mixed>> */
    private array $fileByPath = [];
    /** @var array<string,array<int,array<string,mixed>>> */
    private array $listCache = [];
    private float $lastFileListAt = 0.0;

    public static function info(): array
    {
        return self::metaInfo('123PanShare');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->shareKey = trim((string) ($this->addition['sharekey'] ?? ''));
        if ($this->shareKey === '') {
            throw new \RuntimeException('sharekey is required');
        }
        $this->sharePwd = (string) ($this->addition['sharepassword'] ?? '');
        $root = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        $this->rootId = $root !== '' ? $root : '0';
        $this->accessToken = trim((string) ($this->addition['accesstoken'] ?? ''));
    }

    /**
     * @param array<string,mixed>|null $body
     * @param array<string,string> $extraHeaders
     * @return array<string,mixed>
     */
    private function request(string $url, string $method, ?array $body = null, array $extraHeaders = [], array $query = []): array
    {
        $target = $url;
        if ($query !== []) {
            $target .= (str_contains($target, '?') ? '&' : '?') . Pan123Support::buildQuery($query);
        }
        $target = Pan123Support::signedApiUrl($target);
        $headers = array_merge([
            'origin' => 'https://yun.123pan.com',
            'referer' => 'https://yun.123pan.com/',
            'authorization' => 'Bearer ' . $this->accessToken,
            'user-agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) openlist-client',
            'platform' => 'web',
            'app-version' => '3',
        ], $extraHeaders);
        $payload = null;
        if ($body !== null) {
            $payload = $body;
        }
        $res = Http::request($method, $target, $payload, $headers, ['timeout' => 30]);
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('invalid response: ' . mb_substr($res['body'], 0, 300));
        }
        $code = (int) ($json['code'] ?? 0);
        if ($code !== 0) {
            throw new \RuntimeException((string) ($json['message'] ?? ('request failed, code: ' . $code)));
        }
        return $json;
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $parentId): array
    {
        if (isset($this->listCache[$parentId])) {
            return $this->listCache[$parentId];
        }
        $page = 1;
        $out = [];
        while (true) {
            // 700ms per-API rate limit (upstream APIRateLimit).
            $now = microtime(true);
            $wait = 0.7 - ($now - $this->lastFileListAt);
            if ($wait > 0) {
                usleep((int) ($wait * 1000000));
            }
            $this->lastFileListAt = microtime(true);
            $resp = $this->request(self::MAIN_API . '/share/get', 'GET', null, [], [
                'limit' => '100',
                'next' => '0',
                'orderBy' => 'file_id',
                'orderDirection' => 'desc',
                'parentFileId' => $parentId,
                'Page' => (string) $page,
                'shareKey' => $this->shareKey,
                'SharePwd' => $this->sharePwd,
            ]);
            $rows = $resp['data']['InfoList'] ?? [];
            if (!is_array($rows)) {
                $rows = [];
            }
            foreach ($rows as $row) {
                if (is_array($row)) {
                    $out[] = $row;
                }
            }
            $page++;
            $next = (string) ($resp['data']['Next'] ?? '');
            if ($rows === [] || $next === '-1') {
                break;
            }
            if ($page > 100000) {
                break;
            }
        }
        $this->listCache[$parentId] = $out;
        return $out;
    }

    /** @return array<string,mixed> */
    private function resolveRaw(string $path): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return ['__root' => true, 'id' => $this->rootId, 'name' => '', 'isDir' => true];
        }
        if (isset($this->fileByPath[$path])) {
            return $this->fileByPath[$path];
        }
        $segments = explode('/', trim($path, '/'));
        $parentId = $this->rootId;
        $cur = '';
        $found = null;
        foreach ($segments as $seg) {
            $cur .= '/' . $seg;
            if (isset($this->fileByPath[$cur])) {
                $found = $this->fileByPath[$cur];
                $parentId = (string) ($found['FileId'] ?? '');
                continue;
            }
            $matched = null;
            foreach ($this->getFiles($parentId) as $row) {
                if ((string) ($row['FileName'] ?? '') === $seg) {
                    $matched = $row;
                    break;
                }
            }
            if ($matched === null) {
                throw new \RuntimeException('object not found');
            }
            $matched['__path'] = $cur;
            $this->fileByPath[$cur] = $matched;
            $found = $matched;
            $parentId = (string) ($matched['FileId'] ?? '');
        }
        return $found ?? ['__root' => true, 'id' => $this->rootId, 'name' => '', 'isDir' => true];
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        if ($dir === '/') {
            $id = $this->rootId;
        } else {
            $raw = $this->resolveRaw($dir);
            $id = (string) ($raw['FileId'] ?? '');
        }
        $out = [];
        foreach ($this->getFiles($id) as $row) {
            $name = (string) ($row['FileName'] ?? '');
            if ($name === '') {
                continue;
            }
            $childPath = Path::join($dir, $name);
            $row['__path'] = $childPath;
            $this->fileByPath[$childPath] = $row;
            $obj = Pan123Support::fileToObj($row, $childPath);
            $obj->provider = '123PanShare';
            $out[] = $obj;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootId;
            $obj->provider = '123PanShare';
            return $obj;
        }
        $raw = $this->resolveRaw($path);
        $obj = Pan123Support::fileToObj($raw, $path);
        $obj->provider = '123PanShare';
        return $obj;
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $raw = $this->resolveRaw($path);
        if (!empty($raw['__root'])) {
            throw new \RuntimeException("can't convert obj");
        }
        $body = [
            'shareKey' => $this->shareKey,
            'SharePwd' => $this->sharePwd,
            'etag' => (string) ($raw['Etag'] ?? ''),
            'fileId' => $raw['FileId'] ?? 0,
            's3keyFlag' => (string) ($raw['S3KeyFlag'] ?? ''),
            'size' => $raw['Size'] ?? 0,
        ];
        $resp = $this->request(self::MAIN_API . '/share/download/info', 'POST', $body);
        $downloadUrl = (string) ($resp['data']['DownloadURL'] ?? '');
        if ($downloadUrl === '') {
            throw new \RuntimeException('empty download url');
        }
        return Pan123Support::resolveDownloadLink($downloadUrl, (int) ($raw['Size'] ?? $file->size));
    }
}
