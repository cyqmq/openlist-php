<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Auth\WebAuthn;
use OpenList\Http\Request;
use OpenList\Http\Response;

/**
 * Port of server/handles/webauthn.go (ES256 / attestation none subset).
 */
final class WebAuthnController
{
    private App $app;
    private string $challengeFile;

    public function __construct(App $app)
    {
        $this->app = $app;
        $this->challengeFile = $app->config->dataDir . DIRECTORY_SEPARATOR . 'webauthn_challenges.json';
    }

    private function enabled(): bool
    {
        return $this->app->settings->getBool('webauthn_login_enabled');
    }

    /** @return array{0:string,1:string} [rpId, origin] */
    private function rp(Request $request): array
    {
        $u = parse_url($this->app->apiUrl($request));
        $host = (string) ($u['host'] ?? 'localhost');
        $scheme = (string) ($u['scheme'] ?? 'http');
        $port = isset($u['port']) ? ':' . $u['port'] : '';
        return [$host, $scheme . '://' . $host . $port];
    }

    /** @return array<string,mixed> */
    private function loadChallenges(): array
    {
        $d = is_file($this->challengeFile) ? json_decode((string) @file_get_contents($this->challengeFile), true) : [];
        if (!is_array($d)) {
            $d = [];
        }
        $now = time();
        foreach ($d as $k => $v) {
            if (!is_array($v) || (int) ($v['expires'] ?? 0) < $now) {
                unset($d[$k]);
            }
        }
        return $d;
    }

    /** @param array<string,mixed> $data */
    private function saveChallenges(array $data): void
    {
        @file_put_contents($this->challengeFile, json_encode($data, JSON_UNESCAPED_SLASHES));
    }

    /** @return array<int,array<string,mixed>> */
    private function credentials(array $user): array
    {
        $raw = $user['authn'] ?? '[]';
        if (is_array($raw)) {
            return array_values($raw);
        }
        $d = json_decode((string) $raw, true);
        return is_array($d) ? array_values(array_filter($d, 'is_array')) : [];
    }

    private function saveCredentials(array &$user, array $creds): void
    {
        $user['authn'] = (string) json_encode(array_values($creds), JSON_UNESCAPED_SLASHES);
        $this->app->store->updateUser($user);
    }

    /** @return array<string,mixed>|null */
    private function sessionFromRequest(Request $request): ?array
    {
        $raw = trim($request->header('session'));
        if ($raw === '') {
            return null;
        }
        $decoded = base64_decode($raw, true);
        if ($decoded === false) {
            return null;
        }
        $d = json_decode($decoded, true);
        return is_array($d) ? $d : null;
    }

    private function consumeChallenge(string $challenge, string $type, int $userId = 0): bool
    {
        $all = $this->loadChallenges();
        $entry = $all[$challenge] ?? null;
        unset($all[$challenge]);
        $this->saveChallenges($all);
        if (!is_array($entry) || ($entry['type'] ?? '') !== $type) {
            return false;
        }
        if ($userId > 0 && (int) ($entry['user_id'] ?? 0) !== $userId) {
            return false;
        }
        return true;
    }

    /** GET /api/authn/webauthn_begin_login?username=... */
    public function beginLogin(Request $request): Response
    {
        if (!$this->enabled()) {
            return Response::error('WebAuthn is not enabled', 403);
        }
        [$rpId] = $this->rp($request);
        $username = $request->str('username');
        $user = $username !== '' ? $this->app->store->userByName($username) : null;
        if ($username !== '' && $user === null) {
            return Response::error('record not found', 404);
        }
        $challenge = random_bytes(32);
        $ch = WebAuthn::b64uEncode($challenge);
        $allow = [];
        $uid = $user !== null ? (int) $user['id'] : 0;
        if ($user !== null) {
            foreach ($this->credentials($user) as $c) {
                $allow[] = ['type' => 'public-key', 'id' => (string) ($c['id'] ?? '')];
            }
        }
        $states = $this->loadChallenges();
        $states[$ch] = ['type' => 'login', 'user_id' => $uid, 'expires' => time() + 300];
        $this->saveChallenges($states);
        $options = ['publicKey' => [
            'challenge' => $ch,
            'rpId' => $rpId,
            'timeout' => 60000,
            'allowCredentials' => $allow,
            'userVerification' => 'preferred',
        ]];
        $session = base64_encode((string) json_encode(['challenge' => $ch, 'type' => 'login', 'user_id' => $uid], JSON_UNESCAPED_SLASHES));
        return Response::json(['options' => $options, 'session' => $session]);
    }

