<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\Settings;

final class PublicController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    public function settings(Request $request): Response
    {
        return Response::json($this->app->settings->publicMap());
    }

    public function initStatus(Request $request): Response
    {
        return Response::json(['initialized' => $this->app->auth->findAdmin() !== null]);
    }

    public function initSetup(Request $request): Response
    {
        if ($this->app->auth->findAdmin() !== null) {
            return Response::error('system has already been initialized', 400);
        }
        $username = trim($request->str('username'));
        $password = $request->str('password');
        $siteTitle = $request->str('site_title');
        if ($username === '' || $password === '') {
            return Response::error('username and password are required', 400);
        }
        if (strlen($password) < 4) {
            return Response::error('password must be at least 4 characters', 400);
        }
        $user = [
            'username' => $username,
            'base_path' => '/',
            'role' => Users::ROLE_ADMIN,
            'disabled' => false,
            'permission' => Users::ADMIN_DEFAULT_PERMISSION,
            'otp_secret' => '',
            'sso_id' => '',
            'authn' => '[]',
            'allow_ldap' => true,
        ];
        Users::setPassword($user, $password);
        $this->app->store->createUser($user);
        if ($siteTitle !== '') {
            $this->app->settings->set('site_title', $siteTitle);
        }
        return Response::json(null);
    }

    public function robots(Request $request): Response
    {
        return Response::raw($this->app->settings->get('robots_txt'), 'text/plain; charset=utf-8');
    }

    public function manifest(Request $request): Response
    {
        $logo = explode("\n", $this->app->settings->get('logo'))[0];
        $type = 'image/svg+xml';
        $ext = strtolower(pathinfo((string) parse_url($logo, PHP_URL_PATH), PATHINFO_EXTENSION));
        if ($ext === 'png') {
            $type = 'image/png';
        } elseif ($ext === 'jpg' || $ext === 'jpeg') {
            $type = 'image/jpeg';
        } elseif ($ext === 'ico') {
            $type = 'image/x-icon';
        }
        $base = $this->app->basePath === '' ? '' : $this->app->basePath;
        $manifest = [
            'display' => 'standalone',
            'scope' => $base === '' ? '/' : $base,
            'start_url' => $base === '' ? '/' : $base,
            'name' => $this->app->settings->get('site_title') ?: 'OpenList',
            'icons' => [['src' => $logo, 'sizes' => 'any', 'type' => $type]],
        ];
        return Response::raw((string) json_encode($manifest, JSON_UNESCAPED_SLASHES), 'application/json')
            ->withHeader('Cache-Control', 'public, max-age=3600');
    }

    public function offlineDownloadTools(Request $request): Response
    {
        // Offline download tools are not implemented in the PHP port.
        return Response::json([]);
    }

    public function archiveExtensions(Request $request): Response
    {
        // Archive preview/decompression is not implemented in the PHP port.
        return Response::json([]);
    }

    public function plugins(Request $request): Response
    {
        return Response::json([]);
    }

    public function mediaStatus(Request $request): Response
    {
        return Response::json([
            'enabled' => false,
            'types' => [],
            'strm_path' => '',
            'strm_on_scan' => false,
            'strm_same_dir' => false,
            'thumb_path' => '/imgs',
            'version' => Settings::VERSION_STRING,
            'proxy_cover' => false,
            'emby_enabled' => false,
            'subsonic_enabled' => false,
        ]);
    }

    public function favicon(Request $request): Response
    {
        $fav = $this->app->settings->get('favicon', '');
        if ($fav === '') {
            return new Response();
        }
        return Response::redirect($fav);
    }
}
