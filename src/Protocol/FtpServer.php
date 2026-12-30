<?php

declare(strict_types=1);

namespace OpenList\Protocol;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Fs\Obj;
use OpenList\Fs\Policy;
use OpenList\Support\Path;

/**
 * Raised when the FTP user is not allowed to perform an operation.
 * Mapped to a 550 reply by the command dispatcher.
 */
final class FtpPermissionDenied extends \RuntimeException
{
}

/**
 * Standalone pure-PHP FTP server exposing the OpenList virtual filesystem.
 *
 * Port of server/ftp.go + server/ftp/{afero,fsread,fsmanage,fsup}.go on top of
 * the PHP port's App/Fs/Policy layer. It only uses PHP streams/sockets (no
 * ext-ftp) and serves clients sequentially (one control connection at a time;
 * new connections are accepted after the previous one closes).
 */
final class FtpServer
{
    private App $app;
    private string $listen;
    private string $publicHost;

    /** @var resource|null */
    private $server = null;

    // ---- per-connection / per-session state ----
    /** @var resource|null */
    private $control = null;
    private string $peerIp = '';
    private string $localIp = '';
    /** @var array<string,mixed>|null */
    private ?array $user = null;
    private bool $isGuest = false;
    private string $metaPass = '';
    private ?string $pendingUser = null;
    private string $cwd = '/';
    /** @var resource|null */
    private $pasvServer = null;
    private ?string $activeHost = null;
    private ?int $activePort = null;
    private int $restOffset = 0;
    private ?string $rnfrFtp = null;
    private string $type = 'I';
    private bool $quit = false;

    public function __construct(App $app, string $listen = '127.0.0.1:2121', string $publicHost = '')
    {
        $this->app = $app;
        $this->listen = $listen !== '' ? $listen : '127.0.0.1:2121';
        $this->publicHost = trim($publicHost);
    }

    /** Parse HOST:PORT into [host, port]. */
    public static function parseListen(string $listen): array
    {
        $listen = trim($listen);
        if ($listen === '') {
            return ['127.0.0.1', 2121];
        }
        if (str_starts_with($listen, '[')) {
            $end = strpos($listen, ']');
            if ($end !== false) {
                $host = substr($listen, 1, $end - 1);
                $rest = substr($listen, $end + 1);
                $port = str_starts_with($rest, ':') ? (int) substr($rest, 1) : 2121;
                return [$host, $port > 0 ? $port : 2121];
            }
        }
        $pos = strrpos($listen, ':');
        if ($pos === false) {
            return [$listen, 2121];
        }
        $host = substr($listen, 0, $pos);
        $port = (int) substr($listen, $pos + 1);
        if ($host === '') {
            $host = '127.0.0.1';
        }
        return [$host, $port > 0 ? $port : 2121];
    }

    /** Blocking accept loop. Never returns unless the listening socket dies. */
    public function run(): void
    {
        $addr = $this->listen;
        if (!str_contains($addr, '://')) {
            [$host, $port] = self::parseListen($addr);
            $hostPart = str_contains($host, ':') && !str_starts_with($host, '[') ? '[' . $host . ']' : $host;
            $addr = 'tcp://' . $hostPart . ':' . $port;
        }
        $server = @stream_socket_server($addr, $errno, $errstr);
        if ($server === false) {
            throw new \RuntimeException('failed to listen on ' . $this->listen . ': ' . ($errstr !== '' ? $errstr : ('errno ' . $errno)));
        }
        $this->server = $server;
        while (true) {
            $conn = @stream_socket_accept($server, -1);
            if ($conn === false) {
                if (!is_resource($server)) {
                    break;
                }
                usleep(10000);
                continue;
            }
            // Concurrency: when pcntl is available (Linux/Unix), fork one child
            // per control connection. Windows has no pcntl and stays sequential.
            if (function_exists('pcntl_fork')) {
                $pid = @pcntl_fork();
                if ($pid === 0) {
                    @fclose($server);
                    $this->server = null;
                    if (getenv('OPENLIST_DATA')) {
                        try {
                            $this->app = App::boot(dirname(__DIR__, 2));
                        } catch (\Throwable) {
                        }
                    }
                    try {
                        $this->handleClient($conn);
                    } catch (\Throwable $e) {
                        error_log('[openlist-ftp] client error: ' . $e->getMessage());
                    } finally {
                        @fclose($conn);
                    }
                    exit(0);
                }
                if ($pid > 0) {
                    @fclose($conn);
                    while (function_exists('pcntl_waitpid') && @pcntl_waitpid(-1, $status, WNOHANG) > 0) {
                        // reap finished children non-blockingly
                    }
                    continue;
                }
                // fork failed: fall through to sequential handling
            }
            try {
                $this->handleClient($conn);
            } catch (\Throwable $e) {
                error_log('[openlist-ftp] client error: ' . $e->getMessage());
                @fclose($conn);
            }
        }
    }

    /** @param resource $conn */
    private function handleClient($conn): void
    {
        $this->resetSession();
        $this->control = $conn;
        @stream_set_timeout($conn, 300);
        $this->localIp = self::extractHost((string) @stream_socket_get_name($conn, false));
        $this->peerIp = self::extractHost((string) @stream_socket_get_name($conn, true));
        try {
            if (!$this->send('220 OpenList FTP Endpoint ready.')) {
                return;
            }
            while (!$this->quit && is_resource($this->control)) {
                $line = @fgets($this->control, 8192);
                if ($line === false) {
                    $meta = @stream_get_meta_data($this->control);
                    if (!empty($meta['timed_out'])) {
                        $this->send('421 Timeout, closing control connection.');
                    }
                    break;
                }
                $line = rtrim($line, "\r\n");
                if ($line === '') {
                    continue;
                }
                try {
                    $this->handleLine($line);
                } catch (FtpPermissionDenied) {
                    $this->reply(550, 'Permission denied.');
                } catch (\InvalidArgumentException $e) {
                    $this->reply(550, $e->getMessage() !== '' ? $e->getMessage() : 'Invalid path.');
                } catch (\Throwable $e) {
                    $this->reply(550, $e->getMessage() !== '' ? $e->getMessage() : 'Requested action not taken.');
                }
            }
        } finally {
            $this->closePasv();
            $this->activeHost = null;
            $this->activePort = null;
            if (is_resource($this->control)) {
                @fclose($this->control);
            }
            $this->control = null;
            $this->user = null;
        }
    }

