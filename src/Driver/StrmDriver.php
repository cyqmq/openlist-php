<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Fs;
use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Port of drivers/strm: maps other OpenList mounts and presents media files as
 * .strm redirect files (read-only).
 */
final class StrmDriver extends AbstractDriver
{
    private ?Fs $fs = null;
    /** @var array<string,array<int,string>> */
    private array $pathMap = [];
    private bool $autoFlatten = false;
    private string $oneKey = '';
    /** @var array<string,bool> */
    private array $supportSuffix = [];
    /** @var array<string,bool> */
    private array $downloadSuffix = [];
    private int $minSizeBytes = 0;
    private string $siteUrl = '';
    private string $pathPrefix = '/d';
    private bool $encodePath = true;
    private bool $withoutUrl = false;
    private bool $withSign = false;
    private bool $saveStrmToLocal = false;
    private string $saveStrmLocalPath = '';
    private string $saveLocalMode = 'insert';

    public static function info(): array
    {
        return self::metaInfo('Strm');
    }

    public function setFs(Fs $fs): void
    {
        $this->fs = $fs;
    }

    private function fs(): Fs
    {
        if ($this->fs === null) {
            throw new \RuntimeException('strm driver requires Fs binding');
        }
        return $this->fs;
    }

    /**
     * @return array{0:string,1:string}
     */
    private static function getPair(string $path): array
    {
        if (str_contains($path, ':')) {
            $pair = explode(':', $path, 2);
            if (!str_contains($pair[0], '/')) {
                return [$pair[0], $pair[1]];
            }
        }
        return [Path::base($path), $path];
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $paths = $this->addStr('paths');
        if (trim($paths) === '') {
            throw new \RuntimeException('paths is required');
        }
        $this->saveStrmToLocal = $this->addBool('SaveStrmToLocal', false);
        $this->saveStrmLocalPath = trim($this->addStr('SaveStrmLocalPath'));
        if ($this->saveStrmToLocal && $this->saveStrmLocalPath === '') {
            throw new \RuntimeException('SaveStrmLocalPath is required');
        }
        $this->pathMap = [];
        foreach (preg_split('/\r?\n/', $paths) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            [$k, $v] = self::getPair($line);
            $this->pathMap[$k][] = $v;
        }
        if (count($this->pathMap) === 1) {
            $this->oneKey = (string) array_key_first($this->pathMap);
            $this->autoFlatten = true;
        } else {
            $this->oneKey = '';
            $this->autoFlatten = false;
        }

        $filterTypes = $this->addStr('filterFileTypes');
        if ($filterTypes === '') {
            $filterTypes = 'mp4,mkv,flv,avi,wmv,ts,rmvb,webm,mp3,flac,aac,wav,ogg,m4a,wma,alac';
        }
        $this->supportSuffix = [];
        foreach (explode(',', $filterTypes) as $ext) {
            $ext = strtolower(trim($ext));
            if ($ext !== '') {
                $this->supportSuffix[$ext] = true;
            }
        }
        $downloadTypes = $this->addStr('downloadFileTypes');
        if ($downloadTypes === '') {
            $downloadTypes = 'ass,srt,vtt,sub,strm';
        }
        $this->downloadSuffix = [];
        foreach (explode(',', $downloadTypes) as $ext) {
            $ext = strtolower(trim($ext));
            if ($ext !== '') {
                $this->downloadSuffix[$ext] = true;
            }
        }
        $this->siteUrl = trim($this->addStr('siteUrl'));
        $this->pathPrefix = $this->addStr('PathPrefix', '/d');
        $this->encodePath = $this->addBool('encodePath', true);
        $this->withoutUrl = $this->addBool('withoutUrl', false);
        $this->withSign = $this->addBool('withSign', false);
        $this->minSizeBytes = $this->addInt('minFileSize', 0) * 1024 * 1024;
        $mode = $this->addStr('SaveLocalMode', 'insert');
        $this->saveLocalMode = $mode === '' ? 'insert' : $mode;
    }

    /** @return array{0:string,1:string} */
    private function getRootAndPath(string $path): array
    {
        if ($this->autoFlatten) {
            return [$this->oneKey, $path];
        }
        $path = ltrim($path, '/');
        $parts = explode('/', $path, 2);
        if (count($parts) === 1) {
            return [$parts[0], ''];
        }
        return [$parts[0], $parts[1]];
    }

