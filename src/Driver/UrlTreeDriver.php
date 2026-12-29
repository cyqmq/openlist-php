<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Port of drivers/url_tree: builds a virtual read-only (or in-memory writable)
 * file tree from a text structure:
 *   FolderName:
 *     [FileName:][FileSize:][Modified:]Url
 * Root folder name is "root". When writable, changes update UrlStructure in the
 * current instance (upstream persists it through driver storage; this port does
 * not persist writes across requests).
 */
final class UrlTreeDriver extends AbstractDriver
{
    private array $root = [];
    private string $structure = '';
    private bool $headSize = false;
    private bool $writable = false;

    public static function info(): array
    {
        return self::makeInfo('UrlTree', [
            'local_sort' => true,
            'no_cache' => true,
            'check_status' => true,
            'only_indices' => true,
        ], [
            ['name' => 'url_structure', 'type' => 'text', 'default' => "https://raw.githubusercontent.com/OpenListTeam/OpenList/main/README.md\nhttps://raw.githubusercontent.com/OpenListTeam/OpenList/main/README/README_cn.md\nfolder:\n  CONTRIBUTING.md:1635:https://raw.githubusercontent.com/OpenListTeam/OpenList/main/CONTRIBUTING.md\n  CODE_OF_CONDUCT.md:2093:https://raw.githubusercontent.com/OpenListTeam/OpenList/main/CODE_OF_CONDUCT.md", 'options' => '', 'required' => true, 'help' => "structure:FolderName:\n  [FileName:][FileSize:][Modified:]Url"],
            ['name' => 'head_size', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => 'Use head method to get file size, but it may be failed.'],
            ['name' => 'writable', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => ''],
        ]);
    }

    private static function toBool(mixed $v, bool $default = false): bool
    {
        if ($v === null || $v === '') {
            return $default;
        }
        if (is_bool($v)) {
            return $v;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->structure = (string) ($this->addition['url_structure'] ?? '');
        $this->headSize = self::toBool($this->addition['head_size'] ?? null, false);
        $this->writable = self::toBool($this->addition['writable'] ?? null, false);
        $this->root = $this->buildTree($this->structure);
        $this->calcSize($this->root);
    }

    private function buildTree(string $text): array
    {
        $root = ['name' => 'root', 'level' => -1, 'url' => '', 'size' => 0, 'modified' => 0, 'children' => []];
        $stack = [&$root];
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            $indent = strlen($line) - strlen(ltrim($line, ' '));
            if ($indent % 2 !== 0) {
                throw new \RuntimeException("the line '" . $line . "' is not a multiple of 2");
            }
            $level = intdiv($indent, 2);
            $line = trim(substr($line, $indent));
            if ($line === '') {
                continue;
            }
            while (count($stack) > 1 && $level <= $stack[count($stack) - 1]['level']) {
                array_pop($stack);
            }
            $parentIndex = count($stack) - 1;
            if (str_ends_with($line, ':')) {
                $node = ['name' => rtrim($line, ':'), 'level' => $level, 'url' => '', 'size' => 0, 'modified' => 0, 'children' => []];
            } else {
                $node = $this->parseFileLine($line);
                $node['level'] = $level;
            }
            // Use references carefully: append node by path via recursive setter is awkward with PHP references;
            // store children as plain arrays and update parent via stack of paths instead.
            $this->appendAtPath($root, $this->stackPath($stack), $node);
            if (str_ends_with($line, ':')) {
                $stack[] = ['level' => $level, 'name' => $node['name'], 'path' => array_merge($this->stackPath($stack), [$node['name']])];
            }
        }
        return $root;
    }

    /** @param array<int,array<string,mixed>> $stack */
    private function stackPath(array $stack): array
    {
        $path = [];
        for ($i = 1; $i < count($stack); $i++) {
            $path[] = $stack[$i]['name'];
        }
        return $path;
    }

    private function appendAtPath(array &$root, array $path, array $node): void
    {
        $ref = &$root;
        foreach ($path as $seg) {
            $found = null;
            foreach ($ref['children'] as $i => $child) {
                if ($child['name'] === $seg) {
                    $found = $i;
                    break;
                }
            }
            if ($found === null) {
                return;
            }
            $ref = &$ref['children'][$found];
        }
        $ref['children'][] = $node;
    }

