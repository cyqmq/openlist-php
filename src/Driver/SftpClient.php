<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * Minimal SFTP v3 client running over an SshClient channel.
 */
final class SftpClient
{
    public const OPEN_READ = 0x00000001;
    public const OPEN_WRITE = 0x00000002;
    public const OPEN_APPEND = 0x00000004;
    public const OPEN_CREAT = 0x00000008;
    public const OPEN_TRUNC = 0x00000010;
    public const OPEN_EXCL = 0x00000020;

    private SshClient $ssh;
    private string $readBuf = '';
    private int $reqId = 0;

    public function __construct(SshClient $ssh)
    {
        $this->ssh = $ssh;
    }

    private static function str(string $s): string
    {
        return pack('N', strlen($s)) . $s;
    }

    private static function readStr(string $data, int &$off): string
    {
        if ($off + 4 > strlen($data)) {
            throw new \RuntimeException('sftp truncated string');
        }
        $len = unpack('N', substr($data, $off, 4))[1];
        $off += 4;
        if ($off + $len > strlen($data)) {
            throw new \RuntimeException('sftp truncated string data');
        }
        $s = substr($data, $off, $len);
        $off += $len;
        return $s;
    }

    /** @return array{0:int,1:string} packet type and raw payload (excluding type/reqid) */
    private function readResponse(int $wantId): array
    {
        while (true) {
            while (strlen($this->readBuf) < 4) {
                $chunk = $this->ssh->channelRead();
                if ($chunk === '') {
                    continue;
                }
                $this->readBuf .= $chunk;
            }
            $len = unpack('N', substr($this->readBuf, 0, 4))[1];
            if ($len < 1 || $len > 16 * 1024 * 1024) {
                throw new \RuntimeException('sftp invalid packet length: ' . $len);
            }
            while (strlen($this->readBuf) < 4 + $len) {
                $chunk = $this->ssh->channelRead();
                if ($chunk === '') {
                    continue;
                }
                $this->readBuf .= $chunk;
            }
            $packet = substr($this->readBuf, 4, $len);
            $this->readBuf = substr($this->readBuf, 4 + $len);
            $type = ord($packet[0]);
            if (strlen($packet) < 5) {
                throw new \RuntimeException('sftp short packet');
            }
            $id = unpack('N', substr($packet, 1, 4))[1];
            if ($id !== $wantId) {
                continue;
            }
            return [$type, substr($packet, 5)];
        }
    }

    public function init(): void
    {
        $packet = chr(1) . pack('N', 3);
        $this->ssh->channelSend(pack('N', strlen($packet)) . $packet);
        while (true) {
            while (strlen($this->readBuf) < 4) {
                $this->readBuf .= $this->ssh->channelRead();
            }
            $len = unpack('N', substr($this->readBuf, 0, 4))[1];
            while (strlen($this->readBuf) < 4 + $len) {
                $this->readBuf .= $this->ssh->channelRead();
            }
            $packet = substr($this->readBuf, 4, $len);
            $this->readBuf = substr($this->readBuf, 4 + $len);
            if (ord($packet[0]) !== 2) {
                throw new \RuntimeException('sftp expected VERSION packet');
            }
            $version = strlen($packet) >= 5 ? unpack('N', substr($packet, 1, 4))[1] : 0;
            if ($version < 3) {
                throw new \RuntimeException('sftp unsupported server version: ' . $version);
            }
            return;
        }
    }

    /** @return array{0:int,1:string} type and data */
    private function request(int $type, string $data): array
    {
        $id = ++$this->reqId;
        $packet = chr($type) . pack('N', $id) . $data;
        $this->ssh->channelSend(pack('N', strlen($packet)) . $packet);
        return $this->readResponse($id);
    }

    private static function statusError(string $payload): \RuntimeException
    {
        $off = 0;
        $code = strlen($payload) >= 4 ? unpack('N', substr($payload, 0, 4))[1] : 0;
        $off = 4;
        $msg = '';
        if ($off < strlen($payload)) {
            try {
                $msg = self::readStr($payload, $off);
            } catch (\Throwable) {
            }
        }
        $names = [
            0 => 'OK', 1 => 'EOF', 2 => 'NO_SUCH_FILE', 3 => 'PERMISSION_DENIED', 4 => 'FAILURE',
            5 => 'BAD_MESSAGE', 6 => 'NO_CONNECTION', 7 => 'CONNECTION_LOST', 8 => 'OP_UNSUPPORTED',
        ];
        $name = $names[$code] ?? ('STATUS_' . $code);
        return new \RuntimeException('sftp error: ' . $name . ($msg !== '' ? ' (' . $msg . ')' : ''));
    }

