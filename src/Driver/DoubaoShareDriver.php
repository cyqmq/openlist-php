<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/doubao_share: read-only Doubao share links with virtual path mapping.
 */
final class DoubaoShareDriver extends AbstractDriver
{
    private const BASE_URL = 'https://www.doubao.com';
    private const VERSION = '20800';
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Safari/537.36 Chrome/142.0.0.0 OpenList/425.6.30';
    private const TYPE_DIR = 1;
    private const TYPE_VIDEO = 6;
    private const TYPE_AUDIO = 7;

    private string $cookie = '';
    private string $shareIds = '';
    private string $rootFolderPath = '/';

    /**
     * Top-level nodes.
     * @var array<int,array{shareId:string,virtualPath:string,children:array<int,string>}>
     */
    private array $topNodes = [];
    /** @var array<string,array{shareId:string,virtualPath:string,children:array<int,string>}> */
    private array $nodesByPath = [];
    /** @var array<string,bool> */
    private array $intermediatePaths = [];
    /** @var array<int,string> */
    private array $directShareIds = [];

    public static function info(): array
    {
        return self::metaInfo('DoubaoShare');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->cookie = (string) ($this->addition['cookie'] ?? '');
        $this->shareIds = (string) ($this->addition['share_ids'] ?? '');
        $this->rootFolderPath = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $this->initShareList();
    }

    private static function extractShareId(string $input): string
    {
        $input = trim($input);
        if (str_starts_with($input, 'http')) {
            if (preg_match('#/drive/s/([a-zA-Z0-9]+)#', $input, $m)) {
                return $m[1];
            }
            return '';
        }
        return $input;
    }

    private function initShareList(): void
    {
        if (trim($this->shareIds) === '') {
            throw new \RuntimeException('share_ids is empty');
        }
        $configs = []; // path => shareId
        $rootShares = [];
        foreach (explode("\n", trim($this->shareIds)) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = explode('|', $line);
            if (count($parts) === 1) {
                $sid = self::extractShareId($parts[0]);
                if ($sid !== '') {
                    $rootShares[] = $sid;
                }
                continue;
            }
            $sid = self::extractShareId($parts[0]);
            $spath = trim($parts[1], '/');
            if ($sid === '') {
                continue;
            }
            if ($spath === '') {
                $rootShares[] = $sid;
                continue;
            }
            $configs[$spath] = $sid;
        }
        // hierarchical conflict detection (direct duplicate keys overwrite like Go map)
        $paths = array_keys($configs);
        foreach ($paths as $p1) {
            foreach ($paths as $p2) {
                if ($p1 === $p2 || $configs[$p1] === $configs[$p2]) {
                    continue;
                }
                if (str_starts_with($p2, $p1 . '/') || str_starts_with($p1, $p2 . '/')) {
                    throw new \RuntimeException("路径冲突: 路径 '{$p1}' (ID: {$configs[$p1]}) 与路径 '{$p2}' (ID: {$configs[$p2]}) 存在层次冲突");
                }
            }
        }
        // Build tree
        $nodes = [];
        foreach ($configs as $spath => $sid) {
            $nodes[$spath] = ['shareId' => $sid, 'virtualPath' => $spath, 'children' => []];
        }
        $ensure = function (string $path) use (&$nodes, &$ensure): void {
            if ($path === '' || isset($nodes[$path])) {
                return;
            }
            $nodes[$path] = ['shareId' => '', 'virtualPath' => $path, 'children' => []];
            $parent = Path::dir('/' . $path);
            $parent = trim($parent, '/');
            if ($parent !== '') {
                $ensure($parent);
                if (isset($nodes[$parent]) && !in_array($path, $nodes[$parent]['children'], true)) {
                    $nodes[$parent]['children'][] = $path;
                }
                $this->intermediatePaths[$parent] = true;
                $this->intermediatePaths[$path] = true;
            }
        };
        foreach ($paths as $spath) {
            $parent = trim(Path::dir('/' . $spath), '/');
            if ($parent !== '') {
                $ensure($parent);
                if (!in_array($spath, $nodes[$parent]['children'], true)) {
                    $nodes[$parent]['children'][] = $spath;
                }
            }
        }
        $this->nodesByPath = $nodes;
        $this->topNodes = [];
        foreach ($nodes as $path => $node) {
            $parent = trim(Path::dir('/' . $path), '/');
            if ($parent === '' || !isset($nodes[$parent])) {
                $this->topNodes[] = $node;
            }
        }
        foreach ($rootShares as $sid) {
            $this->directShareIds[] = $sid;
            $this->topNodes[] = ['shareId' => $sid, 'virtualPath' => '', 'children' => []];
        }
    }

