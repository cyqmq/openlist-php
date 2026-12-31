<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\App;
use OpenList\Support\Config;
use OpenList\Support\Path;

/**
 * Elasticsearch / OpenSearch REST adapter for the search index.
 *
 * It is the PHP-friendly alternative to Go's embedded Bleve and is selected
 * with search_index=bleve + config.json:
 *
 *   "bleve": {
 *     "engine": "elasticsearch",            // elasticsearch | opensearch | es
 *     "endpoint": "http://127.0.0.1:9200",
 *     "index": "openlist",
 *     "api_key": "",                        // sent as "Authorization: ApiKey ..."
 *     "username": "", "password": ""        // Basic auth when api_key is empty
 *   }
 *
 * No Composer dependencies are required (plain curl + JSON, like
 * MeilisearchService). Document layout matches the Meilisearch backend so the
 * same indexer worker and auto-update sync can drive either backend.
 */
final class ElasticsearchService
{
    private const MAPPINGS = [
        'settings' => [
            'number_of_shards' => 1,
            'number_of_replicas' => 0,
        ],
        'mappings' => [
            'properties' => [
                'id' => ['type' => 'keyword'],
                'parent' => ['type' => 'keyword'],
                'name' => [
                    'type' => 'text',
                    'fields' => [
                        'keyword' => ['type' => 'keyword', 'ignore_above' => 512],
                    ],
                ],
                'is_dir' => ['type' => 'boolean'],
                'size' => ['type' => 'long'],
                'parent_hash' => ['type' => 'keyword'],
                'parent_path_hashes' => ['type' => 'keyword'],
            ],
        ],
    ];

    private App|Config $appOrConfig;
    private string $endpoint;
    private string $engine;
    private string $indexName;
    private string $apiKey;
    private string $username;
    private string $password;
    private bool $insecure;
    private bool $ensured = false;

    public function __construct(App|Config $appOrConfig)
    {
        $this->appOrConfig = $appOrConfig;
        $config = $appOrConfig instanceof App ? $appOrConfig->config : $appOrConfig;
        $cfg = is_array($config->data['bleve'] ?? null) ? $config->data['bleve'] : [];

        $engine = strtolower(trim((string) ($cfg['engine'] ?? 'elasticsearch')));
        $this->engine = $engine !== '' ? $engine : 'elasticsearch';

        $endpoint = trim((string) ($cfg['endpoint'] ?? 'http://127.0.0.1:9200'));
        $this->endpoint = rtrim($endpoint !== '' ? $endpoint : 'http://127.0.0.1:9200', '/');

        $this->indexName = array_key_exists('index', $cfg) ? trim((string) $cfg['index']) : 'openlist';
        $this->apiKey = trim((string) ($cfg['api_key'] ?? ''));
        $this->username = trim((string) ($cfg['username'] ?? ''));
        $this->password = (string) ($cfg['password'] ?? '');
        $this->insecure = (bool) ($config->data['tls_insecure_skip_verify'] ?? false);
    }

    public function engine(): string
    {
        return $this->engine;
    }

    public function indexName(): string
    {
        return $this->indexName;
    }

    private function requireIndex(): string
    {
        if ($this->indexName === '') {
            throw new \RuntimeException('elasticsearch index is blank');
        }
        return rawurlencode($this->indexName);
    }

    public function ensureIndex(): void
    {
        if ($this->ensured) {
            return;
        }
        $idx = $this->requireIndex();
        $res = $this->http('PUT', '/' . $idx, self::MAPPINGS);
        if ($res['status'] >= 200 && $res['status'] < 300) {
            $this->ensured = true;
            return;
        }
        if ($this->isAlreadyExists($res)) {
            $this->ensured = true;
            return;
        }
        $this->assertOk($res, 'elasticsearch create index');
    }

    /**
     * @param array<int,array{parent:string,name:string,is_dir:bool,size:int}> $nodes
     */
    public function addNodes(array $nodes): void
    {
        if ($nodes === []) {
            return;
        }
        $docs = [];
        foreach ($nodes as $n) {
            $docs[] = MeilisearchService::makeDocument(
                (string) $n['parent'],
                (string) $n['name'],
                (bool) $n['is_dir'],
                (int) $n['size']
            );
        }
        $this->addDocuments($docs);
    }

