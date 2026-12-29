<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/mega (Mega.nz API via go-mega semantics).
 *
 * Implements the full Mega login (v1/v2 password key stretching, PBKDF2-SHA512
 * account v2, AES-ECB protected master key, RSA session-id decryption via
 * bcmath), filesystem node tree decryption, TOTP 2FA, encrypted streaming
 * downloads (AES-CTR + chunk MAC verification data), chunked encrypted
 * uploads (AES-CTR + CBC-MAC + encrypted attributes), mkdir/move/rename/
 * trash-or-destroy delete and quota details.
 *
 * Notes:
 *  - Event polling is not run as a background loop; the node cache is loaded
 *    at init and updated locally on every write operation.
 *  - Hashcash (HTTP 402) challenges are not solved; requests fail with the
 *    server error if Mega asks for one.
 */
final class MegaDriver extends AbstractDriver
{
    private string $apiBase = 'https://g.api.mega.co.nz';
    private string $email = '';
    private string $password = '';
    private string $twoFaCode = '';
    private string $twoFaSecret = '';
    private bool $moveToTrash = true;

    private int $sn = 0;
    private string $sid = '';
    /** @var string 16-byte master key */
    private string $masterKey = '';
    private string $uhandle = '';
    private int $accountVersion = 0;
    private string $accountSalt = '';
    private string $ssn = '';
    private string $rootHash = '';
    private string $trashHash = '';
    /** @var array<string,array<string,mixed>> */
    private array $nodes = [];
    /** @var array<string,string> */
    private array $skmap = [];

    public static function info(): array
    {
        return self::metaInfo('Mega_nz');
    }

