<?php

declare(strict_types=1);

namespace OpenList\Protocol;

/**
 * Minimal pure-PHP SSH-2 server transport for the standalone SFTP server.
 *
 * Supported: diffie-hellman-group14-sha256 / group14-sha1 key exchange,
 * ssh-rsa host key (rsa-sha2-256 signatures for SHA-256 KEX), aes128-ctr
 * transport, hmac-sha2-256 / hmac-sha1 MACs, compression none, password and
 * publickey user authentication, a single "session" channel and the "sftp"
 * subsystem. The wire format is compatible with OpenList\Driver\SshClient.
 */
final class SshServerTransport
{
    public const SERVER_VERSION = 'SSH-2.0-OpenListSFTP_1.0';

    private const GROUP14 = 'FFFFFFFFFFFFFFFFC90FDAA22168C234C4C6628B80DC1CD129024E088A67CC74020BBEA63B139B22514A08798E3404DDEF9519B3CD3A431B302B0A6DF25F14374FE1356D6D51C245E485B576625E7EC6F44C42E9A637ED6B0BFF5CB6F406B7EDEE386BFB5A899FA5AE9F24117C4B1FE649286651ECE45B3DC2007CB8A163BF0598DA48361C55D39A69163FA8FD24CF5F83655D23DCA3AD961C62F356208552BB9ED529077096966D670C354E4ABC9804F1746C08CA18217C32905E462E36CE3BE39E772C180E86039B2783A2EC07A28FB5C55DF06F4C52C9DE2BCBF6955817183995497CEA956AE515D2261898FA051015728E5A8AACAA68FFFFFFFFFFFFFFFF';

    private const MAX_INCOMING_PACKET = 4 * 1024 * 1024;
    private const MAX_AUTH_FAILURES = 20;

    /** @var resource */
    private $sock;
    private \OpenSSLAsymmetricKey $rsaKey;
    private string $hostKeyBlob;
    /** @var callable(string,string,array<string,mixed>): ?array */
    private $authCallback;
    /** @var callable(string): string */
    private $dataCallback;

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
    private string $clientVersion = '';
    private string $sessionId = '';

    private bool $sftpStarted = false;
    private int $remoteChannel = 0;
    private int $localChannel = 0;
    private int $remoteWindow = 0;
    private int $remoteMaxPacket = 32768;
    /** @var array<int,string> */
    private array $pendingChannelData = [];

