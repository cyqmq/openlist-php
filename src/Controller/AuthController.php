<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Ldap;
use OpenList\Auth\Totp;
use OpenList\Auth\Users;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\QrCode;

final class AuthController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    /** POST /api/auth/login (deprecated: password is sent in clear, hashed server side) */
    public function login(Request $request): Response
    {
        $username = $request->str('username');
        $password = $request->str('password');
        if ($username === '') {
            return Response::error('username is required', 400);
        }
        $hash = Users::staticHash($password);
        try {
            $data = $this->app->auth->loginHash($username, $hash, $request->str('otp_code'), $request->clientIp());
        } catch (ApiException $e) {
            return Response::error($e->getMessage(), $e->apiCode);
        }
        return Response::json($data);
    }

    /** POST /api/auth/login/hash: password is already StaticHash'ed by the client */
    public function loginHash(Request $request): Response
    {
        $username = $request->str('username');
        $password = $request->str('password');
        if ($username === '') {
            return Response::error('username is required', 400);
        }
        try {
            $data = $this->app->auth->loginHash($username, $password, $request->str('otp_code'), $request->clientIp());
        } catch (ApiException $e) {
            return Response::error($e->getMessage(), $e->apiCode);
        }
        return Response::json($data);
    }

    /** POST /api/auth/login/ldap */
    public function loginLdap(Request $request): Response
    {
        if (!$this->app->settings->getBool('ldap_login_enabled')) {
            return Response::error('ldap is not enabled', 403);
        }
        $ip = $request->clientIp();
        if ($this->app->auth->isLocked($ip)) {
            return Response::error(Users::TOO_MANY_ATTEMPTS, 429);
        }
        $username = $request->str('username');
        $password = $request->str('password');
        if ($username === '' || $password === '') {
            return Response::error('username and password are required', 400);
        }
        $user = $this->app->store->userByName($username);
        if ($user !== null && empty($user['allow_ldap'])) {
            return Response::error('login via ldap is not allowed', 403);
        }
        try {
            $ok = Ldap::authenticate(
                $this->app->settings->get('ldap_server'),
                $username,
                $password,
                $this->app->settings->get('ldap_manager_dn'),
                $this->app->settings->get('ldap_manager_password'),
                $this->app->settings->get('ldap_user_search_base'),
                $this->app->settings->get('ldap_user_search_filter', '(uid=%s)')
            );
        } catch (\Throwable $e) {
            return Response::error('ldap error: ' . $e->getMessage(), 500);
        }
        if (!$ok) {
            $this->app->auth->recordFailure($ip);
            return Response::error(Users::INVALID_USERNAME_OR_PASSWORD, 400);
        }
        if ($user === null) {
            $perm = (int) $this->app->settings->get('ldap_default_permission', '0');
            $dir = $this->app->settings->get('ldap_default_dir', '/');
            $newUser = [
                'username' => $username,
                'base_path' => $dir !== '' ? $dir : '/',
                'role' => Users::ROLE_GENERAL,
                'disabled' => false,
                'permission' => $perm,
                'otp_secret' => '',
                'sso_id' => '',
                'authn' => '[]',
                'allow_ldap' => true,
            ];
            Users::setPassword($newUser, bin2hex(random_bytes(16)));
            $this->app->store->createUser($newUser);
            $user = $this->app->store->userByName($username);
            if ($user === null) {
                return Response::error('failed to register ldap user', 400);
            }
        }
        $this->app->auth->clearFailures($ip);
        $token = $this->app->auth->generateToken($user);
        return Response::json(['token' => $token]);
    }

    private function ssoStateFile(): string
    {
        return $this->app->config->dataDir . DIRECTORY_SEPARATOR . 'sso_states.json';
    }

    /** @return array<string,array<string,mixed>> */
    private function ssoStates(): array
    {
        $f = $this->ssoStateFile();
        $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : [];
        if (!is_array($d)) {
            $d = [];
        }
        $now = time();
        foreach ($d as $k => $v) {
            if (!is_array($v) || (int) ($v['expires'] ?? 0) < $now) {
                unset($d[$k]);
            }
        }
        return $d;
    }

    private function ssoSaveStates(array $states): void
    {
        @file_put_contents($this->ssoStateFile(), json_encode($states, JSON_UNESCAPED_SLASHES));
    }

    /** @return array{status:int,json:mixed,headers:array<string,string>} */
    private function ssoHttp(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $ch = curl_init($url);
        $rh = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $rh[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($out === false) {
            throw new \RuntimeException('SSO request failed: ' . $err);
        }
        return ['status' => $status, 'json' => json_decode((string) $out, true), 'headers' => $rh, 'body' => (string) $out];
    }

    /** @return array<string,mixed> */
    private function ssoDiscovery(?string $endpoint = null): array
    {
        $endpoint = rtrim($endpoint ?? $this->app->settings->get('sso_endpoint_name'), '/');
        if ($endpoint === '') {
            throw new \RuntimeException('sso_endpoint_name is empty');
        }
        $res = $this->ssoHttp('GET', $endpoint . '/.well-known/openid-configuration', ['Accept: application/json']);
        $json = is_array($res['json']) ? $res['json'] : [];
        foreach (['authorization_endpoint', 'token_endpoint', 'userinfo_endpoint'] as $k) {
            if (empty($json[$k])) {
                throw new \RuntimeException('invalid OIDC discovery document: missing ' . $k);
            }
        }
        return $json;
    }

    /** GET /api/auth/sso?method=login */
    public function ssoRedirect(Request $request): Response
    {
        if (!$this->app->settings->getBool('sso_login_enabled')) {
            return Response::error('Single sign-on is not enabled', 403);
        }
        $method = $request->str('method');
        if ($method === '') {
            return Response::error('no method provided', 400);
        }
        $state = bin2hex(random_bytes(8));
        $platform = strtolower($this->app->settings->get('sso_login_platform'));
        $states = $this->ssoStates();
        $states[$state] = ['expires' => time() + 300, 'client_id' => $this->app->settings->get('sso_client_id'), 'method' => $method, 'ip' => $request->clientIp(), 'platform' => $platform];
        $this->ssoSaveStates($states);
        $redirect = $this->app->apiUrl($request) . '/api/auth/sso_callback?method=' . rawurlencode($method);
        if ($platform === 'github') {
            $base = rtrim($this->app->settings->get('sso_endpoint_name'), '/');
            if ($base === '') {
                $base = 'https://github.com';
            }
            $query = http_build_query([
                'response_type' => 'code',
                'redirect_uri' => $redirect,
                'client_id' => $this->app->settings->get('sso_client_id'),
                'scope' => 'read:user',
                'state' => $state,
            ], '', '&', PHP_QUERY_RFC3986);
            return Response::redirect($base . '/login/oauth/authorize?' . $query, 302);
        }
        $platform = strtolower($this->app->settings->get('sso_login_platform'));
        $redirectPlatform = $platform;
        $discoveryBase = rtrim($this->app->settings->get('sso_endpoint_name'), '/');
        if ($platform === 'google' && $discoveryBase === '') {
            $discoveryBase = 'https://accounts.google.com';
        } elseif ($platform === 'microsoft' && $discoveryBase === '') {
            $discoveryBase = 'https://login.microsoftonline.com/common/v2.0';
        }
        if (!in_array($platform, ['oidc', 'google', 'microsoft'], true)) {
            return Response::error('SSO platform not supported by this PHP port: ' . $this->app->settings->get('sso_login_platform'), 400);
        }
        $states = $this->ssoStates();
        $states[$state]['discovery_base'] = $discoveryBase;
        $states[$state]['platform'] = 'oidc';
        $this->ssoSaveStates($states);
        try {
            $disc = $this->ssoDiscovery($discoveryBase);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 500);
        }
        $query = http_build_query([
            'response_type' => 'code',
            'redirect_uri' => $redirect,
            'client_id' => $this->app->settings->get('sso_client_id'),
            'scope' => 'openid profile email',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
        return Response::redirect($disc['authorization_endpoint'] . (str_contains($disc['authorization_endpoint'], '?') ? '&' : '?') . $query, 302);
    }

    /** GET /api/auth/sso_callback?method=login&code=...&state=... */
    public function ssoCallback(Request $request): Response
    {
        if (!$this->app->settings->getBool('sso_login_enabled')) {
            return Response::error('Single sign-on is not enabled', 403);
        }
        $state = $request->str('state');
        $code = $request->str('code');
        if ($state === '' || $code === '') {
            return Response::error('missing state or code', 400);
        }
        $states = $this->ssoStates();
        $entry = $states[$state] ?? null;
        unset($states[$state]);
        $this->ssoSaveStates($states);
        if (!is_array($entry)) {
            return Response::error('invalid or expired state', 400);
        }
        try {
            $redirect = $this->app->apiUrl($request) . '/api/auth/sso_callback?method=' . rawurlencode((string) $entry['method']);
            $platform = strtolower((string) ($entry['platform'] ?? 'oidc'));
            if ($platform === 'github') {
                $base = rtrim($this->app->settings->get('sso_endpoint_name'), '/');
                if ($base === '') {
                    $base = 'https://github.com';
                }
                $form = http_build_query([
                    'client_id' => $this->app->settings->get('sso_client_id'),
                    'client_secret' => $this->app->settings->get('sso_client_secret'),
                    'code' => $code,
                    'redirect_uri' => $redirect,
                ], '', '&', PHP_QUERY_RFC3986);
                $tok = $this->ssoHttp('POST', $base . '/login/oauth/access_token', ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], $form);
                $access = (string) ($tok['json']['access_token'] ?? '');
                if ($access === '') {
                    return Response::error('token exchange failed', 400);
                }
                $userUrl = rtrim($this->app->settings->get('sso_endpoint_name'), '/') !== '' ? $base . '/api/user' : 'https://api.github.com/user';
                $info = $this->ssoHttp('GET', $userUrl, ['Authorization: Bearer ' . $access, 'Accept: application/json', 'User-Agent: OpenList-PHP']);
                $u = is_array($info['json']) ? $info['json'] : [];
                $sub = trim((string) ($u['id'] ?? ''));
                if ($sub === '') {
                    return Response::error('userinfo missing id', 400);
                }
                $u['preferred_username'] = $u['login'] ?? ($u['name'] ?? 'github_' . $sub);
            } else {
                $disc = $this->ssoDiscovery(isset($entry['discovery_base']) ? (string) $entry['discovery_base'] : null);
                $form = http_build_query([
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $redirect,
                    'client_id' => $this->app->settings->get('sso_client_id'),
                    'client_secret' => $this->app->settings->get('sso_client_secret'),
                ], '', '&', PHP_QUERY_RFC3986);
                $tok = $this->ssoHttp('POST', $disc['token_endpoint'], ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], $form);
                $access = (string) ($tok['json']['access_token'] ?? '');
                if ($access === '') {
                    return Response::error('token exchange failed', 400);
                }
                $info = $this->ssoHttp('GET', $disc['userinfo_endpoint'], ['Authorization: Bearer ' . $access, 'Accept: application/json']);
                $u = is_array($info['json']) ? $info['json'] : [];
                $sub = trim((string) ($u['sub'] ?? ($u['id'] ?? '')));
                if ($sub === '') {
                    return Response::error('userinfo missing sub', 400);
                }
            }
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 500);
        }
        $username = trim((string) ($u['preferred_username'] ?? ($u['username'] ?? ($u['email'] ?? ($u['name'] ?? $sub)))));
        if (str_contains($username, '@')) {
            $username = explode('@', $username, 2)[0];
        }
        $username = preg_replace('/[^A-Za-z0-9_.-]/', '_', $username) ?? 'sso_user';
        $user = null;
        [$rows] = $this->app->store->users(1, 10000);
        foreach ($rows as $row) {
            if ((string) ($row['sso_id'] ?? '') === $sub) {
                $user = $row;
                break;
            }
        }
        if ($user === null) {
            $existing = $this->app->store->userByName($username);
            if ($existing !== null) {
                if ((string) ($existing['sso_id'] ?? '') !== '' && (string) $existing['sso_id'] !== $sub) {
                    return Response::error('username already bound to another SSO account', 400);
                }
                $existing['sso_id'] = $sub;
                $this->app->store->updateUser($existing);
                $user = $existing;
            } elseif ($this->app->settings->getBool('sso_auto_register')) {
                $newUser = [
                    'username' => $username, 'base_path' => '/', 'role' => Users::ROLE_GENERAL,
                    'disabled' => false, 'permission' => 0, 'otp_secret' => '', 'sso_id' => $sub,
                    'authn' => '[]', 'allow_ldap' => true,
                ];
                Users::setPassword($newUser, bin2hex(random_bytes(16)));
                $this->app->store->createUser($newUser);
                $user = $this->app->store->userByName($username);
            }
        }
        if ($user === null) {
            return Response::error('SSO user not registered (enable sso_auto_register)', 400);
        }
        if (!empty($user['disabled'])) {
            return Response::error('user is disabled', 403);
        }
        $token = $this->app->auth->generateToken($user);
        $payload = ['token' => $token, 'username' => (string) $user['username'], 'sso_id' => $sub, 'method' => (string) ($entry['method'] ?? 'login')];
        $origin = trim($this->app->settings->get('sso_postmessage_origin'));
        if ($origin === '') {
            $p = parse_url($this->app->apiUrl($request));
            $origin = (($p['scheme'] ?? 'http') . '://' . ($p['host'] ?? 'localhost') . (isset($p['port']) ? ':' . $p['port'] : ''));
        } else {
            $p = parse_url($origin);
            $origin = (($p['scheme'] ?? 'http') . '://' . ($p['host'] ?? 'localhost') . (isset($p['port']) ? ':' . $p['port'] : ''));
        }
        $html = '<!DOCTYPE html><html><body><script>if (window.opener) { window.opener.postMessage('
            . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ', ' . json_encode($origin, JSON_UNESCAPED_SLASHES) . ') } window.close()</script></body></html>';
        return Response::raw($html, 'text/html; charset=utf-8');
    }

    public function logout(Request $request): Response
    {
        $this->app->auth->invalidateToken($request->bearerToken());
        return Response::json(null);
    }

    public function me(Request $request): Response
    {
        $user = $this->app->user;
        return Response::json(Users::toApi($user, true));
    }

    /** GET /api/auth/2fa/generate: returns a fresh TOTP secret + QR code (not saved yet). */
    public function generate2fa(Request $request): Response
    {
        $user = $this->app->user;
        if (Users::isGuest($user)) {
            return Response::error('Guest user can not generate 2FA code', 403);
        }
        $secret = Totp::generateSecret();
        $url = Totp::otpauthUrl($secret, (string) $user['username']);
        return Response::json(['qr' => QrCode::svgDataUrl($url), 'secret' => $secret]);
    }

    /** POST /api/auth/2fa/verify: validates a code and persists the secret on the user. */
    public function verify2fa(Request $request): Response
    {
        $user = $this->app->user;
        if (Users::isGuest($user)) {
            return Response::error('Guest user can not generate 2FA code', 403);
        }
        $code = $request->str('code');
        $secret = $request->str('secret');
        if ($code === '' || $secret === '') {
            return Response::error('code and secret are required', 400);
        }
        if (!Totp::validate($secret, $code)) {
            return Response::error(Users::INVALID_2FA_CODE, 400);
        }
        $user['otp_secret'] = $secret;
        $this->app->store->updateUser($user);
        return Response::json(null);
    }

    /** SSH public keys are not implemented in the PHP port; report an empty page. */
    public function sshkeyList(Request $request): Response
    {
        return Response::json(['content' => [], 'total' => 0]);
    }

    /** Media app keys are not implemented in the PHP port; report an empty list. */
    public function appkeyList(Request $request): Response
    {
        return Response::json([]);
    }

    public function updateMe(Request $request): Response
    {
        $user = $this->app->user;
        if (Users::isGuest($user)) {
            return Response::error('Guest user can not update profile', 403);
        }
        $username = $request->str('username', (string) $user['username']);
        if ($username === '') {
            $username = (string) $user['username'];
        }
        $existing = $this->app->store->userByName($username);
        if ($existing !== null && (int) $existing['id'] !== (int) $user['id']) {
            return Response::error('username already exists', 400);
        }
        $user['username'] = $username;
        $password = $request->str('password');
        if ($password !== '') {
            Users::setPassword($user, $password);
        }
        if ($request->param('sso_id') !== null) {
            $user['sso_id'] = $request->str('sso_id');
        }
        $this->app->store->updateUser($user);
        return Response::json(null);
    }
}
