<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Fs\ArchiveService;
use OpenList\Fs\Fs;
use OpenList\Fs\Policy;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Archive preview / list / decompress / inner-file streaming
 * (port of server/handles/archive.go).
 */
final class ArchiveController
{
    private App $app;
    private ?ArchiveService $service = null;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function service(): ArchiveService
    {
        if ($this->service === null) {
            $this->service = new ArchiveService($this->app);
        }
        return $this->service;
    }

    private function joinUserPath(array $user, string $path): string
    {
        try {
            return Path::joinBasePath((string) $user['base_path'], $path);
        } catch (\InvalidArgumentException $e) {
            throw new ApiException($e->getMessage(), 403);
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

    private function requireAccess(array $user, ?array $meta, string $path, string $password): void
    {
        if (!Policy::canAccess($user, $meta, $path, $password)) {
            throw new ApiException('password is incorrect or you have no permission', 403);
        }
    }

    private static function passwordError(\Throwable $e): ApiException
    {
        return str_contains(strtolower($e->getMessage()), 'password')
            ? new ApiException('wrong archive password', 202)
            : new ApiException($e->getMessage(), 500);
    }

    /** POST/GET /api/fs/archive/meta */
    public function meta(Request $request): Response
    {
        $user = $this->app->user;
        if (!Users::canReadArchives($user)) {
            return Response::error('permission denied', 403);
        }
        $reqPath = $this->joinUserPath($user, $request->str('path'));
        $meta = $this->app->fs->nearestMeta($reqPath);
        $this->app->meta = $meta;
        $this->requireAccess($user, $meta, $reqPath, $request->str('password'));
        try {
            $res = $this->service()->meta($reqPath, $request->str('archive_pass'));
        } catch (\Throwable $e) {
            $err = self::passwordError($e);
            return Response::error($err->getMessage(), $err->apiCode);
        }
        $sign = '';
        if ($this->isEncrypt($meta, $reqPath) || $this->app->settings->getBool('sign_all')) {
            $sign = $this->app->sign->signArchive($reqPath);
        }
        return Response::json([
            'comment' => '',
            'encrypted' => false,
            'content' => $res['content'],
            'raw_url' => $this->app->apiUrl($request) . '/ae' . Path::encodePath($reqPath),
            'sign' => $sign,
        ]);
    }

    /** POST/GET /api/fs/archive/list */
    public function list(Request $request): Response
    {
        $user = $this->app->user;
        if (!Users::canReadArchives($user)) {
            return Response::error('permission denied', 403);
        }
        $reqPath = $this->joinUserPath($user, $request->str('path'));
        $meta = $this->app->fs->nearestMeta($reqPath);
        $this->app->meta = $meta;
        $this->requireAccess($user, $meta, $reqPath, $request->str('password'));
        try {
            $tree = $this->service()->tree($reqPath, $request->str('archive_pass'));
        } catch (\Throwable $e) {
            $err = self::passwordError($e);
            return Response::error($err->getMessage(), $err->apiCode);
        }
        $objs = $this->service()->listChildren($tree, $request->str('inner_path', '/'));
        $total = count($objs);
        $page = max(1, $request->int('page', 1));
        $perPage = $request->int('per_page', 0);
        if ($perPage < 1) {
            $perPage = $total > 0 ? $total : 1;
        }
        $start = ($page - 1) * $perPage;
        $slice = $total === 0 || $start >= $total ? [] : array_slice($objs, $start, $perPage);
        $content = [];
        foreach ($slice as $obj) {
            $content[] = $obj->toResp('', '');
        }
        return Response::json(['content' => $content, 'total' => $total]);
    }

    /** POST /api/fs/archive/decompress */
    public function decompress(Request $request): Response
    {
        $user = $this->app->user;
        if (!Users::canDecompress($user)) {
            return Response::error('permission denied', 403);
        }
        $srcDir = $this->joinUserPath($user, $request->str('src_dir'));
        $dstDir = $this->joinUserPath($user, $request->str('dst_dir'));
        $dstMeta = $this->app->fs->nearestMeta($dstDir);
        if (!Policy::canWrite($user, $dstMeta, $dstDir)) {
            return Response::error('permission denied', 403);
        }
        $rawNames = $request->param('name', $request->param('names', []));
        if (is_string($rawNames)) {
            $rawNames = [$rawNames];
        }
        if (!is_array($rawNames)) {
            $rawNames = [];
        }
        $names = [];
        foreach ($rawNames as $name) {
            if (!is_string($name)) {
                continue;
            }
            if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, '\\')) {
                return Response::error('using relative path is not allowed', 403);
            }
            $names[] = $name;
        }
        if ($names === []) {
            return Response::error('Empty file names', 400);
        }
        $archivePass = $request->str('archive_pass');
        $innerPath = $request->str('inner_path', '/');
        $putIntoNewDir = $request->bool('put_into_new_dir');
        $overwrite = $request->bool('overwrite');
        $tasks = [];
        foreach ($names as $name) {
            $srcPath = Path::join($srcDir, $name);
            if (!ArchiveService::isArchiveName($name)) {
                return Response::error('unsupported archive format: ' . $name, 500);
            }
            $task = $this->app->tasks()->create(
                'decompress',
                'decompress [' . $srcPath . '] to [' . $dstDir . ']',
                (int) $user['id'],
                [
                    'src' => $srcPath, 'dst_dir' => $dstDir, 'inner_path' => $innerPath,
                    'put_into_new_dir' => $putIntoNewDir, 'overwrite' => $overwrite, 'archive_pass' => $archivePass,
                ],
                0
            );
            $tasks[] = $this->app->tasks()->toInfo($task);
        }
        return Response::json(['task' => $tasks]);
    }

