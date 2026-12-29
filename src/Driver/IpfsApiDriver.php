<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;

/**
 * Port of drivers/ipfs_api: talks to the IPFS HTTP RPC API (/api/v0/...).
 * Read operations work in ipfs/ipns/mfs modes; writes are restricted to mfs.
 */
final class IpfsApiDriver extends AbstractDriver
{
    private string $mode = '';
    private string $endpoint = '';
    private string $gateway = '';
    private string $rootFolder = '/';

    public static function info(): array
    {
        return self::metaInfo('IPFS API');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->mode = strtolower(trim($this->addStr('mode')));
        $this->endpoint = rtrim($this->addStr('endpoint', 'http://127.0.0.1:5001'), '/');
        $this->gateway = rtrim($this->addStr('gateway', 'http://127.0.0.1:8080'), '/');
        $this->rootFolder = $this->rootPath();
    }

    private function mfsPath(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($this->rootFolder === '/') {
            return $path;
        }
        return $path === '/' ? $this->rootFolder : Path::join($this->rootFolder, $path);
    }

    /**
     * @param array<int|string,mixed> $args list of [name, value] pairs or assoc
     * @return array<mixed>
     */
    private function rpc(string $api, array $args = [], ?array $multipart = null, ?string $uploadField = null): array
    {
        $url = $this->endpoint . '/api/v0/' . ltrim($api, '/');
        if ($args !== []) {
            $pairs = [];
            $flatten = static function (string $k, mixed $v) use (&$pairs, &$flatten): void {
                if (is_array($v)) {
                    foreach ($v as $item) {
                        $flatten($k, $item);
                    }
                } else {
                    $pairs[] = rawurlencode($k) . '=' . rawurlencode(is_bool($v) ? ($v ? 'true' : 'false') : (string) $v);
                }
            };
            foreach ($args as $k => $v) {
                if (is_int($k)) {
                    if (is_array($v) && count($v) === 2) {
                        $flatten((string) $v[0], $v[1]);
                    }
                } else {
                    $flatten((string) $k, $v);
                }
            }
            $url .= '?' . implode('&', $pairs);
        }
        if ($multipart !== null) {
            $res = Http::request('POST', $url, $multipart, [], ['form' => true, 'timeout' => 0]);
        } else {
            $res = Http::request('POST', $url, '', [], ['timeout' => 120]);
        }
        $json = $res['json'];
        if ($res['status'] < 200 || $res['status'] >= 300) {
            $msg = is_array($json) ? (string) ($json['Message'] ?? $json['message'] ?? $res['body']) : $res['body'];
            throw new \RuntimeException('ipfs api error: ' . $msg);
        }
        if (!is_array($json)) {
            throw new \RuntimeException('ipfs api invalid response: ' . mb_substr($res['body'], 0, 200));
        }
        return $json;
    }

    /** @return array<string,mixed> */
    private function filesStat(string $path): array
    {
        return $this->rpc('files/stat', [['arg', $path]]);
    }

