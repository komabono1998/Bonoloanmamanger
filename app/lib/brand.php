<?php
/**
 * Institution branding. One profile (Settings -> Institution profile) feeds the letterhead of every receipt, statement,
 * report, voucher, form, export and the sign-in page, so changing the address or logo once changes them everywhere.
 */

/** Public URL of the institution logo (served without sign-in so it also shows on the login page and print-outs). */
function logo_url(): ?string
{
    return setting('business_logo') !== '' ? url('logo', ['v' => setting('business_logo')]) : null;
}

/** The software's own name (not the institution's). Set APP_NAME to rebrand, e.g. APP_NAME="Loan Bridge". */
function product_name(): string
{
    $n = trim((string)env('APP_NAME', ''));
    return $n !== '' ? $n : 'Bono Loan Management System';
}

/** Product colour for signed-out pages that belong to no single organisation. Set APP_COLOR (#rrggbb) to change it. */
function product_color(): string
{
    $c = (string)env('APP_COLOR', '');
    return preg_match('/^#[0-9A-Fa-f]{6}$/', $c) ? $c : '#0b5c4d';
}

/**
 * Is this page shown on behalf of one organisation? On a multi-organisation server a signed-out visitor who has not picked an
 * organisation sees the product's own name and colour, never another institution's name.
 */
function brand_is_org(): bool
{
    return !(class_exists('Tenancy') && Tenancy::enabled() && !tenant() && !user());
}

/** The brand colour used everywhere (interface theme, browser bar, installed-app manifest). */
function brand_hex(): string
{
    if (!brand_is_org()) return product_color();
    return preg_match('/^#[0-9A-Fa-f]{6}$/', setting('brand_color')) ? setting('brand_color') : '#e8631a';
}

/** A home-screen label of at most 12 characters: the name itself when short, otherwise its initials (e.g. "NUFM SACCO"). */
function short_app_name(string $name): string
{
    $name = trim(preg_replace('/\s+/', ' ', $name));
    if (mb_strlen($name) <= 12) return $name;
    $skip = ['and', 'of', 'the', 'for', '&', 'limited', 'ltd', 'society', 'co-operative', 'cooperative', 'savings', 'credit'];
    $words = array_values(array_filter(explode(' ', $name), fn($w) => !in_array(mb_strtolower($w), $skip, true)));
    if (preg_match('/\b(sacco|savings and credit co-?operative)\b/i', $name)) {
        $ini = mb_strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_filter($words, fn($w) => mb_strtolower($w) !== 'sacco'))));
        return mb_substr($ini, 0, 6) . ' SACCO';
    }
    $out = '';
    foreach ($words as $w) { if (mb_strlen(trim($out . ' ' . $w)) > 12) break; $out = trim($out . ' ' . $w); }
    if (mb_strlen($out) >= 4) return $out;
    return mb_substr(mb_strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), $words))) ?: $name, 0, 12);
}

function brand(): array
{
    $addr = array_filter([setting('business_address'), setting('business_city'), setting('business_country')]);
    $contact = array_filter([setting('business_phone'), setting('business_phone2'), setting('business_email'), setting('business_website')]);
    $ids = array_filter([setting('registration_no') !== '' ? 'Reg. No. ' . setting('registration_no') : '', setting('tax_id') !== '' ? 'TIN ' . setting('tax_id') : '']);
    return ['name' => setting('business_name'), 'address' => implode(', ', $addr), 'contact' => implode('  ·  ', $contact), 'ids' => implode('  ·  ', $ids),
        'tagline' => setting('business_tagline'), 'color' => brand_hex(), 'logo' => logo_url()];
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
    if (isset($memo[$aid])) return $memo[$aid] ?: null;
    $cache = null;
    $att = $aid ? row('SELECT * FROM attachments WHERE id = ?', [$aid]) : null;
    if ($att && Storage::exists(basename($att['stored_name']))) {
        ob_start();
        try { Storage::stream(basename($att['stored_name'])); $bytes = (string)ob_get_clean(); } catch (Throwable $e) { ob_end_clean(); $bytes = ''; }
        if ($bytes !== '') $cache = [$bytes, (string)$att['mime']];
    }
    $memo[$aid] = $cache ?? 0;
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

/** Short code for numbering, e.g. "EMglo FInance" -> EF, "Bono" -> BON. */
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
    $hex = brand_hex();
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
