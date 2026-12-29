<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * Compact OpenPGP (RFC 4880) helper used by ProtonDriveDriver.
 *
 * Supports armored binary messages, PKESK RSA session-key packets, SEIPD v1
 * symmetric messages (OpenPGP CFB / OCFB + MDC), literal data packets,
 * secret-key packets protected by passphrase S2K (SHA1/SHA256/SHA512 +
 * AES-128/192/256 CFB), detached RSA signatures (v4, SHA-256) and generation
 * of new passphrase-protected RSA key pairs.
 *
 * Signature verification is intentionally not performed by this helper.
 */
final class ProtonDriveCrypto
{
    private const B64_DOT = './ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    public static function based64DotSlash(string $bytes): string
    {
        $out = '';
        $len = strlen($bytes);
        for ($i = 0; $i < $len; $i += 3) {
            $b0 = ord($bytes[$i]);
            $b1 = $i + 1 < $len ? ord($bytes[$i + 1]) : 0;
            $b2 = $i + 2 < $len ? ord($bytes[$i + 2]) : 0;
            $n = ($b0 << 16) | ($b1 << 8) | $b2;
            $chars = intdiv($len - $i, 1);
            $out .= self::B64_DOT[($n >> 18) & 63];
            $out .= self::B64_DOT[($n >> 12) & 63];
            if ($i + 1 < $len) {
                $out .= self::B64_DOT[($n >> 6) & 63];
            }
            if ($i + 2 < $len) {
                $out .= self::B64_DOT[$n & 63];
            }
        }
        return $out;
    }

    public static function bcryptHash(string $password, string $encodedSalt): string
    {
        $salt = substr($encodedSalt, 0, 22);
        $hash = @crypt($password, '$2y$10$' . $salt);
        if (!is_string($hash) || strlen($hash) < 60) {
            // Fallback for environments where blowfish is unavailable.
            throw new \RuntimeException('bcrypt is not available');
        }
        return $hash;
    }

    public static function armorDecode(string $input): string
    {
        if (!str_contains($input, '-----BEGIN')) {
            return $input;
        }
        $lines = preg_split('/\r?\n/', $input) ?: [];
        $body = '';
        $in = false;
        foreach ($lines as $line) {
            if (str_starts_with($line, '-----BEGIN')) {
                $in = true;
                continue;
            }
            if (str_starts_with($line, '-----END')) {
                break;
            }
            if (!$in) {
                continue;
            }
            if (trim($line) === '' && $body === '') {
                continue;
            }
            $body .= trim($line);
        }
        $raw = base64_decode($body, true);
        if ($raw === false) {
            throw new \RuntimeException('invalid armored OpenPGP data');
        }
        return $raw;
    }

    public static function armorEncode(string $type, string $raw): string
    {
        return '-----BEGIN ' . $type . "-----\r\n\r\n" . chunk_split(base64_encode($raw), 64, "\r\n") . '-----END ' . $type . "-----\r\n";
    }

    /** @return array<int,array{tag:int,body:string}> */
    public static function parsePackets(string $raw): array
    {
        $packets = [];
        $len = strlen($raw);
        $off = 0;
        while ($off < $len) {
            $b = ord($raw[$off++]);
            if (($b & 0x80) === 0) {
                break;
            }
            if ($b & 0x40) {
                $tag = $b & 0x3f;
                $body = '';
                while ($off < $len) {
                    $l = ord($raw[$off++]);
                    if ($l < 192) {
                        $body .= substr($raw, $off, $l);
                        $off += $l;
                    } elseif ($l <= 223) {
                        $l2 = ord($raw[$off++]);
                        $n = (($l - 192) << 8) + $l2 + 192;
                        $body .= substr($raw, $off, $n);
                        $off += $n;
                    } elseif ($l === 255) {
                        $n = unpack('N', substr($raw, $off, 4))[1];
                        $off += 4;
                        $body .= substr($raw, $off, $n);
                        $off += $n;
                    } else {
                        $n = 1 << ($l & 0x1f);
                        $body .= substr($raw, $off, $n);
                        $off += $n;
                        if ($off >= $len) {
                            break;
                        }
                        // Partial length: continue reading next segment header.
                        continue;
                    }
                    break;
                }
            } else {
                $tag = ($b >> 2) & 0x0f;
                $ltype = $b & 0x03;
                if ($ltype === 0) {
                    $n = ord($raw[$off++]);
                    $body = substr($raw, $off, $n);
                    $off += $n;
                } elseif ($ltype === 1) {
                    $n = unpack('n', substr($raw, $off, 2))[1];
                    $off += 2;
                    $body = substr($raw, $off, $n);
                    $off += $n;
                } elseif ($ltype === 2) {
                    $n = unpack('N', substr($raw, $off, 4))[1];
                    $off += 4;
                    $body = substr($raw, $off, $n);
                    $off += $n;
                } else {
                    $body = substr($raw, $off);
                    $off = $len;
                }
            }
            $packets[] = ['tag' => $tag, 'body' => $body];
        }
        return $packets;
    }

