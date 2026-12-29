<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;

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
