<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * Small file-backed checkpoint for driver upload sessions. Used by drivers with
 * resumable/multipart upload APIs (115 Cloud/Open, 123 Open, Baidu Netdisk,
 * Aliyundrive/Open, PikPak, Quark/Quark Open, Pan123) so a retried upload can
 * reuse the same upload session/uploadId and skip already uploaded parts across
 * independent requests.
 *
 * Stored outside the storage addition: <data>/cache/upload_checkpoint/<sha256>.json
 */
final class UploadCheckpoint
{
    private string $file;
    private int $ttl;

    public function __construct(string $key, int $ttl = 86400, ?string $dataDir = null)
    {
        $dir = $dataDir ?? Config::load()->dataDir;
        $this->file = rtrim($dir, "/\\") . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR
            . 'upload_checkpoint' . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
        $this->ttl = $ttl;
    }

    /** @return array<string,mixed>|null */
    public function load(): ?array
    {
        if (!is_file($this->file)) {
            return null;
        }
        $raw = @file_get_contents($this->file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            $this->delete();
            return null;
        }
        $created = (int) ($data['created_at'] ?? 0);
        if ($this->ttl > 0 && $created > 0 && $created + $this->ttl < time()) {
            $this->delete();
            return null;
        }
        return $data;
    }

    /** @param array<string,mixed> $payload */
    public function save(array $payload): void
    {
        $payload['created_at'] = time();
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $tmp = $this->file . '.tmp' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json, LOCK_EX) !== false) {
            @rename($tmp, $this->file);
            if (is_file($tmp)) {
                @unlink($tmp);
                @file_put_contents($this->file, $json, LOCK_EX);
            }
        } else {
            @file_put_contents($this->file, $json, LOCK_EX);
        }
    }

    public function delete(): void
    {
        if (is_file($this->file)) {
            @unlink($this->file);
        }
    }

    public function path(): string
    {
        return $this->file;
    }

    /**
     * Stable checkpoint key derived from the storage row, target path, file size
     * and a content hash. All components are included so a different mount or
     * file at the same destination cannot reuse an unrelated upload session.
     *
     * @param array<string,mixed> $storage
     */
    public static function keyFor(string $driver, array $storage, string $targetPath, int $size, string $hash): string
    {
        $id = (string) ($storage['id'] ?? '');
        $mount = str_replace('\\', '/', (string) ($storage['mount_path'] ?? ''));
        $target = str_replace('\\', '/', $targetPath);
        if ($target !== '' && $target[0] !== '/') {
            $target = '/' . $target;
        }
        return implode('|', [$driver, $id, $mount, $target, (string) $size, strtolower(trim($hash))]);
    }

    /**
     * Checkpoint scoped to one concrete upload (driver + storage mount + target
     * path + size + content hash).
     *
     * @param array<string,mixed> $storage
     */
    public static function forUpload(
        string $driver,
        array $storage,
        string $targetPath,
        int $size,
        string $hash,
        int $ttl = 86400,
        ?string $dataDir = null
    ): self {
        return new self(self::keyFor($driver, $storage, $targetPath, $size, $hash), $ttl, $dataDir);
    }

    /**
     * Normalized, sorted, unique list of completed part numbers (1-based).
     *
     * @param array<string,mixed> $state
     * @return array<int,int>
     */
    public static function partsFromState(array $state, string $field = 'done_parts'): array
    {
        $raw = $state[$field] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $parts = [];
        foreach ($raw as $value) {
            $n = (int) $value;
            if ($n > 0) {
                $parts[$n] = $n;
            }
        }
        ksort($parts);
        return array_values($parts);
    }

    /** @param array<string,mixed> $state */
    public static function isPartDone(array $state, int $partNumber, string $field = 'done_parts'): bool
    {
        return $partNumber > 0 && in_array($partNumber, self::partsFromState($state, $field), true);
    }

    /**
     * Record a successfully uploaded part (idempotent). Returns the updated state.
     *
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    public static function markPartDone(array $state, int $partNumber, string $field = 'done_parts'): array
    {
        if ($partNumber <= 0) {
            return $state;
        }
        $parts = self::partsFromState($state, $field);
        if (!in_array($partNumber, $parts, true)) {
            $parts[] = $partNumber;
            sort($parts, SORT_NUMERIC);
        }
        $state[$field] = $parts;
        return $state;
    }

    /**
     * Item first missing positive part number for sequential uploads.
     *
     * @param array<string,mixed> $state
     */
    public static function nextPart(array $state, int $totalParts, string $field = 'done_parts'): int
    {
        $done = array_flip(self::partsFromState($state, $field));
        $next = 1;
        while ($next <= $totalParts && isset($done[$next])) {
            $next++;
        }
        return $next;
    }

    /**
     * Parse an ISO-8601/HTTP date (or already numeric timestamp) into a Unix
     * timestamp. Returns 0 when the value is missing/unparseable so callers can
     * treat expiry as unknown and probe/reset the session instead of trusting it.
     */
    public static function parseExpiresAt(mixed $value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }
        if (is_float($value)) {
            return max(0, (int) $value);
        }
        if (!is_string($value)) {
            return 0;
        }
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        if (ctype_digit($value)) {
            return (int) $value;
        }
        $ts = strtotime($value);
        return $ts === false || $ts < 0 ? 0 : $ts;
    }

    /**
     * True when checkpoint state has a known `expires_at` timestamp at or
     * before now (plus optional safety skew seconds). Unknown expiry (0/missing)
     * returns false and lets the driver probe/reset on server errors.
     *
     * @param array<string,mixed> $state
     */
    public static function isSessionExpired(array $state, int $skewSeconds = 0, ?int $now = null): bool
    {
        $expiresAt = (int) ($state['expires_at'] ?? 0);
        if ($expiresAt <= 0) {
            return false;
        }
        $now = $now ?? time();
        return $expiresAt <= $now + max(0, $skewSeconds);
    }

    /**
     * Saved sequential byte offset clamped to the current upload bounds.
     * Missing, malformed, negative or out-of-range values restart at 0.
     *
     * @param array<string,mixed> $state
     */
    public static function offsetFromState(array $state, int $size, string $field = 'offset'): int
    {
        $size = max(0, $size);
        $raw = $state[$field] ?? 0;
        if (is_int($raw)) {
            $offset = $raw;
        } elseif (is_float($raw) && floor($raw) === $raw) {
            $offset = (int) $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', $raw) === 1) {
            $offset = (int) $raw;
        } else {
            return 0;
        }
        if ($offset < 0 || $offset > $size) {
            return 0;
        }
        return $offset;
    }
}
