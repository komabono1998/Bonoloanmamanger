<?php
/**
 * Institution branding. One profile (Settings -> Institution profile) feeds the letterhead of every receipt, statement,
 * report, voucher, form, export and the sign-in page, so changing the address or logo once changes them everywhere.
 */

/** Public URL of the institution logo (served without sign-in so it also shows on the login page and print-outs). */
function logo_url(): ?string
{
    return setting('business_logo') !== '' ? url('logo', ['v' => setting('business_logo')] + tenant_cache_tag()) : null;
}

function brand(): array
{
    $addr = array_filter([setting('business_address'), setting('business_city'), setting('business_country')]);
    $contact = array_filter([setting('business_phone'), setting('business_phone2'), setting('business_email'), setting('business_website')]);
    $ids = array_filter([setting('registration_no') !== '' ? 'Reg. No. ' . setting('registration_no') : '', setting('tax_id') !== '' ? 'TIN ' . setting('tax_id') : '']);
    return ['name' => setting('business_name'), 'address' => implode(', ', $addr), 'contact' => implode('  ·  ', $contact), 'ids' => implode('  ·  ', $ids),
        'tagline' => setting('business_tagline'), 'color' => preg_match('/^#[0-9A-Fa-f]{6}$/', setting('brand_color')) ? setting('brand_color') : '#0b5c4d', 'logo' => logo_url()];
}

/** Letterhead block used on every printed / exported document. */
function letterhead(string $title = '', string $sub = ''): string
{
    $b = brand();
    $h = '<div class="lh" style="border-bottom:3px solid ' . e($b['color']) . '">';
    if ($b['logo']) $h .= '<img class="lh-logo" src="' . e($b['logo']) . '" alt="">';
    $h .= '<div class="lh-text"><div class="lh-name" style="color:' . e($b['color']) . '">' . e($b['name']) . '</div>';
    if ($b['tagline']) $h .= '<div class="lh-tag">' . e($b['tagline']) . '</div>';
    if ($b['address']) $h .= '<div class="lh-line">' . e($b['address']) . '</div>';
    if ($b['contact']) $h .= '<div class="lh-line">' . e($b['contact']) . '</div>';
    if ($b['ids']) $h .= '<div class="lh-line lh-ids">' . e($b['ids']) . '</div>';
    $h .= '</div></div>';
    if ($title !== '') $h .= '<h2 class="lh-title">' . e($title) . '</h2>' . ($sub !== '' ? '<p class="lh-sub">' . e($sub) . '</p>' : '');
    return $h;
}


/** Raw logo file [bytes, mime] for documents that embed it (PDF, Word, Excel); null when no logo is set or it cannot be read. */
function brand_logo_file(): ?array
{
    static $memo = [];
    $aid = (int)setting('business_logo');
    $mk = tenant_slug() . ':' . $aid;   // every organisation numbers its own files
    if (isset($memo[$mk])) return $memo[$mk] ?: null;
    $cache = null;
    $att = $aid ? row('SELECT * FROM attachments WHERE id = ?', [$aid]) : null;
    if ($att && Storage::exists(basename($att['stored_name']))) {
        ob_start();
        try { Storage::stream(basename($att['stored_name'])); $bytes = (string)ob_get_clean(); } catch (Throwable $e) { ob_end_clean(); $bytes = ''; }
        if ($bytes !== '') $cache = [$bytes, (string)$att['mime']];
    }
    $memo[$mk] = $cache ?? 0;
    return $cache;
}

/** Brand colour as [r, g, b]. */
function brand_rgb(): array
{
    return array_map('hexdec', str_split(ltrim(brand()['color'], '#'), 2));
}

/** Organisation name, address, phones/e-mail/website and registration lines for the top of a downloaded report. */
function org_lines(): array
{
    $b = brand();
    return array_values(array_filter([$b['address'], $b['contact'], $b['ids']]));
}

/** Lines for the top of an exported sheet (Excel). */
function letterhead_lines(): array
{
    $b = brand();
    return array_values(array_filter([$b['name'], $b['address'], $b['contact'], $b['ids']]));
}

