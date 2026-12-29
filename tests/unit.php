<?php

declare(strict_types=1);

/**
 * Unit tests that do not need a running server.
 * Usage: php tests/unit.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\Auth\Jwt;
use OpenList\Auth\Users;
use OpenList\Driver\LocalDriver;
use OpenList\Driver\WebDavDriver;
use OpenList\Fs\Obj;
use OpenList\Fs\SharingService;
use OpenList\Support\Path;

$passed = 0;
$failed = 0;
function ucheck(bool $cond, string $label, mixed $debug = null): void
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

echo "== Path ==\n";
ucheck(Path::fixAndClean('') === '/', 'fixAndClean("") = "/"');
ucheck(Path::fixAndClean('../x') === '/x', 'fixAndClean("../x") = "/x"');
ucheck(Path::fixAndClean('a//b\\c/./d') === '/a/b/c/d', 'fixAndClean normalises slashes and dots');
ucheck(Path::fixAndClean('/a/b/../c') === '/a/c', 'fixAndClean resolves ".."');
ucheck(Path::fixAndClean('/../../..') === '/', 'fixAndClean cannot escape root');
ucheck(Path::isSubPath('/a', '/a/b') === true && Path::isSubPath('/a', '/ab') === false, 'isSubPath does boundary matching');
ucheck(Path::actualMountPath('/mnt/.balance2') === '/mnt', 'actualMountPath strips .balance suffix');
ucheck(Path::joinBasePath('/user', '/docs/a') === '/user/docs/a', 'joinBasePath joins base and request path');
$threw = false;
try {
    Path::joinBasePath('/', '/a/../b');
} catch (InvalidArgumentException) {
    $threw = true;
}
ucheck($threw, 'joinBasePath rejects ".."');
ucheck(Path::encodePath('/中文/a b.txt') === '/%E4%B8%AD%E6%96%87/a%20b.txt', 'encodePath URL-encodes segments', Path::encodePath('/中文/a b.txt'));
ucheck(Path::ext('/x/File.TXT') === 'txt', 'ext lowercases extension');
ucheck(Path::base('/a/b/') === 'b' && Path::dir('/a/b/c') === '/a/b', 'base() and dir()');

echo "== Users & password hashing ==\n";
$static = Users::staticHash('admin123');
ucheck($static === hash('sha256', 'admin123-https://github.com/alist-org/alist'), 'staticHash appends the OpenList salt');
$user = ['username' => 'u'];
Users::setPassword($user, 'secret123');
ucheck(strlen($user['salt']) === 16 && strlen($user['pwd_hash']) === 64 && $user['pwd_ts'] > 0, 'setPassword generates salt/hash/timestamp');
ucheck(Users::validateRawPassword($user, 'secret123') === true, 'validateRawPassword accepts correct password');
ucheck(Users::validateRawPassword($user, 'wrong') === false, 'validateRawPassword rejects wrong password');
ucheck(Users::validateStaticHash($user, $static) === false, 'validateStaticHash checks against stored static hash');
ucheck(Users::canAccessWithoutPassword(['permission' => 0x71FF]) === true && Users::canAccessWithoutPassword(['permission' => 0]) === false, 'permission bit 1 access without password');
ucheck(Users::canShare(['permission' => 1 << 14]) === true && Users::canMove(['permission' => 1 << 5]) === true, 'permission helpers');

echo "== JWT ==\n";
$secret = 'test-secret-123';
$claims = ['username' => 'admin', 'pwd_ts' => 0, 'exp' => time() + 3600, 'iat' => time(), 'nbf' => time()];
$jwt = Jwt::encode($claims, $secret);
ucheck(count(explode('.', $jwt)) === 3, 'JWT has three segments');
$decoded = Jwt::decode($jwt, $secret);
ucheck(($decoded['username'] ?? '') === 'admin' && ($decoded['pwd_ts'] ?? -1) === 0, 'JWT roundtrip keeps claims');
$tampered = $jwt;
$parts = explode('.', $tampered);
$parts[1] = Jwt::b64UrlEncode((string) json_encode(array_merge($claims, ['username' => 'hacker'])));
$threw = false;
try {
    Jwt::decode(implode('.', $parts), $secret);
} catch (RuntimeException $e) {
    $threw = str_contains($e->getMessage(), 'signature');
}
ucheck($threw, 'JWT detects tampered payload');
$expired = Jwt::encode(['username' => 'admin', 'pwd_ts' => 0, 'exp' => time() - 10], $secret);
$threw = false;
try {
    Jwt::decode($expired, $secret);
} catch (RuntimeException $e) {
    $threw = $e->getMessage() === 'token is expired';
}
ucheck($threw, 'JWT rejects expired token with upstream message');
$threw = false;
try {
    Jwt::decode('not.a.jwt', $secret);
} catch (RuntimeException $e) {
    $threw = true;
}
ucheck($threw, 'JWT rejects malformed token');
ucheck(Jwt::b64UrlEncode("\xfb\xff") === '-_8', 'base64url alphabet');

echo "== LocalDriver ==\n";
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-unit-' . bin2hex(random_bytes(4));
mkdir($root . '/sub', 0777, true);
file_put_contents($root . '/a.txt', 'alpha');
file_put_contents($root . '/sub/b.txt', 'beta');
$driver = new LocalDriver();
$driver->init(['addition' => json_encode(['root_folder_path' => $root, 'show_hidden' => true, 'mkdir_perm' => '777']), 'modified' => '']);
$list = $driver->list('/');
$names = array_column(array_map(static fn (Obj $o) => ['name' => $o->name], $list), 'name');
sort($names);
ucheck($names === ['a.txt', 'sub'], 'LocalDriver list root');
$obj = $driver->get('/a.txt');
ucheck($obj->name === 'a.txt' && $obj->size === 5 && !$obj->isDir, 'LocalDriver get file');
$rootObj = $driver->get('/');
ucheck($rootObj->name === 'root' && $rootObj->isDir, 'LocalDriver get root');
$driver->put('/', 'c.txt', $root . '/a.txt', time());
ucheck(is_file($root . '/c.txt') && file_get_contents($root . '/c.txt') === 'alpha', 'LocalDriver put copies content');
$driver->makeDir('/', 'newdir');
ucheck(is_dir($root . '/newdir'), 'LocalDriver makeDir');
$driver->copy('/sub', '/', 'subcopy');
ucheck(file_get_contents($root . '/subcopy/b.txt') === 'beta', 'LocalDriver recursive copy');
$driver->rename('/c.txt', 'renamed.txt');
ucheck(!file_exists($root . '/c.txt') && file_exists($root . '/renamed.txt'), 'LocalDriver rename');
$driver->move('/renamed.txt', '/newdir', 'moved.txt');
ucheck(file_exists($root . '/newdir/moved.txt') && !file_exists($root . '/renamed.txt'), 'LocalDriver move');
$driver->remove('/subcopy', true);
ucheck(!file_exists($root . '/subcopy'), 'LocalDriver recursive remove');
$link = $driver->link('/a.txt', $obj, []);
ucheck(($link['kind'] ?? '') === 'local' && ($link['path'] ?? '') === str_replace('\\', '/', $root) . '/a.txt', 'LocalDriver link returns local path');
$details = $driver->details();
ucheck(is_array($details) && isset($details['total_space'], $details['free_space']), 'LocalDriver details returns disk usage');
$threw = false;
try {
    $driver->copy('/sub', '/sub', 'inner');
} catch (RuntimeException) {
    $threw = true;
}
ucheck($threw, 'LocalDriver refuses copying a folder into itself');
// Hidden files
file_put_contents($root . '/.hidden', 'x');
$d2 = new LocalDriver();
$d2->init(['addition' => json_encode(['root_folder_path' => $root, 'show_hidden' => false]), 'modified' => '']);
$hiddenListed = in_array('.hidden', array_map(static fn (Obj $o) => $o->name, $d2->list('/')), true);
ucheck($hiddenListed === false, 'LocalDriver hides dotfiles when show_hidden=false');
// cleanup
$driver->remove('/newdir', true);
@unlink($root . '/a.txt');
@unlink($root . '/.hidden');
@unlink($root . '/sub/b.txt');
@rmdir($root . '/sub');
@rmdir($root);

echo "== WebDav multistatus parsing ==\n";
$xml = <<<XML
<?xml version="1.0" encoding="utf-8"?>
<d:multistatus xmlns:d="DAV:">
  <d:response>
    <d:href>/dav/</d:href>
    <d:propstat><d:prop><d:resourcetype><d:collection/></d:resourcetype></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
  </d:response>
  <d:response>
    <d:href>/dav/hello%20world.txt</d:href>
    <d:propstat><d:prop><d:resourcetype/><d:getcontentlength>12</d:getcontentlength><d:getlastmodified>Mon, 28 Dec 2026 10:00:00 GMT</d:getlastmodified></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
  </d:response>
  <d:response>
    <d:href>/dav/sub/</d:href>
    <d:propstat><d:prop><d:resourcetype><d:collection/></d:resourcetype></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
  </d:response>
</d:multistatus>
XML;
$rm = new ReflectionMethod(WebDavDriver::class, 'parseMultistatus');
$rm->setAccessible(true);
$entries = $rm->invoke(null, $xml);
ucheck(count($entries) === 3 && $entries[0]['href'] === '/dav/' && $entries[0]['is_dir'] === true, 'multistatus root collection parsed');
ucheck($entries[1]['is_dir'] === false && $entries[1]['size'] === 12 && $entries[1]['modified'] === strtotime('Mon, 28 Dec 2026 10:00:00 GMT'), 'multistatus file entry parsed (size, mtime)');
ucheck($entries[2]['is_dir'] === true, 'multistatus sub collection parsed');

echo "== Sharing path unwrap ==\n";
$svc = (new ReflectionClass(SharingService::class))->newInstanceWithoutConstructor();
$s = ['id' => 'abc', 'files' => ['/a/one', '/b/two.zip'], 'creator' => ['role' => 0, 'base_path' => '/']];
ucheck($svc->unwrapPath($s, '/two.zip/file') === '/b/two.zip/file', 'multi-file share unwrap uses child name mapping');
ucheck($svc->unwrapPath(['id' => 's', 'files' => ['/local/dir'], 'creator' => null], '/file.txt') === '/local/dir/file.txt', 'single-file share unwrap joins path');
$threw = false;
try {
    $svc->unwrapPath($s, '/');
} catch (RuntimeException) {
    $threw = true;
}
ucheck($threw, 'multi-file share root has no unwrap path');

echo "== TOTP & QR ==\n";
ucheck(\OpenList\Auth\Totp::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 59) === '287082', 'TOTP matches RFC 6238 SHA1 test vector (t=59 -> 287082)');
ucheck(\OpenList\Auth\Totp::validate('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', '287082', 0, 59) === true, 'TOTP validate accepts exact code');
ucheck(\OpenList\Auth\Totp::validate('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', '287082', 1, 89) === true, 'TOTP validate accepts previous step within window');
ucheck(\OpenList\Auth\Totp::validate('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', '287082', 0, 90) === false, 'TOTP validate rejects code outside window');
$sec = \OpenList\Auth\Totp::generateSecret();
ucheck(strlen($sec) === 32 && preg_match('/^[A-Z2-7]+$/', $sec) === 1, 'TOTP generateSecret returns 32-char base32 secret', $sec);
ucheck(\OpenList\Auth\Totp::base32Decode(\OpenList\Auth\Totp::base32Encode('hello world!')) === 'hello world!', 'base32 roundtrip');
$uri = \OpenList\Auth\Totp::otpauthUrl($sec, 'admin');
ucheck(str_starts_with($uri, 'otpauth://totp/OpenList:admin?secret=' . $sec . '&issuer=OpenList'), 'otpauth URL format');
$m1 = \OpenList\Support\QrCode::matrix('hello');
ucheck(count($m1) === 21 && count($m1[0]) === 21 && $m1[0][0] === 1 && $m1[0][6] === 1 && $m1[1][0] === 1, 'QR short text uses version 1 (21x21) with finder pattern');
$m2 = \OpenList\Support\QrCode::matrix($uri);
ucheck(count($m2) >= 21 && count($m2) === count($m2[0]), 'QR otpauth URI matrix is square and fits version table');
$svg = \OpenList\Support\QrCode::svgDataUrl($uri);
ucheck(str_starts_with($svg, 'data:image/svg+xml;base64,') && str_contains((string) base64_decode(substr($svg, 26)), '<svg'), 'QR SVG data URL');

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
