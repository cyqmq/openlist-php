<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\Support\Path;

/**
 * File type classification. Depends on runtime settings (text/video/audio/image types).
 * Values mirror conf.UNKNOWN/FOLDER/VIDEO/AUDIO/TEXT/IMAGE.
 */
final class Types
{
    private static ?array $settings = null;

    public static function configure(array $settings): void
    {
        self::$settings = $settings;
    }

    public const UNKNOWN = 0;
    public const FOLDER = 1;
    public const VIDEO = 2;
    public const AUDIO = 3;
    public const TEXT = 4;
    public const IMAGE = 5;

    /** @return array<int,string> */
    public static function csv(string $key, string $default = ''): array
    {
        $raw = strtolower((string) (self::$settings[$key] ?? $default));
        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn ($v) => $v !== ''));
    }

    public static function fileType(string $filename): int
    {
        $ext = Path::ext($filename);
        if (in_array($ext, self::csv('audio_types', 'mp3,flac,ogg,m4a,wav,opus,wma'), true)) {
            return self::AUDIO;
        }
        if (in_array($ext, self::csv('video_types', 'mp4,mkv,avi,mov,rmvb,webm,flv,m3u8'), true)) {
            return self::VIDEO;
        }
        if (in_array($ext, self::csv('image_types', 'jpg,tiff,jpeg,png,gif,bmp,svg,ico,swf,webp,avif'), true)) {
            return self::IMAGE;
        }
        if (in_array($ext, self::csv('text_types', 'txt,htm,html,xml,java,properties,sql,js,md,json,conf,ini'), true)) {
            return self::TEXT;
        }
        return self::UNKNOWN;
    }

    public static function objType(string $filename, bool $isDir): int
    {
        return $isDir ? self::FOLDER : self::fileType($filename);
    }
}