    /**
     * @param array<int,array{0:string,1:string}> $pairs
     */
    private static function buildQuery(array $pairs): string
    {
        return implode('&', array_map(static fn ($p) => rawurlencode($p[0]) . '=' . rawurlencode($p[1]), $pairs));
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function request(string $path, string $method, ?array $body = null): array
    {
        $url = self::BASE_URL . $path . '?version_code=' . self::VERSION . '&device_platform=web';
        $headers = [
            'Cookie' => $this->cookie,
            'User-Agent' => self::UA,
        ];
        $res = Http::request($method, $url, $body, $headers, ['timeout' => 60]);
        $json = is_array($res['json']) ? $res['json'] : null;
        if ($json === null) {
            throw new \RuntimeException('[doubao] invalid response (status: ' . $res['status'] . '): ' . substr($res['body'], 0, 300));
        }
        $code = (int) ($json['code'] ?? 0);
        if ($code !== 0) {
            $msg = (string) ($json['message'] ?? '');
            if ($msg === '') {
                $msg = (string) ($json['msg'] ?? '');
            }
            if ($msg === '' && is_array($json['error'] ?? null)) {
                $msg = (string) ($json['error']['message'] ?? '');
            }
            throw new \RuntimeException("[doubao] API error (code: {$code}): {$msg}");
        }
        return $json;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function getFiles(string $shareId, string $nodeId, string $cursor = ''): array
    {
        return $this->getFilesRec($shareId, $nodeId, $cursor, [], 0);
    }

    /**
     * @param array<string,bool> $seen
     * @return array<int,array<string,mixed>>
     */
    private function getFilesRec(string $shareId, string $nodeId, string $cursor, array $seen, int $depth): array
    {
        if ($depth > 200) {
            return [];
        }
        $body = ['share_id' => $shareId, 'node_id' => $nodeId];
        if ($cursor !== '') {
            $body['cursor'] = $cursor;
            $body['size'] = 50;
        } else {
            $body['need_full_path'] = false;
        }
        $json = $this->request('/samantha/aispace/share/node_info', 'POST', $body);
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $children = is_array($data['children'] ?? null) ? array_values($data['children']) : [];
        $next = (string) ($data['next_cursor'] ?? '-1');
        if ($next !== '-1' && $next !== '' && !isset($seen[$next])) {
            $seen[$next] = true;
            $more = $this->getFilesRec($shareId, $nodeId, $next, $seen, $depth + 1);
            return array_merge($children, $more);
        }
        return $children;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function getShareOverview(string $shareId): array
    {
        return $this->getShareOverviewRec($shareId, '', [], 0);
    }

    /**
     * @param array<string,bool> $cursorHistory
     * @return array<int,array<string,mixed>>
     */
    private function getShareOverviewRec(string $shareId, string $cursor, array $cursorHistory, int $depth): array
    {
        if ($depth > 200) {
            return [];
        }
        $body = ['share_id' => $shareId];
        if ($cursor !== '') {
            $body['cursor'] = $cursor;
            $body['size'] = 50;
        } else {
            $body['need_full_path'] = false;
        }
        $json = $this->request('/samantha/aispace/share/overview', 'POST', $body);
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $list = is_array($data['node_list'] ?? null) ? array_values($data['node_list']) : [];
        $next = (string) ($data['next_cursor'] ?? '-1');
        if ($next !== '-1' && $next !== '' && !isset($cursorHistory[$next])) {
            $cursorHistory[$next] = true;
            $more = $this->getShareOverviewRec($shareId, $next, $cursorHistory, $depth + 1);
            return array_merge($list, $more);
        }
        return $list;
    }

    /**
     * @param array<string,mixed> $f
     */
    private function convertObj(array $f, string $shareId, string $internalPath): Obj
    {
        $isDir = (int) ($f['node_type'] ?? 0) === self::TYPE_DIR;
        $name = (string) ($f['name'] ?? '');
        $size = $isDir ? 0 : (int) ($f['size'] ?? 0);
        $modified = (int) ($f['update_time'] ?? 0);
        $created = (int) ($f['create_time'] ?? 0);
        $obj = $isDir ? Obj::dir($name, $modified, $created) : Obj::file($name, $size, $modified, $created);
        $obj->id = (string) ($f['id'] ?? '');
        $obj->path = $internalPath;
        $obj->provider = 'DoubaoShare';
        return $obj;
    }

    /**
     * @return array<int,Obj>
     */
    private function listShareRoot(string $shareId, string $baseInternal): array
    {
        $files = $this->getShareOverview($shareId);
        $out = [];
        foreach ($files as $f) {
            if (!is_array($f)) {
                continue;
            }
            $name = (string) ($f['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[] = $this->convertObj($f, $shareId, Path::join($baseInternal, $name));
        }
        return $out;
    }

    /**
     * @return array<int,Obj>
     */
    private function listChildren(string $shareId, string $nodeId, string $baseInternal): array
    {
        $files = $this->getFiles($shareId, $nodeId, '');
        $out = [];
        foreach ($files as $f) {
            if (!is_array($f)) {
                continue;
            }
            $name = (string) ($f['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[] = $this->convertObj($f, $shareId, Path::join($baseInternal, $name));
        }
        return $out;
    }

    /**
     * List virtual directory children (intermediate path nodes).
     * @return array<int,Obj>
     */
    private function listVirtualDirectory(string $path): array
    {
        $path = trim($path, '/');
        $node = $this->nodesByPath[$path] ?? null;
        if ($node === null) {
            return [];
        }
        $out = [];
        foreach ($node['children'] as $childPath) {
            $child = $this->nodesByPath[$childPath] ?? null;
            if ($child === null) {
                continue;
            }
            $display = $child['virtualPath'];
            if ($display !== '') {
                $parts = explode('/', $display);
                $display = $parts[count($parts) - 1];
            } else {
                $display = $child['shareId'];
            }
            $obj = Obj::dir($display, time());
            $obj->id = '';
            $obj->path = Path::join('/' . ltrim($path, '/'), $display);
            $obj->provider = 'DoubaoShare';
            $out[] = $obj;
        }
        return $out;
    }

    /**
     * Find a share context for a storage path.
     * Returns [shareId, relativePathInShare] or null.
     * @return array{0:string,1:string}|null
     */
    private function findShareContext(string $path): ?array
    {
        $path = trim($path, '/');
        // Exact/nested configured virtual share path (longest prefix first)
        $candidates = [];
        foreach ($this->nodesByPath as $vpath => $node) {
            if ($node['shareId'] === '') {
                continue;
            }
            if ($path === $vpath) {
                $candidates[] = [$vpath, $node['shareId'], ''];
            } elseif (str_starts_with($path, $vpath . '/')) {
                $candidates[] = [$vpath, $node['shareId'], substr($path, strlen($vpath) + 1)];
            }
        }
        usort($candidates, static fn ($a, $b) => strlen($b[0]) <=> strlen($a[0]));
        if ($candidates !== []) {
            return [$candidates[0][1], $candidates[0][2]];
        }
        // Direct shares: contents are merged at storage root.
        $first = explode('/', $path)[0];
        foreach ($this->directShareIds as $sid) {
            try {
                $files = $this->getShareOverview($sid);
            } catch (\Throwable) {
                continue;
            }
            foreach ($files as $f) {
                if (is_array($f) && (string) ($f['name'] ?? '') === $first) {
                    return [$sid, $path];
                }
            }
        }
        return null;
    }

    /**
     * Walk inside a share to resolve a node by relative path.
     * @return array<string,mixed>|null
     */
    private function resolveInShare(string $shareId, string $relPath): ?array
    {
        $relPath = trim($relPath, '/');
        if ($relPath === '') {
            return null;
        }
        $segments = explode('/', $relPath);
        $currentId = '';
        $current = null;
        foreach ($segments as $i => $seg) {
            if ($seg === '') {
                continue;
            }
            $children = $currentId === ''
                ? $this->getShareOverview($shareId)
                : $this->getFiles($shareId, $currentId, '');
            $found = null;
            foreach ($children as $f) {
                if (is_array($f) && (string) ($f['name'] ?? '') === $seg) {
                    $found = $f;
                    break;
                }
            }
            if ($found === null) {
                return null;
            }
            $current = $found;
            $currentId = (string) ($found['id'] ?? '');
            if ($i < count($segments) - 1 && (int) ($found['node_type'] ?? 0) !== self::TYPE_DIR) {
                return null;
            }
        }
        return $current;
    }

    /**
     * Resolve node info for Link: includes share id, node id, name, node_type, key, size.
     * @return array<string,mixed>
     */
    private function resolveNode(string $path): array
    {
        $path = Path::fixAndClean($path);
        $trim = trim($path, '/');
        if ($trim === '') {
            throw new \RuntimeException('cannot resolve root as file');
        }
        $ctx = $this->findShareContext($trim);
        if ($ctx === null) {
            throw new \RuntimeException('object not found');
        }
        [$sid, $rel] = $ctx;
        if ($rel === '') {
            throw new \RuntimeException('object not found');
        }
        // Could be direct share path where base '' -> rel = whole path
        $file = $this->resolveInShare($sid, $rel);
        if ($file === null) {
            throw new \RuntimeException('object not found');
        }
        $file['_share_id'] = $sid;
        return $file;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        if ($dir === '/') {
            return $this->listRootDirectory();
        }
        $trim = trim($dir, '/');
        // Virtual directory (intermediate path, not a configured share root)
        if (isset($this->intermediatePaths[$trim]) && (!isset($this->nodesByPath[$trim]) || $this->nodesByPath[$trim]['shareId'] === '')) {
            return $this->listVirtualDirectory($trim);
        }
        $ctx = $this->findShareContext($trim);
        if ($ctx === null) {
            throw new \RuntimeException('no matching share path found: ' . $dir);
        }
        [$sid, $rel] = $ctx;
        if ($rel === '') {
            return $this->listShareRoot($sid, $dir);
        }
        // If path is a configured share root without relative path, list root.
        if (isset($this->nodesByPath[$trim]) && $this->nodesByPath[$trim]['shareId'] !== '') {
            return $this->listShareRoot($sid, $dir);
        }
        $node = $this->resolveInShare($sid, $rel);
        if ($node === null) {
            throw new \RuntimeException('object not found');
        }
        if ((int) ($node['node_type'] ?? 0) !== self::TYPE_DIR) {
            return [];
        }
        $nodeId = (string) ($node['id'] ?? '');
        if ($nodeId === '') {
            return $this->listShareRoot($sid, $dir);
        }
        return $this->listChildren($sid, $nodeId, $dir);
    }

    /**
     * @return array<int,Obj>
     */
    private function listRootDirectory(): array
    {
        $objects = [];
        $addedDirs = [];
        foreach ($this->topNodes as $node) {
            if ($node['virtualPath'] === '' && $node['shareId'] !== '') {
                continue;
            }
            if ($node['virtualPath'] === '') {
                continue;
            }
            $parts = explode('/', $node['virtualPath'], 2);
            $first = $parts[0];
            if (isset($addedDirs[$first])) {
                continue;
            }
            $obj = Obj::dir($first, time());
            $obj->id = '';
            $obj->path = Path::join('/', $first);
            $obj->provider = 'DoubaoShare';
            $objects[] = $obj;
            $addedDirs[$first] = true;
        }
        foreach ($this->directShareIds as $sid) {
            try {
                $shareFiles = $this->listShareRoot($sid, '/');
            } catch (\Throwable) {
                continue;
            }
            foreach ($shareFiles as $o) {
                $objects[] = $o;
            }
        }
        return $objects;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = '';
            $obj->provider = 'DoubaoShare';
            return $obj;
        }
        $trim = trim($path, '/');
        if (isset($this->intermediatePaths[$trim]) && (!isset($this->nodesByPath[$trim]) || $this->nodesByPath[$trim]['shareId'] === '')) {
            $obj = Obj::dir(Path::base($path), time());
            $obj->id = '';
            $obj->path = $path;
            $obj->provider = 'DoubaoShare';
            return $obj;
        }
        $ctx = $this->findShareContext($trim);
        if ($ctx === null) {
            throw new \RuntimeException('object not found');
        }
        [$sid, $rel] = $ctx;
        if ($rel === '') {
            $obj = Obj::dir(Path::base($path), time());
            $obj->id = '';
            $obj->path = $path;
            $obj->provider = 'DoubaoShare';
            return $obj;
        }
        if (isset($this->nodesByPath[$trim]) && $this->nodesByPath[$trim]['shareId'] !== '') {
            $obj = Obj::dir(Path::base($path), time());
            $obj->id = '';
            $obj->path = $path;
            $obj->provider = 'DoubaoShare';
            return $obj;
        }
        $file = $this->resolveInShare($sid, $rel);
        if ($file === null) {
            throw new \RuntimeException('object not found');
        }
        return $this->convertObj($file, $sid, $path);
    }

    private static function contentDisposition(string $name): string
    {
        // Go: url.QueryEscape(name) then replace "+" with "%20"
        $encoded = rawurlencode($name);
        $rfc = '';
        foreach (str_split($name) as $ch) {
            $ord = ord($ch);
            if (($ord >= 0x30 && $ord <= 0x39) || ($ord >= 0x41 && $ord <= 0x5A) || ($ord >= 0x61 && $ord <= 0x7A)
                || in_array($ch, ['-', '.', '_', '~'], true)) {
                $rfc .= $ch;
            } else {
                $rfc .= sprintf('%%%02X', $ord);
            }
        }
        return 'attachment; filename="' . $encoded . '"; filename*=utf-8\'\'' . $rfc;
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $node = $this->resolveNode($path);
        $nodeId = (string) ($node['id'] ?? '');
        $shareId = (string) ($node['_share_id'] ?? '');
        $name = (string) ($node['name'] ?? $file->name);
        $nodeType = (int) ($node['node_type'] ?? 0);
        if ($nodeType === self::TYPE_VIDEO || $nodeType === self::TYPE_AUDIO) {
            $r = $this->request('/samantha/media/get_play_info', 'POST', [
                'key' => (string) ($node['key'] ?? ''),
                'share_id' => $shareId,
                'node_id' => $nodeId,
            ]);
            $url = (string) ($r['data']['original_media_info']['main_url'] ?? '');
        } else {
            $r = $this->request('/samantha/aispace/get_download_info', 'POST', [
                'requests' => [['node_id' => $nodeId]],
            ]);
            $url = (string) ($r['data']['download_infos'][0]['main_url'] ?? '');
        }
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => [
                'User-Agent' => self::UA,
                'Content-Disposition' => self::contentDisposition($name),
            ],
            'contentLength' => $file->size > 0 ? $file->size : (int) ($node['size'] ?? 0),
        ];
    }
}
