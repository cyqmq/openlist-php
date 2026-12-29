<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Port of drivers/local.
 *
 * Storage addition example:
 *   {"root_folder_path": "/srv/data", "show_hidden": true, "mkdir_perm": "777"}
 */
final class LocalDriver extends AbstractDriver
{
    private string $root = '';
    private bool $showHidden = true;
    private string $recycleBinPath = '';
    private int $mkdirPerm = 0777;

    public static function info(): array
    {
        return self::makeInfo('Local', [
            'local_sort' => true,
            'only_proxy' => true,
            'no_cache' => true,
            'default_root' => '/',
        ], [
            ['name' => 'root_folder_path', 'type' => 'string', 'default' => '/', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'directory_size', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => 'This might impact host performance'],
            ['name' => 'thumbnail', 'type' => 'bool', 'default' => '', 'options' => '', 'required' => true, 'help' => 'enable thumbnail'],
            ['name' => 'pdf_thumbnail', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => 'Generate PDF first-page thumbnails with Quick Look on macOS'],
            ['name' => 'thumb_cache_folder', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'thumb_concurrency', 'type' => 'string', 'default' => '16', 'options' => '', 'required' => false, 'help' => 'Number of concurrent thumbnail generation goroutines. This controls how many thumbnails can be generated in parallel.'],
            ['name' => 'video_thumb_pos', 'type' => 'string', 'default' => '20%', 'options' => '', 'required' => false, 'help' => "The position of the video thumbnail. If the value is a number (integer ot floating point), it represents the time in seconds. If the value ends with '%', it represents the percentage of the video duration."],
            ['name' => 'show_hidden', 'type' => 'bool', 'default' => 'true', 'options' => '', 'required' => false, 'help' => 'show hidden directories and files'],
            ['name' => 'mkdir_perm', 'type' => 'string', 'default' => '777', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'recycle_bin_path', 'type' => 'string', 'default' => 'delete permanently', 'options' => '', 'required' => false, 'help' => "path to recycle bin, delete permanently if empty or keep 'delete permanently'"],
        ]);
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $root = (string) ($this->addition['root_folder_path'] ?? '/');
        if ($root === '') {
            $root = '/';
        }
        $root = str_replace('\\', '/', $root);
        if (!str_starts_with($root, '/') && !preg_match('#^[A-Za-z]:/#', $root)) {
            // Relative paths are resolved against the process working directory, like upstream.
            $root = str_replace('\\', '/', (string) getcwd()) . '/' . $root;
        }
        if (strlen($root) > 1) {
            $root = rtrim($root, '/');
            if (preg_match('#^[A-Za-z]:$#', $root)) {
                $root .= '/';
            }
        }
        if (!is_dir($root)) {
            throw new \RuntimeException('root folder ' . $root . ' not exists');
        }
        $this->root = $root;
        $this->showHidden = array_key_exists('show_hidden', $this->addition)
            ? self::toBool($this->addition['show_hidden'])
            : true;
        $recycle = (string) ($this->addition['recycle_bin_path'] ?? '');
        $this->recycleBinPath = ($recycle === 'delete permanently') ? '' : $recycle;
        $perm = (string) ($this->addition['mkdir_perm'] ?? '777');
        if ($perm !== '') {
            $parsed = @octdec($perm);
            if ($parsed > 0) {
                $this->mkdirPerm = (int) $parsed;
            }
        }
    }

