<?php

declare(strict_types=1);

namespace OpenList\Protocol;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Support\EmbyAuth;
use OpenList\Support\EmbyEventQueue;

/**
 * Standalone pure-PHP WebSocket gateway for Emby clients.
 *
 * Mirrors embyWebSocket() in the Go reference server
 * (server/handles/emby.go): upgrade the connection, enforce a 4096 byte read
 * limit, drop all incoming messages, answer Ping with Pong, extend the read
 * deadline (90s) whenever the client sends a frame / Pong, and push a
 * {"MessageType":"KeepAlive"} text frame every 30 seconds.
 *
 * The PHP built-in web server is single threaded, so a persistent WebSocket
 * loop cannot run inside normal request handling without blocking every other
 * request. Instead this class is meant to be driven by the long-running CLI
 * entry point bin/emby_ws_server.php, which uses stream_select() to serve many
 * concurrent clients from a single process. EmbyController::webSocketHandshake()
 * keeps returning the plain 101 handshake for HTTP request/response setups.
 */
final class EmbyWsServer
{
    public const KEEPALIVE_TEXT = '{"MessageType":"KeepAlive"}';
    public const DEFAULT_LISTEN = '127.0.0.1:8097';
    public const DEFAULT_KEEPALIVE = 30.0;
    public const DEFAULT_READ_TIMEOUT = 90.0;
    public const DEFAULT_MAX_PAYLOAD = 4096;
    public const DEFAULT_EVENT_POLL = 0.2;

    private const WS_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
    private const MAX_HEADER_BYTES = 16384;
    private const MAX_CLIENT_WRITE_BUFFER = 262144;
    private const MAX_EVENT_BYTES = 32768;
    private const SELECT_TICK_USEC = 100000;

    /** @var array<int,string> lower-case route paths handled by the gateway */
    private const WS_PATHS = ['/@emby/embywebsocket', '/@mediabrowser/embywebsocket'];

    // WebSocket opcodes (RFC 6455)
    private const OP_CONT = 0x0;
    private const OP_TEXT = 0x1;
    private const OP_BINARY = 0x2;
    private const OP_CLOSE = 0x8;
    private const OP_PING = 0x9;
    private const OP_PONG = 0xA;

    private App $app;
    private string $listen;
    private float $keepalive;
    private float $readTimeout;
    private int $maxPayload;
    private bool $verbose;
    private ?EmbyEventQueue $eventQueue = null;
    private float $eventPoll;
    private float $lastEventPoll = 0.0;
    private int $eventsConsumed = 0;
    private int $eventsSent = 0;

    /** @var resource|null */
    private $server = null;
    /** @var array<int,array<string,mixed>> */
    private array $clients = [];
    private int $nextId = 1;
    private bool $running = false;

    public function __construct(
        App $app,
        string $listen = self::DEFAULT_LISTEN,
        float $keepalive = self::DEFAULT_KEEPALIVE,
        float $readTimeout = self::DEFAULT_READ_TIMEOUT,
        int $maxPayload = self::DEFAULT_MAX_PAYLOAD,
        bool $verbose = true,
        ?EmbyEventQueue $eventQueue = null,
        float $eventPoll = self::DEFAULT_EVENT_POLL
    ) {
        if ($keepalive <= 0) {
            throw new \InvalidArgumentException('keepalive interval must be > 0');
        }
        if ($readTimeout <= 0) {
            throw new \InvalidArgumentException('read timeout must be > 0');
        }
        if ($maxPayload < 125) {
            throw new \InvalidArgumentException('max payload must be >= 125');
        }
        if ($eventPoll <= 0) {
            throw new \InvalidArgumentException('event poll interval must be > 0');
        }
        $this->app = $app;
        $this->listen = $listen;
        $this->keepalive = $keepalive;
        $this->readTimeout = $readTimeout;
        $this->maxPayload = $maxPayload;
        $this->verbose = $verbose;
        $this->eventQueue = $eventQueue;
        $this->eventPoll = $eventPoll;
    }

    private function eventQueue(): EmbyEventQueue
    {
        if ($this->eventQueue === null) {
            $this->eventQueue = new EmbyEventQueue($this->app->config->dataDir);
        }
        return $this->eventQueue;
    }

