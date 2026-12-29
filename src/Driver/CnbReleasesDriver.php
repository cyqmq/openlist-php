<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/cnb_releases (CNB / cnb.cool releases as a storage tree).
 *
 * Root lists releases as directories; a release lists its assets as files.
 * Supports mkdir at root (create release), rename release (when not using tag
 * names), remove release/asset, and asset upload through CNB's presigned
 * multipart upload-url + verify flow.
 */
final class CnbReleasesDriver extends AbstractDriver
{
    private const API_BASE = 'https://api.cnb.cool';
    private const USER_AGENT = 'Mozilla/5.0 (Macintosh; Apple macOS 26_1_0) AppleWebKit/537.36 (KHTML, like Gecko) Safari/537.36 Chrome/142.0.0.0 OpenList/425.6.30';

    private string $rootId = '0';
    private string $repo = '';
    private string $token = '';
    private bool $useTagName = false;
    private string $defaultBranch = 'main';

    public static function info(): array
    {
        return self::metaInfo('CNB Releases');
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
        $root = trim((string) ($this->addition['root_folder_id'] ?? ''));
        $this->rootId = $root;
        $this->repo = (string) ($this->addition['repo'] ?? '');
        $this->token = (string) ($this->addition['token'] ?? '');
        $this->useTagName = self::toBool($this->addition['use_tag_name'] ?? null, false);
        $branch = trim((string) ($this->addition['default_branch'] ?? 'main'));
        $this->defaultBranch = $branch !== '' ? $branch : 'main';
    }

    /**
     * @param mixed $body JSON array or form array (depending on $form)
     * @return array<mixed>
     */
    private function request(string $method, string $path, mixed $body = null, bool $form = false, bool $expectJson = true): array
    {
        if (str_starts_with($path, 'http')) {
            $url = $path;
        } else {
            $url = self::API_BASE . $path;
        }
        $headers = [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $this->token,
        ];
        $opts = ['timeout' => 120, 'follow' => true];
        if ($form) {
            $opts['form_urlencoded'] = true;
        } elseif ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        $res = Http::request($method, $url, $body, $headers, $opts);
        if (!in_array($res['status'], [200, 201, 204], true)) {
            throw new \RuntimeException(
                'failed to request ' . $url . ', status code: ' . $res['status'] . ', message: ' . $res['body']
            );
        }
        if (!$expectJson) {
            return [];
        }
        if (trim($res['body']) === '' || !is_array($res['json'])) {
            throw new \RuntimeException('invalid json response from ' . $url);
        }
        return $res['json'];
    }

