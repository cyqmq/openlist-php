<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;

/**
 * Storage driver contract. Method parameters are storage-internal paths
 * ("/" is the root of the storage), mirroring the Go driver interfaces.
 *
 * Read methods (list/get/link/exists) are mandatory. Write methods are
 * optional and signal "not implemented" via DriverNotImplementedException.
 */
interface DriverInterface
{
    /**
     * Static metadata used by the admin UI (driver list/info endpoints).
     *
     * @return array{name:string, config:array<string,mixed>, additional:array<int,array<string,mixed>>}
     */
    public static function info(): array;

    /** @param array<string,mixed> $storage normalized storage row */
    public function init(array $storage): void;

    /** @return array<string,mixed> */
    public function storage(): array;

    /** @return array<int,Obj> */
    public function list(string $dir): array;

    /** @throws \RuntimeException when the object does not exist */
    public function get(string $path): Obj;

    public function exists(string $path): bool;

    /**
     * Resolve a download link.
     *
     * @param array<string,mixed> $args
     * @return array{kind:string, path?:string, url?:string, headers?:array<string,string>, contentLength?:int}
     *         kind is one of "local" (path on disk), "redirect"/"remote" (url)
     */
    public function link(string $path, Obj $file, array $args = []): array;

    public function makeDir(string $parentDir, string $name): void;

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void;

    public function remove(string $path, bool $isDir): void;

    public function rename(string $path, string $newName): void;

    public function move(string $srcPath, string $dstDir, string $newName): void;

    public function copy(string $srcPath, string $dstDir, string $newName): void;

    /** @return array{total_space:int,used_space:int,free_space:int}|null */
    public function details(): ?array;
}