    public static function packet(int $tag, string $body): string
    {
        $len = strlen($body);
        $h = chr(0xC0 | $tag);
        if ($len < 192) {
            $h .= chr($len);
        } elseif ($len <= 8383) {
            $n = $len - 192;
            $h .= chr(($n >> 8) + 192) . chr($n & 0xFF);
        } else {
            $h .= "\xFF" . pack('N', $len);
        }
        return $h . $body;
    }

    private static function bytesToDec(string $b): string
    {
        $n = '0';
        $len = strlen($b);
        for ($i = 0; $i < $len; $i++) {
            $n = bcadd(bcmul($n, '256', 0), (string) ord($b[$i]), 0);
        }
        return $n;
    }

    private static function decToBytes(string $dec): string
    {
        if ($dec === '0' || $dec === '') {
            return '';
        }
        $out = '';
        while (bccomp($dec, '0', 0) > 0) {
            $out = chr((int) bcmod($dec, '256', 0)) . $out;
            $dec = bcdiv($dec, '256', 0);
        }
        return $out;
    }

    private static function decToFixed(string $dec, int $len): string
    {
        $b = self::decToBytes($dec);
        if (strlen($b) < $len) {
            $b = str_repeat("\0", $len - strlen($b)) . $b;
        } elseif (strlen($b) > $len) {
            $b = substr($b, -$len);
        }
        return $b;
    }

    private static function mpiEncode(string $dec): string
    {
        $b = self::decToBytes($dec);
        if ($b === '') {
            return "\0\0";
        }
        $bits = strlen($b) * 8;
        $first = ord($b[0]);
        for ($mask = 0x80; $mask > 0 && ($first & $mask) === 0; $mask >>= 1) {
            $bits--;
        }
        return pack('n', $bits) . $b;
    }

    private static function mpiEncodeBytes(string $bytes): string
    {
        return self::mpiEncode(self::bytesToDec($bytes));
    }

    private static function mpiDecode(string $b, int &$off): string
    {
        if ($off + 2 > strlen($b)) {
            throw new \RuntimeException('truncated MPI');
        }
        $bits = unpack('n', substr($b, $off, 2))[1];
        $off += 2;
        $len = intdiv($bits + 7, 8);
        $bytes = substr($b, $off, $len);
        $off += $len;
        return self::bytesToDec($bytes);
    }

    private static function cipherName(int $algo): string
    {
        return match ($algo) {
            7 => 'aes-128-cfb',
            8 => 'aes-192-cfb',
            9 => 'aes-256-cfb',
            2 => 'des-ede3-cfb',
            default => throw new \RuntimeException('unsupported OpenPGP cipher ' . $algo),
        };
    }

    private static function cipherKeyLen(int $algo): int
    {
        return match ($algo) {
            7, 4 => 16,
            8, 2 => 24,
            9 => 32,
            3 => 16,
            default => throw new \RuntimeException('unsupported OpenPGP cipher ' . $algo),
        };
    }

    private static function cipherBlockLen(int $algo): int
    {
        return match ($algo) {
            2 => 8,
            3 => 8,
            4 => 8,
            default => 16,
        };
    }

    private static function hashAlgoName(int $algo): string
    {
        return match ($algo) {
            2 => 'sha1',
            8 => 'sha256',
            9 => 'sha384',
            10 => 'sha512',
            11 => 'sha224',
            default => 'sha256',
        };
    }

