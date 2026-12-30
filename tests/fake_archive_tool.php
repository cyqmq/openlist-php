<?php

declare(strict_types=1);

/**
 * Fake 7z/unrar CLI used by tests/archive_external_smoke.php.
 *
 * Archive fixture is JSON: {"password":"", "entries":[{"path":"a.txt","dir":false,"mtime":1700000000,"content_b64":"..."}]}.
 * Mode is selected by FAKE_ARCHIVE_MODE=7z|unrar (set by generated wrapper scripts).
 */

$mode = getenv('FAKE_ARCHIVE_MODE') ?: '7z';
$args = array_slice($argv, 1);
$log = getenv('FAKE_ARCHIVE_LOG');
if (is_string($log) && $log !== '') {
    @file_put_contents($log, $mode . ' ' . implode(' ', $args) . "\n", FILE_APPEND);
}
$action = $args[0] ?? '';
$password = '';
$positionals = [];
foreach ($args as $i => $a) {
    if ($i === 0) {
        continue;
    }
    if ($a === '--') {
        continue;
    }
    if (str_starts_with($a, '-p')) {
        $password = substr($a, 2);
        if ($password === '-') {
            $password = '';
        }
        continue;
    }
    if (str_starts_with($a, '-')) {
        continue;
    }
    $positionals[] = $a;
}
$archive = $positionals[0] ?? '';
$entry = $positionals[1] ?? '';

$raw = $archive !== '' && is_file($archive) ? (string) file_get_contents($archive) : '';
$data = $raw !== '' ? json_decode($raw, true) : null;
if (!is_array($data)) {
    fwrite(STDERR, "Can not open file as archive\n");
    exit(2);
}
$wantPass = (string) ($data['password'] ?? '');
if ($wantPass !== '' && $password !== $wantPass) {
    fwrite(STDERR, "Wrong password\n");
    exit(1);
}
$entries = is_array($data['entries'] ?? null) ? $data['entries'] : [];

$isList = in_array($action, ['l', 'lt'], true);
if ($isList) {
    if ($mode === 'unrar') {
        echo "UNRAR 6.00 freeware\nArchive: {$archive}\n\n";
        foreach ($entries as $e) {
            $p = (string) ($e['path'] ?? '');
            $dir = !empty($e['dir']);
            $content = base64_decode((string) ($e['content_b64'] ?? ''), true) ?: '';
            echo 'Name: ' . $p . "\n";
            echo 'Type: ' . ($dir ? 'Directory' : 'File') . "\n";
            echo 'Size: ' . ($dir ? 0 : strlen($content)) . "\n";
            echo 'mtime: ' . gmdate('Y-m-d H:i:s', (int) ($e['mtime'] ?? 0)) . "\n\n";
        }
    } else {
        echo 'Path = ' . $archive . "\nType = 7z\n----------\n";
        foreach ($entries as $e) {
            $p = (string) ($e['path'] ?? '');
            $dir = !empty($e['dir']);
            $content = base64_decode((string) ($e['content_b64'] ?? ''), true) ?: '';
            echo 'Path = ' . $p . "\n";
            echo 'Folder = ' . ($dir ? '+' : '-') . "\n";
            echo 'Size = ' . ($dir ? 0 : strlen($content)) . "\n";
            echo 'Modified = ' . gmdate('Y-m-d H:i:s', (int) ($e['mtime'] ?? 0)) . "\n\n";
        }
    }
    exit(0);
}

$isExtract = in_array($action, ['e', 'p'], true);
if ($isExtract) {
    foreach ($entries as $e) {
        if ((string) ($e['path'] ?? '') !== $entry) {
            continue;
        }
        if (!empty($e['dir'])) {
            fwrite(STDERR, "Cannot extract directory\n");
            exit(1);
        }
        echo base64_decode((string) ($e['content_b64'] ?? ''), true) ?: '';
        exit(0);
    }
    fwrite(STDERR, "No such file or directory: {$entry}\n");
    exit(1);
}
fwrite(STDERR, "Unsupported fake archive action: {$action}\n");
exit(2);