    private function parseFileLine(string $line): array
    {
        $http = strpos($line, 'http://');
        $https = strpos($line, 'https://');
        if ($http === false && $https === false) {
            throw new \RuntimeException('invalid line: ' . $line . ', because url is required for file');
        }
        $idx = ($http !== false && ($https === false || $http < $https)) ? $http : $https;
        $url = substr($line, $idx);
        $info = substr($line, 0, $idx);
        $node = ['name' => '', 'level' => 0, 'url' => $url, 'size' => 0, 'modified' => 0, 'children' => []];
        $haveSize = false;
        if ($idx > 0) {
            if (!str_ends_with($info, ':')) {
                throw new \RuntimeException('invalid line: ' . $line . ", because file info must end with ':'");
            }
            $info = substr($info, 0, -1);
            if ($info === '') {
                throw new \RuntimeException('invalid line: ' . $line . ", because file name can't be empty");
            }
            $parts = explode(':', $info);
            $node['name'] = $parts[0];
            if (count($parts) > 1) {
                if (!is_numeric($parts[1])) {
                    throw new \RuntimeException('invalid line: ' . $line . ', because file size must be an integer');
                }
                $node['size'] = (int) $parts[1];
                $haveSize = true;
                if (count($parts) > 2) {
                    if (!is_numeric($parts[2])) {
                        throw new \RuntimeException('invalid line: ' . $line . ', because file modified must be an unix timestamp');
                    }
                    $node['modified'] = (int) $parts[2];
                }
            }
        } else {
            $node['name'] = Path::base($url);
        }
        if (!$haveSize && $this->headSize) {
            $resp = get_headers($url, true);
            if (is_array($resp)) {
                foreach ($resp as $k => $v) {
                    if (is_string($k) && strtolower($k) === 'content-length' && is_numeric($v)) {
                        $node['size'] = (int) $v;
                        break;
                    }
                }
            }
        }
        return $node;
    }

    private function calcSize(array &$node): int
    {
        if (($node['url'] ?? '') !== '') {
            return (int) $node['size'];
        }
        $sum = 0;
        foreach ($node['children'] as &$child) {
            $sum += $this->calcSize($child);
        }
        $node['size'] = $sum;
        return $sum;
    }

    private function stringify(array $node, bool $isRoot = false): string
    {
        if ($isRoot) {
            $parts = [];
            foreach ($node['children'] as $child) {
                $parts[] = $this->stringify($child);
            }
            return implode("\n", $parts);
        }
        $indent = str_repeat('  ', max(0, (int) $node['level']));
        if (($node['url'] ?? '') === '') {
            $out = $indent . $node['name'] . ':';
            foreach ($node['children'] as $child) {
                $out .= "\n" . $this->stringify($child);
            }
            return $out;
        }
        if ((int) $node['size'] === 0 && (int) $node['modified'] === 0) {
            return $indent . (Path::base((string) $node['url']) === $node['name'] ? $node['url'] : $node['name'] . ':' . $node['url']);
        }
        $out = $indent . $node['name'] . ':';
        if ((int) $node['size'] !== 0 || (int) $node['modified'] !== 0) {
            $out .= (int) $node['size'] . ':';
        }
        if ((int) $node['modified'] !== 0) {
            $out .= (int) $node['modified'] . ':';
        }
        return $out . $node['url'];
    }

    private function updateStorage(): void
    {
        $this->structure = $this->stringify($this->root, true);
        $this->addition['url_structure'] = $this->structure;
    }

