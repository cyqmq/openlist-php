<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Fs;
use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Port of drivers/chunk: splits large files into numbered part files stored in
 * a chunk folder of another OpenList mount, and presents them as one file.
 */
final class ChunkDriver extends AbstractDriver
{
    private ?Fs $fs = null;
    private string $remotePath = '/';
    private int $partSize = 0;
    private bool $chunkLargeFileOnly = false;
    private string $chunkPrefix = '[openlist_chunk]';
    private string $customExt = '';
    private bool $storeHash = true;
    private bool $showHidden = true;
    private bool $thumbnail = false;

    public static function info(): array
    {
        return self::metaInfo('Chunk');
    }

    public function setFs(Fs $fs): void
    {
        $this->fs = $fs;
    }

    private function fs(): Fs
    {
        if ($this->fs === null) {
            throw new \RuntimeException('chunk driver requires Fs binding');
        }
        return $this->fs;
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->partSize = $this->addInt('part_size', 0);
        if ($this->partSize <= 0) {
            throw new \RuntimeException('part size must be positive');
        }
        $prefix = $this->addStr('chunk_prefix', '[openlist_chunk]');
        if ($prefix === '') {
            throw new \RuntimeException('chunk folder prefix must not be empty');
        }
        $this->chunkPrefix = $prefix;
        $this->remotePath = Path::fixAndClean($this->addStr('remote_path', '/'));
        $this->customExt = $this->addStr('custom_ext', '');
        $this->storeHash = $this->addBool('store_hash', true);
        $this->chunkLargeFileOnly = $this->addBool('chunk_large_file_only', false);
        $this->showHidden = $this->addBool('show_hidden', true);
        $this->thumbnail = $this->addBool('thumbnail', false);
    }

    private function mountPath(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($this->remotePath === '/') {
            return $path;
        }
        return $path === '/' ? $this->remotePath : Path::join($this->remotePath, $path);
    }

    private function partName(int $idx): string
    {
        return $idx . $this->customExt;
    }

    /**
     * @param array<int,Obj> $chunkObjs
     * @return array{totalSize:int,chunkSizes:array<int,int>,hashInfo:array<string,string>,first:?Obj}
     */
    private function parseChunkObjects(array $chunkObjs): array
    {
        $totalSize = 0;
        $chunkSizes = [-1];
        $hashInfo = [];
        $first = null;
        foreach ($chunkObjs as $o) {
            if ($o->isDir) {
                continue;
            }
            $name = $o->name;
            if (str_starts_with($name, 'hash_')) {
                $after = substr($name, 5);
                if ($this->customExt !== '' && str_ends_with($after, $this->customExt)) {
                    $after = substr($after, 0, -strlen($this->customExt));
                }
                $cut = strpos($after, '_');
                if ($cut !== false) {
                    $hn = substr($after, 0, $cut);
                    $value = substr($after, $cut + 1);
                    if ($hn !== '' && $value !== '') {
                        $hashInfo[strtolower($hn)] = $value;
                    }
                }
                continue;
            }
            $numPart = $name;
            if ($this->customExt !== '' && str_ends_with($numPart, $this->customExt)) {
                $numPart = substr($numPart, 0, -strlen($this->customExt));
            }
            if ($numPart === '' || !ctype_digit($numPart)) {
                continue;
            }
            $idx = (int) $numPart;
            $totalSize += $o->size;
            if (count($chunkSizes) > $idx) {
                if ($idx === 0) {
                    $first = $o;
                }
                $chunkSizes[$idx] = $o->size;
            } elseif (count($chunkSizes) === $idx) {
                $chunkSizes[] = $o->size;
            } else {
                $new = array_fill(0, $idx + 1, 0);
                foreach ($chunkSizes as $i => $v) {
                    $new[$i] = $v;
                }
                $chunkSizes = $new;
                $chunkSizes[$idx] = $o->size;
            }
        }
        return ['totalSize' => $totalSize, 'chunkSizes' => $chunkSizes, 'hashInfo' => $hashInfo, 'first' => $first];
    }

