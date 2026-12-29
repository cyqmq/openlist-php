<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\App;
use OpenList\Support\Path;

/**
 * Resumable multipart upload sessions (port of internal/multipart + handlers).
 * Each session lives under <data>/multipart/<upload_id>/ with a session.json and
 * chunk-<idx>.part files; Complete assembles chunks and writes via Fs::rawPut.
 */
final class MultipartService
{
    public const MIN_CHUNK = 1048576;
    public const TTL = 86400;

    private App $app;
    private string $root;

    public function __construct(App $app)
    {
        $this->app = $app;
        $this->root = $app->config->dataDir . DIRECTORY_SEPARATOR . 'multipart';
    }

    private function dir(string $id): string
    {
        if (!preg_match('/^[a-f0-9]{16,64}$/', $id)) {
            throw new \RuntimeException('invalid upload id');
        }
        return $this->root . DIRECTORY_SEPARATOR . $id;
    }

    /** @return array<string,mixed> */
    private function emptySnapshot(): array
    {
        return [
            'upload_id' => '', 'state' => 'uploading', 'attempt' => 1, 'path' => '', 'size' => 0,
            'chunk_size' => 0, 'total_chunks' => 0, 'received' => [], 'received_bytes' => 0,
            'frontier' => 0, 'storage_progress' => 0.0,
        ];
    }

    /** @param array<string,mixed> $s @return array<string,mixed> */
    private function snapshot(array $s): array
    {
        $received = [];
        $bytes = 0;
        $chunks = (array) ($s['chunks'] ?? []);
        foreach ($chunks as $idx => $c) {
            $received[] = [(int) $idx, (int) ($c['crc'] ?? 0)];
            $bytes += (int) ($c['size'] ?? 0);
        }
        usort($received, static fn ($a, $b) => $a[0] <=> $b[0]);
        $frontier = 0;
        while (isset($chunks[$frontier])) {
            $frontier++;
        }
        return [
            'upload_id' => (string) ($s['id'] ?? ''),
            'state' => (string) ($s['state'] ?? 'uploading'),
            'attempt' => (int) ($s['attempt'] ?? 1),
            'path' => (string) ($s['path'] ?? ''),
            'size' => (int) ($s['size'] ?? 0),
            'chunk_size' => (int) ($s['chunk_size'] ?? 0),
            'total_chunks' => (int) ($s['total_chunks'] ?? 0),
            'received' => $received,
            'received_bytes' => $bytes,
            'frontier' => $frontier,
            'storage_progress' => (float) ($s['storage_progress'] ?? 0.0),
        ];
    }

    /** @return array<string,mixed> */
    private function load(string $id): array
    {
        $f = $this->dir($id) . DIRECTORY_SEPARATOR . 'session.json';
        $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        if (!is_array($d)) {
            throw new \RuntimeException('upload session not found');
        }
        return $d;
    }

