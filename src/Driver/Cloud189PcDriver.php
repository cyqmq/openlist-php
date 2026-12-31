<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;
use OpenList\Support\QrCode;
use OpenList\Support\UploadCheckpoint;

/**
 * Port of drivers/189pc (189CloudPC, 189 Cloud PC API 7.2.4.0).
 *
 * Implements:
 *  - PC login (password + captcha/OCR + second device SMS verification, QR login)
 *  - token refresh / session refresh with InvalidSessionKey and token expiry retry
 *  - signed API requests (HMAC-SHA1 URL signature + AES-ECB encrypted params)
 *  - personal/family listing and path resolution
 *  - download links, mkdir, rename, move, copy, remove via batch tasks
 *  - stream / fast (rapid + CAS) / old resumable uploads
 *  - CAS torrent generation (x-cas extension) when `generate_torrent` is enabled
 *  - family-transfer upload flow (upload to family cloud, copy back to personal)
 *  - quota details
 */
final class Cloud189PcDriver extends AbstractDriver
{
    private const ACCOUNT_TYPE = '02';
    private const APP_ID = '9317140619';
    private const CLIENT_TYPE = '10020';
    private const QR_CLIENT_TYPE = '1';
    private const VERSION = '7.2.4.0';
    private const WEB_URL = 'https://cloud.189.cn';
    private const AUTH_URL = 'https://open.e.189.cn';
    private const API_URL = 'https://api.cloud.189.cn';
    private const UPLOAD_URL = 'https://upload.cloud.189.cn';
    private const RETURN_URL = 'https://m.cloud.189.cn/zhuanti/2020/loginErrorPc/index.html';
    private const PC = 'TELEPC';
    private const CHANNEL_ID = 'web_cloud.189.cn';
    private const SECOND_DEVICE_AUTH_RESULT = -133;
    private const DEFAULT_OCR_API = 'https://openlistteam-ocr-api-server.hf.space/ocr/file/json';

    private Cloud189Http $http;
    private string $rootId = '-11';
    private string $loginType = 'password';
    private string $username = '';
    private string $password = '';
    private string $vcode = '';
    private string $smsCode = '';
    private string $accessToken = '';
    private string $refreshToken = '';
    private string $deviceId = '';
    private string $clientSn = '';
    private string $jgOpenId = '';
    private string $userFinger = '';
    private string $orderBy = 'filename';
    private string $orderDirection = 'asc';
    private string $type = 'personal';
    private string $familyId = '';
    private string $uploadMethod = 'stream';
    private int $uploadThread = 3;
    private bool $familyTransfer = false;
    private bool $rapidUpload = false;
    private bool $noUseOcr = false;
    private bool $generateTorrent = false;
    private string $ocrApi = self::DEFAULT_OCR_API;
    private ?array $tokenInfo = null;
    private ?array $loginParam = null;
    private ?array $qrcodeParam = null;
    private ?array $familyTransferFolder = null;
    private string $stateKey = '';
    private string $status = '';

    public static function info(): array
    {
        return self::metaInfo('189CloudPC');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->http = new Cloud189Http();
        $this->loginType = $this->addStr('login_type', 'password');
        if ($this->loginType === '') {
            $this->loginType = 'password';
        }
        $this->username = $this->addStr('username');
        $this->password = $this->addStr('password');
        $this->vcode = $this->addStr('validate_code');
        $this->smsCode = $this->addStr('sms_code');
        $this->accessToken = trim($this->addStr('access_token'));
        $this->refreshToken = trim($this->addStr('refresh_token'));
        $this->deviceId = trim($this->addStr('device_id'));
        $this->clientSn = trim($this->addStr('client_sn'));
        $this->jgOpenId = trim($this->addStr('jg_open_id'));
        $this->userFinger = trim($this->addStr('user_finger'));
        $this->orderBy = $this->addStr('order_by', 'filename');
        if ($this->orderBy === '') {
            $this->orderBy = 'filename';
        }
        $this->orderDirection = $this->addStr('order_direction', 'asc');
        if ($this->orderDirection === '') {
            $this->orderDirection = 'asc';
        }
        $this->type = $this->addStr('type', 'personal');
        $this->familyId = trim($this->addStr('family_id'));
        $this->uploadMethod = $this->addStr('upload_method', 'stream');
        if ($this->uploadMethod === '') {
            $this->uploadMethod = 'stream';
        }
        $thread = (int) $this->addStr('upload_thread', '3');
        $this->uploadThread = ($thread < 1 || $thread > 32) ? 3 : $thread;
        $this->familyTransfer = $this->addBool('family_transfer', false);
        $this->rapidUpload = $this->addBool('rapid_upload', false);
        $this->noUseOcr = $this->addBool('no_use_ocr', false);
        $this->generateTorrent = $this->addBool('generate_torrent', false);
        $customOcr = trim($this->addStr('ocr_api'));
        if ($customOcr !== '') {
            $this->ocrApi = $customOcr;
        }

        $root = trim($this->addStr('root_folder_id'));
        if ($this->isFamily()) {
            $this->rootId = ($root === '-11' || $root === '0' || $root === '') ? '' : $root;
        } else {
            $this->rootId = ($root === '' || $root === '0') ? '-11' : $root;
        }

        $id = (string) ($storage['id'] ?? '');
        $additionRaw = $storage['addition'] ?? '';
        if (is_array($additionRaw)) {
            $additionRaw = (string) json_encode($additionRaw);
        }
        $additionRaw = (string) $additionRaw;
        $this->stateKey = '189pc:' . $id . ':' . md5($additionRaw);
        $state = Cloud189Crypto::stateLoad($this->stateKey) ?? [];
        if (array_key_exists('access_token', $state)) {
            $this->accessToken = (string) $state['access_token'];
        }
        if (array_key_exists('refresh_token', $state)) {
            $this->refreshToken = (string) $state['refresh_token'];
        }
        if (!empty($state['device_id'])) {
            $this->deviceId = (string) $state['device_id'];
        }
        if (!empty($state['user_finger'])) {
            $this->userFinger = (string) $state['user_finger'];
        }
        $legacyPersist = [];
        if ($this->accessToken !== '' && $this->accessToken !== (string) ($this->addition['access_token'] ?? '')) {
            $legacyPersist['access_token'] = $this->accessToken;
        }
        if ($this->refreshToken !== '' && $this->refreshToken !== (string) ($this->addition['refresh_token'] ?? '')) {
            $legacyPersist['refresh_token'] = $this->refreshToken;
        }
        if ($this->deviceId !== '' && $this->deviceId !== (string) ($this->addition['device_id'] ?? '')) {
            $legacyPersist['device_id'] = $this->deviceId;
        }
        if ($this->userFinger !== '' && $this->userFinger !== (string) ($this->addition['user_finger'] ?? '')) {
            $legacyPersist['user_finger'] = $this->userFinger;
        }
        if ($legacyPersist !== []) {
            $this->persistAddition($legacyPersist);
        }

        if ($this->accessToken !== '') {
            $this->tokenInfo = [
                'accessToken' => $this->accessToken,
                'refreshToken' => $this->refreshToken,
            ];
            $this->refreshSession();
        } elseif ($this->refreshToken !== '') {
            $this->tokenInfo = ['refreshToken' => $this->refreshToken];
            $this->refreshToken();
        } else {
            $this->login();
        }

        if ($this->familyId === '') {
            $this->familyId = $this->getFamilyID();
        }
        if ($this->familyTransfer) {
            $this->createFamilyTransferFolder();
        }
    }

    private function isFamily(): bool
    {
        return $this->type === 'family';
    }

    private function updateState(array $patch): void
    {
        $state = Cloud189Crypto::stateLoad($this->stateKey) ?? [];
        $state = array_merge($state, $patch);
        Cloud189Crypto::stateSave($this->stateKey, $state);
    }

    /**
     * Persist state to both the legacy temp state file and the authoritative
     * storage addition so rotated credentials/identifiers survive requests
     * even when the temp file or addition fingerprint changes.
     *
     * @param array<string,mixed> $patch
     * @param array<string,mixed> $additionFields
     */
    private function persistState(array $patch, array $additionFields = []): void
    {
        $this->updateState($patch);
        if ($additionFields !== []) {
            $this->persistAddition($additionFields);
        }
    }

    // ------------------------------------------------------------------
    // Signing
    // ------------------------------------------------------------------

    /** @return array<string,string> */
    private function clientSuffix(): array
    {
        return [
            'clientType' => self::PC,
            'version' => self::VERSION,
            'channelId' => self::CHANNEL_ID,
            'rand' => Cloud189Crypto::randomInt(100000) . '_' . Cloud189Crypto::randomInt(10000000000),
        ];
    }

    /** @return array<string,string> */
    private function signatureHeader(string $url, string $method, string $params, bool $isFamily): array
    {
        $date = Cloud189Crypto::httpDate();
        $ti = $this->tokenInfo ?? [];
        $sessionKey = (string) ($isFamily ? ($ti['familySessionKey'] ?? '') : ($ti['sessionKey'] ?? ''));
        $sessionSecret = (string) ($isFamily ? ($ti['familySessionSecret'] ?? '') : ($ti['sessionSecret'] ?? ''));
        $data = sprintf(
            'SessionKey=%s&Operate=%s&RequestURI=%s&Date=%s',
            $sessionKey,
            strtoupper($method),
            Cloud189Crypto::urlPath($url),
            $date
        );
        if ($params !== '') {
            $data .= '&params=' . $params;
        }
        return [
            'Date' => $date,
            'SessionKey' => $sessionKey,
            'X-Request-ID' => Cloud189Crypto::uuid(),
            'Signature' => Cloud189Crypto::hmacSha1Hex($data, $sessionSecret, true),
        ];
    }

    /** @param array<string,string>|null $params */
    private function encryptParams(?array $params, bool $isFamily): string
    {
        if ($params === null) {
            return '';
        }
        ksort($params);
        $pairs = [];
        foreach ($params as $k => $v) {
            $pairs[] = $k . '=' . $v;
        }
        $encoded = implode('&', $pairs);
        $ti = $this->tokenInfo ?? [];
        $secret = (string) ($isFamily ? ($ti['familySessionSecret'] ?? '') : ($ti['sessionSecret'] ?? ''));
        return Cloud189Crypto::aesEcbHex($encoded, $secret);
    }

    // ------------------------------------------------------------------
    // HTTP wrapper
    // ------------------------------------------------------------------

    /**
     * @param array<string,string> $query
     * @param array<string,string>|null $form
     * @param array<string,string>|null $params encrypted query params
     * @param array<string,string> $extraHeaders
     * @return array{body:string,json:?array,fields:array<string,mixed>,status:int}
     */
    private function requestRaw(
        string $url,
        string $method,
        bool $isFamily = false,
        array $query = [],
        ?array $form = null,
        ?array $params = null,
        array $extraHeaders = [],
        int $retry = 0
    ): array {
        if ($this->tokenInfo === null) {
            throw new \RuntimeException('login failed');
        }
        $q = array_merge($this->clientSuffix(), $query);
        $paramsData = $this->encryptParams($params, $isFamily);
        if ($paramsData !== '') {
            $q['params'] = $paramsData;
        }
        $headers = array_merge([
            'Referer' => self::WEB_URL,
            'Accept' => 'application/json;charset=UTF-8',
        ], $this->signatureHeader($url, $method, $paramsData, $isFamily), $extraHeaders);
        $opts = [
            'query' => $q,
            'headers' => $headers,
            'timeout' => 60,
        ];
        if ($form !== null) {
            $opts['form'] = $form;
        }
        $res = $this->http->request($method, $url, $opts);
        $body = $res['body'];
        if (str_contains($body, 'userSessionBO is null') || str_contains($body, 'InvalidSessionKey')) {
            if ($retry >= 2) {
                throw new \RuntimeException('session expired after retry');
            }
            $this->refreshSession();
            return $this->requestRaw($url, $method, $isFamily, $query, $form, $params, $extraHeaders, $retry + 1);
        }
        $parsed = Cloud189Crypto::parseError($body);
        if ($parsed['error'] !== null) {
            throw $parsed['error'];
        }
        if ($res['status'] >= 400) {
            throw new \RuntimeException('request failed, status: ' . $res['status'] . ', body: ' . mb_substr($body, 0, 300));
        }
        $json = $parsed['json'];
        if ($json === null) {
            $json = Cloud189Crypto::decodeJson($body);
        }
        return [
            'body' => $body,
            'json' => $json,
            'fields' => $parsed['fields'],
            'status' => $res['status'],
        ];
    }