    /** Bind the listening TCP socket. Throws on invalid address or bind failure. */
    public function listen(): void
    {
        [$host, $port] = self::parseListen($this->listen);
        $address = 'tcp://' . (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $port;
        $errno = 0;
        $errstr = '';
        $server = @stream_socket_server($address, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
        if ($server === false) {
            throw new \RuntimeException('failed to listen on ' . $address . ': ' . ($errstr !== '' ? $errstr : ('errno ' . $errno)));
        }
        stream_set_blocking($server, false);
        $this->server = $server;
    }

    /** Bound address ("host:port"), or '' when not listening yet. */
    public function address(): string
    {
        if ($this->server === null) {
            return '';
        }
        $name = @stream_socket_get_name($this->server, false);
        return $name !== false ? (string) $name : '';
    }

    /** @return array{0:string,1:int} */
    public static function parseListen(string $listen): array
    {
        $listen = trim($listen);
        if ($listen === '') {
            throw new \InvalidArgumentException('listen address must not be empty');
        }
        if (preg_match('/^\[([^\]]+)\]:(\d+)$/', $listen, $m)) {
            $host = $m[1];
            $port = (int) $m[2];
        } else {
            $pos = strrpos($listen, ':');
            if ($pos === false) {
                throw new \InvalidArgumentException('listen address must be HOST:PORT, got: ' . $listen);
            }
            $host = substr($listen, 0, $pos);
            $port = (int) substr($listen, $pos + 1);
        }
        if ($host === '') {
            $host = '0.0.0.0';
        }
        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException('listen port out of range: ' . $port);
        }
        return [$host, $port];
    }

    /** Ask the event loop to stop after the current iteration. */
    public function stop(): void
    {
        $this->running = false;
    }

    /** Run the accept/read/write event loop until stop() is called. */
    public function run(): void
    {
        if ($this->server === null) {
            $this->listen();
        }
        $this->running = true;
        while ($this->running) {
            $now = microtime(true);
            $this->runTimers($now);
            $this->pollEvents($now);

            $read = [0 => $this->server];
            $write = [];
            foreach ($this->clients as $id => $c) {
                if (!$c['closing']) {
                    $read[$id] = $c['socket'];
                }
                if ($c['writeBuf'] !== '') {
                    $write[$id] = $c['socket'];
                }
            }
            $except = null;
            $n = @stream_select($read, $write, $except, 0, self::SELECT_TICK_USEC);
            if ($n === false) {
                // Interrupted syscall or transient select failure; avoid a busy loop.
                usleep(10000);
                $this->cleanup();
                continue;
            }
            if ($n > 0) {
                $now = microtime(true);
                if (isset($read[0])) {
                    unset($read[0]);
                    $this->acceptClients();
                }
                foreach ($read as $id => $stream) {
                    if (isset($this->clients[$id])) {
                        $this->onReadable((int) $id);
                    }
                }
                foreach ($write as $id => $stream) {
                    if (isset($this->clients[$id])) {
                        $this->onWritable((int) $id);
                    }
                }
            }
            $this->cleanup();
        }
        $this->shutdown();
    }

    /** Close all sockets (used by tests / graceful shutdown). */
    public function shutdown(): void
    {
        $this->running = false;
        foreach (array_keys($this->clients) as $id) {
            $this->dropClient((int) $id, 'shutdown');
        }
        if ($this->server !== null) {
            if (is_resource($this->server)) {
                @fclose($this->server);
            }
            $this->server = null;
        }
    }

    /** @return array<int,array<string,mixed>> snapshot of client states (debugging/tests) */
    public function clients(): array
    {
        return $this->clients;
    }

    /** @return array{consumed:int,sent:int} counters for debugging/tests */
    public function eventStats(): array
    {
        return ['consumed' => $this->eventsConsumed, 'sent' => $this->eventsSent];
    }

    private function log(string $message): void
    {
        if ($this->verbose) {
            fwrite(STDOUT, '[emby-ws] ' . $message . "\n");
            @fflush(STDOUT);
        }
    }

    private function acceptClients(): void
    {
        // Accept everything that is pending, but bound the work per tick.
        for ($i = 0; $i < 64; $i++) {
            $peer = '';
            $sock = @stream_socket_accept($this->server, 0, $peer);
            if ($sock === false) {
                return;
            }
            stream_set_blocking($sock, false);
            $id = $this->nextId++;
            $this->clients[$id] = [
                'socket' => $sock,
                'peer' => (string) $peer,
                'handshaken' => false,
                'readBuf' => '',
                'writeBuf' => '',
                'lastRead' => 0.0,
                'lastKeepAlive' => 0.0,
                'fragOpcode' => null,
                'fragBuf' => '',
                'closing' => false,
                'closeSent' => false,
                'closeReason' => '',
                'keepalives' => 0,
                'authenticated' => false,
                'userId' => 0,
                'userName' => '',
                'isAdmin' => false,
                'sessionId' => '',
                'deviceId' => '',
                'clientName' => '',
                'eventsSent' => 0,
            ];
            $this->log('client #' . $id . ' connected from ' . (string) $peer);
        }
    }

    private function runTimers(float $now): void
    {
        foreach (array_keys($this->clients) as $id) {
            $id = (int) $id;
            if (!isset($this->clients[$id])) {
                continue;
            }
            $c = $this->clients[$id];
            if (!$c['handshaken'] || $c['closing']) {
                continue;
            }
            if ($now - $c['lastRead'] >= $this->readTimeout) {
                $this->closeWith($id, 1001, 'Read timeout');
                continue;
            }
            if ($now - $c['lastKeepAlive'] >= $this->keepalive && strlen($c['writeBuf']) < 8192) {
                $this->queueFrame($id, self::OP_TEXT, self::KEEPALIVE_TEXT);
                $this->clients[$id]['lastKeepAlive'] = $now;
                $this->clients[$id]['keepalives']++;
            }
        }
    }

    /**
     * Claim queued Emby session events from the data-directory spool and push
     * them to matching authenticated clients. Spool errors are logged and
     * never interrupt the WebSocket loop.
     */
    private function pollEvents(float $now): void
    {
        if (($now - $this->lastEventPoll) < $this->eventPoll) {
            return;
        }
        $this->lastEventPoll = $now;
        try {
            $events = $this->eventQueue()->consume((int) $now);
        } catch (\Throwable $e) {
            $this->log('event spool read failed: ' . $e->getMessage());
            return;
        }
        foreach ($events as $event) {
            try {
                $this->broadcastEvent($event);
            } catch (\Throwable $e) {
                $this->log('event broadcast failed: ' . $e->getMessage());
            }
        }
    }

    /** @param array<string,mixed> $event */
    private function broadcastEvent(array $event): void
    {
        $type = (string) ($event['type'] ?? '');
        $message = $event['message'] ?? null;
        $userId = (int) ($event['user_id'] ?? 0);
        if (!is_array($message) || !in_array($type, EmbyEventQueue::TYPES, true)) {
            return;
        }
        $payload = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($payload) || $payload === '' || strlen($payload) > self::MAX_EVENT_BYTES) {
            $this->log('dropped invalid/oversized event type=' . $type);
            return;
        }
        $this->eventsConsumed++;
        $sent = 0;
        $frameSize = strlen($payload) + 10;
        foreach (array_keys($this->clients) as $id) {
            $id = (int) $id;
            $c = $this->clients[$id] ?? null;
            if ($c === null || !$c['handshaken'] || $c['closing'] || !$c['authenticated']) {
                continue;
            }
            if ($userId !== 0 && (int) $c['userId'] !== $userId && !$c['isAdmin']) {
                continue;
            }
            if (strlen($c['writeBuf']) + $frameSize > self::MAX_CLIENT_WRITE_BUFFER) {
                $this->log('skipped event type=' . $type . ' for client #' . $id . ' (write buffer full)');
                continue;
            }
            $this->queueFrame($id, self::OP_TEXT, $payload);
            $this->clients[$id]['eventsSent']++;
            $sent++;
        }
        $this->eventsSent += $sent;
        $this->log('event ' . $type . ' user=' . $userId . ' -> ' . $sent . ' client(s)');
    }

