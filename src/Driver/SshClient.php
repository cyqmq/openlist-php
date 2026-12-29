<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * Minimal pure-PHP SSH-2 client over TCP sockets (no ext-ssh2).
 *
 * Supported: diffie-hellman-group14-sha256 / group14-sha1 key exchange,
 * aes128-ctr transport, hmac-sha2-256 / hmac-sha1, password auth and
 * RSA private key auth (PEM / unencrypted OpenSSH RSA keys), single "session"
 * channel with "sftp" subsystem. Host keys are not verified (matching the
 * upstream SFTP driver's InsecureIgnoreHostKey setting).
 */
final class SshClient
{
    private const GROUP14 = 'FFFFFFFFFFFFFFFFC90FDAA22168C234C4C6628B80DC1CD129024E088A67CC74020BBEA63B139B22514A08798E3404DDEF9519B3CD3A431B302B0A6DF25F14374FE1356D6D51C245E485B576625E7EC6F44C42E9A637ED6B0BFF5CB6F406B7EDEE386BFB5A899FA5AE9F24117C4B1FE649286651ECE45B3DC2007CB8A163BF0598DA48361C55D39A69163FA8FD24CF5F83655D23DCA3AD961C62F356208552BB9ED529077096966D670C354E4ABC9804F1746C08CA18217C32905E462E36CE3BE39E772C180E86039B2783A2EC07A28FB5C55DF06F4C52C9DE2BCBF6955817183995497CEA956AE515D2261898FA051015728E5A8AACAA68FFFFFFFFFFFFFFFF';

    /** @var resource|null */
    private $sock = null;
    private string $host;
    private int $port;
    private string $username;
    private string $password;
    private string $privateKey;
    private string $passphrase;

    private string $clientVersion = 'SSH-2.0-OpenList_PHP_1.0';
    private string $serverVersion = '';
    private string $sessionId = '';

    private int $sendSeq = 0;
    private int $recvSeq = 0;
    private ?string $sendEncKey = null;
    private ?string $sendIv = null;
    private ?string $sendMacKey = null;
    private ?string $recvEncKey = null;
    private ?string $recvIv = null;
    private ?string $recvMacKey = null;
    private string $macAlgo = 'sha256';
    private int $macLen = 32;

    private int $remoteChannel = 0;
    private int $localChannel = 0;
    private int $remoteWindow = 2 * 1024 * 1024;
    private int $localWindow = 16 * 1024 * 1024;
    private int $remoteMaxPacket = 32768;

    private ?\OpenSSLAsymmetricKey $rsaKey = null;
    private string $rsaN = '';
    private string $rsaE = '';
    private bool $serverSupportsSha256Sig = false;

    public function __construct(string $host, int $port, string $username, string $password, string $privateKey, string $passphrase)
    {
        $this->host = $host;
        $this->port = $port;
        $this->username = $username;
        $this->password = $password;
        $this->privateKey = $privateKey;
        $this->passphrase = $passphrase;
    }

    /** @return array{0:string,1:int} */
    public static function parseAddress(string $address): array
    {
        $address = trim($address);
        if (preg_match('/^\[([^\]]+)\](?::(\d+))?$/', $address, $m)) {
            return [$m[1], isset($m[2]) ? (int) $m[2] : 22];
        }
        if (substr_count($address, ':') === 1) {
            [$h, $p] = explode(':', $address, 2);
            if (ctype_digit($p)) {
                return [$h, (int) $p];
            }
        }
        return [$address, 22];
    }

    public function connect(): void
    {
        $errno = 0;
        $errstr = '';
        $sock = @fsockopen($this->host, $this->port, $errno, $errstr, 15);
        if ($sock === false) {
            throw new \RuntimeException('ssh dial ' . $this->host . ':' . $this->port . ' failed: ' . $errstr);
        }
        $this->sock = $sock;
        stream_set_timeout($this->sock, 60);
        $this->sendSeq = 0;
        $this->recvSeq = 0;
        $this->sendEncKey = $this->sendIv = $this->sendMacKey = null;
        $this->recvEncKey = $this->recvIv = $this->recvMacKey = null;
        $this->sessionId = '';
        stream_set_blocking($this->sock, true);

        fwrite($this->sock, $this->clientVersion . "\r\n");
        $this->serverVersion = $this->readVersionLine();

        $this->keyExchange();
        $this->serviceRequest('ssh-userauth');
        $this->authenticate();
        $this->openSessionChannel();
    }

    public function close(): void
    {
        if (is_resource($this->sock)) {
            @fclose($this->sock);
        }
        $this->sock = null;
    }

    private function readVersionLine(): string
    {
        for ($i = 0; $i < 50; $i++) {
            $line = fgets($this->sock, 512);
            if ($line === false) {
                throw new \RuntimeException('ssh failed to read server version');
            }
            $line = rtrim($line, "\r\n");
            if (str_starts_with($line, 'SSH-')) {
                return $line;
            }
        }
        throw new \RuntimeException('ssh server did not send an SSH identification string');
    }

    private static function readAll($sock, int $len): string
    {
        $buf = '';
        while (strlen($buf) < $len) {
            $part = fread($sock, $len - strlen($buf));
            if ($part === false || $part === '') {
                $meta = stream_get_meta_data($sock);
                throw new \RuntimeException('ssh connection closed' . (!empty($meta['timed_out']) ? ' (timeout)' : ''));
            }
            $buf .= $part;
        }
        return $buf;
    }

    // ------------------------------------------------------------------
    // SSH binary packet layer
    // ------------------------------------------------------------------

    private static function incrementIv(string $iv, int $blocks): string
    {
        if ($blocks <= 0) {
            return $iv;
        }
        $bytes = array_values(unpack('C*', $iv));
        $carry = $blocks;
        for ($i = 15; $i >= 0 && $carry > 0; $i--) {
            $sum = $bytes[$i] + ($carry & 0xff);
            $bytes[$i] = $sum & 0xff;
            $carry = ($carry >> 8) + ($sum >> 8);
        }
        return pack('C16', ...$bytes);
    }

    private function sendPacket(string $payload, bool $encrypt): void
    {
        $blockSize = $encrypt ? 16 : 8;
        $padLen = $blockSize - ((5 + strlen($payload)) % $blockSize);
        if ($padLen < 4) {
            $padLen += $blockSize;
        }
        $packetLen = 1 + strlen($payload) + $padLen;
        $plain = pack('N', $packetLen) . chr($padLen) . $payload . random_bytes($padLen);
        $seq = $this->sendSeq++;
        if ($encrypt && $this->sendEncKey !== null && $this->sendIv !== null) {
            $cipher = openssl_encrypt($plain, 'aes-128-ctr', $this->sendEncKey, OPENSSL_RAW_DATA, $this->sendIv);
            if ($cipher === false) {
                throw new \RuntimeException('ssh encrypt failed');
            }
            $this->sendIv = self::incrementIv($this->sendIv, intdiv(strlen($plain) + 15, 16));
            $mac = hash_hmac($this->macAlgo, pack('N', $seq) . $plain, (string) $this->sendMacKey, true);
            $wire = $cipher . $mac;
        } else {
            $wire = $plain;
        }
        $written = 0;
        $len = strlen($wire);
        while ($written < $len) {
            $n = @fwrite($this->sock, substr($wire, $written));
            if ($n === false || $n === 0) {
                throw new \RuntimeException('ssh write failed');
            }
            $written += $n;
        }
    }

    private function readPacket(bool $decrypt): string
    {
        $seq = $this->recvSeq++;
        if ($decrypt && $this->recvEncKey !== null && $this->recvIv !== null) {
            $first = self::readAll($this->sock, 16);
            $firstPlain = openssl_decrypt($first, 'aes-128-ctr', $this->recvEncKey, OPENSSL_RAW_DATA, $this->recvIv);
            if ($firstPlain === false) {
                throw new \RuntimeException('ssh decrypt failed');
            }
            $this->recvIv = self::incrementIv($this->recvIv, 1);
            $packetLen = unpack('N', substr($firstPlain, 0, 4))[1];
            $totalPlain = 4 + $packetLen;
            if ($packetLen < 2 || $packetLen > 1024 * 1024) {
                throw new \RuntimeException('ssh invalid packet length: ' . $packetLen);
            }
            $remainCipherLen = $totalPlain - 16;
            $remainPlain = '';
            if ($remainCipherLen > 0) {
                $remainCipher = self::readAll($this->sock, $remainCipherLen);
                $remainPlain = openssl_decrypt($remainCipher, 'aes-128-ctr', $this->recvEncKey, OPENSSL_RAW_DATA, $this->recvIv);
                if ($remainPlain === false) {
                    throw new \RuntimeException('ssh decrypt failed');
                }
                $this->recvIv = self::incrementIv($this->recvIv, intdiv($remainCipherLen + 15, 16));
            }
            $mac = self::readAll($this->sock, $this->macLen);
            $plain = $firstPlain . $remainPlain;
            $expected = hash_hmac($this->macAlgo, pack('N', $seq) . $plain, (string) $this->recvMacKey, true);
            if (!hash_equals($expected, $mac)) {
                throw new \RuntimeException('ssh MAC verification failed');
            }
        } else {
            $lenBuf = self::readAll($this->sock, 4);
            $packetLen = unpack('N', $lenBuf)[1];
            if ($packetLen < 2 || $packetLen > 1024 * 1024) {
                throw new \RuntimeException('ssh invalid packet length: ' . $packetLen);
            }
            $plain = $lenBuf . self::readAll($this->sock, $packetLen);
        }
        $padLen = ord($plain[4]);
        return substr($plain, 5, strlen($plain) - 5 - $padLen);
    }

    // ------------------------------------------------------------------
    // Wire helpers
    // ------------------------------------------------------------------

    private static function str(string $s): string
    {
        return pack('N', strlen($s)) . $s;
    }

    private static function mpintFromBin(string $bin): string
    {
        $bin = ltrim($bin, "\0");
        if ($bin === '') {
            return pack('N', 0);
        }
        if ((ord($bin[0]) & 0x80) !== 0) {
            $bin = "\0" . $bin;
        }
        return pack('N', strlen($bin)) . $bin;
    }

    private static function readString(string $data, int &$off): string
    {
        if ($off + 4 > strlen($data)) {
            throw new \RuntimeException('ssh truncated string');
        }
        $len = unpack('N', substr($data, $off, 4))[1];
        $off += 4;
        if ($off + $len > strlen($data)) {
            throw new \RuntimeException('ssh truncated string data');
        }
        $s = substr($data, $off, $len);
        $off += $len;
        return $s;
    }

    private static function requireBcMath(): void
    {
        if (!function_exists('bcpowmod')) {
            throw new \RuntimeException('bcmath PHP extension is required for SSH key exchange');
        }
    }

    private static function binToDec(string $bin): string
    {
        $bin = ltrim($bin, "\0");
        if ($bin === '') {
            return '0';
        }
        $dec = '0';
        $len = strlen($bin);
        for ($i = 0; $i < $len; $i++) {
            $dec = bcadd(bcmul($dec, '256', 0), (string) ord($bin[$i]), 0);
        }
        return $dec;
    }

    private static function decToBin(string $dec): string
    {
        $dec = ltrim($dec, '0');
        if ($dec === '') {
            return '';
        }
        $out = '';
        while ($dec !== '0' && $dec !== '') {
            $div = bcdiv($dec, '256', 0);
            $rem = bcmod($dec, '256');
            $out = chr((int) $rem) . $out;
            $dec = $div;
        }
        return $out;
    }

    private static function mpintFromDec(string $dec): string
    {
        return self::mpintFromBin(self::decToBin($dec));
    }

    private static function mpintToDec(string $mp): string
    {
        $bin = ltrim($mp, "\0");
        return $bin === '' ? '0' : self::binToDec($bin);
    }

    // ------------------------------------------------------------------
    // Key exchange
    // ------------------------------------------------------------------

    private function buildKexInit(): string
    {
        $payload = "\x14" . random_bytes(16)
            . self::str('diffie-hellman-group14-sha256,diffie-hellman-group14-sha1')
            . self::str('ssh-rsa,rsa-sha2-256')
            . self::str('aes128-ctr')
            . self::str('aes128-ctr')
            . self::str('hmac-sha2-256,hmac-sha1')
            . self::str('hmac-sha2-256,hmac-sha1')
            . self::str('none')
            . self::str('none')
            . self::str('')
            . self::str('')
            . "\x00" . pack('N', 0);
        return $payload;
    }

    /** @return array<string,array<int,string>> */
    private static function parseNameLists(string $payload): array
    {
        $off = 17;
        $lists = [];
        for ($i = 0; $i < 10; $i++) {
            $s = self::readString($payload, $off);
            $lists[] = $s === '' ? [] : explode(',', $s);
        }
        return [
            'kex' => $lists[0],
            'hostkey' => $lists[1],
            'enc_c2s' => $lists[2],
            'enc_s2c' => $lists[3],
            'mac_c2s' => $lists[4],
            'mac_s2c' => $lists[5],
            'comp_c2s' => $lists[6],
            'comp_s2c' => $lists[7],
        ];
    }

    private static function pick(array $client, array $server): ?string
    {
        foreach ($client as $c) {
            if (in_array($c, $server, true)) {
                return $c;
            }
        }
        return null;
    }

    private function keyExchange(): void
    {
        self::requireBcMath();
        $clientKexInit = $this->buildKexInit();
        $this->sendPacket($clientKexInit, false);
        $serverKexInit = $this->readPacket(false);
        if ($serverKexInit === '' || ord($serverKexInit[0]) !== 20) {
            throw new \RuntimeException('ssh expected KEXINIT');
        }
        $serverLists = self::parseNameLists($serverKexInit);
        $kexAlgo = self::pick(['diffie-hellman-group14-sha256', 'diffie-hellman-group14-sha1'], $serverLists['kex']);
        if ($kexAlgo === null) {
            throw new \RuntimeException('ssh no supported key exchange algorithm');
        }
        $enc = self::pick(['aes128-ctr'], $serverLists['enc_c2s']);
        $enc2 = self::pick(['aes128-ctr'], $serverLists['enc_s2c']);
        if ($enc === null || $enc2 === null) {
            throw new \RuntimeException('ssh server does not support aes128-ctr');
        }
        $mac = self::pick(['hmac-sha2-256', 'hmac-sha1'], $serverLists['mac_c2s']);
        $mac2 = self::pick(['hmac-sha2-256', 'hmac-sha1'], $serverLists['mac_s2c']);
        if ($mac === null || $mac2 === null) {
            throw new \RuntimeException('ssh no supported MAC algorithm');
        }
        $this->macAlgo = $mac === 'hmac-sha2-256' ? 'sha256' : 'sha1';
        $this->macLen = $this->macAlgo === 'sha256' ? 32 : 20;
        $hashAlgo = $kexAlgo === 'diffie-hellman-group14-sha256' ? 'sha256' : 'sha1';
        // If server picked a different kex/mac preference order, honour the server's algorithm choice
        // only when it is still in our supported set.
        if (in_array('hmac-sha1', $serverLists['mac_c2s'], true) && !in_array('hmac-sha2-256', $serverLists['mac_c2s'], true)) {
            $this->macAlgo = 'sha1';
            $this->macLen = 20;
        }

        $pDec = self::binToDec(hex2bin(self::GROUP14));
        $xBin = random_bytes(32);
        if (trim($xBin, "\0") === '') {
            $xBin = "\x01";
        }
        $xDec = self::binToDec($xBin);
        $eDec = bcpowmod('2', $xDec, $pDec, 0);
        $eBin = self::decToBin($eDec);
        $eMp = self::mpintFromBin($eBin);

        // SSH_MSG_KEXDH_INIT
        $this->sendPacket("\x1e" . $eMp, false);
        $reply = $this->readPacket(false);
        if ($reply === '' || ord($reply[0]) !== 31) {
            throw new \RuntimeException('ssh expected KEXDH_REPLY');
        }
        $off = 1;
        $hostKey = self::readString($reply, $off);
        $fMp = self::readString($reply, $off);
        $sig = self::readString($reply, $off);
        $fDec = self::mpintToDec($fMp);
        $kDec = bcpowmod($fDec, $xDec, $pDec, 0);
        $kBin = self::decToBin($kDec);
        $kMp = self::mpintFromBin($kBin);

        $h = hash_init($hashAlgo);
        hash_update($h, self::str($this->clientVersion));
        hash_update($h, self::str($this->serverVersion));
        hash_update($h, self::str($clientKexInit));
        hash_update($h, self::str($serverKexInit));
        hash_update($h, self::str($hostKey));
        hash_update($h, $eMp);
        hash_update($h, self::mpintFromBin(self::decToBin($fDec)));
        hash_update($h, $kMp);
        $H = hash_final($h, true);
        if ($this->sessionId === '') {
            $this->sessionId = $H;
        }

        $sid = $this->sessionId;
        $derive = static function (string $letter, int $need) use ($kMp, $H, $hashAlgo, $sid): string {
            $out = '';
            $first = true;
            while (strlen($out) < $need) {
                if ($first) {
                    $data = $kMp . $H . $letter . $sid;
                    $first = false;
                } else {
                    $data = $kMp . $H . $out;
                }
                $out .= hash($hashAlgo, $data, true);
            }
            return substr($out, 0, $need);
        };

        $ivC2S = $derive('A', 16);
        $ivS2C = $derive('B', 16);
        $keyC2S = $derive('C', 16);
        $keyS2C = $derive('D', 16);
        $macC2S = $derive('E', $this->macLen);
        $macS2C = $derive('F', $this->macLen);

        $this->sendPacket("\x15", false);
        // Send side encryption starts immediately after NEWKEYS.
        $this->sendEncKey = $keyC2S;
        $this->sendIv = $ivC2S;
        $this->sendMacKey = $macC2S;

        $newKeys = $this->readPacket(false);
        if ($newKeys === '' || ord($newKeys[0]) !== 21) {
            throw new \RuntimeException('ssh expected NEWKEYS');
        }
        $this->recvEncKey = $keyS2C;
        $this->recvIv = $ivS2C;
        $this->recvMacKey = $macS2C;
    }

    private function readPlainPacket(bool $decrypt): string
    {
        while (true) {
            $p = $this->readPacket($decrypt);
            if ($p === '') {
                continue;
            }
            $type = ord($p[0]);
            if ($type === 7) { // SSH_MSG_EXT_INFO
                $this->handleExtInfo($p);
                continue;
            }
            if ($type === 2 || $type === 4 || $type === 53) { // ignore/debug/banner
                continue;
            }
            if ($type === 80 || $type === 81) { // global request
                if ($type === 80) {
                    $this->sendPacket("\x52", true); // REQUEST_FAILURE
                }
                continue;
            }
            return $p;
        }
    }

    private function handleExtInfo(string $p): void
    {
        $off = 1;
        if ($off + 4 > strlen($p)) {
            return;
        }
        $count = unpack('N', substr($p, $off, 4))[1];
        $off += 4;
        for ($i = 0; $i < $count && $off < strlen($p); $i++) {
            $name = self::readString($p, $off);
            $val = self::readString($p, $off);
            if ($name === 'server-sig-algs' && str_contains($val, 'rsa-sha2-256')) {
                $this->serverSupportsSha256Sig = true;
            }
        }
    }

    private function serviceRequest(string $service): void
    {
        $this->sendPacket("\x05" . self::str($service), true);
        $p = $this->readPlainPacket(true);
        if (ord($p[0]) !== 6) { // SERVICE_ACCEPT
            throw new \RuntimeException('ssh service request failed');
        }
    }

    // ------------------------------------------------------------------
    // Authentication
    // ------------------------------------------------------------------

    private function authenticate(): void
    {
        if (trim($this->privateKey) !== '') {
            $this->publicKeyAuth();
        } else {
            $this->passwordAuth();
        }
    }

    private function passwordAuth(): void
    {
        $payload = "\x32" . self::str($this->username) . self::str('ssh-connection')
            . self::str('password') . "\x00" . self::str($this->password);
        $this->sendPacket($payload, true);
        $p = $this->readPlainPacket(true);
        $type = ord($p[0]);
        if ($type === 52) {
            return;
        }
        if ($type === 51) {
            throw new \RuntimeException('ssh password authentication failed');
        }
        throw new \RuntimeException('ssh unexpected auth response: ' . $type);
    }

    private function parsePrivateKey(): void
    {
        if ($this->rsaKey !== null) {
            return;
        }
        $pem = trim($this->privateKey);
        if (str_contains($pem, 'BEGIN OPENSSH PRIVATE KEY')) {
            $this->loadOpenSshKey($pem);
            return;
        }
        $key = @openssl_pkey_get_private($pem, $this->passphrase === '' ? null : $this->passphrase);
        if ($key === false) {
            $err = '';
            while ($e = openssl_error_string()) {
                $err .= $e . '; ';
            }
            throw new \RuntimeException('ssh failed to parse private key: ' . $err);
        }
        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || ($details['type'] ?? -1) !== OPENSSL_KEYTYPE_RSA) {
            throw new \RuntimeException('ssh only RSA private keys are supported');
        }
        $this->rsaKey = $key;
        $this->rsaN = (string) $details['rsa']['n'];
        $this->rsaE = (string) $details['rsa']['e'];
    }

    private function loadOpenSshKey(string $pem): void
    {
        $body = preg_replace('/-----[^-]+-----|\s+/', '', $pem);
        $raw = base64_decode((string) $body, true);
        if ($raw === false) {
            throw new \RuntimeException('ssh invalid OpenSSH private key');
        }
        $magic = "openssh-key-v1\x00";
        if (!str_starts_with($raw, $magic)) {
            throw new \RuntimeException('ssh invalid OpenSSH private key magic');
        }
        $off = strlen($magic);
        $cipher = self::readString($raw, $off);
        $kdf = self::readString($raw, $off);
        $kdfOpts = self::readString($raw, $off);
        if ($off + 4 > strlen($raw)) {
            throw new \RuntimeException('ssh malformed OpenSSH key');
        }
        $nkeys = unpack('N', substr($raw, $off, 4))[1];
        $off += 4;
        if ($nkeys !== 1) {
            throw new \RuntimeException('ssh multi-key OpenSSH files are not supported');
        }
        self::readString($raw, $off); // public key
        $privBlob = self::readString($raw, $off);
        if ($cipher !== 'none' || $kdf !== 'none') {
            throw new \RuntimeException('ssh passphrase-protected OpenSSH private keys are not supported; convert to PEM');
        }
        $poff = 0;
        $c1 = unpack('N', substr($privBlob, $poff, 4))[1];
        $poff += 4;
        $c2 = unpack('N', substr($privBlob, $poff, 4))[1];
        $poff += 4;
        if ($c1 !== $c2) {
            throw new \RuntimeException('ssh invalid OpenSSH private key check');
        }
        $keyType = self::readString($privBlob, $poff);
        if ($keyType !== 'ssh-rsa') {
            throw new \RuntimeException('ssh only ssh-rsa OpenSSH keys are supported');
        }
        $n = self::readString($privBlob, $poff);
        $e = self::readString($privBlob, $poff);
        $d = self::readString($privBlob, $poff);
        $iqmp = self::readString($privBlob, $poff);
        $p = self::readString($privBlob, $poff);
        $q = self::readString($privBlob, $poff);
        if (!function_exists('bcmod')) {
            throw new \RuntimeException('bcmath PHP extension is required for OpenSSH private keys');
        }
        $dDec = self::binToDec($d);
        $pDec = self::binToDec($p);
        $qDec = self::binToDec($q);
        $dmp1 = self::decToBin(bcmod($dDec, bcsub($pDec, '1', 0)));
        $dmq1 = self::decToBin(bcmod($dDec, bcsub($qDec, '1', 0)));
        $der = self::derSeq(
            self::derInt("\0")
            . self::derInt($n)
            . self::derInt($e)
            . self::derInt($d)
            . self::derInt($p)
            . self::derInt($q)
            . self::derInt($dmp1)
            . self::derInt($dmq1)
            . self::derInt($iqmp)
        );
        $pemOut = "-----BEGIN RSA PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END RSA PRIVATE KEY-----\n";
        $key = @openssl_pkey_get_private($pemOut);
        if ($key === false) {
            throw new \RuntimeException('ssh failed to construct RSA key from OpenSSH private key');
        }
        $details = openssl_pkey_get_details($key);
        $this->rsaKey = $key;
        $this->rsaN = (string) $details['rsa']['n'];
        $this->rsaE = (string) $details['rsa']['e'];
    }

    private static function derSeq(string $content): string
    {
        return "\x30" . self::derLen(strlen($content)) . $content;
    }

    private static function derInt(string $raw): string
    {
        $raw = ltrim($raw, "\0");
        if ($raw === '') {
            $raw = "\0";
        } elseif ((ord($raw[0]) & 0x80) !== 0) {
            $raw = "\0" . $raw;
        }
        return "\x02" . self::derLen(strlen($raw)) . $raw;
    }

    private static function derLen(int $len): string
    {
        if ($len < 0x80) {
            return chr($len);
        }
        $b = ltrim(pack('N', $len), "\0");
        return chr(0x80 | strlen($b)) . $b;
    }

    private function publicKeyAuth(): void
    {
        $this->parsePrivateKey();
        $pubBlob = self::str('ssh-rsa') . self::mpintFromBin($this->rsaE) . self::mpintFromBin($this->rsaN);
        // We need to know server-sig-algs from EXT_INFO; servers that send it do so right after NEWKEYS.
        // If we have not seen it yet, default to rsa-sha2-256 for modern servers, with a fallback to ssh-rsa
        // when the server rejects the algorithm.
        $algo = $this->serverSupportsSha256Sig ? 'rsa-sha2-256' : 'ssh-rsa';
        $ok = $this->tryPublicKeyAuth($algo, $pubBlob);
        if (!$ok) {
            $alt = $algo === 'rsa-sha2-256' ? 'ssh-rsa' : 'rsa-sha2-256';
            $ok = $this->tryPublicKeyAuth($alt, $pubBlob);
        }
        if (!$ok) {
            throw new \RuntimeException('ssh public key authentication failed');
        }
    }

    private function tryPublicKeyAuth(string $algo, string $pubBlob): bool
    {
        $unsigned = "\x32" . self::str($this->username) . self::str('ssh-connection')
            . self::str('publickey') . "\x01" . self::str($algo) . self::str($pubBlob);
        $signedData = self::str($this->sessionId) . $unsigned;
        $opensslAlgo = $algo === 'rsa-sha2-256' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;
        $sig = '';
        if (!openssl_sign($signedData, $sig, $this->rsaKey, $opensslAlgo)) {
            throw new \RuntimeException('ssh RSA signing failed');
        }
        $sigBlob = self::str($algo) . self::str($sig);
        $this->sendPacket($unsigned . self::str($sigBlob), true);
        $p = $this->readPlainPacket(true);
        $type = ord($p[0]);
        if ($type === 52) {
            return true;
        }
        if ($type === 51) {
            return false;
        }
        throw new \RuntimeException('ssh unexpected publickey auth response: ' . $type);
    }

    // ------------------------------------------------------------------
    // Session channel
    // ------------------------------------------------------------------

    private function openSessionChannel(): void
    {
        $payload = "\x5a" . self::str('session') . pack('N', $this->localChannel)
            . pack('N', $this->localWindow) . pack('N', $this->remoteMaxPacket);
        $this->sendPacket($payload, true);
        $p = $this->readPlainPacket(true);
        if (ord($p[0]) !== 91) { // CHANNEL_OPEN_CONFIRMATION
            throw new \RuntimeException('ssh failed to open session channel');
        }
        $off = 1;
        $recipient = unpack('N', substr($p, $off, 4))[1];
        $off += 4;
        $this->remoteChannel = unpack('N', substr($p, $off, 4))[1];
        $off += 4;
        $this->remoteWindow = unpack('N', substr($p, $off, 4))[1];
        $off += 4;
        $this->remoteMaxPacket = unpack('N', substr($p, $off, 4))[1];
        if ($this->remoteMaxPacket <= 0 || $this->remoteMaxPacket > 1024 * 1024) {
            $this->remoteMaxPacket = 32768;
        }
        // subsystem request
        $this->sendPacket(
            "\x62" . pack('N', $this->remoteChannel) . self::str('subsystem') . "\x01" . self::str('sftp'),
            true
        );
        while (true) {
            $p = $this->readPlainPacket(true);
            $type = ord($p[0]);
            if ($type === 99) { // CHANNEL_SUCCESS
                return;
            }
            if ($type === 100) { // CHANNEL_FAILURE
                throw new \RuntimeException('ssh failed to start sftp subsystem');
            }
            if ($type === 94) { // channel data (should not happen yet)
                continue;
            }
        }
    }

    /** Send data on the SSH channel (splits into channel data messages). */
    public function channelSend(string $data): void
    {
        $offset = 0;
        $total = strlen($data);
        while ($offset < $total) {
            while ($this->remoteWindow <= 0) {
                $this->readChannelControl();
            }
            $chunk = min($this->remoteMaxPacket, $this->remoteWindow, 32768, $total - $offset);
            if ($chunk <= 0) {
                $chunk = min(32768, $total - $offset);
            }
            $part = substr($data, $offset, $chunk);
            $this->sendPacket("\x5e" . pack('N', $this->remoteChannel) . self::str($part), true);
            $this->remoteWindow -= strlen($part);
            $offset += strlen($part);
        }
    }

    private function sendWindowAdjust(int $bytes): void
    {
        if ($bytes <= 0) {
            return;
        }
        $this->sendPacket("\x5d" . pack('N', $this->remoteChannel) . pack('N', $bytes), true);
        $this->localWindow += $bytes;
    }

    /** Read one channel data chunk (blocking). */
    public function channelRead(): string
    {
        while (true) {
            $p = $this->readPlainPacket(true);
            $type = ord($p[0]);
            if ($type === 94) { // CHANNEL_DATA
                $off = 1;
                $recipient = unpack('N', substr($p, $off, 4))[1];
                $off += 4;
                $data = self::readString($p, $off);
                if ($data !== '') {
                    $this->localWindow -= strlen($data);
                    $this->sendWindowAdjust(strlen($data));
                }
                return $data;
            }
            if ($type === 93) { // WINDOW_ADJUST
                $bytes = unpack('N', substr($p, 5, 4))[1] ?? 0;
                $this->remoteWindow += $bytes;
                continue;
            }
            if ($type === 98) { // CHANNEL_REQUEST
                // reply failure for any unexpected request
                $recipient = unpack('N', substr($p, 1, 4))[1];
                $this->sendPacket("\x64" . pack('N', $this->remoteChannel), true);
                continue;
            }
            if ($type === 96) { // CHANNEL_EOF
                throw new \RuntimeException('ssh channel EOF');
            }
            if ($type === 97) { // CHANNEL_CLOSE
                throw new \RuntimeException('ssh channel closed');
            }
            if ($type === 95) { // CHANNEL_EXTENDED_DATA
                continue;
            }
            // ignore other messages
        }
    }

    private function readChannelControl(): void
    {
        while ($this->remoteWindow <= 0) {
            $p = $this->readPlainPacket(true);
            $type = ord($p[0]);
            if ($type === 93) {
                $this->remoteWindow += unpack('N', substr($p, 5, 4))[1] ?? 0;
            } elseif ($type === 94) {
                $off = 5;
                $data = self::readString($p, $off);
                if ($data !== '') {
                    $this->localWindow -= strlen($data);
                    $this->sendWindowAdjust(strlen($data));
                }
                // Stash data? SFTP is request/response so unexpected data should not happen;
                // ignore if any.
            } elseif ($type === 96 || $type === 97) {
                throw new \RuntimeException('ssh channel closed');
            }
        }
    }
}
