<?php
$title = 'Expenses & cashbook';
$a = get('a');
$tab = get('tab', 'daily');

if ($a === 'receipt') post_action(function () {
    CashBook::receipt(parse_money(post('amount'), 'Amount'), post('category'), (int)post('account_id') ?: null, clean(post('reference')), clean(post('note')));
    return 'Receipt recorded in the cashbook.';
});
if ($a === 'transfer_request') post_action(function () {
    CashBook::requestTransfer((int)post('from'), (int)post('to'), parse_money(post('amount'), 'Amount'), clean(post('reason')), clean(post('reference')));
    return 'Transfer sent for authorization. Nothing moves until a manager authorizes it.';
});
if ($a === 'transfer_decide') post_action(function () {
    $ok = post('decision') === 'approve';
    CashBook::decideTransfer((int)post('id'), $ok, clean(post('note')));
    return $ok ? 'Transfer authorized and posted to both accounts.' : 'Transfer rejected.';
});
if ($a === 'add') post_action(function () {
    $id = Cash::addExpense($_POST);
    return 'Expense ' . val('SELECT expense_no FROM expenses WHERE id = ?', [$id]) . ' recorded (' . val('SELECT status FROM expenses WHERE id = ?', [$id]) . ').';
});
if ($a === 'approve') post_action(function () { Cash::approveExpense((int)post('id')); return 'Expense approved. It can now be paid from a till or account.'; });
if ($a === 'reject') post_action(function () { Cash::rejectExpense((int)post('id'), clean(post('reason'))); return 'Expense rejected.'; });
if ($a === 'pay') post_action(function () { Cash::pay((int)post('id')); return 'Expense paid.'; });
if ($a === 'reverse') post_action(function () { Cash::reverseExpense((int)post('id'), clean(post('reason'))); return 'Expense reversed (original retained).'; });
if ($a === 'category') post_action(function () {
    require_perm('settings.manage');
    $n = clean(post('name'));
    must($n !== '', 'Category name is required.');
    if (post('toggle')) { q('UPDATE expense_categories SET active = 1 - active WHERE id = ?', [(int)post('toggle')]); audit('Expense category toggled', 'Settings', 'expense_category', post('toggle')); return 'Category updated.'; }
    q('INSERT INTO expense_categories(name) VALUES (?)', [$n]);
    audit('Expense category added', 'Settings', 'expense_category', $n);
    return 'Category added.';
});

page_head('Expenses & cashbook', '', 'Loan principal is never treated as an expense, and repayments are split into principal, interest, fees and penalties.');
$tabs = ['daily' => 'Daily cashbook', 'expenses' => 'Expenses', 'new' => 'Record expense', 'receipt' => 'Other receipts', 'transfers' => 'Transfers & withdrawals', 'shortages' => 'Shortages & excess', 'cashbook' => 'All entries'];
if (!can('till.use') && !can('till.reconcile')) unset($tabs['receipt']);
if (!can('expense.create')) unset($tabs['new']);
if (can('settings.manage')) $tabs['categories'] = 'Categories';
tabs($tabs, $tab);

if ($tab === 'new') {
    if (!can('expense.create')) throw new AppError('You do not have permission to perform this action.');
    $cats = []; foreach (rows('SELECT id, name FROM expense_categories WHERE active = 1 ORDER BY name') as $c) $cats[$c['id']] = $c['name'];
    $lim = setting_int('expense_approval_limit');
    echo '<div class="card"><h2>Record an operating expense</h2><p class="muted">Expenses up to ' . ugx($lim) . ' are paid immediately; larger amounts wait for approval. Cash expenses come out of your open till.</p>';
    form_open(url('cashbook', ['a' => 'add', 'tab' => 'expenses']));
    echo token_field();
    field('category_id', 'Category', ['type' => 'select', 'options' => $cats, 'blank' => true, 'required' => true]);
    field('description', 'Description', ['required' => true, 'span' => 2]);
    field('amount', 'Amount (UGX)', ['type' => 'money', 'required' => true]);
    field('method', 'Paid by', ['type' => 'select', 'options' => array_combine(Payments::METHODS, Payments::METHODS)]);
    field('reference', 'Supporting reference (invoice / receipt no.)', ['span' => 2]);
    echo '<div class="form-actions">'; submit_btn('Save expense'); echo '</div>'; form_close(); echo '</div>';
}

