<?php
/**
 * Module home pages (Lending, Collections, Cash & Accounting, Administration): the key figures, the main actions, every screen of the
 * module and its reports in one place. Nothing here grants access: each item shows only when the user may already open it.
 */
global $ROUTES;

$MODULES = [
    'lending' => ['title' => 'Lending', 'group' => 'Lending', 'intro' => 'Clients, applications, assessment, approval and disbursement.', 'reports' => ['C', 'B', 'A', 'I'],
        'actions' => [['clients', ['a' => 'new'], 'New client', 'user-plus', 'client.manage'], ['loans', ['a' => 'new'], 'New loan application', 'clipboard', 'loan.create'], ['approvals', [], 'Approve loans', 'check', 'loan.approve'], ['disbursements', [], 'Disburse', 'dollar', 'loan.disburse|loan.disburse.authorize']],
        'figures' => 'loan.view|client.view',
        'about' => ['clients' => 'Register and find borrowers', 'loans' => 'All applications and their progress', 'assessment' => 'Capacity, history and recommendation', 'approvals' => 'Decide applications within your limit', 'disbursements' => 'Release approved loans', 'securities' => 'Collateral held against loans']],
    'collections' => ['title' => 'Collections', 'group' => 'Collections', 'intro' => 'Repayments, receipts, the portfolio and arrears follow-up.', 'reports' => ['D', 'E', 'J'],
        'actions' => [['payments', [], 'Receive payment', 'card', 'payment.record'], ['arrears', [], 'Follow up arrears', 'alert', 'portfolio.view'], ['schedules', [], 'Repayment schedules', 'calendar', 'loan.view']],
        'figures' => 'payment.view|portfolio.view',
        'about' => ['schedules' => 'What is due, and when', 'payments' => 'Take and review repayments', 'receipts' => 'Find and reprint receipts', 'portfolio' => 'Outstanding loans and their quality', 'arrears' => 'Overdue loans, promises and recovery']],
    'cash' => ['title' => 'Cash & Accounting', 'group' => 'Cash', 'intro' => 'Tills, expenses, bank and mobile money, End of Day and the general ledger.', 'reports' => ['F', 'G'],
        'actions' => [['till', [], 'Open / use till', 'clock', 'till.use'], ['cashbook', [], 'Record expense', 'layers', 'expense.create'], ['eod', [], 'End of Day', 'calendar', 'eod.view'], ['ledger', [], 'General ledger', 'clipboard', 'gl.view']],
        'figures' => 'till.reconcile|gl.view|expense.view',
        'about' => ['till' => 'Cashier sessions, counts and handover', 'cashbook' => 'Expenses, income and the daily cashbook', 'eod' => 'Close the business day', 'ledger' => 'Trial balance and financial statements', 'channels' => 'Bank and mobile money accounts', 'bankrecon' => 'Match statements to the books']],
    'admin' => ['title' => 'Administration', 'group' => 'Administration', 'intro' => 'Set up the organisation, its people and rules, and look after the system.', 'reports' => ['H', 'K', 'L'],
        'actions' => [['users', ['a' => 'new'], 'New user', 'users', 'user.manage'], ['branches', ['a' => 'new'], 'New branch', 'building', 'branch.manage'], ['start', [], 'Setup guide', 'clipboard', 'settings.manage'], ['backup', [], 'Back up', 'database', 'backup.manage|backup.request']],
        'figures' => '',
        'about' => ['start' => 'What is left to set up', 'users' => 'Staff accounts and sign-in', 'roles' => 'What each role may do', 'moduleaccess' => 'Which modules each role is shown', 'approvalrights' => 'Approval levels and limits', 'process' => 'Who does each loan step', 'branches' => 'Offices and their teams', 'products' => 'Loan products, fees and terms', 'settings' => 'Institution profile and policy', 'audit' => 'Who did what, and when', 'backup' => 'Back up and recover data']],
];

