<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * Pure-PHP port of rclone backend/crypt cipher (used by drivers/crypt):
 * scrypt key derivation, EME + AES-256 filename encryption, base64/base32/
 * base32768 name encodings, obfuscation, and XSalsa20-Poly1305 secretbox
 * file encryption compatible with rclone.
 */
final class CryptCipher
{
    public const FILE_HEADER_SIZE = 32;
    public const BLOCK_DATA_SIZE = 65536;
    public const BLOCK_HEADER_SIZE = 16;
    public const BLOCK_SIZE = 65552;
    private const FILE_MAGIC = "RCLONE\x00\x00";
    private const DEFAULT_SALT = [0xA8, 0x0D, 0xF4, 0x3A, 0x8F, 0xBD, 0x03, 0x08, 0xA7, 0xCA, 0xB8, 0x3E, 0x58, 0x1F, 0x86, 0xB1];

    private string $dataKey = '';
    private string $nameKey = '';
    private string $nameTweak = '';
    /** @var 'off'|'standard'|'obfuscate' */
    private string $mode = 'off';
    private bool $dirNameEncrypt = false;
    private string $suffix = '.bin';
    /** @var 'base64'|'base32'|'base32768' */
    private string $encoding = 'base64';

    /** @var array<string,string> */
    private static array $keyCache = [];
    /** @var array<int,array{encodeA:array<int,int>,encodeB:array<int,int>,decodeMap:array<int,int>,splitter:int}>|null */
    private static ?array $b32768 = null;

    public function __construct(string $password, string $salt, string $mode, bool $dirNameEncrypt, string $encoding, string $suffix, bool $passBadBlocks = false)
    {
        $mode = strtolower($mode === '' ? 'off' : $mode);
        if (!in_array($mode, ['off', 'standard', 'obfuscate'], true)) {
            throw new \RuntimeException('unknown file name encryption mode "' . $mode . '"');
        }
        $this->mode = $mode;
        $this->dirNameEncrypt = $dirNameEncrypt;
        $encoding = strtolower($encoding === '' ? 'base64' : $encoding);
        if (!in_array($encoding, ['base64', 'base32', 'base32768'], true)) {
            throw new \RuntimeException('unknown file name encoding mode "' . $encoding . '"');
        }
        $this->encoding = $encoding;
        if (strcasecmp($suffix, 'none') === 0) {
            $this->suffix = '';
        } else {
            if ($suffix === '') {
                $suffix = '.bin';
            }
            if (!str_starts_with($suffix, '.')) {
                $suffix = '.' . $suffix;
            }
            $this->suffix = $suffix;
        }
        $this->deriveKeys($password, $salt);
        self::initBase32768();
    }

    private function deriveKeys(string $password, string $salt): void
    {
        $cacheKey = hash('sha256', $password . "\0" . $salt);
        if (isset(self::$keyCache[$cacheKey])) {
            $key = self::$keyCache[$cacheKey];
        } else {
            $key = null;
            // Cross-request cache: pure-PHP scrypt takes several seconds per
            // cold start. Cache the derived 80-byte key under the runtime data
            // directory with 0600 permissions (data/ already stores secrets).
            if ($password !== '' && ($cached = self::readDiskKey($cacheKey)) !== null) {
                $key = $cached;
            }
            if ($key === null) {
                if ($password === '') {
                    $key = str_repeat("\0", 80);
                } else {
                    $saltBytes = $salt === '' ? pack('C*', ...self::DEFAULT_SALT) : $salt;
                    $key = self::scrypt($password, $saltBytes, 16384, 8, 1, 80);
                }
                if ($password !== '') {
                    self::writeDiskKey($cacheKey, $key);
                }
            }
            self::$keyCache[$cacheKey] = $key;
        }
        $this->dataKey = substr($key, 0, 32);
        $this->nameKey = substr($key, 32, 32);
        $this->nameTweak = substr($key, 64, 16);
    }

    private static function keyCacheDir(): string
    {
        $data = getenv('OPENLIST_DATA');
        if ($data === false || $data === '') {
            $data = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'data';
        }
        return rtrim((string) $data, "/\\") . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'crypt_keys';
    }

