<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\App;
use OpenList\Support\Path;

/**
 * Emby-facing view over the lightweight media library.
 *
 * Movies, audio tracks, books and images keep their numeric media_items ID.
 * Series, seasons, music albums/artists and playlists are synthetic
 * 12-digit numeric IDs derived deterministically from their grouping key:
 *   91 + 10 digits  Series       (series name)
 *   92 + 10 digits  Season       (series name + season number)
 *   93 + 10 digits  MusicAlbum   (album + album_artist)
 *   94 + 10 digits  MusicArtist  (album_artist)
 *   95 + 10 digits  Playlist     (playlist row id)
 * All synthetic IDs start at 9.1e11 so they never collide with small
 * media_items IDs, and resolution re-computes them from the flat table.
 */
final class MediaEmbyModel
{
    public const SERVER_ID = 'openlist-phpos';

    private App $app;
    private MediaService $media;
    private ?MediaExtraService $extra = null;
    /** @var array<int,array<string,mixed>>|null */
    private ?array $seriesCache = null;
    /** @var array<int,array<string,mixed>>|null */
    private ?array $artistCache = null;
    /** @var array<string,array<int,array<string,mixed>>> */
    private array $episodeCache = [];

    public function __construct(App $app, ?MediaService $media = null)
    {
        $this->app = $app;
        $this->media = $media ?? new MediaService($app);
    }

    // ------------------------------------------------------------------
    // Synthetic ID helpers
    // ------------------------------------------------------------------

    private static function hashId(string $prefix, string $key): string
    {
        $hash = (int) sprintf('%u', crc32($key));
        return $prefix . str_pad((string) ($hash % 10000000000), 10, '0', STR_PAD_LEFT);
    }

    public static function seriesId(string $name): string
    {
        return self::hashId('91', 'series:' . $name);
    }

    public static function seasonId(string $seriesName, int $season): string
    {
        return self::hashId('92', 'season:' . $seriesName . "\x1f" . $season);
    }

    public static function albumId(string $album, string $albumArtist): string
    {
        return self::hashId('93', 'album:' . $album . "\x1f" . $albumArtist);
    }

    public static function artistId(string $artist): string
    {
        return self::hashId('94', 'artist:' . $artist);
    }

    public static function playlistId(int $playlistId): string
    {
        return self::hashId('95', 'playlist:' . $playlistId);
    }

    public static function kindOfSynthetic(string $id): string
    {
        if (!preg_match('/^9[1-5]\d{10}$/', $id)) {
            return '';
        }
        return match (substr($id, 1, 1)) {
            '1' => 'series',
            '2' => 'season',
            '3' => 'musicalbum',
            '4' => 'musicartist',
            '5' => 'playlist',
            default => '',
        };
    }

    public static function isSynthetic(string $id): bool
    {
        return self::kindOfSynthetic($id) !== '';
    }

    public static function isEpisodeItem(array $item): bool
    {
        return (string) ($item['media_type'] ?? '') === 'video'
            && trim((string) ($item['series_name'] ?? '')) !== ''
            && (int) ($item['episode_number'] ?? 0) > 0;
    }

    public function kindOfMediaItem(array $item): string
    {
        if (self::isEpisodeItem($item)) {
            return 'episode';
        }
        return match ((string) ($item['media_type'] ?? 'video')) {
            'video' => 'movie',
            'music' => 'audio',
            'image' => 'photo',
            'book' => 'book',
            default => 'movie',
        };
    }

    public static function seasonName(int $season): string
    {
        return $season === 0 ? 'Specials' : 'Season ' . $season;
    }

    private function extra(): MediaExtraService
    {
        return $this->extra ??= new MediaExtraService($this->app);
    }

    // ------------------------------------------------------------------
    // Group queries
    // ------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    public function seriesGroups(): array
    {
        return $this->seriesCache ??= $this->media->seriesList();
    }

    /** @return array<string,mixed>|null */
    private function seriesGroup(string $name): ?array
    {
        foreach ($this->seriesGroups() as $g) {
            if ((string) $g['series_name'] === $name) {
                return $g;
            }
        }
        return null;
    }

    /** @return array<int,array<string,mixed>> */
    public function episodesOf(?string $seriesName = null, ?int $season = null): array
    {
        $key = ($seriesName ?? '*') . "\x1f" . ($season === null ? '*' : (string) $season);
        if (!isset($this->episodeCache[$key])) {
            $this->episodeCache[$key] = $this->media->episodes($seriesName, $season);
        }
        return $this->episodeCache[$key];
    }

