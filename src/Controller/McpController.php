<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Driver\DriverRegistry;
use OpenList\Fs\Fs;
use OpenList\Fs\Obj;
use OpenList\Fs\Policy;
use OpenList\Fs\Types;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;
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
            return $this->handleGet($request);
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

    private function handleGet(Request $request): Response
    {
        if (!$this->validateOrigin($request)) {
            return $this->emptyResponse(403);
        }
        return $this->emptyResponse(405, ['Allow' => 'POST, DELETE']);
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
            $raw = substr($raw, 0, 1 << 20);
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
                return $this->jsonRpcResult(200, $reqId, ['resources' => []]);
            case 'resources/templates/list':
                if (!$this->sessions()->sessionInitialized($sid)) {
                    return $this->jsonRpcError(400, $reqId, -32002, 'MCP session not initialized');
                }
                return $this->jsonRpcResult(200, $reqId, ['resourceTemplates' => []]);
            case 'resources/read':
                if (!$this->sessions()->sessionInitialized($sid)) {
                    return $this->jsonRpcError(400, $reqId, -32002, 'MCP session not initialized');
                }
                return $this->jsonRpcError(200, $reqId, -32002, 'resource not found');
            case 'prompts/list':
                if (!$this->sessions()->sessionInitialized($sid)) {
                    return $this->jsonRpcError(400, $reqId, -32002, 'MCP session not initialized');
                }
                return $this->jsonRpcResult(200, $reqId, ['prompts' => []]);
            case 'prompts/get':
                if (!$this->sessions()->sessionInitialized($sid)) {
                    return $this->jsonRpcError(400, $reqId, -32002, 'MCP session not initialized');
                }
                return $this->jsonRpcError(200, $reqId, -32602, 'unknown prompt');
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
                'resources' => ['subscribe' => false, 'listChanged' => false],
                'prompts' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'OpenList MCP',
                'version' => self::SERVER_VERSION,
            ],
            'instructions' => 'Complete initialization with notifications/initialized, then use tools/list and tools/call. Available tools include openlist.fs.list, openlist.fs.get, and openlist.fs.link.',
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
