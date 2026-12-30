<?php

declare(strict_types=1);

/**
 * Self-contained test for the Emby session event spool + WebSocket gateway.
 *
 * Covers:
 *   - EmbyEventQueue enqueue/consume, single-consumer claim, expiry, corrupt
 *     spool recovery, unknown-type drop and capacity limiting
 *   - HTTP API event enqueue (Sessions/Playing*, PlayingItems, favorites,
 *     session capabilities) and preserved HTTP behaviours
 *   - standalone gateway authenticated broadcast, multi-client fan-out,
 *     per-user filtering, admin visibility, anonymous clients ignored,
 *     invalid token handshake rejected, malformed/expired spool entries
 *     dropped without stopping the loop, close cleanup
 *
 * Usage: php tests/emby_events_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Fs\MediaService;
use OpenList\Support\EmbyAuth;
use OpenList\Support\EmbyEventQueue;

const EV_KEEPALIVE = '{"MessageType":"KeepAlive"}';
const EV_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

$passed = 0;
$failed = 0;

function evCheck(bool $cond, string $label, mixed $debug = null): void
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

function evFrame(int $opcode, string $payload, bool $fin = true): string
{
    $b0 = ($fin ? 0x80 : 0x00) | ($opcode & 0x0F);
    $len = strlen($payload);
    $head = chr($b0);
    if ($len <= 125) {
        $head .= chr(0x80 | $len);
    } elseif ($len <= 65535) {
        $head .= chr(0x80 | 126) . pack('n', $len);
    } else {
        $head .= chr(0x80 | 127) . pack('J', $len);
    }
    $mask = random_bytes(4);
    $masked = $len > 0 ? ($payload ^ substr(str_repeat($mask, intdiv($len + 3, 4)), 0, $len)) : '';
    return $head . $mask . $masked;
}

final class EvWs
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

    /** @param callable(array):bool $accept */
    public function readFrameMatching(callable $accept, float $timeout = 3.0): ?array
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

    /** @param array<int,string> $headers */
    public function handshake(string $path, array $headers = []): ?array
    {
        if (!$this->open()) {
            return null;
        }
        $key = base64_encode(random_bytes(16));
        $lines = [
            'GET ' . $path . ' HTTP/1.1',
            'Host: 127.0.0.1:' . $this->port,
            'Upgrade: websocket',
            'Connection: Upgrade',
            'Sec-WebSocket-Key: ' . $key,
            'Sec-WebSocket-Version: 13',
        ];
        foreach ($headers as $line) {
            $lines[] = $line;
        }
        if (!$this->send(implode("\r\n", $lines) . "\r\n\r\n")) {
            return null;
        }
        $resp = $this->readHttpHeaders(3.0);
        if ($resp !== null && $resp['status'] === 101) {
            $expected = base64_encode(sha1($key . EV_GUID, true));
            if (($resp['headers']['sec-websocket-accept'] ?? '') !== $expected) {
                return null;
            }
        }
        return $resp;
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

/** Read the next non-KeepAlive text event frame. */
function evReadEvent(EvWs $ws, float $timeout = 3.5): ?array
{
    $frame = $ws->readFrameMatching(
        static fn (array $f): bool => $f['opcode'] === 0x1 && $f['payload'] !== EV_KEEPALIVE,
        $timeout
    );
    if ($frame === null) {
        return null;
    }
    $data = json_decode($frame['payload'], true);
    return ['frame' => $frame, 'data' => is_array($data) ? $data : null, 'raw' => $frame['payload']];
}

/** @return array<int,array<string,mixed>> */
function evReadEvents(EvWs $ws, int $count, float $timeout = 4.0): array
{
    $out = [];
    $deadline = microtime(true) + $timeout;
    for ($i = 0; $i < $count; $i++) {
        $rem = $deadline - microtime(true);
        if ($rem <= 0) {
            break;
        }
        $ev = evReadEvent($ws, $rem);
        if ($ev === null) {
            break;
        }
        $out[] = $ev;
    }
    return $out;
}

/** @param array<int,array<string,mixed>> $events */
function evTypes(array $events): array
{
    $types = [];
    foreach ($events as $ev) {
        $types[] = (string) ($ev['data']['MessageType'] ?? '');
    }
    sort($types);
    return $types;
}

/** @param array<int,array<string,mixed>> $events */
function evFind(array $events, string $type): ?array
{
    foreach ($events as $ev) {
        if (($ev['data']['MessageType'] ?? '') === $type) {
            return $ev;
        }
    }
    return null;
}

/** @return array{status:int,body:string,json:array<string,mixed>|null} */
function evHttp(int $port, string $method, string $path, mixed $json = null, array $headers = []): array
{
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $list = [];
    foreach ($headers as $k => $v) {
        $list[] = $k . ': ' . $v;
    }
    if ($json !== null) {
        $list[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => $list,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $decoded = json_decode((string) $body, true);
    return ['status' => $status, 'body' => (string) $body, 'json' => is_array($decoded) ? $decoded : null];
}

function evFreePort(): int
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

function evRemoveDir(string $dir): bool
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
            evRemoveDir($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
    return !is_dir($dir);
}

/** @param resource|null $proc */
function evStopProc(&$proc): void
{
    if (!is_resource($proc)) {
        $proc = null;
        return;
    }
    $status = proc_get_status($proc);
    if (!empty($status['running'])) {
        @proc_terminate($proc, 9);
        $deadline = microtime(true) + 2.0;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($proc);
            if (empty($status['running'])) {
                break;
            }
            usleep(50000);
        }
    }
    @proc_close($proc);
    $proc = null;
}

function evWaitPort(int $port, float $timeout = 8.0): bool
{
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($probe)) {
            fclose($probe);
            return true;
        }
        usleep(50000);
    }
    return false;
}