    private static function expectStatus(array $resp, string $what): void
    {
        if ($resp[0] === 101) { // STATUS
            $code = strlen($resp[1]) >= 4 ? unpack('N', substr($resp[1], 0, 4))[1] : 0;
            if ($code !== 0) {
                throw self::statusError($resp[1]);
            }
            return;
        }
        throw new \RuntimeException('sftp unexpected response for ' . $what . ': ' . $resp[0]);
    }

    /** @return array<string,mixed> */
    private static function parseAttrs(string $data, int &$off): array
    {
        $attrs = ['flags' => 0, 'size' => 0, 'uid' => 0, 'gid' => 0, 'permissions' => 0, 'atime' => 0, 'mtime' => 0];
        if ($off + 4 > strlen($data)) {
            return $attrs;
        }
        $flags = unpack('N', substr($data, $off, 4))[1];
        $off += 4;
        $attrs['flags'] = $flags;
        if ($flags & 0x1) {
            $attrs['size'] = unpack('P', substr($data, $off, 8))[1] ?? 0;
            $off += 8;
        }
        if ($flags & 0x2) {
            $attrs['uid'] = unpack('N', substr($data, $off, 4))[1] ?? 0;
            $attrs['gid'] = unpack('N', substr($data, $off + 4, 4))[1] ?? 0;
            $off += 8;
        }
        if ($flags & 0x4) {
            $attrs['permissions'] = unpack('N', substr($data, $off, 4))[1] ?? 0;
            $off += 4;
        }
        if ($flags & 0x8) {
            $attrs['atime'] = unpack('N', substr($data, $off, 4))[1] ?? 0;
            $attrs['mtime'] = unpack('N', substr($data, $off + 4, 4))[1] ?? 0;
            $off += 8;
        }
        if (($flags & 0x80000000) !== 0) {
            $count = unpack('N', substr($data, $off, 4))[1] ?? 0;
            $off += 4;
            for ($i = 0; $i < $count; $i++) {
                self::readStr($data, $off);
                self::readStr($data, $off);
            }
        }
        return $attrs;
    }

    /** @return array{0:string,1:string,2:array<string,mixed>}|null single entry or null for EOF */
    private function parseNameSingle(string $payload): ?array
    {
        $count = strlen($payload) >= 4 ? unpack('N', substr($payload, 0, 4))[1] : 0;
        if ($count < 1) {
            return null;
        }
        $off = 4;
        $name = self::readStr($payload, $off);
        $long = self::readStr($payload, $off);
        $attrs = self::parseAttrs($payload, $off);
        return [$name, $long, $attrs];
    }

    /** @return array<string,mixed> attributes */
    public function stat(string $path, bool $lstat = false): array
    {
        $resp = $this->request($lstat ? 7 : 17, self::str($path));
        if ($resp[0] === 105) { // ATTRS
            $off = 0;
            return self::parseAttrs($resp[1], $off);
        }
        throw $resp[0] === 101 ? self::statusError($resp[1]) : new \RuntimeException('sftp unexpected stat response');
    }

