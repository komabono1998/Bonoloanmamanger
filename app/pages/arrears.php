<?php
$title = 'Arrears & defaulters';
foreach (accessible_branch_ids() as $__b) Loans::refreshStatusesCached((int)$__b);
$asOf = reporting_date();
$a = get('a');
$tab = get('tab', 'dashboard');
Recovery::evaluatePromises();

if ($a === 'followup') post_action(function () {
    Recovery::logAction((int)post('loan_id'), $_POST);
    return 'Follow-up recorded. (Contact or a promise does not change the overdue/default classification.)';
});
if ($a === 'assign') post_action(function () {
    Recovery::assign((int)post('loan_id'), (int)post('officer_id'), post('note'));
    return 'Recovery officer assigned.';
});
if ($a === 'sms') post_action(function () {
    require_perm('arrears.manage');
    $lid = (int)post('loan_id');
    Loans::get($lid);
    must(Sms::enabled(), 'SMS notifications are switched off (Settings → SMS Notifications).');
    Sms::loanEvent('overdue', $lid);
    Recovery::logAction($lid, ['type' => 'SMS Sent', 'contact_person' => 'Client', 'notes' => 'Overdue reminder sent by SMS']);
    return 'The overdue reminder was queued for the client.';
});
if ($a === 'guarantor_sms') post_action(function () {
    require_perm('arrears.manage');
    $lid = (int)post('loan_id'); $gid = (int)post('guarantor_id');
    must((bool)val("SELECT COUNT(*) FROM loan_guarantors WHERE loan_id = ? AND guarantor_id = ? AND status = 'Active'", [$lid, $gid]), 'That person does not guarantee this loan.');
    Loans::get($lid);
    must(Sms::enabled(), 'SMS notifications are switched off (Settings → SMS Notifications).');
    must(Sms::guarantorNotice($lid, $gid), 'The notice could not be queued: the guarantor has no valid phone number.');
    Recovery::logAction($lid, ['type' => 'Guarantor Contacted', 'contact_person' => 'Guarantor', 'guarantor_id' => $gid, 'notes' => 'Overdue notice sent to the guarantor by SMS']);
    return 'The notice was queued for the guarantor.';
});
if ($a === 'accrue') {
    post_action(function () use ($asOf) {
        must(can('penalty.adjust') || can('eod.manage'), 'You do not have permission to perform this action.');
        must(current_bd() !== null, 'No business day is open.');
        $n = Penalty::accrue($asOf, branch_id());
        return $n ? "$n daily penalty entr" . ($n === 1 ? 'y' : 'ies') . ' posted.' : 'Nothing to accrue — penalties are up to date (or the rule is not enabled).';
    });
}

$defDays = setting_int('default_after_days');
page_head('Arrears & defaulters', '', 'Overdue loans as at business date ' . fmt_date($asOf) . '. Defaulted = overdue by more than ' . $defDays . ' days (configurable).');
if (setting('penalty_enabled') !== '1') echo '<div class="notice">Penalties are <b>not active</b>. The documented 3.5% daily penalty must be confirmed by management (Settings → Penalties) before it applies to newly approved loans.</div>';
tabs(['dashboard' => 'Dashboard', 'arrears' => 'Overdue loans', 'defaulters' => 'Defaulters', 'ageing' => 'Ageing report', 'tasks' => 'My recovery work', 'penalties' => 'Penalties', 'followups' => 'Recovery history'], $tab);

$baseSql = "SELECT l.id, l.loan_no, c.full_name, c.phone, l.due_date, l.overdue_since, " . sql_daydiff('?', 'l.overdue_since') . " AS days, b.principal_out, b.interest_out, b.penalty_out, b.total_out,
            b.last_payment_date, u.full_name AS officer, ru.full_name AS recovery, l.collection_status, l.status
            FROM loans l JOIN clients c ON c.id = l.client_id JOIN v_loan_balances b ON b.loan_id = l.id JOIN users u ON u.id = l.officer_id LEFT JOIN users ru ON ru.id = l.recovery_officer_id WHERE l.status = 'Overdue' AND " . branch_scope('l.branch_id') . loan_scope('l');
$cols = ['loan_no' => 'Loan', 'full_name' => 'Client', 'phone' => 'Contact', 'due_date' => ['Due', 'date'], 'days' => ['Days overdue', 'num'], 'principal_out' => ['Principal', 'money'], 'interest_out' => ['Interest', 'money'],
    'penalty_out' => ['Penalty', 'money'], 'total_out' => ['Total owed', 'money'], 'last_payment_date' => ['Last payment', 'date'], 'officer' => 'Loan officer', 'recovery' => 'Recovery officer', 'collection_status' => ['Collection status', 'badge']];

