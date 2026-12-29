<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * Minimal pure-PHP SMB2/2.1 client over TCP with NTLMv2 authentication.
 * No libsmbclient / ext-smbclient required.
 *
 * Supported: negotiate (SMB 2.0.2/2.1), NTLMv2 session setup (password auth),
 * tree connect, create/close/read/write, query directory, delete on close,
 * rename via FileRenameInformation, basic info (mtime), filesystem size info.
 * Signing: HMAC-SHA256 (SMB 2.1). Encryption is not negotiated.
 */
final class SmbClient
{
    private const STATUS_SUCCESS = 0x00000000;
    private const STATUS_MORE_PROCESSING_REQUIRED = 0xC0000016;
    private const STATUS_NO_MORE_FILES = 0x80000006;
    private const STATUS_NO_SUCH_FILE = 0xC000000F;
    private const STATUS_OBJECT_NAME_NOT_FOUND = 0xC0000034;
    private const STATUS_OBJECT_PATH_NOT_FOUND = 0xC000003A;
    private const STATUS_BUFFER_OVERFLOW = 0x80000005;
    private const STATUS_NOT_FOUND = 0xC0000225;

    private const CMD_NEGOTIATE = 0;
    private const CMD_SESSION_SETUP = 1;
    private const CMD_LOGOFF = 2;
    private const CMD_TREE_CONNECT = 3;
    private const CMD_TREE_DISCONNECT = 4;
    private const CMD_CREATE = 5;
    private const CMD_CLOSE = 6;
    private const CMD_READ = 8;
    private const CMD_WRITE = 9;
    private const CMD_QUERY_DIRECTORY = 14;
    private const CMD_QUERY_INFO = 16;
    private const CMD_SET_INFO = 17;

    private const FLAGS_SIGNED = 0x00000008;

    /** @var resource|null */
    private $sock = null;
    private string $host;
    private int $port;
    private string $username;
    private string $password;
    private string $share;
    private string $domain = '';
    private string $user = '';

    private int $msgId = 0;
    private int $sessionId = 0;
    private int $treeId = 0;
    private string $signKey = '';
    private int $maxRead = 65536;
    private int $maxWrite = 65536;
    private int $mutexSeq = 0;
    private int $mutexChar = 0x41;

    public function __construct(string $host, int $port, string $username, string $password, string $share)
    {
        $this->host = $host;
        $this->port = $port;
        $this->password = $password;
        $this->share = $share;
        if (str_contains($username, '\\')) {
            [$this->domain, $this->user] = explode('\\', $username, 2);
        } elseif (str_contains($username, '@')) {
            [$this->user, $this->domain] = explode('@', $username, 2);
        } else {
            $this->user = $username;
            $this->domain = '';
        }
    }

    public function connect(): void
    {
        $errno = 0;
        $errstr = '';
        $sock = @fsockopen($this->host, $this->port, $errno, $errstr, 15);
        if ($sock === false) {
            throw new \RuntimeException('smb dial ' . $this->host . ':' . $this->port . ' failed: ' . $errstr);
        }
        $this->sock = $sock;
        stream_set_timeout($this->sock, 60);
        $this->msgId = 0;
        $this->sessionId = 0;
        $this->treeId = 0;
        $this->signKey = '';
        $this->negotiate();
        $this->sessionSetup();
        $this->treeConnect();
    }

    public function close(): void
    {
        if (is_resource($this->sock)) {
            if ($this->sessionId !== 0) {
                try {
                    $this->sendRequest(self::CMD_LOGOFF, pack('vv', 4, 0));
                } catch (\Throwable) {
                }
            }
            @fclose($this->sock);
        }
        $this->sock = null;
        $this->treeId = 0;
        $this->sessionId = 0;
    }

    private function utf16le(string $s): string
    {
        $r = @mb_convert_encoding($s, 'UTF-16LE', 'UTF-8');
        return $r === false ? '' : $r;
    }

    private function fromUtf16le(string $s): string
    {
        $r = @mb_convert_encoding($s, 'UTF-8', 'UTF-16LE');
        return $r === false ? $s : $r;
    }

    private function recvAll(int $len): string
    {
        $buf = '';
        while (strlen($buf) < $len) {
            $part = fread($this->sock, $len - strlen($buf));
            if ($part === false || $part === '') {
                $meta = stream_get_meta_data($this->sock);
                $this->close();
                throw new \RuntimeException('smb connection closed' . (!empty($meta['timed_out']) ? ' (timeout)' : ''));
            }
            $buf .= $part;
        }
        return $buf;
    }

