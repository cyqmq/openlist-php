<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * Port of internal/sign + pkg/sign/hmac.go.
 * Format: base64url_with_padding(HMAC-SHA256(data + ":" + expire, token)) + ":" + expire
 */
final class Sign
{
    private Settings $settings;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
    }

    public function sign(string $data): string
    {
        $expireHours = $this->settings->getInt('link_expiration', 0);
        if ($expireHours === 0) {
            return $this->notExpired($data);
        }
        return $this->withDuration($data, $expireHours * 3600);
    }

    public function notExpired(string $data): string
    {
        return $this->signWithExpire($data, 0);
    }

    public function withDuration(string $data, int $seconds): string
    {
        return $this->signWithExpire($data, time() + $seconds);
    }

    public function signWithExpire(string $data, int $expire, string $secretSuffix = ''): string
    {
        $secret = $this->settings->get('token') . $secretSuffix;
        $mac = hash_hmac('sha256', $data . ':' . $expire, $secret, true);
        $encoded = strtr(base64_encode($mac), '+/', '-_'); // URL-safe with padding, like Go's base64.URLEncoding
        return $encoded . ':' . $expire;
    }

    /** Archive signatures use token + "-archive" as the HMAC key (port of internal/sign/archive.go). */
    public function signArchive(string $data): string
    {
        $expireHours = $this->settings->getInt('link_expiration', 0);
        $expire = $expireHours === 0 ? 0 : time() + $expireHours * 3600;
        return $this->signWithExpire($data, $expire, '-archive');
    }

    public function verifyArchive(string $data, string $sign): void
    {
        $pos = strrpos($sign, ':');
        $exp = $pos === false ? '' : substr($sign, $pos + 1);
        if ($exp === '') {
            throw new \RuntimeException('expire missing');
        }
        if (!preg_match('/^-?\d+$/', $exp)) {
            throw new \RuntimeException('expire invalid');
        }
        $expires = (int) $exp;
        if ($expires !== 0 && $expires < time()) {
            throw new \RuntimeException('sign expired');
        }
        if (!hash_equals($this->signWithExpire($data, $expires, '-archive'), $sign)) {
            throw new \RuntimeException('sign invalid');
        }
    }

    /**
     * @throws \RuntimeException with upstream error strings
     */
    public function verify(string $data, string $sign): void
    {
        $pos = strrpos($sign, ':');
        $exp = $pos === false ? '' : substr($sign, $pos + 1);
        if ($exp === '') {
            throw new \RuntimeException('expire missing');
        }
        if (!preg_match('/^-?\d+$/', $exp)) {
            throw new \RuntimeException('expire invalid');
        }
        $expires = (int) $exp;
        if ($expires !== 0 && $expires < time()) {
            throw new \RuntimeException('sign expired');
        }
        if (!hash_equals($this->signWithExpire($data, $expires), $sign)) {
            throw new \RuntimeException('sign invalid');
        }
    }
}
