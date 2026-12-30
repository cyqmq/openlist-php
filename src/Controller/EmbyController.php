<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Fs\MediaService;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\EmbyAuth;
use OpenList\Support\EmbyEventQueue;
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
    private ?EmbyEventQueue $eventQueue = null;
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

    private function noContent(): Response
    {
        $resp = new Response();
        $resp->status = 204;
        $resp->body = '';
        return $resp;
    }

    private function events(): EmbyEventQueue
    {
        if ($this->eventQueue === null) {
            $this->eventQueue = new EmbyEventQueue($this->app->config->dataDir);
        }
        return $this->eventQueue;
    }

    /** Queue an event without ever letting spool I/O fail the HTTP request. */
    private function queueEvent(string $type, int $userId, array $message): void
    {
        try {
            $message['MessageType'] = $type;
            $this->events()->enqueue($type, $userId, $message);
        } catch (\Throwable) {
            // Best effort only; API responses stay unchanged.
        }
    }

    /**
     * Resolve client/session metadata from headers, query and JSON body.
     *
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    private function eventContext(Request $request, int $userId, array $user): array
    {
        $info = EmbyAuth::clientInfoFromRequest($request);
        $deviceId = $info['deviceId'];
        if ($deviceId === '') {
            $deviceId = trim($request->str('DeviceId', $request->str('deviceId', '')));
        }
        $clientName = $info['client'];
        if ($clientName === '') {
            $clientName = trim($request->str('Client', $request->str('client', '')));
        }
        if ($clientName === '') {
            $clientName = 'OpenList';
        }
        $deviceName = $info['device'];
        if ($deviceName === '') {
            $deviceName = trim($request->str('DeviceName', $request->str('deviceName', $deviceId)));
        }
        if ($deviceName === '') {
            $deviceName = $clientName;
        }
        $sessionId = trim($request->str('SessionId', ''));
        if ($sessionId === '') {
            $sessionId = EmbyAuth::sessionIdFor($userId, $deviceId);
        }
        $playSessionId = trim($request->str('PlaySessionId', ''));
        if ($playSessionId === '') {
            $playSessionId = $sessionId;
        }
        $playMethod = trim($request->str('PlayMethod', ''));
        if ($playMethod === '') {
            $playMethod = 'DirectStream';
        }
        $mediaSourceId = trim($request->str('MediaSourceId', ''));
        return [
            'sessionId' => $sessionId,
            'playSessionId' => $playSessionId,
            'deviceId' => $deviceId,
            'deviceName' => $deviceName,
            'clientName' => $clientName,
            'playMethod' => $playMethod,
            'mediaSourceId' => $mediaSourceId,
            'isPaused' => $request->bool('IsPaused', false),
            'isMuted' => $request->bool('IsMuted', false),
        ];
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $ctx
     * @return array<string,mixed>
     */
    private function playStateMessage(int $positionTicks, array $ctx): array
    {
        return [
            'PositionTicks' => max(0, $positionTicks),
            'CanSeek' => true,
            'IsPaused' => (bool) $ctx['isPaused'],
            'IsMuted' => (bool) $ctx['isMuted'],
            'PlayMethod' => (string) $ctx['playMethod'],
            'PlaySessionId' => (string) $ctx['playSessionId'],
            'RepeatMode' => 'RepeatNone',
        ];
    }

    /** @param array<string,mixed> $user */
    private function userForEvent(array $authUser, int $targetUserId): array
    {
        $row = $this->app->store->userById($targetUserId);
        return $row !== null ? $row : $authUser;
    }

    /**
     * Emit a playback event plus an up-to-date Sessions snapshot when needed.
     *
     * @param array<string,mixed> $user
     */
    private function emitPlaybackEvent(
        string $type,
        int $userId,
        array $user,
        int $itemId,
        int $positionTicks,
        Request $request,
        bool $emitSessions
    ): void {
        $ctx = $this->eventContext($request, $userId, $user);
        $uid = (string) $userId;
        $item = (string) $itemId;
        $mediaSourceId = (string) $ctx['mediaSourceId'];
        if ($mediaSourceId === '') {
            $mediaSourceId = $item;
        }
        $playState = $this->playStateMessage($positionTicks, $ctx);
        $message = [
            'MessageType' => $type,
            'SessionId' => (string) $ctx['sessionId'],
            'UserId' => $uid,
            'ItemId' => $item,
            'MediaSourceId' => $mediaSourceId,
            'PlaySessionId' => (string) $ctx['playSessionId'],
            'PositionTicks' => max(0, $positionTicks),
            'PlayState' => $playState,
            'PlayMethod' => (string) $ctx['playMethod'],
            'IsPaused' => (bool) $ctx['isPaused'],
            'DeviceId' => (string) $ctx['deviceId'],
            'DeviceName' => (string) $ctx['deviceName'],
            'ClientName' => (string) $ctx['clientName'],
        ];
        if (($itemName = $request->str('ItemName', '')) !== '') {
            $message['ItemName'] = $itemName;
        }
        $this->queueEvent($type, $userId, $message);

        if ($emitSessions) {
            $stopped = $type === 'PlaybackStopped';
            $this->emitSessionsEvent($userId, $user, $ctx, $stopped ? null : $itemId, $stopped ? 0 : $positionTicks);
        }
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed>|null $ctx
     */
    private function emitSessionsEvent(
        int $userId,
        array $user,
        ?array $ctx = null,
        ?int $itemId = null,
        int $positionTicks = 0,
        ?Request $request = null
    ): void {
        if ($ctx === null) {
            $ctx = $this->eventContext($request ?? new Request(), $userId, $user);
        }
        $uid = (string) $userId;
        $nowPlaying = null;
        if ($itemId !== null) {
            $nowPlaying = [
                'Id' => (string) $itemId,
                'ServerId' => self::SERVER_ID,
                'Type' => 'Video',
            ];
        }
        $data = [
            'Id' => (string) $ctx['sessionId'],
            'UserId' => $uid,
            'UserName' => (string) ($user['username'] ?? ''),
            'DeviceId' => (string) $ctx['deviceId'],
            'DeviceName' => (string) $ctx['deviceName'],
            'Client' => (string) $ctx['clientName'],
            'ApplicationVersion' => '1.0.0',
            'LastActivityDate' => gmdate('Y-m-d\TH:i:s\Z'),
            'NowPlayingItem' => $nowPlaying,
            'PlayState' => $this->playStateMessage($positionTicks, $ctx),
        ];
        $message = [
            'MessageType' => 'Sessions',
            'SessionId' => (string) $ctx['sessionId'],
            'UserId' => $uid,
            'ItemId' => $itemId !== null ? (string) $itemId : '',
            'PositionTicks' => max(0, $positionTicks),
            'PlayState' => $this->playStateMessage($positionTicks, $ctx),
            'Data' => [$data],
        ];
        $this->queueEvent('Sessions', $userId, $message);
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $data
     */
    private function emitUserDataEvent(int $userId, array $user, int $itemId, array $data, Request $request): void
    {
        $ctx = $this->eventContext($request, $userId, $user);
        $uid = (string) $userId;
        $message = [
            'MessageType' => 'UserDataChanged',
            'SessionId' => (string) $ctx['sessionId'],
            'UserId' => $uid,
            'ItemId' => (string) $itemId,
            'UserDataList' => [[
                'UserId' => $uid,
                'ItemId' => (string) $itemId,
                'IsFavorite' => (bool) ($data['is_favorite'] ?? false),
                'Played' => (bool) ($data['played'] ?? false),
                'PlaybackPositionTicks' => (int) ($data['playback_position_ticks'] ?? 0),
                'PlayCount' => (int) ($data['play_count'] ?? 0),
            ]],
        ];
        $this->queueEvent('UserDataChanged', $userId, $message);
    }

    private function tokenFromRequest(Request $request): string
    {
        return EmbyAuth::tokenFromRequest($request);
    }

    /** @return array<string,mixed>|null */
    private function authUser(Request $request): ?array
    {
        return EmbyAuth::userFromRequest($this->app, $request);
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

        // Standard Emby playback session reporting endpoints.
        if (preg_match('#^/sessions/playing(?:/([^/]+))?$#i', $sub, $m)) {
            $action = strtolower(trim((string) ($m[1] ?? '')));
            if ($action === 'ping') {
                return $this->noContent();
            }
            if ($action === '' && $method !== 'POST' && $method !== 'DELETE') {
                return $this->err(405, 'Method Not Allowed');
            }
            if ($action !== '' && !in_array($action, ['start', 'progress', 'stopped', 'stop'], true)) {
                return $this->noContent();
            }
            $body = $request->json();
            $rawItem = $body['ItemId'] ?? $body['ItemID'] ?? $request->str('ItemId', $request->str('ItemID', ''));
            if (!is_scalar($rawItem)) {
                $rawItem = '';
            }
            $itemId = (int) $rawItem;
            if ($itemId <= 0) {
                return $this->noContent();
            }
            $item = $media->item($itemId);
            if ($item === null || !empty($item['hidden'])) {
                return $this->noContent();
            }
            $ticks = (int) ($body['PositionTicks'] ?? $request->int('PositionTicks', 0));
            $stopped = $action === 'stopped' || $action === 'stop' || $method === 'DELETE';
            $userId = (int) ($user['id'] ?? 0);
            $media->saveProgress($userId, $itemId, $ticks, false);
            $type = $stopped ? 'PlaybackStopped' : ($action === 'progress' ? 'PlaybackProgress' : 'PlaybackStart');
            $this->emitPlaybackEvent(
                $type,
                $userId,
                $user,
                $itemId,
                $ticks,
                $request,
                $stopped || $type === 'PlaybackStart'
            );
            return $this->noContent();
        }
        if (preg_match('#^/sessions/capabilities(?:/full)?$#i', $sub)) {
            if ($method === 'POST' || $method === 'DELETE') {
                $userId = (int) ($user['id'] ?? 0);
                $this->emitSessionsEvent($userId, $user, null, null, 0, $request);
            }
            return $this->noContent();
        }
        if ($lower === '/sessions/logout' && $method === 'POST') {
            $userId = (int) ($user['id'] ?? 0);
            $this->emitSessionsEvent($userId, $user, null, null, 0, $request);
            return $this->noContent();
        }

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
        if (preg_match('#^/users/(\d+)/playingitems/(\d+)(/progress)?$#i', $sub, $m)) {
            $targetUserId = (int) $m[1];
            $itemId = (int) $m[2];
            $isProgress = isset($m[3]) && $m[3] !== '';
            $body = $request->json();
            $ticks = (int) ($body['PositionTicks'] ?? $request->int('PositionTicks', 0));
            $before = $media->getUserData($targetUserId, $itemId);
            $media->saveProgress($targetUserId, $itemId, $ticks, false);
            $eventUser = $this->userForEvent($user, $targetUserId);
            $stopped = $method === 'DELETE';
            if ($stopped) {
                $type = 'PlaybackStopped';
            } elseif ($isProgress || (int) ($before['playback_position_ticks'] ?? 0) > 0 || !empty($before['played'])) {
                $type = 'PlaybackProgress';
            } else {
                $type = 'PlaybackStart';
            }
            $this->emitPlaybackEvent(
                $type,
                $targetUserId,
                $eventUser,
                $itemId,
                $ticks,
                $request,
                $stopped || $type === 'PlaybackStart'
            );
            return new Response();
        }
        if (preg_match('#^/users/(\d+)/playeditems/(\d+)$#i', $sub, $m)) {
            $targetUserId = (int) $m[1];
            $itemId = (int) $m[2];
            if ($method === 'POST') {
                $data = $media->saveProgress($targetUserId, $itemId, 0, true);
                $eventUser = $this->userForEvent($user, $targetUserId);
                $this->emitUserDataEvent($targetUserId, $eventUser, $itemId, $data, $request);
                return new Response();
            }
            if ($method === 'DELETE') {
                $data = $media->saveProgress($targetUserId, $itemId, 0, false);
                $eventUser = $this->userForEvent($user, $targetUserId);
                $this->emitUserDataEvent($targetUserId, $eventUser, $itemId, $data, $request);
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
            $targetUserId = (int) $m[1];
            $fav = $method !== 'DELETE';
            $data = $media->setFavorite($targetUserId, (int) $m[2], $fav);
            $eventUser = $this->userForEvent($user, $targetUserId);
            $this->emitUserDataEvent($targetUserId, $eventUser, (int) $m[2], $data, $request);
            return $this->json(200, ['IsFavorite' => $data['is_favorite'], 'PlaybackPositionTicks' => $data['playback_position_ticks'], 'Played' => $data['played']]);
        }
        return $this->err(404, 'Not found: ' . $sub);
    }
}
