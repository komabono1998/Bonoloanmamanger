<?php
/** Page chrome. Expects $content (HTML), $title, $layout, $page, $ROUTES. */
$flashes = take_flash();
$bd = null; $eodStatus = null; $branches = []; $inboxN = 0; $notifN = 0;
if (is_installed() && user()) {
    try {
        $branches = branch_options();
        $bd = current_bd(); $eodStatus = $bd ? Eod::status($bd) : null;
        if (can_any('loan.approve|payment.reverse|expense.approve|till.reconcile|eod.approve|backup.authorize')) $inboxN = count(Approvals::inbox());
        $notifN = Notify::unread();
    } catch (Throwable $e) {}
}
$pageTitle = ($title ? Sacco::wording($title) . ' · ' : '') . (is_installed() && (user() || tenant() || !(Tenancy::enabled() || Tenancy::all()) || $page !== 'login') ? business_name() : 'Loan Bridge');
$curBranch = (is_installed() && user()) ? branch_id() : 0;
$business = can_any('client.view|loan.view|payment.view|eod.view|till.use');
$locked = is_installed() && user() && password_change_locked();   // only when the grace period is over, the password expired or the policy is "lock"
$pwReminder = is_installed() && user() && !empty(user()['must_change_password']) && !$locked && $page !== 'account';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<title><?= e($pageTitle) ?></title>
<link rel="icon" type="image/png" href="<?= e(asset('favicon.png')) ?>">
<meta name="theme-color" content="<?= e(brand()['color']) ?>">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<link rel="manifest" href="<?= e(url('manifest', tenant_cache_tag())) ?>">
<link rel="apple-touch-icon" href="<?= e(logo_url() ?: asset('loanbridge-mark.png')) ?>">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<link rel="stylesheet" href="<?= e(asset('style.css')) ?>">
<script src="<?= e(asset('theme.js')) ?>"></script>
<style><?= brand_theme_css() ?></style>
<script nonce="<?= e($GLOBALS['csp_nonce'] ?? '') ?>">
if ('serviceWorker' in navigator) {
  window.addEventListener('load', function () {
    navigator.serviceWorker.register('/index.php?p=sw', { scope: '/' }).catch(function () {});
  });
}
window._swInstall = null;
window.addEventListener('beforeinstallprompt', function (e) {
  e.preventDefault();
  window._swInstall = e;
  document.querySelectorAll('[data-install-app]').forEach(function (b) { b.hidden = false; });
});
window.addEventListener('appinstalled', function () {
  window._swInstall = null;
  document.querySelectorAll('[data-install-app]').forEach(function (b) { b.hidden = true; });
});
</script>
</head>
<body class="<?= $layout === 'bare' ? 'bare' : 'app' ?>"<?= $layout === 'bare' ? '' : ' data-idle-ms="' . (int)(setting_int('session_timeout_min') * 60000) . '"' ?>>
<?php if ($layout === 'bare'): ?>
  <main class="bare-main">
    <?php foreach ($flashes as [$t, $m]): ?><div class="flash <?= e($t) ?>"><?= e($m) ?></div><?php endforeach; ?>
    <?= $content ?>
    <p class="bare-foot">Loan Bridge · Loan Management System</p>
  </main>
