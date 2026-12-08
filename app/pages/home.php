<?php
/**
 * The first screen after signing in, one for each kind of institution: the day's four main jobs, four figures, what is waiting and one
 * short list. A SACCO is about members and their savings; a loan business about money due. Nothing here grants access: every button,
 * figure and line shows only when the user may already open the screen behind it, and the figures keep to the user's branches and portfolio.
 * The full figures and charts stay on the dashboard screen.
 */
global $ROUTES;
$title = 'Home';
register_shutdown_function(function () { try { Backup::autoIfDue(); } catch (Throwable $e) { error_log((string)$e); } });   // the daily backup does not wait for someone to sign in
$sacco = Sacco::enabled();

$may = function (string $page, ?string $perm = null) use ($ROUTES): bool {
    if (!isset($ROUTES[$page])) return false;
    if ($ROUTES[$page][1] && !can_any($ROUTES[$page][1])) return false;
    if ($perm && !can_any($perm)) return false;
    $group = $ROUTES[$page][2];
    return !$group || $group === 'Administration' || module_open($group);   // the same modules the menu shows this role
};
$safe = function (callable $fn) {
    try { return $fn(); } catch (Throwable $e) { error_log((string)$e); echo '<div class="notice bad">Part of this screen could not be loaded.</div>'; return null; }
};

$business = can_any('client.view|loan.view|payment.view|portfolio.view');
if ($business) { try { foreach (accessible_branch_ids() as $b) Loans::refreshStatusesCached((int)$b); } catch (Throwable $e) { error_log((string)$e); } }

