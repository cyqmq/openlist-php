<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\App;
use OpenList\Http\ApiException;
use OpenList\Support\ExternalArchive;
use OpenList\Support\Path;

/**
 * Archive preview / extraction / decompression for the PHP port.
 * Supports zip (ext-zip), tar / tar.gz / tgz (PharData), and rar / 7z via
 * external unrar/7z CLI tools (OPENLIST_UNRAR / OPENLIST_7Z or PATH).
 */
final class ArchiveService
{
    public const EXTENSIONS = ['zip', 'tar', 'tar.gz', 'tgz', 'rar', '7z'];

    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    public static function isArchiveName(string $name): bool
    {
        $lower = strtolower($name);
        foreach (self::EXTENSIONS as $ext) {
            if (str_ends_with($lower, '.' . $ext)) {
                return true;
            }
        }
        return false;
    }

    private static function kind(string $virtualPath): string
    {
        $lower = strtolower($virtualPath);
        if (str_ends_with($lower, '.zip')) {
            return 'zip';
        }
        if (str_ends_with($lower, '.tar') || str_ends_with($lower, '.tar.gz') || str_ends_with($lower, '.tgz')) {
            return 'tar';
        }
        if (str_ends_with($lower, '.rar')) {
            return 'rar';
        }
        if (str_ends_with($lower, '.7z')) {
            return '7z';
        }
        throw new \RuntimeException('unsupported archive format');
    }

    /**
     * Make sure the archive is available as a local file.
     *
     * @return array{0:string,1:bool} local path and whether it is a temporary copy
     */
    private function materialize(string $virtualPath): array
    {
        [$link] = $this->app->fs->rawLink($virtualPath, ['type' => '']);
        if (($link['kind'] ?? '') === 'local' && isset($link['path']) && is_file((string) $link['path'])) {
            return [(string) $link['path'], false];
        }
        $url = (string) ($link['url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('failed to get archive link');
        }
        $tmp = tempnam($this->app->config->tempDir, 'olphp_arc_');
        if ($tmp === false) {
            throw new \RuntimeException('failed to create temp file');
        }
        $out = fopen($tmp, 'wb');
        $ch = curl_init($url);
        $headers = [];
        foreach ((array) ($link['headers'] ?? []) as $k => $v) {
            $headers[] = $k . ': ' . $v;
        }
        curl_setopt_array($ch, [
            CURLOPT_FILE => $out, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 0, CURLOPT_HTTPHEADER => $headers,
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($out);
        if ($ok === false || $status >= 400) {
            @unlink($tmp);
            throw new \RuntimeException('failed to download archive: ' . ($err !== '' ? $err : 'status ' . $status));
        }
        return [$tmp, true];
    }

    /**
     * @return array<int,array{path:string,size:int,modified:int,is_dir:bool,index:int}>
     */
    public function readEntries(string $virtualPath, string $archivePass = ''): array
    {
        [$local, $cleanup] = $this->materialize($virtualPath);
        try {
            return $this->readEntriesFromLocal(self::kind($virtualPath), $local, $archivePass);
        } finally {
            if ($cleanup) {
                @unlink($local);
            }
        }
    }

    /**
     * @return array<int,array{path:string,size:int,modified:int,is_dir:bool,index:int}>
     */
    private function readEntriesFromLocal(string $kind, string $local, string $archivePass = ''): array
    {
        if ($kind === 'zip') {
            return $this->readZip($local, $archivePass);
        }
        if ($kind === 'tar') {
            return $this->readTar($local);
        }
        return $this->readExternal($kind, $local, $archivePass);
    }

    /**
     * @return array<int,array{path:string,size:int,modified:int,is_dir:bool,index:int}>
     */
    private function readExternal(string $kind, string $local, string $pass): array
    {
        $entries = ExternalArchive::listEntries($kind, $local, $pass);
        // Like zip, validate password/encryption by reading the first file entry.
        foreach ($entries as $e) {
            if (!$e['is_dir']) {
                ExternalArchive::extractEntry($kind, $local, (string) $e['path'], $pass);
                break;
            }
        }
        return $entries;
    }

    /** @return array<int,array{path:string,size:int,modified:int,is_dir:bool,index:int}> */
    private function readZip(string $local, string $pass): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('the zip PHP extension is required for zip archives');
        }
        $zip = new \ZipArchive();
        if ($pass !== '') {
            $zip->setPassword($pass);
        }
        $open = $zip->open($local);
        if ($open !== true) {
            throw new \RuntimeException($pass !== '' ? 'wrong archive password' : 'failed to open archive');
        }
        $entries = [];
        $firstFileIndex = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            if (!is_array($st)) {
                continue;
            }
            $name = str_replace('\\', '/', (string) ($st['name'] ?? ''));
            $segments = [];
            foreach (explode('/', $name) as $seg) {
                if ($seg === '' || $seg === '.') {
                    continue;
                }
                if ($seg === '..') {
                    $segments = [];
                    break;
                }
                $segments[] = $seg;
            }
            if ($segments === []) {
                continue;
            }
            $isDir = str_ends_with($name, '/');
            $cleanPath = implode('/', $segments);
            if ($firstFileIndex === null && !$isDir) {
                $firstFileIndex = $i;
            }
            $entries[] = [
                'path' => $cleanPath,
                'size' => (int) ($st['size'] ?? 0),
                'modified' => (int) ($st['mtime'] ?? 0),
                'is_dir' => $isDir,
                'index' => $i,
            ];
        }
        // Validate password / encryption by reading the first file entry.
        if ($firstFileIndex !== null) {
            $data = $zip->getFromIndex($firstFileIndex);
            if ($data === false) {
                $zip->close();
                throw new \RuntimeException('wrong archive password');
            }
        }
        $zip->close();
        return $entries;
    }

