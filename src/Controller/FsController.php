<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Driver\DriverRegistry;
use OpenList\Fs\Fs;
use OpenList\Fs\IndexService;
use OpenList\Fs\MultipartService;
use OpenList\Fs\Obj;
use OpenList\Fs\OfflineDownloadService;
use OpenList\Fs\Policy;
use OpenList\Fs\Types;
use OpenList\Http\ApiException;
use OpenList\Http\MultipartParser;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of server/handles/fsread.go, fsmanage.go, fsup.go and search.go.
 */
final class FsController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function fail(string $message, int $code = 500): never
    {
        throw new ApiException($message, $code);
    }

    private function joinUserPath(array $user, string $path): string
    {
        try {
            return Path::joinBasePath((string) $user['base_path'], $path);
        } catch (\InvalidArgumentException $e) {
            $this->fail($e->getMessage(), 403);
        }
    }

    private function requireAccess(array $user, ?array $meta, string $path, string $password): void
    {
        if (!Policy::canAccess($user, $meta, $path, $password)) {
            $this->fail('password is incorrect or you have no permission', 403);
        }
    }

    private function isEncrypt(?array $meta, string $path): bool
    {
        if (Policy::isStorageSignEnabled($this->app->fs, $path)) {
            return true;
        }
        if ($meta === null || (string) $meta['password'] === '') {
            return false;
        }
        return Fs::metaCoversPath((string) $meta['path'], $path, (bool) $meta['p_sub']);
    }

    private function objToResp(Obj $obj, string $parent, bool $encrypt, bool $withDetails = false): array
    {
        $sign = '';
        if (!$obj->isDir && ($encrypt || $this->app->settings->getBool('sign_all'))) {
            $sign = $this->app->sign->sign(Path::join($parent, $obj->name));
        }
        return $obj->toResp($parent, $sign, $withDetails);
    }

    /**
     * @param array<int,Obj> $objs
     * @return array{0:int,1:array<int,Obj>}
     */
    private static function paginateObjs(array $objs, int $page, int $perPage): array
    {
        $total = count($objs);
        if ($page < 1) {
            $page = 1;
        }
        if ($perPage < 1 || $perPage > $total) {
            $perPage = max(1, $total);
        }
        $start = ($page - 1) * $perPage;
        if ($start >= $total) {
            return [$total, []];
        }
        return [$total, array_slice($objs, $start, $perPage)];
    }

    private function mustProxy(array $storage): bool
    {
        $map = DriverRegistry::infoMap();
        $cfg = $map[$storage['driver']]['config'] ?? [];
        return !empty($cfg['only_proxy']) || !empty($cfg['no_link_url']);
    }

    // ------------------------------------------------------------------
    // Read APIs
    // ------------------------------------------------------------------

    public function list(Request $request): Response
    {
        $path = $request->str('path');
        if (str_starts_with($path, '/@s')) {
            return (new ShareController($this->app))->sharingList(
                $request,
                substr($path, 3),
                $request->str('password'),
                $request->int('page', 0),
                $request->int('per_page', 0)
            );
        }
        $user = $this->app->user;
        if (Users::isGuest($user) && !empty($user['disabled'])) {
            $this->fail('Guest user is disabled, login please', 401);
        }
        $reqPath = $this->joinUserPath($user, $path);
        $meta = $this->app->fs->nearestMeta($reqPath);
        $this->app->meta = $meta;
        $this->requireAccess($user, $meta, $reqPath, $request->str('password'));

        $canWriteContentAtPath = Policy::canWrite($user, $meta, $reqPath)
            && (Users::canWriteContent($user) || Policy::canWriteContentBypassUserPerms($meta, $reqPath));
        if ($request->bool('refresh') && !$canWriteContentAtPath) {
            $this->fail('Refresh without permission', 403);
        }
        $withDetails = !Users::isGuest($user) && !$this->app->settings->getBool('hide_storage_details');

        try {
            $objs = $this->app->fs->rawList($reqPath, $withDetails, $request->bool('refresh'));
        } catch (\Throwable $e) {
            $this->fail('failed get objs: ' . $e->getMessage(), 500);
        }

        if (Policy::shouldHideByMeta($user, $meta, $reqPath)) {
            $hide = (string) $meta['hide'];
            $objs = array_values(array_filter($objs, static fn (Obj $o) => !Policy::matchesHide($o->name, $hide)));
        }
        $readable = [];
        foreach ($objs as $obj) {
            $objPath = Path::join($reqPath, $obj->name);
            $objMeta = $obj->isDir ? $this->app->fs->nearestMeta($objPath) : $meta;
            if (Policy::canRead($user, $objMeta, $objPath)) {
                $readable[] = $obj;
            }
        }

        [$total, $slice] = self::paginateObjs($readable, $request->int('page', 0), $request->int('per_page', 0));
        $provider = 'unknown';
        try {
            [, , $storage] = $this->app->fs->resolve($reqPath);
            $provider = Fs::providerName($storage);
        } catch (\Throwable) {
        }
        $encrypt = $this->isEncrypt($meta, $reqPath);
        $content = [];
        foreach ($slice as $obj) {
            $content[] = $this->objToResp($obj, $reqPath, $encrypt, $withDetails);
        }
        $readme = '';
        $header = '';
        if ($meta !== null) {
            if (Fs::metaCoversPath((string) $meta['path'], $reqPath, (bool) $meta['r_sub'])) {
                $readme = (string) $meta['readme'];
            }
            if (Fs::metaCoversPath((string) $meta['path'], $reqPath, (bool) $meta['header_sub'])) {
                $header = (string) $meta['header'];
            }
        }
        return Response::json([
            'content' => $content,
            'total' => $total,
            'readme' => $readme,
            'header' => $header,
            'write' => Policy::canWrite($user, $meta, $reqPath),
            'write_content_bypass' => Policy::canWriteContentBypassUserPerms($meta, $reqPath),
            'provider' => $provider,
        ]);
    }

    public function get(Request $request): Response
    {
        $path = $request->str('path');
        if (str_starts_with($path, '/@s')) {
            return (new ShareController($this->app))->sharingGet($request, substr($path, 3), $request->str('password'));
        }
        $user = $this->app->user;
        if (Users::isGuest($user) && !empty($user['disabled'])) {
            $this->fail('Guest user is disabled, login please', 401);
        }
        $reqPath = $this->joinUserPath($user, $path);
        $meta = $this->app->fs->nearestMeta($reqPath);
        $this->app->meta = $meta;
        $this->requireAccess($user, $meta, $reqPath, $request->str('password'));

        $withDetails = !Users::isGuest($user) && !$this->app->settings->getBool('hide_storage_details');
        try {
            $obj = $this->app->fs->rawGet($reqPath, $withDetails);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $this->fail((str_contains($msg, 'storage not found') ? 'failed get storage: ' : 'failed get obj: ') . $msg, 500);
        }
        $provider = $obj->provider;
        $storage = null;
        try {
            [, , $storage] = $this->app->fs->resolve($reqPath);
            if ($provider === '') {
                $provider = Fs::providerName($storage);
            }
        } catch (\Throwable) {
            if ($provider === '') {
                $provider = 'unknown';
            }
        }
        $rawUrl = '';
        if (!$obj->isDir && $storage !== null) {
            $link = null;
            try {
                [$link] = $this->app->fs->rawLink($reqPath, [
                    'redirect' => true,
                    'ip' => $request->clientIp(),
                    'user_agent' => $request->header('user-agent'),
                    'header' => $request->headers,
                ]);
            } catch (\Throwable $e) {
                $this->fail($e->getMessage(), 500);
            }
            $kind = (string) ($link['kind'] ?? '');
            $hasHeaders = !empty($link['headers']);
            if ($this->mustProxy($storage) || !empty($storage['web_proxy']) || $kind === 'local' || ($kind === 'remote' && $hasHeaders) || (string) ($link['url'] ?? '') === '') {
                $query = '';
                if ($this->isEncrypt($meta, $reqPath) || $this->app->settings->getBool('sign_all')) {
                    $query = '?sign=' . rawurlencode($this->app->sign->sign($reqPath));
                }
                $rawUrl = $this->app->apiUrl($request) . '/p' . Path::encodePath($reqPath) . $query;
            } else {
                $rawUrl = (string) ($link['url'] ?? '');
            }
        }
        $parentPath = Path::dir($reqPath);
        $related = [];
        if (!$obj->isDir && Types::fileType($obj->name) === Types::VIDEO) {
            try {
                $sameLevel = $this->app->fs->rawList($parentPath);
                $nameWithoutExt = (string) preg_replace('/\.[^.]+$/', '', $obj->name);
                foreach ($sameLevel as $o) {
                    if ($o->name === $obj->name) {
                        continue;
                    }
                    if (str_starts_with($o->name, $nameWithoutExt)) {
                        $related[] = $o;
                    }
                }
            } catch (\Throwable) {
            }
        }
        $parentMeta = $this->app->fs->nearestMeta($parentPath);
        $relatedEncrypt = $this->isEncrypt($parentMeta, $parentPath);
        $relatedResp = [];
        foreach ($related as $o) {
            $relatedResp[] = $this->objToResp($o, $parentPath, $relatedEncrypt, false);
        }
        $resp = $this->objToResp($obj, $parentPath, $this->isEncrypt($meta, $reqPath), $withDetails);
        $resp['raw_url'] = $rawUrl;
        $readme = '';
        $header = '';
        if ($meta !== null) {
            if (Fs::metaCoversPath((string) $meta['path'], $reqPath, (bool) $meta['r_sub'])) {
                $readme = (string) $meta['readme'];
            }
            if (Fs::metaCoversPath((string) $meta['path'], $reqPath, (bool) $meta['header_sub'])) {
                $header = (string) $meta['header'];
            }
        }
        $resp['readme'] = $readme;
        $resp['header'] = $header;
        $resp['provider'] = $provider;
        $resp['related'] = $relatedResp;
        return Response::json($resp);
    }

    public function dirs(Request $request): Response
    {
        $path = $request->str('path');
        $forceRoot = $request->bool('force_root');
        $user = $this->app->user;
        if ($forceRoot) {
            if (!Users::isAdmin($user)) {
                $this->fail('Permission denied', 403);
            }
            $reqPath = Path::fixAndClean($path);
        } else {
            $reqPath = $this->joinUserPath($user, $path);
        }
        $meta = $this->app->fs->nearestMeta($reqPath);
        $this->requireAccess($user, $meta, $reqPath, $request->str('password'));
        try {
            $objs = $this->app->fs->rawList($reqPath);
        } catch (\Throwable $e) {
            $this->fail($e->getMessage(), 500);
        }
        $dirs = [];
        foreach ($objs as $obj) {
            if ($obj->isDir) {
                $dirs[] = ['name' => $obj->name, 'modified' => Util::rfc3339($obj->modified)];
            }
        }
        return Response::json($dirs);
    }

    public function search(Request $request): Response
    {
        $parent = $request->str('parent', '/');
        $keywords = trim($request->str('keywords'));
        $scope = $request->int('scope', 0);
        $page = $request->int('page', 0);
        $perPage = $request->int('per_page', 0);
        if ($page < 1) {
            $this->fail("page can't < 1", 400);
        }
        if ($perPage < 1) {
            $this->fail("per_page can't < 1", 400);
        }
        $user = $this->app->user;
        $reqParent = $this->joinUserPath($user, $parent);
        $searchPassword = $request->str('password');
        $this->requireAccess($user, $this->app->fs->nearestMeta($reqParent), $reqParent, $searchPassword);
        if ($this->app->settings->get('search_index', 'none') !== 'none') {
            [$nodes, $total] = (new IndexService($this->app))->search($user, $reqParent, $keywords, $scope, $page, $perPage, $searchPassword);
            $content = [];
            foreach ($nodes as $n) {
                $n['is_dir'] = (bool) $n['is_dir'];
                $n['type'] = Types::objType((string) $n['name'], (bool) $n['is_dir']);
                $content[] = $n;
            }
            return Response::json(['content' => $content, 'total' => $total]);
        }
        $terms = preg_split('/\s+/u', strtolower($keywords), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $queue = [[$reqParent, 0]];
        $found = [];
        $visited = 0;
        $maxNodes = 3000;
        $maxDepth = 10;
        while ($queue !== [] && $visited < $maxNodes) {
            [$dir, $depth] = array_shift($queue);
            $dirMeta = $this->app->fs->nearestMeta($dir);
            $hide = ($dirMeta !== null && Policy::shouldHideByMeta($user, $dirMeta, $dir)) ? (string) $dirMeta['hide'] : '';
            try {
                $objs = $this->app->fs->rawList($dir);
            } catch (\Throwable) {
                continue;
            }
            foreach ($objs as $obj) {
                $visited++;
                if ($hide !== '' && Policy::matchesHide($obj->name, $hide)) {
                    continue;
                }
                $objPath = Path::join($dir, $obj->name);
                $objMeta = $obj->isDir ? $this->app->fs->nearestMeta($objPath) : $dirMeta;
                if (!Policy::canRead($user, $objMeta, $objPath)) {
                    continue;
                }
                $scopeOk = $scope === 0 || ($scope === 1 && $obj->isDir) || ($scope === 2 && !$obj->isDir);
                if ($scopeOk && self::nameMatches($obj->name, $terms)) {
                    $found[] = [
                        'parent' => $dir,
                        'name' => $obj->name,
                        'is_dir' => $obj->isDir,
                        'size' => $obj->size,
                        'type' => Types::objType($obj->name, $obj->isDir),
                    ];
                }
                if ($obj->isDir && $depth < $maxDepth) {
                    $queue[] = [$objPath, $depth + 1];
                }
            }
        }
        $total = count($found);
        $start = ($page - 1) * $perPage;
        $slice = $start >= $total ? [] : array_slice($found, $start, $perPage);
        return Response::json(['content' => $slice, 'total' => $total]);
    }

    /** @param array<int,string> $terms */
    private static function nameMatches(string $name, array $terms): bool
    {
        if ($terms === []) {
            return true;
        }
        $lower = function_exists('mb_strtolower') ? mb_strtolower($name) : strtolower($name);
        foreach ($terms as $term) {
            if (!str_contains($lower, $term)) {
                return false;
            }
        }
        return true;
    }

    // ------------------------------------------------------------------
    // Write APIs
    // ------------------------------------------------------------------

    public function mkdir(Request $request): Response
    {
        $user = $this->app->user;
        $reqPath = $this->joinUserPath($user, $request->str('path'));
        $parentPath = Path::dir($reqPath);
        $parentMeta = $this->app->fs->nearestMeta($parentPath);
        if (!Users::canWriteContent($user) && !Policy::canWriteContentBypassUserPerms($parentMeta, $parentPath)) {
            $this->fail('permission denied', 403);
        }
        if (!Policy::canWrite($user, $parentMeta, $parentPath)) {
            $this->fail('permission denied', 403);
        }
        try {
            $this->app->fs->rawMakeDir($reqPath);
        } catch (\Throwable $e) {
            $this->fail($e->getMessage(), 500);
        }
        return Response::json(null);
    }

    public function rename(Request $request): Response
    {
        $user = $this->app->user;
        if (!Users::canRename($user)) {
            $this->fail('permission denied', 403);
        }
        $reqPath = $this->joinUserPath($user, $request->str('path'));
        $name = $request->str('name');
        if (self::isInvalidName($name)) {
            $this->fail('using relative path is not allowed', 403);
        }
        $parentPath = Path::dir($reqPath);
        $parentMeta = $this->app->fs->nearestMeta($parentPath);
        if (!Policy::canWrite($user, $parentMeta, $parentPath)) {
            $this->fail('permission denied', 403);
        }
        if (!$request->bool('overwrite')) {
            $dstPath = Path::join($parentPath, $name);
            if ($dstPath !== $reqPath && $this->app->fs->rawExists($dstPath)) {
                $this->fail('file [' . $name . '] exists', 403);
            }
        }
        try {
            $this->app->fs->rawRename($reqPath, $name);
        } catch (\Throwable $e) {
            $this->fail($e->getMessage(), 500);
        }
        return Response::json(null);
    }

    public function move(Request $request): Response
    {
        return $this->transfer($request, true);
    }

    public function copy(Request $request): Response
    {
        return $this->transfer($request, false);
    }

    private function transfer(Request $request, bool $isMove): Response
    {
        $names = $request->strList('names');
        if ($names === []) {
            $this->fail('Empty file names', 400);
        }
        $user = $this->app->user;
        if ($isMove ? !Users::canMove($user) : !Users::canCopy($user)) {
            $this->fail('permission denied', 403);
        }
        $srcDir = $this->joinUserPath($user, $request->str('src_dir'));
        $srcMeta = $this->app->fs->nearestMeta($srcDir);
        if ($isMove ? !Policy::canWrite($user, $srcMeta, $srcDir) : !Policy::canRead($user, $srcMeta, $srcDir)) {
            $this->fail('permission denied', 403);
        }
        $dstDir = $this->joinUserPath($user, $request->str('dst_dir'));
        $dstMeta = $this->app->fs->nearestMeta($dstDir);
        if (!Policy::canWrite($user, $dstMeta, $dstDir)) {
            $this->fail('permission denied', 403);
        }
        $overwrite = $request->bool('overwrite');
        $skipExisting = $request->bool('skip_existing');
        $merge = !$isMove && $request->bool('merge');
        $createdTasks = [];
        foreach ($names as $name) {
            if (self::isInvalidName($name)) {
                $this->fail('using relative path is not allowed', 403);
            }
            $srcPath = Path::join($srcDir, $name);
            if (!Path::isSubPath($srcDir, $srcPath) || $srcPath === $srcDir) {
                continue;
            }
            $base = Path::base($srcPath);
            if ($base === '.' || $base === '/') {
                $this->fail('invalid file name [' . $name . ']', 400);
            }
            $dstPath = Path::join($dstDir, $base);
            if (!$overwrite && $this->app->fs->rawExists($dstPath)) {
                if (!$skipExisting && !$merge) {
                    $this->fail('file [' . $name . '] exists', 403);
                }
                if (!$merge) {
                    continue;
                }
                $dstIsDir = false;
                try {
                    $dstIsDir = $this->app->fs->rawGet($dstPath)->isDir;
                } catch (\Throwable) {
                }
                if (!$dstIsDir) {
                    continue;
                }
            }
            $totalBytes = 0;
            try {
                $srcObj = $this->app->fs->rawGet($srcPath);
                if (!$srcObj->isDir) {
                    $totalBytes = $srcObj->size;
                }
            } catch (\Throwable) {
            }
            $task = $this->app->tasks()->create(
                $isMove ? 'move' : 'copy',
                ($isMove ? 'move' : 'copy') . ' [' . $srcPath . '] to [' . $dstDir . ']',
                (int) $user['id'],
                ['src' => $srcPath, 'dst_dir' => $dstDir, 'name' => $base],
                $totalBytes
            );
            $createdTasks[] = $this->app->tasks()->toInfo($task);
        }
        if ($createdTasks !== []) {
            $verb = $isMove ? 'move' : 'copy';
            return Response::json([
                'message' => 'Successfully created ' . count($createdTasks) . ' ' . $verb . ' task(s)',
                'tasks' => $createdTasks,
            ]);
        }
        return Response::json([
            'message' => $isMove ? 'Move operations completed immediately' : 'Copy operations completed immediately',
        ]);
    }

    public function remove(Request $request): Response
    {
        $names = $request->strList('names');
        if ($names === []) {
            $this->fail('Empty file names', 400);
        }
        $user = $this->app->user;
        if (!Users::canRemove($user)) {
            $this->fail('permission denied', 403);
        }
        $dir = $this->joinUserPath($user, $request->str('dir'));
        $meta = $this->app->fs->nearestMeta($dir);
        if (!Policy::canWrite($user, $meta, $dir)) {
            $this->fail('permission denied', 403);
        }
        foreach ($names as $name) {
            if (self::isInvalidName($name)) {
                $this->fail('using relative path is not allowed', 403);
            }
            $full = Path::join($dir, $name);
            if (!Path::isSubPath($dir, $full) || $full === $dir) {
                continue;
            }
            try {
                $this->app->fs->rawRemove($full);
            } catch (\Throwable $e) {
                $this->fail($e->getMessage(), 500);
            }
        }
        return Response::json(null);
    }

    private function checkUploadPermission(array $user, string $reqPath): void
    {
        $parentPath = Path::dir($reqPath);
        $parentMeta = $this->app->fs->nearestMeta($parentPath);
        if (!Users::canWriteContent($user) && !Policy::canWriteContentBypassUserPerms($parentMeta, $parentPath)) {
            $this->fail('permission denied', 403);
        }
        if (!Policy::canWrite($user, $parentMeta, $parentPath)) {
            $this->fail('permission denied', 403);
        }
    }

    private function lastModified(Request $request): int
    {
        $raw = trim($request->header('last-modified'));
        if ($raw !== '' && preg_match('/^\d+$/', $raw)) {
            $ms = (int) $raw;
            return $ms > 0 ? intdiv($ms, 1000) : time();
        }
        return time();
    }

    /** PUT /api/fs/put: raw request body is the file content. */
    public function put(Request $request): Response
    {
        $filePath = rawurldecode($request->header('file-path'));
        $user = $this->app->user;
        $reqPath = $this->joinUserPath($user, $filePath);
        $overwrite = strtolower($request->header('overwrite')) !== 'false';
        $this->checkUploadPermission($user, $reqPath);
        if (!$overwrite && $this->app->fs->rawExists($reqPath)) {
            $this->fail('file exists', 403);
        }
        $dir = Path::dir($reqPath);
        $name = Path::base($reqPath);
        if (self::isInvalidName($name)) {
            $this->fail('using relative path is not allowed', 403);
        }
        if ($this->app->settings->getBool('ignore_system_files') && Path::isSystemFile($name)) {
            $this->fail('system file upload ignored', 403);
        }
        $mtime = $this->lastModified($request);
        $tmp = tempnam($this->app->config->tempDir, 'olphp_up_');
        if ($tmp === false) {
            $this->fail('failed to create temp file', 500);
        }
        $in = fopen('php://input', 'rb');
        $out = fopen($tmp, 'wb');
        if ($in === false || $out === false) {
            $this->fail('failed to read upload stream', 500);
        }
        $rate = $this->app->settings->getInt('stream_max_client_upload_speed', -1);
        while (!feof($in)) {
            $chunk = fread($in, 65536);
            if ($chunk === false) {
                break;
            }
            if ($chunk === '') {
                continue;
            }
            fwrite($out, $chunk);
            \OpenList\Support\RateLimiter::throttle(strlen($chunk), $rate);
        }
        fclose($in);
        fclose($out);
        if (strtolower($request->header('as-task')) === 'true') {
            $task = $this->app->tasks()->create('upload', 'upload [' . $name . '] to [' . $dir . ']', (int) $user['id'], [
                'dir' => $dir, 'name' => $name, 'tmp_file' => $tmp, 'mtime' => $mtime,
            ], (int) filesize($tmp));
            return Response::json(['task' => $this->app->tasks()->toInfo($task)]);
        }
        try {
            $this->app->fs->rawPut($dir, $name, $tmp, $mtime);
        } catch (\Throwable $e) {
            $this->fail($e->getMessage(), 500);
        } finally {
            @unlink($tmp);
        }
        return Response::json(null);
    }

    /** PUT/POST /api/fs/form: multipart upload with field "file". */
    public function form(Request $request): Response
    {
        $filePath = rawurldecode($request->header('file-path'));
        $user = $this->app->user;
        $reqPath = $this->joinUserPath($user, $filePath);
        $overwrite = strtolower($request->header('overwrite')) !== 'false';
        $this->checkUploadPermission($user, $reqPath);
        if (!$overwrite && $this->app->fs->rawExists($reqPath)) {
            $this->fail('file exists', 403);
        }
        $dir = Path::dir($reqPath);
        $name = Path::base($reqPath);
        if (self::isInvalidName($name)) {
            $this->fail('using relative path is not allowed', 403);
        }
        if ($this->app->settings->getBool('ignore_system_files') && Path::isSystemFile($name)) {
            $this->fail('system file upload ignored', 403);
        }
        $uploadRate = $this->app->settings->getInt('stream_max_client_upload_speed', -1);
        $uploaded = MultipartParser::extractFile($request, $this->app->config->tempDir, $uploadRate);
        if ($uploaded === null) {
            $this->fail('http: no such file', 500);
        }
        $mtime = $this->lastModified($request);
        if (strtolower($request->header('as-task')) === 'true') {
            $persist = tempnam($this->app->config->tempDir, 'olphp_task_');
            if ($persist === false || !@copy($uploaded['tmpFile'], $persist)) {
                $this->fail('failed to persist upload temp file', 500);
            }
            if (empty($uploaded['uploaded'])) {
                @unlink($uploaded['tmpFile']);
            }
            $task = $this->app->tasks()->create('upload', 'upload [' . $name . '] to [' . $dir . ']', (int) $user['id'], [
                'dir' => $dir, 'name' => $name, 'tmp_file' => $persist, 'mtime' => $mtime,
            ], (int) $uploaded['size']);
            return Response::json(['task' => $this->app->tasks()->toInfo($task)]);
        }
        try {
            $this->app->fs->rawPut($dir, $name, $uploaded['tmpFile'], $mtime);
        } catch (\Throwable $e) {
            $this->fail($e->getMessage(), 500);
        } finally {
            if (empty($uploaded['uploaded'])) {
                @unlink($uploaded['tmpFile']);
            }
        }
        return Response::json(null);
    }

    /** POST /api/fs/link (admin): returns a Link object with a signed URL. */
    public function link(Request $request): Response
    {
        $rawPath = Path::fixAndClean($request->str('path'));
        try {
            [, , $storage] = $this->app->fs->resolve($rawPath);
        } catch (\Throwable $e) {
            $this->fail($e->getMessage(), 500);
        }
        if ($this->mustProxy($storage)) {
            $url = $this->app->apiUrl($request) . '/p' . Path::encodePath($rawPath)
                . '?d&sign=' . rawurlencode($this->app->sign->sign($rawPath));
            return Response::json([
                'url' => $url,
                'header' => new \stdClass(),
                'concurrency' => 0,
                'part_size' => 0,
                'content_length' => 0,
            ]);
        }
        try {
            [$link] = $this->app->fs->rawLink($rawPath, [
                'redirect' => true,
                'ip' => $request->clientIp(),
                'user_agent' => $request->header('user-agent'),
                'header' => $request->headers,
            ]);
        } catch (\Throwable $e) {
            $this->fail($e->getMessage(), 500);
        }
        return Response::json([
            'url' => (string) ($link['url'] ?? ''),
            'header' => (object) ($link['headers'] ?? []),
            'concurrency' => 0,
            'part_size' => 0,
            'content_length' => (int) ($link['contentLength'] ?? 0),
        ]);
    }

    /** POST /api/fs/batch_rename */
    public function batchRename(Request $request): Response
    {
        $user = $this->app->user;
        if (!Users::canRename($user)) {
            $this->fail('permission denied', 403);
        }
        $reqPath = $this->joinUserPath($user, $request->str('src_dir'));
        $meta = $this->app->fs->nearestMeta($reqPath);
        if (!Policy::canWrite($user, $meta, $reqPath)) {
            $this->fail('permission denied', 403);
        }
        $objects = $request->param('rename_objects', []);
        if (!is_array($objects)) {
            $this->fail('invalid rename_objects', 400);
        }
        foreach ($objects as $obj) {
            if (!is_array($obj)) {
                continue;
            }
            $srcName = (string) ($obj['src_name'] ?? '');
            $newName = (string) ($obj['new_name'] ?? '');
            if ($srcName === '' || $newName === '') {
                continue;
            }
            if (self::isInvalidName($srcName) || self::isInvalidName($newName)) {
                $this->fail('using relative path is not allowed', 403);
            }
            try {
                $this->app->fs->rawRename(Path::join($reqPath, $srcName), $newName);
            } catch (\Throwable $e) {
                $this->fail($e->getMessage(), 500);
            }
        }
        return Response::json(null);
    }

    /** POST /api/fs/regex_rename */
    public function regexRename(Request $request): Response
    {
        $user = $this->app->user;
        if (!Users::canRename($user)) {
            $this->fail('permission denied', 403);
        }
        $reqPath = $this->joinUserPath($user, $request->str('src_dir'));
        $meta = $this->app->fs->nearestMeta($reqPath);
        if (!Policy::canWrite($user, $meta, $reqPath)) {
            $this->fail('permission denied', 403);
        }
        $pattern = '~' . str_replace('~', '\~', $request->str('src_name_regex')) . '~u';
        if (@preg_match($pattern, '') === false) {
            $this->fail('error parsing regexp: invalid pattern', 500);
        }
        $replacement = $request->str('new_name_regex');
        try {
            $objs = $this->app->fs->rawList($reqPath);
        } catch (\Throwable $e) {
            $this->fail($e->getMessage(), 500);
        }
        foreach ($objs as $obj) {
            if (preg_match($pattern, $obj->name) !== 1) {
                continue;
            }
            $newName = preg_replace($pattern, $replacement, $obj->name);
            if ($newName === null) {
                $this->fail('error parsing regexp: invalid replacement', 500);
            }
            if ($newName === $obj->name) {
                continue;
            }
            if (self::isInvalidName($newName)) {
                $this->fail('using relative path is not allowed', 403);
            }
            try {
                $this->app->fs->rawRename(Path::join($reqPath, $obj->name), $newName);
            } catch (\Throwable $e) {
                $this->fail($e->getMessage(), 500);
            }
        }
        return Response::json(null);
    }

    /** POST /api/fs/recursive_move: flattens a directory tree into dst_dir with a conflict policy. */
    public function recursiveMove(Request $request): Response
    {
        $user = $this->app->user;
        if (!Users::canMove($user)) {
            $this->fail('permission denied', 403);
        }
        $srcDir = $this->joinUserPath($user, $request->str('src_dir'));
        if (!Policy::canWrite($user, $this->app->fs->nearestMeta($srcDir), $srcDir)) {
            $this->fail('permission denied', 403);
        }
        $dstDir = $this->joinUserPath($user, $request->str('dst_dir'));
        if (!Policy::canWrite($user, $this->app->fs->nearestMeta($dstDir), $dstDir)) {
            $this->fail('permission denied', 403);
        }
        $policy = strtolower($request->str('conflict_policy'));
        try {
            $rootFiles = $this->app->fs->rawList($srcDir);
        } catch (\Throwable $e) {
            $this->fail($e->getMessage(), 500);
        }
        $existing = [];
        if ($policy !== 'overwrite') {
            try {
                foreach ($this->app->fs->rawList($dstDir) as $dstFile) {
                    $existing[$dstFile->name] = true;
                }
            } catch (\Throwable $e) {
                $this->fail($e->getMessage(), 500);
            }
        }
        $queue = [];
        foreach ($rootFiles as $f) {
            $queue[] = [$f, $srcDir];
        }
        $filePaths = [];
        while ($queue !== []) {
            [$file, $parentPath] = array_shift($queue);
            $fullPath = Path::join($parentPath, $file->name);
            if ($file->isDir) {
                try {
                    $subFiles = $this->app->fs->rawList($fullPath);
                } catch (\Throwable $e) {
                    $this->fail($e->getMessage(), 500);
                }
                foreach ($subFiles as $sub) {
                    $queue[] = [$sub, $fullPath];
                }
                continue;
            }
            if ($parentPath === $dstDir) {
                continue; // same directory, don't move
            }
            $name = $file->name;
            if (isset($existing[$name])) {
                if ($policy === 'cancel') {
                    $this->fail('file [' . $name . '] exists', 403);
                }
                if ($policy === 'skip') {
                    continue;
                }
            } elseif ($policy !== 'overwrite') {
                $existing[$name] = true;
            }
            $filePaths[] = $fullPath;
        }
        $count = 0;
        foreach ($filePaths as $p) {
            try {
                $this->app->fs->rawMoveTo($p, $dstDir, Path::base($p));
            } catch (\Throwable $e) {
                $this->fail($e->getMessage(), 500);
            }
            $count++;
        }
        return Response::json(null, 'Successfully moved ' . $count . ' ' . ($count === 1 ? 'file' : 'files'));
    }

    /** POST /api/fs/remove_empty_directory */
    public function removeEmptyDirectory(Request $request): Response
    {
        $user = $this->app->user;
        if (!Users::canRemove($user)) {
            $this->fail('permission denied', 403);
        }
        $srcDir = $this->joinUserPath($user, $request->str('src_dir'));
        if (!Policy::canWrite($user, $this->app->fs->nearestMeta($srcDir), $srcDir)) {
            $this->fail('permission denied', 403);
        }
        $clean = function (string $dir) use (&$clean): void {
            try {
                $objs = $this->app->fs->rawList($dir);
            } catch (\Throwable) {
                return;
            }
            foreach ($objs as $obj) {
                if (!$obj->isDir) {
                    continue;
                }
                $child = Path::join($dir, $obj->name);
                $clean($child);
                if ($this->app->fs->isMountRoot($child)) {
                    continue;
                }
                try {
                    [$parentDriver] = $this->app->fs->resolve($dir);
                    [$childDriver] = $this->app->fs->resolve($child);
                    if ($parentDriver !== $childDriver) {
                        continue;
                    }
                    $remaining = $this->app->fs->rawList($child);
                    if ($remaining === []) {
                        $this->app->fs->rawRemove($child);
                    }
                } catch (\Throwable) {
                }
            }
        };
        $clean($srcDir);
        return Response::json(null);
    }

    public function other(Request $request): Response
    {
        $user = $this->app->user;
        $reqPath = $this->joinUserPath($user, $request->str('path'));
        $meta = $this->app->fs->nearestMeta($reqPath);
        $this->requireAccess($user, $meta, $reqPath, $request->str('password'));
        $this->fail('not implement', 500);
    }

    /** POST /api/fs/add_offline_download */
    public function addOfflineDownload(Request $request): Response
    {
        $user = $this->app->user;
        if (!Users::can($user, 2)) {
            $this->fail('permission denied', 403);
        }
        $reqPath = $this->joinUserPath($user, $request->str('path', '/'));
        $meta = $this->app->fs->nearestMeta($reqPath);
        if (!Policy::canWrite($user, $meta, $reqPath)) {
            $this->fail('permission denied', 403);
        }
        try {
            $node = $this->app->fs->rawGet($reqPath);
            if (!$node->isDir) {
                $this->fail('destination is not a directory', 500);
            }
        } catch (ApiException $e) {
            throw $e;
        } catch (\Throwable) {
            $this->fail('destination directory does not exist', 500);
        }
        try {
            $tool = OfflineDownloadService::normalizeTool($request->str('tool'));
        } catch (\Throwable $e) {
            $this->fail($e->getMessage(), 500);
        }
        $availableTools = OfflineDownloadService::tools($this->app, $reqPath);
        if (!in_array($tool, $availableTools, true)) {
            $this->fail('tool not found: ' . $tool, 500);
        }
        $deletePolicy = $request->str('delete_policy', 'delete_on_upload_succeed');
        $urlsParam = $request->param('urls', []);
        if (is_string($urlsParam)) {
            $urlsParam = preg_split('/[\r\n]+/', $urlsParam) ?: [];
        }
        $urls = is_array($urlsParam) ? $urlsParam : [];
        $tasks = $this->app->tasks();
        $out = [];
        $uid = (int) $user['id'];
        foreach ($urls as $rawUrl) {
            $url = trim((string) $rawUrl);
            if ($url === '') {
                continue;
            }
            $name = OfflineDownloadService::filenameFromUrl($url);
            $row = $tasks->create('offline_download', $name, $uid, [
                'url' => $url,
                'dst_dir' => $reqPath,
                'tool' => $tool,
                'delete_policy' => $deletePolicy,
                'name' => $name,
            ]);
            $out[] = $tasks->toInfo($row);
        }
        if ($out === []) {
            $this->fail('no valid urls', 400);
        }
        return Response::json(['tasks' => $out]);
    }

    public function multipartInit(Request $request): Response
    {
        $user = $this->app->user;
        if ($user === null) {
            return Response::error('unauthorized', 401);
        }
        $raw = (string) $request->header('file-path');
        if ($raw === '') {
            return Response::error('File-Path header is required', 400);
        }
        $sizeHeader = trim((string) $request->header('x-file-size'));
        if ($sizeHeader === '' || !preg_match('/^\d+$/', $sizeHeader)) {
            return Response::error('multipart upload requires a valid X-File-Size header', 400);
        }
        $size = (int) $sizeHeader;
        $requestedChunk = (int) $request->header('x-chunk-size', '0');
        $overwrite = strtolower((string) $request->header('overwrite')) !== 'false';
        try {
            $snap = (new MultipartService($this->app))->init($user, $raw, $size, $requestedChunk, $overwrite);
            return Response::json($snap);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $code = (str_contains($msg, 'disabled') || str_contains($msg, 'file exists') || str_contains($msg, 'permission')) ? 403 : 400;
            return Response::error($msg, $code);
        }
    }

    public function multipartChunk(Request $request): Response
    {
        $user = $this->app->user;
        if ($user === null) {
            return Response::error('unauthorized', 401);
        }
        $id = (string) $request->header('x-upload-id');
        $idxHeader = trim((string) $request->header('x-chunk-index'));
        if ($id === '' || $idxHeader === '' || !preg_match('/^-?\d+$/', $idxHeader)) {
            return Response::error('invalid X-Chunk-Index header', 400);
        }
        try {
            $body = $request->rawBody();
            \OpenList\Support\RateLimiter::throttle(strlen($body), $this->app->settings->getInt('stream_max_client_upload_speed', -1));
            $snap = (new MultipartService($this->app))->chunk($user, $id, (int) $idxHeader, $body);
            return Response::json($snap);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
    }

    public function multipartComplete(Request $request): Response
    {
        $user = $this->app->user;
        if ($user === null) {
            return Response::error('unauthorized', 401);
        }
        $id = (string) $request->header('x-upload-id');
        if ($id === '') {
            return Response::error('X-Upload-Id header is required', 400);
        }
        try {
            return Response::json((new MultipartService($this->app))->complete($user, $id));
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
    }

    public function multipartStatus(Request $request): Response
    {
        $user = $this->app->user;
        if ($user === null) {
            return Response::error('unauthorized', 401);
        }
        try {
            $id = $request->str('upload_id');
            $snap = (new MultipartService($this->app))->status($user, $id, $request->str('path'), $request->int('size', 0));
            return Response::json($snap);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
    }

    public function multipartAbort(Request $request): Response
    {
        $user = $this->app->user;
        if ($user === null) {
            return Response::error('unauthorized', 401);
        }
        $id = (string) $request->header('x-upload-id');
        if ($id === '') {
            return Response::error('X-Upload-Id header is required', 400);
        }
        try {
            (new MultipartService($this->app))->abort($user, $id);
            return Response::json(null);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
    }

    /** POST /api/fs/get_direct_upload_info */
    public function getDirectUploadInfo(Request $request): Response
    {
        $user = $this->app->user;
        if ($user === null) {
            return Response::error('unauthorized', 401);
        }
        $path = (string) $request->param('path', '');
        $fileName = trim((string) $request->param('file_name', ''));
        if ($fileName === '' || str_contains($fileName, '..') || str_starts_with($fileName, '/') || str_starts_with($fileName, '\\')) {
            return Response::error('invalid file name', 403);
        }
        try {
            $dir = $this->joinUserPath($user, rawurldecode($path));
            $dst = Path::join($dir, $fileName);
            $meta = $this->app->fs->nearestMeta($dir);
            if (!Policy::canWrite($user, $meta, $dir)) {
                return Response::error('permission denied', 403);
            }
            $overwrite = strtolower((string) $request->header('overwrite')) !== 'false';
            if (!$overwrite && $this->app->fs->rawExists($dst)) {
                return Response::error('file exists', 403);
            }
            $contentType = trim((string) $request->param('content_type', ''));
            if ($contentType !== '' && !preg_match('#^[\w.+-]+/[\w.+-]+(\s*;.*)?$#', $contentType)) {
                return Response::error('invalid content type', 400);
            }
            [$driver, $actualDir, $storage] = $this->app->fs->resolve($dir);
            try {
                [, , $dstStorage] = $this->app->fs->resolve($dst);
                $sameMount = isset($storage['id'], $dstStorage['id'])
                    ? (string) $storage['id'] === (string) $dstStorage['id']
                    : (string) ($storage['mount_path'] ?? '') === (string) ($dstStorage['mount_path'] ?? '');
                if (!$sameMount) {
                    return Response::error('permission denied', 403);
                }
            } catch (\Throwable) {
            }
            if (!method_exists($driver, 'directUploadInfo')) {
                return Response::json(null);
            }
            $fileSize = (int) $request->param('file_size', 0);
            $tool = trim((string) $request->param('tool', ''));
            try {
                $ref = new \ReflectionMethod($driver, 'directUploadInfo');
                if ($ref->getNumberOfParameters() >= 5) {
                    $info = $driver->directUploadInfo($actualDir, $fileName, $fileSize, $tool, $contentType);
                } else {
                    $info = $driver->directUploadInfo($actualDir, $fileName, $fileSize, $tool);
                }
            } catch (\Throwable $e) {
                return Response::error($e->getMessage(), 500);
            }
            return Response::json($info);
        } catch (ApiException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
    }

    private static function isInvalidName(string $name): bool
    {
        return $name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, '\\');
    }
}
