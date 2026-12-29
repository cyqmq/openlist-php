<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/github_releases (GitHub Releases as a read-only tree).
 *
 * Repo structure lines are either "owner/repo" (mounted at "/") or
 * "/mount/path:owner/repo". Supports latest-release mode and paginated
 * all-versions mode, optional README/LICENSE files, optional source code
 * zip/tarball entries, release-asset aggregation in parent directories and
 * download link rewriting through gh_proxy.
 */
final class GithubReleasesDriver extends AbstractDriver
{
    private string $rootFolder = '/';
    /** @var array<int,array{point:string,repo:string}> */
    private array $points = [];
    private bool $showReadme = true;
    private bool $showSourceCode = false;
    private bool $showAllVersion = false;
    private int $perPage = 30;
    private int $maxPage = 0;
    private string $token = '';
    private string $ghProxy = '';

    public static function info(): array
    {
        return self::metaInfo('GitHub Releases');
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
        $this->rootFolder = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $this->showReadme = self::toBool($this->addition['show_readme'] ?? null, true);
        $this->showSourceCode = self::toBool($this->addition['show_source_code'] ?? null, false);
        $this->showAllVersion = self::toBool($this->addition['show_all_version'] ?? null, false);
        $this->perPage = (int) ($this->addition['per_page'] ?? 30);
        $this->maxPage = (int) ($this->addition['max_page'] ?? 0);
        $this->token = trim((string) ($this->addition['token'] ?? ''));
        $this->ghProxy = trim((string) ($this->addition['gh_proxy'] ?? ''));
        $this->parseRepos((string) ($this->addition['repo_structure'] ?? ''));
    }

