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

    /**
     * Convert a COSE public key map (EC2 P-256/P-384/P-521 or RSA) to [PEM, COSE alg].
     *
     * @return array{0:string,1:int}
     */
    public static function coseToPublicKey(array $cose): array
    {
        $kty = $cose[1] ?? null;
        $alg = (int) ($cose[3] ?? 0);
        if ($kty === 2) {
            $crv = $cose[-1] ?? null;
            $curves = [
                1 => ['prime256v1', '3059301306072a8648ce3d020106082a8648ce3d030107034200', 32],
                2 => ['secp384r1', '3076301006072a8648ce3d020106052b81040022036200', 48],
                3 => ['secp521r1', '30819b301006072a8648ce3d020106052b8104002303818600', 66],
            ];
            if (!is_int($crv) || !isset($curves[$crv])) {
                throw new \RuntimeException('unsupported COSE EC curve');
            }
            $x = $cose[-2] ?? null;
            $y = $cose[-3] ?? null;
            $len = $curves[$crv][2];
            if (!is_string($x) || !is_string($y) || strlen($x) !== $len || strlen($y) !== $len) {
                throw new \RuntimeException('invalid EC2 key coordinates');
            }
            $der = hex2bin($curves[$crv][1]) . "\x04" . $x . $y;
            return ["-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n", $alg];
        }
        if ($kty === 1) {
            $crv = $cose[-1] ?? null;
            $x = $cose[-2] ?? null;
            if ($crv !== 6 || !is_string($x) || strlen($x) !== 32) {
                throw new \RuntimeException('only Ed25519 OKP keys are supported');
            }
            $der = hex2bin('302a300506032b6570032100') . $x;
            return ["-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n", $alg];
        }
        if ($kty === 3) {
            $n = $cose[-1] ?? null;
            $e = $cose[-2] ?? null;
            if (!is_string($n) || !is_string($e) || $n === '' || $e === '') {
                throw new \RuntimeException('invalid RSA key parameters');
            }
            $derInt = static function (string $v): string {
                $v = ltrim($v, "\0");
                if ($v === '' || (ord($v[0]) & 0x80)) {
                    $v = "\0" . $v;
                }
                return "\x02" . self::derLength(strlen($v)) . $v;
            };
            $rsaKey = $derInt($n) . $derInt($e);
            $rsaSeq = "\x30" . self::derLength(strlen($rsaKey)) . $rsaKey;
            $algId = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
            $bit = "\x03" . self::derLength(strlen($rsaSeq) + 1) . "\x00" . $rsaSeq;
            $spki = $algId . $bit;
            $der = "\x30" . self::derLength(strlen($spki)) . $spki;
            return ["-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n", $alg];
        }
        throw new \RuntimeException('only COSE EC2 and RSA keys are supported');
    }

    private static function derLength(int $len): string
    {
        if ($len < 128) {
            return chr($len);
        }
        $bytes = '';
        while ($len > 0) {
            $bytes = chr($len & 0xFF) . $bytes;
            $len >>= 8;
        }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    /** Convert a COSE public key map to an OpenSSL PEM public key (kept for callers). */
    public static function coseToPem(array $cose): string
    {
        return self::coseToPublicKey($cose)[0];
    }

    /** @return int|string OpenSSL algorithm constant for a COSE alg value */
    public static function opensslAlgFor(int $coseAlg): int|string
    {
        return match ($coseAlg) {
            -8 => 0,
            -7, -257, -37 => OPENSSL_ALGO_SHA256,
            -35, -258 => OPENSSL_ALGO_SHA384,
            -36, -259 => OPENSSL_ALGO_SHA512,
            default => throw new \RuntimeException('unsupported COSE signature algorithm: ' . $coseAlg),
        };
    }

    /** @return array{id:string,public_key:string,sign_count:int,aaguid:string,created_at:int,alg:int} */
    public static function parseAttestation(string $attestationObject, string $rpId, ?string $clientDataHash = null): array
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
        [$pem, $alg] = self::coseToPublicKey(self::cborDecode($authData, $pos));
        $fmt = strtolower((string) ($cbor['fmt'] ?? 'none'));
        if ($fmt !== 'none') {
            if ($fmt !== 'packed') {
                throw new \RuntimeException('unsupported attestation format: ' . $fmt);
            }
            $stmt = is_array($cbor['attStmt'] ?? null) ? $cbor['attStmt'] : [];
            $sig = $stmt['sig'] ?? null;
            if (!is_string($sig) || $sig === '' || $clientDataHash === null) {
                throw new \RuntimeException('invalid packed attestation statement');
            }
            $stmtAlg = (int) ($stmt['alg'] ?? $alg);
            $verifyKey = $pem;
            if (!empty($stmt['x5c'])) {
                if (!is_array($stmt['x5c'])) {
                    throw new \RuntimeException('invalid x5c certificate list');
                }
                $certs = [];
                foreach ($stmt['x5c'] as $b64) {
                    if (!is_string($b64)) {
                        continue;
                    }
                    $der = $b64;
                    if (str_contains($der, 'BEGIN CERTIFICATE')) {
                        $der = (string) preg_replace('/-----[^-]+-----|\s+/', '', $der);
                    }
                    $raw = base64_decode($der, true);
                    if ($raw !== false && $raw !== '' && $raw[0] === "\x30") {
                        $der = $raw;
                    }
                    if ($der === '' || $der[0] !== "\x30") {
                        continue;
                    }
                    $x509 = @openssl_x509_read("-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n");
                    if ($x509 === false) {
                        throw new \RuntimeException('invalid x5c certificate');
                    }
                    $certs[] = $x509;
                }
                if ($certs === []) {
                    throw new \RuntimeException('empty x5c certificate list');
                }
                $now = time();
                foreach ($certs as $cert) {
                    $info = openssl_x509_parse($cert);
                    if (!is_array($info) || ($info['validFrom_time_t'] ?? 0) > $now + 60 || ($info['validTo_time_t'] ?? 0) < $now - 60) {
                        throw new \RuntimeException('x5c certificate not valid');
                    }
                }
                // Verify chain signatures (leaf -> ... -> root, root self-signed).
                for ($i = 0, $n = count($certs); $i < $n; $i++) {
                    $issuer = $i + 1 < $n ? $certs[$i + 1] : $certs[$i];
                    if (@openssl_x509_verify($certs[$i], $issuer) !== 1) {
                        throw new \RuntimeException('x5c certificate chain verification failed');
                    }
                }
                $leafKey = @openssl_pkey_get_public($certs[0]);
                if ($leafKey === false) {
                    throw new \RuntimeException('invalid x5c leaf public key');
                }
                $leafPem = (string) (openssl_pkey_get_details($leafKey)['key'] ?? '');
                $credKey = @openssl_pkey_get_public($pem);
                $credPem = $credKey !== false ? (string) (openssl_pkey_get_details($credKey)['key'] ?? '') : '';
                if ($leafPem === '' || $credPem === '' || trim($leafPem) !== trim($credPem)) {
                    throw new \RuntimeException('x5c certificate key does not match credential key');
                }
                $verifyKey = $leafPem;
            }
            $ok = @openssl_verify($authData . $clientDataHash, $sig, $verifyKey, self::opensslAlgFor($stmtAlg));
            if ($ok !== 1) {
                throw new \RuntimeException('attestation verification failed');
            }
        }
        return ['id' => self::b64uEncode($credId), 'public_key' => $pem, 'sign_count' => $signCount, 'aaguid' => bin2hex($aaguid), 'created_at' => time(), 'alg' => $alg];
    }
}
