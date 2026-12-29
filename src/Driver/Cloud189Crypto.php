<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * Structured business error returned by the 189 API (JSON or XML body).
 */
final class Cloud189RespError extends \RuntimeException
{
    public string $resCode = '';
    public string $resMessage = '';
    public string $apiCode = '';
    public string $apiMessage = '';
    public string $msg = '';
    public string $errorCode = '';
    public string $errorMsg = '';
    public string $error = '';

    /** @param array<string,mixed> $fields */
    public function __construct(string $msg, public readonly array $fields = [])
    {
        parent::__construct($msg);
    }
}

/**
 * Shared crypto / encoding / parsing helpers for the 189 family drivers.
 */
final class Cloud189Crypto
{
    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** Go math/rand Int63n(maxExclusive) equivalent for maxExclusive > 0. */
    public static function randomInt(int $maxExclusive): int
    {
        if ($maxExclusive <= 1) {
            return 0;
        }
        return random_int(0, $maxExclusive - 1);
    }

    /** Old 189 driver's random(): "0.%17v" with Int63n(1e17). */
    public static function randomNoCache(): string
    {
        return '0.' . random_int(0, 99999999999999999);
    }

    /** Old 189 driver's Random(template): replaces x (random hex) and y (8..b). */
    public static function randomTemplate(string $template): string
    {
        $out = '';
        $len = strlen($template);
        for ($i = 0; $i < $len; $i++) {
            $ch = $template[$i];
            if ($ch === 'x') {
                $out .= dechex(random_int(0, 15));
            } elseif ($ch === 'y') {
                $t = random_int(0, 15);
                $out .= dechex((3 & $t) | 8);
            } else {
                $out .= $ch;
            }
        }
        return $out;
    }