    private function onReadable(int $id): void
    {
        if (!isset($this->clients[$id])) {
            return;
        }
        $sock = $this->clients[$id]['socket'];
        $data = @fread($sock, 8192);
        if ($data === '' || $data === false) {
            if ($data === false || feof($sock)) {
                $this->dropClient($id, 'eof');
            }
            return;
        }
        $this->clients[$id]['readBuf'] .= $data;
        if (!$this->clients[$id]['handshaken']) {
            $this->processHttp($id);
        } else {
            $this->processFrames($id, microtime(true));
        }
    }

    private function onWritable(int $id): void
    {
        if (!isset($this->clients[$id])) {
            return;
        }
        $buf = $this->clients[$id]['writeBuf'];
        if ($buf === '') {
            if ($this->clients[$id]['closing']) {
                $this->dropClient($id, $this->clients[$id]['closeReason'] !== '' ? $this->clients[$id]['closeReason'] : 'closed');
            }
            return;
        }
        $n = @fwrite($this->clients[$id]['socket'], $buf);
        if ($n === false || $n === 0) {
            // Broken pipe / connection reset: drop the client without blocking.
            $this->dropClient($id, 'write failed');
            return;
        }
        $remaining = substr($buf, $n);
        $this->clients[$id]['writeBuf'] = $remaining;
        if ($remaining === '' && $this->clients[$id]['closing']) {
            $this->dropClient($id, $this->clients[$id]['closeReason'] !== '' ? $this->clients[$id]['closeReason'] : 'closed');
            return;
        }
        if (strlen($remaining) > self::MAX_CLIENT_WRITE_BUFFER) {
            // Peer is not draining its responses; do not buffer without bound.
            $this->dropClient($id, 'write buffer overflow');
        }
    }

