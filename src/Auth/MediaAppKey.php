<?php

declare(strict_types=1);

namespace OpenList\Auth;

/**
 * Port of internal/media/appkey.go: olmp_<40 chars> application keys stored
 * AES-256-GCM encrypted with a key derived from jwt_secret (compatible with
 * the Go implementation's ciphertext layout: nonce || ciphertext || tag,
 * base64url without padding).
 */
final class MediaAppKey
{
    public const PREFIX_LEN = 8;

    public static function newPlain(): string
    {
        $body = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        return 'olmp_' . substr($body, 0, 40);
    }

    public static function prefix(string $plain): string
    {
        return strlen($plain) <= self::PREFIX_LEN ? $plain : substr($plain, 0, self::PREFIX_LEN);
    }

    private static function cipherKey(string $seed): string
    {
        return hash('sha256', 'openlist-media-appkey:' . $seed, true);
    }

    public static function encrypt(string $plain, string $seed): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::cipherKey($seed), OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipher === false) {
            throw new \RuntimeException('failed to encrypt media app key');
        }
        return rtrim(strtr(base64_encode($nonce . $cipher . $tag), '+/', '-_'), '=');
    }

    public static function decrypt(string $secret, string $seed): string
    {
        $pad = strlen($secret) % 4;
        $raw = base64_decode(strtr($secret . ($pad > 0 ? str_repeat('=', 4 - $pad) : ''), '-_', '+/'), true);
        if ($raw === false || strlen($raw) < 28) {
            throw new \RuntimeException('invalid app key secret');
        }
        $nonce = substr($raw, 0, 12);
        $tag = substr($raw, -16);
        $cipher = substr($raw, 12, -16);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', self::cipherKey($seed), OPENSSL_RAW_DATA, $nonce, $tag);
        if ($plain === false) {
            throw new \RuntimeException('failed to decrypt media app key');
        }
        return $plain;
    }
}
