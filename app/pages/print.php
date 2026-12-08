<?php
/** Printable documents (A4). Use the browser's Print → Save as PDF to produce a PDF file. */
$layout = 'print';
$doc = get('doc');
$id = (int)get('id');

function doc_head(string $title): void
{
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . e($title . ' · ' . business_name()) . '</title>'
        . '<link rel="stylesheet" href="' . e(asset('style.css')) . '"></head><body style="background:#e9edf1">'
        . '<div class="print-bar no-print"><button class="btn primary" data-print>Print / Save as PDF</button><button class="btn" data-back>Back</button></div>';
}
function doc_foot(): void { echo (get('autoprint') === '1' ? '<div data-autoprint></div>' : '') . '<script src="' . e(asset('app.js')) . '"></script></body></html>'; }
function doc_biz(string $heading, string $sub = ''): void
{
    echo letterhead($heading, $sub);
}
function kv(array $pairs): string
{
    $o = '<div class="kv2">';
    foreach ($pairs as $k => $v) $o .= '<div><b>' . e(Sacco::wording((string)$k)) . '</b> ' . ($v === '' || $v === null ? '—' : e($v)) . '</div>';
    return $o . '</div>';
}
function sigs(array $labels): string
{
    return '<div class="sig">' . implode('', array_map(fn($l) => '<div>' . e(Sacco::wording($l)) . '</div>', $labels)) . '</div>';
}