    /** @return array{status:int,msg:string,body:string} */
    private function sendRecv(int $cmd, string $body, bool $signed): array
    {
        if (!is_resource($this->sock)) {
            throw new \RuntimeException('smb not connected');
        }
        $msgId = $this->msgId++;
        $header = "\xfeSMB"
            . pack('v', 64)
            . pack('v', 1)
            . pack('V', 0)
            . pack('v', $cmd)
            . pack('v', 1)
            . pack('V', 0)
            . pack('V', 0)
            . pack('P', $msgId)
            . pack('V', 0)
            . pack('V', $this->treeId)
            . pack('P', $this->sessionId)
            . str_repeat("\0", 16);
        $msg = $header . $body;
        if ($signed && $this->signKey !== '') {
            $flags = unpack('V', substr($msg, 16, 4))[1] | self::FLAGS_SIGNED;
            $msg = substr_replace($msg, pack('V', $flags), 16, 4);
            $sig = substr(hash_hmac('sha256', $msg, $this->signKey, true), 0, 16);
            $msg = substr_replace($msg, $sig, 48, 16);
        }
        $frame = pack('N', strlen($msg)) . $msg;
        $written = 0;
        while ($written < strlen($frame)) {
            $n = @fwrite($this->sock, substr($frame, $written));
            if ($n === false || $n === 0) {
                $this->close();
                throw new \RuntimeException('smb write failed');
            }
            $written += $n;
        }
        $lenBuf = $this->recvAll(4);
        $len = unpack('N', $lenBuf)[1] & 0x00FFFFFF;
        $resp = $this->recvAll($len);
        $status = unpack('V', substr($resp, 8, 4))[1];
        // Update session id on session setup responses.
        if ($cmd === self::CMD_SESSION_SETUP) {
            $sid = unpack('P', substr($resp, 40, 8))[1];
            if ($sid !== 0) {
                $this->sessionId = $sid;
            }
        }
        return ['status' => $status, 'msg' => $resp, 'body' => substr($resp, 64)];
    }

    private static function checkStatus(array $resp, string $what, array $allowed = []): void
    {
        $st = $resp['status'];
        if ($st === self::STATUS_SUCCESS || in_array($st, $allowed, true)) {
            return;
        }
        throw new \RuntimeException(sprintf('smb %s failed: NT_STATUS_0x%08X', $what, $st));
    }

    // ------------------------------------------------------------------
    // Negotiate / Session setup / Tree connect
    // ------------------------------------------------------------------

    private function negotiate(): void
    {
        $body = pack('vvvv', 36, 2, 1, 0)
            . pack('V', 0)
            . random_bytes(16)
            . pack('V', 0)
            . pack('vv', 0, 0)
            . pack('vv', 0x0202, 0x0210);
        $resp = $this->sendRecv(self::CMD_NEGOTIATE, $body, false);
        self::checkStatus($resp, 'negotiate');
        $b = $resp['body'];
        if (strlen($b) < 64) {
            throw new \RuntimeException('smb negotiate response too short');
        }
        $dialect = unpack('v', substr($b, 4, 2))[1];
        if ($dialect > 0x0210) {
            // We only offered 2.x dialects; if a server picks higher we still use SMB2.1-style signing.
        }
        // Keep transfers to 64 KiB so a single credit is sufficient.
        $this->maxRead = 65536;
        $this->maxWrite = 65536;
    }

    private function spnegoInit(string $ntlmType1): string
    {
        $ntlmOid = "\x06\x0a\x2b\x06\x01\x04\x01\x82\x37\x02\x02\x0a";
        $mechTypesSeq = self::der(0x30, $ntlmOid);
        $mechTypes = self::der(0xa0, $mechTypesSeq);
        $mechToken = self::der(0xa2, self::der(0x04, $ntlmType1));
        $seq = self::der(0x30, $mechTypes . $mechToken);
        $spnegoOid = "\x06\x06\x2b\x06\x01\x05\x05\x02";
        return self::der(0x60, $spnegoOid . $seq);
    }

    private function spnegoResp(string $ntlmType3): string
    {
        $seq = self::der(0x30, self::der(0xa2, self::der(0x04, $ntlmType3)));
        return self::der(0xa1, $seq);
    }

    private static function der(int $tag, string $content): string
    {
        $len = strlen($content);
        if ($len < 0x80) {
            return chr($tag) . chr($len) . $content;
        }
        $lenBytes = ltrim(pack('N', $len), "\0");
        return chr($tag) . chr(0x80 | strlen($lenBytes)) . $lenBytes . $content;
    }

    private function ntlmType1(): string
    {
        $flags = 0x00000001 // UNICODE
            | 0x00000002 // OEM
            | 0x00000004 // REQUEST_TARGET
            | 0x00000010 // SIGN
            | 0x00000200 // NTLM
            | 0x00008000 // ALWAYS_SIGN
            | 0x00080000 // EXTENDED_SESSIONSECURITY
            | 0x00800000 // TARGET_INFO
            | 0x20000000 // 128
            | 0x80000000; // 56
        return "NTLMSSP\x00"
            . pack('V', 1)
            . pack('V', $flags)
            . pack('vvV', 0, 0, 0) // domain
            . pack('vvV', 0, 0, 0); // workstation
    }

