<?php

declare(strict_types=1);

namespace OpenList\Auth;

use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Support\Config;
use OpenList\Support\Settings;
use OpenList\Support\Store;

/**
 * Port of server/middlewares/auth.go + server/handles/auth.go + common/auth.go.
 */
final class Auth
{
    private Store $store;
    private Settings $settings;
    private Config $config;
    private string $attemptFile;
    private string $revokedFile;
    /** @var array<string,int>|null */
    private ?array $attempts = null;
    /** @var array<string,int>|null */
    private ?array $revoked = null;

    public const MAX_AUTH_RETRIES = 5;
    public const LOCK_SECONDS = 300;

    public function __construct(Store $store, Settings $settings, Config $config)
    {
        $this->store = $store;
        $this->settings = $settings;
        $this->config = $config;
        $this->attemptFile = $config->dataDir . DIRECTORY_SEPARATOR . 'login_attempts.json';
        $this->revokedFile = $config->dataDir . DIRECTORY_SEPARATOR . 'revoked_tokens.json';
    }

    public function findAdmin(): ?array
    {
        return $this->store->userByRole(Users::ROLE_ADMIN);
    }

    public function findGuest(): ?array
    {
        return $this->store->userByRole(Users::ROLE_GUEST);
    }

    public function generateToken(array $user, ?int $now = null): string
    {
        $now ??= time();
        $claims = [
            'username' => (string) $user['username'],
            'pwd_ts' => (int) ($user['pwd_ts'] ?? 0),
            'exp' => $now + $this->config->tokenExpiresIn() * 3600,
            'iat' => $now,
            'nbf' => $now,
        ];
        return Jwt::encode($claims, $this->config->jwtSecret());
    }

    /**
     * Port of middlewares.Auth(allowDisabledGuest).
     *
     * @return array<string,mixed> the authenticated user (or guest)
     * @throws ApiException on auth failure
     */
    public function authenticate(Request $request, bool $allowDisabledGuest): array
    {
        $token = $request->bearerToken();
        if (stripos($token, 'Bearer ') === 0) {
            $token = trim(substr($token, 7));
        }
        $adminToken = $this->settings->get('token');
        if ($adminToken !== '' && hash_equals($adminToken, $token)) {
            $admin = $this->findAdmin();
            if ($admin === null) {
                throw new ApiException('internal server error', 500);
            }
            return $admin;
        }
        if ($token === '') {
            $guest = $this->findGuest();
            if ($guest === null) {
                throw new ApiException('internal server error', 500);
            }
            if (!$allowDisabledGuest && !empty($guest['disabled'])) {
                throw new ApiException('Guest user is disabled, login please', 401);
            }
            return $guest;
        }
        if ($this->isRevoked($token)) {
            throw new ApiException('token is invalidated', 401);
        }
        try {
            $claims = Jwt::decode($token, $this->config->jwtSecret());
        } catch (\RuntimeException $e) {
            throw new ApiException($e->getMessage(), 401);
        }
        $username = (string) ($claims['username'] ?? '');
        $user = $username === '' ? null : $this->store->userByName($username);
        if ($user === null) {
            throw new ApiException(Users::INVALID_USERNAME_OR_PASSWORD, 401);
        }
        if ((int) ($claims['pwd_ts'] ?? 0) !== (int) ($user['pwd_ts'] ?? 0)) {
            throw new ApiException('Password has been changed, login please', 401);
        }
        if (!empty($user['disabled'])) {
            throw new ApiException('Current user is disabled, replace please', 401);
        }
        return $user;
    }

    /**
     * Shared login logic for /api/auth/login and /api/auth/login/hash.
     * $passwordHash must already be StaticHash(password).
     *
     * @return array{token:string}
     * @throws ApiException
     */
    public function loginHash(string $username, string $passwordHash, string $otpCode, string $ip): array
    {
        $attempts = $this->loadAttempts();
        $now = time();
        $count = 0;
        if (isset($attempts[$ip]) && $attempts[$ip]['until'] > $now) {
            $count = (int) $attempts[$ip]['count'];
        }
        if ($count >= self::MAX_AUTH_RETRIES) {
            throw new ApiException(Users::TOO_MANY_ATTEMPTS, 429);
        }
        $fail = function () use ($ip, $count): void {
            $this->saveAttempts($ip, $count + 1, time() + self::LOCK_SECONDS);
        };
        if (trim($username) === '') {
            $fail();
            throw new ApiException(Users::INVALID_USERNAME_OR_PASSWORD, 401);
        }
        $user = $this->store->userByName($username);
        if ($user === null) {
            $fail();
            throw new ApiException(Users::INVALID_USERNAME_OR_PASSWORD, 401);
        }
        if (!Users::validateStaticHash($user, $passwordHash)) {
            $fail();
            throw new ApiException(Users::INVALID_USERNAME_OR_PASSWORD, 401);
        }
        if (($user['otp_secret'] ?? '') !== '') {
            // TOTP verification is not implemented in the PHP port.
            if ($otpCode === '') {
                $fail();
                throw new ApiException(Users::INVALID_2FA_CODE, 402);
            }
            $fail();
            throw new ApiException('2FA is not supported by the PHP port', 402);
        }
        $token = $this->generateToken($user);
        $this->clearAttempts($ip);
        return ['token' => $token];
    }

