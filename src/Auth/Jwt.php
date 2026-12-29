<?php

declare(strict_types=1);

namespace OpenList\Auth;

/**
 * Minimal HS256 JWT implementation compatible with golang-jwt/jwt v4 as used
 * by OpenList (claims: username, pwd_ts, exp, iat, nbf).
 */
final class Jwt
{
    public static function b64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function b64UrlDecode(string $data): string|false
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        return base64_decode(strtr($data, '-_', '+/'), true);
    }

    public static function encode(array $claims, string $secret): string
    {
        $header = ['alg' => 'HS256', 'typ' => 'JWT'];
        $segments = [
            self::b64UrlEncode((string) json_encode($header, JSON_UNESCAPED_SLASHES)),
            self::b64UrlEncode((string) json_encode($claims, JSON_UNESCAPED_SLASHES)),
        ];
        $signingInput = implode('.', $segments);
        $signature = hash_hmac('sha256', $signingInput, $secret, true);
        $segments[] = self::b64UrlEncode($signature);
        return implode('.', $segments);
    }

    /**
     * @return array<string,mixed> decoded claims
     * @throws \RuntimeException with OpenList-compatible error messages
     */
    public static function decode(string $token, string $secret): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new \RuntimeException("that's not even a token");
        }
        [$headerB64, $payloadB64, $sigB64] = $parts;
        $header = json_decode((string) self::b64UrlDecode($headerB64), true);
        if (!is_array($header) || strtoupper((string) ($header['alg'] ?? '')) !== 'HS256') {
            throw new \RuntimeException("that's not even a token");
        }
        $expected = hash_hmac('sha256', $headerB64 . '.' . $payloadB64, $secret, true);
        $actual = self::b64UrlDecode($sigB64);
        if ($actual === false || !hash_equals($expected, $actual)) {
            throw new \RuntimeException('signature is invalid');
        }
        $payloadJson = self::b64UrlDecode($payloadB64);
        $claims = $payloadJson === false ? null : json_decode($payloadJson, true);
        if (!is_array($claims)) {
            throw new \RuntimeException("that's not even a token");
        }
        $now = time();
        if (isset($claims['nbf']) && is_numeric($claims['nbf']) && $now < (int) $claims['nbf']) {
            throw new \RuntimeException('token not active yet');
        }
        if (isset($claims['exp']) && is_numeric($claims['exp']) && $now > (int) $claims['exp']) {
            throw new \RuntimeException('token is expired');
        }
        return $claims;
    }
}
