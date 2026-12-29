<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Shared helpers for the 123Pan cookie/web API drivers (123Pan, 123PanShare):
 * web API URL signing, Go-style query encoding, object conversion and the
 * download-link unwrapping flow.
 */
final class Pan123Support
{
    /** @return array{0:string,1:string} */
    public static function signPath(string $path, string $os, string $version): array
    {
        $table = ['a', 'd', 'e', 'f', 'g', 'h', 'l', 'm', 'y', 'i', 'j', 'n', 'o', 'p', 'k', 'q', 'r', 's', 't', 'u', 'b', 'c', 'v', 'w', 's', 'z'];
        $random = (string) (int) round(1e7 * (mt_rand() / mt_getrandmax()));
        $dt = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai'));
        $timestamp = (string) $dt->getTimestamp();
        $nowStr = $dt->format('YmdHi');
        $mapped = '';
        $len = strlen($nowStr);
        for ($i = 0; $i < $len; $i++) {
            $digit = ord($nowStr[$i]) - 48;
            $mapped .= $table[$digit] ?? '';
        }
        $timeSign = (string) crc32($mapped);
        $data = implode('|', [$timestamp, $random, $path, $os, $version, $timeSign]);
        $dataSign = (string) crc32($data);
        return [$timeSign, $timestamp . '-' . $random . '-' . $dataSign];
    }

    /**
     * Encode query parameters like Go's url.Values.Encode(): keys sorted,
     * values sorted per key, application/x-www-form-urlencoded escaping.
     *
     * @param array<string,mixed> $query
     * @param array<string,string> $extra additional pairs appended to the query
     */
    public static function buildQuery(array $query, array $extra = []): string
    {
        $pairs = [];
        $add = static function (string $k, string $v) use (&$pairs): void {
            $pairs[] = [$k, $v];
        };
        ksort($query, SORT_STRING);
        foreach ($query as $k => $v) {
            $key = (string) $k;
            if (is_array($v)) {
                $vals = array_map('strval', $v);
                sort($vals, SORT_STRING);
                foreach ($vals as $item) {
                    $add($key, $item);
                }
            } elseif ($v !== null) {
                $add($key, is_bool($v) ? ($v ? 'true' : 'false') : (string) $v);
            }
        }
        foreach ($extra as $k => $v) {
            $add((string) $k, (string) $v);
        }
        usort($pairs, static function (array $a, array $b): int {
            $c = strcmp($a[0], $b[0]);
            if ($c !== 0) {
                return $c;
            }
            return strcmp($a[1], $b[1]);
        });
        $parts = [];
        foreach ($pairs as [$k, $v]) {
            $parts[] = urlencode($k) . '=' . urlencode($v);
        }
        return implode('&', $parts);
    }

    public static function signedApiUrl(string $rawUrl, string $platform = 'web', string $version = '3'): string
    {
        $parts = parse_url($rawUrl);
        $path = (string) ($parts['path'] ?? '/');
        $query = [];
        if (isset($parts['query']) && $parts['query'] !== '') {
            foreach (explode('&', $parts['query']) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $kv = explode('=', $pair, 2);
                $k = urldecode($kv[0]);
                $v = isset($kv[1]) ? urldecode($kv[1]) : '';
                if (isset($query[$k])) {
                    $query[$k] = is_array($query[$k]) ? $query[$k] : [$query[$k]];
                    $query[$k][] = $v;
                } else {
                    $query[$k] = $v;
                }
            }
        }
        [$signKey, $signVal] = self::signPath($path, $platform, $version);
        $signKey = (string) $signKey;
        if (isset($query[$signKey])) {
            $query[$signKey] = is_array($query[$signKey]) ? $query[$signKey] : [$query[$signKey]];
            $query[$signKey][] = $signVal;
        } else {
            $query[$signKey] = $signVal;
        }
        $base = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path;
        $qs = self::buildQuery($query);
        if ($qs !== '') {
            $base .= '?' . $qs;
        }
        return $base;
    }

