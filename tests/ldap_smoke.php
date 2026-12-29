<?php

declare(strict_types=1);

/**
 * End-to-end test for LDAP login (pure-PHP LDAP simple bind client).
 * Needs tests/mock_ldap.php running on 127.0.0.1:13890.
 * Usage: php tests/ldap_smoke.php [base] [admin_password]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';

$passed = 0;
$failed = 0;
function lcheck(bool $cond, string $label, mixed $debug = null): void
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
function lreq(string $method, string $url, mixed $json = null, array $headers = []): array
{
    $ch = curl_init($url);
    $list = [];
    foreach ($headers as $k => $v) {
        $list[] = "$k: $v";
    }
    if ($json !== null) {
        $list[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $list]);
    $body = curl_exec($ch);
    curl_close($ch);
    return ['body' => (string) $body, 'json' => json_decode((string) $body, true)];
}
function lapi(string $method, string $path, mixed $json = null, string $tok = ''): array
{
    global $base, $token;
    return lreq($method, $base . $path, $json, ['Authorization' => $tok !== '' ? $tok : $token]);
}
function ldeleteAlice(): void
{
    foreach (lapi('GET', '/api/admin/user/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $u) {
        if (($u['username'] ?? '') === 'alice') {
            lapi('POST', '/api/admin/user/delete?id=' . $u['id']);
        }
    }
}

$login = lreq('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
lcheck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}

ldeleteAlice();
lapi('POST', '/api/admin/setting/save', [['key' => 'ldap_login_enabled', 'value' => 'false']]);
$r = lreq('POST', $base . '/api/auth/login/ldap', ['username' => 'alice', 'password' => 'alicepass']);
lcheck(($r['json']['code'] ?? 0) === 403 && str_contains((string) ($r['json']['message'] ?? ''), 'ldap is not enabled'), 'LDAP login disabled by default', $r['json'] ?? $r['body']);

$r = lapi('POST', '/api/admin/setting/save', [
    ['key' => 'ldap_login_enabled', 'value' => 'true'],
    ['key' => 'ldap_server', 'value' => 'ldap://127.0.0.1:13890'],
    ['key' => 'ldap_manager_dn', 'value' => 'cn=admin,dc=example,dc=com'],
    ['key' => 'ldap_manager_password', 'value' => 'managerpass'],
    ['key' => 'ldap_user_search_base', 'value' => 'ou=users,dc=example,dc=com'],
    ['key' => 'ldap_user_search_filter', 'value' => '(uid=%s)'],
    ['key' => 'ldap_default_dir', 'value' => '/ldapdir'],
    ['key' => 'ldap_default_permission', 'value' => '0'],
]);
lcheck(($r['json']['code'] ?? 0) === 200, 'save LDAP settings', $r['json'] ?? $r['body']);
$r = lreq('GET', $base . '/api/public/settings');
lcheck(($r['json']['data']['ldap_login_enabled'] ?? '') === 'true' && ($r['json']['data']['ldap_login_tips'] ?? '') === 'login with ldap', 'public settings expose ldap_login_enabled/tips only', $r['json']['data'] ?? $r['body']);

echo "== LDAP bind / search / auto register ==\n";
$r = lreq('POST', $base . '/api/auth/login/ldap', ['username' => 'alice', 'password' => 'wrong-password']);
lcheck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'Invalid username or password'), 'wrong LDAP password rejected with 400', $r['json'] ?? $r['body']);

$r = lreq('POST', $base . '/api/auth/login/ldap', ['username' => 'alice', 'password' => 'alicepass']);
$aliceToken = (string) ($r['json']['data']['token'] ?? '');
lcheck(($r['json']['code'] ?? 0) === 200 && $aliceToken !== '', 'valid LDAP credentials bind and return JWT', $r['json'] ?? $r['body']);
$r = lapi('GET', '/api/me', null, $aliceToken);
lcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['username'] ?? '') === 'alice' && ($r['json']['data']['base_path'] ?? '') === '/ldapdir' && (int) ($r['json']['data']['role'] ?? -1) === 0, 'LDAP auto-registered user uses default dir/permission/role and token works', $r['json'] ?? $r['body']);

$r = lreq('POST', $base . '/api/auth/login/ldap', ['username' => 'nobody', 'password' => 'whatever']);
lcheck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'Invalid username or password'), 'unknown LDAP user rejected', $r['json'] ?? $r['body']);
$r = lreq('POST', $base . '/api/auth/login/ldap', ['username' => 'alice', 'password' => 'alicepass']);
lcheck(($r['json']['code'] ?? 0) === 200, 'second LDAP login reuses existing user', $r['json'] ?? $r['body']);

// Disallow LDAP for the existing user
$aliceId = 0;
foreach (lapi('GET', '/api/admin/user/list?page=1&per_page=100')['json']['data']['content'] ?? [] as $u) {
    if (($u['username'] ?? '') === 'alice') {
        $aliceId = (int) $u['id'];
    }
}
$r = lapi('POST', '/api/admin/user/update', [
    'id' => $aliceId, 'username' => 'alice', 'base_path' => '/ldapdir', 'role' => 0,
    'disabled' => false, 'permission' => 0, 'allow_ldap' => false,
]);
$r2 = lreq('POST', $base . '/api/auth/login/ldap', ['username' => 'alice', 'password' => 'alicepass']);
lcheck(($r['json']['code'] ?? 0) === 200 && ($r2['json']['code'] ?? 0) === 403 && str_contains((string) ($r2['json']['message'] ?? ''), 'not allowed'), 'existing user with allow_ldap=false cannot use LDAP login', $r2['json'] ?? $r2['body']);

echo "== LDAP StartTLS / LDAPS ==\n";
lapi('POST', '/api/admin/user/update', [
    'id' => $aliceId, 'username' => 'alice', 'base_path' => '/ldapdir', 'role' => 0,
    'disabled' => false, 'permission' => 0, 'allow_ldap' => true,
]);
lapi('POST', '/api/admin/setting/save', [
    ['key' => 'ldap_server', 'value' => 'ldap://127.0.0.1:13891'],
    ['key' => 'ldap_start_tls', 'value' => 'true'],
    ['key' => 'ldap_skip_tls_verify', 'value' => 'true'],
]);
$r = lreq('POST', $base . '/api/auth/login/ldap', ['username' => 'alice', 'password' => 'alicepass']);
lcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['token'] ?? '') !== '', 'LDAP StartTLS with skip_tls_verify accepts self-signed server', $r['json'] ?? $r['body']);
lapi('POST', '/api/admin/setting/save', [['key' => 'ldap_skip_tls_verify', 'value' => 'false']]);
$r = lreq('POST', $base . '/api/auth/login/ldap', ['username' => 'alice', 'password' => 'alicepass']);
lcheck(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'ldap error'), 'LDAP StartTLS verifies certificate by default', $r['json'] ?? $r['body']);
lapi('POST', '/api/admin/setting/save', [
    ['key' => 'ldap_server', 'value' => 'ldaps://127.0.0.1:13892'],
    ['key' => 'ldap_start_tls', 'value' => 'false'],
    ['key' => 'ldap_skip_tls_verify', 'value' => 'true'],
]);
$r = lreq('POST', $base . '/api/auth/login/ldap', ['username' => 'alice', 'password' => 'alicepass']);
lcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['token'] ?? '') !== '', 'LDAPS with skip_tls_verify accepts self-signed server', $r['json'] ?? $r['body']);
lapi('POST', '/api/admin/setting/save', [['key' => 'ldap_start_tls', 'value' => 'false'], ['key' => 'ldap_skip_tls_verify', 'value' => 'false']]);

$r = lapi('POST', '/api/admin/setting/save', [['key' => 'ldap_login_enabled', 'value' => 'false']]);
ldeleteAlice();
lcheck(true, 'cleanup complete');
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
