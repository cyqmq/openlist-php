<?php

declare(strict_types=1);

namespace OpenList\Protocol;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Driver\LocalDriver;
use OpenList\Fs\Fs;
use OpenList\Fs\MediaExtraService;
use OpenList\Fs\Obj;
use OpenList\Fs\Policy;
use OpenList\Support\Path;

/**
 * Standalone SFTP v3 subsystem handler (pure PHP) on top of SshServerTransport.
 *
 * Paths seen by clients are virtual paths rooted at the logged in user's
 * base_path. Read access requires FTP/SFTP permission bit 10 (checked at login)
 * and write/manage operations require bit 11, mirroring OpenList's FTP/SFTP
 * permission semantics.
 */
final class SftpServer
{
    private const SFTP_OK = 0;
    private const SFTP_EOF = 1;
    private const SFTP_NO_SUCH_FILE = 2;
    private const SFTP_PERMISSION_DENIED = 3;
    private const SFTP_FAILURE = 4;
    private const SFTP_BAD_MESSAGE = 5;
    private const SFTP_OP_UNSUPPORTED = 8;

    private const FXF_READ = 0x00000001;
    private const FXF_WRITE = 0x00000002;
    private const FXF_APPEND = 0x00000004;
    private const FXF_CREAT = 0x00000008;
    private const FXF_TRUNC = 0x00000010;
    private const FXF_EXCL = 0x00000020;

    private const ATTR_SIZE = 0x00000001;
    private const ATTR_UIDGID = 0x00000002;
    private const ATTR_PERMISSIONS = 0x00000004;
    private const ATTR_ACMODTIME = 0x00000008;

    private App $app;
    /** @var array<string,mixed>|null */
    private ?array $user = null;
    /** @var array<string,array<string,mixed>> */
    private array $handles = [];
    private int $nextHandle = 1;
    private string $sftpBuf = '';
    private bool $initialized = false;
    /**
     * OpenList\Driver\SftpClient encodes SFTP uint64 values and open pflags in
     * little-endian byte order (instead of the RFC network byte order). When
     * that client identifies itself over SSH we transparently use its layout;
     * standard SFTP clients keep big-endian encoding.
     */
    private bool $le64 = false;
    /** @var array<string,int> permission mode overrides set via SETSTAT */
    private array $permOverrides = [];

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    /** Run one SFTP connection on an accepted socket. */
    public function serve($sock, string $hostKeyPem): void
    {
        $transport = new SshServerTransport(
            $sock,
            $hostKeyPem,
            fn (string $method, string $username, array $args): ?array => $this->handleAuth($method, $username, $args),
            fn (string $data): string => $this->feed($data)
        );
        try {
            $transport->run();
        } finally {
            $this->cleanup();
            $this->user = null;
            $this->nextHandle = 1;
            $this->sftpBuf = '';
            $this->initialized = false;
            $this->permOverrides = [];
        }
    }

    private function cleanup(): void
    {
        foreach ($this->handles as $h) {
            $this->closeHandleResources($h, false);
        }
        $this->handles = [];
    }

    /** @param array<string,mixed> $h */
    private function closeHandleResources(array $h, bool $commit): void
    {
        $type = (string) ($h['type'] ?? '');
        if ($type === 'dir') {
            return;
        }
        if (isset($h['fh']) && is_resource($h['fh'])) {
            @fclose($h['fh']);
        }
        if ($type === 'read') {
            if (!empty($h['temp'])) {
                @unlink((string) $h['temp']);
            }
            return;
        }
        if ($type === 'write') {
            if ($commit) {
                return; // caller commits before calling closeHandleResources
            }
            if (!empty($h['tmp'])) {
                @unlink((string) $h['tmp']);
            }
        }
    }

    // ------------------------------------------------------------------
    // Authentication
    // ------------------------------------------------------------------

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>|null authenticated user row, or null on failure
     */
    private function handleAuth(string $method, string $username, array $args): ?array
    {
        $this->le64 = str_contains((string) ($args['client_version'] ?? ''), 'OpenList_PHP');
        if ($method === 'none') {
            if ($username !== 'guest' && $username !== '') {
                return null;
            }
            $user = $this->app->store->userByRole(Users::ROLE_GUEST);
            if ($user === null || !empty($user['disabled']) || !Users::can($user, 10)) {
                return null;
            }
            $this->user = $user;
            return $user;
        }

        if ($method === 'password') {
            $user = $this->app->store->userByName($username);
            if ($user === null) {
                return null;
            }
            if (!Users::validateRawPassword($user, (string) ($args['password'] ?? ''))) {
                return null;
            }
            if (!empty($user['disabled']) || !Users::can($user, 10)) {
                return null;
            }
            $this->user = $user;
            return $user;
        }

        if ($method === 'publickey' || $method === 'publickey-probe') {
            $user = $this->app->store->userByName($username);
            if ($user === null || !empty($user['disabled']) || !Users::can($user, 10)) {
                return null;
            }
            $pubBlob = (string) ($args['pub_blob'] ?? '');
            $matched = $this->matchStoredKey((int) $user['id'], $pubBlob);
            if ($matched === null) {
                return null;
            }
            if ($method === 'publickey-probe') {
                return $user; // transport answers PK_OK, user is not marked authenticated
            }
            $ok = self::verifyPublicKeySignature(
                $pubBlob,
                (string) ($args['algo'] ?? ''),
                (string) ($args['sig_blob'] ?? ''),
                (string) ($args['signed_data'] ?? '')
            );
            if (!$ok) {
                return null;
            }
            if (!empty($matched['id'])) {
                try {
                    $p = $this->app->store->prefix();
                    $st = $this->app->store->pdo()->prepare('UPDATE "' . $p . 'ssh_keys" SET "last_used_time" = ? WHERE "id" = ?');
                    $st->execute([time(), (int) $matched['id']]);
                } catch (\Throwable) {
                }
            }
            $this->user = $user;
            return $user;
        }

        return null;
    }

    /** @return array{id:int}|null */
    private function matchStoredKey(int $userId, string $pubBlob): ?array
    {
        $p = $this->app->store->prefix();
        $pdo = $this->app->store->pdo();
        // Ensure the ssh_keys table exists via the shared service.
        $listed = [];
        try {
            $extra = new MediaExtraService($this->app);
            $listed = $extra->sshKeys($userId, 1, -1)['content'] ?? [];
        } catch (\Throwable) {
        }
        $rows = [];
        try {
            $st = $pdo->prepare('SELECT "id","key_str" FROM "' . $p . 'ssh_keys" WHERE "user_id" = ? ORDER BY "id" ASC');
            $st->execute([$userId]);
            $rows = $st->fetchAll();
        } catch (\Throwable) {
            $rows = [];
        }
        if ($rows === [] && $listed !== []) {
            foreach ($listed as $item) {
                if (is_array($item) && isset($item['key_str'])) {
                    $rows[] = ['id' => (int) ($item['id'] ?? 0), 'key_str' => (string) $item['key_str']];
                }
            }
        }
        foreach ($rows as $row) {
            $blob = self::authorizedKeyToBlob((string) ($row['key_str'] ?? ''));
            if ($blob !== null && hash_equals($blob, $pubBlob)) {
                return ['id' => (int) ($row['id'] ?? 0)];
            }
        }
        return null;
    }