    public function exists(string $path): bool
    {
        try {
            $this->stat($path, true);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<int,array{name:string,longname:string,attrs:array<string,mixed>}> */
    public function readDir(string $path): array
    {
        $resp = $this->request(11, self::str($path));
        if ($resp[0] !== 102) {
            throw $resp[0] === 101 ? self::statusError($resp[1]) : new \RuntimeException('sftp opendir failed');
        }
        $off = 0;
        $handle = self::readStr($resp[1], $off);
        $out = [];
        try {
            for ($guard = 0; $guard < 100000; $guard++) {
                $r = $this->request(12, self::str($handle));
                if ($r[0] === 101) {
                    $code = strlen($r[1]) >= 4 ? unpack('N', substr($r[1], 0, 4))[1] : 0;
                    if ($code === 1) { // EOF
                        break;
                    }
                    throw self::statusError($r[1]);
                }
                if ($r[0] !== 104) { // NAME
                    throw new \RuntimeException('sftp unexpected readdir response');
                }
                $p = $r[1];
                $count = strlen($p) >= 4 ? unpack('N', substr($p, 0, 4))[1] : 0;
                $poff = 4;
                for ($i = 0; $i < $count; $i++) {
                    $name = self::readStr($p, $poff);
                    $long = self::readStr($p, $poff);
                    $attrs = self::parseAttrs($p, $poff);
                    if ($name !== '.' && $name !== '..') {
                        $out[] = ['name' => $name, 'longname' => $long, 'attrs' => $attrs];
                    }
                }
            }
        } finally {
            try {
                $this->close($handle);
            } catch (\Throwable) {
            }
        }
        return $out;
    }

    public function open(string $path, int $pflags): string
    {
        $resp = $this->request(3, self::str($path) . pack('V', $pflags) . pack('V', 0));
        if ($resp[0] === 102) {
            $off = 0;
            return self::readStr($resp[1], $off);
        }
        throw $resp[0] === 101 ? self::statusError($resp[1]) : new \RuntimeException('sftp open failed');
    }

    public function close(string $handle): void
    {
        $resp = $this->request(4, self::str($handle));
        self::expectStatus($resp, 'close');
    }

    public function read(string $handle, int $offset, int $len): string
    {
        $resp = $this->request(5, self::str($handle) . pack('P', $offset) . pack('V', $len));
        if ($resp[0] === 103) { // DATA
            $off = 0;
            return self::readStr($resp[1], $off);
        }
        if ($resp[0] === 101) {
            $code = strlen($resp[1]) >= 4 ? unpack('N', substr($resp[1], 0, 4))[1] : 0;
            if ($code === 1) {
                return '';
            }
            throw self::statusError($resp[1]);
        }
        throw new \RuntimeException('sftp unexpected read response');
    }

    public function write(string $handle, int $offset, string $data): void
    {
        $resp = $this->request(6, self::str($handle) . pack('P', $offset) . self::str($data));
        self::expectStatus($resp, 'write');
    }

    public function mkdir(string $path): void
    {
        $resp = $this->request(14, self::str($path) . pack('V', 0));
        self::expectStatus($resp, 'mkdir');
    }

    public function rmdir(string $path): void
    {
        $resp = $this->request(15, self::str($path));
        self::expectStatus($resp, 'rmdir');
    }

    public function remove(string $path): void
    {
        $resp = $this->request(13, self::str($path));
        self::expectStatus($resp, 'remove');
    }

    public function rename(string $old, string $new): void
    {
        $resp = $this->request(18, self::str($old) . self::str($new));
        self::expectStatus($resp, 'rename');
    }

    public function readlink(string $path): string
    {
        $resp = $this->request(19, self::str($path));
        if ($resp[0] !== 104) {
            throw $resp[0] === 101 ? self::statusError($resp[1]) : new \RuntimeException('sftp readlink failed');
        }
        $entry = $this->parseNameSingle($resp[1]);
        if ($entry === null) {
            throw new \RuntimeException('sftp readlink returned no name');
        }
        return $entry[0];
    }

    public function realpath(string $path): string
    {
        $resp = $this->request(16, self::str($path));
        if ($resp[0] !== 104) {
            throw $resp[0] === 101 ? self::statusError($resp[1]) : new \RuntimeException('sftp realpath failed');
        }
        $entry = $this->parseNameSingle($resp[1]);
        if ($entry === null) {
            throw new \RuntimeException('sftp realpath returned no name');
        }
        return $entry[0];
    }

    /** @return array{bsize:int,frsize:int,blocks:int,bfree:int,bavail:int}|null */
    public function statvfs(string $path): ?array
    {
        try {
            $resp = $this->request(200, self::str('statvfs@openssh.com') . self::str($path));
        } catch (\Throwable) {
            return null;
        }
        if ($resp[0] === 101) {
            return null;
        }
        if ($resp[0] !== 201 || strlen($resp[1]) < 40) {
            return null;
        }
        $p = $resp[1];
        $u = static fn (int $off): int => unpack('P', substr($p, $off, 8))[1] ?? 0;
        return [
            'bsize' => $u(0),
            'frsize' => $u(8),
            'blocks' => $u(16),
            'bfree' => $u(24),
            'bavail' => $u(32),
        ];
    }
}