// a SACCO has its own set: members and their money have modules of their own, apart from the loans made to them
if (Sacco::enabled()) {
    $MODULES['members'] = ['title' => 'Members', 'group' => 'Members', 'intro' => 'The member register: profiles, documents and who has joined.', 'reports' => ['B'],
        'actions' => [['clients', ['a' => 'new'], 'New member', 'user-plus', 'client.manage'], ['clients', [], 'Find a member', 'users', 'client.view']],
        'figures' => 'client.view',
        'about' => ['clients' => 'Register and find members']];
    $MODULES['savings'] = ['title' => 'Savings & Shares', 'group' => 'Savings', 'intro' => 'Members\' deposits, withdrawals, share capital and statements.', 'reports' => [],
        'actions' => [['savings', [], 'Deposit or withdraw', 'dollar', 'savings.post'], ['savings', [], 'Member statements', 'clipboard', 'savings.view']],
        'figures' => 'savings.view',
        'about' => ['savings' => 'Balances, statements and new transactions']];
    $MODULES['lending'] = ['title' => 'Member Loans', 'intro' => 'Loan applications by members: assessment, approval and disbursement.', 'reports' => ['C', 'A', 'I'],
        'actions' => array_values(array_filter($MODULES['lending']['actions'], fn($a) => $a[0] !== 'clients'))] + $MODULES['lending'];
    $MODULES['collections'] = ['title' => 'Loan Repayments'] + $MODULES['collections'];
}

$key = (string)get('m');
must(isset($MODULES[$key]), 'That module does not exist.');
$m = $MODULES[$key];
must(module_open($m['group']), 'This module is not part of your role.');
$title = $m['title'];

$screens = [];
foreach ($ROUTES as $rk => [$f, $perm, $group, $label]) {
    if ($group !== $m['group'] || ($perm && !can_any($perm))) continue;
    if ($rk === 'organisations' && tenant()) continue;
    $screens[$rk] = $label;
}
$mineReports = array_values(array_filter(ReportCatalog::mine(), fn($r) => in_array($r['cat'], $m['reports'], true)));
must($screens || $mineReports, 'You do not have access to anything in this module.');

page_head($m['title'], '', $m['intro']);

$actions = array_values(array_filter($m['actions'], fn($a) => can_any($a[4])));
if ($actions) echo '<div class="mod-actions">' . quick_actions($actions) . '</div>';