    private function needSign(?array $meta, string $path): bool
    {
        if ($this->app->settings->getBool('sign_all')) {
            return true;
        }
        if (Policy::isStorageSignEnabled($this->app->fs, $path)) {
            return true;
        }
        if ($meta === null || (string) $meta['password'] === '') {
            return false;
        }
        if (empty($meta['p_sub']) && !Fs::metaCoversPath((string) $meta['path'], $path, false)) {
            return false;
        }
        return true;
    }

    /** @param array<string,mixed> $storage */
    private function canProxy(array $storage, string $filename): bool
    {
        $cfg = \OpenList\Driver\DriverRegistry::infoMap()[$storage['driver'] ?? '']['config'] ?? [];
        if (!empty($cfg['only_proxy']) || !empty($cfg['no_link_url']) || !empty($storage['web_proxy'])) {
            return true;
        }
        $ext = Path::ext($filename);
        if (in_array($ext, $this->app->settings->csv('proxy_types'), true)) {
            return true;
        }
        return in_array($ext, $this->app->settings->csv('text_types'), true);
    }

    /** GET/HEAD /ae|ad|ap/{archivePath}?inner=...&pass=...&sign=... */
    public function extract(Request $request, string $rawPath, bool $proxy = false): Response
    {
        $path = Path::fixAndClean($rawPath);
        $meta = $this->app->fs->nearestMeta($path);
        $this->app->meta = $meta;
        if ($this->needSign($meta, $path)) {
            $sign = rtrim((string) ($request->query['sign'] ?? ''), '/');
            try {
                $this->app->sign->verifyArchive($path, $sign);
            } catch (\Throwable $e) {
                return Response::htmlError($e->getMessage(), 401);
            }
        }
        $inner = (string) ($request->query['inner'] ?? '');
        $pass = (string) ($request->query['pass'] ?? '');
        if ($inner === '') {
            return Response::htmlError('inner path is required', 400);
        }
        if ($proxy) {
            try {
                [, , $storage] = $this->app->fs->resolve($path);
            } catch (\Throwable $e) {
                return Response::htmlError($e->getMessage(), 500);
            }
            $filename = Path::base(Path::fixAndClean($inner));
            if (!$this->canProxy($storage, $filename)) {
                return Response::htmlError('proxy not allowed', 403);
            }
        }
        try {
            [$data, $name] = $this->service()->extractFile($path, $inner, $pass);
        } catch (\Throwable $e) {
            $code = str_contains(strtolower($e->getMessage()), 'password') ? 202 : (str_contains(strtolower($e->getMessage()), 'not found') ? 404 : 500);
            return Response::htmlError($e->getMessage(), $code);
        }
        $headers = [
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'max-age=0, no-cache, no-store, must-revalidate',
            'Content-Disposition' => self::contentDisposition($name),
        ];
        if ($request->method === 'HEAD') {
            $resp = new Response();
            $resp->headers = array_merge($resp->headers, $headers);
            $resp->headers['Content-Type'] = StaticController::mimeType($name);
            $resp->headers['Content-Length'] = (string) strlen($data);
            return $resp;
        }
        $resp = Response::raw($data, StaticController::mimeType($name));
        foreach ($headers as $k => $v) {
            $resp->headers[$k] = $v;
        }
        return $resp;
    }

    private static function contentDisposition(string $filename): string
    {
        $fallback = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?? 'file';
        $fallback = str_replace(['"', '\\'], '_', $fallback);
        return 'inline; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename);
    }
}