if ($tab === 'dashboard') {
    $dsh = Recovery::dashboard();
    echo '<div class="kpis">' . kpi('Overdue portfolio', ugx($dsh['overdue_total']), 'principal, interest, penalties and fees owed on overdue loans', $dsh['overdue_total'] ? 'bad' : 'ok')
        . kpi('Clients affected', num($dsh['affected_clients']), num($dsh['overdue_loans']) . ' overdue loan(s)', $dsh['affected_clients'] ? 'bad' : 'ok')
        . kpi('Portfolio at risk (over 30 days)', $dsh['par30'] . '%', 'of the outstanding principal', $dsh['par30'] > 10 ? 'bad' : ($dsh['par30'] > 5 ? 'warn' : 'ok'))
        . kpi('Portfolio at risk (over 90 days)', $dsh['par90'] . '%', 'of the outstanding principal', $dsh['par90'] > 5 ? 'bad' : ($dsh['par90'] > 0 ? 'warn' : 'ok'))
        . kpi('Principal overdue', ugx($dsh['overdue_principal']), 'of ' . ugx($dsh['portfolio']) . ' outstanding')
        . kpi('Promises due today', num($dsh['promises_today']), 'payments promised for today', $dsh['promises_today'] ? 'warn' : '')
        . kpi('Promises broken (30 days)', num($dsh['promises_broken']), 'not kept by the promised date', $dsh['promises_broken'] ? 'bad' : '')
        . kpi('No recovery officer', num($dsh['unassigned']), 'overdue loans not assigned', $dsh['unassigned'] ? 'warn' : '')
        . kpi('Follow-ups due', num($dsh['actions_due']), 'loans with a next action due', $dsh['actions_due'] ? 'warn' : '') . '</div>';
    echo '<div class="card"><h2>Arrears ageing</h2>';
    data_table(['bucket' => 'Days past due', 'class' => ['Risk class', 'badge'], 'loans' => ['Loans', 'num'], 'clients' => ['Clients', 'num'], 'principal' => ['Principal', 'money'], 'total' => ['Total owed', 'money'], 'share' => ['% of portfolio', fn($r) => e($r['share']) . '%']],
        $dsh['ageing'], ['class' => 'nofilter']);
    echo '<p class="muted">Days past due is counted from the first instalment that was missed. "Current" loans are up to date. The risk class is the institution\'s internal classification by days past due.</p></div>';
    echo '<div class="grid g2"><div class="card"><h2>By recovery officer</h2>';
    data_table(['officer' => 'Officer', 'loans' => ['Overdue loans', 'num'], 'total' => ['Total owed', 'money']], $dsh['by_officer'], ['class' => 'nofilter', 'empty' => 'No overdue loans.']);
    echo '</div><div class="card"><h2>By branch</h2>';
    data_table(['branch' => 'Branch', 'loans' => ['Overdue loans', 'num'], 'clients' => ['Clients', 'num'], 'total' => ['Total owed', 'money']], $dsh['by_branch'], ['class' => 'nofilter', 'empty' => 'No overdue loans.']);
    echo '</div></div>';
}

if ($tab === 'tasks') {
    $mine = Recovery::tasks((int)uid());
    echo '<div class="card"><h2>My recovery work</h2><p class="muted">Overdue loans assigned to you, with what needs doing first.</p>';
    data_table(['loan_no' => 'Loan', 'full_name' => 'Client', 'phone' => 'Phone', 'days' => ['Days past due', 'num'], 'class' => ['Class', 'badge'], 'total_out' => ['Owed', 'money'], 'last_contact' => ['Last contact', 'date'], 'promise_date' => ['Promise due', 'date'], 'due' => ['Needs', 'badge']],
        $mine, ['class' => 'nofilter', 'empty' => 'No loans are assigned to you.', 'link' => fn($r) => url('arrears', ['tab' => 'followups', 'loan_id' => $r['id']])]);
    echo '</div>';
}

if ($tab === 'arrears' || $tab === 'defaulters') {
    $rows = rows($baseSql . ($tab === 'defaulters' ? ' AND ' . sql_daydiff('?', 'l.overdue_since') . ' > ?' : '') . ' ORDER BY l.overdue_since',
        $tab === 'defaulters' ? [$asOf, $asOf, $defDays] : [$asOf]);
    $tt = array_sum(array_column($rows, 'total_out'));
    echo '<div class="kpis">' . kpi($tab === 'defaulters' ? 'Defaulted loans' : 'Overdue loans', num(count($rows)), '', 'bad') . kpi('Total at risk', ugx($tt), '', 'bad') . kpi('Principal at risk', ugx(array_sum(array_column($rows, 'principal_out')))) . '</div>';
    data_table($cols, $rows, ['link' => fn($r) => url('arrears', ['tab' => 'followups', 'loan_id' => $r['id']]), 'empty' => 'No overdue loans. 🎉', 'totals' => ['principal_out', 'interest_out', 'penalty_out', 'total_out']]);
}

