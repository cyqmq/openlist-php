<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Port of drivers/123_link: builds a virtual read-only tree of 123Pan direct
 * links from the `origin_urls` text and optionally signs each link with the
 * 123Pan URL authentication key (`private_key` / `uid` / `valid_duration`).
 *
 * Text format:
 *   FolderName:
 *     [FileSize:][Modified:]Url
 *   ...
 */
final class Pan123LinkDriver extends AbstractDriver
{
    private ?Pan123LinkNode $root = null;
    private string $privateKey = '';
    private string $uid = '0';
    private int $validDuration = 30;

    public static function info(): array
    {
        return self::metaInfo('123PanLink');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->privateKey = (string) ($this->addition['private_key'] ?? '');
        $uid = trim((string) ($this->addition['uid'] ?? '0'));
        if ($uid !== '' && ctype_digit($uid)) {
            $uid = ltrim($uid, '0');
            if ($uid === '') {
                $uid = '0';
            }
        }
        $this->uid = $uid !== '' ? $uid : '0';
        $this->validDuration = (int) ($this->addition['valid_duration'] ?? 30);
        $origin = (string) ($this->addition['origin_urls'] ?? '');
        $root = self::buildTree($origin);
        $root->calSize();
        $this->root = $root;
    }

    /**
     * @return array{0:Pan123LinkNode,1:string}
     * @throws \RuntimeException
     */
    private static function parseFileLine(string $line): array
    {
        if (!str_contains($line, 'http://') && !str_contains($line, 'https://')) {
            throw new \RuntimeException('invalid line: ' . $line . ', because url is required for file');
        }
        $index = strpos($line, 'http://');
        if ($index === false) {
            $index = strpos($line, 'https://');
        }
        $url = substr($line, $index);
        $info = substr($line, 0, $index);
        $name = Path::base($url);
        $name = rawurldecode($name);
        $node = new Pan123LinkNode();
        $node->url = $url;
        $node->name = $name;
        if ($index > 0) {
            if (!str_ends_with($info, ':')) {
                throw new \RuntimeException('invalid line: ' . $line . ", because file info must end with ':'");
            }
            $info = substr($info, 0, -1);
            if ($info === '') {
                throw new \RuntimeException('invalid line: ' . $line . ", because file name can't be empty");
            }
            $parts = explode(':', $info);
            if (!preg_match('/^-?\d+$/', $parts[0])) {
                throw new \RuntimeException('invalid line: ' . $line . ', because file size must be an integer');
            }
            $node->size = (int) $parts[0];
            if (count($parts) > 1) {
                if (!preg_match('/^-?\d+$/', $parts[1])) {
                    throw new \RuntimeException('invalid line: ' . $line . ', because file modified must be an unix timestamp');
                }
                $node->modified = (int) $parts[1];
            } else {
                $node->modified = time();
            }
        }
        return [$node, $url];
    }

    /** @throws \RuntimeException */
    private static function buildTree(string $text): Pan123LinkNode
    {
        $lines = explode("\n", $text);
        $root = new Pan123LinkNode();
        $root->level = -1;
        $root->name = 'root';
        $stack = [$root];
        foreach ($lines as $line) {
            $len = strlen($line);
            $indent = 0;
            while ($indent < $len && $line[$indent] === ' ') {
                $indent++;
            }
            if ($indent % 2 !== 0) {
                throw new \RuntimeException("the line '" . $line . "' is not a multiple of 2");
            }
            $level = intdiv($indent, 2);
            $line = trim(substr($line, $indent));
            if ($line === '') {
                continue;
            }
            while ($level <= $stack[count($stack) - 1]->level) {
                array_pop($stack);
                if ($stack === []) {
                    $stack[] = $root;
                    break;
                }
            }
            $parent = $stack[count($stack) - 1];
            if (str_ends_with($line, ':')) {
                $node = new Pan123LinkNode();
                $node->level = $level;
                $node->name = substr($line, 0, -1);
                $parent->children[] = $node;
                $stack[] = $node;
            } else {
                [$node] = self::parseFileLine($line);
                $node->level = $level;
                $parent->children[] = $node;
            }
        }
        return $root;
    }