    private function extractNtlmToken(string $blob): string
    {
        $pos = strpos($blob, "NTLMSSP\x00");
        if ($pos === false) {
            throw new \RuntimeException('smb spnego response does not contain NTLMSSP token');
        }
        return substr($blob, $pos);
    }

    private function sessionSetup(): void
    {
        // Raw NTLMSSP security blob (accepted by Windows and Samba over SMB2).
        $type1 = $this->ntlmType1();
        $resp = $this->sessionSetupRequest('', $type1, $this->sessionId);
        if ($resp['status'] === self::STATUS_SUCCESS) {
            $this->finishSessionSetup($resp);
            return;
        }
        if ($resp['status'] !== self::STATUS_MORE_PROCESSING_REQUIRED) {
            self::checkStatus($resp, 'session setup');
        }
        $b = $resp['body'];
        if (strlen($b) < 8) {
            throw new \RuntimeException('smb session setup response too short');
        }
        $secOff = unpack('v', substr($b, 4, 2))[1];
        $secLen = unpack('v', substr($b, 6, 2))[1];
        $blob = substr($resp['msg'], $secOff, $secLen);
        $type2 = $this->extractNtlmToken($blob);
        $type3 = $this->buildNtlmType3($type2);
        $resp = $this->sessionSetupRequest('', $type3, $this->sessionId);
        self::checkStatus($resp, 'session setup');
        $this->finishSessionSetup($resp);
    }

    /** @return array{status:int,msg:string,body:string} */
    private function sessionSetupRequest(string $securityBlob, string $token, int $sessionId): array
    {
        $oldSid = $this->sessionId;
        $this->sessionId = $sessionId;
        $body = pack('v', 25)
            . chr(0) // flags
            . chr(1) // security mode: signing enabled
            . pack('V', 0) // capabilities
            . pack('V', 0) // channel
            . pack('v', 64 + 24) // security buffer offset
            . pack('v', strlen($token))
            . pack('P', 0) // previous session id
            . $token;
        $resp = $this->sendRecv(self::CMD_SESSION_SETUP, $body, false);
        if ($this->sessionId === 0) {
            $this->sessionId = $oldSid;
        }
        return $resp;
    }

    private function finishSessionSetup(array $resp): void
    {
        $b = $resp['body'];
        if (strlen($b) < 4) {
            return;
        }
        $sessionFlags = unpack('v', substr($b, 2, 2))[1];
        if (($sessionFlags & 0x0004) !== 0) {
            // Server requires encryption; our minimal client does not implement SMB3 encryption.
            throw new \RuntimeException('smb server requires encrypted session which is not supported');
        }
    }

    private function buildNtlmType3(string $type2): string
    {
        $t = $type2;
        if (strlen($t) < 48) {
            throw new \RuntimeException('smb NTLM type 2 message too short');
        }
        $msgType = unpack('V', substr($t, 8, 4))[1];
        if ($msgType !== 2) {
            throw new \RuntimeException('smb invalid NTLM type 2 message');
        }
        $targetNameLen = unpack('v', substr($t, 12, 2))[1];
        $targetNameOff = unpack('V', substr($t, 16, 4))[1];
        $flags = unpack('V', substr($t, 20, 4))[1];
        $serverChallenge = substr($t, 24, 8);
        $targetInfoLen = unpack('v', substr($t, 40, 2))[1];
        $targetInfoOff = unpack('V', substr($t, 44, 4))[1];
        $targetInfo = $targetInfoLen > 0 ? substr($t, $targetInfoOff, $targetInfoLen) : '';

        $ntHash = in_array('md4', hash_algos(), true)
            ? hash('md4', $this->utf16le($this->password), true)
            : self::md4($this->utf16le($this->password));
        $userUpper = mb_strtoupper($this->user, 'UTF-8');
        $responseKeyNT = hash_hmac('md5', $this->utf16le($userUpper) . $this->utf16le($this->domain), $ntHash, true);

        $clientChallenge = random_bytes(8);
        $filetime = (time() + 11644473600) * 10000000;
        $timestamp = pack('P', $filetime);
        $blob = "\x01\x01\x00\x00" . str_repeat("\0", 4) . $timestamp . $clientChallenge . str_repeat("\0", 4) . $targetInfo . "\0\0\0\0";
        $ntProofStr = hash_hmac('md5', $serverChallenge . $blob, $responseKeyNT, true);
        $ntChallengeResponse = $ntProofStr . $blob;
        $lmChallengeResponse = hash_hmac('md5', $serverChallenge . $clientChallenge, $responseKeyNT, true) . $clientChallenge;

        $sessionBaseKey = hash_hmac('md5', $ntProofStr, $responseKeyNT, true);
        $encryptedRandomSessionKey = '';
        if (($flags & 0x40000000) !== 0) { // NEGOTIATE_KEY_EXCH
            $exportedKey = random_bytes(16);
            $encryptedRandomSessionKey = self::rc4($sessionBaseKey, $exportedKey);
            $sessionKey = $exportedKey;
        } else {
            $sessionKey = $sessionBaseKey;
        }
        $this->signKey = $sessionKey;

        $domainBytes = $this->utf16le($this->domain);
        $userBytes = $this->utf16le($this->user);
        $workstationBytes = $this->utf16le('');
        $includeVersion = ($flags & 0x02000000) !== 0;
        $headerSize = 64 + ($includeVersion ? 8 : 0) + 16; // header + optional Version + MIC
        $payload = '';
        $fields = [
            [$lmChallengeResponse],
            [$ntChallengeResponse],
            [$domainBytes],
            [$userBytes],
            [$workstationBytes],
            [$encryptedRandomSessionKey],
        ];
        $offsets = [];
        $cur = $headerSize;
        foreach ($fields as $f) {
            $bytes = $f[0];
            $offsets[] = [strlen($bytes), $cur];
            $payload .= $bytes;
            $cur += strlen($bytes);
        }
        $out = "NTLMSSP\x00" . pack('V', 3);
        foreach ($offsets as [$len, $off]) {
            $out .= pack('vvV', $len, $len, $off);
        }
        $out .= pack('V', $flags);
        if ($includeVersion) {
            $out .= chr(10) . chr(0) . pack('v', 19041) . "\0\0\0" . chr(15);
        }
        $out .= str_repeat("\0", 16); // MIC (zeroed; not signing NTLM messages)
        $out .= $payload;
        return $out;
    }

