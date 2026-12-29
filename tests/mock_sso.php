<?php

declare(strict_types=1);

/** Mock OAuth endpoints for Dingtalk / Feishu / Casdoor SSO tests. */
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
function sj(int $status, array $data): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
$raw = (string) file_get_contents('php://input');
if ($path === '/v1.0/oauth2/userAccessToken' && $method === 'POST') {
    $j = json_decode($raw, true);
    if (!is_array($j) || ($j['clientId'] ?? '') !== 'test-client' || ($j['clientSecret'] ?? '') !== 'test-secret' || ($j['code'] ?? '') !== 'ding-code' || ($j['grantType'] ?? '') !== 'authorization_code') {
        sj(400, ['code' => 'invalidParameter', 'message' => 'bad dingtalk token request']);
    }
    sj(200, ['accessToken' => 'ding-tok', 'expireIn' => 3600]);
}
if ($path === '/v1.0/contact/users/me' && $method === 'GET') {
    if (($_SERVER['HTTP_X_ACS_DINGTALK_ACCESS_TOKEN'] ?? '') !== 'ding-tok') {
        sj(401, ['code' => 'unauthorized']);
    }
    sj(200, ['unionId' => 'ding-union', 'nick' => 'dinguser', 'openId' => 'ding-open']);
}
if ($path === '/oauth/v3/token' && $method === 'POST') {
    parse_str($raw, $f);
    $code = (string) ($f['code'] ?? '');
    if (($f['client_id'] ?? '') !== 'test-client' || ($f['client_secret'] ?? '') !== 'test-secret' || ($f['grant_type'] ?? '') !== 'authorization_code' || !in_array($code, ['feishu-code', 'bind-code', 'feishu-token-code'], true) || isset($f['scope'])) {
        sj(400, ['error' => 'invalid_grant']);
    }
    if (!str_contains((string) ($f['redirect_uri'] ?? ''), '/api/auth/')) {
        sj(400, ['error' => 'invalid_redirect_uri']);
    }
    $tok = $code === 'bind-code' ? 'fei-bind-tok' : 'fei-tok';
    sj(200, ['code' => 0, 'access_token' => $tok, 'expires_in' => 3600]);
}
if ($path === '/open-apis/authen/v1/user_info' && $method === 'GET') {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($auth === 'Bearer fei-bind-tok') {
        sj(200, ['code' => 0, 'data' => ['open_id' => 'ou_bind', 'name' => 'bindfeishu']]);
    }
    if ($auth !== 'Bearer fei-tok') {
        sj(401, ['code' => 99991663, 'message' => 'invalid token']);
    }
    sj(200, ['code' => 0, 'data' => ['open_id' => 'ou_feishu', 'name' => 'feishuuser']]);
}
if ($path === '/api/login/oauth/access_token' && $method === 'POST') {
    parse_str($raw, $f);
    if (($f['client_id'] ?? '') !== 'test-client' || ($f['client_secret'] ?? '') !== 'test-secret' || ($f['code'] ?? '') !== 'casdoor-code' || ($f['grant_type'] ?? '') !== 'authorization_code' || ($f['scope'] ?? '') !== 'profile') {
        sj(400, ['error' => 'invalid_grant']);
    }
    sj(200, ['access_token' => 'cas-tok', 'token_type' => 'Bearer']);
}
if ($path === '/api/userinfo' && $method === 'GET') {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer cas-tok') {
        sj(401, ['error' => 'invalid_token']);
    }
    sj(200, ['sub' => 'cas-sub', 'preferred_username' => 'casuser', 'name' => 'Cas User']);
}
sj(404, ['error' => 'not_found']);