    /** @param array<int,int> $spec */
    private static function s2kDerive(string $passphrase, array $spec, int $keyLen): string
    {
        $type = $spec['type'];
        $hash = self::hashAlgoName($spec['hash']);
        $salt = $spec['salt'] ?? '';
        $count = $spec['count'] ?? 0;
        $base = match ($type) {
            0 => $passphrase,
            1 => $salt . $passphrase,
            3 => $salt . $passphrase,
            default => throw new \RuntimeException('unsupported S2K type ' . $type),
        };
        $out = '';
        $hashLen = strlen(hash($hash, '', true));
        for ($block = 0; strlen($out) < $keyLen; $block++) {
            $prefix = $block > 0 ? str_repeat("\0", $hashLen) : '';
            if ($type === 3) {
                $total = strlen($base);
                $remain = max(0, $count - strlen($prefix));
                $data = $prefix;
                while ($remain > 0) {
                    $take = min($remain, $total);
                    $data .= substr($base, 0, $take);
                    $remain -= $take;
                }
                if ($data === '') {
                    $data = $prefix . $base;
                }
            } else {
                $data = $prefix . $base;
            }
            $out .= hash($hash, $data, true);
        }
        return substr($out, 0, $keyLen);
    }

    /** @return array<string,mixed> */
    private static function parseS2k(string $b, int &$off): array
    {
        $type = ord($b[$off++]);
        $hash = ord($b[$off++]);
        $salt = '';
        $count = 0;
        if ($type === 1 || $type === 3) {
            $salt = substr($b, $off, 8);
            $off += 8;
        }
        if ($type === 3) {
            $c = ord($b[$off++]);
            $count = (16 + ($c & 15)) << (($c >> 4) + 6);
        }
        return ['type' => $type, 'hash' => $hash, 'salt' => $salt, 'count' => $count];
    }

    /** @return array{0:string,1:int} [publicBody, publicOffset] */
    private static function parsePublicKeyPart(string $body): array
    {
        if (strlen($body) < 6) {
            throw new \RuntimeException('truncated public key packet');
        }
        $version = ord($body[0]);
        if ($version !== 4 && $version !== 5) {
            throw new \RuntimeException('unsupported key version ' . $version);
        }
        $off = 5;
        $algo = ord($body[$off++]);
        if ($algo !== 1 && $algo !== 2 && $algo !== 3) {
            throw new \RuntimeException('unsupported key algorithm ' . $algo . ' (RSA only)');
        }
        self::mpiDecode($body, $off);
        self::mpiDecode($body, $off);
        return [substr($body, 0, $off), $off];
    }

