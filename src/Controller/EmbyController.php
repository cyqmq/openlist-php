<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Fs\MediaExtraService;
use OpenList\Fs\MediaService;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\EmbyAuth;
use OpenList\Support\EmbyDeviceStore;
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
    private const VERSION = '4.8.0';

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function enabled(): bool
    {
        return $this->app->settings->getBool('media_enabled') && $this->app->settings->getBool('media_emby_enabled');
    }

    private function devices(): EmbyDeviceStore
    {
        return new EmbyDeviceStore($this->app);
    }

    /**
     * Stable per-user GUID matching Go's embyUserGUID() so clients carrying a
     * GUID from a shared Go data.db can still resolve their own user.
     */
    public static function userGuid(int $id): string
    {
        return md5('openlist-emby-id:user-' . $id);
    }

    /**
     * Emby UserDto shape with the full Policy and Configuration defaults
     * expected by strict Emby clients (port of Go embyUserDtoOf).
     *
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    private function userDto(array $user): array
    {
        $isAdmin = Users::isAdmin($user);
        $hasPassword = trim((string) ($user['pwd_hash'] ?? '')) !== '';
        $policy = [
            'IsAdministrator' => $isAdmin,
            'IsDisabled' => (bool) ($user['disabled'] ?? false),
            'IsHidden' => false,
            'EnableMediaPlayback' => true,
            'EnableAudioPlaybackTranscoding' => true,
            'EnableVideoPlaybackTranscoding' => true,
            'EnablePlaybackRemuxing' => true,
            'EnableContentDownloading' => true,
            'EnableSyncTranscoding' => true,
            'EnableSubtitleDownloading' => true,
            'EnableSubtitleManagement' => true,
            'EnableRemoteControlOfOtherUsers' => false,
            'EnableSharedDeviceControl' => true,
            'EnableRemoteAccess' => true,
            'EnableLiveTvManagement' => false,
            'EnableLiveTvAccess' => false,
            'EnableAllChannels' => true,
            'EnableAllFolders' => true,
            'EnableAllDevices' => true,
            'ForceRemoteSourceTranscoding' => false,
            'EnabledFolders' => [],
            'EnabledChannels' => [],
            'EnabledDevices' => [],
            'BlockedChannels' => [],
            'BlockedMediaFolders' => [],
            'BlockedTags' => [],
            'AllowedTags' => [],
            'MaxParentalRating' => null,
            'AuthenticationProviderId' => 'Default',
            'PasswordResetProviderId' => 'Default',
        ];
        $configuration = [
            'AudioLanguagePreference' => '',
            'PlayDefaultAudioTrack' => true,
            'SubtitleLanguagePreference' => '',
            'DisplayMissingEpisodes' => false,
            'GroupedFolders' => [],
            'SubtitleMode' => 'Default',
            'DisplayCollectionsView' => false,
            'EnableLocalPassword' => false,
            'OrderedViews' => [],
            'LatestItemsExcludes' => [],
            'MyMediaExcludes' => [],
            'HidePlayedInLatest' => true,
            'RememberAudioSelections' => true,
            'RememberSubtitleSelections' => true,
            'EnableNextEpisodeAutoPlay' => true,
        ];
        return [
            'Name' => (string) ($user['username'] ?? ''),
            'ServerId' => self::SERVER_ID,
            'Id' => (string) ((int) ($user['id'] ?? 0)),
            'HasPassword' => $hasPassword,
            'HasConfiguredPassword' => $hasPassword,
            'Configuration' => $configuration,
            'Policy' => $policy,
            'IsAdministrator' => $isAdmin,
            'IsDisabled' => (bool) ($user['disabled'] ?? false),
        ];
    }

    /** @return array<string,mixed> */
    private function systemInfo(Request $request, bool $public = false): array
    {
        $name = $this->app->settings->get('site_title') ?: 'OpenList';
        $data = [
            'ServerName' => $name,
            'Version' => self::VERSION,
            'ProductName' => 'Emby Server',
            'Id' => self::SERVER_ID,
            'OperatingSystem' => PHP_OS_FAMILY,
            'OperatingSystemDisplayName' => PHP_OS_FAMILY,
            'LocalAddress' => $this->app->apiUrl($request),
            'WebPath' => '',
            'StartupWizardCompleted' => true,
        ];
        if ($public) {
            return $data;
        }
        return $data + [
            'HasPendingRestart' => false,
            'IsShuttingDown' => false,
            'SupportsLibraryMonitor' => false,
            'CanSelfRestart' => false,
            'CanLaunchWebBrowser' => false,
            'SupportsHttps' => false,
            'HasUpdateAvailable' => false,
            'EncoderLocation' => 'System',
            'SystemArchitecture' => strtoupper(PHP_INT_SIZE === 8 ? 'X64' : 'X86'),
            'SystemUpdateLevel' => 'Release',
            'HttpServerPortNumber' => 0,
            'HttpsPortNumber' => 0,
            'ProgramDataPath' => '',
            'ItemsByNamePath' => '',
            'CachePath' => '',
            'LogPath' => '',
            'InternalMetadataPath' => '',
            'TranscodingTempPath' => '',
        ];
    }

    private function isLocalRequest(Request $request): bool
    {
        $ip = $request->clientIp();
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /**
     * Read login credentials from JSON, form or query (Go embyReadAuthBody).
     *
     * @return array{0:string,1:string}
     */
    private function readAuthBody(Request $request): array
    {
        $username = '';
        $password = '';
        if ($request->isJson()) {
            $body = $request->json();
            $username = trim((string) ($body['Username'] ?? $body['username'] ?? ''));
            $password = (string) ($body['Pw'] ?? $body['Password'] ?? $body['password'] ?? '');
        } elseif ($request->isForm()) {
            $form = $request->form();
            $username = trim((string) ($form['Username'] ?? $form['username'] ?? ''));
            $password = (string) ($form['Pw'] ?? $form['Password'] ?? $form['password'] ?? '');
        }
        if ($username === '') {
            $username = trim($request->str('Username', $request->str('username', '')));
        }
        if ($password === '') {
            $password = $request->str('Pw', $request->str('Password', $request->str('password', '')));
        }
        return [$username, trim($password)];
    }

    /** Resolve a numeric ID or Go-style Emby user GUID to a local user id. */
    private function resolveUserId(string $raw): ?int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (ctype_digit($raw) && (int) $raw > 0) {
            $u = $this->app->store->userById((int) $raw);
            return $u !== null ? (int) $u['id'] : null;
        }
        [$rows] = $this->app->store->users(1, 1000);
        foreach ($rows as $u) {
            if (hash_equals(self::userGuid((int) $u['id']), strtolower($raw))) {
                return (int) $u['id'];
            }
        }
        return null;
    }

    /**
     * Verify the login secret (OpenList password or a media application key)
     * and issue a persisted Emby device token (Go embyCompleteAuth).
     *
     * @param array<string,mixed> $user
     */
    private function completeAuth(Request $request, array $user, string $password): Response
    {
        $extra = new MediaExtraService($this->app);
        $keyRecord = $password !== '' ? $extra->lookupAppKeyRecord($password) : null;
        $appKeyId = 0;
        if ($keyRecord !== null) {
            if ((int) ($keyRecord['user']['id'] ?? 0) !== (int) ($user['id'] ?? 0)) {
                return $this->err(401, 'Invalid username or password');
            }
            $appKeyId = (int) ($keyRecord['id'] ?? 0);
        } elseif (trim((string) ($user['otp_secret'] ?? '')) !== '') {
            return $this->err(403, 'Accounts with two-factor authentication must use an app key');
        } elseif (!Users::validateRawPassword($user, $password)) {
            return $this->err(401, 'Invalid username or password');
        }
        $info = EmbyAuth::clientInfoFromRequest($request);
        $deviceId = $info['deviceId'] !== '' ? $info['deviceId'] : trim($request->str('DeviceId', $request->str('deviceId', '')));
        $deviceName = $info['device'] !== '' ? $info['device'] : trim($request->str('DeviceName', $request->str('deviceName', '')));
        $client = $info['client'] !== '' ? $info['client'] : trim($request->str('Client', $request->str('client', '')));
        $version = $info['version'] !== '' ? $info['version'] : trim($request->str('Version', $request->str('version', '')));
        $token = $this->devices()->create((int) $user['id'], [
            'deviceId' => $deviceId,
            'deviceName' => $deviceName,
            'client' => $client,
            'version' => $version,
            'appKeyId' => $appKeyId,
        ]);
        return $this->json(200, [
            'User' => $this->userDto($user),
            'AccessToken' => $token,
            'ServerId' => self::SERVER_ID,
        ]);
    }

    /**
     * Build the Emby Sessions list from persisted device sessions (latest
     * login per user/device), filtered to the caller unless admin.
     *
     * @param array<string,mixed> $current
     * @return array<int,array<string,mixed>>
     */
    private function sessionList(array $current): array
    {
        $isAdmin = Users::isAdmin($current);
        $seen = [];
        $out = [];
        foreach ($this->devices()->all() as $dev) {
            $uid = (int) $dev['user_id'];
            if (!$isAdmin && $uid !== (int) ($current['id'] ?? 0)) {
                continue;
            }
            $deviceId = (string) $dev['device_id'];
            $key = $uid . '|' . $deviceId;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $row = $this->app->store->userById($uid);
            if ($row === null || !empty($row['disabled'])) {
                continue;
            }
            $lastSeen = (int) ($dev['last_seen_at'] ?? 0);
            $out[] = [
                'Id' => EmbyAuth::sessionIdFor($uid, $deviceId),
                'UserId' => (string) $uid,
                'UserName' => (string) ($row['username'] ?? ''),
                'DeviceId' => $deviceId,
                'DeviceName' => (string) $dev['device_name'],
                'Client' => (string) $dev['client'],
                'ApplicationVersion' => (string) $dev['version'],
                'LastActivityDate' => gmdate('Y-m-d\TH:i:s\Z', $lastSeen > 0 ? $lastSeen : time()),
                'NowPlayingItem' => null,
                'PlayState' => [
                    'PositionTicks' => 0,
                    'CanSeek' => true,
                    'IsPaused' => false,
                    'IsMuted' => false,
                    'PlayMethod' => 'DirectStream',
                    'PlaySessionId' => '',
                    'RepeatMode' => 'RepeatNone',
                ],
                'SupportsRemoteControl' => false,
            ];
        }
        return $out;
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

    private function emptyQuery(): Response
    {
        return $this->json(200, ['Items' => [], 'TotalRecordCount' => 0, 'StartIndex' => 0]);
    }

    /** Safe public server configuration subset for clients probing /System/Configuration. */
    private function publicConfiguration(): array
    {
        return [
            'IsStartupWizardCompleted' => true,
            'ServerName' => $this->app->settings->get('site_title') ?: 'OpenList',
            'Version' => self::VERSION,
            'ProductName' => 'Emby Server',
            'EnableCaseSensitiveItemIds' => true,
            'EnableNormalizedItemByNameIds' => true,
            'EnableLocalPassword' => false,
            'EnableMeasurement' => false,
            'EnableRealtimeMonitor' => false,
            'EnableRemoteAccess' => true,
            'EnableResponseCompression' => false,
            'LibraryMonitorDelay' => 60,
            'PreferredMetadataLanguage' => 'en',
            'PreferredMetadataCountryCode' => 'US',
            'QuickConnectAvailable' => false,
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function virtualFolders(MediaService $media): array
    {
        $out = [];
        foreach ($media->scanPaths() as $p) {
            $collection = match ((string) $p['media_type']) {
                'video' => 'movies',
                'music' => 'music',
                'image' => 'homevideos',
                'book' => 'books',
                default => 'movies',
            };
            $out[] = [
                'Name' => (string) (($p['name'] ?? '') !== '' ? $p['name'] : Path::base((string) $p['path'])),
                'ItemId' => 'libpath-' . (string) $p['id'],
                'CollectionType' => $collection,
                'Locations' => [(string) $p['path']],
                'LibraryOptions' => ['PathInfos' => [['Path' => (string) $p['path']]]],
            ];
        }
        return $out;
    }

    /**
     * Partial UserData update (Go embyUpdateUserData), persisted through MediaService.
     */
    private function updateUserData(Request $request, MediaService $media, int $userId, int $itemId): Response
    {
        $item = $media->item($itemId);
        if ($item === null || !empty($item['hidden'])) {
            return $this->err(404, 'Item not found');
        }
        $body = $request->json();
        $cur = $media->getUserData($userId, $itemId);
        $curPlayed = (bool) $cur['played'];
        $curTicks = (int) $cur['playback_position_ticks'];
        $curCount = (int) $cur['play_count'];

        $hasPlayed = array_key_exists('Played', $body) && is_bool($body['Played']);
        $hasFavorite = array_key_exists('IsFavorite', $body) && is_bool($body['IsFavorite']);
        $hasTicks = array_key_exists('PlaybackPositionTicks', $body)
            && (is_int($body['PlaybackPositionTicks']) || is_float($body['PlaybackPositionTicks']));
        $hasCount = array_key_exists('PlayCount', $body)
            && (is_int($body['PlayCount']) || is_float($body['PlayCount']));

        $played = $hasPlayed ? (bool) $body['Played'] : $curPlayed;
        $ticks = $hasTicks ? max(0, (int) $body['PlaybackPositionTicks']) : $curTicks;
        if ($hasPlayed && $played && !$hasTicks) {
            // Go resets the position when marking played, then applies an explicit ticks value.
            $ticks = 0;
        }
        $playCount = $hasCount ? max(0, (int) $body['PlayCount']) : $curCount;

        if ($hasFavorite) {
            $media->setFavorite($userId, $itemId, (bool) $body['IsFavorite']);
        }
        if ($hasPlayed || $hasTicks) {
            $media->saveProgress($userId, $itemId, $ticks, $played);
        }

        $after = $media->getUserData($userId, $itemId);
        if ((int) $after['play_count'] !== $playCount) {
            // MediaService has no exact setter for play_count; persist the explicit value directly.
            $table = $this->app->store->table('media_user_data');
            $st = $this->app->store->pdo()->prepare('INSERT INTO ' . $table . ' ("user_id","item_id","playback_position_ticks","play_count","is_favorite","played","rating","updated_at") VALUES (?,?,?,?,?,?,?,?)
                ON CONFLICT("user_id","item_id") DO UPDATE SET "play_count"=excluded."play_count","updated_at"=excluded."updated_at"');
            $st->execute([
                $userId,
                $itemId,
                (int) $after['playback_position_ticks'],
                $playCount,
                $after['is_favorite'] ? 1 : 0,
                $after['played'] ? 1 : 0,
                (int) ($after['rating'] ?? 0),
                time(),
            ]);
            $after = $media->getUserData($userId, $itemId);
        }

        return $this->json(200, [
            'PlaybackPositionTicks' => $after['playback_position_ticks'],
            'PlayCount' => $after['play_count'],
            'IsFavorite' => $after['is_favorite'],
            'Played' => $after['played'],
        ]);
    }

    public function handle(Request $request, string $prefix, string $sub): Response
    {
        if (!$this->enabled()) {
            return $this->err(404, 'Emby API is not enabled');
        }
        $method = strtoupper($request->method);
        $sub = '/' . trim($sub, '/');
        // Clients configured with .../@emby sometimes append /emby or /mediabrowser.
        if (preg_match('#^/(?:emby|mediabrowser)(/.*)?$#i', $sub, $pm)) {
            $sub = '/' . trim((string) ($pm[1] ?? ''), '/');
        }
        $lower = strtolower($sub);
        if ($lower === '/embywebsocket') {
            return $this->webSocketHandshake($request);
        }
        if ($sub === '/') {
            return $this->json(200, ['Service' => 'OpenList', 'Version' => self::VERSION]);
        }

        // Public endpoints (no token required), matching Go's EmbyAPI switch.
        if ($lower === '/system/info/public' && $method === 'GET') {
            return $this->json(200, $this->systemInfo($request, true));
        }
        if ($lower === '/system/ping' && $method === 'GET') {
            return Response::raw('Emby Server', 'text/plain; charset=utf-8', 200);
        }
        if (($lower === '/system/configuration/public' || $lower === '/branding/configuration') && $method === 'GET') {
            return Response::raw('{}', 'application/json; charset=utf-8', 200);
        }
        if ($lower === '/system/info' && $method === 'GET') {
            return $this->json(200, $this->systemInfo($request));
        }
        if ($lower === '/system/endpoint' && $method === 'GET') {
            $local = $this->isLocalRequest($request);
            return $this->json(200, ['IsLocal' => $local, 'IsInNetwork' => $local]);
        }
        if ($lower === '/localization/options' && $method === 'GET') {
            return $this->json(200, []);
        }
        if (str_starts_with($lower, '/sync')) {
            return $method === 'GET' ? $this->json(200, []) : $this->noContent();
        }
        if ($lower === '/users/public' && $method === 'GET') {
            $out = [];
            [$userRows] = $this->app->store->users(1, 1000);
            foreach ($userRows as $u) {
                if (!empty($u['disabled']) || Users::isGuest($u)) {
                    continue;
                }
                $out[] = $this->userDto($u);
            }
            return $this->json(200, $out);
        }
        if ($lower === '/users/authenticatebyname' && $method === 'POST') {
            [$username, $password] = $this->readAuthBody($request);
            if ($username === '' || $password === '') {
                return $this->err(401, 'Invalid username or password');
            }
            $user = $this->app->store->userByName($username);
            if ($user === null || !empty($user['disabled']) || Users::isGuest($user)) {
                return $this->err(401, 'Invalid username or password');
            }
            return $this->completeAuth($request, $user, $password);
        }
        if (preg_match('#^/users/([^/]+)/authenticate$#i', $sub, $m) && $method === 'POST') {
            $uid = $this->resolveUserId((string) $m[1]);
            $user = $uid !== null ? $this->app->store->userById($uid) : null;
            if ($user === null || !empty($user['disabled']) || Users::isGuest($user)) {
                return $this->err(401, 'Invalid username or password');
            }
            [, $password] = $this->readAuthBody($request);
            if ($password === '') {
                return $this->err(401, 'Invalid username or password');
            }
            return $this->completeAuth($request, $user, $password);
        }

        // Public collection probes used while opening the movie library / login pages (Go).
        if ($method === 'GET' && ($lower === '/movies/recommendations' || $lower === '/items/prefixes')) {
            return $this->json(200, []);
        }

        $user = $this->authUser($request);
        if ($user === null) {
            // These endpoints are probes/telemetry on Go and must not 401.
            if (preg_match('#^/sessions/playing(?:/.*)?$#i', $sub) || preg_match('#^/sessions/capabilities(?:/full)?$#i', $sub)) {
                return $this->noContent();
            }
            return $this->err(401, 'Access token is invalid or expired');
        }
        $media = new MediaService($this->app);

        if ($lower === '/sessions' && $method === 'GET') {
            return $this->json(200, $this->sessionList($user));
        }
        if ($lower === '/scheduledtasks' && $method === 'GET') {
            return $this->json(200, []);
        }
        if ($lower === '/system/configuration' && $method === 'GET') {
            return $this->json(200, $this->publicConfiguration());
        }
        if ($lower === '/search/hints' && $method === 'GET') {
            $term = trim($request->str('SearchTerm', ''));
            $limit = max(1, min(100, $request->int('Limit', 20)));
            $start = max(0, $request->int('StartIndex', 0));
            $res = $media->items(null, 1, max(1, $limit + $start), $term, 0, '');
            $slice = array_slice($res['content'], $start, $limit);
            $items = array_map(fn (array $it): array => $this->embyItem($it), $slice);
            return $this->json(200, ['Items' => $items, 'TotalRecordCount' => $res['total'], 'StartIndex' => $start]);
        }
        if ($method === 'GET' && in_array($lower, [
            '/genres', '/musicgenres', '/studios', '/tags', '/officialratings', '/years',
            '/collections', '/playlists', '/trailers', '/channels',
        ], true)) {
            return $this->emptyQuery();
        }
        if ($lower === '/system/activitylog/entries' && $method === 'GET') {
            return $this->json(200, ['Items' => [], 'TotalRecordCount' => 0, 'StartIndex' => 0]);
        }
        if (str_starts_with($lower, '/livetv') && $method === 'GET') {
            return $this->json(200, ['Items' => [], 'TotalRecordCount' => 0, 'StartIndex' => 0]);
        }
        if (preg_match('#^/usersettings/[^/]+$#i', $sub)) {
            if ($method === 'GET') {
                return $this->json(200, ['Screensaver' => new \stdClass(), 'HomeSections' => [], 'Playback' => new \stdClass()]);
            }
            return $this->noContent();
        }
        if (preg_match('#^/displaypreferences/[^/]+$#i', $sub)) {
            if ($method === 'GET') {
                return $this->json(200, [
                    'Id' => 'usersettings',
                    'ViewType' => '',
                    'SortBy' => 'SortName',
                    'IndexBy' => '',
                    'RememberIndexing' => false,
                    'PrimaryImageHeight' => 250,
                    'PrimaryImageWidth' => 250,
                    'CustomPrefs' => ['homeSections' => ''],
                    'ScrollDirection' => 'Horizontal',
                    'ShowBackdrop' => true,
                    'RememberSorting' => false,
                    'SortOrder' => 'Ascending',
                    'ShowSidebar' => false,
                    'Client' => 'emby',
                ]);
            }
            return $this->noContent();
        }
        if ($lower === '/users' && $method === 'GET') {
            $rows = [];
            $isAdmin = Users::isAdmin($user);
            [$userRows] = $this->app->store->users(1, 1000);
            foreach ($userRows as $u) {
                if (Users::isGuest($u)) {
                    continue;
                }
                if (!$isAdmin && (int) $u['id'] !== (int) ($user['id'] ?? 0)) {
                    continue;
                }
                $rows[] = $this->userDto($u);
            }
            return $this->json(200, $rows);
        }
        if ($lower === '/users/query' && $method === 'GET') {
            $rows = [];
            [$userRows] = $this->app->store->users(1, 1000);
            foreach ($userRows as $u) {
                if (Users::isGuest($u)) {
                    continue;
                }
                $rows[] = $this->userDto($u);
            }
            return $this->json(200, ['Items' => $rows, 'TotalRecordCount' => count($rows), 'StartIndex' => 0]);
        }
        if ($lower === '/users/me' && $method === 'GET') {
            return $this->json(200, $this->userDto($user));
        }
        if (preg_match('#^/users/([^/]+)$#i', $sub, $m) && $method === 'GET') {
            $uid = $this->resolveUserId((string) $m[1]);
            $u = $uid !== null ? $this->app->store->userById($uid) : null;
            if ($u === null) {
                return $this->err(404, 'User not found');
            }
            return $this->json(200, $this->userDto($u));
        }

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
            $token = $this->tokenFromRequest($request);
            if ($token !== '') {
                $dev = $this->devices()->findByToken($token);
                if ($dev !== null && (int) $dev['user_id'] === $userId) {
                    // Go deletes by user + DeviceId (all sessions of that device;
                    // an empty DeviceId clears every device session for the user).
                    $this->devices()->deleteByUserAndDevice($userId, (string) $dev['device_id']);
                }
            }
            $this->emitSessionsEvent($userId, $user, null, null, 0, $request);
            return $this->noContent();
        }
        if ($lower === '/items/counts' && $method === 'GET') {
            $counts = ['MovieCount' => 0, 'SeriesCount' => 0, 'EpisodeCount' => 0, 'ArtistCount' => 0, 'SongCount' => 0, 'AlbumCount' => 0, 'MusicVideoCount' => 0, 'BoxSetCount' => 0, 'BookCount' => 0];
            foreach (MediaService::TYPES as $type) {
                $counts[$type === 'video' ? 'MovieCount' : ($type === 'music' ? 'SongCount' : ($type === 'book' ? 'BookCount' : 'PhotoCount'))] = (int) $media->items($type, 1, 0)['total'];
            }
            return $this->json(200, $counts);
        }
        if ($lower === '/library/refresh' && $method === 'POST') {
            return $this->noContent();
        }
        if ($lower === '/library/selectablemediafolders' && $method === 'GET') {
            $out = [];
            foreach ($media->scanPaths() as $p) {
                $name = (string) (($p['name'] ?? '') !== '' ? $p['name'] : Path::base((string) $p['path']));
                $out[] = ['Name' => $name, 'SubFolders' => [['Name' => $name, 'Path' => (string) $p['path'], 'Id' => (string) $p['id']]]];
            }
            return $this->json(200, $out);
        }
        if (($lower === '/library/virtualfolders/query' || $lower === '/library/virtualfolders') && $method === 'GET') {
            return $this->json(200, $this->virtualFolders($media));
        }
        if (($lower === '/items/filters' || $lower === '/items/filters2') && $method === 'GET') {
            return $this->json(200, ['Genres' => [], 'Tags' => [], 'OfficialRatings' => [], 'Years' => []]);
        }
        if (($lower === '/artists' || $lower === '/artists/albumartists' || $lower === '/persons') && $method === 'GET') {
            return $this->emptyQuery();
        }
        if ($lower === '/shows/nextup' && $method === 'GET') {
            return $this->emptyQuery();
        }
        if ($method === 'GET' && preg_match('#^/shows/[^/]+/(?:seasons|episodes)$#i', $sub)) {
            return $this->emptyQuery();
        }
        if ($method === 'GET' && preg_match('#^/shows/([^/]+)$#i', $sub, $m)) {
            $sid = (string) $m[1];
            if (ctype_digit($sid)) {
                $item = $media->item((int) $sid);
                if ($item !== null && empty($item['hidden'])) {
                    return $this->json(200, $this->embyItem($item));
                }
            }
            return $this->err(404, 'Series not found');
        }
        if (preg_match('#^/users/\d+/settings$#i', $sub)) {
            if ($method === 'GET') {
                return $this->json(200, ['HomeSections' => []]);
            }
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
        if ($method === 'GET' && preg_match('#^/(?:users/\d+/)?items/\d+/(similar|suggestions|instantmix|intros)$#i', $sub)) {
            return $this->emptyQuery();
        }
        if ($method === 'GET' && preg_match('#^/(?:users/\d+/)?items/\d+/(localtrailers|specialfeatures|additionalparts|remoteimages|thememedia)$#i', $sub)) {
            return $this->json(200, []);
        }
        if ($method === 'GET' && preg_match('#^/(?:users/\d+/)?items/\d+/criticreviews$#i', $sub)) {
            return $this->json(200, ['Items' => [], 'TotalRecordCount' => 0]);
        }
        if ($method === 'GET' && preg_match('#^/(?:users/\d+/)?items/\d+/children$#i', $sub)) {
            return $this->emptyQuery();
        }
        if ($method === 'POST' && preg_match('#^/(?:users/\d+/)?items/(\d+)/refresh$#i', $sub, $m)) {
            $item = $media->item((int) $m[1]);
            if ($item !== null) {
                $sp = $media->scanPathById((int) ($item['scan_path_id'] ?? 0));
                if ($sp !== null) {
                    try {
                        $media->scan((string) ($sp['media_type'] ?? ''), (int) $sp['id']);
                    } catch (\Throwable) {
                        // Refresh is best effort; Go ignores scan errors and still returns 204.
                    }
                }
            }
            return $this->noContent();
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
        if (preg_match('#^/(?:users/\d+/)?items/(\d+)/playbackinfo$#i', $sub, $m)) {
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
            if ($method === 'GET') {
                $data = $media->getUserData((int) $m[1], (int) $m[2]);
                return $this->json(200, [
                    'PlaybackPositionTicks' => $data['playback_position_ticks'],
                    'PlayCount' => $data['play_count'],
                    'IsFavorite' => $data['is_favorite'],
                    'Played' => $data['played'],
                ]);
            }
            if ($method === 'POST' || $method === 'PUT') {
                return $this->updateUserData($request, $media, (int) $m[1], (int) $m[2]);
            }
            return $this->err(405, 'Method Not Allowed');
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
        if (preg_match('#^/users/(\d+)/playeditems/(\d+)(?:/(delete))?$#i', $sub, $m)) {
            $targetUserId = (int) $m[1];
            $itemId = (int) $m[2];
            $action = strtolower((string) ($m[3] ?? ''));
            if ($method === 'POST' || $method === 'DELETE') {
                $played = $method === 'POST' && $action !== 'delete';
                $data = $media->saveProgress($targetUserId, $itemId, 0, $played);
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
        if (preg_match('#^/users/(\d+)/favoriteitems/(\d+)(?:/(delete))?$#i', $sub, $m)) {
            $item = $media->item((int) $m[2]);
            if ($item === null) {
                return $this->err(404, 'Item not found');
            }
            $targetUserId = (int) $m[1];
            $action = strtolower((string) ($m[3] ?? ''));
            $fav = $method !== 'DELETE' && $action !== 'delete';
            $data = $media->setFavorite($targetUserId, (int) $m[2], $fav);
            $eventUser = $this->userForEvent($user, $targetUserId);
            $this->emitUserDataEvent($targetUserId, $eventUser, (int) $m[2], $data, $request);
            return $this->json(200, ['IsFavorite' => $data['is_favorite'], 'PlaybackPositionTicks' => $data['playback_position_ticks'], 'Played' => $data['played']]);
        }
        return $this->err(404, 'Not found: ' . $sub);
    }
}
