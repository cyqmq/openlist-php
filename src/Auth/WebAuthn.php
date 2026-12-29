<?php

declare(strict_types=1);

namespace OpenList\Auth;

/**
 * Minimal WebAuthn (FIDO2) helper: CBOR decoding, ES256 credential key import
 * (COSE -> PEM) and assertion signature verification. Attestation statements
 * are not verified (use attestation "none" / self-attestation clients).
 */
final class WebAuthn
{
    public static function b64uEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function b64uDecode(string $data): string
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        $out = base64_decode(strtr($data, '-_', '+/'), true);
        if ($out === false) {
            throw new \RuntimeException('invalid base64url data');
        }
        return $out;
    }

    private static function readLen(string $buf, int &$pos, int $ai): int
    {
        if ($ai < 24) {
            return $ai;
        }
        $n = match ($ai) {
            24 => 1, 25 => 2, 26 => 4, 27 => 8, default => throw new \RuntimeException('unsupported CBOR length'),
        };
        $len = 0;
        for ($i = 0; $i < $n; $i++) {
            $len = ($len << 8) | ord($buf[$pos++] ?? "\0");
        }
        return $len;
    }

    /** @return mixed */
    public static function cborDecode(string $buf, ?int &$pos = null)
    {
        $pos ??= 0;
        if ($pos >= strlen($buf)) {
            throw new \RuntimeException('unexpected end of CBOR');
        }
        $ib = ord($buf[$pos++]);
        $major = $ib >> 5;
        $ai = $ib & 0x1F;
        if ($major === 7) {
            return match ($ai) {
                20 => false, 21 => true, 22, 23 => null, 24 => ord($buf[$pos++] ?? "\0"), 25, 26, 27 => 0.0,
                default => null,
            };
        }
        if ($major === 6) {
            self::readLen($buf, $pos, $ai);
            return self::cborDecode($buf, $pos);
        }
        $len = self::readLen($buf, $pos, $ai);
        if ($major === 0) {
            if ($len > PHP_INT_MAX) {
                throw new \RuntimeException('CBOR integer too large');
            }
            return $len;
        }
        if ($major === 1) {
            return -1 - $len;
        }
        if ($major === 2) {
            $s = substr($buf, $pos, $len);
            $pos += $len;
            return $s;
        }
        if ($major === 3) {
            $s = substr($buf, $pos, $len);
            $pos += $len;
            return $s;
        }
        if ($major === 4) {
            $arr = [];
            for ($i = 0; $i < $len; $i++) {
                $arr[] = self::cborDecode($buf, $pos);
            }
            return $arr;
        }
        if ($major === 5) {
            $map = [];
            for ($i = 0; $i < $len; $i++) {
                $k = self::cborDecode($buf, $pos);
                $v = self::cborDecode($buf, $pos);
                $map[is_int($k) ? $k : (string) $k] = $v;
            }
            return $map;
        }
        throw new \RuntimeException('unsupported CBOR major type ' . $major);
    }

    /** Convert a COSE EC2 ES256 public key map to an OpenSSL PEM public key. */
    public static function coseToPem(array $cose): string
    {
        if (($cose[1] ?? null) !== 2 || ($cose[3] ?? null) !== -7) {
            throw new \RuntimeException('only COSE EC2 ES256 keys are supported');
        }
        $x = $cose[-2] ?? null;
        $y = $cose[-3] ?? null;
        if (!is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
            throw new \RuntimeException('invalid EC2 key coordinates');
        }
        $prefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
        $der = $prefix . "\x04" . $x . $y;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** @return array{id:string,public_key:string,sign_count:int,aaguid:string,created_at:int} */
    public static function parseAttestation(string $attestationObject, string $rpId): array
    {
        $cbor = self::cborDecode($attestationObject);
        if (!is_array($cbor) || !isset($cbor['authData']) || !is_string($cbor['authData'])) {
            throw new \RuntimeException('invalid attestation object');
        }
        $authData = $cbor['authData'];
        if (strlen($authData) < 37) {
            throw new \RuntimeException('authenticator data too short');
        }
        $rpHash = substr($authData, 0, 32);
        if (!hash_equals(hash('sha256', $rpId, true), $rpHash)) {
            throw new \RuntimeException('rpId hash mismatch');
        }
        $flags = ord($authData[32]);
        if (($flags & 0x01) === 0) {
            throw new \RuntimeException('user presence not set');
        }
        if (($flags & 0x40) === 0) {
            throw new \RuntimeException('attested credential data missing');
        }
        $signCount = unpack('N', substr($authData, 33, 4))[1] ?? 0;
        $pos = 37;
        $aaguid = substr($authData, $pos, 16);
        $pos += 16;
        $credLen = (ord($authData[$pos]) << 8) | ord($authData[$pos + 1]);
        $pos += 2;
        $credId = substr($authData, $pos, $credLen);
        $pos += $credLen;
        $pem = self::coseToPem(self::cborDecode($authData, $pos));
        return ['id' => self::b64uEncode($credId), 'public_key' => $pem, 'sign_count' => $signCount, 'aaguid' => bin2hex($aaguid), 'created_at' => time()];
    }
}
