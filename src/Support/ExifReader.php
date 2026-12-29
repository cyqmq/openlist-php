<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * Small pure-PHP JPEG/TIFF EXIF reader for the media library image info API.
 * Supports JPEG APP1 Exif IFD0, ExifIFD and GPS IFD; PNG/GIF/WEBP only report
 * basic format/width/height.
 */
final class ExifReader
{
    /** @return array<string,mixed> */
    public static function read(string $bytes): array
    {
        $out = ['available' => false];
        $info = @getimagesizefromstring($bytes);
        if (is_array($info)) {
            $out['format'] = match ((int) ($info[2] ?? 0)) {
                IMAGETYPE_JPEG => 'jpeg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp', default => 'unknown',
            };
            $out['width'] = (int) ($info[0] ?? 0);
            $out['height'] = (int) ($info[1] ?? 0);
            $out['available'] = true;
        }
        if (strlen($bytes) < 4 || substr($bytes, 0, 2) !== "\xFF\xD8") {
            return $out;
        }
        $len = strlen($bytes);
        $pos = 2;
        $tiff = null;
        while ($pos + 4 <= $len) {
            if (ord($bytes[$pos]) !== 0xFF) {
                $pos++;
                continue;
            }
            $marker = ord($bytes[$pos + 1]);
            if ($marker === 0xD9 || $marker === 0xDA) {
                break;
            }
            if ($marker >= 0xD0 && $marker <= 0xD7) {
                $pos += 2;
                continue;
            }
            $segLen = (ord($bytes[$pos + 2]) << 8) | ord($bytes[$pos + 3]);
            if ($segLen < 2 || $pos + 2 + $segLen > $len) {
                break;
            }
            if ($marker === 0xE1 && $segLen >= 8 && substr($bytes, $pos + 4, 6) === "Exif\0\0") {
                $tiff = substr($bytes, $pos + 10, $segLen - 8);
                break;
            }
            $pos += 2 + $segLen;
        }
        if ($tiff === null || strlen($tiff) < 8) {
            return $out;
        }
        try {
            $e = self::parseTiff($tiff);
        } catch (\Throwable) {
            return $out;
        }
        if ($e !== []) {
            $out = array_merge($out, $e);
            $out['available'] = true;
        }
        return $out;
    }

    private static function u16(string $s, int $off, bool $le): int
    {
        if ($off < 0 || $off + 2 > strlen($s)) {
            throw new \RuntimeException('offset out of range');
        }
        $u = unpack($le ? 'v' : 'n', substr($s, $off, 2));
        return (int) ($u[1] ?? 0);
    }

    private static function u32(string $s, int $off, bool $le): int
    {
        if ($off < 0 || $off + 4 > strlen($s)) {
            throw new \RuntimeException('offset out of range');
        }
        $u = unpack($le ? 'V' : 'N', substr($s, $off, 4));
        return (int) ($u[1] ?? 0);
    }

    private static function rational(string $s, int $off, bool $le): float
    {
        $n = self::u32($s, $off, $le);
        $d = self::u32($s, $off + 4, $le);
        return $d === 0 ? 0.0 : $n / $d;
    }