    /** @return array<string,mixed>|null */
    private function nodeAt(string $path): ?array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $segments = $path === '/' ? [] : explode('/', trim($path, '/'));
        $node = $this->root;
        foreach ($segments as $seg) {
            $next = null;
            foreach ($node['children'] as $child) {
                if ((string) $child['name'] === $seg) {
                    $next = $child;
                    break;
                }
            }
            if ($next === null) {
                return null;
            }
            $node = $next;
        }
        return $node;
    }

    /** @param array<string,mixed> $node */
    private function nodeToObj(array $node, string $path): Obj
    {
        if (($node['url'] ?? '') === '') {
            $obj = Obj::dir((string) $node['name'], (int) $node['modified']);
            $obj->size = (int) $node['size'];
        } else {
            $obj = Obj::file((string) $node['name'], (int) $node['size'], (int) $node['modified']);
        }
        $obj->id = $path;
        $obj->path = $path;
        $obj->provider = 'UrlTree';
        return $obj;
    }

    public function list(string $dir): array
    {
        $node = $this->nodeAt($dir);
        if ($node === null) {
            throw new \RuntimeException('object not found');
        }
        if (($node['url'] ?? '') !== '') {
            throw new \RuntimeException('not a folder');
        }
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $out = [];
        foreach ($node['children'] as $child) {
            $out[] = $this->nodeToObj($child, Path::join($dir, (string) $child['name']));
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $node = $this->nodeAt($path);
        if ($node === null) {
            throw new \RuntimeException('object not found');
        }
        $obj = $this->nodeToObj($node, $path);
        if ($path === '/') {
            $obj->name = 'root';
        }
        return $obj;
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $node = $this->nodeAt($path);
        if ($node === null) {
            throw new \RuntimeException('object not found');
        }
        if (($node['url'] ?? '') === '') {
            throw new \RuntimeException('not file');
        }
        return ['kind' => 'redirect', 'url' => (string) $node['url']];
    }

    private function requireWritable(): void
    {
        if (!$this->writable) {
            throw new \RuntimeException('permission denied');
        }
    }

    /** @return array{0:array<string,mixed>&,1:?int} */
    private function &parentNode(string $path): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $parentPath = Path::dir($path);
        $name = Path::base($path);
        $parent = &$this->root;
        if ($parentPath !== '/') {
            foreach (explode('/', trim($parentPath, '/')) as $seg) {
                $found = null;
                foreach ($parent['children'] as $i => $child) {
                    if ((string) $child['name'] === $seg) {
                        $found = $i;
                        break;
                    }
                }
                if ($found === null) {
                    $null = null;
                    return $null;
                }
                $parent = &$parent['children'][$found];
            }
        }
        $result = [&$parent, $name];
        return $result;
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $this->requireWritable();
        $parent = &$this->nodeAtRef($parentDir);
        if ($parent === null || ($parent['url'] ?? '') !== '') {
            throw new \RuntimeException('not a folder');
        }
        $parent['children'][] = ['name' => $name, 'level' => ((int) $parent['level']) + 1, 'url' => '', 'size' => 0, 'modified' => 0, 'children' => []];
        $this->calcSize($this->root);
        $this->updateStorage();
    }

    private function &nodeAtRef(string $path): ?array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $ref = &$this->root;
        if ($path !== '/') {
            foreach (explode('/', trim($path, '/')) as $seg) {
                $found = null;
                foreach ($ref['children'] as $i => $child) {
                    if ((string) $child['name'] === $seg) {
                        $found = $i;
                        break;
                    }
                }
                if ($found === null) {
                    $null = null;
                    return $null;
                }
                $ref = &$ref['children'][$found];
            }
        }
        return $ref;
    }

    private function &parentRef(string $path, ?string &$name): ?array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $name = Path::base($path);
        $parentPath = Path::dir($path);
        $ref = &$this->nodeAtRef($parentPath);
        return $ref;
    }

    public function rename(string $path, string $newName): void
    {
        $this->requireWritable();
        $node = &$this->nodeAtRef($path);
        if ($node === null) {
            throw new \RuntimeException('object not found');
        }
        $node['name'] = $newName;
        $this->updateStorage();
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $this->requireWritable();
        if (Path::isSubPath($srcPath, $dstDir) && $srcPath !== $dstDir) {
            throw new \RuntimeException('cannot move parent dir to child');
        }
        $node = $this->nodeAt($srcPath);
        if ($node === null) {
            throw new \RuntimeException('object not found');
        }
        $this->detach($srcPath);
        $dst = &$this->nodeAtRef($dstDir);
        if ($dst === null || ($dst['url'] ?? '') !== '') {
            throw new \RuntimeException('not a folder');
        }
        $node['name'] = $newName !== '' ? $newName : (string) $node['name'];
        $this->setLevel($node, ((int) $dst['level']) + 1);
        $dst['children'][] = $node;
        $this->calcSize($this->root);
        $this->updateStorage();
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $this->requireWritable();
        if (Path::isSubPath($srcPath, $dstDir) && $srcPath !== $dstDir) {
            throw new \RuntimeException('cannot copy parent dir to child');
        }
        $node = $this->nodeAt($srcPath);
        if ($node === null) {
            throw new \RuntimeException('object not found');
        }
        $dst = &$this->nodeAtRef($dstDir);
        if ($dst === null || ($dst['url'] ?? '') !== '') {
            throw new \RuntimeException('not a folder');
        }
        $copy = $node;
        $copy['name'] = $newName !== '' ? $newName : (string) $node['name'];
        $this->setLevel($copy, ((int) $dst['level']) + 1);
        $dst['children'][] = $copy;
        $this->calcSize($this->root);
        $this->updateStorage();
    }

    public function remove(string $path, bool $isDir): void
    {
        $this->requireWritable();
        if ($this->nodeAt($path) === null) {
            throw new \RuntimeException('object not found');
        }
        $this->detach($path);
        $this->calcSize($this->root);
        $this->updateStorage();
    }

    private function detach(string $path): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $parentPath = Path::dir($path);
        $name = Path::base($path);
        $parent = &$this->nodeAtRef($parentPath);
        if ($parent === null) {
            return;
        }
        $children = [];
        foreach ($parent['children'] as $child) {
            if ((string) $child['name'] !== $name) {
                $children[] = $child;
            }
        }
        $parent['children'] = $children;
    }

    private function setLevel(array &$node, int $level): void
    {
        $node['level'] = $level;
        foreach ($node['children'] as &$child) {
            $this->setLevel($child, $level + 1);
        }
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $this->requireWritable();
        $parent = &$this->nodeAtRef($dstDir);
        if ($parent === null || ($parent['url'] ?? '') !== '') {
            throw new \RuntimeException('not a folder');
        }
        $node = $this->parseFileLine($name);
        $node['level'] = ((int) $parent['level']) + 1;
        $parent['children'][] = $node;
        $this->calcSize($this->root);
        $this->updateStorage();
    }
}