switch ($doc) {
    case 'offer': {
        require_perm('loan.view');
        $l = Loans::get($id);
        must((bool)$l['approved_principal'], 'This loan has not been approved yet.');
        doc_head('Loan offer ' . $l['loan_no']);
        echo '<div class="doc">'; doc_biz('LOAN APPLICATION AND OFFER ACCEPTANCE FORM', 'Loan no. ' . $l['loan_no']);
        $c = row('SELECT * FROM clients WHERE id = ?', [$l['client_id']]);
        echo '<h2>Borrower</h2>' . kv(['Name' => $c['full_name'], 'Client ID' => $c['client_no'], 'Phone' => $c['phone'], 'NIN' => $c['nin'], 'Address' => trim($c['address'] . ' ' . $c['village'] . ' ' . $c['district']), 'Occupation / business' => trim($c['occupation'] . ' ' . $c['business_name'])]);
        echo '<h2>Application</h2>' . kv(['Application date' => fmt_date($l['application_date']), 'Purpose' => $l['purpose'], 'Amount requested' => ugx($l['amount_requested']), 'Loan officer' => $l['officer_name']]);
        echo '<h2>Offer — approved terms</h2><table><tr><th>Item</th><th class="r">Amount (UGX)</th></tr>'
            . '<tr><td>Approved principal</td><td class="r">' . num($l['approved_principal']) . '</td></tr>'
            . '<tr><td>Interest (' . e(bp_to_pct((int)$l['rate_bp'])) . '% per month, flat, ' . (int)$l['period_months'] . ' month(s))</td><td class="r">' . num($l['interest_amount']) . '</td></tr>'
            . '<tr><th>Total principal plus interest</th><th class="r">' . num($l['approved_principal'] + $l['interest_amount']) . '</th></tr>'
            . '<tr><td>Processing fee (' . e(bp_to_pct((int)$l['processing_fee_bp'])) . '%)</td><td class="r">' . num($l['processing_fee']) . '</td></tr>'
            . '<tr><td>Application fee</td><td class="r">' . num($l['application_fee']) . '</td></tr><tr><td>Inspection fee</td><td class="r">' . num($l['inspection_fee']) . '</td></tr>'
            . ((int)$l['insurance_fee'] ? '<tr><td>Insurance (' . e(bp_to_pct((int)$l['insurance_fee_bp'])) . '%)</td><td class="r">' . num($l['insurance_fee']) . '</td></tr>' : '')
            . ((int)$l['other_fees'] - (int)$l['insurance_fee'] > 0 ? '<tr><td>Other authorized deductions</td><td class="r">' . num((int)$l['other_fees'] - (int)$l['insurance_fee']) . '</td></tr>' : '')
            . '<tr><th>Total fees (' . ($l['fees_deducted'] ? 'deducted from the loan' : 'payable separately') . ')</th><th class="r">' . num($l['total_fees']) . '</th></tr>'
            . '<tr><th>Net amount to be released</th><th class="r">' . num($l['net_disbursement']) . '</th></tr></table>';
        $sd = Loans::scheduleDoc($l);
        echo '<h2>Repayment schedule (' . e(strtolower($sd['kind'])) . ')</h2><table><tr><th>#</th><th>Due date</th><th class="r">Principal</th><th class="r">Interest</th><th class="r">Expected payment</th></tr>';
        foreach ($sd['rows'] as $r) echo '<tr><td>' . (int)$r['installment_no'] . '</td><td>' . e(fmt_date($r['due_date'])) . '</td><td class="r">' . num($r['principal_due']) . '</td><td class="r">' . num($r['interest_due']) . '</td><td class="r">' . num($r['total_due']) . '</td></tr>';
        echo '</table><p class="muted">' . e($sd['note']) . '</p>';
        $pen = Penalty::termsFor($l);
        echo '<p>The loan is repayable in full by <b>' . ($l['due_date'] ? fmt_date($l['due_date']) : '1 calendar month after disbursement') . '</b>. '
            . (!empty($pen['enabled']) ? 'Overdue amounts attract a penalty of ' . e(bp_to_pct((int)$pen['rate_bp'])) . '% per day on the ' . e(str_replace('_', ' ', $pen['basis'])) . '. ' : '')
            . 'This offer is valid until <b>' . e(fmt_date($l['offer_expiry'])) . '</b> (' . setting_int('offer_validity_days') . ' working days).</p>';
        $gs = rows("SELECT g.surname || ' ' || g.first_name AS n, g.phone FROM loan_guarantors lg JOIN guarantors g ON g.id = lg.guarantor_id WHERE lg.loan_id = ? AND lg.status = 'Active'", [$id]);
        $ss = rows("SELECT type, description, est_value FROM securities WHERE loan_id = ?", [$id]);
        echo '<h2>' . (Sacco::appraises() ? 'Guarantors and security' : 'Guarantors') . '</h2><p>Guarantors: ' . ($gs ? e(implode('; ', array_map(fn($g) => $g['n'] . ' (' . $g['phone'] . ')', $gs))) : 'none') . '</p>' . (!Sacco::appraises() ? '' : '<p>Security: '
            . ($ss ? e(implode('; ', array_map(fn($s) => $s['type'] . ' — ' . $s['description'] . ' (' . ugx($s['est_value']) . ')', $ss))) : 'none') . '</p>');
        echo '<h2>Borrower\'s response</h2><p>☐ I <b>ACCEPT</b> this offer on the terms above &nbsp;&nbsp;&nbsp; ☐ I <b>REJECT</b> this offer</p>' . ($l['acceptance_status'] !== 'Pending' ? '<p>Recorded in the system: ' . e($l['acceptance_status']) . ' on ' . e(fmt_date($l['acceptance_date'])) . '</p>' : '')
            . sigs(['Borrower signature & date', 'Loan officer (' . $l['officer_name'] . ')', 'Approving manager']) . '</div>';
        doc_foot();
        break;
    }
    case 'guarantor': {
        require_perm('loan.view');
        $l = Loans::get($id);
        $gs = rows("SELECT g.*, lg.guarantee_amount, lg.guarantee_date, lg.liability_terms, lg.witness_name, lg.witness_phone FROM loan_guarantors lg JOIN guarantors g ON g.id = lg.guarantor_id WHERE lg.loan_id = ? AND lg.status = 'Active'", [$id]);
        must((bool)$gs, 'No guarantors are linked to this loan.');
        doc_head('Guarantor form ' . $l['loan_no']);
        foreach ($gs as $g) {
            echo '<div class="doc" style="page-break-after:always">'; doc_biz("GUARANTOR'S FORM", 'Loan ' . $l['loan_no'] . ' · Borrower: ' . $l['client_name'] . ' (' . $l['client_no'] . ')');
            echo '<h2>Guarantor</h2>' . kv(['Surname' => $g['surname'], 'First name' => $g['first_name'], 'Guarantor ID' => $g['guarantor_no'], 'Gender' => $g['gender'], 'Date of birth' => fmt_date($g['dob']), 'Phone' => $g['phone'], 'NIN' => $g['nin'],
                'Residence' => trim($g['address'] . ' ' . $g['village']), 'Parish / ward' => $g['parish'], 'Sub-county' => $g['subcounty'], 'District / city' => $g['district'], 'Housing status' => $g['housing_status'], 'Landlord contact' => $g['landlord_contact'],
                'Marital status' => $g['marital_status'], 'Spouse' => trim($g['spouse_name'] . ' ' . $g['spouse_phone']), 'Next of kin' => trim($g['nok_name'] . ' ' . $g['nok_phone'])]);
            echo '<h2>Guarantee</h2>' . kv(['Loan amount' => ugx($l['approved_principal'] ?: $l['amount_requested']), 'Guarantee limit' => $g['guarantee_amount'] ? ugx($g['guarantee_amount']) : 'As per signed terms', 'Date' => fmt_date($g['guarantee_date']), 'Terms' => $g['liability_terms']]);
            echo '<p style="margin-top:12px">I, the undersigned, confirm that the details above are correct and that I have read and understood the terms of the guarantee. My liability is as stated in this signed agreement and the law.</p>';
            echo sigs(['Guarantor signature & date', 'Witness: ' . ($g['witness_name'] ?: '__________') . ' ' . $g['witness_phone'], 'Loan officer']) . '</div>';
        }
        doc_foot();
        break;
    }
    case 'schedule': {
        require_perm('loan.view');
        $l = Loans::get($id);
        $sd = Loans::scheduleDoc($l);
        $s = array_map(fn($r) => $r + ['paid' => 0, 'remaining' => (int)$r['total_due']], $sd['rows']);
        doc_head('Repayment schedule ' . $l['loan_no']);
        echo '<div class="doc">'; doc_biz('LOAN REPAYMENT SCHEDULE', 'Loan ' . $l['loan_no']);
        echo kv(['Client' => $l['client_name'] . ' (' . $l['client_no'] . ')', 'Principal' => ugx($l['approved_principal']), 'Interest rate' => bp_to_pct((int)$l['rate_bp']) . '% per month flat', 'Interest amount' => ugx($l['interest_amount']),
            'Total principal + interest' => ugx($l['approved_principal'] + $l['interest_amount']), 'Loan period' => $l['period_months'] . ' month(s)', ($sd['kind'] === 'Final' ? 'Disbursement date' : 'Expected disbursement date') => fmt_date($sd['basis']), 'Due date' => fmt_date($sd['due']), 'Schedule' => $sd['kind']]);
        echo '<table><tr><th>#</th><th>Due date</th><th class="r">Principal</th><th class="r">Interest</th><th class="r">Expected payment</th><th class="r">Amount paid</th><th class="r">Remaining</th></tr>';
        foreach ($s as $r) echo '<tr><td>' . (int)$r['installment_no'] . '</td><td>' . e(fmt_date($r['due_date'])) . '</td><td class="r">' . num($r['principal_due']) . '</td><td class="r">' . num($r['interest_due']) . '</td><td class="r">' . num($r['total_due']) . '</td><td class="r">' . num($r['paid']) . '</td><td class="r">' . num($r['remaining']) . '</td></tr>';
        echo '</table>';
        $pen = Penalty::termsFor($l);
        echo '<p>' . (!empty($pen['enabled']) ? 'Default penalty: ' . e(bp_to_pct((int)$pen['rate_bp'])) . '% per day on ' . e(str_replace('_', ' ', $pen['basis'])) . ' after the due date. Penalties are recorded separately from principal and interest.' : 'No default penalty applies to this loan.') . '</p>';
        $pays = rows("SELECT r.receipt_no, p.business_date, p.amount, u.full_name FROM payments p JOIN receipts r ON r.payment_id = p.id JOIN users u ON u.id = p.cashier_id WHERE p.loan_id = ? AND p.status = 'Posted' ORDER BY p.id", [$id]);
        if ($pays) { echo '<h2>Payments received</h2><table><tr><th>Date</th><th>Receipt</th><th class="r">Amount</th><th>Cashier</th></tr>'; foreach ($pays as $p) echo '<tr><td>' . e(fmt_date($p['business_date'])) . '</td><td>' . e($p['receipt_no']) . '</td><td class="r">' . num($p['amount']) . '</td><td>' . e($p['full_name']) . '</td></tr>'; echo '</table>'; }
        echo sigs(['Borrower', 'Officer']) . '</div>';
        doc_foot();
        break;
    }
    case 'statement':
    case 'clearance': {
        require_perm('loan.view');
        $l = Loans::get($id);
        must((bool)$l['disbursed_at'], 'The loan has not been disbursed.');
        audit('Statement generated', 'Documents', 'loan', $id, null, $doc . ' for ' . $l['loan_no']);
        $b = Loans::balances($id);
        $entries = rows('SELECT * FROM loan_ledger WHERE loan_id = ? ORDER BY entry_date, id', [$id]);
        doc_head(($doc === 'clearance' ? 'Clearance statement ' : 'Statement ') . $l['loan_no']);
        echo '<div class="doc">'; doc_biz($doc === 'clearance' ? 'LOAN CLEARANCE STATEMENT' : 'CUSTOMER LOAN STATEMENT', 'Loan ' . $l['loan_no'] . ' · as at business date ' . fmt_date(reporting_date()));
        if ($doc === 'clearance') must($l['status'] === 'Closed', 'The loan is not closed.');
        echo kv(['Client' => $l['client_name'] . ' (' . $l['client_no'] . ')', 'Approved principal' => ugx($l['approved_principal']), 'Disbursement date' => fmt_date($l['disbursement_date']), 'Net disbursement' => ugx($l['net_disbursement']),
            'Contractual interest' => ugx($l['interest_amount']), 'Fees' => ugx($l['total_fees']) . ($l['fees_deducted'] ? ' (deducted)' : ' (payable)'), 'Due date' => fmt_date($l['due_date']), 'Loan status' => $l['status']]);
        echo '<table><tr><th>Date</th><th>Description</th><th>Component</th><th class="r">Charged</th><th class="r">Paid / waived</th><th class="r">Balance</th></tr>';
        $run = 0;
        foreach ($entries as $e) { $run += (int)$e['amount']; echo '<tr><td>' . e(fmt_date($e['entry_date'])) . '</td><td>' . e($e['description'] ?: $e['type']) . '</td><td>' . e($e['component']) . '</td><td class="r">' . ($e['amount'] > 0 ? num($e['amount']) : '') . '</td><td class="r">' . ($e['amount'] < 0 ? num(-$e['amount']) : '') . '</td><td class="r">' . num($run) . '</td></tr>'; }
        echo '</table><table style="width:60%;margin-left:auto"><tr><td>Outstanding principal</td><td class="r">' . num($b['principal']) . '</td></tr><tr><td>Outstanding interest</td><td class="r">' . num($b['interest']) . '</td></tr><tr><td>Outstanding penalty</td><td class="r">' . num($b['penalty']) . '</td></tr><tr><td>Outstanding fees</td><td class="r">' . num($b['fee']) . '</td></tr><tr><th>Total outstanding</th><th class="r">' . num($b['total']) . '</th></tr></table>';
        if ($doc === 'clearance') echo '<p style="margin-top:12px"><b>This is to certify that the above loan has been fully settled and closed on ' . e(fmt_date($l['closed_date'])) . '. The borrower owes no further amount under this loan.</b></p>' . sigs(['Authorized officer', 'Manager']);
        echo '</div>';
        doc_foot();
        break;
    }
    case 'clientstatement': {   // one statement for every loan of a client
        require_perm('client.view');
        $c = row('SELECT * FROM clients WHERE id = ?', [$id]);
        must((bool)$c, 'Client does not exist.');
        assert_branch((int)$c['branch_id']);
        assert_portfolio_client($c);
        audit('Client statement generated', 'Documents', 'client', $id, null, $c['client_no']);
        $tt = Clients::totals($id);
        $tr = Clients::transactions($id);
        doc_head(Sacco::wording('Client statement') . ' ' . $c['client_no']);
        echo '<div class="doc">'; doc_biz(Sacco::wording('CLIENT ACCOUNT STATEMENT'), $c['client_no'] . ' · as at business date ' . fmt_date(reporting_date()));
        echo kv(['Client' => $c['full_name'] . ' (' . $c['client_no'] . ')', 'Phone' => $c['phone'], 'Status' => Clients::state($c), 'Total borrowed' => ugx($tt['borrowed']), 'Total repaid' => ugx($tt['repaid']), 'Outstanding' => ugx($tt['outstanding'])]);
        echo '<table><tr><th>Date</th><th>Loan</th><th>Description</th><th>Component</th><th class="r">Charged</th><th class="r">Paid / waived</th><th class="r">Balance</th></tr>';
        foreach ($tr as $e) echo '<tr><td>' . e(fmt_date($e['entry_date'])) . '</td><td>' . e($e['loan_no']) . '</td><td>' . e($e['description'] ?: $e['type']) . '</td><td>' . e($e['component']) . '</td><td class="r">' . ($e['debit'] ? num($e['debit']) : '') . '</td><td class="r">' . ($e['credit'] ? num($e['credit']) : '') . '</td><td class="r">' . num($e['balance']) . '</td></tr>';
        if (!$tr) echo '<tr><td colspan="7">No transactions yet.</td></tr>';
        echo '</table><p class="muted">' . Sacco::wording('Balance is what the client owed after each entry.') . ' Penalties are shown as charged.</p>' . sigs(['Prepared by', 'Authorized officer']);
        echo '</div>';
        doc_foot();
        break;
    }
    case 'dailyrepayments': {
        must(can('payment.view'), 'You do not have permission to perform this action.');
        $day = is_date(get('date')) ? get('date') : reporting_date();
        $ds = Payments::dailySummary($day);
        audit('Daily repayment summary printed', 'Documents', 'payments', $day, null, $day);
        doc_head('Daily repayments ' . $day);
        echo '<div class="doc">'; doc_biz('DAILY REPAYMENT SUMMARY', 'Business date ' . fmt_date($day));
        echo kv(['Repayments received' => ugx((int)$ds['total']['amount']), 'Receipts' => (string)(int)$ds['total']['n'], 'Instalments due that day' => ugx($ds['due']), 'Reversed that day' => ugx((int)$ds['reversed']['amount'])]);
        echo '<h2>By payment method</h2><table><tr><th>Method</th><th class="r">Receipts</th><th class="r">Amount</th></tr>';
        foreach ($ds['by_method'] as $r) echo '<tr><td>' . e($r['method']) . '</td><td class="r">' . (int)$r['n'] . '</td><td class="r">' . num($r['amount']) . '</td></tr>';
        echo '</table><h2>What the money paid off</h2><table><tr><th>Component</th><th class="r">Amount</th></tr>';
        foreach ($ds['by_component'] as $r) echo '<tr><td>' . e(ucfirst($r['component'])) . '</td><td class="r">' . num($r['amount']) . '</td></tr>';
        echo '</table><h2>Receipts</h2><table><tr><th>Receipt</th><th>Loan</th><th>' . Sacco::wording('Client') . '</th><th>Method</th><th>Reference</th><th class="r">Amount</th></tr>';
        foreach ($ds['list'] as $r) echo '<tr><td>' . e($r['receipt_no']) . '</td><td>' . e($r['loan_no']) . '</td><td>' . e($r['full_name']) . '</td><td>' . e($r['method']) . '</td><td>' . e((string)$r['reference']) . '</td><td class="r">' . num($r['amount']) . '</td></tr>';
        echo '<tr><th colspan="5">Total</th><th class="r">' . num((int)$ds['total']['amount']) . '</th></tr></table>' . sigs(['Prepared by', 'Checked by']) . '</div>';
        doc_foot();
        break;
    }
    case 'expensevoucher': {
        must(can('expense.view'), 'You do not have permission to perform this action.');
        $e = Cash::expense($id);
        must($e['status'] === 'Paid', 'A payment voucher is issued once the expense has been paid.');
        $cat = (string)val('SELECT name FROM expense_categories WHERE id = ?', [$e['category_id']]);
        $by = (string)val('SELECT full_name FROM users WHERE id = ?', [$e['entered_by']]);
        $ap = $e['approved_by'] ? (string)val('SELECT full_name FROM users WHERE id = ?', [$e['approved_by']]) : '';
        $acc = $e['account_id'] ? (string)val('SELECT name FROM cash_accounts WHERE id = ?', [$e['account_id']]) : '';
        audit('Expense voucher printed', 'Documents', 'expense', $id, null, $e['expense_no']);
        doc_head('Payment voucher ' . $e['expense_no']);
        echo '<div class="doc">'; doc_biz('EXPENSE PAYMENT VOUCHER', $e['expense_no']);
        echo kv(['Paid to' => $e['payee'] ?: '', 'Category' => $cat, 'Description' => $e['description'], 'Date paid' => fmt_date($e['paid_business_date']), 'Payment method' => $e['method'] . ($acc ? ' (' . $acc . ')' : ''), 'Reference' => $e['reference'], 'Branch' => branch_name((int)$e['branch_id']), 'Recorded by' => $by, 'Approved by' => $ap ?: 'within the routine limit']);
        echo '<table><tr><th>Item</th><th class="r">UGX</th></tr><tr><td>' . e($e['description']) . '</td><td class="r">' . num($e['amount']) . '</td></tr><tr><th>TOTAL PAID</th><th class="r">' . num($e['amount']) . '</th></tr></table><p><i>' . e(amount_in_words((int)$e['amount'])) . '</i></p>'
            . '<p>Received the amount shown above in settlement of the expense described.</p>' . sigs(['Received by (signature & date)', 'Paid by', 'Approved by']) . '</div>';
        doc_foot();
        break;
    }
    case 'payoff': {
        require_perm('loan.view');
        $l = Loans::get($id);
        must(in_array($l['status'], Loans::OPEN_STATUSES, true), 'A settlement quote is only for an open loan.');
        $po = LoanAccounts::payoff($l);
        audit('Settlement quote generated', 'Documents', 'loan', $id, null, $l['loan_no']);
        doc_head('Settlement quote ' . $l['loan_no']);
        echo '<div class="doc">'; doc_biz('EARLY SETTLEMENT QUOTE', 'Loan account ' . ($l['account_no'] ?: $l['loan_no']) . ' · valid on ' . fmt_date($po['as_at']));
        echo kv(['Client' => $l['client_name'] . ' (' . $l['client_no'] . ')', 'Original principal' => ugx($l['approved_principal']), 'Maturity date' => fmt_date($l['due_date']), 'Status' => LoanAccounts::statusOf($l)]);
        echo '<table><tr><th>Item</th><th class="r">UGX</th></tr><tr><td>Outstanding principal</td><td class="r">' . num($po['principal']) . '</td></tr><tr><td>Outstanding interest</td><td class="r">' . num($po['interest']) . '</td></tr>'
            . '<tr><td>Outstanding penalties</td><td class="r">' . num($po['penalty']) . '</td></tr><tr><td>Outstanding fees</td><td class="r">' . num($po['fee']) . '</td></tr><tr><th>Total owed</th><th class="r">' . num($po['total']) . '</th></tr>'
            . ($po['rebate'] ? '<tr><td>Less unearned interest rebated on early settlement</td><td class="r">' . num($po['rebate']) . '</td></tr>' : '') . '<tr><th>SETTLEMENT FIGURE</th><th class="r">' . num($po['settle']) . '</th></tr></table>'
            . '<p>This figure is valid on ' . e(fmt_date($po['as_at'])) . ' only. Paying it in full closes the loan account.</p>' . sigs(['Prepared by', 'Client acknowledgement']) . '</div>';
        doc_foot();
        break;
    }
    case 'voucher':
    case 'disbreceipt': {
        must(can('payment.view') || can('loan.disburse'), 'You do not have permission to perform this action.');
        $d = row('SELECT d.*, l.loan_no, l.rate_bp, l.period_months, l.due_date, l.interest_method, c.full_name, c.client_no, c.phone AS client_phone, u.full_name AS by_name, a.full_name AS auth_name
                  FROM disbursements d JOIN loans l ON l.id = d.loan_id JOIN clients c ON c.id = d.client_id JOIN users u ON u.id = d.disbursed_by LEFT JOIN users a ON a.id = d.authorized_by WHERE d.id = ?', [$id]);
        must((bool)$d, 'Disbursement not found.');
        assert_branch((int)$d['branch_id']);
        $isRec = $doc === 'disbreceipt';
        audit($isRec ? 'Disbursement receipt printed' : 'Disbursement voucher printed', 'Documents', 'disbursement', $id, null, $d['disb_no']);
        doc_head(($isRec ? 'Disbursement receipt ' : 'Disbursement voucher ') . $d['disb_no']);
        echo '<div class="doc">'; doc_biz($isRec ? 'LOAN DISBURSEMENT RECEIPT' : 'LOAN DISBURSEMENT VOUCHER', ($isRec ? 'Receipt for ' : '') . $d['disb_no']);
        $to = $d['method'] === 'Cash' ? 'Cash' : trim(($d['channel'] ?? '') . ' ' . ($d['payee_account'] ?? '') . ($d['payee_name'] ? ' (' . $d['payee_name'] . ')' : ''));
        $pairs = ['Client' => $d['full_name'] . ' (' . $d['client_no'] . ')', 'Loan' => $d['loan_no'], 'Disbursement date' => fmt_date($d['disbursement_date']), 'Method' => $d['method'], 'Paid to' => $to, 'Transaction reference' => $d['reference']];
        if (!$isRec) $pairs += ['Disbursed by' => $d['by_name'], 'Authorized by' => $d['auth_name']];
        echo kv($pairs);
        $oth = (int)$d['other_deductions'] - (int)$d['insurance_fee'];
        echo '<table><tr><th>Item</th><th class="r">UGX</th></tr>'
            . '<tr><td>Approved loan amount</td><td class="r">' . num($d['approved_principal']) . '</td></tr>'
            . '<tr><td>Less processing fee</td><td class="r">' . num($d['processing_fee']) . '</td></tr>'
            . '<tr><td>Less application fee</td><td class="r">' . num($d['application_fee']) . '</td></tr>'
            . '<tr><td>Less inspection fee</td><td class="r">' . num($d['inspection_fee']) . '</td></tr>'
            . '<tr><td>Less insurance deduction</td><td class="r">' . num($d['insurance_fee']) . '</td></tr>'
            . '<tr><td>Less other authorized deductions</td><td class="r">' . num($oth) . '</td></tr>'
            . '<tr><th>' . Sacco::wording('NET AMOUNT RECEIVED BY THE CLIENT') . '</th><th class="r">' . num($d['net_amount']) . '</th></tr></table><p><i>' . e(amount_in_words((int)$d['net_amount'])) . '</i></p>';
        if ($isRec) echo '<p>Loan interest of ' . e(bp_to_pct((int)$d['rate_bp'])) . '% a month (' . e($d['interest_method'] === 'flat' ? 'flat' : $d['interest_method']) . '), repayable over ' . (int)$d['period_months'] . ' month(s), final payment due ' . e(fmt_date($d['due_date'])) . '. The repayment schedule is attached to the loan file.</p>'
            . '<p>I confirm that I have received the net amount shown above on ' . e(fmt_date($d['disbursement_date'])) . '.</p>' . sigs(['Client signature & date', 'Received for the institution']) . '</div>';
        else echo '<p>I acknowledge receipt of the net amount above and accept the loan terms.</p>' . sigs(['Client signature & date', 'Cashier / disbursing officer', 'Authorizing manager']) . '</div>';
        doc_foot();
        break;
    }
    case 'eod': {
        require_perm('eod.view');
        $date = get('date');
        must(is_date($date), 'Invalid date.');
        $rec = Eod::latestRecord($date);
        must((bool)$rec, 'There is no EOD record for that date.');
        $sum = json_decode($rec['summary_json'], true);
        $printMode = true;
        doc_head('EOD ' . $date);
        echo '<div class="doc">'; doc_biz($rec['status'] === 'Closed' ? 'BUSINESS DATE CLOSURE CERTIFICATE & END-OF-DAY SUMMARY' : 'END-OF-DAY SUMMARY (' . strtoupper($rec['status']) . ')', 'Business date ' . fmt_date($date) . ' · version ' . $rec['version']);
        echo kv(['Status' => $rec['status'], 'Submitted by' => val('SELECT full_name FROM users WHERE id = ?', [$rec['submitted_by']]) . ' ' . fmt_dt($rec['submitted_at']), 'Approved by' => $rec['reviewed_by'] ? val('SELECT full_name FROM users WHERE id = ?', [$rec['reviewed_by']]) . ' ' . fmt_dt($rec['reviewed_at']) : 'pending', 'Backup' => $rec['backup_status'], 'Review notes' => $rec['review_notes']]);
        require BASE_PATH . '/app/views/eod_summary.php';
        $ss = rows("SELECT s.*, u.full_name AS cashier FROM cashier_sessions s JOIN users u ON u.id = s.cashier_id WHERE s.branch_id = ? AND s.business_date = ? ORDER BY s.id", [branch_id(), $date]);
        echo '<h2>Cashier reconciliation</h2><table><tr><th>Session</th><th>Cashier</th><th class="r">Opening</th><th class="r">Expected</th><th class="r">Counted</th><th class="r">Variance</th><th>Explanation</th><th>Status</th></tr>';
        foreach ($ss as $s) echo '<tr><td>' . e($s['session_no']) . '</td><td>' . e($s['cashier']) . '</td><td class="r">' . num($s['opening_float']) . '</td><td class="r">' . num($s['expected_cash']) . '</td><td class="r">' . num($s['counted_cash']) . '</td><td class="r">' . num($s['variance']) . '</td><td>' . e($s['variance_reason'] . ' ' . $s['reconcile_notes']) . '</td><td>' . e($s['status']) . '</td></tr>';
        echo '</table>';
        $exc = Eod::exceptions($date);
        if ($exc) { echo '<h2>Exceptions</h2><table><tr><th>Type</th><th>Reference</th><th>Detail</th></tr>'; foreach ($exc as $x) echo '<tr><td>' . e($x['type']) . '</td><td>' . e($x['ref']) . '</td><td>' . e($x['detail']) . '</td></tr>'; echo '</table>'; }
        echo '<h2>Checks at closing</h2><table><tr><th>Check</th><th>Result</th></tr>';
        foreach (EodChecks::items($date, branch_id()) as $ck) echo '<tr><td>' . e($ck['label']) . '</td><td>' . ($ck['ok'] ? 'OK' : 'ATTENTION') . ' · ' . e($ck['detail']) . '</td></tr>';
        echo '</table><h2>Execution log</h2><table><tr><th>Started</th><th>Step</th><th>Result</th><th>Message</th><th>By</th></tr>';
        foreach (EodChecks::log(branch_id(), $date) as $lg) echo '<tr><td>' . e(fmt_dt($lg['started_at'])) . '</td><td>' . e(Eod::PHASES[$lg['phase']] ?? $lg['phase']) . '</td><td>' . e($lg['status']) . '</td><td>' . e((string)$lg['message']) . '</td><td>' . e((string)$lg['full_name']) . '</td></tr>';
        echo '</table>';
        echo sigs(['Prepared by (Cashier / Officer)', 'Approved by (Manager)', 'Date']) . '</div>';
        doc_foot();
        break;
    }
    case 'securities': {
        must(Sacco::appraises(), 'A SACCO does not take collateral.');
        require_perm('loan.view');
        $ss = rows("SELECT s.*, l.loan_no, c.full_name FROM securities s JOIN loans l ON l.id = s.loan_id JOIN clients c ON c.id = s.client_id WHERE " . branch_scope('l.branch_id') . " ORDER BY s.security_no");
        doc_head('Security register');
        echo '<div class="doc" style="max-width:1000px">'; doc_biz('SECURITY & COLLATERAL REGISTER', 'As at ' . fmt_date(reporting_date()));
        echo '<table><tr><th>ID</th><th>Loan</th><th>' . Sacco::wording('Client') . '</th><th>Type</th><th>Description</th><th>Serial</th><th>Owner</th><th class="r">Est. value</th><th>Stored at</th><th>Status</th></tr>';
        foreach ($ss as $s) echo '<tr><td>' . e($s['security_no']) . '</td><td>' . e($s['loan_no']) . '</td><td>' . e($s['full_name']) . '</td><td>' . e($s['type']) . '</td><td>' . e($s['description']) . '</td><td>' . e($s['serial_no']) . '</td><td>' . e($s['owner_type']) . '</td><td class="r">' . num($s['est_value']) . '</td><td>' . e($s['storage_location']) . '</td><td>' . e($s['status']) . '</td></tr>';
        echo '</table></div>';
        doc_foot();
        break;
    }
    default:
        throw new AppError('Unknown document.');
}
