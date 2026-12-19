<?php
$title = 'Dashboard';
$business = can_any('client.view|loan.view|payment.view|portfolio.view');

// ------------------------------------------------------------------ System Administrator: technical dashboard only
if (!$business) {
    page_head('System dashboard', '', 'Technical health and security. ');
    $h = System::health();
    echo quick_tiles([['settings', ['tab' => 'business'], 'Institution profile & logo', 'building', 'settings.manage'], ['users', ['a' => 'new'], 'Add a user', 'user-plus', 'user.manage'], ['users', [], 'Users & Staff IDs', 'users', 'user.manage'],
        ['eodsys', [], 'End of Day', 'calendar', 'backup.manage|system.health'], ['branches', [], 'Branches', 'building', 'branch.manage'], ['settings', [], 'All settings', 'settings', 'settings.manage|limits.manage'], ['backup', [], 'Backups', 'database', 'backup.manage|backup.request'],
        ['security', [], 'Security monitoring', 'lock', 'security.monitor'], ['audit', [], 'Audit trail', 'eye', null]]);
    if (can('settings.manage')) {
        $list = System::setupChecklist(); $done = count(array_filter($list, fn($x) => $x[1]));
        if ($done < count($list)) {
            echo '<div class="card"><div class="card-h"><h2>Finish setting up your institution</h2><span class="muted">' . $done . ' of ' . count($list) . ' complete</span></div><div class="steps">';
            foreach ($list as [$label, $ok, $hint, $link, $ic]) echo '<a class="step' . ($ok ? ' done' : '') . '" href="' . e(url($link[0], $link[1])) . '"><span class="step-ic">' . icon($ok ? 'check' : $ic, 16) . '</span><span><b>' . e($label) . '</b><small>' . e($hint) . '</small></span></a>';
            echo '</div></div>';
        }
    }
    $sd = '';
    foreach (all_branch_options(false) as $bid => $bn) $sd .= '<span class="chip">' . icon('building', 14) . ' ' . e($bn) . ': <b>' . (current_bd($bid) ? e(fmt_date(current_bd($bid))) : 'no day open') . '</b></span> ';
    echo '<div class="card"><div class="card-h"><h2>System date</h2><a class="more" href="' . e(url('eodsys')) . '">End of Day & backup ›</a></div><div style="display:flex;gap:.5rem;flex-wrap:wrap">' . $sd . '</div><p class="muted" style="margin:.6rem 0 0">The system date is each branch’s open business date. It moves to the next working day when that branch closes its End-of-Day.</p></div>';
    echo '<div class="kpis">'
        . kpi('Database', $h['db']['ok'] ? 'Online' : 'DOWN', $h['db']['engine'], $h['db']['ok'] ? 'ok' : 'bad')
        . kpi('File storage', $h['storage']['ok'] ? 'Writable' : 'PROBLEM', $h['storage']['driver'], $h['storage']['ok'] ? 'ok' : 'bad')
        . kpi('Last verified backup', $h['backup']['age_hours'] === null ? 'never' : $h['backup']['age_hours'] . ' h ago', $h['backup']['last'] ?? '', $h['backup']['ok'] ? 'ok' : 'bad')
        . kpi('Failed logins (24 h)', num($h['security']['failed_24h']), 'locked accounts: ' . $h['security']['locked'], $h['security']['failed_24h'] > 20 ? 'bad' : '')
        . kpi('Active users', num($h['users']['active']), 'MFA enrolled: ' . $h['users']['mfa'])
        . kpi('Inactive accounts', num((int)val("SELECT COUNT(*) FROM users WHERE status = 'inactive'")), 'deactivated')
        . kpi('Permission changes (7 days)', num((int)val("SELECT COUNT(*) FROM audit_logs WHERE action IN ('User permissions changed','Role permissions changed','User report access changed','User updated') AND at > ?", [date('Y-m-d H:i:s', time() - 7 * 86400)])), 'user, role and report access changes')
        . kpi('Branches', num($h['branches']['active']), 'active')
        . kpi('Pending migrations', num($h['migrations_pending']), '', $h['migrations_pending'] ? 'bad' : 'ok')
        . '</div>';
    if (!$h['mfa_ok']) echo '<div class="notice bad">Some users in roles that require multi-factor authentication have not enrolled yet: ' . e(implode(', ', $h['mfa_missing'])) . '.</div>';
    if (!$h['production_ready']) echo '<div class="notice">Production settings to review: ' . e(implode(' · ', $h['production_notes'])) . '</div>';
    echo '<p>' . btn('System health details', url('system')) . ' ' . btn('Security monitoring', url('security')) . ' ' . btn('Backups', url('backup')) . '</p>';
    return;
}