    private function cleanup(): void
    {
        foreach ($this->clients as $id => $c) {
            if ($c['closing'] && $c['writeBuf'] === '') {
                $this->dropClient((int) $id, $c['closeReason'] !== '' ? $c['closeReason'] : 'closed');
            }
        }
    }

    private function dropClient(int $id, string $reason): void
    {
        if (!isset($this->clients[$id])) {
            return;
        }
        $c = $this->clients[$id];
        unset($this->clients[$id]);
        if (is_resource($c['socket'])) {
            @fclose($c['socket']);
        }
        $this->log('client #' . $id . ' closed (' . $reason . ')');
    }

    private function isEnabled(): bool
    {
        // Reload on every handshake so toggling the setting takes effect
        // without restarting the gateway (matches EmbyController::enabled()).
        $this->app->settings->reload();
        return $this->app->settings->getBool('media_enabled') && $this->app->settings->getBool('media_emby_enabled');
    }

    /** Queue an HTTP response and close the connection once it has been flushed. */
    private function queueHttp(int $id, int $status, string $reason, array $headers, string $body): void
    {
        $out = 'HTTP/1.1 ' . $status . ' ' . $reason . "\r\n";
        foreach ($headers as $name => $value) {
            $out .= $name . ': ' . $value . "\r\n";
        }
        $out .= 'Content-Length: ' . strlen($body) . "\r\n";
        $out .= "Connection: close\r\n\r\n";
        $out .= $body;
        $this->clients[$id]['writeBuf'] .= $out;
        $this->clients[$id]['closing'] = true;
        $this->clients[$id]['closeReason'] = 'http ' . $status;
    }

