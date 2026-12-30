<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * External CLI adapter for RAR / 7z archives (pure PHP has no built-in readers).
 *
 * Tools are discovered from OPENLIST_7Z / OPENLIST_UNRAR (explicit path) or
 * from PATH: 7z, 7zz, 7za and unrar. RAR prefers unrar and falls back to a
 * 7-Zip build with RAR support; 7z requires 7z/7zz/7za.
 *
 * Listing formats:
 *   7z l -slt [-pPASS] -- archive
 *   unrar lt [-pPASS|-p-] archive
 * Extraction:
 *   7z e -so [-pPASS] -- archive entry
 *   unrar p -inul [-pPASS|-p-] archive entry
 */
final class ExternalArchive
{
    public static function find7z(): ?string
    {
        return self::findTool('OPENLIST_7Z', ['7z', '7zz', '7za', '7z.exe', '7zz.exe', '7za.exe']);
    }

    public static function findUnrar(): ?string
    {
        return self::findTool('OPENLIST_UNRAR', ['unrar', 'unrar.exe', 'rar', 'rar.exe']);
    }

    public static function available(string $kind): bool
    {
        if ($kind === 'rar') {
            return self::findUnrar() !== null || self::find7z() !== null;
        }
        return $kind === '7z' && self::find7z() !== null;
    }

    private static function findTool(string $envName, array $names): ?string
    {
        $env = getenv($envName);
        if ($env !== false && trim($env) !== '') {
            $p = trim(trim($env), '"');
            return is_file($p) ? $p : null;
        }
        $pathEnv = getenv('PATH');
        if ($pathEnv === false || $pathEnv === '') {
            $pathEnv = (string) ($_SERVER['PATH'] ?? '');
        }
        $dirs = array_filter(explode(PATH_SEPARATOR, $pathEnv), static fn (string $d): bool => $d !== '');
        $isWin = DIRECTORY_SEPARATOR === '\\';
        $candidates = [];
        foreach ($names as $name) {
            $candidates[] = $name;
            if ($isWin && !str_contains(strtolower($name), '.exe') && !str_contains(strtolower($name), '.bat') && !str_contains(strtolower($name), '.cmd')) {
                $candidates[] = $name . '.exe';
                $candidates[] = $name . '.bat';
                $candidates[] = $name . '.cmd';
            }
        }
        foreach ($dirs as $dir) {
            foreach (array_unique($candidates) as $name) {
                $candidate = rtrim($dir, "/\\") . DIRECTORY_SEPARATOR . $name;
                if (!is_file($candidate)) {
                    continue;
                }
                if ($isWin || is_executable($candidate)) {
                    return $candidate;
                }
            }
        }
        return null;
    }

    /**
     * @return array<int,array{path:string,size:int,modified:int,is_dir:bool,index:int}>
     */
    public static function listEntries(string $kind, string $local, string $pass = ''): array
    {
        if ($kind === 'rar') {
            $unrar = self::findUnrar();
            if ($unrar !== null) {
                $cmd = [$unrar, 'lt'];
                $cmd[] = $pass !== '' ? '-p' . $pass : '-p-';
                $cmd[] = $local;
                $res = self::run($cmd);
                if ($res['code'] !== 0 || self::looksLikePasswordError($res['out'] . "\n" . $res['err'])) {
                    throw self::failure('rar list', $res);
                }
                return self::parseUnrarList($res['out']);
            }
        }
        $seven = self::find7z();
        if ($seven !== null) {
            $cmd = [$seven, 'l', '-slt'];
            if ($pass !== '') {
                $cmd[] = '-p' . $pass;
            }
            $cmd[] = '--';
            $cmd[] = $local;
            $res = self::run($cmd);
            if ($res['code'] !== 0 || self::looksLikePasswordError($res['out'] . "\n" . $res['err'])) {
                throw self::failure($kind . ' list', $res);
            }
            return self::parse7zList($res['out']);
        }
        throw self::missingTool($kind);
    }

    public static function extractEntry(string $kind, string $local, string $entry, string $pass = ''): string
    {
        if ($kind === 'rar') {
            $unrar = self::findUnrar();
            if ($unrar !== null) {
                $cmd = [$unrar, 'p', '-inul'];
                $cmd[] = $pass !== '' ? '-p' . $pass : '-p-';
                $cmd[] = $local;
                $cmd[] = $entry;
                $res = self::run($cmd);
                if ($res['code'] !== 0 || self::looksLikePasswordError($res['out'] . "\n" . $res['err'])) {
                    throw self::failure('rar extract', $res);
                }
                return $res['out'];
            }
        }
        $seven = self::find7z();
        if ($seven !== null) {
            $cmd = [$seven, 'e', '-so'];
            if ($pass !== '') {
                $cmd[] = '-p' . $pass;
            }
            $cmd[] = '--';
            $cmd[] = $local;
            $cmd[] = $entry;
            $res = self::run($cmd);
            if ($res['code'] !== 0 || self::looksLikePasswordError($res['out'] . "\n" . $res['err'])) {
                throw self::failure($kind . ' extract', $res);
            }
            return $res['out'];
        }
        throw self::missingTool($kind);
    }