    // ------------------------------------------------------------------
    // Auth helpers
    // ------------------------------------------------------------------

    private function getUserFinger(): string
    {
        if ($this->userFinger === '') {
            $this->userFinger = (string) random_int(1000000000, 9999999999);
            $this->persistState(['user_finger' => $this->userFinger], ['user_finger' => $this->userFinger]);
        }
        return $this->userFinger;
    }

    /** @return array<string,string> */
    private function deviceParams(): array
    {
        $p = ['returnType' => 'JSON'];
        if ($this->clientSn !== '') {
            $p['clientSn'] = $this->clientSn;
        }
        if ($this->jgOpenId !== '') {
            $p['jgOpenId'] = $this->jgOpenId;
        }
        return $p;
    }

    /** @param array<string,mixed> $param */
    private function loginHeaders(array $param): array
    {
        $referer = (string) ($param['referer'] ?? '');
        return [
            'REQID' => (string) ($param['reqId'] ?? ''),
            'lt' => (string) ($param['lt'] ?? ''),
            'user-finger' => $this->getUserFinger(),
            'Referer' => $referer !== '' ? $referer : self::AUTH_URL,
        ];
    }

    private function applyDeviceID(): void
    {
        if ($this->deviceId !== '') {
            $this->http->setCookie('DEVICEID', $this->deviceId, 'e.189.cn', '/', false);
        }
    }

    /** @param array<string,mixed> $res response from Cloud189Http */
    private function saveDeviceID(array $res): void
    {
        foreach ((array) ($res['setCookies'] ?? []) as $c) {
            if (($c['name'] ?? '') === 'DEVICEID' && ($c['value'] ?? '') !== '') {
                $v = (string) $c['value'];
                if ($v !== $this->deviceId) {
                    $this->deviceId = $v;
                    $this->persistState(['device_id' => $v], ['device_id' => $v]);
                    $this->http->setCookie('DEVICEID', $v, 'e.189.cn', '/', false);
                }
                return;
            }
        }
    }

    private function login(): void
    {
        if ($this->loginType === 'qrcode') {
            $this->loginByQRCode();
            return;
        }
        if ($this->username === '' || $this->password === '') {
            throw new \RuntimeException('please fill in the username and password, or provide an access token / refresh token');
        }
        $this->loginByPassword();
    }

    private function loginByPassword(): void
    {
        if ($this->loginParam === null) {
            $this->initLoginParam();
        }
        $param = $this->loginParam;
        $res = $this->http->request('POST', self::AUTH_URL . '/api/logbox/oauth2/loginSubmit.do', [
            'headers' => array_merge([
                'Accept' => 'application/json;charset=UTF-8',
                'Referer' => self::WEB_URL,
            ], $this->loginHeaders($param)),
            'form' => [
                'version' => 'v2.0',
                'apToken' => '',
                'appKey' => self::APP_ID,
                'pageKey' => 'normal',
                'accountType' => self::ACCOUNT_TYPE,
                'userName' => (string) ($param['rsaUsername'] ?? ''),
                'password' => (string) ($param['rsaPassword'] ?? ''),
                'epd' => (string) ($param['rsaPassword'] ?? ''),
                'validateCode' => $this->vcode,
                'captchaToken' => (string) ($param['captchaToken'] ?? ''),
                'returnUrl' => self::RETURN_URL,
                'dynamicCheck' => 'FALSE',
                'clientType' => self::CLIENT_TYPE,
                'cb_SaveName' => '1',
                'isOauth2' => 'false',
                'state' => '',
                'paramId' => (string) ($param['paramId'] ?? ''),
            ],
        ]);
        $this->saveDeviceID($res);
        $json = $res['json'];
        if (!is_array($json)) {
            $this->vcode = '';
            $this->loginParam = null;
            throw new \RuntimeException('login failed: invalid response');
        }
        $result = (int) ($json['result'] ?? 0);
        $msg = (string) ($json['msg'] ?? '');
        $toUrl = (string) ($json['toUrl'] ?? '');
        $mobile = (string) ($json['mobile'] ?? '');
        $this->vcode = '';
        try {
            if ($result === self::SECOND_DEVICE_AUTH_RESULT) {
                $this->secondDeviceAuth($mobile);
                $this->loginParam = null;
                return;
            }
            if ($toUrl === '') {
                throw new \RuntimeException('login failed,No toUrl obtained, msg: ' . $msg);
            }
            $this->loginParam = null;
            $this->getSessionByRedirectURL($toUrl);
        } catch (\Throwable $e) {
            $this->status = $e->getMessage();
            if ($result !== self::SECOND_DEVICE_AUTH_RESULT) {
                $this->loginParam = null;
            }
            throw $e;
        }
    }

    private function encryptSecret(string $value): string
    {
        $param = $this->loginParam ?? [];
        return (string) ($param['rsaPrefix'] ?? '') . Cloud189Crypto::rsaEncryptUpperHex($value, (string) ($param['jRsaKey'] ?? ''));
    }

    private function secondDeviceAuth(string $mobile): void
    {
        if ($this->loginParam === null) {
            throw new \RuntimeException('second device verification is required, but login parameters are missing');
        }
        if ($mobile !== '') {
            $this->loginParam['secondAuthMobile'] = $mobile;
        }
        $mobileStored = (string) ($this->loginParam['secondAuthMobile'] ?? '');
        if ($mobileStored === '') {
            throw new \RuntimeException('second device verification is required, but no mobile was returned');
        }
        if ($this->smsCode !== '') {
            $code = $this->smsCode;
            $this->smsCode = '';
            $this->submitSecondDeviceAuth($code);
            return;
        }
        $res = $this->http->request('POST', self::AUTH_URL . '/api/logbox/oauth2/sendSmsCodeForSecondAuth.do', [
            'headers' => array_merge([
                'Accept' => 'application/json;charset=UTF-8',
                'Referer' => self::WEB_URL,
            ], $this->loginHeaders($this->loginParam)),
            'form' => [
                'mobile' => $mobileStored,
                'appKey' => self::APP_ID,
            ],
        ]);
        $json = $res['json'];
        $result = (int) ($json['result'] ?? -1);
        if ($result !== 0) {
            throw new \RuntimeException('failed to send the verification SMS: ' . (string) ($json['msg'] ?? ''));
        }
        $this->status = 'second device verification is required, an SMS code has been sent';
        throw new \RuntimeException('second device verification is required, an SMS code has been sent, please fill it into `sms_code` and save again');
    }

