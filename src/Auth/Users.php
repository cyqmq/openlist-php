<?php

declare(strict_types=1);

namespace OpenList\Auth;

use OpenList\Support\Util;

/**
 * User helpers and password hashing compatible with OpenList:
 *   staticHash(pwd) = sha256(pwd + "-" + "https://github.com/alist-org/alist")
 *   pwd_hash        = sha256(staticHash(pwd) + "-" + salt)
 */
final class Users
{
    public const ROLE_GENERAL = 0;
    public const ROLE_GUEST = 1;
    public const ROLE_ADMIN = 2;

    public const STATIC_HASH_SALT = 'https://github.com/alist-org/alist';
    public const ADMIN_DEFAULT_PERMISSION = 0x71FF;

    public const INVALID_USERNAME_OR_PASSWORD = 'Invalid username or password';
    public const INVALID_2FA_CODE = 'Invalid 2FA code';
    public const TOO_MANY_ATTEMPTS = 'Too many unsuccessful sign-in attempts have been made using an incorrect username or password, Try again later.';

    public static function staticHash(string $password): string
    {
        return hash('sha256', $password . '-' . self::STATIC_HASH_SALT);
    }

    public static function hashPwd(string $static, string $salt): string
    {
        return hash('sha256', $static . '-' . $salt);
    }

    public static function twoHashPwd(string $password, string $salt): string
    {
        return self::hashPwd(self::staticHash($password), $salt);
    }

    /** Mutates a user array, setting salt/pwd_hash/pwd_ts like (*User).SetPassword. */
    public static function setPassword(array &$user, string $password): void
    {
        $salt = Util::randomString(16);
        $user['salt'] = $salt;
        $user['pwd_hash'] = self::twoHashPwd($password, $salt);
        $user['pwd_ts'] = time();
    }

    public static function validateStaticHash(array $user, string $pwdStaticHash): bool
    {
        if ($pwdStaticHash === '' || ($user['pwd_hash'] ?? '') === '') {
            return false;
        }
        return hash_equals((string) $user['pwd_hash'], self::hashPwd($pwdStaticHash, (string) ($user['salt'] ?? '')));
    }

    public static function validateRawPassword(array $user, string $password): bool
    {
        return self::validateStaticHash($user, self::staticHash($password));
    }

    public static function isAdmin(array $u): bool
    {
        return (int) ($u['role'] ?? 0) === self::ROLE_ADMIN;
    }

    public static function isGuest(array $u): bool
    {
        return (int) ($u['role'] ?? 0) === self::ROLE_GUEST;
    }

    public static function can(array $u, int $bit): bool
    {
        return (((int) ($u['permission'] ?? 0)) >> $bit & 1) === 1;
    }

    public static function canSeeHides(array $u): bool
    {
        return self::can($u, 0);
    }

    public static function canAccessWithoutPassword(array $u): bool
    {
        return self::can($u, 1);
    }

    public static function canWriteContent(array $u): bool
    {
        return self::can($u, 3);
    }

    public static function canRename(array $u): bool
    {
        return self::can($u, 4);
    }

    public static function canMove(array $u): bool
    {
        return self::can($u, 5);
    }

    public static function canCopy(array $u): bool
    {
        return self::can($u, 6);
    }

    public static function canRemove(array $u): bool
    {
        return self::can($u, 7);
    }

    public static function canReadArchives(array $u): bool
    {
        return self::can($u, 12);
    }

    public static function canDecompress(array $u): bool
    {
        return self::can($u, 13);
    }

    public static function canShare(array $u): bool
    {
        return self::can($u, 14);
    }

    public static function canCustomizeShareId(array $u): bool
    {
        return self::can($u, 15);
    }

    /** JSON representation of model.User (json:"-" fields are hidden). */
    public static function toApi(array $u, bool $withOtp = false): array
    {
        $out = [
            'id' => (int) ($u['id'] ?? 0),
            'username' => (string) ($u['username'] ?? ''),
            'password' => '',
            'base_path' => (string) ($u['base_path'] ?? '/'),
            'role' => (int) ($u['role'] ?? 0),
            'disabled' => (bool) ($u['disabled'] ?? false),
            'permission' => (int) ($u['permission'] ?? 0),
            'sso_id' => (string) ($u['sso_id'] ?? ''),
            'allow_ldap' => (bool) ($u['allow_ldap'] ?? true),
        ];
        if ($withOtp) {
            $out['otp'] = ((string) ($u['otp_secret'] ?? '')) !== '';
        }
        return $out;
    }
}
