<?php
$title = 'Loan disbursement';
$id = (int)get('id');

if ($id && get('a') === 'authorize') post_action(function () use ($id) {
    Loans::authorizeDisbursement($id, post('note'));
    return ['Disbursement authorized. The cashier can now release the funds.', url('disbursements', ['id' => $id])];
});
if ($id) {
    post_action(function () use ($id) {
        $did = Loans::disburse($id, $_POST);
        return ['Loan disbursed. The repayment schedule has been generated. Print the voucher, then the client\'s receipt.', url('print', ['doc' => 'voucher', 'id' => $did])];
    });
    $l = Loans::get($id);
    page_head('Disburse ' . $l['loan_no'], btn('Loan file', url('loan', ['id' => $id])), $l['client_name'] . ' · ' . $l['client_no']);
    if ($l['status'] !== 'Approved') {
        echo '<div class="notice bad">This loan cannot be disbursed: ' . ($l['disbursed_at'] ? 'it has already been disbursed.' : 'it has not been approved (status: ' . e($l['status']) . ').') . '</div>';
        return;
    }
    if ($l['acceptance_status'] !== 'Accepted') echo '<div class="notice bad">Loan offer acceptance is required before disbursement. <a href="' . e(url('loan', ['id' => $id])) . '">Record acceptance →</a></div>';
    if (Loans::offerExpired($l)) echo '<div class="notice bad">The offer expired on ' . e(fmt_date($l['offer_expiry'])) . '. A manager must extend it.</div>';
    if (!current_bd()) echo '<div class="notice bad">No business day is open.</div>';
    $mine = Cash::mySession();
    $ded = (bool)$l['fees_deducted'];
    $ins = (int)$l['insurance_fee']; $oth = (int)$l['other_fees'] - $ins;
    $minus = $ded ? '−' : '';
    echo '<div class="grid g2"><div class="card"><h2>Amounts</h2><div class="calc"><table>'
        . '<tr><td>Approved loan amount</td><td>' . num($l['approved_principal']) . '</td></tr>'
        . '<tr><td>Processing fee</td><td>' . $minus . num($l['processing_fee']) . '</td></tr>'
        . '<tr><td>Application fee</td><td>' . $minus . num($l['application_fee']) . '</td></tr>'
        . '<tr><td>Inspection fee</td><td>' . $minus . num($l['inspection_fee']) . '</td></tr>'
        . '<tr><td>Insurance deduction</td><td>' . $minus . num($ins) . '</td></tr>'
        . '<tr><td>Other authorized deductions' . ($l['other_fees_note'] ? ' (' . e($l['other_fees_note']) . ')' : '') . '</td><td>' . $minus . num($oth) . '</td></tr>'
        . '<tr class="tot"><td>Net amount received by the client</td><td>' . num($l['net_disbursement']) . '</td></tr></table></div>'
        . ($l['fees_deducted'] ? '' : '<p class="muted">Fees are payable separately and appear as a fee balance on the loan.</p>')
        . '<p class="muted" style="margin-top:.6rem">Matures ' . e(fmt_date(Loans::maturityDate($l, reporting_date()))) . ' if disbursed on business date ' . e(fmt_date(reporting_date())) . '.</p>'
        . ($mine ? '<p>Your till (' . e($mine['session_no']) . ') currently holds <b>' . ugx(Cash::expected((int)$mine['id'])) . '</b>.</p>' : '<p class="ico-warn">You have no open till — required for cash disbursements.</p>')
        . '</div><div class="card"><h2>Release funds</h2>';
    $needAuth = setting('disb_authorization_required') === '1';
    if (!empty($l['disb_authorized_by'])) echo '<div class="notice ok"><b>Authorized</b> by ' . e((string)val('SELECT full_name FROM users WHERE id = ?', [$l['disb_authorized_by']])) . ' on ' . e(fmt_dt($l['disb_authorized_at'])) . ($l['disb_authorization_note'] ? ': ' . e($l['disb_authorization_note']) : '') . '.</div>';
    elseif ($needAuth) echo '<div class="notice bad">A manager must authorize this disbursement before the funds are released.</div>';
    if (empty($l['disb_authorized_by']) && can('loan.disburse.authorize') && $l['acceptance_status'] === 'Accepted' && (int)$l['officer_id'] !== (int)uid()) {
        form_open(url('disbursements', ['id' => $id, 'a' => 'authorize']), ['attrs' => 'style="grid-template-columns:1fr auto;align-items:end"']);
        field('note', 'Authorization note (optional)');
        echo '<div class="form-actions">'; submit_btn('Authorize disbursement'); echo '</div>'; form_close();
    }
    if (!can('loan.disburse')) { echo '<p class="muted">Funds are released by a cashier with disbursement rights, after authorization by a manager.</p></div></div>'; return; }
    form_open(null, ['attrs' => 'style="grid-template-columns:1fr 1fr"']);
    field('method', 'Payment method', ['type' => 'select', 'options' => ['Cash' => 'Cash (from my till)', 'Bank Transfer' => 'Bank transfer', 'Mobile Money' => 'Mobile money', 'Other' => 'Other']]);
    field('reference', 'Transaction reference', ['help' => 'Required for non-cash methods.']);
    $accOpts = [];
    foreach (rows("SELECT id, name, type FROM cash_accounts WHERE branch_id = ? AND type IN ('bank','mobile') AND active = 1 ORDER BY type, name", [$l['branch_id']]) as $ac) $accOpts[$ac['id']] = $ac['name'] . ' (' . ($ac['type'] === 'bank' ? 'bank' : 'mobile money') . ') · balance ' . ugx(Cash::accountBalance((int)$ac['id']));
    echo '<h3 class="full">Bank or mobile-money payment <small class="muted">(leave blank for cash)</small></h3>';
    field('account_id', 'Pay from account', ['type' => 'select', 'options' => $accOpts, 'blank' => 'Default account for the method', 'span' => 2]);
    field('channel', 'Mobile-money network or bank', ['placeholder' => 'e.g. MTN MoMo, Airtel Money, Stanbic Bank']);
    field('payee_name', 'Account holder', ['value' => $l['client_name']]);
    field('payee_account', 'Mobile number or account number', ['value' => $l['client_phone'], 'span' => 2]);
    if (empty($l['disb_authorized_by'])) field('authorized_by', 'Authorizing manager', ['type' => 'select', 'options' => user_options('loan.approve'), 'value' => can('loan.approve') ? uid() : '', 'blank' => can('loan.approve') ? false : 'Select…', 'span' => 2]);
    field('doc_verified', 'Required documents verified (signed offer, ID, guarantor forms, security)', ['type' => 'checkbox', 'span' => 2]);
    field('client_ack', 'Client acknowledges receipt of the net amount', ['type' => 'checkbox', 'span' => 2]);
    field('notes', 'Notes', ['type' => 'textarea', 'span' => 2]);
    echo '<div class="form-actions">'; submit_btn('Disburse ' . ugx($l['net_disbursement']), 'primary', 'data-confirm="Release ' . e(ugx($l['net_disbursement'])) . ' to the client? This posts the cash movement and cannot be deleted."'); echo '</div>';
    form_close();
    echo '</div></div>';
    return;
}

