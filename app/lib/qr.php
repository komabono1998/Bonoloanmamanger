<?php
/**
 * QR codes drawn on this server (byte mode, error correction level M, versions 1-20: up to 666 characters).
 * Used for the two-step sign-in setup: the secret key must never be sent to an outside QR service.
 */
final class Qr
{
    // per version 1-20 at level M
    private const ECC_PER_BLOCK = [1 => 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26];
    private const BLOCKS = [1 => 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16];

    /** An inline SVG picture of the code, black on white with the quiet border scanners need. '' when the text is too long. */
    public static function svg(string $text, int $pixels = 232, string $label = 'QR code'): string
    {
        $m = self::matrix($text);
        if ($m === null) return '';
        $n = count($m) + 8;   // four light modules on every side
        $path = '';
        foreach ($m as $y => $row) foreach ($row as $x => $dark) if ($dark) $path .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z';
        return '<svg class="qr" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $n . ' ' . $n . '" width="' . $pixels . '" height="' . $pixels . '" shape-rendering="crispEdges" role="img" aria-label="' . htmlspecialchars($label, ENT_QUOTES) . '">'
            . '<rect width="' . $n . '" height="' . $n . '" fill="#fff"/><path fill="#000" d="' . $path . '"/></svg>';
    }

    /** The modules as rows of booleans (true = dark), or null when the text does not fit. $mask 0-7 forces a mask (used by the tests). */
    public static function matrix(string $text, int $mask = -1): ?array
    {
        $len = strlen($text);
        for ($ver = 1; $ver <= 20; $ver++) {
            $capacity = (intdiv(self::rawModules($ver), 8) - self::ECC_PER_BLOCK[$ver] * self::BLOCKS[$ver]) * 8;
            if (4 + ($ver < 10 ? 8 : 16) + 8 * $len <= $capacity) break;
        }
        if ($ver > 20) return null;

        // the message: byte mode, length, the bytes, terminator, then padding
        $bits = '0100' . str_pad(decbin($len), $ver < 10 ? 8 : 16, '0', STR_PAD_LEFT);
        for ($i = 0; $i < $len; $i++) $bits .= str_pad(decbin(ord($text[$i])), 8, '0', STR_PAD_LEFT);
        $bits .= str_repeat('0', min(4, $capacity - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $data = array_map('bindec', str_split($bits, 8));
        for ($pad = 0xEC; count($data) < intdiv($capacity, 8); $pad ^= 0xEC ^ 0x11) $data[] = $pad;

        $code = self::interleave($data, $ver);
        $size = $ver * 4 + 17;
        $mod = array_fill(0, $size, array_fill(0, $size, false));
        $fixed = $mod;
        self::drawFixed($mod, $fixed, $ver, $size);

        // the codewords snake up and down in pairs of columns from the right
        $i = 0; $total = count($code) * 8;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) $right = 5;
            for ($v = 0; $v < $size; $v++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $y = (($right + 1) & 2) === 0 ? $size - 1 - $v : $v;
                    if (!$fixed[$y][$x] && $i < $total) { $mod[$y][$x] = (($code[$i >> 3] >> (7 - ($i & 7))) & 1) === 1; $i++; }
                }
            }
        }