    private static function toBool(mixed $v, bool $default = false): bool
    {
        if ($v === null || $v === '') {
            return $default;
        }
        if (is_bool($v)) {
            return $v;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        if (!function_exists('bcmul') || !function_exists('bcpowmod')) {
            throw new \RuntimeException('bcmath PHP extension is required for the Mega driver');
        }
        $api = trim((string) ($this->addition['api_base'] ?? ''));
        if ($api !== '') {
            $this->apiBase = rtrim($api, '/');
        }
        $this->email = trim((string) ($this->addition['email'] ?? ''));
        $this->password = (string) ($this->addition['password'] ?? '');
        $this->twoFaCode = trim((string) ($this->addition['two_fa_code'] ?? ''));
        $this->twoFaSecret = trim((string) ($this->addition['two_fa_secret'] ?? ''));
        $this->moveToTrash = self::toBool($this->addition['move_to_trash'] ?? null, true);
        if ($this->email === '' || $this->password === '') {
            throw new \RuntimeException('email and password are required');
        }
        $code = $this->twoFaCode;
        if ($this->twoFaSecret !== '') {
            $code = self::totpCode($this->twoFaSecret);
        }
        $this->sn = random_int(0, 0xFFFFFFFF);
        $this->prelogin($this->email);
        $this->login($this->email, $this->password, $code);
        $this->getFileSystem();
    }

    // ------------------------------------------------------------------
    // Crypto helpers
    // ------------------------------------------------------------------

    private static function base64UrlEncode(string $b): string
    {
        return rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $s): string
    {
        $s = str_replace(['+', '/'], ['-', '_'], $s);
        $s = strtr($s, '-_', '+/');
        $rem = strlen($s) % 4;
        if ($rem > 0) {
            $s .= str_repeat('=', 4 - $rem);
        }
        $d = base64_decode($s, true);
        if ($d === false) {
            throw new \RuntimeException('invalid base64url data');
        }
        return $d;
    }

    private static function aesCipher(int $keyLen): string
    {
        return match ($keyLen) {
            16 => 'aes-128-ecb',
            24 => 'aes-192-ecb',
            32 => 'aes-256-ecb',
            default => throw new \RuntimeException('invalid AES key length: ' . $keyLen),
        };
    }

    private static function aesCbcCipher(int $keyLen): string
    {
        return match ($keyLen) {
            16 => 'aes-128-cbc',
            24 => 'aes-192-cbc',
            32 => 'aes-256-cbc',
            default => throw new \RuntimeException('invalid AES key length: ' . $keyLen),
        };
    }

    private static function aesCtrCipher(int $keyLen): string
    {
        return match ($keyLen) {
            16 => 'aes-128-ctr',
            24 => 'aes-192-ctr',
            32 => 'aes-256-ctr',
            default => throw new \RuntimeException('invalid AES key length: ' . $keyLen),
        };
    }

    private static function aesEcbEncrypt(string $key, string $data): string
    {
        if ($data === '') {
            return '';
        }
        $out = openssl_encrypt($data, self::aesCipher(strlen($key)), $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        if ($out === false) {
            throw new \RuntimeException('AES-ECB encryption failed');
        }
        return $out;
    }

    private static function aesEcbDecrypt(string $key, string $data): string
    {
        if ($data === '') {
            return '';
        }
        $out = openssl_decrypt($data, self::aesCipher(strlen($key)), $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        if ($out === false) {
            throw new \RuntimeException('AES-ECB decryption failed');
        }
        return $out;
    }

    private static function padNull(string $b, int $q): string
    {
        $rem = strlen($b) % $q;
        if ($rem !== 0) {
            $b .= str_repeat("\0", $q - $rem);
        }
        return $b;
    }

    /** @return array<int,int> */
    private static function bytesToA32(string $b): array
    {
        $len = intdiv(strlen($b) + 3, 4);
        $a = [];
        $pad = $b . str_repeat("\0", max(0, $len * 4 - strlen($b)));
        for ($i = 0; $i < $len; $i++) {
            $a[] = unpack('N', substr($pad, $i * 4, 4))[1];
        }
        return $a;
    }

    /** @param array<int,int> $a */
    private static function a32ToBytes(array $a): string
    {
        $out = '';
        foreach ($a as $v) {
            $out .= pack('N', $v & 0xFFFFFFFF);
        }
        return $out;
    }

    private static function passwordKey(string $password): string
    {
        $a = self::bytesToA32(self::padNull($password, 4));
        $pkey = self::a32ToBytes([0x93C467E3, 0x7DB0C7A4, 0xD1BE3F81, 0x0152CB56]);
        $n = intdiv(count($a) + 3, 4);
        $ciphers = [];
        for ($j = 0; $j < count($a); $j += 4) {
            $key = [0, 0, 0, 0];
            for ($k = 0; $k < 4; $k++) {
                if ($j + $k < count($a)) {
                    $key[$k] = $a[$j + $k];
                }
            }
            $ciphers[] = self::a32ToBytes($key);
        }
        for ($i = 65536; $i > 0; $i--) {
            foreach ($ciphers as $kb) {
                $pkey = self::aesEcbEncrypt($kb, $pkey);
            }
        }
        return $pkey;
    }

    private static function stringHash(string $s, string $key): string
    {
        $a = self::bytesToA32(self::padNull($s, 4));
        $h = [0, 0, 0, 0];
        foreach ($a as $i => $v) {
            $h[$i & 3] ^= $v;
        }
        $hb = self::a32ToBytes($h);
        for ($i = 16384; $i > 0; $i--) {
            $hb = self::aesEcbEncrypt($key, $hb);
        }
        $ha = self::bytesToA32(self::padNull($hb, 4));
        return self::base64UrlEncode(self::a32ToBytes([$ha[0], $ha[2]]));
    }

    private static function bytesToDecimal(string $b): string
    {
        $n = '0';
        $len = strlen($b);
        for ($i = 0; $i < $len; $i++) {
            $n = bcadd(bcmul($n, '256', 0), (string) ord($b[$i]), 0);
        }
        return $n;
    }

    private static function decimalToBytes(string $dec): string
    {
        if ($dec === '0' || $dec === '') {
            return '';
        }
        $out = '';
        while (bccomp($dec, '0', 0) > 0) {
            $rem = (int) bcmod($dec, '256', 0);
            $out = chr($rem) . $out;
            $dec = bcdiv($dec, '256', 0);
        }
        return $out;
    }

    /** @return array{0:string,1:string} [decimal, remaining bytes] */
    private static function getMPI(string $b): array
    {
        if (strlen($b) < 2) {
            throw new \RuntimeException('invalid MPI');
        }
        $plen = ((ord($b[0]) * 256 + ord($b[1]) + 7) >> 3);
        $val = substr($b, 2, $plen);
        $rest = substr($b, 2 + $plen);
        return [self::bytesToDecimal($val), $rest];
    }

    private static function decryptSessionId(string $privk, string $csid, string $masterKey): string
    {
        $pk = self::base64UrlDecode($privk);
        $pk = self::aesEcbDecrypt($masterKey, $pk);
        $c = self::base64UrlDecode($csid);
        [$m] = self::getMPI($c);
        [$p, $rest] = self::getMPI($pk);
        [$q, $rest] = self::getMPI($rest);
        [$d] = self::getMPI($rest);
        $n = bcmul($p, $q, 0);
        $r = bcpowmod($m, $d, $n, 0);
        $rb = self::decimalToBytes($r);
        return self::base64UrlEncode(substr($rb, 0, 43));
    }

    /** @return array<string,mixed> */
    private static function decryptAttr(string $key, string $data): array
    {
        $iv = str_repeat("\0", 16);
        $raw = self::base64UrlDecode($data);
        $buf = openssl_decrypt($raw, self::aesCbcCipher(strlen($key)), $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
        if ($buf === false) {
            throw new \RuntimeException('attribute decryption failed');
        }
        if (substr($buf, 0, 4) === 'MEGA') {
            $str = rtrim(substr($buf, 4), "\0");
            if (preg_match('/\{".*"\}/s', $str, $m)) {
                $str = $m[0];
            }
            $attr = json_decode($str, true);
            if (!is_array($attr)) {
                throw new \RuntimeException('attribute JSON decode failed');
            }
            return $attr;
        }
        return [];
    }

    private static function encryptAttr(string $key, string $name): string
    {
        $data = (string) json_encode(['n' => $name], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $attrib = self::padNull('MEGA' . $data, 16);
        $iv = str_repeat("\0", 16);
        $enc = openssl_encrypt($attrib, self::aesCbcCipher(strlen($key)), $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
        if ($enc === false) {
            throw new \RuntimeException('attribute encryption failed');
        }
        return self::base64UrlEncode($enc);
    }

    private static function randomId(int $len = 10): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789AB';
        $out = '';
        $max = strlen($alphabet) - 1;
        for ($i = 0; $i < $len; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }
        return $out;
    }

    private static function base32Decode(string $secret): string
    {
        $map = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret = strtoupper(preg_replace('/\s+/', '', $secret) ?? '');
        $secret = rtrim($secret, '=');
        $bits = 0;
        $value = 0;
        $out = '';
        for ($i = 0; $i < strlen($secret); $i++) {
            $pos = strpos($map, $secret[$i]);
            if ($pos === false) {
                continue;
            }
            $value = ($value << 5) | $pos;
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($value >> $bits) & 0xFF);
            }
        }
        return $out;
    }

    private static function totpCode(string $secret): string
    {
        $key = self::base32Decode($secret);
        $counter = (int) floor(time() / 30);
        $msg = pack('N2', ($counter >> 32) & 0xFFFFFFFF, $counter & 0xFFFFFFFF);
        $hash = hash_hmac('sha1', $msg, $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $code = (unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF) % 1000000;
        return str_pad((string) $code, 6, '0', STR_PAD_LEFT);
    }

    // ------------------------------------------------------------------
    // Mega API
    // ------------------------------------------------------------------

    /**
     * @param array<int,mixed> $payload
     * @return array<int,mixed>
     */
    private function apiRequest(array $payload): array
    {
        $url = $this->apiBase . '/cs?id=' . $this->sn;
        if ($this->sid !== '') {
            $url .= '&sid=' . rawurlencode($this->sid);
        }
        $body = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $lastErr = 'mega request failed';
        $decoded = null;
        try {
            for ($attempt = 0; $attempt < 5; $attempt++) {
                if ($attempt > 0) {
                    usleep(min(5000000, 10000 * (1 << $attempt)));
                }
                try {
                    $res = Http::request('POST', $url, $body, [
                        'Content-Type' => 'application/json',
                    ], ['timeout' => 30, 'follow' => false]);
                } catch (\Throwable $e) {
                    $lastErr = $e->getMessage();
                    continue;
                }
                if ((int) $res['status'] !== 200) {
                    $lastErr = 'mega http status ' . $res['status'];
                    continue;
                }
                $text = trim((string) $res['body']);
                if ($text === '') {
                    $lastErr = 'empty mega response';
                    continue;
                }
                if ($text[0] !== '[' && $text[0] !== '-') {
                    $lastErr = 'bad mega response';
                    continue;
                }
                $d = json_decode($text, true);
                if ($d === null && trim($text) !== 'null') {
                    // try single object
                    $d = json_decode($text, true);
                }
                if (is_int($d)) {
                    $code = $d;
                } elseif (is_array($d) && isset($d[0]) && is_int($d[0])) {
                    $code = $d[0];
                } elseif (is_array($d) && isset($d[0]['e']) && is_int($d[0]['e'])) {
                    $code = (int) $d[0]['e'];
                } else {
                    $decoded = $d;
                    $code = null;
                }
                if ($code !== null) {
                    if ($code === -3) {
                        $lastErr = 'mega EAGAIN';
                        continue;
                    }
                    throw new \RuntimeException('mega error: code ' . $code);
                }
                if (!is_array($decoded)) {
                    $lastErr = 'bad mega response';
                    continue;
                }
                $this->sn++;
                return $decoded;
            }
        } catch (\RuntimeException $e) {
            $this->sn++;
            throw $e;
        }
        $this->sn++;
        throw new \RuntimeException($lastErr);
    }

    private function prelogin(string $email): void
    {
        $email = strtolower($email);
        $res = $this->apiRequest([['a' => 'us0', 'user' => $email]]);
        $r = is_array($res[0] ?? null) ? $res[0] : [];
        $version = (int) ($r['v'] ?? 0);
        if ($version === 0) {
            throw new \RuntimeException('prelogin: no version returned');
        }
        if ($version > 2) {
            throw new \RuntimeException('prelogin: version ' . $version . ' account not supported');
        }
        if ($version === 2) {
            $salt = (string) ($r['s'] ?? '');
            if ($salt === '') {
                throw new \RuntimeException('prelogin: no salt returned');
            }
            $this->accountSalt = self::base64UrlDecode($salt);
        }
        $this->accountVersion = $version;
    }

    private function login(string $email, string $password, string $multiFactor): void
    {
        $email = strtolower($email);
        $passkey = self::passwordKey($password);
        $uhandle = self::stringHash($email, $passkey);
        $this->uhandle = $uhandle;
        $msg = [
            'a' => 'us',
            'user' => $email,
            'mfa' => $multiFactor,
        ];
        if ($this->accountVersion === 1) {
            $msg['uh'] = $uhandle;
        } else {
            $derived = hash_pbkdf2('sha512', $password, $this->accountSalt, 100000, 32, true);
            $authKey = substr($derived, 16, 16);
            $passkey = substr($derived, 0, 16);
            $sessionKey = random_bytes(16);
            $msg['uh'] = self::base64UrlEncode($authKey);
            $msg['sek'] = self::base64UrlEncode($sessionKey);
        }
        if ($multiFactor === '') {
            unset($msg['mfa']);
        }
        $res = $this->apiRequest([$msg]);
        $r = is_array($res[0] ?? null) ? $res[0] : [];
        $kEnc = self::base64UrlDecode((string) ($r['k'] ?? ''));
        if ($kEnc === '') {
            throw new \RuntimeException('mega login: empty master key');
        }
        $k = self::aesEcbDecrypt($passkey, $kEnc);
        $this->masterKey = substr($k, 0, 16);
        $this->sid = self::decryptSessionId((string) ($r['privk'] ?? ''), (string) ($r['csid'] ?? ''), $this->masterKey);
        if ($this->sid === '') {
            throw new \RuntimeException('mega login: empty session id');
        }
    }

    private function getFileSystem(): void
    {
        $res = $this->apiRequest([['a' => 'f', 'c' => 1]]);
        $r = is_array($res[0] ?? null) ? $res[0] : [];
        $this->nodes = [];
        $this->skmap = [];
        $this->rootHash = '';
        $this->trashHash = '';
        foreach ((array) ($r['ok'] ?? []) as $ok) {
            if (is_array($ok)) {
                $this->skmap[(string) ($ok['h'] ?? '')] = (string) ($ok['k'] ?? '');
            }
        }
        foreach ((array) ($r['f'] ?? []) as $itm) {
            if (!is_array($itm)) {
                continue;
            }
            try {
                $this->addFSNode($itm);
            } catch (\Throwable) {
                // Ignore undecodable nodes like upstream.
            }
        }
        $this->ssn = (string) ($r['sn'] ?? '');
    }

    /** @param array<string,mixed> $itm */
    private function addFSNode(array $itm): void
    {
        $hash = (string) ($itm['h'] ?? '');
        $type = (int) ($itm['t'] ?? 0);
        $parentHash = (string) ($itm['p'] ?? '');
        $attr = [];
        $meta = null;
        $keyWords = [];

        if ($type === 0 || $type === 1) {
            $keyStr = (string) ($itm['k'] ?? '');
            $args = explode(':', $keyStr);
            if (count($args) < 2) {
                throw new \RuntimeException('not enough : in item key');
            }
            $itemUser = $args[0];
            $itemKey = $args[1];
            $keyParts = explode('/', $itemKey);
            if (count($keyParts) >= 2) {
                $itemKey = $keyParts[0];
            }
            $compkeyBytes = '';
            if ($itemUser === (string) ($itm['u'] ?? '')) {
                $buf = self::base64UrlDecode($itemKey);
                $compkeyBytes = self::aesEcbDecrypt($this->masterKey, $buf);
            } elseif (!empty($itm['su']) && !empty($itm['sk'])) {
                $sk = self::base64UrlDecode((string) $itm['sk']);
                $sk = self::aesEcbDecrypt($this->masterKey, $sk);
                $this->skmap[$hash] = (string) $itm['sk'];
                $buf = self::base64UrlDecode($itemKey);
                $compkeyBytes = self::aesEcbDecrypt($sk, $buf);
            } else {
                $k = $this->skmap[$itemUser] ?? '';
                if ($k === '') {
                    throw new \RuntimeException("couldn't find decryption key for shared file");
                }
                $b = self::base64UrlDecode($k);
                $b = self::aesEcbDecrypt($this->masterKey, $b);
                $buf = self::base64UrlDecode($itemKey);
                $compkeyBytes = self::aesEcbDecrypt($b, $buf);
            }
            $compkey = self::bytesToA32($compkeyBytes);
            if ($type === 0) {
                if (count($compkey) < 8) {
                    return;
                }
                $keyWords = [
                    $compkey[0] ^ $compkey[4],
                    $compkey[1] ^ $compkey[5],
                    $compkey[2] ^ $compkey[6],
                    $compkey[3] ^ $compkey[7],
                ];
            } else {
                $keyWords = $compkey;
            }
            try {
                $bkey = self::a32ToBytes($keyWords);
                $attr = self::decryptAttr($bkey, (string) ($itm['a'] ?? ''));
            } catch (\Throwable) {
                $attr = ['n' => 'BAD ATTRIBUTE'];
            }
            $meta = ['key' => self::a32ToBytes($keyWords)];
            if ($type === 0) {
                if (count($compkey) < 8) {
                    return;
                }
                $meta['iv'] = self::a32ToBytes([$compkey[4], $compkey[5], 0, 0]);
                $meta['mac'] = self::a32ToBytes([$compkey[6], $compkey[7]]);
                $meta['compkey'] = self::a32ToBytes($compkey);
            } else {
                $meta['compkey'] = self::a32ToBytes($compkey);
            }
        }

        $node = $this->nodes[$hash] ?? [
            'hash' => $hash,
            'parent' => '',
            'name' => '',
            'type' => $type,
            'size' => 0,
            'ts' => 0,
            'meta' => null,
        ];
        $node['type'] = $type;
        $node['size'] = (int) ($itm['s'] ?? 0);
        $node['ts'] = (int) ($itm['ts'] ?? 0);
        $node['hash'] = $hash;
        if ($type === 0 || $type === 1) {
            $node['name'] = (string) ($attr['n'] ?? '');
            $node['meta'] = $meta;
        } elseif ($type === 2) {
            $node['name'] = 'Cloud Drive';
            $this->rootHash = $hash;
        } elseif ($type === 3) {
            $node['name'] = 'InBox';
        } elseif ($type === 4) {
            $node['name'] = 'Trash';
            $this->trashHash = $hash;
        }
        if ($parentHash !== '') {
            $node['parent'] = $parentHash;
            if (!isset($this->nodes[$parentHash])) {
                $this->nodes[$parentHash] = [
                    'hash' => $parentHash,
                    'parent' => '',
                    'name' => '',
                    'type' => 1,
                    'size' => 0,
                    'ts' => 0,
                    'meta' => null,
                ];
            }
        } else {
            $node['parent'] = '';
        }
        $this->nodes[$hash] = $node;
    }

    /** @param array<string,mixed> $node */
    private function nodeToObj(array $node, string $internalPath): Obj
    {
        $type = (int) ($node['type'] ?? 0);
        $isDir = $type === 1 || $type === 2;
        $obj = new Obj();
        $obj->id = (string) ($node['hash'] ?? '');
        $obj->name = $type === 2 ? 'Cloud Drive' : (string) ($node['name'] ?? '');
        $obj->isDir = $isDir;
        $obj->size = $isDir ? 0 : (int) ($node['size'] ?? 0);
        $obj->modified = (int) ($node['ts'] ?? 0);
        $obj->created = $obj->modified;
        $obj->path = $internalPath;
        $obj->provider = 'Mega_nz';
        return $obj;
    }

    /** @return array<string,array<string,mixed>> name => node */
    private function childrenOf(string $parentHash): array
    {
        $byName = [];
        foreach ($this->nodes as $hash => $node) {
            if ($hash === $parentHash) {
                continue;
            }
            if ((string) ($node['parent'] ?? '') !== $parentHash) {
                continue;
            }
            $type = (int) ($node['type'] ?? 0);
            if ($type !== 0 && $type !== 1) {
                continue;
            }
            $name = (string) ($node['name'] ?? '');
            if (!isset($byName[$name]) || ((int) ($node['ts'] ?? 0)) > ((int) ($byName[$name]['ts'] ?? 0))) {
                $byName[$name] = $node;
            }
        }
        return $byName;
    }

    /** @return array<string,mixed> */
    private function findNode(string $path): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $root = $this->nodes[$this->rootHash] ?? null;
            if (!is_array($root)) {
                throw new \RuntimeException('mega root not found');
            }
            return $root;
        }
        $curHash = $this->rootHash;
        foreach (explode('/', trim($path, '/')) as $seg) {
            $children = $this->childrenOf($curHash);
            if (!isset($children[$seg])) {
                throw new \RuntimeException('object not found');
            }
            $curHash = (string) $children[$seg]['hash'];
        }
        if (!isset($this->nodes[$curHash])) {
            throw new \RuntimeException('object not found');
        }
        return $this->nodes[$curHash];
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        if ($dir === '/') {
            $node = $this->nodes[$this->rootHash] ?? null;
            if (!is_array($node)) {
                throw new \RuntimeException('mega root not found');
            }
            $parentHash = $this->rootHash;
        } else {
            $node = $this->findNode($dir);
            if (((int) ($node['type'] ?? 0)) !== 1 && ((int) ($node['type'] ?? 0)) !== 2) {
                throw new \RuntimeException('not a directory');
            }
            $parentHash = (string) $node['hash'];
        }
        $out = [];
        foreach ($this->childrenOf($parentHash) as $name => $child) {
            $out[] = $this->nodeToObj($child, Path::join($dir, $name));
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $node = $this->nodes[$this->rootHash] ?? null;
            if (!is_array($node)) {
                throw new \RuntimeException('mega root not found');
            }
            $obj = $this->nodeToObj($node, '/');
            $obj->provider = 'Mega_nz';
            return $obj;
        }
        return $this->nodeToObj($this->findNode($path), $path);
    }

    public function exists(string $path): bool
    {
        try {
            $this->findNode($path);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<int,array{position:int,size:int}> */
    private static function getChunkSizes(int $size): array
    {
        $chunks = [];
        $p = 0;
        for ($i = 1; $size > 0; $i++) {
            $chunk = $i <= 8 ? $i * 131072 : 1048576;
            if ($size < $chunk) {
                $chunk = $size;
            }
            $chunks[] = ['position' => $p, 'size' => $chunk];
            $p += $chunk;
            $size -= $chunk;
        }
        return $chunks;
    }

    /**
     * @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    private function newDownload(array $node): array
    {
        $res = $this->apiRequest([['a' => 'g', 'g' => 1, 'n' => (string) $node['hash']]]);
        $r = is_array($res[0] ?? null) ? $res[0] : [];
        if (!empty($r['e'])) {
            throw new \RuntimeException('mega download error: code ' . (int) $r['e']);
        }
        $url = (string) ($r['g'] ?? '');
        $size = (int) ($r['s'] ?? 0);
        if ($url === '') {
            throw new \RuntimeException('mega download: empty url');
        }
        $meta = is_array($node['meta'] ?? null) ? $node['meta'] : [];
        $key = (string) ($meta['key'] ?? '');
        if ($key === '') {
            throw new \RuntimeException('mega download: missing node key');
        }
        self::decryptAttr($key, (string) ($r['at'] ?? ''));
        return [
            'url' => $url,
            'size' => $size,
            'key' => $key,
            'iv' => (string) ($meta['iv'] ?? ''),
            'mac' => (string) ($meta['mac'] ?? ''),
            'chunks' => self::getChunkSizes($size),
        ];
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $node = $this->findNode($path);
        if (((int) ($node['type'] ?? 0)) !== 0) {
            throw new \RuntimeException('not a file');
        }
        $size = (int) ($node['size'] ?? 0);
        $self = $this;
        return [
            'kind' => 'stream',
            'size' => $size,
            'stream' => static function (int $start, int $length, callable $emit) use ($self, $node, $size): void {
                $start = max(0, $start);
                if ($length < 0 || $start + $length > $size) {
                    $length = $size - $start;
                }
                if ($length <= 0) {
                    return;
                }
                $dl = $self->newDownload($node);
                $key = $dl['key'];
                $ivWords = self::bytesToA32($dl['iv']);
                $chunkList = $dl['chunks'];
                $end = $start + $length;
                foreach ($chunkList as $chunk) {
                    $pos = (int) $chunk['position'];
                    $csize = (int) $chunk['size'];
                    if ($csize <= 0) {
                        continue;
                    }
                    if ($pos + $csize <= $start) {
                        continue;
                    }
                    if ($pos >= $end) {
                        break;
                    }
                    $enc = null;
                    $lastErr = null;
                    for ($attempt = 0; $attempt < 3; $attempt++) {
                        try {
                            $r = Http::request('GET', $dl['url'] . '/' . $pos . '-' . ($pos + $csize - 1), null, [], ['timeout' => 0]);
                            if ((int) $r['status'] !== 200) {
                                $lastErr = 'http status ' . $r['status'];
                                continue;
                            }
                            $enc = (string) $r['body'];
                            if (strlen($enc) === $csize) {
                                $lastErr = null;
                                break;
                            }
                            $lastErr = 'wrong size for downloaded chunk';
                            $enc = null;
                        } catch (\Throwable $e) {
                            $lastErr = $e->getMessage();
                        }
                    }
                    if ($enc === null) {
                        throw new \RuntimeException('mega chunk download failed: ' . ($lastErr ?? 'unknown'));
                    }
                    $ctrWords = $ivWords;
                    $ctrWords[2] = intdiv($pos, 0x1000000000);
                    $ctrWords[3] = intdiv($pos, 16);
                    $ctrIv = self::a32ToBytes($ctrWords);
                    $plain = openssl_decrypt($enc, self::aesCtrCipher(strlen($key)), $key, OPENSSL_RAW_DATA, $ctrIv);
                    if ($plain === false) {
                        throw new \RuntimeException('mega chunk decryption failed');
                    }
                    $ovStart = max($pos, $start);
                    $ovEnd = min($pos + $csize, $end);
                    if ($ovEnd > $ovStart) {
                        $emit(substr($plain, $ovStart - $pos, $ovEnd - $ovStart));
                    }
                }
            },
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    /** @param array<string,mixed> $parentNode */
    private function createDir(string $name, array $parentNode): array
    {
        $compkey = [];
        for ($i = 0; $i < 6; $i++) {
            $compkey[] = random_int(0, 0xFFFFFFFF);
        }
        $ukey = self::a32ToBytes(array_slice($compkey, 0, 4));
        $attr = self::encryptAttr($ukey, $name);
        $keyEnc = self::aesEcbEncrypt($this->masterKey, $ukey);
        $res = $this->apiRequest([[
            'a' => 'p',
            't' => (string) $parentNode['hash'],
            'n' => [[
                'h' => 'xxxxxxxx',
                't' => 1,
                'a' => $attr,
                'k' => self::base64UrlEncode($keyEnc),
            ]],
            'i' => self::randomId(10),
        ]]);
        $r = is_array($res[0] ?? null) ? $res[0] : [];
        $f = is_array($r['f'][0] ?? null) ? $r['f'][0] : null;
        if ($f === null) {
            throw new \RuntimeException('mega mkdir failed');
        }
        $this->addFSNode($f);
        return $this->nodes[(string) ($f['h'] ?? '')] ?? [];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parent = $this->findNode($parentDir);
        if (((int) ($parent['type'] ?? 0)) !== 1 && ((int) ($parent['type'] ?? 0)) !== 2) {
            throw new \RuntimeException('parent is not a directory');
        }
        $this->createDir($name, $parent);
    }

    private function moveNodeByHash(string $srcHash, string $dstHash, bool $updateParent = true): void
    {
        $res = $this->apiRequest([[
            'a' => 'm',
            'n' => $srcHash,
            't' => $dstHash,
            'i' => self::randomId(10),
        ]]);
        if ($updateParent && isset($this->nodes[$srcHash])) {
            $this->nodes[$srcHash]['parent'] = $dstHash;
        }
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $src = $this->findNode($srcPath);
        $dst = $this->findNode($dstDir);
        if (((int) ($dst['type'] ?? 0)) !== 1 && ((int) ($dst['type'] ?? 0)) !== 2) {
            throw new \RuntimeException('destination is not a directory');
        }
        if (((int) ($src['type'] ?? 0)) === 1) {
            // prevent circular move locally
            $p = (string) $dst['hash'];
            while ($p !== '' && $p !== $this->rootHash) {
                if ($p === (string) $src['hash']) {
                    throw new \RuntimeException('cannot move folder into itself or its subfolder');
                }
                $p = (string) ($this->nodes[$p]['parent'] ?? '');
            }
        }
        $this->moveNodeByHash((string) $src['hash'], (string) $dst['hash']);
        if ($newName !== '' && $newName !== (string) ($src['name'] ?? '')) {
            $this->renameByHash((string) $src['hash'], $newName);
        }
    }

    private function renameByHash(string $hash, string $name): void
    {
        if (!isset($this->nodes[$hash])) {
            throw new \RuntimeException('object not found');
        }
        $node = $this->nodes[$hash];
        $meta = is_array($node['meta'] ?? null) ? $node['meta'] : [];
        $key = (string) ($meta['key'] ?? '');
        $compkey = (string) ($meta['compkey'] ?? '');
        if ($key === '' || $compkey === '') {
            throw new \RuntimeException('mega node key missing');
        }
        $attr = self::encryptAttr($key, $name);
        $keyEnc = self::aesEcbEncrypt($this->masterKey, $compkey);
        $this->apiRequest([[
            'a' => 'a',
            'attr' => $attr,
            'key' => self::base64UrlEncode($keyEnc),
            'n' => $hash,
            'i' => self::randomId(10),
        ]]);
        $this->nodes[$hash]['name'] = $name;
    }

    public function rename(string $path, string $newName): void
    {
        $node = $this->findNode($path);
        $this->renameByHash((string) $node['hash'], $newName);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function remove(string $path, bool $isDir): void
    {
        $node = $this->findNode($path);
        $hash = (string) $node['hash'];
        $destroy = !$this->moveToTrash;
        if (!$destroy && $this->trashHash !== '') {
            $this->moveNodeByHash($hash, $this->trashHash);
            return;
        }
        if (!$destroy && $this->trashHash === '') {
            // No trash node available: fall back to permanent delete.
            $destroy = true;
        }
        if (!$destroy) {
            return;
        }
        $this->apiRequest([[
            'a' => 'd',
            'n' => $hash,
            'i' => self::randomId(10),
        ]]);
        unset($this->nodes[$hash]);
    }

    /** @param array<string,mixed> $parentNode */
    private function uploadFile(string $name, string $sourceFile, array $parentNode): void
    {
        $size = (int) filesize($sourceFile);
        $res = $this->apiRequest([['a' => 'u', 's' => $size]]);
        $r = is_array($res[0] ?? null) ? $res[0] : [];
        $uploadUrl = (string) ($r['p'] ?? '');
        if ($uploadUrl === '') {
            throw new \RuntimeException('mega upload: failed to get upload url');
        }
        $ukey = [];
        for ($i = 0; $i < 6; $i++) {
            $ukey[] = random_int(0, 0xFFFFFFFF);
        }
        $kbytes = self::a32ToBytes(array_slice($ukey, 0, 4));
        $kiv = self::a32ToBytes([$ukey[4], $ukey[5], 0, 0]);
        $macIv = self::a32ToBytes([$ukey[4], $ukey[5], $ukey[4], $ukey[5]]);
        $chunks = self::getChunkSizes($size);
        if ($chunks === []) {
            $chunks = [['position' => 0, 'size' => 0]];
        }
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        $chunkMacs = [];
        $completionHandle = '';
        try {
            foreach ($chunks as $id => $chunk) {
                $pos = (int) $chunk['position'];
                $chunkSize = (int) $chunk['size'];
                $plain = '';
                if ($chunkSize > 0) {
                    fseek($fh, $pos);
                    $read = '';
                    while (strlen($read) < $chunkSize && !feof($fh)) {
                        $part = fread($fh, $chunkSize - strlen($read));
                        if ($part === false) {
                            break;
                        }
                        $read .= $part;
                    }
                    if (strlen($read) !== $chunkSize) {
                        throw new \RuntimeException('chunk too short');
                    }
                    $plain = $read;
                }
                $ctrWords = self::bytesToA32($kiv);
                $ctrWords[2] = intdiv($pos, 0x1000000000);
                $ctrWords[3] = intdiv($pos, 16);
                $ctrIv = self::a32ToBytes($ctrWords);
                $enc = '';
                if ($plain !== '') {
                    $e = openssl_encrypt($plain, self::aesCtrCipher(strlen($kbytes)), $kbytes, OPENSSL_RAW_DATA, $ctrIv);
                    if ($e === false) {
                        throw new \RuntimeException('mega chunk encryption failed');
                    }
                    $enc = $e;
                }
                // Upload encrypted chunk with retries.
                $uploaded = false;
                $lastErr = 'upload chunk failed';
                for ($attempt = 0; $attempt < 5; $attempt++) {
                    try {
                        $ur = Http::request('POST', $uploadUrl . '/' . $pos, $enc, [
                            'Content-Type' => 'application/octet-stream',
                        ], ['timeout' => 0]);
                        if ((int) $ur['status'] === 200) {
                            $body = (string) $ur['body'];
                            if ($body !== '') {
                                $completionHandle = $body;
                            }
                            $uploaded = true;
                            break;
                        }
                        $lastErr = 'http status ' . $ur['status'];
                    } catch (\Throwable $e) {
                        $lastErr = $e->getMessage();
                    }
                    usleep(min(5000000, 200000 * (1 << $attempt)));
                }
                if (!$uploaded) {
                    throw new \RuntimeException('mega upload chunk failed: ' . $lastErr);
                }
                // CBC-MAC of plaintext chunk (padded with nulls, final block).
                if ($plain === '') {
                    $macBlock = str_repeat("\0", 16);
                } else {
                    $padded = self::padNull($plain, 16);
                    $cbc = openssl_encrypt($padded, self::aesCbcCipher(strlen($kbytes)), $kbytes, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $macIv);
                    if ($cbc === false) {
                        throw new \RuntimeException('mega chunk mac failed');
                    }
                    $macBlock = substr($cbc, -16);
                }
                $chunkMacs[$id] = $macBlock;
            }
        } finally {
            fclose($fh);
        }
        // Finish upload (chained CBC-MAC over chunk macs).
        $macData = str_repeat("\0", 16);
        foreach ($chunkMacs as $v) {
            $x = $v ^ $macData;
            $macData = self::aesEcbEncrypt($kbytes, $x);
        }
        $t = self::bytesToA32($macData);
        $metaMac = [$t[0] ^ $t[1], $t[2] ^ $t[3]];
        $attr = self::encryptAttr($kbytes, $name);
        $keyWords = [
            $ukey[0] ^ $ukey[4],
            $ukey[1] ^ $ukey[5],
            $ukey[2] ^ $metaMac[0],
            $ukey[3] ^ $metaMac[1],
            $ukey[4],
            $ukey[5],
            $metaMac[0],
            $metaMac[1],
        ];
        $buf = self::a32ToBytes($keyWords);
        $encKey = self::aesEcbEncrypt($this->masterKey, substr($buf, 0, 16))
            . self::aesEcbEncrypt($this->masterKey, substr($buf, 16, 16));
        $cres = $this->apiRequest([[
            'a' => 'p',
            't' => (string) $parentNode['hash'],
            'n' => [[
                'h' => $completionHandle,
                't' => 0,
                'a' => $attr,
                'k' => self::base64UrlEncode($encKey),
            ]],
        ]]);
        $f = is_array($cres[0]['f'][0] ?? null) ? $cres[0]['f'][0] : null;
        if ($f !== null) {
            $this->addFSNode($f);
        }
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $parent = $this->findNode($dstDir);
        if (((int) ($parent['type'] ?? 0)) !== 1 && ((int) ($parent['type'] ?? 0)) !== 2) {
            throw new \RuntimeException('destination is not a directory');
        }
        $this->uploadFile($name, $sourceFile, $parent);
    }

    public function details(): ?array
    {
        try {
            $res = $this->apiRequest([['a' => 'uq', 'xfer' => 1, 'strg' => 1]]);
        } catch (\Throwable) {
            return null;
        }
        $r = is_array($res[0] ?? null) ? $res[0] : [];
        $total = (int) ($r['mstrg'] ?? 0);
        $used = (int) ($r['cstrg'] ?? 0);
        return [
            'total_space' => $total,
            'used_space' => $used,
            'free_space' => max(0, $total - $used),
        ];
    }
}