    private function resetSession(): void
    {
        $this->closePasv();
        $this->control = null;
        $this->peerIp = '';
        $this->localIp = '';
        $this->user = null;
        $this->isGuest = false;
        $this->metaPass = '';
        $this->pendingUser = null;
        $this->cwd = '/';
        $this->activeHost = null;
        $this->activePort = null;
        $this->restOffset = 0;
        $this->rnfrFtp = null;
        $this->type = 'I';
        $this->quit = false;
    }

    private static function extractHost(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '';
        }
        if (str_starts_with($name, '[')) {
            $end = strpos($name, ']');
            if ($end !== false) {
                return substr($name, 1, $end - 1);
            }
        }
        $pos = strrpos($name, ':');
        if ($pos === false) {
            return $name;
        }
        return substr($name, 0, $pos);
    }

    // ------------------------------------------------------------------
    // Control channel I/O
    // ------------------------------------------------------------------

    private function send(string $line): bool
    {
        if (!is_resource($this->control)) {
            return false;
        }
        $data = rtrim($line, "\r\n") . "\r\n";
        $len = strlen($data);
        $off = 0;
        while ($off < $len) {
            $w = @fwrite($this->control, substr($data, $off));
            if ($w === false || $w === 0) {
                return false;
            }
            $off += $w;
        }
        return true;
    }

    private function reply(int $code, string $message): bool
    {
        return $this->send($code . ' ' . $message);
    }

    /** @param array<int,string> $lines */
    private function sendMultiline(int $code, string $first, array $lines, string $last): bool
    {
        if (!$this->send($code . '-' . $first)) {
            return false;
        }
        foreach ($lines as $line) {
            if (!$this->send($line)) {
                return false;
            }
        }
        return $this->send($code . ' ' . $last);
    }

    /** @param resource $stream */
    private function writeAll($stream, string $data): bool
    {
        $len = strlen($data);
        $off = 0;
        while ($off < $len) {
            $w = @fwrite($stream, substr($data, $off));
            if ($w === false || $w === 0) {
                return false;
            }
            $off += $w;
        }
        return true;
    }

    private function requireLogin(): bool
    {
        if ($this->user === null) {
            $this->reply(530, 'Please login with USER and PASS.');
            return false;
        }
        return true;
    }

    // ------------------------------------------------------------------
    // Path helpers
    // ------------------------------------------------------------------

    /** Normalize a client supplied path against the current FTP working directory. Rejects "..". */
    private function resolveFtpPath(string $arg): string
    {
        $arg = trim($arg, "\r\n");
        if ($arg === '') {
            return $this->cwd;
        }
        if (str_contains($arg, '..') || str_contains($arg, "\0")) {
            throw new \InvalidArgumentException('using relative path is not allowed');
        }
        $arg = str_replace('\\', '/', $arg);
        if (!str_starts_with($arg, '/')) {
            $arg = ($this->cwd === '/' ? '/' : $this->cwd . '/') . $arg;
        }
        return Path::fixAndClean($arg);
    }

    /** Map an FTP path (relative to the per-user FTP root) to the virtual FS path. */
    private function resolveVirtual(string $arg): string
    {
        $ftp = $this->resolveFtpPath($arg);
        $base = (string) ($this->user['base_path'] ?? '/');
        return Path::joinBasePath($base, $ftp);
    }

    /** @return array<string,mixed>|null */
    private function checkAccess(string $reqPath): ?array
    {
        $user = $this->user;
        if ($user === null) {
            throw new FtpPermissionDenied('Permission denied');
        }
        $meta = $this->app->fs->nearestMeta($reqPath);
        if (!Policy::canAccess($user, $meta, $reqPath, $this->metaPass)) {
            throw new FtpPermissionDenied('Permission denied');
        }
        return $meta;
    }

    // ------------------------------------------------------------------
    // Command dispatcher
    // ------------------------------------------------------------------

    private function handleLine(string $line): void
    {
        $pos = strpos($line, ' ');
        if ($pos === false) {
            $cmd = strtoupper(trim($line));
            $arg = '';
        } else {
            $cmd = strtoupper(trim(substr($line, 0, $pos)));
            $arg = substr($line, $pos + 1);
        }
        switch ($cmd) {
            case 'USER':
                $this->cmdUser(trim($arg));
                break;
            case 'PASS':
                $this->cmdPass($arg);
                break;
            case 'QUIT':
                $this->reply(221, 'Goodbye.');
                $this->quit = true;
                break;
            case 'NOOP':
                $this->reply(200, 'NOOP ok.');
                break;
            case 'SYST':
                $this->reply(215, 'UNIX Type: L8');
                break;
            case 'FEAT':
                $this->sendMultiline(211, 'Features:', [
                    ' UTF8',
                    ' EPSV',
                    ' PASV',
                    ' SIZE',
                    ' MDTM',
                    ' REST STREAM',
                    ' MLSD',
                    ' TVFS',
                ], 'End');
                break;
            case 'OPTS':
                $this->cmdOpts(trim($arg));
                break;
            case 'TYPE':
                $this->cmdType(trim($arg));
                break;
            case 'MODE':
                if (strtoupper(trim($arg)) === 'S') {
                    $this->reply(200, 'Mode set to S.');
                } else {
                    $this->reply(504, 'Command not implemented for that parameter.');
                }
                break;
            case 'STRU':
                if (strtoupper(trim($arg)) === 'F') {
                    $this->reply(200, 'Structure set to F.');
                } else {
                    $this->reply(504, 'Command not implemented for that parameter.');
                }
                break;
            case 'PWD':
            case 'XPWD':
                $this->cmdPwd();
                break;
            case 'CWD':
            case 'XCWD':
                $this->cmdCwd(trim($arg));
                break;
            case 'CDUP':
            case 'XCUP':
                $this->cmdCdup();
                break;
            case 'PASV':
                $this->cmdPasv();
                break;
            case 'EPSV':
                $this->cmdEpsv(trim($arg));
                break;
            case 'PORT':
                $this->cmdPort(trim($arg));
                break;
            case 'LIST':
                $this->cmdList($arg, 'list');
                break;
            case 'NLST':
                $this->cmdList($arg, 'nlst');
                break;
            case 'MLSD':
                $this->cmdList($arg, 'mlsd');
                break;
            case 'SIZE':
                $this->cmdSize(trim($arg));
                break;
            case 'MDTM':
                $this->cmdMdtm(trim($arg));
                break;
            case 'RETR':
                $this->cmdRetr(trim($arg));
                break;
            case 'STOR':
                $this->cmdStore(trim($arg), false);
                break;
            case 'APPE':
                $this->cmdStore(trim($arg), true);
                break;
            case 'REST':
                $this->cmdRest(trim($arg));
                break;
            case 'DELE':
                $this->cmdRemove(trim($arg), 'file');
                break;
            case 'RMD':
            case 'XRMD':
                $this->cmdRemove(trim($arg), 'dir');
                break;
            case 'MKD':
            case 'XMKD':
                $this->cmdMkdir(trim($arg));
                break;
            case 'RNFR':
                $this->cmdRnfr(trim($arg));
                break;
            case 'RNTO':
                $this->cmdRnto(trim($arg));
                break;
            case 'ABOR':
                $this->reply(226, 'ABOR command successful.');
                break;
            case 'STAT':
                $this->cmdStat(trim($arg));
                break;
            case 'HELP':
                $this->sendMultiline(214, 'The following commands are recognized:', [
                    ' USER PASS QUIT NOOP SYST FEAT OPTS TYPE MODE STRU',
                    ' PWD CWD CDUP PASV EPSV PORT LIST NLST MLSD SIZE MDTM',
                    ' RETR STOR APPE REST DELE RMD MKD RNFR RNTO ABOR STAT',
                    ' HELP SITE',
                ], 'Help OK.');
                break;
            case 'SITE':
                $this->cmdSite(trim($arg));
                break;
            case 'ALLO':
                $this->reply(202, 'No storage allocation necessary.');
                break;
            case 'ACCT':
                $this->reply(202, 'Account not needed.');
                break;
            case 'REIN':
                $this->user = null;
                $this->pendingUser = null;
                $this->cwd = '/';
                $this->restOffset = 0;
                $this->rnfrFtp = null;
                $this->isGuest = false;
                $this->metaPass = '';
                $this->reply(220, 'Service ready for new user.');
                break;
            case 'AUTH':
            case 'PBSZ':
            case 'PROT':
                $this->reply(502, 'TLS is not supported.');
                break;
            case 'MLST':
            case 'MFMT':
            case 'EPRT':
                $this->reply(502, 'Command not implemented.');
                break;
            default:
                $this->reply(502, 'Command not implemented.');
                break;
        }
    }

    // ------------------------------------------------------------------
    // Authentication
    // ------------------------------------------------------------------

    private function cmdUser(string $name): void
    {
        if ($name === '') {
            $this->reply(501, 'Syntax error in parameters or arguments.');
            return;
        }
        // Re-issuing USER starts a new login sequence.
        $this->user = null;
        $this->isGuest = false;
        $this->metaPass = '';
        $this->rnfrFtp = null;
        $this->pendingUser = $name;
        $lower = strtolower($name);
        if ($lower === 'anonymous' || $lower === 'guest') {
            $this->reply(331, 'Guest login ok, send your email address as password.');
        } else {
            $this->reply(331, 'Password required for ' . $name . '.');
        }
    }

    private function cmdPass(string $pass): void
    {
        if ($this->pendingUser === null) {
            $this->reply(503, 'Login with USER first.');
            return;
        }
        $name = $this->pendingUser;
        $this->pendingUser = null;
        $lower = strtolower($name);
        if ($lower === 'anonymous' || $lower === 'guest') {
            $guest = $this->app->store->userByRole(Users::ROLE_GUEST);
            if ($guest === null) {
                $this->reply(530, 'user is not allowed to access via FTP.');
                return;
            }
            if (!empty($guest['disabled']) || !Users::can($guest, 10)) {
                $this->reply(530, 'user is not allowed to access via FTP.');
                return;
            }
            $user = $guest;
            $this->isGuest = true;
            $this->metaPass = $pass;
        } else {
            $found = $this->app->store->userByName($name);
            if ($found === null || !Users::validateRawPassword($found, $pass)) {
                $this->reply(530, 'Login incorrect.');
                return;
            }
            if (!empty($found['disabled']) || !Users::can($found, 10)) {
                $this->reply(530, 'user is not allowed to access via FTP.');
                return;
            }
            $user = $found;
            $this->isGuest = Users::isGuest($user);
            $this->metaPass = '';
        }
        $this->user = $user;
        $this->cwd = '/';
        $this->restOffset = 0;
        $this->rnfrFtp = null;
        $this->reply(230, 'User logged in, proceed.');
    }

    private function cmdOpts(string $arg): void
    {
        $upper = strtoupper($arg);
        if (str_starts_with($upper, 'UTF8')) {
            $this->reply(200, 'Always in UTF8 mode.');
            return;
        }
        $this->reply(501, 'Option not understood.');
    }

    private function cmdType(string $arg): void
    {
        $upper = strtoupper($arg);
        if ($upper === 'I' || $upper === 'L 8' || $upper === 'L8') {
            $this->type = 'I';
            $this->reply(200, 'Switching to Binary mode.');
            return;
        }
        if ($upper === 'A' || $upper === 'A N') {
            $this->type = 'A';
            $this->reply(200, 'Switching to ASCII mode.');
            return;
        }
        $this->reply(504, 'Command not implemented for that parameter.');
    }

    // ------------------------------------------------------------------
    // Navigation
    // ------------------------------------------------------------------

    private function cmdPwd(): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        $quoted = '"' . str_replace('"', '""', $this->cwd) . '"';
        $this->reply(257, $quoted . ' is the current directory.');
    }

    private function changeDirectory(string $ftpPath): bool
    {
        $reqPath = $this->resolveVirtual($ftpPath);
        $this->checkAccess($reqPath);
        $obj = $this->app->fs->rawGet($reqPath);
        if (!$obj->isDir) {
            return false;
        }
        $this->cwd = Path::fixAndClean($ftpPath);
        return true;
    }

    private function cmdCwd(string $arg): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        if ($arg === '') {
            $this->reply(550, 'Failed to change directory.');
            return;
        }
        try {
            $ftp = $this->resolveFtpPath($arg);
            if (!$this->changeDirectory($ftp)) {
                $this->reply(550, 'Failed to change directory.');
                return;
            }
            $this->reply(250, 'Directory successfully changed.');
        } catch (FtpPermissionDenied) {
            $this->reply(550, 'Failed to change directory.');
        } catch (\Throwable) {
            $this->reply(550, 'Failed to change directory.');
        }
    }

    private function cmdCdup(): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        $parent = $this->cwd === '/' ? '/' : Path::dir($this->cwd);
        try {
            if (!$this->changeDirectory($parent)) {
                $this->reply(550, 'Failed to change directory.');
                return;
            }
            $this->reply(250, 'Directory successfully changed.');
        } catch (\Throwable) {
            $this->reply(550, 'Failed to change directory.');
        }
    }

    // ------------------------------------------------------------------
    // Data connection setup (PASV / EPSV / PORT)
    // ------------------------------------------------------------------

    private function closePasv(): void
    {
        if (is_resource($this->pasvServer)) {
            @fclose($this->pasvServer);
        }
        $this->pasvServer = null;
    }

    private function reportHost(): string
    {
        if ($this->publicHost !== '') {
            if (filter_var($this->publicHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return $this->publicHost;
            }
            $ip = gethostbyname($this->publicHost);
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return $ip;
            }
            return '127.0.0.1';
        }
        if (filter_var($this->localIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $this->localIp;
        }
        return '127.0.0.1';
    }

    /**
     * Create an ephemeral passive listener. Returns [stream, port] or null.
     *
     * @return array{0:resource,1:int}|null
     */
    private function createPassiveListener(): ?array
    {
        $srv = @stream_socket_server('tcp://0.0.0.0:0', $errno, $errstr);
        if ($srv === false) {
            return null;
        }
        $name = (string) @stream_socket_get_name($srv, false);
        $pos = strrpos($name, ':');
        $port = $pos === false ? 0 : (int) substr($name, $pos + 1);
        if ($port <= 0 || $port > 65535) {
            @fclose($srv);
            return null;
        }
        return [$srv, $port];
    }

    private function cmdPasv(): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        $this->closePasv();
        $this->activeHost = null;
        $this->activePort = null;
        $listener = $this->createPassiveListener();
        if ($listener === null) {
            $this->reply(425, 'Failed to open passive port.');
            return;
        }
        [$srv, $port] = $listener;
        $this->pasvServer = $srv;
        $host = $this->reportHost();
        $octets = explode('.', $host);
        if (count($octets) !== 4) {
            $octets = ['127', '0', '0', '1'];
        }
        $p1 = intdiv($port, 256);
        $p2 = $port % 256;
        $this->reply(227, sprintf(
            'Entering Passive Mode (%s,%s,%s,%s,%d,%d).',
            $octets[0],
            $octets[1],
            $octets[2],
            $octets[3],
            $p1,
            $p2
        ));
    }

    private function cmdEpsv(string $arg): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        $this->closePasv();
        $this->activeHost = null;
        $this->activePort = null;
        $listener = $this->createPassiveListener();
        if ($listener === null) {
            $this->reply(425, 'Failed to open passive port.');
            return;
        }
        [$srv, $port] = $listener;
        $this->pasvServer = $srv;
        $this->reply(229, 'Entering Extended Passive Mode (|||' . $port . '|)');
    }

    private function cmdPort(string $arg): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        if (!preg_match('/^(\d{1,3}),(\d{1,3}),(\d{1,3}),(\d{1,3}),(\d{1,3}),(\d{1,3})$/', $arg, $m)) {
            $this->reply(501, 'Syntax error in PORT parameters.');
            return;
        }
        $nums = [];
        for ($i = 1; $i <= 6; $i++) {
            $n = (int) $m[$i];
            if ($n < 0 || $n > 255) {
                $this->reply(501, 'Syntax error in PORT parameters.');
                return;
            }
            $nums[] = $n;
        }
        $host = $nums[0] . '.' . $nums[1] . '.' . $nums[2] . '.' . $nums[3];
        $port = $nums[4] * 256 + $nums[5];
        if ($port <= 0 || $port > 65535) {
            $this->reply(501, 'Syntax error in PORT parameters.');
            return;
        }
        // Refuse active connections to a third-party host (FTP bounce).
        if ($this->peerIp !== '' && $host !== $this->peerIp) {
            $this->reply(500, 'Illegal PORT command (address mismatch).');
            return;
        }
        $this->closePasv();
        $this->activeHost = $host;
        $this->activePort = $port;
        $this->reply(200, 'PORT command successful. Consider using PASV.');
    }

    private function hasDataEndpoint(): bool
    {
        return is_resource($this->pasvServer) || ($this->activeHost !== null && $this->activePort !== null);
    }

    /** @return resource */
    private function openDataConnection()
    {
        if (is_resource($this->pasvServer)) {
            $srv = $this->pasvServer;
            $this->pasvServer = null;
            $conn = @stream_socket_accept($srv, 20);
            @fclose($srv);
            if ($conn === false) {
                throw new \RuntimeException('Failed to establish data connection.');
            }
            @stream_set_timeout($conn, 60);
            return $conn;
        }
        if ($this->activeHost !== null && $this->activePort !== null) {
            $host = $this->activeHost;
            $port = $this->activePort;
            $this->activeHost = null;
            $this->activePort = null;
            $addr = 'tcp://' . (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $port;
            $conn = @stream_socket_client($addr, $errno, $errstr, 10);
            if ($conn === false) {
                throw new \RuntimeException('Failed to establish data connection.');
            }
            @stream_set_timeout($conn, 60);
            return $conn;
        }
        throw new \RuntimeException('Use PASV or PORT first.');
    }

    // ------------------------------------------------------------------
    // Read side: list / stat / download
    // ------------------------------------------------------------------

    /** @param array<int,Obj> $objs @return array<int,Obj> */
    private function filterObjs(array $objs, string $reqPath, ?array $meta): array
    {
        $user = $this->user;
        if ($user === null) {
            return [];
        }
        $hideByMeta = Policy::shouldHideByMeta($user, $meta, $reqPath);
        $hideRegex = $hideByMeta && $meta !== null ? (string) ($meta['hide'] ?? '') : '';
        $out = [];
        foreach ($objs as $obj) {
            $objPath = Path::join($reqPath, $obj->name);
            $objMeta = $obj->isDir ? $this->app->fs->nearestMeta($objPath) : $meta;
            if (!Policy::canRead($user, $objMeta, $objPath)) {
                continue;
            }
            if ($hideByMeta && $hideRegex !== '' && Policy::matchesHide($obj->name, $hideRegex)) {
                continue;
            }
            $out[] = $obj;
        }
        return $out;
    }

    /** @return array<int,Obj> */
    private function listObjects(string $dirArg): array
    {
        $ftp = $this->resolveFtpPath($dirArg);
        $reqPath = $this->resolveVirtual($ftp);
        $meta = $this->checkAccess($reqPath);
        try {
            $objs = $this->app->fs->rawList($reqPath);
        } catch (\Throwable $listError) {
            // Allow LIST/NLST/MLSD on a single file path as well.
            try {
                $obj = $this->app->fs->rawGet($reqPath);
            } catch (\Throwable) {
                throw $listError;
            }
            if (!$obj->isDir) {
                return [$obj];
            }
            throw $listError;
        }
        return $this->filterObjs($objs, $reqPath, $meta);
    }

    private static function stripListOptions(string $arg): string
    {
        $arg = trim($arg);
        if ($arg === '') {
            return '';
        }
        $parts = preg_split('/\s+/', $arg) ?: [];
        while ($parts !== [] && str_starts_with((string) $parts[0], '-')) {
            array_shift($parts);
        }
        return implode(' ', $parts);
    }

    private static function formatListLine(Obj $obj, string $name): string
    {
        $perm = $obj->isDir ? 'drwxr-xr-x' : '-rw-r--r--';
        $size = $obj->isDir ? 4096 : $obj->size;
        $mtime = $obj->modified > 0 ? $obj->modified : time();
        $now = time();
        if (abs($now - $mtime) > 180 * 86400) {
            $date = gmdate('M d  Y', $mtime);
        } else {
            $date = gmdate('M d H:i', $mtime);
        }
        return sprintf("%s %3d %-8s %-8s %8d %s %s\r\n", $perm, 1, 'ftp', 'ftp', $size, $date, $name);
    }

    private static function formatMlsdLine(Obj $obj, string $name): string
    {
        $mtime = $obj->modified > 0 ? $obj->modified : time();
        $modify = gmdate('YmdHis', $mtime);
        if ($obj->isDir) {
            $facts = 'type=dir;modify=' . $modify . ';perm=elcmp;';
        } else {
            $facts = 'type=file;size=' . $obj->size . ';modify=' . $modify . ';perm=adfrw;';
        }
        return $facts . ' ' . $name . "\r\n";
    }

    private function cmdList(string $rawArg, string $mode): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        $arg = self::stripListOptions($rawArg);
        try {
            $objs = $this->listObjects($arg);
        } catch (FtpPermissionDenied) {
            $this->reply(550, 'Permission denied.');
            return;
        } catch (\InvalidArgumentException $e) {
            $this->reply(550, $e->getMessage());
            return;
        } catch (\Throwable $e) {
            $this->reply(550, 'Failed to list directory: ' . $e->getMessage());
            return;
        }
        $payload = '';
        foreach ($objs as $obj) {
            $name = $obj->name;
            if ($mode === 'list') {
                $payload .= self::formatListLine($obj, $name);
            } elseif ($mode === 'nlst') {
                $payload .= $name . "\r\n";
            } else {
                $payload .= self::formatMlsdLine($obj, $name);
            }
        }
        if (!$this->hasDataEndpoint()) {
            $this->reply(425, 'Use PASV or PORT first.');
            return;
        }
        if (!$this->reply(150, 'Here comes the directory listing.')) {
            return;
        }
        try {
            $data = $this->openDataConnection();
        } catch (\Throwable $e) {
            $this->reply(425, $e->getMessage());
            return;
        }
        $ok = true;
        if ($payload !== '') {
            $ok = $this->writeAll($data, $payload);
        }
        @fclose($data);
        if ($ok) {
            $this->reply(226, 'Directory send OK.');
        } else {
            $this->reply(426, 'Connection closed; transfer aborted.');
        }
    }

    private function cmdSize(string $arg): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        if ($arg === '') {
            $this->reply(501, 'Syntax error in parameters or arguments.');
            return;
        }
        try {
            $reqPath = $this->resolveVirtual($arg);
            $this->checkAccess($reqPath);
            $obj = $this->app->fs->rawGet($reqPath);
        } catch (FtpPermissionDenied) {
            $this->reply(550, 'Permission denied.');
            return;
        } catch (\Throwable $e) {
            $this->reply(550, 'Could not get file size: ' . $e->getMessage());
            return;
        }
        if ($obj->isDir) {
            $this->reply(550, 'Could not get file size.');
            return;
        }
        $this->reply(213, (string) $obj->size);
    }

    private function cmdMdtm(string $arg): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        if ($arg === '') {
            $this->reply(501, 'Syntax error in parameters or arguments.');
            return;
        }
        try {
            $reqPath = $this->resolveVirtual($arg);
            $this->checkAccess($reqPath);
            $obj = $this->app->fs->rawGet($reqPath);
        } catch (FtpPermissionDenied) {
            $this->reply(550, 'Permission denied.');
            return;
        } catch (\Throwable $e) {
            $this->reply(550, 'Could not get modification time: ' . $e->getMessage());
            return;
        }
        $mtime = $obj->modified > 0 ? $obj->modified : 0;
        $this->reply(213, gmdate('YmdHis', $mtime));
    }

    /**
     * Open the existing object behind $reqPath as a readable PHP stream.
     *
     * @param array<string,mixed> $link
     * @return array{0:resource|null,1:int} [stream|null, skipBytes]
     */
    private function openLinkStream(string $reqPath, array $link, int $offset, ?int $limit = null): array
    {
        $kind = (string) ($link['kind'] ?? 'local');
        if ($kind === 'local') {
            $path = (string) ($link['path'] ?? '');
            if ($path === '' || !is_file($path)) {
                throw new \RuntimeException('object not found');
            }
            $fh = @fopen($path, 'rb');
            if ($fh === false) {
                throw new \RuntimeException('failed to open file');
            }
            if ($offset > 0) {
                @fseek($fh, $offset);
            }
            return [$fh, 0];
        }
        if ($kind === 'stream') {
            return [null, 0];
        }
        $url = (string) ($link['url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('empty link');
        }
        $headers = [];
        foreach ((array) ($link['headers'] ?? []) as $k => $v) {
            $headers[] = is_int($k) ? (string) $v : ($k . ': ' . $v);
        }
        if ($offset > 0) {
            $headers[] = 'Range: bytes=' . $offset . '-';
        }
        $ctx = stream_context_create(['http' => [
            'header' => implode("\r\n", $headers),
            'timeout' => 60,
            'ignore_errors' => true,
        ]]);
        $fh = @fopen($url, 'rb', false, $ctx);
        if ($fh === false) {
            throw new \RuntimeException('failed to open remote file');
        }
        $skip = 0;
        if ($offset > 0) {
            $status = 0;
            $respHeaders = function_exists('http_get_last_response_headers')
                ? (http_get_last_response_headers() ?: [])
                : ($http_response_header ?? []);
            foreach ($respHeaders as $h) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $h, $m)) {
                    $status = (int) $m[1];
                }
            }
            if ($status !== 206) {
                // Server ignored the Range header; skip manually.
                $skip = $offset;
            }
        }
        return [$fh, $skip];
    }

    private function cmdRetr(string $arg): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        if ($arg === '') {
            $this->reply(501, 'Syntax error in parameters or arguments.');
            return;
        }
        $offset = $this->restOffset;
        $this->restOffset = 0;
        try {
            $reqPath = $this->resolveVirtual($arg);
            $this->checkAccess($reqPath);
            $obj = $this->app->fs->rawGet($reqPath);
            if ($obj->isDir) {
                $this->reply(550, 'Not a regular file.');
                return;
            }
            [$link, $lobj] = $this->app->fs->rawLink($reqPath, ['ip' => $this->peerIp]);
        } catch (FtpPermissionDenied) {
            $this->reply(550, 'Permission denied.');
            return;
        } catch (\Throwable $e) {
            $this->reply(550, 'Failed to open file: ' . $e->getMessage());
            return;
        }
        $kind = (string) ($link['kind'] ?? 'local');
        $stream = null;
        $skip = 0;
        if ($kind !== 'stream') {
            try {
                [$stream, $skip] = $this->openLinkStream($reqPath, $link, $offset);
            } catch (\Throwable $e) {
                $this->reply(550, $e->getMessage());
                return;
            }
        }
        if (!$this->hasDataEndpoint()) {
            if (is_resource($stream)) {
                @fclose($stream);
            }
            $this->reply(425, 'Use PASV or PORT first.');
            return;
        }
        $name = Path::base($reqPath);
        $size = (int) ($lobj->size ?? $obj->size);
        if (!$this->reply(150, 'Opening BINARY mode data connection for ' . $name . ' (' . max(0, $size - $offset) . ' bytes).')) {
            if (is_resource($stream)) {
                @fclose($stream);
            }
            return;
        }
        try {
            $data = $this->openDataConnection();
        } catch (\Throwable $e) {
            if (is_resource($stream)) {
                @fclose($stream);
            }
            $this->reply(425, $e->getMessage());
            return;
        }
        $failed = false;
        try {
            if ($kind === 'stream') {
                if (!isset($link['stream']) || !is_callable($link['stream'])) {
                    throw new \RuntimeException('stream link is not callable');
                }
                $total = (int) ($link['size'] ?? $obj->size);
                $length = max(0, $total - $offset);
                $link['stream']($offset, $length, function (string $chunk) use ($data, &$failed): void {
                    if ($failed || $chunk === '') {
                        return;
                    }
                    if (!$this->writeAll($data, $chunk)) {
                        $failed = true;
                    }
                });
            } elseif (is_resource($stream)) {
                if ($skip > 0) {
                    $remaining = $skip;
                    while ($remaining > 0 && !feof($stream)) {
                        $chunk = @fread($stream, min(8192, $remaining));
                        if ($chunk === false) {
                            $failed = true;
                            break;
                        }
                        if ($chunk === '') {
                            if (feof($stream)) {
                                break;
                            }
                            continue;
                        }
                        $remaining -= strlen($chunk);
                    }
                }
                while (!$failed && !feof($stream)) {
                    $chunk = @fread($stream, 8192);
                    if ($chunk === false) {
                        $failed = true;
                        break;
                    }
                    if ($chunk === '') {
                        if (feof($stream)) {
                            break;
                        }
                        continue;
                    }
                    if (!$this->writeAll($data, $chunk)) {
                        $failed = true;
                        break;
                    }
                }
            } else {
                $failed = true;
            }
        } catch (\Throwable) {
            $failed = true;
        } finally {
            if (is_resource($stream)) {
                @fclose($stream);
            }
            @fclose($data);
        }
        if ($failed) {
            $this->reply(426, 'Connection closed; transfer aborted.');
        } else {
            $this->reply(226, 'Transfer complete.');
        }
    }

    // ------------------------------------------------------------------
    // Write side: upload / mkdir / remove / rename
    // ------------------------------------------------------------------

    /** Port of ftp.uploadAuth (server/ftp/fsup.go). */
    private function uploadAuth(string $reqPath): void
    {
        $user = $this->user;
        if ($user === null || !Users::can($user, 11)) {
            throw new FtpPermissionDenied('Permission denied');
        }
        $parentPath = Path::dir($reqPath);
        $parentMeta = $this->app->fs->nearestMeta($parentPath);
        if (!Users::canWriteContent($user) && !Policy::canWriteContentBypassUserPerms($parentMeta, $parentPath)) {
            throw new FtpPermissionDenied('Permission denied');
        }
        if (!Policy::canWrite($user, $parentMeta, $parentPath)) {
            throw new FtpPermissionDenied('Permission denied');
        }
    }

    /** Port of ftp.Mkdir (server/ftp/fsmanage.go). */
    private function mkdirAuth(string $reqPath): void
    {
        $user = $this->user;
        if ($user === null || !Users::can($user, 11)) {
            throw new FtpPermissionDenied('Permission denied');
        }
        $parentPath = Path::dir($reqPath);
        $parentMeta = $this->app->fs->nearestMeta($parentPath);
        if (!Users::canWriteContent($user) && !Policy::canWriteContentBypassUserPerms($parentMeta, $parentPath)) {
            throw new FtpPermissionDenied('Permission denied');
        }
        if (!Policy::canWrite($user, $parentMeta, $parentPath)) {
            throw new FtpPermissionDenied('Permission denied');
        }
    }

    /** Port of ftp.Remove (server/ftp/fsmanage.go). */
    private function removeAuth(string $reqPath): void
    {
        $user = $this->user;
        if ($user === null || !Users::canRemove($user) || !Users::can($user, 11)) {
            throw new FtpPermissionDenied('Permission denied');
        }
        $meta = $this->app->fs->nearestMeta($reqPath);
        if (!Policy::canWrite($user, $meta, $reqPath)) {
            throw new FtpPermissionDenied('Permission denied');
        }
    }

    /**
     * Port of ftp.Rename (server/ftp/fsmanage.go). $srcPath/$dstPath are
     * virtual paths.
     */
    private function renameAuth(string $srcPath, string $dstPath): void
    {
        $user = $this->user;
        if ($user === null) {
            throw new FtpPermissionDenied('Permission denied');
        }
        $srcDir = Path::dir($srcPath);
        $srcBase = Path::base($srcPath);
        $dstDir = Path::dir($dstPath);
        $dstBase = Path::base($dstPath);
        if ($dstBase === '' || $dstBase === '.' || $dstBase === '..' || $srcBase === '') {
            throw new \RuntimeException('using relative path is not allowed');
        }
        $dstMeta = $this->app->fs->nearestMeta($dstDir);
        if ($srcDir === $dstDir) {
            if (!Users::canRename($user) || !Users::can($user, 11) || !Policy::canWrite($user, $dstMeta, $dstDir)) {
                throw new FtpPermissionDenied('Permission denied');
            }
            $this->app->fs->rawRename($srcPath, $dstBase);
            return;
        }
        $srcMeta = $this->app->fs->nearestMeta($srcDir);
        if (!Users::canMove($user) || !Users::can($user, 11)
            || ($srcBase !== $dstBase && !Users::canRename($user))
            || !Policy::canWrite($user, $srcMeta, $srcDir)
            || !Policy::canWrite($user, $dstMeta, $dstDir)) {
            throw new FtpPermissionDenied('Permission denied');
        }
        if ($srcBase !== $dstBase) {
            $this->app->fs->rawRename($srcPath, $dstBase);
            $this->app->fs->rawMoveTo(Path::join($srcDir, $dstBase), $dstDir);
        } else {
            $this->app->fs->rawMoveTo($srcPath, $dstDir);
        }
    }

    /**
     * Copy up to $limit bytes (or everything when null) of an existing object
     * into the upload temp stream. Returns the number of bytes copied.
     *
     * @param resource $out
     */
    private function copyExistingInto(string $reqPath, $out, ?int $limit): int
    {
        [$link] = $this->app->fs->rawLink($reqPath, ['ip' => $this->peerIp]);
        $kind = (string) ($link['kind'] ?? 'local');
        $written = 0;
        $writeChunk = function (string $chunk) use ($out, &$written, $limit): bool {
            if ($chunk === '') {
                return true;
            }
            if ($limit !== null) {
                $remain = $limit - $written;
                if ($remain <= 0) {
                    return true;
                }
                if (strlen($chunk) > $remain) {
                    $chunk = substr($chunk, 0, $remain);
                }
            }
            if (!$this->writeAll($out, $chunk)) {
                return false;
            }
            $written += strlen($chunk);
            return true;
        };
        if ($kind === 'stream') {
            if (!isset($link['stream']) || !is_callable($link['stream'])) {
                throw new \RuntimeException('stream link is not callable');
            }
            $total = (int) ($link['size'] ?? 0);
            $length = $limit === null ? $total : min($total, $limit);
            if ($length > 0) {
                $link['stream'](0, $length, static function (string $chunk) use ($writeChunk): void {
                    $writeChunk($chunk);
                });
            }
            return $written;
        }
        [$fh, $skip] = $this->openLinkStream($reqPath, $link, 0);
        if (!is_resource($fh)) {
            return 0;
        }
        try {
            while (!feof($fh)) {
                if ($limit !== null && $written >= $limit) {
                    break;
                }
                $want = 8192;
                if ($limit !== null) {
                    $want = min($want, $limit - $written);
                }
                $chunk = @fread($fh, max(1, $want));
                if ($chunk === false) {
                    throw new \RuntimeException('failed to read existing file');
                }
                if ($chunk === '') {
                    if (feof($fh)) {
                        break;
                    }
                    continue;
                }
                if (!$writeChunk($chunk)) {
                    throw new \RuntimeException('failed to write temp file');
                }
            }
        } finally {
            @fclose($fh);
        }
        return $written;
    }

    private function cmdStore(string $arg, bool $append): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        if ($arg === '') {
            $this->reply(501, 'Syntax error in parameters or arguments.');
            return;
        }
        $offset = $this->restOffset;
        $this->restOffset = 0;
        if ($append) {
            $offset = 0;
        }
        try {
            $reqPath = $this->resolveVirtual($arg);
            $this->uploadAuth($reqPath);
        } catch (FtpPermissionDenied) {
            $this->reply(550, 'Permission denied.');
            return;
        } catch (\InvalidArgumentException $e) {
            $this->reply(553, $e->getMessage());
            return;
        } catch (\Throwable $e) {
            $this->reply(550, $e->getMessage());
            return;
        }
        $name = Path::base($reqPath);
        if ($name === '' || $name === '.' || $name === '..') {
            $this->reply(553, 'Invalid file name.');
            return;
        }
        if ($this->app->settings->getBool('ignore_system_files', false) && Path::isSystemFile($name)) {
            $this->reply(553, 'Ignored system file.');
            return;
        }
        $existing = null;
        try {
            $existing = $this->app->fs->rawGet($reqPath);
        } catch (\Throwable) {
            $existing = null;
        }
        if ($existing !== null && $existing->isDir) {
            $this->reply(550, 'Target is a directory.');
            return;
        }
        if (!$this->hasDataEndpoint()) {
            $this->reply(425, 'Use PASV or PORT first.');
            return;
        }
        $tmp = @tempnam($this->app->config->tempDir, 'ftp_');
        if ($tmp === false) {
            $this->reply(451, 'Failed to create temporary file.');
            return;
        }
        $out = @fopen($tmp, 'w+b');
        if ($out === false) {
            @unlink($tmp);
            $this->reply(451, 'Failed to open temporary file.');
            return;
        }
        // APPE: keep the whole existing file. REST + STOR: keep the prefix up
        // to the restart offset (pad with NULs if the existing file is short).
        if ($existing !== null && ($append || $offset > 0)) {
            try {
                $copied = $this->copyExistingInto($reqPath, $out, $append ? null : $offset);
                if (!$append && $offset > 0 && $copied < $offset) {
                    if (!$this->writeAll($out, str_repeat("\0", $offset - $copied))) {
                        throw new \RuntimeException('failed to pad temp file');
                    }
                }
            } catch (\Throwable $e) {
                @fclose($out);
                @unlink($tmp);
                $this->reply(550, 'Failed to read existing file: ' . $e->getMessage());
                return;
            }
        }
        if (!$this->reply(150, 'Ok to send data.')) {
            @fclose($out);
            @unlink($tmp);
            return;
        }
        try {
            $data = $this->openDataConnection();
        } catch (\Throwable $e) {
            @fclose($out);
            @unlink($tmp);
            $this->reply(425, $e->getMessage());
            return;
        }
        $failed = false;
        while (!feof($data)) {
            $chunk = @fread($data, 8192);
            if ($chunk === false) {
                $failed = true;
                break;
            }
            if ($chunk === '') {
                $meta = @stream_get_meta_data($data);
                if (!empty($meta['timed_out'])) {
                    $failed = true;
                    break;
                }
                if (feof($data)) {
                    break;
                }
                continue;
            }
            if (!$this->writeAll($out, $chunk)) {
                $failed = true;
                break;
            }
        }
        @fclose($data);
        @fclose($out);
        if ($failed) {
            @unlink($tmp);
            $this->reply(426, 'Connection closed; transfer aborted.');
            return;
        }
        try {
            $this->app->fs->rawPut(Path::dir($reqPath), $name, $tmp, time());
        } catch (\Throwable $e) {
            @unlink($tmp);
            $this->reply(550, 'Failed to store file: ' . $e->getMessage());
            return;
        }
        @unlink($tmp);
        $this->reply(226, 'Transfer complete.');
    }

    private function cmdRest(string $arg): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        if (!preg_match('/^\d+$/', $arg)) {
            $this->reply(501, 'Invalid REST parameter.');
            return;
        }
        $this->restOffset = (int) $arg;
        $this->reply(350, 'Restarting at ' . $this->restOffset . '. Send STORE or RETRIEVE to initiate transfer.');
    }

    private function cmdMkdir(string $arg): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        if ($arg === '') {
            $this->reply(501, 'Syntax error in parameters or arguments.');
            return;
        }
        try {
            $ftp = $this->resolveFtpPath($arg);
            $reqPath = $this->resolveVirtual($ftp);
            $this->mkdirAuth($reqPath);
            $this->app->fs->rawMakeDir($reqPath);
            $this->reply(257, '"' . str_replace('"', '""', $ftp) . '" created.');
        } catch (FtpPermissionDenied) {
            $this->reply(550, 'Permission denied.');
        } catch (\InvalidArgumentException $e) {
            $this->reply(550, $e->getMessage());
        } catch (\Throwable $e) {
            $this->reply(550, 'Create directory operation failed: ' . $e->getMessage());
        }
    }

    private function cmdRemove(string $arg, string $kind): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        if ($arg === '') {
            $this->reply(501, 'Syntax error in parameters or arguments.');
            return;
        }
        try {
            $ftp = $this->resolveFtpPath($arg);
            if ($ftp === '/') {
                $this->reply(550, 'Permission denied.');
                return;
            }
            $reqPath = $this->resolveVirtual($ftp);
            $this->removeAuth($reqPath);
            $this->app->fs->rawRemove($reqPath);
            $this->reply(250, $kind === 'dir' ? 'Remove directory operation successful.' : 'Delete operation successful.');
        } catch (FtpPermissionDenied) {
            $this->reply(550, 'Permission denied.');
        } catch (\InvalidArgumentException $e) {
            $this->reply(550, $e->getMessage());
        } catch (\Throwable $e) {
            $this->reply(550, ($kind === 'dir' ? 'Remove directory failed: ' : 'Delete failed: ') . $e->getMessage());
        }
    }

    private function cmdRnfr(string $arg): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        $this->rnfrFtp = null;
        if ($arg === '') {
            $this->reply(501, 'Syntax error in parameters or arguments.');
            return;
        }
        try {
            $ftp = $this->resolveFtpPath($arg);
            if ($ftp === '/') {
                $this->reply(550, 'Permission denied.');
                return;
            }
            $reqPath = $this->resolveVirtual($ftp);
            $this->checkAccess($reqPath);
            $this->app->fs->rawGet($reqPath);
        } catch (FtpPermissionDenied) {
            $this->reply(550, 'Permission denied.');
            return;
        } catch (\Throwable $e) {
            $this->reply(550, 'File not found: ' . $e->getMessage());
            return;
        }
        $this->rnfrFtp = $ftp;
        $this->reply(350, 'Ready for RNTO.');
    }

    private function cmdRnto(string $arg): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        if ($this->rnfrFtp === null) {
            $this->reply(503, 'RNFR required first.');
            return;
        }
        $oldFtp = $this->rnfrFtp;
        $this->rnfrFtp = null;
        if ($arg === '') {
            $this->reply(501, 'Syntax error in parameters or arguments.');
            return;
        }
        try {
            $newFtp = $this->resolveFtpPath($arg);
            if ($newFtp === '/') {
                $this->reply(550, 'Permission denied.');
                return;
            }
            $srcPath = $this->resolveVirtual($oldFtp);
            $dstPath = $this->resolveVirtual($newFtp);
            $this->renameAuth($srcPath, $dstPath);
            $this->reply(250, 'Renaming successful.');
        } catch (FtpPermissionDenied) {
            $this->reply(550, 'Permission denied.');
        } catch (\InvalidArgumentException $e) {
            $this->reply(550, $e->getMessage());
        } catch (\Throwable $e) {
            $this->reply(550, 'Rename failed: ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // Misc commands
    // ------------------------------------------------------------------

    private function cmdStat(string $arg): void
    {
        if (!$this->requireLogin()) {
            return;
        }
        if ($arg === '') {
            $username = (string) ($this->user['username'] ?? '');
            $this->sendMultiline(211, 'OpenList FTP server status:', [
                ' Connected to OpenList FTP Endpoint',
                ' Logged in as ' . $username,
                ' TYPE: ' . ($this->type === 'A' ? 'ASCII' : 'BINARY'),
                ' CWD: ' . $this->cwd,
            ], 'End of status.');
            return;
        }
        try {
            $objs = $this->listObjects($arg);
        } catch (\Throwable $e) {
            $this->reply(550, 'Failed to get status: ' . $e->getMessage());
            return;
        }
        $lines = [];
        foreach ($objs as $obj) {
            $lines[] = rtrim(self::formatListLine($obj, $obj->name), "\r\n");
        }
        $this->sendMultiline(213, 'Status of ' . $arg . ':', $lines, 'End of status.');
    }

    private function cmdSite(string $arg): void
    {
        $arg = trim($arg);
        if ($arg === '') {
            $this->reply(200, 'SITE command ignored.');
            return;
        }
        $pos = strpos($arg, ' ');
        $sub = strtoupper($pos === false ? $arg : substr($arg, 0, $pos));
        $rest = $pos === false ? '' : trim(substr($arg, $pos + 1));
        if ($sub === 'HELP') {
            $this->sendMultiline(214, 'SITE commands:', [' HELP', ' SIZE <path>'], 'Help OK.');
            return;
        }
        if ($sub === 'SIZE') {
            $this->cmdSize($rest);
            return;
        }
        $this->reply(200, 'SITE command ignored.');
    }
}