    /** Pure-PHP MD4 fallback for PHP builds where md4 is not in hash_algos(). */
    private static function md4(string $msg): string
    {
        $m = 0xffffffff;
        $len = strlen($msg);
        $bitLen = $len * 8;
        $msg .= "\x80";
        $msg .= str_repeat("\0", (56 - (strlen($msg) % 64)) % 64);
        $msg .= pack('V', $bitLen & 0xffffffff) . pack('V', intdiv($bitLen, 0x100000000));
        $a = 0x67452301;
        $b = 0xefcdab89;
        $c = 0x98badcfe;
        $d = 0x10325476;
        $rotl = static fn (int $v, int $n): int => (($v << $n) | ($v >> (32 - $n))) & 0xffffffff;
        for ($off = 0; $off < strlen($msg); $off += 64) {
            $x = array_values(unpack('V16', substr($msg, $off, 64)));
            $aa = $a;
            $bb = $b;
            $cc = $c;
            $dd = $d;
            $f = static fn (int $x, int $y, int $z): int => (($x & $y) | (~$x & $z)) & 0xffffffff;
            $g = static fn (int $x, int $y, int $z): int => (($x & $y) | ($x & $z) | ($y & $z)) & 0xffffffff;
            $h = static fn (int $x, int $y, int $z): int => ($x ^ $y ^ $z) & 0xffffffff;
            $r1 = [3, 7, 11, 19];
            for ($i = 0; $i < 16; $i++) {
                $k = $i;
                $s = $r1[$i % 4];
                $t = ($a + $f($b, $c, $d) + $x[$k]) & $m;
                $a = $d;
                $d = $c;
                $c = $b;
                $b = $rotl($t, $s);
            }
            $r2 = [3, 5, 9, 13];
            $order2 = [0, 4, 8, 12, 1, 5, 9, 13, 2, 6, 10, 14, 3, 7, 11, 15];
            for ($i = 0; $i < 16; $i++) {
                $k = $order2[$i];
                $s = $r2[$i % 4];
                $t = ($a + $g($b, $c, $d) + $x[$k] + 0x5a827999) & $m;
                $a = $d;
                $d = $c;
                $c = $b;
                $b = $rotl($t, $s);
            }
            $r3 = [3, 9, 11, 15];
            $order = [0, 8, 4, 12, 2, 10, 6, 14, 1, 9, 5, 13, 3, 11, 7, 15];
            for ($i = 0; $i < 16; $i++) {
                $k = $order[$i];
                $s = $r3[$i % 4];
                $t = ($a + $h($b, $c, $d) + $x[$k] + 0x6ed9eba1) & $m;
                $a = $d;
                $d = $c;
                $c = $b;
                $b = $rotl($t, $s);
            }
            $a = ($a + $aa) & $m;
            $b = ($b + $bb) & $m;
            $c = ($c + $cc) & $m;
            $d = ($d + $dd) & $m;
        }
        return pack('V4', $a, $b, $c, $d);
    }

    private static function rc4(string $key, string $data): string
    {
        $s = range(0, 255);
        $j = 0;
        $klen = strlen($key);
        if ($klen === 0) {
            return $data;
        }
        for ($i = 0; $i < 256; $i++) {
            $j = ($j + $s[$i] + ord($key[$i % $klen])) & 0xff;
            $tmp = $s[$i];
            $s[$i] = $s[$j];
            $s[$j] = $tmp;
        }
        $i = 0;
        $j = 0;
        $out = '';
        $len = strlen($data);
        for ($n = 0; $n < $len; $n++) {
            $i = ($i + 1) & 0xff;
            $j = ($j + $s[$i]) & 0xff;
            $tmp = $s[$i];
            $s[$i] = $s[$j];
            $s[$j] = $tmp;
            $k = $s[($s[$i] + $s[$j]) & 0xff];
            $out .= chr(ord($data[$n]) ^ $k);
        }
        return $out;
    }