    /** @return array<int,array<string,mixed>> */
    private function listReleases(): array
    {
        $json = $this->request('GET', '/' . $this->repo . '/-/releases');
        $out = [];
        if (array_is_list($json)) {
            foreach ($json as $r) {
                if (is_array($r)) {
                    $out[] = $r;
                }
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $release */
    private function displayName(array $release): string
    {
        return $this->useTagName
            ? (string) ($release['tag_name'] ?? '')
            : (string) ($release['name'] ?? '');
    }

    /** @param array<string,mixed> $release */
    private function releaseToObj(array $release, string $internalPath): Obj
    {
        $o = new Obj();
        $o->id = (string) ($release['id'] ?? '');
        $o->name = $this->displayName($release);
        $o->size = self::sumAssetsSize((array) ($release['assets'] ?? []));
        $o->isDir = true;
        $o->created = Util::parseTime($release['created_at'] ?? null);
        $o->modified = Util::parseTime($release['updated_at'] ?? ($release['created_at'] ?? null));
        $o->path = $internalPath;
        $o->provider = 'CNB Releases';
        return $o;
    }

    /** @param array<int,mixed> $assets */
    private static function sumAssetsSize(array $assets): int
    {
        $size = 0;
        foreach ($assets as $asset) {
            if (is_array($asset)) {
                $size += (int) ($asset['size'] ?? 0);
            }
        }
        return $size;
    }

    /**
     * @param array<string,mixed> $asset
     */
    private function assetToObj(array $asset, string $internalDir): Obj
    {
        $o = new Obj();
        $o->id = (string) ($asset['id'] ?? '');
        $o->name = (string) ($asset['name'] ?? '');
        $o->size = (int) ($asset['size'] ?? 0);
        $o->isDir = false;
        $o->created = Util::parseTime($asset['created_at'] ?? null);
        $o->modified = Util::parseTime($asset['updated_at'] ?? ($asset['created_at'] ?? null));
        $remotePath = (string) ($asset['path'] ?? '');
        $o->path = $remotePath !== '' ? $remotePath : Path::join($internalDir, $o->name);
        $o->provider = 'CNB Releases';
        return $o;
    }

    /**
     * @return array{0:string,1:array<string,mixed>}
     */
    private function resolveReleaseByFirstSegment(string $internalPath): array
    {
        $internalPath = Path::fixAndClean('/' . ltrim($internalPath, '/'));
        if ($internalPath === '/') {
            throw new \RuntimeException('object not found');
        }
        $segments = explode('/', trim($internalPath, '/'));
        $releaseName = $segments[0];
        foreach ($this->listReleases() as $release) {
            if ($this->displayName($release) === $releaseName) {
                return [(string) ($release['id'] ?? ''), $release];
            }
        }
        throw new \RuntimeException('object not found');
    }

    /** @return array<string,mixed> */
    private function fetchRelease(string $releaseId): array
    {
        return $this->request('GET', '/' . $this->repo . '/-/releases/' . rawurlencode($releaseId));
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    /** @return array<int,Obj> */
    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        if ($dir === '/') {
            $out = [];
            foreach ($this->listReleases() as $release) {
                $name = $this->displayName($release);
                if ($name === '') {
                    continue;
                }
                $out[] = $this->releaseToObj($release, Path::join('/', $name));
            }
            return $out;
        }
        $segments = explode('/', trim($dir, '/'));
        if (count($segments) > 1) {
            throw new \RuntimeException('not a directory');
        }
        [$releaseId] = $this->resolveReleaseByFirstSegment($dir);
        $release = $this->fetchRelease($releaseId);
        $out = [];
        foreach ((array) ($release['assets'] ?? []) as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $name = (string) ($asset['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[] = $this->assetToObj($asset, $dir);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->id = $this->rootId;
            $o->provider = 'CNB Releases';
            return $o;
        }
        $segments = explode('/', trim($path, '/'));
        [$releaseId, $release] = $this->resolveReleaseByFirstSegment($path);
        if (count($segments) === 1) {
            return $this->releaseToObj($release, Path::join('/', $segments[0]));
        }
        if (count($segments) === 2) {
            $full = $this->fetchRelease($releaseId);
            $assetName = $segments[1];
            foreach ((array) ($full['assets'] ?? []) as $asset) {
                if (is_array($asset) && (string) ($asset['name'] ?? '') === $assetName) {
                    return $this->assetToObj($asset, '/' . $segments[0]);
                }
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $remote = $file->path;
        if ($remote === '') {
            try {
                $resolved = $this->get($path);
                if ($resolved->path !== '') {
                    $remote = $resolved->path;
                }
            } catch (\Throwable) {
            }
        }
        if ($remote === '') {
            $remote = $path;
        }
        return ['kind' => 'redirect', 'url' => 'https://cnb.cool' . $remote];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentDir = Path::fixAndClean('/' . ltrim($parentDir, '/'));
        if ($parentDir !== '/') {
            throw new \RuntimeException('not implement');
        }
        $branch = $this->defaultBranch !== '' ? $this->defaultBranch : 'main';
        $this->request('POST', '/' . $this->repo . '/-/releases', [
            'name' => $name,
            'tag_name' => $name,
            'target_commitish' => $branch,
        ], false, false);
    }

    public function rename(string $path, string $newName): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($this->useTagName) {
            throw new \RuntimeException('not implement');
        }
        $segments = explode('/', trim($path, '/'));
        if ($path === '/' || count($segments) !== 1) {
            throw new \RuntimeException('not implement');
        }
        [$releaseId] = $this->resolveReleaseByFirstSegment($path);
        $this->request(
            'PATCH',
            '/' . $this->repo . '/-/releases/' . rawurlencode($releaseId),
            ['name' => $newName],
            true,
            false
        );
    }

    public function remove(string $path, bool $isDir): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            throw new \RuntimeException('cannot remove root');
        }
        $segments = explode('/', trim($path, '/'));
        [$releaseId, $release] = $this->resolveReleaseByFirstSegment($path);
        if ($isDir || count($segments) === 1) {
            $this->request('DELETE', '/' . $this->repo . '/-/releases/' . rawurlencode($releaseId), null, false, false);
            return;
        }
        $full = $this->fetchRelease($releaseId);
        $assetName = $segments[1];
        $assetId = '';
        foreach ((array) ($full['assets'] ?? []) as $asset) {
            if (is_array($asset) && (string) ($asset['name'] ?? '') === $assetName) {
                $assetId = (string) ($asset['id'] ?? '');
                break;
            }
        }
        if ($assetId === '') {
            throw new \RuntimeException('object not found');
        }
        $this->request(
            'DELETE',
            '/' . $this->repo . '/-/releases/' . rawurlencode($releaseId) . '/assets/' . rawurlencode($assetId),
            null,
            false,
            false
        );
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        if ($dstDir === '/') {
            throw new \RuntimeException('release id required');
        }
        [$releaseId] = $this->resolveReleaseByFirstSegment($dstDir);
        $size = (int) filesize($sourceFile);

        $info = $this->request(
            'POST',
            '/' . $this->repo . '/-/releases/' . rawurlencode($releaseId) . '/asset-upload-url',
            [
                'asset_name' => $name,
                'overwrite' => true,
                'size' => $size,
            ]
        );
        $uploadUrl = (string) ($info['upload_url'] ?? '');
        $verifyUrl = (string) ($info['verify_url'] ?? '');
        $expires = (int) ($info['expires_in_sec'] ?? 300);
        if ($uploadUrl === '') {
            throw new \RuntimeException('empty upload url');
        }

        $contents = $size > 0 ? file_get_contents($sourceFile) : '';
        if ($contents === false) {
            throw new \RuntimeException('failed to read upload file');
        }
        $boundary = '----OpenListBoundary' . bin2hex(random_bytes(12));
        $safeName = str_replace(['\\', '"'], ['\\\\', '\\"'], $name);
        $head = '--' . $boundary . "\r\n"
            . 'Content-Disposition: form-data; name="file"; filename="' . $safeName . '"' . "\r\n"
            . 'Content-Type: application/octet-stream' . "\r\n\r\n";
        $tail = "\r\n--" . $boundary . "--\r\n";
        $body = $head . $contents . $tail;
        $timeout = max(1, $expires + 1);
        $res = Http::request('POST', $uploadUrl, $body, [
            'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
            'User-Agent' => self::USER_AGENT,
        ], ['timeout' => $timeout, 'follow' => true]);
        if ($res['status'] !== 204) {
            throw new \RuntimeException('upload file failed: status ' . $res['status']);
        }

        if ($verifyUrl === '') {
            throw new \RuntimeException('empty verify url');
        }
        $this->request('POST', $verifyUrl, null, false, false);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }
}