    private static function getNode(?Pan123LinkNode $root, string $path): ?Pan123LinkNode
    {
        if ($root === null) {
            return null;
        }
        $path = Path::fixAndClean($path);
        if ($path === '/') {
            $parts = ['root'];
        } else {
            $parts = explode('/', $path);
            $parts[0] = 'root';
        }
        return $root->getByPath($parts);
    }

    /** @return Obj */
    private function nodeToObj(Pan123LinkNode $node, string $path): Obj
    {
        $obj = new Obj();
        $obj->name = $node->name;
        $obj->size = $node->size;
        $obj->modified = $node->modified;
        $obj->isDir = !$node->isFile();
        $obj->path = $path;
        $obj->provider = '123PanLink';
        return $obj;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $node = self::getNode($this->root, $dir);
        if ($node === null) {
            throw new \RuntimeException('object not found');
        }
        if ($node->isFile()) {
            throw new \RuntimeException('not folder');
        }
        $out = [];
        foreach ($node->children as $child) {
            $out[] = $this->nodeToObj($child, Path::join($dir, $child->name));
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $node = self::getNode($this->root, $path);
        if ($node === null) {
            throw new \RuntimeException('object not found');
        }
        return $this->nodeToObj($node, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $target = $file->path !== '' ? $file->path : $path;
        $node = self::getNode($this->root, $target);
        if ($node === null) {
            throw new \RuntimeException('object not found');
        }
        if (!$node->isFile()) {
            throw new \RuntimeException('not file');
        }
        $url = self::signUrl($node->url, $this->privateKey, $this->uid, $this->validDuration);
        return ['kind' => 'redirect', 'url' => $url];
    }

    private static function signUrl(string $originUrl, string $privateKey, string $uid, int $validMinutes): string
    {
        if ($privateKey === '') {
            return $originUrl;
        }
        $ts = time() + $validMinutes * 60;
        $rInt = random_int(0, 2147483647);
        $parts = parse_url($originUrl);
        if ($parts === false) {
            throw new \RuntimeException('invalid url');
        }
        $path = (string) ($parts['path'] ?? '');
        $md5 = md5($path . '-' . $ts . '-' . $rInt . '-' . $uid . '-' . $privateKey);
        $authKey = $ts . '-' . $rInt . '-' . $uid . '-' . $md5;

        $query = [];
        if (isset($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $query);
        }
        $query['auth_key'] = $authKey;
        ksort($query, SORT_STRING);
        $encoded = http_build_query($query, '', '&', PHP_QUERY_RFC1738);

        $scheme = $parts['scheme'] ?? 'https';
        $out = $scheme . '://';
        if (isset($parts['user'])) {
            $out .= $parts['user'];
            if (isset($parts['pass'])) {
                $out .= ':' . $parts['pass'];
            }
            $out .= '@';
        }
        $out .= $parts['host'] ?? '';
        if (isset($parts['port'])) {
            $out .= ':' . $parts['port'];
        }
        $out .= $path;
        if ($encoded !== '') {
            $out .= '?' . $encoded;
        }
        if (isset($parts['fragment'])) {
            $out .= '#' . $parts['fragment'];
        }
        return $out;
    }
}

final class Pan123LinkNode
{
    public string $url = '';
    public string $name = '';
    public int $level = 0;
    public int $modified = 0;
    public int $size = 0;
    /** @var array<int,Pan123LinkNode> */
    public array $children = [];

    public function isFile(): bool
    {
        return $this->url !== '';
    }

    /** @param array<int,string> $paths */
    public function getByPath(array $paths): ?self
    {
        if ($paths === [] || $this->name !== $paths[0]) {
            return null;
        }
        if (count($paths) === 1) {
            return $this;
        }
        $rest = array_slice($paths, 1);
        foreach ($this->children as $child) {
            $found = $child->getByPath($rest);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    public function calSize(): int
    {
        if ($this->isFile()) {
            return $this->size;
        }
        $size = 0;
        foreach ($this->children as $child) {
            $size += $child->calSize();
        }
        $this->size = $size;
        return $size;
    }
}