    /** @return array<int,array<string,mixed>> */
    private function ls(string $path): array
    {
        $json = $this->rpc('ls', [['arg', $path]]);
        $objects = $json['Objects'] ?? [];
        if (!is_array($objects) || $objects === []) {
            return [];
        }
        $links = $objects[0]['Links'] ?? [];
        $out = [];
        if (is_array($links)) {
            foreach ($links as $l) {
                if (is_array($l)) {
                    $out[] = $l;
                }
            }
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function addFile(string $file): array
    {
        $res = Http::request('POST', $this->endpoint . '/api/v0/add?stream-channels=true', [
            'file' => new \CURLFile($file),
        ], [], ['form' => true, 'timeout' => 0]);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('ipfs add failed: status ' . $res['status'] . ' ' . mb_substr($res['body'], 0, 200));
        }
        $last = null;
        foreach (preg_split('/\r?\n/', trim($res['body'])) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $d = json_decode($line, true);
            if (is_array($d)) {
                $last = $d;
            }
        }
        if (!is_array($last) || !isset($last['Hash'])) {
            throw new \RuntimeException('ipfs add returned invalid response: ' . mb_substr($res['body'], 0, 200));
        }
        return $last;
    }

    public function dbgPath(string $path): string
    {
        return $this->mfsPath($path);
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $ipfsPath = '';
        try {
            $obj = $this->get($dir);
            if ($obj->id !== '') {
                $ipfsPath = '/ipfs/' . $obj->id;
            }
        } catch (\Throwable) {
            $obj = null;
        }
        if ($ipfsPath === '') {
            $raw = $this->mfsPath($dir);
            if ($this->mode === 'ipfs') {
                $ipfsPath = $raw === '/' ? '/ipfs' : '/ipfs' . $raw;
            } elseif ($this->mode === 'ipns') {
                $ipfsPath = '/ipns' . $raw;
            } elseif ($this->mode === 'mfs') {
                $stat = $this->filesStat($raw);
                $ipfsPath = '/ipfs/' . (string) ($stat['Hash'] ?? '');
            } else {
                throw new \RuntimeException('mode error');
            }
        }
        $links = $this->ls($ipfsPath);
        $out = [];
        foreach ($links as $l) {
            $name = (string) ($l['Name'] ?? '');
            if ($name === '') {
                continue;
            }
            $type = $l['Type'] ?? 0;
            $isDir = $type === 1 || $type === 'directory' || $type === 'dir';
            $o = new Obj();
            $o->id = (string) ($l['Hash'] ?? '');
            $o->name = $name;
            $o->size = (int) ($l['Size'] ?? 0);
            $o->isDir = $isDir;
            $o->path = Path::join($dir, $name);
            $o->provider = 'IPFS API';
            $out[] = $o;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $rawPath = $this->mfsPath($path);
        switch ($this->mode) {
            case 'ipfs':
                $ipfsPath = $rawPath === '/' ? '/ipfs' : '/ipfs' . $rawPath;
                break;
            case 'ipns':
                $ipfsPath = $rawPath === '/' ? '/ipns' : '/ipns' . $rawPath;
                break;
            case 'mfs':
                $mfs = $this->filesStat($rawPath);
                $ipfsPath = '/ipfs/' . (string) ($mfs['Hash'] ?? '');
                break;
            default:
                throw new \RuntimeException('mode error');
        }
        $file = $this->filesStat($ipfsPath);
        $o = new Obj();
        $o->id = (string) ($file['Hash'] ?? '');
        if ($path === '/') {
            $o->name = Path::base($rawPath);
            if ($o->name === '') {
                $o->name = 'root';
            }
        } else {
            $o->name = Path::base($rawPath);
        }
        $o->size = (int) ($file['Size'] ?? 0);
        $o->isDir = (string) ($file['Type'] ?? '') === 'directory';
        $o->path = $path;
        $o->provider = 'IPFS API';
        return $o;
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id;
        if ($id === '') {
            $obj = $this->get($path);
            $id = $obj->id;
        }
        $gate = $this->gateway . '/ipfs/' . $id;
        $url = $gate . '?filename=' . rawurlencode($file->name);
        return ['kind' => 'redirect', 'url' => $url];
    }

    private function requireMfs(): void
    {
        if ($this->mode !== 'mfs') {
            throw new \RuntimeException('only write in mfs mode');
        }
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $this->requireMfs();
        $target = $this->mfsPath(Path::join($parentDir, $name));
        $this->rpc('files/mkdir', [['arg', $target], ['parents', 'true']]);
    }

    public function remove(string $path, bool $isDir): void
    {
        $this->requireMfs();
        $this->rpc('files/rm', [['arg', $this->mfsPath($path)], ['recursive', 'true']]);
    }

    public function rename(string $path, string $newName): void
    {
        $this->requireMfs();
        $src = $this->mfsPath($path);
        $dst = $this->mfsPath(Path::join(Path::dir($path), $newName));
        try {
            $this->rpc('files/rm', [['arg', $dst], ['recursive', 'true']]);
        } catch (\Throwable) {
        }
        $this->rpc('files/mv', [['arg', $src], ['arg', $dst]]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $this->requireMfs();
        $src = $this->mfsPath($srcPath);
        $dst = $this->mfsPath(Path::join($dstDir, $newName));
        try {
            $this->rpc('files/rm', [['arg', $dst], ['recursive', 'true']]);
        } catch (\Throwable) {
        }
        $this->rpc('files/mv', [['arg', $src], ['arg', $dst]]);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $this->requireMfs();
        $src = $this->mfsPath($srcPath);
        $stat = $this->filesStat($src);
        $hash = (string) ($stat['Hash'] ?? '');
        if ($hash === '') {
            throw new \RuntimeException('cannot resolve source hash');
        }
        $dst = $this->mfsPath(Path::join($dstDir, $newName));
        try {
            $this->rpc('files/rm', [['arg', $dst], ['recursive', 'true']]);
        } catch (\Throwable) {
        }
        $this->rpc('files/cp', [['arg', '/ipfs/' . $hash], ['arg', $dst], ['parents', 'true']]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $this->requireMfs();
        $added = $this->addFile($sourceFile);
        $hash = (string) ($added['Hash'] ?? '');
        $dst = $this->mfsPath(Path::join($dstDir, $name));
        try {
            $this->rpc('files/rm', [['arg', $dst], ['recursive', 'true']]);
        } catch (\Throwable) {
        }
        $this->rpc('files/cp', [['arg', '/ipfs/' . $hash], ['arg', $dst], ['parents', 'true']]);
    }
}
