<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Port of drivers/ftp implemented with a raw socket FTP client (no ext-ftp).
 */
final class FtpDriver extends AbstractDriver
{
    private string $address = '';
    private string $encoding = '';
    private string $username = '';
    private string $password = '';
    private bool $cwdList = false;
    private string $rootFolder = '/';
    private string $host = '';
    private int $port = 21;

    public static function info(): array
    {
        return self::metaInfo('FTP');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->address = $this->addStr('address');
        if ($this->address === '') {
            throw new \RuntimeException('address is required');
        }
        [$this->host, $this->port] = FtpRawClient::parseAddress($this->address);
        $this->encoding = trim($this->addStr('encoding'));
        $this->username = $this->addStr('username');
        $this->password = $this->addStr('password');
        $this->cwdList = $this->addBool('cwd_list', false);
        $this->rootFolder = $this->rootPath();
        $this->withClient(function (FtpRawClient $c): void {
            $c->noop();
        });
    }

    private function remotePath(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($this->rootFolder === '/') {
            return $path;
        }
        return $path === '/' ? $this->rootFolder : Path::join($this->rootFolder, $path);
    }

    /**
     * @template T
     * @param callable(FtpRawClient):T $fn
     * @return T
     */
    private function withClient(callable $fn): mixed
    {
        $client = new FtpRawClient($this->host, $this->port, $this->encoding);
        $client->connect();
        try {
            $client->login($this->username, $this->password);
            return $fn($client);
        } finally {
            $client->close();
        }
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $remote = $this->remotePath($dir);
        return $this->withClient(function (FtpRawClient $c) use ($remote, $dir): array {
            if ($this->cwdList) {
                $orig = $c->currentDir();
                $c->changeDir($remote);
                $entries = $c->list('');
                $c->changeDir($orig);
            } else {
                $entries = $c->list($remote);
            }
            $out = [];
            foreach ($entries as $e) {
                $o = new Obj();
                $o->name = $e['name'];
                $o->isDir = $e['dir'];
                $o->size = $e['size'];
                $o->modified = $e['modified'];
                $o->created = $e['modified'];
                $o->path = Path::join($dir, $e['name']);
                $o->provider = 'FTP';
                $out[] = $o;
            }
            return $out;
        });
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->path = '/';
            $o->provider = 'FTP';
            return $o;
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        foreach ($this->list($parent) as $o) {
            if ($o->name === $name) {
                return $o;
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        if ($file->isDir) {
            throw new \RuntimeException('not a file');
        }
        $remote = $this->remotePath($path);
        $size = $file->size;
        $host = $this->host;
        $port = $this->port;
        $encoding = $this->encoding;
        $username = $this->username;
        $password = $this->password;
        return [
            'kind' => 'stream',
            'size' => $size,
            'stream' => static function (int $start, int $length, callable $emit) use ($remote, $size, $host, $port, $encoding, $username, $password): void {
                if ($length < 0 || $start + $length > $size) {
                    $length = $size - $start;
                }
                if ($length <= 0) {
                    return;
                }
                $client = new FtpRawClient($host, $port, $encoding);
                $client->connect();
                try {
                    $client->login($username, $password);
                    $client->retrieveRange($remote, $start, $length, $emit);
                } finally {
                    $client->close();
                }
            },
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $remote = $this->remotePath(Path::join($parentDir, $name));
        $this->withClient(function (FtpRawClient $c) use ($remote): void {
            $c->makeDir($remote);
        });
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $src = $this->remotePath($srcPath);
        $name = $newName !== '' ? $newName : Path::base($srcPath);
        $dst = $this->remotePath(Path::join($dstDir, $name));
        $this->withClient(function (FtpRawClient $c) use ($src, $dst): void {
            $c->rename($src, $dst);
        });
    }

    public function rename(string $path, string $newName): void
    {
        $src = $this->remotePath($path);
        $dst = $this->remotePath(Path::join(Path::dir($path), $newName));
        $this->withClient(function (FtpRawClient $c) use ($src, $dst): void {
            $c->rename($src, $dst);
        });
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not support');
    }

    public function remove(string $path, bool $isDir): void
    {
        $remote = $this->remotePath($path);
        $this->withClient(function (FtpRawClient $c) use ($remote, $isDir): void {
            if ($isDir) {
                $c->removeDirRecursive($remote);
            } else {
                $c->delete($remote);
            }
        });
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $remote = $this->remotePath(Path::join($dstDir, $name));
        $this->withClient(function (FtpRawClient $c) use ($remote, $sourceFile): void {
            $c->storFile($remote, $sourceFile);
        });
    }
}
