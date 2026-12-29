<?php

declare(strict_types=1);

/** WebAuthn extended algorithms/attestation test (ES384, RS256, packed self-attestation). */
$cnf = 'C:\\Users\\Administrator\\AppData\\Local\\Temp\\opencode\\php\\extras\\ssl\\openssl.cnf';
if (is_file($cnf)) {
    putenv('OPENSSL_CONF=' . $cnf);
}
$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$pw = $argv[2] ?? 'admin123';
$pass = 0;
$fail = 0;
function wck(bool $c, string $l, mixed $d = null): void
{
    global $pass, $fail;
    if ($c) { $pass++; echo "  PASS  $l\n"; }
    else { $fail++; echo "  FAIL  $l\n"; if ($d !== null) echo '        ' . (is_string($d) ? $d : json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n"; }
}
function wr(string $m, string $u, mixed $j = null, array $h = []): array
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
function wa(string $m, string $p, mixed $j = null, string $tok = ''): array
{
    global $base, $token;
    return wr($m, $base . $p, $j, ['Authorization: ' . ($tok !== '' ? $tok : $token)]);
}
function wb64u(string $d): string { return rtrim(strtr(base64_encode($d), '+/', '-_'), '='); }
function wcbHead(int $major, int $len): string
{
    if ($len < 24) return chr(($major << 5) | $len);
    if ($len < 256) return chr(($major << 5) | 24) . chr($len);
    if ($len < 65536) return chr(($major << 5) | 25) . pack('n', $len);
    return chr(($major << 5) | 26) . pack('N', $len);
}
function wcbUint(int $n): string { return $n >= 0 ? wcbHead(0, $n) : wcbHead(1, -1 - $n); }
function wcbText(string $s): string { return wcbHead(3, strlen($s)) . $s; }
function wcbBytes(string $s): string { return wcbHead(2, strlen($s)) . $s; }
function wcbMap(array $pairs): string
{
    $out = wcbHead(5, count($pairs));
    foreach ($pairs as [$k, $v]) {
        $out .= is_int($k) ? wcbUint($k) : wcbText((string) $k);
        $out .= $v;
    }
    return $out;
}
function wcbArray(array $items): string
{
    $out = wcbHead(4, count($items));
    foreach ($items as $v) {
        $out .= $v;
    }
    return $out;
}
function wcoseEd(OpenSSLAsymmetricKey $key, int $alg): string
{
    $d = openssl_pkey_get_details($key);
    $x = (string) ($d['ed25519']['pub_key'] ?? '');
    return wcbMap([[1, wcbUint(1)], [3, wcbUint($alg)], [-1, wcbUint(6)], [-2, wcbBytes($x)]]);
}
function wcoseEc(OpenSSLAsymmetricKey $key, int $alg, int $crv): string
{
    $d = openssl_pkey_get_details($key);
    return wcbMap([[1, wcbUint(2)], [3, wcbUint($alg)], [-1, wcbUint($crv)], [-2, wcbBytes($d['ec']['x'])], [-3, wcbBytes($d['ec']['y'])]]);
}
function wcoseRsa(OpenSSLAsymmetricKey $key, int $alg): string
{
    $d = openssl_pkey_get_details($key);
    return wcbMap([[1, wcbUint(3)], [3, wcbUint($alg)], [-1, wcbBytes($d['rsa']['n'])], [-2, wcbBytes($d['rsa']['e'])]]);
}
function wOpensslAlg(int $alg): int
{
    return match ($alg) { -8 => 0, -35, -258 => OPENSSL_ALGO_SHA384, -36, -259 => OPENSSL_ALGO_SHA512, default => OPENSSL_ALGO_SHA256 };
}
$login = wr('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $pw . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
wck($token !== '', 'admin login');
if ($token === '') exit(1);
wa('POST', '/api/admin/setting/save', [['key' => 'webauthn_login_enabled', 'value' => 'true']]);
$rpId = '127.0.0.1';
$origin = $base;

function wregister(string $base, string $token, string $rpId, string $origin, string $cose, int $alg, ?OpenSSLAsymmetricKey $attKey = null, string $fmt = 'none', ?OpenSSLAsymmetricKey $badSigner = null, ?array $x5c = null): array
{
    $r = wa('GET', '/api/authn/webauthn_begin_registration', null, $token);
    $opts = $r['json']['data']['options']['publicKey'] ?? [];
    $session = (string) ($r['json']['data']['session'] ?? '');
    $challenge = (string) ($opts['challenge'] ?? '');
    $credId = random_bytes(16);
    $aaguid = hex2bin('00112233445566778899aabbccddeeff');
    $authData = hash('sha256', $rpId, true) . "\x41" . pack('N', 0) . $aaguid . pack('n', strlen($credId)) . $credId . $cose;
    $clientJson = json_encode(['type' => 'webauthn.create', 'challenge' => $challenge, 'origin' => $origin], JSON_UNESCAPED_SLASHES);
    $attStmt = wcbMap([]);
    if ($fmt === 'packed') {
        $signer = $badSigner ?? $attKey;
        openssl_sign($authData . hash('sha256', $clientJson, true), $sig, $signer, wOpensslAlg($alg));
        $pairs = [['alg', wcbUint($alg)], ['sig', wcbBytes($sig)]];
        if ($x5c !== null) {
            $pairs[] = ['x5c', wcbArray(array_map(static fn ($c) => wcbBytes((string) base64_decode($c, true)), $x5c))];
        }
        $attStmt = wcbMap($pairs);
    }
    $att = wcbMap([['fmt', wcbText($fmt)], ['attStmt', $attStmt], ['authData', wcbBytes($authData)]]);
    $body = ['id' => wb64u($credId), 'rawId' => wb64u($credId), 'type' => 'public-key', 'response' => ['clientDataJSON' => wb64u($clientJson), 'attestationObject' => wb64u($att)]];
    $r = wr('POST', $base . '/api/authn/webauthn_finish_registration', $body, ['Authorization: ' . $token, 'Session: ' . $session]);
    return [$r, $credId];
}
function wlogin(string $base, string $rpId, string $origin, string $credId, OpenSSLAsymmetricKey $key, int $alg): array
{
    $r = wr('GET', $base . '/api/authn/webauthn_begin_login?username=admin');
    $session = (string) ($r['json']['data']['session'] ?? '');
    $challenge = (string) ($r['json']['data']['options']['publicKey']['challenge'] ?? '');
    $clientJson = json_encode(['type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => $origin], JSON_UNESCAPED_SLASHES);
    $authData = hash('sha256', $rpId, true) . "\x01" . pack('N', 1);
    openssl_sign($authData . hash('sha256', $clientJson, true), $sig, $key, wOpensslAlg($alg));
    $body = ['id' => wb64u($credId), 'rawId' => wb64u($credId), 'type' => 'public-key', 'response' => ['clientDataJSON' => wb64u($clientJson), 'authenticatorData' => wb64u($authData), 'signature' => wb64u($sig)]];
    return wr('POST', $base . '/api/authn/webauthn_finish_login?username=admin', $body, ['Session: ' . $session]);
}

echo "== ES384 ==\n";
$k384 = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1', 'config' => is_file($cnf) ? $cnf : null]);
[$r, $cid384] = wregister($base, $token, $rpId, $origin, wcoseEc($k384, -35, 2), -35);
wck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data'] ?? '') === 'Registered Successfully', 'register ES384 P-384 credential', $r['json'] ?? $r['body']);
$r = wlogin($base, $rpId, $origin, $cid384, $k384, -35);
$wt = (string) ($r['json']['data']['token'] ?? '');
wck(($r['json']['code'] ?? 0) === 200 && $wt !== '' && (wa('GET', '/api/me', null, $wt)['json']['data']['username'] ?? '') === 'admin', 'login with ES384 signature and authenticate JWT', $r['json'] ?? $r['body']);

echo "== RS256 ==\n";
$kRsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048, 'config' => is_file($cnf) ? $cnf : null]);
[$r, $cidRsa] = wregister($base, $token, $rpId, $origin, wcoseRsa($kRsa, -257), -257);
wck(($r['json']['code'] ?? 0) === 200, 'register RS256 RSA credential', $r['json'] ?? $r['body']);
$r = wlogin($base, $rpId, $origin, $cidRsa, $kRsa, -257);
$wt = (string) ($r['json']['data']['token'] ?? '');
wck(($r['json']['code'] ?? 0) === 200 && $wt !== '' && (wa('GET', '/api/me', null, $wt)['json']['data']['username'] ?? '') === 'admin', 'login with RS256 signature and authenticate JWT', $r['json'] ?? $r['body']);

echo "== Ed25519 ==\n";
$kEd = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519, 'config' => is_file($cnf) ? $cnf : null]);
[$r, $cidEd] = wregister($base, $token, $rpId, $origin, wcoseEd($kEd, -8), -8);
wck(($r['json']['code'] ?? 0) === 200, 'register Ed25519 credential', $r['json'] ?? $r['body']);
$r = wlogin($base, $rpId, $origin, $cidEd, $kEd, -8);
$wt = (string) ($r['json']['data']['token'] ?? '');
wck(($r['json']['code'] ?? 0) === 200 && $wt !== '' && (wa('GET', '/api/me', null, $wt)['json']['data']['username'] ?? '') === 'admin', 'login with Ed25519 signature and authenticate JWT', $r['json'] ?? $r['body']);

echo "== Packed self-attestation ==\n";
$kP1 = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => is_file($cnf) ? $cnf : null]);
[$r, $cidP1] = wregister($base, $token, $rpId, $origin, wcoseEc($kP1, -7, 1), -7, $kP1, 'packed');
wck(($r['json']['code'] ?? 0) === 200, 'packed self-attestation valid signature accepted', $r['json'] ?? $r['body']);
$r = wlogin($base, $rpId, $origin, $cidP1, $kP1, -7);
wck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['token'] ?? '') !== '', 'credential registered with packed attestation can login', $r['json'] ?? $r['body']);
$kP2 = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => is_file($cnf) ? $cnf : null]);
$kOther = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => is_file($cnf) ? $cnf : null]);
[$r] = wregister($base, $token, $rpId, $origin, wcoseEc($kP2, -7, 1), -7, $kP2, 'packed', $kOther);
wck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'attestation'), 'packed attestation with wrong signer rejected', $r['json'] ?? $r['body']);
[$r] = wregister($base, $token, $rpId, $origin, wcoseEc($kP2, -7, 1), -7, $kP2, 'tpm');
wck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'unsupported attestation'), 'unsupported attestation format rejected', $r['json'] ?? $r['body']);

