<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\App;
use OpenList\Support\Config;
use OpenList\Support\Path;

/**
 * Meilisearch backend for the search index (port of internal/search/meilisearch).
 *
 * Document layout matches Go: id/parent_hash/parent_path_hashes are SHA1 of
 * virtual paths; parent_path_hashes contains the hash hierarchy from "/" down
 * to the direct parent so descendants can be filtered without walking.
 *
 * Settings come from config.json "meilisearch" (host, api_key, index), which
 * are also overridable via OPENLIST_MEILISEARCH_* env vars.
 */
final class MeilisearchService
{
    private App|Config $appOrConfig;
    private string $host;
    private string $apiKey;
    private string $indexUid;
    private bool $ensured = false;

    public function __construct(App|Config $appOrConfig)
    {
        $this->appOrConfig = $appOrConfig;
        $config = $appOrConfig instanceof App ? $appOrConfig->config : $appOrConfig;
        $cfg = is_array($config->data['meilisearch'] ?? null) ? $config->data['meilisearch'] : [];
        $host = trim((string) ($cfg['host'] ?? 'http://localhost:7700'));
        $this->host = rtrim($host !== '' ? $host : 'http://localhost:7700', '/');
        $this->apiKey = (string) ($cfg['api_key'] ?? '');
        $this->indexUid = trim((string) ($cfg['index'] ?? ''));
    }

    public static function hashPath(string $path): string
    {
        return sha1($path);
    }

