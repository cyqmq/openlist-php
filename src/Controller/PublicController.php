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
        return Response::json(\OpenList\Fs\OfflineDownloadService::tools($this->app, $request->str('path')));
    }

    public function archiveExtensions(Request $request): Response
    {
        return Response::json(ArchiveService::EXTENSIONS);
    }

    public function plugins(Request $request): Response
    {
        return Response::json((new \OpenList\Support\PluginStore($this->app->store))->all(true));
    }

    public function mediaStatus(Request $request): Response
    {
        $enabled = $this->app->settings->getBool('media_enabled');
        $thumb = $this->app->settings->get('media_thumbnail_path', '/imgs');
        $strmPath = $this->app->settings->get('media_strm_path', '/imgs');
        $apiBase = $this->app->apiUrl($request);
        return Response::json([
            'enabled' => $enabled,
            'types' => $enabled ? ['video', 'music', 'image', 'book'] : [],
            'strm_path' => $strmPath !== '' ? $strmPath : '/imgs',
            'strm_on_scan' => $this->app->settings->getBool('media_strm_on_scan'),
            'strm_same_dir' => $this->app->settings->getBool('media_strm_same_dir'),
            'thumb_path' => $thumb !== '' ? $thumb : '/imgs',
            'version' => Settings::VERSION_STRING,
            'proxy_cover' => $this->app->settings->getBool('media_proxy_cover'),
            'emby_enabled' => $this->app->settings->getBool('media_emby_enabled'),
            'subsonic_enabled' => $this->app->settings->getBool('media_subsonic_enabled'),
            'emby_base_url' => $apiBase . '/@emby',
            'subsonic_base_url' => $apiBase . '/@rest',
        ]);
    }

    /** @return array<int,string> */
    private function coverAllowedHosts(): array
    {
        $hosts = ['image.tmdb.org', 'tmdb.org', 'doubanio.com', 'douban.com', 'discogs.com'];
        $extra = trim($this->app->settings->get('media_proxy_extra_hosts', ''));
        if ($extra !== '') {
            foreach (preg_split('/[\s,]+/', $extra) ?: [] as $h) {
                $h = strtolower(trim($h));
                if ($h !== '') {
                    $hosts[] = $h;
                }
            }
        }
        return $hosts;
    }

    private function hostAllowed(string $host, bool $allowIp = false): bool
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $allowIp && in_array($host, $this->coverAllowedHosts(), true);
        }
        if ($host === 'localhost' || str_ends_with($host, '.local')) {
            return false;
        }
        foreach ($this->coverAllowedHosts() as $h) {
            if ($host === $h || str_ends_with($host, '.' . $h)) {
                return true;
            }
        }
        return false;
    }

    /** @return array{scheme:string,host:string,url:string}|null */
    private function safeCoverUrl(string $raw): ?array
    {
        $u = parse_url($raw);
        if (!is_array($u) || empty($u['scheme']) || empty($u['host'])) {
            return null;
        }
        $scheme = strtolower((string) $u['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $host = (string) $u['host'];
        $extra = array_map('strtolower', array_filter(array_map('trim', preg_split('/[\s,]+/', $this->app->settings->get('media_proxy_extra_hosts', '')) ?: [])));
        $isIp = (bool) filter_var($host, FILTER_VALIDATE_IP);
        if ($isIp && !in_array(strtolower($host), $extra, true)) {
            return null;
        }
        if (!$this->hostAllowed($host, $isIp)) {
            return null;
        }
        $port = isset($u['port']) ? ':' . $u['port'] : '';
        $path = (string) ($u['path'] ?? '/');
        $query = isset($u['query']) ? '?' . $u['query'] : '';
        return ['scheme' => $scheme, 'host' => $host, 'url' => $scheme . '://' . $host . $port . $path . $query];
    }

    private static function sniffImage(string $data): string
    {
        if (str_starts_with($data, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($data, "\x89PNG\r\n\x1A\n")) {
            return 'image/png';
        }
        if (str_starts_with($data, 'GIF87a') || str_starts_with($data, 'GIF89a')) {
            return 'image/gif';
        }
        if (strlen($data) >= 12 && substr($data, 0, 4) === 'RIFF' && substr($data, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        return '';
    }

    /** @return array{status:int,body:string}|null */
    private function fetchCoverUrl(string $url): ?array
    {
        $current = $url;
        for ($hop = 0; $hop <= 3; $hop++) {
            $ch = curl_init($current);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; OpenList-Media/1.0)',
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $loc = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            curl_close($ch);
            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                if ($loc === '' || $hop === 3) {
                    return null;
                }
                $safe = $this->safeCoverUrl($loc);
                if ($safe === null) {
                    return null;
                }
                $current = $safe['url'];
                continue;
            }
            if ($status !== 200 || $body === false) {
                return null;
            }
            return ['status' => $status, 'body' => substr((string) $body, 0, 8 * 1024 * 1024 + 1)];
        }
        return null;
    }

    /** GET /api/public/media/proxy?url= */
    public function mediaProxy(Request $request): Response
    {
        if (!$this->app->settings->getBool('media_enabled')) {
            return Response::raw('', 'text/plain', 404);
        }
        $raw = $request->str('url');
        if ($raw === '') {
            return Response::raw('', 'text/plain', 400);
        }
        $safe = $this->safeCoverUrl($raw);
        if ($safe === null) {
            return Response::raw('', 'text/plain', 403);
        }
        $res = $this->fetchCoverUrl($safe['url']);
        if ($res === null && $this->app->settings->getBool('media_cover_gateway')) {
            $gateway = 'https://wsrv.nl/?url=' . rawurlencode(preg_replace('#^https?://#i', '', $safe['url']) ?? $safe['url']);
            $gSafe = $this->safeCoverUrl($gateway);
            if ($gSafe !== null) {
                $res = $this->fetchCoverUrl($gSafe['url']);
            }
        }
        if ($res === null) {
            return Response::raw('', 'text/plain', 502);
        }
        $data = $res['body'];
        if (strlen($data) > 8 * 1024 * 1024) {
            return Response::raw('', 'text/plain', 413);
        }
        $mime = self::sniffImage($data);
        if ($mime === '') {
            return Response::raw('', 'text/plain', 415);
        }
        $resp = Response::raw($data, $mime);
        $resp->withHeader('X-Content-Type-Options', 'nosniff');
        $resp->withHeader('Content-Disposition', 'inline; filename="cover"');
        $resp->withHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $resp->withHeader('Cache-Control', 'public, max-age=604800');
        return $resp;
    }

    /** GET /api/public/media/thumb?path=/imgs/... */
    public function mediaThumb(Request $request): Response
    {
        if (!$this->app->settings->getBool('media_enabled')) {
            return Response::raw('', 'text/plain', 404);
        }
        $reqPath = '/' . ltrim((string) preg_replace('#/+#', '/', '/' . $request->str('path')), '/');
        $base = trim($this->app->settings->get('media_thumbnail_path', '/imgs'), '/');
        if ($base !== '') {
            if (!str_starts_with($reqPath, '/' . $base . '/')) {
                return Response::raw('', 'text/plain', 404);
            }
            $reqPath = substr($reqPath, strlen('/' . $base . '/'));
        } else {
            $reqPath = ltrim($reqPath, '/');
        }
        if ($reqPath === '' || str_contains($reqPath, '..') || str_contains($reqPath, "\0") || str_contains($reqPath, '\\')) {
            return Response::raw('', 'text/plain', 403);
        }
        $root = $this->app->config->dataDir . DIRECTORY_SEPARATOR . ($base !== '' ? $base : 'imgs');
        $full = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $reqPath);
        $realRoot = realpath($root);
        $real = realpath($full);
        if ($realRoot === false || $real === false || !is_file($real) || !str_starts_with($real, $realRoot . DIRECTORY_SEPARATOR)) {
            return Response::raw('', 'text/plain', 404);
        }
        $mimes = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        if (!isset($mimes[$ext])) {
            return Response::raw('', 'text/plain', 415);
        }
        $data = (string) @file_get_contents($real);
        $resp = Response::raw($data, $mimes[$ext]);
        $resp->withHeader('X-Content-Type-Options', 'nosniff');
        $resp->withHeader('Content-Disposition', 'inline; filename="cover"');
        $resp->withHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $resp->withHeader('Cache-Control', 'public, max-age=604800');
        return $resp;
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
