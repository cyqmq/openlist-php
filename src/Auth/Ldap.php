<?php

declare(strict_types=1);

namespace OpenList\Auth;

/**
 * Minimal pure-PHP LDAP v3 client (BER over TCP) for simple-bind login.
 * Supports ldap:// and ldaps://, optional manager bind, subtree search with
 * equality/AND filters (e.g. "(uid=%s)" or "(&(objectClass=person)(uid=%s))")
 * and a final user bind.
 */
final class Ldap
{
    private const RESULT_SUCCESS = 0;

    /** @return bool true when credentials are valid */
    public static function authenticate(string $server, string $username, string $password, string $managerDn, string $managerPw, string $searchBase, string $searchFilter, bool $startTls = false, bool $skipTlsVerify = false): bool
    {
        if ($password === '') {
            return false;
        }
        [$host, $port, $ssl] = self::parseServer($server);
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => !$skipTlsVerify,
            'verify_peer_name' => !$skipTlsVerify,
            'allow_self_signed' => $skipTlsVerify,
        ]]);
        $fp = @stream_socket_client(($ssl ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
        if ($fp === false) {
            throw new \RuntimeException('failed to connect ldap server: ' . $errstr);
        }
        stream_set_timeout($fp, 10);
        try {
            if (!$ssl && $startTls) {
                self::startTls($fp, $skipTlsVerify);
            }
            if ($managerDn !== '') {
                if (!self::bind($fp, $managerDn, $managerPw)) {
                    throw new \RuntimeException('ldap manager bind failed');
                }
            } else {
                self::bind($fp, '', '');
            }
            $dn = self::searchUserDn($fp, $host, $port, $ssl, $searchBase, $searchFilter, $username);
            if ($dn === null) {
                return false;
            }
            return self::bind($fp, $dn, $password);
        } finally {
            @fclose($fp);
        }
    }

    private static function startTls($fp, bool $skipTlsVerify): void
    {
        static $msgId = 1000;
        $msgId++;
        $oid = '1.3.6.1.4.1.1466.20037';
        $req = self::message($msgId, self::tlv(0x77, self::str($oid, 0x80)));
        if (@fwrite($fp, $req) === false) {
            throw new \RuntimeException('ldap starttls request failed');
        }
        $ok = false;
        while (($res = self::readMessage($fp)) !== null) {
            if ($res['id'] !== $msgId) {
                continue;
            }
            if ($res['tag'] === 0x78) {
                $ok = self::resultCode($res['content']) === self::RESULT_SUCCESS;
            }
            break;
        }
        if (!$ok) {
            throw new \RuntimeException('ldap starttls rejected by server');
        }
        @stream_context_set_option($fp, ['ssl' => [
            'verify_peer' => !$skipTlsVerify,
            'verify_peer_name' => !$skipTlsVerify,
            'allow_self_signed' => $skipTlsVerify,
            'capture_peer_cert' => false,
        ]]);
        $method = STREAM_CRYPTO_METHOD_TLS_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
            $method |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        }
        if (@stream_socket_enable_crypto($fp, true, $method) !== true) {
            $err = error_get_last();
            throw new \RuntimeException('ldap starttls handshake failed' . (isset($err['message']) ? ': ' . $err['message'] : ''));
        }
    }

    /** @return array{0:string,1:int,2:bool} */
    private static function parseServer(string $server): array
    {
        $server = trim($server);
        $ssl = false;
        if (stripos($server, 'ldaps://') === 0) {
            $ssl = true;
            $server = substr($server, 8);
        } elseif (stripos($server, 'ldap://') === 0) {
            $server = substr($server, 7);
        }
        $server = rtrim($server, '/');
        $port = $ssl ? 636 : 389;
        if (preg_match('/^\[(.+)\](?::(\d+))?$/', $server, $m)) {
            $host = $m[1];
            if (!empty($m[2])) {
                $port = (int) $m[2];
            }
        } elseif (str_contains($server, ':')) {
            [$host, $p] = explode(':', $server, 2);
            $port = (int) $p;
        } else {
            $host = $server;
        }
        if ($host === '') {
            throw new \RuntimeException('ldap_server is empty');
        }
        return [$host, $port, $ssl];
    }

    private static function len(int $n): string
    {
        if ($n < 128) {
            return chr($n);
        }
        $bytes = '';
        while ($n > 0) {
            $bytes = chr($n & 0xFF) . $bytes;
            $n >>= 8;
        }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function tlv(int $tag, string $content): string
    {
        return chr($tag) . self::len(strlen($content)) . $content;
    }

    private static function int(int $n, int $tag = 0x02): string
    {
        if ($n === 0) {
            $c = "\x00";
        } else {
            $c = '';
            $v = $n;
            while ($v > 0) {
                $c = chr($v & 0xFF) . $c;
                $v >>= 8;
            }
            if (ord($c[0]) & 0x80) {
                $c = "\x00" . $c;
            }
        }
        return self::tlv($tag, $c);
    }

    private static function str(string $s, int $tag = 0x04): string
    {
        return self::tlv($tag, $s);
    }

    private static function message(int $id, string $op): string
    {
        return self::tlv(0x30, self::int($id) . $op);
    }

    private static function readMessage($fp): ?array
    {
        $tag = fread($fp, 1);
        if ($tag === false || $tag === '') {
            return null;
        }
        $lenByte = fread($fp, 1);
        if ($lenByte === false || $lenByte === '') {
            return null;
        }
        $len = ord($lenByte);
        if ($len & 0x80) {
            $n = $len & 0x7F;
            $lb = fread($fp, $n);
            if ($lb === false || strlen($lb) < $n) {
                return null;
            }
            $len = 0;
            for ($i = 0; $i < $n; $i++) {
                $len = ($len << 8) | ord($lb[$i]);
            }
        }
        $content = '';
        while (strlen($content) < $len) {
            $chunk = fread($fp, $len - strlen($content));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $content .= $chunk;
        }
        // parse outer SEQUENCE content: messageID + protocolOp
        $pos = 0;
        $id = self::readIntAt($content, $pos);
        if ($pos >= strlen($content)) {
            return null;
        }
        $opTag = ord($content[$pos]);
        $opContent = self::readTlvContent($content, $pos);
        return ['id' => $id, 'tag' => $opTag, 'content' => $opContent];
    }

    private static function readIntAt(string $buf, int &$pos): int
    {
        $tag = ord($buf[$pos++]);
        $len = ord($buf[$pos++]);
        if ($len & 0x80) {
            $n = $len & 0x7F;
            $len = 0;
            for ($i = 0; $i < $n; $i++) {
                $len = ($len << 8) | ord($buf[$pos++]);
            }
        }
        $v = 0;
        for ($i = 0; $i < $len; $i++) {
            $v = ($v << 8) | ord($buf[$pos++]);
        }
        return $v;
    }

    private static function readTlvContent(string $buf, int &$pos): string
    {
        $tag = ord($buf[$pos++]);
        $len = ord($buf[$pos++]);
        if ($len & 0x80) {
            $n = $len & 0x7F;
            $len = 0;
            for ($i = 0; $i < $n; $i++) {
                $len = ($len << 8) | ord($buf[$pos++]);
            }
        }
        $c = substr($buf, $pos, $len);
        $pos += $len;
        return $c;
    }

    private static function resultCode(string $opContent): int
    {
        $pos = 0;
        return self::readIntAt($opContent, $pos);
    }

    private static function bind($fp, string $dn, string $password): bool
    {
        static $msgId = 0;
        $msgId++;
        $op = self::tlv(0x60, self::int(3) . self::str($dn) . self::str($password, 0x80));
        $req = self::message($msgId, $op);
        if (@fwrite($fp, $req) === false) {
            return false;
        }
        while (($res = self::readMessage($fp)) !== null) {
            if ($res['id'] !== $msgId) {
                continue;
            }
            return $res['tag'] === 0x61 && self::resultCode($res['content']) === self::RESULT_SUCCESS;
        }
        return false;
    }

    private static function encodeFilter(string $filter, string $username): ?string
    {
        $filter = trim($filter);
        if ($filter === '') {
            $filter = '(uid=%s)';
        }
        // Replace %s with an equality filter value escaped for LDAP.
        $val = str_replace(['\\', '*', '(', ')', "\0"], ['\\5c', '\\2a', '\\28', '\\29', '\\00'], $username);
        $parts = [];
        if (preg_match_all('/\(([A-Za-z0-9_.-]+)=([^()]*)\)/', $filter, $m, PREG_SET_ORDER)) {
            foreach ($m as $mm) {
                $v = str_replace('%s', $val, $mm[2]);
                $parts[] = self::tlv(0xA3, self::str($mm[1]) . self::str($v));
            }
        }
        if ($parts === []) {
            return null;
        }
        if (count($parts) === 1 && !str_starts_with($filter, '(&')) {
            return $parts[0];
        }
        $inner = '';
        foreach ($parts as $p) {
            $inner .= $p;
        }
        return self::tlv(0xA0, $inner);
    }

    private static function searchUserDn($fp, string $host, int $port, bool $ssl, string $base, string $filter, string $username): ?string
    {
        static $msgId = 0;
        $msgId++;
        $encodedFilter = self::encodeFilter($filter, $username);
        if ($encodedFilter === null) {
            throw new \RuntimeException('unsupported ldap_user_search_filter');
        }
        $search = self::tlv(0x63,
            self::str($base)
            . self::int(2, 0x0A)
            . self::int(0, 0x0A)
            . self::int(1)
            . self::int(10)
            . self::tlv(0x01, "\x00")
            . $encodedFilter
            . self::tlv(0x30, self::str('cn'))
        );
        if (@fwrite($fp, self::message($msgId, $search)) === false) {
            return null;
        }
        $found = null;
        while (($res = self::readMessage($fp)) !== null) {
            if ($res['id'] !== $msgId) {
                continue;
            }
            if ($res['tag'] === 0x64) { // SearchResultEntry
                $pos = 0;
                $found = self::readTlvContent($res['content'], $pos);
            } elseif ($res['tag'] === 0x65) { // SearchResultDone
                $code = self::resultCode($res['content']);
                if ($code !== self::RESULT_SUCCESS) {
                    throw new \RuntimeException('ldap search failed, code: ' . $code);
                }
                break;
            }
        }
        return $found;
    }
}