if ($tab === 'expenses') {
    $from = get('from') ?: date('Y-m-d', strtotime('-30 days', strtotime(reporting_date()))); $to = get('to') ?: reporting_date(); $st = get('status'); $cat = (int)get('cat');
    $w = ['e.business_date BETWEEN ? AND ?', branch_scope('e.branch_id')]; $p = [$from, $to];
    if ($st !== '') { $w[] = 'e.status = ?'; $p[] = $st; }
    if ($cat) { $w[] = 'e.category_id = ?'; $p[] = $cat; }
    $cats = []; foreach (rows('SELECT id, name FROM expense_categories ORDER BY name') as $c) $cats[$c['id']] = $c['name'];
    $list = rows("SELECT e.*, c.name AS category, u.full_name AS by_name, a.full_name AS approver FROM expenses e JOIN expense_categories c ON c.id = e.category_id JOIN users u ON u.id = e.entered_by
                  LEFT JOIN users a ON a.id = e.approved_by WHERE " . implode(' AND ', $w) . ' ORDER BY e.id DESC LIMIT 500', $p);
    filter_bar(['from' => ['label' => 'From', 'type' => 'date'], 'to' => ['label' => 'To', 'type' => 'date'], 'cat' => ['label' => 'Category', 'type' => 'select', 'options' => $cats],
        'status' => ['label' => 'Status', 'type' => 'select', 'options' => array_combine($s = ['Pending', 'Approved', 'Paid', 'Rejected', 'Reversed'], $s)]], ['from' => $from, 'to' => $to, 'cat' => $cat ?: '', 'status' => $st], 'cashbook', ['tab' => 'expenses']);
    $paid = array_sum(array_map(fn($r) => $r['status'] === 'Paid' ? $r['amount'] : 0, $list));
    echo '<div class="kpis">' . kpi('Paid in period', ugx($paid), '', 'ok') . kpi('Pending / approved unpaid', ugx(array_sum(array_map(fn($r) => in_array($r['status'], ['Pending', 'Approved'], true) ? $r['amount'] : 0, $list))), '', 'warn') . '</div>';
    data_table(['expense_no' => 'No.', 'business_date' => ['Date', 'date'], 'category' => 'Category', 'description' => 'Description', 'amount' => ['Amount', 'money'], 'method' => 'Method', 'by_name' => 'Entered by', 'approver' => 'Approved by',
        'status' => ['Status', 'badge'],
        'act' => ['', function ($r) {
            $o = '';
            $f = fn($act, $label, $cls = '', $needReason = false, $conf = '') => '<form method="post" action="' . e(url('cashbook', ['a' => $act])) . '" style="display:inline-flex;gap:.2rem" ' . ($conf ? 'data-confirm="' . e($conf) . '"' : '') . '>' . csrf_field()
                . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">' . ($needReason ? '<input type="text" name="reason" placeholder="reason" required style="width:100px">' : '') . '<button class="btn sm ' . $cls . '">' . $label . '</button></form> ';
            if ($r['status'] === 'Pending' && can('expense.approve')) $o .= $f('approve', 'Approve') . $f('reject', 'Reject', 'danger', true);
            if ($r['status'] === 'Approved' && (can('expense.create') || can('till.use'))) $o .= $f('pay', 'Pay now', 'primary', false, 'Pay this expense now?');
            if ($r['status'] === 'Approved' && can('expense.approve')) $o .= $f('reject', 'Reject', 'danger', true);
            if ($r['status'] === 'Paid' && can('expense.approve')) $o .= $f('reverse', 'Reverse', 'danger', true, 'Reverse this expense? The original stays on record.');
            return $o;
        }]], $list, ['empty' => 'No expenses in this period.', 'totals' => ['amount']]);
}

if ($tab === 'daily') {
    $from = is_date(get('from')) ? get('from') : reporting_date(); $to = is_date(get('to')) ? get('to') : $from;
    $basis = isset(CashBook::BASES[get('basis')]) ? get('basis') : 'till';
    $only = branch_filter_ids((int)get('branch'));
    $book = CashBook::daily($from, $to, $basis, $only);
    $q = ['tab' => 'daily', 'from' => $from, 'to' => $to, 'basis' => $basis, 'branch' => get('branch')];
    $dl = '';
    if (can('report.export')) {
        $dl = '<details class="dl"><summary class="btn sm primary">' . icon('download', 14) . ' Download</summary><div class="dl-menu">';
        foreach (ReportRun::FORMATS as $fk => [$fl, $fi]) $dl .= '<a href="' . e(url('export', ['kind' => 'cashbook', 'format' => $fk, 'from' => $from, 'to' => $to, 'basis' => $basis, 'branch' => get('branch')])) . '">' . icon($fi, 15) . ' ' . e($fl) . '</a>';
        $dl .= '</div></details>';
    }
    echo '<div class="card"><div class="card-h"><h2>Daily cashbook</h2><span>' . $dl . '</span></div>';
    filter_bar(['from' => ['label' => 'From', 'type' => 'date'], 'to' => ['label' => 'To', 'type' => 'date'], 'basis' => ['label' => 'Cash shown', 'type' => 'select', 'options' => CashBook::BASES]]
        + (count(accessible_branch_ids()) > 1 ? ['branch' => ['label' => 'Branch', 'type' => 'select', 'all' => 'All my branches', 'options' => branch_options()]] : []), ['from' => $from, 'to' => $to, 'basis' => $basis, 'branch' => get('branch')], 'cashbook', ['tab' => 'daily']);
    if (!$book['days']) echo '<p class="muted">No cash movements in this period.</p>';
    elseif ($from === $to) {
        $d = $book['days'][0]; $t = fn(int $v) => num($v);
        $line = fn(string $label, int $v, string $cls = '') => '<tr class="' . $cls . '"><td>' . e($label) . '</td><td class="r">' . num($v) . '</td></tr>';
        echo '<div class="calc"><table><tr><th>Description</th><th class="r">Amount (UGX)</th></tr>' . $line('Opening balance', $d['opening'], 'tot')
            . $line('Loan repayments', $d['repayments']) . $line('Other cash receipts', $d['other_receipts']) . ($d['transfers_in'] ? $line('Transfers in', $d['transfers_in']) : '')
            . $line('Loan disbursements', $d['disbursements']) . $line('Operational expenses', $d['expenses']) . ($d['transfers_out'] ? $line('Transfers out', $d['transfers_out']) : '') . ($d['other_payments'] ? $line('Other cash payments', $d['other_payments']) : '')
            . $line('Expected closing balance', $d['closing'], 'tot');
        if ($d['counted'] !== null) echo $line('Cash actually counted', $d['counted']) . '<tr class="' . ((int)$d['difference'] ? 'tot' : '') . '"><td>' . ($d['difference'] < 0 ? 'Shortage' : ($d['difference'] > 0 ? 'Excess' : 'Difference')) . '</td><td class="r">' . ($d['difference'] > 0 ? '+' : '') . num((int)$d['difference']) . '</td></tr>';
        echo '</table></div><p class="muted">Receipts (loan repayments, other receipts, transfers in) add to the opening balance; payments (loan disbursements, expenses, transfers out) are taken off. The expected closing balance is worked out automatically' . ($basis === 'till' ? '; "counted" is what the cashiers declared when they closed their tills' : '') . '.</p>';
    } else {
        $rows = $book['days'];
        data_table(['date' => ['Date', 'date'], 'opening' => ['Opening', 'money'], 'repayments' => ['Loan repayments', 'money'], 'other_receipts' => ['Other receipts', 'money'], 'transfers_in' => ['Transfers in', 'money'], 'disbursements' => ['Disbursements', 'money'], 'expenses' => ['Expenses', 'money'],
            'transfers_out' => ['Transfers out', 'money'], 'other_payments' => ['Other payments', 'money'], 'closing' => ['Expected closing', 'money'], 'counted' => ['Counted', 'money'], 'difference' => ['Difference', 'money']], $rows,
            ['class' => 'nofilter', 'totals' => ['repayments', 'other_receipts', 'transfers_in', 'disbursements', 'expenses', 'transfers_out', 'other_payments']]);
        echo '<p class="muted">Opening balance of the period ' . ugx($book['opening']) . ' · expected closing balance ' . ugx($book['closing']) . '.</p>';
    }
    echo '</div>';
}

if ($tab === 'receipt') {
    $accOpts = [];
    if (can('till.reconcile')) foreach (rows('SELECT a.id, a.name, a.type, b.name AS branch FROM cash_accounts a JOIN branches b ON b.id = a.branch_id WHERE a.active = 1 AND ' . branch_scope('a.branch_id') . ' ORDER BY b.name, a.type, a.name') as $ac) $accOpts[$ac['id']] = $ac['branch'] . ' · ' . $ac['name'];
    echo '<div class="card"><h2>Record other cash received</h2><p class="muted">Money that is not a loan repayment: fees for forms or passbooks, membership, donations, bank interest, refunds, capital. Loan repayments are recorded on the Payments page.</p>';
    form_open(url('cashbook', ['a' => 'receipt', 'tab' => 'receipt']));
    field('category', 'What is it for', ['type' => 'select', 'options' => array_combine(CashBook::RECEIPT_CATEGORIES, CashBook::RECEIPT_CATEGORIES), 'required' => true, 'span' => 2]);
    field('amount', 'Amount (UGX)', ['type' => 'money', 'required' => true]);
    field('account_id', 'Received into', ['type' => 'select', 'options' => $accOpts, 'blank' => 'My till (cash)']);
    field('reference', 'Reference');
    field('note', 'Note', ['span' => 3]);
    echo '<div class="form-actions">'; submit_btn('Record receipt', 'primary', 'data-confirm="Record this receipt?"'); echo '</div>'; form_close(); echo '</div>';
    $rc = rows("SELECT m.business_date, m.created_at, m.description, m.amount, m.reference, a.name AS account, u.full_name AS by_name FROM cash_movements m LEFT JOIN cash_accounts a ON a.id = m.account_id LEFT JOIN users u ON u.id = m.user_id WHERE m.ref_type = 'other_receipt' AND " . branch_scope('m.branch_id') . ' ORDER BY m.id DESC LIMIT 100');
    echo '<div class="card"><h2>Recent other receipts</h2>';
    data_table(['business_date' => ['Date', 'date'], 'description' => 'Description', 'account' => ['Into', fn($r) => e($r['account'] ?: 'Till')], 'reference' => 'Reference', 'amount' => ['Amount', 'money'], 'by_name' => 'By'], $rc, ['class' => 'nofilter', 'empty' => 'None yet.', 'totals' => ['amount']]);
    echo '</div>';
}

if ($tab === 'transfers') {
    $accOpts = [];
    foreach (rows('SELECT a.id, a.name, a.type, b.name AS branch FROM cash_accounts a JOIN branches b ON b.id = a.branch_id WHERE a.active = 1 AND ' . branch_scope('a.branch_id') . ' ORDER BY b.name, a.type, a.name') as $ac) $accOpts[$ac['id']] = $ac['branch'] . ' · ' . $ac['name'] . ' · balance ' . ugx(Cash::accountBalance((int)$ac['id']));
    if (can('till.reconcile')) {
        echo '<div class="card"><h2>Request a transfer or withdrawal</h2><p class="muted">Move money between safes, banks and mobile-money wallets, including between branches (for example withdraw from the bank into the safe). A manager must authorize it before anything moves; above the Branch Manager limit it needs the COO.</p>';
        form_open(url('cashbook', ['a' => 'transfer_request', 'tab' => 'transfers']));
        field('from', 'From', ['type' => 'select', 'options' => $accOpts, 'required' => true, 'blank' => 'Select…', 'span' => 2]);
        field('to', 'To', ['type' => 'select', 'options' => $accOpts, 'required' => true, 'blank' => 'Select…', 'span' => 2]);
        field('amount', 'Amount (UGX)', ['type' => 'money', 'required' => true]);
        field('reference', 'Reference (cheque, slip or transaction no.)');
        field('reason', 'Reason', ['required' => true, 'span' => 2]);
        echo '<div class="form-actions">'; submit_btn('Send for authorization'); echo '</div>'; form_close(); echo '</div>';
    }
    $tr = rows("SELECT r.*, fa.name AS from_name, ta.name AS to_name, fb.name AS from_branch, tb.name AS to_branch, u.full_name AS req, d.full_name AS dec FROM cash_transfer_requests r JOIN cash_accounts fa ON fa.id = r.from_account_id JOIN cash_accounts ta ON ta.id = r.to_account_id
                JOIN branches fb ON fb.id = fa.branch_id JOIN branches tb ON tb.id = ta.branch_id JOIN users u ON u.id = r.requested_by LEFT JOIN users d ON d.id = r.decided_by WHERE (" . branch_scope('fa.branch_id') . ' OR ' . branch_scope('ta.branch_id') . ') ORDER BY r.id DESC LIMIT 100');
    echo '<div class="card"><h2>Transfers and withdrawals</h2>';
    data_table(['requested_at' => ['Requested', 'dt'], 'from' => ['From', fn($r) => e($r['from_branch'] . ' · ' . $r['from_name'])], 'to' => ['To', fn($r) => e($r['to_branch'] . ' · ' . $r['to_name'])], 'amount' => ['Amount', 'money'], 'reason' => 'Reason', 'req' => 'Requested by', 'required_authority' => 'Authority needed', 'status' => ['Status', 'badge'],
        'act' => ['', function ($r) {
            if ($r['status'] !== 'Pending') return e(trim(($r['dec'] ?? '') . ' ' . ($r['decision_note'] ?? '')));
            if (!can('expense.approve') || (int)$r['requested_by'] === (int)uid()) return '<span class="muted">awaiting an independent approver</span>';
            $f = fn($act, $label, $cls, $needNote) => '<form method="post" action="' . e(url('cashbook', ['a' => 'transfer_decide', 'tab' => 'transfers'])) . '" style="display:inline-flex;gap:.2rem">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><input type="hidden" name="decision" value="' . $act . '">' . ($needNote ? '<input type="text" name="note" placeholder="reason" required style="width:100px">' : '') . '<button class="btn sm ' . $cls . '">' . $label . '</button></form>';
            return $f('approve', 'Authorize', 'primary', false) . $f('reject', 'Reject', 'danger', true);
        }]], $tr, ['class' => 'nofilter', 'empty' => 'No transfers yet.']);
    echo '</div>';
}

if ($tab === 'shortages') {
    $from = is_date(get('from')) ? get('from') : date('Y-m-01', strtotime(reporting_date())); $to = is_date(get('to')) ? get('to') : reporting_date();
    $only = branch_filter_ids((int)get('branch'));
    $vr = CashBook::variances($from, $to, $only);
    $dl = '';
    if (can('report.export')) {
        $dl = '<details class="dl"><summary class="btn sm primary">' . icon('download', 14) . ' Download</summary><div class="dl-menu">';
        foreach (ReportRun::FORMATS as $fk => [$fl, $fi]) $dl .= '<a href="' . e(url('export', ['kind' => 'cashvariance', 'format' => $fk, 'from' => $from, 'to' => $to, 'branch' => get('branch')])) . '">' . icon($fi, 15) . ' ' . e($fl) . '</a>';
        $dl .= '</div></details>';
    }
    echo '<div class="card"><div class="card-h"><h2>Cash shortages and excess</h2><span>' . $dl . '</span></div>';
    filter_bar(['from' => ['label' => 'From', 'type' => 'date'], 'to' => ['label' => 'To', 'type' => 'date']] + (count(accessible_branch_ids()) > 1 ? ['branch' => ['label' => 'Branch', 'type' => 'select', 'all' => 'All my branches', 'options' => branch_options()]] : []), ['from' => $from, 'to' => $to, 'branch' => get('branch')], 'cashbook', ['tab' => 'shortages']);
    echo '<div class="kpis">' . kpi('Shortages', ugx($vr['shortage']), 'counted less than expected', $vr['shortage'] ? 'bad' : 'ok') . kpi('Excess', ugx($vr['excess']), 'counted more than expected', $vr['excess'] ? 'warn' : '') . kpi('Net', ugx($vr['net']), 'excess minus shortages', $vr['net'] < 0 ? 'bad' : '') . kpi('Tills with a difference', num(count($vr['rows']))) . '</div>';
    data_table(['business_date' => ['Date', 'date'], 'session_no' => 'Till', 'cashier' => 'Cashier', 'branch' => 'Branch', 'expected_cash' => ['Expected', 'money'], 'counted_cash' => ['Counted', 'money'], 'variance' => ['Difference', fn($r) => ((int)$r['variance'] < 0 ? '<span class="neg">' : '') . ($r['variance'] > 0 ? '+' : '') . num((int)$r['variance']) . ((int)$r['variance'] < 0 ? '</span>' : '')],
        'kind' => ['', fn($r) => badge((int)$r['variance'] < 0 ? 'Shortage' : 'Excess')], 'status' => ['Status', 'badge'], 'variance_reason' => 'Explanation'], $vr['rows'], ['class' => 'nofilter', 'empty' => 'No shortages or excess in this period.']);
    echo '</div>';
}

if ($tab === 'cashbook') {
    $from = get('from') ?: date('Y-m-d', strtotime('-7 days', strtotime(reporting_date()))); $to = get('to') ?: reporting_date(); $meth = get('method'); $cat = get('category');
    $w = ['m.business_date BETWEEN ? AND ?', branch_scope('m.branch_id')]; $p = [$from, $to];
    if ($meth !== '') { $w[] = 'm.method = ?'; $p[] = $meth; }
    if ($cat !== '') { $w[] = 'm.category = ?'; $p[] = $cat; }
    $mv = rows("SELECT m.*, u.full_name AS by_name, s.session_no, a.name AS account FROM cash_movements m LEFT JOIN users u ON u.id = m.user_id LEFT JOIN cashier_sessions s ON s.id = m.session_id
                LEFT JOIN cash_accounts a ON a.id = m.account_id WHERE " . implode(' AND ', $w) . ' ORDER BY m.id DESC LIMIT 1000', $p);
    filter_bar(['from' => ['label' => 'From', 'type' => 'date'], 'to' => ['label' => 'To', 'type' => 'date'], 'method' => ['label' => 'Method', 'type' => 'select', 'options' => array_combine(Payments::METHODS, Payments::METHODS)],
        'category' => ['label' => 'Category', 'type' => 'select', 'options' => array_combine($c = ['float', 'collection', 'disbursement', 'expense', 'transfer', 'reversal', 'adjustment'], $c)]], ['from' => $from, 'to' => $to, 'method' => $meth, 'category' => $cat], 'cashbook', ['tab' => 'cashbook']);
    $sum = rows("SELECT category, method, SUM(CASE WHEN direction = 1 THEN amount ELSE 0 END) AS money_in, SUM(CASE WHEN direction = -1 THEN amount ELSE 0 END) AS money_out
                 FROM cash_movements m WHERE " . implode(' AND ', $w) . ' GROUP BY category, method ORDER BY category, method', $p);
    $labels = ['collection' => 'Loan repayments received', 'disbursement' => 'Loan disbursements (net released)', 'expense' => 'Operating expenses', 'float' => 'Opening floats', 'transfer' => 'Transfers', 'reversal' => 'Reversals', 'adjustment' => 'Other (refunds)'];
    foreach ($sum as &$s) $s['label'] = $labels[$s['category']] ?? $s['category'];
    unset($s);
    echo '<div class="grid g2"><div class="card"><h2>Summary by type</h2>';
    data_table(['label' => 'Type', 'method' => 'Method', 'money_in' => ['In', 'money'], 'money_out' => ['Out', 'money']], $sum, ['class' => 'nofilter', 'totals' => ['money_in', 'money_out'], 'empty' => 'No movements.']);
    echo '</div><div class="card"><h2>Account balances (all time)</h2>';
    $bal = rows("SELECT b.name AS branch, a.name, a.type, COALESCE(SUM(m.direction*m.amount),0) AS balance FROM cash_accounts a JOIN branches b ON b.id = a.branch_id LEFT JOIN cash_movements m ON m.account_id = a.id
                 WHERE " . branch_scope('a.branch_id') . " GROUP BY a.id, b.name, a.name, a.type ORDER BY a.id");
    data_table(['branch' => 'Branch', 'name' => 'Account', 'type' => 'Type', 'balance' => ['Net movements', 'money']], $bal, ['class' => 'nofilter']);
    echo '<p class="muted" style="margin-top:.5rem">Till cash is tracked per cashier session (Cashier & Till). Principal, interest, fees and penalties stay separate in the loan ledger and reports.</p></div></div>';
    echo '<div class="card"><h2>Cashbook entries</h2>';
    data_table(['business_date' => ['Business date', 'date'], 'created_at' => ['Time', 'dt'], 'category' => 'Type', 'description' => 'Description', 'method' => 'Method', 'session_no' => 'Till', 'account' => 'Account', 'reference' => 'Reference',
        'in' => ['In', fn($r) => $r['direction'] == 1 ? num($r['amount']) : '', 'r'], 'out' => ['Out', fn($r) => $r['direction'] == -1 ? num($r['amount']) : '', 'r'], 'cash' => ['Cash?', fn($r) => $r['is_cash'] ? 'cash' : 'non-cash'], 'by_name' => 'By'], $mv, ['empty' => 'No movements in this period.']);
    echo '</div>';
}

if ($tab === 'categories' && can('settings.manage')) {
    echo '<div class="grid g2"><div class="card"><h2>Expense categories</h2>';
    $cs = rows('SELECT * FROM expense_categories ORDER BY name');
    data_table(['name' => 'Category', 'active' => ['Status', fn($r) => $r['active'] ? badge('Active') : badge('Archived')],
        'act' => ['', fn($r) => '<form method="post" action="' . e(url('cashbook', ['a' => 'category', 'tab' => 'categories'])) . '">' . csrf_field() . '<input type="hidden" name="name" value="x"><input type="hidden" name="toggle" value="' . (int)$r['id'] . '"><button class="btn sm">' . ($r['active'] ? 'Deactivate' : 'Activate') . '</button></form>']], $cs, ['class' => 'nofilter']);
    echo '</div><div class="card"><h2>Add category</h2>';
    form_open(url('cashbook', ['a' => 'category', 'tab' => 'categories']), ['attrs' => 'style="grid-template-columns:1fr"']);
    field('name', 'Category name', ['required' => true]); echo '<div class="form-actions">'; submit_btn('Add'); echo '</div>'; form_close();
    echo '</div></div>';
}