    /**
     * Index documents with the Elasticsearch bulk API.
     *
     * @param array<int,array<string,mixed>> $docs
     */
    public function addDocuments(array $docs): void
    {
        if ($docs === []) {
            return;
        }
        $this->ensureIndex();
        $this->requireIndex();

        $normalized = [];
        foreach ($docs as $doc) {
            if (!is_array($doc)) {
                continue;
            }
            $id = trim((string) ($doc['id'] ?? ''));
            if ($id === '') {
                $name = (string) ($doc['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $generated = MeilisearchService::makeDocument(
                    (string) ($doc['parent'] ?? '/'),
                    $name,
                    (bool) ($doc['is_dir'] ?? false),
                    (int) ($doc['size'] ?? 0)
                );
                $doc = array_merge($generated, $doc);
                $id = (string) $doc['id'];
            }
            $doc['id'] = $id;
            $normalized[] = $doc;
        }
        if ($normalized === []) {
            return;
        }

        foreach (array_chunk($normalized, 500) as $batch) {
            $lines = [];
            foreach ($batch as $doc) {
                $lines[] = json_encode(
                    ['index' => ['_index' => $this->indexName, '_id' => (string) $doc['id']]],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                );
                $lines[] = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $payload = implode("\n", $lines) . "\n";
            $res = $this->http('POST', '/_bulk', $payload, 'application/x-ndjson');
            $this->assertOk($res, 'elasticsearch bulk index');
            $json = is_array($res['json']) ? $res['json'] : [];
            if (!empty($json['errors'])) {
                $detail = 'one or more bulk items failed';
                foreach ((array) ($json['items'] ?? []) as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    foreach ($item as $op) {
                        if (is_array($op) && isset($op['error'])) {
                            $err = $op['error'];
                            if (is_array($err)) {
                                $detail = (string) ($err['reason'] ?? ($err['type'] ?? json_encode($err, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
                            } else {
                                $detail = (string) $err;
                            }
                            break 2;
                        }
                    }
                }
                throw new \RuntimeException('elasticsearch bulk index failed: ' . $detail);
            }
        }
    }

    public function clearAll(): void
    {
        $this->ensureIndex();
        $this->deleteByQuery(['match_all' => new \stdClass()]);
    }

    public function deleteDocument(string $id): void
    {
        $this->ensureIndex();
        $idx = $this->requireIndex();
        if ($id === '') {
            return;
        }
        $res = $this->http('DELETE', '/' . $idx . '/_doc/' . rawurlencode($id) . '?refresh=true');
        if ($res['status'] === 404) {
            return;
        }
        $this->assertOk($res, 'elasticsearch delete document');
    }

    public function deletePrefix(string $path): void
    {
        $this->ensureIndex();
        $path = Path::fixAndClean($path);
        if ($path === '/') {
            $this->clearAll();
            return;
        }
        // Delete the node document itself, then all descendants whose parent hierarchy contains this path.
        $this->deleteDocument(MeilisearchService::hashPath($path));
        $this->deleteByFilter(['parent_path_hashes' => MeilisearchService::hashPath($path)]);
    }

    /**
     * Delete documents matching a field => value/list map, or a raw ES query
     * DSL clause (term/terms/bool/match_all/query_string/match/...).
     *
     * @param array<string,mixed> $filter
     */
    public function deleteByFilter(array $filter): void
    {
        $this->ensureIndex();
        $rawKeys = ['term', 'terms', 'bool', 'match_all', 'query_string', 'match', 'range', 'exists', 'ids'];
        $isRaw = false;
        foreach ($rawKeys as $key) {
            if (array_key_exists($key, $filter)) {
                $isRaw = true;
                break;
            }
        }
        if ($isRaw) {
            $query = $filter;
        } else {
            $clauses = [];
            foreach ($filter as $field => $value) {
                if ($value === null) {
                    continue;
                }
                if (is_array($value)) {
                    $clauses[] = ['terms' => [(string) $field => array_values($value)]];
                } else {
                    $clauses[] = ['term' => [(string) $field => $value]];
                }
            }
            if ($clauses === []) {
                $query = ['match_all' => new \stdClass()];
            } elseif (count($clauses) === 1) {
                $query = $clauses[0];
            } else {
                $query = ['bool' => ['filter' => $clauses]];
            }
        }
        $this->deleteByQuery($query);
    }

    /** @param array<string,mixed> $query */
    private function deleteByQuery(array $query): void
    {
        $idx = $this->requireIndex();
        $res = $this->http('POST', '/' . $idx . '/_delete_by_query?refresh=true&conflicts=proceed', ['query' => $query]);
        $this->assertOk($res, 'elasticsearch delete by query');
        $json = is_array($res['json']) ? $res['json'] : [];
        if (!empty($json['failures']) && is_array($json['failures'])) {
            $first = $json['failures'][0]['cause']['reason'] ?? ($json['failures'][0]['reason'] ?? 'delete by query failed');
            throw new \RuntimeException('elasticsearch delete by query failed: ' . (is_string($first) ? $first : json_encode($first, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        }
        $this->refresh();
    }

    private function refresh(): void
    {
        $idx = $this->requireIndex();
        $res = $this->http('POST', '/' . $idx . '/_refresh');
        $this->assertOk($res, 'elasticsearch refresh');
    }

    /**
     * Documents whose direct parent is $parent (used by auto-update diffing).
     *
     * @return array<int,array<string,mixed>>
     */
    public function getDocumentsByParent(string $parent): array
    {
        $this->ensureIndex();
        $idx = $this->requireIndex();
        $parent = Path::fixAndClean($parent);
        $body = [
            'size' => 10000,
            'query' => ['term' => ['parent_hash' => MeilisearchService::hashPath($parent)]],
        ];
        $res = $this->http('POST', '/' . $idx . '/_search', $body);
        $this->assertOk($res, 'elasticsearch get documents by parent');
        return $this->parseHits($res);
    }

    /** Alias with a more explicit name for sync callers/tests. @return array<int,array<string,mixed>> */
    public function getParentDocuments(string $parent): array
    {
        return $this->getDocumentsByParent($parent);
    }

    /**
     * @return array{content:array<int,array{id:string,parent:string,name:string,is_dir:bool,size:int}>,total:int}
     */
    public function search(string $keywords, string $parent, int $scope, int $page, int $perPage): array
    {
        $this->ensureIndex();
        $idx = $this->requireIndex();
        $page = max(1, $page);
        $perPage = max(1, $perPage);

        $filters = [];
        if ($scope === 1) {
            $filters[] = ['term' => ['is_dir' => true]];
        } elseif ($scope === 2) {
            $filters[] = ['term' => ['is_dir' => false]];
        }
        if ($parent !== '' && $parent !== '/') {
            $filters[] = ['term' => ['parent_path_hashes' => MeilisearchService::hashPath(Path::fixAndClean($parent))]];
        }

        $bool = [];
        $terms = preg_split('/\s+/u', trim($keywords), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($terms !== []) {
            $parts = [];
            foreach ($terms as $term) {
                $parts[] = '*' . self::escapeQueryTerm((string) $term) . '*';
            }
            $bool['must'] = [[
                'query_string' => [
                    'query' => implode(' AND ', $parts),
                    'fields' => ['name', 'name.keyword'],
                    'default_operator' => 'AND',
                    'lenient' => true,
                ],
            ]];
        }
        if ($filters !== []) {
            $bool['filter'] = $filters;
        }
        $query = $bool === [] ? ['match_all' => new \stdClass()] : ['bool' => $bool];

        $body = [
            'from' => ($page - 1) * $perPage,
            'size' => $perPage,
            'track_total_hits' => true,
            'query' => $query,
        ];
        $res = $this->http('POST', '/' . $idx . '/_search', $body);
        $this->assertOk($res, 'elasticsearch search');
        $json = is_array($res['json']) ? $res['json'] : [];
        $hits = is_array($json['hits']['hits'] ?? null) ? $json['hits']['hits'] : [];

        $content = [];
        foreach ($hits as $hit) {
            if (!is_array($hit)) {
                continue;
            }
            $src = is_array($hit['_source'] ?? null) ? $hit['_source'] : [];
            $content[] = [
                'id' => (string) ($src['id'] ?? ($hit['_id'] ?? '')),
                'parent' => (string) ($src['parent'] ?? '/'),
                'name' => (string) ($src['name'] ?? ''),
                'is_dir' => (bool) ($src['is_dir'] ?? false),
                'size' => (int) ($src['size'] ?? 0),
            ];
        }
        $totalRaw = $json['hits']['total'] ?? count($content);
        if (is_array($totalRaw)) {
            $total = (int) ($totalRaw['value'] ?? count($content));
        } else {
            $total = (int) $totalRaw;
        }
        return ['content' => $content, 'total' => $total];
    }

    /** @return array<int,array<string,mixed>> */
    private function parseHits(array $res): array
    {
        $json = is_array($res['json']) ? $res['json'] : [];
        $hits = is_array($json['hits']['hits'] ?? null) ? $json['hits']['hits'] : [];
        $out = [];
        foreach ($hits as $hit) {
            if (!is_array($hit)) {
                continue;
            }
            $src = is_array($hit['_source'] ?? null) ? $hit['_source'] : [];
            if (!isset($src['id']) || (string) $src['id'] === '') {
                $src['id'] = (string) ($hit['_id'] ?? '');
            }
            $out[] = $src;
        }
        return $out;
    }

    /** Escape a keyword for use inside a wildcard query_string term. */
    private static function escapeQueryTerm(string $term): string
    {
        $term = strtolower($term);
        $special = '+-=&|><!(){}[]^"~:\\/*?';
        $out = '';
        $len = strlen($term);
        for ($i = 0; $i < $len; $i++) {
            $c = $term[$i];
            $out .= str_contains($special, $c) ? '\\' . $c : $c;
        }
        return $out;
    }

    /** @param array{status:int,json:mixed,body:string} $res */
    private function isAlreadyExists(array $res): bool
    {
        if ($res['status'] !== 400 && $res['status'] !== 409) {
            return false;
        }
        $json = is_array($res['json'] ?? null) ? $res['json'] : [];
        $err = $json['error'] ?? null;
        $type = '';
        $reason = '';
        if (is_array($err)) {
            $type = (string) ($err['type'] ?? '');
            $reason = (string) ($err['reason'] ?? ($err['root_cause'][0]['reason'] ?? ''));
        } elseif (is_string($err)) {
            $reason = $err;
        }
        $text = strtolower($type . ' ' . $reason . ' ' . (string) ($res['body'] ?? ''));
        return str_contains($text, 'resource_already_exists_exception')
            || str_contains($text, 'index_already_exists_exception')
            || (str_contains($text, 'index') && str_contains($text, 'already exists'));
    }

    /**
     * @param array<string,mixed>|list<mixed>|string|null $body
     * @return array{status:int,json:mixed,body:string}
     */
    private function http(string $method, string $path, mixed $body = null, string $contentType = 'application/json'): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('curl extension is required for elasticsearch');
        }
        $ch = curl_init($this->endpoint . $path);
        $headers = ['Accept: application/json'];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: ApiKey ' . $this->apiKey;
        } elseif ($this->username !== '') {
            $headers[] = 'Authorization: Basic ' . base64_encode($this->username . ':' . $this->password);
        }
        $opts = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
        ];
        if ($body !== null) {
            if (is_string($body) && $contentType === 'application/json') {
                $payload = $body;
            } else {
                $payload = $contentType === 'application/json'
                    ? (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : (string) $body;
            }
            $headers[] = 'Content-Type: ' . $contentType;
            $opts[CURLOPT_POSTFIELDS] = $payload;
        } elseif (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'], true)) {
            $opts[CURLOPT_POSTFIELDS] = '';
        }
        if ($this->insecure) {
            $opts[CURLOPT_SSL_VERIFYPEER] = false;
            $opts[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $out = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($out === false) {
            throw new \RuntimeException('elasticsearch request failed: ' . $err);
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
        $detail = self::errorDetail($res);
        throw new \RuntimeException(
            $action . ' failed, status: ' . $res['status'] . ($detail !== '' ? ', message: ' . $detail : '')
        );
    }

    /** @param array{status:int,json:mixed,body:string} $res */
    private static function errorDetail(array $res): string
    {
        $json = is_array($res['json'] ?? null) ? $res['json'] : [];
        $err = $json['error'] ?? null;
        $detail = '';
        if (is_array($err)) {
            $type = (string) ($err['type'] ?? '');
            $reason = (string) ($err['reason'] ?? '');
            if ($reason === '' && isset($err['root_cause'][0]['reason'])) {
                $reason = (string) $err['root_cause'][0]['reason'];
            }
            $detail = $reason !== '' ? $reason : $type;
            if ($type !== '' && $reason !== '' && !str_contains($reason, $type)) {
                $detail = $type . ': ' . $reason;
            }
        } elseif (is_string($err)) {
            $detail = $err;
        }
        if ($detail === '') {
            $msg = (string) ($json['message'] ?? '');
            $detail = $msg !== '' ? $msg : trim((string) ($res['body'] ?? ''));
        }
        if (strlen($detail) > 300) {
            $detail = substr($detail, 0, 300);
        }
        return $detail;
    }
}
