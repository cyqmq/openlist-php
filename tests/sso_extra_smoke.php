<?php

declare(strict_types=1);

/**
 * SSO coverage for Dingtalk/Feishu/Casdoor, get_sso_id binding proofs and
 * sso_get_token/compatibility mode. Needs mock_sso.php on 127.0.0.1:5260.
 */
$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$pw = $argv[2] ?? 'admin123';
$mock = rtrim($argv[3] ?? 'http://127.0.0.1:5260', '/');
$pass = 0;
$fail = 0;
function ck(bool $cond, string $label, mixed $debug = null): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $label\n"; }
    else { $fail++; echo "  FAIL  $label\n"; if ($debug !== null) echo '        ' . (is_string($debug) ? $debug : json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n"; }
}
function rq(string $m, string $u, mixed $j = null, array $h = []): array
{
    $ch = curl_init($u);
    $rh = [];
    $list = [];
    foreach ($h as $k => $v) {
        $list[] = is_int($k) ? (string) $v : "$k: $v";
    }
    if ($j !== null) {
        $list[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $list,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
            $line = trim($line);
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $mm)) { $rh = ['@status' => $mm[1]]; }
            elseif (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $k = strtolower(trim($k)); $rh[$k] = isset($rh[$k]) ? $rh[$k] . "\n" . trim($v) : trim($v); }
            return strlen($line) + 2;
        },
    ]);
    $b = curl_exec($ch);
    curl_close($ch);
    return ['status' => (int) ($rh['@status'] ?? 0), 'headers' => $rh, 'body' => (string) $b, 'json' => json_decode((string) $b, true)];
}
function api(string $m, string $p, mixed $j = null, string $tok = ''): array
{
    global $base, $token;
    return rq($m, $base . $p, $j, ['Authorization: ' . ($tok !== '' ? $tok : $token)]);
}
function ssSave(array $items): void { api('POST', '/api/admin/setting/save', $items); }
function parsePayload(string $body): array
{
    if (preg_match('/postMessage\((\{.*?\}),/', $body, $m)) {
        $d = json_decode($m[1], true);
        return is_array($d) ? $d : [];
    }
    return [];
}
function cleanUsers(): void
{
    foreach (api('GET', '/api/admin/user/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $u) {
        if (in_array($u['username'] ?? '', ['dinguser', 'feishuuser', 'casuser', 'binduser', 'binduser2'], true)) {
            api('POST', '/api/admin/user/delete?id=' . $u['id']);
        }
    }
}
$login = rq('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $pw . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
ck($token !== '', 'admin login');
if ($token === '') exit(1);
cleanUsers();
ssSave([
    ['key' => 'sso_login_enabled', 'value' => 'true'],
    ['key' => 'sso_client_id', 'value' => 'test-client'],
    ['key' => 'sso_client_secret', 'value' => 'test-secret'],
    ['key' => 'sso_endpoint_name', 'value' => $mock],
    ['key' => 'sso_auto_register', 'value' => 'true'],
    ['key' => 'sso_default_dir', 'value' => '/sso'],
    ['key' => 'sso_default_permission', 'value' => '4'],
    ['key' => 'sso_postmessage_origin', 'value' => 'https://front.example.test'],
    ['key' => 'sso_compatibility_mode', 'value' => 'false'],
]);

$r = rq('POST', $base . '/api/auth/login/hash', ['username' => 'binduser', 'password' => hash('sha256', 'bindpass-https://github.com/alist-org/alist')]);
api('POST', '/api/admin/user/create', ['username' => 'binduser', 'password' => 'bindpass', 'role' => 0]);
api('POST', '/api/admin/user/create', ['username' => 'binduser2', 'password' => 'bindpass', 'role' => 0]);
$lb = rq('POST', $base . '/api/auth/login/hash', ['username' => 'binduser', 'password' => hash('sha256', 'bindpass-https://github.com/alist-org/alist')]);
$bindTok = (string) ($lb['json']['data']['token'] ?? '');
$lb2 = rq('POST', $base . '/api/auth/login/hash', ['username' => 'binduser2', 'password' => hash('sha256', 'bindpass-https://github.com/alist-org/alist')]);
$bindTok2 = (string) ($lb2['json']['data']['token'] ?? '');
ck($bindTok !== '' && $bindTok2 !== '', 'created binding test users');

echo "== Feishu ==\n";
ssSave([['key' => 'sso_login_platform', 'value' => 'Feishu']]);
$r = rq('GET', $base . '/api/auth/sso?method=login');
$loc = (string) ($r['headers']['location'] ?? '');
parse_str((string) parse_url($loc, PHP_URL_QUERY), $q);
ck($r['status'] === 302 && str_starts_with($loc, $mock . '/open-apis/authen/v1/authorize?') && ($q['client_id'] ?? '') === 'test-client' && ($q['redirect_uri'] ?? '') !== '' && strlen((string) ($q['state'] ?? '')) === 16, 'Feishu redirect builds authorize URL', $loc);
$r = rq('GET', $base . '/api/auth/sso_callback?method=login&code=feishu-code&state=' . rawurlencode((string) ($q['state'] ?? '')));
$pl = parsePayload($r['body']);
ck(($pl['username'] ?? '') === 'feishuuser' && ($pl['sso_id'] ?? '') === 'ou_feishu' && ($pl['token'] ?? '') !== '', 'Feishu callback exchanges token and /user_info returns postMessage payload', $r['body']);
$r = rq('GET', $base . '/api/me', null, ['Authorization: ' . ($pl['token'] ?? '')]);
$u = $r['json']['data'] ?? [];
ck(($u['username'] ?? '') === 'feishuuser' && ($u['base_path'] ?? '') === '/sso' && (int) ($u['permission'] ?? -1) === 4, 'auto-registered SSO user receives sso_default_dir/permission', $u);
$r = rq('GET', $base . '/api/auth/sso_callback?method=login&code=bad-code&state=' . rawurlencode((string) ($q['state'] ?? '')));
ck(($r['json']['code'] ?? 0) === 400, 'Feishu token exchange failure rejected', $r['json'] ?? $r['body']);

echo "== Dingtalk ==\n";
ssSave([['key' => 'sso_login_platform', 'value' => 'Dingtalk']]);
$r = rq('GET', $base . '/api/auth/sso?method=login');
$loc = (string) ($r['headers']['location'] ?? '');
parse_str((string) parse_url($loc, PHP_URL_QUERY), $q);
ck($r['status'] === 302 && str_starts_with($loc, $mock . '/oauth2/auth?') && ($q['scope'] ?? '') === 'openid' && ($q['prompt'] ?? '') === 'consent', 'Dingtalk redirect builds authorize URL', $loc);
$r = rq('GET', $base . '/api/auth/sso_callback?method=login&authCode=ding-code&state=' . rawurlencode((string) ($q['state'] ?? '')));
$pl = parsePayload($r['body']);
ck(($pl['username'] ?? '') === 'dinguser' && ($pl['sso_id'] ?? '') === 'ding-union' && ($pl['token'] ?? '') !== '', 'Dingtalk callback uses JSON token + x-acs-dingtalk-access-token /users/me', $r['body']);
$r = rq('GET', $base . '/api/auth/sso?method=login'); parse_str((string) parse_url((string) ($r['headers']['location'] ?? ''), PHP_URL_QUERY), $q);
$r = rq('GET', $base . '/api/auth/sso_callback?method=login&code=ding-code&state=' . rawurlencode((string) ($q['state'] ?? '')));
ck(($r['json']['code'] ?? 0) === 400, 'Dingtalk callback without authCode rejected', $r['json'] ?? $r['body']);

echo "== Casdoor ==\n";
ssSave([['key' => 'sso_login_platform', 'value' => 'Casdoor']]);
$r = rq('GET', $base . '/api/auth/sso?method=login');
$loc = (string) ($r['headers']['location'] ?? '');
parse_str((string) parse_url($loc, PHP_URL_QUERY), $q);
ck($r['status'] === 302 && str_starts_with($loc, $mock . '/login/oauth/authorize?') && ($q['scope'] ?? '') === 'profile', 'Casdoor redirect builds authorize URL with endpoint', $loc);
$r = rq('GET', $base . '/api/auth/sso_callback?method=login&code=casdoor-code&state=' . rawurlencode((string) ($q['state'] ?? '')));
$pl = parsePayload($r['body']);
ck(($pl['username'] ?? '') === 'casuser' && ($pl['sso_id'] ?? '') === 'cas-sub' && ($pl['token'] ?? '') !== '', 'Casdoor callback exchanges code and /api/userinfo', $r['body']);

echo "== get_sso_id binding proof ==\n";
ssSave([['key' => 'sso_login_platform', 'value' => 'Feishu'], ['key' => 'sso_compatibility_mode', 'value' => 'false']]);
$r = rq('GET', $base . '/api/auth/sso?method=get_sso_id');
$loc = (string) ($r['headers']['location'] ?? '');
parse_str((string) parse_url($loc, PHP_URL_QUERY), $q);
$setCookie = (string) ($r['headers']['set-cookie'] ?? '');
preg_match('/openlist_sso_binding=([^;]+)/', $setCookie, $cm);
$cookie = 'openlist_sso_binding=' . ($cm[1] ?? '');
$state = (string) ($q['state'] ?? '');
ck($r['status'] === 302 && substr_count($state, '.') === 2 && str_contains($setCookie, 'HttpOnly') && str_contains((string) ($q['redirect_uri'] ?? ''), 'method=get_sso_id'), 'get_sso_id sets binding cookie and signed state JWT', ['loc' => $loc, 'cookie' => $setCookie]);
$r = rq('GET', $base . '/api/auth/sso_callback?method=get_sso_id&code=bind-code&state=' . rawurlencode($state));
ck(($r['json']['code'] ?? 0) === 400, 'binding callback without binding cookie rejected', $r['json'] ?? $r['body']);
ssSave([['key' => 'sso_compatibility_mode', 'value' => 'false']]);
$r = rq('GET', $base . '/api/auth/sso?method=get_sso_id'); $loc = (string) ($r['headers']['location'] ?? ''); parse_str((string) parse_url($loc, PHP_URL_QUERY), $q); $state = (string) $q['state'];
preg_match('/openlist_sso_binding=([^;]+)/', (string) ($r['headers']['set-cookie'] ?? ''), $cm); $cookie = 'openlist_sso_binding=' . ($cm[1] ?? '');
$r = rq('GET', $base . '/api/auth/sso_callback?method=get_sso_id&code=bind-code&state=' . rawurlencode($state), null, ['Cookie: ' . $cookie]);
$pl = parsePayload($r['body']);
$proof = (string) ($pl['sso_id'] ?? '');
$parts = explode('.', $proof);
$claims = count($parts) === 3 ? json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true) : null;
ck($proof !== '' && ($claims['purpose'] ?? '') === 'sso_binding_proof' && ($claims['sso_id'] ?? '') === 'ou_bind' && ($claims['method'] ?? '') === 'get_sso_id', 'binding callback returns signed sso_id proof for provider identity', $claims);
$r = rq('POST', $base . '/api/me/update', ['username' => 'binduser', 'sso_id' => 'not-a-proof'], ['Authorization: ' . $bindTok, 'Cookie: ' . $cookie]);
ck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'proof'), 'invalid SSO binding proof rejected', $r['json'] ?? $r['body']);
$r = rq('POST', $base . '/api/me/update', ['username' => 'binduser', 'sso_id' => $proof], ['Authorization: ' . $bindTok, 'Cookie: ' . $cookie]);
ck(($r['json']['code'] ?? 0) === 200, 'bind current user with SSO binding proof', $r['json'] ?? $r['body']);
$r = rq('POST', $base . '/api/me/update', ['username' => 'binduser2', 'sso_id' => $proof], ['Authorization: ' . $bindTok2, 'Cookie: ' . $cookie]);
ck(($r['json']['code'] ?? 0) === 409 && str_contains((string) ($r['json']['message'] ?? ''), 'already bound'), 'binding same SSO identity to another user rejected (409)', $r['json'] ?? $r['body']);
$bound = null;
foreach (api('GET', '/api/admin/user/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $u) {
    if (($u['username'] ?? '') === 'binduser') $bound = $u;
}
ck(($bound['sso_id'] ?? '') === 'ou_bind', 'user record stores verified sso_id', $bound);

echo "== sso_get_token and compatibility mode ==\n";
$r = rq('GET', $base . '/api/auth/sso?method=sso_get_token'); $loc = (string) ($r['headers']['location'] ?? ''); parse_str((string) parse_url($loc, PHP_URL_QUERY), $q);
$r = rq('GET', $base . '/api/auth/sso_callback?method=sso_get_token&code=feishu-code&state=' . rawurlencode((string) ($q['state'] ?? '')));
$pl = parsePayload($r['body']);
ck(isset($pl['token']) && !isset($pl['username']) && ($pl['token'] !== ''), 'sso_get_token callback returns token-only payload', $pl);
$r = api('GET', '/api/me', null, (string) ($pl['token'] ?? ''));
ck(($r['json']['data']['username'] ?? '') === 'feishuuser', 'sso_get_token JWT authenticates', $r['json'] ?? $r['body']);
ssSave([['key' => 'sso_compatibility_mode', 'value' => 'true']]);
$r = rq('GET', $base . '/api/auth/sso?method=get_sso_id'); $loc = (string) ($r['headers']['location'] ?? ''); parse_str((string) parse_url($loc, PHP_URL_QUERY), $q);
preg_match('/openlist_sso_binding=([^;]+)/', (string) ($r['headers']['set-cookie'] ?? ''), $cm); $cookie = 'openlist_sso_binding=' . ($cm[1] ?? '');
ck(str_ends_with((string) ($q['redirect_uri'] ?? ''), '/api/auth/get_sso_id'), 'compatibility mode redirects to /api/auth/{method}', $q);
$r = rq('GET', $base . '/api/auth/sso_callback?method=get_sso_id&code=bind-code&state=' . rawurlencode((string) ($q['state'] ?? '')), null, ['Cookie: ' . $cookie]);
ck($r['status'] === 302 && str_contains((string) ($r['headers']['location'] ?? ''), '/@manage?sso_id='), 'compatibility binding callback redirects to /@manage?sso_id', $r['headers']['location'] ?? '');
ssSave([['key' => 'sso_compatibility_mode', 'value' => 'false']]);
ssSave([['key' => 'sso_login_enabled', 'value' => 'false'], ['key' => 'sso_default_dir', 'value' => '/'], ['key' => 'sso_default_permission', 'value' => '0']]);
cleanUsers();
ck(true, 'cleanup complete');
echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
