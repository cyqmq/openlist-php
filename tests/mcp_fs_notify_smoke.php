<?php

declare(strict_types=1);

/**
 * Self-contained unit smoke test for automatic MCP notifications on ordinary
 * filesystem mutations (openlist://fs/<path> resources).
 *
 * Uses an isolated temp data dir + Local storage, no HTTP server needed.
 * Usage: php tests/mcp_fs_notify_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Support\McpEventStore;
use OpenList\Support\McpSessionStore;

$passed = 0;
$failed = 0;
function fack(bool $cond, string $label, mixed $debug = null): void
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

function frm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? frm($p) : @unlink($p);
    }
    @rmdir($dir);
}

/** @param array<int,string> $uris */
function fset(array $uris): array
{
    $out = array_values(array_unique($uris));
    sort($out);
    return $out;
}

/** @param array<int,string> $uris */
function fnewSession(McpSessionStore $sessions, array $uris): string
{
    $session = $sessions->initialize(1, '', '2025-06-18');
    $sid = (string) ($session['id'] ?? '');
    if ($sid === '' || !$sessions->markInitialized($sid)) {
        throw new RuntimeException('failed to create initialized MCP session');
    }
    foreach ($uris as $uri) {
        if (!$sessions->subscribe($sid, $uri)) {
            throw new RuntimeException('failed to subscribe ' . $uri);
        }
    }
    return $sid;
}

/** @return array<int,array<string,mixed>> */
function fdrain(McpEventStore $events, string $sid): array
{
    $out = [];
    foreach ($events->drain($sid) as $raw) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $out[] = $decoded;
        }
    }
    return $out;
}