    private static function toBool(mixed $v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    public function providerName(): string
    {
        return 'Local';
    }

    /** Convert storage-internal path to a host path. */
    public function fullPath(string $path): string
    {
        $path = Path::fixAndClean('/' . $path);
        if ($this->root === '/') {
            return $path;
        }
        // rtrim yields "C:" for drive roots; concatenating "/a" gives "C:/a".
        $base = rtrim($this->root, '/');
        return $path === '/' ? $this->root : $base . $path;
    }

    public function list(string $dir): array
    {
        $full = $this->fullPath($dir);
        if (!is_dir($full)) {
            throw new \RuntimeException('not a folder');
        }
        $entries = @scandir($full);
        if ($entries === false) {
            throw new \RuntimeException('failed to read dir: ' . $full);
        }
        $out = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!$this->showHidden && str_starts_with($entry, '.')) {
                continue;
            }
            $obj = $this->statToObj($full . '/' . $entry, $entry, Path::join($dir, $entry));
            if ($obj !== null) {
                $out[] = $obj;
            }
        }
        return $out;
    }

    private function statToObj(string $full, string $name, string $actual): ?Obj
    {
        $stat = @stat($full);
        if ($stat === false) {
            // broken symlink etc.
            return null;
        }
        $isDir = is_dir($full);
        $obj = new Obj();
        $obj->name = $name;
        $obj->isDir = $isDir;
        $obj->size = $isDir ? 0 : (int) $stat['size'];
        $obj->modified = (int) $stat['mtime'];
        // On Windows ctime is the creation time; on Unix it is inode change time.
        $obj->created = (int) ($stat['ctime'] ?? $stat['mtime']);
        $obj->path = $actual;
        $obj->id = $actual;
        $obj->provider = 'Local';
        return $obj;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . $path);
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->path = '/';
            $obj->id = '/';
            $obj->provider = 'Local';
            $obj->details = $this->details();
            return $obj;
        }
        $full = $this->fullPath($path);
        if (!file_exists($full) && !is_link($full)) {
            throw new \RuntimeException('object not found');
        }
        $obj = $this->statToObj($full, Path::base($path), $path);
        if ($obj === null) {
            throw new \RuntimeException('object not found');
        }
        return $obj;
    }

    public function exists(string $path): bool
    {
        return file_exists($this->fullPath($path));
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $full = $this->fullPath($path);
        if (!is_file($full)) {
            throw new \RuntimeException('object not found');
        }
        return [
            'kind' => 'local',
            'path' => $full,
            'contentLength' => (int) filesize($full),
            'headers' => [],
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $full = $this->fullPath(Path::join($parentDir, $name));
        if (is_dir($full)) {
            return;
        }
        if (!@mkdir($full, $this->mkdirPerm, true) && !is_dir($full)) {
            throw new \RuntimeException('failed to create dir: ' . $full);
        }
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $full = $this->fullPath(Path::join($dstDir, $name));
        if (!is_dir(dirname($full))) {
            @mkdir(dirname($full), $this->mkdirPerm, true);
        }
        if (!@copy($sourceFile, $full)) {
            throw new \RuntimeException('failed to write file: ' . $full);
        }
        @touch($full, $mtime > 0 ? $mtime : time());
    }

    public function remove(string $path, bool $isDir): void
    {
        $full = $this->fullPath($path);
        if (!file_exists($full) && !is_link($full)) {
            throw new \RuntimeException('object not found');
        }
        if ($this->recycleBinPath !== '') {
            if ($this->recycle($path, $full)) {
                return;
            }
        }
        $this->deletePath($full);
    }

    private function recycle(string $actualPath, string $full): bool
    {
        $recycleRoot = rtrim(str_replace('\\', '/', $this->recycleBinPath), '/');
        if ($recycleRoot === '') {
            return false;
        }
        if (!is_dir($recycleRoot) && !@mkdir($recycleRoot, 0777, true) && !is_dir($recycleRoot)) {
            return false;
        }
        $parent = Path::dir($actualPath);
        $targetDir = $recycleRoot . ($parent === '/' ? '' : $parent);
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            return false;
        }
        $target = $targetDir . '/' . Path::base($actualPath);
        if (file_exists($target)) {
            $target .= '_' . date('YmdHis');
        }
        if (@rename($full, $target)) {
            return true;
        }
        // cross-device fallback
        try {
            $this->copyRecursive($full, $target);
            $this->deletePath($full);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function deletePath(string $full): void
    {
        if (is_link($full) || is_file($full)) {
            if (!@unlink($full)) {
                throw new \RuntimeException('failed to remove: ' . $full);
            }
            return;
        }
        if (!is_dir($full)) {
            throw new \RuntimeException('object not found');
        }
        $entries = @scandir($full);
        if ($entries === false) {
            throw new \RuntimeException('failed to read dir: ' . $full);
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->deletePath($full . '/' . $entry);
        }
        if (!@rmdir($full)) {
            throw new \RuntimeException('failed to remove dir: ' . $full);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $full = $this->fullPath($path);
        $dst = dirname($full) . '/' . $newName;
        if (!@rename($full, $dst)) {
            throw new \RuntimeException('failed to rename');
        }
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        if (Path::isSubPath($srcPath, Path::join($dstDir, $newName))) {
            throw new \RuntimeException('the destination folder is a subfolder of the source folder');
        }
        $src = $this->fullPath($srcPath);
        $dst = $this->fullPath(Path::join($dstDir, $newName));
        if (@rename($src, $dst)) {
            return;
        }
        // cross-device fallback: copy then delete
        $this->copyRecursive($src, $dst);
        $this->deletePath($src);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        if (Path::isSubPath($srcPath, Path::join($dstDir, $newName))) {
            throw new \RuntimeException('the destination folder is a subfolder of the source folder');
        }
        $src = $this->fullPath($srcPath);
        $dst = $this->fullPath(Path::join($dstDir, $newName));
        $this->copyRecursive($src, $dst);
    }

    private function copyRecursive(string $src, string $dst): void
    {
        if (is_link($src)) {
            $target = @readlink($src);
            if ($target !== false && @symlink($target, $dst)) {
                return;
            }
            if (is_dir($src)) {
                $this->copyDir($src, $dst);
                return;
            }
            if (!@copy($src, $dst)) {
                throw new \RuntimeException('failed to copy symlink target: ' . $src);
            }
            return;
        }
        if (is_dir($src)) {
            $this->copyDir($src, $dst);
            return;
        }
        if (!is_file($src)) {
            throw new \RuntimeException('object not found: ' . $src);
        }
        $dir = dirname($dst);
        if (!is_dir($dir)) {
            @mkdir($dir, $this->mkdirPerm, true);
        }
        if (!@copy($src, $dst)) {
            throw new \RuntimeException('failed to copy file: ' . $src);
        }
        @touch($dst, (int) @filemtime($src));
    }

    private function copyDir(string $src, string $dst): void
    {
        if (!is_dir($dst) && !@mkdir($dst, $this->mkdirPerm, true) && !is_dir($dst)) {
            throw new \RuntimeException('failed to create dir: ' . $dst);
        }
        $entries = @scandir($src);
        if ($entries === false) {
            throw new \RuntimeException('failed to read dir: ' . $src);
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->copyRecursive($src . '/' . $entry, $dst . '/' . $entry);
        }
    }

    public function details(): ?array
    {
        $total = @disk_total_space($this->root);
        $free = @disk_free_space($this->root);
        if ($total === false || $free === false) {
            return null;
        }
        $total = (int) $total;
        $free = (int) $free;
        return [
            'total_space' => $total,
            'used_space' => max(0, $total - $free),
            'free_space' => $free,
        ];
    }
}
