<?php
/** Download endpoint: CSV (UTF-8 with BOM, opens in Excel) or Excel 2003 XML, with permission checks and an export log. */
$kind = get('kind');
$format = get('format', 'csv') === 'xls' ? 'xls' : 'csv';

/** Send one table in the chosen format (used by the cashbook downloads). */
function export_table_download(string $fmt, string $title, array $cols, array $rows, array $totals, array $lines, string $file, string $logKind): void
{
    must(in_array($fmt, ['pdf', 'xlsx', 'xls', 'csv', 'doc', 'json'], true), 'Unknown download format.');
    $def = ['id' => $logKind, 'title' => $title, 'cat' => 'D', 'filters' => '', 'note' => '', 'available' => true, 'info' => ''];
    $run = ['rep' => ['cols' => $cols, 'rows' => $rows, 'totals' => $totals, 'note' => ''], 'total' => count($rows), 'shown' => count($rows), 'applicable' => []];
    insert('export_history', ['at' => now(), 'user_id' => uid(), 'kind' => $logKind, 'format' => $fmt, 'rows_total' => count($rows)]);
    audit('Data exported', 'Export', 'export', $logKind, null, count($rows) . ' rows (' . $fmt . ')');
    while (ob_get_level() > 0) ob_end_clean();
    header('X-Content-Type-Options: nosniff');
    $p = ReportRun::params([]);
    switch ($fmt) {
        case 'pdf': header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="' . $file . '.pdf"'); echo ReportRun::pdf($def, $run, $lines); break;
        case 'xlsx': header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="' . $file . '.xlsx"'); echo ReportRun::xlsx($def, $run, $lines); break;
        case 'xls': header('Content-Type: application/vnd.ms-excel; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.xls"'); echo ReportRun::xls($def, $run, $lines); break;
        case 'doc': header('Content-Type: application/msword; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.doc"'); echo ReportRun::doc($def, $run, $lines); break;
        case 'json': header('Content-Type: application/json; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.json"'); echo ReportRun::json($def, $p, $run, $lines); break;
        default: header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.csv"'); echo ReportRun::csv($def, $run, $lines);
    }
    exit;
}

