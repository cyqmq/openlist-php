<?php

declare(strict_types=1);

/**
 * Auto index update hook tests (auto_update_index + handle_hook_after_writing),
 * mirroring Go op objsUpdateHook + search.Update.
 *
 * Usage: php tests/index_auto_update_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Fs\IndexService;

$passed = 0;
$failed = 0;
function iack(bool $cond, string $label, mixed $debug = null): void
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

function iarm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? iarm($p) : @unlink($p);
    }
    @rmdir($dir);
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-idxauto-' . bin2hex(random_bytes(4));
$data = $tmp . '/data';
$fixture = $tmp . '/fixture';
mkdir($data, 0777, true);
mkdir($fixture . '/sub/deep', 0777, true);
file_put_contents($fixture . '/alpha.txt', 'alpha');
file_put_contents($fixture . '/sub/beta.txt', 'beta');
file_put_contents($fixture . '/sub/deep/gamma.txt', 'gamma');
$src = $tmp . '/src.bin';
file_put_contents($src, 'new content');

putenv('OPENLIST_DATA=' . $data);
$_ENV['OPENLIST_DATA'] = $data;
$_SERVER['OPENLIST_DATA'] = $data;

try {
    $app = App::boot($root);
    $sid = $app->store->createStorage([
        'mount_path' => '/local', 'order' => 0, 'driver' => 'Local',
        'addition' => json_encode(['root_folder_path' => $fixture]), 'status' => 'work', 'disabled' => false,
    ]);
    iack($sid > 0, 'temporary Local storage created');

    $pdo = $app->store->pdo();
    $table = $app->store->table('php_search_index');
    $rawTable = $app->config->tablePrefix . 'php_search_index';
    $rows = static function (string $parent) use ($pdo, $table): array {
        $st = $pdo->prepare('SELECT name, is_dir, size FROM ' . $table . ' WHERE parent = ? ORDER BY name');
        $st->execute([$parent]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[(string) $r['name']] = ['is_dir' => (int) $r['is_dir'], 'size' => (int) $r['size']];
        }
        return $out;
    };

    $app->settings->set('search_index', 'database');
    $app->settings->set('auto_update_index', 'true');
    $app->settings->set('handle_hook_after_writing', 'false');
    $idx = new IndexService($app);
    $idx->runWorker('build', ['/'], 20);

    $top = $rows('/local');
    $sub = $rows('/local/sub');
    $deep = $rows('/local/sub/deep');
    iack(isset($top['alpha.txt'], $top['sub']) && isset($sub['beta.txt'], $sub['deep']) && isset($deep['gamma.txt'])
        && ($top['alpha.txt']['size'] ?? -1) === 5 && ($top['sub']['is_dir'] ?? 0) === 1,
        'initial synchronous index build populates root/sub/deep rows', ['top' => $top, 'sub' => $sub, 'deep' => $deep]);
    $progressDone = $app->settings->get('index_progress', '');
    iack(str_contains($progressDone, '"is_done":true'), 'build leaves progress is_done=true', $progressDone);

    // 1. handle_hook_after_writing=false: rawPut does not touch index; rawList triggers list hook.
    $app->fs->rawPut('/local', 'hook.txt', $src, time());
    iack(!isset($rows('/local')['hook.txt']), 'handle_hook_after_writing=false: write does not update index directly');
    $app->fs->rawList('/local', false, true);
    $r = $rows('/local');
    iack(isset($r['hook.txt']) && ($r['hook.txt']['size'] ?? -1) === 11, 'listing with auto_update_index adds newly written file to index', $r);

    // 2. handle_hook_after_writing=true: writes update directly; overwrite updates size.
    $app->settings->set('handle_hook_after_writing', 'true');
    file_put_contents($src, 'written directly');
    $app->fs->rawPut('/local', 'write.txt', $src, time());
    iack(isset($rows('/local')['write.txt']) && ($rows('/local')['write.txt']['size'] ?? -1) === 16, 'handle_hook_after_writing=true: rawPut indexes new file immediately', $rows('/local'));
    file_put_contents($src, 'a much longer replacement payload');
    $app->fs->rawPut('/local', 'write.txt', $src, time());
    iack(($rows('/local')['write.txt']['size'] ?? -1) === 33, 're-upload updates existing index row size', $rows('/local'));

    // 3. rename file: old name removed, new name indexed.
    $app->fs->rawRename('/local/write.txt', 'write2.txt');
    $r = $rows('/local');
    iack(!isset($r['write.txt']) && isset($r['write2.txt']) && ($r['write2.txt']['size'] ?? -1) === 33, 'rawRename syncs parent: old row removed and new row added', $r);

    // 4. remove is synced on next list hook.
    $app->fs->rawRemove('/local/alpha.txt');
    iack(isset($rows('/local')['alpha.txt']), 'rawRemove alone leaves index row until next hook (matches Go write-hook coverage)');
    $app->fs->rawList('/local', false, true);
    iack(!isset($rows('/local')['alpha.txt']), 'next list hook removes deleted file from index', $rows('/local'));

    // 5. directory rename: recursive hook reindexes moved subtree and deletes stale descendants.
    $app->fs->rawRename('/local/sub', 'sub2');
    $top = $rows('/local');
    $oldSub = $rows('/local/sub');
    $newSub = $rows('/local/sub2');
    $newDeep = $rows('/local/sub2/deep');
    iack(isset($top['sub2']) && !isset($top['sub']) && $oldSub === [], 'directory rename updates parent and deletes old subtree rows', ['top' => $top, 'old' => $oldSub]);
    iack(isset($newSub['beta.txt'], $newSub['deep']) && isset($newDeep['gamma.txt']) && ($newDeep['gamma.txt']['size'] ?? -1) === 5, 'directory rename recursively indexes new subtree', ['sub2' => $newSub, 'deep' => $newDeep]);

    // 6. move file across directories updates source and destination parents.
    $app->fs->rawMoveTo('/local/hook.txt', '/local/sub2');
    $top = $rows('/local');
    $sub2 = $rows('/local/sub2');
    iack(!isset($top['hook.txt']) && isset($sub2['hook.txt']) && ($sub2['hook.txt']['size'] ?? -1) === 11, 'file move removes source row and adds destination row', ['top' => $top, 'sub2' => $sub2]);

    // 7. copy directory updates destination parent and indexes destination subtree.
    $app->fs->rawCopyTo('/local/sub2', '/local', 'sub3');
    $top = $rows('/local');
    $copySub = $rows('/local/sub3');
    $copyDeep = $rows('/local/sub3/deep');
    iack(isset($top['sub3']) && isset($copySub['beta.txt'], $copySub['deep'], $copySub['hook.txt']) && isset($copyDeep['gamma.txt']), 'directory copy indexes destination tree recursively', ['top' => $top, 'sub3' => $copySub, 'deep' => $copyDeep]);

    // 8. progress not done / running guard: no auto updates while an index job is active.
    $app->settings->set('index_progress', json_encode(['obj_count' => 5, 'is_done' => false, 'last_done_time' => null, 'error' => '']));
    $app->fs->rawPut('/local', 'guard.txt', $src, time());
    $app->fs->rawList('/local', false, true);
    iack(!isset($rows('/local')['guard.txt']), 'auto update is skipped while index progress is_done=false', $rows('/local'));
    $app->settings->set('index_progress', $progressDone);
    $app->fs->rawList('/local', false, true);
    iack(isset($rows('/local')['guard.txt']), 'auto update resumes after progress returns to is_done=true', $rows('/local'));

    // 9. ignore_paths excludes directories and their descendants from list hook updates.
    mkdir($fixture . '/ignored');
    file_put_contents($fixture . '/ignored/hidden.txt', 'hidden');
    $app->settings->set('ignore_paths', '/local/ignored');
    $app->fs->rawList('/local', false, true);
    $app->fs->rawList('/local/ignored', false, true);
    iack(!isset($rows('/local')['ignored']) && $rows('/local/ignored') === [], 'ignore_paths prevents indexing and subtree updates for ignored path', ['top' => $rows('/local'), 'ignored' => $rows('/local/ignored')]);

    // 10. auto_update_index=false disables both write and list hooks.
    $app->settings->set('auto_update_index', 'false');
    $app->fs->rawPut('/local', 'disabled.txt', $src, time());
    $app->fs->rawList('/local', false, true);
    iack(!isset($rows('/local')['disabled.txt']), 'auto_update_index=false disables write and list index updates', $rows('/local'));

    // 11. search_index=none also disables updates even if auto_update_index=true.
    $app->settings->set('auto_update_index', 'true');
    $app->settings->set('search_index', 'none');
    $app->fs->rawPut('/local', 'none.txt', $src, time());
    $app->fs->rawList('/local', false, true);
    iack(!isset($rows('/local')['none.txt']), 'search_index=none disables auto index updates', $rows('/local'));

    // Sanity: FTS table still queryable for one of the synced files.
    $app->settings->set('search_index', 'database');
    $pdo->prepare('SELECT COUNT(*) FROM ' . $table)->execute();
    $cnt = (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    iack($cnt > 5, 'synced rows remain queryable in FTS table', $cnt);
} finally {
    iarm($tmp);
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
