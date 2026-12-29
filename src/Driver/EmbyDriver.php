<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/emby (Emby server API). Read-only driver.
 */
final class EmbyDriver extends AbstractDriver
{
    private string $url = '';
    private string $token = '';
    private string $userId = '';
    private string $rootFolderId = '1';
    private string $linkMethod = 'stream';

    public static function info(): array
    {
        return self::metaInfo('Emby');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->url = rtrim(trim($this->addStr('url')), '/');
        if ($this->url === '') {
            throw new \RuntimeException('url is required');
        }
        $root = trim($this->addStr('root_folder_id'));
        $this->rootFolderId = $root === '' ? '1' : $root;
        $this->linkMethod = strtolower(trim($this->addStr('link_method', 'stream')));
        $this->token = trim($this->addStr('api_key'));
        $this->userId = trim($this->addStr('user_id'));
        if ($this->token !== '') {
            if ($this->userId === '') {
                throw new \RuntimeException('user_id is required when api_key is set');
            }
            return;
        }
        $username = trim($this->addStr('username'));
        if ($username === '') {
            throw new \RuntimeException('please provide api_key+user_id or username(+password)');
        }
        $this->login($username, (string) ($this->addition['password'] ?? ''));
    }

    private function login(string $username, string $password): void
    {
        $res = Http::request('POST', $this->url . '/Users/AuthenticateByName', [
            'Username' => $username,
            'Pw' => $password,
        ], [
            'Content-Type' => 'application/json',
            'X-Emby-Authorization' => 'MediaBrowser Client="OpenList", Device="OpenList", DeviceId="openlist-emby", Version="1.0.0"',
        ], ['timeout' => 30]);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('emby auth failed: status=' . $res['status'] . ' body=' . trim(mb_substr($res['body'], 0, 500)));
        }
        $data = $res['json'];
        if (!is_array($data)) {
            throw new \RuntimeException('emby auth response invalid');
        }
        $token = trim((string) ($data['AccessToken'] ?? ''));
        $uid = trim((string) ($data['User']['Id'] ?? ''));
        if ($token === '' || $uid === '') {
            throw new \RuntimeException('emby auth response missing access token or user id');
        }
        $this->token = $token;
        $this->userId = $uid;
    }

    /** @return array<int,array<string,mixed>> */
    private function getItems(string $parentId): array
    {
        $query = http_build_query([
            'ParentId' => $parentId,
            'Recursive' => 'false',
            'Fields' => 'Path,Size,DateCreated,SeriesName,IndexNumber,ParentIndexNumber',
            'api_key' => $this->token,
        ]);
        $url = $this->url . '/Users/' . rawurlencode($this->userId) . '/Items?' . $query;
        $res = Http::request('GET', $url, null, [], ['timeout' => 60]);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('emby list failed: status=' . $res['status'] . ' body=' . trim(mb_substr($res['body'], 0, 500)));
        }
        $data = $res['json'];
        if (!is_array($data)) {
            throw new \RuntimeException('emby list invalid response');
        }
        $items = $data['Items'] ?? [];
        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $parentID = $this->rootFolderId;
        if ($dir !== '/') {
            $parent = $this->get($dir);
            if ($parent->id !== '') {
                $parentID = $parent->id;
            }
        }
        $items = $this->getItems($parentID);
        $out = [];
        foreach ($items as $it) {
            $modified = time();
            if (!empty($it['DateCreated'])) {
                $ts = Util::parseTime($it['DateCreated']);
                if ($ts > 0) {
                    $modified = $ts;
                }
            }
            $name = trim((string) ($it['Name'] ?? ''));
            $id = trim((string) ($it['Id'] ?? ''));
            $isFolder = !empty($it['IsFolder']);
            $displayName = $name;
            if ($name !== '' && $id !== '') {
                $displayName = $isFolder
                    ? sprintf('%s (ID%s)', $name, $id)
                    : $this->buildFileDisplayName($it, $name, $id);
            }
            $obj = new Obj();
            $obj->id = $id;
            $obj->name = $displayName;
            $obj->path = Path::join($dir, $displayName);
            $obj->size = $isFolder ? 0 : (int) ($it['Size'] ?? 0);
            $obj->modified = $modified;
            $obj->created = $modified;
            $obj->isDir = $isFolder;
            $obj->provider = 'Emby';
            $out[] = $obj;
        }
        return $out;
    }

    /** @param array<string,mixed> $it */
    private function buildFileDisplayName(array $it, string $name, string $id): string
    {
        $rawPath = trim((string) ($it['Path'] ?? ''));
        $ext = '';
        $dot = strrpos(basename($rawPath), '.');
        if ($rawPath !== '' && $dot !== false) {
            $ext = substr(basename($rawPath), $dot);
        }
        if ($ext === '') {
            $dot = strrpos($name, '.');
            $ext = $dot !== false ? substr($name, $dot) : '';
        }
        $base = $ext !== '' && str_ends_with($name, $ext) ? trim(substr($name, 0, -strlen($ext))) : trim($name);
        $episodeCode = '';
        if (preg_match('/\bS\d{1,2}E\d{1,2}\b/i', $base, $m)) {
            $episodeCode = strtoupper($m[0]);
        } elseif ((int) ($it['ParentIndexNumber'] ?? 0) > 0 && (int) ($it['IndexNumber'] ?? 0) > 0) {
            $episodeCode = sprintf('S%02dE%02d', (int) $it['ParentIndexNumber'], (int) $it['IndexNumber']);
        }
        $title = trim($base);
        if ($episodeCode !== '') {
            $title = trim((string) preg_replace('/\bS\d{1,2}E\d{1,2}\b/i', '', $title));
            $title = trim($title, "-_:[]() ");
        }
        $series = trim((string) ($it['SeriesName'] ?? ''));
        if ($series === '' && $episodeCode !== '') {
            $idx = strpos($title, ' - ');
            if ($idx !== false && $idx > 0) {
                $series = trim(substr($title, 0, $idx));
                $title = trim(substr($title, $idx + 3));
            }
        }
        $core = $title;
        if ($series !== '') {
            if ($title === '' || strcasecmp($series, $title) === 0) {
                $core = $series;
            } else {
                $core = $series . ' ' . $title;
            }
        }
        if ($core === '') {
            $core = $base;
        }
        if ($episodeCode !== '') {
            $core = sprintf('%s - [%s]', $core, $episodeCode);
        }
        if ($ext === '') {
            return sprintf('%s (ID%s)', $core, $id);
        }
        return sprintf('%s (ID%s)%s', $core, $id, $ext);
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->id = $this->rootFolderId;
            $o->path = '/';
            $o->provider = 'Emby';
            return $o;
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        foreach ($this->list($parent) as $o) {
            if ($o->name === $name) {
                return $o;
            }
        }
        // Also allow lookup by raw item id for robustness.
        foreach ($this->getItems($this->rootFolderId) as $it) {
            if (trim((string) ($it['Id'] ?? '')) === $name) {
                $dummy = new Obj();
                $dummy->id = $name;
                $dummy->name = (string) ($it['Name'] ?? $name);
                $dummy->isDir = !empty($it['IsFolder']);
                $dummy->size = (int) ($it['Size'] ?? 0);
                $dummy->path = $path;
                return $dummy;
            }
        }
        throw new \RuntimeException('object not found');
    }

    private function joinUrlPath(string $suffix): string
    {
        $p = parse_url($this->url);
        $basePath = (string) ($p['path'] ?? '');
        $path = Path::join($basePath === '' ? '/' : $basePath, $suffix);
        $scheme = (string) ($p['scheme'] ?? 'http');
        $host = (string) ($p['host'] ?? '');
        $port = isset($p['port']) ? ':' . $p['port'] : '';
        return $scheme . '://' . $host . $port . $path;
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        if ($file->isDir) {
            throw new \RuntimeException('not a file');
        }
        $fileID = trim($file->id);
        if ($fileID === '') {
            throw new \RuntimeException('invalid file id');
        }
        $useDownload = $this->linkMethod === 'download';
        $mediaSourceID = '';
        $mediaContainer = '';
        if (!$useDownload) {
            $q = http_build_query(['Fields' => 'MediaSources', 'api_key' => $this->token]);
            $detailUrl = $this->url . '/Users/' . rawurlencode($this->userId) . '/Items/' . rawurlencode($fileID) . '?' . $q;
            $res = Http::request('GET', $detailUrl, null, [], ['timeout' => 30]);
            if ($res['status'] >= 200 && $res['status'] < 300 && is_array($res['json'])) {
                $sources = $res['json']['MediaSources'] ?? [];
                if (is_array($sources) && $sources !== []) {
                    foreach ($sources as $s) {
                        if (!is_array($s)) {
                            continue;
                        }
                        if (trim((string) ($s['Id'] ?? '')) !== '' && !empty($s['SupportsDirectStream'])) {
                            $mediaSourceID = trim((string) $s['Id']);
                            $mediaContainer = trim((string) ($s['Container'] ?? ''));
                            break;
                        }
                    }
                    if ($mediaSourceID === '') {
                        foreach ($sources as $s) {
                            if (is_array($s) && trim((string) ($s['Id'] ?? '')) !== '') {
                                $mediaSourceID = trim((string) $s['Id']);
                                $mediaContainer = trim((string) ($s['Container'] ?? ''));
                                break;
                            }
                        }
                    }
                }
            }
        }
        if ($useDownload) {
            $url = $this->joinUrlPath('/Items/' . rawurlencode($fileID) . '/Download');
        } else {
            $suffix = $mediaContainer !== ''
                ? '/Videos/' . rawurlencode($fileID) . '/stream.' . rawurlencode($mediaContainer)
                : '/Videos/' . rawurlencode($fileID) . '/stream';
            $url = $this->joinUrlPath($suffix);
        }
        $query = ['api_key' => $this->token];
        if ($mediaSourceID !== '') {
            $query['MediaSourceId'] = $mediaSourceID;
        }
        if (!$useDownload) {
            $query['Static'] = 'true';
        }
        $url .= '?' . http_build_query($query);
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36'],
        ];
    }
}
