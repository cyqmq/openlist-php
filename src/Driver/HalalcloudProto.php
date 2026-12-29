<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * Minimal protobuf wire-format encoder/decoder for HalalCloud's gRPC API.
 */
final class HalalcloudProto
{
    public static function varint(int $v): string
    {
        if ($v < 0) {
            // int64 two's complement encoding.
            $out = '';
            for ($i = 0; $i < 10; $i++) {
                $byte = $v & 0x7f;
                $v = $v >> 7;
                if ($i < 9) {
                    $byte |= 0x80;
                }
                $out .= chr($byte);
            }
            return $out;
        }
        $out = '';
        while ($v > 0x7f) {
            $out .= chr(($v & 0x7f) | 0x80);
            $v = intdiv($v, 128);
        }
        $out .= chr($v);
        return $out;
    }

    public static function tag(int $field, int $wire): string
    {
        return self::varint(($field << 3) | $wire);
    }

    /** Length-delimited string/bytes field. */
    public static function str(int $field, string $value): string
    {
        if ($value === '') {
            return '';
        }
        return self::tag($field, 2) . self::varint(strlen($value)) . $value;
    }

    /** Raw bytes field (always emitted when $force is true, otherwise skips empty). */
    public static function bytes(int $field, string $value, bool $force = false): string
    {
        if ($value === '' && !$force) {
            return '';
        }
        return self::tag($field, 2) . self::varint(strlen($value)) . $value;
    }

    /** Length-delimited embedded message. */
    public static function msg(int $field, string $message, bool $force = false): string
    {
        if ($message === '' && !$force) {
            return '';
        }
        return self::tag($field, 2) . self::varint(strlen($message)) . $message;
    }

    /** Varint integer field. */
    public static function int(int $field, int $value): string
    {
        if ($value === 0) {
            return '';
        }
        return self::tag($field, 0) . self::varint($value);
    }

    /** Varint bool field. */
    public static function bool(int $field, bool $value): string
    {
        if (!$value) {
            return '';
        }
        return self::tag($field, 0) . "\x01";
    }

    /**
     * @return array<int,array{field:int,wire:int,value:int|string}>
     */
    public static function parse(string $data): array
    {
        $fields = [];
        $offset = 0;
        $len = strlen($data);
        while ($offset < $len) {
            [$key, $offset] = self::readVarint($data, $offset);
            $field = $key >> 3;
            $wire = $key & 0x07;
            if ($field === 0) {
                break;
            }
            if ($wire === 0) {
                [$value, $offset] = self::readVarint($data, $offset);
                $fields[] = ['field' => $field, 'wire' => 0, 'value' => $value];
            } elseif ($wire === 1) {
                $value = substr($data, $offset, 8);
                $offset += 8;
                $fields[] = ['field' => $field, 'wire' => 1, 'value' => $value];
            } elseif ($wire === 2) {
                [$size, $offset] = self::readVarint($data, $offset);
                $value = substr($data, $offset, $size);
                $offset += $size;
                $fields[] = ['field' => $field, 'wire' => 2, 'value' => $value];
            } elseif ($wire === 5) {
                $value = substr($data, $offset, 4);
                $offset += 4;
                $fields[] = ['field' => $field, 'wire' => 5, 'value' => $value];
            } else {
                throw new \RuntimeException('unsupported protobuf wire type: ' . $wire);
            }
        }
        return $fields;
    }

    /** @return array{0:int,1:int} */
    private static function readVarint(string $data, int $offset): array
    {
        $result = 0;
        $shift = 0;
        $len = strlen($data);
        while ($offset < $len) {
            $b = ord($data[$offset]);
            $offset++;
            $result |= ($b & 0x7f) << $shift;
            if (($b & 0x80) === 0) {
                return [$result, $offset];
            }
            $shift += 7;
            if ($shift > 70) {
                throw new \RuntimeException('invalid protobuf varint');
            }
        }
        throw new \RuntimeException('truncated protobuf varint');
    }

    /**
     * @param array<int,array{field:int,wire:int,value:int|string}> $fields
     */
    public static function firstString(array $fields, int $num): string
    {
        foreach ($fields as $f) {
            if ($f['field'] === $num && $f['wire'] === 2 && is_string($f['value'])) {
                return $f['value'];
            }
        }
        return '';
    }

    /**
     * @param array<int,array{field:int,wire:int,value:int|string}> $fields
     */
    public static function firstInt(array $fields, int $num): int
    {
        foreach ($fields as $f) {
            if ($f['field'] === $num && $f['wire'] === 0 && is_int($f['value'])) {
                return $f['value'];
            }
        }
        return 0;
    }

    /**
     * @param array<int,array{field:int,wire:int,value:int|string}> $fields
     */
    public static function firstBool(array $fields, int $num): bool
    {
        return self::firstInt($fields, $num) !== 0;
    }

    /**
     * @param array<int,array{field:int,wire:int,value:int|string}> $fields
     */
    public static function firstMessage(array $fields, int $num): ?string
    {
        foreach ($fields as $f) {
            if ($f['field'] === $num && $f['wire'] === 2 && is_string($f['value'])) {
                return $f['value'];
            }
        }
        return null;
    }

    /**
     * @param array<int,array{field:int,wire:int,value:int|string}> $fields
     * @return array<int,string>
     */
    public static function allMessages(array $fields, int $num): array
    {
        $out = [];
        foreach ($fields as $f) {
            if ($f['field'] === $num && $f['wire'] === 2 && is_string($f['value'])) {
                $out[] = $f['value'];
            }
        }
        return $out;
    }

    /**
     * @param array<int,array{field:int,wire:int,value:int|string}> $fields
     * @return array<int,string>
     */
    public static function allStrings(array $fields, int $num): array
    {
        return self::allMessages($fields, $num);
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
