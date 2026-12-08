<?php
/**
 * The module launcher shown after sign-in: one large icon for each module the signed-in role may use, and Logout.
 * Nothing here grants access: a module appears only when the user may already open at least one screen in it.
 */
global $ROUTES;
$title = 'Home';

$may = function (string $key) use ($ROUTES): bool {
    if (!isset($ROUTES[$key])) return false;
    if ($key === 'organisations' && tenant()) return false;
    return !$ROUTES[$key][1] || can_any($ROUTES[$key][1]);
};
$groupOpen = function (string $group) use ($ROUTES, $may): bool {
    if (!module_open($group)) return false;   // only the modules this person's role works in
    foreach ($ROUTES as $key => [$f, $perm, $g, $label]) if ($g === $group && $may($key)) return true;
    return false;
};
$inboxN = 0;
if ($may('inbox')) { try { $inboxN = count(Approvals::inbox()); } catch (Throwable $e) { error_log((string)$e); } }

// [show?, label, link, icon, colour, count]
$tiles = [
    [$may('dashboard'), 'Dashboard', url('dashboard'), 'activity', '#2563a8', 0],
    [$may('inbox'), 'My Approvals', url('inbox'), 'check', '#b7791f', $inboxN],
    ...(Sacco::enabled() ? [
        [$groupOpen('Members'), 'Members', url('module', ['m' => 'members']), 'users', '#0f8b8d', 0],
        [$groupOpen('Savings'), 'Savings & Shares', url('module', ['m' => 'savings']), 'dollar', '#b83280', 0],
    ] : []),
    [$groupOpen('Lending'), Sacco::groupLabel('Lending'), url('module', ['m' => 'lending']), Sacco::enabled() ? 'clipboard' : 'users', Sacco::enabled() ? '#5a67d8' : '#0f8b8d', 0],
    [$groupOpen('Collections'), Sacco::groupLabel('Collections'), url('module', ['m' => 'collections']), 'card', '#2f855a', 0],
    [$groupOpen('Cash'), 'Cash & Accounting', url('module', ['m' => 'cash']), 'building', '#8a4f9e', 0],
    [module_open('Reports') && $may('reports') && ReportCatalog::mine(), 'Reports', url('reports'), 'bar', '#34495e', 0],
    [$groupOpen('Administration'), 'Administration', url('module', ['m' => 'admin']), 'settings', '#c05621', 0],
    [true, 'My Account', url('account'), 'user', '#718096', 0],
];

$u = user();
$bid = branch_id();
echo '<div class="launch-card"><div class="launch-head">'
    . (logo_url() ? '<img src="' . e(logo_url()) . '" alt="">' : '')
    . '<h1>' . e(business_name()) . '</h1></div>'
    . '<p class="launch-who">' . e($u['full_name']) . ' · ' . e($u['role']) . ($bid ? ' · ' . e(branch_name($bid)) : '') . ' · System date ' . e(system_date_label()) . '</p>'
    . '<nav class="launch-grid" aria-label="Modules">';
foreach ($tiles as [$show, $label, $href, $ic, $colour, $n]) {
    if (!$show) continue;
    echo '<a class="launch-tile" href="' . e($href) . '"><span class="launch-ic" style="background:' . e($colour) . '">' . icon($ic, 46) . ($n ? '<i class="launch-n">' . (int)$n . '</i>' : '') . '</span><span>' . e($label) . '</span></a>';
}
echo '</nav><a class="btn primary launch-out" href="' . e(url('logout')) . '">Logout</a></div>';