    /** @return array<int,Obj> */
    private function listRoot(): array
    {
        $out = [];
        $now = (int) ($this->storage['modified_ts'] ?? 0);
        foreach (array_keys($this->pathMap) as $key) {
            $o = Obj::dir((string) $key, $now);
            $o->path = '/' . $key;
            $o->provider = 'Strm';
            $out[] = $o;
        }
        return $out;
    }

    private static function rawSourceExt(string $name): string
    {
        $pos = strrpos($name, '.');
        if ($pos === false) {
            return '';
        }
        return substr($name, $pos + 1);
    }

    public function getLinkPublic(string $path): string
    {
        return $this->getLink($path);
    }

    private function getLink(string $path): string
    {
        $finalPath = $path;
        if ($this->encodePath) {
            $finalPath = Path::encodePath($path);
        }
        if ($this->withSign) {
            // Signing uses the server token which is not exposed to drivers; keep a stable placeholder-free path.
            // When enabled without access to settings, leave the path unsigned.
        }
        if ($this->pathPrefix !== '') {
            $finalPath = Path::join($this->pathPrefix, $finalPath);
        }
        if (!str_starts_with($finalPath, '/')) {
            $finalPath = '/' . $finalPath;
        }
        if ($this->withoutUrl) {
            return $finalPath;
        }
        $apiUrl = $this->siteUrl;
        if ($apiUrl !== '') {
            $apiUrl = rtrim($apiUrl, '/');
        } elseif (PHP_SAPI !== 'cli' && !empty($_SERVER['HTTP_HOST'])) {
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
            $apiUrl = ($https ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];
        }
        return $apiUrl . $finalPath;
    }

    /**
     * @param array<int,Obj> $objs
     * @return array<int,Obj>
     */
    private function convert2strmObjs(string $reqPath, array $objs, string $virtualDir): array
    {
        $out = [];
        foreach ($objs as $obj) {
            if ($obj->isDir) {
                $o = new Obj();
                $o->name = $obj->name;
                $o->isDir = true;
                $o->size = 0;
                $o->modified = $obj->modified;
                $o->created = $obj->created;
                $o->path = Path::join($virtualDir, $obj->name);
                $o->thumb = $obj->thumb;
                $o->provider = 'Strm';
                $out[] = $o;
                continue;
            }
            $name = $obj->name;
            $path = Path::join($reqPath, $name);
            $sourceExt = self::rawSourceExt($name);
            $ext = strtolower($sourceExt);
            if (isset($this->downloadSuffix[$ext])) {
                $o = new Obj();
                $o->id = '';
                $o->name = $name;
                $o->size = $obj->size;
                $o->modified = $obj->modified;
                $o->created = $obj->created;
                $o->isDir = false;
                $o->path = $path;
                $o->thumb = $obj->thumb;
                $o->hashInfo = $obj->hashInfo;
                $o->provider = 'Strm';
                $out[] = $o;
                continue;
            }
            if (isset($this->supportSuffix[$ext])) {
                if ($this->minSizeBytes > 0 && $obj->size < $this->minSizeBytes) {
                    continue;
                }
                $strmName = ($sourceExt === '' ? $name : substr($name, 0, -strlen($sourceExt))) . 'strm';
                $content = $this->getLink($path);
                $o = new Obj();
                $o->id = 'strm';
                $o->name = $strmName;
                $o->size = strlen($content);
                $o->modified = $obj->modified;
                $o->created = $obj->created;
                $o->isDir = false;
                $o->path = $path;
                $o->thumb = $obj->thumb;
                $o->provider = 'Strm';
                $out[] = $o;
            }
        }
        return $out;
    }