    /**
     * @param resource $sock accepted client socket
     * @param callable(string,string,array<string,mixed>): ?array $authCallback
     * @param callable(string): string $dataCallback
     */
    public function __construct($sock, string $hostKeyPem, callable $authCallback, callable $dataCallback)
    {
        if (!is_resource($sock)) {
            throw new \RuntimeException('ssh invalid socket');
        }
        $this->sock = $sock;
        $key = @openssl_pkey_get_private($hostKeyPem);
        if ($key === false) {
            throw new \RuntimeException('ssh invalid host key');
        }
        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || ($details['type'] ?? -1) !== OPENSSL_KEYTYPE_RSA) {
            throw new \RuntimeException('ssh host key must be RSA');
        }
        $this->rsaKey = $key;
        $this->hostKeyBlob = self::str('ssh-rsa')
            . self::mpintFromBin((string) $details['rsa']['e'])
            . self::mpintFromBin((string) $details['rsa']['n']);
        $this->authCallback = $authCallback;
        $this->dataCallback = $dataCallback;
    }

    public function run(): void
    {
        $this->writeAll(self::SERVER_VERSION . "\r\n");
        $this->clientVersion = $this->readClientVersionLine();
        $this->keyExchange();
        $this->serviceAndAuth();
        $this->connectionLoop();
    }

    // ------------------------------------------------------------------
    // Socket helpers
    // ------------------------------------------------------------------

    private function readClientVersionLine(): string
    {
        for ($i = 0; $i < 50; $i++) {
            $line = @fgets($this->sock, 1024);
            if ($line === false) {
                throw new \RuntimeException('ssh connection closed while reading client version');
            }
            $line = rtrim($line, "\r\n");
            if (str_starts_with($line, 'SSH-')) {
                return $line;
            }
        }
        throw new \RuntimeException('ssh client did not send an SSH identification string');
    }

    private function writeAll(string $data): void
    {
        $off = 0;
        $len = strlen($data);
        while ($off < $len) {
            $n = @fwrite($this->sock, substr($data, $off));
            if ($n === false || $n === 0) {
                throw new \RuntimeException('ssh socket write failed');
            }
            $off += $n;
        }
    }

    private function readExact(int $len): string
    {
        $buf = '';
        while (strlen($buf) < $len) {
            $part = @fread($this->sock, $len - strlen($buf));
            if ($part === false || $part === '') {
                $meta = @stream_get_meta_data($this->sock);
                if (!empty($meta['timed_out'])) {
                    throw new \RuntimeException('ssh connection timed out');
                }
                if (@feof($this->sock)) {
                    throw new \RuntimeException('ssh connection closed');
                }
                if ($part === false) {
                    throw new \RuntimeException('ssh socket read failed');
                }
                usleep(1000);
                continue;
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
        $encrypted = $encrypt && $this->sendEncKey !== null && $this->sendIv !== null;
        $blockSize = $encrypted ? 16 : 8;
        $padLen = $blockSize - ((5 + strlen($payload)) % $blockSize);
        if ($padLen < 4) {
            $padLen += $blockSize;
        }
        $packetLen = 1 + strlen($payload) + $padLen;
        $plain = pack('N', $packetLen) . chr($padLen) . $payload . random_bytes($padLen);
        $seq = $this->sendSeq++;
        if ($encrypted) {
            $cipher = openssl_encrypt($plain, 'aes-128-ctr', (string) $this->sendEncKey, OPENSSL_RAW_DATA, (string) $this->sendIv);
            if ($cipher === false) {
                throw new \RuntimeException('ssh encrypt failed');
            }
            $this->sendIv = self::incrementIv((string) $this->sendIv, intdiv(strlen($plain) + 15, 16));
            $mac = hash_hmac($this->macAlgo, pack('N', $seq) . $plain, (string) $this->sendMacKey, true);
            $wire = $cipher . $mac;
        } else {
            $wire = $plain;
        }
        $this->writeAll($wire);
    }

    private function readPacket(bool $decrypt): string
    {
        $seq = $this->recvSeq++;
        $encrypted = $decrypt && $this->recvEncKey !== null && $this->recvIv !== null;
        if ($encrypted) {
            $first = $this->readExact(16);
            $firstPlain = openssl_decrypt($first, 'aes-128-ctr', (string) $this->recvEncKey, OPENSSL_RAW_DATA, (string) $this->recvIv);
            if ($firstPlain === false) {
                throw new \RuntimeException('ssh decrypt failed');
            }
            $this->recvIv = self::incrementIv((string) $this->recvIv, 1);
            $packetLen = unpack('N', substr($firstPlain, 0, 4))[1];
            if ($packetLen < 2 || $packetLen > self::MAX_INCOMING_PACKET) {
                throw new \RuntimeException('ssh invalid packet length: ' . $packetLen);
            }
            $totalPlain = 4 + $packetLen;
            if ($totalPlain < 16 || ($totalPlain % 16) !== 0) {
                throw new \RuntimeException('ssh invalid encrypted packet size');
            }
            $remainCipherLen = $totalPlain - 16;
            $remainPlain = '';
            if ($remainCipherLen > 0) {
                $remainCipher = $this->readExact($remainCipherLen);
                $remainPlain = openssl_decrypt($remainCipher, 'aes-128-ctr', (string) $this->recvEncKey, OPENSSL_RAW_DATA, (string) $this->recvIv);
                if ($remainPlain === false) {
                    throw new \RuntimeException('ssh decrypt failed');
                }
                $this->recvIv = self::incrementIv((string) $this->recvIv, intdiv($remainCipherLen + 15, 16));
            }
            $mac = $this->readExact($this->macLen);
            $plain = $firstPlain . $remainPlain;
            $expected = hash_hmac($this->macAlgo, pack('N', $seq) . $plain, (string) $this->recvMacKey, true);
            if (!hash_equals($expected, $mac)) {
                throw new \RuntimeException('ssh MAC verification failed');
            }
        } else {
            $lenBuf = $this->readExact(4);
            $packetLen = unpack('N', $lenBuf)[1];
            if ($packetLen < 2 || $packetLen > self::MAX_INCOMING_PACKET) {
                throw new \RuntimeException('ssh invalid packet length: ' . $packetLen);
            }
            $plain = $lenBuf . $this->readExact($packetLen);
        }
        $padLen = ord($plain[4]);
        if ($padLen > strlen($plain) - 5) {
            throw new \RuntimeException('ssh invalid padding length');
        }
        return substr($plain, 5, strlen($plain) - 5 - $padLen);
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
                continue;
            }
            if ($type === 2 || $type === 4 || $type === 53) { // IGNORE / DEBUG / UNIMPLEMENTED
                continue;
            }
            if ($type === 80) { // SSH_MSG_GLOBAL_REQUEST
                $off = 1;
                self::readString($p, $off);
                $wantReply = $off < strlen($p) && ord($p[$off]) !== 0;
                if ($wantReply) {
                    $this->sendPacket("\x52", $decrypt); // SSH_MSG_REQUEST_FAILURE
                }
                continue;
            }
            if ($type === 1) { // SSH_MSG_DISCONNECT
                throw new \RuntimeException('ssh client disconnected');
            }
            return $p;
        }
    }

    // ------------------------------------------------------------------
    // Wire helpers
    // ------------------------------------------------------------------

    private static function str(string $s): string
    {
        return pack('N', strlen($s)) . $s;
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

    private static function mpintToDec(string $mp): string
    {
        $bin = ltrim($mp, "\0");
        return $bin === '' ? '0' : self::binToDec($bin);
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

    /** @param array<int,string> $preferred @param array<int,string> $available */
    private static function pick(array $preferred, array $available): ?string
    {
        foreach ($preferred as $p) {
            if (in_array($p, $available, true)) {
                return $p;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Key exchange
    // ------------------------------------------------------------------

    private function keyExchange(): void
    {
        self::requireBcMath();
        $serverKexInit = "\x14" . random_bytes(16)
            . self::str('diffie-hellman-group14-sha256,diffie-hellman-group14-sha1')
            . self::str('rsa-sha2-256,rsa-sha2-512,ssh-rsa')
            . self::str('aes128-ctr')
            . self::str('aes128-ctr')
            . self::str('hmac-sha2-256,hmac-sha1')
            . self::str('hmac-sha2-256,hmac-sha1')
            . self::str('none')
            . self::str('none')
            . self::str('')
            . self::str('')
            . "\x00" . pack('N', 0);
        $this->sendPacket($serverKexInit, false);

        $clientKexInit = '';
        for ($i = 0; $i < 10 && $clientKexInit === ''; $i++) {
            $clientKexInit = $this->readPlainPacket(false);
        }
        if ($clientKexInit === '' || ord($clientKexInit[0]) !== 20) {
            throw new \RuntimeException('ssh expected KEXINIT');
        }
        $lists = self::parseNameLists($clientKexInit);
        $kexAlgo = self::pick(['diffie-hellman-group14-sha256', 'diffie-hellman-group14-sha1'], $lists['kex']);
        if ($kexAlgo === null) {
            throw new \RuntimeException('ssh no supported key exchange algorithm');
        }
        if (self::pick(['aes128-ctr'], $lists['enc_c2s']) === null || self::pick(['aes128-ctr'], $lists['enc_s2c']) === null) {
            throw new \RuntimeException('ssh client does not support aes128-ctr');
        }
        $mac = self::pick(['hmac-sha2-256', 'hmac-sha1'], $lists['mac_c2s']);
        $mac2 = self::pick(['hmac-sha2-256', 'hmac-sha1'], $lists['mac_s2c']);
        if ($mac === null || $mac2 === null) {
            throw new \RuntimeException('ssh no supported MAC algorithm');
        }
        // Both orders are identical on the client side, so sha256 wins whenever offered.
        $this->macAlgo = ($mac === 'hmac-sha2-256' && $mac2 === 'hmac-sha2-256') ? 'sha256' : 'sha1';
        $this->macLen = $this->macAlgo === 'sha256' ? 32 : 20;
        $hashAlgo = $kexAlgo === 'diffie-hellman-group14-sha256' ? 'sha256' : 'sha1';
        $hostKeyAlgo = self::pick(['rsa-sha2-256', 'rsa-sha2-512', 'ssh-rsa'], $lists['hostkey']) ?? 'ssh-rsa';

        $init = '';
        for ($i = 0; $i < 10; $i++) {
            $init = $this->readPlainPacket(false);
            if ($init !== '' && ord($init[0]) === 30) {
                break;
            }
        }
        if ($init === '' || ord($init[0]) !== 30) {
            throw new \RuntimeException('ssh expected KEXDH_INIT');
        }
        $off = 1;
        $eMp = self::readString($init, $off);
        $pDec = self::binToDec((string) hex2bin(self::GROUP14));
        $eDec = self::mpintToDec($eMp);
        if (bccomp($eDec, '1', 0) <= 0 || bccomp($eDec, bcsub($pDec, '1', 0), 0) >= 0) {
            throw new \RuntimeException('ssh invalid client DH value');
        }
        $yBin = random_bytes(32);
        if (trim($yBin, "\0") === '') {
            $yBin = "\x01";
        }
        $yDec = self::binToDec($yBin);
        $fDec = bcpowmod('2', $yDec, $pDec, 0);
        $fBin = self::decToBin($fDec);
        $fMp = self::mpintFromBin($fBin);
        $kDec = bcpowmod($eDec, $yDec, $pDec, 0);
        $kBin = self::decToBin($kDec);
        $kMp = self::mpintFromBin($kBin);

        $h = hash_init($hashAlgo);
        hash_update($h, self::str($this->clientVersion));
        hash_update($h, self::str(self::SERVER_VERSION));
        hash_update($h, self::str($clientKexInit));
        hash_update($h, self::str($serverKexInit));
        hash_update($h, self::str($this->hostKeyBlob));
        hash_update($h, self::str($eMp));
        hash_update($h, $fMp);
        hash_update($h, $kMp);
        $H = hash_final($h, true);
        if ($this->sessionId === '') {
            $this->sessionId = $H;
        }

        if ($hostKeyAlgo === 'rsa-sha2-512') {
            $opensslAlgo = OPENSSL_ALGO_SHA512;
        } elseif ($hostKeyAlgo === 'rsa-sha2-256') {
            $opensslAlgo = OPENSSL_ALGO_SHA256;
        } else {
            $hostKeyAlgo = 'ssh-rsa';
            $opensslAlgo = OPENSSL_ALGO_SHA1;
        }
        $sigRaw = '';
        if (!openssl_sign($H, $sigRaw, $this->rsaKey, $opensslAlgo)) {
            throw new \RuntimeException('ssh host key signing failed');
        }
        $sigBlob = self::str($hostKeyAlgo) . self::str($sigRaw);
        $reply = "\x1f" . self::str($this->hostKeyBlob) . $fMp . self::str($sigBlob);
        $this->sendPacket($reply, false);

        $sid = $this->sessionId;
        $macLen = $this->macLen;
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
        $macC2S = $derive('E', $macLen);
        $macS2C = $derive('F', $macLen);

        $this->sendPacket("\x15", false); // SSH_MSG_NEWKEYS
        $this->sendEncKey = $keyS2C;
        $this->sendIv = $ivS2C;
        $this->sendMacKey = $macS2C;

        $newKeys = '';
        for ($i = 0; $i < 10; $i++) {
            $newKeys = $this->readPlainPacket(false);
            if ($newKeys !== '' && ord($newKeys[0]) === 21) {
                break;
            }
        }
        if ($newKeys === '' || ord($newKeys[0]) !== 21) {
            throw new \RuntimeException('ssh expected NEWKEYS');
        }
        $this->recvEncKey = $keyC2S;
        $this->recvIv = $ivC2S;
        $this->recvMacKey = $macC2S;

        // RFC 8308 EXT_INFO: advertise RSA SHA-2 signature support.
        $extInfo = "\x07" . pack('N', 1)
            . self::str('server-sig-algs')
            . self::str('ssh-rsa,rsa-sha2-256');
        $this->sendPacket($extInfo, true);
    }

    // ------------------------------------------------------------------
    // Service request + authentication
    // ------------------------------------------------------------------

    private function serviceAndAuth(): void
    {
        $p = $this->readPlainPacket(true);
        if ($p === '' || ord($p[0]) !== 5) {
            throw new \RuntimeException('ssh expected service request');
        }
        $off = 1;
        $service = self::readString($p, $off);
        if ($service !== 'ssh-userauth') {
            throw new \RuntimeException('ssh unsupported service: ' . $service);
        }
        $this->sendPacket("\x06" . self::str('ssh-userauth'), true);

        $failures = 0;
        while (true) {
            $p = $this->readPlainPacket(true);
            if ($p === '' || ord($p[0]) !== 50) {
                throw new \RuntimeException('ssh expected userauth request');
            }
            $off = 1;
            $username = self::readString($p, $off);
            $service = self::readString($p, $off);
            $method = self::readString($p, $off);
            $authenticated = false;
            $probeOk = false;
            $algo = '';
            $pubBlob = '';
            try {
                if ($service !== 'ssh-connection') {
                    $authenticated = false;
                } elseif ($method === 'none') {
                    $authenticated = ($this->authCallback)('none', $username, ['client_version' => $this->clientVersion]) !== null;
                } elseif ($method === 'password') {
                    $change = $off < strlen($p) ? ord($p[$off]) : 1;
                    $off++;
                    if ($change === 0 && $off + 4 <= strlen($p)) {
                        $password = self::readString($p, $off);
                        $authenticated = ($this->authCallback)('password', $username, [
                            'password' => $password,
                            'client_version' => $this->clientVersion,
                        ]) !== null;
                    }
                } elseif ($method === 'publickey') {
                    if ($off >= strlen($p)) {
                        throw new \RuntimeException('ssh truncated publickey request');
                    }
                    $hasSig = ord($p[$off]) !== 0;
                    $off++;
                    $algo = self::readString($p, $off);
                    $pubBlob = self::readString($p, $off);
                    $afterPub = $off;
                    if ($hasSig) {
                        $sigBlob = self::readString($p, $off);
                        $signedData = self::str($this->sessionId) . substr($p, 0, $afterPub);
                        $authenticated = ($this->authCallback)('publickey', $username, [
                            'algo' => $algo,
                            'pub_blob' => $pubBlob,
                            'sig_blob' => $sigBlob,
                            'signed_data' => $signedData,
                            'client_version' => $this->clientVersion,
                        ]) !== null;
                    } else {
                        $probeOk = ($this->authCallback)('publickey-probe', $username, [
                            'algo' => $algo,
                            'pub_blob' => $pubBlob,
                            'sig_blob' => '',
                            'signed_data' => '',
                            'client_version' => $this->clientVersion,
                        ]) !== null;
                    }
                }
            } catch (\Throwable) {
                $authenticated = false;
                $probeOk = false;
            }
            if ($authenticated) {
                $this->sendPacket("\x34", true); // SSH_MSG_USERAUTH_SUCCESS
                return;
            }
            if ($probeOk) {
                $this->sendPacket("\x3c" . self::str($algo) . self::str($pubBlob), true); // PK_OK
                continue;
            }
            $failures++;
            if ($failures >= self::MAX_AUTH_FAILURES) {
                throw new \RuntimeException('ssh too many authentication failures');
            }
            $this->sendPacket("\x33" . self::str('password,publickey') . "\x00", true);
        }
    }

    // ------------------------------------------------------------------
    // SSH connection protocol (session channel + sftp subsystem)
    // ------------------------------------------------------------------

    private function connectionLoop(): void
    {
        while (true) {
            while ($this->pendingChannelData !== []) {
                $chunk = array_shift($this->pendingChannelData);
                $this->pumpChannelData($chunk);
            }
            $p = $this->readPlainPacket(true);
            if ($p === '') {
                continue;
            }
            $type = ord($p[0]);
            if ($type === 90) { // SSH_MSG_CHANNEL_OPEN
                $off = 1;
                $ctype = self::readString($p, $off);
                if ($off + 12 > strlen($p)) {
                    throw new \RuntimeException('ssh truncated channel open');
                }
                $sender = unpack('N', substr($p, $off, 4))[1];
                $off += 4;
                $window = unpack('N', substr($p, $off, 4))[1];
                $off += 4;
                $maxPkt = unpack('N', substr($p, $off, 4))[1];
                if ($ctype !== 'session') {
                    $this->sendPacket(
                        "\x5c" . pack('N', $sender) . pack('N', 3) . self::str('unknown channel type') . self::str(''),
                        true
                    );
                    continue;
                }
                $this->remoteChannel = $sender;
                $this->localChannel = 0;
                $this->remoteWindow = $window;
                $this->remoteMaxPacket = ($maxPkt > 0 && $maxPkt < 32768) ? $maxPkt : 32768;
                $this->sendPacket(
                    "\x5b" . pack('N', $sender) . pack('N', $this->localChannel)
                    . pack('N', 16 * 1024 * 1024) . pack('N', 32768),
                    true
                );
                continue;
            }
            if ($type === 93) { // SSH_MSG_CHANNEL_WINDOW_ADJUST
                if (strlen($p) >= 9) {
                    $this->remoteWindow += unpack('N', substr($p, 5, 4))[1];
                }
                continue;
            }
            if ($type === 94) { // SSH_MSG_CHANNEL_DATA
                $off = 5;
                $data = self::readString($p, $off);
                if ($data === '') {
                    continue;
                }
                $this->sendPacket("\x5d" . pack('N', $this->remoteChannel) . pack('N', strlen($data)), true);
                if ($this->sftpStarted) {
                    $this->pumpChannelData($data);
                }
                continue;
            }
            if ($type === 95) { // extended data
                continue;
            }
            if ($type === 96) { // CHANNEL_EOF
                break;
            }
            if ($type === 97) { // CHANNEL_CLOSE
                $this->sendPacket("\x61" . pack('N', $this->remoteChannel), true);
                break;
            }
            if ($type === 98) { // CHANNEL_REQUEST
                $off = 1;
                if ($off + 4 > strlen($p)) {
                    continue;
                }
                $off += 4; // recipient
                $req = self::readString($p, $off);
                $wantReply = $off < strlen($p) && ord($p[$off]) !== 0;
                $off++;
                $ok = false;
                if ($req === 'subsystem') {
                    $name = self::readString($p, $off);
                    if ($name === 'sftp') {
                        $this->sftpStarted = true;
                        $ok = true;
                    }
                }
                // env / exec / pty-req / shell are rejected gracefully.
                if ($wantReply) {
                    $this->sendPacket(($ok ? "\x63" : "\x64") . pack('N', $this->remoteChannel), true);
                }
                continue;
            }
            if ($type === 1 || $type === 2 || $type === 4) {
                if ($type === 1) {
                    break;
                }
                continue;
            }
            // Ignore other connection-protocol messages.
        }
    }

    private function pumpChannelData(string $data): void
    {
        $out = ($this->dataCallback)($data);
        if ($out !== '') {
            $this->sendChannelData($out);
        }
    }

    private function sendChannelData(string $data): void
    {
        $len = strlen($data);
        $off = 0;
        $maxChunk = max(1, min($this->remoteMaxPacket > 0 ? $this->remoteMaxPacket : 32768, 32768));
        while ($off < $len) {
            while ($this->remoteWindow <= 0) {
                $p = $this->readPlainPacket(true);
                if ($p === '') {
                    continue;
                }
                $type = ord($p[0]);
                if ($type === 93) {
                    if (strlen($p) >= 9) {
                        $this->remoteWindow += unpack('N', substr($p, 5, 4))[1];
                    }
                } elseif ($type === 94) {
                    $o = 5;
                    $d = self::readString($p, $o);
                    if ($d !== '') {
                        $this->sendPacket("\x5d" . pack('N', $this->remoteChannel) . pack('N', strlen($d)), true);
                        $this->pendingChannelData[] = $d;
                    }
                } elseif ($type === 98) {
                    if (strlen($p) >= 5) {
                        $o = 5;
                        try {
                            self::readString($p, $o);
                        } catch (\Throwable) {
                        }
                        $want = $o < strlen($p) && ord($p[$o]) !== 0;
                        if ($want) {
                            $this->sendPacket("\x64" . pack('N', $this->remoteChannel), true);
                        }
                    }
                } elseif ($type === 96 || $type === 97) {
                    throw new \RuntimeException('ssh channel closed');
                } elseif ($type === 1) {
                    throw new \RuntimeException('ssh client disconnected');
                }
            }
            $chunk = min($maxChunk, $this->remoteWindow, $len - $off);
            if ($chunk <= 0) {
                $chunk = min($maxChunk, $len - $off);
            }
            $part = substr($data, $off, $chunk);
            $this->sendPacket("\x5e" . pack('N', $this->remoteChannel) . self::str($part), true);
            $this->remoteWindow -= strlen($part);
            $off += strlen($part);
        }
    }
}