/** Short code for numbering, e.g. "Green Valley Savings" -> GVS, "Bridge" -> BRI. */
function institution_code_from(string $name): string
{
    $words = preg_split('/[^A-Za-z0-9]+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);
    $code = count($words) >= 2 ? implode('', array_map(fn($w) => $w[0], array_slice($words, 0, 4))) : substr($words[0] ?? 'BLM', 0, 3);
    return strtoupper($code) ?: 'BLM';
}

/** What is still missing in the institution profile (drives the admin checklist). */
function profile_gaps(): array
{
    $gaps = [];
    foreach (['business_address' => 'address', 'business_phone' => 'telephone', 'business_email' => 'email'] as $k => $l) if (setting($k) === '') $gaps[] = $l;
    if (setting('business_logo') === '') $gaps[] = 'logo';
    return $gaps;
}

/** [h(0-360), s(0-1), l(0-1)] from #rrggbb */
function hex_to_hsl(string $hex): array
{
    [$r, $g, $b] = array_map(fn($x) => hexdec($x) / 255, str_split(ltrim($hex, '#'), 2));
    $max = max($r, $g, $b); $min = min($r, $g, $b); $l = ($max + $min) / 2; $d = $max - $min;
    if ($d == 0) return [0, 0, $l];
    $s = $l > .5 ? $d / (2 - $max - $min) : $d / ($max + $min);
    $h = match (true) { $max == $r => fmod(($g - $b) / $d + 6, 6), $max == $g => ($b - $r) / $d + 2, default => ($r - $g) / $d + 4 } * 60;
    return [$h, $s, $l];
}

/** The app's colour theme, derived from the institution brand colour so the whole interface matches the letterhead. */
function brand_theme_css(): string
{
    $hex = preg_match('/^#[0-9A-Fa-f]{6}$/', setting('brand_color')) ? setting('brand_color') : '#e8631a';
    if (Sacco::enabled() && strtolower($hex) === '#e8631a') $hex = '#0f766e';   // a SACCO that has not chosen its own colour is teal, so the two kinds look apart
    [$h, $s] = hex_to_hsl($hex);
    $s = max(.35, $s);
    $c = fn(float $hh, float $ss, float $ll) => sprintf('hsl(%d,%d%%,%d%%)', round(fmod($hh + 360, 360)), round($ss * 100), round($ll * 100));
    $vars = ['--brand' => $hex, '--brand-2' => $c($h, $s, .42), '--brand-soft' => $c($h, min(1, $s), .95), '--side' => 'hsl(224,34%,9%)', '--side-on' => 'hsl(224,26%,19%)', '--th' => 'hsl(224,34%,12%)', '--side-ink' => 'hsl(222,18%,80%)'];
    $dark = ['--brand-soft' => $c($h, .35, .2)];
    $o = ':root{';
    foreach ($vars as $k => $v) $o .= "$k:$v;";
    $o .= '}@media (prefers-color-scheme:dark){:root{';
    foreach ($dark as $k => $v) $o .= "$k:$v;";
    return $o . '}}';
}

/**
 * The Loan Bridge logo as inline SVG, animated on arrival: the tile drops in, the piers rise, the arch is drawn across, the hangers and the deck
 * follow, then the name is drawn left to right and the line underneath is traced. Colours follow the light / dark theme.
 * With "reduce motion" switched on in the device, it is simply shown.
 */
function animated_logo(string $label = 'Loan Bridge - Loan Management System'): string
{
    return '<svg class="logo-anim" viewBox="0 0 1440 390" role="img" aria-label="' . e($label) . '" xmlns="http://www.w3.org/2000/svg">'
        . '<defs><clipPath id="lc-word"><rect class="la-reveal" x="415" y="60" width="1025" height="220"/></clipPath></defs>'
        . '<rect class="la-tile" x="10" y="30" width="340" height="340" rx="66"/>'
        . '<g transform="translate(0 -30)">'
        . '<rect class="la-pier" x="70" y="276" width="28" height="56" rx="6"/><rect class="la-pier" x="282" y="276" width="28" height="56" rx="6"/>'
        . '<path class="la-arch" pathLength="1" d="M65 262Q190 42 315 262"/>'
        . '<rect class="la-b la-b1" x="122" y="180" width="14" height="76" rx="5"/><rect class="la-b la-b2" x="183" y="156" width="14" height="100" rx="5"/><rect class="la-b la-b3" x="244" y="180" width="14" height="76" rx="5"/>'
        . '<rect class="la-deck" x="42" y="248" width="296" height="32" rx="10"/>'
        . '</g>'
        . '<g clip-path="url(#lc-word)"><text class="la-word" x="420" y="236" textLength="1000" lengthAdjust="spacingAndGlyphs">Loan Bridge</text></g>'
        . '<text class="la-tag" x="424" y="318" textLength="992" lengthAdjust="spacing">LOAN MANAGEMENT SYSTEM</text>'
        . '<rect class="la-ul-g" x="528" y="350" width="892" height="5" rx="2"/><rect class="la-ul-o" x="422" y="350" width="106" height="5" rx="2"/>'
        . '</svg>';
}