if ($tab === 'ageing') {
    $ag = Recovery::ageing();
    echo '<div class="card"><h2>Arrears ageing</h2>';
    data_table(['bucket' => 'Days past due', 'class' => ['Risk class', 'badge'], 'loans' => ['Loans', 'num'], 'clients' => ['Clients', 'num'], 'principal' => ['Principal', 'money'], 'interest' => ['Interest', 'money'], 'penalty' => ['Penalty', 'money'], 'total' => ['Total owed', 'money'], 'share' => ['% of portfolio', fn($r) => e($r['share']) . '%']],
        $ag['rows'], ['class' => 'nofilter', 'totals' => ['loans', 'principal', 'interest', 'penalty', 'total']]);
    echo '<p class="muted">Outstanding principal of the portfolio: ' . ugx($ag['portfolio']) . '. Current means up to date; the other categories count the days since the first missed instalment.</p></div>';
}

if ($tab === 'penalties') {
    if (can('penalty.adjust') || can('eod.manage')) {
        echo '<div class="card"><div class="card-h"><h2>Penalty accrual</h2>';
        echo '<form method="post" action="' . e(url('arrears', ['a' => 'accrue', 'tab' => 'penalties'])) . '" data-confirm="Post missing daily penalties up to the business date?">' . csrf_field() . '<button class="btn primary sm">Run accrual now</button></form></div>';
        echo '<p class="muted">Accrual also runs automatically when the End-of-Day is submitted. It is idempotent: a loan can only be charged once per accrual date. Penalties are stored apart from principal and interest, using the rate snapshotted when each loan was approved.</p></div>';
    }
    $pr = rows("SELECT p.*, l.loan_no, c.full_name FROM penalties p JOIN loans l ON l.id = p.loan_id JOIN clients c ON c.id = l.client_id WHERE " . branch_scope('l.branch_id') . " ORDER BY p.id DESC LIMIT 300");
    data_table(['business_date' => ['Accrual date', 'date'], 'loan_no' => 'Loan', 'full_name' => 'Client', 'days_overdue' => ['Days overdue', 'num'], 'rate_bp' => ['Rate', fn($r) => e(bp_to_pct((int)$r['rate_bp']) . '%')],
        'basis' => 'Basis', 'applicable_balance' => ['Applicable balance', 'money'], 'amount' => ['Penalty', 'money'], 'method' => 'Method'], $pr, ['link' => fn($r) => url('loan', ['id' => $r['loan_id']]), 'empty' => 'No penalties accrued.', 'totals' => ['amount']]);
}

