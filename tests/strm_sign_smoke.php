<?php

declare(strict_types=1);

/**
 * Strm withSign link generation tests (port of drivers/strm util getLink).
 * Usage: php tests/strm_sign_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Driver\DriverRegistry;

$passed = 0;
$failed = 0;
function ssck(bool $cond, string $label, mixed $debug = null): void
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

function ssrm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? ssrm($p) : @unlink($p);
    }
    @rmdir($dir);
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-strmsign-' . bin2hex(random_bytes(4));
mkdir($tmp, 0777, true);
putenv('OPENLIST_DATA=' . $tmp);
$_ENV['OPENLIST_DATA'] = $tmp;
$_SERVER['OPENLIST_DATA'] = $tmp;

try {
    $app = App::boot($root);
    $make = static function (array $addition) use ($app): object {
        $addition = array_merge([
            'paths' => '/local', 'siteUrl' => 'http://example.test', 'PathPrefix' => '/d',
            'encodePath' => true, 'withoutUrl' => false, 'withSign' => true,
            'filterFileTypes' => 'mp4,mkv', 'downloadFileTypes' => 'ass,srt,strm',
            'minFileSize' => 0, 'SaveStrmToLocal' => false, 'SaveStrmLocalPath' => '', 'SaveLocalMode' => 'insert',
        ], $addition);
        $d = DriverRegistry::create('Strm', $app->fs);
        $d->init(['id' => 1, 'mount_path' => '/strm', 'addition' => json_encode($addition), 'modified_ts' => time()]);
        return $d;
    };
    $parse = static function (string $url): array {
        $q = [];
        if (preg_match('/[?&]sign=([^&]+)/', $url, $m)) {
            $q['sign'] = rawurldecode($m[1]);
        }
        return ['path' => (string) parse_url($url, PHP_URL_PATH), 'sign' => $q['sign'] ?? '', 'url' => $url];
    };

    $d = $make(['withSign' => true]);
    $link = $d->getLinkPublic('/dir/my movie.mp4');
    $p = $parse($link);
    ssck(str_starts_with($link, 'http://example.test/d/dir/my%20movie.mp4?sign='),
        'withSign appends ?sign= after encoded path and PathPrefix', $link);
    ssck($p['sign'] !== '', 'withSign produces non-empty signature', $p);
    $valid = true;
    try {
        $app->sign->verify('/dir/my movie.mp4', $p['sign']);
    } catch (\Throwable $e) {
        $valid = false;
    }
    ssck($valid, 'signature verifies against the unencoded source path (Go signs path before EncodePath)', $p);
    $tamperedRejected = false;
    try {
        $app->sign->verify('/dir/other movie.mp4', $p['sign']);
    } catch (\Throwable $e) {
        $tamperedRejected = true;
    }
    ssck($tamperedRejected, 'signature is bound to the source path and rejects another path');

    $noSign = $make(['withSign' => false])->getLinkPublic('/dir/my movie.mp4');
    ssck($noSign === 'http://example.test/d/dir/my%20movie.mp4', 'withSign=false keeps URL unsigned', $noSign);

    $relative = $make(['withSign' => true, 'withoutUrl' => true])->getLinkPublic('/dir/plain file.mp4');
    $rp = $parse($relative);
    ssck(str_starts_with($relative, '/d/dir/plain%20file.mp4?sign=') && $rp['sign'] !== '', 'withoutUrl + withSign returns prefixed path with signature query', $relative);

    $noEncode = $make(['withSign' => true, 'encodePath' => false])->getLinkPublic('/dir/a.mp4');
    $np = $parse($noEncode);
    $okNoEncode = true;
    try {
        $app->sign->verify('/dir/a.mp4', $np['sign']);
    } catch (\Throwable) {
        $okNoEncode = false;
    }
    ssck($noEncode === 'http://example.test/d/dir/a.mp4?sign=' . $np['sign'] && $okNoEncode, 'encodePath=false still signs and builds stable URL', $noEncode);

    // Expiring link: link_expiration > 0 must produce a future expiry in the sign token.
    $app->settings->set('link_expiration', '1');
    $expLink = $make(['withSign' => true])->getLinkPublic('/dir/e.mp4');
    $ep = $parse($expLink);
    $parts = explode(':', $ep['sign']);
    $expire = (int) (end($parts) ?: 0);
    ssck($expire > time() && $expire <= time() + 3700, 'withSign honors link_expiration setting', ['sign' => $ep['sign'], 'expire' => $expire]);
    $app->settings->set('link_expiration', '0');
} finally {
    ssrm($tmp);
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
