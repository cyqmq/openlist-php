<?php

declare(strict_types=1);

/**
 * Unit checks for driver seed rapid-upload capabilities (no network/server).
 *
 * Usage: php tests/seed_rapid_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\Driver\AbstractDriver;
use OpenList\Driver\AliyundriveOpenDriver;
use OpenList\Driver\BaiduNetdiskDriver;
use OpenList\Driver\Cloud189Crypto;
use OpenList\Driver\Cloud189PcDriver;
use OpenList\Driver\Cloud189TvDriver;
use OpenList\Driver\LocalDriver;
use OpenList\Driver\QuarkOpenDriver;

$passed = 0;
$failed = 0;
function rck(bool $cond, string $label, mixed $debug = null): void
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

$pc = new Cloud189PcDriver();
rck($pc->rapidHashAlgos() === ['md5'] && $pc->rapidHashNeedsPieces() === true, '189CloudPC rapid algos=[md5] and requires pieces');
$tv = new Cloud189TvDriver();
rck($tv->rapidHashAlgos() === ['md5'] && $tv->rapidHashNeedsPieces() === false, '189CloudTV rapid algos=[md5] without pieces');
$ali = new AliyundriveOpenDriver();
rck($ali->rapidHashAlgos() === ['sha1'] && $ali->rapidHashNeedsPieces() === false, 'AliyundriveOpen rapid algos=[sha1] without pieces');
$baidu = new BaiduNetdiskDriver();
rck($baidu->rapidHashAlgos() === ['md5'] && $baidu->rapidHashNeedsPieces() === false, 'BaiduNetdisk rapid algos=[md5] without pieces');
$quark = new QuarkOpenDriver();
rck($quark->rapidHashAlgos() === ['md5', 'sha1'] && $quark->rapidHashNeedsPieces() === false, 'QuarkOpen rapid algos=[md5, sha1] without pieces');
$local = new LocalDriver();
rck($local->rapidHashAlgos() === [] && $local->rapidHashNeedsPieces() === false, 'Local driver reports no rapid-upload capability');
$abs = new class extends AbstractDriver {
    public static function info(): array { return self::makeInfo('Stub', [], []); }
    public function list(string $dir): array { return []; }
    public function get(string $path): \OpenList\Fs\Obj { throw new \RuntimeException('not found'); }
    public function link(string $path, \OpenList\Fs\Obj $file, array $args = []): array { return []; }
};
rck($abs->rapidHashAlgos() === [] && $abs->rapidHashNeedsPieces() === false && $abs->rapidUploadByHashes('/', ['name' => 'x', 'size' => 1, 'whole' => []]) === null, 'AbstractDriver default rapid-upload hooks are inert');

$md5 = strtoupper(md5('hello'));
rck(Cloud189Crypto::sliceMd5FromPieces([], $md5) === $md5, 'sliceMd5FromPieces empty falls back to file MD5');
rck(Cloud189Crypto::sliceMd5FromPieces(['abc'], 'ignored') === 'ABC', 'sliceMd5FromPieces single piece uppercases piece');
$pieces = [strtoupper(md5('part1')), strtoupper(md5('part2'))];
rck(Cloud189Crypto::sliceMd5FromPieces($pieces, $md5) === strtoupper(md5(implode("\n", $pieces))), 'sliceMd5FromPieces joins upper pieces with newline and MD5s');

// Missing hashes should fail cleanly before any network call.
$objFail = false;
try {
    $baidu->rapidUploadByHashes('/', ['name' => 'x.txt', 'size' => 3, 'whole' => ['sha1' => str_repeat('a', 40)]]);
} catch (\Throwable $e) {
    $objFail = str_contains(strtolower($e->getMessage()), 'md5');
}
rck($objFail, 'BaiduNetdisk rapid upload rejects missing md5 hash');
$aiFail = false;
try {
    $ali->rapidUploadByHashes('/', ['name' => 'x.txt', 'size' => 3, 'whole' => ['sha1' => str_repeat('a', 40)]]);
} catch (\Throwable $e) {
    $aiFail = str_contains(strtolower($e->getMessage()), 'content');
}
rck($aiFail, 'AliyundriveOpen rapid upload requires content for proof code');
$qFail = false;
try {
    $quark->rapidUploadByHashes('/', ['name' => 'x.txt', 'size' => 3, 'whole' => ['md5' => str_repeat('a', 32)]]);
} catch (\Throwable $e) {
    $qFail = str_contains(strtolower($e->getMessage()), 'sha1');
}
rck($qFail, 'QuarkOpen rapid upload requires both md5 and sha1');
$pcFail = false;
try {
    $pc->rapidUploadByHashes('/', ['name' => 'x.txt', 'size' => 3, 'whole' => []]);
} catch (\Throwable $e) {
    $pcFail = str_contains(strtolower($e->getMessage()), 'md5');
}
rck($pcFail, '189CloudPC rapid upload rejects missing md5 hash');
$tvFail = false;
try {
    $tv->rapidUploadByHashes('/', ['name' => 'x.txt', 'size' => 3, 'whole' => []]);
} catch (\Throwable $e) {
    $tvFail = str_contains(strtolower($e->getMessage()), 'md5');
}
rck($tvFail, '189CloudTV rapid upload rejects missing md5 hash');

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
