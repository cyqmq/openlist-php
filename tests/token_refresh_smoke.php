<?php

declare(strict_types=1);

/**
 * Self-contained smoke test for the portable token refresh facility
 * (TokenRefreshService, bin/refresh_tokens.php, TokenRefreshController).
 *
 * Does not touch App routes or the real repository data directory.
 *
 * Usage: php tests/token_refresh_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Controller\TokenRefreshController;
use OpenList\Driver\AbstractDriver;
use OpenList\Fs\Obj;
use OpenList\Http\Request;
use OpenList\Support\TokenRefreshService;

$passed = 0;
$failed = 0;
function trck(bool $cond, string $label, mixed $debug = null): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS  $label\n";
    } else {
        $failed++;
        echo "  FAIL  $label\n";
        if ($debug !== null) {
            $out = is_string($debug)
                ? $debug
                : json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            echo '        ' . $out . "\n";
        }
    }
}

function trrm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? trrm($p) : @unlink($p);
    }
    @rmdir($dir);
}

function trReq(
    string $method,
    string $path,
    array $query = [],
    array $headers = [],
    string $body = ''
): Request {
    $r = new Request();
    $r->method = $method;
    $r->path = $path;
    $r->rawPath = $path;
    $r->query = $query;
    $r->headers = [];
    foreach ($headers as $k => $v) {
        $r->headers[strtolower((string) $k)] = (string) $v;
    }
    $r->setRawBody($body);
    $r->remoteAddr = '127.0.0.1';
    return $r;
}

function trStub(string $mode, string $bearer = ''): object
{
    return new class($mode, $bearer) extends AbstractDriver {
        private string $mode;
        private string $bearer;

        public function __construct(string $mode, string $bearer)
        {
            $this->mode = $mode;
            $this->bearer = $bearer;
        }

        public static function info(): array
        {
            return self::makeInfo('Stub', [], []);
        }

        public function init(array $storage): void
        {
            parent::init($storage);
            if ($this->mode === 'throw') {
                throw new \RuntimeException(
                    'auth failed: refresh_token=' . ($this->addition['refresh_token'] ?? '')
                    . ' password=' . ($this->addition['password'] ?? '')
                    . ' Authorization: Bearer ' . $this->bearer
                );
            }
        }

        public function checkCookieValid(): array
        {
            return [
                'valid' => false,
                'error' => 'Cookie expired: cookie=' . ($this->addition['cookie'] ?? ''),
            ];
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
    };
}

/** @param array<int,string> $args @return array{code:int,out:string,err:string} */
function trCli(array $args, string $cwd): array
{
    $cmd = [PHP_BINARY];
    $ini = php_ini_loaded_file();
    if (is_string($ini) && $ini !== '') {
        $cmd[] = '-c';
        $cmd[] = $ini;
    }
    $cmd[] = $cwd . '/bin/refresh_tokens.php';
    foreach ($args as $arg) {
        $cmd[] = $arg;
    }
    $proc = @proc_open(
        $cmd,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $cwd,
        null,
        ['bypass_shell' => true]
    );
    if (!is_resource($proc)) {
        return ['code' => -1, 'out' => '', 'err' => 'proc_open failed'];
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return ['code' => $code, 'out' => $out, 'err' => $err];
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-tokenrefresh-' . bin2hex(random_bytes(4));
$data = $tmp . '/data';
$localRoot = $tmp . '/localroot';
mkdir($data, 0777, true);
mkdir($localRoot, 0777, true);

$oldDataEnv = getenv('OPENLIST_DATA');
putenv('OPENLIST_DATA=' . $data);
$_ENV['OPENLIST_DATA'] = $data;
$_SERVER['OPENLIST_DATA'] = $data;

$savedSecretEnv = [];
foreach (['JWT_SECRET', 'CRON_SECRET', 'OPENLIST_CRON_SECRET'] as $name) {
    $savedSecretEnv[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
    unset($_ENV[$name], $_SERVER[$name]);
    putenv($name);
}

$app = App::boot($root);
$service = new TokenRefreshService($app);
$lastFile = $data . '/cache/token_refresh_last.json';

try {
    // ------------------------------------------------------------------
    echo "== Local storage refresh ==\n";
    // ------------------------------------------------------------------
    $idLocal = $app->store->createStorage([
        'mount_path' => '/local',
        'order' => 0,
        'driver' => 'Local',
        'addition' => json_encode(['root_folder_path' => $localRoot]),
        'status' => '',
    ]);

    $r1 = $service->run();
    trck(
        $r1['refreshed'] === 1 && $r1['failed'] === 0 && $r1['total'] === 1 && count($r1['results']) === 1,
        'Local-only run refreshes 1/0/1',
        $r1
    );
    trck(
        ($r1['results'][0]['id'] ?? null) === $idLocal
            && ($r1['results'][0]['mount_path'] ?? null) === '/local'
            && ($r1['results'][0]['driver'] ?? null) === 'Local'
            && ($r1['results'][0]['status'] ?? null) === 'ok',
        'result entry has id/mount_path/driver/status=ok',
        $r1['results'][0] ?? null
    );
    trck(
        is_string($r1['timestamp'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $r1['timestamp']) === 1,
        'summary timestamp is ISO-8601 UTC',
        $r1['timestamp'] ?? null
    );
    trck(
        ($app->store->storageById($idLocal)['status'] ?? '') === 'work',
        'successful storage status is set to work',
        $app->store->storageById($idLocal)['status'] ?? null
    );

    trck(is_file($lastFile), 'last run summary file is written under <data>/cache', $lastFile);
    $lastJson = is_file($lastFile) ? json_decode((string) file_get_contents($lastFile), true) : null;
    trck(
        is_array($lastJson)
            && ($lastJson['refreshed'] ?? null) === 1
            && ($lastJson['failed'] ?? null) === 0
            && ($lastJson['total'] ?? null) === 1
            && count($lastJson['results'] ?? []) === 1
            && ($lastJson['timestamp'] ?? null) === $r1['timestamp'],
        'last summary JSON matches the returned summary',
        $lastJson
    );
    $lastViaHelper = $service->lastResult();
    trck(
        is_array($lastViaHelper) && ($lastViaHelper['refreshed'] ?? null) === 1,
        'lastResult() reads the persisted summary',
        $lastViaHelper
    );

    // ------------------------------------------------------------------
    echo "== CLI ==\n";
    // ------------------------------------------------------------------
    $cli = trCli(['--data=' . $data, '--json'], $root);
    $cliJson = json_decode(trim($cli['out']), true);
    trck($cli['code'] === 0, 'CLI --json exits 0 with Local only', $cli);
    trck(
        is_array($cliJson)
            && ($cliJson['refreshed'] ?? null) === 1
            && ($cliJson['failed'] ?? null) === 0
            && ($cliJson['total'] ?? null) === 1
            && count($cliJson['results'] ?? []) === 1
            && ($cliJson['results'][0]['status'] ?? null) === 'ok'
            && str_contains($cli['out'], '"total":1'),
        'CLI --json prints a valid summary JSON',
        $cli
    );

    $cliOne = trCli(['--data=' . $data, '--json', '--storage-id=' . $idLocal], $root);
    $cliOneJson = json_decode(trim($cliOne['out']), true);
    trck(
        $cliOne['code'] === 0 && is_array($cliOneJson)
            && ($cliOneJson['total'] ?? null) === 1
            && ($cliOneJson['refreshed'] ?? null) === 1
            && ($cliOneJson['results'][0]['id'] ?? null) === $idLocal,
        'CLI --storage-id limits the refresh to one storage',
        $cliOne
    );

    $quiet = trCli(['--data=' . $data, '--quiet'], $root);
    trck(
        $quiet['code'] === 0 && trim($quiet['out']) === '',
        'CLI --quiet suppresses stdout and exits 0',
        $quiet
    );

    // ------------------------------------------------------------------
    echo "== Failing and disabled storages ==\n";
    // ------------------------------------------------------------------
    $idSkip = $app->store->createStorage([
        'mount_path' => '/skip-disabled',
        'order' => 1,
        'driver' => 'WebDav',
        'addition' => json_encode(['address' => '']),
        'status' => 'untouched',
        'disabled' => true,
    ]);
    $idBad = $app->store->createStorage([
        'mount_path' => '/bad-webdav',
        'order' => 2,
        'driver' => 'WebDav',
        'addition' => json_encode(['address' => '']),
        'status' => 'old-status',
    ]);

    $r2 = $service->run();
    trck(
        $r2['refreshed'] === 1 && $r2['failed'] === 1 && $r2['total'] === 2 && count($r2['results']) === 2,
        'run with failing enabled + disabled storages: 1 refreshed, 1 failed, total 2',
        $r2
    );
    $byId = [];
    foreach ($r2['results'] as $res) {
        $byId[(int) ($res['id'] ?? 0)] = $res;
    }
    trck(
        isset($byId[$idBad])
            && ($byId[$idBad]['status'] ?? '') === 'failed'
            && str_contains((string) ($byId[$idBad]['error'] ?? ''), 'address'),
        'WebDav missing address fails with driver init error',
        $byId[$idBad] ?? null
    );
    trck(!isset($byId[$idSkip]), 'disabled storage is not refreshed', array_keys($byId));
    $rowBad = $app->store->storageById($idBad);
    trck(
        ($rowBad['status'] ?? '') !== '' && ($rowBad['status'] ?? '') === ($byId[$idBad]['error'] ?? null),
        'failed storage status records the sanitized error message',
        $rowBad['status'] ?? null
    );
    trck(
        ($app->store->storageById($idSkip)['status'] ?? '') === 'untouched',
        'disabled storage status is left untouched',
        $app->store->storageById($idSkip)['status'] ?? null
    );
    trck(
        ($app->store->storageById($idLocal)['status'] ?? '') === 'work',
        'Local storage remains work after later run',
        $app->store->storageById($idLocal)['status'] ?? null
    );
    $lastAfterBad = json_decode((string) @file_get_contents($lastFile), true);
    trck(
        is_array($lastAfterBad) && ($lastAfterBad['failed'] ?? null) === 1 && ($lastAfterBad['total'] ?? null) === 2,
        'last summary JSON is updated by later runs',
        $lastAfterBad
    );

    // ------------------------------------------------------------------
    echo "== cookie_expired check ==\n";
    // ------------------------------------------------------------------
    $cookieSecret = 'cookie-secret-VALUE-12345';
    $idCookie = $app->store->createStorage([
        'mount_path' => '/cookie',
        'order' => 3,
        'driver' => 'Lanzou',
        'addition' => json_encode(['cookie' => $cookieSecret]),
        'status' => '',
    ]);
    $cookieService = new TokenRefreshService($app, static fn (string $name, $fs): object => trStub('cookie'));
    $r3 = $cookieService->run($idCookie);
    $res3 = $r3['results'][0] ?? [];
    trck(
        $r3['refreshed'] === 0 && $r3['failed'] === 1 && $r3['total'] === 1 && count($r3['results']) === 1,
        'cookie check run counts 0 refreshed, 1 failed, total 1',
        $r3
    );
    trck(($res3['status'] ?? '') === 'cookie_expired', 'invalid public checkCookieValid() yields status cookie_expired', $res3);
    trck(
        isset($res3['error'])
            && !str_contains((string) $res3['error'], $cookieSecret)
            && str_contains((string) $res3['error'], '***'),
        'cookie_expired error is sanitized without leaking cookie value',
        $res3['error'] ?? null
    );
    trck(
        ($app->store->storageById($idCookie)['status'] ?? '') === 'cookie_expired',
        'storage row status is set to cookie_expired',
        $app->store->storageById($idCookie)['status'] ?? null
    );

    // ------------------------------------------------------------------
    echo "== Failure sanitization ==\n";
    // ------------------------------------------------------------------
    $secretRefresh = 'SECRET-REFRESH-XYZ-999';
    $secretPass = 'SECRET-PASS-ABC-777';
    $secretAccess = 'SECRET-ACCESS-555';
    $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.signaturePartABC';
    $idSecret = $app->store->createStorage([
        'mount_path' => '/secret',
        'order' => 4,
        'driver' => 'WebDav',
        'addition' => json_encode([
            'address' => 'https://example.invalid',
            'refresh_token' => $secretRefresh,
            'password' => $secretPass,
            'access_token' => $secretAccess,
        ]),
        'status' => '',
    ]);
    $secretService = new TokenRefreshService($app, static fn (string $name, $fs): object => trStub('throw', $jwt));
    $r4 = $secretService->run($idSecret);
    $res4 = $r4['results'][0] ?? [];
    $err4 = (string) ($res4['error'] ?? '');
    trck(
        $r4['refreshed'] === 0 && $r4['failed'] === 1 && $r4['total'] === 1 && count($r4['results']) === 1,
        'throwing driver counts 1 failed, total 1',
        $r4
    );
    trck(($res4['status'] ?? '') === 'failed', 'throwing driver result status is failed', $res4);
    trck(
        $err4 !== ''
            && !str_contains($err4, $secretRefresh)
            && !str_contains($err4, $secretPass)
            && !str_contains($err4, $secretAccess)
            && !str_contains($err4, 'signaturePartABC')
            && str_contains($err4, '***'),
        'failure error redacts addition secrets and Bearer/JWT tokens',
        $err4
    );
    $rowSecret = $app->store->storageById($idSecret);
    trck(
        ($rowSecret['status'] ?? '') === $err4 && !str_contains((string) ($rowSecret['status'] ?? ''), $secretRefresh),
        'storage status stores the sanitized error message',
        $rowSecret['status'] ?? null
    );
    $r4Json = (string) json_encode($r4, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $lastRaw = (string) @file_get_contents($lastFile);
    trck(
        !str_contains($r4Json, $secretRefresh)
            && !str_contains($r4Json, $secretPass)
            && !str_contains($r4Json, $secretAccess)
            && !str_contains($lastRaw, $secretRefresh)
            && !str_contains($lastRaw, $secretPass)
            && !str_contains($lastRaw, $secretAccess)
            && !str_contains($lastRaw, 'signaturePartABC')
            && !str_contains($lastRaw, $cookieSecret),
        'summary and last-result file do not leak any secrets',
        $lastRaw
    );
    trck(!array_key_exists('addition', $res4), 'result entry never includes the storage addition', array_keys($res4));

    // ------------------------------------------------------------------
    echo "== Cron secret helper ==\n";
    // ------------------------------------------------------------------
    $controller = new TokenRefreshController($app);
    $cronSecret = 'cron-secret-' . bin2hex(random_bytes(8));
    putenv('JWT_SECRET=' . $cronSecret);
    $_ENV['JWT_SECRET'] = $cronSecret;
    $_SERVER['JWT_SECRET'] = $cronSecret;

    trck(
        $controller->isCronAuthorized(trReq('POST', '/api/task/refresh', [], ['X-Cron-Secret' => $cronSecret])),
        'X-Cron-Secret header matching JWT_SECRET is authorized'
    );
    trck(
        $controller->cronSecret(trReq('POST', '/api/task/refresh', [], ['X-Cron-Secret' => $cronSecret])),
        'cronSecret() alias returns the same authorization result'
    );
    trck(
        !$controller->isCronAuthorized(trReq('POST', '/api/task/refresh', [], ['X-Cron-Secret' => 'wrong-secret'])),
        'wrong X-Cron-Secret header is rejected'
    );
    trck(
        !$controller->isCronAuthorized(trReq('POST', '/api/task/refresh')),
        'request without any cron secret is rejected'
    );
    trck(
        $controller->isCronAuthorized(trReq(
            'POST',
            '/api/task/refresh',
            [],
            ['Content-Type' => 'application/json'],
            (string) json_encode(['cron_secret' => $cronSecret])
        )),
        'JSON body cron_secret matching JWT_SECRET is authorized'
    );
    trck(
        $controller->isCronAuthorized(trReq(
            'POST',
            '/api/task/refresh',
            [],
            ['Content-Type' => 'application/json'],
            (string) json_encode(['secret' => $cronSecret])
        )),
        'JSON body secret matching JWT_SECRET is authorized'
    );
    trck(
        !$controller->isCronAuthorized(trReq(
            'POST',
            '/api/task/refresh',
            [],
            ['Content-Type' => 'application/json'],
            (string) json_encode(['cron_secret' => 'wrong-secret'])
        )),
        'JSON body wrong secret is rejected'
    );
    trck(
        $controller->isCronAuthorized(trReq('POST', '/api/task/refresh', ['cron_secret' => $cronSecret])),
        'query cron_secret matching JWT_SECRET is authorized'
    );
    trck(
        $controller->isCronAuthorized(trReq('POST', '/api/task/refresh', ['secret' => $cronSecret])),
        'query secret matching JWT_SECRET is authorized'
    );
    trck(
        !$controller->isCronAuthorized(trReq('POST', '/api/task/refresh', ['cron_secret' => 'wrong-secret'])),
        'query wrong secret is rejected'
    );
    trck(
        !$controller->isCronAuthorized(trReq(
            'POST',
            '/api/task/refresh',
            [],
            ['Content-Type' => 'application/json'],
            (string) json_encode(['cron_secret' => ['not-a-string']])
        )),
        'non-string body secret is rejected'
    );

    // Config jwt_secret fallback when env secret is not configured.
    unset($_ENV['JWT_SECRET'], $_SERVER['JWT_SECRET']);
    putenv('JWT_SECRET');
    $cfgSecret = $app->config->jwtSecret();
    trck($cfgSecret !== '', 'config jwt_secret exists for fallback test', $cfgSecret === '');
    trck(
        $controller->isCronAuthorized(trReq('POST', '/api/task/refresh', [], ['X-Cron-Secret' => $cfgSecret])),
        'config jwt_secret fallback authorizes header'
    );
    trck(
        !$controller->isCronAuthorized(trReq('POST', '/api/task/refresh', [], ['X-Cron-Secret' => $cronSecret])),
        'previous env secret is rejected once env is cleared'
    );

    // Restore env secret for controller handle tests.
    putenv('JWT_SECRET=' . $cronSecret);
    $_ENV['JWT_SECRET'] = $cronSecret;
    $_SERVER['JWT_SECRET'] = $cronSecret;

    // ------------------------------------------------------------------
    echo "== Controller responses ==\n";
    // ------------------------------------------------------------------
    $okResp = $controller->refresh(trReq('POST', '/api/admin/token/refresh', ['storage_id' => (string) $idLocal]));
    $okJson = json_decode($okResp->body, true);
    trck(
        $okResp->status === 200
            && ($okJson['code'] ?? null) === 200
            && ($okJson['message'] ?? null) === 'token refresh executed'
            && ($okJson['data']['refreshed'] ?? null) === 1
            && ($okJson['data']['failed'] ?? null) === 0
            && ($okJson['data']['total'] ?? null) === 1
            && count($okJson['data']['results'] ?? []) === 1
            && is_string($okJson['data']['last_refresh_at'] ?? null),
        'refresh() success returns code 200 + message + data',
        $okJson
    );

    $badResp = $controller->refresh(trReq('POST', '/api/admin/token/refresh', ['storage_id' => (string) $idBad]));
    $badJson = json_decode($badResp->body, true);
    trck(
        $badResp->status === 500
            && ($badJson['code'] ?? null) === 500
            && ($badJson['message'] ?? null) === 'token refresh failed: 1/1 storage(s) failed'
            && ($badJson['data']['refreshed'] ?? null) === 0
            && ($badJson['data']['failed'] ?? null) === 1
            && ($badJson['data']['total'] ?? null) === 1
            && count($badJson['data']['results'] ?? []) === 1
            && is_string($badJson['data']['last_refresh_at'] ?? null),
        'refresh() failure returns HTTP/code 500 + Worker message + data',
        ['status' => $badResp->status, 'body' => $badJson]
    );

    $handleCron = $controller->handle(trReq(
        'POST',
        '/api/task/refresh',
        ['storage_id' => (string) $idLocal],
        ['X-Cron-Secret' => $cronSecret]
    ));
    $handleCronJson = json_decode($handleCron->body, true);
    trck(
        $handleCron->status === 200
            && ($handleCronJson['code'] ?? null) === 200
            && ($handleCronJson['data']['refreshed'] ?? null) === 1,
        'handle() allows cron secret and executes refresh',
        $handleCronJson
    );

    $handleNoAuth = $controller->handle(trReq('POST', '/api/task/refresh', ['storage_id' => (string) $idLocal]));
    $handleNoAuthJson = json_decode($handleNoAuth->body, true);
    trck(
        in_array($handleNoAuthJson['code'] ?? null, [401, 403], true),
        'handle() rejects unauthenticated/non-admin requests with code 401/403',
        $handleNoAuthJson
    );

    $handleNoCron = $controller->handle(
        trReq('POST', '/api/task/refresh', ['storage_id' => (string) $idLocal], ['X-Cron-Secret' => $cronSecret]),
        false
    );
    $handleNoCronJson = json_decode($handleNoCron->body, true);
    trck(
        in_array($handleNoCronJson['code'] ?? null, [401, 403], true),
        'handle($request, false) does not accept the cron secret',
        $handleNoCronJson
    );
} finally {
    foreach ($savedSecretEnv as $name => [$g, $e, $s]) {
        if ($g === false) {
            putenv($name);
        } else {
            putenv($name . '=' . $g);
        }
        if ($e === null) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $e;
        }
        if ($s === null) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $s;
        }
    }
    if ($oldDataEnv === false) {
        putenv('OPENLIST_DATA');
        unset($_ENV['OPENLIST_DATA'], $_SERVER['OPENLIST_DATA']);
    } else {
        putenv('OPENLIST_DATA=' . $oldDataEnv);
        $_ENV['OPENLIST_DATA'] = $oldDataEnv;
        $_SERVER['OPENLIST_DATA'] = $oldDataEnv;
    }
    unset(
        $app,
        $service,
        $cookieService,
        $secretService,
        $controller,
        $okResp,
        $badResp,
        $handleCron,
        $handleNoAuth,
        $handleNoCron
    );
    gc_collect_cycles();
    trrm($tmp);
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
