<?php

declare(strict_types=1);

/**
 * Self-contained smoke test for the standalone Emby WebSocket gateway.
 *
 * Boots the app against a throwaway data directory, enables Emby, spawns
 * bin/emby_ws_server.php on a free local port with a 1 second keepalive and
 * exercises the gateway with a tiny raw RFC 6455 client:
 *   - HTTP upgrade (101 + Sec-WebSocket-Accept), second route, case-insensitive
 *   - server KeepAlive text frames arrive unmasked on time (two clients)
 *   - Ping -> Pong with the same payload; text/binary/fragmented data ignored
 *   - over-limit payload -> Close 1009, unmasked client frame -> Close 1002
 *   - unknown path -> 404, missing upgrade -> 426, method != GET -> 405
 *   - disabled Emby -> 404, Close handshake echoed, client cannot read after
 *
 * Usage: php tests/emby_ws_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

const WS_KEEPALIVE = '{"MessageType":"KeepAlive"}';
const WS_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

$passed = 0;
$failed = 0;

function wsCheck(bool $cond, string $label, mixed $debug = null): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS  $label\n";
    } else {
        $failed++;
        echo "  FAIL  $label\n";
        if ($debug !== null) {
            echo '        ' . (is_string($debug) ? $debug : json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n";
        }
    }
}

/** Build a client->server frame (masked by default per RFC 6455). */
function wsFrame(int $opcode, string $payload, bool $fin = true, bool $masked = true): string
{
    $b0 = ($fin ? 0x80 : 0x00) | ($opcode & 0x0F);
    $len = strlen($payload);
    $head = chr($b0);
    if ($len <= 125) {
        $head .= chr(($masked ? 0x80 : 0x00) | $len);
    } elseif ($len <= 65535) {
        $head .= chr(($masked ? 0x80 : 0x00) | 126) . pack('n', $len);
    } else {
        $head .= chr(($masked ? 0x80 : 0x00) | 127) . pack('J', $len);
    }
    if (!$masked) {
        return $head . $payload;
    }
    $mask = random_bytes(4);
    $maskedPayload = $len > 0 ? ($payload ^ substr(str_repeat($mask, intdiv($len + 3, 4)), 0, $len)) : '';
    return $head . $mask . $maskedPayload;
}

function wsUpgradeRequest(string $path, string $key = 'dGhlIHNhbXBsZSBub25jZQ==', ?string $method = 'GET', bool $withUpgrade = true): string
{
    $lines = [$method . ' ' . $path . ' HTTP/1.1', 'Host: 127.0.0.1', 'User-Agent: openlist-php-emby-ws-test'];
    if ($withUpgrade) {
        $lines[] = 'Upgrade: websocket';
        $lines[] = 'Connection: keep-alive, Upgrade';
        $lines[] = 'Sec-WebSocket-Key: ' . $key;
        $lines[] = 'Sec-WebSocket-Version: 13';
    }
    return implode("\r\n", $lines) . "\r\n\r\n";
}

/** Minimal non-blocking raw WebSocket client with timeouts. */
final class RawWs
{
    /** @var resource|null */
    public $sock = null;
    public string $buf = '';
    public int $port;

    public function __construct(int $port)
    {
        $this->port = $port;
    }