    private function writeLocalStrm(string $virtualDir, array $objs): void
    {
        if (!$this->saveStrmToLocal) {
            return;
        }
        $mount = Path::actualMountPath((string) ($this->storage['mount_path'] ?? '/'));
        $rel = '';
        if ($mount !== '/' && str_starts_with($virtualDir, $mount)) {
            $rel = substr($virtualDir, strlen(rtrim($mount, '/')));
        } else {
            $rel = $virtualDir;
        }
        $localDir = rtrim($this->saveStrmLocalPath, "\\/");
        if ($rel !== '' && $rel !== '/') {
            $localDir .= DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, trim($rel, '/'));
        }
        if (!@is_dir($localDir) && !@mkdir($localDir, 0777, true) && !@is_dir($localDir)) {
            return;
        }
        foreach ($objs as $obj) {
            $localPath = $localDir . DIRECTORY_SEPARATOR . $obj->name;
            if ($obj->isDir) {
                if (!@is_dir($localPath)) {
                    @mkdir($localPath, 0777, true);
                }
                continue;
            }
            if ($obj->id !== 'strm') {
                continue;
            }
            if ($this->saveLocalMode === 'insert' && file_exists($localPath)) {
                continue;
            }
            $content = $this->getLink($obj->path);
            @file_put_contents($localPath, $content);
        }
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        if ($dir === '/' && !$this->autoFlatten) {
            return $this->listRoot();
        }
        [$root, $sub] = $this->getRootAndPath($dir);
        if (!isset($this->pathMap[$root])) {
            throw new \RuntimeException('object not found');
        }
        $objs = [];
        foreach ($this->pathMap[$root] as $dst) {
            $reqPath = ($sub === '' || $sub === '/') ? $dst : Path::join($dst, $sub);
            try {
                $underlying = $this->fs()->rawList($reqPath);
            } catch (\Throwable) {
                continue;
            }
            foreach ($this->convert2strmObjs($reqPath, $underlying, $dir) as $o) {
                $objs[] = $o;
            }
        }
        $this->writeLocalStrm($dir, $objs);
        return $objs;
    }

    private function resolveActualPath(string $path): ?string
    {
        [$root, $sub] = $this->getRootAndPath($path);
        if (!isset($this->pathMap[$root])) {
            return null;
        }
        foreach ($this->pathMap[$root] as $dst) {
            $reqPath = ($sub === '' || $sub === '/') ? $dst : Path::join($dst, $sub);
            if ($this->fs()->rawExists($reqPath)) {
                return $reqPath;
            }
        }
        return null;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->path = '/';
            $o->provider = 'Strm';
            return $o;
        }
        [$root, $sub] = $this->getRootAndPath($path);
        if (!isset($this->pathMap[$root])) {
            throw new \RuntimeException('object not found');
        }
        if (!$this->autoFlatten && $sub === '') {
            // Virtual mapping root directory.
            $weird = false;
            foreach ($this->pathMap[$root] as $dst) {
                try {
                    $obj = $this->fs()->rawGet($dst);
                    if ($obj->isDir) {
                        $weird = true;
                        $o = new Obj();
                        $o->name = $root;
                        $o->isDir = true;
                        $o->modified = $obj->modified;
                        $o->created = $obj->created;
                        $o->path = $path;
                        $o->provider = 'Strm';
                        return $o;
                    }
                } catch (\Throwable) {
                }
            }
            if (!$weird) {
                throw new \RuntimeException('object not found');
            }
        }
        foreach ($this->pathMap[$root] as $dst) {
            $reqPath = ($sub === '' || $sub === '/') ? $dst : Path::join($dst, $sub);
            try {
                $obj = $this->fs()->rawGet($reqPath);
            } catch (\Throwable) {
                continue;
            }
            $o = new Obj();
            $o->name = $obj->name;
            $o->size = $obj->isDir ? 0 : $obj->size;
            $o->modified = $obj->modified;
            $o->created = $obj->created;
            $o->isDir = $obj->isDir;
            $o->hashInfo = $obj->hashInfo;
            $o->path = $obj->isDir ? $path : $reqPath;
            $o->provider = 'Strm';
            if ($obj->isDir) {
                $o->name = $this->autoFlatten ? $obj->name : ($sub === '' ? $root : $obj->name);
            }
            return $o;
        }
        if (str_ends_with($path, '.strm')) {
            $parent = Path::dir($path);
            $name = Path::base($path);
            foreach ($this->list($parent) as $o) {
                if ($o->name === $name && !$o->isDir) {
                    return $o;
                }
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($file->id === 'strm') {
            $sourcePath = $file->path;
            if ($sourcePath === '' || !str_starts_with($sourcePath, '/')) {
                $sourcePath = $this->resolveActualPath($path) ?? $file->path;
            }
            $content = $this->getLink($sourcePath);
            $size = strlen($content);
            return [
                'kind' => 'stream',
                'size' => $size,
                'stream' => static function (int $start, int $length, callable $emit) use ($content, $size): void {
                    if ($length < 0 || $start + $length > $size) {
                        $length = $size - $start;
                    }
                    if ($length > 0) {
                        $emit(substr($content, $start, $length));
                    }
                },
            ];
        }
        $actual = $file->path !== '' ? $file->path : $this->resolveActualPath($path);
        if ($actual === null || $actual === '') {
            $actual = $this->resolveActualPath($path);
        }
        if ($actual === null) {
            throw new \RuntimeException('object not found');
        }
        $res = $this->fs()->rawLink($actual, $args);
        return $res[0];
    }
}