    /** Raw RSA PKCS#1 v1.5 encryption of data with a bare base64/PEM public key. */
    public static function rsaEncryptRaw(string $data, string $pubKey): string
    {
        $pem = $pubKey;
        if (!str_contains($pem, '-----BEGIN')) {
            $pem = "-----BEGIN PUBLIC KEY-----\n" . $pem . "\n-----END PUBLIC KEY-----";
        }
        $key = @openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new \RuntimeException('invalid RSA public key');
        }
        $out = '';
        if (!openssl_public_encrypt($data, $out, $key, OPENSSL_PKCS1_PADDING)) {
            throw new \RuntimeException('RSA encryption failed');
        }
        return $out;
    }

    /** 189pc RsaEncrypt: uppercase hex of raw RSA ciphertext. */
    public static function rsaEncryptUpperHex(string $data, string $pubKey): string
    {
        return strtoupper(bin2hex(self::rsaEncryptRaw($data, $pubKey)));
    }

    /** Old 189 RsaEncode: base64 of RSA ciphertext, optionally converted with b64tohex. */
    public static function rsaEncodeLegacy(string $data, string $jRsaKey, bool $hex): string
    {
        $b64 = base64_encode(self::rsaEncryptRaw($data, $jRsaKey));
        return $hex ? self::b64tohex($b64) : $b64;
    }

    private const B64MAP = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';
    private const BI_RM = '0123456789abcdefghijklmnopqrstuvwxyz';

    public static function b64tohex(string $a): string
    {
        $d = '';
        $e = 0;
        $c = 0;
        $len = strlen($a);
        for ($i = 0; $i < $len; $i++) {
            $m = $a[$i];
            if ($m === '=') {
                continue;
            }
            $v = strpos(self::B64MAP, $m);
            if ($v === false) {
                continue;
            }
            if ($e === 0) {
                $e = 1;
                $d .= self::BI_RM[$v >> 2];
                $c = 3 & $v;
            } elseif ($e === 1) {
                $e = 2;
                $d .= self::BI_RM[($c << 2) | ($v >> 4)];
                $c = 15 & $v;
            } elseif ($e === 2) {
                $e = 3;
                $d .= self::BI_RM[$c];
                $d .= self::BI_RM[$v >> 2];
                $c = 3 & $v;
            } else {
                $e = 0;
                $d .= self::BI_RM[($c << 2) | ($v >> 4)];
                $d .= self::BI_RM[15 & $v];
            }
        }
        if ($e === 1) {
            $d .= self::BI_RM[$c << 2];
        }
        return $d;
    }

    /**
     * AES-128-ECB with PKCS#7 padding (Go's AesEncrypt / AesECBEncrypt core).
     */
    public static function aesEcbRaw(string $data, string $key32): string
    {
        $key = substr($key32, 0, 16);
        if (strlen($key) !== 16) {
            $key = str_pad($key, 16, "\0");
        }
        $out = openssl_encrypt($data, 'AES-128-ECB', $key, OPENSSL_RAW_DATA);
        if ($out === false) {
            throw new \RuntimeException('AES encryption failed');
        }
        return $out;
    }

    /** 189pc AesECBEncrypt: uppercase hex of AES-128-ECB ciphertext. */
    public static function aesEcbHex(string $data, string $key32): string
    {
        return strtoupper(bin2hex(self::aesEcbRaw($data, $key32)));
    }

    public static function hmacSha1Hex(string $data, string $secret, bool $upper = false): string
    {
        $hex = hash_hmac('sha1', $data, $secret);
        return $upper ? strtoupper($hex) : $hex;
    }

    /** Extracts the URL path the same way Go's regexp in the signature helpers does. */
    public static function urlPath(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return '';
        }
        return (string) ($parts['path'] ?? '');
    }

    public static function httpDate(): string
    {
        return gmdate('D, d M Y H:i:s') . ' GMT';
    }

    public static function timestampMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /** Go formatDate: "YYYY-MM-DDHH:mm:ss.SSS" (note no separator between date and hour). */
    public static function formatDate(int $tsMs): string
    {
        $sec = intdiv($tsMs, 1000);
        $ms = $tsMs % 1000;
        return gmdate('Y-m-d', $sec) . gmdate('H:i:s', $sec) . '.' . sprintf('%03d', $ms);
    }

    /**
     * Parses the many timestamp shapes returned by 189:
     * "2024-01-02 15:04:05", "Aug 11, 2026, 10:37:18 PM", with/without timezone.
     */
    public static function parseTime(mixed $value): int
    {
        if ($value === null) {
            return 0;
        }
        if (is_int($value) || is_float($value)) {
            $n = (int) $value;
            return $n > 100000000000 ? intdiv($n, 1000) : $n;
        }
        $s = trim((string) $value, " \t\n\r\0\x0B\"");
        if ($s === '') {
            return 0;
        }
        $s = str_replace(["\u{202f}", "\u{00a0}"], ' ', $s);
        if (!preg_match('/(?:[zZ]|[+-]\d{2}:?\d{2}|[+-]\d{2})$/', $s)) {
            $s .= ' +08';
        }
        $formats = [
            'Y-m-d H:i:s P',
            'Y-m-d H:i:s O',
            'M j, Y g:i:s A P',
            'M j, Y g:i:s A O',
            'M j, Y, g:i:s A P',
            'M j, Y, g:i:s A O',
            'Y-m-d\TH:i:sP',
            'Y-m-d\TH:i:sO',
        ];
        foreach ($formats as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat('!' . $fmt, $s);
            if ($dt !== false) {
                $err = \DateTimeImmutable::getLastErrors();
                if ($err === false || ($err['warning_count'] === 0 && $err['error_count'] === 0)) {
                    return $dt->getTimestamp();
                }
            }
        }
        $ts = strtotime($s);
        return $ts === false ? 0 : $ts;
    }

    /** @return array<string,mixed>|null */
    public static function decodeJson(string $body): ?array
    {
        $trim = ltrim($body);
        if ($trim === '' || ($trim[0] !== '{' && $trim[0] !== '[')) {
            return null;
        }
        $d = json_decode($trim, true);
        return is_array($d) ? $d : null;
    }

    /** @param array<string,mixed> $json */
    public static function respErrorFromJson(array $json): ?Cloud189RespError
    {
        $resCode = $json['res_code'] ?? null;
        $fields = [
            'res_code' => $resCode,
            'res_message' => (string) ($json['res_message'] ?? ''),
            'error' => (string) ($json['error'] ?? ''),
            'code' => (string) ($json['code'] ?? ''),
            'message' => (string) ($json['message'] ?? ''),
            'msg' => (string) ($json['msg'] ?? ''),
            'errorCode' => (string) ($json['errorCode'] ?? ''),
            'errorMsg' => (string) ($json['errorMsg'] ?? ''),
        ];
        $hasCodeErr = false;
        $resCodeBad = false;
        if (array_key_exists('res_code', $json) && $resCode !== null) {
            if (is_int($resCode) || is_float($resCode)) {
                $resCodeBad = ((int) $resCode) !== 0;
            } elseif (is_string($resCode)) {
                $resCodeBad = $resCode !== '' && $resCode !== '0';
            } elseif (is_bool($resCode)) {
                $resCodeBad = $resCode;
            }
        }
        $code = $fields['code'];
        $hasCodeErr = ($code !== '' && $code !== 'SUCCESS')
            || $fields['errorCode'] !== ''
            || $fields['error'] !== '';
        if (!$resCodeBad && !$hasCodeErr) {
            return null;
        }
        if ($resCodeBad) {
            $msg = is_int($resCode) || is_float($resCode)
                ? sprintf('res_code: %d ,res_msg: %s', (int) $resCode, $fields['res_message'])
                : sprintf('res_code: %s ,res_msg: %s', (string) $resCode, $fields['res_message']);
        } elseif ($code !== '' && $code !== 'SUCCESS') {
            if ($fields['msg'] !== '') {
                $msg = sprintf('code: %s ,msg: %s', $code, $fields['msg']);
            } elseif ($fields['message'] !== '') {
                $msg = sprintf('code: %s ,msg: %s', $code, $fields['message']);
            } else {
                $msg = 'code: ' . $code;
            }
        } elseif ($fields['errorCode'] !== '') {
            $msg = sprintf('err_code: %s ,err_msg: %s', $fields['errorCode'], $fields['errorMsg']);
        } else {
            $msg = sprintf('error: %s ,message: %s', $fields['error'], $fields['message']);
        }
        $err = new Cloud189RespError($msg, $fields);
        $err->resCode = is_scalar($resCode) ? (string) $resCode : '';
        $err->resMessage = $fields['res_message'];
        $err->apiCode = $code;
        $err->apiMessage = $fields['message'];
        $err->msg = $fields['msg'];
        $err->errorCode = $fields['errorCode'];
        $err->errorMsg = $fields['errorMsg'];
        $err->error = $fields['error'];
        return $err;
    }

    /** Parse an XML error / file document.
     * @return array{error:?Cloud189RespError,fields:array<string,mixed>}
     */
    public static function parseXml(string $body): array
    {
        $out = ['error' => null, 'fields' => []];
        $trim = ltrim($body);
        if ($trim === '' || $trim[0] !== '<') {
            return $out;
        }
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($trim, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false) {
            return $out;
        }
        $root = $xml->getName();
        $code = isset($xml->code) ? trim((string) $xml->code) : '';
        $message = isset($xml->message) ? trim((string) $xml->message) : '';
        $fields = [
            'id' => isset($xml->id) ? trim((string) $xml->id) : '',
            'name' => isset($xml->name) ? trim((string) $xml->name) : '',
            'size' => isset($xml->size) ? (int) trim((string) $xml->size) : 0,
            'md5' => isset($xml->md5) ? trim((string) $xml->md5) : '',
            'createDate' => isset($xml->createDate) ? trim((string) $xml->createDate) : '',
        ];
        $out['fields'] = $fields;
        if ($root === 'error' || ($code !== '' && $code !== 'SUCCESS')) {
            $errFields = [
                'code' => $code,
                'message' => $message,
                'msg' => $message,
                'errorCode' => $code,
                'errorMsg' => $message,
                'res_code' => null,
                'res_message' => '',
                'error' => '',
            ];
            $msg = $code !== '' && $code !== 'SUCCESS'
                ? sprintf('code: %s ,msg: %s', $code, $message)
                : ('error: ' . trim((string) $xml));
            $err = new Cloud189RespError($msg, $errFields);
            $err->apiCode = $code;
            $err->apiMessage = $message;
            $err->msg = $message;
            $err->errorCode = $code;
            $err->errorMsg = $message;
            $out['error'] = $err;
        }
        return $out;
    }

    /**
     * Detect a business error from a raw response body (JSON or XML).
     * @return array{error:?Cloud189RespError,json:?array,fields:array<string,mixed>}
     */
    public static function parseError(string $body): array
    {
        $json = self::decodeJson($body);
        if ($json !== null) {
            $err = self::respErrorFromJson($json);
            return ['error' => $err, 'json' => $json, 'fields' => []];
        }
        if (ltrim($body) !== '' && ltrim($body)[0] === '<') {
            $x = self::parseXml($body);
            return ['error' => $x['error'], 'json' => null, 'fields' => $x['fields']];
        }
        return ['error' => null, 'json' => null, 'fields' => []];
    }

    /** Parse "k=v&k2=v2" header strings into an associative array (no URL decoding). */
    public static function parseHeaderString(string $str): array
    {
        $out = [];
        foreach (explode('&', $str) as $part) {
            $pos = strpos($part, '=');
            if ($pos === false) {
                continue;
            }
            $out[substr($part, 0, $pos)] = substr($part, $pos + 1);
        }
        return $out;
    }

    /** Go path.Ext equivalent (returns suffix from the final dot of the last path element). */
    public static function ext(string $name): string
    {
        $slash = strrpos($name, '/');
        $base = $slash === false ? $name : substr($name, $slash + 1);
        $dot = strrpos($base, '.');
        if ($dot === false) {
            return '';
        }
        return substr($base, $dot);
    }

    /** Go torrent.CASSliceSize */
    public static function partSize(int $size): int
    {
        $default = 1024 * 1024 * 10;
        if ($size > $default * 2 * 999) {
            $parts = (int) max((int) ceil(($size / 1999) / $default), 5);
            return $parts * $default;
        }
        if ($size > $default * 999) {
            return $default * 2;
        }
        return $default;
    }

    /** Go torrent.SliceMD5FromPieces */
    public static function sliceMd5FromPieces(array $sliceMd5s, string $fileMd5): string
    {
        $n = count($sliceMd5s);
        if ($n === 0) {
            return strtoupper($fileMd5);
        }
        if ($n === 1) {
            $one = (string) array_values($sliceMd5s)[0];
            if ($one !== '') {
                return strtoupper($one);
            }
            return strtoupper($fileMd5);
        }
        $upper = [];
        foreach ($sliceMd5s as $p) {
            $upper[] = strtoupper((string) $p);
        }
        return strtoupper(md5(implode("\n", $upper)));
    }

    /** Bencode a PHP value (int, string, list array, assoc array). */
    public static function bencode(mixed $value): string
    {
        if (is_int($value)) {
            return 'i' . $value . 'e';
        }
        if (is_string($value)) {
            return strlen($value) . ':' . $value;
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $out = 'l';
                foreach ($value as $item) {
                    $out .= self::bencode($item);
                }
                return $out . 'e';
            }
            $keys = array_map('strval', array_keys($value));
            sort($keys, SORT_STRING);
            $out = 'd';
            foreach ($keys as $k) {
                $out .= self::bencode($k) . self::bencode($value[$k]);
            }
            return $out . 'e';
        }
        throw new \RuntimeException('unsupported bencode type');
    }

    /**
     * Port of 189 GenerateTorrent (CAS extension outside the info dict).
     *
     * @param array<int,string> $sliceMd5s
     */
    public static function generateTorrent(string $fileName, int $fileSize, string $fileMD5, array $sliceMd5s, int $sliceSize, string $pieceHashes): string
    {
        $fileMD5 = strtoupper($fileMD5);
        $sliceMD5 = self::sliceMd5FromPieces($sliceMd5s, $fileMD5);
        $info = [
            'length' => $fileSize,
            'name' => $fileName,
            'piece length' => $sliceSize,
            'pieces' => $pieceHashes,
        ];
        if ($fileMD5 !== '') {
            $info['md5sum'] = $fileMD5;
        }
        $cas = [
            'cloud' => '189',
            'file_md5' => $fileMD5,
            'slice_md5' => $sliceMD5,
            'slice_size' => $sliceSize,
        ];
        if ($sliceMd5s !== []) {
            $cas['slice_md5s'] = array_values(array_map(static fn ($x) => (string) $x, $sliceMd5s));
        }
        $root = [
            'comment' => 'Generated by OpenList with CAS extension',
            'created by' => 'OpenList',
            'creation date' => time(),
            'info' => $info,
            'x-cas' => $cas,
        ];
        return self::bencode($root);
    }

    // ------------------------------------------------------------------
    // Small temp state store (QR login params, upload progress)
    // ------------------------------------------------------------------

    private static function stateFile(string $key): string
    {
        return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'openlist_189_' . sha1($key) . '.json';
    }

    /** @return array<string,mixed>|null */
    public static function stateLoad(string $key): ?array
    {
        $file = self::stateFile($key);
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            return null;
        }
        $d = json_decode($raw, true);
        return is_array($d) ? $d : null;
    }

    /** @param array<string,mixed> $data */
    public static function stateSave(string $key, array $data): void
    {
        @file_put_contents(self::stateFile($key), json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function stateClear(string $key): void
    {
        $file = self::stateFile($key);
        if (is_file($file)) {
            @unlink($file);
        }
    }
}
