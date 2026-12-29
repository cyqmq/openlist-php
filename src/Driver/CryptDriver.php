<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Fs;
use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Port of drivers/crypt: rclone-compatible encrypted wrapper over another
 * OpenList mount (bound via Fs).
 */
final class CryptDriver extends AbstractDriver
{
    private ?Fs $fs = null;
    private CryptCipher $cipher;
    private string $remotePath = '/';
    private string $fileNameEnc = 'off';
    private bool $dirNameEncrypt = false;
    private string $encryptedSuffix = '.bin';
    private string $fileNameEncoding = 'base64';
    private string $password = '';
    private string $salt = '';
    private bool $thumbnail = false;
    private bool $showHidden = true;

    private const OBFUSCATED_PREFIX = '___Obfuscated___';
    private const OBSCURE_KEY = "\x9c\x93\x5b\x48\x73\x0a\x55\x4d\x6b\xfd\x7c\x63\xc8\x86\xa9\x2b\xd3\x90\x19\x8e\xb8\x12\x8a\xfb\xf4\xde\x16\x2b\x8b\x95\xf6\x38";

    public static function info(): array
    {
        return self::metaInfo('Crypt');
    }

    public function setFs(Fs $fs): void
    {
        $this->fs = $fs;
    }

    private function fs(): Fs
    {
        if ($this->fs === null) {
            throw new \RuntimeException('crypt driver requires Fs binding');
        }
        return $this->fs;
    }

    private static function revealObscured(string $x): string
    {
        $s = strtr($x, '-_', '+/');
        $pad = (4 - (strlen($s) % 4)) % 4;
        $ciphertext = base64_decode($s . str_repeat('=', $pad), true);
        if ($ciphertext === false) {
            throw new \RuntimeException('base64 decode failed when revealing password - is it obscured?');
        }
        if (strlen($ciphertext) < 16) {
            throw new \RuntimeException('input too short when revealing password - is it obscured?');
        }
        $iv = substr($ciphertext, 0, 16);
        $data = substr($ciphertext, 16);
        $plain = openssl_decrypt($data, 'aes-256-ctr', self::OBSCURE_KEY, OPENSSL_RAW_DATA, $iv);
        if ($plain === false) {
            throw new \RuntimeException('decrypt failed when revealing password - is it obscured?');
        }
        return $plain;
    }

    private static function parseSecret(string $value): string
    {
        if (str_starts_with($value, self::OBFUSCATED_PREFIX)) {
            return self::revealObscured(substr($value, strlen(self::OBFUSCATED_PREFIX)));
        }
        return $value;
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->password = self::parseSecret((string) ($this->addition['password'] ?? ''));
        $this->salt = self::parseSecret((string) ($this->addition['salt'] ?? ''));
        if (array_key_exists('encrypted_suffix', $this->addition)) {
            $this->encryptedSuffix = (string) $this->addition['encrypted_suffix'];
        } else {
            $this->encryptedSuffix = '.bin';
        }
        if (!preg_match('/^[.][A-Za-z0-9\-_]{2,}$/', $this->encryptedSuffix)) {
            throw new \RuntimeException('EncryptedSuffix is Illegal');
        }
        $enc = (string) ($this->addition['filename_encryption'] ?? 'off');
        $this->fileNameEnc = $enc === '' ? 'off' : $enc;
        $this->fileNameEncoding = (string) ($this->addition['filename_encoding'] ?? 'base64');
        if ($this->fileNameEncoding === '') {
            $this->fileNameEncoding = 'base64';
        }
        $this->dirNameEncrypt = $this->addBool('directory_name_encryption', false);
        $this->remotePath = Path::fixAndClean((string) ($this->addition['remote_path'] ?? '/'));
        $this->thumbnail = $this->addBool('thumbnail', false);
        $this->showHidden = array_key_exists('show_hidden', $this->addition) ? $this->addBool('show_hidden', true) : true;
        $this->cipher = new CryptCipher(
            $this->password,
            $this->salt,
            $this->fileNameEnc,
            $this->dirNameEncrypt,
            $this->fileNameEncoding,
            $this->encryptedSuffix
        );
    }