$data = null; $name = 'export';
if ($kind === 'cashbook') {   // the daily cashbook in any format
    must(can('expense.view') || can('payment.view'), 'You do not have permission to perform this action.');
    require_perm('report.export');
    $from = is_date(get('from')) ? get('from') : reporting_date(); $to = is_date(get('to')) ? get('to') : $from;
    $basis = isset(CashBook::BASES[get('basis')]) ? get('basis') : 'till';
    $book = CashBook::daily($from, $to, $basis, branch_filter_ids((int)get('branch')));
    $cols = ['date' => ['Date', 'date'], 'opening' => ['Opening balance', 'money'], 'repayments' => ['Loan repayments', 'money'], 'other_receipts' => ['Other cash receipts', 'money'], 'transfers_in' => ['Transfers in', 'money'], 'disbursements' => ['Loan disbursements', 'money'],
        'expenses' => ['Operational expenses', 'money'], 'transfers_out' => ['Transfers out', 'money'], 'other_payments' => ['Other payments', 'money'], 'closing' => ['Expected closing balance', 'money'], 'counted' => ['Counted', 'money'], 'difference' => ['Difference', 'money']];
    $lines = [business_name(), 'Daily cashbook · ' . CashBook::BASES[$basis], 'Period ' . fmt_date($from) . ' to ' . fmt_date($to), 'Opening balance ' . ugx($book['opening']) . ' · expected closing balance ' . ugx($book['closing']), 'Generated on ' . fmt_dt(now()) . ' by ' . user()['full_name'] . ' (' . user()['role'] . ')'];
    export_table_download((string)get('format', 'pdf'), 'Daily Cashbook', $cols, $book['days'], ['repayments', 'other_receipts', 'transfers_in', 'disbursements', 'expenses', 'transfers_out', 'other_payments'], $lines, 'Cashbook_' . $basis . '_' . $from . '_to_' . $to, 'cashbook:' . $basis);
}
if ($kind === 'expensesummary') {   // expense summaries in any format
    must(can('expense.view'), 'You do not have permission to perform this action.');
    require_perm('report.export');
    $from = is_date(get('from')) ? get('from') : date('Y-m-01', strtotime(reporting_date())); $to = is_date(get('to')) ? get('to') : reporting_date();
    $by = in_array(get('by'), ['day', 'month', 'category', 'branch'], true) ? get('by') : 'day';
    $rows = Expenses::summary($from, $to, $by, branch_filter_ids((int)get('branch')));
    $titles = ['day' => 'Day', 'month' => 'Month', 'category' => 'Category', 'branch' => 'Branch'];
    $cols = ['grp' => [$titles[$by], $by === 'day' ? 'date' : 'text'], 'n' => ['Expenses', 'num'], 'total' => ['Total', 'money'], 'cash' => ['Cash', 'money'], 'bank' => ['Bank', 'money'], 'mobile' => ['Mobile money', 'money']];
    $lines = [business_name(), 'Expense summary by ' . strtolower($titles[$by]), 'Period ' . fmt_date($from) . ' to ' . fmt_date($to), 'Paid expenses: ' . ugx(array_sum(array_column($rows, 'total'))), 'Generated on ' . fmt_dt(now()) . ' by ' . user()['full_name'] . ' (' . user()['role'] . ')'];
    export_table_download((string)get('format', 'pdf'), 'Expense Summary', $cols, $rows, ['n', 'total', 'cash', 'bank', 'mobile'], $lines, 'Expenses_by_' . $by . '_' . $from . '_to_' . $to, 'expensesummary:' . $by);
}
if ($kind === 'channelreport') {   // the payment channel report in any format
    must(can_any('till.reconcile|gl.view'), 'You do not have permission to perform this action.');
    require_perm('report.export');
    $from = is_date(get('from')) ? get('from') : date('Y-m-01', strtotime(reporting_date())); $to = is_date(get('to')) ? get('to') : reporting_date();
    $rp = Channels::report($from, $to, branch_filter_ids((int)get('branch')));
    $cols = ['account' => 'Account', 'branch' => 'Branch', 'type' => 'Kind', 'provider' => 'Bank / network', 'opening' => ['Opening', 'money'], 'collections' => ['Loan repayments', 'money'], 'other_receipts' => ['Other receipts', 'money'], 'deposits' => ['Deposits', 'money'], 'transfers_in' => ['Transfers in', 'money'],
        'disbursements' => ['Loan disbursements', 'money'], 'expenses' => ['Expenses', 'money'], 'withdrawals' => ['Withdrawals', 'money'], 'charges' => ['Charges', 'money'], 'transfers_out' => ['Transfers out', 'money'], 'closing' => ['Closing', 'money']];
    $lines = [business_name(), 'Payment channel report', 'Period ' . fmt_date($from) . ' to ' . fmt_date($to), 'Generated on ' . fmt_dt(now()) . ' by ' . user()['full_name'] . ' (' . user()['role'] . ')'];
    export_table_download((string)get('format', 'pdf'), 'Payment Channel Report', $cols, $rp['accounts'], ['collections', 'other_receipts', 'deposits', 'transfers_in', 'disbursements', 'expenses', 'withdrawals', 'charges', 'transfers_out'], $lines, 'Channels_' . $from . '_to_' . $to, 'channelreport');
}
if ($kind === 'cashvariance') {   // cash shortages and excess in any format
    must(can('till.reconcile') || can('eod.view') || can('expense.view'), 'You do not have permission to perform this action.');
    require_perm('report.export');
    $from = is_date(get('from')) ? get('from') : date('Y-m-01', strtotime(reporting_date())); $to = is_date(get('to')) ? get('to') : reporting_date();
    $vr = CashBook::variances($from, $to, branch_filter_ids((int)get('branch')));
    $cols = ['business_date' => ['Date', 'date'], 'session_no' => 'Till', 'cashier' => 'Cashier', 'branch' => 'Branch', 'expected_cash' => ['Expected', 'money'], 'counted_cash' => ['Counted', 'money'], 'variance' => ['Difference (shortage negative)', 'money'], 'status' => 'Status', 'variance_reason' => 'Explanation'];
    $lines = [business_name(), 'Cash shortages and excess', 'Period ' . fmt_date($from) . ' to ' . fmt_date($to), 'Shortages ' . ugx($vr['shortage']) . ' · Excess ' . ugx($vr['excess']) . ' · Net ' . ugx($vr['net']), 'Generated on ' . fmt_dt(now()) . ' by ' . user()['full_name'] . ' (' . user()['role'] . ')'];
    export_table_download((string)get('format', 'pdf'), 'Cash Shortages and Excess', $cols, $vr['rows'], ['variance'], $lines, 'Cash_Variances_' . $from . '_to_' . $to, 'cashvariance');
}
if ($kind === 'report') {
    require_perm('report.export');
    $key = strtoupper((string)get('r'));
    $def = ReportCatalog::get($key);
    must($def && $def['available'], 'Unknown report.');
    if (!report_allowed($key)) { try { audit('Access denied', 'Security', 'report', $key, null, 'export refused: report not granted'); } catch (Throwable $e) {} must(false, 'You have not been given access to this report.'); }
    $p = ReportRun::params($_GET);
    $run = ReportRun::execute($def, $p);
    $lines = ReportRun::headerLines($def, $p, $run);
    $fmt = (string)get('format', 'csv');
    must(in_array($fmt, ['pdf', 'xlsx', 'xls', 'csv', 'doc', 'json'], true), 'Unknown download format.');
    insert('export_history', ['at' => now(), 'user_id' => uid(), 'kind' => 'report:' . $key, 'format' => $fmt, 'rows_total' => $run['shown']]);
    audit('Data exported', 'Export', 'export', 'report:' . $key, null, $run['shown'] . ' rows (' . $fmt . ')');
    while (ob_get_level() > 0) ob_end_clean();
    $period = str_contains($def['filters'], 'f') ? '_' . ($p['from'] === $p['to'] ? $p['from'] : $p['from'] . '_to_' . $p['to']) : '_as_at_' . reporting_date();
    $file = trim(preg_replace('/[^A-Za-z0-9]+/', '_', $def['title']), '_') . '_' . $key . $period . '_' . date('Hi');
    header('X-Content-Type-Options: nosniff');
    switch ($fmt) {
        case 'pdf': header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="' . $file . '.pdf"'); echo ReportRun::pdf($def, $run, $lines); break;
        case 'xlsx': header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="' . $file . '.xlsx"'); echo ReportRun::xlsx($def, $run, $lines); break;
        case 'xls': header('Content-Type: application/vnd.ms-excel; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.xls"'); echo ReportRun::xls($def, $run, $lines); break;
        case 'doc': header('Content-Type: application/msword; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.doc"'); echo ReportRun::doc($def, $run, $lines); break;
        case 'json': header('Content-Type: application/json; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.json"'); echo ReportRun::json($def, $p, $run, $lines); break;
        default: header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.csv"'); echo ReportRun::csv($def, $run, $lines);
    }
    exit;
} elseif ($kind === 'clientstatement') {   // all of a client's transactions in any format
    require_perm('client.view');
    $c = row('SELECT * FROM clients WHERE id = ?', [(int)get('id')]);
    must((bool)$c, 'Client does not exist.');
    assert_branch((int)$c['branch_id']);
    assert_portfolio_client($c);
    $tt = Clients::totals((int)$c['id']);
    $tr = Clients::transactions((int)$c['id']);
    $cols = ['entry_date' => ['Date', 'date'], 'loan_no' => 'Loan', 'description' => 'Description', 'component' => 'Component', 'debit' => ['Charged', 'money'], 'credit' => ['Paid / waived', 'money'], 'balance' => ['Balance', 'money']];
    $def = ['id' => $c['client_no'], 'title' => 'Client Statement', 'cat' => 'D', 'filters' => '', 'note' => '', 'available' => true, 'info' => ''];
    $run = ['rep' => ['cols' => $cols, 'rows' => $tr, 'totals' => ['debit', 'credit'], 'note' => ''], 'total' => count($tr), 'shown' => count($tr), 'applicable' => []];
    $lines = [business_name(), $c['client_no'] . ' · Client account statement', 'Client: ' . $c['full_name'] . ' · ' . $c['phone'] . ' · Status ' . Clients::state($c),
        'Total borrowed ' . ugx($tt['borrowed']) . ' · Total repaid ' . ugx($tt['repaid']) . ' · Outstanding ' . ugx($tt['outstanding']), 'Generated on ' . fmt_dt(now()) . ' by ' . user()['full_name'] . ' (' . user()['role'] . ')'];
    $fmt = (string)get('format', 'pdf');
    must(in_array($fmt, ['pdf', 'xlsx', 'xls', 'csv', 'doc', 'json'], true), 'Unknown download format.');
    insert('export_history', ['at' => now(), 'user_id' => uid(), 'kind' => 'clientstatement:' . $c['client_no'], 'format' => $fmt, 'rows_total' => count($tr)]);
    audit('Data exported', 'Export', 'export', 'clientstatement:' . $c['client_no'], null, count($tr) . ' entries (' . $fmt . ')');
    while (ob_get_level() > 0) ob_end_clean();
    $file = 'Client_Statement_' . preg_replace('/[^A-Za-z0-9-]+/', '_', $c['client_no']) . '_' . date('Ymd');
    header('X-Content-Type-Options: nosniff');
    $p = ReportRun::params([]);
    switch ($fmt) {
        case 'pdf': header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="' . $file . '.pdf"'); echo ReportRun::pdf($def, $run, $lines); break;
        case 'xlsx': header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="' . $file . '.xlsx"'); echo ReportRun::xlsx($def, $run, $lines); break;
        case 'xls': header('Content-Type: application/vnd.ms-excel; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.xls"'); echo ReportRun::xls($def, $run, $lines); break;
        case 'doc': header('Content-Type: application/msword; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.doc"'); echo ReportRun::doc($def, $run, $lines); break;
        case 'json': header('Content-Type: application/json; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.json"'); echo ReportRun::json($def, $p, $run, $lines); break;
        default: header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.csv"'); echo ReportRun::csv($def, $run, $lines);
    }
    exit;
} elseif ($kind === 'schedule') {   // one loan's repayment schedule in any format (projected from the approved terms, or final once disbursed)
    require_perm('loan.view');
    $l = Loans::get((int)get('id'));
    assert_portfolio_loan($l);
    $doc = Loans::scheduleDoc($l);
    $final = $doc['kind'] === 'Final';
    $cols = ['installment_no' => ['#', 'num'], 'due_date' => ['Due date', 'date'], 'principal_due' => ['Principal', 'money'], 'interest_due' => ['Interest', 'money'], 'total_due' => ['Expected payment', 'money']];
    $sum = ['principal_due', 'interest_due', 'total_due'];
    if ($final) { $cols += ['paid' => ['Paid', 'money'], 'remaining' => ['Remaining', 'money'], 'state' => 'Status']; $sum = array_merge($sum, ['paid', 'remaining']); }
    $def = ['id' => $l['loan_no'], 'title' => 'Repayment Schedule', 'cat' => 'D', 'filters' => '', 'note' => $doc['note'], 'available' => true, 'info' => ''];
    $run = ['rep' => ['cols' => $cols, 'rows' => $doc['rows'], 'totals' => $sum, 'note' => $doc['note']], 'total' => count($doc['rows']), 'shown' => count($doc['rows']), 'applicable' => []];
    $lines = [business_name(), $l['loan_no'] . ' · Repayment schedule (' . strtolower($doc['kind']) . ')',
        'Client: ' . $l['client_name'] . ' (' . $l['client_no'] . ') · Officer: ' . $l['officer_name'],
        'Principal ' . ugx($l['approved_principal']) . ' · Interest ' . ugx($l['interest_amount']) . ' (' . bp_to_pct((int)$l['rate_bp']) . '% per month, ' . $l['interest_method'] . ') · Total ' . ugx($l['approved_principal'] + $l['interest_amount']) . ' · ' . ucfirst($l['frequency']) . ' repayment',
        ($final ? 'Disbursed ' : 'Expected release ') . fmt_date($doc['basis']) . ' · Maturity ' . fmt_date($doc['due']),
        $doc['note'], 'Generated on ' . fmt_dt(now()) . ' by ' . user()['full_name'] . ' (' . user()['role'] . ')'];
    $fmt = (string)get('format', 'pdf');
    must(in_array($fmt, ['pdf', 'xlsx', 'xls', 'csv', 'doc', 'json'], true), 'Unknown download format.');
    insert('export_history', ['at' => now(), 'user_id' => uid(), 'kind' => 'schedule:' . $l['loan_no'], 'format' => $fmt, 'rows_total' => count($doc['rows'])]);
    audit('Data exported', 'Export', 'export', 'schedule:' . $l['loan_no'], null, count($doc['rows']) . ' instalments (' . $fmt . ')');
    while (ob_get_level() > 0) ob_end_clean();
    $file = 'Repayment_Schedule_' . preg_replace('/[^A-Za-z0-9-]+/', '_', $l['loan_no']) . '_' . strtolower($doc['kind']) . '_' . date('Ymd');
    header('X-Content-Type-Options: nosniff');
    $p = ReportRun::params([]);
    switch ($fmt) {
        case 'pdf': header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="' . $file . '.pdf"'); echo ReportRun::pdf($def, $run, $lines); break;
        case 'xlsx': header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="' . $file . '.xlsx"'); echo ReportRun::xlsx($def, $run, $lines); break;
        case 'xls': header('Content-Type: application/vnd.ms-excel; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.xls"'); echo ReportRun::xls($def, $run, $lines); break;
        case 'doc': header('Content-Type: application/msword; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.doc"'); echo ReportRun::doc($def, $run, $lines); break;
        case 'json': header('Content-Type: application/json; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.json"'); echo ReportRun::json($def, $p, $run, $lines); break;
        default: header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $file . '.csv"'); echo ReportRun::csv($def, $run, $lines);
    }
    exit;
} elseif ($kind === 'audit') {
    require_perm('audit.all'); require_perm('report.export');
    $w = ['substr(at,1,10) BETWEEN ? AND ?']; $p = [is_date(get('from')) ? get('from') : '2000-01-01', is_date(get('to')) ? get('to') : today()];
    if ((int)get('user')) { $w[] = 'user_id = ?'; $p[] = (int)get('user'); }
    if (get('module') !== '') { $w[] = 'module = ?'; $p[] = get('module'); }
    $rs = rows('SELECT at, username, business_date, module, action, record_type, record_id, prev_value, new_value, reason, approval_ref, ip FROM audit_logs WHERE ' . implode(' AND ', $w) . ' ORDER BY id', $p);
    $data = [['When', 'User', 'Business date', 'Module', 'Action', 'Record type', 'Record', 'Before', 'After', 'Reason', 'Approval ref', 'IP'], array_map('array_values', $rs)];
    $name = 'audit_trail';
} else {
    require_perm('export.run');
    $queries = [
        'clients' => ['SELECT client_no, full_name, gender, dob, nin, phone, phone2, address, village, parish, subcounty, county, district, occupation, employer, business_name, monthly_income, monthly_expenses, other_debt, status, registered_at FROM clients WHERE ' . branch_scope('branch_id') . ' ORDER BY id',
            ['Client ID', 'Name', 'Gender', 'DOB', 'NIN', 'Phone', 'Phone 2', 'Address', 'Village', 'Parish', 'Sub-county', 'County', 'District', 'Occupation', 'Employer', 'Business', 'Monthly income', 'Monthly expenses', 'Other debt', 'Status', 'Registered']],
        'loans' => ["SELECT l.loan_no, c.client_no, c.full_name, l.application_date, l.amount_requested, l.approved_principal, l.rate_bp/100.0 AS rate_pct, l.interest_amount, l.total_fees, l.net_disbursement, l.disbursement_date, l.due_date, b.principal_out, b.interest_out, b.penalty_out, b.total_out, l.status
            FROM loans l JOIN clients c ON c.id = l.client_id JOIN v_loan_balances b ON b.loan_id = l.id WHERE " . branch_scope('l.branch_id') . " ORDER BY l.id",
            ['Loan', 'Client ID', 'Client', 'Applied', 'Requested', 'Approved', 'Rate %', 'Interest', 'Total fees', 'Net disbursed', 'Disbursed', 'Due', 'Principal out', 'Interest out', 'Penalty out', 'Total out', 'Status']],
        'payments' => ["SELECT r.receipt_no, p.business_date, l.loan_no, c.full_name, p.amount, p.method, p.reference, u.full_name, p.status, p.reversal_reason FROM payments p LEFT JOIN receipts r ON r.payment_id = p.id JOIN loans l ON l.id = p.loan_id JOIN clients c ON c.id = p.client_id JOIN users u ON u.id = p.cashier_id WHERE " . branch_scope('p.branch_id') . " ORDER BY p.id",
            ['Receipt', 'Business date', 'Loan', 'Client', 'Amount', 'Method', 'Reference', 'Cashier', 'Status', 'Reversal reason']],
        'schedules' => ["SELECT l.loan_no, c.full_name, s.installment_no, s.due_date, s.principal_due, s.interest_due, s.total_due FROM repayment_schedules s JOIN loans l ON l.id = s.loan_id JOIN clients c ON c.id = l.client_id WHERE s.status = 'Current' AND " . branch_scope('l.branch_id') . " ORDER BY l.id, s.installment_no",
            ['Loan', 'Client', 'Instalment', 'Due date', 'Principal', 'Interest', 'Total']],
        'receipts' => ["SELECT r.receipt_no, r.issued_at, r.status, r.print_count, p.amount, p.method, l.loan_no, c.full_name FROM receipts r JOIN payments p ON p.id = r.payment_id JOIN loans l ON l.id = p.loan_id JOIN clients c ON c.id = p.client_id WHERE " . branch_scope('p.branch_id') . " ORDER BY r.id",
            ['Receipt', 'Issued', 'Status', 'Printed', 'Amount', 'Method', 'Loan', 'Client']],
        'cashbook' => ["SELECT business_date, created_at, category, method, CASE WHEN direction=1 THEN amount ELSE 0 END, CASE WHEN direction=-1 THEN amount ELSE 0 END, is_cash, reference, description FROM cash_movements WHERE " . branch_scope('branch_id') . " ORDER BY id",
            ['Business date', 'Time', 'Type', 'Method', 'In', 'Out', 'Cash (1/0)', 'Reference', 'Description']],
        'eod' => ["SELECT business_date, version, status, submitted_at, reviewed_at, review_notes, backup_status FROM eod_records WHERE " . branch_scope('branch_id') . " ORDER BY business_date, version", ['Business date', 'Version', 'Status', 'Submitted', 'Reviewed', 'Notes', 'Backup']],
    ];
    must(isset($queries[$kind]), 'Unknown export.');
    $stmt = q($queries[$kind][0]);
    $data = [$queries[$kind][1], $stmt->fetchAll(PDO::FETCH_NUM)];
    $name = $kind;
}

