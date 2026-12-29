<?php

declare(strict_types=1);

/**
 * End-to-end test for OIDC SSO login.
 * Needs tests/mock_oidc.php running at http://127.0.0.1:5256.
 * Usage: php tests/sso_smoke.php [base] [admin_password] [oidc_base]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$oidcBase = rtrim($argv[3] ?? 'http://127.0.0.1:5256', '/');

$passed = 0;
$failed = 0;
function scheck2(bool $cond, string $label, mixed $debug = null): void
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
function sreq2(string $method, string $url, mixed $json = null, array $headers = []): array
{
    $ch = curl_init($url);
    $rh = [];
    $list = [];
    foreach ($headers as $k => $v) {
        $list[] = "$k: $v";
    }
    if ($json !== null) {
        $list[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $list,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
            $line = trim($line);
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $rh = ['@status' => $m[1]];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $rh[strtolower(trim($k))] = trim($v);
            }
            return strlen($line) + 2;
        },
    ]);
    $body = curl_exec($ch);
    curl_close($ch);
    return ['status' => (int) ($rh['@status'] ?? 0), 'headers' => $rh, 'body' => (string) $body, 'json' => json_decode((string) $body, true)];
}
function sapi2(string $method, string $path, mixed $json = null, string $tok = ''): array
{
    global $base, $token;
    return sreq2($method, $base . $path, $json, ['Authorization' => $tok !== '' ? $tok : $token]);
}
function sdelUsers(): void
{
    foreach (sapi2('GET', '/api/admin/user/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $u) {
        if (in_array($u['username'] ?? '', ['oidcuser', 'newuser'], true)) {
            sapi2('POST', '/api/admin/user/delete?id=' . $u['id']);
        }
    }
}
function sstartState(): array
{
    global $base;
    $r = sreq2('GET', $base . '/api/auth/sso?method=login');
    parse_str((string) parse_url((string) ($r['headers']['location'] ?? ''), PHP_URL_QUERY), $q);
    return [$r, $q];
}

$login = sreq2('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
scheck2($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}
sdelUsers();
sapi2('POST', '/api/admin/setting/save', [['key' => 'sso_login_enabled', 'value' => 'false']]);
$r = sreq2('GET', $base . '/api/auth/sso?method=login');
scheck2(($r['json']['code'] ?? 0) === 403, 'SSO login disabled by default', $r['json'] ?? $r['body']);

sapi2('POST', '/api/admin/setting/save', [
    ['key' => 'sso_login_enabled', 'value' => 'true'],
    ['key' => 'sso_login_platform', 'value' => 'OIDC'],
    ['key' => 'sso_client_id', 'value' => 'test-client'],
    ['key' => 'sso_client_secret', 'value' => 'test-secret'],
    ['key' => 'sso_endpoint_name', 'value' => $oidcBase],
    ['key' => 'sso_auto_register', 'value' => 'true'],
    ['key' => 'sso_postmessage_origin', 'value' => 'https://frontend.example.test/'],
]);
[$r, $q] = sstartState();
$loc = (string) ($r['headers']['location'] ?? '');
scheck2($r['status'] === 302 && str_starts_with($loc, $oidcBase . '/authorize?') && ($q['client_id'] ?? '') === 'test-client' && ($q['response_type'] ?? '') === 'code' && str_contains((string) ($q['redirect_uri'] ?? ''), '/api/auth/sso_callback') && strlen((string) ($q['state'] ?? '')) === 16, 'SSO redirect builds OIDC authorize URL with state/redirect_uri', ['loc' => $loc, 'q' => $q]);

echo "== Callback / auto register ==\n";
$state = (string) $q['state'];
$r = sreq2('GET', $base . '/api/auth/sso_callback?method=login&code=good-code&state=' . rawurlencode($state));
$html = $r['body'];
preg_match('/postMessage\((\{.*?\}),/', $html, $m);
$payload = isset($m[1]) ? json_decode($m[1], true) : null;
$ssoToken = (string) ($payload['token'] ?? '');
scheck2($r['status'] === 200 && ($payload['username'] ?? '') === 'oidcuser' && ($payload['sso_id'] ?? '') === 'sub-123' && $ssoToken !== '' && str_contains($html, '"https://frontend.example.test"') && str_contains($html, 'window.close()'), 'callback exchanges code, fetches userinfo and returns postMessage HTML', $html);
$r = sapi2('GET', '/api/me', null, $ssoToken);
scheck2(($r['json']['data']['username'] ?? '') === 'oidcuser', 'SSO-issued JWT authenticates /api/me', $r['json'] ?? $r['body']);
$found = null;
foreach (sapi2('GET', '/api/admin/user/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $u) {
    if (($u['username'] ?? '') === 'oidcuser') {
        $found = $u;
    }
}
scheck2($found !== null && ($found['sso_id'] ?? '') === 'sub-123' && (int) ($found['role'] ?? -1) === 0, 'auto-registered user stores sso_id and general role', $found);

// second login reuses user
[$r, $q] = sstartState();
$r = sreq2('GET', $base . '/api/auth/sso_callback?method=login&code=good-code&state=' . rawurlencode((string) $q['state']));
$count = 0;
foreach (sapi2('GET', '/api/admin/user/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $u) {
    if (($u['username'] ?? '') === 'oidcuser') {
        $count++;
    }
}
scheck2($r['status'] === 200 && $count === 1 && str_contains($r['body'], '"username":"oidcuser"'), 'second SSO login reuses existing sso_id user', $r['body']);

// auto register disabled
sapi2('POST', '/api/admin/setting/save', [['key' => 'sso_auto_register', 'value' => 'false']]);
[$r, $q] = sstartState();
$r = sreq2('GET', $base . '/api/auth/sso_callback?method=login&code=new-code&state=' . rawurlencode((string) $q['state']));
scheck2(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'not registered'), 'auto register disabled rejects unknown SSO user', $r['json'] ?? $r['body']);
$exists = false;
foreach (sapi2('GET', '/api/admin/user/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $u) {
    if (($u['username'] ?? '') === 'newuser') {
        $exists = true;
    }
}
scheck2(!$exists, 'rejected SSO user was not created');

sapi2('POST', '/api/admin/setting/save', [['key' => 'sso_auto_register', 'value' => 'true']]);
[$r, $q] = sstartState();
$r = sreq2('GET', $base . '/api/auth/sso_callback?method=login&code=new-code&state=' . rawurlencode((string) $q['state']));
scheck2($r['status'] === 200 && str_contains($r['body'], '"username":"newuser"') && str_contains($r['body'], '"sso_id":"sub-999"'), 'auto register creates second SSO user', $r['body']);

echo "== Error handling ==\n";
$r = sreq2('GET', $base . '/api/auth/sso_callback?method=login&code=good-code&state=badstate');
scheck2(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'state'), 'invalid state rejected', $r['json'] ?? $r['body']);
[$r, $q] = sstartState();
$r = sreq2('GET', $base . '/api/auth/sso_callback?method=login&code=bad-code&state=' . rawurlencode((string) $q['state']));
scheck2(($r['json']['code'] ?? 0) === 400, 'token exchange failure rejected', $r['json'] ?? $r['body']);
[$r, $q] = sstartState();
$r = sreq2('GET', $base . '/api/auth/sso_callback?method=login&code=badid-code&state=' . rawurlencode((string) $q['state']));
scheck2(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'id_token'), 'invalid id_token signature rejected', $r['json'] ?? $r['body']);
$r = sreq2('GET', $base . '/api/auth/sso?method=login');
$r2 = sreq2('GET', $base . '/api/auth/sso_callback');
scheck2(($r2['json']['code'] ?? 0) === 400, 'callback without state/code rejected', $r2['json'] ?? $r2['body']);

echo "== Google/Microsoft platform -> OIDC discovery ==\n";
sapi2('POST', '/api/admin/setting/save', [['key' => 'sso_login_platform', 'value' => 'Google'], ['key' => 'sso_endpoint_name', 'value' => $oidcBase]]);
[$r, $q] = sstartState();
$r2 = sreq2('GET', $base . '/api/auth/sso_callback?method=login&code=good-code&state=' . rawurlencode((string) ($q['state'] ?? '')));
scheck2($r['status'] === 302 && str_starts_with((string) ($r['headers']['location'] ?? ''), $oidcBase . '/authorize?') && $r2['status'] === 200 && str_contains($r2['body'], '"username":"oidcuser"'), 'Google platform uses OIDC discovery/token/userinfo flow', ['loc' => $r['headers']['location'] ?? '', 'body' => $r2['body']]);
sapi2('POST', '/api/admin/setting/save', [['key' => 'sso_login_platform', 'value' => 'OIDC']]);

sapi2('POST', '/api/admin/setting/save', [['key' => 'sso_login_enabled', 'value' => 'false']]);
sdelUsers();
scheck2(true, 'cleanup complete');
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
