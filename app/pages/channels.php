<?php
/** Bank and mobile-money management: accounts, deposits and withdrawals, channel reports and transaction references. */
$title = 'Bank & Mobile Money';
$a = get('a');
$tab = get('tab', 'overview');
$manage = can_any('settings.manage|till.reconcile');

if ($a === 'register') post_action(function () {
    $id = Channels::register($_POST);
    return ['Account registered.', url('channels', ['tab' => 'overview'])];
});
if ($a === 'update') post_action(function () {
    Channels::update((int)get('id'), $_POST);
    return ['Account details saved.', url('channels', ['tab' => 'overview'])];
});
if ($a === 'close') post_action(function () { Channels::setActive((int)post('id'), false); return ['Account closed.', url('channels')]; });
if ($a === 'reopen') post_action(function () { Channels::setActive((int)post('id'), true); return ['Account reopened.', url('channels')]; });
if ($a === 'record') post_action(function () {
    Channels::record((int)post('account_id'), post('kind'), parse_money(post('amount'), 'Amount'), clean(post('reason')), clean(post('reference')));
    return ['Entry recorded.', url('channels', ['tab' => 'entries'])];
});

page_head('Bank & mobile money', btn('Reconcile statements', url('bankrecon')), 'The bank accounts, mobile-money collection accounts and safes the institution uses, what went through them, and how each is reconciled.');
$tabs = ['overview' => 'Accounts', 'entries' => 'Deposits & withdrawals', 'report' => 'Channel report', 'references' => 'Transaction references'];
if ($manage) $tabs['register'] = 'Register an account';
tabs($tabs, $tab);

$provOpts = array_combine(Channels::MOBILE_PROVIDERS, Channels::MOBILE_PROVIDERS);
if ($tab === 'overview') {
    $ov = Channels::overview();
    $tot = fn(string $t) => array_sum(array_map(fn($r) => $r['type'] === $t ? $r['balance'] : 0, $ov));
    echo '<div class="kpis">' . kpi('Bank accounts', ugx($tot('bank')), count(array_filter($ov, fn($r) => $r['type'] === 'bank')) . ' account(s)') . kpi('Mobile-money accounts', ugx($tot('mobile')), count(array_filter($ov, fn($r) => $r['type'] === 'mobile')) . ' account(s)')
        . kpi('Safes', ugx($tot('safe')), count(array_filter($ov, fn($r) => $r['type'] === 'safe')) . ' safe(s)') . '</div>';
    echo '<div class="card"><h2>Registered accounts</h2>';
    data_table(['branch' => 'Branch', 'name' => 'Account', 'type' => ['Kind', fn($r) => e(Channels::TYPES[$r['type']] ?? $r['type'])], 'provider' => 'Bank / network', 'account_no' => 'Account / wallet no.', 'account_name' => 'Holder', 'balance' => ['Balance', 'money'], 'last_move' => ['Last movement', 'date'],
        'reconciled' => ['Reconciled to', fn($r) => $r['reconciled'] === 'n/a' ? '<span class="muted">—</span>' : ($r['reconciled'] === 'never' ? badge('Pending') . ' never' : e(fmt_date($r['reconciled']))) . ($r['open_lines'] ? ' · ' . (int)$r['open_lines'] . ' line(s) open' : '')],
        'act' => ['', fn($r) => ($r['type'] !== 'safe' ? '<a class="btn sm" href="' . e(url('bankrecon', ['account' => $r['id']])) . '">Reconcile</a> ' : '') . ($manage ? '<a class="btn sm" href="' . e(url('channels', ['tab' => 'register', 'id' => $r['id']])) . '">Edit</a>' : '')]], $ov, ['class' => 'nofilter', 'empty' => 'No accounts yet.']);
    echo '</div>';
    $closed = rows('SELECT a.*, b.name AS branch FROM cash_accounts a JOIN branches b ON b.id = a.branch_id WHERE a.active = 0 AND ' . branch_scope('a.branch_id') . ' ORDER BY b.name, a.name');
    if ($closed && $manage) {
        echo '<div class="card"><h2>Closed accounts</h2>';
        data_table(['branch' => 'Branch', 'name' => 'Account', 'provider' => 'Bank / network', 'act' => ['', fn($r) => '<form method="post" action="' . e(url('channels', ['a' => 'reopen'])) . '">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn sm" type="submit">Reopen</button></form>']], $closed, ['class' => 'nofilter']);
        echo '</div>';
    }
}