    private function httpError(int $id, int $status, string $reason, string $message, array $extraHeaders = []): void
    {
        $body = (string) json_encode(['Message' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers = array_merge(['Content-Type' => 'application/json; charset=utf-8'], $extraHeaders);
        $this->queueHttp($id, $status, $reason, $headers, $body);
        if ($this->verbose) {
            $this->log('client #' . $id . ' rejected: HTTP ' . $status . ' ' . $message);
        }
    }

    private function processHttp(int $id): void
    {
        $buf = $this->clients[$id]['readBuf'];
        $end = strpos($buf, "\r\n\r\n");
        if ($end === false) {
            if (strlen($buf) > self::MAX_HEADER_BYTES) {
                $this->httpError($id, 431, 'Request Header Fields Too Large', 'Request headers too large');
            }
            return;
        }
        $head = substr($buf, 0, $end);
        $this->clients[$id]['readBuf'] = substr($buf, $end + 4);

        $lines = explode("\r\n", $head);
        $requestLine = trim((string) array_shift($lines));
        if (!preg_match('/^([A-Za-z]+)\s+(\S+)\s+HTTP\/(\d+\.\d+)$/', $requestLine, $m)) {
            $this->httpError($id, 400, 'Bad Request', 'Bad Request');
            return;
        }
        $method = strtoupper($m[1]);
        $target = $m[2];
        $headers = [];
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            $p = strpos($line, ':');
            if ($p === false) {
                $this->httpError($id, 400, 'Bad Request', 'Malformed header');
                return;
            }
            $name = strtolower(trim(substr($line, 0, $p)));
            $value = trim(substr($line, $p + 1));
            $headers[$name] = isset($headers[$name]) ? $headers[$name] . ', ' . $value : $value;
        }

        // Extract the path from origin-form or absolute-form request targets.
        if (preg_match('#^https?://#i', $target)) {
            $path = (string) (parse_url($target, PHP_URL_PATH) ?? '/');
        } else {
            $path = explode('?', $target, 2)[0];
        }
        if ($path === '') {
            $path = '/';
        }
        $query = [];
        $queryString = parse_url($target, PHP_URL_QUERY);
        if (is_string($queryString) && $queryString !== '') {
            parse_str($queryString, $query);
        }
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
            if ($path === '') {
                $path = '/';
            }
        }
        $route = strtolower($path);

        // Lightweight probe endpoint (same response as the main app's /ping).
        if ($route === '/ping') {
            if ($method !== 'GET' && $method !== 'HEAD') {
                $this->queueHttp($id, 405, 'Method Not Allowed', ['Content-Type' => 'text/plain; charset=utf-8', 'Allow' => 'GET, HEAD'], 'Method Not Allowed');
                return;
            }
            $this->queueHttp($id, 200, 'OK', ['Content-Type' => 'text/plain; charset=utf-8'], 'pong');
            return;
        }

        if (!in_array($route, self::WS_PATHS, true)) {
            $this->httpError($id, 404, 'Not Found', 'Not Found');
            return;
        }
        // EmbyController checks enabled() before anything else, so disabled
        // Emby routes are 404 even for plain HTTP requests.
        if (!$this->isEnabled()) {
            $this->httpError($id, 404, 'Not Found', 'Emby API is not enabled');
            return;
        }
        if ($method !== 'GET') {
            $this->httpError($id, 405, 'Method Not Allowed', 'Method Not Allowed', ['Allow' => 'GET']);
            return;
        }

        $upgrade = strtolower(trim($headers['upgrade'] ?? ''));
        $connection = trim($headers['connection'] ?? '');
        $key = trim($headers['sec-websocket-key'] ?? '');
        $version = trim($headers['sec-websocket-version'] ?? '');
        $connectionOk = preg_match('/(?:^|,)\s*upgrade\s*(?:,|$)/i', $connection) === 1;
        if ($upgrade !== 'websocket' || !$connectionOk || $version !== '13' || $key === '') {
            // Same status and hints as EmbyController::webSocketHandshake().
            $this->httpError($id, 426, 'Upgrade Required', 'Upgrade Required', [
                'Upgrade' => 'websocket',
                'Sec-WebSocket-Version' => '13',
            ]);
            return;
        }
        $rawKey = base64_decode($key, true);
        if ($rawKey === false || strlen($rawKey) !== 16) {
            $this->httpError($id, 400, 'Bad Request', 'Invalid Sec-WebSocket-Key');
            return;
        }

        // Optional Emby authentication. Legacy/plain clients without a token
        // still complete the upgrade (preserving the original gateway
        // behaviour), but only authenticated connections receive session
        // events. A supplied but invalid token is rejected with 401.
        $token = EmbyAuth::tokenFromParts($headers, $query);
        $user = null;
        if ($token !== '') {
            $user = EmbyAuth::userFromToken($this->app, $token);
            if ($user === null) {
                $this->httpError($id, 401, 'Unauthorized', 'Access token is invalid or expired');
                return;
            }
        }
        $clientInfo = EmbyAuth::clientInfoFromParts($headers, $query);

        $accept = base64_encode(sha1($key . self::WS_GUID, true));
        $handshake = "HTTP/1.1 101 Switching Protocols\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . 'Sec-WebSocket-Accept: ' . $accept . "\r\n"
            . "\r\n";
        $now = microtime(true);
        $userId = $user !== null ? (int) ($user['id'] ?? 0) : 0;
        $deviceId = (string) $clientInfo['deviceId'];
        $this->clients[$id]['handshaken'] = true;
        $this->clients[$id]['lastRead'] = $now;
        $this->clients[$id]['lastKeepAlive'] = $now;
        $this->clients[$id]['authenticated'] = $user !== null;
        $this->clients[$id]['userId'] = $userId;
        $this->clients[$id]['userName'] = $user !== null ? (string) ($user['username'] ?? '') : '';
        $this->clients[$id]['isAdmin'] = $user !== null && Users::isAdmin($user);
        $this->clients[$id]['sessionId'] = $user !== null ? EmbyAuth::sessionIdFor($userId, $deviceId) : '';
        $this->clients[$id]['deviceId'] = $deviceId;
        $this->clients[$id]['clientName'] = (string) $clientInfo['client'];
        $this->clients[$id]['writeBuf'] .= $handshake;
        $this->log(
            'client #' . $id . ' upgraded: GET ' . $path
            . ($user !== null ? ' user=#' . $userId . ' session=' . $this->clients[$id]['sessionId'] : ' (anonymous)')
        );

        // Frames pipelined in the same TCP segment as the upgrade request.
        if ($this->clients[$id]['readBuf'] !== '') {
            $this->processFrames($id, $now);
        }
    }