    /** POST /api/authn/webauthn_finish_login?username=... */
    public function finishLogin(Request $request): Response
    {
        if (!$this->enabled()) {
            return Response::error('WebAuthn is not enabled', 403);
        }
        $session = $this->sessionFromRequest($request);
        if ($session === null || ($session['type'] ?? '') !== 'login' || empty($session['challenge'])) {
            return Response::error('invalid session', 400);
        }
        $body = $request->json();
        $id = (string) ($body['rawId'] ?? ($body['id'] ?? ''));
        $resp = is_array($body['response'] ?? null) ? $body['response'] : [];
        $clientDataB64 = (string) ($resp['clientDataJSON'] ?? '');
        $authDataB64 = (string) ($resp['authenticatorData'] ?? '');
        $sigB64 = (string) ($resp['signature'] ?? '');
        if ($id === '' || $clientDataB64 === '' || $authDataB64 === '' || $sigB64 === '') {
            return Response::error('missing credential data', 400);
        }
        try {
            $clientJson = WebAuthn::b64uDecode($clientDataB64);
            $authData = WebAuthn::b64uDecode($authDataB64);
            $sig = WebAuthn::b64uDecode($sigB64);
            $client = json_decode($clientJson, true);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
        if (!is_array($client) || ($client['type'] ?? '') !== 'webauthn.get') {
            return Response::error('invalid clientData type', 400);
        }
        [$rpId, $origin] = $this->rp($request);
        if (($client['origin'] ?? '') !== $origin) {
            return Response::error('origin mismatch', 400);
        }
        if (!hash_equals((string) $session['challenge'], (string) ($client['challenge'] ?? ''))) {
            return Response::error('challenge mismatch', 400);
        }
        $ch = (string) $session['challenge'];
        $uid = (int) ($session['user_id'] ?? 0);
        // Find credential owner.
        $user = null;
        $cred = null;
        if ($uid > 0) {
            $cand = $this->app->store->userById($uid);
            if ($cand !== null) {
                foreach ($this->credentials($cand) as $c) {
                    if (hash_equals((string) ($c['id'] ?? ''), $id)) {
                        $user = $cand;
                        $cred = $c;
                        break;
                    }
                }
            }
        } else {
            [$rows] = $this->app->store->users(1, 1000);
            foreach ($rows as $row) {
                foreach ($this->credentials($row) as $c) {
                    if (hash_equals((string) ($c['id'] ?? ''), $id)) {
                        $user = $row;
                        $cred = $c;
                        break 2;
                    }
                }
            }
        }
        if ($user === null || $cred === null) {
            return Response::error('credential not found', 400);
        }
        if (!$this->consumeChallenge($ch, 'login', $uid)) {
            return Response::error('invalid or expired challenge', 400);
        }
        if (strlen($authData) < 37) {
            return Response::error('authenticator data too short', 400);
        }
        if (!hash_equals(hash('sha256', $rpId, true), substr($authData, 0, 32))) {
            return Response::error('rpId hash mismatch', 400);
        }
        $flags = ord($authData[32]);
        if (($flags & 0x01) === 0) {
            return Response::error('user presence not set', 400);
        }
        $signCount = unpack('N', substr($authData, 33, 4))[1] ?? 0;
        if ($signCount < (int) ($cred['sign_count'] ?? 0)) {
            return Response::error('sign count regression', 400);
        }
        $pem = (string) ($cred['public_key'] ?? '');
        $signed = $authData . hash('sha256', $clientJson, true);
        try {
            $vAlg = WebAuthn::opensslAlgFor((int) ($cred['alg'] ?? -7));
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
        $ok = @openssl_verify($signed, $sig, $pem, $vAlg);
        if ($ok !== 1) {
            return Response::error('signature verification failed', 400);
        }
        $creds = $this->credentials($user);
        foreach ($creds as &$c) {
            if (hash_equals((string) ($c['id'] ?? ''), $id)) {
                $c['sign_count'] = $signCount;
            }
        }
        unset($c);
        $this->saveCredentials($user, $creds);
        $token = $this->app->auth->generateToken($user);
        return Response::json(['token' => $token]);
    }

    /** GET /api/authn/webauthn_begin_registration */
    public function beginRegistration(Request $request): Response
    {
        if (!$this->enabled()) {
            return Response::error('WebAuthn is not enabled', 403);
        }
        $user = $this->app->user;
        [$rpId] = $this->rp($request);
        $challenge = random_bytes(32);
        $ch = WebAuthn::b64uEncode($challenge);
        $states = $this->loadChallenges();
        $uid = (int) $user['id'];
        $states[$ch] = ['type' => 'register', 'user_id' => $uid, 'expires' => time() + 300];
        $this->saveChallenges($states);
        $exclude = [];
        foreach ($this->credentials($user) as $c) {
            $exclude[] = ['type' => 'public-key', 'id' => (string) ($c['id'] ?? '')];
        }
        $options = ['publicKey' => [
            'challenge' => $ch,
            'rp' => ['name' => $this->app->settings->get('site_title') ?: 'OpenList', 'id' => $rpId],
            'user' => ['id' => WebAuthn::b64uEncode((string) $uid), 'name' => (string) $user['username'], 'displayName' => (string) $user['username']],
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -35],
                ['type' => 'public-key', 'alg' => -36], ['type' => 'public-key', 'alg' => -257],
                ['type' => 'public-key', 'alg' => -258], ['type' => 'public-key', 'alg' => -259],
                ['type' => 'public-key', 'alg' => -8],
            ],
            'timeout' => 60000,
            'attestation' => 'none',
            'authenticatorSelection' => ['residentKey' => 'required', 'userVerification' => 'preferred'],
            'excludeCredentials' => $exclude,
        ]];
        $session = base64_encode((string) json_encode(['challenge' => $ch, 'type' => 'register', 'user_id' => $uid], JSON_UNESCAPED_SLASHES));
        return Response::json(['options' => $options, 'session' => $session]);
    }