    /** @return array<int,array{type:int,count:int,value_off:int}> */
    private static function readIfd(string $t, int $off, bool $le): array
    {
        $count = self::u16($t, $off, $le);
        if ($count < 0 || $count > 512 || $off + 2 + $count * 12 > strlen($t)) {
            throw new \RuntimeException('invalid IFD');
        }
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $e = $off + 2 + $i * 12;
            $tag = self::u16($t, $e, $le);
            $type = self::u16($t, $e + 2, $le);
            $cnt = self::u32($t, $e + 4, $le);
            $size = match ($type) { 1, 2, 6, 7 => 1, 3, 8 => 2, 4, 9 => 4, 5, 10 => 8, 11 => 4, 12 => 8, default => 1 };
            $total = $size * $cnt;
            $valOff = $total <= 4 ? $e + 8 : self::u32($t, $e + 8, $le);
            $out[$tag] = ['type' => $type, 'count' => $cnt, 'value_off' => $valOff];
        }
        return $out;
    }

    /** @param array{type:int,count:int,value_off:int} $field */
    private static function readString(string $t, array $field): string
    {
        $raw = substr($t, $field['value_off'], max(0, $field['count']));
        return trim(rtrim($raw, "\0"));
    }

    /** @param array{type:int,count:int,value_off:int} $field */
    private static function readNumber(string $t, array $field, bool $le): float
    {
        return match ($field['type']) {
            3 => (float) self::u16($t, $field['value_off'], $le),
            4, 9 => (float) self::u32($t, $field['value_off'], $le),
            5, 10 => self::rational($t, $field['value_off'], $le),
            1 => (float) ord($t[$field['value_off']] ?? "\0"),
            default => 0.0,
        };
    }

    /** @return array<int,float> */
    private static function readRationals(string $t, array $field, bool $le): array
    {
        $n = min(3, $field['count']);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = self::rational($t, $field['value_off'] + $i * 8, $le);
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private static function parseTiff(string $t): array
    {
        $bo = substr($t, 0, 2);
        if ($bo !== 'II' && $bo !== 'MM') {
            return [];
        }
        $le = $bo === 'II';
        if (self::u16($t, 2, $le) !== 42) {
            return [];
        }
        $ifd0Off = self::u32($t, 4, $le);
        $ifd0 = self::readIfd($t, $ifd0Off, $le);
        $out = [];
        $make = isset($ifd0[0x010F]) ? self::readString($t, $ifd0[0x010F]) : '';
        $model = isset($ifd0[0x0110]) ? self::readString($t, $ifd0[0x0110]) : '';
        if ($make !== '' || $model !== '') {
            $out['camera'] = trim($make . ' ' . $model);
        }
        if (isset($ifd0[0x0131])) {
            $s = self::readString($t, $ifd0[0x0131]);
            if ($s !== '') {
                $out['software'] = $s;
            }
        }
        $taken = '';
        if (isset($ifd0[0x0132])) {
            $taken = self::readString($t, $ifd0[0x0132]);
        }
        if (isset($ifd0[0x8769])) {
            $exifOff = self::u32($t, $ifd0[0x8769]['value_off'], $le);
            $exif = self::readIfd($t, $exifOff, $le);
            if (isset($exif[0x829A])) {
                $v = self::readNumber($t, $exif[0x829A], $le);
                if ($v > 0) {
                    $out['exposure'] = ($v < 0.5 ? '1/' . (int) round(1 / $v) : rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.')) . 's';
                }
            }
            if (isset($exif[0x829D])) {
                $v = self::readNumber($t, $exif[0x829D], $le);
                if ($v > 0) {
                    $out['aperture'] = 'f/' . rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
                }
            }
            if (isset($exif[0x8827])) {
                $out['iso'] = (string) (int) self::readNumber($t, $exif[0x8827], $le);
            }
            if (isset($exif[0x920A])) {
                $v = self::readNumber($t, $exif[0x920A], $le);
                if ($v > 0) {
                    $out['focal_length'] = rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') . 'mm';
                }
            }
            if (isset($exif[0x9003])) {
                $s = self::readString($t, $exif[0x9003]);
                if ($s !== '') {
                    $taken = $s;
                }
            }
        }
        if ($taken !== '') {
            $out['taken_at'] = $taken;
        }
        if (isset($ifd0[0x8825])) {
            $gpsOff = self::u32($t, $ifd0[0x8825]['value_off'], $le);
            $gps = self::readIfd($t, $gpsOff, $le);
            $latRef = isset($gps[1]) ? self::readString($t, $gps[1]) : 'N';
            $lonRef = isset($gps[3]) ? self::readString($t, $gps[3]) : 'E';
            if (isset($gps[2], $gps[4])) {
                $lat = self::readRationals($t, $gps[2], $le);
                $lon = self::readRationals($t, $gps[4], $le);
                if (count($lat) >= 3 && count($lon) >= 3) {
                    $latV = $lat[0] + $lat[1] / 60 + $lat[2] / 3600;
                    $lonV = $lon[0] + $lon[1] / 60 + $lon[2] / 3600;
                    if (strtoupper($latRef) === 'S') {
                        $latV = -$latV;
                    }
                    if (strtoupper($lonRef) === 'W') {
                        $lonV = -$lonV;
                    }
                    $out['latitude'] = $latV;
                    $out['longitude'] = $lonV;
                }
            }
        }
        return $out;
    }
}