    /** @return array<int,array<string,mixed>> */
    public function albumGroups(string $keyword = '', ?string $artist = null): array
    {
        $out = [];
        $page = 1;
        $seen = 0;
        while (true) {
            $res = $this->media->albums($page, 200, $keyword, 0, $artist, false);
            $rows = $res['content'];
            foreach ($rows as $g) {
                if (trim((string) ($g['album_name'] ?? '')) === '') {
                    continue;
                }
                $out[] = $g;
            }
            $seen += count($rows);
            if ($rows === [] || $seen >= (int) $res['total'] || $page >= 100) {
                break;
            }
            $page++;
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    public function artistGroups(string $keyword = ''): array
    {
        if ($keyword === '' && $this->artistCache !== null) {
            return $this->artistCache;
        }
        $out = [];
        $page = 1;
        $seen = 0;
        while (true) {
            $res = $this->media->artists($page, 200, $keyword, 0, false);
            $rows = $res['content'];
            foreach ($rows as $g) {
                if (trim((string) ($g['artist'] ?? '')) === '') {
                    continue;
                }
                $out[] = $g;
            }
            $seen += count($rows);
            if ($rows === [] || $seen >= (int) $res['total'] || $page >= 100) {
                break;
            }
            $page++;
        }
        if ($keyword === '') {
            $this->artistCache = $out;
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    public function artistAlbums(string $artist): array
    {
        return $this->albumGroups('', $artist);
    }

    /** @return array<int,array<string,mixed>> */
    public function playlistRows(int $userId, bool $isAdmin = false): array
    {
        $rows = $this->extra()->playlists($userId);
        if ($isAdmin) {
            $seen = [];
            foreach ($rows as $r) {
                $seen[(int) $r['id']] = true;
            }
            $pdo = $this->app->store->pdo();
            $st = $pdo->query('SELECT "id" FROM ' . $this->app->store->table('media_playlists') . ' ORDER BY "id" ASC');
            foreach ($st !== false ? $st->fetchAll() : [] as $r) {
                $id = (int) $r['id'];
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $pl = $this->extra()->playlist($id, null);
                if ($pl !== null) {
                    $rows[] = $pl;
                }
            }
            usort($rows, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
        }
        return $rows;
    }

    /** @return array<string,mixed>|null */
    private function resolvePlaylistRow(string $playlistId, int $userId, bool $isAdmin = false): ?array
    {
        foreach ($this->playlistRows($userId, $isAdmin) as $pl) {
            if (self::playlistId((int) $pl['id']) === $playlistId) {
                $full = $this->extra()->playlist((int) $pl['id'], $isAdmin ? null : $userId);
                return $full ?? $pl;
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $fullPlaylist
     * @return array<int,array<string,mixed>>
     */
    private function playlistItemRows(array $fullPlaylist): array
    {
        $rows = [];
        foreach ((array) ($fullPlaylist['items'] ?? []) as $entry) {
            $item = $this->media->item((int) ($entry['item_id'] ?? 0));
            if ($item !== null && empty($item['hidden'])) {
                $rows[] = $item;
            }
        }
        return $rows;
    }

    // ------------------------------------------------------------------
    // User data / DTOs
    // ------------------------------------------------------------------

    /** @param array<int,int>|null $childIds */
    public function userDataDto(int $userId, int $storageId, ?array $childIds = null): array
    {
        $d = $this->media->getUserData($userId, $storageId);
        $out = [
            'PlaybackPositionTicks' => (int) $d['playback_position_ticks'],
            'PlayCount' => (int) $d['play_count'],
            'IsFavorite' => (bool) $d['is_favorite'],
            'Played' => (bool) $d['played'],
        ];
        if ($childIds !== null && $childIds !== []) {
            $unplayed = 0;
            foreach ($childIds as $cid) {
                $ud = $this->media->getUserData($userId, (int) $cid);
                if (empty($ud['played'])) {
                    $unplayed++;
                }
            }
            $out['UnplayedItemCount'] = $unplayed;
            $out['Played'] = $unplayed === 0;
        }
        return $out;
    }

    /** Emby DTO for a flat media_items row (Movie/Episode/Audio/Photo/Book). */
    public function itemDto(array $item, int $userId = 0): array
    {
        $mediaType = (string) ($item['media_type'] ?? 'video');
        $isEpisode = self::isEpisodeItem($item);
        $typeMap = ['video' => 'Movie', 'music' => 'Audio', 'image' => 'Photo', 'book' => 'Book'];
        $mtMap = ['video' => 'Video', 'music' => 'Audio', 'image' => 'Photo', 'book' => 'Book'];
        $type = $isEpisode ? 'Episode' : ($typeMap[$mediaType] ?? 'Video');
        $ext = Path::ext((string) ($item['file_name'] ?? ''));
        $cover = trim((string) ($item['cover'] ?? ''));
        if ($cover === '') {
            $cover = trim((string) ($item['poster'] ?? ''));
        }
        $title = trim((string) ($item['title'] ?? ''));
        $fileName = (string) ($item['file_name'] ?? '');
        $epTitle = trim((string) ($item['episode_title'] ?? ''));
        $name = ($isEpisode && $epTitle !== '') ? $epTitle : ($title !== '' ? $title : $fileName);
        $out = [
            'Name' => $name,
            'Id' => (string) $item['id'],
            'ServerId' => self::SERVER_ID,
            'Type' => $type,
            'MediaType' => $mtMap[$mediaType] ?? 'Video',
            'Container' => $ext,
            'Path' => (string) ($item['full_path'] ?? ''),
            'SortName' => $name,
            'DateCreated' => (string) ($item['created_at'] ?? ''),
            'IsFolder' => false,
            'ChildCount' => 0,
            'MediaSources' => [[
                'Id' => (string) $item['id'],
                'Name' => $fileName,
                'Path' => (string) ($item['full_path'] ?? ''),
                'Protocol' => 'Http',
                'Type' => 'Default',
                'Container' => $ext,
                'Size' => (int) ($item['file_size'] ?? 0),
                'SupportsDirectPlay' => true,
                'SupportsDirectStream' => true,
                'SupportsTranscoding' => false,
                'IsRemote' => true,
            ]],
            'UserData' => $this->userDataDto($userId, (int) $item['id']),
        ];
        if ($cover !== '') {
            $out['ImageTags'] = ['Primary' => substr(md5($cover), 0, 16)];
        }
        if ($isEpisode) {
            $seriesName = trim((string) ($item['series_name'] ?? ''));
            $season = (int) ($item['season_number'] ?? 0);
            $episode = (int) ($item['episode_number'] ?? 0);
            $out['SeriesName'] = $seriesName;
            $out['SeriesId'] = self::seriesId($seriesName);
            $out['SeasonId'] = self::seasonId($seriesName, $season);
            $out['SeasonName'] = self::seasonName($season);
            $out['ParentId'] = $out['SeasonId'];
            $out['IndexNumber'] = $episode;
            $out['ParentIndexNumber'] = $season;
            $out['OriginalTitle'] = $title !== '' ? $title : $name;
        } elseif ($mediaType === 'music') {
            $album = trim((string) ($item['album'] ?? ''));
            $albumArtistRaw = trim((string) ($item['album_artist'] ?? ''));
            $artist = trim((string) ($item['artist'] ?? ''));
            $displayArtist = $albumArtistRaw !== '' ? $albumArtistRaw : $artist;
            if ($album !== '') {
                $out['Album'] = $album;
                $out['AlbumId'] = self::albumId($album, $albumArtistRaw);
            }
            if ($displayArtist !== '') {
                $out['AlbumArtist'] = $displayArtist;
                if ($albumArtistRaw !== '') {
                    $out['ArtistItems'] = [['Id' => self::artistId($albumArtistRaw), 'Name' => $albumArtistRaw]];
                }
            }
            if ($artist !== '') {
                $out['Artists'] = [$artist];
            } elseif ($displayArtist !== '') {
                $out['Artists'] = [$displayArtist];
            }
        }
        return $out;
    }

    public function seriesDto(array $g, int $userId = 0): array
    {
        $name = (string) $g['series_name'];
        $id = self::seriesId($name);
        $eps = $this->episodesOf($name);
        $childIds = array_map(static fn (array $e): int => (int) $e['id'], $eps);
        $cover = trim((string) ($g['cover'] ?? ''));
        $dto = [
            'Name' => $name,
            'Id' => $id,
            'ServerId' => self::SERVER_ID,
            'Type' => 'Series',
            'IsFolder' => true,
            'ChildCount' => count($eps),
            'RecursiveItemCount' => count($eps),
            'SeasonCount' => (int) ($g['season_count'] ?? 0),
            'EpisodeCount' => count($eps),
            'SortName' => $name,
        ];
        if ((int) ($g['year'] ?? 0) > 0) {
            $dto['ProductionYear'] = (int) $g['year'];
        }
        if (trim((string) ($g['plot'] ?? '')) !== '') {
            $dto['Overview'] = (string) $g['plot'];
        }
        if ((float) ($g['rating'] ?? 0) > 0) {
            $dto['CommunityRating'] = (float) $g['rating'];
        }
        $genres = $this->splitGenres((string) ($g['genre'] ?? ''));
        if ($genres !== []) {
            $dto['Genres'] = $genres;
        }
        if (!empty($g['created_at'])) {
            $dto['DateCreated'] = (string) $g['created_at'];
        }
        if ($cover !== '') {
            $dto['ImageTags'] = ['Primary' => substr(md5($cover), 0, 16)];
        }
        $dto['UserData'] = $this->userDataDto($userId, (int) $id, $childIds);
        return $dto;
    }

    /** @param array<string,mixed> $g */
    private function seasonDto(string $seriesName, array $g, int $userId = 0, ?string $seriesCover = null): array
    {
        $season = (int) ($g['season_number'] ?? 0);
        $id = self::seasonId($seriesName, $season);
        $seriesKey = self::seriesId($seriesName);
        $eps = $this->episodesOf($seriesName, $season);
        $childIds = array_map(static fn (array $e): int => (int) $e['id'], $eps);
        $name = self::seasonName($season);
        $cover = trim((string) ($g['cover'] ?? ''));
        if ($cover === '' && $seriesCover !== null) {
            $cover = trim($seriesCover);
        }
        $dto = [
            'Name' => $name,
            'Id' => $id,
            'ServerId' => self::SERVER_ID,
            'Type' => 'Season',
            'IsFolder' => true,
            'ParentId' => $seriesKey,
            'SeriesId' => $seriesKey,
            'SeriesName' => $seriesName,
            'IndexNumber' => $season,
            'ChildCount' => count($eps),
            'RecursiveItemCount' => count($eps),
            'SortName' => $name,
        ];
        if ((int) ($g['year'] ?? 0) > 0) {
            $dto['ProductionYear'] = (int) $g['year'];
        }
        if (trim((string) ($g['plot'] ?? '')) !== '') {
            $dto['Overview'] = (string) $g['plot'];
        }
        if (!empty($g['created_at'])) {
            $dto['DateCreated'] = (string) $g['created_at'];
        }
        if ($cover !== '') {
            $dto['ImageTags'] = ['Primary' => substr(md5($cover), 0, 16)];
        }
        $dto['UserData'] = $this->userDataDto($userId, (int) $id, $childIds);
        return $dto;
    }

    /** @return array<int,array<string,mixed>> */
    public function seasonDtos(string $seriesName, int $userId = 0, ?string $seriesCover = null): array
    {
        if ($seriesCover === null) {
            $sg = $this->seriesGroup($seriesName);
            $seriesCover = $sg !== null ? (string) ($sg['cover'] ?? '') : '';
        }
        $out = [];
        foreach ($this->media->seasonList($seriesName) as $g) {
            $out[] = $this->seasonDto($seriesName, $g, $userId, $seriesCover);
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    public function episodeDtos(string $seriesName, ?int $season = null, int $userId = 0): array
    {
        return array_map(fn (array $e): array => $this->itemDto($e, $userId), $this->episodesOf($seriesName, $season));
    }

    public function albumDto(array $g, int $userId = 0): array
    {
        $name = (string) ($g['album_name'] ?? '');
        $artistRaw = trim((string) ($g['album_artist'] ?? ''));
        $id = self::albumId($name, $artistRaw);
        $tracks = $this->media->albumItems($name, $artistRaw, 0, false);
        $childIds = array_map(static fn (array $t): int => (int) $t['id'], $tracks);
        $cover = trim((string) ($g['cover'] ?? ''));
        $dto = [
            'Name' => $name,
            'Id' => $id,
            'ServerId' => self::SERVER_ID,
            'Type' => 'MusicAlbum',
            'IsFolder' => true,
            'ChildCount' => count($tracks),
            'RecursiveItemCount' => count($tracks),
            'SortName' => $name,
        ];
        $displayArtist = $artistRaw;
        if ($displayArtist === '' && $tracks !== []) {
            $displayArtist = trim((string) ($tracks[0]['album_artist'] ?? ''));
            if ($displayArtist === '') {
                $displayArtist = trim((string) ($tracks[0]['artist'] ?? ''));
            }
        }
        if ($displayArtist !== '') {
            $dto['AlbumArtist'] = $displayArtist;
            $dto['Artists'] = [$displayArtist];
            if ($artistRaw !== '') {
                $dto['ArtistItems'] = [['Id' => self::artistId($artistRaw), 'Name' => $artistRaw]];
            }
        }
        $releaseDate = trim((string) ($g['release_date'] ?? ''));
        if ($releaseDate !== '') {
            $dto['ReleaseDate'] = $releaseDate;
            if (preg_match('/^(\d{4})/', $releaseDate, $m)) {
                $dto['ProductionYear'] = (int) $m[1];
            }
        }
        if ($tracks !== []) {
            $created = (string) ($tracks[0]['created_at'] ?? '');
            if ($created !== '') {
                $dto['DateCreated'] = $created;
            }
            $plot = trim((string) ($tracks[0]['plot'] ?? ''));
            if ($plot === '') {
                $plot = trim((string) ($tracks[0]['description'] ?? ''));
            }
            if ($plot !== '') {
                $dto['Overview'] = $plot;
            }
            $genres = $this->splitGenres((string) ($tracks[0]['genre'] ?? ''));
            if ($genres !== []) {
                $dto['Genres'] = $genres;
            }
        }
        if ($cover !== '') {
            $dto['ImageTags'] = ['Primary' => substr(md5($cover), 0, 16)];
        }
        $dto['UserData'] = $this->userDataDto($userId, (int) $id, $childIds);
        return $dto;
    }

    public function artistDto(array $g, int $userId = 0): array
    {
        $name = (string) ($g['artist'] ?? '');
        $id = self::artistId($name);
        $albums = $this->artistAlbums($name);
        $cover = trim((string) ($g['cover'] ?? ''));
        $dto = [
            'Name' => $name,
            'Id' => $id,
            'ServerId' => self::SERVER_ID,
            'Type' => 'MusicArtist',
            'IsFolder' => true,
            'ChildCount' => count($albums),
            'AlbumCount' => count($albums),
            'SongCount' => (int) ($g['track_count'] ?? 0),
            'TrackCount' => (int) ($g['track_count'] ?? 0),
            'SortName' => $name,
        ];
        if ($cover !== '') {
            $dto['ImageTags'] = ['Primary' => substr(md5($cover), 0, 16)];
        }
        $dto['UserData'] = $this->userDataDto($userId, (int) $id);
        return $dto;
    }

    /** @return array<int,array<string,mixed>> */
    public function artistDtos(int $userId = 0, string $keyword = ''): array
    {
        return array_map(fn (array $g): array => $this->artistDto($g, $userId), $this->artistGroups($keyword));
    }

    public function playlistDto(array $pl, int $userId = 0, bool $isAdmin = false): array
    {
        $id = self::playlistId((int) $pl['id']);
        $full = $pl;
        if (!isset($full['items'])) {
            $loaded = $this->extra()->playlist((int) $pl['id'], $isAdmin ? null : $userId);
            if ($loaded !== null) {
                $full = $loaded;
            }
        }
        $items = $this->playlistItemRows($full);
        $name = (string) ($pl['name'] ?? '');
        $cover = '';
        foreach ($items as $it) {
            $c = trim((string) ($it['cover'] ?? ''));
            if ($c === '') {
                $c = trim((string) ($it['poster'] ?? ''));
            }
            if ($c !== '') {
                $cover = $c;
                break;
            }
        }
        $dto = [
            'Name' => $name,
            'Id' => $id,
            'ServerId' => self::SERVER_ID,
            'Type' => 'Playlist',
            'IsFolder' => true,
            'ChildCount' => count($items),
            'RecursiveItemCount' => count($items),
            'SortName' => $name,
            'OwnerUserId' => (string) ((int) ($pl['user_id'] ?? 0)),
        ];
        if (!empty($pl['created_at'])) {
            $dto['DateCreated'] = (string) $pl['created_at'];
        }
        $comment = trim((string) ($pl['comment'] ?? ''));
        if ($comment !== '') {
            $dto['Overview'] = $comment;
        }
        if ($cover !== '') {
            $dto['ImageTags'] = ['Primary' => substr(md5($cover), 0, 16)];
        }
        $dto['UserData'] = $this->userDataDto($userId, (int) $id);
        return $dto;
    }

    /** @return array<int,array<string,mixed>> */
    public function playlistDtos(int $userId, bool $isAdmin = false): array
    {
        return array_map(fn (array $pl): array => $this->playlistDto($pl, $userId, $isAdmin), $this->playlistRows($userId, $isAdmin));
    }

    /**
     * Resolve a playlist synthetic ID to its DTO plus ordered media item rows.
     *
     * @return array{playlist:array<string,mixed>,items:array<int,array<string,mixed>>}|null
     */
    public function playlistDetail(string $playlistId, int $userId, bool $isAdmin = false): ?array
    {
        $full = $this->resolvePlaylistRow($playlistId, $userId, $isAdmin);
        if ($full === null) {
            return null;
        }
        return ['playlist' => $full, 'items' => $this->playlistItemRows($full)];
    }

    private function splitGenres(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[,;|\/]+/', $raw) ?: [] as $g) {
            $g = trim($g);
            if ($g !== '' && !in_array($g, $out, true)) {
                $out[] = $g;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Lookup / resolution
    // ------------------------------------------------------------------

    /**
     * @return array<string,mixed>|null
     * Keys: kind, id, item?, item_id?, group?, series_name?, season?, artist?, album?, album_artist?.
     */
    public function resolve(string $id, int $userId = 0, bool $isAdmin = false): ?array
    {
        $id = trim($id);
        if ($id === '' || !ctype_digit($id)) {
            return null;
        }
        $kind = self::kindOfSynthetic($id);
        if ($kind === 'series') {
            foreach ($this->seriesGroups() as $g) {
                $name = (string) $g['series_name'];
                if (self::seriesId($name) === $id) {
                    return ['kind' => 'series', 'id' => $id, 'group' => $g, 'series_name' => $name];
                }
            }
            return null;
        }
        if ($kind === 'season') {
            foreach ($this->seriesGroups() as $g) {
                $name = (string) $g['series_name'];
                foreach ($this->media->seasonList($name) as $sg) {
                    if (self::seasonId($name, (int) $sg['season_number']) === $id) {
                        return ['kind' => 'season', 'id' => $id, 'series_name' => $name, 'season' => (int) $sg['season_number'], 'group' => $sg, 'series_group' => $g];
                    }
                }
            }
            return null;
        }
        if ($kind === 'musicalbum') {
            foreach ($this->albumGroups() as $g) {
                if (self::albumId((string) $g['album_name'], (string) $g['album_artist']) === $id) {
                    return ['kind' => 'musicalbum', 'id' => $id, 'group' => $g, 'album' => (string) $g['album_name'], 'album_artist' => (string) $g['album_artist']];
                }
            }
            return null;
        }
        if ($kind === 'musicartist') {
            foreach ($this->artistGroups() as $g) {
                if (self::artistId((string) $g['artist']) === $id) {
                    return ['kind' => 'musicartist', 'id' => $id, 'group' => $g, 'artist' => (string) $g['artist']];
                }
            }
            return null;
        }
        if ($kind === 'playlist') {
            $full = $this->resolvePlaylistRow($id, $userId, $isAdmin);
            if ($full === null) {
                return null;
            }
            return ['kind' => 'playlist', 'id' => $id, 'group' => $full];
        }
        $num = (int) $id;
        $item = $this->media->item($num);
        if ($item === null || !empty($item['hidden'])) {
            return null;
        }
        return [
            'kind' => $this->kindOfMediaItem($item),
            'id' => $id,
            'item' => $item,
            'item_id' => $num,
            'series_name' => trim((string) ($item['series_name'] ?? '')),
        ];
    }

    public function resolveDto(string $id, int $userId = 0, bool $isAdmin = false): ?array
    {
        $r = $this->resolve($id, $userId, $isAdmin);
        if ($r === null) {
            return null;
        }
        switch ((string) $r['kind']) {
            case 'series':
                return $this->seriesDto($r['group'], $userId);
            case 'season':
                $seriesName = (string) $r['series_name'];
                $sg = $r['series_group'] ?? null;
                $seriesCover = $sg !== null ? (string) ($sg['cover'] ?? '') : null;
                return $this->seasonDto($seriesName, $r['group'], $userId, $seriesCover);
            case 'musicalbum':
                return $this->albumDto($r['group'], $userId);
            case 'musicartist':
                return $this->artistDto($r['group'], $userId);
            case 'playlist':
                return $this->playlistDto($r['group'], $userId, $isAdmin);
            default:
                return $this->itemDto($r['item'], $userId);
        }
    }

    /** Underlying media_items row used for cover images. */
    public function coverItem(string $id, int $userId = 0, bool $isAdmin = false): ?array
    {
        $r = $this->resolve($id, $userId, $isAdmin);
        if ($r === null) {
            return null;
        }
        if (isset($r['item'])) {
            return $r['item'];
        }
        $pick = static function (array $rows): ?array {
            $first = null;
            foreach ($rows as $it) {
                if ($first === null) {
                    $first = $it;
                }
                $c = trim((string) ($it['cover'] ?? ''));
                if ($c === '') {
                    $c = trim((string) ($it['poster'] ?? ''));
                }
                if ($c !== '') {
                    return $it;
                }
            }
            return $first;
        };
        switch ((string) $r['kind']) {
            case 'series':
                return $pick($this->episodesOf((string) $r['series_name']));
            case 'season':
                return $pick($this->episodesOf((string) $r['series_name'], (int) $r['season']));
            case 'musicalbum':
                return $pick($this->media->albumItems((string) $r['album'], (string) $r['album_artist'], 0, false));
            case 'musicartist':
                foreach ($this->artistAlbums((string) $r['artist']) as $g) {
                    $p = $pick($this->media->albumItems((string) $g['album_name'], (string) $g['album_artist'], 0, false));
                    if ($p !== null) {
                        return $p;
                    }
                }
                return null;
            case 'playlist':
                return $pick($this->playlistItemRows($r['group']));
        }
        return null;
    }

    /** Underlying media_items row for PlaybackInfo/stream redirects. */
    public function playbackItem(string $id, int $userId = 0, bool $isAdmin = false): ?array
    {
        $r = $this->resolve($id, $userId, $isAdmin);
        if ($r === null) {
            return null;
        }
        if (isset($r['item'])) {
            return $r['item'];
        }
        switch ((string) $r['kind']) {
            case 'series':
                $eps = $this->episodesOf((string) $r['series_name']);
                return $eps[0] ?? null;
            case 'season':
                $eps = $this->episodesOf((string) $r['series_name'], (int) $r['season']);
                return $eps[0] ?? null;
            case 'musicalbum':
                $tracks = $this->media->albumItems((string) $r['album'], (string) $r['album_artist'], 0, false);
                return $tracks[0] ?? null;
            case 'musicartist':
                foreach ($this->artistAlbums((string) $r['artist']) as $g) {
                    $tracks = $this->media->albumItems((string) $g['album_name'], (string) $g['album_artist'], 0, false);
                    if ($tracks !== []) {
                        return $tracks[0];
                    }
                }
                return null;
            case 'playlist':
                $items = $this->playlistItemRows($r['group']);
                return $items[0] ?? null;
        }
        return null;
    }

    /** Media item IDs that represent the playable/leaf children of an Emby item. @return array<int,int> */
    public function leafItemIds(string $id, int $userId = 0, bool $isAdmin = false): array
    {
        $r = $this->resolve($id, $userId, $isAdmin);
        if ($r === null) {
            return [];
        }
        switch ((string) $r['kind']) {
            case 'series':
                return array_map(static fn (array $e): int => (int) $e['id'], $this->episodesOf((string) $r['series_name']));
            case 'season':
                return array_map(static fn (array $e): int => (int) $e['id'], $this->episodesOf((string) $r['series_name'], (int) $r['season']));
            case 'musicalbum':
                return array_map(static fn (array $t): int => (int) $t['id'], $this->media->albumItems((string) $r['album'], (string) $r['album_artist'], 0, false));
            case 'musicartist':
                $ids = [];
                foreach ($this->artistAlbums((string) $r['artist']) as $g) {
                    foreach ($this->media->albumItems((string) $g['album_name'], (string) $g['album_artist'], 0, false) as $t) {
                        $ids[] = (int) $t['id'];
                    }
                }
                return $ids;
            case 'playlist':
                return array_map(static fn (array $it): int => (int) $it['id'], $this->playlistItemRows($r['group']));
            default:
                return isset($r['item']) ? [(int) $r['item']['id']] : [];
        }
    }

    // ------------------------------------------------------------------
    // Query engine for /Items
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public static function normalizeTypes(string $raw): array
    {
        $map = [
            'movie' => 'movie', 'movies' => 'movie',
            'series' => 'series', 'show' => 'series', 'shows' => 'series', 'tvshow' => 'series', 'tvshows' => 'series',
            'season' => 'season', 'seasons' => 'season',
            'episode' => 'episode', 'episodes' => 'episode',
            'video' => 'video', 'videos' => 'video',
            'audio' => 'audio', 'audios' => 'audio', 'song' => 'audio', 'songs' => 'audio', 'music' => 'audio',
            'musicalbum' => 'musicalbum', 'album' => 'musicalbum', 'albums' => 'musicalbum', 'musicalbums' => 'musicalbum',
            'musicartist' => 'musicartist', 'artist' => 'musicartist', 'artists' => 'musicartist', 'musicartists' => 'musicartist',
            'playlist' => 'playlist', 'playlists' => 'playlist',
            'photo' => 'photo', 'photos' => 'photo', 'image' => 'photo', 'images' => 'photo',
            'book' => 'book', 'books' => 'book',
        ];
        $out = [];
        foreach (preg_split('/[,;|]+/', $raw) ?: [] as $t) {
            $t = strtolower(trim($t));
            if ($t !== '' && isset($map[$t])) {
                $out[] = $map[$t];
            }
        }
        return array_values(array_unique($out));
    }

    /** @return array<string,mixed> */
    private function flatEntry(array $item, int $userId): array
    {
        $dto = $this->itemDto($item, $userId);
        return [
            'kind' => $this->kindOfMediaItem($item),
            'dto' => $dto,
            'search' => $this->searchTextFromItem($item, $dto),
            'scan_path_id' => (int) ($item['scan_path_id'] ?? 0),
            'created' => (string) ($dto['DateCreated'] ?? ''),
        ];
    }

    /** @return array<string,mixed> */
    private function syntheticEntry(string $kind, array $dto, string $search, string $created = ''): array
    {
        return ['kind' => $kind, 'dto' => $dto, 'search' => $search, 'scan_path_id' => 0, 'created' => $created];
    }

    private function searchTextFromItem(array $item, array $dto): string
    {
        $parts = [
            (string) ($dto['Name'] ?? ''), (string) ($dto['SortName'] ?? ''),
            (string) ($item['file_name'] ?? ''), (string) ($item['title'] ?? ''),
            (string) ($item['episode_title'] ?? ''), (string) ($item['series_name'] ?? ''),
            (string) ($item['album'] ?? ''), (string) ($item['album_artist'] ?? ''),
            (string) ($item['artist'] ?? ''), (string) ($item['genre'] ?? ''),
        ];
        return implode(' ', $parts);
    }

    /** @return array<int,array<string,mixed>> */
    private function flatEntries(?string $mediaType, int $userId, int $scanPathId = 0, ?callable $filter = null): array
    {
        $out = [];
        foreach ($this->media->allItems($mediaType, $scanPathId, false) as $it) {
            if ($filter !== null && !$filter($it)) {
                continue;
            }
            $out[] = $this->flatEntry($it, $userId);
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function seriesEntries(int $userId, ?string $onlySeries = null): array
    {
        $out = [];
        foreach ($this->seriesGroups() as $g) {
            $name = (string) $g['series_name'];
            if ($onlySeries !== null && $onlySeries !== "\0missing" && $name !== $onlySeries) {
                continue;
            }
            if ($onlySeries === "\0missing") {
                continue;
            }
            $dto = $this->seriesDto($g, $userId);
            $out[] = $this->syntheticEntry('series', $dto, $name . ' ' . (string) ($g['plot'] ?? ''), (string) ($g['created_at'] ?? ''));
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function episodeEntries(?string $seriesName, ?int $season, int $userId, int $scanPathId = 0): array
    {
        if ($seriesName === "\0missing") {
            return [];
        }
        $out = [];
        foreach ($this->episodesOf($seriesName, $season) as $it) {
            if ($scanPathId > 0 && (int) ($it['scan_path_id'] ?? 0) !== $scanPathId) {
                continue;
            }
            $out[] = $this->flatEntry($it, $userId);
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function seasonEntries(?string $seriesName, int $userId, ?int $onlySeason = null, int $scanPathId = 0): array
    {
        if ($seriesName === "\0missing") {
            return [];
        }
        $out = [];
        foreach ($this->seriesGroups() as $g) {
            $sn = (string) $g['series_name'];
            if ($seriesName !== null && $sn !== $seriesName) {
                continue;
            }
            $cover = (string) ($g['cover'] ?? '');
            foreach ($this->media->seasonList($sn) as $sg) {
                $num = (int) ($sg['season_number'] ?? 0);
                if ($onlySeason !== null && $num !== $onlySeason) {
                    continue;
                }
                if ($scanPathId > 0 && (int) ($g['scan_path_id'] ?? 0) !== $scanPathId) {
                    continue;
                }
                $dto = $this->seasonDto($sn, $sg, $userId, $cover);
                $out[] = $this->syntheticEntry('season', $dto, $sn . ' ' . (string) $dto['Name'], (string) ($sg['created_at'] ?? ''));
            }
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function albumEntries(int $userId, ?string $artist = null, string $keyword = ''): array
    {
        $out = [];
        foreach ($this->albumGroups($keyword, $artist) as $g) {
            $dto = $this->albumDto($g, $userId);
            $out[] = $this->syntheticEntry('musicalbum', $dto, (string) $g['album_name'] . ' ' . (string) $g['album_artist'], '');
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function artistEntries(int $userId, string $keyword = ''): array
    {
        $out = [];
        foreach ($this->artistGroups($keyword) as $g) {
            $dto = $this->artistDto($g, $userId);
            $out[] = $this->syntheticEntry('musicartist', $dto, (string) $g['artist'], '');
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function playlistEntries(int $userId, bool $isAdmin = false): array
    {
        $out = [];
        foreach ($this->playlistRows($userId, $isAdmin) as $pl) {
            $dto = $this->playlistDto($pl, $userId, $isAdmin);
            $out[] = $this->syntheticEntry('playlist', $dto, (string) $pl['name'] . ' ' . (string) ($pl['comment'] ?? ''), (string) ($pl['created_at'] ?? ''));
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function artistTracks(int $userId, string $artist): array
    {
        $out = [];
        foreach ($this->artistAlbums($artist) as $g) {
            foreach ($this->media->albumItems((string) $g['album_name'], (string) $g['album_artist'], 0, false) as $it) {
                $out[] = $this->flatEntry($it, $userId);
            }
        }
        return $out;
    }

    /**
     * Unified Emby /Items query.
     *
     * @param array<string,mixed> $params IncludeItemTypes, ExcludeItemTypes, ParentId, SeriesId, SeasonId,
     *                                    SearchTerm, StartIndex, Limit, Recursive
     * @return array{Items:array<int,array<string,mixed>>,TotalRecordCount:int,StartIndex:int}
     */
    public function queryItems(array $params, int $userId, bool $isAdmin = false): array
    {
        $types = self::normalizeTypes((string) ($params['IncludeItemTypes'] ?? $params['includeItemTypes'] ?? ''));
        $exclude = self::normalizeTypes((string) ($params['ExcludeItemTypes'] ?? ''));
        $search = trim((string) ($params['SearchTerm'] ?? ''));
        $start = max(0, (int) ($params['StartIndex'] ?? 0));
        $limit = (int) ($params['Limit'] ?? 100);
        if ($limit <= 0) {
            $limit = 100;
        }
        $recursiveRaw = $params['Recursive'] ?? false;
        $recursive = $recursiveRaw === true || $recursiveRaw === 1 || (is_string($recursiveRaw) && strtolower($recursiveRaw) === 'true');
        $parentId = trim((string) ($params['ParentId'] ?? ''));
        $seriesId = trim((string) ($params['SeriesId'] ?? ''));
        $seasonId = trim((string) ($params['SeasonId'] ?? ''));

        $seriesFilter = null;
        $seasonFilter = null;
        if ($seriesId !== '') {
            $r = $this->resolve($seriesId, $userId, $isAdmin);
            if ($r !== null && ($r['kind'] === 'series' || $r['kind'] === 'episode')) {
                $seriesFilter = (string) $r['series_name'];
            } else {
                $seriesFilter = "\0missing";
            }
        }
        if ($seasonId !== '') {
            $r = $this->resolve($seasonId, $userId, $isAdmin);
            if ($r !== null && $r['kind'] === 'season') {
                $sn = (string) $r['series_name'];
                if ($seriesFilter === null || $seriesFilter === $sn) {
                    $seriesFilter = $sn;
                    $seasonFilter = (int) $r['season'];
                } else {
                    $seriesFilter = "\0missing";
                }
            } else {
                $seriesFilter = "\0missing";
            }
        }

        $entries = [];
        $seen = [];
        $append = static function (array $new) use (&$entries, &$seen): void {
            foreach ($new as $e) {
                $dtoId = (string) ($e['dto']['Id'] ?? '');
                if ($dtoId !== '') {
                    if (isset($seen[$dtoId])) {
                        continue;
                    }
                    $seen[$dtoId] = true;
                }
                $entries[] = $e;
            }
        };

        $scanPathId = 0;
        $libraryMediaType = null;
        $parent = null;
        $pseudoParent = false;
        $handled = false;
        if ($parentId !== '') {
            if ($parentId === 'media' || $parentId === 'media-library') {
                $pseudoParent = true;
            } elseif (in_array($parentId, ['media-video', 'media-music', 'media-image', 'media-book'], true)) {
                $pseudoParent = true;
                $libraryMediaType = ['media-video' => 'video', 'media-music' => 'music', 'media-image' => 'image', 'media-book' => 'book'][$parentId];
            } elseif (preg_match('/^libpath-(\d+)$/', $parentId, $pm)) {
                $pseudoParent = true;
                $scanPathId = (int) $pm[1];
            } else {
                $parent = $this->resolve($parentId, $userId, $isAdmin);
                if ($parent === null) {
                    return ['Items' => [], 'TotalRecordCount' => 0, 'StartIndex' => $start];
                }
            }
        }

        if ($parent !== null) {
            $handled = true;
            $pk = (string) $parent['kind'];
            if ($pk === 'series') {
                $sn = (string) $parent['series_name'];
                if (in_array('episode', $types, true) || in_array('video', $types, true) || ($recursive && $types === [])) {
                    $append($this->episodeEntries($sn, $seasonFilter, $userId, $scanPathId));
                } else {
                    $append($this->seasonEntries($sn, $userId, $seasonFilter));
                }
            } elseif ($pk === 'season') {
                $append($this->episodeEntries((string) $parent['series_name'], (int) $parent['season'], $userId, $scanPathId));
            } elseif ($pk === 'musicalbum') {
                if ($types === [] || in_array('audio', $types, true) || in_array('video', $types, true)) {
                    $tracks = $this->media->albumItems((string) $parent['album'], (string) $parent['album_artist'], 0, false);
                    foreach ($tracks as $t) {
                        $append([$this->flatEntry($t, $userId)]);
                    }
                }
            } elseif ($pk === 'musicartist') {
                $artist = (string) $parent['artist'];
                if (in_array('audio', $types, true) && !in_array('musicalbum', $types, true) && !in_array('video', $types, true)) {
                    $append($this->artistTracks($userId, $artist));
                } else {
                    $append($this->albumEntries($userId, $artist));
                }
            } elseif ($pk === 'playlist') {
                foreach ($this->playlistItemRows($parent['group']) as $it) {
                    $append([$this->flatEntry($it, $userId)]);
                }
            }
        }

        if (!$handled) {
            if ($types === []) {
                if ($seriesFilter !== null || $seasonFilter !== null) {
                    $append($this->episodeEntries($seriesFilter, $seasonFilter, $userId, $scanPathId));
                } else {
                    $append($this->flatEntries($libraryMediaType, $userId, $scanPathId));
                }
            } else {
                foreach ($types as $t) {
                    switch ($t) {
                        case 'movie':
                            if ($libraryMediaType === null || $libraryMediaType === 'video') {
                                $append($this->flatEntries('video', $userId, $scanPathId, static fn (array $it): bool => !self::isEpisodeItem($it)));
                            }
                            break;
                        case 'episode':
                            if ($libraryMediaType === null || $libraryMediaType === 'video') {
                                $append($this->episodeEntries($seriesFilter, $seasonFilter, $userId, $scanPathId));
                            }
                            break;
                        case 'video':
                            if ($libraryMediaType === null || $libraryMediaType === 'video') {
                                $append($this->flatEntries('video', $userId, $scanPathId));
                            }
                            break;
                        case 'series':
                            if ($libraryMediaType === null) {
                                $append($this->seriesEntries($userId, $seriesFilter));
                            }
                            break;
                        case 'season':
                            if ($libraryMediaType === null) {
                                $append($this->seasonEntries($seriesFilter, $userId, $seasonFilter));
                            }
                            break;
                        case 'audio':
                            if ($libraryMediaType === null || $libraryMediaType === 'music') {
                                $append($this->flatEntries('music', $userId, $scanPathId));
                            }
                            break;
                        case 'musicalbum':
                            if ($libraryMediaType === null || $libraryMediaType === 'music') {
                                $append($this->albumEntries($userId));
                            }
                            break;
                        case 'musicartist':
                            if ($libraryMediaType === null || $libraryMediaType === 'music') {
                                $append($this->artistEntries($userId));
                            }
                            break;
                        case 'playlist':
                            if ($libraryMediaType === null) {
                                $append($this->playlistEntries($userId, $isAdmin));
                            }
                            break;
                        case 'photo':
                            if ($libraryMediaType === null || $libraryMediaType === 'image') {
                                $append($this->flatEntries('image', $userId, $scanPathId));
                            }
                            break;
                        case 'book':
                            if ($libraryMediaType === null || $libraryMediaType === 'book') {
                                $append($this->flatEntries('book', $userId, $scanPathId));
                            }
                            break;
                    }
                }
            }
        }

        if ($exclude !== []) {
            $excludeVideo = in_array('video', $exclude, true);
            $entries = array_values(array_filter($entries, static function (array $e) use ($exclude, $excludeVideo): bool {
                $k = (string) $e['kind'];
                if (in_array($k, $exclude, true)) {
                    return false;
                }
                if ($excludeVideo && ($k === 'movie' || $k === 'episode')) {
                    return false;
                }
                return true;
            }));
        }
        if ($search !== '') {
            $entries = array_values(array_filter($entries, fn (array $e): bool => $this->containsText((string) $e['search'], $search)));
        }

        $total = count($entries);
        $slice = array_slice($entries, $start, $limit);
        return [
            'Items' => array_map(static fn (array $e): array => $e['dto'], $slice),
            'TotalRecordCount' => $total,
            'StartIndex' => $start,
        ];
    }

    private function containsText(string $haystack, string $needle): bool
    {
        if ($needle === '') {
            return true;
        }
        if (function_exists('mb_stripos')) {
            return mb_stripos($haystack, $needle, 0, 'UTF-8') !== false;
        }
        return stripos($haystack, $needle) !== false;
    }

    /**
     * Mixed latest list: flat media items + Series + MusicAlbum + MusicArtist.
     *
     * @return array<int,array<string,mixed>>
     */
    public function latest(int $userId, int $limit = 20, int $start = 0, bool $isAdmin = false): array
    {
        $entries = [];
        foreach ($this->flatEntries(null, $userId) as $e) {
            $entries[] = $e;
        }
        foreach ($this->seriesEntries($userId) as $e) {
            $entries[] = $e;
        }
        foreach ($this->albumEntries($userId) as $e) {
            $entries[] = $e;
        }
        foreach ($this->artistEntries($userId) as $e) {
            $entries[] = $e;
        }
        $indexed = [];
        foreach ($entries as $i => $e) {
            $indexed[] = ['i' => $i, 'e' => $e];
        }
        usort($indexed, static function (array $a, array $b): int {
            $c = strcmp((string) ($b['e']['created'] ?? ''), (string) ($a['e']['created'] ?? ''));
            return $c !== 0 ? $c : ($a['i'] <=> $b['i']);
        });
        $sorted = array_map(static fn (array $x): array => $x['e']['dto'], $indexed);
        return array_values(array_slice($sorted, max(0, $start), max(1, $limit)));
    }

    /**
     * @return array{Items:array<int,array<string,mixed>>,TotalRecordCount:int,StartIndex:int}
     */
    public function searchHints(string $term, int $userId, int $limit = 20, int $start = 0, bool $isAdmin = false): array
    {
        $term = trim($term);
        $flat = $this->flatEntries(null, $userId);
        $series = $this->seriesEntries($userId);
        $albums = $this->albumEntries($userId);
        $artists = $this->artistEntries($userId);
        $all = [];
        $seen = [];
        foreach ([$flat, $series, $albums, $artists] as $group) {
            foreach ($group as $e) {
                if ($term !== '' && !$this->containsText((string) $e['search'], $term)) {
                    continue;
                }
                $id = (string) ($e['dto']['Id'] ?? '');
                if ($id !== '' && isset($seen[$id])) {
                    continue;
                }
                if ($id !== '') {
                    $seen[$id] = true;
                }
                $all[] = $e['dto'];
            }
        }
        $total = count($all);
        $slice = array_slice($all, max(0, $start), max(1, $limit));
        return ['Items' => array_values($slice), 'TotalRecordCount' => $total, 'StartIndex' => max(0, $start)];
    }

    /** @return array<string,int> */
    public function counts(): array
    {
        $movies = $episodes = $songs = $books = $photos = 0;
        foreach ($this->media->allItems() as $it) {
            $k = $this->kindOfMediaItem($it);
            if ($k === 'episode') {
                $episodes++;
            } elseif ($k === 'movie') {
                $movies++;
            } elseif ($k === 'audio') {
                $songs++;
            } elseif ($k === 'photo') {
                $photos++;
            } elseif ($k === 'book') {
                $books++;
            }
        }
        return [
            'MovieCount' => $movies,
            'SeriesCount' => count($this->seriesGroups()),
            'EpisodeCount' => $episodes,
            'ArtistCount' => count($this->artistGroups()),
            'SongCount' => $songs,
            'AlbumCount' => count($this->albumGroups()),
            'MusicVideoCount' => 0,
            'BoxSetCount' => 0,
            'BookCount' => $books,
            'PhotoCount' => $photos,
        ];
    }

    /**
     * Next unplayed episode per series (in-progress episode wins).
     *
     * @return array{Items:array<int,array<string,mixed>>,TotalRecordCount:int,StartIndex:int}
     */
    public function nextUp(int $userId, int $limit = 20, int $start = 0): array
    {
        $picked = [];
        foreach ($this->seriesGroups() as $g) {
            $eps = $this->episodesOf((string) $g['series_name']);
            $inProgress = null;
            $firstUnplayed = null;
            foreach ($eps as $e) {
                $ud = $this->media->getUserData($userId, (int) $e['id']);
                if (!empty($ud['played'])) {
                    continue;
                }
                if ((int) $ud['playback_position_ticks'] > 0) {
                    $inProgress = $e;
                    break;
                }
                if ($firstUnplayed === null) {
                    $firstUnplayed = $e;
                }
            }
            $pick = $inProgress ?? $firstUnplayed;
            if ($pick !== null) {
                $picked[] = $this->itemDto($pick, $userId);
            }
        }
        $total = count($picked);
        $start = max(0, $start);
        return [
            'Items' => array_values(array_slice($picked, $start, max(1, $limit))),
            'TotalRecordCount' => $total,
            'StartIndex' => $start,
        ];
    }
}