if ($tab === 'followups') {
    $lid = (int)get('loan_id');
    if ($lid) {
        $l = Loans::get($lid);
        $info = Loans::overdueInfo($l);
        $b = Loans::balances($lid);
        $recName = $l['recovery_officer_id'] ? (string)val('SELECT full_name FROM users WHERE id = ?', [$l['recovery_officer_id']]) : '';
        echo '<div class="card"><div class="card-h"><h2>' . e($l['loan_no']) . ' · ' . e($l['client_name']) . ' <span class="muted">' . e($l['client_phone']) . '</span></h2>' . btn('Loan file', url('loan', ['id' => $lid]), 'sm') . '</div>';
        desc_list(['Status' => badge($l['status']), 'Days past due' => $info['days'] ? $info['days'] . ' since ' . fmt_date($info['since']) : 'Not overdue', 'Risk class' => badge(Recovery::classOf((int)$info['days'])), 'Principal' => ugx($b['principal']), 'Interest' => ugx($b['interest']),
            'Penalty' => ugx($b['penalty']), 'Total owed' => '<b>' . ugx($b['total']) . '</b>', 'Overdue amount' => ugx($info['amount']), 'Collection status' => badge($l['collection_status']), 'Recovery officer' => $recName !== '' ? e($recName) : '<span class="muted">not assigned</span>'], 3);
        $gs = rows("SELECT g.id, g.surname || ' ' || g.first_name AS name, g.phone, lg.guarantee_amount FROM loan_guarantors lg JOIN guarantors g ON g.id = lg.guarantor_id WHERE lg.loan_id = ? AND lg.status = 'Active'", [$lid]);
        if ($gs) {
            echo '<h3>Guarantors</h3>';
            data_table(['name' => 'Guarantor', 'phone' => 'Phone', 'guarantee_amount' => ['Guarantee limit', 'money'],
                'sms' => ['', fn($r) => can('arrears.manage') && in_array($l['status'], Loans::OPEN_STATUSES, true) && $info['days'] > 0 ? '<form method="post" action="' . e(url('arrears', ['a' => 'guarantor_sms', 'tab' => 'followups', 'loan_id' => $lid])) . '" data-confirm="Send an SMS to this guarantor?">' . csrf_field() . '<input type="hidden" name="loan_id" value="' . $lid . '"><input type="hidden" name="guarantor_id" value="' . (int)$r['id'] . '"><button class="btn sm" type="submit">SMS the guarantor</button></form>' : '']], $gs, ['class' => 'nofilter']);
        }
        echo '</div>';
        if (can('arrears.manage') && in_array($l['status'], Loans::OPEN_STATUSES, true)) {
            echo '<div class="grid g2"><div class="card"><h2>Record follow-up</h2>';
            form_open(url('arrears', ['a' => 'followup', 'tab' => 'followups', 'loan_id' => $lid]));
            field('loan_id', '', ['type' => 'hidden', 'value' => $lid]);
            field('type', 'What was done', ['type' => 'select', 'options' => array_combine(Recovery::ACTIONS, Recovery::ACTIONS)]);
            field('contact_person', 'Who was contacted', ['type' => 'select', 'options' => array_combine(Recovery::CONTACTS, Recovery::CONTACTS)]);
            field('guarantor_id', 'Guarantor (if one was contacted)', ['type' => 'select', 'options' => array_column($gs, 'name', 'id'), 'blank' => '—']);
            field('visit_place', 'Place visited (for a field visit)');
            field('outcome', 'Outcome', ['span' => 2, 'placeholder' => 'e.g. client not found, will pay on Friday, business closed']);
            field('promise_date', 'Promised payment date');
            echo '';
            field('promise_amount', 'Promised amount (UGX)', ['type' => 'money']);
            field('next_action_date', 'Next follow-up on', ['type' => 'date']);
            field('notes', 'Notes', ['span' => 4, 'type' => 'textarea']);
            echo '<div class="form-actions">'; submit_btn('Save follow-up'); echo '</div>'; form_close();
            echo '</div><div class="card"><h2>Assign and remind</h2>';
            form_open(url('arrears', ['a' => 'assign', 'tab' => 'followups', 'loan_id' => $lid]), ['attrs' => 'style="grid-template-columns:1fr"']);
            field('loan_id', '', ['type' => 'hidden', 'value' => $lid]);
            field('officer_id', 'Recovery officer', ['type' => 'select', 'options' => user_options('arrears.manage'), 'value' => $l['recovery_officer_id'] ?: '', 'blank' => 'Select…']);
            field('note', 'Note');
            echo '<div class="form-actions">'; submit_btn('Assign'); echo '</div>'; form_close();
            if ($info['days'] > 0) {
                echo '<form method="post" action="' . e(url('arrears', ['a' => 'sms', 'tab' => 'followups', 'loan_id' => $lid])) . '" data-confirm="Send an overdue reminder SMS to the client?" style="margin-top:.8rem">' . csrf_field() . '<input type="hidden" name="loan_id" value="' . $lid . '"><button class="btn" type="submit">SMS the client now</button> <small class="muted">' . (Sms::enabled() ? 'Uses the overdue-notice wording in SMS Notifications.' : 'SMS is switched off, so nothing will be queued.') . '</small></form>';
            }
            echo '</div></div>';
        }
    }
    $log = rows("SELECT a.*, l.loan_no, c.full_name, u.full_name AS by_name, g.surname AS gname FROM collection_actions a JOIN loans l ON l.id = a.loan_id JOIN clients c ON c.id = l.client_id JOIN users u ON u.id = a.user_id LEFT JOIN guarantors g ON g.id = a.guarantor_id WHERE " . branch_scope('l.branch_id')
        . ($lid ? ' AND a.loan_id = ' . $lid : '') . ' ORDER BY a.id DESC LIMIT 200');
    echo '<div class="card"><h2>Recovery history</h2>';
    data_table(['action_date' => ['Date', 'date'], 'loan_no' => 'Loan', 'full_name' => 'Client', 'type' => ['Action', 'badge'], 'contact' => ['Contact', fn($r) => e(($r['contact_person'] ?? '') . ($r['gname'] ? ' (' . $r['gname'] . ')' : ''))], 'visit_place' => 'Place', 'outcome' => 'Outcome',
        'promise_date' => ['Promised date', 'date'], 'promise_amount' => ['Promised', 'money'], 'promise_status' => ['Promise', 'badge'], 'next_action_date' => ['Next action', 'date'], 'notes' => 'Notes', 'by_name' => 'By'], $log,
        ['link' => fn($r) => url('arrears', ['tab' => 'followups', 'loan_id' => $r['loan_id']]), 'empty' => 'No follow-ups recorded.']);
    echo '</div>';
}