    private function remoteFull(string $relative): string
    {
        $relative = Path::fixAndClean('/' . ltrim($relative, '/'));
        if ($this->remotePath === '/') {
            return $relative;
        }
        return $relative === '/' ? $this->remotePath : Path::join($this->remotePath, $relative);
    }

    /** @return array{0:string,1:bool} [isFolder, secondTry] */
    private static function guessPath(string $path): array
    {
        if (str_ends_with($path, '/')) {
            return [true, false];
        }
        $lastSlash = strrpos($path, '/');
        $tail = $lastSlash === false ? $path : substr($path, $lastSlash);
        if (!str_contains($tail, '.')) {
            return [true, true];
        }
        return [false, true];
    }

    /** @return array{0:string,1:string} */
    private static function splitDirFile(string $path): array
    {
        $pos = strrpos($path, '/');
        if ($pos === false) {
            return ['', $path];
        }
        if ($pos === 0) {
            return ['/', substr($path, 1)];
        }
        return [substr($path, 0, $pos), substr($path, $pos + 1)];
    }

    private function encryptPath(string $path, bool $isFolder): string
    {
        if ($isFolder) {
            return $this->cipher->encryptDirName($path);
        }
        [$dir, $file] = self::splitDirFile($path);
        $encDir = $dir === '' ? '' : $this->cipher->encryptDirName($dir);
        $encFile = $this->cipher->encryptFileName($file);
        if ($encDir === '') {
            return $encFile;
        }
        return Path::join($encDir, $encFile);
    }

    private function remotePathForFile(string $path): string
    {
        return $this->remoteFull($this->encryptPath(Path::fixAndClean('/' . ltrim($path, '/')), false));
    }

    private function remotePathForDir(string $path): string
    {
        return $this->remoteFull($this->encryptPath(Path::fixAndClean('/' . ltrim($path, '/')), true));
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $remoteDir = $dir === '/' ? $this->remotePath : $this->remotePathForDir($dir);
        $objs = $this->fs()->rawList($remoteDir);
        $out = [];
        foreach ($objs as $obj) {
            $name = $obj->name;
            $size = $obj->size;
            if ($obj->isDir) {
                try {
                    $name = $this->cipher->decryptDirName($name);
                } catch (\Throwable) {
                    continue;
                }
                $size = 0;
            } else {
                try {
                    $size = CryptCipher::decryptedSize($obj->size);
                } catch (\Throwable) {
                    continue;
                }
                try {
                    $name = $this->cipher->decryptFileName($name);
                } catch (\Throwable) {
                    continue;
                }
            }
            if (!$this->showHidden && str_starts_with($name, '.')) {
                continue;
            }
            $o = new Obj();
            $o->name = $name;
            $o->size = $size;
            $o->isDir = $obj->isDir;
            $o->modified = $obj->modified;
            $o->created = $obj->created;
            $o->id = Path::join($remoteDir, $obj->name);
            $o->path = Path::join($dir, $name);
            $o->provider = 'Crypt';
            $o->thumb = $obj->thumb;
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
            $o->id = $this->remotePath;
            $o->provider = 'Crypt';
            return $o;
        }
        [$firstTryIsFolder, $secondTry] = self::guessPath($path);
        $remoteFull = $this->remoteFull($this->encryptPath($path, $firstTryIsFolder));
        $remoteObj = null;
        $lastError = null;
        try {
            $remoteObj = $this->fs()->rawGet($remoteFull);
        } catch (\Throwable $e) {
            $lastError = $e;
            $msg = strtolower($e->getMessage());
            if (str_contains($msg, 'storage not found')) {
                $tryRaw = $this->remoteFull($path);
                try {
                    $remoteObj = $this->fs()->rawGet($tryRaw);
                    $remoteFull = $tryRaw;
                } catch (\Throwable) {
                    throw new \RuntimeException('not support');
                }
            } elseif ($secondTry) {
                $alt = $this->remoteFull($this->encryptPath($path, !$firstTryIsFolder));
                try {
                    $remoteObj = $this->fs()->rawGet($alt);
                    $remoteFull = $alt;
                } catch (\Throwable $e2) {
                    throw $e2;
                }
            } else {
                throw $e;
            }
        }
        if ($remoteObj === null) {
            throw $lastError ?? new \RuntimeException('object not found');
        }
        $size = $remoteObj->size;
        $name = $remoteObj->name;
        if (!$remoteObj->isDir) {
            try {
                $size = CryptCipher::decryptedSize($size);
            } catch (\Throwable) {
                // keep original size
            }
            try {
                $name = $this->cipher->decryptFileName($name);
            } catch (\Throwable) {
                // keep original name
            }
        } else {
            try {
                $name = $this->cipher->decryptDirName($name);
            } catch (\Throwable) {
                // keep original name
            }
        }
        $o = new Obj();
        $o->name = $name;
        $o->size = $size;
        $o->isDir = $remoteObj->isDir;
        $o->modified = $remoteObj->modified;
        $o->created = $remoteObj->created;
        $o->path = $path;
        $o->id = $remoteFull;
        $o->provider = 'Crypt';
        return $o;
    }

