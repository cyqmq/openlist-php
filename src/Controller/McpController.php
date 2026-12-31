<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Driver\DriverRegistry;
use OpenList\Fs\Fs;
use OpenList\Fs\MediaService;
use OpenList\Fs\Obj;
use OpenList\Fs\Policy;
use OpenList\Fs\Types;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\McpEventStore;
use OpenList\Support\McpSessionStore;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of server/mcp (Streamable HTTP MCP server at /mcp, admin only).
 *
 * Requires config.json "mcp": {"enable": true} (or OPENLIST_MCP_ENABLE=true).
 * Implements initialize, ping, notifications/initialized, tools/list and
 * tools/call (openlist.fs.list, openlist.fs.get, openlist.fs.link).
 */
final class McpController
{
    public const PROTOCOL_VERSION = '2025-11-25';
    private const SUPPORTED_VERSIONS = ['2025-11-25', '2025-06-18'];
    private const SESSION_HEADER = 'mcp-session-id';
    private const PROTOCOL_HEADER = 'mcp-protocol-version';
    private const SERVER_VERSION = 'v4.2.10';

    private App $app;
    /** @var bool whether the current POST response should be framed as a single SSE event */
    private bool $sse = false;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function enabled(): bool
    {
        $cfg = $this->app->config->get('mcp', []);
        return is_array($cfg) && !empty($cfg['enable']);
    }

    public function handle(Request $request): Response
    {
        if (!$this->enabled()) {
            return Response::error('MCP server is not enabled', 403);
        }
        try {
            $user = $this->app->auth->authenticate($request, false);
        } catch (ApiException $e) {
            return Response::error($e->getMessage(), $e->apiCode);
        }
        if (!Users::isAdmin($user)) {
            return Response::error('You are not an admin', 403);
        }
        $this->app->user = $user;
        $method = strtoupper($request->method);
        if ($method === 'GET') {
            return $this->handleGet($request, $user);
        }
        if ($method === 'POST') {
            return $this->handlePost($request, $user);
        }
        if ($method === 'DELETE') {
            return $this->handleDelete($request, $user);
        }
        return Response::raw('Method Not Allowed', 'text/plain', 405)->withHeader('Allow', 'POST, DELETE');
    }

    // ------------------------------------------------------------------
    // HTTP / JSON-RPC helpers
    // ------------------------------------------------------------------

    private function emptyResponse(int $status, array $headers = []): Response
    {
        $r = new Response();
        $r->status = $status;
        $r->body = '';
        $r->headers = $headers;
        return $r;
    }

    private function encodeRpcPayload(array $payload, int $status, array $headers = []): Response
    {
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($this->sse) {
            $r = Response::raw("event: message\ndata: " . $json . "\n\n", 'text/event-stream; charset=utf-8', $status);
        } else {
            $r = Response::raw($json, 'application/json; charset=utf-8', $status);
        }
        foreach ($headers as $k => $v) {
            $r->headers[$k] = $v;
        }
        return $r;
    }

