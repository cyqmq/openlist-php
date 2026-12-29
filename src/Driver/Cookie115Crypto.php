<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * Crypto helpers for the 115 cookie/web API:
 *  - m115 request/response obfuscation (RSA PKCS#1 v1.5 + XOR + base64)
 *    used by proapi.115.com/app/chrome/downurl
 *  - ec115 ECDH (NIST P-224) + AES-128-ECB/XOR upload-init encryption and
 *    LZ4 block decompression of upload-init responses
 *  - EncodeToken (k_ec) generation
 *
 * Uses only openssl (RSA raw op + P-224 key generation/derivation) and a
 * small pure-PHP LZ4 block decoder. The OpenSSL config path is resolved from
 * the PHP installation (php/extras/ssl/openssl.cnf) because Windows PHP builds
 * need a config file for openssl_pkey_new().
 */
final class Cookie115Crypto
{
    private const REMOTE_PUBKEY_HEX = '57A29257CD2320E5D6D143322FA4BB8A3CF9D3CC623EF5EDAC62B7678A89C91A83BA800D6129F522D034C895DD2465243ADDC250953BEEBA';
    private const CRC_SALT = '^j>WD3Kr?J2gLFjD4W2y@';

    private const RSA_N_HEX = '8686980c0f5a24c4b9d43020cd2c22703ff3f450756529058b1cf88f09b86021'
        . '36477198a6e2683149659bd122c33592fdb5ad47944ad1ea4d36c6b172aad633'
        . '8c3bb6ac6227502d010993ac967d1aef00f0c8e038de2e4d3bc2ec368af2e9f1'
        . '0a6f1eda4f7262f136420c07c331b871bf139f74f3010e3c4fe57df3afb71683';
    private const RSA_E_HEX = '010001';

    private const XOR_KEY_SEED_HEX = 'f0e569aebfdcbf8a1a45e8be7da673b8de8fe7c445da86c49b648b146ab4f1aa'
        . '3801359e26692c86006b4fa5363462a62a966818f24afdbd6b978f4d8f8913b7'
        . '6c8e93ed0e0d483ed72f88d8fefe7e8650954fd1eb832634db667b9c7e9d7a81'
        . '32eab633de3aa95934663baaba816048b9d5819cf86c8477ff5478265fbee81e'
        . '369f34805c452c9b76d51b8fccc3b8f5';

    private const XOR_CLIENT_KEY_HEX = '7806ad4c33865d184c013f46';

    /** @return string 32 hex chars */
    public static function generateKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    // ------------------------------------------------------------------
    // m115 (download url) crypto
    // ------------------------------------------------------------------

    private static function rsaPublicPem(): string
    {
        static $pem = null;
        if ($pem !== null) {
            return $pem;
        }
        $n = self::derInt(self::RSA_N_HEX);
        $e = self::derInt(self::RSA_E_HEX);
        $seq = "\x30" . self::derLen(strlen($n . $e)) . $n . $e;
        $alg = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $bit = "\x03" . self::derLen(strlen($seq) + 1) . "\x00" . $seq;
        $spki = "\x30" . self::derLen(strlen($alg . $bit)) . $alg . $bit;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
        return $pem;
    }

    private static function derLen(int $len): string
    {
        if ($len < 128) {
            return chr($len);
        }
        $bytes = ltrim(pack('N', $len), "\0");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function derInt(string $hex): string
    {
        $bin = hex2bin((strlen($hex) % 2 === 1 ? '0' : '') . $hex);
        $bin = ltrim($bin, "\0");
        if ($bin === '' || (ord($bin[0]) & 0x80)) {
            $bin = "\0" . $bin;
        }
        return "\x02" . self::derLen(strlen($bin)) . $bin;
    }

    private static function rsaEncrypt(string $input): string
    {
        $pem = self::rsaPublicPem();
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new \RuntimeException('failed to load 115 RSA public key');
        }
        $out = '';
        $len = strlen($input);
        $offset = 0;
        while ($offset < $len) {
            $chunk = substr($input, $offset, 117);
            $offset += strlen($chunk);
            $enc = '';
            if (!openssl_public_encrypt($chunk, $enc, $key, OPENSSL_PKCS1_PADDING)) {
                throw new \RuntimeException('115 RSA encrypt failed');
            }
            $out .= $enc;
        }
        return $out;
    }

    private static function rsaDecrypt(string $input): string
    {
        $pem = self::rsaPublicPem();
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new \RuntimeException('failed to load 115 RSA public key');
        }
        $out = '';
        $len = strlen($input);
        $offset = 0;
        while ($offset < $len) {
            $block = substr($input, $offset, 128);
            $offset += strlen($block);
            if (strlen($block) < 128) {
                $block = str_pad($block, 128, "\0", STR_PAD_LEFT);
            }
            $raw = '';
            if (!openssl_public_decrypt($block, $raw, $key, OPENSSL_NO_PADDING)) {
                throw new \RuntimeException('115 RSA decrypt failed');
            }
            // Match Go big.Int.Bytes(): drop leading zero bytes.
            $raw = ltrim($raw, "\x00");
            $rawLen = strlen($raw);
            for ($i = 0; $i < $rawLen; $i++) {
                if ($raw[$i] === "\x00" && $i !== 0) {
                    $out .= substr($raw, $i + 1);
                    break;
                }
            }
        }
        return $out;
    }

    /** @return array<int,int> */
    private static function xorKeySeed(): array
    {
        static $seed = null;
        if ($seed === null) {
            $seed = array_values(unpack('C*', (string) hex2bin(self::XOR_KEY_SEED_HEX)));
        }
        return $seed;
    }

    /** @return array<int,int> */
    private static function xorClientKey(): array
    {
        return array_values(unpack('C*', (string) hex2bin(self::XOR_CLIENT_KEY_HEX)));
    }

    /** @return array<int,int> */
    private static function xorDeriveKey(array $seedBytes, int $size): array
    {
        $seed = self::xorKeySeed();
        $key = [];
        for ($i = 0; $i < $size; $i++) {
            $v = (($seedBytes[$i] ?? 0) + ($seed[$size * $i] ?? 0)) & 0xff;
            $v ^= ($seed[$size * ($size - $i - 1)] ?? 0);
            $key[$i] = $v;
        }
        return $key;
    }

    /** @param array<int,int> $key */
    private static function xorTransform(string $data, array $key): string
    {
        $len = strlen($data);
        $keyLen = count($key);
        if ($len === 0 || $keyLen === 0) {
            return $data;
        }
        $mod = $len % 4;
        $out = $data;
        for ($i = 0; $i < $mod; $i++) {
            $out[$i] = chr(ord($out[$i]) ^ ($key[$i % $keyLen] ?? 0));
        }
        for ($i = $mod; $i < $len; $i++) {
            $out[$i] = chr(ord($out[$i]) ^ ($key[($i - $mod) % $keyLen] ?? 0));
        }
        return $out;
    }

    private static function reverseBytes(string $data): string
    {
        return strrev($data);
    }

    /** @param string $keyHex 32 hex chars (16-byte key) */
    public static function m115Encode(string $input, string $keyHex): string
    {
        $keyBytes = array_values(unpack('C*', (string) hex2bin($keyHex)));
        $buf = (string) hex2bin($keyHex) . $input;
        $data = substr($buf, 16);
        $data = self::xorTransform($data, self::xorDeriveKey($keyBytes, 4));
        $data = self::reverseBytes($data);
        $data = self::xorTransform($data, self::xorClientKey());
        return base64_encode(self::rsaEncrypt((string) hex2bin($keyHex) . $data));
    }

    /** @param string $keyHex 32 hex chars (16-byte key) */
    public static function m115Decode(string $input, string $keyHex): string
    {
        $raw = base64_decode($input, true);
        if ($raw === false) {
            throw new \RuntimeException('115 data base64 decode failed');
        }
        $data = self::rsaDecrypt($raw);
        if (strlen($data) < 16) {
            throw new \RuntimeException('115 data too short');
        }
        $keyBytes = array_values(unpack('C*', (string) hex2bin($keyHex)));
        $firstKey = array_values(unpack('C*', substr($data, 0, 16)));
        $output = substr($data, 16);
        $output = self::xorTransform($output, self::xorDeriveKey($firstKey, 12));
        $output = self::reverseBytes($output);
        $output = self::xorTransform($output, self::xorDeriveKey($keyBytes, 4));
        return $output;
    }

    // ------------------------------------------------------------------
    // ec115 (upload init) crypto
    // ------------------------------------------------------------------

    private static function opensslConfigPath(): string
    {
        static $path = null;
        if ($path !== null) {
            return $path;
        }
        $candidates = [];
        $env = getenv('OPENSSL_CONF');
        if (is_string($env) && $env !== '') {
            $candidates[] = $env;
        }
        if (defined('PHP_BINDIR')) {
            $candidates[] = PHP_BINDIR . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf';
        }
        $candidates[] = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf';
        foreach ($candidates as $c) {
            if ($c !== '' && is_file($c)) {
                $path = $c;
                return $path;
            }
        }
        // Last resort: write a minimal config.
        $tmp = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'openlist_openssl_min.cnf';
        if (!is_file($tmp)) {
            @file_put_contents($tmp, "[req]\ndistinguished_name = dn\n[dn]\n");
        }
        $path = $tmp;
        return $path;
    }

    private static function ecPeerPem(): string
    {
        static $pem = null;
        if ($pem !== null) {
            return $pem;
        }
        $raw = (string) hex2bin(self::REMOTE_PUBKEY_HEX);
        $x = substr($raw, 0, 28);
        $y = substr($raw, 28, 28);
        $oidCurve = "\x06\x05\x2b\x81\x04\x00\x21"; // 1.3.132.0.33 secp224r1
        $oidEc = "\x06\x07\x2a\x86\x48\xce\x3d\x02\x01"; // 1.2.840.10045.2.1
        $alg = "\x30" . self::derLen(strlen($oidEc . $oidCurve)) . $oidEc . $oidCurve;
        $point = "\x04" . $x . $y;
        $bit = "\x03" . self::derLen(strlen($point) + 1) . "\x00" . $point;
        $spki = "\x30" . self::derLen(strlen($alg . $bit)) . $alg . $bit;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
        return $pem;
    }

    /**
     * Create a new ec115 cipher context.
     *
     * @return array{key:string,iv:string,pub:string}
     */
    public static function newEcCipher(): array
    {
        $cfg = self::opensslConfigPath();
        $priv = @openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'secp224r1',
            'config' => $cfg,
        ]);
        if ($priv === false) {
            while (openssl_error_string() !== false) {
            }
            $priv = @openssl_pkey_new([
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'curve_name' => 'secp224r1',
            ]);
        }
        if ($priv === false) {
            throw new \RuntimeException('failed to generate 115 EC key: ' . (string) (openssl_error_string() ?: 'openssl error'));
        }
        $details = openssl_pkey_get_details($priv);
        if (!is_array($details) || !isset($details['ec']['x'], $details['ec']['y'])) {
            throw new \RuntimeException('failed to read 115 EC key details');
        }
        $x = str_pad((string) $details['ec']['x'], 28, "\0", STR_PAD_LEFT);
        $x = substr($x, -28);
        $y = str_pad((string) $details['ec']['y'], 28, "\0", STR_PAD_LEFT);
        $y = substr($y, -28);
        $odd = (ord($y[27]) & 1) === 1;
        $pub = chr(29) . chr($odd ? 3 : 2) . $x;

        $secret = @openssl_pkey_derive(self::ecPeerPem(), $priv);
        if ($secret === false || strlen((string) $secret) < 16) {
            throw new \RuntimeException('failed to derive 115 EC shared secret');
        }
        // Go's aead/ecdh returns big.Int.Bytes(), i.e. without leading zero bytes.
        $secret = ltrim((string) $secret, "\0");
        if (strlen($secret) < 16) {
            $secret = str_pad($secret, 28, "\0", STR_PAD_LEFT);
        }
        return [
            'key' => substr($secret, 0, 16),
            'iv' => substr($secret, -16),
            'pub' => $pub,
        ];
    }

    /** @param array{key:string,iv:string,pub:string} $cipher */
    public static function ecEncrypt(array $cipher, string $plain): string
    {
        $key = $cipher['key'];
        $xorKey = $cipher['iv'];
        $pad = 16 - (strlen($plain) % 16);
        if ($pad === 0) {
            $pad = 16;
        }
        $data = $plain . str_repeat(chr($pad), $pad);
        $out = '';
        $blocks = intdiv(strlen($data), 16);
        for ($b = 0; $b < $blocks; $b++) {
            $block = substr($data, $b * 16, 16);
            $tmp = '';
            for ($i = 0; $i < 16; $i++) {
                $tmp .= chr(ord($block[$i]) ^ ord($xorKey[$i]));
            }
            $enc = openssl_encrypt($tmp, 'AES-128-ECB', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
            if ($enc === false) {
                throw new \RuntimeException('115 EC encrypt failed');
            }
            $out .= $enc;
            $xorKey = $enc;
        }
        return $out;
    }

    /** @param array{key:string,iv:string,pub:string} $cipher */
    public static function ecDecrypt(array $cipher, string $cipherText): string
    {
        $len = strlen($cipherText);
        $len -= $len % 16;
        if ($len <= 0) {
            throw new \RuntimeException('115 EC decrypt: empty ciphertext');
        }
        $cipherText = substr($cipherText, 0, $len);
        $plain = openssl_decrypt($cipherText, 'AES-128-CBC', $cipher['key'], OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $cipher['iv']);
        if ($plain === false) {
            throw new \RuntimeException('115 EC decrypt failed');
        }
        if (strlen($plain) < 2) {
            throw new \RuntimeException('115 EC decrypt: short block');
        }
        $compressedLen = ord($plain[0]) + (ord($plain[1]) << 8);
        $compressed = substr($plain, 2, $compressedLen);
        return self::lz4Decompress($compressed);
    }

    private static function lz4Decompress(string $src): string
    {
        $i = 0;
        $len = strlen($src);
        $out = '';
        while ($i < $len) {
            $token = ord($src[$i++]);
            $litLen = $token >> 4;
            if ($litLen === 15) {
                while ($i < $len) {
                    $b = ord($src[$i++]);
                    $litLen += $b;
                    if ($b !== 255) {
                        break;
                    }
                }
            }
            if ($litLen > 0) {
                $out .= substr($src, $i, $litLen);
                $i += $litLen;
            }
            if ($i >= $len) {
                break;
            }
            if ($i + 1 >= $len) {
                break;
            }
            $offset = ord($src[$i]) | (ord($src[$i + 1]) << 8);
            $i += 2;
            $matchLen = $token & 0x0F;
            if ($matchLen === 15) {
                while ($i < $len) {
                    $b = ord($src[$i++]);
                    $matchLen += $b;
                    if ($b !== 255) {
                        break;
                    }
                }
            }
            $matchLen += 4;
            if ($offset <= 0 || $offset > strlen($out)) {
                throw new \RuntimeException('115 lz4: invalid offset');
            }
            for ($k = 0; $k < $matchLen; $k++) {
                $out .= $out[strlen($out) - $offset];
            }
        }
        return $out;
    }

    /** @param array{key:string,iv:string,pub:string} $cipher */
    public static function ecEncodeToken(array $cipher, int $timestamp): string
    {
        $pub = $cipher['pub'];
        $pubLen = strlen($pub);
        $r1 = random_int(0, 255);
        $r2 = random_int(0, 255);
        $tmp = '';
        for ($i = 0; $i < 15; $i++) {
            $tmp .= chr(ord($pub[$i]) ^ $r1);
        }
        $tmp .= chr($r1) . chr(0x73 ^ $r1);
        $tmp .= str_repeat(chr($r1), 3);
        $time = pack('N', $timestamp & 0xFFFFFFFF);
        for ($i = 3; $i >= 0; $i--) {
            $tmp .= chr($r1 ^ ord($time[$i]));
        }
        for ($i = 15; $i < $pubLen; $i++) {
            $tmp .= chr(ord($pub[$i]) ^ $r2);
        }
        $tmp .= chr($r2) . chr(0x01 ^ $r2);
        $tmp .= str_repeat(chr($r2), 3);
        $crc = crc32(self::CRC_SALT . $tmp);
        $tmp .= pack('V', $crc);
        return base64_encode($tmp);
    }
}