if ($tab === 'register' && $manage) {
    $eid = (int)get('id');
    $acc = $eid ? row('SELECT * FROM cash_accounts WHERE id = ?', [$eid]) : null;
    if ($acc) assert_branch((int)$acc['branch_id']);
    $v = fn(string $k, $d = '') => $acc[$k] ?? $d;
    echo '<div class="card"><h2>' . ($acc ? 'Edit ' . e($acc['name']) : 'Register an account') . '</h2>';
    form_open(url('channels', $acc ? ['a' => 'update', 'id' => $eid] : ['a' => 'register']));
    if (!$acc) {
        field('type', 'Kind of account', ['type' => 'select', 'options' => Channels::TYPES, 'required' => true, 'span' => 2]);
        field('branch_id', 'Branch', ['type' => 'select', 'options' => branch_options(), 'value' => branch_id()]);
    }
    field('name', 'Account name', ['value' => $v('name'), 'required' => true, 'span' => 2, 'placeholder' => 'e.g. Stanbic Operations, MTN Collections']);
    field('provider', 'Bank or mobile-money network', ['value' => $v('provider'), 'placeholder' => 'e.g. Stanbic Bank, MTN Mobile Money', 'attrs' => 'list="prov-list"']);
    echo '<datalist id="prov-list">' . implode('', array_map(fn($p) => '<option value="' . e($p) . '">', Channels::MOBILE_PROVIDERS)) . '</datalist>';
    field('account_no', 'Account number / wallet number', ['value' => $v('account_no')]);
    field('account_name', 'Account holder name', ['value' => $v('account_name'), 'span' => 2]);
    if (!$acc) field('opening_balance', 'Opening balance (UGX)', ['type' => 'money', 'help' => 'The balance at go-live. Leave blank for an account that starts empty.']);
    field('notes', 'Notes', ['type' => 'textarea', 'value' => $v('notes'), 'span' => 4]);
    echo '<div class="form-actions">'; submit_btn($acc ? 'Save changes' : 'Register account'); echo '</div>'; form_close();
    if ($acc && $acc['active']) echo '<form method="post" action="' . e(url('channels', ['a' => 'close'])) . '" data-confirm="Close this account? It must hold nothing." style="margin-top:.8rem">' . csrf_field() . '<input type="hidden" name="id" value="' . $eid . '"><button class="btn danger" type="submit">Close this account</button></form>';
    echo '</div>';
}

