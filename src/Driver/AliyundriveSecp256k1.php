<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * Minimal secp256k1 ECDSA helper for the deprecated Aliyundrive driver.
 *
 * Uses bcmath (bundled with the runtime) and produces the compact 65-byte
 * R || S || V signature expected by Aliyun's legacy desktop API (RecID + LowerS).
 */
final class AliyundriveSecp256k1
{
    private const P = 'FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEFFFFFC2F';
    private const N = 'FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEBAAEDCE6AF48A03BBFD25E8CD0364141';
    private const GX = '79BE667EF9DCBBAC55A06295CE870B07029BFCDB2DCE28D959F2815B16F81798';
    private const GY = '483ADA7726A3C4655DA4FBFC0E1108A8FD17B448A68554199C47D08FFB10D4B8';

    private static function p(): string
    {
        static $v = null;
        return $v ??= self::fromHex(self::P);
    }

    private static function n(): string
    {
        static $v = null;
        return $v ??= self::fromHex(self::N);
    }

    private static function requireBc(): void
    {
        if (!function_exists('bcmul')) {
            throw new \RuntimeException('bcmath PHP extension is required for secp256k1 signing');
        }
    }

    private static function mod(string $x, string $m): string
    {
        $r = bcmod($x, $m, 0);
        if (str_starts_with($r, '-')) {
            $r = bcadd($r, $m, 0);
        }
        return $r;
    }

    private static function add(string $a, string $b): string
    {
        return self::mod(bcadd($a, $b, 0), self::p());
    }

    private static function sub(string $a, string $b): string
    {
        return self::mod(bcsub($a, $b, 0), self::p());
    }

    private static function mul(string $a, string $b): string
    {
        return self::mod(bcmul($a, $b, 0), self::p());
    }

    private static function fromHex(string $hex): string
    {
        $hex = ltrim($hex, " \t\r\n");
        if (str_starts_with($hex, '0x') || str_starts_with($hex, '0X')) {
            $hex = substr($hex, 2);
        }
        $dec = '0';
        $len = strlen($hex);
        for ($i = 0; $i < $len; $i++) {
            $dec = bcadd(bcmul($dec, '16', 0), (string) hexdec($hex[$i]), 0);
        }
        return $dec;
    }

    private static function toHex(string $dec): string
    {
        if (str_starts_with($dec, '-')) {
            throw new \InvalidArgumentException('negative value');
        }
        $dec = ltrim($dec, '0');
        if ($dec === '') {
            return '0';
        }
        $out = '';
        while ($dec !== '0') {
            $rem = (int) bcmod($dec, '16', 0);
            $out = dechex($rem) . $out;
            $dec = bcdiv($dec, '16', 0);
        }
        return $out;
    }

    private static function pad32(string $hex): string
    {
        return str_pad($hex, 64, '0', STR_PAD_LEFT);
    }

    private static function modInv(string $a, string $m): string
    {
        $a = self::mod($a, $m);
        if ($a === '0') {
            throw new \RuntimeException('inverse of zero');
        }
        $t = '0';
        $newT = '1';
        $r = $m;
        $newR = $a;
        while ($newR !== '0') {
            $q = bcdiv($r, $newR, 0);
            [$t, $newT] = [$newT, bcsub($t, bcmul($q, $newT, 0), 0)];
            [$r, $newR] = [$newR, bcsub($r, bcmul($q, $newR, 0), 0)];
        }
        if ($r !== '1') {
            throw new \RuntimeException('not invertible');
        }
        return self::mod($t, $m);
    }

    /**
     * Jacobian point representation [X, Y, Z]; Z === '0' is infinity.
     *
     * @param array{0:string,1:string,2:string} $p
     * @return array{0:string,1:string,2:string}
     */
    private static function pointDouble(array $p): array
    {
        [$x, $y, $z] = $p;
        if ($z === '0' || $y === '0') {
            return ['0', '1', '0'];
        }
        $y2 = self::mul($y, $y);
        $s = self::mul(self::mul('4', $x), $y2);
        $m = self::mul('3', self::mul($x, $x));
        $x3 = self::sub(self::mul($m, $m), self::add($s, $s));
        $y4 = self::mul($y2, $y2);
        $y3 = self::sub(self::mul($m, self::sub($s, $x3)), self::mul('8', $y4));
        $z3 = self::mul(self::mul('2', $y), $z);
        return [$x3, $y3, $z3];
    }

