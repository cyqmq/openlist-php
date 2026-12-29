<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Port of drivers/sftp using a pure-PHP SSH2/SFTP v3 client (SshClient + SftpClient).
 */
final class SftpDriver extends AbstractDriver
{
    private string $address = '';
    private string $username = '';
    private string $privateKey = '';
    private string $password = '';
    private string $passphrase = '';
    private string $rootFolder = '/';
    private bool $ignoreSymlinkError = false;
    private string $host = '';
    private int $port = 22;
    private ?SshClient $ssh = null;
    private ?SftpClient $sftp = null;

    public static function info(): array
    {
        return self::metaInfo('SFTP');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->address = trim($this->addStr('address'));
        if ($this->address === '') {
            throw new \RuntimeException('address is required');
        }
        [$this->host, $this->port] = SshClient::parseAddress($this->address);
        $this->username = $this->addStr('username');
        $this->privateKey = $this->addStr('private_key');
        $this->password = $this->addStr('password');
        $this->passphrase = $this->addStr('passphrase');
        $this->rootFolder = $this->rootPath();
        $this->ignoreSymlinkError = $this->addBool('ignore_symlink_error', false);
        $this->connect();
    }

    private function connect(): void
    {
        $this->disconnect();
        $ssh = new SshClient($this->host, $this->port, $this->username, $this->password, $this->privateKey, $this->passphrase);
        $ssh->connect();
        $sftp = new SftpClient($ssh);
        $sftp->init();
        $this->ssh = $ssh;
        $this->sftp = $sftp;
    }

    private function disconnect(): void
    {
        if ($this->ssh !== null) {
            try {
                $this->ssh->close();
            } catch (\Throwable) {
            }
        }
        $this->ssh = null;
        $this->sftp = null;
    }

    /**
     * @template T
     * @param callable(SftpClient):T $fn
     * @return T
     */
    private function run(callable $fn, bool $retry = true): mixed
    {
        if ($this->sftp === null) {
            $this->connect();
        }
        try {
            return $fn($this->sftp);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $isConn = str_contains($msg, 'connection closed') || str_contains($msg, 'channel closed')
                || str_contains($msg, 'channel EOF') || str_contains($msg, 'write failed')
                || str_contains($msg, 'read failed') || str_contains($msg, 'MAC verification')
                || str_contains($msg, 'CONNECTION_LOST') || str_contains($msg, 'ssh not connected');
            if ($retry && $isConn) {
                try {
                    $this->connect();
                    return $fn($this->sftp);
                } catch (\Throwable $e2) {
                    $this->disconnect();
                    throw $e2;
                }
            }
            if ($isConn) {
                $this->disconnect();
            }
            throw $e;
        }
    }

    private function remotePath(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($this->rootFolder === '/') {
            return $path;
        }
        return $path === '/' ? $this->rootFolder : Path::join($this->rootFolder, $path);
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $remote = $this->remotePath($dir);
        $entries = $this->run(fn (SftpClient $s): array => $s->readDir($remote));
        $out = [];
        foreach ($entries as $entry) {
            $name = $entry['name'];
            $attrs = $entry['attrs'];
            $perm = (int) ($attrs['permissions'] ?? 0);
            $ifmt = $perm & 0xF000;
            $isSymlink = $ifmt === 0xA000;
            $isDir = $ifmt === 0x4000;
            $size = (int) ($attrs['size'] ?? 0);
            $modified = (int) ($attrs['mtime'] ?? 0);
            $o = new Obj();
            $o->name = $name;
            $o->size = $isDir ? 0 : $size;
            $o->modified = $modified;
            $o->created = $modified;
            $o->isDir = $isDir;
            $o->path = Path::join($dir, $name);
            $o->provider = 'SFTP';
            if ($isSymlink) {
                $linkPath = Path::join($remote, $name);
                $target = $this->run(fn (SftpClient $s): string => $s->readlink($linkPath));
                if (!str_starts_with($target, '/')) {
                    $target = Path::join($remote, $target);
                } else {
                    $target = Path::fixAndClean($target);
                }
                try {
                    $tattrs = $this->run(fn (SftpClient $s): array => $s->stat($target));
                    $tperm = (int) ($tattrs['permissions'] ?? 0);
                    $o->isDir = ($tperm & 0xF000) === 0x4000;
                    $o->size = $o->isDir ? 0 : (int) ($tattrs['size'] ?? 0);
                    $o->modified = (int) ($tattrs['mtime'] ?? $modified);
                    $o->created = $o->modified;
                    $o->id = $target;
                } catch (\Throwable $e) {
                    if (!$this->ignoreSymlinkError) {
                        throw $e;
                    }
                }
            }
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
            $o->provider = 'SFTP';
            return $o;
        }
        $remote = $this->remotePath($path);
        try {
            $attrs = $this->run(fn (SftpClient $s): array => $s->stat($remote));
        } catch (\Throwable $e) {
            throw new \RuntimeException('object not found: ' . $e->getMessage());
        }
        $perm = (int) ($attrs['permissions'] ?? 0);
        $isDir = ($perm & 0xF000) === 0x4000;
        $o = new Obj();
        $o->name = Path::base($path);
        $o->isDir = $isDir;
        $o->size = $isDir ? 0 : (int) ($attrs['size'] ?? 0);
        $o->modified = (int) ($attrs['mtime'] ?? 0);
        $o->created = $o->modified;
        $o->path = $path;
        $o->provider = 'SFTP';
        return $o;
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        if ($file->isDir) {
            throw new \RuntimeException('not a file');
        }
        $remote = $file->id !== '' && str_starts_with($file->id, '/') ? $file->id : $this->remotePath($path);
        $size = $file->size;
        $host = $this->host;
        $port = $this->port;
        $username = $this->username;
        $password = $this->password;
        $privateKey = $this->privateKey;
        $passphrase = $this->passphrase;
        return [
            'kind' => 'stream',
            'size' => $size,
            'stream' => static function (int $start, int $length, callable $emit) use ($remote, $size, $host, $port, $username, $password, $privateKey, $passphrase): void {
                if ($length < 0 || $start + $length > $size) {
                    $length = $size - $start;
                }
                if ($length <= 0) {
                    return;
                }
                $ssh = new SshClient($host, $port, $username, $password, $privateKey, $passphrase);
                $ssh->connect();
                try {
                    $sftp = new SftpClient($ssh);
                    $sftp->init();
                    $handle = $sftp->open($remote, SftpClient::OPEN_READ);
                    try {
                        $offset = $start;
                        $remaining = $length;
                        while ($remaining > 0) {
                            $want = min(32768, $remaining);
                            $data = $sftp->read($handle, $offset, $want);
                            if ($data === '') {
                                break;
                            }
                            $emit($data);
                            $n = strlen($data);
                            $offset += $n;
                            $remaining -= $n;
                            if ($n < $want) {
                                break;
                            }
                        }
                    } finally {
                        try {
                            $sftp->close($handle);
                        } catch (\Throwable) {
                        }
                    }
                } finally {
                    $ssh->close();
                }
            },
        ];
    }