if ($tab === 'entries') {
    $accs = Channels::accounts();
    $opts = []; foreach ($accs as $r) $opts[$r['id']] = $r['branch'] . ' · ' . $r['name'] . ' · balance ' . ugx(Cash::accountBalance((int)$r['id']));
    if (can('till.reconcile')) {
        echo '<div class="card"><h2>Record a deposit, withdrawal or charge</h2><p class="muted">Money arriving in or leaving an account without a till: a deposit, a bank withdrawal, a bank or mobile-money charge, capital or the opening balance. Loan repayments and disbursements through bank or mobile money are recorded on their own screens and appear here automatically. A bank withdrawal that fills the safe is a transfer: use Expenses &amp; cashbook → Transfers.</p>';
        form_open(url('channels', ['a' => 'record', 'tab' => 'entries']));
        field('account_id', 'Account', ['type' => 'select', 'options' => $opts, 'required' => true, 'blank' => 'Select…', 'span' => 2]);
        field('kind', 'What is it', ['type' => 'select', 'options' => Channels::KINDS, 'required' => true]);
        field('amount', 'Amount (UGX)', ['type' => 'money', 'required' => true]);
        field('reference', 'Transaction reference', ['help' => 'Slip, cheque or mobile-money transaction ID. Needed for deposits and withdrawals.']);
        field('reason', 'Reason', ['required' => true, 'span' => 3]);
        echo '<div class="form-actions">'; submit_btn('Record entry'); echo '</div>'; form_close(); echo '</div>';
    }
    $mv = rows("SELECT m.*, a.name AS account, a.type AS atype, u.full_name AS by_name FROM cash_movements m JOIN cash_accounts a ON a.id = m.account_id LEFT JOIN users u ON u.id = m.user_id WHERE a.type IN ('bank','mobile') AND " . branch_scope('m.branch_id') . ' ORDER BY m.id DESC LIMIT 150');
    $kindOf = function (array $r): string {
        if ($r['ref_type'] === 'account_funding') return ['deposit' => 'Deposit', 'withdrawal' => 'Withdrawal', 'charge' => 'Charge', 'capital' => 'Capital', 'opening' => 'Opening balance'][$r['reference']] ?? 'Account entry';
        return ['collection' => 'Loan repayment', 'disbursement' => 'Loan disbursement', 'expense' => 'Expense', 'transfer' => 'Transfer', 'reversal' => 'Reversal'][$r['category']] ?? ($r['ref_type'] === 'other_receipt' ? 'Other receipt' : 'Entry');
    };
    echo '<div class="card"><h2>Recent bank and mobile-money movements</h2>';
    data_table(['business_date' => ['Date', 'date'], 'account' => 'Account', 'kind' => ['Type', fn($r) => e($kindOf($r))], 'description' => 'Description', 'txn_ref' => ['Reference', fn($r) => e((string)($r['txn_ref'] ?: $r['reference']))],
        'in' => ['In', fn($r) => $r['direction'] == 1 ? num($r['amount']) : '', 'r'], 'out' => ['Out', fn($r) => $r['direction'] == -1 ? num($r['amount']) : '', 'r'], 'by_name' => 'By'], $mv, ['class' => 'nofilter', 'empty' => 'No movements yet.']);
    echo '</div>';
}

if ($tab === 'report') {
    $from = is_date(get('from')) ? get('from') : date('Y-m-01', strtotime(reporting_date())); $to = is_date(get('to')) ? get('to') : reporting_date();
    $only = branch_filter_ids((int)get('branch'));
    $rp = Channels::report($from, $to, $only);
    $dl = '';
    if (can('report.export')) {
        $dl = '<details class="dl"><summary class="btn sm primary">' . icon('download', 14) . ' Download</summary><div class="dl-menu">';
        foreach (ReportRun::FORMATS as $fk => [$fl, $fi]) $dl .= '<a href="' . e(url('export', ['kind' => 'channelreport', 'format' => $fk, 'from' => $from, 'to' => $to, 'branch' => get('branch')])) . '">' . icon($fi, 15) . ' ' . e($fl) . '</a>';
        $dl .= '</div></details>';
    }
    echo '<div class="card"><div class="card-h"><h2>Payment channel report</h2><span>' . $dl . '</span></div>';
    filter_bar(['from' => ['label' => 'From', 'type' => 'date'], 'to' => ['label' => 'To', 'type' => 'date']] + (count(accessible_branch_ids()) > 1 ? ['branch' => ['label' => 'Branch', 'type' => 'select', 'all' => 'All my branches', 'options' => branch_options()]] : []), ['from' => $from, 'to' => $to, 'branch' => get('branch')], 'channels', ['tab' => 'report']);
    echo '<h3>By bank / network</h3>';
    data_table(['provider' => 'Bank / network', 'accounts' => ['Accounts', 'num'], 'collections' => ['Loan repayments in', 'money'], 'deposits' => ['Deposits & capital in', 'money'], 'disbursements' => ['Loan disbursements out', 'money'], 'expenses' => ['Expenses out', 'money'], 'withdrawals' => ['Withdrawals out', 'money'], 'closing' => ['Balance at the end', 'money']],
        $rp['providers'], ['class' => 'nofilter', 'totals' => ['collections', 'deposits', 'disbursements', 'expenses', 'withdrawals', 'closing'], 'empty' => 'No bank or mobile-money accounts.']);
    echo '<h3>By account</h3>';
    data_table(['account' => 'Account', 'branch' => 'Branch', 'opening' => ['Opening', 'money'], 'collections' => ['Repayments', 'money'], 'other_receipts' => ['Other receipts', 'money'], 'deposits' => ['Deposits', 'money'], 'transfers_in' => ['Transfers in', 'money'], 'disbursements' => ['Disbursements', 'money'], 'expenses' => ['Expenses', 'money'],
        'withdrawals' => ['Withdrawals', 'money'], 'charges' => ['Charges', 'money'], 'transfers_out' => ['Transfers out', 'money'], 'closing' => ['Closing', 'money']], $rp['accounts'], ['class' => 'nofilter', 'totals' => ['collections', 'other_receipts', 'deposits', 'transfers_in', 'disbursements', 'expenses', 'withdrawals', 'charges', 'transfers_out']]);
    echo '</div>';
}

