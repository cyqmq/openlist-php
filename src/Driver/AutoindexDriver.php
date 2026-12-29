<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;

/**
 * Port of drivers/autoindex: crawls an HTML directory index using XPath.
 * Read-only (no upload support), matching upstream.
 */
final class AutoindexDriver extends AbstractDriver
{
    private string $baseUrl = '';
    private string $itemXPath = '';
    private string $nameXPath = '';
    private string $modifiedXPath = '';
    private string $sizeXPath = '';
    /** @var array<string,bool> */
    private array $ignores = [];
    private string $modifiedFormat = '';

    public static function info(): array
    {
        return self::metaInfo('AutoIndex');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $url = trim($this->addStr('url'));
        if ($url === '') {
            throw new \RuntimeException('url is required');
        }
        $hasScheme = str_contains($url, '://');
        $hasSuffix = str_ends_with($url, '/');
        if (!$hasScheme) {
            $url = 'https://' . $url;
        }
        if (!$hasSuffix) {
            $url .= '/';
        }
        $this->baseUrl = $url;
        $this->itemXPath = $this->addStr('item_xpath');
        $this->nameXPath = $this->addStr('name_xpath');
        $this->modifiedXPath = $this->addStr('modified_xpath');
        $this->sizeXPath = $this->addStr('size_xpath');
        $this->modifiedFormat = $this->addStr('modified_time_format', '02-Jan-2006 15:04');
        foreach (preg_split('/\r?\n/', $this->addStr('ignore_file_names', ".\n..\nParent Directory\nUp")) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $this->ignores[$line] = true;
            }
        }
        if ($this->itemXPath === '' || $this->nameXPath === '') {
            throw new \RuntimeException('item_xpath and name_xpath are required');
        }
    }

    private function rootUrl(): string
    {
        return $this->baseUrl;
    }

    private function resolveUrl(string $path): string
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }
        if ($path === '/' || $path === '') {
            return $this->baseUrl;
        }
        return $this->baseUrl . ltrim($path, '/');
    }

    private function rootObj(): Obj
    {
        $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
        $o->path = '/';
        $o->url = $this->baseUrl;
        $o->provider = 'AutoIndex';
        return $o;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean($dir);
        $url = $this->resolveUrl($dir);
        $res = Http::request('GET', $url, null, [], ['timeout' => 60]);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('failed to get url [' . $url . ']: status ' . $res['status']);
        }
        $html = $res['body'];
        if (trim($html) === '') {
            return [];
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        @$doc->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $xp = new \DOMXPath($doc);
        $items = @$xp->query($this->itemXPath);
        if ($items === false) {
            throw new \RuntimeException('invalid item xpath');
        }
        $out = [];
        foreach ($items as $node) {
            $nameFull = $this->evalString($xp, $this->nameXPath, $node);
            if ($nameFull === null) {
                continue;
            }
            $nameFull = trim($nameFull);
            $isDir = false;
            if (str_ends_with($nameFull, '/')) {
                $isDir = true;
                $nameFull = substr($nameFull, 0, -1);
            }
            $name = $nameFull;
            if (isset($this->ignores[$name])) {
                continue;
            }
            $size = 0;
            $exact = false;
            if ($this->sizeXPath !== '') {
                [$size, $exact] = $this->evalSize($xp, $this->sizeXPath, $node);
            }
            $modified = time();
            if ($this->modifiedXPath !== '') {
                $mt = $this->evalString($xp, $this->modifiedXPath, $node);
                if ($mt !== null) {
                    $ts = $this->parseTime(trim($mt), $this->modifiedFormat);
                    if ($ts !== null) {
                        $modified = $ts;
                    }
                }
            }
            $obj = new Obj();
            $obj->name = $name;
            $obj->isDir = $isDir;
            $obj->size = $size;
            $obj->modified = $modified;
            $obj->created = $modified;
            $obj->path = Path::join($dir === '/' ? '/' : $dir, $name);
            $obj->url = $url . $nameFull . ($isDir ? '/' : '');
            $obj->id = $exact ? '1' : '';
            $obj->provider = 'AutoIndex';
            $out[] = $obj;
        }
        return $out;
    }

    private function evalString(\DOMXPath $xp, string $expr, \DOMNode $ctx): ?string
    {
        $r = @$xp->evaluate($expr, $ctx);
        if ($r instanceof \DOMNodeList) {
            if ($r->length === 0) {
                return null;
            }
            $v = $r->item(0)?->nodeValue ?? '';
            return $v === '' ? null : $v;
        }
        if (is_string($r)) {
            return $r === '' ? null : $r;
        }
        if (is_float($r) || is_int($r)) {
            return (string) $r;
        }
        if (is_bool($r)) {
            return $r ? '1' : null;
        }
        return null;
    }

    /** @return array{0:int,1:bool} */
    private function evalSize(\DOMXPath $xp, string $expr, \DOMNode $ctx): array
    {
        $r = @$xp->evaluate($expr, $ctx);
        if (is_float($r) || is_int($r)) {
            return [(int) $r, false];
        }
        $s = $this->evalString($xp, $expr, $ctx);
        if ($s === null) {
            return [0, false];
        }
        $s = trim($s);
        if ($s === '-' || $s === '') {
            return [0, false];
        }
        return self::parseSizeString($s);
    }

    /** @return array{0:int,1:bool} */
    private static function parseSizeString(string $s): array
    {
        $pos = -1;
        for ($i = strlen($s) - 1; $i >= 0; $i--) {
            if ($s[$i] >= '0' && $s[$i] <= '9') {
                $pos = $i;
                break;
            }
        }
        if ($pos < 0) {
            $num = '';
            $unit = trim($s);
        } else {
            $num = trim(substr($s, 0, $pos + 1));
            $unit = trim(substr($s, $pos + 1));
        }
        static $units = [
            '' => 1, 'b' => 1, 'byte' => 1, 'bytes' => 1,
            'k' => 1024, 'kb' => 1024, 'kib' => 1024,
            'm' => 1048576, 'mb' => 1048576, 'mib' => 1048576,
            'g' => 1073741824, 'gb' => 1073741824, 'gib' => 1073741824,
            't' => 1099511627776, 'tb' => 1099511627776, 'tib' => 1099511627776,
            'p' => 1125899906842624, 'pb' => 1125899906842624, 'pib' => 1125899906842624,
        ];
        $u = strtolower($unit);
        $hasUnit = array_key_exists($u, $units);
        $mul = $hasUnit ? $units[$u] : 1;
        $exact = $hasUnit && $mul === 1;
        if (!$hasUnit) {
            $mul = 1;
        }
        if (preg_match('/^[+-]?\d+$/', $num)) {
            return [(int) $num * $mul, $exact];
        }
        if (is_numeric($num)) {
            return [(int) ((float) $num * $mul), false];
        }
        return [0, false];
    }

    private function parseTime(string $s, string $goFormat): ?int
    {
        $fmt = self::goToPhpDateFormat($goFormat);
        $dt = \DateTime::createFromFormat('!' . $fmt, $s, new \DateTimeZone('UTC'));
        if ($dt === false) {
            $ts = strtotime($s);
            return $ts === false ? null : $ts;
        }
        return $dt->getTimestamp();
    }

    private static function goToPhpDateFormat(string $layout): string
    {
        $tokens = [
            'Monday' => 'l', 'January' => 'F', '2006' => 'Y', 'Mon' => 'D', 'Jan' => 'M',
            'MST' => 'T', '-07:00' => 'P', '-0700' => 'O', '15' => 'H', '01' => 'm',
            '02' => 'd', '03' => 'h', '04' => 'i', '05' => 's', '06' => 'y',
            'PM' => 'A', 'pm' => 'a', '1' => 'n', '2' => 'j', '3' => 'g', '4' => 'G',
        ];
        $out = '';
        $i = 0;
        $len = strlen($layout);
        while ($i < $len) {
            $matched = false;
            foreach ($tokens as $tok => $php) {
                $tok = (string) $tok;
                $tl = strlen($tok);
                if (substr_compare($layout, $tok, $i, $tl) === 0) {
                    $out .= $php;
                    $i += $tl;
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $ch = $layout[$i];
                if (ctype_alpha($ch)) {
                    $out .= '\\' . $ch;
                } else {
                    $out .= $ch;
                }
                $i++;
            }
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean($path);
        if ($path === '/') {
            return $this->rootObj();
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        foreach ($this->list($parent) as $obj) {
            if ($obj->name === $name) {
                return $obj;
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        if ($file->isDir) {
            throw new \RuntimeException('not a file');
        }
        $url = $file->url !== '' ? $file->url : $this->resolveUrl($path);
        if ($file->id === '1' || !empty($args['redirect'])) {
            return ['kind' => 'remote', 'url' => $url, 'headers' => [], 'contentLength' => $file->id === '1' ? $file->size : 0];
        }
        $res = Http::request('HEAD', $url, null, [], ['follow' => false, 'timeout' => 30]);
        $cl = isset($res['headers']['content-length']) ? (int) $res['headers']['content-length'] : 0;
        return ['kind' => 'remote', 'url' => $url, 'headers' => [], 'contentLength' => $cl];
    }
}
