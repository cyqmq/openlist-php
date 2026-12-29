<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Fs\Obj;
use OpenList\Fs\SharingService;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of server/handles/sharing.go and the public sharing list/get handlers.
 */
final class ShareController
{
    private App $app;
    private ?SharingService $service = null;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function service(): SharingService
    {
        if ($this->service === null) {
            $this->service = new SharingService($this->app->store, $this->app->fs, $this->app->config);
        }
        return $this->service;
    }

    /** @return array{0:string,1:string} */
    private static function splitSharePath(string $path): array
    {
        $trimmed = ltrim($path, '/');
        $pos = strpos($trimmed, '/');
        if ($pos === false) {
            return [$trimmed, ''];
        }
        return [substr($trimmed, 0, $pos), substr($trimmed, $pos + 1)];
    }

    public static function paginate(array $items, int $page, int $perPage): array
    {
        $total = count($items);
        if ($page < 1) {
            $page = 1;
        }
        if ($perPage < 1 || $perPage >= $total) {
            $perPage = max(1, $total);
        }
        $start = ($page - 1) * $perPage;
        if ($start >= $total) {
            return [$total, []];
        }
        return [$total, array_slice($items, $start, $perPage)];
    }

    // ------------------------------------------------------------------
    // Public share endpoints (called from /api/fs/list & /get with /@s)
    // ------------------------------------------------------------------

    public function sharingList(Request $request, string $subPath, string $password, int $page, int $perPage): Response
    {
        try {
            [$sid, $path] = self::splitSharePath($subPath);
            if ($sid === '') {
                return Response::error('invalid share id', 400);
            }
            $s = $this->service()->requireValid($sid, $password, $request->clientIp());
            $objs = $this->service()->list($s, $path);
            [$total, $slice] = self::paginate($objs, $page, $perPage);
            $content = [];
            foreach ($slice as $obj) {
                /** @var Obj $obj */
                $content[] = $obj->toResp('', '');
            }
            return Response::json([
                'content' => $content,
                'total' => $total,
                'readme' => (string) ($s['readme'] ?? ''),
                'header' => (string) ($s['header'] ?? ''),
                'write' => false,
                'write_content_bypass' => false,
                'provider' => 'unknown',
            ]);
        } catch (ApiException $e) {
            return Response::error($e->getMessage(), $e->apiCode);
        }
    }

    public function sharingGet(Request $request, string $subPath, string $password): Response
    {
        try {
            [$sid, $path] = self::splitSharePath($subPath);
            if ($sid === '') {
                return Response::error('invalid share id', 400);
            }
            $s = $this->service()->requireValid($sid, $password, $request->clientIp());
            $obj = $this->service()->get($s, $path);
            $url = '';
            if (!$obj->isDir) {
                $clean = Path::fixAndClean($path);
                $url = $this->app->apiUrl($request) . '/sd/' . rawurlencode($sid) . ($clean === '/' ? '' : Path::encodePath($clean));
                if ((string) ($s['pwd'] ?? '') !== '') {
                    $url .= '?pwd=' . rawurlencode((string) $s['pwd']);
                }
            }
            $resp = $obj->toResp('', '');
            $resp['raw_url'] = $url;
            $resp['readme'] = (string) ($s['readme'] ?? '');
            $resp['header'] = (string) ($s['header'] ?? '');
            $resp['provider'] = 'unknown';
            $resp['related'] = [];
            return Response::json($resp);
        } catch (ApiException $e) {
            return Response::error($e->getMessage(), $e->apiCode);
        }
    }

    // ------------------------------------------------------------------
    // Authenticated share management
    // ------------------------------------------------------------------

    public function list(Request $request): Response
    {
        $user = $this->app->user;
        $page = max(1, $request->int('page', 1));
        $perPage = $request->int('per_page', 0);
        if ($perPage < 1) {
            $perPage = PHP_INT_MAX;
        }
        [$rows, $total] = $this->app->store->sharingsPage($page, $perPage, Users::isAdmin($user) ? null : (int) $user['id']);
        $content = [];
        foreach ($rows as $row) {
            $s = $this->service()->find((string) $row['id']);
            if ($s !== null) {
                $content[] = $this->service()->toApi($s);
            }
        }
        return Response::json(['content' => $content, 'total' => $total]);
    }