    /**
     * Parse an armored private/public key into a list of key arrays.
     * @return array<int,array<string,mixed>>
     */
    public static function parseKeyArmored(string $armored, ?string $passphrase = null): array
    {
        $raw = self::armorDecode($armored);
        $packets = self::parsePackets($raw);
        $keys = [];
        foreach ($packets as $pkt) {
            $tag = $pkt['tag'];
            if ($tag !== 5 && $tag !== 7 && $tag !== 6 && $tag !== 14) {
                continue;
            }
            $body = $pkt['body'];
            $off = 0;
            if (strlen($body) < 6) {
                continue;
            }
            $version = ord($body[0]);
            if ($version !== 4 && $version !== 5) {
                continue;
            }
            $off = 1 + 4;
            $algo = ord($body[$off++]);
            if ($algo !== 1 && $algo !== 2 && $algo !== 3) {
                continue;
            }
            $n = self::mpiDecode($body, $off);
            $e = self::mpiDecode($body, $off);
            $publicBody = substr($body, 0, $off);
            $fpr = sha1("\x99" . pack('n', strlen($publicBody)) . $publicBody, true);
            $key = [
                'id' => substr($fpr, -8),
                'fpr' => bin2hex($fpr),
                'n' => $n,
                'e' => $e,
                'algo' => $algo,
                'public' => $publicBody,
                'secret' => false,
            ];
            if ($tag === 5 || $tag === 7) {
                if ($off >= strlen($body)) {
                    $keys[] = $key;
                    continue;
                }
                $usage = ord($body[$off++]);
                $secretBlock = '';
                if ($usage === 0) {
                    $secretBlock = substr($body, $off, -2);
                } else {
                    if ($off >= strlen($body)) {
                        $keys[] = $key;
                        continue;
                    }
                    $cipher = ord($body[$off++]);
                    $spec = self::parseS2k($body, $off);
                    $ivLen = self::cipherBlockLen($cipher);
                    $iv = substr($body, $off, $ivLen);
                    $off += $ivLen;
                    $enc = substr($body, $off);
                    if ($passphrase === null) {
                        $keys[] = $key;
                        continue;
                    }
                    $keyLen = self::cipherKeyLen($cipher);
                    $s2kKey = self::s2kDerive($passphrase, $spec, $keyLen);
                    $dec = @openssl_decrypt($enc, self::cipherName($cipher), $s2kKey, OPENSSL_RAW_DATA, $iv);
                    $valid = false;
                    if ($dec !== false && $usage === 254) {
                        $valid = hash_equals(substr($dec, -20), sha1(substr($dec, 0, -20), true));
                    } elseif ($dec !== false) {
                        $sum = 0;
                        $blk = substr($dec, 0, -2);
                        for ($i = 0; $i < strlen($blk); $i++) {
                            $sum = ($sum + ord($blk[$i])) & 0xFFFF;
                        }
                        $valid = $sum === unpack('n', substr($dec, -2))[1];
                    }
                    if (!$valid) {
                        try {
                            $alt = self::ocfbDecrypt($s2kKey, $enc);
                            $okAlt = false;
                            if ($usage === 254) {
                                $okAlt = hash_equals(substr($alt, -20), sha1(substr($alt, 0, -20), true));
                            } else {
                                $sum = 0;
                                $blk = substr($alt, 0, -2);
                                for ($i = 0; $i < strlen($blk); $i++) {
                                    $sum = ($sum + ord($blk[$i])) & 0xFFFF;
                                }
                                $okAlt = $sum === unpack('n', substr($alt, -2))[1];
                            }
                            if ($okAlt) {
                                $dec = $alt;
                            }
                        } catch (\Throwable) {
                        }
                    }
                    if ($dec === false) {
                        $keys[] = $key;
                        continue;
                    }
                    if ($usage === 254) {
                        $secretBlock = substr($dec, 0, -20);
                    } else {
                        $secretBlock = substr($dec, 0, -2);
                    }
                }
                $soff = 0;
                try {
                    $d = self::mpiDecode($secretBlock, $soff);
                    $p = self::mpiDecode($secretBlock, $soff);
                    $q = self::mpiDecode($secretBlock, $soff);
                    $u = self::mpiDecode($secretBlock, $soff);
                    $key['d'] = $d;
                    $key['p'] = $p;
                    $key['q'] = $q;
                    $key['u'] = $u;
                    $key['secret'] = true;
                } catch (\Throwable) {
                    $key['secret'] = false;
                }
            }
            $keys[] = $key;
        }
        return $keys;
    }

    /** @param array<int,array<string,mixed>> $keys */
    private static function pickRsaKey(array $keys, ?string $keyId = null): ?array
    {
        foreach ($keys as $k) {
            if ($keyId !== null && ($k['id'] ?? '') !== $keyId) {
                continue;
            }
            if (($k['algo'] ?? 0) === 1 && !empty($k['n']) && !empty($k['e'])) {
                return $k;
            }
        }
        return null;
    }

    /** @param array<int,array<string,mixed>> $keys */
    private static function pickSecretKey(array $keys): ?array
    {
        foreach ($keys as $k) {
            if (!empty($k['secret']) && !empty($k['d']) && !empty($k['n'])) {
                return $k;
            }
        }
        return null;
    }