/** @param array<int,array<string,mixed>> $notifications */
function furis(array $notifications): array
{
    $out = [];
    foreach ($notifications as $n) {
        $out[] = (string) ($n['params']['uri'] ?? '');
    }
    return $out;
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mcp-fs-' . bin2hex(random_bytes(4));
$data = $tmp . DIRECTORY_SEPARATOR . 'data';
$fixture = $tmp . DIRECTORY_SEPARATOR . 'fixture';
mkdir($data, 0777, true);
mkdir($fixture, 0777, true);
$upload = $tmp . DIRECTORY_SEPARATOR . 'upload.txt';
file_put_contents($upload, 'uploaded content');

putenv('OPENLIST_DATA=' . $data);
$_ENV['OPENLIST_DATA'] = $data;
$_SERVER['OPENLIST_DATA'] = $data;

try {
    $app = App::boot($root);
    $storageId = $app->store->createStorage([
        'mount_path' => '/local',
        'order' => 0,
        'driver' => 'Local',
        'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]),
        'status' => 'work',
        'disabled' => false,
    ]);
    fack($storageId > 0, 'temporary Local storage mounted at /local');

    echo "== MCP unused fast path ==\n";
    fack(!is_file($data . DIRECTORY_SEPARATOR . 'mcp_sessions.json'), 'mcp_sessions.json is absent before any MCP session');
    $app->fs->rawMakeDir('/local/pre-mcp');
    McpEventStore::notifyFsPathChanged($app->config, '/local/anything');
    fack(is_dir($fixture . '/pre-mcp'), 'rawMakeDir still succeeds without MCP state');
    fack(!is_file($data . DIRECTORY_SEPARATOR . 'mcp_sessions.json')
        && !is_file($data . DIRECTORY_SEPARATOR . 'mcp_sessions.lock')
        && !is_dir($data . DIRECTORY_SEPARATOR . 'mcp_events'),
        'no MCP session/event files or lock are created when sessions file is missing',
        ['dataFiles' => scandir($data)]);

    $sessions = new McpSessionStore($app->config);
    $events = new McpEventStore($app->config);

    echo "== rawMakeDir ==\n";
    $sid = fnewSession($sessions, ['openlist://fs', 'openlist://fs/local', 'openlist://fs/local/photos']);
    $app->fs->rawMakeDir('/local/photos');
    $notifications = fdrain($events, $sid);
    $got = furis($notifications);
    $expected = ['openlist://fs', 'openlist://fs/local', 'openlist://fs/local/photos'];
    fack(fset($got) === fset($expected) && count($got) === 3, 'rawMakeDir notifies exact path, direct parent and root', $got);
    $shapeOk = $notifications !== [];
    foreach ($notifications as $n) {
        if (($n['jsonrpc'] ?? '') !== '2.0'
            || ($n['method'] ?? '') !== 'notifications/resources/updated'
            || !is_string($n['params']['uri'] ?? null)) {
            $shapeOk = false;
        }
    }
    fack($shapeOk, 'queued notifications use JSON-RPC notifications/resources/updated shape');

    echo "== rawPut (plain + URL-encoded URIs) ==\n";
    $sid = fnewSession($sessions, [
        'openlist://fs',
        'openlist://fs/local/photos',
        'openlist://fs/local/photos/hello world.txt',
        'openlist://fs/local/photos/hello%20world.txt',
    ]);
    $app->fs->rawPut('/local/photos', 'hello world.txt', $upload, time());
    $got = furis(fdrain($events, $sid));
    $expected = [
        'openlist://fs',
        'openlist://fs/local/photos',
        'openlist://fs/local/photos/hello world.txt',
        'openlist://fs/local/photos/hello%20world.txt',
    ];
    fack(fset($got) === fset($expected) && count($got) === 4, 'rawPut notifies plain and URL-encoded path URI plus ancestors', $got);
    fack(is_file($fixture . '/photos/hello world.txt'), 'rawPut actually wrote the file');

    $sid = fnewSession($sessions, ['openlist://fs/local/photos/%E4%B8%AD%E6%96%87.txt']);
    $app->fs->rawPut('/local/photos', '中文.txt', $upload, time());
    $got = furis(fdrain($events, $sid));
    fack($got === ['openlist://fs/local/photos/%E4%B8%AD%E6%96%87.txt'], 'URL-encoded subscription matches non-ASCII filename notification', $got);

    echo "== failed mutations ==\n";
    $sid = fnewSession($sessions, [
        'openlist://fs',
        'openlist://fs/local',
        'openlist://fs/local/missing.txt',
    ]);
    $threw = false;
    try {
        $app->fs->rawRemove('/local/missing.txt');
    } catch (Throwable) {
        $threw = true;
    }
    fack($threw, 'rawRemove of a missing file fails');
    fack(fdrain($events, $sid) === [], 'failed rawRemove enqueues no notifications');
    $threw = false;
    try {
        $app->fs->rawPut('/local/photos', 'bad/name', $upload, time());
    } catch (Throwable) {
        $threw = true;
    }
    fack($threw && fdrain($events, $sid) === [], 'failed rawPut (invalid name) enqueues no notifications');

    echo "== rawRename ==\n";
    file_put_contents($fixture . '/photos/old.txt', 'old');
    $sid = fnewSession($sessions, [
        'openlist://fs',
        'openlist://fs/local/photos',
        'openlist://fs/local/photos/old.txt',
        'openlist://fs/local/photos/new.txt',
    ]);
    $app->fs->rawRename('/local/photos/old.txt', 'new.txt');
    $got = furis(fdrain($events, $sid));
    $expected = [
        'openlist://fs',
        'openlist://fs/local/photos',
        'openlist://fs/local/photos/old.txt',
        'openlist://fs/local/photos/new.txt',
    ];
    fack(fset($got) === fset($expected) && count($got) === 4, 'rawRename notifies old path, new path, parent and root', $got);

    echo "== rawMoveTo ==\n";
    $app->fs->rawMakeDir('/local/src');
    $app->fs->rawMakeDir('/local/dst');
    file_put_contents($fixture . '/src/move-me.txt', 'move');
    $sid = fnewSession($sessions, [
        'openlist://fs',
        'openlist://fs/local/src/move-me.txt',
        'openlist://fs/local/src',
        'openlist://fs/local/dst/move-me.txt',
        'openlist://fs/local/dst',
    ]);
    $app->fs->rawMoveTo('/local/src/move-me.txt', '/local/dst');
    $got = furis(fdrain($events, $sid));
    $expected = [
        'openlist://fs',
        'openlist://fs/local/src/move-me.txt',
        'openlist://fs/local/src',
        'openlist://fs/local/dst/move-me.txt',
        'openlist://fs/local/dst',
    ];
    fack(fset($got) === fset($expected) && count($got) === 5, 'rawMoveTo notifies old/new paths and old/new parent directories', $got);

    echo "== rawCopyTo ==\n";
    file_put_contents($fixture . '/copy-src.txt', 'copy');
    $sid = fnewSession($sessions, [
        'openlist://fs',
        'openlist://fs/local/copy-src.txt',
        'openlist://fs/local/dst/copied.txt',
        'openlist://fs/local/dst',
    ]);
    $app->fs->rawCopyTo('/local/copy-src.txt', '/local/dst', 'copied.txt');
    $got = furis(fdrain($events, $sid));
    $expected = [
        'openlist://fs',
        'openlist://fs/local/dst/copied.txt',
        'openlist://fs/local/dst',
    ];
    fack(fset($got) === fset($expected) && count($got) === 3, 'rawCopyTo notifies destination path, destination parent and root', $got);

    echo "== rawRemove ==\n";
    $sid = fnewSession($sessions, [
        'openlist://fs',
        'openlist://fs/local/dst',
        'openlist://fs/local/dst/copied.txt',
    ]);
    $app->fs->rawRemove('/local/dst/copied.txt');
    $got = furis(fdrain($events, $sid));
    $expected = [
        'openlist://fs',
        'openlist://fs/local/dst',
        'openlist://fs/local/dst/copied.txt',
    ];
    fack(fset($got) === fset($expected) && count($got) === 3, 'rawRemove notifies removed path, parent and root', $got);

    echo "== unrelated subscribers ==\n";
    $sid = fnewSession($sessions, ['openlist://fs/local/other']);
    $app->fs->rawMakeDir('/local/photos/sub');
    fack(fdrain($events, $sid) === [], 'subscriber of unrelated fs URI receives no notifications');
} catch (Throwable $e) {
    fack(false, 'unexpected exception: ' . $e->getMessage(), $e->getTraceAsString());
} finally {
    frm($tmp);
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
