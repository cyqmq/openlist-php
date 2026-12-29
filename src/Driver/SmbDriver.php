<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Port of drivers/smb using a pure-PHP SMB2/2.1 client (SmbClient).
 * Supports list/get/link(stream)/mkdir/move/rename/copy/remove/put/details.
 */
final class SmbDriver extends AbstractDriver
{
    private string $address = '';
    private string $username = '';
    private string $password = '';
    private string $shareName = '';
    private string $rootFolder = '/';
    private string $host = '';
    private int $port = 445;
    private ?SmbClient $client = null;
    private int $lastConnTime = 0;

    public static function info(): array
    {
        return self::metaInfo('SMB');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $address = trim($this->addStr('address'));
        if ($address === '') {
            throw new \RuntimeException('address is required');
        }
        $this->address = $address;
        [$this->host, $this->port] = SmbClient::parseAddress($address);
        $this->username = $this->addStr('username');
        $this->password = $this->addStr('password');
        $this->shareName = $this->addStr('share_name');
        if ($this->shareName === '') {
            throw new \RuntimeException('share_name is required');
        }
        $this->rootFolder = $this->rootPath();
        $this->connect();
    }

    private function connect(): void
    {
        if ($this->client !== null) {
            try {
                $this->client->close();
            } catch (\Throwable) {
            }
            $this->client = null;
        }
        $c = new SmbClient($this->host, $this->port, $this->username, $this->password, $this->shareName);
        $c->connect();
        $this->client = $c;
        $this->lastConnTime = time();
    }

    private function ensureConn(): SmbClient
    {
        if ($this->client !== null && time() - $this->lastConnTime < 300) {
            return $this->client;
        }
        $this->connect();
        return $this->client;
    }

    private function failConn(\Throwable $e): void
    {
        $this->lastConnTime = 0;
        if ($this->client !== null) {
            try {
                $this->client->close();
            } catch (\Throwable) {
            }
            $this->client = null;
        }
    }

    private function smbPath(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($this->rootFolder !== '/') {
            $path = $path === '/' ? $this->rootFolder : Path::join($this->rootFolder, $path);
        }
        return trim(str_replace('/', '\\', $path), '\\');
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $client = $this->ensureConn();
        try {
            $entries = $client->listDir($this->smbPath($dir));
        } catch (\Throwable $e) {
            $this->failConn($e);
            throw $e;
        }
        $this->lastConnTime = time();
        $out = [];
        foreach ($entries as $e) {
            $o = new Obj();
            $o->name = $e['name'];
            $o->size = $e['size'];
            $o->isDir = $e['isDir'];
            $o->modified = $e['modified'];
            $o->created = $e['created'];
            $o->path = Path::join($dir, $e['name']);
            $o->provider = 'SMB';
            $out[] = $o;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->path = '/';
            $o->provider = 'SMB';
            return $o;
        }
        $client = $this->ensureConn();
        try {
            $st = $client->stat($this->smbPath($path));
        } catch (\Throwable $e) {
            $this->failConn($e);
            throw $e;
        }
        if ($st === null) {
            throw new \RuntimeException('object not found');
        }
        $this->lastConnTime = time();
        $o = new Obj();
        $o->name = Path::base($path);
        $o->isDir = $st['isDir'];
        $o->size = $st['size'];
        $o->modified = $st['modified'];
        $o->created = $st['created'];
        $o->path = $path;
        $o->provider = 'SMB';
        return $o;
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        if ($file->isDir) {
            throw new \RuntimeException('not a file');
        }
        $remote = $this->smbPath($path);
        $size = $file->size;
        $host = $this->host;
        $port = $this->port;
        $username = $this->username;
        $password = $this->password;
        $share = $this->shareName;
        return [
            'kind' => 'stream',
            'size' => $size,
            'stream' => static function (int $start, int $length, callable $emit) use ($remote, $size, $host, $port, $username, $password, $share): void {
                if ($length < 0 || $start + $length > $size) {
                    $length = $size - $start;
                }
                if ($length <= 0) {
                    return;
                }
                $c = new SmbClient($host, $port, $username, $password, $share);
                $c->connect();
                try {
                    $c->readRange($remote, $start, $length, $emit);
                } finally {
                    $c->close();
                }
            },
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $client = $this->ensureConn();
        try {
            $client->mkdirAll($this->smbPath(Path::join($parentDir, $name)));
        } catch (\Throwable $e) {
            $this->failConn($e);
            throw $e;
        }
        $this->lastConnTime = time();
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $name = $newName !== '' ? $newName : Path::base($srcPath);
        $client = $this->ensureConn();
        try {
            $client->rename($this->smbPath($srcPath), $this->smbPath(Path::join($dstDir, $name)));
        } catch (\Throwable $e) {
            $this->failConn($e);
            throw $e;
        }
        $this->lastConnTime = time();
    }

    public function rename(string $path, string $newName): void
    {
        $client = $this->ensureConn();
        try {
            $client->rename($this->smbPath($path), $this->smbPath(Path::join(Path::dir($path), $newName)));
        } catch (\Throwable $e) {
            $this->failConn($e);
            throw $e;
        }
        $this->lastConnTime = time();
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $name = $newName !== '' ? $newName : Path::base($srcPath);
        $client = $this->ensureConn();
        try {
            $src = $this->smbPath($srcPath);
            $dst = $this->smbPath(Path::join($dstDir, $name));
            $st = $client->stat($src);
            if ($st === null) {
                throw new \RuntimeException('object not found');
            }
            if ($st['isDir']) {
                $client->copyDir($src, $dst);
            } else {
                $client->copyFile($src, $dst);
            }
        } catch (\Throwable $e) {
            $this->failConn($e);
            throw $e;
        }
        $this->lastConnTime = time();
    }

    public function remove(string $path, bool $isDir): void
    {
        $client = $this->ensureConn();
        try {
            if ($isDir) {
                $client->removeAll($this->smbPath($path));
            } else {
                $client->delete($this->smbPath($path), false);
            }
        } catch (\Throwable $e) {
            $this->failConn($e);
            throw $e;
        }
        $this->lastConnTime = time();
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $client = $this->ensureConn();
        $remote = $this->smbPath(Path::join($dstDir, $name));
        try {
            $client->writeAll($remote, $sourceFile);
            if ($mtime > 0) {
                $client->setMtime($remote, $mtime);
            }
        } catch (\Throwable $e) {
            $this->failConn($e);
            throw $e;
        }
        $this->lastConnTime = time();
    }

    public function details(): ?array
    {
        try {
            $client = $this->ensureConn();
            $res = $client->statfs();
            $this->lastConnTime = time();
            return $res;
        } catch (\Throwable $e) {
            $this->failConn($e);
            return null;
        }
    }

    public function __destruct()
    {
        if ($this->client !== null) {
            try {
                $this->client->close();
            } catch (\Throwable) {
            }
        }
    }
}
