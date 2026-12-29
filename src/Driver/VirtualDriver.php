<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/virtual: generates random virtual files/folders for demos
 * and UI testing. Nothing is persisted.
 */
final class VirtualDriver extends AbstractDriver
{
    private int $numFile = 30;
    private int $numFolder = 30;
    private int $maxFileSize = 1073741824;
    private int $minFileSize = 1048576;
    /** @var array<string,array<string,Obj>> */
    private array $generated = [];

    public static function info(): array
    {
        return self::metaInfo('Virtual');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->numFile = max(0, $this->addInt('num_file', 30));
        $this->numFolder = max(0, $this->addInt('num_folder', 30));
        $this->maxFileSize = max(1, $this->addInt('max_file_size', 1073741824));
        $this->minFileSize = max(0, $this->addInt('min_file_size', 1048576));
        if ($this->minFileSize > $this->maxFileSize) {
            [$this->minFileSize, $this->maxFileSize] = [$this->maxFileSize, $this->minFileSize];
        }
    }

    private function genName(string $dir, bool $isDir, int $i): string
    {
        $h = hash('sha256', $dir . '|' . ($isDir ? 'd' : 'f') . '|' . $i, true);
        return substr(preg_replace('/[^A-Za-z0-9]/', '', base64_encode($h)) ?? '', 0, 10);
    }

    private function genSize(string $dir, string $name): int
    {
        $h = hash('sha256', $dir . '|size|' . $name, true);
        $n = unpack('N', substr($h, 0, 4))[1];
        $span = $this->maxFileSize - $this->minFileSize + 1;
        return $this->minFileSize + ($span > 0 ? $n % $span : 0);
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean($dir);
        $now = time();
        $out = [];
        $used = [];
        for ($i = 0; $i < $this->numFile; $i++) {
            $name = $this->genName($dir, false, $i);
            while (isset($used[$name])) {
                $name = substr($name, 0, 9) . chr(65 + ($i % 26));
            }
            $used[$name] = true;
            $obj = Obj::file($name, $this->genSize($dir, $name), $now, $now);
            $out[] = $obj;
        }
        for ($i = 0; $i < $this->numFolder; $i++) {
            $name = $this->genName($dir, true, $i);
            while (isset($used[$name])) {
                $name = substr($name, 0, 9) . chr(65 + ($i % 26));
            }
            $used[$name] = true;
            $obj = Obj::dir($name, $now, $now);
            $out[] = $obj;
        }
        $map = [];
        foreach ($out as $o) {
            $map[$o->name] = $o;
        }
        $this->generated[$dir] = $map;
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean($path);
        if ($path === '/') {
            return Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        if (!isset($this->generated[$parent])) {
            $this->list($parent);
        }
        if (isset($this->generated[$parent][$name])) {
            return $this->generated[$parent][$name];
        }
        throw new \RuntimeException('object not found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $size = max(0, $file->size);
        return [
            'kind' => 'stream',
            'size' => $size,
            'contentType' => 'application/octet-stream',
            'stream' => static function (int $start, int $length, callable $emit): void {
                $remaining = $length;
                while ($remaining > 0) {
                    $n = min(65536, $remaining);
                    $emit(random_bytes($n));
                    $remaining -= $n;
                }
            },
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        // Virtual objects are not persisted; upstream succeeds as a no-op.
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        // No-op like upstream.
    }

    public function remove(string $path, bool $isDir): void
    {
        // No-op like upstream.
    }

    public function rename(string $path, string $newName): void
    {
        // No-op like upstream.
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        // No-op like upstream.
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        // No-op like upstream.
    }
}