    /**
     * Convert a 123Pan File JSON array into an Obj.
     *
     * @param array<string,mixed> $f
     */
    public static function fileToObj(array $f, string $internalPath): Obj
    {
        $obj = new Obj();
        $obj->id = isset($f['FileId']) ? (string) $f['FileId'] : '';
        $obj->name = (string) ($f['FileName'] ?? '');
        $obj->size = (int) ($f['Size'] ?? 0);
        $obj->isDir = (int) ($f['Type'] ?? 0) === 1;
        $modified = Util::parseTime($f['UpdateAt'] ?? null);
        $obj->modified = $modified;
        $obj->created = $modified;
        $etag = (string) ($f['Etag'] ?? '');
        if ($etag !== '') {
            $obj->hashInfo['md5'] = $etag;
        }
        $obj->thumb = self::thumb((string) ($f['DownloadUrl'] ?? ''), $obj->name);
        $obj->path = $internalPath;
        $obj->provider = '123Pan';
        return $obj;
    }

    public static function thumb(string $downloadUrl, string $fileName): string
    {
        if ($downloadUrl === '') {
            return '';
        }
        $parts = parse_url($downloadUrl);
        if ($parts === false) {
            return '';
        }
        $path = (string) ($parts['path'] ?? '');
        if (str_ends_with($path, '_24_24')) {
            $path = substr($path, 0, -6) . '_70_70';
        } else {
            $path = $path . '_70_70';
        }
        $query = [];
        if (isset($parts['query']) && $parts['query'] !== '') {
            foreach (explode('&', $parts['query']) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $kv = explode('=', $pair, 2);
                $query[urldecode($kv[0])] = isset($kv[1]) ? urldecode($kv[1]) : '';
            }
        }
        $query['w'] = '70';
        $query['h'] = '70';
        if (!isset($query['type'])) {
            $base = Path::base($fileName);
            $query['type'] = str_starts_with($base, '.') ? substr($base, 1) : $base;
        }
        if (!isset($query['trade_key'])) {
            $query['trade_key'] = '123pan-thumbnail';
        }
        $out = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path
            . '?' . self::buildQuery($query);
        return $out;
    }

    /**
     * Port of the Link() resolution shared by 123Pan and 123PanShare:
     * unwrap ?params=<base64 url>, probe without redirects and follow a 302
     * location or JSON data.redirect_url. Returns the final remote link.
     *
     * @return array{kind:string,url:string,headers:array<string,string>,contentLength?:int}
     */
    public static function resolveDownloadLink(string $downloadUrl, int $contentLength = 0): array
    {
        $ou = parse_url($downloadUrl);
        if ($ou === false) {
            throw new \RuntimeException('invalid download url');
        }
        $u = $downloadUrl;
        $query = [];
        if (isset($ou['query']) && $ou['query'] !== '') {
            foreach (explode('&', $ou['query']) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $kv = explode('=', $pair, 2);
                $query[urldecode($kv[0])] = isset($kv[1]) ? urldecode($kv[1]) : '';
            }
        }
        $params = $query['params'] ?? '';
        if ($params !== '') {
            $decoded = base64_decode($params, true);
            if ($decoded !== false) {
                $parsed = parse_url($decoded);
                if ($parsed !== false) {
                    $u = $decoded;
                }
            }
        }
        $res = \OpenList\Support\Http::request('GET', $u, null, [
            'Referer' => 'https://yun.123pan.com/',
        ], ['follow' => false, 'timeout' => 30]);
        $finalUrl = $u;
        if ($res['status'] === 302) {
            $loc = $res['headers']['location'] ?? '';
            if ($loc !== '') {
                $finalUrl = $loc;
            }
        } elseif ($res['status'] < 300) {
            $json = $res['json'];
            if (is_array($json)) {
                $redirect = (string) ($json['data']['redirect_url'] ?? $json['redirect_url'] ?? '');
                if ($redirect !== '') {
                    $finalUrl = $redirect;
                }
            }
        }
        $host = ($ou['scheme'] ?? 'https') . '://' . ($ou['host'] ?? '') . '/';
        $link = [
            'kind' => 'remote',
            'url' => $finalUrl,
            'headers' => ['Referer' => $host],
        ];
        if ($contentLength > 0) {
            $link['contentLength'] = $contentLength;
        }
        return $link;
    }
}
