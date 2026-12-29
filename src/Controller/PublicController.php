<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Fs\ArchiveService;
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
        return Response::json(\OpenList\Fs\OfflineDownloadService::tools($request->str('path')));
    }

    public function archiveExtensions(Request $request): Response
    {
        return Response::json(ArchiveService::EXTENSIONS);
    }

    public function plugins(Request $request): Response
    {
        return Response::json([]);
    }

    public function mediaStatus(Request $request): Response
    {
        $enabled = $this->app->settings->getBool('media_enabled');
        $thumb = $this->app->settings->get('media_thumbnail_path', '/imgs');
        $strmPath = $this->app->settings->get('media_strm_path', '/imgs');
        return Response::json([
            'enabled' => $enabled,
            'types' => $enabled ? ['video', 'music', 'image', 'book'] : [],
            'strm_path' => $strmPath !== '' ? $strmPath : '/imgs',
            'strm_on_scan' => $this->app->settings->getBool('media_strm_on_scan'),
            'strm_same_dir' => $this->app->settings->getBool('media_strm_same_dir'),
            'thumb_path' => $thumb !== '' ? $thumb : '/imgs',
            'version' => Settings::VERSION_STRING,
            'proxy_cover' => false,
            'emby_enabled' => $this->app->settings->getBool('media_emby_enabled'),
            'subsonic_enabled' => $this->app->settings->getBool('media_subsonic_enabled'),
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