    private static function readDiskKey(string $cacheKey): ?string
    {
        $file = self::keyCacheDir() . DIRECTORY_SEPARATOR . $cacheKey . '.key';
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || strlen($raw) !== 80) {
            return null;
        }
        return $raw;
    }

    private static function writeDiskKey(string $cacheKey, string $key): void
    {
        try {
            $dir = self::keyCacheDir();
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                return;
            }
            $file = $dir . DIRECTORY_SEPARATOR . $cacheKey . '.key';
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $key, LOCK_EX) !== false) {
                @chmod($tmp, 0600);
                if (!@rename($tmp, $file)) {
                    @unlink($tmp);
                } else {
                    @chmod($file, 0600);
                }
            }
        } catch (\Throwable) {
            // caching is best-effort
        }
    }

    // ------------------------------------------------------------------
    // scrypt
    // ------------------------------------------------------------------

    private static function scrypt(string $password, string $salt, int $n, int $r, int $p, int $dkLen): string
    {
        $blockLen = 128 * $r;
        $b = hash_pbkdf2('sha256', $password, $salt, 1, $p * $blockLen, true);
        if (strlen($b) !== $p * $blockLen) {
            // Fallback if length semantics differ: hash_pbkdf2 length is bytes when raw.
            $b = self::pbkdf2Raw($password, $salt, 1, $p * $blockLen);
        }
        $out = '';
        for ($i = 0; $i < $p; $i++) {
            $block = substr($b, $i * $blockLen, $blockLen);
            $out .= self::roMix($block, $n, $r);
        }
        return self::pbkdf2Raw($password, $out, 1, $dkLen);
    }

    private static function pbkdf2Raw(string $password, string $salt, int $iterations, int $dkLen): string
    {
        $hashLen = 32;
        $blocks = (int) ceil($dkLen / $hashLen);
        $out = '';
        for ($i = 1; $i <= $blocks; $i++) {
            $u = hash_hmac('sha256', $salt . pack('N', $i), $password, true);
            $t = $u;
            for ($j = 1; $j < $iterations; $j++) {
                $u = hash_hmac('sha256', $u, $password, true);
                $t ^= $u;
            }
            $out .= $t;
        }
        return substr($out, 0, $dkLen);
    }

    private static function roMix(string $block, int $n, int $r): string
    {
        $x = $block;
        $v = [];
        for ($i = 0; $i < $n; $i++) {
            $v[$i] = $x;
            $x = self::blockMix($x, $r);
        }
        $mask = $n - 1;
        for ($i = 0; $i < $n; $i++) {
            $j = unpack('V', substr($x, (2 * $r - 1) * 64, 4))[1] & $mask;
            $x = self::blockMix($x ^ $v[$j], $r);
        }
        return $x;
    }

    private static function blockMix(string $b, int $r): string
    {
        $count = 2 * $r;
        $x = substr($b, ($count - 1) * 64, 64);
        $y = [];
        for ($i = 0; $i < $count; $i++) {
            $x = self::salsa8($x ^ substr($b, $i * 64, 64));
            $y[$i] = $x;
        }
        $out = '';
        for ($i = 0; $i < $count; $i += 2) {
            $out .= $y[$i];
        }
        for ($i = 1; $i < $count; $i += 2) {
            $out .= $y[$i];
        }
        return $out;
    }

    private static function salsa8(string $in): string
    {
        $u = unpack('V16', $in);
        $o0 = $x0 = $u[1];
        $o1 = $x1 = $u[2];
        $o2 = $x2 = $u[3];
        $o3 = $x3 = $u[4];
        $o4 = $x4 = $u[5];
        $o5 = $x5 = $u[6];
        $o6 = $x6 = $u[7];
        $o7 = $x7 = $u[8];
        $o8 = $x8 = $u[9];
        $o9 = $x9 = $u[10];
        $o10 = $x10 = $u[11];
        $o11 = $x11 = $u[12];
        $o12 = $x12 = $u[13];
        $o13 = $x13 = $u[14];
        $o14 = $x14 = $u[15];
        $o15 = $x15 = $u[16];
        $m = 0xffffffff;
        for ($round = 0; $round < 4; $round++) {
            // column round
            $t = ($x0 + $x12) & $m; $x4 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x4 + $x0) & $m; $x8 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x8 + $x4) & $m; $x12 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x12 + $x8) & $m; $x0 ^= (($t << 18) & $m) | ($t >> 14);

            $t = ($x5 + $x1) & $m; $x9 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x9 + $x5) & $m; $x13 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x13 + $x9) & $m; $x1 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x1 + $x13) & $m; $x5 ^= (($t << 18) & $m) | ($t >> 14);

            $t = ($x10 + $x6) & $m; $x14 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x14 + $x10) & $m; $x2 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x2 + $x14) & $m; $x6 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x6 + $x2) & $m; $x10 ^= (($t << 18) & $m) | ($t >> 14);

            $t = ($x15 + $x11) & $m; $x3 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x3 + $x15) & $m; $x7 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x7 + $x3) & $m; $x11 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x11 + $x7) & $m; $x15 ^= (($t << 18) & $m) | ($t >> 14);

            // row round
            $t = ($x0 + $x3) & $m; $x1 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x1 + $x0) & $m; $x2 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x2 + $x1) & $m; $x3 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x3 + $x2) & $m; $x0 ^= (($t << 18) & $m) | ($t >> 14);

            $t = ($x5 + $x4) & $m; $x6 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x6 + $x5) & $m; $x7 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x7 + $x6) & $m; $x4 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x4 + $x7) & $m; $x5 ^= (($t << 18) & $m) | ($t >> 14);

            $t = ($x10 + $x9) & $m; $x11 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x11 + $x10) & $m; $x8 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x8 + $x11) & $m; $x9 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x9 + $x8) & $m; $x10 ^= (($t << 18) & $m) | ($t >> 14);

            $t = ($x15 + $x14) & $m; $x12 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x12 + $x15) & $m; $x13 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x13 + $x12) & $m; $x14 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x14 + $x13) & $m; $x15 ^= (($t << 18) & $m) | ($t >> 14);
        }
        return pack(
            'V16',
            ($x0 + $o0) & $m, ($x1 + $o1) & $m, ($x2 + $o2) & $m, ($x3 + $o3) & $m,
            ($x4 + $o4) & $m, ($x5 + $o5) & $m, ($x6 + $o6) & $m, ($x7 + $o7) & $m,
            ($x8 + $o8) & $m, ($x9 + $o9) & $m, ($x10 + $o10) & $m, ($x11 + $o11) & $m,
            ($x12 + $o12) & $m, ($x13 + $o13) & $m, ($x14 + $o14) & $m, ($x15 + $o15) & $m
        );
    }

    // ------------------------------------------------------------------
    // Salsa20 / HSalsa20 / secretbox
    // ------------------------------------------------------------------

    /** @param array<int,int> $in 16 words */
    private static function salsaCore(array $in, int $doubleRounds, bool $add): array
    {
        $x0 = $in[0]; $x1 = $in[1]; $x2 = $in[2]; $x3 = $in[3];
        $x4 = $in[4]; $x5 = $in[5]; $x6 = $in[6]; $x7 = $in[7];
        $x8 = $in[8]; $x9 = $in[9]; $x10 = $in[10]; $x11 = $in[11];
        $x12 = $in[12]; $x13 = $in[13]; $x14 = $in[14]; $x15 = $in[15];
        $m = 0xffffffff;
        for ($round = 0; $round < $doubleRounds; $round++) {
            $t = ($x0 + $x12) & $m; $x4 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x4 + $x0) & $m; $x8 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x8 + $x4) & $m; $x12 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x12 + $x8) & $m; $x0 ^= (($t << 18) & $m) | ($t >> 14);

            $t = ($x5 + $x1) & $m; $x9 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x9 + $x5) & $m; $x13 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x13 + $x9) & $m; $x1 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x1 + $x13) & $m; $x5 ^= (($t << 18) & $m) | ($t >> 14);

            $t = ($x10 + $x6) & $m; $x14 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x14 + $x10) & $m; $x2 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x2 + $x14) & $m; $x6 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x6 + $x2) & $m; $x10 ^= (($t << 18) & $m) | ($t >> 14);

            $t = ($x15 + $x11) & $m; $x3 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x3 + $x15) & $m; $x7 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x7 + $x3) & $m; $x11 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x11 + $x7) & $m; $x15 ^= (($t << 18) & $m) | ($t >> 14);

            $t = ($x0 + $x3) & $m; $x1 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x1 + $x0) & $m; $x2 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x2 + $x1) & $m; $x3 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x3 + $x2) & $m; $x0 ^= (($t << 18) & $m) | ($t >> 14);

            $t = ($x5 + $x4) & $m; $x6 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x6 + $x5) & $m; $x7 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x7 + $x6) & $m; $x4 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x4 + $x7) & $m; $x5 ^= (($t << 18) & $m) | ($t >> 14);

            $t = ($x10 + $x9) & $m; $x11 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x11 + $x10) & $m; $x8 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x8 + $x11) & $m; $x9 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x9 + $x8) & $m; $x10 ^= (($t << 18) & $m) | ($t >> 14);

            $t = ($x15 + $x14) & $m; $x12 ^= (($t << 7) & $m) | ($t >> 25);
            $t = ($x12 + $x15) & $m; $x13 ^= (($t << 9) & $m) | ($t >> 23);
            $t = ($x13 + $x12) & $m; $x14 ^= (($t << 13) & $m) | ($t >> 19);
            $t = ($x14 + $x13) & $m; $x15 ^= (($t << 18) & $m) | ($t >> 14);
        }
        $x = [$x0, $x1, $x2, $x3, $x4, $x5, $x6, $x7, $x8, $x9, $x10, $x11, $x12, $x13, $x14, $x15];
        if ($add) {
            for ($i = 0; $i < 16; $i++) {
                $x[$i] = ($x[$i] + $in[$i]) & $m;
            }
        }
        return $x;
    }

    private static function hsalsa20(string $key32, string $nonce16): string
    {
        $k = array_values(unpack('V8', $key32));
        $n = array_values(unpack('V4', $nonce16));
        $state = [
            0x61707865, $k[0], $k[1], $k[2], $k[3], 0x3320646e, $n[0], $n[1],
            $n[2], $n[3], 0x79622d32, $k[4], $k[5], $k[6], $k[7], 0x6b206574,
        ];
        $x = self::salsaCore($state, 10, false);
        return pack('V8', $x[0], $x[5], $x[10], $x[15], $x[6], $x[7], $x[8], $x[9]);
    }

    private static function salsa20Stream(string $key32, string $nonce8, int $counter, int $length): string
    {
        $k = array_values(unpack('V8', $key32));
        $n = array_values(unpack('V2', $nonce8));
        $out = '';
        $lo = $counter & 0xffffffff;
        $hi = intdiv($counter, 0x100000000) & 0xffffffff;
        while (strlen($out) < $length) {
            $state = [
                0x61707865, $k[0], $k[1], $k[2], $k[3], 0x3320646e, $n[0], $n[1],
                $lo, $hi, 0x79622d32, $k[4], $k[5], $k[6], $k[7], 0x6b206574,
            ];
            $x = self::salsaCore($state, 10, true);
            $out .= pack('V16', ...$x);
            $lo++;
            if ($lo > 0xffffffff) {
                $lo = 0;
                $hi++;
            }
        }
        return substr($out, 0, $length);
    }

    public static function secretboxSeal(string $message, string $nonce24, string $key32): string
    {
        $subkey = self::hsalsa20($key32, substr($nonce24, 0, 16));
        $streamNonce = substr($nonce24, 16, 8);
        $ks = self::salsa20Stream($subkey, $streamNonce, 0, 32 + strlen($message));
        $polyKey = substr($ks, 0, 32);
        $cipher = $message ^ substr($ks, 32);
        $tag = self::poly1305($cipher, $polyKey);
        return $tag . $cipher;
    }

    public static function secretboxOpen(string $box, string $nonce24, string $key32): ?string
    {
        if (strlen($box) < 16) {
            return null;
        }
        $tag = substr($box, 0, 16);
        $cipher = substr($box, 16);
        $subkey = self::hsalsa20($key32, substr($nonce24, 0, 16));
        $streamNonce = substr($nonce24, 16, 8);
        $ks = self::salsa20Stream($subkey, $streamNonce, 0, 32 + strlen($cipher));
        $polyKey = substr($ks, 0, 32);
        $expected = self::poly1305($cipher, $polyKey);
        if (!hash_equals($expected, $tag)) {
            return null;
        }
        return $cipher ^ substr($ks, 32);
    }

    public static function poly1305(string $msg, string $key16): string
    {
        $t0 = unpack('V', substr($key16, 0, 4))[1];
        $t1 = unpack('V', substr($key16, 4, 4))[1];
        $t2 = unpack('V', substr($key16, 8, 4))[1];
        $t3 = unpack('V', substr($key16, 12, 4))[1];
        $r0 = $t0 & 0x3ffffff;
        $r1 = (($t0 >> 26) | ($t1 << 6)) & 0x3ffff03;
        $r2 = (($t1 >> 20) | ($t2 << 12)) & 0x3ffc0ff;
        $r3 = (($t2 >> 14) | ($t3 << 18)) & 0x3f03fff;
        $r4 = ($t3 >> 8) & 0x00fffff;
        $s1 = $r1 * 5;
        $s2 = $r2 * 5;
        $s3 = $r3 * 5;
        $s4 = $r4 * 5;
        $h0 = $h1 = $h2 = $h3 = $h4 = 0;
        $len = strlen($msg);
        $pos = 0;
        $m26 = 0x3ffffff;
        while ($pos < $len) {
            $chunk = substr($msg, $pos, 16);
            $n = strlen($chunk);
            $block = $chunk . "\x01" . str_repeat("\0", 16 - $n);
            $w = unpack('V5', $block . "\0\0\0");
            $n0 = $w[1] & $m26;
            $n1 = (($w[1] >> 26) | ($w[2] << 6)) & $m26;
            $n2 = (($w[2] >> 20) | ($w[3] << 12)) & $m26;
            $n3 = (($w[3] >> 14) | ($w[4] << 18)) & $m26;
            $n4 = (($w[4] >> 8) | ($w[5] << 24)) & $m26;
            $h0 += $n0;
            $h1 += $n1;
            $h2 += $n2;
            $h3 += $n3;
            $h4 += $n4;
            $d0 = $h0 * $r0 + $h1 * $s4 + $h2 * $s3 + $h3 * $s2 + $h4 * $s1;
            $d1 = $h0 * $r1 + $h1 * $r0 + $h2 * $s4 + $h3 * $s3 + $h4 * $s2;
            $d2 = $h0 * $r2 + $h1 * $r1 + $h2 * $r0 + $h3 * $s4 + $h4 * $s3;
            $d3 = $h0 * $r3 + $h1 * $r2 + $h2 * $r1 + $h3 * $r0 + $h4 * $s4;
            $d4 = $h0 * $r4 + $h1 * $r3 + $h2 * $r2 + $h3 * $r1 + $h4 * $r0;
            $c = $d0 >> 26;
            $h0 = $d0 & $m26;
            $d1 += $c;
            $c = $d1 >> 26;
            $h1 = $d1 & $m26;
            $d2 += $c;
            $c = $d2 >> 26;
            $h2 = $d2 & $m26;
            $d3 += $c;
            $c = $d3 >> 26;
            $h3 = $d3 & $m26;
            $d4 += $c;
            $c = $d4 >> 26;
            $h4 = $d4 & $m26;
            $h0 += $c * 5;
            $c = $h0 >> 26;
            $h0 &= $m26;
            $h1 += $c;
            $pos += 16;
        }
        $c = $h1 >> 26;
        $h1 &= $m26;
        $h2 += $c;
        $c = $h2 >> 26;
        $h2 &= $m26;
        $h3 += $c;
        $c = $h3 >> 26;
        $h3 &= $m26;
        $h4 += $c;
        $c = $h4 >> 26;
        $h4 &= $m26;
        $h0 += $c * 5;
        $c = $h0 >> 26;
        $h0 &= $m26;
        $h1 += $c;
        $g0 = $h0 + 5;
        $c = $g0 >> 26;
        $g0 &= $m26;
        $g1 = $h1 + $c;
        $c = $g1 >> 26;
        $g1 &= $m26;
        $g2 = $h2 + $c;
        $c = $g2 >> 26;
        $g2 &= $m26;
        $g3 = $h3 + $c;
        $c = $g3 >> 26;
        $g3 &= $m26;
        $g4 = $h4 + $c - (1 << 26);
        $mask = $g4 >= 0 ? -1 : 0;
        $h0 = ($h0 & ~$mask) | ($g0 & $mask);
        $h1 = ($h1 & ~$mask) | ($g1 & $mask);
        $h2 = ($h2 & ~$mask) | ($g2 & $mask);
        $h3 = ($h3 & ~$mask) | ($g3 & $mask);
        $h4 = ($h4 & ~$mask) | ($g4 & $mask);
        $f0 = ($h0 | ($h1 << 26)) & 0xffffffff;
        $f1 = (($h1 >> 6) | ($h2 << 20)) & 0xffffffff;
        $f2 = (($h2 >> 12) | ($h3 << 14)) & 0xffffffff;
        $f3 = (($h3 >> 18) | ($h4 << 8)) & 0xffffffff;
        $s = unpack('V4', substr($key16, 16, 16));
        $f = $f0 + $s[1];
        $o0 = $f & 0xffffffff;
        $carry = $f >> 32;
        $f = $f1 + $s[2] + $carry;
        $o1 = $f & 0xffffffff;
        $carry = $f >> 32;
        $f = $f2 + $s[3] + $carry;
        $o2 = $f & 0xffffffff;
        $carry = $f >> 32;
        $f = $f3 + $s[4] + $carry;
        $o3 = $f & 0xffffffff;
        return pack('V4', $o0, $o1, $o2, $o3);
    }

    // ------------------------------------------------------------------
    // EME / AES name encryption
    // ------------------------------------------------------------------

    private static function aesBlock(string $block, string $key, bool $encrypt): string
    {
        if ($encrypt) {
            $r = openssl_encrypt($block, 'aes-256-ecb', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        } else {
            $r = openssl_decrypt($block, 'aes-256-ecb', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        }
        if ($r === false || strlen($r) !== 16) {
            throw new \RuntimeException('crypt AES operation failed');
        }
        return $r;
    }

    private static function multByTwo(string $in): string
    {
        $out = '';
        $carry = (ord($in[15]) & 0x80) ? 135 : 0;
        $prev = 0;
        for ($i = 0; $i < 16; $i++) {
            $b = ord($in[$i]);
            $v = (($b << 1) & 0xff) + ($i === 0 ? 0 : (($prev >> 7) & 1));
            if ($i === 0) {
                $v ^= $carry;
            }
            $out .= chr($v & 0xff);
            $prev = $b;
        }
        return $out;
    }

    private static function emeTransform(string $key, string $tweak, string $data, bool $encrypt): string
    {
        $len = strlen($data);
        if ($len === 0 || $len % 16 !== 0) {
            throw new \RuntimeException('crypt EME data must be a multiple of 16 bytes');
        }
        $m = intdiv($len, 16);
        if ($m > 128) {
            throw new \RuntimeException('crypt EME input too long');
        }
        $lTable = [];
        $li = self::aesBlock(str_repeat("\0", 16), $key, true);
        for ($i = 0; $i < $m; $i++) {
            $li = self::multByTwo($li);
            $lTable[$i] = $li;
        }
        $c = '';
        for ($j = 0; $j < $m; $j++) {
            $pj = substr($data, $j * 16, 16);
            $ppj = $pj ^ $lTable[$j];
            $c .= self::aesBlock($ppj, $key, $encrypt);
        }
        $mp = substr($c, 0, 16) ^ $tweak;
        for ($j = 1; $j < $m; $j++) {
            $mp ^= substr($c, $j * 16, 16);
        }
        $mc = self::aesBlock($mp, $key, $encrypt);
        $mm = $mp ^ $mc;
        for ($j = 1; $j < $m; $j++) {
            $mm = self::multByTwo($mm);
            $cccj = substr($c, $j * 16, 16) ^ $mm;
            $c = substr_replace($c, $cccj, $j * 16, 16);
        }
        $ccc1 = $mc ^ $tweak;
        for ($j = 1; $j < $m; $j++) {
            $ccc1 ^= substr($c, $j * 16, 16);
        }
        $c = substr_replace($c, $ccc1, 0, 16);
        $out = '';
        for ($j = 0; $j < $m; $j++) {
            $cj = self::aesBlock(substr($c, $j * 16, 16), $key, $encrypt) ^ $lTable[$j];
            $out .= $cj;
        }
        return $out;
    }

    private static function pkcs7Pad(string $data, int $blockSize): string
    {
        $pad = $blockSize - (strlen($data) % $blockSize);
        if ($pad === 0) {
            $pad = $blockSize;
        }
        return $data . str_repeat(chr($pad), $pad);
    }

    private static function pkcs7Unpad(string $data, int $blockSize): string
    {
        $len = strlen($data);
        if ($len === 0 || $len % $blockSize !== 0) {
            throw new \RuntimeException('crypt bad PKCS7 length');
        }
        $pad = ord($data[$len - 1]);
        if ($pad < 1 || $pad > $blockSize || $pad > $len) {
            throw new \RuntimeException('crypt bad PKCS7 padding');
        }
        for ($i = $len - $pad; $i < $len; $i++) {
            if (ord($data[$i]) !== $pad) {
                throw new \RuntimeException('crypt bad PKCS7 padding');
            }
        }
        return substr($data, 0, $len - $pad);
    }

    // ------------------------------------------------------------------
    // Filename encodings
    // ------------------------------------------------------------------

    private static function b64urlEncode(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $s): string
    {
        $s = strtr($s, '-_', '+/');
        $pad = (4 - (strlen($s) % 4)) % 4;
        $r = base64_decode($s . str_repeat('=', $pad), true);
        if ($r === false) {
            throw new \RuntimeException('crypt bad base64 filename encoding');
        }
        return $r;
    }

    private static function base32hexEncode(string $src): string
    {
        $alphabet = '0123456789abcdefghijklmnopqrstuv';
        $out = '';
        $bits = 0;
        $value = 0;
        $len = strlen($src);
        for ($i = 0; $i < $len; $i++) {
            $value = ($value << 8) | ord($src[$i]);
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $out .= $alphabet[($value >> $bits) & 0x1f];
            }
        }
        if ($bits > 0) {
            $out .= $alphabet[($value << (5 - $bits)) & 0x1f];
        }
        return $out;
    }

    private static function base32hexDecode(string $s): string
    {
        if (str_ends_with($s, '=')) {
            throw new \RuntimeException('bad base32 filename encoding');
        }
        $s = strtoupper($s);
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUV';
        $map = array_flip(str_split($alphabet));
        $out = '';
        $bits = 0;
        $value = 0;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $ch = $s[$i];
            if (!isset($map[$ch])) {
                throw new \RuntimeException('bad base32 filename encoding');
            }
            $value = ($value << 5) | $map[$ch];
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($value >> $bits) & 0xff);
            }
        }
        return $out;
    }

    private static function cpToUtf8(int $cp): string
    {
        if ($cp <= 0x7F) {
            return chr($cp);
        }
        if ($cp <= 0x7FF) {
            return chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F));
        }
        return chr(0xE0 | ($cp >> 12)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
    }

    private static function utf8ToCps(string $s): array
    {
        $cps = [];
        $len = strlen($s);
        $i = 0;
        while ($i < $len) {
            $b = ord($s[$i]);
            if ($b < 0x80) {
                $cps[] = $b;
                $i++;
            } elseif (($b & 0xE0) === 0xC0 && $i + 1 < $len) {
                $cps[] = (($b & 0x1F) << 6) | (ord($s[$i + 1]) & 0x3F);
                $i += 2;
            } elseif (($b & 0xF0) === 0xE0 && $i + 2 < $len) {
                $cps[] = (($b & 0x0F) << 12) | ((ord($s[$i + 1]) & 0x3F) << 6) | (ord($s[$i + 2]) & 0x3F);
                $i += 3;
            } elseif (($b & 0xF8) === 0xF0 && $i + 3 < $len) {
                $cps[] = (($b & 0x07) << 18) | ((ord($s[$i + 1]) & 0x3F) << 12) | ((ord($s[$i + 2]) & 0x3F) << 6) | (ord($s[$i + 3]) & 0x3F);
                $i += 4;
            } else {
                $cps[] = 0xFFFD;
                $i++;
            }
        }
        return $cps;
    }

    private static function initBase32768(): void
    {
        if (self::$b32768 !== null) {
            return;
        }
        $chars = preg_split('//u', CryptBase32768Data::SAFE_ALPHABET, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars)) {
            $chars = [];
        }
        $cps = [];
        foreach ($chars as $ch) {
            $cps[] = mb_ord($ch, 'UTF-8');
        }
        sort($cps, SORT_NUMERIC);
        $encodeA = array_slice($cps, 4);
        $encodeB = array_slice($cps, 0, 4);
        $splitter = $encodeA[0] ?? 0;
        $decodeMap = [];
        foreach ($encodeA as $i => $cp) {
            $decodeMap[$cp >> 5] = $i << 5;
        }
        foreach ($encodeB as $i => $cp) {
            $decodeMap[$cp >> 5] = $i << 5;
        }
        self::$b32768 = ['encodeA' => $encodeA, 'encodeB' => $encodeB, 'decodeMap' => $decodeMap, 'splitter' => $splitter];
    }

    private static function encode15(int $src): int
    {
        $t = self::$b32768;
        $src &= 0x7FFF;
        return $t['encodeA'][$src >> 5] | ($src & 31);
    }

    private static function encode7(int $src): int
    {
        $t = self::$b32768;
        $src &= 0x7F;
        return $t['encodeB'][$src >> 5] | ($src & 31);
    }

    private static function base32768Encode(string $src): string
    {
        $units = [];
        $left = 0;
        $leftn = 0;
        $i = 0;
        $len = strlen($src);
        while ($i < $len) {
            $chunk = ($left << (15 - $leftn)) & 0x7FFF;
            $chunk |= (ord($src[$i]) << (7 - $leftn)) & 0x7FFF;
            if ($leftn < 7 && $i + 1 < $len) {
                $chunk |= ord($src[$i + 1]) >> (1 + $leftn);
                $left = ord($src[$i + 1]) & ((1 << (1 + $leftn)) - 1);
                $leftn++;
                $i += 2;
            } else {
                $chunk |= (1 << (7 - $leftn)) - 1;
                $left = 0;
                $leftn = 0;
                $i += 1;
            }
            $units[] = self::encode15($chunk & 0x7FFF);
        }
        if ($leftn > 0) {
            $left = ($left << (7 - $leftn)) & 0xFF;
            $left |= (1 << (7 - $leftn)) - 1;
            $units[] = self::encode7($left);
        }
        $out = '';
        foreach ($units as $u) {
            $out .= self::cpToUtf8($u);
        }
        return $out;
    }

    private static function base32768Decode(string $s): string
    {
        $t = self::$b32768;
        $s = str_replace(["\r", "\n"], '', $s);
        $units = self::utf8ToCps($s);
        $out = '';
        $left = 0;
        $leftn = 0;
        foreach ($units as $chunk) {
            $trailing = $chunk < $t['splitter'];
            $base = $t['decodeMap'][$chunk >> 5] ?? null;
            if ($base === null) {
                throw new \RuntimeException('bad base32768 filename encoding');
            }
            $d = $base | ($chunk & 31);
            if ($trailing) {
                if ($leftn > 0) {
                    $out .= chr((($left << (8 - $leftn)) | ($d >> ($leftn - 1))) & 0xFF);
                }
                return $out;
            }
            if ($leftn > 0) {
                $out .= chr((($left << (8 - $leftn)) | ($d >> (7 + $leftn))) & 0xFF);
                $out .= chr(($d >> ($leftn - 1)) & 0xFF);
                $left = $d & ((1 << ($leftn - 1)) - 1);
                $leftn--;
            } else {
                $out .= chr(($d >> 7) & 0xFF);
                $left = $d & 0x7F;
                $leftn = 7;
            }
        }
        return $out;
    }

    private function encodeName(string $bin): string
    {
        return match ($this->encoding) {
            'base32' => self::base32hexEncode($bin),
            'base32768' => self::base32768Encode($bin),
            default => self::b64urlEncode($bin),
        };
    }

    private function decodeName(string $s): string
    {
        return match ($this->encoding) {
            'base32' => self::base32hexDecode($s),
            'base32768' => self::base32768Decode($s),
            default => self::b64urlDecode($s),
        };
    }

    // ------------------------------------------------------------------
    // Name encryption
    // ------------------------------------------------------------------

    private function encryptSegment(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $padded = self::pkcs7Pad($plain, 16);
        $cipher = self::emeTransform($this->nameKey, $this->nameTweak, $padded, true);
        return $this->encodeName($cipher);
    }

    private function decryptSegment(string $cipherName): string
    {
        if ($cipherName === '') {
            return '';
        }
        $raw = $this->decodeName($cipherName);
        if (strlen($raw) % 16 !== 0) {
            throw new \RuntimeException('not a multiple of blocksize');
        }
        if (strlen($raw) === 0) {
            throw new \RuntimeException('too short after base32 decode');
        }
        if (strlen($raw) > 2048) {
            throw new \RuntimeException('too long after base32 decode');
        }
        $padded = self::emeTransform($this->nameKey, $this->nameTweak, $raw, false);
        return self::pkcs7Unpad($padded, 16);
    }

    private function obfuscateSegment(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        if (!mb_check_encoding($plain, 'UTF-8')) {
            return '!.' . $plain;
        }
        $runes = self::utf8ToCps($plain);
        $dir = 0;
        foreach ($runes as $cp) {
            $dir += $cp;
        }
        $dir = $dir % 256;
        $result = (string) $dir . '.';
        $k = array_values(unpack('C32', $this->nameKey));
        foreach ($k as $b) {
            $dir += $b;
        }
        foreach ($runes as $rune) {
            if ($rune === 33) { // '!'
                $result .= '!!';
            } elseif ($rune >= 48 && $rune <= 57) {
                $thisdir = ($dir % 9) + 1;
                $new = 48 + (($rune - 48 + $thisdir) % 10);
                $result .= chr($new);
            } elseif (($rune >= 65 && $rune <= 90) || ($rune >= 97 && $rune <= 122)) {
                $thisdir = $dir % 25 + 1;
                $pos = $rune - 65;
                if ($pos >= 26) {
                    $pos -= 6;
                }
                $pos = ($pos + $thisdir) % 52;
                if ($pos >= 26) {
                    $pos += 6;
                }
                $result .= chr(65 + $pos);
            } elseif ($rune >= 0xA0 && $rune <= 0xFF) {
                $thisdir = ($dir % 95) + 1;
                $new = 0xA0 + (($rune - 0xA0 + $thisdir) % 96);
                $result .= self::cpToUtf8($new);
            } elseif ($rune >= 0x100) {
                $thisdir = ($dir % 127) + 1;
                $base = $rune - ($rune % 256);
                $new = $base + (($rune - $base + $thisdir) % 256);
                if ($new > 0x10FFFF || ($new >= 0xD800 && $new <= 0xDFFF)) {
                    $result .= '!' . self::cpToUtf8($rune);
                } else {
                    $result .= self::cpToUtf8($new);
                }
            } else {
                $result .= self::cpToUtf8($rune);
            }
        }
        return $result;
    }

    private function deobfuscateSegment(string $cipher): string
    {
        if ($cipher === '') {
            return '';
        }
        $pos = strpos($cipher, '.');
        if ($pos === false) {
            throw new \RuntimeException('not an encrypted file');
        }
        $num = substr($cipher, 0, $pos);
        if ($num === '!') {
            return substr($cipher, $pos + 1);
        }
        if (!preg_match('/^-?\d+$/', $num)) {
            throw new \RuntimeException('not an encrypted file');
        }
        $dir = (int) $num;
        $k = array_values(unpack('C32', $this->nameKey));
        foreach ($k as $b) {
            $dir += $b;
        }
        $runes = self::utf8ToCps(substr($cipher, $pos + 1));
        $result = '';
        $inQuote = false;
        foreach ($runes as $rune) {
            if ($inQuote) {
                $result .= self::cpToUtf8($rune);
                $inQuote = false;
            } elseif ($rune === 33) {
                $inQuote = true;
            } elseif ($rune >= 48 && $rune <= 57) {
                $thisdir = ($dir % 9) + 1;
                $new = 48 + ($rune - 48) - $thisdir;
                if ($new < 48) {
                    $new += 10;
                }
                $result .= chr($new);
            } elseif (($rune >= 65 && $rune <= 90) || ($rune >= 97 && $rune <= 122)) {
                $thisdir = $dir % 25 + 1;
                $p = $rune - 65;
                if ($p >= 26) {
                    $p -= 6;
                }
                $p -= $thisdir;
                if ($p < 0) {
                    $p += 52;
                }
                if ($p >= 26) {
                    $p += 6;
                }
                $result .= chr(65 + $p);
            } elseif ($rune >= 0xA0 && $rune <= 0xFF) {
                $thisdir = ($dir % 95) + 1;
                $new = 0xA0 + $rune - 0xA0 - $thisdir;
                if ($new < 0xA0) {
                    $new += 96;
                }
                $result .= self::cpToUtf8($new);
            } elseif ($rune >= 0x100) {
                $thisdir = ($dir % 127) + 1;
                $base = $rune - ($rune % 256);
                $new = $base + ($rune - $base - $thisdir);
                if ($new < $base) {
                    $new += 256;
                }
                if ($new >= 0xD800 && $new <= 0xDFFF) {
                    $new = 0xFFFD;
                }
                $result .= self::cpToUtf8($new);
            } else {
                $result .= self::cpToUtf8($rune);
            }
        }
        return $result;
    }

    private static function splitExt(string $name): array
    {
        $dot = strrpos($name, '.');
        if ($dot === false) {
            return [$name, ''];
        }
        $ext = substr($name, $dot);
        $base = substr($name, 0, $dot);
        if ($ext !== '' && $base === '') {
            return [$ext, ''];
        }
        return [$base, $ext];
    }

    private static function versionMatch(string $name): bool
    {
        return (bool) preg_match('/-v\d{4}-\d{2}-\d{2}-\d{6}-\d{3}/', $name);
    }

    /** @return array{0:?string,1:string} [versionString|null, filename] */
    private static function versionRemove(string $name): array
    {
        [$base, $ext] = self::splitExt($name);
        if (!preg_match('/-v(\d{4})-(\d{2})-(\d{2})-(\d{6})-(\d{3})$/', $base, $m)) {
            return [null, $name];
        }
        $version = $m[0];
        $stripped = substr($base, 0, -strlen($version)) . $ext;
        if ($stripped === '') {
            return [null, $name];
        }
        return [$version, $stripped];
    }

    private static function versionAdd(string $name, string $version): string
    {
        [$base, $ext] = self::splitExt($name);
        $ver = substr($version, 2); // remove -v
        return $base . '-v' . $ver . $ext;
    }

    private function encryptFileNameInternal(string $in): string
    {
        $segments = explode('/', $in);
        $lastIdx = count($segments) - 1;
        foreach ($segments as $i => $seg) {
            if (!$this->dirNameEncrypt && $i !== $lastIdx) {
                continue;
            }
            $hasVersion = false;
            $version = null;
            if ($i === $lastIdx && self::versionMatch($seg)) {
                [$version, $stripped] = self::versionRemove($seg);
                if ($version !== null) {
                    $seg = $stripped;
                    $hasVersion = true;
                }
            }
            if ($this->mode === 'standard') {
                $seg = $this->encryptSegment($seg);
            } else {
                $seg = $this->obfuscateSegment($seg);
            }
            if ($hasVersion && $version !== null) {
                $seg = self::versionAdd($seg, $version);
            }
            $segments[$i] = $seg;
        }
        return implode('/', $segments);
    }

    private function decryptFileNameInternal(string $in): string
    {
        $segments = explode('/', $in);
        $lastIdx = count($segments) - 1;
        foreach ($segments as $i => $seg) {
            if (!$this->dirNameEncrypt && $i !== $lastIdx) {
                continue;
            }
            $hasVersion = false;
            $version = null;
            if ($i === $lastIdx && self::versionMatch($seg)) {
                [$version, $stripped] = self::versionRemove($seg);
                if ($version !== null) {
                    $seg = $stripped;
                    $hasVersion = true;
                }
            }
            if ($this->mode === 'standard') {
                $seg = $this->decryptSegment($seg);
            } else {
                $seg = $this->deobfuscateSegment($seg);
            }
            if ($hasVersion && $version !== null) {
                $seg = self::versionAdd($seg, $version);
            }
            $segments[$i] = $seg;
        }
        return implode('/', $segments);
    }

    public function encryptFileName(string $in): string
    {
        if ($this->mode === 'off') {
            return $in . $this->suffix;
        }
        return $this->encryptFileNameInternal($in) . $this->suffix;
    }

    public function encryptDirName(string $in): string
    {
        if ($this->mode === 'off' || !$this->dirNameEncrypt) {
            return $in;
        }
        return $this->encryptFileNameInternal($in);
    }

    public function decryptFileName(string $in): string
    {
        if ($this->mode === 'off') {
            $remaining = strlen($in) - strlen($this->suffix);
            if ($remaining === 0 || ($this->suffix !== '' && !str_ends_with($in, $this->suffix))) {
                throw new \RuntimeException('not an encrypted file - does not match suffix');
            }
            $decrypted = substr($in, 0, $remaining);
            if ($decrypted === '') {
                throw new \RuntimeException('not an encrypted file - does not match suffix');
            }
            if (self::versionMatch($decrypted)) {
                [, $unversioned] = self::versionRemove($decrypted);
                if ($unversioned === '') {
                    throw new \RuntimeException('not an encrypted file - does not match suffix');
                }
            }
            return $decrypted;
        }
        if ($this->suffix !== '') {
            if (!str_ends_with($in, $this->suffix)) {
                throw new \RuntimeException('not an encrypted file - does not match suffix');
            }
            $in = substr($in, 0, -strlen($this->suffix));
            if ($in === '') {
                throw new \RuntimeException('not an encrypted file - does not match suffix');
            }
        }
        return $this->decryptFileNameInternal($in);
    }

    public function decryptDirName(string $in): string
    {
        if ($this->mode === 'off' || !$this->dirNameEncrypt) {
            return $in;
        }
        return $this->decryptFileNameInternal($in);
    }

    public function encryptPath(string $path, bool $isFolder): string
    {
        if ($isFolder) {
            return $this->encryptDirName($path);
        }
        $pos = strrpos($path, '/');
        $dir = $pos === false ? '' : substr($path, 0, $pos);
        $file = $pos === false ? $path : substr($path, $pos + 1);
        return Path::join($this->encryptDirName($dir === '' ? '' : $dir), $this->encryptFileName($file));
    }

    // ------------------------------------------------------------------
    // Data encryption
    // ------------------------------------------------------------------

    public static function encryptedSize(int $size): int
    {
        $blocks = intdiv($size, self::BLOCK_DATA_SIZE);
        $residue = $size % self::BLOCK_DATA_SIZE;
        $enc = self::FILE_HEADER_SIZE + $blocks * (self::BLOCK_HEADER_SIZE + self::BLOCK_DATA_SIZE);
        if ($residue !== 0) {
            $enc += self::BLOCK_HEADER_SIZE + $residue;
        }
        return $enc;
    }

    public static function decryptedSize(int $size): int
    {
        $size -= self::FILE_HEADER_SIZE;
        if ($size < 0) {
            throw new \RuntimeException('file is too short to be encrypted');
        }
        $blocks = intdiv($size, self::BLOCK_SIZE);
        $residue = $size % self::BLOCK_SIZE;
        $dec = $blocks * self::BLOCK_DATA_SIZE;
        if ($residue !== 0) {
            $residue -= self::BLOCK_HEADER_SIZE;
            if ($residue <= 0) {
                throw new \RuntimeException('file has truncated block header');
            }
            $dec += $residue;
        }
        return $dec;
    }

    private static function nonceIncrement(string &$nonce): void
    {
        for ($i = 0; $i < 24; $i++) {
            $v = ord($nonce[$i]) + 1;
            $nonce[$i] = chr($v & 0xff);
            if ($v < 256) {
                break;
            }
        }
    }

    private static function nonceAdd(string $nonce, int $add): string
    {
        $bytes = array_values(unpack('C*', $nonce));
        $carry = $add;
        for ($i = 0; $i < 24 && $carry > 0; $i++) {
            $sum = $bytes[$i] + ($carry & 0xff);
            $bytes[$i] = $sum & 0xff;
            $carry = ($carry >> 8) + ($sum >> 8);
        }
        return pack('C24', ...$bytes);
    }

    /**
     * Encrypt a source file to a destination file (stream style).
     */
    public function encryptFile(string $sourceFile, string $destFile): void
    {
        $in = @fopen($sourceFile, 'rb');
        if ($in === false) {
            throw new \RuntimeException('failed to open source file');
        }
        $out = @fopen($destFile, 'wb');
        if ($out === false) {
            fclose($in);
            throw new \RuntimeException('failed to open encrypted temp file');
        }
        try {
            $nonce = random_bytes(24);
            fwrite($out, self::FILE_MAGIC . $nonce);
            while (!feof($in)) {
                $block = fread($in, self::BLOCK_DATA_SIZE);
                if ($block === false) {
                    throw new \RuntimeException('failed to read source file');
                }
                if ($block === '') {
                    break;
                }
                $sealed = self::secretboxSeal($block, $nonce, $this->dataKey);
                if (fwrite($out, $sealed) !== strlen($sealed)) {
                    throw new \RuntimeException('failed to write encrypted data');
                }
                self::nonceIncrement($nonce);
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * Decrypt a range of an encrypted remote file.
     *
     * @param callable(int,int,callable):void $readCipher read ciphertext range
     */
    public function decryptRange(callable $readCipher, int $encryptedSize, int $offset, int $length, callable $emit): void
    {
        if ($length <= 0) {
            return;
        }
        $plainSize = self::decryptedSize($encryptedSize);
        if ($offset >= $plainSize) {
            return;
        }
        if ($offset + $length > $plainSize) {
            $length = $plainSize - $offset;
        }
        $header = '';
        $readCipher(0, self::FILE_HEADER_SIZE, static function (string $chunk) use (&$header): void {
            $header .= $chunk;
        });
        if (strlen($header) < self::FILE_HEADER_SIZE) {
            throw new \RuntimeException('file is too short to be encrypted');
        }
        if (substr($header, 0, 8) !== self::FILE_MAGIC) {
            throw new \RuntimeException('not an encrypted file - bad magic string');
        }
        $initialNonce = substr($header, 8, 24);
        $startBlock = intdiv($offset, self::BLOCK_DATA_SIZE);
        $endBlock = intdiv($offset + $length - 1, self::BLOCK_DATA_SIZE);
        $plainBlockOffset = $startBlock * self::BLOCK_DATA_SIZE;
        for ($b = $startBlock; $b <= $endBlock; $b++) {
            $blockPlainStart = $b * self::BLOCK_DATA_SIZE;
            $blockPlainSize = min(self::BLOCK_DATA_SIZE, $plainSize - $blockPlainStart);
            if ($blockPlainSize <= 0) {
                break;
            }
            $cipherOffset = self::FILE_HEADER_SIZE + $b * self::BLOCK_SIZE;
            $need = self::BLOCK_HEADER_SIZE + $blockPlainSize;
            $cipherBlock = '';
            $readCipher($cipherOffset, $need, static function (string $chunk) use (&$cipherBlock): void {
                $cipherBlock .= $chunk;
            });
            if (strlen($cipherBlock) < $need) {
                throw new \RuntimeException('file has truncated block');
            }
            $nonce = self::nonceAdd($initialNonce, $b);
            $plain = self::secretboxOpen(substr($cipherBlock, 0, $need), $nonce, $this->dataKey);
            if ($plain === null) {
                throw new \RuntimeException('failed to authenticate decrypted block - bad password?');
            }
            $overlapStart = max($offset, $blockPlainStart);
            $overlapEnd = min($offset + $length, $blockPlainStart + strlen($plain));
            if ($overlapStart < $overlapEnd) {
                $emit(substr($plain, $overlapStart - $blockPlainStart, $overlapEnd - $overlapStart));
            }
        }
    }

    public function decryptWhole(string $cipherText): string
    {
        if (strlen($cipherText) < self::FILE_HEADER_SIZE) {
            throw new \RuntimeException('file is too short to be encrypted');
        }
        if (substr($cipherText, 0, 8) !== self::FILE_MAGIC) {
            throw new \RuntimeException('not an encrypted file - bad magic string');
        }
        $nonce = substr($cipherText, 8, 24);
        $pos = self::FILE_HEADER_SIZE;
        $len = strlen($cipherText);
        $out = '';
        while ($pos < $len) {
            $chunk = substr($cipherText, $pos, self::BLOCK_SIZE);
            $plain = self::secretboxOpen($chunk, $nonce, $this->dataKey);
            if ($plain === null) {
                throw new \RuntimeException('failed to authenticate decrypted block - bad password?');
            }
            $out .= $plain;
            $pos += self::BLOCK_SIZE;
            self::nonceIncrement($nonce);
        }
        return $out;
    }

    public function encryptBytes(string $plain): string
    {
        $nonce = random_bytes(24);
        $out = self::FILE_MAGIC . $nonce;
        $len = strlen($plain);
        $pos = 0;
        while ($pos < $len) {
            $block = substr($plain, $pos, self::BLOCK_DATA_SIZE);
            $out .= self::secretboxSeal($block, $nonce, $this->dataKey);
            $pos += strlen($block);
            self::nonceIncrement($nonce);
        }
        return $out;
    }
}