[$head, $body] = $data;
insert('export_history', ['at' => now(), 'user_id' => uid(), 'kind' => $kind . ($kind === 'report' ? ':' . get('r') : ''), 'format' => $format, 'rows_total' => count($body)]);
audit('Data exported', 'Export', 'export', $kind, null, count($body) . ' rows (' . $format . ')');
while (ob_get_level() > 0) ob_end_clean();
$file = preg_replace('/[^A-Za-z0-9_.-]/', '_', $name) . '_' . date('Ymd_His');
if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, $head);
    foreach ($body as $r) fputcsv($out, array_map(fn($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $r));   // neutralise spreadsheet formulas
    fclose($out);
} else {
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file . '.xml"');
    $cell = function ($v) {
        $t = is_numeric($v) && !preg_match('/^0\d/', (string)$v) ? 'Number' : 'String';
        return '<Cell><Data ss:Type="' . $t . '">' . htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</Data></Cell>';
    };
    echo '<?xml version="1.0" encoding="UTF-8"?><?mso-application progid="Excel.Sheet"?>'
        . '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Styles><Style ss:ID="h"><Font ss:Bold="1"/></Style></Styles>'
        . '<Worksheet ss:Name="' . htmlspecialchars(substr(preg_replace('/[^A-Za-z0-9 ]/', '', $name) ?: 'Data', 0, 30), ENT_XML1) . '"><Table>';
    foreach (letterhead_lines() as $i => $line) echo '<Row' . ($i === 0 ? ' ss:StyleID="h"' : '') . '><Cell><Data ss:Type="String">' . htmlspecialchars($line, ENT_XML1) . '</Data></Cell></Row>';
    echo '<Row><Cell><Data ss:Type="String">' . htmlspecialchars($name . ' · generated ' . now(), ENT_XML1) . '</Data></Cell></Row><Row/><Row ss:StyleID="h">';
    foreach ($head as $h) echo '<Cell><Data ss:Type="String">' . htmlspecialchars((string)$h, ENT_XML1) . '</Data></Cell>';
    echo '</Row>';
    foreach ($body as $r) { echo '<Row>'; foreach ($r as $v) echo $cell($v); echo '</Row>'; }
    echo '</Table></Worksheet></Workbook>';
}
exit;