    private function submitSecondDeviceAuth(string $smsCode): void
    {
        $param = $this->loginParam;
        if ($param === null) {
            throw new \RuntimeException('second device verification is required, but login parameters are missing');
        }
        $res = $this->http->request('POST', self::AUTH_URL . '/api/logbox/oauth2/submitForSecondAuth.do', [
            'headers' => array_merge([
                'Accept' => 'application/json;charset=UTF-8',
                'Referer' => self::WEB_URL,
            ], $this->loginHeaders($param)),
            'form' => [
                'mobile' => (string) ($param['secondAuthMobile'] ?? ''),
                'appKey' => self::APP_ID,
                'userName' => (string) ($param['rsaUsername'] ?? ''),
                'epd' => $this->encryptSecret($smsCode),
                'accountType' => self::ACCOUNT_TYPE,
                'returnUrl' => self::RETURN_URL,
                'isOauth2' => 'false',
                'cb_SaveName' => '1',
                'state' => '',
                'paramId' => (string) ($param['paramId'] ?? ''),
            ],
        ]);
        $this->saveDeviceID($res);
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('second device verification failed: invalid response');
        }
        if ((int) ($json['result'] ?? -1) !== 0) {
            throw new \RuntimeException('second device verification failed: ' . (string) ($json['msg'] ?? ''));
        }
        $toUrl = (string) ($json['toUrl'] ?? '');
        if ($toUrl === '') {
            throw new \RuntimeException('second device verification failed, no toUrl obtained, msg: ' . (string) ($json['msg'] ?? ''));
        }
        $this->getSessionByRedirectURL($toUrl);
    }

    private function getSessionByRedirectURL(string $redirectURL): void
    {
        $query = array_merge($this->clientSuffix(), $this->deviceParams(), ['redirectURL' => $redirectURL]);
        $res = $this->http->request('POST', self::API_URL . '/getSessionForPC.action', [
            'query' => $query,
            'headers' => [
                'Accept' => 'application/json;charset=UTF-8',
                'Referer' => self::WEB_URL,
                'X-Request-ID' => Cloud189Crypto::uuid(),
            ],
        ]);
        $parsed = Cloud189Crypto::parseError($res['body']);
        if ($parsed['error'] !== null) {
            throw $parsed['error'];
        }
        $json = $parsed['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('get session failed: invalid response');
        }
        if ((int) ($json['res_code'] ?? 0) !== 0) {
            throw new \RuntimeException((string) ($json['res_message'] ?? 'get session failed'));
        }
        $this->accessToken = (string) ($json['accessToken'] ?? '');
        $this->refreshToken = (string) ($json['refreshToken'] ?? '');
        $this->tokenInfo = $json;
        $this->persistState([
            'access_token' => $this->accessToken,
            'refresh_token' => $this->refreshToken,
        ], [
            'access_token' => $this->accessToken,
            'refresh_token' => $this->refreshToken,
        ]);
    }

    // QR login

    private function initQRCodeParam(): void
    {
        $base = $this->initBaseParams();
        $res = $this->http->request('POST', self::AUTH_URL . '/api/logbox/oauth2/getUUID.do', [
            'headers' => array_merge([
                'Accept' => 'application/json;charset=UTF-8',
                'Referer' => self::WEB_URL,
            ], $this->loginHeaders($base)),
            'form' => ['appId' => self::APP_ID],
        ]);
        $json = $res['json'];
        if (!is_array($json) || (string) ($json['uuid'] ?? '') === '') {
            throw new \RuntimeException('failed to get the QR code uuid');
        }
        $qp = $base;
        $qp['uuid'] = (string) $json['uuid'];
        $qp['encodeuuid'] = (string) ($json['encodeuuid'] ?? '');
        $qp['encryuuid'] = (string) ($json['encryuuid'] ?? '');
        $this->qrcodeParam = $qp;
        $this->updateState(['qr_param' => $qp]);
        $this->genQRCode('please scan the QR code with the 189 Cloud app, then save the settings again.');
    }

    private function loginByQRCode(): void
    {
        if ($this->qrcodeParam === null) {
            $state = Cloud189Crypto::stateLoad($this->stateKey) ?? [];
            if (is_array($state['qr_param'] ?? null)) {
                $this->qrcodeParam = $state['qr_param'];
            }
        }
        if ($this->qrcodeParam === null) {
            $this->initQRCodeParam();
        }
        $deadline = time() + 20;
        $lastStatus = -106;
        while (true) {
            $state = $this->checkQRCodeState();
            if ($state === null) {
                throw new \RuntimeException('failed to check QR code state');
            }
            $status = (int) ($state['status'] ?? 0);
            $lastStatus = $status;
            if ($status === 0) {
                $this->qrcodeParam = null;
                $this->updateState(['qr_param' => null]);
                $this->getSessionByRedirectURL((string) ($state['redirectUrl'] ?? ''));
                return;
            }
            if ($status !== -106 && $status !== -11002) {
                $this->qrcodeParam = null;
                $this->updateState(['qr_param' => null]);
                if ($status === -11001) {
                    throw new \RuntimeException('QR code expired, please try again');
                }
                throw new \RuntimeException('QR code login failed with status ' . $status . ': ' . (string) ($state['msg'] ?? ''));
            }
            if (time() + 2 > $deadline) {
                break;
            }
            sleep(2);
        }
        if ($lastStatus === -11002) {
            $this->genQRCode('QR code has been scanned, please confirm the login on your phone and save again');
        }
        $this->genQRCode('QR code has not been scanned yet, please scan and save again');
    }

    /** @return array<string,mixed>|null */
    private function checkQRCodeState(): ?array
    {
        if ($this->qrcodeParam === null) {
            return null;
        }
        $nowMs = Cloud189Crypto::timestampMs();
        $res = $this->http->request('POST', self::AUTH_URL . '/api/logbox/oauth2/qrcodeLoginState.do', [
            'headers' => array_merge([
                'Accept' => 'application/json;charset=UTF-8',
                'Referer' => self::WEB_URL,
            ], $this->loginHeaders($this->qrcodeParam)),
            'form' => [
                'appId' => self::APP_ID,
                'clientType' => self::QR_CLIENT_TYPE,
                'returnUrl' => self::RETURN_URL,
                'paramId' => (string) ($this->qrcodeParam['paramId'] ?? ''),
                'uuid' => (string) ($this->qrcodeParam['uuid'] ?? ''),
                'encryuuid' => (string) ($this->qrcodeParam['encryuuid'] ?? ''),
                'cb_SaveName' => '3',
                'isOauth2' => 'false',
                'state' => '',
                'date' => Cloud189Crypto::formatDate($nowMs),
                'timeStamp' => (string) $nowMs,
            ],
        ]);
        return is_array($res['json']) ? $res['json'] : null;
    }

    private function genQRCode(string $text): void
    {
        $uuid = (string) ($this->qrcodeParam['uuid'] ?? '');
        try {
            $qrImg = QrCode::svgDataUrl($uuid);
        } catch (\Throwable) {
            $qrImg = '';
        }
        $html = "<body>\n\tstate: " . htmlspecialchars($text, ENT_QUOTES)
            . ($qrImg !== '' ? "\n\t<br><img src=\"" . htmlspecialchars($qrImg, ENT_QUOTES) . "\"/>" : '')
            . "\n    <br>Or Click here: <a href=\"" . htmlspecialchars($uuid, ENT_QUOTES) . "\">Login</a>\n</body>";
        throw new \RuntimeException("need verify: \n" . $html);
    }

    // ------------------------------------------------------------------
    // Base login params / captcha
    // ------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function initBaseParams(): array
    {
        $this->http->clearCookies();
        $this->applyDeviceID();
        $res = $this->http->request('GET', self::WEB_URL . '/api/portal/unifyLoginForPC.action', [
            'query' => [
                'appId' => self::APP_ID,
                'clientType' => self::CLIENT_TYPE,
                'returnURL' => self::RETURN_URL,
                'timeStamp' => (string) Cloud189Crypto::timestampMs(),
            ],
            'headers' => [
                'Accept' => 'application/json;charset=UTF-8',
                'Referer' => self::WEB_URL,
            ],
            'timeout' => 60,
        ]);
        $param = $this->parseBaseParamFromRedirect($res['finalUrl']);
        if ($param === null) {
            $param = $this->parseBaseParamFromPage($res['body']);
        }
        if ($param !== null && $param['fromRedirect']) {
            unset($param['fromRedirect']);
            $appConf = $this->http->request('POST', self::AUTH_URL . '/api/logbox/oauth2/appConf.do', [
                'headers' => array_merge([
                    'Accept' => 'application/json;charset=UTF-8',
                    'Referer' => self::WEB_URL,
                ], $this->loginHeaders($param)),
                'form' => [
                    'version' => '2.0',
                    'appKey' => self::APP_ID,
                ],
            ]);
            $json = $appConf['json'];
            $ok = false;
            if (is_array($json)) {
                $result = $json['result'] ?? null;
                if ($result === null) {
                    $ok = true;
                } elseif (is_string($result)) {
                    $ok = ($result === '0' || $result === '');
                } elseif (is_int($result) || is_float($result)) {
                    $ok = ((int) $result === 0);
                }
            }
            $paramId = is_array($json) ? (string) ($json['data']['paramId'] ?? '') : '';
            if (!$ok || $paramId === '') {
                throw new \RuntimeException('failed to get the login paramId: ' . (is_array($json) ? (string) ($json['msg'] ?? '') : ''));
            }
            $param['paramId'] = $paramId;
        }
        if ($param === null) {
            throw new \RuntimeException('failed to get login parameters');
        }
        unset($param['fromRedirect']);
        return $param;
    }

    /** @return array<string,mixed>|null */
    private function parseBaseParamFromRedirect(string $finalUrl): ?array
    {
        if ($finalUrl === '') {
            return null;
        }
        $parts = parse_url($finalUrl);
        if ($parts === false) {
            return null;
        }
        parse_str($parts['query'] ?? '', $q);
        $lt = (string) ($q['lt'] ?? '');
        $reqId = (string) ($q['reqId'] ?? '');
        if ($lt === '' || $reqId === '') {
            return null;
        }
        return [
            'lt' => $lt,
            'reqId' => $reqId,
            'referer' => $finalUrl,
            'paramId' => '',
            'captchaToken' => '',
            'fromRedirect' => true,
        ];
    }

    /** @return array<string,mixed> */
    private function parseBaseParamFromPage(string $body): array
    {
        $lt = $this->matchLoginParam($body, '/lt = "(.+?)"/', 'lt');
        $reqId = $this->matchLoginParam($body, '/reqId = "(.+?)"/', 'reqId');
        $paramId = $this->matchLoginParam($body, '/paramId = "(.+?)"/', 'paramId');
        $captchaToken = '';
        if (preg_match("/'captchaToken' value='(.+?)'/", $body, $m)) {
            $captchaToken = $m[1];
        }
        $encryptUrl = '';
        if (preg_match('/encryptUrl = "(.+?)"/', $body, $m)) {
            $encryptUrl = $m[1];
        }
        $referer = self::AUTH_URL . '/api/logbox/separate/web/index.html?'
            . 'appId=' . urlencode(self::APP_ID)
            . '&lt=' . urlencode($lt)
            . '&reqId=' . urlencode($reqId);
        if ($encryptUrl !== '') {
            $referer .= '&encryptUrl=' . urlencode($encryptUrl);
        }
        return [
            'lt' => $lt,
            'reqId' => $reqId,
            'referer' => $referer,
            'paramId' => $paramId,
            'captchaToken' => $captchaToken,
            'fromRedirect' => false,
        ];
    }

    private function matchLoginParam(string $body, string $pattern, string $name): string
    {
        if (!preg_match($pattern, $body, $m) || !isset($m[1])) {
            throw new \RuntimeException('failed to get ' . $name . ' from the login page');
        }
        return (string) $m[1];
    }

    private function initLoginParam(): void
    {
        $this->loginParam = null;
        $base = $this->initBaseParams();
        $this->loginParam = array_merge($base, [
            'rsaUsername' => '',
            'rsaPassword' => '',
            'jRsaKey' => '',
            'rsaPrefix' => '',
            'secondAuthMobile' => '',
        ]);
        $res = $this->http->request('POST', self::AUTH_URL . '/api/logbox/config/encryptConf.do', [
            'headers' => [
                'Accept' => 'application/json;charset=UTF-8',
                'Referer' => self::WEB_URL,
            ],
            'form' => ['appId' => self::APP_ID],
        ]);
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('get encrypt conf failed');
        }
        $pubKey = (string) ($json['data']['pubKey'] ?? '');
        $pre = (string) ($json['data']['pre'] ?? '');
        $this->loginParam['jRsaKey'] = "-----BEGIN PUBLIC KEY-----\n" . $pubKey . "\n-----END PUBLIC KEY-----";
        $this->loginParam['rsaPrefix'] = $pre;
        $this->loginParam['rsaUsername'] = $this->encryptSecret($this->username);
        $this->loginParam['rsaPassword'] = $this->encryptSecret($this->password);

        $res = $this->http->request('POST', self::AUTH_URL . '/api/logbox/oauth2/needcaptcha.do', [
            'headers' => array_merge([
                'Accept' => 'application/json;charset=UTF-8',
                'Referer' => self::WEB_URL,
            ], $this->loginHeaders($this->loginParam)),
            'form' => [
                'appKey' => self::APP_ID,
                'accountType' => self::ACCOUNT_TYPE,
                'userName' => (string) $this->loginParam['rsaUsername'],
            ],
        ]);
        if (trim($res['body']) === '0') {
            return;
        }
        $img = $this->http->request('GET', self::AUTH_URL . '/api/logbox/oauth2/picCaptcha.do', [
            'query' => [
                'token' => (string) ($this->loginParam['captchaToken'] ?? ''),
                'REQID' => (string) ($this->loginParam['reqId'] ?? ''),
                'rnd' => (string) Cloud189Crypto::timestampMs(),
            ],
            'headers' => [
                'Accept' => 'application/json;charset=UTF-8',
                'Referer' => self::WEB_URL,
            ],
        ]);
        $imgBody = $img['body'];
        if (strlen($imgBody) > 20) {
            if ($this->ocrApi !== '' && !$this->noUseOcr) {
                $ocrRes = $this->postOcr($imgBody);
                if (is_array($ocrRes) && (int) ($ocrRes['status'] ?? 0) === 200) {
                    $this->vcode = (string) ($ocrRes['result'] ?? '');
                    return;
                }
            }
            throw new \RuntimeException('need img validate code: <img src="data:image/png;base64,' . base64_encode($imgBody) . '"/>');
        }
    }

    /** @return array<string,mixed>|null */
    private function postOcr(string $imgBody): ?array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ol189_ocr_');
        if ($tmp === false) {
            return null;
        }
        try {
            file_put_contents($tmp, $imgBody);
            $res = $this->http->request('POST', $this->ocrApi, [
                'multipart' => [
                    'image' => new \CURLFile($tmp, 'image/png', 'validateCode.png'),
                ],
                'headers' => ['Accept' => 'application/json'],
                'cookies' => false,
                'timeout' => 60,
            ]);
            return is_array($res['json']) ? $res['json'] : null;
        } catch (\Throwable) {
            return null;
        } finally {
            @unlink($tmp);
        }
    }

    // ------------------------------------------------------------------
    // Session / token refresh
    // ------------------------------------------------------------------

    private function refreshSession(int $retryCount = 0): void
    {
        $ti = $this->tokenInfo ?? [];
        $query = array_merge($this->clientSuffix(), $this->deviceParams(), [
            'appId' => self::APP_ID,
            'accessToken' => (string) ($ti['accessToken'] ?? ''),
        ]);
        $res = $this->http->request('GET', self::API_URL . '/getSessionForPC.action', [
            'query' => $query,
            'headers' => [
                'Accept' => 'application/json;charset=UTF-8',
                'Referer' => self::WEB_URL,
                'X-Request-ID' => Cloud189Crypto::uuid(),
            ],
            'timeout' => 60,
        ]);
        $parsed = Cloud189Crypto::parseError($res['body']);
        if ($parsed['error'] !== null) {
            $err = $parsed['error'];
            if ($err->resCode === 'UserInvalidOpenToken' || $err->apiCode === 'UserInvalidOpenToken' || $err->errorCode === 'UserInvalidOpenToken') {
                $this->refreshToken($retryCount);
                return;
            }
            throw $err;
        }
        $json = $parsed['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('refresh session failed: invalid response');
        }
        if ((int) ($json['res_code'] ?? 0) !== 0) {
            if ((string) ($json['res_code'] ?? '') === 'UserInvalidOpenToken') {
                $this->refreshToken($retryCount);
                return;
            }
            throw new \RuntimeException((string) ($json['res_message'] ?? 'refresh session failed'));
        }
        $ti = $this->tokenInfo ?? [];
        $sessionKeys = [
            'res_code', 'res_message', 'loginName', 'keepAlive', 'getFileDiffSpan', 'getUserInfoSpan',
            'sessionKey', 'sessionSecret', 'familySessionKey', 'familySessionSecret',
        ];
        foreach ($sessionKeys as $k) {
            if (array_key_exists($k, $json)) {
                $ti[$k] = $json[$k];
            }
        }
        $this->tokenInfo = $ti;
    }

    private function refreshToken(int $retryCount = 0): void
    {
        if ($retryCount >= 3) {
            if ($this->refreshToken !== '') {
                $this->refreshToken = '';
                $this->persistState(['refresh_token' => ''], ['refresh_token' => '']);
            }
            throw new \RuntimeException('refresh token failed after maximum retries');
        }
        $ti = $this->tokenInfo ?? [];
        $res = $this->http->request('POST', self::AUTH_URL . '/api/oauth2/refreshToken.do', [
            'headers' => [
                'Accept' => 'application/json;charset=UTF-8',
                'Referer' => self::WEB_URL,
            ],
            'form' => [
                'clientId' => self::APP_ID,
                'refreshToken' => (string) ($ti['refreshToken'] ?? ''),
                'grantType' => 'refresh_token',
                'format' => 'json',
            ],
        ]);
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('refresh token failed: invalid response');
        }
        $result = (int) ($json['result'] ?? 0);
        $msg = (string) ($json['msg'] ?? '');
        $access = (string) ($json['accessToken'] ?? '');
        $refresh = (string) ($json['refreshToken'] ?? '');
        if ($result !== 0 || $access === '') {
            $refreshErr = $msg !== ''
                ? sprintf('refresh token failed, result: %d, msg: %s', $result, $msg)
                : sprintf('refresh token failed, result: %d', $result);
            if ($this->refreshToken !== '') {
                $this->refreshToken = '';
                $this->persistState(['refresh_token' => ''], ['refresh_token' => '']);
            }
            if ($this->loginType === 'qrcode') {
                throw new \RuntimeException('QR code session has expired, please re-scan the code to log in: ' . $refreshErr);
            }
            if ($this->username === '' || $this->password === '') {
                throw new \RuntimeException($refreshErr);
            }
            $this->login();
            return;
        }
        $this->accessToken = $access;
        $this->refreshToken = $refresh;
        $ti['accessToken'] = $access;
        $ti['refreshToken'] = $refresh;
        $this->tokenInfo = $ti;
        $this->persistState([
            'access_token' => $access,
            'refresh_token' => $refresh,
        ], [
            'access_token' => $access,
            'refresh_token' => $refresh,
        ]);
        $this->refreshSession($retryCount + 1);
    }

    // ------------------------------------------------------------------
    // Listing / path resolution
    // ------------------------------------------------------------------

    private static function normalizeName(string $name): string
    {
        return str_replace("\\'", "'", $name);
    }

    /**
     * @return array{count:int,entries:array<int,array<string,mixed>>}
     */
    private function getFilesWithPage(
        string $fileId,
        bool $isFamily,
        int $pageNum,
        int $pageSize,
        string $orderBy,
        string $orderDirection
    ): array {
        $fullUrl = self::API_URL . ($isFamily ? '/family/file' : '') . '/listFiles.action';
        $query = [
            'folderId' => $fileId,
            'fileType' => '0',
            'mediaAttr' => '0',
            'iconOption' => '5',
            'pageNum' => (string) $pageNum,
            'pageSize' => (string) $pageSize,
        ];
        if ($isFamily) {
            $query['familyId'] = $this->familyId;
            $query['orderBy'] = self::toFamilyOrderBy($orderBy);
            $query['descending'] = self::toDesc($orderDirection);
        } else {
            $query['recursive'] = '0';
            $query['orderBy'] = $orderBy;
            $query['descending'] = self::toDesc($orderDirection);
        }
        $json = $this->requestRaw($fullUrl, 'GET', $isFamily, $query)['json'] ?? [];
        $ao = is_array($json['fileListAO'] ?? null) ? $json['fileListAO'] : [];
        $count = (int) ($ao['count'] ?? 0);
        $entries = [];
        foreach ((array) ($ao['folderList'] ?? []) as $folder) {
            if (!is_array($folder)) {
                continue;
            }
            $ts = Cloud189Crypto::parseTime($folder['lastOpTime'] ?? '');
            $created = Cloud189Crypto::parseTime($folder['createDate'] ?? '');
            $rawName = (string) ($folder['name'] ?? '');
            $entries[] = [
                'id' => (string) ($folder['id'] ?? ''),
                'name' => self::normalizeName($rawName),
                'rawName' => $rawName,
                'isDir' => true,
                'size' => 0,
                'modified' => $ts,
                'created' => $created,
                'thumb' => '',
                'md5' => '',
            ];
        }
        foreach ((array) ($ao['fileList'] ?? []) as $file) {
            if (!is_array($file)) {
                continue;
            }
            $ts = Cloud189Crypto::parseTime($file['lastOpTime'] ?? '');
            $created = Cloud189Crypto::parseTime($file['createDate'] ?? '');
            $rawName = (string) ($file['name'] ?? '');
            $entries[] = [
                'id' => (string) ($file['id'] ?? ''),
                'name' => self::normalizeName($rawName),
                'rawName' => $rawName,
                'isDir' => false,
                'size' => (int) ($file['size'] ?? 0),
                'modified' => $ts,
                'created' => $created,
                'thumb' => (string) ($file['icon']['smallUrl'] ?? ''),
                'md5' => (string) ($file['md5'] ?? ''),
            ];
        }
        return ['count' => $count, 'entries' => $entries];
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $fileId, bool $isFamily): array
    {
        $out = [];
        $pageSize = 1000;
        for ($pageNum = 1; $pageNum <= 10000; $pageNum++) {
            $resp = $this->getFilesWithPage($fileId, $isFamily, $pageNum, $pageSize, $this->orderBy, $this->orderDirection);
            if ($resp['count'] === 0) {
                break;
            }
            foreach ($resp['entries'] as $entry) {
                $out[] = $entry;
            }
            if (count($resp['entries']) < $pageSize) {
                break;
            }
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function findFileByName(string $searchName, string $folderId, bool $isFamily): array
    {
        for ($pageNum = 1; $pageNum <= 1000; $pageNum++) {
            $resp = $this->getFilesWithPage($folderId, $isFamily, $pageNum, 10, 'filename', 'asc');
            if ($resp['count'] === 0) {
                throw new \RuntimeException('object not found');
            }
            foreach ($resp['entries'] as $entry) {
                if (empty($entry['isDir']) && $entry['rawName'] === $searchName) {
                    return $entry;
                }
            }
        }
        throw new \RuntimeException('object not found');
    }

    private function resolveDirId(string $path): string
    {
        $path = Path::fixAndClean($path);
        if ($path === '/') {
            return $this->rootId;
        }
        $cur = $this->rootId;
        $isFamily = $this->isFamily();
        foreach (explode('/', trim($path, '/')) as $segment) {
            if ($segment === '') {
                continue;
            }
            $found = null;
            foreach ($this->getFiles($cur, $isFamily) as $entry) {
                if ($entry['isDir'] && ($entry['name'] === $segment || $entry['rawName'] === $segment)) {
                    $found = $entry;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found: ' . $path);
            }
            $cur = $found['id'];
        }
        return $cur;
    }

    /** @return array<string,mixed> */
    private function resolveEntry(string $path): array
    {
        $path = Path::fixAndClean($path);
        if ($path === '/') {
            return [
                'id' => $this->rootId,
                'name' => '',
                'rawName' => '',
                'isDir' => true,
                'size' => 0,
                'modified' => 0,
                'created' => 0,
                'thumb' => '',
                'md5' => '',
                'parentId' => '',
            ];
        }
        $parent = Path::dir($path);
        $base = Path::base($path);
        $parentId = $this->resolveDirId($parent);
        foreach ($this->getFiles($parentId, $this->isFamily()) as $entry) {
            if ($entry['name'] === $base || $entry['rawName'] === $base) {
                $entry['parentId'] = $parentId;
                return $entry;
            }
        }
        throw new \RuntimeException('object not found: ' . $path);
    }

    /** @param array<string,mixed> $entry */
    private function entryToObj(array $entry, string $path): Obj
    {
        if (!empty($entry['isDir'])) {
            $obj = Obj::dir((string) ($entry['name'] ?? ''), (int) ($entry['modified'] ?? 0), (int) ($entry['created'] ?? 0));
        } else {
            $obj = Obj::file(
                (string) ($entry['name'] ?? ''),
                (int) ($entry['size'] ?? 0),
                (int) ($entry['modified'] ?? 0),
                (int) ($entry['created'] ?? 0)
            );
        }
        $obj->id = (string) ($entry['id'] ?? '');
        $obj->path = $path;
        $obj->thumb = (string) ($entry['thumb'] ?? '');
        if (!empty($entry['md5'])) {
            $obj->hashInfo = ['md5' => (string) $entry['md5']];
        }
        return $obj;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean($dir);
        $folderId = $this->resolveDirId($dir);
        $out = [];
        foreach ($this->getFiles($folderId, $this->isFamily()) as $entry) {
            $out[] = $this->entryToObj($entry, Path::join($dir, (string) $entry['name']));
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean($path);
        if ($path === '/') {
            $obj = Obj::dir('root');
            $obj->id = $this->rootId;
            $obj->path = '/';
            return $obj;
        }
        $entry = $this->resolveEntry($path);
        return $this->entryToObj($entry, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id;
        if ($id === '') {
            $id = (string) ($this->resolveEntry($path)['id'] ?? '');
        }
        $isFamily = $this->isFamily();
        $fullUrl = self::API_URL . ($isFamily ? '/family/file' : '') . '/getFileDownloadUrl.action';
        $query = ['fileId' => $id];
        if ($isFamily) {
            $query['familyId'] = $this->familyId;
        } else {
            $query['dt'] = '3';
            $query['flag'] = '1';
        }
        $json = $this->requestRaw($fullUrl, 'GET', $isFamily, $query)['json'] ?? [];
        $url = (string) ($json['fileDownloadUrl'] ?? '');
        $url = str_replace('&amp;', '&', $url);
        $pos = strpos($url, 'http://');
        if ($pos !== false) {
            $url = substr_replace($url, 'https://', $pos, 7);
        }
        $res = $this->http->request('GET', $url, [
            'follow' => false,
            'headers' => ['User-Agent' => Cloud189Http::BASE_UA],
            'cookies' => false,
            'timeout' => 30,
        ]);
        if ($res['status'] === 302) {
            $loc = (string) ($res['headers']['location'] ?? '');
            if ($loc !== '') {
                $url = $loc;
            }
        }
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => ['User-Agent' => Cloud189Http::BASE_UA],
            'contentLength' => $file->size,
        ];
    }

    // ------------------------------------------------------------------
    // Write: file management
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $isFamily = $this->isFamily();
        $parentId = $this->resolveDirId($parentDir);
        $fullUrl = self::API_URL . ($isFamily ? '/family/file' : '') . '/createFolder.action';
        $query = [
            'folderName' => $name,
            'relativePath' => '',
        ];
        if ($isFamily) {
            $query['familyId'] = $this->familyId;
            $query['parentId'] = $parentId;
        } else {
            $query['parentFolderId'] = $parentId;
        }
        $this->requestRaw($fullUrl, 'POST', $isFamily, $query);
    }

    public function rename(string $path, string $newName): void
    {
        $entry = $this->resolveEntry($path);
        $isFamily = $this->isFamily();
        $fullUrl = self::API_URL;
        $method = 'POST';
        $query = [];
        if ($isFamily) {
            $fullUrl .= '/family/file';
            $method = 'GET';
            $query['familyId'] = $this->familyId;
        }
        if (!empty($entry['isDir'])) {
            $fullUrl .= '/renameFolder.action';
            $query['folderId'] = (string) $entry['id'];
            $query['destFolderName'] = $newName;
        } else {
            $fullUrl .= '/renameFile.action';
            $query['fileId'] = (string) $entry['id'];
            $query['destFileName'] = $newName;
        }
        try {
            $this->requestRaw($fullUrl, $method, $isFamily, $query);
        } catch (Cloud189RespError $e) {
            if ($e->resCode === 'FileAlreadyExists' || $e->apiCode === 'FileAlreadyExists') {
                throw new \RuntimeException('object already exists');
            }
            throw $e;
        }
        if (empty($entry['isDir']) && $this->generateTorrent && !empty($entry['parentId'])) {
            $this->torrentFollowRename((string) $entry['parentId'], (string) $entry['rawName'], $newName);
        }
    }

    /**
     * @param array<string,mixed> $other
     * @param array<int,array<string,mixed>> $taskInfos
     * @return array<string,mixed>
     */
    private function createBatchTask(string $type, string $familyID, string $targetFolderId, array $other, array $taskInfos): array
    {
        $form = [
            'type' => $type,
            'taskInfos' => (string) json_encode($taskInfos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        if ($targetFolderId !== '') {
            $form['targetFolderId'] = $targetFolderId;
        }
        if ($familyID !== '') {
            $form['familyId'] = $familyID;
        }
        foreach ($other as $k => $v) {
            $form[$k] = $v;
        }
        return $this->requestRaw(self::API_URL . '/batch/createBatchTask.action', 'POST', $familyID !== '', [], $form)['json'] ?? [];
    }

    /** @return array<string,mixed> */
    private function checkBatchTask(string $type, string $taskId): array
    {
        return $this->requestRaw(self::API_URL . '/batch/checkBatchTask.action', 'POST', false, [], [
            'type' => $type,
            'taskId' => $taskId,
        ])['json'] ?? [];
    }

    private function manageBatchTask(string $type, string $taskId, string $targetFolderId, array $taskInfos): void
    {
        $this->requestRaw(self::API_URL . '/batch/manageBatchTask.action', 'POST', false, [], [
            'targetFolderId' => $targetFolderId,
            'type' => $type,
            'taskId' => $taskId,
            'taskInfos' => (string) json_encode($taskInfos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    private function waitBatchTask(string $type, string $taskId, int $sleepMicros): void
    {
        for ($i = 0; $i < 600; $i++) {
            $state = $this->checkBatchTask($type, $taskId);
            $status = (int) ($state['taskStatus'] ?? 0);
            if ($status === 2) {
                throw new \RuntimeException('there is a conflict with the target object');
            }
            if ($status === 4) {
                $failed = (int) ($state['failedCount'] ?? 0);
                if ($failed > 0) {
                    throw new \RuntimeException(sprintf('189pc %s batch task %s finished with %d failed', $type, $taskId, $failed));
                }
                return;
            }
            usleep($sleepMicros);
        }
        throw new \RuntimeException('wait batch task timeout');
    }

    /** @param array<string,mixed> $entry */
    private function batchInfo(array $entry): array
    {
        return [
            'fileId' => (string) $entry['id'],
            'fileName' => (string) $entry['rawName'],
            'isFolder' => !empty($entry['isDir']) ? 1 : 0,
        ];
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean($srcPath);
        $dstDir = Path::fixAndClean($dstDir);
        $entry = $this->resolveEntry($srcPath);
        $dstId = $this->resolveDirId($dstDir);
        $isFamily = $this->isFamily();
        $other = ['targetFileName' => Path::base($dstDir)];
        $resp = $this->createBatchTask('MOVE', $isFamily ? $this->familyId : '', $dstId, $other, [$this->batchInfo($entry)]);
        $taskId = (string) ($resp['taskId'] ?? '');
        if ($taskId !== '') {
            $this->waitBatchTask('MOVE', $taskId, 400000);
        }
        if (empty($entry['isDir']) && $this->generateTorrent && !empty($entry['parentId'])) {
            $this->torrentFollowMove((string) $entry['parentId'], (string) $entry['rawName'], $dstDir, $dstId);
        }
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean($srcPath);
        $dstDir = Path::fixAndClean($dstDir);
        $entry = $this->resolveEntry($srcPath);
        $dstId = $this->resolveDirId($dstDir);
        $isFamily = $this->isFamily();
        $other = ['targetFileName' => Path::base($dstDir)];
        $resp = $this->createBatchTask('COPY', $isFamily ? $this->familyId : '', $dstId, $other, [$this->batchInfo($entry)]);
        $taskId = (string) ($resp['taskId'] ?? '');
        if ($taskId !== '') {
            $this->waitBatchTask('COPY', $taskId, 1000000);
        }
        if (empty($entry['isDir']) && $this->generateTorrent && !empty($entry['parentId'])) {
            $this->torrentFollowCopy((string) $entry['parentId'], (string) $entry['rawName'], $dstDir, $dstId);
        }
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $path = Path::fixAndClean($path);
        $entry = $this->resolveEntry($path);
        if ($isDir) {
            $entry['isDir'] = true;
        }
        $isFamily = $this->isFamily();
        $resp = $this->createBatchTask('DELETE', $isFamily ? $this->familyId : '', '', [], [$this->batchInfo($entry)]);
        $taskId = (string) ($resp['taskId'] ?? '');
        if ($taskId !== '') {
            $this->waitBatchTask('DELETE', $taskId, 200000);
        }
    }

    // ------------------------------------------------------------------
    // Torrent follow helpers (synchronous instead of Go goroutines)
    // ------------------------------------------------------------------

    private function torrentFollowMove(string $srcFolderId, string $srcName, string $dstDir, string $dstId): void
    {
        try {
            $src = $this->findFileByName($srcName . '.cas.torrent', $srcFolderId, $this->isFamily());
            $isFamily = $this->isFamily();
            $resp = $this->createBatchTask('MOVE', $isFamily ? $this->familyId : '', $dstId, ['targetFileName' => Path::base($dstDir)], [[
                'fileId' => (string) $src['id'],
                'fileName' => (string) $src['rawName'],
                'isFolder' => 0,
            ]]);
            $taskId = (string) ($resp['taskId'] ?? '');
            if ($taskId !== '') {
                $this->waitBatchTask('MOVE', $taskId, 400000);
            }
        } catch (\Throwable) {
        }
    }

    private function torrentFollowCopy(string $srcFolderId, string $srcName, string $dstDir, string $dstId): void
    {
        try {
            $src = $this->findFileByName($srcName . '.cas.torrent', $srcFolderId, $this->isFamily());
            $isFamily = $this->isFamily();
            $resp = $this->createBatchTask('COPY', $isFamily ? $this->familyId : '', $dstId, ['targetFileName' => Path::base($dstDir)], [[
                'fileId' => (string) $src['id'],
                'fileName' => (string) $src['rawName'],
                'isFolder' => 0,
            ]]);
            $taskId = (string) ($resp['taskId'] ?? '');
            if ($taskId !== '') {
                $this->waitBatchTask('COPY', $taskId, 1000000);
            }
        } catch (\Throwable) {
        }
    }

    private function torrentFollowRename(string $folderId, string $oldFileName, string $newFileName): void
    {
        try {
            $src = $this->findFileByName($oldFileName . '.cas.torrent', $folderId, $this->isFamily());
            $isFamily = $this->isFamily();
            $fullUrl = self::API_URL;
            $method = 'POST';
            $query = [];
            if ($isFamily) {
                $fullUrl .= '/family/file';
                $method = 'GET';
                $query['familyId'] = $this->familyId;
            }
            $fullUrl .= '/renameFile.action';
            $query['fileId'] = (string) $src['id'];
            $query['destFileName'] = $newFileName . '.cas.torrent';
            $this->requestRaw($fullUrl, $method, $isFamily, $query);
        } catch (\Throwable) {
        }
    }

    // ------------------------------------------------------------------
    // Family / transfer helpers
    // ------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    private function getFamilyInfoList(): array
    {
        $json = $this->requestRaw(self::API_URL . '/family/manage/getFamilyList.action', 'GET', true)['json'] ?? [];
        $list = $json['familyInfoResp'] ?? [];
        return is_array($list) ? $list : [];
    }

    private function getFamilyID(): string
    {
        $infos = $this->getFamilyInfoList();
        if (count($infos) === 0) {
            throw new \RuntimeException('cannot get automatically,please input family_id');
        }
        $ti = $this->tokenInfo ?? [];
        $loginName = (string) ($ti['loginName'] ?? '');
        foreach ($infos as $info) {
            if (!is_array($info)) {
                continue;
            }
            if (str_contains($loginName, (string) ($info['remarkName'] ?? ''))) {
                return (string) ($info['familyId'] ?? '');
            }
        }
        $first = $infos[0] ?? [];
        return is_array($first) ? (string) ($first['familyId'] ?? '') : '';
    }

    private function createFamilyTransferFolder(): void
    {
        $json = $this->requestRaw(self::API_URL . '/family/file/createFolder.action', 'POST', true, [
            'folderName' => 'FamilyTransferFolder',
            'familyId' => $this->familyId,
        ])['json'] ?? [];
        $this->familyTransferFolder = $json;
    }

    private function cleanFamilyTransfer(): void
    {
        if ($this->familyTransferFolder === null) {
            return;
        }
        $folderId = (string) ($this->familyTransferFolder['id'] ?? '');
        if ($folderId === '') {
            return;
        }
        for ($pageNum = 1; $pageNum <= 100; $pageNum++) {
            $resp = $this->getFilesWithPage($folderId, true, $pageNum, 100, 'lastOpTime', 'asc');
            if ($resp['count'] === 0) {
                break;
            }
            $tasks = [];
            foreach ($resp['entries'] as $entry) {
                $tasks[] = [
                    'fileId' => (string) $entry['id'],
                    'fileName' => (string) $entry['rawName'],
                    'isFolder' => !empty($entry['isDir']) ? 1 : 0,
                ];
            }
            if ($tasks !== []) {
                $resp = $this->createBatchTask('DELETE', $this->familyId, '', [], $tasks);
                $taskId = (string) ($resp['taskId'] ?? '');
                if ($taskId !== '') {
                    $this->waitBatchTask('DELETE', $taskId, 1000000);
                }
                $resp = $this->createBatchTask('CLEAR_RECYCLE', $this->familyId, '', [], $tasks);
                $taskId = (string) ($resp['taskId'] ?? '');
                if ($taskId !== '') {
                    $this->waitBatchTask('CLEAR_RECYCLE', $taskId, 1000000);
                }
                return;
            }
        }
    }

    /**
     * @param array<string,mixed> $srcObj file array (id, name, isDir)
     */
    private function saveFamilyFileToPersonCloud(string $familyId, array $srcObj, string $dstDirId, bool $overwrite): void
    {
        $task = [
            'fileId' => (string) $srcObj['id'],
            'fileName' => (string) $srcObj['name'],
            'isFolder' => !empty($srcObj['isDir']) ? 1 : 0,
        ];
        $resp = $this->createBatchTask('COPY', $familyId, $dstDirId, [
            'groupId' => 'null',
            'copyType' => '2',
            'shareId' => 'null',
        ], [$task]);
        $taskId = (string) ($resp['taskId'] ?? '');
        for ($i = 0; $i < 600; $i++) {
            $state = $this->checkBatchTask('COPY', $taskId);
            $status = (int) ($state['taskStatus'] ?? 0);
            if ($status === 2) {
                $task['dealWay'] = $overwrite ? 3 : 2;
                $this->manageBatchTask('COPY', $taskId, $dstDirId, [$task]);
            } elseif ($status === 4) {
                $failed = (int) ($state['failedCount'] ?? 0);
                if ($failed > 0) {
                    throw new \RuntimeException(sprintf('189pc COPY batch task %s finished with %d failed', $taskId, $failed));
                }
                return;
            }
            usleep(400000);
        }
        throw new \RuntimeException('save family file to person cloud timeout');
    }

    /**
     * @param array<string,mixed> $srcObj
     */
    private function deleteFile(string $familyId, array $srcObj): void
    {
        $task = [
            'fileId' => (string) $srcObj['id'],
            'fileName' => (string) $srcObj['name'],
            'isFolder' => !empty($srcObj['isDir']) ? 1 : 0,
        ];
        $resp = $this->createBatchTask('DELETE', $familyId, '', [], [$task]);
        $taskId = (string) ($resp['taskId'] ?? '');
        if ($taskId !== '') {
            $this->waitBatchTask('DELETE', $taskId, 1000000);
        }
        $resp = $this->createBatchTask('CLEAR_RECYCLE', $familyId, '', [], [$task]);
        $taskId = (string) ($resp['taskId'] ?? '');
        if ($taskId !== '') {
            $this->waitBatchTask('CLEAR_RECYCLE', $taskId, 1000000);
        }
    }

    private static function familyTransferTempName(string $srcName): string
    {
        $ext = Cloud189Crypto::ext($srcName);
        if ($ext === '') {
            $ext = '.transfer';
        }
        return '0' . Cloud189Crypto::uuid() . $ext;
    }

    // ------------------------------------------------------------------
    // Upload
    // ------------------------------------------------------------------

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstDir = Path::fixAndClean($dstDir);
        $targetPath = Path::fixAndClean(Path::join($dstDir, $name));
        $isFamily = $this->isFamily();
        $dstId = $this->resolveDirId($dstDir);
        $overwrite = true;

        if ($this->rapidUpload) {
            try {
                $this->rapidUploadFile($sourceFile, $name, $dstId, $isFamily, $overwrite);
                $size = (int) filesize($sourceFile);
                $md5 = (string) md5_file($sourceFile);
                if ($size >= 0 && $md5 !== '') {
                    UploadCheckpoint::forUpload('189pc', $this->storage, $targetPath, $size, $md5)->delete();
                }
                return;
            } catch (\Throwable) {
            }
        }

        $method = $this->uploadMethod;
        if ($this->rapidUpload) {
            $method = 'rapid';
        }

        if (!$isFamily && $this->familyTransfer) {
            if ($this->familyTransferFolder === null) {
                $this->createFamilyTransferFolder();
            }
            $familyFolderId = (string) ($this->familyTransferFolder['id'] ?? '');
            if ($familyFolderId === '') {
                throw new \RuntimeException('family transfer folder missing');
            }
            $srcName = $name;
            $tempName = self::familyTransferTempName($srcName);
            $uploaded = $this->dispatchUpload($sourceFile, $tempName, $familyFolderId, true, false, $method, Path::fixAndClean(Path::join($dstDir, $srcName)));
            $this->saveFamilyFileToPersonCloud($this->familyId, [
                'id' => $uploaded['id'],
                'name' => $uploaded['name'] !== '' ? $uploaded['name'] : $tempName,
                'isDir' => false,
            ], $dstId, true);
            try {
                $this->deleteFile($this->familyId, [
                    'id' => $uploaded['id'],
                    'name' => $uploaded['name'] !== '' ? $uploaded['name'] : $tempName,
                    'isDir' => false,
                ]);
            } catch (\Throwable) {
            }
            try {
                $this->cleanFamilyTransfer();
            } catch (\Throwable) {
            }
            try {
                $file = $this->findFileByName($tempName, $dstId, false);
            } catch (\Throwable) {
                throw new \RuntimeException('unknown error: No transfer file obtained ' . $tempName);
            }
            try {
                $this->rename(Path::join($dstDir, $tempName), $srcName);
            } catch (\Throwable $e) {
                try {
                    $this->deleteFile('', [
                        'id' => (string) $file['id'],
                        'name' => (string) $file['rawName'],
                        'isDir' => false,
                    ]);
                } catch (\Throwable) {
                }
                throw $e;
            }
            return;
        }

        $this->dispatchUpload($sourceFile, $name, $dstId, $isFamily, $overwrite, $method, $targetPath);
    }

    /** @return array<string,mixed> file object fields */
    private function dispatchUpload(string $sourceFile, string $name, string $dstId, bool $isFamily, bool $overwrite, string $method, string $targetPath = ''): array
    {
        if ($targetPath === '') {
            $targetPath = Path::fixAndClean(Path::join('/', $name));
        }
        $size = (int) filesize($sourceFile);
        if ($method === 'old') {
            return $this->oldUpload($sourceFile, $name, $dstId, $isFamily, $overwrite, $targetPath);
        }
        if ($method === 'rapid') {
            return $this->fastUpload($sourceFile, $name, $dstId, $isFamily, $overwrite, true);
        }
        if ($size === 0) {
            return $this->fastUpload($sourceFile, $name, $dstId, $isFamily, $overwrite, true);
        }
        return $this->streamUpload($sourceFile, $name, $dstId, $isFamily, $overwrite, true, $targetPath);
    }

    /** @return array<string,mixed> */
    private function rapidUploadFile(string $sourceFile, string $name, string $dstId, bool $isFamily, bool $overwrite): array
    {
        $md5 = (string) md5_file($sourceFile);
        if (strlen($md5) < 32) {
            throw new \RuntimeException('invalid hash');
        }
        $info = $this->oldUploadCreate($dstId, $md5, $name, (string) filesize($sourceFile), $isFamily);
        if ((int) ($info['fileDataExists'] ?? 0) !== 1) {
            throw new \RuntimeException('rapid upload fail');
        }
        return $this->oldUploadCommit((string) ($info['fileCommitUrl'] ?? ''), (string) ($info['uploadFileId'] ?? ''), $isFamily, $overwrite);
    }

    /** @return array<string,mixed> */
    private function oldUpload(string $sourceFile, string $name, string $parentID, bool $isFamily, bool $overwrite, string $targetPath = ''): array
    {
        $md5 = (string) md5_file($sourceFile);
        $fileSize = (int) filesize($sourceFile);
        if ($targetPath === '') {
            $targetPath = Path::fixAndClean(Path::join('/', $name));
        }
        $checkpoint = UploadCheckpoint::forUpload('189pc', $this->storage, $targetPath, $fileSize, $md5);
        $saved = $checkpoint->load();
        $statusUrl = self::API_URL . ($isFamily ? '/family/file/getFamilyFileStatus.action' : '/getUploadFileStatus.action');
        for ($outer = 1; $outer <= 2; $outer++) {
            $resumed = false;
            $info = [];
            if ($outer === 1 && is_array($saved)) {
                $candidate = trim((string) ($saved['upload_file_id'] ?? ''));
                $valid = $candidate !== ''
                    && (string) ($saved['upload_kind'] ?? 'old') === 'old'
                    && (int) ($saved['file_size'] ?? -1) === $fileSize
                    && !UploadCheckpoint::isSessionExpired($saved);
                if ($valid) {
                    $resumed = true;
                    $info = [
                        'uploadFileId' => $candidate,
                        'fileUploadUrl' => (string) ($saved['file_upload_url'] ?? ''),
                        'fileCommitUrl' => (string) ($saved['file_commit_url'] ?? ''),
                        'fileDataExists' => 0,
                    ];
                } else {
                    $checkpoint->delete();
                }
            }
            try {
                if (!$resumed) {
                    $info = $this->oldUploadCreate($parentID, $md5, $name, (string) $fileSize, $isFamily);
                }
                $status = [
                    'uploadFileId' => (string) ($info['uploadFileId'] ?? ''),
                    'fileUploadUrl' => (string) ($info['fileUploadUrl'] ?? ''),
                    'fileCommitUrl' => (string) ($info['fileCommitUrl'] ?? ''),
                    'fileDataExists' => (int) ($info['fileDataExists'] ?? 0),
                    'dataSize' => 0,
                    'size' => 0,
                ];
                if ($resumed) {
                    $query = [
                        'uploadFileId' => $status['uploadFileId'],
                        'resumePolicy' => '1',
                    ];
                    if ($isFamily) {
                        $query['familyId'] = $this->familyId;
                    }
                    $json = $this->requestRaw($statusUrl, 'GET', $isFamily, $query)['json'] ?? [];
                    if (!is_array($json) || ((string) ($json['uploadFileId'] ?? '') === ''
                        && !array_key_exists('dataSize', $json)
                        && !array_key_exists('fileDataExists', $json))) {
                        throw new \RuntimeException('stale 189 upload session');
                    }
                    foreach (['uploadFileId', 'fileUploadUrl', 'fileCommitUrl', 'fileDataExists', 'dataSize', 'size'] as $k) {
                        if (array_key_exists($k, $json)) {
                            $status[$k] = $json[$k];
                        }
                    }
                    $status['uploadFileId'] = (string) $status['uploadFileId'];
                    $status['fileDataExists'] = (int) $status['fileDataExists'];
                    $status['dataSize'] = (int) $status['dataSize'];
                    $status['size'] = (int) $status['size'];
                }
                $checkpoint->save([
                    'upload_kind' => 'old',
                    'upload_file_id' => $status['uploadFileId'],
                    'file_upload_url' => $status['fileUploadUrl'],
                    'file_commit_url' => $status['fileCommitUrl'],
                    'file_size' => $fileSize,
                    'offset' => $status['dataSize'] + $status['size'],
                    'done_parts' => [],
                ]);
                $offset = $status['dataSize'] + $status['size'];
                $guard = 0;
                $stalled = 0;
                $lastOffset = $offset;
                while ($offset < $fileSize && $status['fileDataExists'] !== 1) {
                    if (++$guard > 10000) {
                        throw new \RuntimeException('189 upload stalled');
                    }
                    $headers = [
                        'ResumePolicy' => '1',
                        'Expect' => '100-continue',
                    ];
                    if ($isFamily) {
                        $headers['FamilyId'] = $this->familyId;
                        $headers['UploadFileId'] = $status['uploadFileId'];
                    } else {
                        $headers['Edrive-UploadFileId'] = $status['uploadFileId'];
                    }
                    try {
                        $this->putUpload((string) $status['fileUploadUrl'], $headers, true, $isFamily, $sourceFile, $offset, max(0, $fileSize - $offset));
                    } catch (Cloud189RespError $e) {
                        if ($e->apiCode !== 'InputStreamReadError') {
                            throw $e;
                        }
                    } catch (\Throwable) {
                        // Mirrors upstream: generic PUT errors are ignored and the status endpoint is polled.
                    }
                    $query = [
                        'uploadFileId' => $status['uploadFileId'],
                        'resumePolicy' => '1',
                    ];
                    if ($isFamily) {
                        $query['familyId'] = $this->familyId;
                    }
                    $json = $this->requestRaw($statusUrl, 'GET', $isFamily, $query)['json'] ?? [];
                    foreach (['uploadFileId', 'fileUploadUrl', 'fileCommitUrl', 'fileDataExists', 'dataSize', 'size'] as $k) {
                        if (array_key_exists($k, $json)) {
                            $status[$k] = $json[$k];
                        }
                    }
                    $status['uploadFileId'] = (string) $status['uploadFileId'];
                    $status['fileDataExists'] = (int) $status['fileDataExists'];
                    $status['dataSize'] = (int) $status['dataSize'];
                    $status['size'] = (int) $status['size'];
                    $offset = $status['dataSize'] + $status['size'];
                    if ($offset <= $lastOffset) {
                        $stalled++;
                        if ($stalled >= 3) {
                            throw new \RuntimeException('189 upload stalled');
                        }
                    } else {
                        $stalled = 0;
                    }
                    $lastOffset = $offset;
                    $checkpoint->save([
                        'upload_kind' => 'old',
                        'upload_file_id' => $status['uploadFileId'],
                        'file_upload_url' => $status['fileUploadUrl'],
                        'file_commit_url' => $status['fileCommitUrl'],
                        'file_size' => $fileSize,
                        'offset' => $offset,
                        'done_parts' => [],
                    ]);
                }
                $result = $this->oldUploadCommit((string) $status['fileCommitUrl'], (string) $status['uploadFileId'], $isFamily, $overwrite);
                $checkpoint->delete();
                return $result;
            } catch (\Throwable $e) {
                if ($resumed && $outer === 1) {
                    $checkpoint->delete();
                    $saved = null;
                    continue;
                }
                throw $e;
            }
        }
        throw new \RuntimeException('189 upload failed');
    }

    /** @return array<string,mixed> */
    private function oldUploadCreate(string $parentID, string $fileMd5, string $fileName, string $fileSize, bool $isFamily): array
    {
        $fullUrl = self::API_URL . ($isFamily ? '/family/file/createFamilyFile.action' : '/createUploadFile.action');
        if ($isFamily) {
            $json = $this->requestRaw($fullUrl, 'POST', $isFamily, [
                'familyId' => $this->familyId,
                'parentId' => $parentID,
                'fileMd5' => $fileMd5,
                'fileName' => $fileName,
                'fileSize' => $fileSize,
                'resumePolicy' => '1',
            ])['json'] ?? [];
        } else {
            $json = $this->requestRaw($fullUrl, 'POST', $isFamily, [], [
                'parentFolderId' => $parentID,
                'fileName' => $fileName,
                'size' => $fileSize,
                'md5' => $fileMd5,
                'opertype' => '3',
                'flag' => '1',
                'resumePolicy' => '1',
                'isLog' => '0',
            ])['json'] ?? [];
        }
        return $json;
    }

    /** @return array<string,mixed> */
    private function oldUploadCommit(string $fileCommitUrl, string $uploadFileID, bool $isFamily, bool $overwrite): array
    {
        if ($isFamily) {
            $res = $this->requestRaw($fileCommitUrl, 'POST', $isFamily, [], null, null, [
                'ResumePolicy' => '1',
                'UploadFileId' => $uploadFileID,
                'FamilyId' => $this->familyId,
            ]);
        } else {
            $res = $this->requestRaw($fileCommitUrl, 'POST', $isFamily, [], [
                'opertype' => $overwrite ? '3' : '1',
                'resumePolicy' => '1',
                'uploadFileId' => $uploadFileID,
                'isLog' => '0',
            ]);
        }
        $fields = $res['fields'] ?? [];
        if (($fields['id'] ?? '') !== '' || ($fields['name'] ?? '') !== '') {
            $ts = Cloud189Crypto::parseTime($fields['createDate'] ?? '');
            return [
                'id' => (string) ($fields['id'] ?? ''),
                'name' => (string) ($fields['name'] ?? ''),
                'size' => (int) ($fields['size'] ?? 0),
                'md5' => (string) ($fields['md5'] ?? ''),
                'created' => $ts,
                'modified' => $ts,
                'isDir' => false,
            ];
        }
        $json = $res['json'] ?? [];
        return $this->fileFromCommitJson($json);
    }

    /** @param array<string,mixed> $json */
    private function fileFromCommitJson(array $json): array
    {
        $f = is_array($json['file'] ?? null) ? $json['file'] : $json;
        $ts = Cloud189Crypto::parseTime($f['createDate'] ?? '');
        return [
            'id' => (string) ($f['userFileId'] ?? ($f['id'] ?? '')),
            'name' => (string) ($f['fileName'] ?? ($f['name'] ?? '')),
            'size' => (int) ($f['fileSize'] ?? ($f['size'] ?? 0)),
            'md5' => (string) ($f['fileMd5'] ?? ($f['md5'] ?? '')),
            'created' => $ts,
            'modified' => $ts,
            'isDir' => false,
        ];
    }

    /**
     * Signed/unsigned PUT used by chunk and old uploads.
     * @param array<string,string> $headers
     */
    private function putUpload(string $url, array $headers, bool $sign, bool $isFamily, string $sourceFile, int $offset, int $length): string
    {
        $parts = parse_url($url);
        $existing = [];
        if (isset($parts['query']) && $parts['query'] !== '') {
            foreach (explode('&', (string) $parts['query']) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $kv = explode('=', $pair, 2);
                $existing[urldecode($kv[0])] = isset($kv[1]) ? urldecode($kv[1]) : '';
            }
        }
        $query = array_merge($existing, $this->clientSuffix());
        ksort($query);
        $base = $url;
        if (isset($parts['query'])) {
            $base = substr($url, 0, -(strlen($parts['query']) + 1));
        }
        $base = preg_replace('/\?$/', '', $base) ?? $base;
        $finalUrl = $base . '?' . http_build_query($query, '', '&');
        if ($sign) {
            $headers = array_merge($headers, $this->signatureHeader($url, 'PUT', '', $isFamily));
        }
        $res = $this->http->request('PUT', $finalUrl, [
            'headers' => $headers,
            'upload_file' => $sourceFile,
            'offset' => $offset,
            'length' => $length,
            'cookies' => false,
            'timeout' => 0,
        ]);
        $body = $res['body'];
        $parsed = Cloud189Crypto::parseError($body);
        if ($parsed['error'] !== null) {
            throw $parsed['error'];
        }
        if ($res['status'] !== 200) {
            throw new \RuntimeException('put fail,err:' . $body);
        }
        return $body;
    }

    /** @return array<int,array{partNumber:int,headers:array<string,string>,requestURL:string,requestHeader:string}> */
    private function getMultiUploadUrls(bool $isFamily, string $uploadFileId, array $partInfo): array
    {
        $fullUrl = self::UPLOAD_URL . ($isFamily ? '/family' : '/person') . '/getMultiUploadUrls';
        $json = $this->requestRaw($fullUrl, 'GET', $isFamily, [], null, [
            'uploadFileId' => $uploadFileId,
            'partInfo' => implode(',', $partInfo),
        ])['json'] ?? [];
        $urls = is_array($json['uploadUrls'] ?? null) ? $json['uploadUrls'] : [];
        if (count($urls) !== count($partInfo)) {
            throw new \RuntimeException(sprintf('uploadUrls get error, due to get length %d, real length %d', count($partInfo), count($urls)));
        }
        $infos = [];
        foreach ($urls as $k => $u) {
            if (!is_array($u)) {
                continue;
            }
            $numStr = str_starts_with((string) $k, 'partNumber_') ? substr((string) $k, strlen('partNumber_')) : (string) $k;
            if (!preg_match('/^\d+$/', $numStr)) {
                throw new \RuntimeException('invalid part number: ' . $k);
            }
            $headerStr = (string) ($u['requestHeader'] ?? '');
            $infos[] = [
                'partNumber' => (int) $numStr,
                'headers' => Cloud189Crypto::parseHeaderString($headerStr),
                'requestURL' => (string) ($u['requestURL'] ?? ''),
                'requestHeader' => $headerStr,
            ];
        }
        usort($infos, static fn ($a, $b) => $a['partNumber'] <=> $b['partNumber']);
        return $infos;
    }

    /** @return array<string,mixed> */
    private function streamUpload(string $sourceFile, string $name, string $dstId, bool $isFamily, bool $overwrite, bool $allowTorrent, string $targetPath = ''): array
    {
        $fileSize = (int) filesize($sourceFile);
        $sliceSize = Cloud189Crypto::partSize($fileSize);
        $params = [
            'parentFolderId' => $dstId,
            'fileName' => urlencode($name),
            'fileSize' => (string) $fileSize,
            'sliceSize' => (string) $sliceSize,
            'lazyCheck' => '1',
        ];
        $fullUrl = self::UPLOAD_URL . ($isFamily ? '/family' : '/person');
        if ($isFamily) {
            $params['familyId'] = $this->familyId;
        }
        $count = 1;
        if ($fileSize > $sliceSize) {
            $count = (int) (($fileSize + $sliceSize - 1) / $sliceSize);
        }
        $lastPartSize = $fileSize % $sliceSize;
        if ($lastPartSize === 0) {
            $lastPartSize = $sliceSize;
        }
        if ($fileSize === 0) {
            $lastPartSize = 0;
        }
        if ($targetPath === '') {
            $targetPath = Path::fixAndClean(Path::join('/', $name));
        }
        $checkpoint = UploadCheckpoint::forUpload('189pc', $this->storage, $targetPath, $fileSize, (string) md5_file($sourceFile));
        $saved = $checkpoint->load();
        for ($outer = 1; $outer <= 2; $outer++) {
            $resumed = false;
            $uploadFileId = '';
            $state = null;
            if ($outer === 1 && is_array($saved)) {
                $candidate = trim((string) ($saved['upload_file_id'] ?? ''));
                $valid = $candidate !== ''
                    && (string) ($saved['upload_kind'] ?? '') === 'stream'
                    && (int) ($saved['file_size'] ?? -1) === $fileSize
                    && (int) ($saved['slice_size'] ?? 0) === $sliceSize
                    && (int) ($saved['total_parts'] ?? -1) === $count
                    && !UploadCheckpoint::isSessionExpired($saved);
                if ($valid) {
                    $resumed = true;
                    $uploadFileId = $candidate;
                    $state = [
                        'upload_kind' => 'stream',
                        'upload_file_id' => $uploadFileId,
                        'file_size' => $fileSize,
                        'slice_size' => $sliceSize,
                        'total_parts' => $count,
                        'done_parts' => UploadCheckpoint::partsFromState($saved),
                    ];
                } else {
                    $checkpoint->delete();
                }
            }
            try {
                if (!$resumed) {
                    $init = $this->requestRaw($fullUrl . '/initMultiUpload', 'GET', $isFamily, [], null, $params)['json'] ?? [];
                    $uploadFileId = (string) ($init['data']['uploadFileId'] ?? '');
                    $state = [
                        'upload_kind' => 'stream',
                        'upload_file_id' => $uploadFileId,
                        'file_size' => $fileSize,
                        'slice_size' => $sliceSize,
                        'total_parts' => $count,
                        'done_parts' => [],
                    ];
                }
                $generateTorrent = $allowTorrent && $this->generateTorrent && !str_ends_with($name, '.cas.torrent');
                $sliceMd5Hexs = [];
                $pieceSha = '';
                $fileCtx = hash_init('md5');
                $fh = @fopen($sourceFile, 'rb');
                if ($fh === false) {
                    throw new \RuntimeException('failed to open upload file');
                }
                try {
                    for ($i = 1; $i <= $count; $i++) {
                        $offset = ($i - 1) * $sliceSize;
                        $partSize = ($i === $count) ? $lastPartSize : $sliceSize;
                        $chunk = '';
                        if ($partSize > 0) {
                            fseek($fh, $offset);
                            while (strlen($chunk) < $partSize && !feof($fh)) {
                                $buf = fread($fh, $partSize - strlen($chunk));
                                if ($buf === false || $buf === '') {
                                    break;
                                }
                                $chunk .= $buf;
                            }
                        }
                        if (strlen($chunk) !== $partSize) {
                            throw new \RuntimeException(sprintf('failed to read all data: (expect =%d, actual =%d)', $partSize, strlen($chunk)));
                        }
                        $md5Raw = md5($chunk, true);
                        $sliceMd5Hexs[] = strtoupper(bin2hex($md5Raw));
                        $partInfo = $i . '-' . base64_encode($md5Raw);
                        hash_update($fileCtx, $chunk);
                        if ($generateTorrent) {
                            $pieceSha .= sha1($chunk, true);
                        }
                        if (is_array($state) && UploadCheckpoint::isPartDone($state, $i)) {
                            continue;
                        }
                        $urls = $this->getMultiUploadUrls($isFamily, $uploadFileId, [$partInfo]);
                        if ($urls === []) {
                            throw new \RuntimeException('upload url missing');
                        }
                        $u = $urls[0];
                        $this->putUpload($u['requestURL'], $u['headers'], false, $isFamily, $sourceFile, $offset, $partSize);
                        if (is_array($state)) {
                            $state = UploadCheckpoint::markPartDone($state, $i);
                            $checkpoint->save($state);
                        }
                    }
                } finally {
                    fclose($fh);
                }
                $fileMd5Hex = strtoupper(hash_final($fileCtx));
                $sliceMd5Hex = $fileSize > $sliceSize
                    ? strtoupper(md5(implode("\n", $sliceMd5Hexs)))
                    : $fileMd5Hex;

                $commit = $this->requestRaw($fullUrl . '/commitMultiUploadFile', 'GET', $isFamily, [], null, [
                    'uploadFileId' => $uploadFileId,
                    'fileMd5' => $fileMd5Hex,
                    'sliceMd5' => $sliceMd5Hex,
                    'lazyCheck' => '1',
                    'isLog' => '0',
                    'opertype' => $overwrite ? '3' : '1',
                ])['json'] ?? [];
                $file = $this->fileFromCommitJson($commit);
                $checkpoint->delete();

                if ($generateTorrent && $pieceSha !== '' && $fileSize > 0) {
                    $this->generateAndUploadTorrent($name, $fileSize, $fileMd5Hex, $sliceMd5Hexs, $sliceSize, $pieceSha, $dstId, $isFamily);
                }
                return $file;
            } catch (\Throwable $e) {
                if ($resumed && $outer === 1) {
                    $checkpoint->delete();
                    $saved = null;
                    continue;
                }
                throw $e;
            }
        }
        throw new \RuntimeException('189 stream upload failed');
    }

    /** @return array<string,mixed> */
    private function fastUpload(
        string $sourceFile,
        string $name,
        string $dstId,
        bool $isFamily,
        bool $overwrite,
        bool $allowTorrent
    ): array {
        $generateTorrent = $allowTorrent && $this->generateTorrent && !str_ends_with($name, '.cas.torrent');
        $size = (int) filesize($sourceFile);
        $sliceSize = Cloud189Crypto::partSize($size);
        $count = 1;
        if ($size > $sliceSize) {
            $count = (int) (($size + $sliceSize - 1) / $sliceSize);
        }
        $lastSliceSize = $size % $sliceSize;
        if ($lastSliceSize === 0) {
            $lastSliceSize = $sliceSize;
        }
        $sliceMd5Hexs = [];
        $partInfos = [];
        $pieceSha = '';
        $fileCtx = hash_init('md5');
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            for ($i = 1; $i <= $count; $i++) {
                $len = ($i === $count) ? $lastSliceSize : $sliceSize;
                if ($size === 0) {
                    $len = 0;
                }
                $chunk = '';
                while (strlen($chunk) < $len && !feof($fh)) {
                    $buf = fread($fh, $len - strlen($chunk));
                    if ($buf === false || $buf === '') {
                        break;
                    }
                    $chunk .= $buf;
                }
                hash_update($fileCtx, $chunk);
                $md5Raw = md5($chunk, true);
                $sliceMd5Hexs[] = strtoupper(bin2hex($md5Raw));
                $partInfos[] = $i . '-' . base64_encode($md5Raw);
                if ($generateTorrent && strlen($chunk) > 0) {
                    $pieceSha .= sha1($chunk, true);
                }
            }
        } finally {
            fclose($fh);
        }
        $fileMd5Hex = strtoupper(hash_final($fileCtx));
        $sliceMd5Hex = $size > $sliceSize
            ? strtoupper(md5(implode("\n", $sliceMd5Hexs)))
            : $fileMd5Hex;

        $fullUrl = self::UPLOAD_URL . ($isFamily ? '/family' : '/person');
        $sessionKey = (string) (($this->tokenInfo['sessionKey'] ?? ''));
        $progressKey = '189pc:progress:' . sha1($sessionKey . '|' . $fileMd5Hex . '|' . Cloud189Crypto::ext($name));
        $progress = Cloud189Crypto::stateLoad($progressKey);
        if (!is_array($progress) || !isset($progress['uploadInfo'])) {
            $params = [
                'parentFolderId' => $dstId,
                'fileName' => urlencode($name),
                'fileSize' => (string) $size,
                'fileMd5' => $fileMd5Hex,
                'sliceSize' => (string) $sliceSize,
                'sliceMd5' => $sliceMd5Hex,
            ];
            if ($isFamily) {
                $params['familyId'] = $this->familyId;
            }
            $uploadInfo = $this->requestRaw($fullUrl . '/initMultiUpload', 'GET', $isFamily, [], null, $params)['json'] ?? [];
            $progress = ['uploadInfo' => $uploadInfo, 'uploadParts' => $partInfos];
        }
        $uploadInfoData = is_array($progress['uploadInfo']['data'] ?? null) ? $progress['uploadInfo']['data'] : [];
        $uploadFileId = (string) ($uploadInfoData['uploadFileId'] ?? '');
        $fileDataExists = (int) ($uploadInfoData['fileDataExists'] ?? 0);
        if ($fileDataExists !== 1) {
            $parts = is_array($progress['uploadParts'] ?? null) ? $progress['uploadParts'] : $partInfos;
            try {
                foreach ($parts as $idx => $partInfo) {
                    if ($partInfo === '' || $partInfo === null) {
                        continue;
                    }
                    $urls = $this->getMultiUploadUrls($isFamily, $uploadFileId, [(string) $partInfo]);
                    if ($urls === []) {
                        throw new \RuntimeException('upload url missing');
                    }
                    $u = $urls[0];
                    $partNumber = $u['partNumber'];
                    $offset = ($partNumber - 1) * $sliceSize;
                    $byteSize = $sliceSize;
                    if ($partNumber === $count) {
                        $byteSize = $lastSliceSize;
                    }
                    if ($size === 0) {
                        $byteSize = 0;
                    }
                    $this->putUpload($u['requestURL'], $u['headers'], false, $isFamily, $sourceFile, $offset, $byteSize);
                    $parts[$idx] = '';
                }
            } catch (\Throwable $e) {
                $remaining = array_values(array_filter($parts, static fn ($p) => $p !== '' && $p !== null));
                Cloud189Crypto::stateSave($progressKey, [
                    'uploadInfo' => $progress['uploadInfo'],
                    'uploadParts' => $remaining,
                ]);
                throw $e;
            }
        }
        $commit = $this->requestRaw($fullUrl . '/commitMultiUploadFile', 'GET', $isFamily, [], null, [
            'uploadFileId' => $uploadFileId,
            'isLog' => '0',
            'opertype' => $overwrite ? '3' : '1',
        ])['json'] ?? [];
        Cloud189Crypto::stateClear($progressKey);
        $file = $this->fileFromCommitJson($commit);

        if ($generateTorrent && $size > 0 && $pieceSha !== '') {
            $this->generateAndUploadTorrent($name, $size, $fileMd5Hex, $sliceMd5Hexs, $sliceSize, $pieceSha, $dstId, $isFamily);
        }
        return $file;
    }

    private function generateAndUploadTorrent(
        string $name,
        int $size,
        string $fileMd5Hex,
        array $sliceMd5s,
        int $sliceSize,
        string $pieceSha,
        string $dstId,
        bool $isFamily
    ): void {
        $tmp = null;
        try {
            $torrent = Cloud189Crypto::generateTorrent($name, $size, $fileMd5Hex, $sliceMd5s, $sliceSize, $pieceSha);
            $tmp = tempnam(sys_get_temp_dir(), 'ol189_tor_');
            if ($tmp === false) {
                return;
            }
            file_put_contents($tmp, $torrent);
            $this->fastUpload($tmp, $name . '.cas.torrent', $dstId, $isFamily, false, false);
        } catch (\Throwable) {
        } finally {
            if ($tmp !== null && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    public function rapidHashAlgos(): array
    {
        return ['md5'];
    }

    public function rapidHashNeedsPieces(): bool
    {
        return true;
    }

    /** Port of drivers/189pc/seed_rapid.go + utils.go rapidUploadByCAS. */
    public function rapidUploadByHashes(string $dstDir, array $req, bool $overwrite = false): ?Obj
    {
        $name = (string) ($req['name'] ?? '');
        $size = (int) ($req['size'] ?? 0);
        $md5 = strtoupper(trim((string) ($req['whole']['md5'] ?? '')));
        if (strlen($md5) < 32) {
            throw new \RuntimeException('unavailable hash: md5');
        }
        if ($name === '') {
            throw new \RuntimeException('invalid name');
        }
        $dstId = $this->resolveDirId(Path::fixAndClean($dstDir));
        $isFamily = $this->isFamily();
        $sourceFile = isset($req['source_file']) && is_string($req['source_file']) ? $req['source_file'] : '';
        $sliceMd5s = array_values(array_filter(array_map(static fn ($x) => strtoupper(trim((string) $x)), (array) ($req['slice_md5s'] ?? []))));
        $sliceMd5Raw = strtoupper(trim((string) ($req['slice_md5'] ?? '')));
        $casErr = null;

        if ($sliceMd5Raw !== '' || $sliceMd5s !== []) {
            try {
                $sliceDigest = $sliceMd5Raw !== ''
                    ? $sliceMd5Raw
                    : Cloud189Crypto::sliceMd5FromPieces($sliceMd5s, $md5);
                $sliceSize = Cloud189Crypto::partSize($size);
                $fullUrl = self::UPLOAD_URL . ($isFamily ? '/family' : '/person');
                $initParams = [
                    'parentFolderId' => $dstId,
                    'fileName' => urlencode($name),
                    'fileSize' => (string) $size,
                    'sliceSize' => (string) $sliceSize,
                    'lazyCheck' => '1',
                ];
                if ($isFamily) {
                    $initParams['familyId'] = $this->familyId;
                }
                $init = $this->requestRaw($fullUrl . '/initMultiUpload', 'GET', $isFamily, [], null, $initParams)['json'] ?? [];
                $uploadFileId = (string) ($init['data']['uploadFileId'] ?? '');
                if ($uploadFileId === '') {
                    throw new \RuntimeException('initMultiUpload failed: missing uploadFileId');
                }
                $check = $this->requestRaw($fullUrl . '/checkTransSecond', 'GET', $isFamily, [], null, [
                    'fileMd5' => $md5,
                    'sliceMd5' => $sliceDigest,
                    'uploadFileId' => $uploadFileId,
                ])['json'] ?? [];
                if ((int) ($check['data']['fileDataExists'] ?? 0) !== 1) {
                    throw new \RuntimeException(sprintf('rapid upload failed: the file does not exist in the cloud (fileMD5=%s, sliceMD5=%s, size=%d)', $md5, $sliceDigest, $size));
                }
                $commit = $this->requestRaw($fullUrl . '/commitMultiUploadFile', 'GET', $isFamily, [], null, [
                    'uploadFileId' => $uploadFileId,
                    'fileMd5' => $md5,
                    'sliceMd5' => $sliceDigest,
                    'lazyCheck' => '1',
                    'opertype' => $overwrite ? '3' : '1',
                ])['json'] ?? [];
                $file = $this->fileFromCommitJson($commit);
                $obj = Obj::file($file['name'] !== '' ? $file['name'] : $name, (int) ($file['size'] ?: $size), time());
                $obj->id = (string) $file['id'];
                $obj->provider = '189CloudPC';
                return $obj;
            } catch (\Throwable $e) {
                $casErr = $e;
                if (str_contains(strtolower($e->getMessage()), 'userdayflowoverlimited') || str_contains(strtolower($e->getMessage()), 'flow is out')) {
                    throw new \RuntimeException('the 189 account has used up its daily upload flow; retry after the daily reset or switch account/membership (' . $e->getMessage() . ')');
                }
            }
        }

        if ($sourceFile !== '' && is_file($sourceFile)) {
            try {
                $file = $this->rapidUploadFile($sourceFile, $name, $dstId, $isFamily, $overwrite);
                $obj = Obj::file($file['name'] !== '' ? $file['name'] : $name, (int) ($file['size'] ?: $size), time());
                $obj->id = (string) $file['id'];
                $obj->provider = '189CloudPC';
                return $obj;
            } catch (\Throwable $e) {
                if ($casErr !== null) {
                    throw new \RuntimeException($casErr->getMessage());
                }
                throw $e;
            }
        }
        if ($casErr !== null) {
            throw new \RuntimeException($casErr->getMessage());
        }
        throw new \RuntimeException('rapid upload failed: missing slice hashes or file content');
    }

    public function details(): ?array
    {
        try {
            $json = $this->requestRaw(self::API_URL . '/portal/getUserSizeInfo.action', 'GET', false)['json'] ?? [];
        } catch (\Throwable) {
            return null;
        }
        if ($this->isFamily()) {
            $cap = is_array($json['familyCapacityInfo'] ?? null) ? $json['familyCapacityInfo'] : [];
        } else {
            $cap = is_array($json['cloudCapacityInfo'] ?? null) ? $json['cloudCapacityInfo'] : [];
        }
        $total = (int) ($cap['totalSize'] ?? 0);
        $used = (int) ($cap['usedSize'] ?? 0);
        return [
            'total_space' => $total,
            'used_space' => $used,
            'free_space' => max(0, $total - $used),
        ];
    }

    private static function toFamilyOrderBy(string $o): string
    {
        return match ($o) {
            'filename' => '1',
            'filesize' => '2',
            'lastOpTime' => '3',
            default => '1',
        };
    }

    private static function toDesc(string $o): string
    {
        return $o === 'desc' ? 'true' : 'false';
    }
}
