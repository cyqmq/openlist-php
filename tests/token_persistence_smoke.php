<?php

declare(strict_types=1);

/**
 * Unit/integration test for AbstractDriver::persistAddition (rotated token
 * persistence back into the storage row). Uses a temporary data directory.
 *
 * Usage: php tests/token_persistence_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Driver\AbstractDriver;
use OpenList\Driver\ProtonDriveDriver;
use OpenList\Driver\WeiyunDriver;
use OpenList\Fs\Obj;

$passed = 0;
$failed = 0;
function tpck(bool $cond, string $label, mixed $debug = null): void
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

function tprm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? tprm($p) : @unlink($p);
    }
    @rmdir($dir);
}

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-token-' . bin2hex(random_bytes(4));
mkdir($tmp, 0777, true);
putenv('OPENLIST_DATA=' . $tmp);
$_ENV['OPENLIST_DATA'] = $tmp;
$_SERVER['OPENLIST_DATA'] = $tmp;
$oldData = getenv('OPENLIST_DATA');

$app = App::boot(dirname(__DIR__));
$id = $app->store->createStorage([
    'mount_path' => '/toktest',
    'order' => 0,
    'driver' => 'Local',
    'addition' => json_encode(['root_folder_path' => $tmp, 'refresh_token' => 'old-refresh', 'keep_me' => 'yes']),
    'status' => 'old-status',
]);
tpck($id > 0, 'temp data dir creates a storage row for persistence test', $id);
$row = $app->store->storageById($id);

$driver = new class extends AbstractDriver {
    public static function info(): array
    {
        return self::makeInfo('Stub', [], []);
    }
    public function list(string $dir): array
    {
        return [];
    }
    public function get(string $path): Obj
    {
        throw new \RuntimeException('not found');
    }
    public function link(string $path, Obj $file, array $args = []): array
    {
        return [];
    }
    /** @param array<string,mixed> $fields */
    public function saveFields(array $fields, ?string $status = null): void
    {
        $this->persistAddition($fields, $status);
    }
};
$driver->init($row);
$driver->saveFields(['refresh_token' => 'rotated-1', 'access_token' => 'access-1']);
$after = $app->store->storageById($id);
$add = json_decode((string) ($after['addition'] ?? '{}'), true);
tpck(($add['refresh_token'] ?? '') === 'rotated-1', 'rotated refresh_token is written back to storage row');
tpck(($add['access_token'] ?? '') === 'access-1', 'rotated access_token is written back to storage row');
tpck(($add['keep_me'] ?? '') === 'yes' && ($add['root_folder_path'] ?? '') === $tmp, 'unrelated addition fields are preserved during merge');
tpck(($after['status'] ?? '') === 'old-status', 'status unchanged when not supplied');

$driver->saveFields(['refresh_token' => 'rotated-2'], 'work');
$after2 = $app->store->storageById($id);
$add2 = json_decode((string) ($after2['addition'] ?? '{}'), true);
tpck(($add2['refresh_token'] ?? '') === 'rotated-2' && ($add2['access_token'] ?? '') === 'access-1', 'subsequent rotation merges without dropping previous token fields');
tpck(($after2['status'] ?? '') === 'work', 'optional status is persisted');

// Async DB view (new Store instance) sees the change, simulating next request.
$row3 = (new \OpenList\Support\Store(\OpenList\Support\Config::load(dirname(__DIR__))))->storageById($id);
$add3 = json_decode((string) ($row3['addition'] ?? '{}'), true);
tpck(($add3['refresh_token'] ?? '') === 'rotated-2' && ($add3['keep_me'] ?? '') === 'yes', 'fresh Store/Config read sees persisted rotated token');

$unknown = new class extends AbstractDriver {
    public static function info(): array
    {
        return self::makeInfo('Stub2', [], []);
    }
    public function list(string $dir): array
    {
        return [];
    }
    public function get(string $path): Obj
    {
        throw new \RuntimeException('not found');
    }
    public function link(string $path, Obj $file, array $args = []): array
    {
        return [];
    }
    public function save(): void
    {
        $this->persistAddition(['refresh_token' => 'x']);
    }
};
$unknown->init(['id' => 999999, 'addition' => '{}']);
$noThrow = true;
try {
    $unknown->save();
} catch (\Throwable) {
    $noThrow = false;
}
tpck($noThrow, 'persistAddition for a missing/unknown storage id is a safe no-op');

// Weiyun cookie rotation (setCookie) writes the merged cookie string back.
$rpStorage = new ReflectionProperty(AbstractDriver::class, 'storage');
$rpStorage->setAccessible(true);
$rpAddition = new ReflectionProperty(AbstractDriver::class, 'addition');
$rpAddition->setAccessible(true);
$wy = new WeiyunDriver();
$rpStorage->setValue($wy, ['id' => $id, 'addition' => '{}']);
$rpAddition->setValue($wy, ['root_folder_id' => 'keep-root']);
$setCookie = new ReflectionMethod(WeiyunDriver::class, 'setCookie');
$setCookie->setAccessible(true);
$setCookie->invoke($wy, 'wy_uf', '1');
$rowWy = $app->store->storageById($id);
$addWy = json_decode((string) ($rowWy['addition'] ?? '{}'), true);
tpck(($addWy['cookies'] ?? '') === 'wy_uf=1' && ($addWy['keep_me'] ?? '') === 'yes' && ($addWy['refresh_token'] ?? '') === 'rotated-2', 'Weiyun rotated cookies persist and do not drop existing DB addition fields', $addWy);

// Proton Drive reusable credentials are persisted as a JSON string with base64 salted key pass.
$pd = new ProtonDriveDriver();
$rpStorage->setValue($pd, ['id' => $id, 'addition' => '{}']);
$rpAddition->setValue($pd, ['email' => 'keep@example.com']);
foreach (['uid' => 'UID-1', 'accessToken' => 'ACCESS-1', 'refreshToken' => 'REFRESH-1'] as $prop => $val) {
    $rp = new ReflectionProperty(ProtonDriveDriver::class, $prop);
    $rp->setAccessible(true);
    $rp->setValue($pd, $val);
}
$saltedProp = new ReflectionProperty(ProtonDriveDriver::class, 'saltedKeyPass');
$saltedProp->setAccessible(true);
$saltedProp->setValue($pd, str_repeat('k', 31));
$persistCred = new ReflectionMethod(ProtonDriveDriver::class, 'persistReusableCredential');
$persistCred->setAccessible(true);
$persistCred->invoke($pd);
$rowPd = $app->store->storageById($id);
$addPd = json_decode((string) ($rowPd['addition'] ?? '{}'), true);
$cred = json_decode((string) ($addPd['ReusableCredential'] ?? ''), true);
tpck(is_array($cred)
    && ($cred['uid'] ?? '') === 'UID-1'
    && ($cred['access_token'] ?? '') === 'ACCESS-1'
    && ($cred['refresh_token'] ?? '') === 'REFRESH-1'
    && base64_decode((string) ($cred['salted_key_pass'] ?? ''), true) === str_repeat('k', 31)
    && ($addPd['keep_me'] ?? '') === 'yes'
    && ($addPd['cookies'] ?? '') === 'wy_uf=1',
    'Proton Drive reusable credential is persisted without dropping existing DB addition fields',
    $addPd);

tprm($tmp);

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
