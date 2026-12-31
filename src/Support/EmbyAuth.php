<?php

declare(strict_types=1);

namespace OpenList\Support;

use OpenList\App;
use OpenList\Auth\Jwt;
use OpenList\Auth\Users;
use OpenList\Fs\MediaExtraService;
use OpenList\Http\Request;

/**
 * Shared Emby authentication helpers for the HTTP controller and the
 * standalone WebSocket gateway. Mirrors EmbyController's original token
 * lookup and also understands Emby's X-Emby-Authorization header.
 */
final class EmbyAuth
{
    /** @return array<string,string> lower-cased header map */
    private static function normalizeHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            if (is_array($v)) {
                continue;
            }
            $out[strtolower((string) $k)] = trim((string) $v);
        }
        return $out;
    }

    /** Extract an Emby access token from HTTP headers + parsed query params. */
    public static function tokenFromParts(array $headers, array $query): string
    {
        $h = self::normalizeHeaders($headers);
        $token = $h['x-emby-token'] ?? '';
        if ($token === '') {
            $token = $h['x-mediabrowser-token'] ?? '';
        }
        if ($token === '') {
            foreach (['authorization', 'x-emby-authorization', 'x-mediabrowser-authorization'] as $name) {
                $auth = $h[$name] ?? '';
                if ($auth === '') {
                    continue;
                }
                if (preg_match('/Token="([^"]+)"/i', $auth, $m)) {
                    $token = trim($m[1]);
                    break;
                }
                if (preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
                    $token = trim($m[1]);
                    break;
                }
            }
        }
        if ($token === '') {
            foreach ($query as $key => $value) {
                $lower = strtolower((string) $key);
                if (!in_array($lower, ['api_key', 'apikey', 'token'], true)) {
                    continue;
                }
                if (is_string($value) || is_int($value)) {
                    $candidate = trim((string) $value);
                    if ($candidate !== '') {
                        $token = $candidate;
                        break;
                    }
                }
            }
        }
        return $token;
    }

    public static function tokenFromRequest(Request $request): string
    {
        $token = self::tokenFromParts($request->headers, $request->query);
        if ($token === '') {
            $token = trim($request->str('api_key', $request->str('ApiKey', '')));
        }
        return $token;
    }

    /**
     * Resolve an access token to a user row (or the synthetic admin row for
     * the global settings token). Returns null for invalid credentials.
     *
     * @return array<string,mixed>|null
     */
    public static function userFromToken(App $app, string $token): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }
        if (hash_equals($app->settings->get('token'), $token)) {
            return [
                'id' => 0,
                'username' => 'admin',
                'role' => Users::ROLE_ADMIN,
                'disabled' => false,
                'pwd_ts' => 0,
                'permission' => Users::ADMIN_DEFAULT_PERMISSION,
            ];
        }
        try {
            $device = (new EmbyDeviceStore($app))->findByToken($token);
            if ($device !== null) {
                $user = $app->store->userById((int) $device['user_id']);
                if ($user === null || !empty($user['disabled']) || Users::isGuest($user)) {
                    return null;
                }
                return $user;
            }
        } catch (\Throwable) {
            // Fall through to application keys / JWTs if the device table is unavailable.
        }
        $keyUser = (new MediaExtraService($app))->lookupAppKey($token);
        if ($keyUser !== null) {
            return $keyUser;
        }
        try {
            $claims = Jwt::decode($token, $app->config->jwtSecret());
        } catch (\Throwable) {
            return null;
        }
        $user = $app->store->userByName((string) ($claims['username'] ?? ''));
        if ($user === null || !empty($user['disabled']) || (int) ($claims['pwd_ts'] ?? 0) !== (int) ($user['pwd_ts'] ?? 0)) {
            return null;
        }
        return $user;
    }

    /** @return array<string,mixed>|null */
    public static function userFromRequest(App $app, Request $request): ?array
    {
        return self::userFromToken($app, self::tokenFromRequest($request));
    }

    /** Parse MediaBrowser/Emby Client="...", DeviceId="...", Device="..." fields. */
    private static function parseClientHeader(string $value): array
    {
        $out = [];
        if ($value === '') {
            return $out;
        }
        foreach (['token', 'deviceid', 'device', 'client', 'version'] as $field) {
            if (preg_match('/' . $field . '="([^"]*)"/i', $value, $m)) {
                $out[$field] = trim($m[1]);
            }
        }
        return $out;
    }

    /**
     * @return array{deviceId:string,device:string,client:string,version:string,token:string}
     */
    public static function clientInfoFromParts(array $headers, array $query): array
    {
        $h = self::normalizeHeaders($headers);
        $info = [
            'deviceId' => '',
            'device' => '',
            'client' => '',
            'version' => '',
            'token' => '',
        ];
        foreach (['x-emby-authorization', 'x-mediabrowser-authorization', 'authorization'] as $name) {
            $parsed = self::parseClientHeader($h[$name] ?? '');
            if ($parsed === []) {
                continue;
            }
            if ($info['token'] === '' && isset($parsed['token'])) {
                $info['token'] = $parsed['token'];
            }
            if ($info['deviceId'] === '' && isset($parsed['deviceid'])) {
                $info['deviceId'] = $parsed['deviceid'];
            }
            if ($info['device'] === '' && isset($parsed['device'])) {
                $info['device'] = $parsed['device'];
            }
            if ($info['client'] === '' && isset($parsed['client'])) {
                $info['client'] = $parsed['client'];
            }
            if ($info['version'] === '' && isset($parsed['version'])) {
                $info['version'] = $parsed['version'];
            }
        }
        $map = [
            'deviceId' => ['deviceid', 'device_id'],
            'device' => ['device', 'devicename', 'device_name'],
            'client' => ['client'],
            'version' => ['version'],
        ];
        foreach ($map as $target => $keys) {
            if ($info[$target] !== '') {
                continue;
            }
            foreach ($query as $key => $value) {
                $lower = strtolower((string) $key);
                if (!in_array($lower, $keys, true)) {
                    continue;
                }
                if (is_string($value) || is_int($value)) {
                    $candidate = trim((string) $value);
                    if ($candidate !== '') {
                        $info[$target] = $candidate;
                        break;
                    }
                }
            }
        }
        return [
            'deviceId' => $info['deviceId'],
            'device' => $info['device'],
            'client' => $info['client'],
            'version' => $info['version'],
            'token' => $info['token'],
        ];
    }

    /**
     * @return array{deviceId:string,device:string,client:string,version:string,token:string}
     */
    public static function clientInfoFromRequest(Request $request): array
    {
        return self::clientInfoFromParts($request->headers, $request->query);
    }

    /** Stable playback/session id shared by HTTP events and gateway clients. */
    public static function sessionIdFor(int $userId, string $deviceId = ''): string
    {
        $seed = ($deviceId !== '' ? $deviceId : 'default') . '|' . $userId;
        return 'emby-' . $userId . '-' . substr(sha1($seed), 0, 12);
    }
}
