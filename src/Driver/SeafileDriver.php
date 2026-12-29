<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;

/**
 * Port of drivers/seafile (Seafile Web API v2).
 */
final class SeafileDriver extends AbstractDriver
{
    private string $address = '';
    private string $authorization = '';
    private string $token = '';
    private string $userName = '';
    private string $password = '';
    private string $rootFolderPath = '/';
    private string $repoId = '';
    private string $repoPwd = '';
    private string $rootType = 'simple';
    private string $rootLibId = '';
    private string $rootLibPath = '/';
    /** @var array<string,array<string,mixed>> */
    private array $libCache = [];
    /** @var array<string,array{ok:bool,time:int}> */
    private array $decryptState = [];

    public static function info(): array
    {
        return self::metaInfo('Seafile');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->address = rtrim($this->addStr('address'), '/');
        if ($this->address === '') {
            throw new \RuntimeException('address is required');
        }
        $this->token = $this->addStr('token');
        $this->userName = $this->addStr('username');
        $this->password = $this->addStr('password');
        $this->repoId = trim($this->addStr('repoId'));
        $this->repoPwd = $this->addStr('repoPwd');
        $this->getToken();
        $this->rootFolderPath = Path::fixAndClean($this->addStr('root_folder_path', '/'));
        if ($this->repoId !== '') {
            $lib = $this->getLibraryInfo($this->repoId);
            $this->libCache[$this->repoId] = $lib;
            $this->rootType = 'library';
            $this->rootLibId = $this->repoId;
            $this->rootLibPath = $this->rootFolderPath;
            return;
        }
        if (strlen($this->rootFolderPath) <= 1) {
            $this->rootType = 'simple';
            $this->rootLibPath = $this->rootFolderPath;
            return;
        }
        $libs = $this->listLibraries();
        $prefix = substr($this->rootFolderPath, 1);
        foreach ($libs as $lib) {
            $name = (string) ($lib['name'] ?? '');
            if ($name === '' || !str_starts_with($prefix, $name)) {
                continue;
            }
            $rest = substr($prefix, strlen($name));
            if ($rest !== '' && $rest[0] !== '/') {
                // avoid matching a library whose name is only a prefix of a path segment
                continue;
            }
            $p = $rest === '' ? '/' : $rest;
            $this->rootType = 'library';
            $this->rootLibId = (string) ($lib['id'] ?? '');
            $this->rootLibPath = $p;
            return;
        }
        throw new \RuntimeException('Library for root folder path "' . $this->rootFolderPath . '" not found');
    }

    private function getToken(): void
    {
        if ($this->token !== '') {
            $this->authorization = 'Token ' . $this->token;
            return;
        }
        $res = Http::request('POST', $this->address . '/api2/auth-token/', [
            'username' => $this->userName,
            'password' => $this->password,
        ], [], ['form_urlencoded' => true, 'timeout' => 30]);
        if ($res['status'] >= 400) {
            throw new \RuntimeException('get token failed: ' . mb_substr($res['body'], 0, 500));
        }
        $json = $res['json'];
        $token = is_array($json) ? (string) ($json['token'] ?? '') : '';
        if ($token === '') {
            throw new \RuntimeException('get token failed: invalid response');
        }
        $this->authorization = 'Token ' . $token;
    }

