<?php

declare(strict_types=1);

/**
 * Minimal mock LDAP v3 TCP server for tests (BER/LDAP simple bind + subtree
 * search). Run with: php tests/mock_ldap.php 13890
 *
 * Manager DN: cn=admin,dc=example,dc=com / managerpass
 * User DN:    uid=alice,ou=users,dc=example,dc=com / alicepass
 */

$port = (int) ($argv[1] ?? 13890);
$mode = strtolower((string) ($argv[2] ?? ''));
$pemFile = '';
$ctx = null;
if ($mode === 'starttls' || $mode === 'ldaps') {
    $cnf = 'C:\\Users\\Administrator\\AppData\\Local\\Temp\\opencode\\php\\extras\\ssl\\openssl.cnf';
    $opts = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    if (is_file($cnf)) {
        $opts['config'] = $cnf;
    }
    $key = openssl_pkey_new($opts);
    if ($key === false) {
        fwrite(STDERR, "failed to create TLS key\n");
        exit(1);
    }
    $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key, is_file($cnf) ? ['config' => $cnf] : []);
    $cert = openssl_csr_sign($csr, null, $key, 365, is_file($cnf) ? ['config' => $cnf] : []);
    openssl_x509_export($cert, $certPem);
    openssl_pkey_export($key, $keyPem, null, is_file($cnf) ? ['config' => $cnf] : []);
    $pemFile = tempnam(sys_get_temp_dir(), 'olldap_');
    file_put_contents($pemFile, $certPem . $keyPem);
    $ctx = stream_context_create(['ssl' => ['local_cert' => $pemFile, 'allow_self_signed' => true, 'verify_peer' => false, 'verify_peer_name' => false]]);
}
$server = $mode === 'ldaps'
    ? @stream_socket_server('ssl://127.0.0.1:' . $port, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx)
    : @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen failed: $errstr\n");
    exit(1);
}
fwrite(STDOUT, "mock ldap listening on 127.0.0.1:$port" . ($mode !== '' ? " ($mode)" : '') . "\n");
fflush(STDOUT);

function ldap_len(int $n): string
{
    if ($n < 128) {
        return chr($n);
    }
    $b = '';
    while ($n > 0) {
        $b = chr($n & 0xFF) . $b;
        $n >>= 8;
    }
    return chr(0x80 | strlen($b)) . $b;
}
function ldap_tlv(int $tag, string $content): string
{
    return chr($tag) . ldap_len(strlen($content)) . $content;
}
function ldap_int(int $n, int $tag = 0x02): string
{
    $c = '';
    if ($n === 0) {
        $c = "\x00";
    } else {
        while ($n > 0) {
            $c = chr($n & 0xFF) . $c;
            $n >>= 8;
        }
        if (ord($c[0]) & 0x80) {
            $c = "\x00" . $c;
        }
    }
    return ldap_tlv($tag, $c);
}
function ldap_msg(int $id, string $op): string
{
    return ldap_tlv(0x30, ldap_int($id) . $op);
}
/** @return array{0:int,1:int,2:string}|null [id, tag, content] */
function ldap_read($fp): ?array
{
    $tag = @fread($fp, 1);
    if ($tag === false || $tag === '') {
        return null;
    }
    $lb = @fread($fp, 1);
    if ($lb === false || $lb === '') {
        return null;
    }
    $len = ord($lb);
    if ($len & 0x80) {
        $n = $len & 0x7F;
        $raw = @fread($fp, $n);
        if ($raw === false || strlen($raw) < $n) {
            return null;
        }
        $len = 0;
        for ($i = 0; $i < $n; $i++) {
            $len = ($len << 8) | ord($raw[$i]);
        }
    }
    $content = '';
    while (strlen($content) < $len) {
        $chunk = @fread($fp, $len - strlen($content));
        if ($chunk === false || $chunk === '') {
            break;
        }
        $content .= $chunk;
    }
    $pos = 0;
    // messageID
    $pos++; // tag
    $l = ord($content[$pos++]);
    $id = 0;
    for ($i = 0; $i < $l; $i++) {
        $id = ($id << 8) | ord($content[$pos++]);
    }
    if ($pos >= strlen($content)) {
        return null;
    }
    $opTag = ord($content[$pos++]);
    $l = ord($content[$pos++]);
    if ($l & 0x80) {
        $n = $l & 0x7F;
        $l = 0;
        for ($i = 0; $i < $n; $i++) {
            $l = ($l << 8) | ord($content[$pos++]);
        }
    }
    $op = substr($content, $pos, $l);
    return [$id, $opTag, $op];
}
/** @return array<int,array{0:int,1:string}> tlvs */
function ldap_tlvs(string $buf): array
{
    $out = [];
    $pos = 0;
    $n = strlen($buf);
    while ($pos < $n) {
        $tag = ord($buf[$pos++]);
        $len = ord($buf[$pos++]);
        if ($len & 0x80) {
            $cnt = $len & 0x7F;
            $len = 0;
            for ($i = 0; $i < $cnt; $i++) {
                $len = ($len << 8) | ord($buf[$pos++]);
            }
        }
        $out[] = [$tag, substr($buf, $pos, $len)];
        $pos += $len;
    }
    return $out;
}
function ldap_bind_result(int $id, int $code): string
{
    $op = ldap_tlv(0x61, ldap_int($code, 0x0A) . ldap_tlv(0x04, '') . ldap_tlv(0x04, ''));
    return ldap_msg($id, $op);
}