    private function parseRepos(string $text): void
    {
        $points = [];
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = explode(':', $line);
            if (count($parts) === 1) {
                $path = '/';
                $repo = $parts[0];
            } elseif (count($parts) === 2) {
                $path = '/' . trim($parts[0], '/');
                $repo = $parts[1];
            } else {
                throw new \RuntimeException('invalid format: ' . $line);
            }
            $points[] = ['point' => $path, 'repo' => $repo];
        }
        $this->points = $points;
    }

    private function effectivePath(string $internal): string
    {
        $internal = Path::fixAndClean('/' . ltrim($internal, '/'));
        if ($this->rootFolder === '/') {
            return $internal;
        }
        return $internal === '/' ? $this->rootFolder : Path::join($this->rootFolder, $internal);
    }

    /** @return array<string,mixed>|null */
    private function getRequest(string $url): ?array
    {
        $headers = [
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
        ];
        if ($this->token !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->token;
        }
        $res = Http::request('GET', $url, null, $headers, ['timeout' => 60]);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('github api error: status ' . $res['status']);
        }
        if (!is_array($res['json'])) {
            throw new \RuntimeException('github api error: invalid json response');
        }
        return $res['json'];
    }

    /** @return array<string,mixed>|null */
    private function getLatestRelease(string $repo): ?array
    {
        $json = $this->getRequest('https://api.github.com/repos/' . $repo . '/releases/latest');
        return is_array($json) ? $json : null;
    }

    /** @return array<int,array<string,mixed>> */
    private function getAllReleases(string $repo): array
    {
        $perPage = $this->perPage;
        if ($perPage < 1) {
            $perPage = 30;
        } elseif ($perPage > 100) {
            $perPage = 100;
        }
        $maxPage = $this->maxPage < 0 ? 0 : $this->maxPage;
        $all = [];
        $page = 1;
        while (true) {
            $url = 'https://api.github.com/repos/' . $repo . '/releases?per_page=' . $perPage . '&page=' . $page;
            $list = $this->getRequest($url);
            if (!is_array($list)) {
                break;
            }
            $releases = [];
            foreach ($list as $r) {
                if (is_array($r)) {
                    $releases[] = $r;
                }
            }
            if ($releases === []) {
                break;
            }
            foreach ($releases as $r) {
                $all[] = $r;
            }
            if ($maxPage > 0 && $page >= $maxPage) {
                break;
            }
            if (count($releases) < $perPage) {
                break;
            }
            $page++;
        }
        return $all;
    }

    /** @return array<int,array<string,mixed>> */
    private function fetchRepoFiles(string $repo): array
    {
        $json = $this->getRequest('https://api.github.com/repos/' . $repo . '/contents');
        $out = [];
        if (is_array($json)) {
            foreach ($json as $f) {
                if (is_array($f)) {
                    $out[] = $f;
                }
            }
        }
        return $out;
    }

    private static function getNextDir(string $wholePath, string $basePath): string
    {
        $basePath = rtrim($basePath, '/') . '/';
        if (!str_starts_with($wholePath, $basePath)) {
            return '';
        }
        $remainingPath = ltrim(substr($wholePath, strlen($basePath)), '/');
        if ($remainingPath !== '') {
            $parts = explode('/', $remainingPath);
            $nextDir = $parts[0];
            if (str_starts_with($wholePath, rtrim($basePath, '/') . '/' . $nextDir)) {
                return $nextDir;
            }
        }
        return '';
    }

    /**
     * @param array<string,mixed> $file
     * @return array{path:string,name:string,size:int,type:string,updateAt:string,createAt:string,url:string}
     */
    private static function makeFile(string $path, string $name, int $size, string $type, string $updateAt, string $createAt, string $url): array
    {
        return [
            'path' => $path,
            'name' => $name,
            'size' => $size,
            'type' => $type,
            'updateAt' => $updateAt,
            'createAt' => $createAt,
            'url' => $url,
        ];
    }

    /**
     * @param array<string,mixed> $release
     * @return array<int,array<string,mixed>>
     */
    private static function releaseToFiles(string $point, array $release): array
    {
        $files = [];
        foreach ((array) ($release['assets'] ?? []) as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $name = (string) ($asset['name'] ?? '');
            $files[] = self::makeFile(
                Path::join($point, $name),
                $name,
                (int) ($asset['size'] ?? 0),
                'file',
                (string) ($asset['updated_at'] ?? ''),
                (string) ($asset['created_at'] ?? ''),
                (string) ($asset['browser_download_url'] ?? '')
            );
        }
        return $files;
    }

    /** @param array<string,mixed> $release */
    private static function releaseSize(array $release): int
    {
        $size = 0;
        foreach ((array) ($release['assets'] ?? []) as $asset) {
            if (is_array($asset)) {
                $size += (int) ($asset['size'] ?? 0);
            }
        }
        return $size;
    }

    /**
     * @param array<int,array<string,mixed>> $releases
     * @return array<int,array<string,mixed>>
     */
    private static function releasesToVersionDirs(string $point, array $releases): array
    {
        $files = [];
        foreach ($releases as $release) {
            $tag = (string) ($release['tag_name'] ?? '');
            $files[] = self::makeFile(
                Path::join($point, $tag),
                $tag,
                self::releaseSize($release),
                'dir',
                (string) ($release['published_at'] ?? ''),
                (string) ($release['created_at'] ?? ''),
                (string) ($release['html_url'] ?? '')
            );
        }
        return $files;
    }

    /**
     * @param array<int,array<string,mixed>> $releases
     * @return array<int,array<string,mixed>>
     */
    private static function releaseAssetsByTag(string $point, string $tagName, array $releases): array
    {
        foreach ($releases as $release) {
            if ((string) ($release['tag_name'] ?? '') === $tagName) {
                $files = [];
                foreach ((array) ($release['assets'] ?? []) as $asset) {
                    if (!is_array($asset)) {
                        continue;
                    }
                    $name = (string) ($asset['name'] ?? '');
                    $files[] = self::makeFile(
                        Path::join(Path::join($point, $tagName), $name),
                        $name,
                        (int) ($asset['size'] ?? 0),
                        'file',
                        (string) ($asset['updated_at'] ?? ''),
                        (string) ($asset['created_at'] ?? ''),
                        (string) ($asset['browser_download_url'] ?? '')
                    );
                }
                return $files;
            }
        }
        return [];
    }

    /** @param array<int,array<string,mixed>> $releases */
    private static function releasesTotalSize(array $releases): int
    {
        $size = 0;
        foreach ($releases as $release) {
            $size += self::releaseSize($release);
        }
        return $size;
    }

    /**
     * @param array<string,mixed> $release
     * @return array<int,array<string,mixed>>
     */
    private static function sourceCodeFiles(string $point, array $release): array
    {
        return [
            self::makeFile(
                Path::join($point, 'Source code (zip)'),
                'Source code (zip)',
                1,
                'file',
                (string) ($release['created_at'] ?? ''),
                (string) ($release['created_at'] ?? ''),
                (string) ($release['zipball_url'] ?? '')
            ),
            self::makeFile(
                Path::join($point, 'Source code (tar.gz)'),
                'Source code (tar.gz)',
                1,
                'file',
                (string) ($release['created_at'] ?? ''),
                (string) ($release['created_at'] ?? ''),
                (string) ($release['tarball_url'] ?? '')
            ),
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $releases
     * @return array<int,array<string,mixed>>
     */
    private static function sourceCodeFilesByTag(string $point, array $releases, string $tagName): array
    {
        foreach ($releases as $release) {
            if ((string) ($release['tag_name'] ?? '') === $tagName) {
                return self::sourceCodeFiles($point, $release);
            }
        }
        return [];
    }

    /**
     * @param array<int,array<string,mixed>> $fileInfos
     * @return array<int,array<string,mixed>>
     */
    private static function otherFiles(string $point, array $fileInfos): array
    {
        $files = [];
        $defaultTime = '1970-01-01T00:00:00Z';
        foreach ($fileInfos as $file) {
            if ((string) ($file['type'] ?? '') === 'dir') {
                continue;
            }
            $name = (string) ($file['name'] ?? '');
            if (strcasecmp($name, 'README.md') === 0 || str_starts_with($name, 'LICENSE')) {
                $files[] = self::makeFile(
                    Path::join($point, $name),
                    $name,
                    (int) ($file['size'] ?? 0),
                    'file',
                    $defaultTime,
                    $defaultTime,
                    (string) ($file['download_url'] ?? '')
                );
            }
        }
        return $files;
    }

    /** @return array<int,Obj> */
    private function fileArraysToObjs(array $files, string $internalDir): array
    {
        $out = [];
        foreach ($files as $f) {
            $o = new Obj();
            $o->id = (string) $f['url'];
            $o->name = (string) $f['name'];
            $o->size = (int) $f['size'];
            $o->isDir = $f['type'] === 'dir';
            $ts = Util::parseTime($f['createAt']);
            $o->modified = $ts;
            $o->created = $ts;
            $o->path = Path::join($internalDir, (string) $f['name']);
            $o->provider = 'GitHub Releases';
            $out[] = $o;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    /** @return array<int,Obj> */
    public function list(string $dir): array
    {
        $internal = Path::fixAndClean('/' . ltrim($dir, '/'));
        $path = '/' . trim($this->effectivePath($internal), '/');
        if ($path === '') {
            $path = '/';
        }
        $files = [];

        foreach ($this->points as $point) {
            $pt = $point['point'];
            $repo = $point['repo'];
            $effective = $path === '' ? '/' : $path;
            if ($effective !== '/' && !str_starts_with($effective, '/')) {
                $effective = '/' . $effective;
            }

            if (!$this->showAllVersion) {
                try {
                    $release = $this->getLatestRelease($repo);
                } catch (\Throwable) {
                    continue;
                }
                if ($release === null) {
                    continue;
                }
                if ($pt === $effective) {
                    foreach (self::releaseToFiles($pt, $release) as $f) {
                        $files[] = $f;
                    }
                    if ($this->showReadme) {
                        try {
                            $other = $this->fetchRepoFiles($repo);
                            foreach (self::otherFiles($pt, $other) as $f) {
                                $files[] = $f;
                            }
                        } catch (\Throwable) {
                        }
                    }
                    if ($this->showSourceCode) {
                        foreach (self::sourceCodeFiles($pt, $release) as $f) {
                            $files[] = $f;
                        }
                    }
                } elseif (str_starts_with($pt, $effective)) {
                    $nextDir = self::getNextDir($pt, $effective);
                    if ($nextDir === '') {
                        continue;
                    }
                    $hasSameDir = false;
                    foreach ($files as &$existing) {
                        if ($existing['name'] === $nextDir) {
                            $hasSameDir = true;
                            $existing['size'] += self::releaseSize($release);
                            break;
                        }
                    }
                    unset($existing);
                    if (!$hasSameDir) {
                        $files[] = self::makeFile(
                            Path::join($effective, $nextDir),
                            $nextDir,
                            self::releaseSize($release),
                            'dir',
                            (string) ($release['published_at'] ?? ''),
                            (string) ($release['created_at'] ?? ''),
                            ''
                        );
                    }
                }
            } else {
                try {
                    $releases = $this->getAllReleases($repo);
                } catch (\Throwable) {
                    continue;
                }
                if ($releases === []) {
                    if ($pt === $effective && $this->showReadme) {
                        try {
                            $other = $this->fetchRepoFiles($repo);
                            foreach (self::otherFiles($pt, $other) as $f) {
                                $files[] = $f;
                            }
                        } catch (\Throwable) {
                        }
                    }
                    continue;
                }
                if ($pt === $effective) {
                    foreach (self::releasesToVersionDirs($pt, $releases) as $f) {
                        $files[] = $f;
                    }
                    if ($this->showReadme) {
                        try {
                            $other = $this->fetchRepoFiles($repo);
                            foreach (self::otherFiles($pt, $other) as $f) {
                                $files[] = $f;
                            }
                        } catch (\Throwable) {
                        }
                    }
                } elseif (str_starts_with($pt, $effective)) {
                    $nextDir = self::getNextDir($pt, $effective);
                    if ($nextDir === '') {
                        continue;
                    }
                    $totalSize = self::releasesTotalSize($releases);
                    $hasSameDir = false;
                    foreach ($files as &$existing) {
                        if ($existing['name'] === $nextDir) {
                            $hasSameDir = true;
                            $existing['size'] += $totalSize;
                            break;
                        }
                    }
                    unset($existing);
                    if (!$hasSameDir) {
                        $files[] = self::makeFile(
                            Path::join($effective, $nextDir),
                            $nextDir,
                            $totalSize,
                            'dir',
                            (string) ($releases[0]['published_at'] ?? ''),
                            (string) ($releases[0]['created_at'] ?? ''),
                            ''
                        );
                    }
                } elseif (str_starts_with($effective, $pt)) {
                    $tagName = self::getNextDir($effective, $pt);
                    if ($tagName === '') {
                        continue;
                    }
                    foreach (self::releaseAssetsByTag($pt, $tagName, $releases) as $f) {
                        $files[] = $f;
                    }
                    if ($this->showSourceCode) {
                        foreach (self::sourceCodeFilesByTag($pt, $releases, $tagName) as $f) {
                            $files[] = $f;
                        }
                    }
                }
            }
        }

        return $this->fileArraysToObjs($files, $internal);
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->provider = 'GitHub Releases';
            return $o;
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        foreach ($this->list($parent) as $obj) {
            if ($obj->name === $name) {
                return $obj;
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $url = $file->id;
        if ($url === '') {
            $resolved = $this->get($path);
            $url = $resolved->id;
        }
        if ($this->ghProxy !== '') {
            $pos = strpos($url, 'https://github.com');
            if ($pos !== false) {
                $url = substr($url, 0, $pos) . $this->ghProxy . substr($url, $pos + strlen('https://github.com'));
            }
        }
        return ['kind' => 'redirect', 'url' => $url];
    }
}
