<?php

declare(strict_types=1);

namespace OpenList\Support;

/** Minimal bencode implementation compatible with pkg/torrent/bencode.go. */
final class Bencode
{
    public static function encode(mixed $value): string
    {
        if (is_int($value)) {
            return 'i' . $value . 'e';
        }
        if (is_bool($value)) {
            return 'i' . ($value ? '1' : '0') . 'e';
        }
        if (is_float($value)) {
            return 'i' . (int) $value . 'e';
        }
        if (is_string($value)) {
            return strlen($value) . ':' . $value;
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $out = 'l';
                foreach ($value as $v) {
                    $out .= self::encode($v);
                }
                return $out . 'e';
            }
            $keys = array_keys($value);
            $keys = array_map('strval', $keys);
            sort($keys, SORT_STRING);
            $out = 'd';
            foreach ($keys as $k) {
                $out .= strlen($k) . ':' . $k . self::encode($value[$k]);
            }
            return $out . 'e';
        }
        if ($value === null) {
            return '0:';
        }
        return self::encode((string) $value);
    }

    public static function decode(string $data): mixed
    {
        $pos = 0;
        $v = self::decodeValue($data, $pos, 0, false, $infoRaw);
        if ($pos !== strlen($data)) {
            throw new \RuntimeException('bencode: trailing data');
        }
        return $v;
    }

    /** Decode a torrent and capture the exact raw bytes of its top-level "info" value. */
    public static function decodeTorrent(string $data): array
    {
        $pos = 0;
        $infoRaw = null;
        $v = self::decodeValue($data, $pos, 0, true, $infoRaw);
        if ($pos !== strlen($data)) {
            throw new \RuntimeException('bencode: trailing data');
        }
        return [$v, $infoRaw];
    }

    private static function decodeValue(string $s, int &$p, int $depth, bool $top, ?string &$infoRaw): mixed
    {
        if ($depth > 128) {
            throw new \RuntimeException('bencode: nesting too deep');
        }
        if ($p >= strlen($s)) {
            throw new \RuntimeException('bencode: unexpected end of data');
        }
        $c = $s[$p];
        if ($c === 'i') {
            $end = strpos($s, 'e', $p + 1);
            if ($end === false) {
                throw new \RuntimeException('bencode: unterminated integer');
            }
            $num = substr($s, $p + 1, $end - $p - 1);
            if (!preg_match('/^-?\d+$/', $num) || (strlen($num) > 1 && $num[0] === '0') || str_starts_with($num, '-0')) {
                throw new \RuntimeException('bencode: invalid integer');
            }
            $p = $end + 1;
            return (int) $num;
        }
        if ($c === 'l') {
            $p++;
            $out = [];
            while ($p < strlen($s) && $s[$p] !== 'e') {
                $out[] = self::decodeValue($s, $p, $depth + 1, false, $infoRaw);
            }
            if (($s[$p] ?? '') !== 'e') {
                throw new \RuntimeException('bencode: unterminated list');
            }
            $p++;
            return $out;
        }
        if ($c === 'd') {
            $p++;
            $out = [];
            while ($p < strlen($s) && $s[$p] !== 'e') {
                $key = self::decodeValue($s, $p, $depth + 1, false, $infoRaw);
                if (!is_string($key)) {
                    throw new \RuntimeException('bencode: dictionary key must be a string');
                }
                if (array_key_exists($key, $out)) {
                    throw new \RuntimeException('bencode: duplicate dictionary key');
                }
                if ($top && $key === 'info') {
                    $start = $p;
                    $out[$key] = self::decodeValue($s, $p, $depth + 1, false, $infoRaw);
                    $infoRaw = substr($s, $start, $p - $start);
                } else {
                    $out[$key] = self::decodeValue($s, $p, $depth + 1, false, $infoRaw);
                }
            }
            if (($s[$p] ?? '') !== 'e') {
                throw new \RuntimeException('bencode: unterminated dictionary');
            }
            $p++;
            return $out;
        }
        if (ctype_digit($c)) {
            $colon = strpos($s, ':', $p);
            if ($colon === false) {
                throw new \RuntimeException('bencode: invalid string length');
            }
            $lenStr = substr($s, $p, $colon - $p);
            if (!ctype_digit($lenStr) || (strlen($lenStr) > 1 && $lenStr[0] === '0')) {
                throw new \RuntimeException('bencode: invalid string length');
            }
            $len = (int) $lenStr;
            if ($len < 0 || $len > 268435456) {
                throw new \RuntimeException('bencode: string too large');
            }
            $p = $colon + 1;
            if ($p + $len > strlen($s)) {
                throw new \RuntimeException('bencode: string exceeds input');
            }
            $val = substr($s, $p, $len);
            $p += $len;
            return $val;
        }
        throw new \RuntimeException('bencode: unexpected token ' . $c);
    }
}