while (true) {
    $conn = @stream_socket_accept($server, -1);
    if ($conn === false) {
        continue;
    }
    stream_set_timeout($conn, 10);
    while (($msg = ldap_read($conn)) !== null) {
        [$id, $opTag, $op] = $msg;
        if ($opTag === 0x77) { // ExtendedRequest StartTLS
            $ext = ldap_tlv(0x78, ldap_int(0, 0x0A) . ldap_tlv(0x04, '') . ldap_tlv(0x04, '') . ldap_tlv(0x8A, 'StartTLS') . ldap_tlv(0x8B, ''));
            fwrite($conn, ldap_msg($id, $ext));
            stream_context_set_option($conn, ['ssl' => ['local_cert' => $pemFile, 'allow_self_signed' => true, 'verify_peer' => false]]);
            $ok = @stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
            if ($ok !== true) {
                break;
            }
            continue;
        }
        if ($opTag === 0x60) { // BindRequest
            $tlvs = ldap_tlvs($op);
            $dn = $tlvs[1][1] ?? '';
            $pw = $tlvs[2][1] ?? '';
            $ok = ($dn === '' && $pw === '')
                || ($dn === 'cn=admin,dc=example,dc=com' && $pw === 'managerpass')
                || ($dn === 'uid=alice,ou=users,dc=example,dc=com' && $pw === 'alicepass');
            fwrite($conn, ldap_bind_result($id, $ok ? 0 : 49));
        } elseif ($opTag === 0x63) { // SearchRequest
            $tlvs = ldap_tlvs($op);
            $assertions = [];
            foreach ($tlvs as [$t, $c]) {
                if ($t === 0xA3) {
                    $et = ldap_tlvs($c);
                    $assertions[] = $et[1][1] ?? '';
                } elseif ($t === 0xA0) {
                    foreach (ldap_tlvs($c) as [$st, $sc]) {
                        if ($st === 0xA3) {
                            $et = ldap_tlvs($sc);
                            $assertions[] = $et[1][1] ?? '';
                        }
                    }
                }
            }
            if (in_array('alice', $assertions, true)) {
                $attrs = ldap_tlv(0x30, ldap_tlv(0x04, 'uid') . ldap_tlv(0x31, ldap_tlv(0x04, 'alice')))
                    . ldap_tlv(0x30, ldap_tlv(0x04, 'cn') . ldap_tlv(0x31, ldap_tlv(0x04, 'Alice')));
                $entry = ldap_tlv(0x64, ldap_tlv(0x04, 'uid=alice,ou=users,dc=example,dc=com') . $attrs);
                fwrite($conn, ldap_msg($id, $entry));
            }
            $done = ldap_tlv(0x65, ldap_int(0, 0x0A) . ldap_tlv(0x04, '') . ldap_tlv(0x04, ''));
            fwrite($conn, ldap_msg($id, $done));
        } elseif ($opTag === 0x42) { // UnbindRequest
            break;
        } else {
            fwrite($conn, ldap_bind_result($id, 2));
        }
    }
    @fclose($conn);
}
