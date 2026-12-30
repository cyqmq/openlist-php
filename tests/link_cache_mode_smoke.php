<?php

declare(strict_types=1);

/**
 * Unit checks for LinkCacheMode cache-key semantics and driver resolvers.
 * Usage: php tests/link_cache_mode_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\Driver\AlistV3Driver;
use OpenList\Driver\OpenListDriver;
use OpenList\Driver\YandexDiskDriver;
use OpenList\Fs\Fs;
use OpenList\Support\LinkCache;

$passed = 0;
$failed = 0;
function lck(bool $cond, string $label, mixed $debug = null): void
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

$k0 = Fs::linkCacheTypeKey(0, ['type' => '', 'ip' => '1.2.3.4', 'user_agent' => 'UA1']);
lck($k0 === 'proxy/', 'mode 0 ignores IP and UA', $k0);
$k1 = Fs::linkCacheTypeKey(0, ['type' => 'video', 'redirect' => true]);
lck($k1 === 'redirect/video', 'redirect/type key matches proxy|redirect/type', $k1);
$kip1 = Fs::linkCacheTypeKey(1, ['type' => '', 'ip' => '1.1.1.1', 'user_agent' => 'U']);
$kip2 = Fs::linkCacheTypeKey(1, ['type' => '', 'ip' => '2.2.2.2', 'user_agent' => 'U']);
lck($kip1 === 'proxy//1.1.1.1' && $kip1 !== $kip2, 'LinkCacheIP appends client IP and separates keys', [$kip1, $kip2]);
$kua1 = Fs::linkCacheTypeKey(2, ['type' => '', 'ip' => '1.1.1.1', 'user_agent' => 'UA-A']);
$kua2 = Fs::linkCacheTypeKey(2, ['type' => '', 'ip' => '1.1.1.1', 'user_agent' => 'UA-B']);
lck($kua1 === 'proxy//UA-A' && $kua1 !== $kua2, 'LinkCacheUA appends User-Agent and separates keys', [$kua1, $kua2]);
$kboth = Fs::linkCacheTypeKey(3, ['type' => 'v', 'ip' => '9.9.9.9', 'user_agent' => 'UA']);
lck($kboth === 'proxy/v/9.9.9.9/UA', 'combined IP+UA mode appends both in order', $kboth);
$kh = Fs::linkCacheTypeKey(2, ['type' => '', 'header' => ['User-Agent' => 'FromHeader']]);
lck($kh === 'proxy//FromHeader', 'UA falls back to header map case-insensitively', $kh);

// OpenList driver inherits AList V3 ResolveLinkCacheMode based on pass flags.
$d = new OpenListDriver();
$ri = new ReflectionProperty(AlistV3Driver::class, 'passIp');
$ru = new ReflectionProperty(AlistV3Driver::class, 'passUa');
$ri->setAccessible(true);
$ru->setAccessible(true);
$ri->setValue($d, true);
$ru->setValue($d, true);
lck($d->resolveLinkCacheMode('/x') === 3, 'OpenList/AList resolver returns IP+UA when both pass flags true');
$ri->setValue($d, false);
$ru->setValue($d, true);
lck($d->resolveLinkCacheMode('/x') === 2, 'resolver returns UA when passIp false');
$ri->setValue($d, true);
$ru->setValue($d, false);
lck($d->resolveLinkCacheMode('/x') === 1, 'resolver returns IP when passUa false');
$ri->setValue($d, false);
$ru->setValue($d, false);
lck($d->resolveLinkCacheMode('/x') === 0, 'resolver returns none when both pass flags false');

// Static metadata modes (LinkCacheAuto=-1 resolved via driver method; UA/IP flags from Go config).
$yandex = new YandexDiskDriver();
$storage = ['driver' => '115 Cloud', 'id' => 1, 'addition' => '{}'];
lck(Fs::linkCacheModeFor($storage, $yandex, '/x') === 2, '115 Cloud metadata maps to LinkCacheUA (2)');
$storageOl = ['driver' => 'OpenList', 'id' => 2, 'addition' => '{}'];
$ri->setValue($d, true);
$ru->setValue($d, true);
lck(Fs::linkCacheModeFor($storageOl, $d, '/x') === 3, 'OpenList Auto (-1) resolves through driver method to 3');

// LinkCache storage ops sanity with mode-derived keys.
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-linkcache-' . bin2hex(random_bytes(4));
$keyA = 'link|1|/x|' . $kua1;
$keyB = 'link|1|/x|' . $kua2;
LinkCache::set($tmp, $keyA, ['storage_id' => 1, 'link' => ['kind' => 'redirect', 'url' => 'https://a'], 'obj' => []], 60);
LinkCache::set($tmp, $keyB, ['storage_id' => 1, 'link' => ['kind' => 'redirect', 'url' => 'https://b'], 'obj' => []], 60);
$gotA = LinkCache::get($tmp, $keyA);
$gotB = LinkCache::get($tmp, $keyB);
lck(($gotA['link']['url'] ?? '') === 'https://a' && ($gotB['link']['url'] ?? '') === 'https://b', 'distinct UA cache keys store independent links');
LinkCache::invalidateStorage($tmp, 1);
lck(LinkCache::get($tmp, $keyA) === null && LinkCache::get($tmp, $keyB) === null, 'invalidateStorage removes all cached entries for the storage');
// cleanup temp dir
foreach (glob($tmp . '/cache/links/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($tmp . '/cache/links');
@rmdir($tmp . '/cache');
@rmdir($tmp);

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