page_head('Loan disbursement', '', 'Approved loans with a signed acceptance are ready to be disbursed.');
$ready = rows("SELECT l.id, l.loan_no, c.full_name, l.approved_principal, l.net_disbursement, l.acceptance_status, l.offer_expiry FROM loans l JOIN clients c ON c.id = l.client_id WHERE l.status = 'Approved' AND " . branch_scope('l.branch_id') . " ORDER BY l.id");
echo '<div class="card"><h2>Ready / pending</h2>';
data_table(['loan_no' => 'Loan', 'full_name' => 'Client', 'approved_principal' => ['Gross principal', 'money'], 'net_disbursement' => ['Net to release', 'money'], 'acceptance_status' => ['Acceptance', 'badge'],
    'offer_expiry' => ['Offer expires', 'date']], $ready, ['link' => fn($r) => url('disbursements', ['id' => $r['id']]), 'empty' => 'No approved loans are waiting.', 'class' => 'nofilter']);
echo '</div><div class="card"><h2>Recent disbursements</h2>';
$done = rows("SELECT d.id, d.disb_no, d.business_date, l.loan_no, c.full_name, d.approved_principal, d.processing_fee, (d.application_fee+d.inspection_fee) AS other_fees, d.insurance_fee AS insurance, (d.other_deductions - d.insurance_fee) AS other_ded, d.net_amount, d.method, d.reference, u.full_name AS by_name
              FROM disbursements d JOIN loans l ON l.id = d.loan_id JOIN clients c ON c.id = d.client_id JOIN users u ON u.id = d.disbursed_by WHERE " . branch_scope('d.branch_id') . " ORDER BY d.id DESC LIMIT 200");
data_table(['disb_no' => 'Voucher', 'business_date' => ['Business date', 'date'], 'loan_no' => 'Loan', 'full_name' => 'Client', 'approved_principal' => ['Approved', 'money'], 'processing_fee' => ['Processing fee', 'money'], 'other_fees' => ['Application & inspection', 'money'], 'insurance' => ['Insurance', 'money'], 'other_ded' => ['Other deductions', 'money'],
    'net_amount' => ['Net received', 'money'], 'method' => 'Method', 'reference' => 'Reference', 'by_name' => 'By', 'docs' => ['Documents', fn($r) => '<a class="btn sm" href="' . e(url('print', ['doc' => 'voucher', 'id' => $r['id']])) . '">Voucher</a> <a class="btn sm" href="' . e(url('print', ['doc' => 'disbreceipt', 'id' => $r['id']])) . '">Receipt</a>']], $done, ['link' => fn($r) => url('print', ['doc' => 'voucher', 'id' => $r['id']]), 'empty' => 'Nothing disbursed yet.']);
echo '</div>';