echo "== Packed x5c attestation ==\n";
$kX = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => is_file($cnf) ? $cnf : null]);
$csr = openssl_csr_new(['commonName' => 'openlist-webauthn-test'], $kX, ['config' => $cnf]);
$cert = openssl_csr_sign($csr, null, $kX, 30, ['config' => $cnf]);
openssl_x509_export($cert, $certPem);
$certB64 = preg_replace('/-----[^-]+-----|\s+/', '', (string) $certPem);
[$r, $cidX] = wregister($base, $token, $rpId, $origin, wcoseEc($kX, -7, 1), -7, $kX, 'packed', null, [$certB64]);
wck(($r['json']['code'] ?? 0) === 200, 'packed x5c attestation with valid certificate accepted', $r['json'] ?? $r['body']);
$r = wlogin($base, $rpId, $origin, $cidX, $kX, -7);
wck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['token'] ?? '') !== '', 'x5c-attested credential can login', $r['json'] ?? $r['body']);
$kY = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => is_file($cnf) ? $cnf : null]);
[$r] = wregister($base, $token, $rpId, $origin, wcoseEc($kX, -7, 1), -7, $kY, 'packed', null, [$certB64]);
wck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'attestation'), 'x5c attestation signed by wrong key rejected', $r['json'] ?? $r['body']);
$r = wa('GET', '/api/authn/getcredentials');
wck(count($r['json']['data'] ?? []) === 5, 'credential list contains all five registered keys', count($r['json']['data'] ?? []));
$del = [];
foreach ($r['json']['data'] ?? [] as $c) {
    if (isset($c['id'])) {
        $del[] = wa('POST', '/api/authn/delete_authn', ['id' => $c['id']]);
    }
}
$r = wa('GET', '/api/authn/getcredentials');
wck(($r['json']['data'] ?? null) === [], 'cleanup complete', ['del' => $del, 'left' => $r['json']]);
wa('POST', '/api/admin/setting/save', [['key' => 'webauthn_login_enabled', 'value' => 'false']]);
echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
