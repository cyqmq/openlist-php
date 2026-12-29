<?php

declare(strict_types=1);

/** End-to-end WebAuthn test with a software ES256 authenticator. */
$cnf = 'C:\\Users\\Administrator\\AppData\\Local\\Temp\\opencode\\php\\extras\\ssl\\openssl.cnf';
if (is_file($cnf)) {
    putenv('OPENSSL_CONF=' . $cnf);
}
$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$pw = $argv[2] ?? 'admin123';
$pass = 0;
$fail = 0;
function ck(bool $c, string $l, mixed $d = null): void
{
    global $pass, $fail;
    if ($c) { $pass++; echo "  PASS  $l\n"; }
    else { $fail++; echo "  FAIL  $l\n"; if ($d !== null) echo '        ' . (is_string($d) ? $d : json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n"; }
}
function rq(string $m, string $u, mixed $j = null, array $h = []): array
{
    $ch = curl_init($u);
    $list = [];
    foreach ($h as $k => $v) { $list[] = is_int($k) ? (string) $v : "$k: $v"; }
    if ($j !== null) { $list[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $list]);
    $b = curl_exec($ch);
    curl_close($ch);
    return ['body' => (string) $b, 'json' => json_decode((string) $b, true)];
}
function api(string $m, string $p, mixed $j = null, string $tok = ''): array
{
    global $base, $token;
    return rq($m, $base . $p, $j, ['Authorization: ' . ($tok !== '' ? $tok : $token)]);
}
function b64u(string $d): string { return rtrim(strtr(base64_encode($d), '+/', '-_'), '='); }
function cbHead(int $major, int $len): string
{
    if ($len < 24) return chr(($major << 5) | $len);
    if ($len < 256) return chr(($major << 5) | 24) . chr($len);
    if ($len < 65536) return chr(($major << 5) | 25) . pack('n', $len);
    return chr(($major << 5) | 26) . pack('N', $len);
}
function cbUint(int $n): string
{
    if ($n >= 0) return cbHead(0, $n);
    return cbHead(1, -1 - $n);
}
function cbText(string $s): string { return cbHead(3, strlen($s)) . $s; }
function cbBytes(string $s): string { return cbHead(2, strlen($s)) . $s; }
function cbMap(array $pairs): string
{
    $out = cbHead(5, count($pairs));
    foreach ($pairs as [$k, $v]) {
        $out .= is_int($k) ? cbUint($k) : cbText((string) $k);
        $out .= $v;
    }
    return $out;
}
$login = rq('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $pw . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
ck($token !== '', 'admin login');
if ($token === '') exit(1);
api('POST', '/api/admin/setting/save', [['key' => 'webauthn_login_enabled', 'value' => 'false']]);
$r = rq('GET', $base . '/api/authn/webauthn_begin_login?username=admin');
ck(($r['json']['code'] ?? 0) === 403, 'WebAuthn disabled by default (403)', $r['json'] ?? $r['body']);
api('POST', '/api/admin/setting/save', [['key' => 'webauthn_login_enabled', 'value' => 'true']]);

$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => is_file($cnf) ? $cnf : null]);
$details = openssl_pkey_get_details($key);
$x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
$y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
$cose = cbMap([[1, cbUint(2)], [3, cbUint(-7)], [-1, cbUint(1)], [-2, cbBytes($x)], [-3, cbBytes($y)]]);
$rpId = '127.0.0.1';
$origin = $base;
$credId = random_bytes(16);
$challenge = '';
$session = '';

echo "== Registration ==\n";
$r = api('GET', '/api/authn/webauthn_begin_registration');
$opts = $r['json']['data']['options']['publicKey'] ?? [];
$session = (string) ($r['json']['data']['session'] ?? '');
$challenge = (string) ($opts['challenge'] ?? '');
ck(($r['json']['code'] ?? 0) === 200 && $challenge !== '' && ($opts['rp']['id'] ?? '') === $rpId && in_array(-7, array_column($opts['pubKeyCredParams'] ?? [], 'alg'), true), 'begin registration returns options/session', $r['json'] ?? $r['body']);
$clientJson = json_encode(['type' => 'webauthn.create', 'challenge' => $challenge, 'origin' => $origin], JSON_UNESCAPED_SLASHES);
$aaguid = hex2bin('0123456789abcdef0123456789abcdef');
$authData = hash('sha256', $rpId, true) . "\x41" . pack('N', 0) . $aaguid . pack('n', strlen($credId)) . $credId . $cose;
$att = cbMap([['fmt', cbText('none')], ['attStmt', cbMap([])], ['authData', cbBytes($authData)]]);
$body = ['id' => b64u($credId), 'rawId' => b64u($credId), 'type' => 'public-key', 'response' => ['clientDataJSON' => b64u($clientJson), 'attestationObject' => b64u($att)]];
$r = rq('POST', $base . '/api/authn/webauthn_finish_registration', $body, ['Authorization: ' . $token, 'Session: ' . $session]);
ck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data'] ?? '') === 'Registered Successfully', 'finish registration parses attestation and stores ES256 credential', $r['json'] ?? $r['body']);
$r = api('GET', '/api/authn/getcredentials');
$creds = $r['json']['data'] ?? [];
ck(($r['json']['code'] ?? 0) === 200 && count($creds) === 1 && ($creds[0]['id'] ?? '') === base64_encode($credId) && str_contains((string) ($creds[0]['fingerprint'] ?? ''), '01 23 45 67'), 'getcredentials lists credential id + AAGUID fingerprint', $r['json'] ?? $r['body']);

echo "== Login assertion ==\n";
$r = rq('GET', $base . '/api/authn/webauthn_begin_login?username=admin');
$opts = $r['json']['data']['options']['publicKey'] ?? [];
$session = (string) ($r['json']['data']['session'] ?? '');
$challenge = (string) ($opts['challenge'] ?? '');
$allow = array_column($opts['allowCredentials'] ?? [], 'id');
ck(($r['json']['code'] ?? 0) === 200 && $challenge !== '' && in_array(b64u($credId), $allow, true), 'begin login returns challenge and allowCredentials', $r['json'] ?? $r['body']);
$clientJson = json_encode(['type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => $origin], JSON_UNESCAPED_SLASHES);
$authData = hash('sha256', $rpId, true) . "\x01" . pack('N', 1);
openssl_sign($authData . hash('sha256', $clientJson, true), $sig, $key, OPENSSL_ALGO_SHA256);
$body = ['id' => b64u($credId), 'rawId' => b64u($credId), 'type' => 'public-key', 'response' => ['clientDataJSON' => b64u($clientJson), 'authenticatorData' => b64u($authData), 'signature' => b64u($sig)]];
$r = rq('POST', $base . '/api/authn/webauthn_finish_login?username=admin', $body, ['Session: ' . $session]);
$wt = (string) ($r['json']['data']['token'] ?? '');
ck(($r['json']['code'] ?? 0) === 200 && $wt !== '', 'finish login verifies ES256 signature and returns JWT', $r['json'] ?? $r['body']);
$r = api('GET', '/api/me', null, $wt);
ck(($r['json']['data']['username'] ?? '') === 'admin', 'WebAuthn-issued JWT authenticates /api/me', $r['json'] ?? $r['body']);
$r2 = rq('POST', $base . '/api/authn/webauthn_finish_login?username=admin', $body, ['Session: ' . $session]);
ck(($r2['json']['code'] ?? 0) === 400, 'replayed assertion rejected (challenge consumed)', $r2['json'] ?? $r2['body']);

$r = rq('GET', $base . '/api/authn/webauthn_begin_login?username=admin');
$session = (string) ($r['json']['data']['session'] ?? '');
$challenge = (string) ($r['json']['data']['options']['publicKey']['challenge'] ?? '');
$clientJson = json_encode(['type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => $origin], JSON_UNESCAPED_SLASHES);
$authData = hash('sha256', $rpId, true) . "\x01" . pack('N', 2);
$otherKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => is_file($cnf) ? $cnf : null]);
openssl_sign($authData . hash('sha256', $clientJson, true), $badSig, $otherKey, OPENSSL_ALGO_SHA256);
$badBody = ['id' => b64u($credId), 'rawId' => b64u($credId), 'type' => 'public-key', 'response' => ['clientDataJSON' => b64u($clientJson), 'authenticatorData' => b64u($authData), 'signature' => b64u($badSig)]];
$r = rq('POST', $base . '/api/authn/webauthn_finish_login?username=admin', $badBody, ['Session: ' . $session]);
ck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'signature'), 'wrong signature rejected', $r['json'] ?? $r['body']);

echo "== Delete credential ==\n";
$r = api('POST', '/api/authn/delete_authn', ['id' => base64_encode($credId)]);
ck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data'] ?? '') === 'Deleted Successfully', 'delete_authn removes credential', $r['json'] ?? $r['body']);
$r = api('GET', '/api/authn/getcredentials');
ck(($r['json']['data'] ?? null) === [], 'credentials list empty after delete', $r['json'] ?? $r['body']);
api('POST', '/api/admin/setting/save', [['key' => 'webauthn_login_enabled', 'value' => 'false']]);
ck(true, 'cleanup complete');
echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
