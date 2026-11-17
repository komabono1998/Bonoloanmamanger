<?php
/** Branch performance comparison, head-office monitoring, inter-branch transfers and moving clients between branches. */
$title = 'Branch performance';
$tab = get('tab', 'compare');
$a = get('a');
$canMove = can('branch.manage') || can('authority.institution');
if ($tab === 'move' && !$canMove) $tab = 'compare';

if ($a === 'move') post_action(function () {
    BranchPerf::moveClient((int)post('client_id'), (int)post('to_branch'), post('reason'));
    return ['The client now belongs to the new branch.', url('branchperf', ['tab' => 'move'])];
});

$presets = ['month' => 'This month', 'lastmonth' => 'Last month', 'quarter' => 'This quarter', 'fyear' => 'This financial year', 'year' => 'This calendar year', 'last90' => 'Last 90 days'];
$pre = isset($presets[get('preset')]) ? get('preset') : 'month';
[$from, $to] = ReportRun::presetRange($pre, reporting_date());

page_head('Branch performance', '', 'Compare branches side by side, watch every branch from head office, and see money moving between branches. You see the branches you are allowed to.');
tabs(['compare' => 'Comparison', 'monitor' => 'Head office monitor', 'transfers' => 'Inter-branch transfers'] + ($canMove ? ['move' => 'Move a client'] : []), $tab);

if (in_array($tab, ['compare', 'transfers'], true)) {
    echo '<form class="filters" method="get" action="' . e(base_url() . '/index.php') . '"><input type="hidden" name="p" value="branchperf"><input type="hidden" name="tab" value="' . e($tab) . '">';
    echo '<label>Period<select name="preset" data-autosubmit>';
    foreach ($presets as $k => $l) echo '<option value="' . e($k) . '"' . ($k === $pre ? ' selected' : '') . '>' . e($l) . '</option>';
    echo '</select></label><span class="muted">' . e(fmt_date($from)) . ' to ' . e(fmt_date($to)) . '</span></form>';
}

