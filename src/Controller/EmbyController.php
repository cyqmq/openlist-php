<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Jwt;
use OpenList\Auth\Users;
use OpenList\Fs\MediaExtraService;
use OpenList\Fs\MediaService;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\MediaCover;
use OpenList\Support\Path;
use OpenList\Support\Settings;

/**
 * Minimal Emby-compatible API mounted at /@emby and /@mediabrowser.
 * Implements public server info, user authentication, item browsing,
 * playback info and stream redirects backed by the lightweight media library.
 */
final class EmbyController
{
    private App $app;
    private const SERVER_ID = 'openlist-phpos';

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function enabled(): bool
    {
        return $this->app->settings->getBool('media_enabled') && $this->app->settings->getBool('media_emby_enabled');
    }

    private function json(int $status, array $data): Response
    {
        return Response::raw((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json; charset=utf-8', $status);
    }

    private function err(int $status, string $message): Response
    {
        return $this->json($status, ['Message' => $message]);
    }

    private function tokenFromRequest(Request $request): string
    {
        $t = trim($request->header('x-emby-token'));
        if ($t === '') {
            $t = trim($request->header('x-mediabrowser-token'));
        }
        if ($t === '') {
            $t = trim($request->str('api_key', $request->str('ApiKey', '')));
        }
        if ($t === '') {
            $auth = trim($request->header('authorization'));
            if (preg_match('/Token="([^"]+)"/i', $auth, $m)) {
                $t = $m[1];
            } elseif (preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
                $t = trim($m[1]);
            }
        }
        return $t;
    }

    /** @return array<string,mixed>|null */
    private function authUser(Request $request): ?array
    {
        $token = $this->tokenFromRequest($request);
        if ($token === '') {
            return null;
        }
        if (hash_equals($this->app->settings->get('token'), $token)) {
            return ['id' => 0, 'username' => 'admin', 'role' => Users::ROLE_ADMIN, 'disabled' => false, 'pwd_ts' => 0, 'permission' => Users::ADMIN_DEFAULT_PERMISSION];
        }
        $keyUser = (new MediaExtraService($this->app))->lookupAppKey($token);
        if ($keyUser !== null) {
            return $keyUser;
        }
        try {
            $claims = Jwt::decode($token, $this->app->config->jwtSecret());
        } catch (\Throwable) {
            return null;
        }
        $user = $this->app->store->userByName((string) ($claims['username'] ?? ''));
        if ($user === null || !empty($user['disabled']) || (int) ($claims['pwd_ts'] ?? 0) !== (int) ($user['pwd_ts'] ?? 0)) {
            return null;
        }
        return $user;
    }

    /** @param array<string,mixed> $item */
    private function embyItem(array $item): array
    {
        $typeMap = ['video' => 'Movie', 'music' => 'Audio', 'image' => 'Photo', 'book' => 'Book'];
        $mtMap = ['video' => 'Video', 'music' => 'Audio', 'image' => 'Photo', 'book' => 'Book'];
        $type = $typeMap[$item['media_type']] ?? 'Video';
        $ext = Path::ext((string) $item['file_name']);
        $cover = (string) ($item['cover'] ?? '');
        if ($cover === '') {
            $cover = (string) ($item['poster'] ?? '');
        }
        $out = [
            'Name' => (string) ($item['title'] !== '' ? $item['title'] : $item['file_name']),
            'Id' => (string) $item['id'],
            'ServerId' => self::SERVER_ID,
            'Type' => $type,
            'MediaType' => $mtMap[$item['media_type']] ?? 'Video',
            'Container' => $ext,
            'Path' => (string) $item['full_path'],
            'SortName' => (string) $item['title'],
            'DateCreated' => (string) $item['created_at'],
            'MediaSources' => [[
                'Id' => (string) $item['id'],
                'Name' => (string) $item['file_name'],
                'Path' => (string) $item['full_path'],
                'Protocol' => 'Http',
                'Type' => 'Default',
                'Container' => $ext,
                'Size' => (int) $item['file_size'],
                'SupportsDirectPlay' => true,
                'SupportsDirectStream' => true,
                'SupportsTranscoding' => false,
                'IsRemote' => true,
            ]],
        ];
        if ($cover !== '') {
            $out['ImageTags'] = ['Primary' => substr(md5($cover), 0, 16)];
        }
        return $out;
    }

    private function streamUrl(Request $request, int $itemId): string
    {
        $item = (new MediaService($this->app))->item($itemId);
        if ($item === null) {
            return '';
        }
        $path = (string) $item['full_path'];
        $sign = $this->app->sign->sign($path);
        return $this->app->apiUrl($request) . '/p' . Path::encodePath($path) . '?sign=' . rawurlencode($sign);
    }

    private function webSocketHandshake(Request $request): Response
    {
        $key = trim($request->header('sec-websocket-key'));
        $upgrade = strtolower(trim($request->header('upgrade')));
        $version = trim($request->header('sec-websocket-version'));
        if ($key === '' || $upgrade !== 'websocket' || ($version !== '' && $version !== '13')) {
            $resp = $this->err(426, 'Upgrade Required');
            return $resp->withHeader('Upgrade', 'websocket')->withHeader('Sec-WebSocket-Version', '13');
        }
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        $resp = new Response();
        $resp->status = 101;
        $resp->headers = [
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Accept' => $accept,
        ];
        $resp->body = '';
        return $resp;
    }

    public function handle(Request $request, string $prefix, string $sub): Response
    {
        if (!$this->enabled()) {
            return $this->err(404, 'Emby API is not enabled');
        }
        $method = $request->method;
        $sub = '/' . trim($sub, '/');
        $lower = strtolower($sub);
        if ($lower === '/embywebsocket') {
            return $this->webSocketHandshake($request);
        }

        if ($lower === '/system/info/public' && $method === 'GET') {
            return $this->json(200, [
                'ServerName' => $this->app->settings->get('site_title') ?: 'OpenList',
                'Version' => '4.8.0',
                'ProductName' => 'Emby Server',
                'Id' => self::SERVER_ID,
                'StartupWizardCompleted' => true,
                'OperatingSystem' => PHP_OS_FAMILY,
                'LocalAddress' => $this->app->apiUrl($request),
            ]);
        }
        if ($lower === '/users/authenticatebyname' && $method === 'POST') {
            $body = $request->json();
            $username = trim((string) ($body['Username'] ?? $body['username'] ?? $request->str('Username')));
            $password = (string) ($body['Pw'] ?? $body['Password'] ?? $body['password'] ?? $request->str('Pw'));
            $user = $this->app->store->userByName($username);
            if ($user === null || !empty($user['disabled']) || !Users::validateRawPassword($user, $password)) {
                return $this->err(401, 'Invalid username or password');
            }
            $token = $this->app->auth->generateToken($user);
            return $this->json(200, [
                'User' => [
                    'Id' => (string) $user['id'],
                    'Name' => (string) $user['username'],
                    'ServerId' => self::SERVER_ID,
                    'HasPassword' => true,
                ],
                'AccessToken' => $token,
                'ServerId' => self::SERVER_ID,
            ]);
        }
        if ($lower === '/users' && $method === 'GET') {
            $rows = [];
            [$userRows] = $this->app->store->users(1, 1000);
            foreach ($userRows as $u) {
                if (!empty($u['disabled'])) {
                    continue;
                }
                $rows[] = ['Id' => (string) $u['id'], 'Name' => (string) $u['username'], 'ServerId' => self::SERVER_ID, 'HasPassword' => true];
            }
            return $this->json(200, $rows);
        }
        if ($lower === '/system/info' && $method === 'GET') {
            if ($this->authUser($request) === null) {
                return $this->err(401, 'Access token is invalid or expired');
            }
            return $this->json(200, [
                'ServerName' => $this->app->settings->get('site_title') ?: 'OpenList',
                'Version' => '4.8.0',
                'ProductName' => 'Emby Server',
                'Id' => self::SERVER_ID,
                'StartupWizardCompleted' => true,
                'OperatingSystem' => PHP_OS_FAMILY,
                'LocalAddress' => $this->app->apiUrl($request),
            ]);
        }
        $user = $this->authUser($request);
        if ($user === null) {
            return $this->err(401, 'Access token is invalid or expired');
        }
        $media = new MediaService($this->app);

        if (preg_match('#^/users/(\d+)/views$#i', $sub, $m) && $method === 'GET') {
            return $this->json(200, [
                'Items' => [['Id' => 'media', 'Name' => 'Media Library', 'CollectionType' => 'mixed', 'ServerId' => self::SERVER_ID]],
                'TotalRecordCount' => 1,
                'StartIndex' => 0,
            ]);
        }
        if (preg_match('#^/users/(\d+)/items/latest$#i', $sub, $m) && $method === 'GET') {
            $limit = max(1, min(100, $request->int('Limit', 20)));
            $res = $media->items(null, 1, $limit, '', 0, '');
            return $this->json(200, array_map(fn (array $it): array => $this->embyItem($it), $res['content']));
        }

        if (preg_match('#^/users/(\d+)$#i', $sub, $m) && $method === 'GET') {
            $u = $this->app->store->userById((int) $m[1]);
            if ($u === null) {
                return $this->err(404, 'User not found');
            }
            return $this->json(200, ['Id' => (string) $u['id'], 'Name' => (string) $u['username'], 'ServerId' => self::SERVER_ID, 'HasPassword' => true]);
        }
        if (($lower === '/items' || preg_match('#^/users/\d+/items$#i', $sub)) && $method === 'GET') {
            $include = strtolower($request->str('IncludeItemTypes'));
            $type = '';
            foreach (['movie' => 'video', 'audio' => 'music', 'photo' => 'image', 'book' => 'book', 'video' => 'video'] as $k => $v) {
                if ($include !== '' && str_contains($include, $k)) {
                    $type = $v;
                    break;
                }
            }
            $limit = $request->int('Limit', 100);
            $start = $request->int('StartIndex', 0);
            $res = $media->items($type !== '' ? $type : null, 1, max(1, $limit + $start), $request->str('SearchTerm', ''), 0, '');
            $slice = array_slice($res['content'], $start, max(1, $limit));
            $items = array_map(fn (array $it): array => $this->embyItem($it), $slice);
            return $this->json(200, ['Items' => $items, 'TotalRecordCount' => $res['total'], 'StartIndex' => $start]);
        }
        if (preg_match('#^/items/(\d+)$#i', $sub, $m) && $method === 'GET') {
            $item = $media->item((int) $m[1]);
            if ($item === null || $item['hidden']) {
                return $this->err(404, 'Item not found');
            }
            return $this->json(200, $this->embyItem($item));
        }
        if (preg_match('#^/(?:users/\d+/)?items/(\d+)/images/([^/]+)(?:/(\d+))?$#i', $sub, $m) && $method === 'GET') {
            $item = $media->item((int) $m[1]);
            if ($item === null || $item['hidden']) {
                return $this->err(404, 'Item not found');
            }
            $resp = MediaCover::response($this->app, $item);
            if ($resp === null) {
                return $this->err(404, 'Image not found');
            }
            return $resp;
        }
        if (preg_match('#^/users/(\d+)/images/([^/]+)#i', $sub, $m) && $method === 'GET') {
            return $this->err(404, 'Image not found');
        }
        if (preg_match('#^/items/(\d+)/playbackinfo$#i', $sub, $m)) {
            $item = $media->item((int) $m[1]);
            if ($item === null || $item['hidden']) {
                return $this->err(404, 'Item not found');
            }
            $emby = $this->embyItem($item);
            $source = $emby['MediaSources'][0];
            $source['DirectStreamUrl'] = $this->streamUrl($request, (int) $m[1]);
            return $this->json(200, ['MediaSources' => [$source], 'PlaySessionId' => bin2hex(random_bytes(8))]);
        }
        if (preg_match('#^/videos/(\d+)/(stream(?:\.[a-z0-9]+)?)$#i', $sub, $m)) {
            $item = $media->item((int) $m[1]);
            if ($item === null || $item['hidden']) {
                return $this->err(404, 'Item not found');
            }
            $url = $this->streamUrl($request, (int) $m[1]);
            if ($url === '') {
                return $this->err(404, 'Item not found');
            }
            return Response::redirect($url, 302);
        }
        if (preg_match('#^/audio/(\d+)/stream#i', $sub, $m)) {
            $item = $media->item((int) $m[1]);
            if ($item === null || $item['hidden']) {
                return $this->err(404, 'Item not found');
            }
            return Response::redirect($this->streamUrl($request, (int) $m[1]), 302);
        }
        if (preg_match('#^/users/(\d+)/items/(\d+)/userdata$#i', $sub, $m)) {
            $data = $media->getUserData((int) $m[1], (int) $m[2]);
            return $this->json(200, [
                'PlaybackPositionTicks' => $data['playback_position_ticks'],
                'PlayCount' => $data['play_count'],
                'IsFavorite' => $data['is_favorite'],
                'Played' => $data['played'],
            ]);
        }
        if (preg_match('#^/users/(\d+)/playingitems/(\d+)$#i', $sub, $m)) {
            $body = $request->json();
            $ticks = (int) ($body['PositionTicks'] ?? $request->int('PositionTicks', 0));
            $media->saveProgress((int) $m[1], (int) $m[2], $ticks, false);
            return new Response();
        }
        if (preg_match('#^/users/(\d+)/playeditems/(\d+)$#i', $sub, $m)) {
            if ($method === 'POST') {
                $media->saveProgress((int) $m[1], (int) $m[2], 0, true);
                return new Response();
            }
            if ($method === 'DELETE') {
                $media->saveProgress((int) $m[1], (int) $m[2], 0, false);
                return new Response();
            }
        }
        if (preg_match('#^/users/(\d+)/items/resume$#i', $sub, $m) && $method === 'GET') {
            $rows = $media->resumeItems((int) $m[1]);
            $items = array_map(fn (array $it): array => $this->embyItem($it), $rows);
            return $this->json(200, ['Items' => $items, 'TotalRecordCount' => count($items), 'StartIndex' => 0]);
        }
        if (preg_match('#^/users/(\d+)/items/(\d+)$#i', $sub, $m) && $method === 'GET') {
            $item = $media->item((int) $m[2]);
            if ($item === null || $item['hidden']) {
                return $this->err(404, 'Item not found');
            }
            return $this->json(200, $this->embyItem($item));
        }
        if (preg_match('#^/users/(\d+)/favoriteitems/(\d+)$#i', $sub, $m)) {
            $item = $media->item((int) $m[2]);
            if ($item === null) {
                return $this->err(404, 'Item not found');
            }
            $fav = $method !== 'DELETE';
            $data = $media->setFavorite((int) $m[1], (int) $m[2], $fav);
            return $this->json(200, ['IsFavorite' => $data['is_favorite'], 'PlaybackPositionTicks' => $data['playback_position_ticks'], 'Played' => $data['played']]);
        }
        return $this->err(404, 'Not found: ' . $sub);
    }
}
