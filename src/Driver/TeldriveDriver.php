<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;
use OpenList\Support\Util;

/**
 * Port of drivers/teldrive (Teldrive HTTP API).
 *
 * Supports cookie auth, paginated directory listing, share links or proxied
 * file links, mkdir/move/rename/delete, recursive copy and chunked upload
 * with retry/part deduplication. Upload chunks are sent sequentially.
 */
final class TeldriveDriver extends AbstractDriver
{
    private string $address = '';
    private string $cookie = '';
    private string $rootFolder = '/';
    private bool $useShareLink = false;
    private int $chunkSize = 10;
    private bool $randomChunkName = true;
    private int $uploadConcurrency = 4;

    public static function info(): array
    {
        return self::metaInfo('Teldrive');
    }

    private static function toBool(mixed $v, bool $default = false): bool
    {
        if ($v === null || $v === '') {
            return $default;
        }
        if (is_bool($v)) {
            return $v;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->address = rtrim((string) ($this->addition['url'] ?? ''), '/');
        if ($this->address === '') {
            throw new \RuntimeException('url is required');
        }
        $this->cookie = (string) ($this->addition['cookie'] ?? '');
        if ($this->cookie === '' || !str_starts_with($this->cookie, 'access_token=')) {
            throw new \RuntimeException("cookie must start with 'access_token='");
        }
        $this->rootFolder = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $this->useShareLink = self::toBool($this->addition['use_share_link'] ?? null, false);
        $chunk = (int) ($this->addition['chunk_size'] ?? 10);
        $this->chunkSize = $chunk > 0 ? $chunk : 10;
        $this->randomChunkName = self::toBool($this->addition['random_chunk_name'] ?? null, true);
        $conc = (int) ($this->addition['upload_concurrency'] ?? 4);
        $this->uploadConcurrency = $conc > 0 ? $conc : 4;
    }

    private function remotePath(string $actual): string
    {
        $actual = Path::fixAndClean('/' . ltrim($actual, '/'));
        if ($this->rootFolder === '/') {
            return $actual;
        }
        return $actual === '/' ? $this->rootFolder : Path::join($this->rootFolder, $actual);
    }

    /**
     * @param array<string,string|int> $query
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function raw(string $method, string $pathname, array $query = [], mixed $body = null, ?string $rawBody = null, array $headers = [], int $timeout = 120): array
    {
        $url = $this->address . $pathname;
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $h = ['Cookie' => $this->cookie];
        foreach ($headers as $k => $v) {
            $h[$k] = $v;
        }
        $payload = null;
        if ($body !== null) {
            $payload = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!isset($h['Content-Type'])) {
                $h['Content-Type'] = 'application/json';
            }
        } elseif ($rawBody !== null) {
            $payload = $rawBody;
        }
        $res = Http::request($method, $url, $payload, $h, ['timeout' => $timeout]);
        $json = $res['json'];
        if ($json === null && $res['body'] !== '') {
            $d = json_decode((string) $res['body'], true);
            if (is_array($d)) {
                $json = $d;
            }
        }
        if ((int) $res['status'] >= 400) {
            $code = is_array($json) ? (int) ($json['code'] ?? $res['status']) : (int) $res['status'];
            $msg = is_array($json) ? (string) ($json['message'] ?? '') : mb_substr((string) $res['body'], 0, 300);
            throw new \RuntimeException(sprintf('[Teldrive] message:%s Error code:%d', $msg, $code));
        }
        return ['status' => (int) $res['status'], 'headers' => $res['headers'], 'body' => (string) $res['body'], 'json' => $json];
    }

    /** @return array<string,mixed>|null */
    private function api(string $method, string $pathname, array $query = [], mixed $body = null, ?string $rawBody = null, array $headers = [], int $timeout = 120): ?array
    {
        $res = $this->raw($method, $pathname, $query, $body, $rawBody, $headers, $timeout);
        return is_array($res['json']) ? $res['json'] : null;
    }

    private function pathParam(string $pathname, string $id): string
    {
        return str_replace('{id}', rawurlencode($id), $pathname);
    }

    /** @return array<string,mixed>|null */
    private function findFile(string $parentRemote, string $name, ?string $type = null): ?array
    {
        $query = [
            'path' => $parentRemote,
            'name' => $name,
            'operation' => 'find',
        ];
        if ($type !== null) {
            $query['type'] = $type;
        }
        $res = $this->api('GET', '/api/files', $query);
        $items = is_array($res['items'] ?? null) ? $res['items'] : [];
        foreach ($items as $it) {
            if (is_array($it)) {
                return $it;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $it */
    private function itemToObj(array $it, string $internalPath): Obj
    {
        $obj = new Obj();
        $obj->id = (string) ($it['id'] ?? '');
        $obj->name = (string) ($it['name'] ?? Path::base($internalPath));
        $isFolder = ($it['type'] ?? '') === 'folder';
        $obj->isDir = $isFolder;
        $obj->size = $isFolder ? 0 : (int) ($it['size'] ?? 0);
        $obj->modified = Util::parseTime($it['updatedAt'] ?? null);
        $obj->created = $obj->modified;
        $obj->path = $internalPath;
        $obj->provider = 'Teldrive';
        return $obj;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $remote = $this->remotePath($dir);
        $first = $this->api('GET', '/api/files', [
            'path' => $remote,
            'limit' => '500',
            'page' => '1',
        ]);
        $meta = is_array($first['meta'] ?? null) ? $first['meta'] : [];
        $totalPages = (int) ($meta['totalPages'] ?? 0);
        if ($totalPages < 1) {
            return [];
        }
        $all = [];
        foreach ((array) ($first['items'] ?? []) as $it) {
            if (is_array($it)) {
                $all[] = $it;
            }
        }
        for ($page = 2; $page <= $totalPages; $page++) {
            $resp = $this->api('GET', '/api/files', [
                'path' => $remote,
                'limit' => '500',
                'page' => (string) $page,
            ]);
            foreach ((array) ($resp['items'] ?? []) as $it) {
                if (is_array($it)) {
                    $all[] = $it;
                }
            }
        }
        $out = [];
        foreach ($all as $it) {
            $obj = $this->itemToObj($it, Path::join($dir, (string) ($it['name'] ?? '')));
            $out[] = $obj;
        }
        return $out;
    }

    public function exists(string $path): bool
    {
        try {
            $this->get($path);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->path = '/';
            $obj->provider = 'Teldrive';
            return $obj;
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        $parentRemote = $this->remotePath($parent);
        $it = $this->findFile($parentRemote, $name, 'file');
        if ($it === null) {
            $it = $this->findFile($parentRemote, $name, 'folder');
        }
        if ($it === null) {
            $it = $this->findFile($parentRemote, $name, null);
        }
        if ($it === null) {
            throw new \RuntimeException('object not found: ' . $path);
        }
        return $this->itemToObj($it, $path);
    }

    private function idOf(string $path): string
    {
        $obj = $this->get($path);
        if ($obj->id === '') {
            throw new \RuntimeException('missing object id');
        }
        return $obj->id;
    }

    // ------------------------------------------------------------------
    // Share links / Link
    // ------------------------------------------------------------------

    private static function getDateTime(): string
    {
        return gmdate('Y-m-d\TH:i:s', time() + 3600) . '.000Z';
    }

    /** @return array<string,mixed>|null */
    private function getShareFileById(string $fileId): ?array
    {
        $js = $this->api('GET', $this->pathParam('/api/files/{id}/share', $fileId));
        if (!is_array($js) || (string) ($js['id'] ?? '') === '') {
            return null;
        }
        return $js;
    }

    private function createShareFile(string $fileId): void
    {
        $js = $this->api('POST', $this->pathParam('/api/files/{id}/share', $fileId), [], [
            'expiresAt' => self::getDateTime(),
        ]);
        if (is_array($js) && !empty($js['message'])) {
            throw new \RuntimeException('[Teldrive] message:' . (string) $js['message'] . ' Error code:' . (int) ($js['code'] ?? 0));
        }
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        if ($this->useShareLink) {
            $share = null;
            try {
                $share = $this->getShareFileById($file->id);
            } catch (\Throwable) {
                $share = null;
            }
            if ($share === null) {
                $this->createShareFile($file->id);
                $share = $this->getShareFileById($file->id);
            }
            if ($share === null) {
                throw new \RuntimeException('failed to create share link');
            }
            $url = $this->address . '/api/shares/' . rawurlencode((string) ($share['id'] ?? ''))
                . '/files/' . rawurlencode($file->id) . '/' . rawurlencode($file->name);
            return ['kind' => 'redirect', 'url' => $url];
        }
        $url = $this->address . '/api/files/' . rawurlencode($file->id) . '/' . rawurlencode($file->name);
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => ['Cookie' => $this->cookie],
            'contentLength' => $file->size,
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parent = rtrim($this->remotePath($parentDir), '/');
        $p = ($parent === '' ? '' : $parent) . '/' . $name;
        $this->api('POST', '/api/files/mkdir', [], ['path' => $p]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcObj = $this->get($srcPath);
        $dstId = $this->idOf($dstDir);
        $this->api('POST', '/api/files/move', [], [
            'ids' => [$srcObj->id],
            'destinationParent' => $dstId,
        ]);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->renameById($srcObj->id, $newName);
        }
    }

    private function renameById(string $id, string $newName): void
    {
        $this->api('PATCH', $this->pathParam('/api/files/{id}', $id), [], ['name' => $newName]);
    }

    public function rename(string $path, string $newName): void
    {
        $id = $this->idOf(Path::fixAndClean('/' . ltrim($path, '/')));
        $this->renameById($id, $newName);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $name = $newName !== '' ? $newName : Path::base($srcPath);
        $obj = $this->get($srcPath);
        if ($obj->isDir) {
            $this->makeDir($dstDir, $name);
            $childDst = Path::join($dstDir, $name);
            foreach ($this->list($srcPath) as $child) {
                $this->copy(Path::join($srcPath, $child->name), $childDst, $child->name);
            }
            return;
        }
        $dstRemote = $this->remotePath($dstDir);
        $existing = $this->findFile($dstRemote, $name, 'file');
        if ($existing !== null) {
            $this->removeById((string) ($existing['id'] ?? ''));
        }
        $this->api('POST', $this->pathParam('/api/files/{id}/copy', $obj->id), [], [
            'newName' => $name,
            'destination' => $dstRemote,
        ]);
    }

    private function removeById(string $id): void
    {
        $this->api('POST', '/api/files/delete', [], ['ids' => [$id]]);
    }

    public function remove(string $path, bool $isDir): void
    {
        $id = $this->idOf(Path::fixAndClean('/' . ltrim($path, '/')));
        $this->removeById($id);
    }

    private static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function touch(string $name, string $dirRemote): void
    {
        $this->api('POST', '/api/files', [], [
            'name' => $name,
            'type' => 'file',
            'path' => $dirRemote,
        ]);
    }

    /** @return array<int,array<string,mixed>> */
    private function getFilePart(string $fileId): array
    {
        $js = $this->api('GET', $this->pathParam('/api/uploads/{id}', $fileId));
        if (!is_array($js)) {
            return [];
        }
        $out = [];
        if (array_is_list($js)) {
            foreach ($js as $p) {
                if (is_array($p)) {
                    $out[] = $p;
                }
            }
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function uploadChunk(string $fileId, string $partName, int $partNo, string $fileName, string $data): array
    {
        $url = $this->address . '/api/uploads/' . rawurlencode($fileId);
        $query = http_build_query([
            'partName' => $partName,
            'partNo' => (string) $partNo,
            'fileName' => $fileName,
        ], '', '&', PHP_QUERY_RFC3986);
        $res = Http::request('POST', $url . '?' . $query, $data, [
            'Cookie' => $this->cookie,
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) strlen($data),
        ], ['timeout' => 0]);
        $json = $res['json'];
        if (!is_array($json)) {
            $json = json_decode((string) $res['body'], true);
        }
        if ((int) $res['status'] >= 400) {
            $code = is_array($json) ? (int) ($json['code'] ?? $res['status']) : (int) $res['status'];
            $msg = is_array($json) ? (string) ($json['message'] ?? '') : mb_substr((string) $res['body'], 0, 300);
            throw new \RuntimeException(sprintf('[Teldrive] message:%s Error code:%d', $msg, $code));
        }
        if (!is_array($json)) {
            throw new \RuntimeException('[Teldrive] upload chunk response invalid');
        }
        if (empty($json['name'])) {
            throw new \RuntimeException('[Teldrive] upload chunk failed: filePart missing');
        }
        return $json;
    }

    /** @return array<string,mixed> */
    private function uploadChunkWithRetry(string $fileId, string $partName, int $partNo, string $fileName, string $data, int $maxRetried): array
    {
        $attempt = 0;
        while (true) {
            try {
                return $this->uploadChunk($fileId, $partName, $partNo, $fileName, $data);
            } catch (\Throwable $e) {
                if ($attempt >= $maxRetried) {
                    throw new \RuntimeException('upload failed after ' . $maxRetried . ' retries: ' . $e->getMessage(), 0, $e);
                }
                $attempt++;
                usleep(min(30, $attempt * $attempt) * 1000000);
            }
        }
    }

    /** @param array<int,array<string,mixed>> $uploadedParts */
    private function createFileOnUploadSuccess(string $name, string $fileId, string $dirPath, array $uploadedParts, int $totalSize): void
    {
        $remoteParts = $this->getFilePart($fileId);
        if (count($remoteParts) !== count($uploadedParts)) {
            throw new \RuntimeException(sprintf('[Teldrive] file parts count mismatch: expected %d, got %d', count($uploadedParts), count($remoteParts)));
        }
        $formatParts = [];
        foreach ($remoteParts as $p) {
            $formatParts[] = [
                'id' => (int) ($p['partId'] ?? 0),
                'salt' => (string) ($p['salt'] ?? ''),
            ];
        }
        $this->api('POST', '/api/files', [], [
            'name' => $name,
            'type' => 'file',
            'path' => $dirPath,
            'parts' => $formatParts,
            'size' => $totalSize,
        ]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dirRemote = $this->remotePath($dstDir);
        $totalSize = (int) filesize($sourceFile);
        $chunkBytes = max(1, $this->chunkSize) * 1024 * 1024;
        $totalParts = $totalSize === 0 ? 0 : (int) ceil($totalSize / $chunkBytes);
        $maxRetried = 3;
        $checkpoint = null;
        $saved = null;
        if ($totalSize > 0) {
            $checkpoint = UploadCheckpoint::forUpload(
                'teldrive',
                $this->storage,
                Path::join($dstDir, $name),
                $totalSize,
                (string) md5_file($sourceFile)
            );
            $saved = $checkpoint->load();
        }
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $resumed = false;
            $fileId = self::uuid4();
            $doneParts = [];
            if ($attempt === 1 && is_array($saved)) {
                $candidate = trim((string) ($saved['file_id'] ?? ''));
                $valid = $candidate !== ''
                    && (int) ($saved['file_size'] ?? -1) === $totalSize
                    && (int) ($saved['total_parts'] ?? -1) === $totalParts;
                if ($valid) {
                    $resumed = true;
                    $fileId = $candidate;
                    $doneParts = UploadCheckpoint::partsFromState($saved);
                } else {
                    $checkpoint?->delete();
                }
            }
            $state = [
                'file_id' => $fileId,
                'file_size' => $totalSize,
                'total_parts' => $totalParts,
                'done_parts' => $doneParts,
            ];
            try {
                $existing = $this->findFile($dirRemote, $name, 'file');
                if ($existing !== null && !empty($existing['id'])) {
                    $this->removeById((string) $existing['id']);
                }
                if ($totalSize === 0) {
                    $this->touch($name, $dirRemote);
                    $checkpoint?->delete();
                    return;
                }
                // Initialize upload task on server (or validate a checkpointed one).
                $remoteParts = [];
                if ($resumed) {
                    try {
                        $remoteParts = $this->getFilePart($fileId);
                    } catch (\Throwable $e) {
                        if ($doneParts !== []) {
                            throw new \RuntimeException('stale upload session', 0, $e);
                        }
                    }
                    if ($doneParts !== [] && $remoteParts === []) {
                        throw new \RuntimeException('stale upload session: server has no uploaded parts');
                    }
                } else {
                    try {
                        $this->api('GET', $this->pathParam('/api/uploads/{id}', $fileId));
                    } catch (\Throwable) {
                        // Some Teldrive deployments create the upload lazily on first chunk.
                    }
                    $checkpoint?->save($state);
                }
                $existingByNo = [];
                foreach ($remoteParts as $p) {
                    $no = (int) ($p['partNo'] ?? 0);
                    if ($no > 0 && !empty($p['name'])) {
                        $existingByNo[$no] = $p;
                        $state = UploadCheckpoint::markPartDone($state, $no);
                    }
                }
                $fh = @fopen($sourceFile, 'rb');
                if ($fh === false) {
                    throw new \RuntimeException('failed to open upload file');
                }
                try {
                    $fileParts = [];
                    if ($totalParts <= 1) {
                        $data = $totalSize > 0 ? (string) fread($fh, $totalSize) : '';
                        if (strlen($data) !== $totalSize) {
                            throw new \RuntimeException('failed to read upload data');
                        }
                        if (isset($existingByNo[1])) {
                            $fileParts[] = $existingByNo[1];
                        } else {
                            $partName = $this->randomChunkName ? md5(self::uuid4()) : $name;
                            $filePart = $this->uploadChunkWithRetry($fileId, $partName, 1, $name, $data, $maxRetried);
                            $fileParts[] = $filePart;
                            $state = UploadCheckpoint::markPartDone($state, 1);
                            $checkpoint?->save($state);
                        }
                    } else {
                        for ($idx = 1; $idx <= $totalParts; $idx++) {
                            if (isset($existingByNo[$idx])) {
                                $fileParts[] = $existingByNo[$idx];
                                continue;
                            }
                            $existingPart = null;
                            try {
                                foreach ($this->getFilePart($fileId) as $p) {
                                    if ((int) ($p['partNo'] ?? 0) === $idx && !empty($p['name'])) {
                                        $existingPart = $p;
                                        break;
                                    }
                                }
                            } catch (\Throwable) {
                            }
                            if ($existingPart !== null) {
                                $fileParts[] = $existingPart;
                                $existingByNo[$idx] = $existingPart;
                                $state = UploadCheckpoint::markPartDone($state, $idx);
                                $checkpoint?->save($state);
                                continue;
                            }
                            $offset = ($idx - 1) * $chunkBytes;
                            $len = min($chunkBytes, $totalSize - $offset);
                            fseek($fh, $offset);
                            $data = fread($fh, $len);
                            if ($data === false || strlen($data) !== $len) {
                                throw new \RuntimeException('failed to read upload chunk');
                            }
                            $partName = $this->randomChunkName ? md5(self::uuid4()) : sprintf('%s.part.%03d', $name, $idx);
                            $fileParts[] = $this->uploadChunkWithRetry($fileId, $partName, $idx, $name, $data, $maxRetried);
                            $state = UploadCheckpoint::markPartDone($state, $idx);
                            $checkpoint?->save($state);
                        }
                    }
                } finally {
                    fclose($fh);
                }
                usort($fileParts, static fn (array $a, array $b): int => ((int) ($a['partNo'] ?? 0)) <=> ((int) ($b['partNo'] ?? 0)));
                $this->createFileOnUploadSuccess($name, $fileId, $dirRemote, $fileParts, $totalSize);
                $checkpoint?->delete();
                try {
                    $this->api('DELETE', $this->pathParam('/api/uploads/{id}', $fileId));
                } catch (\Throwable) {
                }
                return;
            } catch (\Throwable $e) {
                if ($resumed && $attempt === 1) {
                    $checkpoint?->delete();
                    try {
                        $this->api('DELETE', $this->pathParam('/api/uploads/{id}', $fileId));
                    } catch (\Throwable) {
                    }
                    continue;
                }
                throw $e;
            }
        }
        throw new \RuntimeException('[Teldrive] upload failed');
    }

    public function details(): ?array
    {
        return null;
    }
}