    /** @return array<int,array{path:string,size:int,modified:int,is_dir:bool,index:int}> */
    private function readTar(string $local): array
    {
        $entries = [];
        try {
            $phar = new \PharData($local);
            $it = new \RecursiveIteratorIterator($phar, \RecursiveIteratorIterator::SELF_FIRST);
            $needle = '/' . basename($local) . '/';
            $i = 0;
            foreach ($it as $file) {
                $pn = str_replace('\\', '/', $file->getPathname());
                $pos = strpos($pn, $needle);
                $rel = $pos !== false ? substr($pn, $pos + strlen($needle)) : '';
                if ($rel === '' || str_contains($rel, '..')) {
                    continue;
                }
                $entries[] = [
                    'path' => rtrim($rel, '/'),
                    'size' => $file->isDir() ? 0 : (int) $file->getSize(),
                    'modified' => (int) $file->getMTime(),
                    'is_dir' => $file->isDir(),
                    'index' => $i++,
                ];
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException('failed to open archive: ' . $e->getMessage());
        }
        return $entries;
    }

    /**
     * Build a folder tree from flat entries.
     *
     * @param array<int,array{path:string,size:int,modified:int,is_dir:bool,index:int}> $entries
     * @return array<string,array<string,mixed>>
     */
    private function buildTree(array $entries): array
    {
        $root = [];
        foreach ($entries as $e) {
            $parts = explode('/', $e['path']);
            $cur = &$root;
            $lastIdx = count($parts) - 1;
            foreach ($parts as $i => $part) {
                if ($part === '') {
                    continue;
                }
                if (!isset($cur[$part])) {
                    $cur[$part] = ['name' => $part, 'is_dir' => true, 'size' => 0, 'modified' => 0, 'children' => []];
                }
                if ($i === $lastIdx) {
                    if ($e['is_dir']) {
                        $cur[$part]['is_dir'] = true;
                        $cur[$part]['modified'] = $e['modified'];
                    } else {
                        $cur[$part]['is_dir'] = false;
                        $cur[$part]['size'] = $e['size'];
                        $cur[$part]['modified'] = $e['modified'];
                    }
                }
                $cur = &$cur[$part]['children'];
            }
            unset($cur);
        }
        return self::sortTree($root);
    }

    /** @param array<string,array<string,mixed>> $nodes @return array<string,array<string,mixed>> */
    private static function sortTree(array $nodes): array
    {
        uasort($nodes, static function (array $a, array $b): int {
            if ($a['is_dir'] !== $b['is_dir']) {
                return $a['is_dir'] ? -1 : 1;
            }
            return strnatcasecmp($a['name'], $b['name']);
        });
        foreach ($nodes as &$n) {
            if ($n['children'] !== []) {
                $n['children'] = self::sortTree($n['children']);
            }
        }
        return $nodes;
    }

    /** @param array<string,mixed> $node */
    public static function nodeToContentResp(array $node): array
    {
        $obj = $node['is_dir']
            ? Obj::dir((string) $node['name'], (int) $node['modified'])
            : Obj::file((string) $node['name'], (int) $node['size'], (int) $node['modified']);
        $resp = $obj->toResp('', '');
        $children = [];
        foreach ($node['children'] as $child) {
            $children[] = self::nodeToContentResp($child);
        }
        $resp['children'] = $children;
        return $resp;
    }

    /** @return array{content:array<int,array<string,mixed>>,total:int} */
    public function meta(string $virtualPath, string $archivePass = ''): array
    {
        $entries = $this->readEntries($virtualPath, $archivePass);
        $tree = $this->buildTree($entries);
        $content = [];
        foreach ($tree as $node) {
            $content[] = self::nodeToContentResp($node);
        }
        return ['content' => $content, 'total' => count($entries)];
    }

    /** @return array<int,array<string,mixed>> */
    public function tree(string $virtualPath, string $archivePass = ''): array
    {
        return $this->buildTree($this->readEntries($virtualPath, $archivePass));
    }

    /**
     * Children directly under $innerPath.
     *
     * @return array<int,Obj>
     */
    public function listChildren(array $tree, string $innerPath): array
    {
        $innerPath = trim(Path::fixAndClean($innerPath), '/');
        $cur = $tree;
        if ($innerPath !== '') {
            foreach (explode('/', $innerPath) as $seg) {
                if (!isset($cur[$seg])) {
                    return [];
                }
                $cur = $cur[$seg]['children'];
            }
        }
        $out = [];
        foreach ($cur as $node) {
            $out[] = $node['is_dir']
                ? Obj::dir((string) $node['name'], (int) $node['modified'])
                : Obj::file((string) $node['name'], (int) $node['size'], (int) $node['modified']);
        }
        return $out;
    }

    /**
     * Extract one entry to a string (used by /ae and /ad download endpoints).
     *
     * @return array{0:string,1:string} bytes and filename
     */
    public function extractFile(string $virtualPath, string $innerPath, string $archivePass = ''): array
    {
        $virtualPath = Path::fixAndClean($virtualPath);
        $rel = ltrim(Path::fixAndClean($innerPath), '/');
        if ($rel === '' || str_contains($rel, '..')) {
            throw new \RuntimeException('invalid inner path');
        }
        $entries = $this->readEntries($virtualPath, $archivePass);
        $found = null;
        foreach ($entries as $e) {
            if ($e['path'] === $rel && !$e['is_dir']) {
                $found = $e;
                break;
            }
        }
        if ($found === null) {
            throw new \RuntimeException('object not found in archive');
        }
        [$local, $cleanup] = $this->materialize($virtualPath);
        try {
            return [$this->extractFromLocal(self::kind($virtualPath), $local, $found, $archivePass), Path::base($rel)];
        } finally {
            if ($cleanup) {
                @unlink($local);
            }
        }
    }

    /** @param array{path:string,size:int,modified:int,is_dir:bool,index:int} $entry */
    private function extractFromLocal(string $kind, string $local, array $entry, string $archivePass): string
    {
        if ($kind === 'rar' || $kind === '7z') {
            return ExternalArchive::extractEntry($kind, $local, (string) $entry['path'], $archivePass);
        }
        if ($kind === 'zip') {
            $zip = new \ZipArchive();
            if ($archivePass !== '') {
                $zip->setPassword($archivePass);
            }
            if ($zip->open($local) !== true) {
                throw new \RuntimeException('failed to open archive');
            }
            $data = $zip->getFromIndex((int) $entry['index']);
            $zip->close();
            if ($data === false) {
                throw new \RuntimeException($archivePass !== '' ? 'wrong archive password' : 'failed to extract entry');
            }
            return $data;
        }
        $pharUrl = 'phar://' . str_replace('\\', '/', $local) . '/' . str_replace('%2F', '/', rawurlencode($entry['path']));
        $data = @file_get_contents($pharUrl);
        if ($data === false) {
            throw new \RuntimeException('failed to extract entry');
        }
        return $data;
    }

    /**
     * Decompress (part of) an archive into a virtual destination directory.
     * Used by the background 'decompress' task worker.
     */
    public function decompress(string $virtualPath, string $dstDirVirtual, string $innerPath = '', bool $putIntoNewDir = false, bool $overwrite = false, string $archivePass = ''): void
    {
        $virtualPath = Path::fixAndClean($virtualPath);
        $kind = self::kind($virtualPath);
        [$local, $cleanup] = $this->materialize($virtualPath);
        try {
            $entries = $this->readEntriesFromLocal($kind, $local, $archivePass);
            $inner = trim(Path::fixAndClean($innerPath), '/');
            $newDir = '';
            if ($putIntoNewDir) {
                $newDir = (string) preg_replace('/(\.tar\.gz|\.tgz|\.tar|\.zip|\.rar|\.7z)$/i', '', Path::base($virtualPath));
                if ($inner !== '') {
                    $newDir .= '/' . Path::base($inner);
                }
            }
            $files = [];
            $dirs = [];
            foreach ($entries as $e) {
                $p = $e['path'];
                $rel = null;
                if ($inner === '') {
                    $rel = $p;
                } elseif ($p === $inner) {
                    if (!$e['is_dir']) {
                        $rel = Path::base($p);
                    }
                } elseif (str_starts_with($p, $inner . '/')) {
                    $rel = substr($p, strlen($inner) + 1);
                }
                if ($rel === null || $rel === '') {
                    continue;
                }
                $rel = ltrim($rel, '/');
                if ($newDir !== '') {
                    $rel = $newDir . '/' . $rel;
                }
                if ($e['is_dir']) {
                    $dirs[] = $rel;
                } else {
                    $files[] = [$rel, $e];
                }
            }
            $dstDirVirtual = Path::fixAndClean($dstDirVirtual);
            $ensureDir = function (string $dir) use (&$ensureDir, $dstDirVirtual): void {
                $dir = Path::fixAndClean($dir);
                if ($dir === '/' || $dir === $dstDirVirtual || $this->app->fs->rawExists($dir)) {
                    return;
                }
                $ensureDir(Path::dir($dir));
                try {
                    $this->app->fs->rawMakeDir($dir);
                } catch (\Throwable) {
                    // may already exist / concurrent creation
                }
            };
            foreach ($dirs as $d) {
                $ensureDir(Path::join($dstDirVirtual, $d));
            }
            foreach ($files as [$rel, $entry]) {
                $target = Path::join($dstDirVirtual, $rel);
                if (!$overwrite && $this->app->fs->rawExists($target)) {
                    continue;
                }
                $parent = Path::dir($target);
                $ensureDir($parent);
                $data = $this->extractFromLocal($kind, $local, $entry, $archivePass);
                $tmp = tempnam($this->app->config->tempDir, 'olphp_arcx_');
                if ($tmp === false) {
                    throw new \RuntimeException('failed to create temp file');
                }
                file_put_contents($tmp, $data);
                try {
                    $this->app->fs->rawPut($parent, Path::base($target), $tmp, (int) ($entry['modified'] ?: time()));
                } finally {
                    @unlink($tmp);
                }
            }
        } finally {
            if ($cleanup) {
                @unlink($local);
            }
        }
    }
}