    /** @param array<string,mixed> $s */
    private function save(array $s): void
    {
        $dir = $this->dir((string) $s['id']);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        @file_put_contents($dir . DIRECTORY_SEPARATOR . 'session.json', json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** @param array<string,mixed> $user */
    private function assertOwner(array $s, array $user): void
    {
        if ((int) ($s['user_id'] ?? -1) !== (int) ($user['id'] ?? -2)) {
            throw new \RuntimeException('not upload owner');
        }
    }

    /** @param array<string,mixed> $user */
    public function init(array $user, string $rawPath, int $size, int $requestedChunk, bool $overwrite): array
    {
        if (!$this->app->settings->getBool('multipart_enabled')) {
            throw new \RuntimeException('multipart upload is disabled');
        }
        if ($size <= 0) {
            throw new \RuntimeException('multipart upload requires a positive X-File-Size; upload empty files via /fs/put');
        }
        $path = Path::joinBasePath((string) $user['base_path'], rawurldecode($rawPath));
        $ceiling = max(self::MIN_CHUNK, $this->app->settings->getInt('multipart_chunk_size', 10) * 1024 * 1024);
        $chunkSize = $ceiling;
        if ($requestedChunk > 0) {
            $chunkSize = max(self::MIN_CHUNK, min($ceiling, $requestedChunk));
        }
        if (!$overwrite) {
            try {
                if ($this->app->fs->rawExists($path)) {
                    throw new \RuntimeException('file exists');
                }
            } catch (\Throwable $e) {
                if ($e->getMessage() === 'file exists') {
                    throw $e;
                }
            }
        }
        $dir = Path::dir($path);
        $name = Path::base($path);
        if ($name === '' || $name === '/' || $name === '.') {
            throw new \RuntimeException('invalid file name');
        }
        $meta = $this->app->fs->nearestMeta($dir);
        if (!Policy::canWrite($user, $meta, $dir)) {
            throw new \RuntimeException('permission denied');
        }
        $this->gc();
        if (is_dir($this->root)) {
            foreach (scandir($this->root) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $f = $this->root . DIRECTORY_SEPARATOR . $entry . DIRECTORY_SEPARATOR . 'session.json';
                if (!is_file($f)) {
                    continue;
                }
                $s = json_decode((string) @file_get_contents($f), true);
                if (is_array($s) && ($s['state'] ?? '') === 'uploading'
                    && (int) ($s['user_id'] ?? -1) === (int) $user['id']
                    && (string) ($s['path'] ?? '') === $path
                    && (int) ($s['size'] ?? 0) === $size) {
                    return $this->snapshot($s) + ['resumed' => true];
                }
            }
        }
        $id = bin2hex(random_bytes(16));
        $s = [
            'id' => $id, 'user_id' => (int) $user['id'], 'path' => $path, 'size' => $size,
            'chunk_size' => $chunkSize, 'total_chunks' => (int) ceil($size / $chunkSize),
            'state' => 'uploading', 'attempt' => 1, 'chunks' => [], 'storage_progress' => 0.0,
            'created_at' => time(), 'updated_at' => time(),
        ];
        $this->save($s);
        return $this->snapshot($s) + ['resumed' => false];
    }

    /** @param array<string,mixed> $user */
    public function chunk(array $user, string $id, int $idx, string $body): array
    {
        $s = $this->load($id);
        $this->assertOwner($s, $user);
        if (($s['state'] ?? '') !== 'uploading') {
            throw new \RuntimeException('upload session is not uploading');
        }
        $total = (int) $s['total_chunks'];
        if ($idx < 0 || $idx >= $total) {
            throw new \RuntimeException('chunk index out of range');
        }
        $chunkSize = (int) $s['chunk_size'];
        $expected = $idx === $total - 1 ? ((int) $s['size'] - $chunkSize * ($total - 1)) : $chunkSize;
        if (strlen($body) !== $expected) {
            throw new \RuntimeException('chunk size mismatch: expected ' . $expected . ', got ' . strlen($body));
        }
        $part = $this->dir($id) . DIRECTORY_SEPARATOR . 'chunk-' . $idx . '.part';
        if (@file_put_contents($part, $body, LOCK_EX) === false) {
            throw new \RuntimeException('failed to write chunk');
        }
        $s['chunks'][(string) $idx] = ['size' => strlen($body), 'crc' => (int) sprintf('%u', crc32($body))];
        $s['updated_at'] = time();
        $this->save($s);
        return $this->snapshot($s);
    }

    /** @param array<string,mixed> $user */
    public function complete(array $user, string $id): array
    {
        $s = $this->load($id);
        $this->assertOwner($s, $user);
        if (($s['state'] ?? '') === 'completed') {
            return $this->snapshot($s);
        }
        if (($s['state'] ?? '') !== 'uploading') {
            throw new \RuntimeException('upload session cannot be completed');
        }
        $total = (int) $s['total_chunks'];
        for ($i = 0; $i < $total; $i++) {
            if (!isset($s['chunks'][(string) $i])) {
                throw new \RuntimeException('upload is not complete: missing chunk ' . $i);
            }
        }
        $dir = $this->dir($id);
        $tmp = $dir . DIRECTORY_SEPARATOR . 'assembled.tmp';
        $out = @fopen($tmp, 'wb');
        if ($out === false) {
            throw new \RuntimeException('failed to create assembled file');
        }
        try {
            for ($i = 0; $i < $total; $i++) {
                $part = $dir . DIRECTORY_SEPARATOR . 'chunk-' . $i . '.part';
                $in = @fopen($part, 'rb');
                if ($in === false) {
                    throw new \RuntimeException('missing chunk file ' . $i);
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
            }
        } finally {
            fclose($out);
        }
        $path = (string) $s['path'];
        $dstDir = Path::dir($path);
        $name = Path::base($path);
        $this->app->fs->rawPut($dstDir, $name, $tmp, time());
        @unlink($tmp);
        for ($i = 0; $i < $total; $i++) {
            @unlink($dir . DIRECTORY_SEPARATOR . 'chunk-' . $i . '.part');
        }
        $s['state'] = 'completed';
        $s['storage_progress'] = 1.0;
        $s['updated_at'] = time();
        $this->save($s);
        return $this->snapshot($s);
    }

    /** @param array<string,mixed> $user */
    public function status(array $user, string $id, string $rawPath = '', int $size = 0): array
    {
        if ($id === '') {
            if ($rawPath === '' || $size <= 0) {
                throw new \RuntimeException('status lookup requires upload_id, or path and size');
            }
            $path = Path::joinBasePath((string) $user['base_path'], rawurldecode($rawPath));
            $found = null;
            if (is_dir($this->root)) {
                foreach (scandir($this->root) ?: [] as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    $f = $this->root . DIRECTORY_SEPARATOR . $entry . DIRECTORY_SEPARATOR . 'session.json';
                    if (!is_file($f)) {
                        continue;
                    }
                    $s = json_decode((string) @file_get_contents($f), true);
                    if (is_array($s) && (int) ($s['user_id'] ?? -1) === (int) $user['id']
                        && (string) ($s['path'] ?? '') === $path && (int) ($s['size'] ?? 0) === $size
                        && ($s['state'] ?? '') === 'uploading') {
                        $found = $s;
                        break;
                    }
                }
            }
            if ($found === null) {
                throw new \RuntimeException('upload session not found');
            }
            return $this->snapshot($found);
        }
        $s = $this->load($id);
        $this->assertOwner($s, $user);
        return $this->snapshot($s);
    }

    /** @param array<string,mixed> $user */
    public function abort(array $user, string $id): void
    {
        $s = $this->load($id);
        $this->assertOwner($s, $user);
        $dir = $this->dir($id);
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }

    private function gc(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        $cutoff = time() - self::TTL;
        foreach (scandir($this->root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $dir = $this->root . DIRECTORY_SEPARATOR . $entry;
            $f = $dir . DIRECTORY_SEPARATOR . 'session.json';
            $s = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
            if (is_array($s) && (int) ($s['updated_at'] ?? 0) < $cutoff) {
                foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($dir);
            }
        }
    }
}