    /** @return array{code:int,out:string,err:string} */
    private static function run(array $cmd): array
    {
        if (!function_exists('proc_open')) {
            throw new \RuntimeException('external archive tools require proc_open() to be enabled');
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (in_array('proc_open', $disabled, true)) {
            throw new \RuntimeException('external archive tools require proc_open() to be enabled');
        }
        $outFile = tempnam(sys_get_temp_dir(), 'olphp_arch_out_');
        $errFile = tempnam(sys_get_temp_dir(), 'olphp_arch_err_');
        if ($outFile === false || $errFile === false) {
            throw new \RuntimeException('failed to create temporary files for archive tool');
        }
        $desc = [
            0 => ['pipe', 'r'],
            1 => ['file', $outFile, 'w'],
            2 => ['file', $errFile, 'w'],
        ];
        $proc = @proc_open($cmd, $desc, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            @unlink($outFile);
            @unlink($errFile);
            throw new \RuntimeException('failed to start external archive tool');
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        $code = proc_close($proc);
        $out = (string) @file_get_contents($outFile);
        $err = (string) @file_get_contents($errFile);
        @unlink($outFile);
        @unlink($errFile);
        return ['code' => $code, 'out' => $out, 'err' => $err];
    }

    private static function missingTool(string $kind): \RuntimeException
    {
        if ($kind === 'rar') {
            return new \RuntimeException('rar support requires unrar or 7z (7zz/7za); install it or set OPENLIST_UNRAR/OPENLIST_7Z');
        }
        return new \RuntimeException('7z support requires 7z/7zz/7za; install it or set OPENLIST_7Z');
    }

    /** @param array{code:int,out:string,err:string} $res */
    private static function failure(string $stage, array $res): \RuntimeException
    {
        $combined = $res['out'] . "\n" . $res['err'];
        if (self::looksLikePasswordError($combined)) {
            return new \RuntimeException('wrong archive password');
        }
        $detail = trim($res['err'] !== '' ? $res['err'] : $res['out']);
        if (strlen($detail) > 300) {
            $detail = substr($detail, 0, 300);
        }
        return new \RuntimeException($stage . ' failed' . ($detail !== '' ? ': ' . $detail : ''));
    }

    private static function looksLikePasswordError(string $text): bool
    {
        $t = strtolower($text);
        foreach (['wrong password', 'password is incorrect', 'can not open encrypted', 'cannot open encrypted', 'data error in encrypted', 'enter password'] as $needle) {
            if (str_contains($t, $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<int,array{path:string,size:int,modified:int,is_dir:bool,index:int}>
     */
    private static function parse7zList(string $out): array
    {
        $entries = [];
        $in = false;
        $cur = [];
        $flush = static function () use (&$cur, &$entries): void {
            if ($cur === []) {
                return;
            }
            $raw = (string) ($cur['path'] ?? '');
            if ($raw !== '') {
                $rawNorm = str_replace('\\', '/', $raw);
                $trailing = str_ends_with($rawNorm, '/');
                [$path, $ok] = self::cleanPath($rawNorm);
                if ($ok && $path !== '') {
                    $attr = strtoupper((string) ($cur['attributes'] ?? ''));
                    $folder = (string) ($cur['folder'] ?? '');
                    $type = strtolower((string) ($cur['type'] ?? ''));
                    $isDir = $trailing || $folder === '+' || str_starts_with($attr, 'D') || str_contains($type, 'dir');
                    $entries[] = [
                        'path' => $path,
                        'size' => $isDir ? 0 : max(0, (int) ($cur['size'] ?? 0)),
                        'modified' => isset($cur['modified']) ? (int) (@strtotime((string) $cur['modified']) ?: 0) : (isset($cur['ctime']) ? (int) (@strtotime((string) $cur['ctime']) ?: 0) : 0),
                        'is_dir' => $isDir,
                        'index' => count($entries),
                    ];
                }
            }
            $cur = [];
        };
        foreach (preg_split('/\r?\n/', $out) ?: [] as $line) {
            if (!$in) {
                if (preg_match('/^-{3,}$/', trim($line))) {
                    $in = true;
                }
                continue;
            }
            if (trim($line) === '') {
                $flush();
                continue;
            }
            $pos = strpos($line, ' = ');
            if ($pos === false) {
                continue;
            }
            $key = strtolower(trim(substr($line, 0, $pos)));
            $val = trim(substr($line, $pos + 3));
            $cur[$key] = $val;
        }
        $flush();
        return $entries;
    }

    /**
     * @return array<int,array{path:string,size:int,modified:int,is_dir:bool,index:int}>
     */
    private static function parseUnrarList(string $out): array
    {
        $entries = [];
        $cur = [];
        $flush = static function () use (&$cur, &$entries): void {
            if ($cur === []) {
                return;
            }
            $raw = (string) ($cur['name'] ?? '');
            if ($raw !== '') {
                $rawNorm = str_replace('\\', '/', $raw);
                $trailing = str_ends_with($rawNorm, '/');
                [$path, $ok] = self::cleanPath($rawNorm);
                if ($ok && $path !== '') {
                    $type = strtolower((string) ($cur['type'] ?? ''));
                    $isDir = $trailing || str_contains($type, 'dir');
                    $entries[] = [
                        'path' => $path,
                        'size' => $isDir ? 0 : max(0, (int) ($cur['size'] ?? 0)),
                        'modified' => isset($cur['mtime']) ? (int) (@strtotime((string) $cur['mtime']) ?: 0) : 0,
                        'is_dir' => $isDir,
                        'index' => count($entries),
                    ];
                }
            }
            $cur = [];
        };
        foreach (preg_split('/\r?\n/', $out) ?: [] as $line) {
            if (trim($line) === '') {
                $flush();
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $key = strtolower(trim(substr($line, 0, $pos)));
            $val = trim(substr($line, $pos + 1));
            if (in_array($key, ['name', 'type', 'size', 'mtime', 'packed size', 'attributes'], true)) {
                $cur[$key] = $val;
            }
        }
        $flush();
        return $entries;
    }

    /** @return array{0:string,1:bool} cleaned path and whether it is safe */
    private static function cleanPath(string $raw): array
    {
        $segments = [];
        foreach (explode('/', $raw) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                return ['', false];
            }
            $segments[] = $seg;
        }
        return [implode('/', $segments), true];
    }
}