    /** POST /api/authn/webauthn_finish_registration */
    public function finishRegistration(Request $request): Response
    {
        if (!$this->enabled()) {
            return Response::error('WebAuthn is not enabled', 403);
        }
        $user = $this->app->user;
        $session = $this->sessionFromRequest($request);
        if ($session === null || ($session['type'] ?? '') !== 'register' || empty($session['challenge'])) {
            return Response::error('invalid session', 400);
        }
        $body = $request->json();
        $resp = is_array($body['response'] ?? null) ? $body['response'] : [];
        $clientB64 = (string) ($resp['clientDataJSON'] ?? '');
        $attB64 = (string) ($resp['attestationObject'] ?? '');
        if ($clientB64 === '' || $attB64 === '') {
            return Response::error('missing registration data', 400);
        }
        try {
            $clientJson = WebAuthn::b64uDecode($clientB64);
            $att = WebAuthn::b64uDecode($attB64);
            $client = json_decode($clientJson, true);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
        if (!is_array($client) || ($client['type'] ?? '') !== 'webauthn.create') {
            return Response::error('invalid clientData type', 400);
        }
        [$rpId, $origin] = $this->rp($request);
        if (($client['origin'] ?? '') !== $origin) {
            return Response::error('origin mismatch', 400);
        }
        if (!hash_equals((string) $session['challenge'], (string) ($client['challenge'] ?? ''))) {
            return Response::error('challenge mismatch', 400);
        }
        if (!$this->consumeChallenge((string) $session['challenge'], 'register', (int) $user['id'])) {
            return Response::error('invalid or expired challenge', 400);
        }
        try {
            $cred = WebAuthn::parseAttestation($att, $rpId, hash('sha256', $clientJson, true));
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
        $creds = $this->credentials($user);
        foreach ($creds as $i => $c) {
            if (hash_equals((string) ($c['id'] ?? ''), $cred['id'])) {
                $creds[$i] = $cred;
                $this->saveCredentials($user, $creds);
                return Response::json('Registered Successfully');
            }
        }
        $creds[] = $cred;
        $this->saveCredentials($user, $creds);
        return Response::json('Registered Successfully');
    }

    /** GET /api/authn/getcredentials */
    public function getCredentials(Request $request): Response
    {
        if (!$this->enabled()) {
            return Response::error('WebAuthn is not enabled', 403);
        }
        $user = $this->app->user;
        $out = [];
        foreach ($this->credentials($user) as $c) {
            $raw = WebAuthn::b64uDecode((string) ($c['id'] ?? ''));
            $aaguid = strtoupper((string) ($c['aaguid'] ?? ''));
            $fp = trim(chunk_split($aaguid, 2, ' '));
            $out[] = ['id' => base64_encode($raw), 'fingerprint' => $fp];
        }
        return Response::json($out);
    }

    /** POST /api/authn/delete_authn */
    public function deleteAuthn(Request $request): Response
    {
        if (!$this->enabled()) {
            return Response::error('WebAuthn is not enabled', 403);
        }
        $user = $this->app->user;
        $id = $request->str('id');
        if ($id === '') {
            return Response::error('id is required', 400);
        }
        $keep = [];
        $removed = false;
        foreach ($this->credentials($user) as $c) {
            $cid = (string) ($c['id'] ?? '');
            if ($cid === $id || base64_encode(WebAuthn::b64uDecode($cid)) === $id) {
                $removed = true;
                continue;
            }
            $keep[] = $c;
        }
        if (!$removed) {
            return Response::error('credential not found', 400);
        }
        $this->saveCredentials($user, $keep);
        return Response::json('Deleted Successfully');
    }
}