        $best = null; $bestScore = PHP_INT_MAX;
        foreach ($mask >= 0 ? [$mask] : range(0, 7) as $k) {
            $try = $mod;
            for ($y = 0; $y < $size; $y++) for ($x = 0; $x < $size; $x++) if (!$fixed[$y][$x] && self::masked($k, $x, $y)) $try[$y][$x] = !$try[$y][$x];
            self::drawFormat($try, $k, $size);
            $score = $mask >= 0 ? 0 : self::penalty($try, $size);
            if ($score < $bestScore) { $best = $try; $bestScore = $score; }
        }
        return $best;
    }

    private static function rawModules(int $ver): int
    {
        $r = (16 * $ver + 128) * $ver + 64;
        if ($ver >= 2) { $a = intdiv($ver, 7) + 2; $r -= (25 * $a - 10) * $a - 55; }
        if ($ver >= 7) $r -= 36;
        return $r;
    }

    /** Multiplication in GF(256) with the QR polynomial. */
    private static function mul(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) { $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF; $z ^= (($y >> $i) & 1) * $x; }
        return $z;
    }

    /** Split into blocks, add Reed-Solomon error correction to each, and interleave them. */
    private static function interleave(array $data, int $ver): array
    {
        $blocks = self::BLOCKS[$ver]; $ecc = self::ECC_PER_BLOCK[$ver];
        $raw = intdiv(self::rawModules($ver), 8);
        $short = $blocks - $raw % $blocks;
        $shortLen = intdiv($raw, $blocks) - $ecc;   // data codewords in a short block

        $divisor = array_fill(0, $ecc, 0); $divisor[$ecc - 1] = 1; $root = 1;
        for ($i = 0; $i < $ecc; $i++) {
            for ($j = 0; $j < $ecc; $j++) { $divisor[$j] = self::mul($divisor[$j], $root); if ($j + 1 < $ecc) $divisor[$j] ^= $divisor[$j + 1]; }
            $root = self::mul($root, 2);
        }

        $dat = []; $err = []; $k = 0;
        for ($b = 0; $b < $blocks; $b++) {
            $d = array_slice($data, $k, $shortLen + ($b < $short ? 0 : 1)); $k += count($d);
            $rem = array_fill(0, $ecc, 0);
            foreach ($d as $byte) {
                $factor = $byte ^ array_shift($rem); $rem[] = 0;
                foreach ($divisor as $i => $c) $rem[$i] ^= self::mul($c, $factor);
            }
            $dat[] = $d; $err[] = $rem;
        }
        $out = [];
        for ($i = 0; $i <= $shortLen; $i++) foreach ($dat as $d) if (isset($d[$i])) $out[] = $d[$i];
        for ($i = 0; $i < $ecc; $i++) foreach ($err as $e) $out[] = $e[$i];
        return $out;
    }

    /** Finder, timing and alignment patterns, and the areas reserved for format and version information. */
    private static function drawFixed(array &$mod, array &$fixed, int $ver, int $size): void
    {
        $set = function (int $x, int $y, bool $dark) use (&$mod, &$fixed) { $mod[$y][$x] = $dark; $fixed[$y][$x] = true; };
        for ($i = 0; $i < $size; $i++) { $set(6, $i, $i % 2 === 0); $set($i, 6, $i % 2 === 0); }
        foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) for ($dx = -4; $dx <= 4; $dx++) {
                $x = $cx + $dx; $y = $cy + $dy; $d = max(abs($dx), abs($dy));
                if ($x >= 0 && $x < $size && $y >= 0 && $y < $size) $set($x, $y, $d !== 2 && $d !== 4);
            }
        }
        if ($ver >= 2) {
            $count = intdiv($ver, 7) + 2;
            $step = (int)ceil(($ver * 4 + 4) / ($count * 2 - 2)) * 2;
            $pos = [6];
            for ($p = $size - 7; count($pos) < $count; $p -= $step) array_splice($pos, 1, 0, [$p]);
            foreach ($pos as $i => $cy) foreach ($pos as $j => $cx) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $count - 1) || ($i === $count - 1 && $j === 0)) continue;
                for ($dy = -2; $dy <= 2; $dy++) for ($dx = -2; $dx <= 2; $dx++) $set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
            }
        }
        // reserve the format areas now; the real bits are written after masking
        for ($i = 0; $i <= 8; $i++) { if ($i !== 6) { $set(8, $i, false); $set($i, 8, false); } }
        for ($i = 0; $i < 8; $i++) { $set($size - 1 - $i, 8, false); $set(8, $size - 1 - $i, false); }
        if ($ver >= 7) {
            $rem = $ver;
            for ($i = 0; $i < 12; $i++) $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            $v = $ver << 12 | $rem;
            for ($i = 0; $i < 18; $i++) { $bit = (($v >> $i) & 1) === 1; $a = $size - 11 + $i % 3; $b = intdiv($i, 3); $set($a, $b, $bit); $set($b, $a, $bit); }
        }
    }

    private static function drawFormat(array &$mod, int $mask, int $size): void
    {
        $data = $mask;   // level M is 00
        $rem = $data;
        for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        $v = (($data << 10) | $rem) ^ 0x5412;
        $bit = fn(int $i) => (($v >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) $mod[$i][8] = $bit($i);
        $mod[7][8] = $bit(6); $mod[8][8] = $bit(7); $mod[8][7] = $bit(8);
        for ($i = 9; $i < 15; $i++) $mod[8][14 - $i] = $bit($i);
        for ($i = 0; $i < 8; $i++) $mod[8][$size - 1 - $i] = $bit($i);
        for ($i = 8; $i < 15; $i++) $mod[$size - 15 + $i][8] = $bit($i);
        $mod[$size - 8][8] = true;
    }

    private static function masked(int $mask, int $x, int $y): bool
    {
        return match ($mask) {
            0 => ($x + $y) % 2, 1 => $y % 2, 2 => $x % 3, 3 => ($x + $y) % 3, 4 => (intdiv($x, 3) + intdiv($y, 2)) % 2,
            5 => $x * $y % 2 + $x * $y % 3, 6 => ($x * $y % 2 + $x * $y % 3) % 2, default => (($x + $y) % 2 + $x * $y % 3) % 2,
        } === 0;
    }

    /** Lower is easier to scan: long runs, solid squares, look-alike finder patterns and an uneven balance are penalised. */
    private static function penalty(array $mod, int $size): int
    {
        $lines = [];
        for ($y = 0; $y < $size; $y++) { $r = ''; $c = ''; for ($x = 0; $x < $size; $x++) { $r .= $mod[$y][$x] ? '1' : '0'; $c .= $mod[$x][$y] ? '1' : '0'; } $lines[] = $r; $lines[] = $c; }
        $score = 0;
        foreach ($lines as $line) {
            preg_match_all('/0{5,}|1{5,}/', $line, $runs);
            foreach ($runs[0] as $run) $score += strlen($run) - 2;
            $score += 40 * (preg_match_all('/(?=10111010000|00001011101)/', $line));
        }
        $dark = 0;
        for ($y = 0; $y < $size; $y++) for ($x = 0; $x < $size; $x++) {
            if ($mod[$y][$x]) $dark++;
            if ($x < $size - 1 && $y < $size - 1 && $mod[$y][$x] === $mod[$y][$x + 1] && $mod[$y][$x] === $mod[$y + 1][$x] && $mod[$y][$x] === $mod[$y + 1][$x + 1]) $score += 3;
        }
        return $score + 10 * intdiv(abs($dark * 20 - $size * $size * 10), $size * $size);
    }
}