    /**
     * @param array{0:string,1:string,2:string} $p
     * @param array{0:string,1:string,2:string} $q
     * @return array{0:string,1:string,2:string}
     */
    private static function pointAdd(array $p, array $q): array
    {
        if ($p[2] === '0') {
            return $q;
        }
        if ($q[2] === '0') {
            return $p;
        }
        [$x1, $y1, $z1] = $p;
        [$x2, $y2, $z2] = $q;
        $z1z1 = self::mul($z1, $z1);
        $z2z2 = self::mul($z2, $z2);
        $u1 = self::mul($x1, $z2z2);
        $u2 = self::mul($x2, $z1z1);
        $s1 = self::mul(self::mul($y1, $z2), $z2z2);
        $s2 = self::mul(self::mul($y2, $z1), $z1z1);
        if ($u1 === $u2) {
            if ($s1 === $s2) {
                return self::pointDouble($p);
            }
            return ['0', '1', '0'];
        }
        $h = self::sub($u2, $u1);
        $r = self::sub($s2, $s1);
        $hh = self::mul($h, $h);
        $hhh = self::mul($h, $hh);
        $v = self::mul($u1, $hh);
        $x3 = self::sub(self::sub(self::mul($r, $r), $hhh), self::add($v, $v));
        $y3 = self::sub(self::mul($r, self::sub($v, $x3)), self::mul($s1, $hhh));
        $z3 = self::mul(self::mul($z1, $z2), $h);
        return [$x3, $y3, $z3];
    }

    /**
     * @return array{0:string,1:string,2:string}
     */
    private static function scalarMult(string $scalarDec, array $point): array
    {
        $scalarHex = self::toHex(self::mod($scalarDec, self::n()));
        $result = ['0', '1', '0'];
        $base = $point;
        $bits = '';
        $len = strlen($scalarHex);
        for ($i = 0; $i < $len; $i++) {
            $bits .= str_pad(base_convert($scalarHex[$i], 16, 2), 4, '0', STR_PAD_LEFT);
        }
        $bits = ltrim($bits, '0');
        $n = strlen($bits);
        for ($i = 0; $i < $n; $i++) {
            $result = self::pointDouble($result);
            if ($bits[$i] === '1') {
                $result = self::pointAdd($result, $base);
            }
        }
        return $result;
    }

    /**
     * @param array{0:string,1:string,2:string} $p
     * @return array{0:string,1:string}
     */
    private static function toAffine(array $p): array
    {
        [$x, $y, $z] = $p;
        if ($z === '0') {
            throw new \RuntimeException('point at infinity');
        }
        $zinv = self::modInv($z, self::p());
        $zinv2 = self::mul($zinv, $zinv);
        $ax = self::mul($x, $zinv2);
        $ay = self::mul($y, self::mul($zinv2, $zinv));
        return [$ax, $ay];
    }

    /**
     * @return array{0:string,1:string}
     */
    private static function generator(): array
    {
        return [self::fromHex(self::GX), self::fromHex(self::GY)];
    }

    public static function publicKeyHex(string $privateKeyHex): string
    {
        self::requireBc();
        $d = self::mod(self::fromHex($privateKeyHex), self::n());
        if ($d === '0') {
            throw new \RuntimeException('invalid private key');
        }
        $g = self::generator();
        [$x, $y] = self::toAffine(self::scalarMult($d, [$g[0], $g[1], '1']));
        return self::pad32(self::toHex($x)) . self::pad32(self::toHex($y));
    }

    /**
     * Sign a 32-byte digest. Returns 65 raw bytes: R(32) || S(32) || V(1).
     */
    public static function sign(string $hash32, string $privateKeyHex): string
    {
        self::requireBc();
        if (strlen($hash32) !== 32) {
            throw new \InvalidArgumentException('hash must be 32 bytes');
        }
        $n = self::n();
        $halfN = bcdiv($n, '2', 0);
        $d = self::mod(self::fromHex($privateKeyHex), $n);
        if ($d === '0') {
            throw new \RuntimeException('invalid private key');
        }
        $z = self::mod(self::fromHex(bin2hex($hash32)), $n);
        $g = self::generator();
        $gPoint = [$g[0], $g[1], '1'];
        $nMinus1 = bcsub($n, '1', 0);
        for ($attempt = 0; $attempt < 256; $attempt++) {
            $k = bcadd(bcmod(self::fromHex(bin2hex(random_bytes(32))), $nMinus1, 0), '1', 0);
            [$rx, $ry] = self::toAffine(self::scalarMult($k, $gPoint));
            $r = self::mod($rx, $n);
            if ($r === '0') {
                continue;
            }
            $s = self::mod(bcmul(self::modInv($k, $n), bcadd($z, bcmul($r, $d, 0), 0), 0), $n);
            if ($s === '0') {
                continue;
            }
            $recId = (self::mod($ry, '2') === '0' ? 0 : 1) | (bccomp($rx, $n, 0) >= 0 ? 2 : 0);
            if (bccomp($s, $halfN, 0) > 0) {
                $s = bcsub($n, $s, 0);
                $recId ^= 1;
            }
            $rHex = self::pad32(self::toHex($r));
            $sHex = self::pad32(self::toHex($s));
            return hex2bin($rHex . $sHex . sprintf('%02x', $recId));
        }
        throw new \RuntimeException('failed to sign hash');
    }
}