    private static function authorizedKeyToBlob(string $keyStr): ?string
    {
        $keyStr = trim($keyStr);
        if ($keyStr === '') {
            return null;
        }
        foreach (preg_split('/\r?\n/', $keyStr) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $parts = preg_split('/\s+/', $line) ?: [];
            if (count($parts) < 2) {
                continue;
            }
            $blob = base64_decode($parts[1], true);
            if ($blob !== false && $blob !== '') {
                return $blob;
            }
        }
        return null;
    }

    private static function verifyPublicKeySignature(string $pubBlob, string $algo, string $sigBlob, string $signedData): bool
    {
        try {
            $off = 0;
            $sigAlgo = self::readString($sigBlob, $off);
            $sigRaw = self::readString($sigBlob, $off);

            $off = 0;
            $keyType = self::readString($pubBlob, $off);
            if ($keyType !== 'ssh-rsa') {
                return false;
            }
            $e = self::readString($pubBlob, $off);
            $n = self::readString($pubBlob, $off);

            $effective = $sigAlgo !== '' ? $sigAlgo : $algo;
            $hashAlgo = match ($effective) {
                'ssh-rsa' => 'sha1',
                'rsa-sha2-256' => 'sha256',
                'rsa-sha2-512' => 'sha512',
                default => null,
            };
            if ($hashAlgo === null) {
                return false;
            }
            $opensslAlgo = match ($hashAlgo) {
                'sha1' => OPENSSL_ALGO_SHA1,
                'sha256' => OPENSSL_ALGO_SHA256,
                default => OPENSSL_ALGO_SHA512,
            };
            $der = self::derSeq(self::derInt($n) . self::derInt($e));
            $pem = "-----BEGIN RSA PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END RSA PUBLIC KEY-----\n";
            $key = @openssl_pkey_get_public($pem);
            if ($key === false) {
                return false;
            }
            return openssl_verify($signedData, $sigRaw, $key, $opensslAlgo) === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function derSeq(string $content): string
    {
        return "\x30" . self::derLen(strlen($content)) . $content;
    }

    private static function derInt(string $raw): string
    {
        $raw = ltrim($raw, "\0");
        if ($raw === '') {
            $raw = "\0";
        } elseif ((ord($raw[0]) & 0x80) !== 0) {
            $raw = "\0" . $raw;
        }
        return "\x02" . self::derLen(strlen($raw)) . $raw;
    }

    private static function derLen(int $len): string
    {
        if ($len < 0x80) {
            return chr($len);
        }
        $b = ltrim(pack('N', $len), "\0");
        return chr(0x80 | strlen($b)) . $b;
    }

    // ------------------------------------------------------------------
    // SFTP framing
    // ------------------------------------------------------------------

    public function feed(string $data): string
    {
        $this->sftpBuf .= $data;
        $out = '';
        while (true) {
            if (strlen($this->sftpBuf) < 4) {
                break;
            }
            $len = unpack('N', substr($this->sftpBuf, 0, 4))[1];
            if ($len < 1 || $len > 16 * 1024 * 1024) {
                throw new \RuntimeException('sftp invalid packet length: ' . $len);
            }
            if (strlen($this->sftpBuf) < 4 + $len) {
                break;
            }
            $packet = substr($this->sftpBuf, 4, $len);
            $this->sftpBuf = substr($this->sftpBuf, 4 + $len);
            $response = $this->handlePacket($packet);
            $out .= pack('N', strlen($response)) . $response;
        }
        return $out;
    }

    private function handlePacket(string $packet): string
    {
        $type = ord($packet[0]);
        if ($type === 1) { // INIT
            return $this->handleInit($packet);
        }
        if (strlen($packet) < 5) {
            return self::status(0, self::SFTP_BAD_MESSAGE, 'bad message');
        }
        $id = unpack('N', substr($packet, 1, 4))[1];
        $data = substr($packet, 5);
        $off = 0;
        try {
            switch ($type) {
                case 16: // REALPATH
                {
                    $path = self::readString($data, $off);
                    $clean = Path::fixAndClean($path);
                    return self::nameReply($id, [[
                        'name' => $clean,
                        'longname' => $clean,
                        'attrs' => pack('N', 0),
                    ]]);
                }
                case 17: // STAT
                {
                    $path = self::readString($data, $off);
                    return $this->statPath($id, $path, false);
                }
                case 7:  // LSTAT
                {
                    $path = self::readString($data, $off);
                    return $this->statPath($id, $path, true);
                }
                case 8: // FSTAT
                {
                    $handle = self::readString($data, $off);
                    return self::attrsReply($id, $this->attrsForHandle($handle));
                }
                case 11: // OPENDIR
                {
                    $path = self::readString($data, $off);
                    return $this->opendir($id, $path);
                }
                case 12: // READDIR
                {
                    $handle = self::readString($data, $off);
                    return $this->readdir($id, $handle);
                }
                case 3: // OPEN
                {
                    $path = self::readString($data, $off);
                    if ($off + 4 > strlen($data)) {
                        throw new \RuntimeException('bad message');
                    }
                    $pflags = unpack($this->le64 ? 'V' : 'N', substr($data, $off, 4))[1];
                    return $this->open($id, $path, $pflags);
                }
                case 4: // CLOSE
                {
                    $handle = self::readString($data, $off);
                    return $this->closeHandle($id, $handle);
                }
                case 5: // READ
                {
                    $handle = self::readString($data, $off);
                    if ($off + 12 > strlen($data)) {
                        throw new \RuntimeException('bad message');
                    }
                    $offset = $this->readU64($data, $off);
                    $length = unpack($this->le64 ? 'V' : 'N', substr($data, $off, 4))[1];
                    return $this->readHandle($id, $handle, $offset, (int) $length);
                }
                case 6: // WRITE
                {
                    $handle = self::readString($data, $off);
                    if ($off + 8 > strlen($data)) {
                        throw new \RuntimeException('bad message');
                    }
                    $offset = $this->readU64($data, $off);
                    $payload = self::readString($data, $off);
                    return $this->writeHandle($id, $handle, $offset, $payload);
                }
                case 13: // REMOVE
                {
                    $path = self::readString($data, $off);
                    return $this->remove($id, $path);
                }
                case 14: // MKDIR
                {
                    $path = self::readString($data, $off);
                    return $this->mkdir($id, $path);
                }
                case 15: // RMDIR
                {
                    $path = self::readString($data, $off);
                    return $this->rmdir($id, $path);
                }
                case 18: // RENAME
                {
                    $old = self::readString($data, $off);
                    $new = self::readString($data, $off);
                    return $this->rename($id, $old, $new);
                }
                case 19: // READLINK
                {
                    $path = self::readString($data, $off);
                    return $this->readlink($id, $path);
                }
                case 20: // SYMLINK
                {
                    $target = self::readString($data, $off);
                    $linkPath = self::readString($data, $off);
                    return $this->symlink($id, $target, $linkPath);
                }
                case 9:  // SETSTAT
                {
                    return $this->setstat($id, $data, $off, false);
                }
                case 10: // FSETSTAT
                {
                    return $this->setstat($id, $data, $off, true);
                }
                case 200: // EXTENDED
                {
                    return $this->extended($id, $data, $off);
                }
                default:
                    return self::status($id, self::SFTP_OP_UNSUPPORTED, 'operation unsupported');
            }
        } catch (\Throwable $e) {
            [$code, $msg] = self::mapError($e);
            return self::status($id, $code, $msg);
        }
    }

    private function handleInit(string $packet): string
    {
        $this->initialized = true;
        $ext = self::str('posix-rename@openssh.com') . self::str('1')
            . self::str('statvfs@openssh.com') . self::str('2')
            . self::str('fsync@openssh.com') . self::str('1');
        return chr(2) . pack('N', 3) . $ext;
    }

    // ------------------------------------------------------------------
    // Paths + permissions
    // ------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function user(): array
    {
        if ($this->user === null) {
            throw new \RuntimeException('permission denied');
        }
        return $this->user;
    }

    private function fullPath(string $path): string
    {
        $user = $this->user();
        $base = (string) ($user['base_path'] ?? '/');
        return Path::joinBasePath($base, $path);
    }

    private function requireRead(string $full): void
    {
        $user = $this->user();
        $meta = $this->app->fs->nearestMeta($full);
        if (!Policy::canAccess($user, $meta, $full, '')) {
            throw new \RuntimeException('permission denied');
        }
    }

    private function requireManage(): void
    {
        $user = $this->user();
        if (!Users::can($user, 11)) {
            throw new \RuntimeException('permission denied');
        }
    }

    private function requireWriteDir(string $dir): void
    {
        $this->requireManage();
        $user = $this->user();
        $meta = $this->app->fs->nearestMeta($dir);
        if (!Policy::canWrite($user, $meta, $dir)) {
            throw new \RuntimeException('permission denied');
        }
    }

    private function requireWritePath(string $full): void
    {
        $this->requireManage();
        $user = $this->user();
        $meta = $this->app->fs->nearestMeta($full);
        if (!Policy::canWrite($user, $meta, $full)) {
            throw new \RuntimeException('permission denied');
        }
    }

    /** @return array{0:int,1:string} */
    private static function mapError(\Throwable $e): array
    {
        $m = strtolower($e->getMessage());
        if (str_contains($m, 'using relative path') || str_contains($m, 'permission denied') || str_contains($m, 'not allowed')) {
            return [self::SFTP_PERMISSION_DENIED, $e->getMessage()];
        }
        if (str_contains($m, 'not found') || str_contains($m, 'no such') || str_contains($m, 'not a folder') || str_contains($m, 'does not exist')) {
            return [self::SFTP_NO_SUCH_FILE, $e->getMessage()];
        }
        if (str_contains($m, 'not support') || str_contains($m, 'not implement') || str_contains($m, 'unsupported')) {
            return [self::SFTP_OP_UNSUPPORTED, $e->getMessage()];
        }
        if (str_contains($m, 'bad message')) {
            return [self::SFTP_BAD_MESSAGE, $e->getMessage()];
        }
        return [self::SFTP_FAILURE, $e->getMessage()];
    }

    /** @return array{driver:LocalDriver,actual:string,storage:array<string,mixed>,host:string,root:string}|null */
    private function resolveLocal(string $full): ?array
    {
        try {
            [$driver, $actual, $storage] = $this->app->fs->resolve($full);
        } catch (\Throwable) {
            return null;
        }
        if (!$driver instanceof LocalDriver) {
            return null;
        }
        return [
            'driver' => $driver,
            'actual' => $actual,
            'storage' => $storage,
            'host' => $driver->fullPath($actual),
            'root' => $driver->fullPath('/'),
        ];
    }

    private function statPath(int $id, string $path, bool $lstat): string
    {
        $full = $this->fullPath($path);
        $this->requireRead($full);
        if ($lstat) {
            $local = $this->resolveLocal($full);
            if ($local !== null && is_link($local['host'])) {
                $raw = @readlink($local['host']);
                $st = @lstat($local['host']);
                $size = is_string($raw) ? strlen($raw) : 0;
                $mtime = is_array($st) ? (int) ($st['mtime'] ?? 0) : 0;
                $perm = isset($this->permOverrides[$full])
                    ? (0120000 | ($this->permOverrides[$full] & 07777))
                    : 0120777;
                return self::attrsReply($id, $this->attrsRaw(false, $size, $mtime, $perm));
            }
        }
        $obj = $this->app->fs->rawGet($full);
        return self::attrsReply($id, $this->attrsForObj($obj, $full));
    }

    private function readlink(int $id, string $path): string
    {
        $full = $this->fullPath($path);
        $this->requireRead($full);
        $local = $this->resolveLocal($full);
        if ($local === null) {
            throw new \RuntimeException('readlink not supported for this storage');
        }
        $host = $local['host'];
        if (!is_link($host)) {
            if (!file_exists($host)) {
                throw new \RuntimeException('object not found');
            }
            throw new \RuntimeException('not a symlink');
        }
        $raw = @readlink($host);
        if (!is_string($raw) || $raw === '') {
            throw new \RuntimeException('failed to read link');
        }
        $target = str_replace('\\', '/', $raw);
        $isAbs = str_starts_with($target, '/') || preg_match('#^[A-Za-z]:/#', $target) === 1;
        if ($isAbs) {
            $hostTarget = $target;
        } else {
            $hostDir = rtrim(str_replace('\\', '/', dirname($host)), '/');
            $hostTarget = $hostDir . '/' . $target;
        }
        $actualTarget = $this->hostToActualTarget($hostTarget, $local);
        $userVirtual = $this->actualToUserVirtual($actualTarget, $local['storage']);
        return self::nameReply($id, [[
            'name' => $userVirtual,
            'longname' => $userVirtual,
            'attrs' => pack('N', 0),
        ]]);
    }

    private function symlink(int $id, string $target, string $linkPath): string
    {
        $fullLink = $this->fullPath($linkPath);
        $name = Path::base($fullLink);
        if ($name === '' || $name === '.' || $name === '..') {
            throw new \RuntimeException('permission denied');
        }
        $parent = Path::dir($fullLink);
        $this->requireWriteDir($parent);
        if ($this->app->fs->rawExists($fullLink)) {
            throw new \RuntimeException('file exists');
        }
        if ($target === '' || str_contains($target, "\0")) {
            throw new \RuntimeException('invalid symlink target');
        }
        $linkRel = Path::fixAndClean($linkPath);
        $targetRel = $this->resolveSymlinkTarget($linkRel, $target);
        $fullTarget = $this->fullPath($targetRel);
        $this->requireRead($fullTarget);

        $localLink = $this->resolveLocal($fullLink);
        $localTarget = $this->resolveLocal($fullTarget);
        if ($localLink === null || $localTarget === null) {
            throw new \RuntimeException('symlink not supported for this storage');
        }
        if ((int) ($localLink['storage']['id'] ?? 0) !== (int) ($localTarget['storage']['id'] ?? 0)) {
            throw new \RuntimeException('symlink across storages is not allowed');
        }
        if (file_exists($localLink['host']) || is_link($localLink['host'])) {
            throw new \RuntimeException('file exists');
        }
        $linkActual = self::stripRootPrefix($localLink['host'], $localLink['root']);
        $targetActual = self::stripRootPrefix($localTarget['host'], $localTarget['root']);
        if ($linkActual === null || $targetActual === null) {
            throw new \RuntimeException('permission denied: symlink escapes storage root');
        }
        $hostLink = $localLink['host'];
        if (DIRECTORY_SEPARATOR === '\\') {
            $createTarget = str_replace('/', '\\', $localTarget['host']);
            $createLink = str_replace('/', '\\', $hostLink);
        } else {
            $createTarget = self::relativePath(Path::dir(Path::fixAndClean($linkActual)), Path::fixAndClean($targetActual));
            $createLink = $hostLink;
        }
        if (!@symlink($createTarget, $createLink)) {
            throw new \RuntimeException('failed to create symlink');
        }
        return self::status($id, self::SFTP_OK);
    }

    /** Resolve a symlink target relative to the link's directory, staying inside the user's root. */
    private function resolveSymlinkTarget(string $linkRel, string $target): string
    {
        $target = str_replace('\\', '/', $target);
        if (preg_match('#^[A-Za-z]:#', $target) === 1) {
            throw new \RuntimeException('permission denied: invalid symlink target');
        }
        if (str_starts_with($target, '/')) {
            $parts = [];
        } else {
            $dir = Path::dir($linkRel);
            $parts = $dir === '/' ? [] : explode('/', ltrim($dir, '/'));
        }
        foreach (explode('/', $target) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    throw new \RuntimeException('permission denied: symlink target escapes root');
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        return '/' . implode('/', $parts);
    }

    private function hostToActualTarget(string $hostTarget, array $local): string
    {
        $actual = self::stripRootPrefix($hostTarget, (string) $local['root']);
        if ($actual === null) {
            $realRoot = @realpath((string) $local['root']);
            $realTarget = @realpath($hostTarget);
            if ($realRoot !== false && $realTarget !== false) {
                $actual = self::stripRootPrefix((string) $realTarget, (string) $realRoot);
            }
        }
        if ($actual === null) {
            throw new \RuntimeException('permission denied: symlink escapes storage root');
        }
        return Path::fixAndClean($actual);
    }

    private function actualToUserVirtual(string $actualTarget, array $storage): string
    {
        $mount = Path::actualMountPath((string) ($storage['mount_path'] ?? '/'));
        $fullVirtual = Path::clean($mount . '/' . ltrim(Path::fixAndClean($actualTarget), '/'));
        $base = Path::fixAndClean((string) ($this->user()['base_path'] ?? '/'));
        if ($base === '/') {
            return $fullVirtual;
        }
        if ($fullVirtual === $base) {
            return '/';
        }
        if (str_starts_with($fullVirtual, $base . '/')) {
            return substr($fullVirtual, strlen($base));
        }
        throw new \RuntimeException('permission denied: symlink target outside base path');
    }

    private static function cleanHostPath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $prefix = '';
        if (preg_match('#^([A-Za-z]:)(/.*)?$#', $path, $m)) {
            $prefix = $m[1];
            $path = $m[2] ?? '/';
        } elseif (str_starts_with($path, '//')) {
            // Keep UNC prefix style simple: collapse duplicate slashes below.
            $path = '/' . ltrim($path, '/');
        }
        return $prefix . Path::clean('/' . ltrim($path, '/'));
    }

    /** Return the storage-relative actual path when $host is inside $root, or null otherwise. */
    private static function stripRootPrefix(string $host, string $root): ?string
    {
        $h = self::cleanHostPath($host);
        $r = rtrim(self::cleanHostPath($root), '/');
        if ($r === '') {
            $r = '/';
        }
        $isWin = DIRECTORY_SEPARATOR === '\\';
        if ($isWin ? strcasecmp($h, $r) === 0 : $h === $r) {
            return '/';
        }
        $prefix = $r === '/' ? '/' : $r . '/';
        $match = $isWin
            ? strncasecmp($h, $prefix, strlen($prefix)) === 0
            : strncmp($h, $prefix, strlen($prefix)) === 0;
        if (!$match) {
            return null;
        }
        return '/' . ltrim(substr($h, strlen($prefix)), '/');
    }

    private static function relativePath(string $fromDir, string $to): string
    {
        $from = array_values(array_filter(explode('/', Path::fixAndClean($fromDir)), static fn ($p) => $p !== ''));
        $target = array_values(array_filter(explode('/', Path::fixAndClean($to)), static fn ($p) => $p !== ''));
        $i = 0;
        $fn = count($from);
        $tn = count($target);
        while ($i < $fn && $i < $tn && $from[$i] === $target[$i]) {
            $i++;
        }
        $parts = array_merge(array_fill(0, $fn - $i, '..'), array_slice($target, $i));
        return $parts === [] ? '.' : implode('/', $parts);
    }

    private static function readU32(string $data, int &$off): int
    {
        if ($off + 4 > strlen($data)) {
            throw new \RuntimeException('bad message: truncated uint32');
        }
        $v = unpack('N', substr($data, $off, 4))[1];
        $off += 4;
        return (int) $v;
    }

    /** @return array{size:?int,permissions:?int,atime:?int,mtime:?int,unsupported:bool} */
    private function readAttrs(string $data, int &$off): array
    {
        $flags = self::readU32($data, $off);
        $attrs = [
            'size' => null,
            'permissions' => null,
            'atime' => null,
            'mtime' => null,
            'unsupported' => false,
        ];
        if (($flags & self::ATTR_SIZE) !== 0) {
            $attrs['size'] = $this->readU64($data, $off);
        }
        if (($flags & self::ATTR_UIDGID) !== 0) {
            self::readU32($data, $off);
            self::readU32($data, $off);
            $attrs['unsupported'] = true;
        }
        if (($flags & self::ATTR_PERMISSIONS) !== 0) {
            $attrs['permissions'] = self::readU32($data, $off);
        }
        if (($flags & self::ATTR_ACMODTIME) !== 0) {
            $attrs['atime'] = self::readU32($data, $off);
            $attrs['mtime'] = self::readU32($data, $off);
        }
        if (($flags & 0x80000000) !== 0) {
            $count = self::readU32($data, $off);
            for ($i = 0; $i < $count; $i++) {
                self::readString($data, $off);
                self::readString($data, $off);
            }
            $attrs['unsupported'] = true;
        }
        if (($flags & ~(self::ATTR_SIZE | self::ATTR_UIDGID | self::ATTR_PERMISSIONS | self::ATTR_ACMODTIME | 0x80000000)) !== 0) {
            $attrs['unsupported'] = true;
        }
        return $attrs;
    }

    /** @param array{size:?int,permissions:?int,atime:?int,mtime:?int,unsupported:bool} $attrs */
    private function setstat(int $id, string $data, int &$off, bool $handleBased): string
    {
        $handle = '';
        $path = '';
        if ($handleBased) {
            $handle = self::readString($data, $off);
        } else {
            $path = self::readString($data, $off);
        }
        $attrs = $this->readAttrs($data, $off);
        if ($attrs['unsupported']) {
            throw new \RuntimeException('unsupported attribute');
        }
        if ($handleBased) {
            if (!isset($this->handles[$handle])) {
                throw new \RuntimeException('invalid handle');
            }
            $h = &$this->handles[$handle];
            $type = (string) ($h['type'] ?? '');
            if ($type === 'write') {
                if ($attrs['size'] !== null) {
                    if ($attrs['size'] < 0) {
                        throw new \RuntimeException('invalid size');
                    }
                    if (!is_resource($h['fh'] ?? null)) {
                        throw new \RuntimeException('invalid handle');
                    }
                    @fflush($h['fh']);
                    if (!@ftruncate($h['fh'], $attrs['size'])) {
                        throw new \RuntimeException('truncate failed');
                    }
                }
                if ($attrs['permissions'] !== null) {
                    $h['pending_perm'] = $attrs['permissions'] & 07777;
                }
                if ($attrs['mtime'] !== null) {
                    $h['pending_mtime'] = (int) $attrs['mtime'];
                }
                return self::status($id, self::SFTP_OK);
            }
            $full = (string) ($h['path'] ?? '');
            if ($full === '') {
                throw new \RuntimeException('invalid handle');
            }
            $this->requireWritePath($full);
            $obj = $this->app->fs->rawGet($full);
            $this->applyPathAttrs($full, $obj, $attrs);
            return self::status($id, self::SFTP_OK);
        }
        $full = $this->fullPath($path);
        $this->requireWritePath($full);
        $obj = $this->app->fs->rawGet($full);
        $this->applyPathAttrs($full, $obj, $attrs);
        return self::status($id, self::SFTP_OK);
    }

    /** @param array{size:?int,permissions:?int,atime:?int,mtime:?int,unsupported:bool} $attrs */
    private function applyPathAttrs(string $full, Obj $obj, array $attrs): void
    {
        $needsLocal = $attrs['size'] !== null || $attrs['permissions'] !== null
            || $attrs['mtime'] !== null || $attrs['atime'] !== null;
        if (!$needsLocal) {
            return;
        }
        $local = $this->resolveLocal($full);
        if ($local === null) {
            throw new \RuntimeException('setstat not supported for this storage');
        }
        $host = $local['host'];
        if (!file_exists($host) && !is_link($host)) {
            throw new \RuntimeException('object not found');
        }
        if ($attrs['size'] !== null) {
            if ($obj->isDir) {
                throw new \RuntimeException('is a directory');
            }
            if ($attrs['size'] < 0) {
                throw new \RuntimeException('invalid size');
            }
            $fh = @fopen($host, 'r+b');
            if ($fh === false) {
                throw new \RuntimeException('failed to open file for truncate');
            }
            $ok = @ftruncate($fh, $attrs['size']);
            @fclose($fh);
            if (!$ok) {
                throw new \RuntimeException('truncate failed');
            }
        }
        if ($attrs['permissions'] !== null) {
            $mode = $attrs['permissions'] & 07777;
            if (!@chmod($host, $mode)) {
                throw new \RuntimeException('chmod failed');
            }
            $this->permOverrides[$full] = $mode;
        }
        if ($attrs['mtime'] !== null || $attrs['atime'] !== null) {
            $existing = @filemtime($host);
            if ($existing === false) {
                $existing = time();
            }
            $newMtime = $attrs['mtime'] !== null ? (int) $attrs['mtime'] : $existing;
            $newAtime = $attrs['atime'] !== null ? (int) $attrs['atime'] : $existing;
            if (!@touch($host, $newMtime, $newAtime)) {
                throw new \RuntimeException('failed to set times');
            }
        }
    }

    // ------------------------------------------------------------------
    // Directory operations
    // ------------------------------------------------------------------

    private function opendir(int $id, string $path): string
    {
        $full = $this->fullPath($path);
        $this->requireRead($full);
        $obj = $this->app->fs->rawGet($full);
        if (!$obj->isDir) {
            throw new \RuntimeException('not a folder');
        }
        $objs = $this->app->fs->rawList($full);
        $entries = [];
        $mtime = $obj->modified > 0 ? $obj->modified : time();
        $entries[] = ['name' => '.', 'longname' => self::longname('.', true, 0, $mtime), 'attrs' => $this->attrsRaw(true, 0, $mtime)];
        $entries[] = ['name' => '..', 'longname' => self::longname('..', true, 0, $mtime), 'attrs' => $this->attrsRaw(true, 0, $mtime)];
        $ignoreSystem = false;
        try {
            $ignoreSystem = $this->app->settings->getBool('ignore_system_files');
        } catch (\Throwable) {
        }
        foreach ($objs as $o) {
            $name = (string) $o->name;
            if ($name === '' || $name === '.' || $name === '..') {
                continue;
            }
            if ($ignoreSystem && Path::isSystemFile($name)) {
                continue;
            }
            $childFull = Path::join($full, $name);
            try {
                if (!$this->canReadPath($childFull)) {
                    continue;
                }
            } catch (\Throwable) {
                continue;
            }
            $mtimeChild = $o->modified > 0 ? $o->modified : 0;
            $childLocal = $this->resolveLocal($childFull);
            if ($childLocal !== null && is_link($childLocal['host'])) {
                $rawTarget = @readlink($childLocal['host']);
                $lstat = @lstat($childLocal['host']);
                $linkSize = is_string($rawTarget) ? strlen($rawTarget) : 0;
                $linkMtime = is_array($lstat) ? (int) ($lstat['mtime'] ?? $mtimeChild) : $mtimeChild;
                $entries[] = [
                    'name' => $name,
                    'longname' => self::longname($name, false, $linkSize, $linkMtime, 'lrwxrwxrwx'),
                    'attrs' => $this->attrsRaw(false, $linkSize, $linkMtime, 0120777),
                ];
                continue;
            }
            $entries[] = [
                'name' => $name,
                'longname' => self::longname($name, $o->isDir, (int) $o->size, $mtimeChild),
                'attrs' => $this->attrsForObj($o, $childFull),
            ];
        }
        $handle = $this->newHandle([
            'type' => 'dir',
            'path' => $full,
            'entries' => $entries,
            'pos' => 0,
        ]);
        return chr(102) . pack('N', $id) . self::str($handle);
    }

    private function canReadPath(string $full): bool
    {
        $user = $this->user();
        $meta = $this->app->fs->nearestMeta($full);
        return Policy::canAccess($user, $meta, $full, '');
    }

    private function readdir(int $id, string $handle): string
    {
        if (!isset($this->handles[$handle]) || ($this->handles[$handle]['type'] ?? '') !== 'dir') {
            throw new \RuntimeException('invalid handle');
        }
        $h = &$this->handles[$handle];
        $entries = $h['entries'];
        $total = count($entries);
        if ($h['pos'] >= $total) {
            return self::status($id, self::SFTP_EOF);
        }
        $slice = array_slice($entries, (int) $h['pos'], 64);
        $h['pos'] = (int) $h['pos'] + count($slice);
        return self::nameReply($id, $slice);
    }

    // ------------------------------------------------------------------
    // Handle operations
    // ------------------------------------------------------------------

    /** @param array<string,mixed> $info */
    private function newHandle(array $info): string
    {
        $id = 'h' . $this->nextHandle++;
        $this->handles[$id] = $info;
        return $id;
    }

    private function open(int $id, string $path, int $pflags): string
    {
        $full = $this->fullPath($path);
        $name = Path::base($full);
        if ($name === '' || $name === '.' || $name === '..') {
            throw new \RuntimeException('permission denied');
        }
        $isWrite = ($pflags & (self::FXF_WRITE | self::FXF_APPEND | self::FXF_CREAT | self::FXF_TRUNC | self::FXF_EXCL)) !== 0;
        if ($isWrite) {
            $parent = Path::dir($full);
            $this->requireWriteDir($parent);
            $exists = $this->app->fs->rawExists($full);
            if ($exists) {
                $obj = $this->app->fs->rawGet($full);
                if ($obj->isDir) {
                    throw new \RuntimeException('is a directory');
                }
            }
            if (($pflags & self::FXF_EXCL) !== 0 && ($pflags & self::FXF_CREAT) !== 0 && $exists) {
                throw new \RuntimeException('file exists');
            }
            if (($pflags & self::FXF_EXCL) !== 0 && $exists) {
                throw new \RuntimeException('file exists');
            }
            $tmp = tempnam($this->app->config->tempDir, 'sftp_up_');
            if ($tmp === false) {
                throw new \RuntimeException('failed to create temp file');
            }
            $trunc = ($pflags & self::FXF_TRUNC) !== 0;
            if ($exists && !$trunc) {
                try {
                    $src = $this->openReadSource($full);
                    $dst = @fopen($tmp, 'wb');
                    if ($dst !== false) {
                        @stream_copy_to_stream($src['fh'], $dst);
                        @fclose($dst);
                    }
                    @fclose($src['fh']);
                    if (!empty($src['temp'])) {
                        @unlink((string) $src['temp']);
                    }
                } catch (\Throwable) {
                    // Starting from an empty temp file is acceptable for a fresh upload.
                }
            }
            $fh = @fopen($tmp, 'r+b');
            if ($fh === false) {
                @unlink($tmp);
                throw new \RuntimeException('failed to open temp file');
            }
            $handle = $this->newHandle([
                'type' => 'write',
                'path' => $full,
                'dir' => Path::dir($full),
                'name' => $name,
                'tmp' => $tmp,
                'fh' => $fh,
                'append' => ($pflags & self::FXF_APPEND) !== 0,
            ]);
            return chr(102) . pack('N', $id) . self::str($handle);
        }

        // Read-only handle.
        $this->requireRead($full);
        $obj = $this->app->fs->rawGet($full);
        if ($obj->isDir) {
            throw new \RuntimeException('is a directory');
        }
        $src = $this->openReadSource($full);
        $handle = $this->newHandle([
            'type' => 'read',
            'path' => $full,
            'fh' => $src['fh'],
            'temp' => $src['temp'],
        ]);
        return chr(102) . pack('N', $id) . self::str($handle);
    }

    /**
     * @return array{fh:resource,temp:?string}
     */
    private function openReadSource(string $full): array
    {
        [$link] = $this->app->fs->rawLink($full, []);
        $kind = (string) ($link['kind'] ?? '');
        if ($kind === 'local' && !empty($link['path']) && is_file((string) $link['path'])) {
            $fh = @fopen((string) $link['path'], 'rb');
            if ($fh !== false) {
                return ['fh' => $fh, 'temp' => null];
            }
        }
        $url = (string) ($link['url'] ?? '');
        if ($url !== '') {
            $tmp = tempnam($this->app->config->tempDir, 'sftp_rd_');
            if ($tmp === false) {
                throw new \RuntimeException('failed to create temp file');
            }
            if (!$this->downloadToFile($url, (array) ($link['headers'] ?? []), $tmp)) {
                @unlink($tmp);
                throw new \RuntimeException('failed to download remote file');
            }
            $fh = @fopen($tmp, 'rb');
            if ($fh === false) {
                @unlink($tmp);
                throw new \RuntimeException('failed to open temp file');
            }
            return ['fh' => $fh, 'temp' => $tmp];
        }
        throw new \RuntimeException('object not found');
    }

    /** @param array<string,mixed> $headers */
    private function downloadToFile(string $url, array $headers, string $target): bool
    {
        $out = @fopen($target, 'wb');
        if ($out === false) {
            return false;
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $lines = [];
            foreach ($headers as $k => $v) {
                $lines[] = $k . ': ' . $v;
            }
            curl_setopt_array($ch, [
                CURLOPT_FILE => $out,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 0,
                CURLOPT_HTTPHEADER => $lines,
            ]);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            fclose($out);
            return $ok !== false && $status < 400;
        }
        $ctx = stream_context_create(['http' => ['timeout' => 60]]);
        $in = @fopen($url, 'rb', false, $ctx);
        if ($in === false) {
            fclose($out);
            return false;
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        return true;
    }

    private function attrsForHandle(string $handle): string
    {
        if (!isset($this->handles[$handle])) {
            throw new \RuntimeException('invalid handle');
        }
        $h = $this->handles[$handle];
        $type = (string) ($h['type'] ?? '');
        if ($type === 'dir') {
            $full = (string) $h['path'];
            $this->requireRead($full);
            return $this->attrsForObj($this->app->fs->rawGet($full), $full);
        }
        if ($type === 'write') {
            $full = (string) $h['path'];
            try {
                $this->requireRead($full);
                return $this->attrsForObj($this->app->fs->rawGet($full), $full);
            } catch (\Throwable) {
                $size = is_resource($h['fh'] ?? null) ? (int) (fstat($h['fh'])['size'] ?? 0) : 0;
                $mode = isset($h['pending_perm']) ? (0100000 | ((int) $h['pending_perm'] & 07777)) : null;
                return $this->attrsRaw(false, $size, time(), $mode);
            }
        }
        $full = (string) ($h['path'] ?? '');
        $this->requireRead($full);
        return $this->attrsForObj($this->app->fs->rawGet($full), $full);
    }

    private function readHandle(int $id, string $handle, int $offset, int $length): string
    {
        if (!isset($this->handles[$handle])) {
            throw new \RuntimeException('invalid handle');
        }
        $h = &$this->handles[$handle];
        $type = (string) ($h['type'] ?? '');
        if ($type === 'dir') {
            throw new \RuntimeException('invalid handle');
        }
        $fh = $h['fh'] ?? null;
        if (!is_resource($fh)) {
            throw new \RuntimeException('invalid handle');
        }
        if ($offset < 0) {
            throw new \RuntimeException('invalid offset');
        }
        if ($type === 'write') {
            @fflush($fh);
        }
        $stat = @fstat($fh);
        $size = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
        if ($offset >= $size) {
            return self::status($id, self::SFTP_EOF);
        }
        if ($length <= 0) {
            return chr(103) . pack('N', $id) . self::str('');
        }
        $length = min($length, 256 * 1024);
        if (@fseek($fh, $offset, SEEK_SET) !== 0) {
            throw new \RuntimeException('seek failed');
        }
        $data = @fread($fh, $length);
        if ($data === false) {
            throw new \RuntimeException('read failed');
        }
        if ($data === '' && $offset >= $size) {
            return self::status($id, self::SFTP_EOF);
        }
        return chr(103) . pack('N', $id) . self::str($data);
    }

    private function writeHandle(int $id, string $handle, int $offset, string $data): string
    {
        if (!isset($this->handles[$handle])) {
            throw new \RuntimeException('invalid handle');
        }
        $h = &$this->handles[$handle];
        $type = (string) ($h['type'] ?? '');
        if ($type === 'read') {
            throw new \RuntimeException('permission denied');
        }
        if ($type !== 'write') {
            throw new \RuntimeException('invalid handle');
        }
        $fh = $h['fh'] ?? null;
        if (!is_resource($fh)) {
            throw new \RuntimeException('invalid handle');
        }
        if (!empty($h['append'])) {
            $stat = @fstat($fh);
            $offset = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
        }
        if ($offset < 0) {
            throw new \RuntimeException('invalid offset');
        }
        if (@fseek($fh, $offset, SEEK_SET) !== 0) {
            throw new \RuntimeException('seek failed');
        }
        $len = strlen($data);
        $written = 0;
        while ($written < $len) {
            $n = @fwrite($fh, substr($data, $written));
            if ($n === false || $n === 0) {
                throw new \RuntimeException('write failed');
            }
            $written += $n;
        }
        @fflush($fh);
        return self::status($id, self::SFTP_OK);
    }

    private function closeHandle(int $id, string $handle): string
    {
        if (!isset($this->handles[$handle])) {
            return self::status($id, self::SFTP_FAILURE, 'invalid handle');
        }
        $h = $this->handles[$handle];
        unset($this->handles[$handle]);
        $type = (string) ($h['type'] ?? '');
        if ($type === 'write') {
            if (isset($h['fh']) && is_resource($h['fh'])) {
                @fflush($h['fh']);
                @fclose($h['fh']);
            }
            $mtime = isset($h['pending_mtime']) ? (int) $h['pending_mtime'] : time();
            try {
                $this->app->fs->rawPut((string) $h['dir'], (string) $h['name'], (string) $h['tmp'], $mtime);
            } finally {
                @unlink((string) $h['tmp']);
            }
            if (isset($h['pending_perm'])) {
                $full = (string) ($h['path'] ?? '');
                $mode = (int) $h['pending_perm'] & 07777;
                if ($full !== '') {
                    $this->permOverrides[$full] = $mode;
                    $local = $this->resolveLocal($full);
                    if ($local !== null) {
                        @chmod($local['host'], $mode);
                    }
                }
            }
            return self::status($id, self::SFTP_OK);
        }
        $this->closeHandleResources($h, false);
        return self::status($id, self::SFTP_OK);
    }

    // ------------------------------------------------------------------
    // Mutating path operations
    // ------------------------------------------------------------------

    private function mkdir(int $id, string $path): string
    {
        $full = $this->fullPath($path);
        $name = Path::base($full);
        if ($name === '' || $name === '.' || $name === '..') {
            throw new \RuntimeException('permission denied');
        }
        $parent = Path::dir($full);
        $this->requireWriteDir($parent);
        if ($this->app->fs->rawExists($full)) {
            throw new \RuntimeException('file exists');
        }
        $this->app->fs->rawMakeDir($full);
        return self::status($id, self::SFTP_OK);
    }

    private function rmdir(int $id, string $path): string
    {
        $full = $this->fullPath($path);
        if ($full === '/') {
            throw new \RuntimeException('permission denied');
        }
        $this->requireWritePath($full);
        $obj = $this->app->fs->rawGet($full);
        if (!$obj->isDir) {
            throw new \RuntimeException('not a directory');
        }
        $children = $this->app->fs->rawList($full);
        if ($children !== []) {
            throw new \RuntimeException('directory not empty');
        }
        $this->app->fs->rawRemove($full);
        return self::status($id, self::SFTP_OK);
    }

    private function remove(int $id, string $path): string
    {
        $full = $this->fullPath($path);
        if ($full === '/') {
            throw new \RuntimeException('permission denied');
        }
        $this->requireWritePath($full);
        $obj = $this->app->fs->rawGet($full);
        if ($obj->isDir) {
            throw new \RuntimeException('is a directory');
        }
        $this->app->fs->rawRemove($full);
        return self::status($id, self::SFTP_OK);
    }

    private function rename(int $id, string $oldPath, string $newPath): string
    {
        $oldFull = $this->fullPath($oldPath);
        $newFull = $this->fullPath($newPath);
        if ($oldFull === '/' || $newFull === '/') {
            throw new \RuntimeException('permission denied');
        }
        $newName = Path::base($newFull);
        if ($newName === '' || $newName === '.' || $newName === '..' || str_contains($newName, '/') || str_contains($newName, '\\')) {
            throw new \RuntimeException('invalid file name');
        }
        $srcDir = Path::dir($oldFull);
        $dstDir = Path::dir($newFull);
        $this->requireWriteDir($dstDir);
        if ($srcDir === $dstDir) {
            if ($oldFull === $newFull) {
                return self::status($id, self::SFTP_OK);
            }
            $this->app->fs->rawRename($oldFull, $newName);
        } else {
            $this->requireWriteDir($srcDir);
            $this->app->fs->rawMoveTo($oldFull, $dstDir, $newName);
        }
        return self::status($id, self::SFTP_OK);
    }

    private function extended(int $id, string $data, int &$off): string
    {
        $extName = self::readString($data, $off);
        if ($extName === 'posix-rename@openssh.com') {
            $old = self::readString($data, $off);
            $new = self::readString($data, $off);
            return $this->rename($id, $old, $new);
        }
        if ($extName === 'statvfs@openssh.com') {
            $path = self::readString($data, $off);
            $full = $this->fullPath($path);
            $this->requireRead($full);
            $total = @disk_total_space($this->app->config->dataDir);
            $free = @disk_free_space($this->app->config->dataDir);
            if ($total === false || $free === false) {
                $total = 100 * 1024 * 1024 * 1024;
                $free = 50 * 1024 * 1024 * 1024;
            }
            $bsize = 4096;
            $blocks = (int) floor($total / $bsize);
            $bfree = (int) floor($free / $bsize);
            $fields = [
                $bsize, $bsize, $blocks, $bfree, $bfree,
                $blocks, $bfree, $bfree, 1, 0, 255,
            ];
            $payload = '';
            foreach ($fields as $f) {
                $payload .= $this->u64((int) $f);
            }
            return chr(201) . pack('N', $id) . $payload;
        }
        if ($extName === 'fsync@openssh.com') {
            $handle = self::readString($data, $off);
            if (isset($this->handles[$handle]) && is_resource($this->handles[$handle]['fh'] ?? null)) {
                @fflush($this->handles[$handle]['fh']);
            }
            return self::status($id, self::SFTP_OK);
        }
        throw new \RuntimeException('unsupported extension: ' . $extName);
    }

    // ------------------------------------------------------------------
    // Attribute + reply encoding
    // ------------------------------------------------------------------

    private static function clampTime(int $t): int
    {
        if ($t <= 0) {
            return 0;
        }
        return $t > 0xFFFFFFFF ? 0xFFFFFFFF : $t;
    }

    private function attrsRaw(bool $isDir, int $size, int $mtime, ?int $mode = null, ?int $atime = null): string
    {
        $flags = self::ATTR_SIZE | self::ATTR_UIDGID | self::ATTR_PERMISSIONS | self::ATTR_ACMODTIME;
        $perms = $mode ?? ($isDir ? 0040755 : 0100644);
        $t = self::clampTime($mtime);
        $at = self::clampTime($atime ?? $mtime);
        return pack('N', $flags)
            . $this->u64(max(0, $isDir ? 0 : $size))
            . pack('N', 0)
            . pack('N', 0)
            . pack('N', $perms)
            . pack('N', $at)
            . pack('N', $t);
    }

    private function attrsForObj(Obj $o, string $full = ''): string
    {
        $mode = null;
        if ($full !== '' && isset($this->permOverrides[$full])) {
            $type = $o->isDir ? 0040000 : 0100000;
            $mode = $type | ($this->permOverrides[$full] & 07777);
        }
        return $this->attrsRaw($o->isDir, (int) $o->size, (int) $o->modified, $mode);
    }

    private function u64(int $v): string
    {
        return $this->le64 ? pack('P', $v) : pack('J', $v);
    }

    private function readU64(string $data, int &$off): int
    {
        if ($off + 8 > strlen($data)) {
            throw new \RuntimeException('bad message: truncated uint64');
        }
        $chunk = substr($data, $off, 8);
        $off += 8;
        return (int) (unpack($this->le64 ? 'P' : 'J', $chunk)[1] ?? 0);
    }

    private static function longname(string $name, bool $isDir, int $size, int $mtime, ?string $modeStr = null): string
    {
        $mode = $modeStr ?? ($isDir ? 'drwxr-xr-x' : '-rw-r--r--');
        $time = $mtime > 0 ? $mtime : time();
        return sprintf('%s 1 openlist openlist %8d %s %s', $mode, $isDir ? 0 : $size, date('M d H:i', $time), $name);
    }

    private static function status(int $id, int $code, string $msg = ''): string
    {
        return chr(101) . pack('N', $id) . pack('N', $code) . self::str($msg) . self::str('');
    }

    /** @param array<int,array{name:string,longname:string,attrs:string}> $entries */
    private static function nameReply(int $id, array $entries): string
    {
        $out = chr(104) . pack('N', $id) . pack('N', count($entries));
        foreach ($entries as $e) {
            $out .= self::str($e['name']) . self::str($e['longname']) . $e['attrs'];
        }
        return $out;
    }

    private static function attrsReply(int $id, string $attrs): string
    {
        return chr(105) . pack('N', $id) . $attrs;
    }

    // ------------------------------------------------------------------
    // Wire helpers
    // ------------------------------------------------------------------

    private static function str(string $s): string
    {
        return pack('N', strlen($s)) . $s;
    }

    private static function readString(string $data, int &$off): string
    {
        if ($off + 4 > strlen($data)) {
            throw new \RuntimeException('bad message: truncated string');
        }
        $len = unpack('N', substr($data, $off, 4))[1];
        $off += 4;
        if ($len > 16 * 1024 * 1024 || $off + $len > strlen($data)) {
            throw new \RuntimeException('bad message: truncated string data');
        }
        $s = substr($data, $off, $len);
        $off += $len;
        return $s;
    }
}