if ($tab === 'compare') {
    $rows = BranchPerf::compare($from, $to);
    if (count($rows) > 1) {
        $tot = ['staff' => 0, 'clients' => 0, 'active_loans' => 0, 'outstanding' => 0, 'disbursed' => 0, 'collected' => 0, 'expenses' => 0, 'cash' => 0, 'overdue_loans' => 0];
        foreach ($rows as $r) foreach ($tot as $k => $_) $tot[$k] += $r[$k];
        echo '<div class="kpis">' . kpi('Branches', num(count($rows))) . kpi('Clients', num($tot['clients'])) . kpi('Outstanding portfolio', ugx($tot['outstanding']), num($tot['active_loans']) . ' active loans')
            . kpi('Disbursed', ugx($tot['disbursed']), 'in the period') . kpi('Collected', ugx($tot['collected']), 'in the period', 'ok') . kpi('Cash held', ugx($tot['cash'])) . '</div>';
    }
    $cols = ['name' => 'Branch', 'staff' => ['Staff', 'num'], 'clients' => ['Clients', 'num'], 'new_clients' => ['New clients', 'num'], 'active_loans' => ['Active loans', 'num'], 'outstanding' => ['Outstanding', 'money'],
        'disbursed' => ['Disbursed', 'money'], 'collected' => ['Collected', 'money'], 'achievement' => ['Target met', fn($r) => $r['achievement'] === null ? '<span class="muted">no target</span>' : e($r['achievement']) . '%'],
        'par30' => ['PAR 30', fn($r) => e($r['par30']) . '%'], 'overdue_loans' => ['Overdue loans', 'num'], 'expenses' => ['Expenses paid', 'money'], 'cash' => ['Cash held', 'money']];
    echo '<div class="card"><h2>Branch comparison</h2>';
    data_table($cols, $rows, ['class' => 'nofilter', 'empty' => 'No branches.']);
    echo '</div>';
    if (count($rows) > 1) {
        echo '<div class="ch-grid"><div class="card ch-card"><h2>Outstanding portfolio</h2>' . Charts::hbars(array_map(fn($r) => ['label' => $r['name'], 'value' => $r['outstanding'], 'note' => 'PAR 30 ' . $r['par30'] . '%'], $rows), ['label' => 'Outstanding portfolio by branch', 'fmt' => fn($v) => ugx((int)$v)]) . '</div>';
        echo '<div class="card ch-card"><h2>Collections in the period</h2>' . Charts::hbars(array_map(fn($r) => ['label' => $r['name'], 'value' => $r['collected'], 'note' => $r['achievement'] === null ? '' : 'target met ' . $r['achievement'] . '%'], $rows), ['label' => 'Collections by branch', 'fmt' => fn($v) => ugx((int)$v)]) . '</div></div>';
    }
    echo '<p class="muted">The reports in the Branch and Staff Performance group go deeper. Branch-specific approval limits are set under Settings &rarr; Limits.</p>';
} elseif ($tab === 'monitor') {
    $rows = BranchPerf::monitor();
    $late = count(array_filter($rows, fn($r) => ($r['days_behind'] ?? 0) > 1 && !$r['business_date']));
    echo '<div class="kpis">' . kpi('Branches', num(count($rows))) . kpi('Business day open', num(count(array_filter($rows, fn($r) => $r['business_date']))), '', 'info') . kpi('Behind on End of Day', num($late), '', $late ? 'bad' : 'ok')
        . kpi('Waiting for approval', num(array_sum(array_column($rows, 'pending_loans')) + array_sum(array_column($rows, 'pending_other'))), '', 'warn') . kpi('Overdue loans', num(array_sum(array_column($rows, 'overdue'))), '', 'bad') . '</div>';
    echo '<div class="card"><h2>Every branch at a glance</h2>';
    data_table(['name' => 'Branch', 'manager' => 'Manager', 'status_active' => ['Status', 'badge'], 'business_date' => ['Business date', 'date'], 'eod_status' => ['End of Day', 'badge'], 'last_closed' => ['Last closed', 'date'],
        'open_tills' => ['Open tills', 'num'], 'unreconciled' => ['Unreconciled', 'num'], 'variance' => ['Till variance', 'money'], 'pending_loans' => ['Loans to approve', 'num'], 'pending_other' => ['Other approvals', 'num'],
        'overdue' => ['Overdue loans', 'num'], 'last_activity' => ['Last activity', 'dt']], $rows, ['class' => 'nofilter']);
    echo '</div><p class="muted">Read-only. Approvals and End of Day happen in each branch.' . (can('compliance.view') ? ' <a href="' . e(url('compliance')) . '">Branch Compliance</a> lists the exceptions.' : '') . '</p>';
} elseif ($tab === 'transfers') {
    $rows = BranchPerf::interBranch($from, $to);
    echo '<div class="kpis">' . kpi('Transfers', num(count($rows))) . kpi('Completed', ugx(array_sum(array_map(fn($r) => $r['status'] === 'Completed' ? (int)$r['amount'] : 0, $rows)))) . kpi('Waiting for approval', num(count(array_filter($rows, fn($r) => $r['status'] === 'Pending'))), '', 'warn') . '</div>';
    echo '<div class="card"><h2>Money moved between branches</h2>';
    data_table(['requested_at' => ['Requested', 'dt'], 'from_branch' => 'From branch', 'from_account' => 'From account', 'to_branch' => 'To branch', 'to_account' => 'To account', 'amount' => ['Amount', 'money'], 'reason' => 'Reason', 'reference' => 'Reference',
        'status' => ['Status', 'badge'], 'requester' => 'Requested by', 'decider' => 'Decided by', 'decided_at' => ['Decided', 'dt'],
        'go' => ['', fn($r) => '<a class="btn sm" href="' . e(url('trace', ['type' => 'transfer', 'id' => $r['id']])) . '">Trace</a>']], $rows, ['class' => 'nofilter', 'empty' => 'No inter-branch transfers in this period.']);
    echo '<p class="muted">To send money to another branch, choose an account of that branch under Cashbook &rarr; Transfers &amp; withdrawals. It needs authorization within the approval limit, and the receiving branch is told when it is posted.</p></div>';
} elseif ($tab === 'move') {
    echo '<div class="card"><h2>Move a client to another branch</h2><p class="muted">The client, their documents and history move with them. A client with an open loan or application cannot be moved: loans stay with the branch that holds their cash and ledger. Audited.</p>';
    form_open(url('branchperf', ['a' => 'move', 'tab' => 'move']));
    $cl = [];
    foreach (rows('SELECT c.id, c.client_no, c.full_name, b.name AS branch FROM clients c JOIN branches b ON b.id = c.branch_id WHERE ' . branch_scope('c.branch_id') . ' ORDER BY c.full_name LIMIT 2000') as $c) $cl[$c['id']] = $c['full_name'] . ' · ' . $c['client_no'] . ' · ' . $c['branch'];
    field('client_id', 'Client', ['type' => 'select', 'options' => $cl, 'required' => true, 'span' => 2]);
    field('to_branch', 'Move to branch', ['type' => 'select', 'options' => all_branch_options(true), 'required' => true]);
    field('reason', 'Reason', ['required' => true, 'span' => 2]);
    echo '<div class="form-actions">'; submit_btn('Move client'); echo '</div>'; form_close();
    echo '</div>';
}