$root = dirname(__DIR__);
$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-emby-events-' . getmypid() . '-' . bin2hex(random_bytes(3));
$dataDir = $tmpRoot . DIRECTORY_SEPARATOR . 'data';
$fixture = $tmpRoot . DIRECTORY_SEPARATOR . 'fixture';
@mkdir($dataDir, 0777, true);
@mkdir($fixture . DIRECTORY_SEPARATOR . 'video', 0777, true);
file_put_contents($fixture . DIRECTORY_SEPARATOR . 'video' . DIRECTORY_SEPARATOR . 'movie.mp4', 'fake emby movie bytes');

$httpProc = null;
$gwProc = null;
$httpLog = $tmpRoot . DIRECTORY_SEPARATOR . 'http.log';
$gwLog = $tmpRoot . DIRECTORY_SEPARATOR . 'gateway.log';
/** @var EvWs[] $sockets */
$sockets = [];
/** @var array<string,string> $tokens */
$tokens = [];
$bobId = 0;
$carolId = 0;
$itemId = 0;

function evCleanup(): void
{
    global $sockets, $httpProc, $gwProc, $tmpRoot;
    foreach ($sockets as $c) {
        $c->close();
    }
    $sockets = [];
    evStopProc($httpProc);
    evStopProc($gwProc);
    gc_collect_cycles();
    for ($i = 0; $i < 30; $i++) {
        if (evRemoveDir($tmpRoot)) {
            break;
        }
        usleep(100000);
    }
}

