<?php

declare(strict_types=1);

/**
 * Minimal mock OpenID Connect provider for SSO tests.
 * Run: php -S 127.0.0.1:5256 tests/mock_oidc.php
 * Client: test-client / test-secret
 * Codes: good-code -> oidcuser (sub-123), new-code -> newuser (sub-999)
 */

$base = 'http://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:5256');
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
function oj(int $status, array $data): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
if ($path === '/.well-known/openid-configuration') {
    oj(200, [
        'issuer' => $base,
        'authorization_endpoint' => $base . '/authorize',
        'token_endpoint' => $base . '/token',
        'userinfo_endpoint' => $base . '/userinfo',
        'response_types_supported' => ['code'],
        'subject_types_supported' => ['public'],
        'id_token_signing_alg_values_supported' => ['RS256'],
    ]);
}
if ($path === '/authorize') {
    $redirect = (string) ($_GET['redirect_uri'] ?? '');
    $state = (string) ($_GET['state'] ?? '');
    $sep = str_contains($redirect, '?') ? '&' : '?';
    header('Location: ' . $redirect . $sep . 'code=good-code&state=' . rawurlencode($state), true, 302);
    exit;
}
if ($path === '/token' && $method === 'POST') {
    parse_str((string) file_get_contents('php://input'), $f);
    $code = (string) ($f['code'] ?? '');
    if (($f['client_id'] ?? '') !== 'test-client' || ($f['client_secret'] ?? '') !== 'test-secret' || ($f['grant_type'] ?? '') !== 'authorization_code' || !in_array($code, ['good-code', 'new-code', 'badid-code'], true)) {
        oj(400, ['error' => 'invalid_grant', 'error_description' => 'bad code or client']);
    }
    $sub = $code === 'good-code' ? 'sub-123' : ($code === 'new-code' ? 'sub-999' : 'sub-bad');
    $name = $code === 'good-code' ? 'oidcuser' : ($code === 'new-code' ? 'newuser' : 'baduser');
    $b64u = static fn (string $d): string => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
    $head = $b64u((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $payload = $b64u((string) json_encode(['iss' => $base, 'aud' => 'test-client', 'sub' => $sub, 'name' => $name, 'exp' => time() + 300, 'iat' => time()]));
    $sig = $b64u(hash_hmac('sha256', $head . '.' . $payload, $code === 'badid-code' ? 'wrong-secret' : 'test-secret', true));
    oj(200, ['access_token' => 'tok-' . $code, 'token_type' => 'Bearer', 'expires_in' => 3600, 'id_token' => $head . '.' . $payload . '.' . $sig]);
}
if ($path === '/userinfo') {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+tok-(good-code|new-code|badid-code)$/', $auth, $m)) {
        oj(401, ['error' => 'invalid_token']);
    }
    if ($m[1] === 'good-code') {
        oj(200, ['sub' => 'sub-123', 'preferred_username' => 'oidcuser', 'email' => 'oidcuser@example.com', 'name' => 'oidcuser']);
    }
    if ($m[1] === 'badid-code') {
        oj(200, ['sub' => 'sub-bad', 'preferred_username' => 'baduser', 'email' => 'baduser@example.com', 'name' => 'baduser']);
    }
    oj(200, ['sub' => 'sub-999', 'preferred_username' => 'newuser', 'email' => 'newuser@example.com', 'name' => 'newuser']);
}
oj(404, ['error' => 'not_found']);