    private static function ocfbEncrypt(string $key, string $plain): string
    {
        $algo = strlen($key) === 16 ? 7 : (strlen($key) === 24 ? 8 : 9);
        $cipher = self::cipherName($algo);
        $cipher = str_replace('-cfb', '-ecb', $cipher);
        $bs = 16;
        $fr = str_repeat("\0", $bs);
        $fre = openssl_encrypt($fr, $cipher, $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        $out = '';
        $p1 = substr($plain, 0, $bs);
        $p1 = str_pad($p1, $bs, "\0");
        $c1 = $p1 ^ $fre;
        $out .= $c1;
        $p2 = substr($plain, $bs, 2);
        $p2 = str_pad($p2, 2, "\0");
        $fre2 = openssl_encrypt($c1, $cipher, $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        $c2 = $p2 ^ substr($fre2, 0, 2);
        $out .= $c2;
        $fr = substr($c1 . $c2, 2, $bs);
        $fre = openssl_encrypt($fr, $cipher, $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        $rest = substr($plain, $bs + 2);
        $pos = 0;
        while ($pos < strlen($rest)) {
            $chunk = substr($rest, $pos, $bs);
            $c = $chunk ^ substr($fre, 0, strlen($chunk));
            $out .= $c;
            if (strlen($chunk) === $bs) {
                $fre = openssl_encrypt($c, $cipher, $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
            }
            $pos += strlen($chunk);
        }
        return $out;
    }

    private static function ocfbDecrypt(string $key, string $cipherText): string
    {
        $algo = strlen($key) === 16 ? 7 : (strlen($key) === 24 ? 8 : 9);
        $cipher = str_replace('-cfb', '-ecb', self::cipherName($algo));
        $bs = 16;
        if (strlen($cipherText) < $bs + 2) {
            throw new \RuntimeException('truncated OpenPGP encrypted data');
        }
        $fre = openssl_encrypt(str_repeat("\0", $bs), $cipher, $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        $c1 = substr($cipherText, 0, $bs);
        $p1 = $c1 ^ $fre;
        $fre2 = openssl_encrypt($c1, $cipher, $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        $c2 = substr($cipherText, $bs, 2);
        $p2 = $c2 ^ substr($fre2, 0, 2);
        $fr = substr($c1 . $c2, 2, $bs);
        $fre = openssl_encrypt($fr, $cipher, $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        $rest = substr($cipherText, $bs + 2);
        $out = $p1 . $p2;
        $pos = 0;
        while ($pos < strlen($rest)) {
            $chunk = substr($rest, $pos, $bs);
            $p = $chunk ^ substr($fre, 0, strlen($chunk));
            $out .= $p;
            if (strlen($chunk) === $bs) {
                $fre = openssl_encrypt($chunk, $cipher, $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
            }
            $pos += strlen($chunk);
        }
        return $out;
    }

    /** @param array<int,array<string,mixed>> $keys */
    public static function decryptSessionKey(string $rawPacket, array $keys): array
    {
        $packets = self::parsePackets(str_contains($rawPacket, '-----BEGIN') ? self::armorDecode($rawPacket) : $rawPacket);
        foreach ($packets as $pkt) {
            if ($pkt['tag'] !== 1) {
                continue;
            }
            $body = $pkt['body'];
            if (strlen($body) < 10) {
                continue;
            }
            $version = ord($body[0]);
            if ($version !== 3) {
                continue;
            }
            $keyId = substr($body, 1, 8);
            $algo = ord($body[9]);
            if ($algo !== 1 && $algo !== 2) {
                continue;
            }
            $off = 10;
            $c = self::mpiDecode($body, $off);
            $candidate = self::pickRsaKey($keys, $keyId) ?? self::pickSecretKey($keys);
            if ($candidate === null || empty($candidate['d'])) {
                continue;
            }
            $n = $candidate['n'];
            $keyBytes = strlen(self::decToBytes($n));
            $m = bcpowmod($c, $candidate['d'], $n, 0);
            $em = self::decToFixed($m, $keyBytes);
            if (strlen($em) < 12 || ord($em[0]) !== 0 || ord($em[1]) !== 2) {
                continue;
            }
            $sep = strpos($em, "\0", 2);
            if ($sep === false) {
                continue;
            }
            $payload = substr($em, $sep + 1);
            if (strlen($payload) < 3) {
                continue;
            }
            $symAlgo = ord($payload[0]);
            $sKeyLen = self::cipherKeyLen($symAlgo);
            $sKey = substr($payload, 1, $sKeyLen);
            return ['algo' => $symAlgo, 'key' => $sKey];
        }
        throw new \RuntimeException('failed to decrypt OpenPGP session key');
    }

    private static function decryptSeipdBody(string $body, string $sessionKey): string
    {
        if ($body === '') {
            throw new \RuntimeException('empty SEIPD packet');
        }
        $version = ord($body[0]);
        if ($version !== 1) {
            throw new \RuntimeException('unsupported SEIPD version ' . $version);
        }
        $plain = self::ocfbDecrypt($sessionKey, substr($body, 1));
        if (strlen($plain) < 18 + 20 + 1) {
            throw new \RuntimeException('decrypted data too short');
        }
        // Quick-check bytes
        if ($plain[16] !== $plain[14] || $plain[17] !== $plain[15]) {
            throw new \RuntimeException('bad OpenPGP prefix check');
        }
        $inner = substr($plain, 18, -20);
        $packets = self::parsePackets($inner);
        foreach ($packets as $pkt) {
            if ($pkt['tag'] === 11) {
                return self::literalData($pkt['body']);
            }
        }
        return $inner;
    }

    private static function literalData(string $body): string
    {
        if (strlen($body) < 6) {
            return '';
        }
        $format = $body[0];
        $fnLen = ord($body[1]);
        $start = 2 + $fnLen + 4;
        return substr($body, $start);
    }

    /** @param array<int,array<string,mixed>> $keys */
    public static function decryptMessage(string $message, array $keys): string
    {
        $raw = str_contains($message, '-----BEGIN') ? self::armorDecode($message) : $message;
        $packets = self::parsePackets($raw);
        $seipd = null;
        $pkeskBytes = '';
        foreach ($packets as $pkt) {
            if ($pkt['tag'] === 1) {
                $pkeskBytes .= self::packet(1, $pkt['body']);
            } elseif ($pkt['tag'] === 18) {
                $seipd = $pkt['body'];
            } elseif ($pkt['tag'] === 11 && $seipd === null) {
                return self::literalData($pkt['body']);
            }
        }
        if ($seipd === null) {
            throw new \RuntimeException('no encrypted data packet found');
        }
        $sess = self::decryptSessionKey($pkeskBytes, $keys);
        return self::decryptSeipdBody($seipd, $sess['key']);
    }

    public static function decryptSymmetricMessage(string $message, string $sessionKey): string
    {
        $raw = str_contains($message, '-----BEGIN') ? self::armorDecode($message) : $message;
        foreach (self::parsePackets($raw) as $pkt) {
            if ($pkt['tag'] === 18) {
                return self::decryptSeipdBody($pkt['body'], $sessionKey);
            }
            if ($pkt['tag'] === 9) {
                $plain = self::ocfbDecrypt($sessionKey, $pkt['body']);
                return self::literalData($plain);
            }
        }
        // Maybe raw plaintext literal packet.
        $packets = self::parsePackets($raw);
        foreach ($packets as $pkt) {
            if ($pkt['tag'] === 11) {
                return self::literalData($pkt['body']);
            }
        }
        throw new \RuntimeException('no symmetric data packet found');
    }

    private static function literalPacket(string $plain): string
    {
        return self::packet(11, 'b' . "\0" . pack('N', 0) . $plain);
    }

    private static function buildSessionData(string $plain, string $sessionKey): string
    {
        $literal = self::literalPacket($plain);
        $prefix = random_bytes(16);
        $prefix .= $prefix[14] . $prefix[15];
        $mdc = sha1($prefix . $literal . "\xD3\x14", true);
        $payload = $prefix . $literal . $mdc;
        $cipher = self::ocfbEncrypt($sessionKey, $payload);
        return self::packet(18, "\x01" . $cipher);
    }

    public static function encryptSymmetricMessage(string $plain, string $sessionKey): string
    {
        return self::buildSessionData($plain, $sessionKey);
    }

    /** @param array<string,mixed> $key */
    private static function pkcs1Encrypt(string $data, string $n, string $e): string
    {
        $k = strlen(self::decToBytes($n));
        if (strlen($data) > $k - 11) {
            throw new \RuntimeException('RSA message too long');
        }
        $psLen = $k - strlen($data) - 3;
        $ps = '';
        while (strlen($ps) < $psLen) {
            $b = random_bytes(1);
            if ($b !== "\0") {
                $ps .= $b;
            }
        }
        $em = "\x00\x02" . $ps . "\x00" . $data;
        $m = self::bytesToDec($em);
        $c = bcpowmod($m, $e, $n, 0);
        return self::decToFixed($c, $k);
    }

    /** @param array<string,mixed> $key */
    private static function makePkesk(string $sessionKey, int $symAlgo, array $key): string
    {
        $keyLen = self::cipherKeyLen($symAlgo);
        $sKey = substr($sessionKey, 0, $keyLen);
        $checksum = 0;
        for ($i = 0; $i < strlen($sKey); $i++) {
            $checksum = ($checksum + ord($sKey[$i])) & 0xFFFF;
        }
        $data = chr($symAlgo) . $sKey . pack('n', $checksum);
        $enc = self::pkcs1Encrypt($data, $key['n'], $key['e']);
        $body = "\x03" . $key['id'] . "\x01" . self::mpiEncodeBytes($enc);
        return self::packet(1, $body);
    }

    /**
     * @param array<int,array<string,mixed>> $publicKeys
     */
    public static function encryptMessageToKeys(string $plain, array $publicKeys): string
    {
        $key = self::pickRsaKey($publicKeys);
        if ($key === null) {
            throw new \RuntimeException('no RSA public key available for encryption');
        }
        $sessionKey = random_bytes(32);
        $pkesk = self::makePkesk($sessionKey, 9, $key);
        $data = self::buildSessionData($plain, $sessionKey);
        return self::armorEncode('PGP MESSAGE', $pkesk . $data);
    }

    /**
     * Build a raw PKESK packet for a session key.
     * @param array<int,array<string,mixed>> $publicKeys
     */
    public static function encryptSessionKeyPacket(string $sessionKey, array $publicKeys): string
    {
        $key = self::pickRsaKey($publicKeys);
        if ($key === null) {
            throw new \RuntimeException('no RSA public key available for session key');
        }
        return self::makePkesk($sessionKey, 9, $key);
    }

    /** @param array<string,mixed> $key */
    private static function pkcs1Sign(string $digestInfo, array $key): string
    {
        $k = strlen(self::decToBytes($key['n']));
        if ($k < strlen($digestInfo) + 11) {
            throw new \RuntimeException('RSA key too small');
        }
        $ps = str_repeat("\xFF", $k - strlen($digestInfo) - 3);
        $em = "\x00\x01" . $ps . "\x00" . $digestInfo;
        $m = self::bytesToDec($em);
        $s = bcpowmod($m, $key['d'], $key['n'], 0);
        return self::decToFixed($s, $k);
    }

    /** @param array<int,array<string,mixed>> $secretKeys */
    public static function signDetachedRaw(string $data, array $secretKeys): string
    {
        $key = self::pickSecretKey($secretKeys);
        if ($key === null) {
            throw new \RuntimeException('no RSA secret key available for signing');
        }
        $hashAlgo = 8; // SHA-256
        $pubAlgo = 1;
        $sigType = 0x00;
        $now = time();
        // Hashed subpackets: creation time (2) + issuer fingerprint (33)
        $fprBin = hex2bin($key['fpr']);
        $hashed = chr(5) . chr(2) . pack('N', $now);
        $fprSub = chr(1 + 1 + strlen($fprBin)) . chr(33) . chr(4) . $fprBin;
        $hashed .= $fprSub;
        $unhashed = chr(9) . chr(16) . $key['id'];
        $hdr = "\x04" . chr($sigType) . chr($pubAlgo) . chr($hashAlgo)
            . pack('n', strlen($hashed)) . $hashed
            . pack('n', strlen($unhashed)) . $unhashed;
        $trailer = "\x04\xFF" . pack('N', strlen($hdr));
        $digest = hash('sha256', $data . $hdr . $trailer, true);
        $prefix = hex2bin('3031300d060960864801650304020105000420');
        $sig = self::pkcs1Sign($prefix . $digest, $key);
        $body = $hdr . substr($digest, 0, 2) . self::mpiEncodeBytes($sig);
        return self::packet(2, $body);
    }

    /** @param array<int,array<string,mixed>> $secretKeys */
    public static function signDetached(string $data, array $secretKeys): string
    {
        return self::armorEncode('PGP SIGNATURE', self::signDetachedRaw($data, $secretKeys));
    }

    private static function modInverse(string $a, string $m): string
    {
        $oldR = $m;
        $r = bcmod($a, $m, 0);
        $oldS = '0';
        $s = '1';
        while (bccomp($r, '0', 0) !== 0) {
            $q = bcdiv($oldR, $r, 0);
            [$oldR, $r] = [$r, bcsub($oldR, bcmul($q, $r, 0), 0)];
            [$oldS, $s] = [$s, bcsub($oldS, bcmul($q, $s, 0), 0)];
        }
        if (bccomp($oldR, '1', 0) !== 0) {
            throw new \RuntimeException('modular inverse does not exist');
        }
        return bcmod($oldS, $m, 0) < '0' ? bcadd(bcmod($oldS, $m, 0), $m, 0) : bcmod($oldS, $m, 0);
    }

    /**
     * Generate a new RSA OpenPGP key pair protected by passphrase.
     * @return array{private:string,publicKeys:array<int,array<string,mixed>>,unlocked:array<int,array<string,mixed>>,passphrase:string}
     */
    public static function generateKeyPair(string $passphrase): array
    {
        $opts = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        $cfg = getenv('OPENSSL_CONF');
        if (!is_string($cfg) || $cfg === '' || !is_file($cfg)) {
            $cfg = '';
            foreach ([
                dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf',
                dirname(PHP_BINARY) . '/../extras/ssl/openssl.cnf',
                'C:/Program Files/Git/usr/ssl/openssl.cnf',
            ] as $candidate) {
                if (is_file($candidate)) {
                    $cfg = $candidate;
                    break;
                }
            }
        }
        $tmpCfg = null;
        if ($cfg === '') {
            $tmpCfg = tempnam(sys_get_temp_dir(), 'olssl_');
            if ($tmpCfg !== false) {
                file_put_contents($tmpCfg, "[req]\ndistinguished_name=dn\n[dn]\n");
                $cfg = $tmpCfg;
            }
        }
        if ($cfg !== '') {
            $opts['config'] = $cfg;
        }
        $res = @openssl_pkey_new($opts);
        if ($tmpCfg !== null && is_file($tmpCfg)) {
            @unlink($tmpCfg);
        }
        if ($res === false) {
            throw new \RuntimeException('failed to generate RSA key');
        }
        $details = openssl_pkey_get_details($res);
        if (!is_array($details) || !isset($details['rsa'])) {
            throw new \RuntimeException('failed to export RSA key');
        }
        $rsa = $details['rsa'];
        $n = self::bytesToDec($rsa['n']);
        $e = self::bytesToDec($rsa['e']);
        $d = self::bytesToDec($rsa['d']);
        $p = self::bytesToDec($rsa['p']);
        $q = self::bytesToDec($rsa['q']);
        $u = self::modInverse($p, $q);
        $pubBody = "\x04" . pack('N', time()) . "\x01" . self::mpiEncode($n) . self::mpiEncode($e);
        $secretMpis = self::mpiEncode($d) . self::mpiEncode($p) . self::mpiEncode($q) . self::mpiEncode($u);
        $checksum = sha1($secretMpis, true);
        $salt = random_bytes(8);
        $s2kSpec = chr(3) . chr(8) . $salt . chr(0x60);
        $specArr = ['type' => 3, 'hash' => 8, 'salt' => $salt, 'count' => (16 + (0x60 & 15)) << ((0x60 >> 4) + 6)];
        $s2kKey = self::s2kDerive($passphrase, $specArr, 32);
        $iv = random_bytes(16);
        $enc = openssl_encrypt($secretMpis . $checksum, 'aes-256-cfb', $s2kKey, OPENSSL_RAW_DATA, $iv);
        if ($enc === false) {
            throw new \RuntimeException('failed to encrypt secret key');
        }
        $secretBody = $pubBody . "\xFE" . chr(9) . $s2kSpec . $iv . $enc;
        $packet = self::packet(5, $secretBody);
        $armored = self::armorEncode('PGP PRIVATE KEY BLOCK', $packet);
        $publicKeys = self::parseKeyArmored($armored, null);
        $unlocked = self::parseKeyArmored($armored, $passphrase);
        return [
            'private' => $armored,
            'publicKeys' => $publicKeys,
            'unlocked' => $unlocked,
            'passphrase' => $passphrase,
        ];
    }

    /** Keyring helper: strip locked keys leaving usable public keys. */
    public static function publicKeys(array $keys): array
    {
        return array_values(array_filter($keys, static fn (array $k): bool => !empty($k['n']) && !empty($k['e'])));
    }

    /** Keyring helper: keep only unlocked private RSA keys. */
    public static function filterSecret(array $keys): array
    {
        return array_values(array_filter($keys, static fn (array $k): bool => !empty($k['secret']) && !empty($k['d'])));
    }
}
