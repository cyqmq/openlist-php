<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * Assorted helpers ported from OpenList's pkg/utils and internal/utils.
 */
final class Util
{
    private const LETTER_BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    /** Equivalent of OpenList's random.String(n). */
    public static function randomString(int $length): string
    {
        $out = '';
        $max = strlen(self::LETTER_BYTES) - 1;
        for ($i = 0; $i < $length; $i++) {
            $out .= self::LETTER_BYTES[random_int(0, $max)];
        }
        return $out;
    }

    /** Equivalent of OpenList's random.Token(). */
    public static function randomToken(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        return 'openlist-' . $uuid . self::randomString(64);
    }

    /**
     * Go-style JSON encoding of an empty map: {} rather than [].
     * PHP arrays cannot express "empty object", so callers pass (object)[].
     */
    public static function emptyObject(): object
    {
        return new \stdClass();
    }

    /** RFC3339 timestamp as emitted by Go's time.Time JSON marshalling. */
    public static function rfc3339(?int $ts, bool $micro = false): string
    {
        if ($ts === null || $ts <= 0) {
            return '0001-01-01T00:00:00Z';
        }
        return gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    /**
     * Parse timestamps coming from SQLite (GORM time format) or ISO-8601.
     * Returns a unix timestamp (UTC), or 0 when empty/invalid.
     */
    public static function parseTime(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_int($value)) {
            return $value > 100000000000 ? intdiv($value, 1000) : $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }
        $str = trim((string) $value);
        if ($str === '' || str_starts_with($str, '0001-01-01')) {
            return 0;
        }
        // Numeric string
        if (preg_match('/^\d{9,19}$/', $str)) {
            $n = (int) $str;
            return $n > 100000000000 ? intdiv($n, 1000) : $n;
        }
        // GORM SQLite storage format: "2024-01-02 15:04:05.999999999+00:00" or without timezone.
        $normalized = str_replace('T', ' ', $str);
        // Normalize trailing Z and offset without colon (+0800 -> +08:00)
        $normalized = preg_replace('/([+-]\d{2})(\d{2})$/', '$1:$2', $normalized);
        try {
            $dt = new \DateTimeImmutable($normalized, new \DateTimeZone('UTC'));
            return $dt->getTimestamp();
        } catch (\Throwable) {
            $ts = strtotime($str);
            return $ts === false ? 0 : $ts;
        }
    }

    /** Format a timestamp the way GORM's SQLite driver stores time.Time values. */
    public static function dbTime(int $ts): string
    {
        if ($ts <= 0) {
            return '0001-01-01 00:00:00+00:00';
        }
        return gmdate('Y-m-d H:i:s', $ts) . '+00:00';
    }

    /** Parse a JSON body tolerant of empty input. */
    public static function decodeJson(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    public static function jsonEncode(mixed $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Format bytes for log messages and human-facing strings. */
    public static function humanSize(int|float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $i = 0;
        while (abs($bytes) >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }
        return round((float) $bytes, 2) . ' ' . $units[$i];
    }

    public static function startsWith(string $haystack, string $needle): bool
    {
        return $needle === '' || str_starts_with($haystack, $needle);
    }

    public static function endsWith(string $haystack, string $needle): bool
    {
        return $needle === '' || str_ends_with($haystack, $needle);
    }

    /** Quote a value for SQLite identifiers (table/column names built internally). */
    public static function quoteIdent(string $ident): string
    {
        return '"' . str_replace('"', '""', $ident) . '"';
    }
}