    /**
     * @param array<string,mixed> $opts query (array), form (array), multipart (array), no_redirect (bool)
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function request(string $method, string $pathname, array $query = [], ?array $form = null, ?array $multipart = null, bool $noRedirect = false): array
    {
        $full = str_starts_with($pathname, 'http') ? $pathname : $this->address . $pathname;
        if ($query !== []) {
            $full .= (str_contains($full, '?') ? '&' : '?') . http_build_query($query);
        }
        $headers = ['Authorization' => $this->authorization];
        $res = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $opts = ['timeout' => $multipart !== null ? 0 : 120, 'follow' => !$noRedirect];
            if ($multipart !== null) {
                $res = Http::request($method, $full, $multipart, $headers, array_merge($opts, ['form' => true]));
            } elseif ($form !== null) {
                $res = Http::request($method, $full, $form, $headers, array_merge($opts, ['form_urlencoded' => true]));
            } else {
                $res = Http::request($method, $full, null, $headers, $opts);
            }
            if ($res['status'] !== 401) {
                break;
            }
            $this->getToken();
            $headers = ['Authorization' => $this->authorization];
        }
        if ($res['status'] >= 400) {
            throw new \RuntimeException('request failed: ' . mb_substr($res['body'], 0, 500));
        }
        return $res;
    }

    /** @return array<int,array<string,mixed>> */
    private function listLibraries(): array
    {
        $res = $this->request('GET', '/api2/repos/');
        $data = $res['json'];
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $lib) {
            if (!is_array($lib)) {
                continue;
            }
            $id = (string) ($lib['id'] ?? '');
            if ($id !== '') {
                $this->libCache[$id] = $lib;
            }
            $out[] = $lib;
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function getLibraryInfo(string $repoId): array
    {
        if (isset($this->libCache[$repoId])) {
            return $this->libCache[$repoId];
        }
        $res = $this->request('GET', '/api2/repos/' . rawurlencode($repoId) . '/');
        $data = $res['json'];
        if (!is_array($data)) {
            throw new \RuntimeException('invalid library info response');
        }
        $this->libCache[$repoId] = $data;
        return $data;
    }

    private function decryptLibrary(string $repoId): void
    {
        $lib = $this->getLibraryInfo($repoId);
        if (empty($lib['encrypted'])) {
            return;
        }
        if ($this->repoPwd === '') {
            throw new \RuntimeException('library password not configured');
        }
        $now = time();
        $st = $this->decryptState[$repoId] ?? null;
        if ($st !== null) {
            if ($st['ok'] && $now - $st['time'] <= 1800) {
                return;
            }
            if (!$st['ok'] && $now - $st['time'] <= 10) {
                throw new \RuntimeException('library password is incorrect');
            }
        }
        $res = $this->request('POST', '/api2/repos/' . rawurlencode($repoId) . '/', [], ['password' => $this->repoPwd]);
        $ok = str_contains($res['body'], 'success');
        $this->decryptState[$repoId] = ['ok' => $ok, 'time' => time()];
        if (!$ok) {
            throw new \RuntimeException('library password is incorrect');
        }
    }

    /**
     * @return array{0:string,1:string} repo id and path inside the repository
     */
    private function resolveRepo(string $path): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($this->rootType === 'library') {
            if ($path === '/') {
                return [$this->rootLibId, $this->rootLibPath === '' ? '/' : $this->rootLibPath];
            }
            return [$this->rootLibId, Path::join($this->rootLibPath, $path)];
        }
        if ($path === '/') {
            return ['', '/'];
        }
        $trim = ltrim($path, '/');
        $parts = explode('/', $trim, 2);
        $libName = $parts[0];
        $rest = $parts[1] ?? '';
        foreach ($this->listLibraries() as $lib) {
            if ((string) ($lib['name'] ?? '') === $libName) {
                $id = (string) ($lib['id'] ?? '');
                return [$id, $rest === '' ? '/' : Path::fixAndClean('/' . $rest)];
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        if ($this->rootType === 'simple' && $dir === '/') {
            $out = [];
            foreach ($this->listLibraries() as $lib) {
                $name = (string) ($lib['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $o = new Obj();
                $o->id = (string) ($lib['id'] ?? '');
                $o->name = $name;
                $o->isDir = true;
                $o->size = 0;
                $o->modified = (int) ($lib['mtime'] ?? 0);
                $o->created = $o->modified;
                $o->path = Path::join('/', $name);
                $o->provider = 'Seafile';
                $out[] = $o;
            }
            return $out;
        }
        [$repoId, $repoPath] = $this->resolveRepo($dir);
        if ($repoId === '') {
            throw new \RuntimeException('object not found');
        }
        $this->decryptLibrary($repoId);
        $res = $this->request('GET', '/api2/repos/' . rawurlencode($repoId) . '/dir/', ['p' => $repoPath]);
        $data = $res['json'];
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $f) {
            if (!is_array($f)) {
                continue;
            }
            $name = (string) ($f['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $o = new Obj();
            $o->id = $repoId;
            $o->name = $name;
            $o->size = (int) ($f['size'] ?? 0);
            $o->isDir = (string) ($f['type'] ?? '') === 'dir';
            $o->modified = (int) ($f['mtime'] ?? 0);
            $o->created = $o->modified;
            $o->path = Path::join($dir, $name);
            $o->provider = 'Seafile';
            $out[] = $o;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            if ($this->rootType === 'library') {
                $lib = $this->libCache[$this->rootLibId] ?? $this->getLibraryInfo($this->rootLibId);
                $o->id = $this->rootLibId;
                $name = (string) ($lib['name'] ?? '');
                if ($name !== '') {
                    $o->name = $name;
                }
                $o->modified = (int) ($lib['mtime'] ?? $o->modified);
            }
            $o->path = '/';
            $o->provider = 'Seafile';
            return $o;
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        foreach ($this->list($parent) as $o) {
            if ($o->name === $name) {
                return $o;
            }
        }
        throw new \RuntimeException('object not found');
    }

    private function unquote(string $body): string
    {
        $d = json_decode($body, true);
        if (is_string($d)) {
            return $d;
        }
        return trim($body, "\"' \r\n");
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        [$repoId, $repoPath] = $this->resolveRepo($path);
        if ($repoId === '') {
            throw new \RuntimeException('object not found');
        }
        $res = $this->request('GET', '/api2/repos/' . rawurlencode($repoId) . '/file/', ['p' => $repoPath, 'reuse' => '1']);
        $url = $this->unquote($res['body']);
        if ($url === '') {
            throw new \RuntimeException('empty download link');
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        [$repoId, $repoPath] = $this->resolveRepo($parentDir);
        $this->request('POST', '/api2/repos/' . rawurlencode($repoId) . '/dir/', ['p' => Path::join($repoPath, $name)], ['operation' => 'mkdir']);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        [$srcRepo, $srcP] = $this->resolveRepo($srcPath);
        [$dstRepo, $dstP] = $this->resolveRepo($dstDir);
        $this->request('POST', '/api2/repos/' . rawurlencode($srcRepo) . '/file/', ['p' => $srcP], [
            'operation' => 'move',
            'dst_repo' => $dstRepo,
            'dst_dir' => $dstP,
        ], null, true);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        [$repoId, $repoPath] = $this->resolveRepo($path);
        $this->request('POST', '/api2/repos/' . rawurlencode($repoId) . '/file/', ['p' => $repoPath], [
            'operation' => 'rename',
            'newname' => $newName,
        ], null, true);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        [$srcRepo, $srcP] = $this->resolveRepo($srcPath);
        [$dstRepo, $dstP] = $this->resolveRepo($dstDir);
        $this->request('POST', '/api2/repos/' . rawurlencode($srcRepo) . '/file/', ['p' => $srcP], [
            'operation' => 'copy',
            'dst_repo' => $dstRepo,
            'dst_dir' => $dstP,
        ]);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        [$repoId, $repoPath] = $this->resolveRepo($path);
        $this->request('DELETE', '/api2/repos/' . rawurlencode($repoId) . '/file/', ['p' => $repoPath]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        [$repoId, $dstP] = $this->resolveRepo($dstDir);
        $res = $this->request('GET', '/api2/repos/' . rawurlencode($repoId) . '/upload-link/', ['p' => $dstP]);
        $uploadUrl = $this->unquote($res['body']);
        if ($uploadUrl === '') {
            throw new \RuntimeException('empty upload link');
        }
        $this->request('POST', $uploadUrl, [], null, [
            'parent_dir' => $dstP,
            'replace' => '1',
            'file' => new \CURLFile($sourceFile, '', $name),
        ]);
    }
}