    public function open(float $timeout = 3.0): bool
    {
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $errstr, $timeout);
        if ($sock === false) {
            return false;
        }
        stream_set_blocking($sock, false);
        $this->sock = $sock;
        return true;
    }

    public function close(): void
    {
        if ($this->sock !== null) {
            if (is_resource($this->sock)) {
                @fclose($this->sock);
            }
            $this->sock = null;
        }
    }

    public function send(string $bytes, float $timeout = 3.0): bool
    {
        $deadline = microtime(true) + $timeout;
        while ($bytes !== '') {
            $rem = $deadline - microtime(true);
            if ($rem <= 0 || $this->sock === null) {
                return false;
            }
            $r = null;
            $w = [$this->sock];
            $e = null;
            $n = @stream_select($r, $w, $e, (int) floor($rem), (int) (($rem - floor($rem)) * 1000000));
            if ($n === false || $n === 0) {
                return false;
            }
            $written = @fwrite($this->sock, $bytes);
            if ($written === false) {
                return false;
            }
            if ($written === 0) {
                if (feof($this->sock)) {
                    return false;
                }
                usleep(2000);
                continue;
            }
            $bytes = substr($bytes, $written);
        }
        return true;
    }

    /** Read until at least $need bytes are buffered; false on EOF/timeout. */
    public function fill(int $need, float $timeout): bool
    {
        $deadline = microtime(true) + $timeout;
        while (strlen($this->buf) < $need) {
            if ($this->sock === null) {
                return false;
            }
            $rem = $deadline - microtime(true);
            if ($rem <= 0) {
                return false;
            }
            $r = [$this->sock];
            $w = null;
            $e = null;
            $sec = (int) floor($rem);
            $usec = (int) (($rem - $sec) * 1000000);
            $n = @stream_select($r, $w, $e, $sec, $usec);
            if ($n === false || $n === 0) {
                return false;
            }
            $chunk = @fread($this->sock, 8192);
            if ($chunk === '' || $chunk === false) {
                if (feof($this->sock)) {
                    return false;
                }
                usleep(2000);
                continue;
            }
            $this->buf .= $chunk;
        }
        return true;
    }

    /** @return array{status:int,headers:array<string,string>,raw:string}|null */
    public function readHttpHeaders(float $timeout = 3.0): ?array
    {
        $deadline = microtime(true) + $timeout;
        while (($pos = strpos($this->buf, "\r\n\r\n")) === false) {
            $rem = $deadline - microtime(true);
            if ($rem <= 0) {
                return null;
            }
            if (!$this->fill(strlen($this->buf) + 1, $rem)) {
                return null;
            }
        }
        $raw = substr($this->buf, 0, $pos);
        $this->buf = substr($this->buf, $pos + 4);
        $lines = explode("\r\n", $raw);
        $statusLine = (string) array_shift($lines);
        if (!preg_match('#^HTTP/\S+\s+(\d{3})#', $statusLine, $m)) {
            return null;
        }
        $headers = [];
        foreach ($lines as $line) {
            $p = strpos($line, ':');
            if ($p === false) {
                continue;
            }
            $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
        }
        return ['status' => (int) $m[1], 'headers' => $headers, 'raw' => $raw];
    }

    /** @return array{fin:bool,opcode:int,masked:bool,payload:string}|null */
    public function readFrame(float $timeout = 3.0): ?array
    {
        $deadline = microtime(true) + $timeout;
        $left = static fn (): float => max(0.001, $deadline - microtime(true));
        if (!$this->fill(2, $left())) {
            return null;
        }
        $b0 = ord($this->buf[0]);
        $b1 = ord($this->buf[1]);
        $fin = ($b0 & 0x80) !== 0;
        $opcode = $b0 & 0x0F;
        $masked = ($b1 & 0x80) !== 0;
        $len = $b1 & 0x7F;
        $off = 2;
        if ($len === 126) {
            if (!$this->fill(4, $left())) {
                return null;
            }
            $len = (int) unpack('n', substr($this->buf, 2, 2))[1];
            $off = 4;
        } elseif ($len === 127) {
            if (!$this->fill(10, $left())) {
                return null;
            }
            $len = (int) unpack('J', substr($this->buf, 2, 8))[1];
            $off = 10;
        }
        $maskKey = '';
        if ($masked) {
            if (!$this->fill($off + 4, $left())) {
                return null;
            }
            $maskKey = substr($this->buf, $off, 4);
            $off += 4;
        }
        if (!$this->fill($off + $len, $left())) {
            return null;
        }
        $payload = substr($this->buf, $off, $len);
        $this->buf = substr($this->buf, $off + $len);
        if ($masked && $len > 0) {
            $payload ^= substr(str_repeat($maskKey, intdiv($len + 3, 4)), 0, $len);
        }
        return ['fin' => $fin, 'opcode' => $opcode, 'masked' => $masked, 'payload' => $payload];
    }

    /**
     * Read frames until $accept returns true; other frames (e.g. KeepAlive)
     * are skipped. Returns the matching frame or null on timeout/EOF.
     *
     * @param callable(array):bool $accept
     * @return array{fin:bool,opcode:int,masked:bool,payload:string}|null
     */
    public function readFrameMatching(callable $accept, float $timeout = 2.5): ?array
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            $rem = $deadline - microtime(true);
            if ($rem <= 0) {
                return null;
            }
            $frame = $this->readFrame($rem);
            if ($frame === null) {
                return null;
            }
            if ($accept($frame)) {
                return $frame;
            }
        }
    }

    /** True if any frame other than a KeepAlive text frame arrives in the window. */
    public function sawDataFrame(float $window): bool
    {
        $deadline = microtime(true) + $window;
        while (true) {
            $rem = $deadline - microtime(true);
            if ($rem <= 0) {
                return false;
            }
            $frame = $this->readFrame($rem);
            if ($frame === null) {
                return false;
            }
            if ($frame['opcode'] === 0x1 && $frame['payload'] === WS_KEEPALIVE) {
                continue;
            }
            return true;
        }
    }

    /** @return array{status:int,headers:array<string,string>}|null */
    public function handshake(string $path = '/@emby/embywebsocket', string $key = 'dGhlIHNhbXBsZSBub25jZQ=='): ?array
    {
        if (!$this->open() || !$this->send(wsUpgradeRequest($path, $key))) {
            return null;
        }
        return $this->readHttpHeaders(3.0);
    }

    public function isEof(float $timeout = 1.0): bool
    {
        if ($this->sock === null) {
            return true;
        }
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            if (feof($this->sock)) {
                return true;
            }
            $rem = max(0.01, $deadline - microtime(true));
            $r = [$this->sock];
            $w = null;
            $e = null;
            $n = @stream_select($r, $w, $e, 0, (int) ($rem * 1000000));
            if ($n === false) {
                return false;
            }
            if ($n === 0) {
                continue;
            }
            $chunk = @fread($this->sock, 8192);
            if ($chunk === '' || $chunk === false) {
                if (feof($this->sock)) {
                    return true;
                }
                usleep(5000);
                continue;
            }
            $this->buf .= $chunk;
        }
        return false;
    }
}