// ------------------------------------------------------------------ business dashboard (scoped to the user's branches)
$asOf = reporting_date();
$chosen = (int)get('branch');
$only = branch_filter_ids($chosen);
$BL = branch_scope('l.branch_id', $only);
$f = [
    'from' => get('from') ?: date('Y-m-01', strtotime($asOf)),
    'to' => get('to') ?: $asOf,
    'officer' => (int)get('officer'), 'cashier' => (int)get('cashier'), 'status' => get('status'), 'method' => get('method'),
];
if (portfolio_restricted()) $f['officer'] = (int)uid();
if (!is_date($f['from'])) $f['from'] = date('Y-m-01', strtotime($asOf));
if (!is_date($f['to'])) $f['to'] = $asOf;
foreach ($only ?? accessible_branch_ids() as $bid) Loans::refreshStatuses(null, (int)$bid);

$lw = [$BL]; $lp = [];
if ($f['officer']) { $lw[] = 'l.officer_id = ?'; $lp[] = $f['officer']; }
if ($f['status'] !== '') { $lw[] = 'l.status = ?'; $lp[] = $f['status']; }
$LW = implode(' AND ', $lw);
$openLoans = "l.status IN ('Active','Overdue')";
$cnt = fn(string $extra, array $p = []) => (int)val("SELECT COUNT(*) FROM loans l WHERE $LW AND $extra", array_merge($lp, $p));

