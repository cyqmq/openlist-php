<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Fs\MediaExtraService;
use OpenList\Fs\MediaService;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\MediaCover;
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
        $extra = new MediaExtraService($this->app);
        $apiKey = $request->str('apiKey', $request->str('api_key'));
        if ($apiKey !== '') {
            if (hash_equals($this->app->settings->get('token'), $apiKey)) {
                return ['id' => 0, 'username' => 'admin', 'role' => Users::ROLE_ADMIN, 'disabled' => false, 'base_path' => '/'];
            }
            $keyUser = $extra->lookupAppKey($apiKey);
            if ($keyUser !== null) {
                return $keyUser;
            }
            return null;
        }
        $u = trim($request->str('u'));
        $p = trim($request->str('p'));
        if (str_starts_with($p, 'enc:')) {
            $encoded = substr($p, 4);
            if ($encoded !== '' && strlen($encoded) % 2 === 0 && ctype_xdigit($encoded)) {
                $p = (string) hex2bin($encoded);
            } else {
                $decoded = base64_decode($encoded, true);
                $p = $decoded === false ? '' : $decoded;
            }
        }
        if ($u === '' && $p !== '') {
            $keyUser = $extra->lookupAppKey($p);
            if ($keyUser !== null) {
                return $keyUser;
            }
            return null;
        }
        if ($u !== '') {
            $user = $this->app->store->userByName($u);
            if ($user === null || !empty($user['disabled']) || Users::isGuest($user)) {
                return null;
            }
            $salt = $request->str('s');
            $token = $request->str('t');
            if ($salt !== '' && $token !== '' && $extra->verifySubsonicToken((int) $user['id'], $salt, $token)) {
                return $user;
            }
            if ($p !== '' && Users::validateRawPassword($user, $p)) {
                return $user;
            }
            if ($p !== '') {
                $keyUser = $extra->lookupAppKey($p);
                if ($keyUser !== null && (int) ($keyUser['id'] ?? -1) === (int) $user['id']) {
                    return $keyUser;
                }
            }
        }
        return null;
    }

    /** @param array<string,mixed> $item */
    private function song(array $item): array
    {
        $ext = Path::ext((string) $item['file_name']);
        $folder = (string) $item['folder_path'];
        $albumId = (string) sprintf('%u', crc32($folder));
        $out = [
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
        if ((string) ($item['cover'] ?? '') !== '' || (string) ($item['poster'] ?? '') !== '') {
            $out['coverArt'] = (string) $item['id'];
        }
        if ((int) ($item['year'] ?? 0) > 0) {
            $out['year'] = (int) $item['year'];
        }
        if ((string) ($item['genre'] ?? '') !== '') {
            $out['genre'] = (string) $item['genre'];
        }
        return $out;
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

    /** @return array<int,int> */
    private function parseIdList(mixed $v): array
    {
        $out = [];
        $items = is_array($v) ? $v : (preg_split('/[\s,]+/', (string) $v) ?: []);
        foreach ($items as $x) {
            if (is_array($x)) {
                foreach ($this->parseIdList($x) as $y) {
                    $out[] = $y;
                }
                continue;
            }
            if (is_numeric($x) && (int) $x > 0) {
                $out[] = (int) $x;
            }
        }
        return array_values(array_unique($out));
    }

    /** @return array<int,int> */
    private function parseIndexList(mixed $v): array
    {
        $items = is_array($v) ? $v : (preg_split('/[\s,]+/', (string) $v) ?: []);
        $out = [];
        foreach ($items as $x) {
            if (is_numeric($x) && (int) $x >= 0) {
                $out[] = (int) $x;
            }
        }
        return array_values(array_unique($out));
    }

    public function handle(Request $request, string $sub): Response
    {
        if (!$this->enabled()) {
            return $this->error(40, 'Subsonic API is not enabled', $request);
        }
        $endpoint = strtolower((string) preg_replace('/\.view$/', '', trim($sub, '/')));
        if ($endpoint === 'ping') {
            $apiKey = $request->str('apiKey', $request->str('api_key'));
            if ($request->str('u') !== '' || $request->str('p') !== '' || $apiKey !== '') {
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
        if ($endpoint === 'getcoverart') {
            $id = $request->str('id');
            $item = ctype_digit($id) ? $media->item((int) $id) : null;
            if ($item === null || $item['hidden']) {
                $albums = $this->musicAlbums();
                if (isset($albums[$id])) {
                    $first = $albums[$id]['songs'][0] ?? null;
                    if (is_array($first)) {
                        $item = $media->item((int) ($first['id'] ?? 0));
                    }
                }
            }
            if ($item === null || $item['hidden']) {
                return $this->error(70, 'Cover not found', $request);
            }
            $resp = MediaCover::response($this->app, $item);
            return $resp ?? $this->error(70, 'Cover not found', $request);
        }
        if ($endpoint === 'getgenres') {
            $all = $media->items('music', 1, 500, '', 0, '')['content'];
            $genres = [];
            $albumsByGenre = [];
            foreach ($all as $it) {
                $g = trim((string) ($it['genre'] ?? ''));
                if ($g === '') {
                    continue;
                }
                if (!isset($genres[$g])) {
                    $genres[$g] = ['value' => $g, 'songCount' => 0, 'albumCount' => 0];
                    $albumsByGenre[$g] = [];
                }
                $genres[$g]['songCount']++;
                $albumsByGenre[$g][(string) ($it['album'] ?? '') . '|' . (string) ($it['album_artist'] ?? $it['artist'] ?? '')] = true;
            }
            foreach ($genres as $g => &$row) {
                $row['albumCount'] = count($albumsByGenre[$g]);
            }
            unset($row);
            return $this->respond(['genres' => ['genre' => array_values($genres)]], $request);
        }
        if ($endpoint === 'getsongsbygenre') {
            $genre = strtolower(trim($request->str('genre')));
            $limit = max(1, min(500, $request->int('count', 100)));
            $all = $media->items('music', 1, 500, '', 0, '')['content'];
            $out = [];
            foreach ($all as $it) {
                if ($genre === '' || strtolower(trim((string) ($it['genre'] ?? ''))) === $genre) {
                    $out[] = $this->song($it);
                    if (count($out) >= $limit) {
                        break;
                    }
                }
            }
            return $this->respond(['songsByGenre' => ['song' => $out]], $request);
        }
        if ($endpoint === 'getartist') {
            $id = $request->str('id');
            $albums = $this->musicAlbums();
            $artistName = '';
            $artistAlbums = [];
            foreach ($albums as $aid => $a) {
                $thisId = (string) sprintf('%u', crc32($a['artist']));
                if ($thisId !== $id) {
                    continue;
                }
                $artistName = $a['artist'];
                $artistAlbums[] = [
                    'id' => $aid, 'name' => $a['name'], 'artist' => $a['artist'], 'artistId' => $thisId,
                    'songCount' => count($a['songs']), 'duration' => 0,
                    'created' => $a['songs'][0]['created'] ?? '',
                    'coverArt' => $a['songs'][0]['coverArt'] ?? '',
                ];
            }
            if ($artistAlbums === []) {
                return $this->error(70, 'Artist not found', $request);
            }
            return $this->respond(['artist' => ['id' => $id, 'name' => $artistName, 'albumCount' => count($artistAlbums), 'album' => $artistAlbums]], $request);
        }
        if ($endpoint === 'getartistinfo2' || $endpoint === 'getartistinfo') {
            return $this->respond(['artistInfo2' => ['biography' => '', 'musicBrainzId' => '', 'lastFmUrl' => '', 'smallImageUrl' => '', 'mediumImageUrl' => '', 'largeImageUrl' => '', 'similarArtist' => []], 'artistInfo' => ['biography' => '', 'musicBrainzId' => '', 'lastFmUrl' => '', 'smallImageUrl' => '', 'mediumImageUrl' => '', 'largeImageUrl' => '', 'similarArtist' => []]], $request);
        }
        if ($endpoint === 'getalbuminfo2' || $endpoint === 'getalbuminfo') {
            return $this->respond(['albumInfo' => ['notes' => '', 'musicBrainzId' => '', 'lastFmUrl' => '', 'smallImageUrl' => '', 'mediumImageUrl' => '', 'largeImageUrl' => ''], 'albumInfo2' => ['notes' => '', 'musicBrainzId' => '', 'lastFmUrl' => '', 'smallImageUrl' => '', 'mediumImageUrl' => '', 'largeImageUrl' => '']], $request);
        }
        if ($endpoint === 'getlyrics') {
            $artist = trim($request->str('artist'));
            $title = trim($request->str('title'));
            $lyrics = '';
            if ($title !== '') {
                $all = $media->items('music', 1, 500, '', 0, '')['content'];
                foreach ($all as $it) {
                    $itTitle = trim((string) (($it['title'] ?? '') !== '' ? $it['title'] : pathinfo((string) $it['file_name'], PATHINFO_FILENAME)));
                    $itArtist = trim((string) ($it['artist'] ?? ''));
                    if (strcasecmp($itTitle, $title) !== 0 || ($artist !== '' && strcasecmp($itArtist, $artist) !== 0)) {
                        continue;
                    }
                    $rawPath = (string) $it['full_path'];
                    $lrcPath = preg_replace('/\.[^.\/]+$/', '.lrc', $rawPath) ?? ($rawPath . '.lrc');
                    try {
                        if ($this->app->fs->rawExists($lrcPath)) {
                            $obj = $this->app->fs->rawGet($lrcPath);
                            if (!$obj->isDir) {
                                [$link] = $this->app->fs->rawLink($lrcPath);
                                if (($link['kind'] ?? '') === 'local' && is_file((string) ($link['path'] ?? ''))) {
                                    $lyrics = (string) file_get_contents((string) $link['path']);
                                }
                            }
                        }
                    } catch (\Throwable) {
                    }
                    break;
                }
            }
            return $this->respond(['lyrics' => ['artist' => $artist, 'title' => $title, 'value' => $lyrics]], $request);
        }
        if ($endpoint === 'getlyricslist') {
            return $this->respond(['lyricsList' => ['structuredLyrics' => []]], $request);
        }
        if ($endpoint === 'getsetrating' || $endpoint === 'setrating') {
            $item = $media->item($request->int('id', 0));
            if ($item === null) {
                return $this->error(70, 'Song not found', $request);
            }
            $data = $media->setRating($uid, (int) $item['id'], $request->int('rating', 0));
            return $this->respond(['userRating' => $data['rating']], $request);
        }
        if ($endpoint === 'getplaylists' || $endpoint === 'getplaylist') {
            $extra = new MediaExtraService($this->app);
            if ($endpoint === 'getplaylist') {
                $pl = $extra->playlist($request->int('id', 0), $uid);
                if ($pl === null) {
                    return $this->error(70, 'Playlist not found', $request);
                }
                $entries = [];
                foreach ($pl['items'] as $entry) {
                    $it = $media->item((int) $entry['item_id']);
                    if ($it !== null) {
                        $entries[] = $this->song($it);
                    }
                }
                $owner = $this->app->store->userById((int) $pl['user_id']);
                return $this->respond(['playlist' => [
                    'id' => (string) $pl['id'], 'name' => $pl['name'], 'comment' => $pl['comment'],
                    'owner' => (string) ($owner['username'] ?? ''),
                    'public' => $pl['public'], 'songCount' => count($entries), 'duration' => 0,
                    'created' => $pl['created_at'] ?? '', 'entry' => $entries,
                ]], $request);
            }
            $out = [];
            foreach ($extra->playlists($uid) as $pl) {
                $owner = $this->app->store->userById((int) $pl['user_id']);
                $out[] = [
                    'id' => (string) $pl['id'], 'name' => $pl['name'], 'comment' => $pl['comment'],
                    'owner' => (string) ($owner['username'] ?? ''), 'public' => $pl['public'],
                    'songCount' => $pl['song_count'], 'duration' => 0, 'created' => $pl['created_at'] ?? '',
                ];
            }
            return $this->respond(['playlists' => ['playlist' => $out]], $request);
        }
        if ($endpoint === 'createplaylist') {
            $extra = new MediaExtraService($this->app);
            $ids = $this->parseIdList($request->param('songId', $request->param('song_id', [])));
            $plId = $request->int('playlistId', 0);
            if ($plId > 0) {
                if (!$extra->updatePlaylist($uid, $plId, ['add_ids' => $ids], Users::isAdmin($user))) {
                    return $this->error(70, 'Playlist not found', $request);
                }
                return $this->respond([], $request);
            }
            $name = $request->str('name', 'Playlist');
            $extra->createPlaylist($uid, $name, $ids);
            return $this->respond([], $request);
        }
        if ($endpoint === 'updateplaylist') {
            $plId = $request->int('playlistId', 0);
            if ($plId <= 0) {
                return $this->error(10, 'PlaylistId is required', $request);
            }
            $fields = [];
            if ($request->param('name', null) !== null) {
                $fields['name'] = $request->str('name');
            }
            if ($request->param('comment', null) !== null) {
                $fields['comment'] = $request->str('comment');
            }
            if ($request->param('public', null) !== null) {
                $fields['public'] = $request->bool('public');
            }
            $fields['add_ids'] = $this->parseIdList($request->param('songIdToAdd', $request->param('song_id_to_add', [])));
            $fields['remove_indexes'] = $this->parseIndexList($request->param('songIndexToRemove', $request->param('song_index_to_remove', [])));
            if (!(new MediaExtraService($this->app))->updatePlaylist($uid, $plId, $fields, Users::isAdmin($user))) {
                return $this->error(70, 'Playlist not found', $request);
            }
            return $this->respond([], $request);
        }
        if ($endpoint === 'deleteplaylist') {
            $plId = $request->int('id', 0);
            if (!(new MediaExtraService($this->app))->deletePlaylist($uid, $plId, Users::isAdmin($user))) {
                return $this->error(70, 'Playlist not found', $request);
            }
            return $this->respond([], $request);
        }
        if ($endpoint === 'getusers') {
            $users = [];
            if (Users::isAdmin($user)) {
                [$rows] = $this->app->store->users(1, 1000);
            } else {
                $rows = [$user];
            }
            foreach ($rows as $u) {
                if (!empty($u['disabled'])) {
                    continue;
                }
                $users[] = ['username' => (string) $u['username'], 'scrobblingEnabled' => true, 'adminRole' => Users::isAdmin($u), 'folder' => []];
            }
            return $this->respond(['users' => ['user' => $users]], $request);
        }
        if ($endpoint === 'getuser') {
            $uname = $request->str('username', (string) $user['username']);
            if ($uname !== (string) $user['username'] && !Users::isAdmin($user)) {
                return $this->error(50, 'User is not authorized', $request);
            }
            $u = $this->app->store->userByName($uname);
            if ($u === null) {
                return $this->error(70, 'User not found', $request);
            }
            return $this->respond(['user' => ['username' => (string) $u['username'], 'scrobblingEnabled' => true, 'adminRole' => Users::isAdmin($u), 'folder' => []]], $request);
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