    private function jsonRpcResult(int $status, mixed $id, mixed $result, array $headers = []): Response
    {
        return $this->encodeRpcPayload(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], $status, $headers);
    }

    private function jsonRpcError(int $status, mixed $id, int $code, string $message): Response
    {
        return $this->encodeRpcPayload(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], $status);
    }

    private function requestScheme(Request $request): string
    {
        $xfp = strtolower(trim($request->header('x-forwarded-proto')));
        if ($xfp === 'https') {
            return 'https';
        }
        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off' && $https !== '0') {
            return 'https';
        }
        return 'http';
    }

    private static function parseHostPort(string $host, ?int $port): string
    {
        $host = strtolower(trim($host));
        if ($port !== null) {
            return $host . ':' . $port;
        }
        return $host;
    }

    private function validateOrigin(Request $request): bool
    {
        $origin = trim($request->header('origin'));
        if ($origin === '') {
            return true;
        }
        $o = parse_url($origin);
        if (!is_array($o) || empty($o['host']) || empty($o['scheme'])) {
            return false;
        }
        $originHost = self::parseHostPort((string) $o['host'], isset($o['port']) ? (int) $o['port'] : null);
        $originScheme = strtolower((string) $o['scheme']);
        $reqHost = strtolower(trim($request->header('host')));
        if ($reqHost !== '' && strcasecmp($originHost, $reqHost) === 0 && strcasecmp($originScheme, $this->requestScheme($request)) === 0) {
            return true;
        }
        $site = $this->app->config->siteUrl();
        if ($site !== '') {
            $s = parse_url($site);
            if (is_array($s) && !empty($s['host']) && !empty($s['scheme'])) {
                $siteHost = self::parseHostPort((string) $s['host'], isset($s['port']) ? (int) $s['port'] : null);
                if (strcasecmp($originHost, $siteHost) === 0 && strcasecmp($originScheme, (string) $s['scheme']) === 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array{json:bool,sse:bool} */
    private static function acceptKinds(string $accept): array
    {
        $hasJson = false;
        $hasSse = false;
        if (trim($accept) === '') {
            return ['json' => false, 'sse' => false];
        }
        foreach (explode(',', $accept) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $segs = explode(';', $part);
            $mediaType = strtolower(trim(array_shift($segs)));
            $qZero = false;
            foreach ($segs as $seg) {
                $seg = trim($seg);
                if (stripos($seg, 'q=') === 0) {
                    $q = (float) substr($seg, 2);
                    if ($q === 0.0) {
                        $qZero = true;
                    }
                }
            }
            if ($qZero) {
                continue;
            }
            if ($mediaType === '*/*') {
                $hasJson = true;
                $hasSse = true;
            } elseif ($mediaType === 'application/*' || $mediaType === 'application/json') {
                $hasJson = true;
            } elseif ($mediaType === 'text/*' || $mediaType === 'text/event-stream') {
                $hasSse = true;
            }
        }
        return ['json' => $hasJson, 'sse' => $hasSse];
    }

    private static function acceptsStreamableHttp(string $accept): bool
    {
        $k = self::acceptKinds($accept);
        return $k['json'] || $k['sse'];
    }

    private static function wantsSse(string $accept): bool
    {
        $k = self::acceptKinds($accept);
        return $k['sse'] && !$k['json'];
    }

    private static function negotiateProtocolVersion(string $requested): string
    {
        return in_array($requested, self::SUPPORTED_VERSIONS, true) ? $requested : self::PROTOCOL_VERSION;
    }

    private function validateRequestProtocolVersion(string $requested, string $negotiated): bool
    {
        if ($requested === '') {
            return in_array($negotiated, self::SUPPORTED_VERSIONS, true);
        }
        if (!in_array($requested, self::SUPPORTED_VERSIONS, true)) {
            return false;
        }
        return $negotiated === '' || $requested === $negotiated;
    }

    private function sessions(): McpSessionStore
    {
        return new McpSessionStore($this->app->config);
    }

    // ------------------------------------------------------------------
    // GET / DELETE handlers
    // ------------------------------------------------------------------

    private function handleGet(Request $request, array $user): Response
    {
        if (!$this->validateOrigin($request)) {
            return $this->emptyResponse(403);
        }
        $sid = trim($request->header(self::SESSION_HEADER));
        if ($sid === '') {
            return $this->emptyResponse(405, ['Allow' => 'POST, DELETE']);
        }
        $accept = self::acceptKinds($request->header('accept'));
        if (!$accept['sse']) {
            return $this->emptyResponse(406, ['Allow' => 'POST, DELETE']);
        }
        $session = $this->sessions()->get($sid);
        if ($session === null) {
            return $this->emptyResponse(404);
        }
        if ((int) ($session['user_id'] ?? 0) !== (int) ($user['id'] ?? 0)) {
            return $this->emptyResponse(404);
        }
        $protocolHeader = trim($request->header(self::PROTOCOL_HEADER));
        $negotiated = (string) ($session['protocol_version'] ?? '');
        if (!$this->validateRequestProtocolVersion($protocolHeader, $negotiated)) {
            return $this->jsonRpcError(400, null, -32000, 'missing or unsupported MCP protocol version');
        }
        $events = new McpEventStore($this->app->config);
        $events->pruneExpired();
        $timeout = $this->sseOption('sse_timeout', 'OPENLIST_MCP_SSE_TIMEOUT', 60, 1, 3600);
        $heartbeat = $this->sseOption('sse_heartbeat', 'OPENLIST_MCP_SSE_HEARTBEAT', 15, 1, 300);
        $response = $this->emptyResponse(200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
            'MCP-Session-Id' => $sid,
        ]);
        $response->stream = function (Response $r) use ($events, $sid, $user, $timeout, $heartbeat): void {
            $this->streamSse($events, $sid, $user, $timeout, $heartbeat);
        };
        return $response;
    }

    private function sseOption(string $cfgKey, string $envKey, int $default, int $min, int $max): int
    {
        $value = null;
        $cfg = $this->app->config->get('mcp', []);
        if (is_array($cfg) && array_key_exists($cfgKey, $cfg)) {
            $value = $cfg[$cfgKey];
        }
        $env = getenv($envKey);
        if ($env !== false && trim((string) $env) !== '') {
            $value = trim((string) $env);
        }
        if ($value === null || $value === '' || !is_numeric($value)) {
            return $default;
        }
        $n = (int) $value;
        if ($n < $min) {
            $n = $min;
        }
        if ($n > $max) {
            $n = $max;
        }
        return $n;
    }

    /**
     * Bounded persistent SSE stream for GET /mcp (session bound).
     *
     * Emits keep-alive comments and drains queued JSON-RPC notifications from
     * McpEventStore. The stream terminates on client disconnect, timeout, or
     * session deletion/expiry, and always removes its stream marker.
     */
    private function streamSse(McpEventStore $events, string $sid, array $user, int $timeout, int $heartbeat): void
    {
        @ini_set('zlib.output_compression', '0');
        $events->markStream($sid);
        $store = $this->sessions();
        $deadline = microtime(true) + $timeout;
        $lastBeat = microtime(true);
        $lastSessionCheck = microtime(true);
        try {
            echo "retry: 3000\n\n";
            echo ": connected\n\n";
            if (ob_get_level() > 0) {
                @ob_flush();
            }
            @flush();
            while (true) {
                if (connection_aborted()) {
                    break;
                }
                $drained = $events->drain($sid, McpEventStore::MAX_BATCH);
                if ($drained !== []) {
                    foreach ($drained as $json) {
                        echo "event: message\ndata: " . $json . "\n\n";
                    }
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    @flush();
                    $lastBeat = microtime(true);
                }
                $now = microtime(true);
                if ($now >= $deadline) {
                    break;
                }
                if (($now - $lastSessionCheck) >= 1.0) {
                    $session = $store->get($sid);
                    if ($session === null || (int) ($session['user_id'] ?? 0) !== (int) ($user['id'] ?? 0)) {
                        break;
                    }
                    $lastSessionCheck = $now;
                }
                if (($now - $lastBeat) >= $heartbeat) {
                    echo ": keep-alive\n\n";
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    @flush();
                    $lastBeat = $now;
                }
                usleep(100000);
            }
        } finally {
            $events->clearStream($sid);
        }
    }

    private function handleDelete(Request $request, array $user): Response
    {
        if (!$this->validateOrigin($request)) {
            return $this->emptyResponse(403);
        }
        $sid = trim($request->header(self::SESSION_HEADER));
        $session = $this->sessions()->get($sid);
        if ($session === null) {
            return $this->emptyResponse(404);
        }
        if ((int) ($session['user_id'] ?? 0) !== (int) ($user['id'] ?? 0)) {
            return $this->emptyResponse(404);
        }
        $this->sessions()->delete($sid);
        (new McpEventStore($this->app->config))->clear($sid);
        return $this->emptyResponse(204);
    }

    // ------------------------------------------------------------------
    // POST handler / dispatch
    // ------------------------------------------------------------------

    private function handlePost(Request $request, array $user): Response
    {
        if (!$this->validateOrigin($request)) {
            return $this->emptyResponse(403);
        }
        $acceptHeader = $request->header('accept');
        if (!self::acceptsStreamableHttp($acceptHeader)) {
            return $this->jsonRpcError(406, null, -32000, 'Not Acceptable: client must accept both application/json and text/event-stream');
        }
        $this->sse = self::wantsSse($acceptHeader);
        $raw = $request->rawBody();
        if (strlen($raw) > (1 << 20)) {
            return $this->jsonRpcError(413, null, -32600, 'request body too large');
        }
        $obj = json_decode($raw);
        if (!($obj instanceof \stdClass)) {
            return $this->jsonRpcError(400, null, -32700, 'parse error');
        }
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            return $this->jsonRpcError(400, null, -32700, 'parse error');
        }
        $reqId = array_key_exists('id', $body) ? $body['id'] : null;
        $jsonrpc = $body['jsonrpc'] ?? null;
        if (!is_string($jsonrpc) || $jsonrpc !== '2.0') {
            return $this->jsonRpcError(400, $reqId, -32600, 'invalid request');
        }
        $method = $body['method'] ?? null;
        if (!is_string($method)) {
            $method = '';
        }
        $params = array_key_exists('params', $body) ? $body['params'] : null;

        if ($method === 'initialize') {
            return $this->handleInitialize($request, $user, $reqId, $params);
        }

        $sid = trim($request->header(self::SESSION_HEADER));
        if ($sid === '') {
            return $this->jsonRpcError(400, $reqId, -32000, 'missing MCP session');
        }
        $session = $this->sessions()->get($sid);
        if ($session === null) {
            return $this->jsonRpcError(404, $reqId, -32001, 'session not found');
        }
        if ((int) ($session['user_id'] ?? 0) !== (int) ($user['id'] ?? 0)) {
            return $this->jsonRpcError(404, $reqId, -32001, 'session not found');
        }
        $protocolHeader = trim($request->header(self::PROTOCOL_HEADER));
        $negotiated = (string) ($session['protocol_version'] ?? '');
        if (!$this->validateRequestProtocolVersion($protocolHeader, $negotiated)) {
            return $this->jsonRpcError(400, $reqId, -32000, 'missing or unsupported MCP protocol version');
        }

        switch ($method) {
            case 'ping':
                return $this->jsonRpcResult(200, $reqId, new \stdClass());
            case 'notifications/initialized':
                $this->sessions()->markInitialized($sid);
                return $this->emptyResponse(202);
            case 'tools/list':
                if (!$this->sessions()->sessionInitialized($sid)) {
                    return $this->jsonRpcError(400, $reqId, -32002, 'MCP session not initialized');
                }
                return $this->handleToolsList($reqId, $params);
            case 'tools/call':
                if (!$this->sessions()->sessionInitialized($sid)) {
                    return $this->jsonRpcError(400, $reqId, -32002, 'MCP session not initialized');
                }
                return $this->handleToolsCall($request, $user, $reqId, $params);
            case 'resources/list':
                if (!$this->sessions()->sessionInitialized($sid)) {
                    return $this->jsonRpcError(400, $reqId, -32002, 'MCP session not initialized');
                }
                return $this->handleResourcesList($reqId, $params);
            case 'resources/templates/list':
                if (!$this->sessions()->sessionInitialized($sid)) {
                    return $this->jsonRpcError(400, $reqId, -32002, 'MCP session not initialized');
                }
                return $this->handleResourcesTemplatesList($reqId, $params);
            case 'resources/read':
                if (!$this->sessions()->sessionInitialized($sid)) {
                    return $this->jsonRpcError(400, $reqId, -32002, 'MCP session not initialized');
                }
                return $this->handleResourcesRead($user, $reqId, $params);
            case 'resources/subscribe':
                if (!$this->sessions()->sessionInitialized($sid)) {
                    return $this->jsonRpcError(400, $reqId, -32002, 'MCP session not initialized');
                }
                return $this->handleResourcesSubscribe($user, $sid, $reqId, $params, false);
            case 'resources/unsubscribe':
                if (!$this->sessions()->sessionInitialized($sid)) {
                    return $this->jsonRpcError(400, $reqId, -32002, 'MCP session not initialized');
                }
                return $this->handleResourcesSubscribe($user, $sid, $reqId, $params, true);
            case 'prompts/list':
                if (!$this->sessions()->sessionInitialized($sid)) {
                    return $this->jsonRpcError(400, $reqId, -32002, 'MCP session not initialized');
                }
                return $this->handlePromptsList($reqId, $params);
            case 'prompts/get':
                if (!$this->sessions()->sessionInitialized($sid)) {
                    return $this->jsonRpcError(400, $reqId, -32002, 'MCP session not initialized');
                }
                return $this->handlePromptsGet($reqId, $params);
            default:
                return $this->jsonRpcError(200, $reqId, -32601, 'method "' . $method . '" not implemented yet');
        }
    }

    private function handleInitialize(Request $request, array $user, mixed $reqId, mixed $params): Response
    {
        $protocolRequested = '';
        if ($params !== null) {
            if (!is_array($params) || (array_is_list($params) && $params !== [])) {
                return $this->jsonRpcError(400, $reqId, -32602, 'invalid initialize params');
            }
            $pv = $params['protocolVersion'] ?? '';
            if ($pv !== null && !is_string($pv)) {
                return $this->jsonRpcError(400, $reqId, -32602, 'invalid initialize params');
            }
            $protocolRequested = (string) ($pv ?? '');
        }
        $protocolVersion = self::negotiateProtocolVersion($protocolRequested);
        $store = $this->sessions();
        $session = $store->initialize((int) ($user['id'] ?? 0), trim($request->header(self::SESSION_HEADER)), $protocolVersion);
        $result = [
            'protocolVersion' => $protocolVersion,
            'capabilities' => [
                'tools' => ['listChanged' => false],
                'resources' => ['subscribe' => true, 'listChanged' => false],
                'prompts' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'OpenList MCP',
                'version' => self::SERVER_VERSION,
            ],
            'instructions' => 'Complete initialization with notifications/initialized, then use tools/list and tools/call. Available tools include openlist.fs.list, openlist.fs.get, and openlist.fs.link. Read-only resources and prompt templates are available via resources/list, resources/read, resources/subscribe, resources/unsubscribe, prompts/list and prompts/get. Subscribed resources emit notifications/resources/updated on GET /mcp SSE streams when storages or media scan paths change.',
        ];
        return $this->jsonRpcResult(200, $reqId, $result, ['MCP-Session-Id' => (string) $session['id']]);
    }

    // ------------------------------------------------------------------
    // tools/list
    // ------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    private function tools(): array
    {
        return [
            [
                'name' => 'openlist.fs.list',
                'title' => 'OpenList FS List',
                'description' => 'List files and directories under a mount path that the current user can access.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'Mount path to list, for example "/" or "/movies".'],
                        'refresh' => ['type' => 'boolean', 'description' => 'Refresh the directory listing before returning results.'],
                        'password' => ['type' => 'string', 'description' => 'Optional password for protected paths.'],
                        'page' => ['type' => 'integer', 'description' => '1-based page number.'],
                        'per_page' => ['type' => 'integer', 'description' => 'Page size.'],
                    ],
                    'required' => ['path'],
                ],
            ],
            [
                'name' => 'openlist.fs.get',
                'title' => 'OpenList FS Get',
                'description' => 'Get file or directory details for a mount path that the current user can access.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'Mount path to inspect, for example "/movies/demo.mp4".'],
                        'password' => ['type' => 'string', 'description' => 'Optional password for protected paths.'],
                    ],
                    'required' => ['path'],
                ],
            ],
            [
                'name' => 'openlist.fs.link',
                'title' => 'OpenList FS Link',
                'description' => 'Return usable link information for a file path that the current user can access.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'File mount path, for example "/movies/demo.mp4".'],
                        'password' => ['type' => 'string', 'description' => 'Optional password for protected paths.'],
                        'type' => ['type' => 'string', 'description' => 'Optional link type forwarded to storage drivers.'],
                    ],
                    'required' => ['path'],
                ],
            ],
        ];
    }

    private function handleToolsList(mixed $reqId, mixed $params): Response
    {
        if ($params !== null && (!is_array($params) || (array_is_list($params) && $params !== []))) {
            return $this->jsonRpcError(200, $reqId, -32602, 'invalid tools/list params');
        }
        return $this->jsonRpcResult(200, $reqId, ['tools' => $this->tools()]);
    }

    // ------------------------------------------------------------------
    // resources/list, resources/templates/list, resources/read
    // ------------------------------------------------------------------

    /** @param array<string,mixed> $s */
    private function storageResourceMeta(array $s): array
    {
        return [
            'id' => (int) ($s['id'] ?? 0),
            'mount_path' => (string) ($s['mount_path'] ?? ''),
            'order' => (int) ($s['order'] ?? 0),
            'driver' => (string) ($s['driver'] ?? ''),
            'status' => (string) ($s['status'] ?? ''),
            'remark' => (string) ($s['remark'] ?? ''),
            'modified' => (string) ($s['modified'] ?? ''),
            'disabled' => (bool) ($s['disabled'] ?? false),
            'web_proxy' => (bool) ($s['web_proxy'] ?? false),
            'webdav_policy' => (string) ($s['webdav_policy'] ?? ''),
            'enable_sign' => (bool) ($s['enable_sign'] ?? false),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function resources(): array
    {
        $out = [
            [
                'uri' => 'openlist://server/info',
                'name' => 'OpenList Server Info',
                'description' => 'Read-only OpenList server, enabled storage and media library summary metadata.',
                'mimeType' => 'application/json',
            ],
            [
                'uri' => 'openlist://storages',
                'name' => 'OpenList Storages',
                'description' => 'Enabled OpenList storage mounts and non-sensitive storage metadata.',
                'mimeType' => 'application/json',
            ],
            [
                'uri' => 'openlist://media/scan-paths',
                'name' => 'OpenList Media Scan Paths',
                'description' => 'Configured media library scan paths (read-only).',
                'mimeType' => 'application/json',
            ],
        ];
        foreach ($this->app->store->enabledStorages() as $s) {
            $mount = (string) ($s['mount_path'] ?? '/');
            $driver = (string) ($s['driver'] ?? '');
            $out[] = [
                'uri' => 'openlist://storage/' . (int) ($s['id'] ?? 0),
                'name' => 'Storage ' . $mount,
                'description' => 'Read-only metadata for storage mount ' . $mount . ($driver !== '' ? ' (' . $driver . ')' : '') . '.',
                'mimeType' => 'application/json',
            ];
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function resourceTemplates(): array
    {
        return [
            [
                'uriTemplate' => 'openlist://fs/{path}',
                'name' => 'OpenList FS Path',
                'description' => 'Read-only directory listing or file metadata for a virtual path, for example openlist://fs/mcpdata.',
                'mimeType' => 'application/json',
            ],
            [
                'uriTemplate' => 'openlist://storage/{id}',
                'name' => 'OpenList Storage',
                'description' => 'Read-only metadata for an enabled storage by numeric id.',
                'mimeType' => 'application/json',
            ],
        ];
    }

    private function handleResourcesList(mixed $reqId, mixed $params): Response
    {
        if ($params !== null && (!is_array($params) || (array_is_list($params) && $params !== []))) {
            return $this->jsonRpcError(200, $reqId, -32602, 'invalid resources/list params');
        }
        return $this->jsonRpcResult(200, $reqId, ['resources' => $this->resources()]);
    }

    private function handleResourcesTemplatesList(mixed $reqId, mixed $params): Response
    {
        if ($params !== null && (!is_array($params) || (array_is_list($params) && $params !== []))) {
            return $this->jsonRpcError(200, $reqId, -32602, 'invalid resources/templates/list params');
        }
        return $this->jsonRpcResult(200, $reqId, ['resourceTemplates' => $this->resourceTemplates()]);
    }

    private function handleResourcesRead(array $user, mixed $reqId, mixed $params): Response
    {
        if (!is_array($params) || $params === [] || array_is_list($params)) {
            return $this->jsonRpcError(400, $reqId, -32602, 'invalid resources/read params');
        }
        $uri = $params['uri'] ?? null;
        if (!is_string($uri) || trim($uri) === '') {
            return $this->jsonRpcError(400, $reqId, -32602, 'invalid resources/read params');
        }
        $uri = trim($uri);
        $data = $this->readResource($user, $uri);
        if ($data === null) {
            return $this->jsonRpcError(200, $reqId, -32002, 'resource not found');
        }
        $json = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $this->jsonRpcResult(200, $reqId, [
            'contents' => [[
                'uri' => $uri,
                'mimeType' => 'application/json',
                'text' => $json,
            ]],
        ]);
    }

    /** Whether a concrete URI is a readable resource for this user. */
    private function resourceExists(array $user, string $uri): bool
    {
        foreach ($this->resources() as $r) {
            if (($r['uri'] ?? '') === $uri) {
                return true;
            }
        }
        if (preg_match('#^openlist://storage/\d+$#', $uri)) {
            return $this->readResource($user, $uri) !== null;
        }
        if ($uri === 'openlist://fs' || str_starts_with($uri, 'openlist://fs/')) {
            return $this->readResource($user, $uri) !== null;
        }
        return false;
    }

    private function handleResourcesSubscribe(array $user, string $sid, mixed $reqId, mixed $params, bool $unsubscribe): Response
    {
        if (!is_array($params) || $params === [] || array_is_list($params)) {
            return $this->jsonRpcError(400, $reqId, -32602, 'invalid resources/' . ($unsubscribe ? 'unsubscribe' : 'subscribe') . ' params');
        }
        $uri = $params['uri'] ?? null;
        if (!is_string($uri) || trim($uri) === '') {
            return $this->jsonRpcError(400, $reqId, -32602, 'invalid resources/' . ($unsubscribe ? 'unsubscribe' : 'subscribe') . ' params');
        }
        $uri = trim($uri);
        if (!$this->resourceExists($user, $uri)) {
            return $this->jsonRpcError(200, $reqId, -32002, 'resource not found');
        }
        $store = $this->sessions();
        $ok = $unsubscribe ? $store->unsubscribe($sid, $uri) : $store->subscribe($sid, $uri);
        if (!$ok) {
            return $this->jsonRpcError(404, $reqId, -32001, 'session not found');
        }
        return $this->jsonRpcResult(200, $reqId, new \stdClass());
    }

    /** @return array<string,mixed>|null */
    private function readResource(array $user, string $uri): ?array
    {
        if ($uri === 'openlist://server/info') {
            $storages = array_map(fn (array $s): array => $this->storageResourceMeta($s), $this->app->store->enabledStorages());
            $media = ['scan_path_count' => 0, 'item_counts' => []];
            try {
                $svc = new MediaService($this->app);
                $paths = $svc->scanPaths();
                $counts = [];
                foreach (MediaService::TYPES as $type) {
                    $counts[$type] = $svc->countItems($type);
                }
                $media = ['scan_path_count' => count($paths), 'item_counts' => $counts];
            } catch (\Throwable) {
            }
            return [
                'name' => 'OpenList MCP',
                'server_version' => self::SERVER_VERSION,
                'protocol_version' => self::PROTOCOL_VERSION,
                'storage_count' => count($storages),
                'storages' => $storages,
                'media' => $media,
            ];
        }
        if ($uri === 'openlist://storages') {
            $storages = array_map(fn (array $s): array => $this->storageResourceMeta($s), $this->app->store->enabledStorages());
            return ['total' => count($storages), 'storages' => $storages];
        }
        if ($uri === 'openlist://media/scan-paths') {
            try {
                $paths = (new MediaService($this->app))->scanPaths();
            } catch (\Throwable) {
                return null;
            }
            return ['total' => count($paths), 'scan_paths' => $paths];
        }
        if (preg_match('#^openlist://storage/(\d+)$#', $uri, $m)) {
            $id = (int) $m[1];
            foreach ($this->app->store->enabledStorages() as $s) {
                if ((int) ($s['id'] ?? 0) === $id) {
                    return $this->storageResourceMeta($s);
                }
            }
            return null;
        }
        if ($uri === 'openlist://fs' || str_starts_with($uri, 'openlist://fs/')) {
            return $this->readFsResource($user, substr($uri, strlen('openlist://fs')));
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    private function readFsResource(array $user, string $rawPath): ?array
    {
        $path = rawurldecode($rawPath);
        if ($path === '') {
            $path = '/';
        }
        $reqPath = self::userPath($user, $path, $err);
        if ($reqPath === null) {
            return null;
        }
        $meta = $this->app->fs->nearestMeta($reqPath);
        if (!Policy::canRead($user, $meta, $reqPath) || !Policy::canAccess($user, $meta, $reqPath, '')) {
            return null;
        }
        $this->app->meta = $meta;
        try {
            $obj = $this->app->fs->rawGet($reqPath, false);
            if (!$obj->isDir) {
                return [
                    'path' => $reqPath,
                    'type' => 'file',
                    'name' => $obj->name,
                    'size' => $obj->size,
                    'is_dir' => false,
                    'modified' => Util::rfc3339($obj->modified),
                    'created' => Util::rfc3339($obj->created ?: $obj->modified),
                    'file_type' => Types::objType($obj->name, false),
                    'provider' => $obj->provider,
                ];
            }
            $objs = $this->app->fs->rawList($reqPath, false);
            if (Policy::shouldHideByMeta($user, $meta, $reqPath)) {
                $hide = (string) ($meta['hide'] ?? '');
                if ($hide !== '') {
                    $objs = array_values(array_filter($objs, static fn (Obj $o): bool => !Policy::matchesHide($o->name, $hide)));
                }
            }
            $items = [];
            $total = 0;
            foreach ($objs as $o) {
                $objPath = Path::join($reqPath, $o->name);
                $objMeta = $o->isDir ? $this->app->fs->nearestMeta($objPath) : $meta;
                if (!Policy::canRead($user, $objMeta, $objPath)) {
                    continue;
                }
                $total++;
                if (count($items) < 500) {
                    $items[] = [
                        'name' => $o->name,
                        'is_dir' => $o->isDir,
                        'size' => $o->size,
                        'modified' => Util::rfc3339($o->modified),
                        'type' => Types::objType($o->name, $o->isDir),
                    ];
                }
            }
            return [
                'path' => $reqPath,
                'type' => 'directory',
                'is_dir' => true,
                'total' => $total,
                'truncated' => $total > count($items),
                'content' => $items,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    // ------------------------------------------------------------------
    // prompts/list, prompts/get
    // ------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    private function prompts(): array
    {
        return [
            [
                'name' => 'openlist_explore',
                'title' => 'Explore OpenList Path',
                'description' => 'Guide the model to browse an OpenList directory with openlist.fs.list and summarize what is available.',
                'arguments' => [
                    ['name' => 'path', 'description' => 'Virtual path to explore, for example / or /mcpdata.', 'required' => true],
                    ['name' => 'goal', 'description' => 'Optional focus for the exploration.', 'required' => false],
                ],
            ],
            [
                'name' => 'openlist_file_info',
                'title' => 'Inspect OpenList File',
                'description' => 'Guide the model to inspect a file or directory with openlist.fs.get.',
                'arguments' => [
                    ['name' => 'path', 'description' => 'Virtual path to inspect, for example /mcpdata/hello.txt.', 'required' => true],
                ],
            ],
            [
                'name' => 'openlist_share_link',
                'title' => 'Get OpenList File Link',
                'description' => 'Guide the model to obtain a usable link with openlist.fs.link.',
                'arguments' => [
                    ['name' => 'path', 'description' => 'Virtual file path, for example /mcpdata/hello.txt.', 'required' => true],
                ],
            ],
            [
                'name' => 'openlist_storage_overview',
                'title' => 'OpenList Storage Overview',
                'description' => 'Summarize enabled storage mounts and media library scan paths using read-only resources.',
                'arguments' => [
                    ['name' => 'mount_path', 'description' => 'Optional mount path to focus on.', 'required' => false],
                ],
            ],
        ];
    }

    private function handlePromptsList(mixed $reqId, mixed $params): Response
    {
        if ($params !== null && (!is_array($params) || (array_is_list($params) && $params !== []))) {
            return $this->jsonRpcError(200, $reqId, -32602, 'invalid prompts/list params');
        }
        return $this->jsonRpcResult(200, $reqId, ['prompts' => $this->prompts()]);
    }

    private function handlePromptsGet(mixed $reqId, mixed $params): Response
    {
        if (!is_array($params) || $params === [] || array_is_list($params)) {
            return $this->jsonRpcError(400, $reqId, -32602, 'invalid prompts/get params');
        }
        $name = $params['name'] ?? null;
        if (!is_string($name) || $name === '') {
            return $this->jsonRpcError(400, $reqId, -32602, 'invalid prompts/get params');
        }
        $args = array_key_exists('arguments', $params) ? $params['arguments'] : null;
        if ($args === null) {
            $args = [];
        }
        if (!is_array($args) || (array_is_list($args) && $args !== [])) {
            return $this->jsonRpcError(400, $reqId, -32602, 'invalid prompts/get params');
        }
        foreach ($args as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                return $this->jsonRpcError(400, $reqId, -32602, 'invalid prompts/get params');
            }
        }
        $errCode = null;
        $errMessage = null;
        $result = $this->buildPrompt($name, $args, $errCode, $errMessage);
        if ($result === null) {
            return $this->jsonRpcError(200, $reqId, $errCode, $errMessage);
        }
        return $this->jsonRpcResult(200, $reqId, $result);
    }

    /** @param array<string,string> $args */
    private function promptPath(array $args, string &$error): ?string
    {
        $raw = trim((string) ($args['path'] ?? ''));
        if ($raw === '') {
            $error = 'missing required prompt argument: path';
            return null;
        }
        if (str_contains($raw, "\0")) {
            $error = 'invalid prompt argument: path';
            return null;
        }
        return Path::fixAndClean($raw);
    }

    /**
     * @param array<string,string> $args
     * @return array<string,mixed>|null
     */
    private function buildPrompt(string $name, array $args, ?int &$errCode = null, ?string &$errMessage = null): ?array
    {
        $errCode = -32602;
        $errMessage = 'unknown prompt';
        switch ($name) {
            case 'openlist_explore':
                $error = '';
                $path = $this->promptPath($args, $error);
                if ($path === null) {
                    $errMessage = $error;
                    return null;
                }
                $goal = trim((string) ($args['goal'] ?? ''));
                $goalLine = $goal !== '' ? "\nFocus on this goal: " . $goal : '';
                $text = "Use the OpenList MCP tools to explore the virtual directory \"{$path}\".\n"
                    . "1. Call openlist.fs.list with path \"{$path}\".\n"
                    . "2. Summarize the directories and files (names, sizes and types), and mention pagination when the total exceeds the returned items.{$goalLine}\n"
                    . 'Only describe entries present in the tool results; do not invent files.';
                return [
                    'description' => 'Explore OpenList directory ' . $path,
                    'messages' => [[
                        'role' => 'user',
                        'content' => ['type' => 'text', 'text' => $text],
                    ]],
                ];
            case 'openlist_file_info':
                $error = '';
                $path = $this->promptPath($args, $error);
                if ($path === null) {
                    $errMessage = $error;
                    return null;
                }
                $text = "Inspect the OpenList path \"{$path}\" by calling openlist.fs.get with path \"{$path}\".\n"
                    . 'Report whether it is a file or directory, its size and modified time, the provider, and any related sidecar files. '
                    . 'If the tool returns an error, explain the error instead of guessing.';
                return [
                    'description' => 'Inspect OpenList path ' . $path,
                    'messages' => [[
                        'role' => 'user',
                        'content' => ['type' => 'text', 'text' => $text],
                    ]],
                ];
            case 'openlist_share_link':
                $error = '';
                $path = $this->promptPath($args, $error);
                if ($path === null) {
                    $errMessage = $error;
                    return null;
                }
                $text = "Call openlist.fs.link with path \"{$path}\" to obtain link information for this file.\n"
                    . 'Explain the returned url_type, url, download_url and any optional proxy_url or header fields, and warn that links may expire.';
                return [
                    'description' => 'Get link for OpenList path ' . $path,
                    'messages' => [[
                        'role' => 'user',
                        'content' => ['type' => 'text', 'text' => $text],
                    ]],
                ];
            case 'openlist_storage_overview':
                $mount = trim((string) ($args['mount_path'] ?? ''));
                $focus = $mount !== '' ? ' Focus on the mount path "' . Path::fixAndClean($mount) . '".' : '';
                $text = "Read the OpenList resources openlist://server/info, openlist://storages and openlist://media/scan-paths, then summarize the enabled storage mounts, their drivers and statuses, and the configured media scan paths.{$focus}\n"
                    . 'Do not fabricate credentials or storage additions; only report metadata returned by the resources.';
                return [
                    'description' => 'Summarize OpenList storage overview',
                    'messages' => [[
                        'role' => 'user',
                        'content' => ['type' => 'text', 'text' => $text],
                    ]],
                ];
            default:
                return null;
        }
    }

    // ------------------------------------------------------------------
    // tools/call
    // ------------------------------------------------------------------

    private function handleToolsCall(Request $request, array $user, mixed $reqId, mixed $params): Response
    {
        if (!is_array($params) || $params === [] || (array_is_list($params))) {
            return $this->jsonRpcError(400, $reqId, -32602, 'invalid tools/call params');
        }
        $name = $params['name'] ?? null;
        if (!is_string($name) || $name === '') {
            return $this->jsonRpcError(400, $reqId, -32602, 'invalid tools/call params');
        }
        $arguments = array_key_exists('arguments', $params) ? $params['arguments'] : null;

        $toolErr = null;
        $result = null;
        try {
            switch ($name) {
                case 'openlist.fs.list':
                    $args = $this->parseFsListArgs($arguments, $err);
                    if ($args === null) {
                        $toolErr = $err;
                        break;
                    }
                    $resp = $this->callFSList($user, $args);
                    if (isset($resp['error'])) {
                        $toolErr = $resp['error'];
                    } else {
                        $result = $resp['result'];
                    }
                    break;
                case 'openlist.fs.get':
                    $args = $this->parsePathArgs('openlist.fs.get', $arguments, $err);
                    if ($args === null) {
                        $toolErr = $err;
                        break;
                    }
                    $resp = $this->callFSGet($request, $user, $args);
                    if (isset($resp['error'])) {
                        $toolErr = $resp['error'];
                    } else {
                        $result = $resp['result'];
                    }
                    break;
                case 'openlist.fs.link':
                    $args = $this->parseFsLinkArgs($arguments, $err);
                    if ($args === null) {
                        $toolErr = $err;
                        break;
                    }
                    $resp = $this->callFSLink($request, $user, $args);
                    if (isset($resp['error'])) {
                        $toolErr = $resp['error'];
                    } else {
                        $result = $resp['result'];
                    }
                    break;
                default:
                    return $this->jsonRpcError(200, $reqId, -32601, 'unknown tool');
            }
        } catch (\Throwable $e) {
            $toolErr = $e->getMessage();
        }
        if ($toolErr !== null) {
            return $this->jsonRpcResult(200, $reqId, [
                'content' => [['type' => 'text', 'text' => $toolErr]],
                'isError' => true,
            ]);
        }
        $resultJson = (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $this->jsonRpcResult(200, $reqId, [
            'content' => [['type' => 'text', 'text' => $resultJson]],
            'structuredContent' => $result,
        ]);
    }

    // ------------------------------------------------------------------
    // Argument parsing
    // ------------------------------------------------------------------

    /** @return array<string,mixed>|null */
    private function decodeArgsObject(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw)) {
            return null;
        }
        if (array_is_list($raw)) {
            return $raw === [] ? [] : null;
        }
        return $raw;
    }

    private static function strictString(array $a, string $key, string $default = ''): ?string
    {
        if (!array_key_exists($key, $a) || $a[$key] === null) {
            return $default;
        }
        return is_string($a[$key]) ? $a[$key] : null;
    }

    private static function strictBool(array $a, string $key, bool $default = false): ?bool
    {
        if (!array_key_exists($key, $a) || $a[$key] === null) {
            return $default;
        }
        return is_bool($a[$key]) ? $a[$key] : null;
    }

    private static function strictInt(array $a, string $key, int $default): ?int
    {
        if (!array_key_exists($key, $a) || $a[$key] === null) {
            return $default;
        }
        $v = $a[$key];
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v) && floor($v) === $v) {
            return (int) $v;
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    private function parseFsListArgs(mixed $raw, ?string &$err): ?array
    {
        $err = null;
        $a = $this->decodeArgsObject($raw);
        if ($a === null) {
            $err = 'invalid openlist.fs.list arguments';
            return null;
        }
        $path = self::strictString($a, 'path', '');
        $refresh = self::strictBool($a, 'refresh', false);
        $password = self::strictString($a, 'password', '');
        $page = self::strictInt($a, 'page', 1);
        $perPage = self::strictInt($a, 'per_page', PHP_INT_MAX);
        if ($path === null || $refresh === null || $password === null || $page === null || $perPage === null) {
            $err = 'invalid openlist.fs.list arguments';
            return null;
        }
        if ($path === '') {
            $err = 'path is required';
            return null;
        }
        if ($page < 1) {
            $page = 1;
        }
        if ($perPage < 1) {
            $perPage = PHP_INT_MAX;
        }
        return ['path' => $path, 'refresh' => $refresh, 'password' => $password, 'page' => $page, 'per_page' => $perPage];
    }

    /** @return array<string,mixed>|null */
    private function parsePathArgs(string $tool, mixed $raw, ?string &$err): ?array
    {
        $err = null;
        $a = $this->decodeArgsObject($raw);
        if ($a === null) {
            $err = 'invalid ' . $tool . ' arguments';
            return null;
        }
        $path = self::strictString($a, 'path', '');
        $password = self::strictString($a, 'password', '');
        if ($path === null || $password === null) {
            $err = 'invalid ' . $tool . ' arguments';
            return null;
        }
        if ($path === '') {
            $err = 'path is required';
            return null;
        }
        return ['path' => $path, 'password' => $password];
    }

    /** @return array<string,mixed>|null */
    private function parseFsLinkArgs(mixed $raw, ?string &$err): ?array
    {
        $err = null;
        $a = $this->decodeArgsObject($raw);
        if ($a === null) {
            $err = 'invalid openlist.fs.link arguments';
            return null;
        }
        $path = self::strictString($a, 'path', '');
        $password = self::strictString($a, 'password', '');
        $type = self::strictString($a, 'type', '');
        if ($path === null || $password === null || $type === null) {
            $err = 'invalid openlist.fs.link arguments';
            return null;
        }
        if ($path === '') {
            $err = 'path is required';
            return null;
        }
        return ['path' => $path, 'password' => $password, 'type' => $type];
    }

    // ------------------------------------------------------------------
    // Tool implementations
    // ------------------------------------------------------------------

    private function isEncrypt(?array $meta, string $path): bool
    {
        if (Policy::isStorageSignEnabled($this->app->fs, $path)) {
            return true;
        }
        if ($meta === null || (string) ($meta['password'] ?? '') === '') {
            return false;
        }
        return Fs::metaCoversPath((string) $meta['path'], $path, (bool) ($meta['p_sub'] ?? false));
    }

    private function mustProxy(array $storage): bool
    {
        $map = DriverRegistry::infoMap();
        $cfg = $map[$storage['driver'] ?? '']['config'] ?? [];
        return !empty($cfg['only_proxy']) || !empty($cfg['no_link_url']);
    }

    private function shouldProxy(array $storage, string $filename): bool
    {
        if ($this->mustProxy($storage) || !empty($storage['web_proxy'])) {
            return true;
        }
        return in_array(Path::ext($filename), $this->app->settings->csv('proxy_types'), true);
    }

    private function canProxyFile(array $storage, string $filename): bool
    {
        if ($this->shouldProxy($storage, $filename)) {
            return true;
        }
        return in_array(Path::ext($filename), $this->app->settings->csv('text_types'), true);
    }

    /** @return array{0:string,1:string} */
    private function readmeHeader(?array $meta, string $path): array
    {
        $readme = '';
        $header = '';
        if ($meta !== null) {
            if (Fs::metaCoversPath((string) $meta['path'], $path, (bool) ($meta['r_sub'] ?? false))) {
                $readme = (string) ($meta['readme'] ?? '');
            }
            if (Fs::metaCoversPath((string) $meta['path'], $path, (bool) ($meta['header_sub'] ?? false))) {
                $header = (string) ($meta['header'] ?? '');
            }
        }
        return [$readme, $header];
    }

    private function objToResp(Obj $obj, string $parent, bool $encrypt, bool $withDetails = false): array
    {
        $sign = '';
        if (!$obj->isDir && ($encrypt || $this->app->settings->getBool('sign_all'))) {
            $sign = $this->app->sign->sign(Path::join($parent, $obj->name));
        }
        return $obj->toResp($parent, $sign, $withDetails);
    }

    private static function userPath(array $user, string $path, ?string &$err): ?string
    {
        $err = null;
        try {
            return Path::joinBasePath((string) ($user['base_path'] ?? '/'), $path);
        } catch (\InvalidArgumentException $e) {
            $err = $e->getMessage();
            return null;
        }
    }

    /** @return array{error?:string,result?:array<string,mixed>} */
    private function callFSList(array $user, array $args): array
    {
        if (Users::isGuest($user) && !empty($user['disabled'])) {
            return ['error' => 'guest user is disabled'];
        }
        $reqPath = self::userPath($user, (string) $args['path'], $err);
        if ($reqPath === null) {
            return ['error' => (string) $err];
        }
        $meta = $this->app->fs->nearestMeta($reqPath);
        if (!Policy::canAccess($user, $meta, $reqPath, (string) $args['password'])) {
            return ['error' => 'password is incorrect or you have no permission'];
        }
        $write = Policy::canWrite($user, $meta, $reqPath);
        $writeContentBypass = Policy::canWriteContentBypassUserPerms($meta, $reqPath);
        $canWriteContentAtPath = $write && (Users::canWriteContent($user) || $writeContentBypass);
        if ($args['refresh'] && !$canWriteContentAtPath) {
            return ['error' => 'refresh without permission'];
        }
        $this->app->meta = $meta;
        $withDetails = !Users::isGuest($user) && !$this->app->settings->getBool('hide_storage_details');
        try {
            $objs = $this->app->fs->rawList($reqPath, $withDetails, (bool) $args['refresh']);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
        if (Policy::shouldHideByMeta($user, $meta, $reqPath)) {
            $hide = (string) ($meta['hide'] ?? '');
            $objs = array_values(array_filter($objs, static fn (Obj $o) => !Policy::matchesHide($o->name, $hide)));
        }
        $readable = [];
        foreach ($objs as $obj) {
            $objPath = Path::join($reqPath, $obj->name);
            $objMeta = $obj->isDir ? $this->app->fs->nearestMeta($objPath) : $meta;
            if (Policy::canRead($user, $objMeta, $objPath)) {
                $readable[] = $obj;
            }
        }
        $total = count($readable);
        $page = (int) $args['page'];
        $perPage = (int) $args['per_page'];
        if ($page < 1) {
            $page = 1;
        }
        if ($perPage < 1) {
            $perPage = PHP_INT_MAX;
        }
        $offset = $page - 1;
        $slice = [];
        if ($perPage > 0 && $offset <= intdiv($total, $perPage)) {
            $start = $offset * $perPage;
            if ($start <= $total) {
                $slice = array_slice($readable, $start, $perPage);
            }
        }
        $encrypt = $this->isEncrypt($meta, $reqPath);
        $content = [];
        foreach ($slice as $obj) {
            $content[] = $this->objToResp($obj, $reqPath, $encrypt, $withDetails);
        }
        [$readme, $header] = $this->readmeHeader($meta, $reqPath);
        return ['result' => [
            'content' => $content,
            'total' => $total,
            'write' => $write,
            'write_content_bypass' => $writeContentBypass,
            'provider' => 'unknown',
            'readme' => $readme,
            'header' => $header,
        ]];
    }

    private function signedFileUrl(Request $request, string $prefix, string $reqPath, ?array $meta, string $linkType): string
    {
        $params = [];
        if ($this->isEncrypt($meta, $reqPath) || $this->app->settings->getBool('sign_all')) {
            $params['sign'] = $this->app->sign->sign($reqPath);
        }
        if ($linkType !== '') {
            $params['type'] = $linkType;
        }
        ksort($params);
        $pairs = [];
        foreach ($params as $k => $v) {
            $pairs[] = rawurlencode((string) $k) . '=' . urlencode((string) $v);
        }
        $query = $pairs === [] ? '' : '?' . implode('&', $pairs);
        return $this->app->apiUrl($request) . $prefix . Path::encodePath($reqPath) . $query;
    }

    private function buildRawUrl(Request $request, string $reqPath, Obj $obj, array $storage, ?array $meta): string
    {
        if ($obj->isDir) {
            return '';
        }
        $link = null;
        [$link] = $this->app->fs->rawLink($reqPath, [
            'redirect' => true,
            'ip' => $request->clientIp(),
            'user_agent' => $request->header('user-agent'),
            'header' => $request->headers,
        ]);
        $kind = (string) ($link['kind'] ?? '');
        $hasHeaders = !empty($link['headers']);
        if ($this->mustProxy($storage) || !empty($storage['web_proxy']) || $kind === 'local' || ($kind === 'remote' && $hasHeaders) || (string) ($link['url'] ?? '') === '') {
            $params = [];
            if ($this->isEncrypt($meta, $reqPath) || $this->app->settings->getBool('sign_all')) {
                $params['sign'] = $this->app->sign->sign($reqPath);
            }
            $q = $params === [] ? '' : '?sign=' . rawurlencode($params['sign']);
            return $this->app->apiUrl($request) . '/p' . Path::encodePath($reqPath) . $q;
        }
        return (string) ($link['url'] ?? '');
    }

    /** @return array{error?:string,result?:array<string,mixed>} */
    private function callFSGet(Request $request, array $user, array $args): array
    {
        if (Users::isGuest($user) && !empty($user['disabled'])) {
            return ['error' => 'guest user is disabled'];
        }
        $reqPath = self::userPath($user, (string) $args['path'], $err);
        if ($reqPath === null) {
            return ['error' => (string) $err];
        }
        $meta = $this->app->fs->nearestMeta($reqPath);
        if (!Policy::canAccess($user, $meta, $reqPath, (string) $args['password'])) {
            return ['error' => 'password is incorrect or you have no permission'];
        }
        $this->app->meta = $meta;
        $withDetails = !Users::isGuest($user) && !$this->app->settings->getBool('hide_storage_details');
        try {
            $obj = $this->app->fs->rawGet($reqPath, $withDetails);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
        $provider = $obj->provider;
        try {
            [, , $storage] = $this->app->fs->resolve($reqPath);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
        if ($provider === '') {
            $provider = Fs::providerName($storage);
        }
        try {
            $rawUrl = $this->buildRawUrl($request, $reqPath, $obj, $storage, $meta);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
        $parentPath = Path::dir($reqPath);
        $related = [];
        if (!$obj->isDir && Types::fileType($obj->name) === Types::VIDEO) {
            try {
                $sameLevel = $this->app->fs->rawList($parentPath);
                $nameWithoutExt = (string) preg_replace('/\.[^.]+$/', '', $obj->name);
                foreach ($sameLevel as $o) {
                    if ($o->name === $obj->name) {
                        continue;
                    }
                    if (str_starts_with($o->name, $nameWithoutExt)) {
                        $related[] = $o;
                    }
                }
            } catch (\Throwable) {
            }
        }
        $parentMeta = $this->app->fs->nearestMeta($parentPath);
        $relatedEncrypt = $this->isEncrypt($parentMeta, $parentPath);
        $relatedResp = [];
        foreach ($related as $o) {
            $relatedResp[] = $this->objToResp($o, $parentPath, $relatedEncrypt, false);
        }
        $resp = $this->objToResp($obj, $parentPath, $this->isEncrypt($meta, $reqPath), $withDetails);
        [$readme, $header] = $this->readmeHeader($meta, $reqPath);
        $resp['raw_url'] = $rawUrl;
        $resp['readme'] = $readme;
        $resp['header'] = $header;
        $resp['provider'] = $provider;
        $resp['related'] = $relatedResp;
        return ['result' => $resp];
    }

    /** @return array{error?:string,result?:array<string,mixed>} */
    private function callFSLink(Request $request, array $user, array $args): array
    {
        if (Users::isGuest($user) && !empty($user['disabled'])) {
            return ['error' => 'guest user is disabled'];
        }
        $reqPath = self::userPath($user, (string) $args['path'], $err);
        if ($reqPath === null) {
            return ['error' => (string) $err];
        }
        $meta = $this->app->fs->nearestMeta($reqPath);
        if (!Policy::canAccess($user, $meta, $reqPath, (string) $args['password'])) {
            return ['error' => 'password is incorrect or you have no permission'];
        }
        $this->app->meta = $meta;
        try {
            $obj = $this->app->fs->rawGet($reqPath);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
        if ($obj->isDir) {
            return ['error' => 'path is a directory'];
        }
        try {
            [, , $storage] = $this->app->fs->resolve($reqPath);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
        $provider = $obj->provider !== '' ? $obj->provider : Fs::providerName($storage);
        $type = (string) $args['type'];
        $resp = [
            'path' => $reqPath,
            'name' => $obj->name,
            'size' => $obj->size,
            'is_dir' => $obj->isDir,
            'modified' => Util::rfc3339($obj->modified),
            'provider' => $provider,
            'download_url' => $this->signedFileUrl($request, '/d', $reqPath, $meta, $type),
        ];
        $filename = Path::base($reqPath);
        if ($this->canProxyFile($storage, $filename)) {
            $resp['proxy_url'] = $this->signedFileUrl($request, '/p', $reqPath, $meta, $type);
        }
        if ($this->shouldProxy($storage, $filename)) {
            $resp['url'] = (string) ($resp['proxy_url'] ?? '');
            $resp['url_type'] = 'proxy';
            return ['result' => $resp];
        }
        try {
            [$link] = $this->app->fs->rawLink($reqPath, [
                'type' => $type,
                'redirect' => true,
                'ip' => $request->clientIp(),
                'user_agent' => $request->header('user-agent'),
                'header' => $request->headers,
            ]);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
        $url = (string) ($link['url'] ?? '');
        $resp['direct_url'] = $url;
        $resp['url'] = $url;
        $resp['url_type'] = 'direct';
        if (!empty($link['headers']) && is_array($link['headers'])) {
            $resp['header'] = $link['headers'];
        }
        if (isset($link['contentLength']) && (int) $link['contentLength'] > 0) {
            $resp['content_length'] = (int) $link['contentLength'];
        }
        if (isset($link['concurrency']) && (int) $link['concurrency'] > 0) {
            $resp['concurrency'] = (int) $link['concurrency'];
        }
        if (isset($link['partSize']) && (int) $link['partSize'] > 0) {
            $resp['part_size'] = (int) $link['partSize'];
        }
        return ['result' => $resp];
    }
}