    private function queueFrame(int $id, int $opcode, string $payload): void
    {
        if (!isset($this->clients[$id])) {
            return;
        }
        $len = strlen($payload);
        $head = chr(0x80 | ($opcode & 0x0F)); // FIN=1, server frames are never masked
        if ($len <= 125) {
            $head .= chr($len);
        } elseif ($len <= 65535) {
            $head .= chr(126) . pack('n', $len);
        } else {
            $head .= chr(127) . pack('J', $len);
        }
        $this->clients[$id]['writeBuf'] .= $head . $payload;
    }

    /** Queue a Close frame with a status code/reason and mark the client closing. */
    private function closeWith(int $id, int $code, string $reason = ''): void
    {
        if (!isset($this->clients[$id]) || $this->clients[$id]['closing']) {
            return;
        }
        $payload = pack('n', $code) . substr($reason, 0, 123);
        if (!$this->clients[$id]['closeSent']) {
            $this->queueFrame($id, self::OP_CLOSE, $payload);
        }
        $this->clients[$id]['closing'] = true;
        $this->clients[$id]['closeSent'] = true;
        $this->clients[$id]['closeReason'] = 'close ' . $code . ($reason !== '' ? ' ' . $reason : '');
    }

    /** Protocol error: send a Close frame with $code (1002/1009) and stop reading. */
    private function failClient(int $id, int $code): void
    {
        if (!isset($this->clients[$id]) || $this->clients[$id]['closing']) {
            return;
        }
        if (!$this->clients[$id]['closeSent']) {
            $this->queueFrame($id, self::OP_CLOSE, pack('n', $code));
        }
        $this->clients[$id]['closing'] = true;
        $this->clients[$id]['closeSent'] = true;
        $this->clients[$id]['closeReason'] = 'protocol error ' . $code;
    }

    private static function validCloseCode(int $code): bool
    {
        if ($code >= 1000 && $code <= 1014 && !in_array($code, [1004, 1005, 1006], true)) {
            return true;
        }
        return $code >= 3000 && $code <= 4999;
    }