$u = user();
$hour = (int)date('G');
echo '<div class="home-hi"><h1>' . ($hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening')) . ', ' . e(explode(' ', trim($u['full_name']))[0]) . '</h1>'
    . '<p class="muted">' . e(business_name()) . ' · ' . ($sacco ? 'SACCO' : 'Loan business') . '</p></div>';

// ---- the main jobs: the first four this person may do
$jobs = $sacco ? [
    ['savings', [], 'Deposit or withdraw', 'dollar', 'savings.post'], ['clients', ['a' => 'new'], 'New member', 'user-plus', 'client.manage'], ['loans', ['a' => 'new'], 'New loan', 'clipboard', 'loan.create'], ['payments', [], 'Receive repayment', 'card', 'payment.record'],
    ['approvals', [], 'Approve loans', 'check', 'loan.approve'], ['disbursements', [], 'Pay out loan', 'dollar', 'loan.disburse|loan.disburse.authorize'], ['till', [], 'Cashier till', 'clock', 'till.use'], ['clients', [], 'Find a member', 'users', 'client.view'],
] : [
    ['payments', [], 'Receive payment', 'card', 'payment.record'], ['clients', ['a' => 'new'], 'New client', 'user-plus', 'client.manage'], ['loans', ['a' => 'new'], 'New loan', 'clipboard', 'loan.create'], ['disbursements', [], 'Pay out loan', 'dollar', 'loan.disburse|loan.disburse.authorize'],
    ['approvals', [], 'Approve loans', 'check', 'loan.approve'], ['till', [], 'Cashier till', 'clock', 'till.use'], ['clients', [], 'Find a client', 'users', 'client.view'],
];
array_push($jobs, ['inbox', [], 'My approvals', 'inbox', null], ['reports', [], 'Reports', 'bar', null], ['users', ['a' => 'new'], 'New user', 'users', 'user.manage'], ['settings', [], 'Settings', 'settings', null]);
$jobs = array_slice(array_values(array_filter($jobs, fn($j) => $may($j[0], $j[4]))), 0, 4);
if ($jobs) {
    echo '<nav class="home-jobs" aria-label="Main jobs">';
    foreach ($jobs as $i => [$pg, $pa, $label, $ic]) echo '<a class="home-job' . ($i ? '' : ' first') . '" href="' . e(url($pg, $pa)) . '">' . icon($ic, 26) . '<span>' . e($label) . '</span></a>';
    echo '</nav>';
}

// ---- four figures
$k = $business ? $safe(fn() => DashOverview::kpis(null, array_keys(DashOverview::CASH_TYPES))) : null;
$tile = function (string $label, string $value, string $sub, ?string $href, string $tone = ''): string {
    $tag = $href ? 'a' : 'div';
    return '<' . $tag . ' class="home-fig ' . $tone . '"' . ($href ? ' href="' . e($href) . '"' : '') . '><small>' . e($label) . '</small><b>' . $value . '</b><span>' . e($sub) . '</span></' . $tag . '>';
};
$cur = setting('currency');
if ($k) $safe(function () use ($k, $tile, $may, $sacco, $cur) {
    $out = '';
    if ($sacco) {
        if ($may('clients')) $out .= $tile('Members', num($k['clients']), num($k['new_clients_month']) . ' joined this month', url('clients'));
        if ($may('savings')) {
            $held = fn(string $acc) => (int)val('SELECT COALESCE(SUM(t.amount),0) FROM member_transactions t JOIN clients c ON c.id = t.client_id WHERE t.account = ? AND ' . branch_scope('c.branch_id') . client_scope('c'), [$acc]);
            $out .= $tile('Savings', num($held('savings')), $cur . ' held for members', url('savings')) . $tile('Shares', num($held('shares')), $cur . ' share capital', url('savings'));
        }
        if ($may('loans')) $out .= $tile('Out on loan', num($k['outstanding']), num($k['borrowers']) . ' borrower(s)', url('loans', ['status' => 'Active']));
    } else {
        if ($may('schedules')) $out .= $tile('Due today', num($k['due_today_amount']), num($k['due_today']) . ' loan(s)', url('schedules'), $k['due_today'] ? 'warn' : '');
        if ($may('payments')) {
            $today = (int)val("SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN loans l ON l.id = p.loan_id WHERE p.status = 'Posted' AND p.business_date = ? AND " . branch_scope('p.branch_id') . loan_scope('l'), [reporting_date()]);
            $out .= $tile('Collected today', num($today), $cur, url('payments', ['tab' => 'history']));
        }
        if ($may('loans')) $out .= $tile('Out on loan', num($k['outstanding']), num($k['active_loans']) . ' active loan(s)', url('loans', ['status' => 'Active']));
        if ($may('arrears')) $out .= $tile('Overdue', num($k['overdue_owed']), 'PAR 30: ' . $k['par30'] . '%', url('arrears'), $k['overdue_n'] ? 'bad' : '');
        if ($may('clients') && substr_count($out, 'class="home-fig') < 4) $out .= $tile('Clients', num($k['clients']), num($k['new_clients_month']) . ' new this month', url('clients'));
    }
    if ($out !== '') echo '<div class="home-figs">' . $out . '</div>';
});

// ---- what is waiting
$todo = [];   // [text, count|null, link, tone]
$safe(function () use (&$todo, $may, $k, $business) {
    if ($may('inbox')) { $n = count(Approvals::inbox()); if ($n) $todo[] = ['Waiting for your decision', $n, url('inbox'), 'warn']; }
    if ($business && $may('loans')) {
        $count = fn(string $where, array $p = []) => (int)val('SELECT COUNT(*) FROM loans l WHERE ' . $where . ' AND ' . branch_scope('l.branch_id') . loan_scope('l'), $p);
        if (can('loan.create') && ($n = $count("l.status = 'Returned for Correction' AND l.officer_id = ?", [uid()]))) $todo[] = ['Returned to you for correction', $n, url('loans', ['status' => 'Returned for Correction']), 'warn'];
        if ($may('assessment', 'loan.assess') && ($n = $count("l.status = 'Submitted' AND NOT EXISTS (SELECT 1 FROM credit_assessments a WHERE a.loan_id = l.id)"))) $todo[] = ['Applications to assess', $n, url('assessment'), ''];
        if ($k && $k['awaiting']) $todo[] = ['Loans awaiting approval', $k['awaiting'], $may('approvals') ? url('approvals') : url('loans', ['status' => 'Submitted']), ''];
        if ($n = $count("l.status = 'Approved'")) $todo[] = ['Approved, not paid out', $n, $may('disbursements') ? url('disbursements') : url('loans', ['status' => 'Approved']), ''];
        if ($k && $k['overdue_n'] && $may('arrears')) $todo[] = ['Repayments overdue', $k['overdue_n'], url('arrears'), 'bad'];
    }
    if (can('settings.manage') && setting('setup_hide_banner') !== '1') { [$done, $all] = System::setupProgress(); if ($done < $all) $todo[] = ['Finish setting up', $all - $done, url('start'), '']; }
    if (can_any('backup.request|backup.manage')) { $last = Backup::lastSuccess(); if (!$last || strtotime($last['at']) < time() - 3 * 86400) $todo[] = ['No backup in the last 3 days', null, url('backup'), 'bad']; }
});

$rows = '';
foreach ($todo as [$text, $n, $href, $tone]) $rows .= '<a class="home-row ' . $tone . '" href="' . e($href) . '"><span>' . e($text) . '</span><b>' . ($n === null ? '!' : num($n)) . '</b></a>';
echo '<div class="home-cols"><section class="card"><h2>Needs your attention</h2>' . ($rows !== '' ? $rows : '<p class="muted">Nothing is waiting for you.</p>') . '</section>';

// ---- one short list: a SACCO's latest savings, a loan business's money due
$safe(function () use ($may, $sacco, $business) {
    if ($sacco && $may('savings')) {
        $list = rows('SELECT c.id, c.full_name, t.account, t.type, t.amount FROM member_transactions t JOIN clients c ON c.id = t.client_id WHERE ' . branch_scope('c.branch_id') . client_scope('c') . ' ORDER BY t.id DESC LIMIT 6');
        echo '<section class="card"><h2>Latest savings</h2>';
        foreach ($list as $r) echo '<a class="home-row" href="' . e(url('savings', ['id' => $r['id']])) . '"><span>' . e($r['full_name']) . '<small>' . e(Sacco::label($r['account'], $r['type'])) . '</small></span><b>' . num($r['amount']) . '</b></a>';
        if (!$list) echo '<p class="muted">No savings or shares have been recorded yet.</p>';
        echo '</section>';
    } elseif ($business && ($may('loans') || $may('arrears'))) {
        $l = Dashboard::loanLists(null);
        $list = array_slice(array_merge($l['past'], $l['upcoming']), 0, 6);
        $asOf = reporting_date();
        echo '<section class="card"><h2>' . ($sacco ? 'Repayments due' : 'Due and overdue') . '</h2>';
        foreach ($list as $r) {
            $days = (int)floor((strtotime($asOf) - strtotime((string)$r['due_date'])) / 86400);
            $when = $days > 0 ? $days . ' day(s) late' : ($days === 0 ? 'due today' : 'due ' . fmt_date($r['due_date']));
            echo '<a class="home-row' . ($days > 0 ? ' bad' : '') . '" href="' . e(url('loan', ['id' => $r['id']])) . '"><span>' . e($r['full_name']) . '<small>' . e($when) . '</small></span><b>' . num($r['total_out']) . '</b></a>';
        }
        if (!$list) echo '<p class="muted">Nothing is overdue or falling due in the next 14 days.</p>';
        echo '</section>';
    }
});
echo '</div>';

if ($may('dashboard')) echo '<p><a class="btn" href="' . e(url('dashboard')) . '">' . icon('bar', 16) . ' ' . ($business ? 'More figures and charts' : 'System dashboard') . '</a></p>';
