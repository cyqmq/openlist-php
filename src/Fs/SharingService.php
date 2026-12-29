<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\Auth\Users;
use OpenList\Http\ApiException;
use OpenList\Support\Config;
use OpenList\Support\Path;
use OpenList\Support\Store;
use OpenList\Support\Util;

/**
 * Port of internal/sharing + internal/op/sharing.go.
 */
final class SharingService
{
    private Store $store;
    private Fs $fs;
    private Config $config;
    private string $accessFile;
    /** @var array<string,int>|null */
    private ?array $accessCache = null;

    public function __construct(Store $store, Fs $fs, Config $config)
    {
        $this->store = $store;
        $this->fs = $fs;
        $this->config = $config;
        $this->accessFile = $config->dataDir . DIRECTORY_SEPARATOR . 'share_access.json';
    }

    /** Load a sharing joined with its creator and decoded files. */
    public function find(string $id): ?array
    {
        $row = $this->store->findSharing($id);
        if ($row === null) {
            return null;
        }
        $files = json_decode((string) ($row['files_raw'] ?? '[]'), true);
        if (!is_array($files)) {
            $files = [];
        }
        $creator = $this->store->userById((int) ($row['creator_id'] ?? 0));
        $expiresTs = Util::parseTime($row['expires'] ?? null);
        $row['files'] = array_values(array_map('strval', $files));
        $row['creator'] = $creator;
        $row['expires_ts'] = $expiresTs;
        $row['disabled'] = (bool) ($row['disabled'] ?? false);
        $row['accessed'] = (int) ($row['accessed'] ?? 0);
        $row['max_accessed'] = (int) ($row['max_accessed'] ?? 0);
        return $row;
    }

    public function toApi(array $s): array
    {
        $creator = $s['creator'] ?? null;
        return [
            'id' => (string) $s['id'],
            'expires' => $s['expires_ts'] > 0 ? Util::rfc3339((int) $s['expires_ts']) : null,
            'pwd' => (string) ($s['pwd'] ?? ''),
            'accessed' => (int) ($s['accessed'] ?? 0),
            'max_accessed' => (int) ($s['max_accessed'] ?? 0),
            'disabled' => (bool) ($s['disabled'] ?? false),
            'remark' => (string) ($s['remark'] ?? ''),
            'readme' => (string) ($s['readme'] ?? ''),
            'header' => (string) ($s['header'] ?? ''),
            'order_by' => (string) ($s['order_by'] ?? ''),
            'order_direction' => (string) ($s['order_direction'] ?? ''),
            'extract_folder' => (string) ($s['extract_folder'] ?? ''),
            'files' => array_values($s['files'] ?? []),
            'creator' => $creator['username'] ?? '',
            'creator_role' => (int) ($creator['role'] ?? 0),
        ];
    }

    public function usable(array $s): bool
    {
        if (!empty($s['disabled'])) {
            return false;
        }
        if (($s['files'] ?? []) === []) {
            return false;
        }
        $creator = $s['creator'] ?? null;
        if ($creator === null || !Users::canShare($creator)) {
            return false;
        }
        $exp = (int) ($s['expires_ts'] ?? 0);
        if ($exp > 0 && $exp < time()) {
            return false;
        }
        return true;
    }

    public function limitReached(array $s): bool
    {
        $max = (int) ($s['max_accessed'] ?? 0);
        return $max > 0 && (int) ($s['accessed'] ?? 0) >= $max;
    }

    /**
     * Validate a sharing for the given password & IP (read/list/get, no counting).
     *
     * @return array<string,mixed> the sharing
     * @throws ApiException
     */
    public function requireValid(string $id, string $pwd, string $ip): array
    {
        $s = $this->find($id);
        if ($s === null) {
            throw new ApiException('the share does not exist', 500);
        }
        if (!$this->usable($s)) {
            throw new ApiException('the share has expired or is no longer valid', 500);
        }
        if ((string) ($s['pwd'] ?? '') !== '' && !hash_equals((string) $s['pwd'], $pwd)) {
            throw new ApiException('wrong share code', 403);
        }
        if ($this->limitReached($s) && !isset($this->loadAccess()[$id . ':' . $ip])) {
            throw new ApiException('the share has expired or is no longer valid', 500);
        }
        return $s;
    }

    /**
     * Validate and count one access (downloads), once per IP per 30 minutes.
     *
     * @return array<string,mixed>
     * @throws ApiException
     */
    public function access(string $id, string $pwd, string $ip): array
    {
        $s = $this->requireValid($id, $pwd, $ip);
        $key = $id . ':' . $ip;
        $cache = $this->loadAccess();
        if (!isset($cache[$key])) {
            if ($this->limitReached($s) || !$this->store->incrementSharingAccessed($id)) {
                throw new ApiException('the share has expired or is no longer valid', 500);
            }
            $cache[$key] = time() + 1800;
            $this->saveAccess($cache);
        }
        return $s;
    }