    /**
     * Parse and consume as many complete RFC 6455 frames as the client's read
     * buffer holds. Data messages are discarded (like the Go read loop); only
     * close/ping/pong and protocol limits have visible side effects.
     */
    private function processFrames(int $id, float $now): void
    {
        while (isset($this->clients[$id]) && !$this->clients[$id]['closing']) {
            $buf = $this->clients[$id]['readBuf'];
            $len = strlen($buf);
            if ($len < 2) {
                return;
            }
            $b0 = ord($buf[0]);
            $b1 = ord($buf[1]);
            $fin = ($b0 & 0x80) !== 0;
            $rsv = $b0 & 0x70;
            $opcode = $b0 & 0x0F;
            $masked = ($b1 & 0x80) !== 0;
            $plen = $b1 & 0x7F;
            $offset = 2;

            if ($rsv !== 0 || !$masked) {
                // No extensions negotiated and client frames MUST be masked.
                $this->failClient($id, 1002);
                return;
            }
            if ($plen === 126) {
                if ($len < 4) {
                    return;
                }
                $plen = (int) unpack('n', substr($buf, 2, 2))[1];
                $offset = 4;
            } elseif ($plen === 127) {
                if ($len < 10) {
                    return;
                }
                $u = unpack('J', substr($buf, 2, 8))[1];
                if (!is_int($u) || $u < 0 || $u > 0x7FFFFFFF) {
                    $this->failClient($id, 1009);
                    return;
                }
                $plen = $u;
                $offset = 10;
            }

            $isControl = ($opcode & 0x08) !== 0;
            if (!in_array($opcode, [self::OP_CONT, self::OP_TEXT, self::OP_BINARY, self::OP_CLOSE, self::OP_PING, self::OP_PONG], true)) {
                $this->failClient($id, 1002);
                return;
            }
            if ($isControl) {
                if (!$fin || $plen > 125) {
                    $this->failClient($id, 1002);
                    return;
                }
            } elseif ($plen > $this->maxPayload) {
                // Go's conn.SetReadLimit(4096) closes the connection once the
                // limit is exceeded; report 1009 (message too big).
                $this->failClient($id, 1009);
                return;
            }

            // Fragmentation and cumulative message size checks before waiting
            // for the full payload.
            if ($opcode === self::OP_CONT) {
                if ($this->clients[$id]['fragOpcode'] === null) {
                    $this->failClient($id, 1002);
                    return;
                }
                if (strlen($this->clients[$id]['fragBuf']) + $plen > $this->maxPayload) {
                    $this->failClient($id, 1009);
                    return;
                }
            } elseif ($opcode === self::OP_TEXT || $opcode === self::OP_BINARY) {
                if ($this->clients[$id]['fragOpcode'] !== null) {
                    $this->failClient($id, 1002);
                    return;
                }
            }

            $headerLen = $offset + 4; // masking key
            if ($len < $headerLen) {
                return;
            }
            if ($len < $headerLen + $plen) {
                return;
            }
            $mask = substr($buf, $offset, 4);
            $payload = substr($buf, $headerLen, $plen);
            $this->clients[$id]['readBuf'] = substr($buf, $headerLen + $plen);
            if ($plen > 0) {
                $payload ^= substr(str_repeat($mask, intdiv($plen + 3, 4)), 0, $plen);
            }
            // Any complete client frame (data, ping or pong) proves the peer is
            // alive, so it extends the read deadline like the Go Pong handler.
            $this->clients[$id]['lastRead'] = $now;

            switch ($opcode) {
                case self::OP_CLOSE:
                    if ($plen === 1) {
                        $this->failClient($id, 1002);
                        return;
                    }
                    if ($plen >= 2) {
                        $code = (int) unpack('n', substr($payload, 0, 2))[1];
                        if (!self::validCloseCode($code)) {
                            $this->failClient($id, 1002);
                            return;
                        }
                    }
                    if (!$this->clients[$id]['closeSent']) {
                        $this->queueFrame($id, self::OP_CLOSE, $payload);
                    }
                    $this->clients[$id]['closing'] = true;
                    $this->clients[$id]['closeSent'] = true;
                    $this->clients[$id]['closeReason'] = 'client close';
                    return;

                case self::OP_PING:
                    // Control frame Pong echoes the Ping application data.
                    $this->queueFrame($id, self::OP_PONG, $payload);
                    break;

                case self::OP_PONG:
                    // Deadline already extended via lastRead above.
                    break;

                case self::OP_TEXT:
                case self::OP_BINARY:
                    if ($fin) {
                        // Complete unfragmented message: discard it.
                        $this->clients[$id]['fragOpcode'] = null;
                        $this->clients[$id]['fragBuf'] = '';
                    } else {
                        $this->clients[$id]['fragOpcode'] = $opcode;
                        $this->clients[$id]['fragBuf'] = $payload;
                    }
                    break;

                case self::OP_CONT:
                    $this->clients[$id]['fragBuf'] .= $payload;
                    if ($fin) {
                        // Fragmented message complete: discard it.
                        $this->clients[$id]['fragOpcode'] = null;
                        $this->clients[$id]['fragBuf'] = '';
                    }
                    break;
            }
            if (strlen($this->clients[$id]['writeBuf']) > self::MAX_CLIENT_WRITE_BUFFER) {
                $this->dropClient($id, 'write buffer overflow');
                return;
            }
        }
    }
}