$pw = ["p.status = 'Posted'", 'p.business_date BETWEEN ? AND ?', branch_scope('p.branch_id', $only)]; $pp = [$f['from'], $f['to']];
if ($f['cashier']) { $pw[] = 'p.cashier_id = ?'; $pp[] = $f['cashier']; }
if ($f['method'] !== '') { $pw[] = 'p.method = ?'; $pp[] = $f['method']; }
if ($f['officer']) { $pw[] = 'l.officer_id = ?'; $pp[] = $f['officer']; }
$PW = implode(' AND ', $pw);
$collected = fn(string $comp = '') => (int)val("SELECT COALESCE(SUM(" . ($comp ? "CASE WHEN a.component = '$comp' THEN a.amount END" : "CASE WHEN a.component <> 'credit' THEN a.amount END") . "),0)
    FROM payment_allocations a JOIN payments p ON p.id = a.payment_id JOIN loans l ON l.id = p.loan_id WHERE $PW", $pp);

$BP = branch_scope('branch_id', $only);
$todayColl = (int)val("SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.status='Posted' AND p.business_date = ? AND " . branch_scope('p.branch_id', $only), [$asOf]);
$monthColl = (int)val("SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.status='Posted' AND p.business_date BETWEEN ? AND ? AND " . branch_scope('p.branch_id', $only), [date('Y-m-01', strtotime($asOf)), $asOf]);
$bal = row("SELECT COALESCE(SUM(b.principal_out),0) AS pr, COALESCE(SUM(b.interest_out),0) AS it, COALESCE(SUM(b.penalty_out),0) AS pn
            FROM v_loan_balances b JOIN loans l ON l.id = b.loan_id WHERE $LW AND $openLoans", $lp);
$disb = row("SELECT COALESCE(SUM(d.approved_principal),0) AS pr, COALESCE(SUM(d.processing_fee+d.application_fee+d.inspection_fee+d.other_deductions),0) AS fees
             FROM disbursements d JOIN loans l ON l.id = d.loan_id WHERE $LW AND d.business_date BETWEEN ? AND ?", array_merge($lp, [$f['from'], $f['to']]));
$feesPaid = $collected('fee');
$tillCash = (int)val("SELECT COALESCE(SUM(m.direction*m.amount),0) FROM cash_movements m JOIN cashier_sessions s ON s.id = m.session_id WHERE m.is_cash = 1 AND s.status IN ('Open','Submitted','Investigation') AND " . branch_scope('m.branch_id', $only));
$varSum = (int)val('SELECT COALESCE(SUM(variance),0) FROM cashier_sessions WHERE business_date BETWEEN ? AND ? AND ' . $BP . ($f['cashier'] ? ' AND cashier_id = ' . (int)$f['cashier'] : ''), [$f['from'], $f['to']]);
$bdNow = current_bd();
$sc = $bdNow ? Eod::sessionCounts($bdNow) : ['Open' => 0, 'Submitted' => 0, 'Investigation' => 0, 'Reconciled' => 0];
$lastEod = row("SELECT business_date FROM eod_records WHERE status = 'Closed' AND " . $BP . ' ORDER BY business_date DESC, version DESC LIMIT 1');
$awaitingEod = (int)val("SELECT COUNT(*) FROM eod_records e WHERE e.status IN ('Awaiting Manager Review','Escalated to COO') AND " . branch_scope('e.branch_id', $only) . ' AND e.version = (SELECT MAX(version) FROM eod_records x WHERE x.branch_id = e.branch_id AND x.business_date = e.business_date)');

$scope = $only ? branch_name($only[0]) : (count(accessible_branch_ids()) > 1 ? 'all your branches' : branch_name(branch_id()));
// ------------------------------------------------------------------ headline view (branch-scoped; ignores the filters further down)
$safe = function (string $what, callable $fn) {
    try { $fn(); } catch (Throwable $e) { error_log((string)$e); echo '<div class="notice bad">' . e($what) . ' could not be loaded. Try <a href="' . e($_SERVER['REQUEST_URI'] ?? '') . '">refreshing</a>; if it continues, contact the administrator.</div>'; }
};
$first = explode(' ', trim(user()['full_name']))[0];
$hour = (int)date('G');
$showCash = can('payment.view');
$td = null;
$safe('Today', function () use ($only, $asOf, $first, $hour, $scope, &$td) {
    $td = Dashboard::today($only);
    $acts = (can('loan.create') ? btn(QuickLoan::enabled() ? 'New loan' : 'New application', url('loans', ['a' => 'new']), 'primary') : '')
        . (can('payment.record') ? btn('Receive payment', url('payments'), can('loan.create') ? '' : 'primary') : '')
        . (can('client.manage') ? btn('New client', url('clients', ['a' => 'new'])) : '');
    echo '<div class="today-h"><div><h1>' . ($hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening')) . ', ' . e($first) . '</h1><p>'
        . e(ucfirst($scope)) . ' · ' . e(date('l j F Y', strtotime($asOf))) . '</p><p class="fresh" title="Figures are read live from the database">Data as of ' . date('H:i') . '</p></div><div class="acts">' . $acts . '</div></div>';

    // today's money: the one big number
    if (isset($td['coll_today'])) {
        $pct = $td['due_amount'] > 0 ? min(100, (int)round($td['coll_today'] / $td['due_amount'] * 100)) : ($td['coll_today'] > 0 ? 100 : 0);
        echo '<section class="till-line" aria-label="Today\'s collections"><div><p class="money-l">Collected today</p><div class="money"><small>' . e(setting('currency') ?: 'UGX') . '</small><b>' . number_format($td['coll_today']) . '</b></div>';
        if ($td['due_amount'] > 0) {
            echo '<div class="meter" role="img" aria-label="' . $pct . '% of today\'s expected repayments collected"><i style="width:' . $pct . '%"></i></div>'
                . '<div class="meter-k"><span><b>' . $pct . '%</b> of the <b>' . ugx($td['due_amount']) . '</b> due today from ' . $td['due_n'] . ' loan' . ($td['due_n'] === 1 ? '' : 's') . '</span><span>' . $td['coll_today_n'] . ' payment' . ($td['coll_today_n'] === 1 ? '' : 's') . '</span></div>';
        } else {
            echo '<div class="meter-k" style="margin-top:.8rem"><span>No instalments fall due today · ' . $td['coll_today_n'] . ' payment' . ($td['coll_today_n'] === 1 ? '' : 's') . ' received</span></div>';
        }
        echo '</div><div class="till-side">'
            . '<div class="row"><span>This month</span><b>' . ugx($td['coll_month']) . '</b></div>'
            . '<div class="row"><span>' . ($td['coll_prev_date'] ? 'Last business day (' . e(date('j M', strtotime($td['coll_prev_date']))) . ')' : 'Last business day') . '</span><b>' . ugx($td['coll_prev']) . '</b></div>'
            . '<div class="row"><span>Cash in open tills</span><b>' . ugx($td['till_cash']) . '</b></div></div></section>';
    }

    // what is waiting for me
    $q = $td['queue'];
    if ($q) {
        echo '<section class="queue"><h2>Waiting for you</h2><ul>';
        foreach ($q as $it) {
            $cls = $it['n'] === 0 ? 'zero' : $it['tone'];
            echo '<li class="' . e($cls) . '"><a href="' . e($it['link']) . '"><span class="n">' . (int)$it['n'] . '</span><span class="t">' . e($it['label']) . '<small>' . e($it['note']) . '</small></span><span class="go" aria-hidden="true">' . icon('chevron', 16) . '</span></a></li>';
        }
        echo '</ul></section>';
    }

    // portfolio health in one line
    $parCls = $td['par30'] > 10 ? 'late' : ($td['par30'] > 5 ? '' : 'ok');
    echo '<section class="port" aria-label="Portfolio">'
        . '<div><span>Outstanding principal</span><b>' . ugx($td['principal_out']) . '</b><small>' . num($td['active_n']) . ' open loans</small></div>'
        . '<div class="' . ($td['overdue_n'] ? 'late' : 'ok') . '"><span>In arrears</span><b>' . ugx($td['overdue_amount']) . '</b><small>' . num($td['overdue_n']) . ' loan' . ($td['overdue_n'] === 1 ? '' : 's') . '</small></div>'
        . '<div class="' . $parCls . '"><span>Portfolio at risk, 30+ days</span><b>' . e(rtrim(rtrim(number_format($td['par30'], 1), '0'), '.')) . '%</b><small>of outstanding principal</small></div>'
        . '<div><span>Paid out this month</span><b>' . ugx($td['disbursed_month']) . '</b><small>' . num($td['disbursed_month_n']) . ' loan' . ($td['disbursed_month_n'] === 1 ? '' : 's') . '</small></div>'
        . '<div><span>Clients</span><b>' . num($td['clients']) . '</b><small>registered</small></div></section>';
});

if (can('backup.request') || can('backup.manage')) {
    $lastBk = Backup::lastSuccess();
    if (!$lastBk || strtotime($lastBk['at']) < time() - 3 * 86400) echo '<div class="notice bad">No verified backup in the last 3 days. Ask the System Administrator to back up now.</div>';
}
if (can('limits.manage') && Approvals::unconfigured()) echo '<div class="notice">Approval limits are not configured for: ' . e(implode(', ', Approvals::unconfigured())) . '. Until they are, nothing is escalated to the COO automatically. <a href="' . e(url('settings', ['tab' => 'limits'])) . '">Configure limits</a></div>';

// collections trend + arrears ageing
$safe('The charts', function () use ($only, $showCash, $asOf, $BL) {
    $mode = in_array(get('trend'), ['d', 'w', 'm'], true) ? get('trend') : 'd';
    echo '<div class="dash-2">';
    if ($showCash) {
        $ser = Dashboard::collectionSeries($only, $mode);
        echo '<div class="card"><div class="card-h"><h2>Collections</h2><div class="seg">';
        foreach (['d' => 'Daily', 'w' => 'Weekly', 'm' => 'Monthly'] as $k => $l) echo '<a class="' . ($k === $mode ? 'on' : '') . '" href="' . e(url('dashboard', array_filter(['trend' => $k] + $_GET, fn($v, $kk) => $kk !== 'p' && $v !== '', ARRAY_FILTER_USE_BOTH))) . '">' . $l . '</a>';
        echo '</div></div>';
        $has = array_filter(array_column($ser['rows'], 'cur')) || array_filter(array_column($ser['rows'], 'prev'));
        echo $has ? Dashboard::collectionsChart($ser) : '<p class="muted">No payments posted in this period yet.</p>';
        echo '<div class="chart-legend"><span><i style="background:var(--brand)"></i> This period</span><span><i class="ln" style="background:var(--ink-2)"></i> Previous period</span>'
            . ($ser['target'] > 0 ? '<span><i class="ln dash"></i> Target ' . e(ugx($ser['target'])) . '</span>' : '') . '</div></div>';
    }
    $buckets = ['1–7 days' => [1, 7], '8–30 days' => [8, 30], '31–60 days' => [31, 60], '61–90 days' => [61, 90], 'Over 90 days' => [91, 99999]];
    $rows = []; $max = 1;
    foreach ($buckets as $label => [$lo, $hi]) {
        $r = row("SELECT COUNT(*) AS n, COALESCE(SUM(b.total_out),0) AS tot FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id
                  WHERE l.status = 'Overdue' AND l.overdue_since IS NOT NULL AND $BL AND " . sql_daydiff('?', 'l.overdue_since') . ' BETWEEN ? AND ?', [$asOf, $lo, $hi]);
        $rows[$label] = $r; $max = max($max, (int)$r['tot']);
    }
    echo '<div class="card"><div class="card-h"><h2>Arrears by age</h2>' . (can('portfolio.view') ? '<a class="more" href="' . e(url('arrears')) . '">Open arrears</a>' : '') . '</div>';
    if (array_sum(array_map(fn($r) => (int)$r['n'], $rows)) === 0) echo '<p class="muted">No loans are in arrears.</p>';
    else {
        echo '<ul class="ageing">';
        foreach ($rows as $label => $r) echo '<li><span>' . e($label) . '<small>' . (int)$r['n'] . ' loan' . ((int)$r['n'] === 1 ? '' : 's') . '</small></span><span class="bar"><i style="width:' . round((int)$r['tot'] / $max * 100) . '%"></i></span><b>' . ugx($r['tot']) . '</b></li>';
        echo '</ul>';
    }
    echo '</div></div>';
});

// who to call: overdue now, due soon
$safe('The loan lists', function () use ($only, $asOf) {
    if (!can_any('loan.view|portfolio.view')) return;
    $ll = Dashboard::loanLists($only);
    $li = function (array $rows, bool $late) use ($asOf) {
        if (!$rows) return '';
        $o = '<ul class="list-due">';
        foreach ($rows as $r) {
            $days = (int)round((strtotime($asOf) - strtotime($r['due_date'])) / 86400);
            $when = $late ? $days . ' day' . ($days === 1 ? '' : 's') . ' late' : ($days === 0 ? 'due today' : 'due ' . date('D j M', strtotime($r['due_date'])));
            $o .= '<li class="' . ($late ? 'late' : '') . '"><a href="' . e(url('loan', ['id' => $r['id']])) . '"><b class="nm">' . e($r['full_name']) . '</b><b class="amt">' . ugx($r['total_out']) . '</b><small class="when">' . e($when) . '</small><small style="text-align:right">principal ' . ugx($r['principal_out']) . '</small></a></li>';
        }
        return $o . '</ul>';
    };
    echo '<div class="dash-2"><div class="card"><div class="card-h"><h2>Overdue: call these clients</h2>' . (can('portfolio.view') ? '<a class="more" href="' . e(url('arrears')) . '">All arrears</a>' : '') . '</div>'
        . ($ll['past'] ? $li($ll['past'], true) : '<p class="muted">Nothing is overdue.</p>') . '</div>'
        . '<div class="card"><div class="card-h"><h2>Due in the next 14 days</h2></div>' . ($ll['upcoming'] ? $li($ll['upcoming'], false) : '<p class="muted">No loans fall due in the next 14 days.</p>') . '</div></div>';
});

// everything else, one click away
$filtered = (bool)array_filter(['from', 'to', 'officer', 'cashier', 'status', 'method', 'branch'], fn($k) => (string)get($k) !== '');
echo '<details class="more-figs"' . ($filtered ? ' open' : '') . '><summary>More figures, filters and recent activity</summary>';
$safe('The role summary', function () use ($only) {
    foreach (Dashboard::focus($only) as $b) {
        echo '<div class="card focus"><div class="card-h"><h2>' . e($b['title']) . '</h2>' . (!empty($b['link']) ? '<a class="more" href="' . e($b['link'][0]) . '">' . e($b['link'][1]) . '</a>' : '') . '</div><div class="kpis">';
        foreach ($b['kpis'] as $k) echo kpi($k[0], $k[1], $k[2] ?? '', $k[3] ?? '');
        echo '</div>';
        if (!empty($b['table']) && $b['table']['rows']) data_table($b['table']['cols'], $b['table']['rows'], ['class' => 'nofilter']);
        echo '</div>';
    }
});
$safe('Recent activity', function () use ($only, $asOf) {
    $acts = Dashboard::activities($only, 8);
    echo '<div class="card"><div class="card-h"><h2>Recent activity</h2>' . (can_any('audit.own|audit.financial|audit.branch|audit.all') ? '<a class="more" href="' . e(url('audit')) . '">Audit trail</a>' : '') . '</div>';
    if (!$acts) echo '<p class="muted">Nothing has happened yet.</p>';
    else {
        echo '<ul class="activity">';
        foreach ($acts as [$t, $ic, $h, $ref, $usr, $stat]) {
            $d = substr((string)$t, 0, 10);
            $when = strlen((string)$t) > 10 ? ($d === $asOf || $d === today() ? date('g:i A', strtotime($t)) : date('j M, g:i A', strtotime($t))) : date('j M', strtotime((string)$t));
            echo '<li><span class="ai">' . icon($ic, 18) . '</span><span class="at"><b>' . e($h) . '</b><small>Ref ' . e($ref) . ' · ' . e($usr) . '</small></span><span class="as">' . badge($stat) . '<time>' . e($when) . '</time></span></li>';
        }
        echo '</ul>';
    }
    echo '</div>';
});
echo '<p class="muted" style="margin:.1rem 0 .8rem">Scope: ' . e($scope) . ' · as at ' . e(fmt_date($asOf)) . ' (business date). Accrued amounts are shown separately from cash actually received. Cumulative disbursements and current outstanding principal are different measures.</p>';
$safe('Repayment performance', function () use ($only) {
    if (!can('portfolio.view')) return;
    $rp = Dashboard::repayment($only);
    $ar = Dashboard::arrearsBreakdown($only);
    echo '<div class="grid g2"><div class="card"><div class="card-h"><h2>Repayment performance</h2><span class="muted">last 6 months</span></div>';
    echo array_sum(array_column($rp, 'expected')) + array_sum(array_column($rp, 'actual')) > 0 ? Dashboard::repaymentChart($rp) : '<p class="muted">No scheduled instalments or payments in this period.</p>';
    echo '<div class="chart-legend"><span><i style="background:var(--side)"></i> Expected (scheduled instalments due)</span><span><i style="background:var(--brand)"></i> Actual (payments posted)</span><span class="muted">Figures under each month: repayment rate</span></div></div>';
    echo '<div class="card"><div class="card-h"><h2>Arrears by ' . e(strtolower(Dashboard::arrearsGrouping($only))) . '</h2></div>';
    data_table(['name' => Dashboard::arrearsGrouping($only), 'loans' => ['Overdue loans', 'num'], 'principal' => ['Principal', 'money'], 'total' => ['Total owed', 'money']], $ar, ['class' => 'nofilter', 'empty' => 'No overdue loans.']);
    echo '</div></div>';
});
$officers = []; foreach (rows("SELECT id, full_name FROM users WHERE role IN ('Loan Officer','Branch Manager','COO') ORDER BY full_name") as $u) $officers[$u['id']] = $u['full_name'];
$cashiers = []; foreach (rows("SELECT id, full_name FROM users WHERE role IN ('Cashier','Finance Officer','Branch Manager') ORDER BY full_name") as $u) $cashiers[$u['id']] = $u['full_name'];
$sts = ['Draft', 'Submitted', 'Under Review', 'Approved', 'Active', 'Overdue', 'Closed', 'Rejected'];
$filters = ['from' => ['label' => 'From', 'type' => 'date'], 'to' => ['label' => 'To', 'type' => 'date']];
if (count(accessible_branch_ids()) > 1) $filters['branch'] = ['label' => 'Branch', 'type' => 'select', 'all' => 'All my branches', 'options' => branch_options()];
$filters += ['officer' => ['label' => 'Loan officer', 'type' => 'select', 'options' => $officers]];
if ($showCash) $filters += ['cashier' => ['label' => 'Cashier', 'type' => 'select', 'options' => $cashiers]];
$filters += ['status' => ['label' => 'Loan status', 'type' => 'select', 'options' => array_combine($sts, $sts)]];
if ($showCash) $filters += ['method' => ['label' => 'Payment method', 'type' => 'select', 'options' => array_combine(Payments::METHODS, Payments::METHODS)]];
filter_bar($filters, $f + ['branch' => $chosen ?: ''], 'dashboard');

$pendingInbox = can_any('loan.approve|payment.reverse|expense.approve|till.reconcile|eod.approve') ? count(Approvals::inbox()) : 0;
if ($pendingInbox) echo '<div class="notice info">You have <b>' . $pendingInbox . '</b> item(s) waiting for your decision. <a href="' . e(url('inbox')) . '">Open My Approvals →</a></div>';
?>
<div class="section-t">Clients</div>
<div class="kpis">
  <?= kpi('Registered clients', num(val('SELECT COUNT(*) FROM clients WHERE ' . $BP))) ?>
  <?= kpi('New today', num(val('SELECT COUNT(*) FROM clients WHERE substr(registered_at,1,10) = ? AND ' . $BP, [today()])), '', 'info') ?>
  <?= kpi('New this month', num(val('SELECT COUNT(*) FROM clients WHERE substr(registered_at,1,7) = ? AND ' . $BP, [date('Y-m')])), '', 'info') ?>
  <?= kpi('Active borrowers', num(val("SELECT COUNT(DISTINCT client_id) FROM loans l WHERE $LW AND $openLoans", $lp))) ?>
  <?= kpi('Clients with overdue loans', num(val("SELECT COUNT(DISTINCT client_id) FROM loans l WHERE $LW AND l.status = 'Overdue'", $lp)), '', 'bad') ?>
</div>
<div class="section-t">Loans</div>
<div class="kpis">
  <?= kpi('Applications awaiting review', num($cnt("l.status IN ('Draft','Submitted','Returned for Correction')")), 'Draft, submitted or returned', 'warn') ?>
  <?= kpi('Loans awaiting approval', num($cnt("l.status = 'Under Review'")), 'Assessed, with the manager', 'warn') ?>
  <?= kpi('Escalated to COO', num($cnt("l.status IN ('Submitted','Under Review') AND l.escalated_at IS NOT NULL")), '', 'warn') ?>
  <?= kpi('Approved, awaiting disbursement', num($cnt("l.status = 'Approved'")), '', 'info') ?>
  <?= kpi('Active loans', num($cnt($openLoans))) ?>
  <?= kpi('Due today', num($cnt("$openLoans AND l.due_date = ?", [$asOf])), '', 'warn') ?>
  <?= kpi('Due this week', num($cnt("$openLoans AND l.due_date BETWEEN ? AND ?", [$asOf, Calc::addDays($asOf, 7)]))) ?>
  <?= kpi('Overdue loans', num($cnt("l.status = 'Overdue'")), '', 'bad') ?>
  <?= kpi('Fully settled', num($cnt("l.status = 'Closed'")), '', 'muted') ?>
</div>
<div class="section-t">Financial position <span class="muted" style="text-transform:none;letter-spacing:0">· cash flows for <?= e(fmt_date($f['from'])) ?> – <?= e(fmt_date($f['to'])) ?></span></div>
<div class="kpis">
  <?= kpi('Principal disbursed', ugx($disb['pr']), 'gross, in period') ?>
  <?= kpi('Outstanding principal', ugx($bal['pr']), 'active portfolio') ?>
  <?= kpi('Interest receivable', ugx($bal['it']), 'accrued, NOT yet received', 'warn') ?>
  <?php if ($showCash): ?>
  <?= kpi('Interest collected', ugx($collected('interest')), 'cash received in period', 'ok') ?>
  <?= kpi('Collections today', ugx($todayColl), 'posted ' . fmt_date($asOf)) ?>
  <?= kpi('Collections this month', ugx($monthColl)) ?>
  <?= kpi('Fees collected', ugx($disb['fees'] + $feesPaid), 'deducted at disbursement + paid') ?>
  <?= kpi('Penalties collected', ugx($collected('penalty')), 'accrued outstanding: ' . ugx($bal['pn'])) ?>
  <?= kpi('Cash in tills now', ugx($tillCash), 'open / unreconciled sessions', 'info') ?>
  <?= kpi('Cashier variances', ugx($varSum), 'in period', $varSum != 0 ? 'bad' : '') ?>
  <?php else: ?>
  <?= kpi('Penalties accrued', ugx($bal['pn']), 'outstanding') ?>
  <?php endif; ?>
</div>
<?php if (can('eod.view')): ?>
<div class="section-t">End of Day</div>
<div class="kpis">
  <?= kpi('Business date', $bdNow ? e(fmt_date($bdNow)) : '<span class="muted">none open</span>', branch_name(branch_id())) ?>
  <?= kpi('EOD status', $bdNow ? badge(Eod::status($bdNow)) : badge('Not Started')) ?>
  <?= kpi('Cashiers with open tills', num($sc['Open']), '', $sc['Open'] ? 'warn' : '') ?>
  <?= kpi('Awaiting reconciliation', num($sc['Submitted'] + $sc['Investigation']), '', ($sc['Submitted'] + $sc['Investigation']) ? 'warn' : '') ?>
  <?= kpi('Cashiers reconciled', num($sc['Reconciled']), '', 'ok') ?>
  <?= kpi('EOD awaiting approval', num($awaitingEod), '', $awaitingEod ? 'warn' : '') ?>
  <?= kpi('Last completed EOD', $lastEod ? e(fmt_date($lastEod['business_date'])) : '—') ?>
</div>
<?php endif; ?>
<?php if (can('compliance.view') || count(accessible_branch_ids()) > 1): ?>
<div class="card"><div class="card-h"><h2>Branches — EOD status</h2><?php if (can('compliance.view')): ?><a class="btn sm" href="<?= e(url('compliance')) ?>">Compliance →</a><?php endif; ?></div>
<?php
$ov = Eod::overview();
data_table(['name' => 'Branch', 'business_date' => ['Business date', 'date'], 'eod_status' => ['EOD status', 'badge'], 'open_tills' => ['Open tills', 'num'], 'unreconciled' => ['Unreconciled', 'num'], 'variance' => ['Variance', 'money'], 'last_closed' => ['Last closed', 'date']],
    $ov, ['class' => 'nofilter']);
?></div>
<?php endif; ?>
</details>