    /** Invalidate a token (logout). */
    public function invalidateToken(string $token): void
    {
        if ($token === '') {
            return;
        }
        $revoked = $this->loadRevoked();
        $exp = time() + $this->config->tokenExpiresIn() * 3600;
        try {
            $claims = Jwt::decode($token, $this->config->jwtSecret());
            $exp = (int) ($claims['exp'] ?? $exp);
        } catch (\Throwable) {
            // even unparsable tokens can be recorded until default expiry
        }
        $revoked[hash('sha256', $token)] = $exp;
        $this->saveRevoked($revoked);
    }

    public function isRevoked(string $token): bool
    {
        $revoked = $this->loadRevoked();
        $key = hash('sha256', $token);
        if (!isset($revoked[$key])) {
            return false;
        }
        return $revoked[$key] > time();
    }

    // ------------------------------------------------------------------
    // JSON-backed state files (simple, atomic, no extra DB tables needed)
    // ------------------------------------------------------------------

    /** @return array<string,array{count:int,until:int}> */
    private function loadAttempts(): array
    {
        if ($this->attempts === null) {
            $this->attempts = $this->readJsonFile($this->attemptFile);
            $now = time();
            foreach ($this->attempts as $ip => $row) {
                if (!is_array($row) || (int) ($row['until'] ?? 0) <= $now) {
                    unset($this->attempts[$ip]);
                }
            }
        }
        return $this->attempts;
    }

    private function saveAttempts(string $ip, int $count, int $until): void
    {
        $attempts = $this->loadAttempts();
        $attempts[$ip] = ['count' => $count, 'until' => $until];
        $this->attempts = $attempts;
        $this->writeJsonFile($this->attemptFile, $attempts);
    }

    private function clearAttempts(string $ip): void
    {
        $attempts = $this->loadAttempts();
        if (isset($attempts[$ip])) {
            unset($attempts[$ip]);
            $this->attempts = $attempts;
            $this->writeJsonFile($this->attemptFile, $attempts);
        }
    }

    /** Public helpers reused by the WebDAV server auth. */
    public function isLocked(string $ip): bool
    {
        $attempts = $this->loadAttempts();
        return isset($attempts[$ip]) && (int) $attempts[$ip]['until'] > time() && (int) $attempts[$ip]['count'] >= self::MAX_AUTH_RETRIES;
    }

    public function recordFailure(string $ip): void
    {
        $attempts = $this->loadAttempts();
        $count = 0;
        if (isset($attempts[$ip]) && (int) $attempts[$ip]['until'] > time()) {
            $count = (int) $attempts[$ip]['count'];
        }
        $this->saveAttempts($ip, $count + 1, time() + self::LOCK_SECONDS);
    }

    public function clearFailures(string $ip): void
    {
        $this->clearAttempts($ip);
    }

    /** @return array<string,int> */
    private function loadRevoked(): array
    {
        if ($this->revoked === null) {
            $data = $this->readJsonFile($this->revokedFile);
            $now = time();
            $clean = [];
            foreach ($data as $k => $exp) {
                if ((int) $exp > $now) {
                    $clean[(string) $k] = (int) $exp;
                }
            }
            $this->revoked = $clean;
        }
        return $this->revoked;
    }

    private function saveRevoked(array $revoked): void
    {
        $this->revoked = $revoked;
        $this->writeJsonFile($this->revokedFile, $revoked);
    }

    private function readJsonFile(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    private function writeJsonFile(string $file, array $data): void
    {
        @file_put_contents($file, json_encode($data), LOCK_EX);
    }
}