    private function treeConnect(): void
    {
        $path = '\\\\' . $this->host . '\\' . $this->share;
        $pathBytes = $this->utf16le($path);
        $body = pack('vvvv', 9, 0, 64 + 8, strlen($pathBytes)) . $pathBytes;
        $resp = $this->sendRecv(self::CMD_TREE_CONNECT, $body, true);
        self::checkStatus($resp, 'tree connect');
        $this->treeId = unpack('V', substr($resp['msg'], 36, 4))[1];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    public static function parseAddress(string $address): array
    {
        $address = trim($address);
        if (str_contains($address, '://')) {
            $address = (string) parse_url($address, PHP_URL_HOST) . (parse_url($address, PHP_URL_PORT) ? ':' . parse_url($address, PHP_URL_PORT) : '');
        }
        if (preg_match('/^\[([^\]]+)\](?::(\d+))?$/', $address, $m)) {
            return [$m[1], isset($m[2]) ? (int) $m[2] : 445];
        }
        if (substr_count($address, ':') === 1) {
            [$h, $p] = explode(':', $address, 2);
            if (ctype_digit($p)) {
                return [$h, (int) $p];
            }
        }
        return [$address, 445];
    }

    private function smbName(string $path): string
    {
        $p = str_replace('/', '\\', $path);
        $p = trim($p, '\\');
        return $p;
    }

    private function fileTime(int $unix): int
    {
        if ($unix <= 0) {
            return 0;
        }
        return ($unix + 11644473600) * 10000000;
    }

    private static function unixTime(int $ft): int
    {
        if ($ft <= 0) {
            return 0;
        }
        return intdiv($ft, 10000000) - 11644473600;
    }

    /**
     * @return array{0:string,1:array<string,mixed>}
     */
    private function create(
        string $name,
        int $desiredAccess,
        int $disposition,
        int $options,
        int $shareAccess = 7,
        int $attributes = 0x80
    ): array {
        $nameBytes = $this->utf16le($name);
        $fixed = pack('v', 57)
            . chr(0) // security flags
            . chr(0) // requested oplock level
            . pack('V', 2) // impersonation: Impersonation
            . pack('P', 0) // smb create flags
            . pack('P', 0) // reserved
            . pack('V', $desiredAccess)
            . pack('V', $attributes)
            . pack('V', $shareAccess)
            . pack('V', $disposition)
            . pack('V', $options)
            . pack('v', 64 + 56) // name offset
            . pack('v', strlen($nameBytes))
            . pack('V', 0) // create contexts offset
            . pack('V', 0); // create contexts length
        // StructureSize 57 includes at least one byte of buffer even for an empty root name.
        $resp = $this->sendRecv(self::CMD_CREATE, $fixed . ($nameBytes === '' ? "\0" : $nameBytes), true);
        self::checkStatus($resp, 'create', [self::STATUS_OBJECT_NAME_NOT_FOUND, self::STATUS_OBJECT_PATH_NOT_FOUND, self::STATUS_NO_SUCH_FILE]);
        if ($resp['status'] !== self::STATUS_SUCCESS) {
            throw new \RuntimeException(sprintf('smb create failed: NT_STATUS_0x%08X', $resp['status']));
        }
        $b = $resp['body'];
        if (strlen($b) < 88) {
            throw new \RuntimeException('smb create response too short');
        }
        $fileId = substr($b, 64, 16);
        $info = [
            'creation' => unpack('P', substr($b, 8, 8))[1],
            'lastAccess' => unpack('P', substr($b, 16, 8))[1],
            'lastWrite' => unpack('P', substr($b, 24, 8))[1],
            'change' => unpack('P', substr($b, 32, 8))[1],
            'allocation' => unpack('P', substr($b, 40, 8))[1],
            'eof' => unpack('P', substr($b, 48, 8))[1],
            'attributes' => unpack('V', substr($b, 56, 4))[1],
        ];
        return [$fileId, $info];
    }

    private function closeHandle(string $fileId): void
    {
        $body = pack('v', 24) . pack('v', 0) . pack('V', 0) . $fileId;
        $resp = $this->sendRecv(self::CMD_CLOSE, $body, true);
        self::checkStatus($resp, 'close');
    }

    /**
     * @return array<int,array{name:string,isDir:bool,size:int,modified:int,created:int,attributes:int}>
     */
    public function listDir(string $path): array
    {
        $name = $this->smbName($path);
        [$fileId] = $this->create($name, 0x1, 1, 0x1, 7, 0x10);
        $out = [];
        try {
            $pattern = $this->utf16le('*');
            $first = true;
            for ($guard = 0; $guard < 10000; $guard++) {
                $flags = $first ? 0x01 : 0x00;
                $first = false;
                $body = pack('v', 33)
                    . chr(2) // FileFullDirectoryInformation
                    . chr($flags)
                    . pack('V', 0)
                    . $fileId
                    . pack('v', 64 + 32)
                    . pack('v', strlen($pattern))
                    . pack('V', 65536)
                    . $pattern;
                $resp = $this->sendRecv(self::CMD_QUERY_DIRECTORY, $body, true);
                if ($resp['status'] === self::STATUS_NO_MORE_FILES || $resp['status'] === self::STATUS_NO_SUCH_FILE) {
                    break;
                }
                if ($resp['status'] !== self::STATUS_SUCCESS && $resp['status'] !== self::STATUS_BUFFER_OVERFLOW) {
                    throw new \RuntimeException(sprintf('smb query directory failed: NT_STATUS_0x%08X', $resp['status']));
                }
                $b = $resp['body'];
                $outOff = unpack('v', substr($b, 2, 2))[1];
                $outLen = unpack('V', substr($b, 4, 4))[1];
                $buf = substr($resp['msg'], $outOff, $outLen);
                $pos = 0;
                $blen = strlen($buf);
                while ($pos + 68 <= $blen) {
                    $next = unpack('V', substr($buf, $pos, 4))[1];
                    // FILE_FULL_DIR_INFORMATION has 4 bytes of alignment padding after NextEntryOffset.
                    $creation = unpack('P', substr($buf, $pos + 8, 8))[1];
                    $lastWrite = unpack('P', substr($buf, $pos + 24, 8))[1];
                    $eof = unpack('P', substr($buf, $pos + 40, 8))[1];
                    $attrs = unpack('V', substr($buf, $pos + 56, 4))[1];
                    $nameLen = unpack('V', substr($buf, $pos + 60, 4))[1];
                    $entryName = $nameLen > 0 ? $this->fromUtf16le(substr($buf, $pos + 68, $nameLen)) : '';
                    if ($entryName !== '' && $entryName !== '.' && $entryName !== '..') {
                        $isDir = ($attrs & 0x10) !== 0;
                        $out[] = [
                            'name' => $entryName,
                            'isDir' => $isDir,
                            'size' => $isDir ? 0 : $eof,
                            'modified' => self::unixTime($lastWrite),
                            'created' => self::unixTime($creation),
                            'attributes' => $attrs,
                        ];
                    }
                    if ($next === 0) {
                        break;
                    }
                    $pos += $next;
                }
            }
        } finally {
            $this->closeHandle($fileId);
        }
        return $out;
    }

    public function stat(string $path): ?array
    {
        $name = $this->smbName($path);
        try {
            [$fileId, $info] = $this->create($name, 0x80, 1, 0, 7, 0);
        } catch (\Throwable) {
            try {
                // Directory or stricter server that requires the directory option.
                [$fileId, $info] = $this->create($name, 0x80, 1, 0x1, 7, 0x10);
            } catch (\Throwable) {
                return null;
            }
        }
        $isDir = ($info['attributes'] & 0x10) !== 0;
        $res = [
            'name' => basename(str_replace('\\', '/', $name)),
            'isDir' => $isDir,
            'size' => $isDir ? 0 : (int) $info['eof'],
            'modified' => self::unixTime((int) $info['lastWrite']),
            'created' => self::unixTime((int) $info['creation']),
            'attributes' => (int) $info['attributes'],
        ];
        try {
            $this->closeHandle($fileId);
        } catch (\Throwable) {
        }
        return $res;
    }

    /** Read a byte range of a file and emit chunks. */
    public function readRange(string $path, int $start, int $length, callable $emit): void
    {
        if ($length <= 0) {
            return;
        }
        $name = $this->smbName($path);
        [$fileId] = $this->create($name, 0x1 | 0x80 | 0x100000, 1, 0x40, 7, 0);
        try {
            $offset = $start;
            $remaining = $length;
            while ($remaining > 0) {
                $want = min($remaining, $this->maxRead);
                $body = pack('v', 49)
                    . chr(0x50)
                    . chr(0)
                    . pack('V', $want)
                    . pack('P', $offset)
                    . $fileId
                    . pack('V', 0)
                    . pack('V', 0)
                    . pack('V', 0)
                    . pack('vv', 0, 0)
                    . "\0";
                $resp = $this->sendRecv(self::CMD_READ, $body, true);
                if ($resp['status'] === 0xC0000011) { // STATUS_END_OF_FILE
                    break;
                }
                self::checkStatus($resp, 'read');
                $b = $resp['body'];
                $dataOff = ord($b[2]);
                $dataLen = unpack('V', substr($b, 4, 4))[1];
                if ($dataLen === 0) {
                    break;
                }
                $chunk = substr($resp['msg'], $dataOff, $dataLen);
                $emit($chunk);
                $got = strlen($chunk);
                $offset += $got;
                $remaining -= $got;
                if ($got < $want) {
                    break;
                }
            }
        } finally {
            $this->closeHandle($fileId);
        }
    }

    public function writeAll(string $path, string $sourceFile): void
    {
        $name = $this->smbName($path);
        [$fileId] = $this->create($name, 0x2 | 0x4 | 0x100 | 0x100000, 5, 0x40, 7, 0x80);
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            $this->closeHandle($fileId);
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            $offset = 0;
            while (!feof($fh)) {
                $chunk = fread($fh, $this->maxWrite);
                if ($chunk === false) {
                    break;
                }
                if ($chunk === '') {
                    continue;
                }
                $len = strlen($chunk);
                $body = pack('v', 49)
                    . pack('v', 64 + 48)
                    . pack('V', $len)
                    . pack('P', $offset)
                    . $fileId
                    . pack('V', 0)
                    . pack('V', 0)
                    . pack('vv', 0, 0)
                    . pack('V', 0)
                    . $chunk;
                $resp = $this->sendRecv(self::CMD_WRITE, $body, true);
                self::checkStatus($resp, 'write');
                $offset += $len;
            }
        } finally {
            @fclose($fh);
            $this->closeHandle($fileId);
        }
    }

