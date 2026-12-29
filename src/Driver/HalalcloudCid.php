<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * CID v0/v1 helpers (base32/base58 multibase, sha2 multihash) used by the
 * HalalCloud drivers for block naming and slice verification.
 */
final class HalalcloudCid
{
    private const BASE32_LOWER = 'abcdefghijklmnopqrstuvwxyz234567';
    private const BASE58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    public static function base32EncodeLower(string $data): string
    {
        $out = '';
        $buffer = 0;
        $bits = 0;
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $buffer = ($buffer << 8) | ord($data[$i]);
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $out .= self::BASE32_LOWER[($buffer >> $bits) & 0x1f];
            }
        }
        if ($bits > 0) {
            $out .= self::BASE32_LOWER[($buffer << (5 - $bits)) & 0x1f];
        }
        return $out;
    }

    public static function base32Decode(string $str): string
    {
        $str = strtolower(rtrim($str, '='));
        $map = [];
        for ($i = 0; $i < 32; $i++) {
            $map[self::BASE32_LOWER[$i]] = $i;
        }
        $out = '';
        $buffer = 0;
        $bits = 0;
        $len = strlen($str);
        for ($i = 0; $i < $len; $i++) {
            $c = $str[$i];
            if (!isset($map[$c])) {
                throw new \RuntimeException('invalid base32 character');
            }
            $buffer = ($buffer << 5) | $map[$c];
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buffer >> $bits) & 0xff);
            }
        }
        return $out;
    }

    public static function base58Decode(string $str): string
    {
        $bytes = [];
        $len = strlen($str);
        for ($i = 0; $i < $len; $i++) {
            $pos = strpos(self::BASE58, $str[$i]);
            if ($pos === false) {
                throw new \RuntimeException('invalid base58 character');
            }
            $carry = $pos;
            for ($j = count($bytes) - 1; $j >= 0; $j--) {
                $carry += $bytes[$j] * 58;
                $bytes[$j] = $carry & 0xff;
                $carry >>= 8;
            }
            while ($carry > 0) {
                array_unshift($bytes, $carry & 0xff);
                $carry >>= 8;
            }
        }
        foreach (str_split($str) as $ch) {
            if ($ch !== '1') {
                break;
            }
            array_unshift($bytes, 0);
        }
        return $bytes === [] ? '' : pack('C*', ...$bytes);
    }

    private static function decodeVarint(string $data, int &$offset): int
    {
        $result = 0;
        $shift = 0;
        $len = strlen($data);
        while ($offset < $len) {
            $b = ord($data[$offset]);
            $offset++;
            $result |= ($b & 0x7f) << $shift;
            if (($b & 0x80) === 0) {
                return $result;
            }
            $shift += 7;
            if ($shift > 70) {
                throw new \RuntimeException('invalid varint');
            }
        }
        throw new \RuntimeException('truncated varint');
    }

    private static function hashDigest(int $mhType, string $data): string
    {
        switch ($mhType) {
            case 0x12:
                return hash('sha256', $data, true);
            case 0x13:
                return hash('sha512', $data, true);
            case 0x11:
                return sha1($data, true);
            case 0x00:
                return $data;
            default:
                throw new \RuntimeException('unsupported multihash type: 0x' . dechex($mhType));
        }
    }

    /**
     * Decode a CID string into its binary components.
     *
     * @return array{version:int,codec:int,mhType:int,mhLen:int,digest:string,binary:string}
     */
    public static function decode(string $cid): array
    {
        $cid = trim($cid);
        if ($cid === '') {
            throw new \RuntimeException('empty cid');
        }
        if (str_starts_with($cid, 'Qm')) {
            $binary = self::base58Decode($cid);
            $version = 0;
            $codec = 0x70;
            $offset = 0;
            $mhType = self::decodeVarint($binary, $offset);
            $mhLen = self::decodeVarint($binary, $offset);
            $digest = substr($binary, $offset);
            return ['version' => $version, 'codec' => $codec, 'mhType' => $mhType, 'mhLen' => $mhLen, 'digest' => $digest, 'binary' => $binary];
        }
        $prefix = $cid[0];
        $rest = substr($cid, 1);
        if ($prefix === 'b' || $prefix === 'B') {
            $binary = self::base32Decode($rest);
        } elseif ($prefix === 'z') {
            $binary = self::base58Decode($rest);
        } else {
            throw new \RuntimeException('unsupported cid multibase: ' . $prefix);
        }
        $offset = 0;
        $version = self::decodeVarint($binary, $offset);
        $codec = self::decodeVarint($binary, $offset);
        $mhType = self::decodeVarint($binary, $offset);
        $mhLen = self::decodeVarint($binary, $offset);
        $digest = substr($binary, $offset);
        return ['version' => $version, 'codec' => $codec, 'mhType' => $mhType, 'mhLen' => $mhLen, 'digest' => $digest, 'binary' => $binary];
    }

    public static function verify(string $cid, string $body): bool
    {
        $decoded = self::decode($cid);
        $full = self::hashDigest($decoded['mhType'], $body);
        $digest = $full;
        if ($decoded['mhLen'] >= 0 && $decoded['mhLen'] <= strlen($full)) {
            $digest = substr($full, 0, $decoded['mhLen']);
        }
        $mh = HalalcloudProto::varint($decoded['mhType']) . HalalcloudProto::varint(strlen($digest)) . $digest;
        if ($decoded['version'] === 0) {
            $computed = $mh;
        } else {
            $computed = HalalcloudProto::varint($decoded['version']) . HalalcloudProto::varint($decoded['codec']) . $mh;
        }
        return hash_equals($decoded['binary'], $computed);
    }

    /** Build a CIDv1 string using the given codec and multihash type. */
    public static function makeV1(int $codec, int $mhType, string $data): string
    {
        $digest = self::hashDigest($mhType, $data);
        $binary = HalalcloudProto::varint(1)
            . HalalcloudProto::varint($codec)
            . HalalcloudProto::varint($mhType)
            . HalalcloudProto::varint(strlen($digest))
            . $digest;
        return 'b' . self::base32EncodeLower($binary);
    }
}
