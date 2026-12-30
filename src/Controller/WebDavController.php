<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Fs\Fs;
use OpenList\Fs\Obj;
use OpenList\Fs\Policy;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * WebDAV server mounted at /dav (port of server/webdav.go + server/webdav/*).
 *
 * Auth: HTTP Basic (any OpenList user with permission bits "webdav read" (8)
 * and, for write methods, "webdav manage" (9)), or a Bearer token/JWT accepted
 * by the normal API auth. Paths are resolved against the user's base_path and
 * every operation goes through the same Fs + meta permission layer as /api/fs.
 */
final class WebDavController
{
    private App $app;
    /** @var array<string,mixed> */
    private array $user = [];
    private string $metaPassword = '';
    private string $locksFile;
    private string $propsFile;

    public function __construct(App $app)
    {
        $this->app = $app;
        $this->locksFile = $app->config->dataDir . DIRECTORY_SEPARATOR . 'webdav_locks.json';
        $this->propsFile = $app->config->dataDir . DIRECTORY_SEPARATOR . 'webdav_props.json';
    }

    public function handle(Request $request): Response
    {
        $method = $request->method;
        $auth = $this->authenticate($request, $method);
        if ($auth instanceof Response) {
            return $auth;
        }
        // Reject ".." segments before normalisation (FixAndClean would silently drop them).
        $rawDecoded = rawurldecode($request->rawPath);
        foreach (explode('/', $rawDecoded) as $segment) {
            if ($segment === '..') {
                return $this->status(403);
            }
        }
        $rel = Path::fixAndClean('/' . ltrim(substr($request->path, 4), '/'));
        try {
            $virtual = Path::joinBasePath((string) $this->user['base_path'], $rel);
        } catch (\InvalidArgumentException) {
            return $this->status(403);
        }
        switch ($method) {
            case 'OPTIONS':
                return $this->options();
            case 'PROPFIND':
                return $this->propfind($request, $rel, $virtual);
            case 'GET':
            case 'HEAD':
                return $this->get($request, $virtual);
            case 'PUT':
                return $this->put($request, $virtual, $rel);
            case 'MKCOL':
                return $this->mkcol($request, $rel, $virtual);
            case 'DELETE':
                return $this->delete($request, $rel, $virtual);
            case 'COPY':
            case 'MOVE':
                return $this->copyMove($request, $virtual, $method === 'MOVE', $rel);
            case 'LOCK':
                return $this->lock($request, $rel, $virtual);
            case 'UNLOCK':
                return $this->unlock($request);
            case 'PROPPATCH':
                return $this->proppatch($request, $rel, $virtual);
            default:
                return $this->status(405);
        }
    }

    // ------------------------------------------------------------------
    // Auth / helpers
    // ------------------------------------------------------------------

    private function authenticate(Request $request, string $method): array|Response
    {
        $header = trim($request->header('authorization'));
        $writeMethods = ['PUT', 'MKCOL', 'MOVE', 'COPY', 'DELETE', 'PROPPATCH', 'LOCK', 'UNLOCK'];
        $needsManage = in_array($method, $writeMethods, true);

        if (preg_match('/^Basic\s+(.+)$/i', $header, $m)) {
            $decoded = base64_decode(trim($m[1]), true);
            if ($decoded === false || !str_contains($decoded, ':')) {
                return $this->unauthorized();
            }
            [$username, $password] = explode(':', $decoded, 2);
            $ip = $request->clientIp();
            if ($this->app->auth->isLocked($ip)) {
                return $this->status(429);
            }
            $user = $this->app->store->userByName($username);
            if ($user === null || !Users::validateRawPassword($user, $password)) {
                $this->app->auth->recordFailure($ip);
                return $this->unauthorized();
            }
            if (!empty($user['disabled']) || !Users::can($user, 8)) {
                return $this->status(403);
            }
            if ($needsManage && !Users::can($user, 9)) {
                return $this->status(403);
            }
            $this->app->auth->clearFailures($ip);
            $this->user = $user;
            $this->metaPassword = Users::isGuest($user) ? $password : '';
            return $user;
        }

        if (preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            try {
                $user = $this->app->auth->authenticate($request, false);
            } catch (ApiException) {
                return $this->unauthorized();
            }
            if (!Users::can($user, 8) || ($needsManage && !Users::can($user, 9))) {
                return $this->status(403);
            }
            $this->user = $user;
            $this->metaPassword = '';
            return $user;
        }

        if ($method === 'OPTIONS' && $header === '') {
            $guest = $this->app->auth->findGuest();
            if ($guest !== null) {
                $this->user = $guest;
                return $guest;
            }
        }
        return $this->unauthorized();
    }

    private function status(int $code, string $body = ''): Response
    {
        if ($code === 204) {
            $r = new Response();
            $r->status = 204;
            return $r;
        }
        return Response::raw($body !== '' ? $body : Response::statusText($code), 'text/plain; charset=utf-8', $code);
    }

    private function unauthorized(): Response
    {
        return $this->status(401)->withHeader('WWW-Authenticate', 'Basic realm="openlist"');
    }

    private function isNotFound(\Throwable $e): bool
    {
        $m = strtolower($e->getMessage());
        return str_contains($m, 'not found') || str_contains($m, 'not exist') || str_contains($m, 'no such');
    }

    private function errorStatus(\Throwable $e): int
    {
        $m = strtolower($e->getMessage());
        if ($this->isNotFound($e)) {
            return 404;
        }
        if (str_contains($m, 'mount point') || str_contains($m, 'permission') || str_contains($m, 'not allowed')) {
            return 403;
        }
        if (str_contains($m, 'not a folder') || str_contains($m, 'not folder')) {
            return 409;
        }
        return 500;
    }

    private function davPrefix(): string
    {
        return ($this->app->basePath === '' ? '' : $this->app->basePath) . '/dav';
    }

    private function hrefFor(string $rel, bool $isDir): string
    {
        $trim = trim(Path::fixAndClean($rel), '/');
        $href = $this->davPrefix();
        if ($trim !== '') {
            $href .= '/' . implode('/', array_map('rawurlencode', explode('/', $trim)));
        }
        if ($isDir) {
            $href .= '/';
        }
        return $href === '' ? '/' : $href;
    }

    private function readAllowed(string $virtual): bool
    {
        return Policy::canAccess($this->user, $this->app->fs->nearestMeta($virtual), $virtual, $this->metaPassword);
    }

    /** Write permission for creating/removing entries inside $virtual's parent (or $virtual itself). */
    private function writeAllowed(string $virtual, bool $checkParent = true): bool
    {
        $user = $this->user;
        if ($checkParent) {
            $target = Path::dir($virtual);
        } else {
            $target = $virtual;
        }
        $meta = $this->app->fs->nearestMeta($target);
        if (!Policy::canWrite($user, $meta, $target)) {
            return false;
        }
        if (!Users::canWriteContent($user) && !Policy::canWriteContentBypassUserPerms($meta, $target)) {
            return false;
        }
        return Policy::canAccess($user, $meta, $target, $this->metaPassword) || Users::canAccessWithoutPassword($user);
    }

    private function options(): Response
    {
        return Response::raw('', 'text/plain; charset=utf-8', 200)
            ->withHeader('DAV', '1, 2')
            ->withHeader('MS-Author-Via', 'DAV')
            ->withHeader('Allow', 'OPTIONS, GET, HEAD, POST, PUT, DELETE, PROPFIND, PROPPATCH, MKCOL, COPY, MOVE, LOCK, UNLOCK');
    }

    // ------------------------------------------------------------------
    // PROPFIND / PROPPATCH
    // ------------------------------------------------------------------

    private function propfind(Request $request, string $rel, string $virtual): Response
    {
        if (!$this->readAllowed($virtual)) {
            return $this->status(403);
        }
        try {
            $obj = $this->app->fs->rawGet($virtual);
        } catch (\Throwable $e) {
            return $this->status($this->errorStatus($e));
        }
        $depthHeader = strtolower(trim($request->header('depth')));
        if ($depthHeader === '' || $depthHeader === 'infinity') {
            $maxDepth = 16;
        } elseif ($depthHeader === '0') {
            $maxDepth = 0;
        } elseif ($depthHeader === '1') {
            $maxDepth = 1;
        } else {
            return $this->status(400);
        }
        $entries = [['rel' => $rel, 'obj' => $obj]];
        if ($obj->isDir && $maxDepth > 0) {
            $this->collectPropfind($virtual, $rel, $entries, $maxDepth, 1);
        }
        $xml = '<?xml version="1.0" encoding="utf-8"?>' . "\n" . '<D:multistatus xmlns:D="DAV:">';
        foreach ($entries as $entry) {
            /** @var Obj $o */
            $o = $entry['obj'];
            $href = htmlspecialchars($this->hrefFor((string) $entry['rel'], $o->isDir), ENT_QUOTES | ENT_XML1, 'UTF-8');
            $name = htmlspecialchars($o->name, ENT_QUOTES | ENT_XML1, 'UTF-8');
            $props = '<D:displayname>' . $name . '</D:displayname>';
            if (!$o->isDir) {
                $props .= '<D:getcontentlength>' . $o->size . '</D:getcontentlength>';
                $props .= '<D:getcontenttype>' . htmlspecialchars(StaticController::mimeType($o->name), ENT_QUOTES | ENT_XML1, 'UTF-8') . '</D:getcontenttype>';
            }
            if ($o->modified > 0) {
                $props .= '<D:getlastmodified>' . gmdate('D, d M Y H:i:s \G\M\T', $o->modified) . '</D:getlastmodified>';
            }
            $props .= '<D:getetag>"' . $o->size . '-' . $o->modified . '"</D:getetag>';
            $props .= '<D:resourcetype>' . ($o->isDir ? '<D:collection/>' : '') . '</D:resourcetype>';
            $stored = $this->loadProps()[$entry['rel'] ?? $rel] ?? [];
            foreach ($stored as $pname => $pvalue) {
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/', (string) $pname)) {
                    $props .= '<D:' . $pname . '>' . $pvalue . '</D:' . $pname . '>';
                }
            }
            $xml .= '<D:response><D:href>' . $href . '</D:href><D:propstat><D:prop>' . $props
                . '</D:prop><D:status>HTTP/1.1 200 OK</D:status></D:propstat></D:response>';
        }
        $xml .= '</D:multistatus>';
        return Response::raw($xml, 'application/xml; charset=utf-8', 207);
    }

    /**
     * @param array<int,array{rel:string,obj:Obj}> $entries
     */
    private function collectPropfind(string $dirVirtual, string $dirRel, array &$entries, int $maxDepth, int $level): void
    {
        if ($level > $maxDepth) {
            return;
        }
        try {
            $objs = $this->app->fs->rawList($dirVirtual);
        } catch (\Throwable) {
            return;
        }
        $dirMeta = $this->app->fs->nearestMeta($dirVirtual);
        $hide = ($dirMeta !== null && Policy::shouldHideByMeta($this->user, $dirMeta, $dirVirtual)) ? (string) $dirMeta['hide'] : '';
        foreach ($objs as $o) {
            if ($hide !== '' && Policy::matchesHide($o->name, $hide)) {
                continue;
            }
            $childVirtual = Path::join($dirVirtual, $o->name);
            $meta = $o->isDir ? $this->app->fs->nearestMeta($childVirtual) : $dirMeta;
            if (!Policy::canRead($this->user, $meta, $childVirtual)) {
                continue;
            }
            $childRel = Path::join($dirRel, $o->name);
            $entries[] = ['rel' => $childRel, 'obj' => $o];
            if ($o->isDir && $level < $maxDepth) {
                $this->collectPropfind($childVirtual, $childRel, $entries, $maxDepth, $level + 1);
            }
        }
    }

    private function proppatch(Request $request, string $rel, string $virtual): Response
    {
        if (!$this->writeAllowed($virtual)) {
            return $this->status(403);
        }
        if (!$this->lockAllows($request, $rel)) {
            return $this->status(423);
        }
        try {
            $obj = $this->app->fs->rawGet($virtual);
        } catch (\Throwable $e) {
            return $this->status($this->errorStatus($e));
        }
        $body = $request->rawBody();
        $props = $this->loadProps();
        $current = is_array($props[$rel] ?? null) ? $props[$rel] : [];
        $changed = [];
        if (preg_match_all('#<(?:[A-Za-z0-9]+:)?(set|remove)\b[^>]*>(.*?)</(?:[A-Za-z0-9]+:)?\1>#si', $body, $ops, PREG_SET_ORDER)) {
            foreach ($ops as $op) {
                $isSet = strtolower($op[1]) === 'set';
                $inner = $op[2];
                if (preg_match('#<(?:[A-Za-z0-9]+:)?prop\b[^>]*>(.*?)</(?:[A-Za-z0-9]+:)?prop>#si', $op[2], $pmWrap)) {
                    $inner = $pmWrap[1];
                }
                if (preg_match_all('#<(?:[A-Za-z0-9]+:)?([A-Za-z_][A-Za-z0-9_.-]*)\b[^>]*>(.*?)</(?:[A-Za-z0-9]+:)?\1>#si', $inner, $pm, PREG_SET_ORDER)) {
                    foreach ($pm as $p) {
                        $name = $p[1];
                        if ($isSet) {
                            $current[$name] = $p[2];
                        } else {
                            unset($current[$name]);
                        }
                        if (!isset($changed[$name]) || $isSet) {
                            $changed[$name] = $isSet ? $p[2] : '';
                        }
                    }
                }
                if (preg_match_all('#<(?:[A-Za-z0-9]+:)?([A-Za-z_][A-Za-z0-9_.-]*)\b[^>]*/>#s', $inner, $sm)) {
                    foreach ($sm[1] as $name) {
                        if ($isSet) {
                            $current[$name] = '';
                        } else {
                            unset($current[$name]);
                        }
                        if (!isset($changed[$name]) || $isSet) {
                            $changed[$name] = '';
                        }
                    }
                }
            }
        }
        if ($current === []) {
            unset($props[$rel]);
        } else {
            $props[$rel] = $current;
        }
        $this->saveProps($props);
        $href = htmlspecialchars($this->hrefFor($rel, $obj->isDir), ENT_QUOTES | ENT_XML1, 'UTF-8');
        $ok = '';
        foreach ($changed as $name => $value) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/', (string) $name)) {
                $ok .= '<D:' . $name . '>' . $value . '</D:' . $name . '>';
            }
        }
        $resp = '<?xml version="1.0" encoding="utf-8"?>' . "\n"
            . '<D:multistatus xmlns:D="DAV:"><D:response><D:href>' . $href . '</D:href>'
            . '<D:propstat><D:prop>' . $ok . '</D:prop><D:status>HTTP/1.1 200 OK</D:status></D:propstat></D:response></D:multistatus>';
        return Response::raw($resp, 'application/xml; charset=utf-8', 207);
    }

    // ------------------------------------------------------------------
    // GET / HEAD
    // ------------------------------------------------------------------

    private function get(Request $request, string $virtual): Response
    {
        if (!$this->readAllowed($virtual)) {
            return $this->status(403);
        }
        try {
            $obj = $this->app->fs->rawGet($virtual);
        } catch (\Throwable $e) {
            return $this->status($this->errorStatus($e));
        }
        if ($obj->isDir) {
            return $this->status(405);
        }
        try {
            [, , $storage] = $this->app->fs->resolve($virtual);
            $policy = (string) ($storage['webdav_policy'] ?? '');
            if ($policy === '302_redirect') {
                [$link] = $this->app->fs->rawLink($virtual, [
                    'redirect' => true,
                    'ip' => $request->clientIp(),
                    'user_agent' => $request->header('user-agent'),
                    'header' => $request->headers,
                ]);
                if (($link['kind'] ?? '') === 'remote' && (string) ($link['url'] ?? '') !== '') {
                    return Response::redirect((string) $link['url'], 302);
                }
            }
            if ($policy === 'use_proxy_url') {
                $sign = $this->app->sign->sign($virtual);
                $url = $this->app->apiUrl($request) . '/p' . Path::encodePath($virtual) . '?sign=' . rawurlencode($sign);
                return Response::redirect($url, 302)->withHeader('Cache-Control', 'max-age=0, no-cache, no-store, must-revalidate');
            }
        } catch (\Throwable) {
        }
        try {
            [$link] = $this->app->fs->rawLink($virtual, [
                'type' => '',
                'header' => $request->headers,
                'redirect' => false,
                'ip' => $request->clientIp(),
                'user_agent' => $request->header('user-agent'),
            ]);
        } catch (\Throwable $e) {
            return $this->status($this->errorStatus($e));
        }
        $down = new DownController($this->app);
        $resp = $down->serveLink($request, $link, $obj->name, false);
        if ($obj->modified > 0 && !isset($resp->headers['Last-Modified'])) {
            $resp->headers['Last-Modified'] = gmdate('D, d M Y H:i:s \G\M\T', $obj->modified);
        }
        return $resp;
    }

    // ------------------------------------------------------------------
    // PUT / MKCOL / DELETE
    // ------------------------------------------------------------------

    private function put(Request $request, string $virtual, string $rel = ''): Response
    {
        $dir = Path::dir($virtual);
        $name = Path::base($virtual);
        if ($name === '' || $name === '.' || $name === '..') {
            return $this->status(403);
        }
        if (!$this->writeAllowed($virtual)) {
            return $this->status(403);
        }
        if ($rel !== '' && !$this->lockAllows($request, $rel)) {
            return $this->status(423);
        }
        try {
            $parent = $this->app->fs->rawGet($dir);
            if (!$parent->isDir) {
                return $this->status(409);
            }
        } catch (\Throwable) {
            return $this->status(409);
        }
        $existed = false;
        try {
            $existing = $this->app->fs->rawGet($virtual);
            if ($existing->isDir) {
                return $this->status(405);
            }
            $existed = true;
        } catch (\Throwable) {
        }
        if ($this->app->settings->getBool('ignore_system_files') && Path::isSystemFile($name)) {
            return $this->status(403);
        }
        $tmp = tempnam($this->app->config->tempDir, 'davput_');
        if ($tmp === false) {
            return $this->status(500);
        }
        $in = @fopen('php://input', 'rb');
        $out = @fopen($tmp, 'wb');
        if ($in === false || $out === false) {
            @unlink($tmp);
            return $this->status(500);
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        try {
            $this->app->fs->rawPut($dir, $name, $tmp, time());
        } catch (\Throwable $e) {
            return $this->status($this->errorStatus($e));
        } finally {
            @unlink($tmp);
        }
        return $this->status($existed ? 204 : 201);
    }

    private function mkcol(Request $request, string $rel, string $virtual): Response
    {
        if ($rel === '/') {
            return $this->status(405);
        }
        if (!$this->writeAllowed($virtual)) {
            return $this->status(403);
        }
        if (!$this->lockAllows($request, $rel)) {
            return $this->status(423);
        }
        if ($this->app->fs->rawExists($virtual)) {
            return $this->status(405);
        }
        $parentDir = Path::dir($virtual);
        try {
            $parent = $this->app->fs->rawGet($parentDir);
            if (!$parent->isDir) {
                return $this->status(409);
            }
        } catch (\Throwable) {
            return $this->status(409);
        }
        try {
            $this->app->fs->rawMakeDir($virtual);
        } catch (\Throwable $e) {
            return $this->status($this->errorStatus($e));
        }
        return $this->status(201);
    }

    private function delete(Request $request, string $rel, string $virtual): Response
    {
        if ($rel === '/' || $virtual === '/') {
            return $this->status(403);
        }
        if (!$this->writeAllowed($virtual)) {
            return $this->status(403);
        }
        if (!$this->lockAllows($request, $rel)) {
            return $this->status(423);
        }
        try {
            $this->app->fs->rawGet($virtual);
        } catch (\Throwable $e) {
            return $this->status($this->errorStatus($e));
        }
        try {
            $this->app->fs->rawRemove($virtual);
        } catch (\Throwable $e) {
            return $this->status($this->errorStatus($e));
        }
        return $this->status(204);
    }

    // ------------------------------------------------------------------
    // COPY / MOVE
    // ------------------------------------------------------------------

    private function copyMove(Request $request, string $srcVirtual, bool $isMove, string $srcRel = ''): Response
    {
        $destHeader = trim($request->header('destination'));
        if ($destHeader === '') {
            return $this->status(400);
        }
        $destPath = parse_url($destHeader, PHP_URL_PATH);
        if (!is_string($destPath) || $destPath === '') {
            return $this->status(400);
        }
        $destDecoded = rawurldecode($destPath);
        foreach (explode('/', $destDecoded) as $segment) {
            if ($segment === '..') {
                return $this->status(403);
            }
        }
        $prefix = $this->davPrefix();
        if (!($destDecoded === $prefix || str_starts_with($destDecoded, $prefix . '/'))) {
            return $this->status(400);
        }
        $destRel = Path::fixAndClean('/' . ltrim(substr($destDecoded, strlen($prefix)), '/'));
        try {
            $destVirtual = Path::joinBasePath((string) $this->user['base_path'], $destRel);
        } catch (\InvalidArgumentException) {
            return $this->status(403);
        }
        if ($destVirtual === $srcVirtual) {
            return $this->status(403);
        }
        if (!$this->readAllowed($srcVirtual)) {
            return $this->status(403);
        }
        if ($isMove && !$this->writeAllowed($srcVirtual)) {
            return $this->status(403);
        }
        if (!$this->writeAllowed($destVirtual)) {
            return $this->status(403);
        }
        if (!$this->lockAllows($request, $destRel) || ($isMove && $srcRel !== '' && !$this->lockAllows($request, $srcRel))) {
            return $this->status(423);
        }
        try {
            $this->app->fs->rawGet($srcVirtual);
        } catch (\Throwable $e) {
            return $this->status($this->errorStatus($e));
        }
        $destDir = Path::dir($destVirtual);
        $destName = Path::base($destVirtual);
        if ($destName === '' || $destName === '.' || $destName === '..') {
            return $this->status(403);
        }
        try {
            $parent = $this->app->fs->rawGet($destDir);
            if (!$parent->isDir) {
                return $this->status(409);
            }
        } catch (\Throwable) {
            return $this->status(409);
        }
        $overwrite = strtoupper(trim($request->header('overwrite', 'T'))) !== 'F';
        $destExisted = false;
        try {
            $this->app->fs->rawGet($destVirtual);
            $destExisted = true;
        } catch (\Throwable) {
        }
        if ($destExisted) {
            if (!$overwrite) {
                return $this->status(412);
            }
            try {
                $this->app->fs->rawRemove($destVirtual);
            } catch (\Throwable $e) {
                return $this->status($this->errorStatus($e));
            }
        }
        try {
            if ($isMove) {
                $this->app->fs->rawMoveTo($srcVirtual, $destDir, $destName);
            } else {
                $this->app->fs->rawCopyTo($srcVirtual, $destDir, $destName);
            }
        } catch (\Throwable $e) {
            return $this->status($this->errorStatus($e));
        }
        return $this->status($destExisted ? 204 : 201);
    }

    // ------------------------------------------------------------------
    // LOCK / UNLOCK (minimal write-lock support so desktop/mobile clients work)
    // ------------------------------------------------------------------

    /** @return array<string,array<string,mixed>> */
    private function loadLocks(): array
    {
        if (!is_file($this->locksFile)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($this->locksFile), true);
        if (!is_array($data)) {
            return [];
        }
        $now = time();
        $out = [];
        foreach ($data as $path => $lock) {
            if (is_array($lock) && (int) ($lock['expires'] ?? 0) > $now) {
                $out[(string) $path] = [
                    'token' => (string) ($lock['token'] ?? ''),
                    'expires' => (int) $lock['expires'],
                    'depth' => (string) ($lock['depth'] ?? 'infinity'),
                    'scope' => (string) ($lock['scope'] ?? 'exclusive'),
                    'owner' => (string) ($lock['owner'] ?? ''),
                ];
            }
        }
        return $out;
    }

    /** @param array<string,array<string,mixed>> $locks */
    private function saveLocks(array $locks): void
    {
        @file_put_contents($this->locksFile, json_encode($locks), LOCK_EX);
    }

    /** @return array<string,array<string,string>> */
    private function loadProps(): array
    {
        if (!is_file($this->propsFile)) {
            return [];
        }
        $d = json_decode((string) @file_get_contents($this->propsFile), true);
        return is_array($d) ? $d : [];
    }

    /** @param array<string,array<string,string>> $props */
    private function saveProps(array $props): void
    {
        @file_put_contents($this->propsFile, json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** @return array<int,string> */
    private function requestLockTokens(?Request $request): array
    {
        if ($request === null) {
            return [];
        }
        $out = [];
        $lt = trim($request->header('lock-token'), "<> \t");
        if ($lt !== '') {
            $out[] = strtolower($lt);
        }
        $if = $request->header('if');
        if ($if !== '' && preg_match_all('/opaquelocktoken:[^>\s]+/i', $if, $m)) {
            foreach ($m[0] as $t) {
                $out[] = strtolower(trim($t, '<>'));
            }
        }
        return array_values(array_unique($out));
    }

    /** @return array<string,array<string,mixed>> */
    private function applicableLocks(string $rel): array
    {
        $out = [];
        foreach ($this->loadLocks() as $path => $lock) {
            $depth = (string) ($lock['depth'] ?? 'infinity');
            if ($path === $rel
                || ($depth === 'infinity' && Path::isSubPath($path, $rel))
                || Path::isSubPath($rel, $path)) {
                $out[$path] = $lock;
            }
        }
        return $out;
    }

    private function lockAllows(?Request $request, string $rel): bool
    {
        $locks = $this->applicableLocks($rel);
        if ($locks === []) {
            return true;
        }
        $tokens = $this->requestLockTokens($request);
        foreach ($locks as $lock) {
            if (in_array(strtolower((string) $lock['token']), $tokens, true)) {
                return true;
            }
        }
        return false;
    }

    private function lock(Request $request, string $rel, string $virtual): Response
    {
        if (!$this->writeAllowed($virtual)) {
            return $this->status(403);
        }
        $timeout = 3600;
        if (preg_match('/Second-(\d+)/i', $request->header('timeout'), $m)) {
            $timeout = max(60, (int) $m[1]);
        }
        $tokens = $this->requestLockTokens($request);
        $existing = $this->applicableLocks($rel);
        $token = 'opaquelocktoken:' . $this->uuid();
        foreach ($existing as $path => $lock) {
            if ($path === $rel && in_array(strtolower((string) $lock['token']), $tokens, true)) {
                // Refresh existing lock owned by caller.
                $token = (string) $lock['token'];
                $locks = $this->loadLocks();
                $locks[$rel]['expires'] = time() + $timeout;
                $this->saveLocks($locks);
                $timeout = max(60, $locks[$rel]['expires'] - time());
                $isDir = false;
                try {
                    $isDir = $this->app->fs->rawGet($virtual)->isDir;
                } catch (\Throwable) {
                }
                $lockRoot = htmlspecialchars($this->hrefFor($rel, $isDir), ENT_QUOTES | ENT_XML1, 'UTF-8');
                $body = '<?xml version="1.0" encoding="utf-8"?>' . "\n"
                    . '<D:prop xmlns:D="DAV:"><D:lockdiscovery><D:activelock>'
                    . '<D:locktype><D:write/></D:locktype><D:lockscope><D:' . ($lock['scope'] === 'shared' ? 'shared' : 'exclusive') . '/></D:lockscope>'
                    . '<D:depth>' . htmlspecialchars((string) $lock['depth'], ENT_QUOTES | ENT_XML1, 'UTF-8') . '</D:depth><D:owner/>'
                    . '<D:timeout>Second-' . $timeout . '</D:timeout>'
                    . '<D:locktoken><D:href>' . $token . '</D:href></D:locktoken>'
                    . '<D:lockroot><D:href>' . $lockRoot . '</D:href></D:lockroot>'
                    . '</D:activelock></D:lockdiscovery></D:prop>';
                return Response::raw($body, 'application/xml; charset=utf-8', 200)->withHeader('Lock-Token', '<' . $token . '>');
            }
            return $this->status(423);
        }
        $body = $request->rawBody();
        $scope = preg_match('/<(?:[A-Za-z0-9]+:)?shared\b/i', $body) ? 'shared' : 'exclusive';
        $depth = strtolower(trim($request->header('depth', 'infinity')));
        if ($depth === '0') {
            $depth = '0';
        } elseif ($depth === 'infinity' || $depth === '') {
            $depth = 'infinity';
        } else {
            return $this->status(400);
        }
        $owner = '';
        if (preg_match('#<(?:[A-Za-z0-9]+:)?owner\b[^>]*>(.*?)</(?:[A-Za-z0-9]+:)?owner>#si', $body, $om)) {
            $owner = trim(strip_tags($om[1]));
        }
        $locks = $this->loadLocks();
        $locks[$rel] = ['token' => $token, 'expires' => time() + $timeout, 'depth' => $depth, 'scope' => $scope, 'owner' => $owner];
        $this->saveLocks($locks);
        $isDir = false;
        try {
            $isDir = $this->app->fs->rawGet($virtual)->isDir;
        } catch (\Throwable) {
        }
        $lockRoot = htmlspecialchars($this->hrefFor($rel, $isDir), ENT_QUOTES | ENT_XML1, 'UTF-8');
        $ownerXml = $owner !== '' ? htmlspecialchars($owner, ENT_QUOTES | ENT_XML1, 'UTF-8') : '';
        $body = '<?xml version="1.0" encoding="utf-8"?>' . "\n"
            . '<D:prop xmlns:D="DAV:"><D:lockdiscovery><D:activelock>'
            . '<D:locktype><D:write/></D:locktype><D:lockscope><D:' . $scope . '/></D:lockscope>'
            . '<D:depth>' . $depth . '</D:depth><D:owner>' . $ownerXml . '</D:owner><D:timeout>Second-' . $timeout . '</D:timeout>'
            . '<D:locktoken><D:href>' . $token . '</D:href></D:locktoken>'
            . '<D:lockroot><D:href>' . $lockRoot . '</D:href></D:lockroot>'
            . '</D:activelock></D:lockdiscovery></D:prop>';
        return Response::raw($body, 'application/xml; charset=utf-8', 200)->withHeader('Lock-Token', '<' . $token . '>');
    }

    private function unlock(Request $request): Response
    {
        $header = trim($request->header('lock-token'));
        $token = trim($header, "<> \t");
        if ($token !== '') {
            $locks = $this->loadLocks();
            foreach ($locks as $path => $lock) {
                if (hash_equals((string) $lock['token'], $token)) {
                    unset($locks[$path]);
                }
            }
            $this->saveLocks($locks);
        }
        return $this->status(204);
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
