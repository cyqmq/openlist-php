<?php

declare(strict_types=1);

/**
 * .balance round-robin storage selection tests (port of op.GetBalancedStorage).
 * No HTTP server required; uses a temporary data directory and Local storages.
 *
 * Usage: php tests/balance_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;

$passed = 0;
$failed = 0;
function bck(bool $cond, string $label, mixed $debug = null): void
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

function brm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? brm($p) : @unlink($p);
    }
    @rmdir($dir);
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-balance-' . bin2hex(random_bytes(4));
mkdir($tmp, 0777, true);
$data = $tmp . '/data';
mkdir($data, 0777, true);
$dirs = [];
foreach (['A', 'B', 'T0', 'T1', 'T2', 'D', 'S'] as $name) {
    $dirs[$name] = $tmp . '/root' . $name;
    mkdir($dirs[$name], 0777, true);
    file_put_contents($dirs[$name] . '/' . $name . '.txt', $name);
}
putenv('OPENLIST_DATA=' . $data);
$_ENV['OPENLIST_DATA'] = $data;
$_SERVER['OPENLIST_DATA'] = $data;

try {
    $app = App::boot($root);
    $mk = static function (string $mount, string $dir, int $order) use ($app): int {
        return $app->store->createStorage([
            'mount_path' => $mount,
            'order' => $order,
            'driver' => 'Local',
            'addition' => json_encode(['root_folder_path' => $dir]),
            'status' => 'work',
            'disabled' => false,
        ]);
    };
    $idA = $mk('/bal', $dirs['A'], 0);
    $idB = $mk('/bal.balance', $dirs['B'], 1);
    $idT0 = $mk('/tri', $dirs['T0'], 0);
    $idT1 = $mk('/tri.balance', $dirs['T1'], 1);
    $idT2 = $mk('/tri.balance2', $dirs['T2'], 2);
    $idD = $mk('/bal/deep', $dirs['D'], 3);
    $idS = $mk('/single', $dirs['S'], 0);
    bck($idA > 0 && $idB > 0 && $idT0 > 0 && $idT1 > 0 && $idT2 > 0 && $idD > 0 && $idS > 0, 'created paired .balance / .balance2 / nested / single storages');

    $resolveMount = static function (string $path) use ($app): array {
        [$driver, $actual, $storage] = $app->fs->resolve($path);
        return [(string) $storage['mount_path'], $actual];
    };

    // Go's balanceMap starts at 0 and increments before use: first pick is index 1.
    $seq = [];
    for ($i = 0; $i < 4; $i++) {
        $seq[] = $resolveMount('/bal/movie.mkv');
    }
    bck(array_column($seq, 0) === ['/bal.balance', '/bal', '/bal.balance', '/bal'], '.balance alternates round-robin (starts at index 1 like Go)', $seq);
    bck(array_unique(array_column($seq, 1)) === ['/movie.mkv'], 'balanced resolutions keep the same actual path', $seq);

    $counterFile = $data . '/cache/balance/' . hash('sha256', '/bal') . '.counter';
    bck(is_file($counterFile) && trim((string) file_get_contents($counterFile)) === '0', 'balance counter persisted after 4 picks (value 0)', is_file($counterFile) ? file_get_contents($counterFile) : null);

    // New App/Fs instance simulates the next PHP request/worker process.
    $app2 = App::boot($root);
    $resolve2 = static function (string $path) use ($app2): string {
        [, , $storage] = $app2->fs->resolve($path);
        return (string) $storage['mount_path'];
    };
    $c5 = $resolve2('/bal/a');
    $c6 = $resolve2('/bal/b');
    $c7 = $resolve2('/bal/c');
    bck($c5 === '/bal.balance' && $c6 === '/bal' && $c7 === '/bal.balance', 'round-robin counter continues across a fresh App/Fs instance', [$c5, $c6, $c7]);
    // Counter now holds index 1 (next pick is /bal).
    bck($resolve2('/bal/deep/file.txt') === '/bal/deep', 'longest-prefix nested storage wins over balanced parent');
    bck($resolve2('/bal/after-deep') === '/bal', 'nested storage resolution does not advance parent balance counter');

    $triSeq = [];
    for ($i = 0; $i < 6; $i++) {
        $triSeq[] = $resolve2('/tri/file' . $i);
    }
    bck($triSeq === ['/tri.balance', '/tri.balance2', '/tri', '/tri.balance', '/tri.balance2', '/tri'], 'three-way .balance/.balance2 cycles in sorted mount-path order', $triSeq);

    $singleA = $resolveMount('/single/a');
    $singleB = $resolveMount('/single/b');
    bck($singleA[0] === '/single' && $singleB[0] === '/single' && $singleA[1] === '/a' && $singleB[1] === '/b', 'non-balanced storage resolves deterministically');

    // Different virtual mount path has its own counter.
    $triCounter = $data . '/cache/balance/' . hash('sha256', '/tri') . '.counter';
    $balCounter = $data . '/cache/balance/' . hash('sha256', '/bal') . '.counter';
    bck(is_file($triCounter) && trim((string) file_get_contents($triCounter)) === '0' && trim((string) file_get_contents($balCounter)) === '0', 'each balanced virtual mount has an independent persisted counter');

    // Prefix boundary: /balanced must not fall into /bal.
    $notFound = false;
    try {
        $app2->fs->resolve('/balanced/x');
    } catch (\RuntimeException $e) {
        $notFound = str_contains($e->getMessage(), 'storage not found');
    }
    bck($notFound, '/.balance matching respects path segment boundaries (/balanced != /bal)');

    // GET-equivalent list through the raw Fs layer sees alternating backing dirs.
    $list1 = $app2->fs->rawList('/bal');
    $list2 = $app2->fs->rawList('/bal');
    $n1 = $list1[0]->name ?? '';
    $n2 = $list2[0]->name ?? '';
    bck($n1 === 'B.txt' || $n1 === 'A.txt', 'rawList resolves through one of the balanced backends', [$n1, $n2]);
    bck($n1 !== '' && $n2 !== '' && $n1 !== $n2, 'consecutive rawList calls alternate between balanced backends', [$n1, $n2]);
} finally {
    brm($tmp);
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