try {
    // ------------------------------------------------------------------
    // 1. Queue unit behaviour
    // ------------------------------------------------------------------
    echo "== EmbyEventQueue unit ==\n";
    $unitDir = $tmpRoot . DIRECTORY_SEPARATOR . 'queue-unit';
    @mkdir($unitDir, 0777, true);
    $q = new EmbyEventQueue($unitDir, 2, 3);
    $msg = ['MessageType' => 'PlaybackProgress', 'SessionId' => 's1', 'UserId' => '7', 'ItemId' => '9', 'PositionTicks' => 100, 'PlayState' => ['PositionTicks' => 100]];
    $id1 = $q->enqueue('PlaybackProgress', 7, $msg);
    evCheck($id1 === 1 && is_file($q->file()), 'enqueue writes event to data-directory spool file', ['id' => $id1, 'file' => $q->file()]);
    $other = new EmbyEventQueue($unitDir, 2, 3);
    $claimed = $other->consume();
    evCheck(
        count($claimed) === 1
            && ($claimed[0]['type'] ?? '') === 'PlaybackProgress'
            && ($claimed[0]['user_id'] ?? -1) === 7
            && ($claimed[0]['message']['UserId'] ?? '') === '7'
            && ($claimed[0]['message']['PlayState']['PositionTicks'] ?? -1) === 100,
        'a second queue instance claims the queued event with message payload intact',
        $claimed
    );
    evCheck($q->consume() === [], 'claimed events are cleared and never consumed twice');
    evCheck($q->enqueue('NotAType', 7, ['MessageType' => 'NotAType']) === null, 'unknown event types are rejected by enqueue');

    // Expired event is dropped safely.
    $q->enqueue('PlaybackProgress', 7, $msg, time() - 10);
    evCheck($q->consume() === [], 'expired events are discarded on consume');

    // Corrupted spool recovers instead of throwing.
    file_put_contents($q->file(), '{broken-json');
    evCheck($q->consume() === [] && $q->enqueue('Sessions', 7, ['MessageType' => 'Sessions', 'UserId' => '7', 'Data' => []]) !== null, 'corrupted spool is reset safely and accepts new events');

    // Mixed malformed/unknown/valid raw batch + capacity cap.
    $raw = [
        'next_id' => 50,
        'events' => [
            'garbage',
            ['id' => 1, 'type' => 'Bogus', 'created_at' => time(), 'user_id' => 7, 'message' => ['MessageType' => 'Bogus']],
            ['id' => 2, 'type' => 'PlaybackStart', 'created_at' => time() - 30, 'user_id' => 7, 'message' => ['MessageType' => 'PlaybackStart']],
            ['id' => 3, 'type' => 'Sessions', 'created_at' => time(), 'user_id' => 7, 'message' => ['MessageType' => 'Sessions', 'UserId' => '7', 'Data' => []]],
            ['id' => 4, 'type' => 'PlaybackStopped', 'created_at' => time(), 'user_id' => 7, 'message' => ['MessageType' => 'PlaybackStopped', 'UserId' => '7', 'ItemId' => '9']],
        ],
    ];
    file_put_contents($q->file(), json_encode($raw));
    $mixed = $q->consume();
    evCheck(
        count($mixed) === 2
            && ($mixed[0]['type'] ?? '') === 'Sessions'
            && ($mixed[1]['type'] ?? '') === 'PlaybackStopped',
        'raw spool drops garbage/unknown/expired entries and keeps valid events in order',
        $mixed
    );

    $capDir = $tmpRoot . DIRECTORY_SEPARATOR . 'queue-cap';
    @mkdir($capDir, 0777, true);
    $cap = new EmbyEventQueue($capDir, 60, 3);
    for ($i = 1; $i <= 5; $i++) {
        $cap->enqueue('Sessions', 1, ['MessageType' => 'Sessions', 'UserId' => '1', 'Seq' => $i]);
    }
    $capEvents = $cap->consume();
    evCheck(
        count($capEvents) === 3
            && ($capEvents[0]['message']['Seq'] ?? 0) === 3
            && ($capEvents[2]['message']['Seq'] ?? 0) === 5,
        'spool capacity keeps the newest events only',
        $capEvents
    );

    // ------------------------------------------------------------------
    // 2. Application fixture (media item, users, tokens)
    // ------------------------------------------------------------------
    echo "== Fixture setup ==\n";
    putenv('OPENLIST_DATA=' . $dataDir);
    $_ENV['OPENLIST_DATA'] = $dataDir;
    $_SERVER['OPENLIST_DATA'] = $dataDir;
    putenv('OPENLIST_ADMIN_PASSWORD=admin123');
    $_ENV['OPENLIST_ADMIN_PASSWORD'] = 'admin123';
    $_SERVER['OPENLIST_ADMIN_PASSWORD'] = 'admin123';

    $app = App::boot($root);
    $app->settings->reload();
    $app->settings->set('media_enabled', 'true');
    $app->settings->set('media_emby_enabled', 'true');
    $app->store->createStorage([
        'mount_path' => '/media',
        'order' => 0,
        'driver' => 'Local',
        'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]),
        'status' => 'work',
        'disabled' => false,
    ]);
    $media = new MediaService($app);
    $media->createScanPath(['media_type' => 'video', 'name' => 'Movies', 'path' => '/media/video']);
    $scan = $media->scan('video');
    $items = $media->items('video', 1, 10)['content'];
    $itemId = (int) ($items[0]['id'] ?? 0);
    evCheck($itemId > 0, 'fixture media item scanned', ['scan' => $scan, 'items' => $items]);
    if ($itemId <= 0) {
        evCleanup();
        exit(1);
    }

    $makeUser = static function (App $a, string $name, string $password): array {
        $salt = bin2hex(random_bytes(8));
        $id = $a->store->createUser([
            'username' => $name,
            'pwd_hash' => Users::twoHashPwd($password, $salt),
            'pwd_ts' => 0,
            'salt' => $salt,
            'password' => '',
            'base_path' => '/',
            'role' => Users::ROLE_GENERAL,
            'disabled' => false,
            'permission' => Users::ADMIN_DEFAULT_PERMISSION,
            'otp_secret' => '',
            'sso_id' => '',
            'authn' => '[]',
            'allow_ldap' => true,
        ]);
        $row = $a->store->userById($id);
        return $row ?? [];
    };
    $admin = $app->store->userByName('admin') ?? [];
    $bob = $makeUser($app, 'bob', 'bobpass');
    $carol = $makeUser($app, 'carol', 'carolpass');
    $bobId = (int) ($bob['id'] ?? 0);
    $carolId = (int) ($carol['id'] ?? 0);
    $tokens['admin'] = $app->auth->generateToken($admin);
    $tokens['bob'] = $app->auth->generateToken($bob);
    $tokens['carol'] = $app->auth->generateToken($carol);
    evCheck($bobId > 0 && $carolId > 0 && $tokens['bob'] !== '' && $tokens['carol'] !== '', 'admin/bob/carol users and tokens ready', ['bob' => $bobId, 'carol' => $carolId]);

    // Release SQLite handles held by the test process before spawning servers.
    unset($media, $items, $app, $admin, $bob, $carol);
    gc_collect_cycles();

    // ------------------------------------------------------------------
    // 3. Spawn HTTP API server + standalone WebSocket gateway
    // ------------------------------------------------------------------
    echo "== Servers ==\n";
    $httpPort = evFreePort();
    do {
        $wsPort = evFreePort();
    } while ($wsPort === $httpPort);
    $phpBase = [PHP_BINARY];
    $ini = php_ini_loaded_file();
    if (is_string($ini) && $ini !== '') {
        $phpBase[] = '-c';
        $phpBase[] = $ini;
    }
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    $env['OPENLIST_DATA'] = $dataDir;
    $env['OPENLIST_ADMIN_PASSWORD'] = 'admin123';

    $httpCmd = array_merge($phpBase, [
        '-S', '127.0.0.1:' . $httpPort,
        '-t', $root . DIRECTORY_SEPARATOR . 'public',
        $root . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'index.php',
    ]);
    $httpProc = @proc_open(
        $httpCmd,
        [0 => ['pipe', 'r'], 1 => ['file', $httpLog, 'a'], 2 => ['file', $httpLog, 'a']],
        $pipes1,
        $root,
        $env,
        ['bypass_shell' => true]
    );
    if (isset($pipes1[0]) && is_resource($pipes1[0])) {
        fclose($pipes1[0]);
    }

    $gwCmd = array_merge($phpBase, [
        $root . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'emby_ws_server.php',
        '--data=' . $dataDir,
        '--listen=127.0.0.1:' . $wsPort,
        '--keepalive=30',
    ]);
    $gwProc = @proc_open(
        $gwCmd,
        [0 => ['pipe', 'r'], 1 => ['file', $gwLog, 'a'], 2 => ['file', $gwLog, 'a']],
        $pipes2,
        $root,
        $env,
        ['bypass_shell' => true]
    );
    if (isset($pipes2[0]) && is_resource($pipes2[0])) {
        fclose($pipes2[0]);
    }

    $httpReady = is_resource($httpProc) && evWaitPort($httpPort);
    $gwReady = is_resource($gwProc) && evWaitPort($wsPort);
    evCheck($httpReady && $gwReady, 'HTTP API server and WebSocket gateway start on free local ports', [
        'httpPort' => $httpPort,
        'wsPort' => $wsPort,
        'httpLog' => is_file($httpLog) ? (string) @file_get_contents($httpLog) : '',
        'gwLog' => is_file($gwLog) ? (string) @file_get_contents($gwLog) : '',
    ]);
    if (!$httpReady || !$gwReady) {
        evCleanup();
        exit(1);
    }

    $bobHeader = ['X-Emby-Token' => $tokens['bob']];
    $adminHeader = ['X-Emby-Token' => $tokens['admin']];
    $carolHeader = ['X-Emby-Token' => $tokens['carol']];

    // HTTP API still serves Emby public info / authenticated requests.
    $pub = evHttp($httpPort, 'GET', '/@emby/System/Info/Public');
    evCheck($pub['status'] === 200 && ($pub['json']['Id'] ?? '') === 'openlist-phpos', 'Emby HTTP API remains available alongside event spool', $pub);
    $me = evHttp($httpPort, 'GET', '/@emby/Users/' . $bobId, null, $bobHeader);
    evCheck($me['status'] === 200 && ($me['json']['Name'] ?? '') === 'bob', 'Emby JWT token from fixture authenticates HTTP and WS', $me);

    // ------------------------------------------------------------------
    // 4. WebSocket authentication / connect clients
    // ------------------------------------------------------------------
    echo "== WebSocket clients ==\n";
    $expectedBobTvSession = EmbyAuth::sessionIdFor($bobId, 'bob-tv');
    $bob1 = new EvWs($wsPort);
    $sockets[] = $bob1;
    $respBob1 = $bob1->handshake('/@emby/embywebsocket?api_key=' . rawurlencode($tokens['bob']) . '&DeviceId=bob-tv&Client=EmbyTest&Device=LivingRoom');
    evCheck($respBob1 !== null && $respBob1['status'] === 101, 'bob client 1 upgrades with api_key query token', $respBob1);

    $bob2 = new EvWs($wsPort);
    $sockets[] = $bob2;
    $respBob2 = $bob2->handshake('/@mediabrowser/embywebsocket', [
        'X-Emby-Token: ' . $tokens['bob'],
        'X-Emby-Authorization: MediaBrowser Client="EmbyTest", Device="Phone", DeviceId="bob-phone", Version="4.8.0", Token="' . $tokens['bob'] . '"',
    ]);
    evCheck($respBob2 !== null && $respBob2['status'] === 101, 'bob client 2 upgrades with X-Emby-Token / X-Emby-Authorization headers', $respBob2);

    $adminWs = new EvWs($wsPort);
    $sockets[] = $adminWs;
    $respAdmin = $adminWs->handshake('/@emby/embywebsocket?api_key=' . rawurlencode($tokens['admin']) . '&DeviceId=admin-web');
    evCheck($respAdmin !== null && $respAdmin['status'] === 101, 'admin client upgrades with token', $respAdmin);

    $carolWs = new EvWs($wsPort);
    $sockets[] = $carolWs;
    $respCarol = $carolWs->handshake('/@emby/embywebsocket?api_key=' . rawurlencode($tokens['carol']) . '&DeviceId=carol-tv');
    evCheck($respCarol !== null && $respCarol['status'] === 101, 'carol client upgrades with token', $respCarol);

    $anonWs = new EvWs($wsPort);
    $sockets[] = $anonWs;
    $respAnon = $anonWs->handshake('/@emby/embywebsocket');
    evCheck($respAnon !== null && $respAnon['status'] === 101, 'anonymous client still upgrades for backwards compatibility', $respAnon);

    $badWs = new EvWs($wsPort);
    $sockets[] = $badWs;
    $respBad = $badWs->handshake('/@emby/embywebsocket?api_key=definitely-not-a-token');
    evCheck($respBad !== null && $respBad['status'] === 401, 'supplied invalid token is rejected with HTTP 401', $respBad);

    // ------------------------------------------------------------------
    // 5. PlaybackStart event + Sessions snapshot, multi-client fan-out
    // ------------------------------------------------------------------
    echo "== Playback events ==\n";
    $start = evHttp($httpPort, 'POST', '/@emby/Sessions/Playing', [
        'ItemId' => (string) $itemId,
        'PositionTicks' => 1000,
        'PlayMethod' => 'DirectStream',
        'PlaySessionId' => 'ps-bob-1',
        'IsPaused' => false,
        'DeviceId' => 'bob-tv',
        'Client' => 'EmbyTest',
        'DeviceName' => 'LivingRoom',
    ], $bobHeader);
    evCheck($start['status'] === 204, 'POST /@emby/Sessions/Playing returns 204', $start);

    $b1Events = evReadEvents($bob1, 2);
    $b2Events = evReadEvents($bob2, 2);
    $adEvents = evReadEvents($adminWs, 2);
    $pb = evFind($b1Events, 'PlaybackStart');
    $ses = evFind($b1Events, 'Sessions');
    evCheck(
        evTypes($b1Events) === ['PlaybackStart', 'Sessions']
            && evTypes($b2Events) === ['PlaybackStart', 'Sessions']
            && evTypes($adEvents) === ['PlaybackStart', 'Sessions'],
        'PlaybackStart + Sessions broadcast to both bob clients and admin exactly once',
        ['bob1' => $b1Events, 'bob2' => $b2Events, 'admin' => $adEvents]
    );
    evCheck(
        $pb !== null && $ses !== null
            && ($pb['frame']['masked'] ?? true) === false
            && ($pb['data']['MessageType'] ?? '') === 'PlaybackStart'
            && ($pb['data']['SessionId'] ?? '') === $expectedBobTvSession
            && ($pb['data']['UserId'] ?? '') === (string) $bobId
            && ($pb['data']['ItemId'] ?? '') === (string) $itemId
            && ($pb['data']['PositionTicks'] ?? -1) === 1000
            && ($pb['data']['PlaySessionId'] ?? '') === 'ps-bob-1'
            && ($pb['data']['PlayMethod'] ?? '') === 'DirectStream'
            && ($pb['data']['PlayState']['PositionTicks'] ?? -1) === 1000
            && ($pb['data']['PlayState']['IsPaused'] ?? true) === false
            && ($pb['data']['PlayState']['PlaySessionId'] ?? '') === 'ps-bob-1',
        'PlaybackStart message carries SessionId/UserId/ItemId/PositionTicks/PlayState fields',
        $pb
    );
    evCheck(
        $ses !== null
            && ($ses['data']['UserId'] ?? '') === (string) $bobId
            && ($ses['data']['SessionId'] ?? '') === $expectedBobTvSession
            && ($ses['data']['Data'][0]['Id'] ?? '') === $expectedBobTvSession
            && ($ses['data']['Data'][0]['UserId'] ?? '') === (string) $bobId
            && ($ses['data']['Data'][0]['NowPlayingItem']['Id'] ?? '') === (string) $itemId
            && ($ses['data']['Data'][0]['PlayState']['PositionTicks'] ?? -1) === 1000,
        'Sessions message exposes Emby-shaped Data[] with session, item and PlayState',
        $ses
    );
    evCheck(
        evReadEvent($bob1, 0.45) === null,
        'already-consumed events are not re-broadcast on the next gateway poll'
    );
    $spool = new EmbyEventQueue($dataDir);
    evCheck($spool->consume() === [], 'spool file is left empty after gateway consumption');

    // ------------------------------------------------------------------
    // 6. PlaybackProgress
    // ------------------------------------------------------------------
    $progress = evHttp($httpPort, 'POST', '/@emby/Sessions/Playing/Progress', [
        'ItemId' => (string) $itemId,
        'PositionTicks' => 2500,
        'PlayMethod' => 'DirectStream',
        'PlaySessionId' => 'ps-bob-1',
        'IsPaused' => true,
        'DeviceId' => 'bob-tv',
    ], $bobHeader);
    evCheck($progress['status'] === 204, 'POST /@emby/Sessions/Playing/Progress returns 204', $progress);
    $b1p = evReadEvents($bob1, 1);
    $b2p = evReadEvents($bob2, 1);
    $adp = evReadEvents($adminWs, 1);
    evCheck(
        evTypes($b1p) === ['PlaybackProgress']
            && evTypes($b2p) === ['PlaybackProgress']
            && evTypes($adp) === ['PlaybackProgress']
            && ($b1p[0]['data']['PositionTicks'] ?? -1) === 2500
            && ($b1p[0]['data']['PlayState']['IsPaused'] ?? false) === true
            && ($b1p[0]['data']['ItemId'] ?? '') === (string) $itemId
            && ($b1p[0]['data']['UserId'] ?? '') === (string) $bobId,
        'PlaybackProgress broadcast with updated PositionTicks and paused PlayState',
        ['bob1' => $b1p, 'bob2' => $b2p, 'admin' => $adp]
    );

    // ------------------------------------------------------------------
    // 7. PlaybackStopped + progress persisted for HTTP API
    // ------------------------------------------------------------------
    $stopped = evHttp($httpPort, 'POST', '/@emby/Sessions/Playing/Stopped', [
        'ItemId' => (string) $itemId,
        'PositionTicks' => 3000,
        'PlaySessionId' => 'ps-bob-1',
        'DeviceId' => 'bob-tv',
    ], $bobHeader);
    evCheck($stopped['status'] === 204, 'POST /@emby/Sessions/Playing/Stopped returns 204', $stopped);
    $b1s = evReadEvents($bob1, 2);
    $b2s = evReadEvents($bob2, 2);
    $ads = evReadEvents($adminWs, 2);
    $stopEv = evFind($b1s, 'PlaybackStopped');
    $stopSes = evFind($b1s, 'Sessions');
    evCheck(
        evTypes($b1s) === ['PlaybackStopped', 'Sessions']
            && evTypes($b2s) === ['PlaybackStopped', 'Sessions']
            && evTypes($ads) === ['PlaybackStopped', 'Sessions'],
        'PlaybackStopped + Sessions broadcast to all recipients',
        ['bob1' => $b1s, 'bob2' => $b2s, 'admin' => $ads]
    );
    evCheck(
        $stopEv !== null
            && ($stopEv['data']['PositionTicks'] ?? -1) === 3000
            && ($stopEv['data']['PlayState']['PositionTicks'] ?? -1) === 3000
            && ($stopEv['data']['SessionId'] ?? '') === $expectedBobTvSession
            && ($stopEv['data']['UserId'] ?? '') === (string) $bobId
            && ($stopEv['data']['ItemId'] ?? '') === (string) $itemId,
        'PlaybackStopped message includes final position and session identifiers',
        $stopEv
    );
    evCheck(
        $stopSes !== null
            && array_key_exists('NowPlayingItem', $stopSes['data']['Data'][0] ?? [])
            && $stopSes['data']['Data'][0]['NowPlayingItem'] === null,
        'Sessions snapshot after stop clears NowPlayingItem',
        $stopSes
    );
    $userData = evHttp($httpPort, 'GET', '/@emby/Users/' . $bobId . '/Items/' . $itemId . '/UserData', null, $bobHeader);
    evCheck(
        $userData['status'] === 200 && ($userData['json']['PlaybackPositionTicks'] ?? -1) === 3000,
        'session playback events also persist progress for Emby Resume/UserData',
        $userData
    );

    // ------------------------------------------------------------------
    // 8. Favorite -> UserDataChanged, plus user isolation
    // ------------------------------------------------------------------
    echo "== Favorites / session changes ==\n";
    $fav = evHttp($httpPort, 'POST', '/@emby/Users/' . $bobId . '/FavoriteItems/' . $itemId, [], $bobHeader);
    evCheck($fav['status'] === 200 && ($fav['json']['IsFavorite'] ?? false) === true, 'Emby FavoriteItems still returns updated IsFavorite', $fav);
    $b1f = evReadEvents($bob1, 1);
    $b2f = evReadEvents($bob2, 1);
    $adf = evReadEvents($adminWs, 1);
    evCheck(
        evTypes($b1f) === ['UserDataChanged']
            && evTypes($b2f) === ['UserDataChanged']
            && evTypes($adf) === ['UserDataChanged']
            && ($b1f[0]['data']['UserId'] ?? '') === (string) $bobId
            && ($b1f[0]['data']['ItemId'] ?? '') === (string) $itemId
            && ($b1f[0]['data']['UserDataList'][0]['IsFavorite'] ?? false) === true
            && ($b1f[0]['data']['UserDataList'][0]['ItemId'] ?? '') === (string) $itemId
            && ($b1f[0]['data']['UserDataList'][0]['UserId'] ?? '') === (string) $bobId,
        'favorite change emits UserDataChanged with Emby UserDataList fields',
        ['bob1' => $b1f, 'bob2' => $b2f, 'admin' => $adf]
    );
    evCheck(
        evReadEvent($carolWs, 0.45) === null && evReadEvent($anonWs, 0.25) === null,
        'carol (other user) and anonymous client do not receive bob events'
    );

    // Session capabilities update -> Sessions message with no NowPlayingItem.
    $capResp = evHttp($httpPort, 'POST', '/@emby/Sessions/Capabilities/Full', ['PlayableMediaTypes' => ['Video']], $bobHeader);
    $b1c = evReadEvents($bob1, 1);
    $b2c = evReadEvents($bob2, 1);
    $adc = evReadEvents($adminWs, 1);
    $capSes = $b1c[0] ?? null;
    evCheck(
        $capResp['status'] === 204
            && evTypes($b1c) === ['Sessions']
            && evTypes($b2c) === ['Sessions']
            && evTypes($adc) === ['Sessions']
            && ($capSes['data']['UserId'] ?? '') === (string) $bobId
            && ($capSes['data']['Data'][0]['UserId'] ?? '') === (string) $bobId
            && array_key_exists('NowPlayingItem', $capSes['data']['Data'][0] ?? [])
            && $capSes['data']['Data'][0]['NowPlayingItem'] === null,
        'session capabilities change emits Sessions snapshot without playing item',
        ['http' => $capResp, 'event' => $b1c]
    );

    // Ping and missing/unknown item do not emit events.
    $pingResp = evHttp($httpPort, 'POST', '/@emby/Sessions/Playing/Ping', [], $bobHeader);
    $missing = evHttp($httpPort, 'POST', '/@emby/Sessions/Playing', ['ItemId' => '999999', 'PositionTicks' => 5], $bobHeader);
    evCheck(
        $pingResp['status'] === 204 && $missing['status'] === 204 && evReadEvent($bob1, 0.45) === null,
        'Playback Ping and unknown/missing ItemId return 204 without emitting events',
        ['ping' => $pingResp, 'missing' => $missing]
    );

    // ------------------------------------------------------------------
    // 9. Legacy /Users/{id}/PlayingItems route enqueues too
    // ------------------------------------------------------------------
    $legacy = evHttp($httpPort, 'POST', '/@emby/Users/' . $bobId . '/PlayingItems/' . $itemId, ['PositionTicks' => 1234], $bobHeader);
    $b1l = evReadEvents($bob1, 1);
    $b2l = evReadEvents($bob2, 1);
    $adl = evReadEvents($adminWs, 1);
    evCheck(
        $legacy['status'] === 200
            && evTypes($b1l) === ['PlaybackProgress']
            && evTypes($b2l) === ['PlaybackProgress']
            && evTypes($adl) === ['PlaybackProgress']
            && ($b1l[0]['data']['PositionTicks'] ?? -1) === 1234
            && ($b1l[0]['data']['UserId'] ?? '') === (string) $bobId,
        'legacy PlayingItems POST still returns 200 and emits PlaybackProgress for saved position',
        ['http' => $legacy, 'events' => $b1l]
    );
    $resume = evHttp($httpPort, 'GET', '/@emby/Users/' . $bobId . '/Items/' . $itemId . '/UserData', null, $bobHeader);
    evCheck(
        $resume['status'] === 200 && ($resume['json']['PlaybackPositionTicks'] ?? -1) === 1234,
        'legacy PlayingItems still persists playback position',
        $resume
    );

    // ------------------------------------------------------------------
    // 10. Malformed/expired/unknown spool entries are dropped safely
    // ------------------------------------------------------------------
    echo "== Fault tolerance ==\n";
    $rawBatch = [
        'next_id' => 200,
        'events' => [
            ['id' => 1, 'type' => 'PlaybackStart', 'created_at' => time() - 3600, 'user_id' => $bobId, 'message' => ['MessageType' => 'PlaybackStart', 'UserId' => (string) $bobId, 'ItemId' => (string) $itemId]],
            ['id' => 2, 'type' => 'TotallyUnknown', 'created_at' => time(), 'user_id' => $bobId, 'message' => ['MessageType' => 'TotallyUnknown']],
            'not-an-event',
            ['id' => 3, 'type' => 'PlaybackProgress', 'created_at' => time(), 'user_id' => $bobId, 'message' => [
                'MessageType' => 'PlaybackProgress',
                'SessionId' => $expectedBobTvSession,
                'UserId' => (string) $bobId,
                'ItemId' => (string) $itemId,
                'PositionTicks' => 4321,
                'PlayState' => ['PositionTicks' => 4321],
            ]],
        ],
    ];
    $spoolFile = $dataDir . DIRECTORY_SEPARATOR . EmbyEventQueue::FILE_NAME;
    $tmpWrite = $spoolFile . '.test.tmp';
    file_put_contents($tmpWrite, json_encode($rawBatch));
    @rename($tmpWrite, $spoolFile);
    $b1m = evReadEvents($bob1, 1);
    $b2m = evReadEvents($bob2, 1);
    $adm = evReadEvents($adminWs, 1);
    evCheck(
        evTypes($b1m) === ['PlaybackProgress']
            && evTypes($b2m) === ['PlaybackProgress']
            && evTypes($adm) === ['PlaybackProgress']
            && ($b1m[0]['data']['PositionTicks'] ?? -1) === 4321
            && evReadEvent($bob1, 0.4) === null,
        'expired/unknown/malformed spool entries are dropped while the valid event is delivered once',
        ['bob1' => $b1m, 'bob2' => $b2m, 'admin' => $adm]
    );
    evCheck($spool->consume() === [], 'spool contains no stale entries after mixed batch');

    file_put_contents($tmpWrite, '{{{corrupt spool json');
    @rename($tmpWrite, $spoolFile);
    usleep(450000);
    $stillRunning = is_resource($gwProc) && (proc_get_status($gwProc)['running'] ?? false);
    $delFav = evHttp($httpPort, 'DELETE', '/@emby/Users/' . $bobId . '/FavoriteItems/' . $itemId, null, $bobHeader);
    $b1d = evReadEvents($bob1, 1);
    $b2d = evReadEvents($bob2, 1);
    $add = evReadEvents($adminWs, 1);
    evCheck(
        $stillRunning
            && $delFav['status'] === 200
            && ($delFav['json']['IsFavorite'] ?? true) === false
            && evTypes($b1d) === ['UserDataChanged']
            && evTypes($b2d) === ['UserDataChanged']
            && evTypes($add) === ['UserDataChanged']
            && ($b1d[0]['data']['UserDataList'][0]['IsFavorite'] ?? true) === false,
        'corrupted spool does not crash gateway and later favorite events still broadcast',
        ['running' => $stillRunning, 'http' => $delFav, 'events' => $b1d]
    );

    // ------------------------------------------------------------------
    // 11. Client close cleanup + other clients keep receiving
    // ------------------------------------------------------------------
    echo "== Client cleanup ==\n";
    $closePayload = pack('n', 1000) . 'bye';
    $bob2->send(evFrame(0x8, $closePayload));
    $bob2Close = $bob2->readFrameMatching(static fn (array $f): bool => $f['opcode'] === 0x8, 2.5);
    $bob2Eof = $bob2->isEof(1.5);
    evCheck(
        $bob2Close !== null && $bob2Close['payload'] === $closePayload && $bob2Eof,
        'bob client 2 Close handshake is still echoed and its socket is cleaned up',
        ['close' => $bob2Close, 'eof' => $bob2Eof]
    );

    $legacyStop = evHttp($httpPort, 'DELETE', '/@emby/Users/' . $bobId . '/PlayingItems/' . $itemId, null, $bobHeader);
    $b1e = evReadEvents($bob1, 2);
    $ade = evReadEvents($adminWs, 2);
    evCheck(
        $legacyStop['status'] === 200
            && evTypes($b1e) === ['PlaybackStopped', 'Sessions']
            && evTypes($ade) === ['PlaybackStopped', 'Sessions']
            && ($b1e[0]['data']['MessageType'] ?? '') === 'PlaybackStopped',
        'legacy PlayingItems DELETE emits PlaybackStopped + Sessions to remaining clients only',
        ['http' => $legacyStop, 'bob1' => $b1e, 'admin' => $ade]
    );
    evCheck(evReadEvent($carolWs, 0.4) === null && evReadEvent($anonWs, 0.2) === null, 'isolated clients still saw no bob events after close cleanup');
    $gwAlive = is_resource($gwProc) && (proc_get_status($gwProc)['running'] ?? false);
    $pingGateway = @fsockopen('127.0.0.1', $wsPort, $errno, $errstr, 1.0);
    if (is_resource($pingGateway)) {
        fclose($pingGateway);
    }
    evCheck($gwAlive && is_resource($gwProc), 'gateway process remains alive after all event scenarios');
} catch (\Throwable $e) {
    evCheck(false, 'unexpected exception during Emby events test', $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

evCleanup();
evCheck(!is_dir($tmpRoot), 'servers stopped and temporary data directory cleaned up', [
    'tmpRootExists' => is_dir($tmpRoot),
    'httpLog' => is_file($httpLog) ? (string) @file_get_contents($httpLog) : '',
    'gwLog' => is_file($gwLog) ? (string) @file_get_contents($gwLog) : '',
]);

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
