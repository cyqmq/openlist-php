<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * Tiny dependency-free QR Code encoder (byte mode, ECC level L, versions 1-10,
 * fixed mask 0) used to render the 2FA provisioning QR as an SVG data URL.
 */
final class QrCode
{
    /** version => [ecPerBlock, [g1Blocks, g1DataCW, g2Blocks, g2DataCW]] (ECC level L) */
    private const SPEC = [
        1 => [7, [1, 19, 0, 0]],
        2 => [10, [1, 34, 0, 0]],
        3 => [15, [1, 55, 0, 0]],
        4 => [20, [1, 80, 0, 0]],
        5 => [26, [1, 108, 0, 0]],
        6 => [18, [2, 68, 0, 0]],
        7 => [20, [2, 78, 0, 0]],
        8 => [24, [2, 97, 0, 0]],
        9 => [30, [2, 116, 0, 0]],
        10 => [18, [2, 68, 2, 69]],
    ];

    private const ALIGN = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30],
        6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    private const REMAINDER = [1 => 0, 2 => 7, 3 => 7, 4 => 7, 5 => 7, 6 => 7, 7 => 0, 8 => 0, 9 => 0, 10 => 0];

    public static function svgDataUrl(string $text, int $scale = 4, int $border = 4): string
    {
        $matrix = self::matrix($text);
        $n = count($matrix);
        $dim = $n + 2 * $border;
        $rects = '';
        for ($r = 0; $r < $n; $r++) {
            $c = 0;
            while ($c < $n) {
                if ($matrix[$r][$c] === 1) {
                    $start = $c;
                    while ($c < $n && $matrix[$r][$c] === 1) {
                        $c++;
                    }
                    $len = $c - $start;
                    $rects .= 'M' . ($start + $border) . ' ' . ($r + $border) . 'h' . $len . 'v1h-' . $len . 'z';
                } else {
                    $c++;
                }
            }
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $dim . ' ' . $dim . '" shape-rendering="crispEdges">'
            . '<rect width="100%" height="100%" fill="#fff"/><path d="' . $rects . '" fill="#000"/></svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /** @return array<int,array<int,int>> square module matrix (1 = dark) */
    public static function matrix(string $text): array
    {
        $len = strlen($text);
        $version = null;
        foreach (self::SPEC as $v => [$ecLen, $groups]) {
            [$g1c, $g1d, $g2c, $g2d] = $groups;
            $dataCW = $g1c * $g1d + $g2c * $g2d;
            $needed = 4 + ($v <= 9 ? 8 : 16) + $len * 8;
            if ($needed <= $dataCW * 8) {
                $version = $v;
                break;
            }
        }
        if ($version === null) {
            throw new \RuntimeException('QR payload too long');
        }
        [$ecLen, $groups] = self::SPEC[$version];
        [$g1c, $g1d, $g2c, $g2d] = $groups;
        $dataCW = $g1c * $g1d + $g2c * $g2d;

        // --- bit stream -------------------------------------------------
        $bits = '0100' . str_pad(decbin($len), $version <= 9 ? 8 : 16, '0', STR_PAD_LEFT);
        for ($i = 0; $i < $len; $i++) {
            $bits .= str_pad(decbin(ord($text[$i])), 8, '0', STR_PAD_LEFT);
        }
        $capacityBits = $dataCW * 8;
        $bits .= str_repeat('0', min(4, $capacityBits - strlen($bits)));
        if (strlen($bits) % 8 !== 0) {
            $bits .= str_repeat('0', 8 - strlen($bits) % 8);
        }
        $data = [];
        foreach (str_split($bits, 8) as $chunk) {
            $data[] = bindec($chunk);
        }
        $pad = [0xEC, 0x11];
        $pi = 0;
        while (count($data) < $dataCW) {
            $data[] = $pad[$pi % 2];
            $pi++;
        }

        // --- error correction + interleaving ----------------------------
        $dataBlocks = [];
        $eccBlocks = [];
        $offset = 0;
        for ($b = 0; $b < $g1c; $b++) {
            $block = array_slice($data, $offset, $g1d);
            $offset += $g1d;
            $dataBlocks[] = $block;
            $eccBlocks[] = self::rsEcc($block, $ecLen);
        }
        for ($b = 0; $b < $g2c; $b++) {
            $block = array_slice($data, $offset, $g2d);
            $offset += $g2d;
            $dataBlocks[] = $block;
            $eccBlocks[] = self::rsEcc($block, $ecLen);
        }
        $codewords = [];
        $maxData = max(array_map('count', $dataBlocks));
        for ($i = 0; $i < $maxData; $i++) {
            foreach ($dataBlocks as $block) {
                if (isset($block[$i])) {
                    $codewords[] = $block[$i];
                }
            }
        }
        for ($i = 0; $i < $ecLen; $i++) {
            foreach ($eccBlocks as $block) {
                $codewords[] = $block[$i];
            }
        }

        // --- matrix: function patterns ----------------------------------
        $n = 17 + 4 * $version;
        $m = array_fill(0, $n, array_fill(0, $n, 0));
        $func = array_fill(0, $n, array_fill(0, $n, false));
        $setFunc = static function (int $r, int $c, int $v) use (&$m, &$func): void {
            if ($r >= 0 && $c >= 0 && $r < count($m) && $c < count($m)) {
                $m[$r][$c] = $v;
                $func[$r][$c] = true;
            }
        };
        // finder patterns + separators
        foreach ([[0, 0], [0, $n - 7], [$n - 7, 0]] as [$fr, $fc]) {
            for ($dr = -1; $dr <= 7; $dr++) {
                for ($dc = -1; $dc <= 7; $dc++) {
                    $r = $fr + $dr;
                    $c = $fc + $dc;
                    if ($r < 0 || $c < 0 || $r >= $n || $c >= $n) {
                        continue;
                    }
                    $dark = ($dr >= 0 && $dr <= 6 && $dc >= 0 && $dc <= 6)
                        && ($dr === 0 || $dr === 6 || $dc === 0 || $dc === 6 || ($dr >= 2 && $dr <= 4 && $dc >= 2 && $dc <= 4));
                    $setFunc($r, $c, $dark ? 1 : 0);
                }
            }
        }
        // timing patterns
        for ($i = 0; $i < $n; $i++) {
            if (!$func[6][$i]) {
                $setFunc(6, $i, $i % 2 === 0 ? 1 : 0);
            }
            if (!$func[$i][6]) {
                $setFunc($i, 6, $i % 2 === 0 ? 1 : 0);
            }
        }
        // alignment patterns
        $pos = self::ALIGN[$version];
        $last = count($pos) - 1;
        foreach ($pos as $i => $ar) {
            foreach ($pos as $j => $ac) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;
                }
                for ($dr = -2; $dr <= 2; $dr++) {
                    for ($dc = -2; $dc <= 2; $dc++) {
                        $dark = max(abs($dr), abs($dc)) !== 1;
                        $setFunc($ar + $dr, $ac + $dc, $dark ? 1 : 0);
                    }
                }
            }
        }
        // reserve format info areas (values written later)
        for ($i = 0; $i <= 8; $i++) {
            if (!$func[8][$i]) {
                $setFunc(8, $i, 0);
            }
            if (!$func[$i][8]) {
                $setFunc($i, 8, 0);
            }
        }
        for ($i = 0; $i < 8; $i++) {
            $setFunc(8, $n - 1 - $i, 0);
        }
        for ($i = 0; $i < 7; $i++) {
            $setFunc($n - 7 + $i, 8, 0);
        }
        $setFunc($n - 8, 8, 1); // dark module
        // reserve version info (v >= 7)
        if ($version >= 7) {
            for ($i = 0; $i < 18; $i++) {
                $a = $n - 11 + $i % 3;
                $b = intdiv($i, 3);
                $setFunc($b, $a, 0);
                $setFunc($a, $b, 0);
            }
        }

        // --- data + ECC modules (zigzag, mask 0) ------------------------
        $totalBits = count($codewords) * 8 + self::REMAINDER[$version];
        $bitIndex = 0;
        $up = true;
        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($step = 0; $step < $n; $step++) {
                $r = $up ? $n - 1 - $step : $step;
                for ($k = 0; $k < 2; $k++) {
                    $c = $right - $k;
                    if ($func[$r][$c]) {
                        continue;
                    }
                    $bit = 0;
                    if ($bitIndex < $totalBits) {
                        $byte = $codewords[$bitIndex >> 3] ?? 0;
                        $bit = ($byte >> (7 - ($bitIndex & 7))) & 1;
                    }
                    if (($r + $c) % 2 === 0) {
                        $bit ^= 1;
                    }
                    $m[$r][$c] = $bit;
                    $func[$r][$c] = true;
                    $bitIndex++;
                }
            }
            $up = !$up;
        }

        // --- format bits (ECC L = 01, mask 000) -------------------------
        $format = self::formatBits(1, 0);
        $getBit = static fn (int $v, int $i): int => (($v >> $i) & 1) === 1 ? 1 : 0;
        for ($i = 0; $i <= 5; $i++) {
            $m[$i][8] = $getBit($format, $i);
        }
        $m[7][8] = $getBit($format, 6);
        $m[8][8] = $getBit($format, 7);
        $m[8][7] = $getBit($format, 8);
        for ($i = 9; $i < 15; $i++) {
            $m[8][14 - $i] = $getBit($format, $i);
        }
        for ($i = 0; $i < 8; $i++) {
            $m[8][$n - 1 - $i] = $getBit($format, $i);
        }
        for ($i = 8; $i < 15; $i++) {
            $m[$n - 15 + $i][8] = $getBit($format, $i);
        }
        $m[$n - 8][8] = 1;

        // --- version bits (v >= 7) --------------------------------------
        if ($version >= 7) {
            $vbits = self::bch($version, 0x1F25, 12);
            for ($i = 0; $i < 18; $i++) {
                $bit = $getBit($vbits, $i);
                $a = $n - 11 + $i % 3;
                $b = intdiv($i, 3);
                $m[$b][$a] = $bit;
                $m[$a][$b] = $bit;
            }
        }
        return $m;
    }

    private static function formatBits(int $ecBits, int $mask): int
    {
        $data = (($ecBits & 3) << 3) | ($mask & 7);
        return self::bch($data, 0x537, 10) ^ 0x5412;
    }

    private static function bch(int $data, int $poly, int $bits): int
    {
        $value = $data << $bits;
        $polyDeg = self::bitLength($poly) - 1;
        while (self::bitLength($value) - 1 >= $polyDeg) {
            $value ^= $poly << ((self::bitLength($value) - 1) - $polyDeg);
        }
        return ($data << $bits) | $value;
    }

    private static function bitLength(int $x): int
    {
        $len = 0;
        while ($x > 0) {
            $len++;
            $x >>= 1;
        }
        return $len;
    }

    // --- Reed-Solomon over GF(256) with primitive polynomial 0x11D -----

    private static function gfMul(int $a, int $b): int
    {
        $p = 0;
        for ($i = 0; $i < 8; $i++) {
            if (($b & 1) !== 0) {
                $p ^= $a;
            }
            $hi = $a & 0x80;
            $a = ($a << 1) & 0xFF;
            if ($hi !== 0) {
                $a ^= 0x1D;
            }
            $b >>= 1;
        }
        return $p;
    }

    /** @param array<int,int> $data @return array<int,int> */
    private static function rsEcc(array $data, int $ecLen): array
    {
        static $generators = [];
        if (!isset($generators[$ecLen])) {
            $g = [1];
            for ($i = 0; $i < $ecLen; $i++) {
                $factor = 1;
                for ($j = 0; $j < $i; $j++) {
                    $factor = self::gfMul($factor, 2);
                }
                $next = array_fill(0, count($g) + 1, 0);
                foreach ($g as $idx => $coef) {
                    $next[$idx] ^= $coef;
                    $next[$idx + 1] ^= self::gfMul($coef, $factor);
                }
                $g = $next;
            }
            $generators[$ecLen] = $g;
        }
        $gen = $generators[$ecLen];
        $msg = array_merge($data, array_fill(0, $ecLen, 0));
        $dLen = count($data);
        $gLen = count($gen);
        for ($i = 0; $i < $dLen; $i++) {
            $coef = $msg[$i];
            if ($coef !== 0) {
                for ($j = 0; $j < $gLen; $j++) {
                    $msg[$i + $j] ^= self::gfMul($gen[$j], $coef);
                }
            }
        }
        return array_slice($msg, $dLen);
    }
}
