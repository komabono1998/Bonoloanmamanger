<?php
/** Small inline-SVG charts for the dashboard: grouped bars, lines, horizontal bars and a ring. No scripts, so they work under the page's content policy and print cleanly. */
final class Charts
{
    public const COLORS = ['var(--brand)', '#2d7ff0', '#8bd03a', '#9b27d6', '#ff5b4d', '#e6a100', '#14a8a0', '#7a6cf2'];

    public static function color(int $i): string { return self::COLORS[$i % count(self::COLORS)]; }

    /** Is this a phone? (the page tells us its width in a cookie; the browser name is the fallback for the very first visit) */
    public static function narrow(): bool
    {
        static $n = null;
        if ($n === null) $n = (isset($_COOKIE['vw']) && (int)$_COOKIE['vw'] > 0 && (int)$_COOKIE['vw'] < 800) || (!isset($_COOKIE['vw']) && preg_match('/Mobi|Android|iPhone|iPad/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? '')) === 1);
        return $n;
    }

    /** 1,250,000 -> 1.3M, 45,000 -> 45K */
    public static function short(float $v): string
    {
        $a = abs($v); $s = $v < 0 ? '−' : '';
        if ($a >= 1e9) return $s . rtrim(rtrim(number_format($a / 1e9, 1), '0'), '.') . 'B';
        if ($a >= 1e6) return $s . rtrim(rtrim(number_format($a / 1e6, 1), '0'), '.') . 'M';
        if ($a >= 1e3) return $s . rtrim(rtrim(number_format($a / 1e3, 1), '0'), '.') . 'K';
        return $s . (string)(int)round($a);
    }

    private static function niceMax(float $max): float
    {
        if ($max <= 0) return 1;
        $p = pow(10, floor(log10($max)));
        foreach ([1, 2, 2.5, 5, 10] as $m) if ($m * $p >= $max) return $m * $p;
        return 10 * $p;
    }

    private static function legend(array $series): string
    {
        if (count($series) < 2) return '';
        $o = '<div class="chart-legend">';
        foreach ($series as $i => $s) $o .= '<span><i style="background:' . e($s['color'] ?? self::color($i)) . '"></i> ' . e($s['name']) . '</span>';
        return $o . '</div>';
    }

    private static function empty(string $msg): string { return '<p class="muted chart-empty">' . e($msg) . '</p>'; }

    /** Grouped vertical bars: one group per label, one bar per series. */
    public static function bars(array $labels, array $series, array $o = []): string
    {
        $all = []; foreach ($series as $s) foreach ($s['values'] as $v) $all[] = (float)$v;
        if (!$all || max($all) <= 0) return self::empty($o['empty'] ?? 'Nothing to show for this period yet.');
        $nw = self::narrow(); $W = $nw ? 360 : 640; $H = $nw ? 250 : 230; $L = $nw ? 42 : 46; $R = 8; $T = 10; $B = 26;
        $max = self::niceMax(max($all)); $n = count($labels); $k = count($series);
        $every = max(1, (int)ceil($n / ($nw ? 6 : 12)));   // on a phone, name every second or third month so the labels stay readable
        $gw = ($W - $L - $R) / max(1, $n); $bw = max(3, min(26, ($gw * 0.72) / $k));
        $svg = '<svg class="chart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . e($o['label'] ?? 'Bar chart') . '">';
        for ($g = 0; $g <= 4; $g++) {
            $y = $T + ($H - $T - $B) * (1 - $g / 4);
            $svg .= '<line class="gl" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . round($y, 1) . '" y2="' . round($y, 1) . '"/><text x="' . ($L - 6) . '" y="' . round($y + 4, 1) . '" text-anchor="end">' . self::short($max * $g / 4) . '</text>';
        }
        foreach ($labels as $i => $lab) {
            $x0 = $L + $gw * $i + ($gw - $bw * $k) / 2;
            foreach ($series as $j => $s) {
                $v = (float)($s['values'][$i] ?? 0);
                $h = ($H - $T - $B) * min(1, $v / $max);
                $x = $x0 + $bw * $j; $y = $H - $B - $h;
                $svg .= '<rect x="' . round($x, 1) . '" y="' . round($y, 1) . '" width="' . round($bw - 1, 1) . '" height="' . round(max($h, $v > 0 ? 1 : 0), 1) . '" rx="2" fill="' . e($s['color'] ?? self::color($j)) . '"><title>' . e($lab . ' · ' . $s['name'] . ': ' . ($o['fmt'] ?? 'number_format')((int)round($v))) . '</title></rect>';
            }
            if ($i % $every === 0) $svg .= '<text x="' . round($L + $gw * $i + $gw / 2, 1) . '" y="' . ($H - 8) . '" text-anchor="middle">' . e($lab) . '</text>';
        }
        return $svg . '</svg>' . self::legend($series);
    }

    /** Lines (with a light fill under the first one) over the same labels. */
    public static function line(array $labels, array $series, array $o = []): string
    {
        $all = []; foreach ($series as $s) foreach ($s['values'] as $v) $all[] = (float)$v;
        if (!$all || (max($all) <= 0 && min($all) >= 0)) return self::empty($o['empty'] ?? 'Nothing to show for this period yet.');
        $nw = self::narrow(); $W = $nw ? 360 : 640; $H = $nw ? 250 : 230; $L = $nw ? 42 : 46; $R = 12; $T = 10; $B = 26;
        $min = min(0, min($all)); $max = self::niceMax(max($all) - $min) + $min;
        $n = count($labels); $step = ($W - $L - $R) / max(1, $n - 1);
        $yOf = fn(float $v) => $T + ($H - $T - $B) * (1 - ($v - $min) / max(1, $max - $min));
        $svg = '<svg class="chart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . e($o['label'] ?? 'Line chart') . '">';
        for ($g = 0; $g <= 4; $g++) {
            $v = $min + ($max - $min) * $g / 4; $y = $yOf($v);
            $svg .= '<line class="gl" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . round($y, 1) . '" y2="' . round($y, 1) . '"/><text x="' . ($L - 6) . '" y="' . round($y + 4, 1) . '" text-anchor="end">' . self::short($v) . '</text>';
        }
        foreach ($series as $j => $s) {
            $pts = []; foreach ($s['values'] as $i => $v) $pts[] = round($L + $step * $i, 1) . ',' . round($yOf((float)$v), 1);
            $c = e($s['color'] ?? self::color($j));
            if ($j === 0 && $n > 1) $svg .= '<polygon points="' . round($L, 1) . ',' . round($yOf(max(0, $min)), 1) . ' ' . implode(' ', $pts) . ' ' . round($L + $step * ($n - 1), 1) . ',' . round($yOf(max(0, $min)), 1) . '" fill="' . $c . '" opacity=".12"/>';
            $svg .= '<polyline points="' . implode(' ', $pts) . '" fill="none" stroke="' . $c . '" stroke-width="2.2" stroke-linejoin="round" stroke-linecap="round"/>';
            foreach ($s['values'] as $i => $v) $svg .= '<circle cx="' . round($L + $step * $i, 1) . '" cy="' . round($yOf((float)$v), 1) . '" r="3" fill="' . $c . '"><title>' . e(($labels[$i] ?? '') . ' · ' . $s['name'] . ': ' . ($o['fmt'] ?? 'number_format')((int)round($v))) . '</title></circle>';
        }
        $every = max(1, (int)ceil($n / ($nw ? 6 : 12)));
        foreach ($labels as $i => $lab) if ($i % $every === 0) $svg .= '<text x="' . round($L + $step * $i, 1) . '" y="' . ($H - 8) . '" text-anchor="middle">' . e($lab) . '</text>';
        return $svg . '</svg>' . self::legend($series);
    }

    /** Horizontal bars: rows of [label, value, note?, color?]. */
    public static function hbars(array $rows, array $o = []): string
    {
        $rows = array_values(array_filter($rows, fn($r) => (float)$r['value'] > 0));
        if (!$rows) return self::empty($o['empty'] ?? 'Nothing to show for this period yet.');
        $max = max(array_map(fn($r) => (float)$r['value'], $rows));
        $h = '<div class="hbars" role="img" aria-label="' . e($o['label'] ?? 'Bar chart') . '">';
        foreach ($rows as $i => $r) {
            $w = max(2, round((float)$r['value'] / $max * 100, 1));
            $h .= '<div class="hb"><span class="hb-l" title="' . e($r['label']) . '">' . e($r['label']) . '</span><span class="hb-t"><i style="width:' . $w . '%;background:' . e($r['color'] ?? self::color($i)) . '"></i></span><b class="hb-v">' . e(($o['fmt'] ?? [self::class, 'short'])((float)$r['value'])) . '</b>' . (!empty($r['note']) ? '<small class="hb-n">' . e($r['note']) . '</small>' : '') . '</div>';
        }
        return $h . '</div>';
    }

    /** A ring with a legend: parts of [label, value, color?]. */
    public static function donut(array $parts, array $o = []): string
    {
        $parts = array_values(array_filter($parts, fn($p) => (float)$p['value'] > 0));
        $tot = array_sum(array_map(fn($p) => (float)$p['value'], $parts));
        if ($tot <= 0) return self::empty($o['empty'] ?? 'Nothing to show for this period yet.');
        $r = 62; $c = 2 * M_PI * $r; $off = 0.0; $arcs = '';
        foreach ($parts as $i => $p) {
            $len = $c * (float)$p['value'] / $tot;
            $arcs .= '<circle cx="85" cy="85" r="' . $r . '" fill="none" stroke="' . e($p['color'] ?? self::color($i)) . '" stroke-width="24" stroke-dasharray="' . round($len, 2) . ' ' . round($c - $len, 2) . '" stroke-dashoffset="' . round(-$off, 2) . '" transform="rotate(-90 85 85)"><title>' . e($p['label'] . ': ' . number_format((int)$p['value']) . ' (' . round($p['value'] / $tot * 100) . '%)') . '</title></circle>';
            $off += $len;
        }
        $leg = '<ul class="legend">';
        foreach ($parts as $i => $p) $leg .= '<li><i style="background:' . e($p['color'] ?? self::color($i)) . '"></i><span>' . e($p['label']) . '</span><b>' . e(($o['fmt'] ?? [self::class, 'short'])((float)$p['value'])) . '</b></li>';
        return '<div class="donut-wrap"><svg class="donut" viewBox="0 0 170 170" role="img" aria-label="' . e($o['label'] ?? 'Ring chart') . '">' . $arcs . '<text class="dn" x="85" y="88" text-anchor="middle">' . e($o['centre'] ?? self::short($tot)) . '</text><text class="dl" x="85" y="106" text-anchor="middle">' . e($o['centre_label'] ?? 'Total') . '</text></svg>' . $leg . '</ul></div>';
    }
}