    /** @return array<int,string> */
    public static function pathHierarchy(string $path): array
    {
        if ($path === '' || $path === '/') {
            return ['/'];
        }
        $path = Path::fixAndClean($path);
        $out = ['/'];
        $current = '';
        foreach (explode('/', trim($path, '/')) as $part) {
            if ($part === '') {
                continue;
            }
            $current .= '/' . $part;
            $out[] = $current;
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public static function makeDocument(string $parent, string $name, bool $isDir, int $size): array
    {
        $parent = Path::fixAndClean($parent);
        $nodePath = Path::join($parent, $name);
        $parentHashes = [];
        foreach (self::pathHierarchy($parent) as $p) {
            $parentHashes[] = self::hashPath($p);
        }
        return [
            'id' => self::hashPath($nodePath),
            'parent' => $parent,
            'name' => $name,
            'is_dir' => $isDir,
            'size' => $isDir ? 0 : $size,
            'parent_hash' => self::hashPath($parent),
            'parent_path_hashes' => $parentHashes,
        ];
    }

    private function requireIndex(): string
    {
        if ($this->indexUid === '') {
            throw new \RuntimeException('meilisearch index is blank');
        }
        return rawurlencode($this->indexUid);
    }

    public function ensureIndex(): void
    {
        if ($this->ensured) {
            return;
        }
        $uid = $this->requireIndex();
        $res = $this->http('GET', '/indexes/' . $uid);
        if ($res['status'] === 404 && $this->isIndexNotFound($res)) {
            $created = $this->http('POST', '/indexes', ['uid' => $this->indexUid, 'primaryKey' => 'id']);
            $this->assertOk($created, 'meilisearch create index');
            $this->waitTask($created['json'], 'meilisearch create index');
        } else {
            $this->assertOk($res, 'meilisearch get index');
        }

        $requiredFilterable = ['parent', 'is_dir', 'name', 'parent_hash', 'parent_path_hashes'];
        $cur = $this->http('GET', '/indexes/' . $uid . '/settings/filterable-attributes');
        $this->assertOk($cur, 'meilisearch get filterable attributes');
        $have = is_array($cur['json']) ? $cur['json'] : [];
        $missing = array_diff($requiredFilterable, $have);
        if ($missing !== []) {
            $upd = $this->http('PUT', '/indexes/' . $uid . '/settings/filterable-attributes', $requiredFilterable);
            $this->assertOk($upd, 'meilisearch update filterable attributes');
            $this->waitTask($upd['json'], 'meilisearch update filterable attributes');
        }

        $requiredSearchable = ['name'];
        $cur = $this->http('GET', '/indexes/' . $uid . '/settings/searchable-attributes');
        $this->assertOk($cur, 'meilisearch get searchable attributes');
        $have = is_array($cur['json']) ? $cur['json'] : [];
        if (array_diff($requiredSearchable, $have) !== []) {
            $upd = $this->http('PUT', '/indexes/' . $uid . '/settings/searchable-attributes', $requiredSearchable);
            $this->assertOk($upd, 'meilisearch update searchable attributes');
            $this->waitTask($upd['json'], 'meilisearch update searchable attributes');
        }

        $cur = $this->http('GET', '/indexes/' . $uid . '/settings/pagination');
        $this->assertOk($cur, 'meilisearch get pagination settings');
        $maxHits = is_array($cur['json']) ? (int) ($cur['json']['maxTotalHits'] ?? 0) : 0;
        if ($maxHits !== 2147483647) {
            $upd = $this->http('PUT', '/indexes/' . $uid . '/settings/pagination', ['maxTotalHits' => 2147483647]);
            $this->assertOk($upd, 'meilisearch update pagination settings');
            $this->waitTask($upd['json'], 'meilisearch update pagination settings');
        }
        $this->ensured = true;
    }

    /**
     * @param array<int,array{parent:string,name:string,is_dir:bool,size:int}> $nodes
     */
    public function addNodes(array $nodes): void
    {
        if ($nodes === []) {
            return;
        }
        $this->ensureIndex();
        $uid = $this->requireIndex();
        $docs = [];
        foreach ($nodes as $n) {
            $docs[] = self::makeDocument((string) $n['parent'], (string) $n['name'], (bool) $n['is_dir'], (int) $n['size']);
        }
        $this->addDocuments($docs);
    }

    /** @param array<int,array<string,mixed>> $docs */
    public function addDocuments(array $docs): void
    {
        if ($docs === []) {
            return;
        }
        $this->ensureIndex();
        $uid = $this->requireIndex();
        foreach (array_chunk($docs, 10000) as $batch) {
            $res = $this->http('POST', '/indexes/' . $uid . '/documents', array_values($batch));
            $this->assertOk($res, 'meilisearch add documents');
        }
    }

    public function clearAll(): void
    {
        $this->ensureIndex();
        $uid = $this->requireIndex();
        $res = $this->http('DELETE', '/indexes/' . $uid . '/documents');
        $this->assertOk($res, 'meilisearch clear documents');
    }

    public function deletePrefix(string $path): void
    {
        $this->ensureIndex();
        $uid = $this->requireIndex();
        $path = Path::fixAndClean($path);
        if ($path === '/') {
            $this->clearAll();
            return;
        }
        // Delete the node document itself.
        $del = $this->http('DELETE', '/indexes/' . $uid . '/documents/' . rawurlencode(self::hashPath($path)));
        if ($del['status'] !== 404) {
            $this->assertOk($del, 'meilisearch delete document');
        }
        // Delete all descendants whose parent hierarchy contains this path.
        $filter = "parent_path_hashes = '" . self::hashPath($path) . "'";
        $res = $this->http('POST', '/indexes/' . $uid . '/documents/delete', ['filter' => $filter]);
        $this->assertOk($res, 'meilisearch delete documents by filter');
    }

    /**
     * Documents whose direct parent is $parent (used by auto-update diffing).
     * @return array<int,array<string,mixed>>
     */
    public function getDocumentsByParent(string $parent): array
    {
        $this->ensureIndex();
        $uid = $this->requireIndex();
        $parent = Path::fixAndClean($parent);
        $filter = "parent_hash = '" . self::hashPath($parent) . "'";
        $path = '/indexes/' . $uid . '/documents?limit=10000&filter=' . rawurlencode($filter);
        $res = $this->http('GET', $path);
        $this->assertOk($res, 'meilisearch get documents by parent');
        $json = is_array($res['json']) ? $res['json'] : [];
        $results = $json['results'] ?? $json;
        return is_array($results) ? array_values(array_filter($results, 'is_array')) : [];
    }

    /**
     * @return array{0:array<int,array{parent:string,name:string,is_dir:bool,size:int}>,1:int}
     */
    public function search(string $keywords, string $parent, int $scope, int $page, int $perPage): array
    {
        $this->ensureIndex();
        $uid = $this->requireIndex();
        $body = [
            'q' => $keywords,
            'attributesToSearchOn' => ['name'],
            'page' => 1,
            'hitsPerPage' => 5000,
        ];
        $filters = [];
        if ($scope === 1) {
            $filters[] = 'is_dir = true';
        } elseif ($scope === 2) {
            $filters[] = 'is_dir = false';
        }
        if ($parent !== '' && $parent !== '/') {
            $filters[] = "parent_path_hashes = '" . self::hashPath($parent) . "'";
        }
        if ($filters !== []) {
            $body['filter'] = implode(' AND ', $filters);
        }
        $res = $this->http('POST', '/indexes/' . $uid . '/search', $body);
        $this->assertOk($res, 'meilisearch search');
        $json = is_array($res['json']) ? $res['json'] : [];
        $hits = is_array($json['hits'] ?? null) ? $json['hits'] : [];
        $nodes = [];
        foreach ($hits as $h) {
            if (!is_array($h)) {
                continue;
            }
            $nodes[] = [
                'parent' => (string) ($h['parent'] ?? '/'),
                'name' => (string) ($h['name'] ?? ''),
                'is_dir' => (bool) ($h['is_dir'] ?? false),
                'size' => (int) ($h['size'] ?? 0),
            ];
        }
        $total = $json['totalHits'] ?? $json['estimatedTotalHits'] ?? count($nodes);
        return [$nodes, (int) $total];
    }

    /** @param array<string,mixed> $res */
    private function isIndexNotFound(array $res): bool
    {
        $json = is_array($res['json'] ?? null) ? $res['json'] : [];
        $code = strtolower((string) ($json['code'] ?? ''));
        $msg = strtolower((string) ($json['message'] ?? ''));
        return $code === 'index_not_found' || (str_contains($msg, 'index') && str_contains($msg, 'not found'));
    }

    /**
     * @param mixed $task response with taskUid/uid (or a direct task object)
     */
    private function waitTask(mixed $task, string $action, float $timeoutSec = 15.0): void
    {
        if (is_array($task) && isset($task['status']) && is_string($task['status'])) {
            $status = strtolower($task['status']);
            if ($status === 'succeeded') {
                return;
            }
            if ($status === 'failed') {
                throw new \RuntimeException($action . ' failed: ' . (string) ($task['error']['message'] ?? 'task failed'));
            }
        }
        $uid = null;
        if (is_array($task)) {
            $uid = $task['taskUid'] ?? ($task['uid'] ?? null);
        }
        if ($uid === null) {
            // No task payload: nothing to wait for.
            return;
        }
        $deadline = microtime(true) + $timeoutSec;
        while (microtime(true) < $deadline) {
            $res = $this->http('GET', '/tasks/' . rawurlencode((string) $uid));
            $this->assertOk($res, $action . ' task status');
            $j = is_array($res['json']) ? $res['json'] : [];
            $status = strtolower((string) ($j['status'] ?? ''));
            if ($status === 'succeeded') {
                return;
            }
            if ($status === 'failed' || $status === 'canceled') {
                throw new \RuntimeException($action . ' failed: ' . (string) ($j['error']['message'] ?? 'task ' . $status));
            }
            usleep(100000);
        }
        throw new \RuntimeException($action . ' timed out waiting for task ' . $uid);
    }

    /**
     * @param array<string,mixed>|list<mixed>|null $body
     * @return array{status:int,json:mixed,body:string}
     */
    private function http(string $method, string $path, mixed $body = null): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('curl extension is required for meilisearch');
        }
        $ch = curl_init($this->host . $path);
        $headers = ['Accept: application/json'];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }
        $opts = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_HTTPHEADER] = $headers;
        } elseif (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'], true)) {
            $opts[CURLOPT_POSTFIELDS] = '';
        }
        curl_setopt_array($ch, $opts);
        $out = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($out === false) {
            throw new \RuntimeException('meilisearch request failed: ' . $err);
        }
        $text = (string) $out;
        $json = $text !== '' ? json_decode($text, true) : null;
        return ['status' => $status, 'json' => $json, 'body' => $text];
    }

    /** @param array{status:int,json:mixed,body:string} $res */
    private function assertOk(array $res, string $action): void
    {
        if ($res['status'] >= 200 && $res['status'] < 300) {
            return;
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $detail = (string) ($json['message'] ?? ($json['error'] ?? trim($res['body'])));
        if (strlen($detail) > 300) {
            $detail = substr($detail, 0, 300);
        }
        throw new \RuntimeException($action . ' failed, status: ' . $res['status'] . ($detail !== '' ? ', message: ' . $detail : ''));
    }
}
