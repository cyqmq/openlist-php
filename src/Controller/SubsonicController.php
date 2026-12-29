<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Fs\MediaService;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\Path;
use OpenList\Support\Settings;

/**
 * Minimal OpenSubsonic/Subsonic API mounted at /@rest.
 * Supports ping, music folders, artists/albums/songs, album lists, search,
 * stream redirects, scrobble and scan status backed by the media library.
 * JSON responses (f=json) and XML responses are supported.
 */
final class SubsonicController
{
    private App $app;
    private const VERSION = '1.16.1';

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function enabled(): bool
    {
        return $this->app->settings->getBool('media_enabled') && $this->app->settings->getBool('media_subsonic_enabled');
    }

    private static function xmlEscape(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function toXml(string $name, mixed $value): string
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                $out = '';
                foreach ($value as $v) {
                    $out .= self::toXml($name, $v);
                }
                return $out;
            }
            $out = '<' . $name . '>';
            foreach ($value as $k => $v) {
                $out .= self::toXml((string) $k, $v);
            }
            return $out . '</' . $name . '>';
        }
        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        }
        return '<' . $name . '>' . self::xmlEscape((string) $value) . '</' . $name . '>';
    }

    private function respond(array $data, Request $request): Response
    {
        $body = ['status' => 'ok', 'version' => self::VERSION, 'type' => 'openlist', 'serverVersion' => Settings::VERSION_STRING, 'openSubsonic' => true] + $data;
        if ($request->str('f') === 'json') {
            return Response::raw((string) json_encode(['subsonic-response' => $body], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json; charset=utf-8');
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?><subsonic-response xmlns="http://subsonic.org/restapi" status="ok" version="' . self::VERSION . '" type="openlist" serverVersion="' . self::xmlEscape(Settings::VERSION_STRING) . '" openSubsonic="true">';
        foreach ($data as $k => $v) {
            $xml .= self::toXml((string) $k, $v);
        }
        return Response::raw($xml . '</subsonic-response>', 'application/xml; charset=utf-8');
    }

    private function error(int $code, string $message, Request $request): Response
    {
        $data = ['status' => 'failed', 'version' => self::VERSION, 'type' => 'openlist', 'serverVersion' => Settings::VERSION_STRING, 'openSubsonic' => true, 'error' => ['code' => $code, 'message' => $message]];
        if ($request->str('f') === 'json') {
            return Response::raw((string) json_encode(['subsonic-response' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json; charset=utf-8');
        }
        return Response::raw('<?xml version="1.0" encoding="UTF-8"?><subsonic-response xmlns="http://subsonic.org/restapi" status="failed" version="' . self::VERSION . '" type="openlist" serverVersion="' . self::xmlEscape(Settings::VERSION_STRING) . '" openSubsonic="true"><error code="' . $code . '" message="' . self::xmlEscape($message) . '"/></subsonic-response>', 'application/xml; charset=utf-8');
    }

    /** @return array<string,mixed>|null */
    private function auth(Request $request): ?array
    {
        $u = $request->str('u');
        $p = $request->str('p');
        if ($u !== '') {
            if (str_starts_with($p, 'enc:')) {
                $decoded = base64_decode(substr($p, 4), true);
                $p = $decoded === false ? '' : $decoded;
            }
            $user = $this->app->store->userByName($u);
            if ($user !== null && empty($user['disabled']) && $p !== '' && Users::validateRawPassword($user, $p)) {
                return $user;
            }
        }
        $apiKey = $request->str('apiKey', $request->str('api_key'));
        if ($apiKey !== '' && hash_equals($this->app->settings->get('token'), $apiKey)) {
            return ['id' => 0, 'username' => 'admin', 'role' => Users::ROLE_ADMIN, 'disabled' => false, 'base_path' => '/'];
        }
        return null;
    }

    /** @param array<string,mixed> $item */
    private function song(array $item): array
    {
        $ext = Path::ext((string) $item['file_name']);
        $folder = (string) $item['folder_path'];
        $albumId = (string) sprintf('%u', crc32($folder));
        return [
            'id' => (string) $item['id'],
            'parent' => $albumId,
            'isDir' => false,
            'title' => (string) ($item['title'] !== '' ? $item['title'] : $item['file_name']),
            'album' => (string) (($item['album'] ?? '') !== '' ? $item['album'] : (Path::base($folder) ?: 'Unknown')),
            'artist' => (string) (($item['artist'] ?? '') !== '' ? $item['artist'] : (Path::base(Path::dir($folder)) ?: 'Unknown')),
            'albumId' => $albumId,
            'artistId' => (string) sprintf('%u', crc32(Path::dir($folder))),
            'type' => 'music',
            'suffix' => $ext,
            'size' => (int) $item['file_size'],
            'contentType' => (string) ($item['mime_type'] ?: 'audio/mpeg'),
            'path' => (string) $item['full_path'],
            'isVideo' => false,
            'created' => (string) $item['created_at'],
        ];
    }

    /** @return array<string,array{name:string,songs:array<int,array<string,mixed>>}> */
    private function musicAlbums(): array
    {
        $media = new MediaService($this->app);
        $all = $media->items('music', 1, 200, '', 0, '');
        $albums = [];
        foreach ($all['content'] as $item) {
            $folder = (string) $item['folder_path'];
            $id = (string) sprintf('%u', crc32($folder));
            if (!isset($albums[$id])) {
                $song0 = $this->song($item);
                $albums[$id] = ['name' => $song0['album'], 'artist' => $song0['artist'], 'songs' => []];
            }
            $albums[$id]['songs'][] = $this->song($item);
        }
        return $albums;
    }

    public function handle(Request $request, string $sub): Response
    {
        if (!$this->enabled()) {
            return $this->error(40, 'Subsonic API is not enabled', $request);
        }
        $endpoint = strtolower((string) preg_replace('/\.view$/', '', trim($sub, '/')));
        if ($endpoint === 'ping') {
            if ($request->str('u') !== '' || $request->str('p') !== '') {
                if ($this->auth($request) === null) {
                    return $this->error(40, 'Wrong username or password', $request);
                }
            }
            return $this->respond([], $request);
        }
        $user = $this->auth($request);
        if ($user === null) {
            return $this->error(40, 'Wrong username or password', $request);
        }
        $media = new MediaService($this->app);
        $uid = (int) ($user['id'] ?? 0);
        if ($endpoint === 'getmusicfolders') {
            $folders = [];
            foreach ($media->scanPaths('music') as $sp) {
                $folders[] = ['id' => (int) $sp['id'], 'name' => (string) $sp['name']];
            }
            if ($folders === []) {
                $folders[] = ['id' => 1, 'name' => 'Music'];
            }
            return $this->respond(['musicFolders' => ['musicFolder' => $folders]], $request);
        }
        if ($endpoint === 'getartists' || $endpoint === 'getindexes') {
            $albums = $this->musicAlbums();
            $artists = [];
            foreach ($albums as $album) {
                $aid = (string) sprintf('%u', crc32($album['artist']));
                if (!isset($artists[$aid])) {
                    $artists[$aid] = ['id' => $aid, 'name' => $album['artist'], 'albumCount' => 0, 'album' => []];
                }
                $artists[$aid]['albumCount']++;
            }
            if ($endpoint === 'getartists') {
                return $this->respond(['artists' => ['ignoredArticles' => 'The El La Los Las Le Les', 'index' => [['name' => '#', 'artist' => array_values($artists)]]]], $request);
            }
            $index = [];
            foreach ($albums as $album) {
                $index[] = $this->song($album['songs'][0]);
            }
            return $this->respond(['indexes' => ['lastModified' => time(), 'ignoredArticles' => 'The El La Los Las Le Les', 'index' => [['name' => '#', 'artist' => $index]]]], $request);
        }
        if ($endpoint === 'getalbumlist2' || $endpoint === 'getalbumlist') {
            $albums = $this->musicAlbums();
            $out = [];
            foreach ($albums as $id => $a) {
                $out[] = ['id' => $id, 'name' => $a['name'], 'artist' => $a['artist'], 'songCount' => count($a['songs']), 'duration' => 0, 'created' => $a['songs'][0]['created'] ?? ''];
            }
            return $this->respond(['albumList2' => ['album' => $out], 'albumList' => ['album' => $out]], $request);
        }
        if ($endpoint === 'getalbum') {
            $id = $request->str('id');
            $albums = $this->musicAlbums();
            if (!isset($albums[$id])) {
                return $this->error(70, 'Album not found', $request);
            }
            $a = $albums[$id];
            return $this->respond(['album' => ['id' => $id, 'name' => $a['name'], 'artist' => $a['artist'], 'songCount' => count($a['songs']), 'duration' => 0, 'song' => $a['songs']]], $request);
        }
        if ($endpoint === 'getsong') {
            $item = $media->item($request->int('id', 0));
            if ($item === null || $item['hidden']) {
                return $this->error(70, 'Song not found', $request);
            }
            return $this->respond(['song' => $this->song($item)], $request);
        }
        if ($endpoint === 'search3' || $endpoint === 'search2') {
            $q = $request->str('query');
            $res = $media->items('music', 1, 200, $q, 0, '');
            $songs = array_map(fn (array $it): array => $this->song($it), $res['content']);
            return $this->respond(['searchResult3' => ['artist' => [], 'album' => [], 'song' => $songs]], $request);
        }
        if ($endpoint === 'stream') {
            $item = $media->item($request->int('id', 0));
            if ($item === null || $item['hidden']) {
                return $this->error(70, 'Song not found', $request);
            }
            $path = (string) $item['full_path'];
            $url = $this->app->apiUrl($request) . '/p' . Path::encodePath($path) . '?sign=' . rawurlencode($this->app->sign->sign($path));
            return Response::redirect($url, 302);
        }
        if ($endpoint === 'scrobble') {
            $item = $media->item($request->int('id', 0));
            if ($item === null) {
                return $this->error(70, 'Song not found', $request);
            }
            $media->saveProgress($uid, (int) $item['id'], 0, $request->str('submission', 'true') === 'true');
            return $this->respond([], $request);
        }
        if ($endpoint === 'star' || $endpoint === 'unstar') {
            $item = $media->item($request->int('id', 0));
            if ($item === null) {
                return $this->error(70, 'Song not found', $request);
            }
            $media->setFavorite($uid, (int) $item['id'], $endpoint === 'star');
            return $this->respond([], $request);
        }
        if ($endpoint === 'getstarred2' || $endpoint === 'getstarred') {
            $songs = array_map(fn (array $it): array => $this->song($it), $media->favoriteItems($uid));
            return $this->respond(['starred2' => ['artist' => [], 'album' => [], 'song' => $songs], 'starred' => ['artist' => [], 'album' => [], 'song' => $songs]], $request);
        }
        if ($endpoint === 'getrandomsongs') {
            $limit = max(1, min(200, (int) $request->int('limit', 10)));
            $all = $media->items('music', 1, 500, '', 0, '')['content'];
            shuffle($all);
            $songs = array_map(fn (array $it): array => $this->song($it), array_slice($all, 0, $limit));
            return $this->respond(['randomSongs' => ['song' => $songs]], $request);
        }
        if ($endpoint === 'getmusicdirectory') {
            $id = $request->str('id');
            $albums = $this->musicAlbums();
            if (!isset($albums[$id])) {
                return $this->error(70, 'Directory not found', $request);
            }
            $a = $albums[$id];
            return $this->respond(['directory' => ['id' => $id, 'name' => $a['name'], 'child' => $a['songs']]], $request);
        }
        if ($endpoint === 'getscanstatus') {
            return $this->respond(['scanStatus' => ['scanning' => false, 'count' => $media->countItems('music')]], $request);
        }
        if ($endpoint === 'startscan') {
            $res = $media->scan('music');
            return $this->respond(['scanStatus' => ['scanning' => false, 'count' => $res['total']]], $request);
        }
        if ($endpoint === 'getuser') {
            return $this->respond(['user' => ['username' => (string) $user['username'], 'scrobblingEnabled' => true, 'adminRole' => Users::isAdmin($user), 'folder' => []]], $request);
        }
        if ($endpoint === 'getopenSubsonicextensions' || strtolower($endpoint) === 'getopensubsonicextensions') {
            return $this->respond(['openSubsonicExtensions' => [['name' => 'apiKeyAuthentication', 'versions' => [1]]]], $request);
        }
        return $this->error(0, 'Not implemented: ' . $endpoint, $request);
    }
}
