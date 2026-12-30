<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * Small file-backed checkpoint for driver upload init responses. Used by the
 * 115 Cloud / 115 Open drivers so a retried upload can reuse the same OSS
 * object/uploadId and resume multipart parts across independent requests.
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
}
