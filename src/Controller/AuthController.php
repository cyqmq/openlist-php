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