/** One-shot plain HTTP request through the gateway; returns status + headers. */
function wsHttpExchange(int $port, string $rawRequest): ?array
{
    $c = new RawWs($port);
    if (!$c->open()) {
        return null;
    }
    if (!$c->send($rawRequest)) {
        $c->close();
        return null;
    }
    $resp = $c->readHttpHeaders(3.0);
    $c->close();
    return $resp;
}

function wsRemoveDir(string $dir): bool
{
    if (!is_dir($dir)) {
        return true;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($p) && !is_link($p)) {
            wsRemoveDir($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
    return !is_dir($dir);
}

$root = dirname(__DIR__);
$dataDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-emby-ws-' . getmypid() . '-' . bin2hex(random_bytes(3));
$outLog = $dataDir . DIRECTORY_SEPARATOR . 'gateway.out.log';
$errLog = $dataDir . DIRECTORY_SEPARATOR . 'gateway.err.log';
$proc = null;
$app = null;
/** @var RawWs[] $sockets */
$sockets = [];

function wsCleanup(): void
{
    global $proc, $app, $sockets, $dataDir;
    foreach ($sockets as $c) {
        $c->close();
    }
    $sockets = [];
    if (is_resource($proc)) {
        $status = proc_get_status($proc);
        if ($status['running']) {
            @proc_terminate($proc, 9);
            $deadline = microtime(true) + 2.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    break;
                }
                usleep(50000);
            }
        }
        @proc_close($proc);
        $proc = null;
    }
    // Release the SQLite handle held by the test process so the data dir can
    // be removed on Windows, where open handles block deletion.
    $app = null;
    gc_collect_cycles();
    for ($i = 0; $i < 20; $i++) {
        if (wsRemoveDir($dataDir)) {
            break;
        }
        usleep(100000);
    }
}

function wsFindFreePort(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        throw new RuntimeException('failed to allocate a free port: ' . $errstr);
    }
    $name = (string) stream_socket_get_name($sock, false);
    fclose($sock);
    $pos = strrpos($name, ':');
    return $pos === false ? 0 : (int) substr($name, $pos + 1);
}