    private function mkdirAll(SftpClient $s, string $path): void
    {
        $path = Path::fixAndClean($path);
        if ($path === '/' || $path === '') {
            return;
        }
        if ($s->exists($path)) {
            $st = $s->stat($path, true);
            if (((int) ($st['permissions'] ?? 0) & 0xF000) === 0x4000) {
                return;
            }
            throw new \RuntimeException('sftp path exists and is not a directory: ' . $path);
        }
        $parent = Path::dir($path);
        if ($parent !== $path) {
            $this->mkdirAll($s, $parent);
        }
        try {
            $s->mkdir($path);
        } catch (\Throwable $e) {
            if ($s->exists($path)) {
                $st = $s->stat($path, true);
                if (((int) ($st['permissions'] ?? 0) & 0xF000) === 0x4000) {
                    return;
                }
            }
            throw $e;
        }
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $remote = $this->remotePath(Path::join($parentDir, $name));
        $this->run(function (SftpClient $s) use ($remote): void {
            $this->mkdirAll($s, $remote);
        });
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $name = $newName !== '' ? $newName : Path::base($srcPath);
        $src = $this->remotePath($srcPath);
        $dst = $this->remotePath(Path::join($dstDir, $name));
        $this->run(fn (SftpClient $s) => $s->rename($src, $dst));
    }

    public function rename(string $path, string $newName): void
    {
        $src = $this->remotePath($path);
        $dst = $this->remotePath(Path::join(Path::dir($path), $newName));
        $this->run(fn (SftpClient $s) => $s->rename($src, $dst));
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not support');
    }

    private function removeRecursive(SftpClient $s, string $remote): void
    {
        $entries = $s->readDir($remote);
        foreach ($entries as $e) {
            $child = Path::join($remote, $e['name']);
            $perm = (int) ($e['attrs']['permissions'] ?? 0);
            if (($perm & 0xF000) === 0x4000) {
                $this->removeRecursive($s, $child);
            } else {
                $s->remove($child);
            }
        }
        $s->rmdir($remote);
    }

    public function remove(string $path, bool $isDir): void
    {
        $remote = $this->remotePath($path);
        $this->run(function (SftpClient $s) use ($remote): void {
            try {
                $st = $s->stat($remote, true);
            } catch (\Throwable) {
                return;
            }
            if (((int) ($st['permissions'] ?? 0) & 0xF000) === 0x4000) {
                $this->removeRecursive($s, $remote);
            } else {
                $s->remove($remote);
            }
        });
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $remote = $this->remotePath(Path::join($dstDir, $name));
        $this->run(function (SftpClient $s) use ($remote, $sourceFile): void {
            $fh = @fopen($sourceFile, 'rb');
            if ($fh === false) {
                throw new \RuntimeException('failed to open upload file');
            }
            $handle = $s->open($remote, SftpClient::OPEN_WRITE | SftpClient::OPEN_CREAT | SftpClient::OPEN_TRUNC);
            try {
                $offset = 0;
                while (!feof($fh)) {
                    $chunk = fread($fh, 32768);
                    if ($chunk === false) {
                        break;
                    }
                    if ($chunk === '') {
                        continue;
                    }
                    $s->write($handle, $offset, $chunk);
                    $offset += strlen($chunk);
                }
            } finally {
                @fclose($fh);
                try {
                    $s->close($handle);
                } catch (\Throwable) {
                }
            }
        }, false);
    }

    public function details(): ?array
    {
        try {
            $vfs = $this->run(function (SftpClient $s): ?array {
                $root = $this->rootFolder === '' ? '/' : $this->rootFolder;
                return $s->statvfs($root);
            });
            if ($vfs === null) {
                return null;
            }
            $total = $vfs['blocks'] * $vfs['bsize'];
            $free = $vfs['bfree'] * $vfs['bsize'];
            return ['total_space' => $total, 'used_space' => $total - $free, 'free_space' => $free];
        } catch (\Throwable) {
            return null;
        }
    }

    public function __destruct()
    {
        $this->disconnect();
    }
}