// ---- key figures, inside the user's branch and portfolio scope
if ($m['figures'] !== '' && can_any($m['figures'])) {
    try {
        $k = DashOverview::kpis(null, array_keys(DashOverview::CASH_TYPES));
        $money = fn($v) => num((int)$v);
        $tiles = '';
        if ($key === 'lending') {
            $tiles = (Sacco::enabled() ? '' : kpi('Clients', num($k['clients']), '+' . num($k['new_clients_month']) . ' this month'))
                . kpi('Awaiting a decision', num($k['awaiting']), 'submitted or under review', $k['awaiting'] ? 'warn' : '')
                . kpi('Active loans', num($k['active_loans']), num($k['borrowers']) . ' borrowers')
                . kpi('Disbursed this month', $money($k['disbursed_month']), setting('currency'))
                . (Sacco::enabled() ? kpi('Principal outstanding', $money($k['outstanding']), setting('currency')) : '');
        } elseif ($key === 'collections') {
            $tiles = kpi('Due today', $money($k['due_today_amount']), num($k['due_today']) . ' loan(s)')
                . (isset($k['collections_month']) ? kpi('Collected this month', $money($k['collections_month']), setting('currency')) : '')
                . kpi('Principal outstanding', $money($k['outstanding']), num($k['active_loans']) . ' active loans')
                . kpi('Overdue', $money($k['overdue_owed']), num($k['overdue_n']) . ' loan(s) · PAR 30 ' . $k['par30'] . '%', $k['overdue_n'] ? 'bad' : '');
        } elseif ($key === 'members') {
            $savers = (int)val('SELECT COUNT(*) FROM (SELECT t.client_id FROM member_transactions t JOIN clients c ON c.id = t.client_id WHERE ' . branch_scope('c.branch_id') . client_scope('c') . ' GROUP BY t.client_id HAVING SUM(t.amount) > 0) s');
            $tiles = kpi('Members', num($k['clients']), 'registered')
                . kpi('Joined this month', num($k['new_clients_month']))
                . kpi('With savings or shares', num($savers))
                . kpi('With a loan', num($k['borrowers']), 'borrowing now');
        } elseif ($key === 'savings') {
            $where = branch_scope('c.branch_id') . client_scope('c');
            $held = fn(string $acc) => (int)val("SELECT COALESCE(SUM(t.amount),0) FROM member_transactions t JOIN clients c ON c.id = t.client_id WHERE t.account = ? AND $where", [$acc]);
            // "today" is each branch's own business date; reversed entries are left out
            $today = ['deposit' => [0, 0], 'withdrawal' => [0, 0]];
            foreach (accessible_branch_ids() as $b) {
                $day = current_bd((int)$b);
                if (!$day) continue;
                foreach (rows("SELECT t.type, COUNT(*) AS n, COALESCE(SUM(ABS(t.amount)),0) AS total FROM member_transactions t JOIN clients c ON c.id = t.client_id
                               WHERE t.branch_id = ? AND t.business_date = ? AND t.type IN ('deposit','withdrawal') AND NOT EXISTS (SELECT 1 FROM member_transactions r WHERE r.reverses_id = t.id) AND $where GROUP BY t.type", [(int)$b, $day]) as $r) {
                    $today[$r['type']][0] += (int)$r['n']; $today[$r['type']][1] += (int)$r['total'];
                }
            }
            $tiles = kpi('Total savings', $money($held('savings')), setting('currency'))
                . kpi('Share capital', $money($held('shares')), setting('currency'))
                . kpi('Deposits today', $money($today['deposit'][1]), num($today['deposit'][0]) . ' entries, shares included')
                . kpi('Withdrawals today', $money($today['withdrawal'][1]), num($today['withdrawal'][0]) . ' entries');
        } elseif ($key === 'cash' && isset($k['cash'])) {
            foreach (DashOverview::CASH_TYPES as $ct => $cl) $tiles .= kpi($cl, $money($k['cash'][$ct] ?? 0), setting('currency'));
        }
        if ($tiles !== '') echo '<div class="kpis mod-kpis">' . $tiles . '</div>';
    } catch (Throwable $e) {
        error_log((string)$e);
        echo '<div class="notice">The key figures could not be worked out just now.</div>';
    }
}

// ---- this module's own dashboard: only the charts and lists that belong to it, inside the user's branch and portfolio scope
$safe = function (callable $fn) {
    try { $fn(); } catch (Throwable $e) { error_log((string)$e); echo '<div class="notice bad">Part of this module\'s dashboard could not be loaded.</div>'; }
};
$card = fn(string $t, string $sub, string $body) => '<div class="card ch-card"><div class="card-h"><div><h2>' . e($t) . '</h2><small class="muted">' . e($sub) . '</small></div></div>' . $body . '</div>';
$list = function (string $t, string $sub, array $cols, array $rows, string $empty, ?callable $link = null) {
    echo '<div class="card"><div class="card-h"><div><h2>' . e($t) . '</h2><small class="muted">' . e($sub) . '</small></div></div>';
    data_table($cols, $rows, ['class' => 'nofilter', 'empty' => $empty, 'link' => $link ?? fn($r) => url('loan', ['id' => $r['id']])]);
    echo '</div>';
};
$money = fn($v) => ugx($v);

if (in_array($key, ['lending', 'collections', 'cash'], true) && $m['figures'] !== '' && can_any($m['figures'])) {
    $safe(function () use ($key, $card, $money) {
        $c = DashOverview::charts(null, 12);
        $ml = $c['months'];
        $cards = '';
        if ($key === 'lending') {
            $cards .= $card('Monthly loan disbursements', 'Principal released each month', Charts::bars($ml, [['name' => 'Disbursed', 'values' => $c['disbursed'], 'color' => 'var(--brand)']], ['label' => 'Monthly loan disbursements', 'fmt' => $money]));
            $prod = array_map(fn($r) => ['label' => $r['product'], 'value' => $r['outstanding'], 'note' => $r['n'] . ' loan(s) disbursed'], $c['products']);
            $cards .= $card('Loans by product', 'Principal outstanding', Charts::hbars($prod, ['label' => 'Loans by product', 'fmt' => fn($v) => ugx((int)$v)]));
        } elseif ($key === 'collections') {
            if (isset($c['repaid'])) $cards .= $card('Repayment performance', 'Instalments due against amounts collected', Charts::bars($ml, [['name' => 'Expected', 'values' => $c['expected'], 'color' => 'var(--side)'], ['name' => 'Collected', 'values' => $c['repaid'], 'color' => 'var(--brand)']], ['label' => 'Repayment performance', 'fmt' => $money]));
            $ar = array_values(array_filter($c['arrears'], fn($r) => $r['bucket'] !== 'Current'));
            $parts = [];
            foreach ($ar as $i => $r) $parts[] = ['label' => $r['bucket'] . ' · ' . $r['loans'] . ' loan(s)', 'value' => $r['total'], 'color' => ['#e6a100', '#ff5b4d', '#c2185b', '#7a1030'][$i] ?? Charts::color($i)];
            $cards .= $card('Arrears distribution', 'Owed on overdue loans by days past due', Charts::donut($parts, ['label' => 'Arrears distribution', 'centre' => Charts::short(array_sum(array_column($ar, 'total'))), 'centre_label' => 'overdue', 'empty' => 'No overdue loans.', 'fmt' => fn($v) => ugx((int)$v)]));
        } elseif (isset($c['income'])) {
            $cards .= $card('Income versus expenses', 'Cash basis, last 12 months', Charts::bars($ml, [['name' => 'Income', 'values' => $c['income'], 'color' => '#8bd03a'], ['name' => 'Expenses', 'values' => $c['expenses'], 'color' => '#ff5b4d']], ['label' => 'Income versus expenses', 'fmt' => $money]));
        }
        if ($cards !== '') echo '<h3 class="mod-h">Trends</h3><div class="muted swipe-hint">Swipe sideways for more charts &rarr;</div><div class="ch-grid">' . $cards . '</div>';
    });
}

if ($key === 'members' && can('client.view')) {
    $safe(function () use ($list) {
        $rows = rows('SELECT c.id, c.client_no, c.full_name, c.phone, c.registered_at FROM clients c WHERE ' . branch_scope('c.branch_id') . client_scope('c') . ' ORDER BY c.id DESC LIMIT 8');
        echo '<h3 class="mod-h">Newest members</h3>';
        $list('Recently registered', 'Newest first', ['client_no' => 'Member no.', 'full_name' => 'Name', 'phone' => 'Phone', 'registered_at' => ['Joined', 'date']], $rows, 'No members yet.', fn($r) => url('clients', ['a' => 'view', 'id' => $r['id']]));
    });
} elseif ($key === 'savings' && can('savings.view')) {
    $safe(function () use ($list) {
        $rows = rows('SELECT c.id, c.full_name, t.account, t.type, t.amount, t.business_date FROM member_transactions t JOIN clients c ON c.id = t.client_id WHERE ' . branch_scope('c.branch_id') . client_scope('c') . ' ORDER BY t.id DESC LIMIT 8');
        echo '<h3 class="mod-h">Latest transactions</h3>';
        $list('Savings and shares', 'Newest first', ['business_date' => ['Date', 'date'], 'full_name' => 'Member', 'what' => ['Transaction', fn($r) => e(Sacco::label($r['account'], $r['type']))], 'amount' => ['Amount', 'money']], $rows, 'No savings or shares have been recorded yet.', fn($r) => url('savings', ['id' => $r['id']]));
    });
} elseif ($key === 'lending' && can('loan.view')) {
    $safe(function () use ($list) {
        $rows = rows("SELECT l.id, l.loan_no, c.full_name, l.amount_requested, l.application_date, l.status FROM loans l JOIN clients c ON c.id = l.client_id
                      WHERE l.status IN ('Draft','Submitted','Under Review','Returned for Correction','Approved') AND " . branch_scope('l.branch_id', null) . loan_scope('l') . ' ORDER BY l.id DESC LIMIT 8');
        echo '<h3 class="mod-h">Work in progress</h3>';
        $list('Applications not yet paid out', 'Newest first', ['loan_no' => 'Application', 'full_name' => 'Client', 'amount_requested' => ['Requested', 'money'], 'application_date' => ['Date', 'date'], 'status' => ['Status', 'badge']], $rows, 'No applications are waiting.');
    });
} elseif ($key === 'collections' && can_any('loan.view|portfolio.view')) {
    $safe(function () use ($list) {
        $ll = Dashboard::loanLists(null);
        $cols = ['full_name' => 'Client', 'total_out' => ['Amount due', 'money'], 'due_date' => ['Due date', 'date']];
        echo '<h3 class="mod-h">Loans to follow up</h3><div class="dash-lists">';
        $list('Past due', 'Loans past their due date', $cols, $ll['past'], 'Nothing is past due.');
        $list('Due in the next 14 days', 'Upcoming repayments', $cols, $ll['upcoming'], 'No loans fall due in the next 14 days.');
        echo '</div>';
    });
} elseif ($key === 'cash') {
    $safe(function () {
        foreach (Dashboard::focus(null) as $b) {
            if (!in_array($b['title'], ['My till', 'Finance today'], true)) continue;   // only the cash desks belong here
            echo '<div class="card focus"><div class="card-h"><h2>' . e($b['title']) . '</h2>' . (!empty($b['link']) ? '<a class="more" href="' . e($b['link'][0]) . '">' . e($b['link'][1]) . ' &rsaquo;</a>' : '') . '</div><div class="kpis mod-kpis">';
            foreach ($b['kpis'] as $k) echo kpi($k[0], $k[1], $k[2] ?? '', $k[3] ?? '');
            echo '</div></div>';
        }
    });
} elseif ($key === 'admin' && can_any('system.health|user.manage|security.monitor')) {
    $safe(function () {
        $h = System::health();
        echo '<div class="kpis mod-kpis">'
            . kpi('Active users', num($h['users']['active']), 'MFA enrolled: ' . $h['users']['mfa'])
            . kpi('Branches', num($h['branches']['active']), 'active')
            . kpi('Last verified backup', $h['backup']['age_hours'] === null ? 'never' : $h['backup']['age_hours'] . ' h ago', $h['backup']['last'] ?? '', $h['backup']['ok'] ? '' : 'bad')
            . kpi('Failed sign-ins (24 h)', num($h['security']['failed_24h']), 'locked accounts: ' . $h['security']['locked'], $h['security']['failed_24h'] > 20 ? 'bad' : '')
            . '</div>';
    });
}

if ($screens) {
    echo '<h3 class="mod-h">Screens</h3><div class="mod-grid">';
    foreach ($screens as $rk => $label) {
        echo '<a class="mod-card" href="' . e(url($rk)) . '"><span class="mod-ic">' . icon(route_icon($rk), 20) . '</span><span><b>' . e($label) . '</b><small>' . e($m['about'][$rk] ?? '') . '</small></span></a>';
    }
    echo '</div>';
}

if ($mineReports) {
    $order = array_flip($m['reports']);
    usort($mineReports, fn($a, $b) => [$order[$a['cat']], $a['id']] <=> [$order[$b['cat']], $b['id']]);
    echo '<h3 class="mod-h">Reports</h3>';
    $byCat = [];
    foreach ($mineReports as $r) $byCat[$r['cat']][] = $r;
    foreach ($byCat as $cat => $list) {
        echo '<details class="card mod-reports"' . ($cat === array_key_first($byCat) ? ' open' : '') . '><summary><b>' . e(Sacco::wording(ReportCatalog::CATEGORIES[$cat][0])) . '</b> <span class="muted">' . count($list) . '</span></summary><div class="rep-list">';
        foreach ($list as $r) {
            echo '<a class="rep-item" href="' . e(url('reports', ['r' => $r['id']])) . '"><span class="rep-id">' . e($r['id']) . '</span><span class="rep-body"><b>' . e($r['title']) . '</b><small>' . e($r['info']) . '</small></span><span class="rep-go">' . icon('chevron', 16) . '</span></a>';
        }
        echo '</div></details>';
    }
}