@mkdir($dataDir, 0777, true);
// Point App::boot() at the throwaway data dir (same one the gateway gets via --data).
putenv('OPENLIST_DATA=' . $dataDir);
$_ENV['OPENLIST_DATA'] = $dataDir;
$_SERVER['OPENLIST_DATA'] = $dataDir;
putenv('OPENLIST_ADMIN_PASSWORD=admin123');
$app = \OpenList\App::boot($root);
$app->settings->reload();
$app->settings->set('media_enabled', 'true');
$app->settings->set('media_emby_enabled', 'true');

$port = wsFindFreePort();
wsCheck($port > 0, 'allocated free local port for gateway', $port);
if ($port <= 0) {
    wsCleanup();
    exit(1);
}

$cmd = [PHP_BINARY];
$ini = php_ini_loaded_file();
if ($ini !== false && $ini !== '') {
    $cmd[] = '-c';
    $cmd[] = $ini;
}
$cmd[] = $root . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'emby_ws_server.php';
$cmd[] = '--data=' . $dataDir;
$cmd[] = '--listen=127.0.0.1:' . $port;
$cmd[] = '--keepalive=1';
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['file', $outLog, 'a'],
    2 => ['file', $errLog, 'a'],
];
$proc = @proc_open($cmd, $descriptors, $pipes, $root);
if (is_resource($proc) && isset($pipes[0]) && is_resource($pipes[0])) {
    fclose($pipes[0]);
}

$ready = false;
if (is_resource($proc)) {
    $deadline = microtime(true) + 8.0;
    while (microtime(true) < $deadline) {
        $st = proc_get_status($proc);
        if (!$st['running']) {
            break;
        }
        $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($probe)) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(100000);
    }
}
wsCheck($ready, 'standalone gateway starts and listens on the chosen port', [
    'port' => $port,
    'stderr' => is_file($errLog) ? (string) @file_get_contents($errLog) : '',
    'stdout' => is_file($outLog) ? (string) @file_get_contents($outLog) : '',
]);
if (!$ready) {
    wsCleanup();
    exit(1);
}

$sampleKey = 'dGhlIHNhbXBsZSBub25jZQ==';
$expectedAccept = base64_encode(sha1($sampleKey . WS_GUID, true)); // s3pPLMBiTxaQ9kYGzzhZRbK+xOo=

