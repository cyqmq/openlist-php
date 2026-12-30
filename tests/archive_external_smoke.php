<?php

declare(strict_types=1);

/**
 * RAR / 7z external tool adapter + ArchiveService integration tests.
 * Uses generated fake 7z/unrar wrapper scripts (no real 7z/unrar required).
 *
 * Usage: php tests/archive_external_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Fs\ArchiveService;
use OpenList\Support\ExternalArchive;

$passed = 0;
$failed = 0;
function aeck(bool $cond, string $label, mixed $debug = null): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS  $label\n";
    } else {
        $failed++;
        echo "  FAIL  $label\n";
        if ($debug !== null) {
            echo '        ' . (is_string($debug) ? $debug : json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n";
        }
    }
}

function aerm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? aerm($p) : @unlink($p);
    }
    @rmdir($dir);
}

function makeWrapper(string $mode, string $path, string $root): void
{
    $php = PHP_BINARY;
    $ini = php_ini_loaded_file();
    $script = $root . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'fake_archive_tool.php';
    if (DIRECTORY_SEPARATOR === '\\') {
        $lines = ['@echo off', 'set "FAKE_ARCHIVE_MODE=' . $mode . '"'];
        $cmd = '"' . $php . '"';
        if (is_string($ini) && $ini !== '') {
            $cmd .= ' -c "' . $ini . '"';
        }
        $cmd .= ' "' . $script . '" %*';
        $lines[] = $cmd;
        file_put_contents($path, implode("\r\n", $lines) . "\r\n");
    } else {
        $cmd = 'export FAKE_ARCHIVE_MODE=' . escapeshellarg($mode) . "\n";
        $cmd .= 'exec ' . escapeshellarg($php);
        if (is_string($ini) && $ini !== '') {
            $cmd .= ' -c ' . escapeshellarg($ini);
        }
        $cmd .= ' ' . escapeshellarg($script) . ' "$@"' . "\n";
        file_put_contents($path, "#!/bin/sh\n" . $cmd);
        @chmod($path, 0755);
    }
}

function makeArc(string $path, array $entries, string $password = ''): void
{
    $out = [];
    foreach ($entries as [$p, $dir, $mtime, $content]) {
        $out[] = ['path' => $p, 'dir' => $dir, 'mtime' => $mtime, 'content_b64' => base64_encode($content)];
    }
    file_put_contents($path, json_encode(['password' => $password, 'entries' => $out], JSON_UNESCAPED_SLASHES));
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-arcext-' . bin2hex(random_bytes(4));
mkdir($tmp, 0777, true);
$data = $tmp . '/data';
$fx = $tmp . '/fixture';
mkdir($data, 0777, true);
mkdir($fx, 0777, true);
$fake7z = $tmp . (DIRECTORY_SEPARATOR === '\\' ? '\\fake7z.bat' : '/fake7z.sh');
$fakeUnrar = $tmp . (DIRECTORY_SEPARATOR === '\\' ? '\\fakeunrar.bat' : '/fakeunrar.sh');
makeWrapper('7z', $fake7z, $root);
makeWrapper('unrar', $fakeUnrar, $root);
$logFile = $tmp . '/tool.log';

$stamp = strtotime('2024-01-02 03:04:05 UTC');
$entries = [
    ['docs', true, $stamp, ''],
    ['docs/hello.txt', false, $stamp, 'hello from external archive'],
    ['docs/deep/nested.txt', false, $stamp + 100, 'nested payload'],
    ['root.txt', false, $stamp, 'root payload'],
];
makeArc($fx . '/sample.7z', $entries);
makeArc($fx . '/sample.rar', $entries);
makeArc($fx . '/locked.7z', [['secret.txt', false, $stamp, 'top secret body']], 's3cret');

putenv('OPENLIST_DATA=' . $data);
$_ENV['OPENLIST_DATA'] = $data;
$_SERVER['OPENLIST_DATA'] = $data;
putenv('OPENLIST_7Z=' . $fake7z);
putenv('OPENLIST_UNRAR=' . $fakeUnrar);
putenv('FAKE_ARCHIVE_LOG=' . $logFile);
foreach (['OPENLIST_7Z', 'OPENLIST_UNRAR', 'FAKE_ARCHIVE_LOG'] as $n) {
    $_ENV[$n] = (string) getenv($n);
    $_SERVER[$n] = (string) getenv($n);
}

try {
    aeck(in_array('rar', ArchiveService::EXTENSIONS, true) && in_array('7z', ArchiveService::EXTENSIONS, true), 'ArchiveService advertises rar and 7z extensions');
    aeck(ArchiveService::isArchiveName('movie.rar') && ArchiveService::isArchiveName('backup.7z') && ArchiveService::isArchiveName('a.TAR.GZ'), 'isArchiveName recognizes rar/7z and keeps zip/tar behavior');
    aeck(ExternalArchive::find7z() === $fake7z && ExternalArchive::findUnrar() === $fakeUnrar, 'OPENLIST_7Z / OPENLIST_UNRAR explicit paths are discovered', [ExternalArchive::find7z(), ExternalArchive::findUnrar()]);
    aeck(ExternalArchive::available('7z') && ExternalArchive::available('rar'), 'tool availability reports 7z and rar support');

    $app = App::boot($root);
    $id = $app->store->createStorage([
        'mount_path' => '/local', 'order' => 0, 'driver' => 'Local',
        'addition' => json_encode(['root_folder_path' => $fx]), 'status' => 'work', 'disabled' => false,
    ]);
    aeck($id > 0, 'temporary Local storage created for ArchiveService');
    $svc = new ArchiveService($app);

    // ---- 7z through fake 7z wrapper ----
    $meta = $svc->meta('/local/sample.7z');
    $tops = [];
    foreach ($meta['content'] as $c) {
        $tops[$c['name']] = $c;
    }
    $docChildren = $tops['docs']['children'] ?? [];
    $docNames = array_column($docChildren, 'name');
    aeck(($meta['total'] ?? 0) === 4, '7z meta reports all entries', $meta);
    aeck(isset($tops['docs'], $tops['root.txt']) && ($tops['docs']['is_dir'] ?? false) === true && ($tops['root.txt']['is_dir'] ?? false) === false, '7z meta builds top-level tree', array_keys($tops));
    aeck(in_array('hello.txt', $docNames, true) && in_array('deep', $docNames, true), '7z meta builds nested tree from paths without explicit dir entry');
    aeck(($tops['root.txt']['size'] ?? -1) === strlen('root payload'), '7z meta reports entry size');
    $ex = $svc->extractFile('/local/sample.7z', 'docs/hello.txt');
    aeck(($ex[0] ?? '') === 'hello from external archive' && ($ex[1] ?? '') === 'hello.txt', '7z extractFile streams requested inner file', $ex);
    $deep = $svc->extractFile('/local/sample.7z', 'docs/deep/nested.txt');
    aeck(($deep[0] ?? '') === 'nested payload', '7z extractFile handles nested inner path');
    $missing = false;
    try {
        $svc->extractFile('/local/sample.7z', 'nope.txt');
    } catch (\Throwable $e) {
        $missing = str_contains($e->getMessage(), 'object not found');
    }
    aeck($missing, '7z extractFile rejects missing inner path');

    // Password protected archive: list/extract validation and correct password.
    $badPass = null;
    try {
        $svc->meta('/local/locked.7z');
    } catch (\Throwable $e) {
        $badPass = $e->getMessage();
    }
    aeck($badPass !== null && stripos($badPass, 'password') !== false, 'password-protected 7z without password reports archive password error', $badPass);
    $lockedMeta = $svc->meta('/local/locked.7z', 's3cret');
    aeck(($lockedMeta['content'][0]['name'] ?? '') === 'secret.txt', 'password-protected 7z opens with archive_pass');
    $locked = $svc->extractFile('/local/locked.7z', 'secret.txt', 's3cret');
    aeck(($locked[0] ?? '') === 'top secret body', 'password-protected 7z extracts inner file with archive_pass');

    // Wrong password with supplied pass also reports password error.
    $wrong = null;
    try {
        $svc->meta('/local/locked.7z', 'wrong');
    } catch (\Throwable $e) {
        $wrong = $e->getMessage();
    }
    aeck($wrong !== null && stripos($wrong, 'password') !== false, 'wrong archive_pass on 7z is reported as password error', $wrong);

    // ---- RAR prefers unrar ----
    $logBefore = is_file($logFile) ? (string) file_get_contents($logFile) : '';
    $rarMeta = $svc->meta('/local/sample.rar');
    $rarEx = $svc->extractFile('/local/sample.rar', 'root.txt');
    $logAfter = is_file($logFile) ? (string) file_get_contents($logFile) : '';
    $logDelta = substr($logAfter, strlen($logBefore));
    aeck(($rarMeta['total'] ?? 0) === 4 && ($rarEx[0] ?? '') === 'root payload', 'rar meta/extract works through unrar adapter');
    aeck(str_contains($logDelta, 'unrar lt') && str_contains($logDelta, 'unrar p') && !str_contains($logDelta, '7z l'), 'rar uses unrar when both unrar and 7z are available', $logDelta);

    // RAR falls back to 7z when unrar is unavailable.
    $missingUnrar = $tmp . '/does-not-exist-unrar';
    putenv('OPENLIST_UNRAR=' . $missingUnrar);
    $logBefore2 = is_file($logFile) ? (string) file_get_contents($logFile) : '';
    $rarFallback = $svc->extractFile('/local/sample.rar', 'docs/hello.txt');
    $logAfter2 = is_file($logFile) ? (string) file_get_contents($logFile) : '';
    $logDelta2 = substr($logAfter2, strlen($logBefore2));
    aeck(($rarFallback[0] ?? '') === 'hello from external archive' && str_contains($logDelta2, '7z e'), 'rar falls back to 7z extraction when unrar is not installed', $logDelta2);
    putenv('OPENLIST_UNRAR=' . $fakeUnrar);

    // ---- Decompress to VFS through external adapter ----
    $svc->decompress('/local/sample.7z', '/local/out7z', '', true, false, '');
    aeck(@file_get_contents($fx . '/out7z/sample/docs/hello.txt') === 'hello from external archive'
        && @file_get_contents($fx . '/out7z/sample/docs/deep/nested.txt') === 'nested payload'
        && @file_get_contents($fx . '/out7z/sample/root.txt') === 'root payload', '7z decompress(put_into_new_dir) writes full tree to VFS target');
    $svc->decompress('/local/sample.rar', '/local/outrar', 'docs', false, false, '');
    aeck(@file_get_contents($fx . '/outrar/hello.txt') === 'hello from external archive'
        && @file_get_contents($fx . '/outrar/deep/nested.txt') === 'nested payload'
        && !is_file($fx . '/outrar/root.txt'), 'rar decompress(inner_path=docs) extracts only selected subtree');

    // ---- Missing tools produce actionable errors ----
    $missing7z = $tmp . '/does-not-exist-7z';
    putenv('OPENLIST_7Z=' . $missing7z);
    putenv('OPENLIST_UNRAR=' . $missingUnrar);
    aeck(!ExternalArchive::available('7z') && !ExternalArchive::available('rar'), 'invalid tool paths report unavailable');
    $err7z = '';
    try {
        $svc->meta('/local/sample.7z');
    } catch (\Throwable $e) {
        $err7z = $e->getMessage();
    }
    $errRar = '';
    try {
        $svc->meta('/local/sample.rar');
    } catch (\Throwable $e) {
        $errRar = $e->getMessage();
    }
    aeck(str_contains($err7z, '7z support requires 7z/7zz/7za'), 'missing 7z tool reports actionable error', $err7z);
    aeck(str_contains($errRar, 'rar support requires unrar or 7z'), 'missing rar tools report actionable error', $errRar);

    // External parser edge: malformed listing / unsafe paths are ignored.
    $rails = new ReflectionMethod(ExternalArchive::class, 'parse7zList');
    $rails->setAccessible(true);
    $parsed = $rails->invoke(null, "Path = arc.7z\nType = 7z\n----------\nPath = ../evil.txt\nFolder = -\nSize = 1\n\nPath = safe/file.txt\nFolder = -\nSize = 3\nModified = 2024-01-02 03:04:05\n\n");
    aeck(count($parsed) === 1 && ($parsed[0]['path'] ?? '') === 'safe/file.txt' && ($parsed[0]['size'] ?? 0) === 3, '7z listing parser skips parent-traversal paths and header block', $parsed);
    aeck(($parsed[0]['modified'] ?? 0) > 0, '7z listing parser converts Modified timestamp');
} finally {
    foreach (['OPENLIST_7Z', 'OPENLIST_UNRAR', 'FAKE_ARCHIVE_LOG'] as $n) {
        putenv($n);
        unset($_ENV[$n], $_SERVER[$n]);
    }
    aerm($tmp);
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