if ($tab === 'references') {
    $q = get('q');
    $from = is_date(get('from')) ? get('from') : date('Y-m-01', strtotime(reporting_date())); $to = is_date(get('to')) ? get('to') : reporting_date();
    echo '<div class="card"><h2>Find a transaction reference</h2>';
    filter_bar(['q' => ['label' => 'Reference', 'placeholder' => 'Transaction ID, slip or cheque number']], ['q' => $q], 'channels', ['tab' => 'references']);
    if ($q !== '') {
        $hits = Channels::findReference($q);
        data_table(['source' => 'Where', 'reference' => 'Reference', 'date' => ['Date', 'date'], 'amount' => ['Amount', 'money'], 'detail' => 'Detail'], $hits, ['class' => 'nofilter', 'empty' => 'No transaction uses this reference.', 'link' => fn($r) => $r['url']]);
    } else echo '<p class="muted">Type part of a reference to see every payment, disbursement, expense, account entry and bank statement line that carries it.</p>';
    echo '</div>';
    $is = Channels::issues($from, $to);
    echo '<div class="card"><h2>Reference checks</h2>';
    filter_bar(['from' => ['label' => 'From', 'type' => 'date'], 'to' => ['label' => 'To', 'type' => 'date']], ['from' => $from, 'to' => $to], 'channels', ['tab' => 'references']);
    echo '<div class="kpis">' . kpi('References used more than once', num(count($is['duplicates'])), 'across non-cash transactions', $is['duplicates'] ? 'bad' : 'ok') . kpi('Non-cash expenses without a reference', num(count($is['missing'])), '', $is['missing'] ? 'warn' : 'ok') . '</div>';
    echo '<h3>Used more than once</h3>';
    data_table(['reference' => 'Reference', 'count' => ['Times', 'num'], 'source' => 'Where', 'date' => ['Date', 'date'], 'amount' => ['Amount', 'money'], 'detail' => 'Detail'], $is['duplicates'], ['class' => 'nofilter', 'empty' => 'No reference is used twice.']);
    echo '<h3>Paid without a reference</h3>';
    data_table(['source' => 'Where', 'date' => ['Date', 'date'], 'amount' => ['Amount', 'money'], 'detail' => 'Detail'], $is['missing'], ['class' => 'nofilter', 'empty' => 'Every non-cash payment carries a reference.']);
    echo '</div>';
}