try {
    // ---- 1. Upgrade on the main route ----
    $a = new RawWs($port);
    $sockets[] = $a;
    $respA = $a->handshake('/@emby/embywebsocket', $sampleKey);
    wsCheck(
        $respA !== null
            && $respA['status'] === 101
            && ($respA['headers']['upgrade'] ?? '') === 'websocket'
            && strtolower($respA['headers']['connection'] ?? '') === 'upgrade'
            && ($respA['headers']['sec-websocket-accept'] ?? '') === $expectedAccept,
        'gateway upgrade returns 101 with RFC6455 Sec-WebSocket-Accept',
        $respA
    );

    // ---- 2. Server pushes unmasked KeepAlive text frame every 1s ----
    $kaA = $a->readFrameMatching(static fn (array $f): bool => $f['opcode'] === 0x1 && $f['payload'] === WS_KEEPALIVE, 2.6);
    wsCheck(
        $kaA !== null && $kaA['fin'] === true && $kaA['masked'] === false && $kaA['payload'] === WS_KEEPALIVE,
        'client A receives unmasked KeepAlive text frame within keepalive interval',
        $kaA
    );

    // ---- 3. Ping -> Pong with same payload ----
    $a->send(wsFrame(0x9, 'ping-payload-1'));
    $pong = $a->readFrameMatching(static fn (array $f): bool => $f['opcode'] === 0xA, 2.0);
    wsCheck(
        $pong !== null && $pong['fin'] === true && $pong['masked'] === false && $pong['payload'] === 'ping-payload-1',
        'masked Ping is answered with an unmasked Pong carrying the same payload',
        $pong
    );

    // ---- 4. Text and binary messages are discarded, connection stays open ----
    $a->send(wsFrame(0x1, 'hello-ignored'));
    $a->send(wsFrame(0x2, "\x00\x01\x02\xFF"));
    $unexpected = $a->sawDataFrame(0.45);
    $a->send(wsFrame(0x9, 'still-alive'));
    $pong2 = $a->readFrameMatching(static fn (array $f): bool => $f['opcode'] === 0xA, 2.0);
    wsCheck(
        !$unexpected && $pong2 !== null && $pong2['payload'] === 'still-alive',
        'masked text/binary messages are ignored and the connection stays open',
        ['unexpectedDataFrame' => $unexpected, 'pong' => $pong2]
    );

    // ---- 5. Fragmented text message accepted and ignored ----
    $a->send(wsFrame(0x1, 'frag-', false));
    $a->send(wsFrame(0x0, 'part2-', false));
    $a->send(wsFrame(0x9, 'mid-frag-ping')); // control frame interleaved in a fragmented message
    $midPong = $a->readFrameMatching(static fn (array $f): bool => $f['opcode'] === 0xA, 2.0);
    $a->send(wsFrame(0x0, 'end', true));
    $unexpectedFrag = $a->sawDataFrame(0.4);
    $a->send(wsFrame(0x9, 'after-frag'));
    $pong3 = $a->readFrameMatching(static fn (array $f): bool => $f['opcode'] === 0xA, 2.0);
    wsCheck(
        $midPong !== null && $midPong['payload'] === 'mid-frag-ping'
            && !$unexpectedFrag && $pong3 !== null && $pong3['payload'] === 'after-frag',
        'fragmented client text frame is accepted/ignored and control frames work mid-fragment',
        ['midPong' => $midPong, 'unexpected' => $unexpectedFrag, 'pong' => $pong3]
    );

    // ---- 6. Second concurrent client (media browser route, mixed case) ----
    $b = new RawWs($port);
    $sockets[] = $b;
    $respB = $b->handshake('/@mediabrowser/EmbyWebSocket', 'dGhlIHNhbXBsZSBub25jZQ==');
    $kaB = $b->readFrameMatching(static fn (array $f): bool => $f['opcode'] === 0x1 && $f['payload'] === WS_KEEPALIVE, 2.6);
    $a->send(wsFrame(0x9, 'a-still-there'));
    $pongA = $a->readFrameMatching(static fn (array $f): bool => $f['opcode'] === 0xA, 2.0);
    wsCheck(
        $respB !== null && $respB['status'] === 101
            && ($respB['headers']['sec-websocket-accept'] ?? '') === $expectedAccept
            && $kaB !== null && $kaB['payload'] === WS_KEEPALIVE
            && $kaB['masked'] === false
            && $pongA !== null && $pongA['payload'] === 'a-still-there',
        'second concurrent client upgrades on /@mediabrowser route and both receive KeepAlive/Pong',
        ['respB' => $respB, 'kaB' => $kaB, 'pongA' => $pongA]
    );

    // ---- 7. Route and HTTP error handling ----
    $notFound = wsHttpExchange($port, wsUpgradeRequest('/@emby/unknown'));
    $missingUpgrade = wsHttpExchange($port, wsUpgradeRequest('/@emby/embywebsocket', $sampleKey, 'GET', false));
    wsCheck(
        $notFound !== null && $notFound['status'] === 404
            && $missingUpgrade !== null && $missingUpgrade['status'] === 426
            && strtolower($missingUpgrade['headers']['upgrade'] ?? '') === 'websocket'
            && ($missingUpgrade['headers']['sec-websocket-version'] ?? '') === '13',
        'unknown path returns 404 and missing Upgrade returns 426 with websocket hints',
        ['notFound' => $notFound, 'missingUpgrade' => $missingUpgrade]
    );

    $wrongMethod = wsHttpExchange($port, wsUpgradeRequest('/@emby/embywebsocket', $sampleKey, 'POST', true));
    $badKey = wsHttpExchange($port, wsUpgradeRequest('/@emby/embywebsocket', 'not-a-valid-key', 'GET', true));
    $ping = wsHttpExchange($port, "GET /ping HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
    wsCheck(
        $wrongMethod !== null && $wrongMethod['status'] === 405
            && $badKey !== null && $badKey['status'] === 400
            && $ping !== null && $ping['status'] === 200,
        'non-GET upgrade returns 405, malformed Sec-WebSocket-Key returns 400, /ping returns 200',
        ['wrongMethod' => $wrongMethod, 'badKey' => $badKey, 'ping' => $ping]
    );

    // ---- 8. Disabled Emby returns 404 without restarting the gateway ----
    $app->settings->set('media_emby_enabled', 'false');
    $disabled = wsHttpExchange($port, wsUpgradeRequest('/@emby/embywebsocket'));
    $app->settings->set('media_emby_enabled', 'true');
    $enabledAgain = wsHttpExchange($port, wsUpgradeRequest('/@emby/embywebsocket'));
    wsCheck(
        $disabled !== null && $disabled['status'] === 404
            && $enabledAgain !== null && $enabledAgain['status'] === 101,
        'gateway returns 404 while media_emby_enabled=false and accepts again once re-enabled',
        ['disabled' => $disabled, 'enabledAgain' => $enabledAgain]
    );

    // ---- 9. Over-limit payload -> Close 1009 ----
    $c = new RawWs($port);
    $sockets[] = $c;
    $c->handshake('/@emby/embywebsocket', $sampleKey);
    $c->send(wsFrame(0x1, str_repeat('A', 4097)));
    $closeBig = $c->readFrameMatching(static fn (array $f): bool => $f['opcode'] === 0x8, 2.5);
    $codeBig = ($closeBig !== null && strlen($closeBig['payload']) >= 2) ? (int) unpack('n', substr($closeBig['payload'], 0, 2))[1] : 0;
    $eofBig = $c->isEof(1.5);
    wsCheck(
        $closeBig !== null && $closeBig['masked'] === false && $codeBig === 1009 && $eofBig,
        'payload larger than 4096 bytes is rejected with Close 1009 and the connection is closed',
        ['close' => $closeBig, 'code' => $codeBig, 'eof' => $eofBig]
    );

    // ---- 10. Unmasked client frame -> Close 1002 ----
    $d = new RawWs($port);
    $sockets[] = $d;
    $d->handshake('/@emby/embywebsocket', $sampleKey);
    $d->send(wsFrame(0x1, 'unmasked', true, false));
    $closeProto = $d->readFrameMatching(static fn (array $f): bool => $f['opcode'] === 0x8, 2.5);
    $codeProto = ($closeProto !== null && strlen($closeProto['payload']) >= 2) ? (int) unpack('n', substr($closeProto['payload'], 0, 2))[1] : 0;
    $eofProto = $d->isEof(1.5);
    wsCheck(
        $closeProto !== null && $codeProto === 1002 && $eofProto,
        'unmasked client frame is a protocol error: Close 1002 and connection closed',
        ['close' => $closeProto, 'code' => $codeProto, 'eof' => $eofProto]
    );

    // ---- 11. Client Close handshake is echoed and connection closes ----
    $closePayload = pack('n', 1000) . 'bye';
    $b->send(wsFrame(0x8, $closePayload));
    $closeReply = $b->readFrameMatching(static fn (array $f): bool => $f['opcode'] === 0x8, 2.5);
    $eofB = $b->isEof(1.5);
    wsCheck(
        $closeReply !== null && $closeReply['masked'] === false && $closeReply['payload'] === $closePayload && $eofB,
        'client Close frame is echoed by the server and the connection is closed',
        ['reply' => $closeReply, 'eof' => $eofB]
    );

    // ---- 12. Over-limit / protocol errors did not disturb the other client ----
    $a->send(wsFrame(0x9, 'final-check'));
    $finalPong = $a->readFrameMatching(static fn (array $f): bool => $f['opcode'] === 0xA, 2.0);
    wsCheck(
        $finalPong !== null && $finalPong['payload'] === 'final-check',
        'first client remains functional after other clients were closed',
        $finalPong
    );
} catch (\Throwable $e) {
    wsCheck(false, 'unexpected exception during websocket tests', $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

foreach ($sockets as $c) {
    $c->close();
}
$sockets = [];
wsCleanup();
wsCheck(!is_dir($dataDir), 'gateway process and temporary data dir cleaned up', ['dataDirExists' => is_dir($dataDir)]);

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