    /**
     * Read a byte range from a remote link and emit it.
     *
     * @param array<string,mixed> $link
     */
    private function readLinkRange(array $link, int $start, int $length, callable $emit): void
    {
        if ($length <= 0) {
            return;
        }
        $kind = (string) ($link['kind'] ?? '');
        if ($kind === 'local') {
            $path = (string) ($link['path'] ?? '');
            $fh = @fopen($path, 'rb');
            if ($fh === false) {
                throw new \RuntimeException('failed to open local link');
            }
            try {
                fseek($fh, $start);
                $rem = $length;
                while ($rem > 0 && !feof($fh)) {
                    $chunk = fread($fh, min(65536, $rem));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $emit($chunk);
                    $rem -= strlen($chunk);
                }
            } finally {
                fclose($fh);
            }
            return;
        }
        if ($kind === 'stream') {
            $fn = $link['stream'] ?? null;
            if (!is_callable($fn)) {
                throw new \RuntimeException('invalid stream link');
            }
            $fn($start, $length, $emit);
            return;
        }
        $url = (string) ($link['url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('the remote storage driver need to be enhanced to support encryption');
        }
        $headers = [];
        if (is_array($link['headers'] ?? null)) {
            foreach ($link['headers'] as $k => $v) {
                if (is_int($k)) {
                    $headers[] = (string) $v;
                } elseif (is_scalar($v)) {
                    $headers[] = $k . ': ' . $v;
                }
            }
        }
        $headers[] = 'Range: bytes=' . $start . '-' . ($start + $length - 1);
        $ch = curl_init($url);
        $remaining = $length;
        $error = '';
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($emit, &$remaining, &$error): int {
                $orig = strlen($chunk);
                if ($remaining <= 0) {
                    return $orig;
                }
                $toEmit = strlen($chunk) > $remaining ? substr($chunk, 0, $remaining) : $chunk;
                if ($toEmit !== '') {
                    $emit($toEmit);
                    $remaining -= strlen($toEmit);
                }
                return $orig;
            },
        ]);
        $ok = curl_exec($ch);
        if ($ok === false) {
            $error = curl_error($ch);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($error !== '' || $status >= 400) {
            throw new \RuntimeException('remote range read failed: ' . ($error !== '' ? $error : 'status ' . $status));
        }
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        if ($file->isDir) {
            throw new \RuntimeException('not a file');
        }
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $remoteActual = $file->id !== '' ? $file->id : $this->remotePathForFile($path);
        $res = $this->fs()->rawLink($remoteActual, $args);
        /** @var array<string,mixed> $remoteLink */
        $remoteLink = $res[0];
        $remoteObj = $res[1];
        $remoteSize = (int) ($remoteLink['contentLength'] ?? 0);
        if ($remoteSize <= 0) {
            $remoteSize = $remoteObj->size;
        }
        // If the link returns a contentLength that may be absent, fall back to encrypted-size calculation from plain size.
        $cipher = $this->cipher;
        return [
            'kind' => 'stream',
            'size' => $file->size,
            'stream' => function (int $start, int $length, callable $emit) use ($cipher, $remoteLink, $remoteSize, $file): void {
                if ($length < 0 || $start + $length > $file->size) {
                    $length = $file->size - $start;
                }
                if ($length <= 0) {
                    return;
                }
                $readCipher = function (int $cs, int $cl, callable $cEmit) use ($remoteLink): void {
                    $this->readLinkRange($remoteLink, $cs, $cl, $cEmit);
                };
                $cipher->decryptRange($readCipher, $remoteSize, $start, $length, $emit);
            },
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $encName = $this->cipher->encryptDirName($name);
        $parentRemote = $this->actualRemoteForDir($parentDir);
        $this->fs()->rawMakeDir(Path::join($parentRemote, $encName));
    }

    private function actualRemoteForDir(string $virtualDir): string
    {
        $virtualDir = Path::fixAndClean('/' . ltrim($virtualDir, '/'));
        if ($virtualDir === '/') {
            return $this->remotePath;
        }
        return $this->remotePathForDir($virtualDir);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcObj = $this->get($srcPath);
        $srcActual = $srcObj->id;
        $dstActual = $this->actualRemoteForDir($dstDir);
        $srcName = Path::base(Path::fixAndClean('/' . ltrim($srcPath, '/')));
        $nameToUse = ($newName === '' || $newName === $srcName)
            ? Path::base($srcActual)
            : ($srcObj->isDir ? $this->cipher->encryptDirName($newName) : $this->cipher->encryptFileName($newName));
        $this->fs()->rawMoveTo($srcActual, $dstActual, $nameToUse);
    }

    public function rename(string $path, string $newName): void
    {
        $srcObj = $this->get($path);
        $srcActual = $srcObj->id;
        $encNew = $srcObj->isDir ? $this->cipher->encryptDirName($newName) : $this->cipher->encryptFileName($newName);
        $this->fs()->rawRename($srcActual, $encNew);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcObj = $this->get($srcPath);
        $srcActual = $srcObj->id;
        $dstActual = $this->actualRemoteForDir($dstDir);
        $srcName = Path::base(Path::fixAndClean('/' . ltrim($srcPath, '/')));
        $nameToUse = ($newName === '' || $newName === $srcName)
            ? Path::base($srcActual)
            : ($srcObj->isDir ? $this->cipher->encryptDirName($newName) : $this->cipher->encryptFileName($newName));
        $this->fs()->rawCopyTo($srcActual, $dstActual, $nameToUse);
    }

    public function remove(string $path, bool $isDir): void
    {
        $obj = $this->get($path);
        $this->fs()->rawRemove($obj->id);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $parentActual = $this->actualRemoteForDir($dstDir);
        $encryptedName = $this->cipher->encryptFileName($name);
        $tmp = tempnam(sys_get_temp_dir(), 'olcrypt_');
        if ($tmp === false) {
            throw new \RuntimeException('failed to create temp file');
        }
        try {
            $this->cipher->encryptFile($sourceFile, $tmp);
            $this->fs()->rawPut($parentActual, $encryptedName, $tmp, $mtime);
        } finally {
            @unlink($tmp);
        }
    }

    public function details(): ?array
    {
        try {
            return $this->fs()->rawDetails($this->remotePath);
        } catch (\Throwable) {
            return null;
        }
    }
}
