<?php

declare(strict_types=1);

/**
 * Unit test for UploadCheckpoint (file-backed upload init/resume state).
 * Usage: php tests/upload_checkpoint_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\Support\UploadCheckpoint;

$passed = 0;
$failed = 0;
function ucck(bool $cond, string $label, mixed $debug = null): void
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

function ucrm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? ucrm($p) : @unlink($p);
    }
    @rmdir($dir);
}

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-uploadcp-' . bin2hex(random_bytes(4));
mkdir($tmp, 0777, true);

try {
    $cp = new UploadCheckpoint('115open|1|/dst|file.bin|33|ABC|DEF', 86400, $tmp);
    ucck($cp->load() === null, 'missing checkpoint loads as null');
    $path = $cp->path();
    ucck(is_file($path) === false, 'checkpoint path absent before save');
    $cp->save(['bucket' => 'test-bucket', 'object' => 'upload/abc/file.bin', 'callback' => '{"x":1}', 'callback_var' => '']);
    ucck(is_file($path), 'save creates checkpoint file');
    ucck(str_replace('\\', '/', $path) === str_replace('\\', '/', $tmp . '/cache/upload_checkpoint/' . hash('sha256', '115open|1|/dst|file.bin|33|ABC|DEF') . '.json'), 'checkpoint path is cache/upload_checkpoint/<sha256(key)>.json', $path);
    $loaded = $cp->load();
    ucck(is_array($loaded)
        && ($loaded['bucket'] ?? '') === 'test-bucket'
        && ($loaded['object'] ?? '') === 'upload/abc/file.bin'
        && ($loaded['callback'] ?? '') === '{"x":1}'
        && is_int($loaded['created_at'] ?? null), 'saved payload round-trips with created_at timestamp', $loaded);

    $cp2 = new UploadCheckpoint('other-key', 86400, $tmp);
    ucck($cp2->load() === null && $cp2->path() !== $path, 'different key uses an isolated checkpoint');
    $cp2->save(['bucket' => 'other', 'object' => 'other/object']);
    $again = $cp->load();
    ucck(($again['bucket'] ?? '') === 'test-bucket', 'saving another key does not overwrite first checkpoint');

    // Simulate an expired checkpoint by rewriting created_at in place.
    $raw = json_decode((string) file_get_contents($path), true);
    $raw['created_at'] = time() - 120;
    file_put_contents($path, json_encode($raw));
    $cpt = new UploadCheckpoint('115open|1|/dst|file.bin|33|ABC|DEF', 60, $tmp);
    ucck($cpt->load() === null && !is_file($path), 'expired checkpoint returns null and is removed', $raw);

    // Malformed JSON is removed and treated as absent.
    file_put_contents($cp2->path(), '{not-json');
    ucck($cp2->load() === null && !is_file($cp2->path()), 'malformed checkpoint is deleted safely');

    $cp->save(['bucket' => 'b', 'object' => 'o']);
    $cp->delete();
    ucck(!is_file($path) && $cp->load() === null, 'delete removes checkpoint');
    $cp->delete();
    ucck(true, 'delete on missing checkpoint is a safe no-op');

    // Non-expired boundary still loads.
    $cpb = new UploadCheckpoint('boundary', 3600, $tmp);
    $cpb->save(['bucket' => 'b', 'object' => 'o']);
    $rawB = json_decode((string) file_get_contents($cpb->path()), true);
    $rawB['created_at'] = time() - 3500;
    file_put_contents($cpb->path(), json_encode($rawB));
    ucck(($cpb->load()['bucket'] ?? '') === 'b', 'checkpoint within TTL still loads');
} finally {
    ucrm($tmp);
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