    /** @return array<string,int> */
    private function loadAccess(): array
    {
        if ($this->accessCache === null) {
            $data = [];
            if (is_file($this->accessFile)) {
                $decoded = json_decode((string) @file_get_contents($this->accessFile), true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }
            $now = time();
            foreach ($data as $k => $exp) {
                if ((int) $exp <= $now) {
                    unset($data[$k]);
                }
            }
            $this->accessCache = $data;
        }
        return $this->accessCache;
    }

    private function saveAccess(array $cache): void
    {
        $this->accessCache = $cache;
        @file_put_contents($this->accessFile, json_encode($cache), LOCK_EX);
    }

    /** Port of op.GetSharingUnwrapPath. */
    public function unwrapPath(array $s, string $path): string
    {
        $files = $s['files'] ?? [];
        if ($files === []) {
            throw new \RuntimeException('cannot get actual path of an invalid sharing');
        }
        $creator = $s['creator'] ?? null;
        if ($creator !== null && !Users::isAdmin($creator)) {
            foreach ($files as $f) {
                if (!Path::isSubPath((string) $creator['base_path'], (string) $f)) {
                    throw new \RuntimeException('sharing path [' . $f . '] is outside the creator\'s base path');
                }
            }
        }
        if (count($files) === 1) {
            return Path::join((string) $files[0], $path);
        }
        $trimmed = ltrim(Path::fixAndClean($path), '/');
        if ($trimmed === '') {
            throw new \RuntimeException('cannot get actual path of a sharing root path');
        }
        $parts = explode('/', $trimmed);
        $child = $parts[0];
        $rest = implode('/', array_slice($parts, 1));
        $mapPath = null;
        foreach ($files as $c) {
            if (Path::base((string) $c) === $child) {
                $mapPath = (string) $c;
                break;
            }
        }
        if ($mapPath === null) {
            throw new \RuntimeException('failed find child [' . $child . '] of sharing [' . ($s['id'] ?? '') . ']');
        }
        return Path::join($mapPath, $rest);
    }

    /**
     * @return array<int,Obj>
     */
    public function list(array $s, string $path): array
    {
        $path = Path::fixAndClean($path);
        $files = $s['files'] ?? [];
        $objs = [];
        if (count($files) === 1 || $path !== '/') {
            try {
                $unwrap = $this->unwrapPath($s, $path);
                $objs = $this->fs->rawList($unwrap);
            } catch (\Throwable $e) {
                throw new ApiException('failed list sharing: ' . $e->getMessage(), 500);
            }
        } else {
            foreach ($files as $f) {
                $f = (string) $f;
                if ($f === '') {
                    continue;
                }
                try {
                    $objs[] = $this->fs->rawGet(Path::fixAndClean($f));
                } catch (\Throwable) {
                    // shared object disappeared; skip like upstream
                }
            }
        }
        return self::sortAndExtract($objs, (string) ($s['order_by'] ?? ''), (string) ($s['order_direction'] ?? ''), (string) ($s['extract_folder'] ?? ''));
    }

    public function get(array $s, string $path): Obj
    {
        $path = Path::fixAndClean($path);
        $files = $s['files'] ?? [];
        if (count($files) === 1 || $path !== '/') {
            try {
                $unwrap = $this->unwrapPath($s, $path);
                if ($unwrap === '/') {
                    return Obj::dir((string) $s['id'], 0);
                }
                return $this->fs->rawGet($unwrap);
            } catch (\Throwable $e) {
                throw new ApiException('failed get sharing file: ' . $e->getMessage(), 500);
            }
        }
        return Obj::dir((string) $s['id'], 0);
    }

    /**
     * @param array<int,Obj> $objs
     * @return array<int,Obj>
     */
    public static function sortAndExtract(array $objs, string $orderBy, string $orderDirection, string $extractFolder): array
    {
        $desc = strtolower($orderDirection) === 'desc';
        if ($orderBy !== '') {
            usort($objs, static function (Obj $a, Obj $b) use ($orderBy, $desc): int {
                $cmp = 0;
                if ($orderBy === 'name') {
                    $cmp = strnatcasecmp($a->name, $b->name);
                } elseif ($orderBy === 'size') {
                    $cmp = $a->size <=> $b->size;
                } elseif ($orderBy === 'modified') {
                    $cmp = $a->modified <=> $b->modified;
                }
                return $desc ? -$cmp : $cmp;
            });
        }
        if ($extractFolder === 'front' || $extractFolder === 'back') {
            $dirs = [];
            $files = [];
            foreach ($objs as $o) {
                if ($o->isDir) {
                    $dirs[] = $o;
                } else {
                    $files[] = $o;
                }
            }
            $objs = $extractFolder === 'front' ? array_merge($dirs, $files) : array_merge($files, $dirs);
        }
        return $objs;
    }
}