    public function mkdir(string $path): void
    {
        $name = $this->smbName($path);
        if ($name === '') {
            return;
        }
        try {
            [$fileId] = $this->create($name, 0x80 | 0x100000, 2, 0x1, 7, 0x10);
            $this->closeHandle($fileId);
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), '0xC0000035') || str_contains($e->getMessage(), '0xC0000034')) {
                // OBJECT_NAME_COLLISION / existing path
                $st = $this->stat($path);
                if ($st !== null && $st['isDir']) {
                    return;
                }
            }
            throw $e;
        }
    }

    public function mkdirAll(string $path): void
    {
        $name = $this->smbName($path);
        if ($name === '') {
            return;
        }
        $parts = explode('\\', $name);
        $cur = '';
        foreach ($parts as $p) {
            if ($p === '') {
                continue;
            }
            $cur = $cur === '' ? $p : $cur . '\\' . $p;
            $st = $this->stat($cur);
            if ($st !== null) {
                if (!$st['isDir']) {
                    throw new \RuntimeException('smb path component is a file: ' . $cur);
                }
                continue;
            }
            $this->mkdir($cur);
        }
    }

    public function delete(string $path, bool $isDir): void
    {
        $name = $this->smbName($path);
        if ($name === '') {
            return;
        }
        $options = 0x1000 | ($isDir ? 0x1 : 0x40);
        [$fileId] = $this->create($name, 0x10000, 1, $options, 7, 0);
        $this->closeHandle($fileId);
    }

    public function removeAll(string $path): void
    {
        $name = $this->smbName($path);
        if ($name === '') {
            return;
        }
        $st = $this->stat($name);
        if ($st === null) {
            return;
        }
        if (!$st['isDir']) {
            $this->delete($name, false);
            return;
        }
        foreach ($this->listDir($name) as $entry) {
            $child = $name . '\\' . $entry['name'];
            if ($entry['isDir']) {
                $this->removeAll($child);
            } else {
                $this->delete($child, false);
            }
        }
        $this->delete($name, true);
    }

    public function rename(string $src, string $dst): void
    {
        $srcName = $this->smbName($src);
        $dstName = $this->smbName($dst);
        $st = $this->stat($srcName);
        $opts = ($st !== null && $st['isDir']) ? 0x1 : 0x40;
        [$fileId] = $this->create($srcName, 0x10000 | 0x80 | 0x100000, 1, $opts, 7, 0);
        try {
            $dstBytes = $this->utf16le($dstName);
            $buf = chr(1) . str_repeat("\0", 7) . pack('P', 0) . pack('V', strlen($dstBytes)) . $dstBytes;
            $this->setInfo($fileId, 1, 10, $buf);
        } finally {
            $this->closeHandle($fileId);
        }
    }

    private function setInfo(string $fileId, int $infoType, int $infoClass, string $buf): void
    {
        $body = pack('v', 33)
            . chr($infoType)
            . chr($infoClass)
            . pack('V', strlen($buf))
            . pack('v', 64 + 32)
            . pack('V', 0)
            . pack('v', 0)
            . $fileId
            . $buf;
        $resp = $this->sendRecv(self::CMD_SET_INFO, $body, true);
        self::checkStatus($resp, 'set info');
    }

    public function setMtime(string $path, int $mtime): void
    {
        if ($mtime <= 0) {
            return;
        }
        $name = $this->smbName($path);
        [$fileId] = $this->create($name, 0x100 | 0x80 | 0x100000, 1, 0, 7, 0);
        try {
            $ft = $this->fileTime($mtime);
            $buf = pack('P', 0) . pack('P', $ft) . pack('P', $ft) . pack('P', $ft) . pack('V', 0x80) . pack('V', 0);
            $this->setInfo($fileId, 1, 4, $buf);
        } finally {
            $this->closeHandle($fileId);
        }
    }

    public function copyFile(string $src, string $dst): void
    {
        $srcName = $this->smbName($src);
        $dstName = $this->smbName($dst);
        $this->mkdirAll(dirname(str_replace('\\', '/', $dstName)));
        $st = $this->stat($srcName);
        [$srcId] = $this->create($srcName, 0x1 | 0x80 | 0x100000, 1, 0x40, 7, 0);
        [$dstId] = $this->create($dstName, 0x2 | 0x4 | 0x100 | 0x100000, 5, 0x40, 7, 0x80);
        try {
            $offset = 0;
            while (true) {
                $want = $this->maxRead;
                $body = pack('v', 49) . chr(0x50) . chr(0) . pack('V', $want) . pack('P', $offset) . $srcId
                    . pack('V', 0) . pack('V', 0) . pack('V', 0) . pack('vv', 0, 0) . "\0";
                $resp = $this->sendRecv(self::CMD_READ, $body, true);
                if ($resp['status'] === 0xC0000011) {
                    break;
                }
                self::checkStatus($resp, 'copy read');
                $b = $resp['body'];
                $dataOff = ord($b[2]);
                $dataLen = unpack('V', substr($b, 4, 4))[1];
                if ($dataLen === 0) {
                    break;
                }
                $chunk = substr($resp['msg'], $dataOff, $dataLen);
                $wbody = pack('v', 49) . pack('v', 64 + 48) . pack('V', strlen($chunk)) . pack('P', $offset)
                    . $dstId . pack('V', 0) . pack('V', 0) . pack('vv', 0, 0) . pack('V', 0) . $chunk;
                $wresp = $this->sendRecv(self::CMD_WRITE, $wbody, true);
                self::checkStatus($wresp, 'copy write');
                $offset += strlen($chunk);
            }
        } finally {
            try {
                $this->closeHandle($dstId);
            } catch (\Throwable) {
            }
            try {
                $this->closeHandle($srcId);
            } catch (\Throwable) {
            }
        }
        if ($st !== null && $st['modified'] > 0) {
            try {
                $this->setMtime($dstName, $st['modified']);
            } catch (\Throwable) {
            }
        }
    }

    public function copyDir(string $src, string $dst): void
    {
        $srcName = $this->smbName($src);
        $dstName = $this->smbName($dst);
        $st = $this->stat($srcName);
        $this->mkdirAll($dstName);
        foreach ($this->listDir($srcName) as $entry) {
            $s = $srcName . '\\' . $entry['name'];
            $d = $dstName . '\\' . $entry['name'];
            if ($entry['isDir']) {
                $this->copyDir($s, $d);
            } else {
                $this->copyFile($s, $d);
            }
        }
        if ($st !== null && $st['modified'] > 0) {
            try {
                $this->setMtime($dstName, $st['modified']);
            } catch (\Throwable) {
            }
        }
    }

    /** @return array{total_space:int,used_space:int,free_space:int}|null */
    public function statfs(): ?array
    {
        $handle = null;
        $closed = false;
        try {
            try {
                [$handle] = $this->create('', 0x1, 1, 0x1, 7, 0x10);
            } catch (\Throwable) {
                $handle = str_repeat("\xff", 16);
            }
            $body = pack('v', 41)
                . chr(2) // SMB2_0_INFO_FILESYSTEM
                . chr(3) // FileFsSizeInformation
                . pack('V', 32)
                . pack('v', 0)
                . pack('v', 0)
                . pack('V', 0)
                . pack('V', 0)
                . pack('V', 0)
                . $handle
                . "\0";
            $resp = $this->sendRecv(self::CMD_QUERY_INFO, $body, true);
            if ($handle !== str_repeat("\xff", 16)) {
                $this->closeHandle($handle);
                $closed = true;
            }
            self::checkStatus($resp, 'query fs info');
            $b = $resp['body'];
            $outOff = unpack('v', substr($b, 2, 2))[1];
            $outLen = unpack('V', substr($b, 4, 4))[1];
            $buf = substr($resp['msg'], $outOff, $outLen);
            if (strlen($buf) < 24) {
                return null;
            }
            $totalUnits = unpack('P', substr($buf, 0, 8))[1];
            $availUnits = unpack('P', substr($buf, 8, 8))[1];
            $sectorsPerUnit = unpack('V', substr($buf, 16, 4))[1];
            $bytesPerSector = unpack('V', substr($buf, 20, 4))[1];
            $unitBytes = $sectorsPerUnit * $bytesPerSector;
            $total = $totalUnits * $unitBytes;
            $free = $availUnits * $unitBytes;
            return ['total_space' => $total, 'used_space' => $total - $free, 'free_space' => $free];
        } catch (\Throwable) {
            if ($handle !== null && !$closed && $handle !== str_repeat("\xff", 16)) {
                try {
                    $this->closeHandle($handle);
                } catch (\Throwable) {
                }
            }
            return null;
        }
    }
}