<?php else: ?>
  <?php
  $quick = [];
  foreach ([['client.manage', 'clients', ['a' => 'new'], 'New client', 'user-plus'], ['loan.create', 'loans', ['a' => 'new'], 'New loan application', 'clipboard'], ['payment.record', 'payments', [], 'Receive payment', 'card'],
            ['till.use', 'till', [], 'Open / use till', 'clock'], ['expense.create', 'cashbook', [], 'Record expense', 'layers'], ['user.manage', 'users', ['a' => 'new'], 'New user', 'users'],
            ['branch.manage', 'branches', ['a' => 'new'], 'New branch', 'building'], ['report.view', 'reports', [], 'Reports', 'bar'], ['settings.manage', 'settings', ['tab' => 'business'], 'Institution profile', 'settings']] as [$qp, $qk, $qa, $ql, $qi])
      if (can($qp)) $quick[] = [$qk, $qa, Sacco::wording($ql), $qi];
  $canSearch = can_any('client.view|loan.view|payment.view');
  ?>
  <div class="shell">
    <aside class="side" id="side">
      <a class="brand" href="<?= e(url('home')) ?>">
        <?php if (logo_url()): ?><img src="<?= e(logo_url()) ?>" alt="" class="logo"><?php else: ?><img src="<?= e(asset('loanbridge-mark.png')) ?>" alt="" class="logo sys-mark"><?php endif; ?>
        <div><b><?= e(business_name()) ?></b><small><?= e(setting('business_tagline') ?: 'Loan Management System') ?></small></div>
    </a>
      <div class="org-chip" title="Staff type this code on the sign-in page"><span>Organisation code</span><b><?= e(org_code()) ?></b><button type="button" class="chip-copy" data-copy="<?= e(org_code()) ?>" aria-label="Copy organisation code"><?= icon('clipboard', 13) ?></button></div>
      <form class="side-search" method="get" action="<?= e(base_url() . '/index.php') ?>" role="search"><input type="hidden" name="p" value="search"><input type="search" name="q" placeholder="<?= e(Sacco::wording('Search clients, loans, receipts…')) ?>" aria-label="Search" autocomplete="off"></form>
      <nav>
        <?php
        // a few plain headings, each opening to its screens; a SACCO and a loan business get their own set
        $sacco = Sacco::enabled();
        $sections = ['people' => [Sacco::wording('Clients'), 'users', []], 'savings' => ['Savings', 'dollar', []], 'loans' => ['Loans', 'clipboard', []], 'collections' => ['Collections', 'card', []],
            'cash' => ['Cash', 'building', []], 'reports' => ['Reports', 'bar', []], 'settings' => ['Settings', 'settings', []]];
        $secOf = ['Members' => 'people', 'Savings' => 'savings', 'Lending' => 'loans', 'Collections' => $sacco ? 'loans' : 'collections', 'Cash' => 'cash', 'Reports' => 'reports', 'Administration' => 'settings'];
        // each section's own overview page comes first
        $modules = $sacco ? ['people' => ['members' => 'Members'], 'savings' => ['savings' => 'Savings'], 'loans' => ['lending' => 'Lending', 'collections' => 'Collections'], 'cash' => ['cash' => 'Cash'], 'settings' => ['admin' => 'Administration']]
            : ['loans' => ['lending' => 'Lending'], 'collections' => ['collections' => 'Collections'], 'cash' => ['cash' => 'Cash'], 'settings' => ['admin' => 'Administration']];
        if (!$locked) foreach ($modules as $sk => $mods) foreach ($mods as $mk => $group) {
            if (!module_open($group)) continue;
            $has = false; foreach ($ROUTES as $r) if ($r[2] === $group && (!$r[1] || can_any($r[1]))) { $has = true; break; }
            if (!$has) continue;
            $label = count($mods) > 1 ? ($mk === 'lending' ? 'Loans overview' : 'Repayments overview') : 'Overview';
            $sections[$sk][2][] = [url('module', ['m' => $mk]), $label, 'layers', $page === 'module' && get('m') === $mk, ''];
        }
        $inbox = null;
        foreach ($ROUTES as $key => [$f, $perm, $group, $label]) {
            if (!$group || ($perm && !can_any($perm))) continue;
            if ($key === 'organisations' && tenant()) continue;   // organisations are managed from the main organisation only
            $on = $page === $key || ($page === 'loan' && $key === 'loans');
            if ($key === 'inbox') { $inbox = [url('inbox'), $label, route_icon($key), $on, $inboxN ? ' <span class="count">' . (int)$inboxN . '</span>' : '']; continue; }
            if (in_array($key, ['dashboard', 'compliance', 'branchperf'], true)) { $sec = 'reports'; if ($key === 'dashboard') $label = 'Figures & charts'; }
            elseif ($key === 'clients') $sec = 'people';
            else {
                $sec = $secOf[$group] ?? 'reports';
                // a role that does not run the Administration module still gets its own oversight screens (audit trail, branch settings ...)
                if ($group === 'Administration') { if (!module_open($group)) $sections['settings'][0] = 'Oversight'; }
                elseif (!module_open($group)) continue;
            }
            if ($key === 'clients' && !module_open($group)) continue;
            $sections[$sec][2][] = [url($key), $label, route_icon($key), $on, ''];
        }
        $link = function (array $i) use ($locked): void {
            [$href, $label, $ic, $on, $extra] = $i;
            if ($locked) { echo '<span class="nav-link disabled" title="Choose a new password first">' . icon($ic, 18) . '<span>' . e($label) . '</span></span>'; return; }
            echo '<a class="nav-link' . ($on ? ' on' : '') . '" href="' . e($href) . '">' . icon($ic, 18) . '<span>' . e($label) . '</span>' . $extra . '</a>';
        };
        $link([url('home'), 'Home', 'home', $page === 'home', '']);
        if ($inbox) $link($inbox);
        foreach ($sections as [$name, $ic, $items]):
            if (!$items) continue;
            $open = $locked || (bool)array_filter($items, fn($i) => $i[3]); ?>
          <details class="nav-sec"<?= $open ? ' open' : '' ?>><summary class="nav-head<?= $open && !$locked ? ' on' : '' ?>"><?= icon($ic, 18) ?><span><?= e($name) ?></span><?= icon('chevron', 12) ?></summary>
            <?php foreach ($items as $i) $link($i); ?>
          </details>
        <?php endforeach; ?>
        <div class="nav-group">Session</div>
        <a class="nav-link<?= $page === 'account' ? ' on' : '' ?>" href="<?= e(url('account')) ?>"><?= icon('user', 18) ?><span>My Account &amp; Security</span></a>
        <a class="nav-link" href="<?= e(url('logout')) ?>"><?= icon('logout', 18) ?><span>Logout</span></a>
        <button class="nav-link" type="button" data-install-app hidden><?= icon('download', 18) ?><span>Install App</span></button>
      </nav>
      <?php $sdRaw = system_date_raw(); ?>
      <div class="side-date" title="The system date moves on when End of Day is run"><small>System date</small>
        <?php if ($sdRaw): ?><b><?= e(date('j', strtotime($sdRaw))) ?></b><span><?= e(date('M Y', strtotime($sdRaw))) ?></span><?php else: ?><span><?= e(system_date_label()) ?></span><?php endif; ?></div>
    </aside>
    <div class="side-backdrop" data-nav-close></div>
    <div class="main">
  <header class="topbar">
    <button class="burger" type="button" data-nav-toggle aria-label="Menu"><?= icon('menu', 20) ?></button>
    <?php if ($canSearch): ?>
      <form class="gsearch" method="get" action="<?= e(base_url() . '/index.php') ?>" role="search">
        <input type="hidden" name="p" value="search"><?= icon('search', 18) ?>
        <input type="search" name="q" value="<?= e($page === 'search' ? (string)get('q') : '') ?>" placeholder="<?= e(Sacco::wording('Search clients, loans, receipts…')) ?>" aria-label="Search" autocomplete="off">
      </form>
    <?php else: ?><div class="gsearch-gap"></div><?php endif; ?>
    <?php if ($quick): ?>
      <details class="quick"><summary class="btn primary sm"><?= icon('plus', 15) ?> New</summary>
        <div class="quick-menu"><?php foreach ($quick as [$qk, $qa, $ql, $qi]): ?><a href="<?= e(url($qk, $qa)) ?>"><?= icon($qi, 16) ?> <?= e($ql) ?></a><?php endforeach; ?></div>
      </details>
    <?php endif; ?>
    <?php if ($inboxN || can_any('loan.approve|payment.reverse|expense.approve|till.reconcile|eod.approve|backup.authorize')): ?>
      <a class="bell" href="<?= e(url('inbox')) ?>" title="My approvals"><?= icon('bell', 20) ?><?php if ($inboxN): ?><span class="bell-n"><?= (int)$inboxN ?></span><?php endif; ?></a>
    <?php endif; ?>
    <a class="bell" href="<?= e(url('notifications')) ?>" title="Notifications"><?= icon('mail', 20) ?><?php if ($notifN): ?><span class="bell-n"><?= (int)$notifN ?></span><?php endif; ?></a>
    <button type="button" class="theme-btn" data-theme-toggle title="Switch between light and dark" aria-label="Switch between light and dark theme"><span class="i-sun"><?= icon('sun', 18) ?></span><span class="i-moon"><?= icon('moon', 18) ?></span></button>
    <details class="me"><summary><?= pfp(user_photo_map()[(int)uid()] ?? null, user()['full_name'], 38) ?><span class="me-t"><b><?= e(user()['full_name']) ?></b><small><?= e(user()['role']) ?><?= !empty(user()['staff_no']) ? ' · ' . e(user()['staff_no']) : '' ?></small><small class="sysdate" title="The system date moves on when End of Day is run"><?= icon('calendar', 11) ?> System date <b><?= e(system_date_label()) ?></b></small></span><?= icon('down', 16) ?></summary>
      <div class="quick-menu"><div class="menu-org"><small>Organisation code</small><b><?= e(org_code()) ?></b></div><a href="<?= e(url('account')) ?>"><?= icon('user', 16) ?> My account &amp; security</a><a href="<?= e(url('logout')) ?>"><?= icon('logout', 16) ?> Sign out</a></div>
    </details>
  </header>

      <?php if ($business): ?>
      <div class="subbar">
          <?php if ($curBranch): ?>
            <?php if (count($branches) > 1): ?>
              <form method="post" action="<?= e(url('switch_branch')) ?>" class="branch-switch"><?= csrf_field() ?><input type="hidden" name="back" value="<?= e($_SERVER['REQUEST_URI'] ?? '') ?>">
                <label class="sr" for="branch-select">Branch</label>
                <select id="branch-select" name="branch" data-autosubmit><?php foreach ($branches as $bid => $bn): ?><option value="<?= (int)$bid ?>"<?= $bid === $curBranch ? ' selected' : '' ?>><?= e($bn) ?></option><?php endforeach; ?></select>
              </form>
            <?php else: ?>
              <span class="chip"><?= icon('building', 14) ?> Branch <b><?= e(branch_name($curBranch)) ?></b></span>
            <?php endif; ?>
            <?php if ($bd): ?>
              <span class="chip"><?= icon('calendar', 14) ?> Business date <b><?= e(fmt_date($bd)) ?></b></span>
              <span class="chip"><?= badge($eodStatus) ?></span>
              <?php $__ds = []; if (can('branch.all') || can('eod.run')) foreach (array_keys(all_branch_options(false)) as $__b) { $__d = current_bd((int)$__b); if ($__d) $__ds[$__d] = 1; } if (count($__ds) > 1): ?><span class="chip warn" title="Branches are on different business dates: <?= e(implode(', ', array_map('fmt_date', array_keys($__ds)))) ?>. Run End of Day for the branch on the earliest date.">Branches on different dates</span><?php endif; ?>
            <?php else: ?>
              <span class="chip warn">No business day open</span>
              <?php if (can('eod.manage')): ?><a class="chip link" href="<?= e(url('eod')) ?>">Start business day →</a><?php endif; ?>
            <?php endif; ?>
          <?php else: ?>
            <span class="chip warn">You are not assigned to a branch</span>
          <?php endif; ?>
      </div>
      <?php endif; ?>
      <main class="content">
        <?php if ($pwReminder): $left = password_grace_days_left(); ?><div class="flash warn pw-remind">Your password was set by an administrator. Please choose your own — <a href="<?= e(url('account')) ?>"><b>change it now</b></a><?= $left > 0 ? ' (' . $left . ' day' . ($left === 1 ? '' : 's') . ' left before the menu locks)' : '' ?>.</div><?php endif; ?>
        <?php foreach ($flashes as [$t, $m]): ?><div class="flash <?= e($t) ?>"><?= e($m) ?></div><?php endforeach; ?>
        <?= $content ?>
      </main>
      <footer class="foot"><img src="<?= e(asset('loanbridge-mark.png')) ?>" alt="" class="foot-mark"> <?= e(business_name()) ?> · <?= business_name() === 'Loan Bridge' ? 'Loan Management System' : 'Loan Bridge' ?> · all amounts in <?= e(setting('currency')) ?> · signed in over <?= request_is_https() ? 'HTTPS' : 'HTTP (local)' ?></footer>
    </div>
  </div>
  <?php if (!$locked):
      $bn = [['home', 'Home', 'home']];   // the same few places on every screen
      $want = ['clients' => Sacco::wording('Clients')] + (Sacco::enabled() ? ['savings' => 'Savings', 'loans' => 'Loans'] : ['loans' => 'Loans', 'payments' => 'Payments']) + ['payments' => 'Payments', 'till' => 'Till', 'inbox' => 'Approvals', 'reports' => 'Reports', 'users' => 'Users', 'settings' => 'Settings'];
      foreach ($want as $k => $lbl) { if (count($bn) >= 4) break; if (isset($ROUTES[$k]) && (!$ROUTES[$k][1] || can_any($ROUTES[$k][1]))) $bn[] = [$k, $lbl, route_icon($k)]; }
  ?>
  <nav class="bottom-nav" aria-label="Main">
    <?php foreach ($bn as [$bk, $bl, $bi]): $bon = $page === $bk || ($page === 'loan' && $bk === 'loans'); ?>
      <a href="<?= e(url($bk)) ?>" class="<?= $bon ? 'on' : '' ?>"<?= $bon ? ' aria-current="page"' : '' ?>><?= icon($bi, 22) ?><span><?= e($bl) ?></span><?php if ($bk === 'inbox' && $inboxN): ?><i class="bn-badge"><?= (int)$inboxN ?></i><?php endif; ?></a>
    <?php endforeach; ?>
    <button type="button" data-nav-toggle aria-label="Open the full menu"><?= icon('menu', 22) ?><span>Menu</span></button>
  </nav>
  <?php endif; ?>
<?php endif; ?>
<script src="<?= e(asset('app.js')) ?>"></script>
</body>
</html>