    public function get(Request $request): Response
    {
        $user = $this->app->user;
        $sid = $request->str('id');
        $s = $this->service()->find($sid);
        if ($s === null || (!Users::isAdmin($user) && (int) $s['creator_id'] !== (int) $user['id'])) {
            return Response::error('sharing not found', 404);
        }
        return Response::json($this->service()->toApi($s));
    }

    public function create(Request $request): Response
    {
        $reqUser = $this->app->user;
        $files = $request->strList('files');
        $files = array_values(array_filter($files, static fn ($f) => $f !== ''));
        if ($files === []) {
            return Response::error('must add at least 1 object', 400);
        }
        $id = $request->str('id');
        if ($id !== '') {
            $err = self::validateSharingId($id);
            if ($err !== null) {
                return Response::error($err, 400);
            }
        }
        $creatorName = $request->str('creator');
        if (Users::isAdmin($reqUser) && $creatorName !== '') {
            $user = $this->app->store->userByName($creatorName);
            if ($user === null) {
                return Response::error('no such a user', 400);
            }
        } else {
            $user = $reqUser;
            if (!Users::canShare($user) || ($id !== '' && !Users::canCustomizeShareId($user))) {
                return Response::error('permission denied', 403);
            }
        }
        foreach ($files as $i => $f) {
            $f = Path::fixAndClean($f);
            $files[$i] = $f;
            if (!Users::isAdmin($reqUser) && !Path::isSubPath((string) $user['base_path'], $f)) {
                return Response::error('permission denied to share path [' . $f . ']', 500);
            }
        }
        if ($id === '') {
            $id = Util::randomString(8);
            while (strlen($id) < 12) {
                if ($this->app->store->findSharing($id) === null) {
                    break;
                }
                $id .= Util::randomString(1);
            }
            if ($this->app->store->findSharing($id) !== null) {
                return Response::error('failed find valid id', 500);
            }
        } elseif ($this->app->store->findSharing($id) !== null) {
            return Response::error('sharing already exist', 500);
        }
        $row = $this->rowFromRequest($request, (int) $user['id']);
        $row['id'] = $id;
        $row['files_raw'] = json_encode(array_values($files), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->app->store->insertSharing($row);
        $s = $this->service()->find($id);
        return Response::json($this->service()->toApi($s));
    }

    public function update(Request $request): Response
    {
        $reqUser = $this->app->user;
        $files = $request->strList('files');
        $files = array_values(array_filter($files, static fn ($f) => $f !== ''));
        if ($files === []) {
            return Response::error('must add at least 1 object', 400);
        }
        $creatorName = $request->str('creator');
        if (Users::isAdmin($reqUser) && $creatorName !== '') {
            $user = $this->app->store->userByName($creatorName);
            if ($user === null) {
                return Response::error('no such a user', 400);
            }
        } else {
            $user = $reqUser;
            if (!Users::canShare($user)) {
                return Response::error('permission denied', 403);
            }
        }
        foreach ($files as $i => $f) {
            $f = Path::fixAndClean($f);
            $files[$i] = $f;
            if (!Users::isAdmin($reqUser) && !Path::isSubPath((string) $user['base_path'], $f)) {
                return Response::error('permission denied to share path [' . $f . ']', 500);
            }
        }
        $id = $request->str('id');
        $s = $this->service()->find($id);
        if ($s === null || (!Users::isAdmin($reqUser) && (int) $s['creator_id'] !== (int) $user['id'])) {
            return Response::error('sharing not found', 404);
        }
        if (Users::isAdmin($reqUser) && $creatorName === '') {
            $user = $s['creator'] ?? $user;
        }
        $row = $this->rowFromRequest($request, (int) $user['id']);
        $row['id'] = $id;
        $row['files_raw'] = json_encode(array_values($files), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $newId = $request->str('new_id');
        if ($newId !== '' && $newId !== $id) {
            if (!Users::canCustomizeShareId($reqUser)) {
                return Response::error('permission denied', 403);
            }
            $err = self::validateSharingId($newId);
            if ($err !== null) {
                return Response::error($err, 400);
            }
            if ($this->app->store->findSharing($newId) !== null) {
                return Response::error('sharing id already exists', 500);
            }
            $this->app->store->renameSharingId($id, $newId);
            $row['id'] = $newId;
            $id = $newId;
        }
        $this->app->store->updateSharing($row);
        $updated = $this->service()->find($id);
        return Response::json($this->service()->toApi($updated));
    }

    public function delete(Request $request): Response
    {
        $user = $this->app->user;
        $id = $request->str('id');
        $s = $this->service()->find($id);
        if ($s === null || (!Users::isAdmin($user) && (int) $s['creator_id'] !== (int) $user['id'])) {
            return Response::error('sharing not found', 404);
        }
        $this->app->store->deleteSharing($id);
        return Response::json(null);
    }

    public function enable(Request $request): Response
    {
        return $this->setEnabled($request, false);
    }

    public function disable(Request $request): Response
    {
        return $this->setEnabled($request, true);
    }

    private function setEnabled(Request $request, bool $disabled): Response
    {
        $user = $this->app->user;
        $id = $request->str('id');
        $s = $this->service()->find($id);
        if ($s === null || (!Users::isAdmin($user) && (int) $s['creator_id'] !== (int) $user['id'])) {
            return Response::error('sharing not found', 404);
        }
        $row = [
            'id' => $s['id'],
            'files_raw' => $s['files_raw'],
            'expires' => $s['expires'],
            'pwd' => $s['pwd'],
            'accessed' => $s['accessed'],
            'max_accessed' => $s['max_accessed'],
            'disabled' => $disabled,
            'remark' => $s['remark'],
            'readme' => $s['readme'],
            'header' => $s['header'],
            'order_by' => $s['order_by'],
            'order_direction' => $s['order_direction'],
            'extract_folder' => $s['extract_folder'],
        ];
        $this->app->store->updateSharing($row);
        return Response::json(null);
    }

    private function rowFromRequest(Request $request, int $creatorId): array
    {
        $expiresRaw = $request->param('expires');
        $expires = null;
        if (is_string($expiresRaw) && trim($expiresRaw) !== '' && $expiresRaw !== '0001-01-01T00:00:00Z') {
            $ts = Util::parseTime($expiresRaw);
            if ($ts > 0) {
                $expires = Util::dbTime($ts);
            }
        } elseif (is_numeric($expiresRaw) && (int) $expiresRaw > 0) {
            $expires = Util::dbTime((int) $expiresRaw);
        }
        return [
            'files_raw' => '[]',
            'expires' => $expires,
            'pwd' => $request->str('pwd'),
            'accessed' => $request->int('accessed', 0),
            'max_accessed' => $request->int('max_accessed', 0),
            'creator_id' => $creatorId,
            'disabled' => $request->bool('disabled', false),
            'remark' => $request->str('remark'),
            'readme' => $request->str('readme'),
            'header' => $request->str('header'),
            'order_by' => $request->str('order_by'),
            'order_direction' => $request->str('order_direction'),
            'extract_folder' => $request->str('extract_folder'),
        ];
    }

    public static function validateSharingId(string $id): ?string
    {
        $length = function_exists('mb_strlen') ? mb_strlen($id) : strlen($id);
        if ($length > 64) {
            return 'share id must be at most 64 characters';
        }
        if (!preg_match('/^[A-Za-z0-9_\x{4e00}-\x{9fff}\-]+$/u', $id)) {
            return 'share id can only contain letters, numbers, underscores, hyphens, and CJK characters';
        }
        return null;
    }
}