    private function isIncomplete(array $chunkSizes): bool
    {
        if (($chunkSizes[0] ?? -1) === -1) {
            return true;
        }
        $len = count($chunkSizes);
        for ($i = 1; $i < $len - 1; $i++) {
            if (($chunkSizes[$i] ?? 0) === 0) {
                return true;
            }
        }
        return false;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $actual = $this->mountPath($path);
        $fs = $this->fs();
        try {
            $remoteObj = $fs->rawGet($actual);
            if ($path === '/' || $remoteObj->isDir) {
                $o = new Obj();
                $o->name = $path === '/' ? 'root' : $remoteObj->name;
                $o->isDir = true;
                $o->modified = $remoteObj->modified;
                $o->created = $remoteObj->created;
                $o->size = 0;
                $o->path = $path;
                $o->id = $remoteObj->id;
                $o->provider = 'Chunk';
                return $o;
            }
            $o = new Obj();
            $o->name = $remoteObj->name;
            $o->size = $remoteObj->size;
            $o->modified = $remoteObj->modified;
            $o->created = $remoteObj->created;
            $o->isDir = false;
            $o->hashInfo = $remoteObj->hashInfo;
            $o->thumb = $remoteObj->thumb;
            $o->id = $remoteObj->id;
            $o->path = $path;
            $o->provider = 'Chunk';
            return $o;
        } catch (\Throwable) {
            if ($path === '/') {
                throw new \RuntimeException('object not found');
            }
        }
        $reqDir = Path::dir($path);
        $name = Path::base($path);
        $chunkName = $this->chunkPrefix . $name;
        $chunkRemote = Path::join($this->mountPath($reqDir), $chunkName);
        try {
            $chunkObjs = $fs->rawList($chunkRemote);
        } catch (\Throwable) {
            throw new \RuntimeException('object not found');
        }
        $info = $this->parseChunkObjects($chunkObjs);
        if ($this->isIncomplete($info['chunkSizes']) || $info['first'] === null) {
            $o = new Obj();
            $o->name = $chunkName;
            $o->isDir = true;
            $o->size = 0;
            $o->modified = (int) ($this->storage['modified_ts'] ?? 0);
            $o->created = $o->modified;
            $o->path = Path::join($reqDir, $chunkName);
            $o->provider = 'Chunk';
            return $o;
        }
        $first = $info['first'];
        $o = new Obj();
        $o->id = '__chunk__';
        $o->name = $name;
        $o->size = $info['totalSize'];
        $o->modified = $first->modified;
        $o->created = $first->created;
        $o->isDir = false;
        $o->hashInfo = $info['hashInfo'];
        $o->path = $path;
        $o->provider = 'Chunk';
        return $o;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $fs = $this->fs();
        $remoteDir = $this->mountPath($dir);
        $remoteObjs = $fs->rawList($remoteDir);
        $out = [];
        foreach ($remoteObjs as $obj) {
            $rawName = $obj->name;
            if ($obj->isDir && str_starts_with($rawName, $this->chunkPrefix)) {
                $name = substr($rawName, strlen($this->chunkPrefix));
                try {
                    $chunkObjs = $fs->rawList(Path::join($remoteDir, $rawName));
                } catch (\Throwable) {
                    $chunkObjs = [];
                }
                $info = $this->parseChunkObjects($chunkObjs);
                if ($this->isIncomplete($info['chunkSizes']) || $info['first'] === null) {
                    $o = new Obj();
                    $o->name = $rawName;
                    $o->isDir = true;
                    $o->size = $obj->size;
                    $o->modified = $obj->modified;
                    $o->created = $obj->created;
                    $o->path = Path::join($dir, $rawName);
                    $o->provider = 'Chunk';
                    $out[] = $o;
                    continue;
                }
                $first = $info['first'];
                $o = new Obj();
                $o->id = '__chunk__';
                $o->name = $name;
                $o->size = $info['totalSize'];
                $o->modified = $first->modified;
                $o->created = $first->created;
                $o->isDir = false;
                $o->hashInfo = $info['hashInfo'];
                $o->path = Path::join($dir, $name);
                $o->provider = 'Chunk';
                $out[] = $o;
                continue;
            }
            if (!$this->showHidden && str_starts_with($rawName, '.')) {
                continue;
            }
            $o = new Obj();
            $o->id = $obj->id;
            $o->name = $rawName;
            $o->size = $obj->size;
            $o->modified = $obj->modified;
            $o->created = $obj->created;
            $o->isDir = $obj->isDir;
            $o->hashInfo = $obj->hashInfo;
            $o->thumb = $obj->thumb;
            $o->path = Path::join($dir, $rawName);
            $o->provider = 'Chunk';
            $out[] = $o;
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $link
     */
    private function readLinkRange(array $link, int $start, int $length, callable $emit): void
    {
        if ($length <= 0) {
            return;
        }
        $kind = (string) ($link['kind'] ?? '');
        if ($kind === 'local') {
            $file = (string) ($link['path'] ?? '');
            $fh = @fopen($file, 'rb');
            if ($fh === false) {
                throw new \RuntimeException('failed to open local link: ' . $file);
            }
            try {
                if (fseek($fh, $start) !== 0) {
                    throw new \RuntimeException('failed to seek local link');
                }
                $remaining = $length;
                while ($remaining > 0 && !feof($fh)) {
                    $chunk = fread($fh, min(65536, $remaining));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $emit($chunk);
                    $remaining -= strlen($chunk);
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
            throw new \RuntimeException('unsupported link kind for chunk part: ' . $kind);
        }
        $headers = [];
        if (is_array($link['headers'] ?? null)) {
            foreach ($link['headers'] as $k => $v) {
                if (is_int($k)) {
                    $headers[] = (string) $v;
                } else {
                    $headers[] = $k . ': ' . $v;
                }
            }
        }
        $headers[] = 'Range: bytes=' . $start . '-' . ($start + $length - 1);
        $ch = curl_init($url);
        $remaining = $length;
        $failed = '';
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($emit, &$remaining, &$failed): int {
                $originalLen = strlen($chunk);
                if ($remaining <= 0) {
                    return $originalLen;
                }
                $toEmit = strlen($chunk) > $remaining ? substr($chunk, 0, $remaining) : $chunk;
                if ($toEmit !== '') {
                    $emit($toEmit);
                    $remaining -= strlen($toEmit);
                }
                return $originalLen;
            },
        ]);
        $ok = curl_exec($ch);
        if ($ok === false) {
            $failed = curl_error($ch);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($failed !== '' || ($status >= 400)) {
            throw new \RuntimeException('chunk part download failed: ' . ($failed !== '' ? $failed : 'status ' . $status));
        }
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $fs = $this->fs();
        $actual = $this->mountPath($path);
        if ($file->id !== '__chunk__') {
            $res = $fs->rawLink($actual, $args);
            return $res[0];
        }
        $reqDir = Path::dir($path);
        $name = Path::base($path);
        $chunkName = $this->chunkPrefix . $name;
        $chunkRemote = Path::join($this->mountPath($reqDir), $chunkName);
        $chunkObjs = $fs->rawList($chunkRemote);
        $info = $this->parseChunkObjects($chunkObjs);
        $chunkSizes = $info['chunkSizes'];
        if ($this->isIncomplete($chunkSizes)) {
            if (($chunkSizes[0] ?? -1) === -1) {
                throw new \RuntimeException('chunk part[0] are missing');
            }
            $len = count($chunkSizes);
            for ($i = 1; $i < $len - 1; $i++) {
                if (($chunkSizes[$i] ?? 0) === 0) {
                    throw new \RuntimeException('chunk part[' . $i . '] are missing');
                }
            }
            throw new \RuntimeException('chunk parts are incomplete');
        }
        $totalSize = $info['totalSize'];
        $prefix = $this->chunkPrefix;
        $customExt = $this->customExt;
        return [
            'kind' => 'stream',
            'size' => $totalSize,
            'stream' => function (int $start, int $length, callable $emit) use ($path, $chunkRemote, $chunkSizes, $totalSize, $args, $prefix, $customExt, $fs): void {
                if ($length < 0 || $start + $length > $totalSize) {
                    $length = $totalSize - $start;
                }
                if ($length <= 0) {
                    return;
                }
                $end = $start + $length;
                $fileOffset = 0;
                foreach ($chunkSizes as $idx => $chunkSize) {
                    $chunkSize = (int) $chunkSize;
                    if ($chunkSize <= 0) {
                        continue;
                    }
                    $partStart = $fileOffset;
                    $partEnd = $fileOffset + $chunkSize;
                    $fileOffset = $partEnd;
                    if ($partEnd <= $start || $partStart >= $end) {
                        continue;
                    }
                    $overlapStart = max($start, $partStart);
                    $overlapEnd = min($end, $partEnd);
                    if ($overlapStart >= $overlapEnd) {
                        continue;
                    }
                    $partName = $idx . $customExt;
                    $res = $fs->rawLink(Path::join($chunkRemote, $partName), $args);
                    $partLink = $res[0];
                    $partObj = $res[1];
                    if ($partObj->size > 0 && $partObj->size !== $chunkSize) {
                        throw new \RuntimeException('chunk part[' . $idx . '] size not match');
                    }
                    $this->readLinkRange($partLink, $overlapStart - $partStart, $overlapEnd - $overlapStart, $emit);
                }
            },
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $target = $this->mountPath(Path::join($parentDir, $name));
        $this->fs()->rawMakeDir($target);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $fs = $this->fs();
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $name = $newName !== '' ? $newName : Path::base($srcPath);
        $srcObj = $this->get($srcPath);
        $dstRemoteDir = $this->mountPath($dstDir);
        if ($srcObj->id === '__chunk__') {
            $srcRemote = Path::join($this->mountPath(Path::dir($srcPath)), $this->chunkPrefix . Path::base($srcPath));
            $fs->rawMoveTo($srcRemote, $dstRemoteDir, $this->chunkPrefix . $name);
        } else {
            $fs->rawMoveTo($this->mountPath($srcPath), $dstRemoteDir, $name);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $fs = $this->fs();
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $srcObj = $this->get($path);
        if ($srcObj->id === '__chunk__') {
            $srcRemote = Path::join($this->mountPath(Path::dir($path)), $this->chunkPrefix . Path::base($path));
            $fs->rawRename($srcRemote, $this->chunkPrefix . $newName);
        } else {
            $fs->rawRename($this->mountPath($path), $newName);
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $fs = $this->fs();
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $name = $newName !== '' ? $newName : Path::base($srcPath);
        $srcObj = $this->get($srcPath);
        $dstRemoteDir = $this->mountPath($dstDir);
        if ($srcObj->id === '__chunk__') {
            $srcRemote = Path::join($this->mountPath(Path::dir($srcPath)), $this->chunkPrefix . Path::base($srcPath));
            $fs->rawCopyTo($srcRemote, $dstRemoteDir, $this->chunkPrefix . $name);
        } else {
            $fs->rawCopyTo($this->mountPath($srcPath), $dstRemoteDir, $name);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $fs = $this->fs();
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $actual = $this->mountPath($path);
        if (!$isDir) {
            if (!$fs->rawExists($actual)) {
                $chunkRemote = Path::join($this->mountPath(Path::dir($path)), $this->chunkPrefix . Path::base($path));
                $fs->rawRemove($chunkRemote);
                return;
            }
        }
        $fs->rawRemove($actual);
    }

    private static function copyBytes($src, $dst, int $bytes): void
    {
        $remaining = $bytes;
        while ($remaining > 0) {
            $chunk = fread($src, min(65536, $remaining));
            if ($chunk === false || $chunk === '') {
                break;
            }
            fwrite($dst, $chunk);
            $remaining -= strlen($chunk);
        }
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $fs = $this->fs();
        $size = (int) @filesize($sourceFile);
        $remoteBaseDir = $this->mountPath($dstDir);
        if (($this->thumbnail && $dstDir === '/.thumbnails') || ($this->chunkLargeFileOnly && $size <= $this->partSize)) {
            $fs->rawPut($remoteBaseDir, $name, $sourceFile, $mtime);
            return;
        }
        $chunkName = $this->chunkPrefix . $name;
        $chunkRemote = Path::join($remoteBaseDir, $chunkName);
        if ($fs->rawExists($chunkRemote)) {
            try {
                $fs->rawRemove($chunkRemote);
            } catch (\Throwable) {
            }
        }
        $fs->rawMakeDir($chunkRemote);
        $tmpFiles = [];
        try {
            if ($this->storeHash) {
                $hashes = ['md5' => hash_file('md5', $sourceFile), 'sha1' => hash_file('sha1', $sourceFile), 'sha256' => hash_file('sha256', $sourceFile)];
                foreach ($hashes as $algo => $value) {
                    $tmp = tempnam(sys_get_temp_dir(), 'olchunk_');
                    if ($tmp === false) {
                        throw new \RuntimeException('failed to create temp file');
                    }
                    $tmpFiles[] = $tmp;
                    file_put_contents($tmp, "\0");
                    $hashName = 'hash_' . $algo . '_' . $value . $this->customExt;
                    $fs->rawPut($chunkRemote, $hashName, $tmp, $mtime);
                }
            }
            $src = @fopen($sourceFile, 'rb');
            if ($src === false) {
                throw new \RuntimeException('failed to open upload file');
            }
            try {
                $fullPartCount = intdiv($size, $this->partSize);
                $tailSize = $size % $this->partSize;
                if ($tailSize === 0 && $fullPartCount > 0) {
                    $fullPartCount--;
                    $tailSize = $this->partSize;
                }
                for ($idx = 0; $idx < $fullPartCount; $idx++) {
                    $tmp = tempnam(sys_get_temp_dir(), 'olchunk_');
                    if ($tmp === false) {
                        throw new \RuntimeException('failed to create temp file');
                    }
                    $tmpFiles[] = $tmp;
                    $out = fopen($tmp, 'wb');
                    if ($out === false) {
                        throw new \RuntimeException('failed to open temp file');
                    }
                    self::copyBytes($src, $out, $this->partSize);
                    fclose($out);
                    $fs->rawPut($chunkRemote, $this->partName($idx), $tmp, $mtime);
                }
                $tmp = tempnam(sys_get_temp_dir(), 'olchunk_');
                if ($tmp === false) {
                    throw new \RuntimeException('failed to create temp file');
                }
                $tmpFiles[] = $tmp;
                $out = fopen($tmp, 'wb');
                if ($out === false) {
                    throw new \RuntimeException('failed to open temp file');
                }
                self::copyBytes($src, $out, $tailSize);
                fclose($out);
                $fs->rawPut($chunkRemote, $this->partName($fullPartCount), $tmp, $mtime);
            } finally {
                fclose($src);
            }
        } catch (\Throwable $e) {
            try {
                $fs->rawRemove($chunkRemote);
            } catch (\Throwable) {
            }
            throw $e;
        } finally {
            foreach ($tmpFiles as $tmp) {
                @unlink($tmp);
            }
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
