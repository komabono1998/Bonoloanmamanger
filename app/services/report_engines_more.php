<?php
/**
 * Report engines added for the management reporting list (client, loan, repayment, arrears, financial and management reports).
 * They live in a trait so the engine class stays readable; they use the same helpers (R, x) and the same scope rules.
 */
trait ReportEnginesMore
{
    // ================================================================= client reports
    private static function active_clients(array $f): array
    {
        $x = self::x($f);
        return self::R($x['brCol'] + ['client_no' => 'Client ID', 'full_name' => 'Name', 'phone' => 'Phone', 'category' => 'Category', 'open_loans' => ['Open loans', 'num'], 'outstanding' => ['Total owed', 'money'], 'last_payment' => ['Last payment', 'date'], 'registered' => ['Registered', 'date']],
            rows("SELECT br.name AS branch, c.client_no, c.full_name, c.phone, COALESCE(c.category, '') AS category,
                  (SELECT COUNT(*) FROM loans l WHERE l.client_id = c.id AND l.status IN ('Active','Overdue')) AS open_loans,
                  COALESCE((SELECT SUM(b.total_out) FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.client_id = c.id AND l.status IN ('Active','Overdue')),0) AS outstanding,
                  (SELECT MAX(p.business_date) FROM payments p WHERE p.client_id = c.id AND p.status = 'Posted') AS last_payment, substr(c.registered_at, 1, 10) AS registered
                  FROM clients c JOIN branches br ON br.id = c.branch_id WHERE COALESCE(c.client_status, c.status) = 'Active' AND " . $x['B']('c.branch_id') . client_scope('c') . ' ORDER BY c.full_name'),
            ['open_loans', 'outstanding'], 'Clients whose status is Active. Open loans and the amount owed are as at today.');
    }

    private static function client_balances(array $f): array
    {
        $x = self::x($f);
        return self::R($x['brCol'] + ['client_no' => 'Client ID', 'full_name' => 'Client', 'phone' => 'Phone', 'loans' => ['Open loans', 'num'], 'overdue_loans' => ['Overdue loans', 'num'], 'principal' => ['Principal', 'money'], 'interest' => ['Interest', 'money'], 'penalty' => ['Penalties', 'money'], 'fees' => ['Fees', 'money'], 'total' => ['Total owed', 'money']],
            rows("SELECT br.name AS branch, c.client_no, c.full_name, c.phone, COUNT(*) AS loans, SUM(CASE WHEN l.status = 'Overdue' THEN 1 ELSE 0 END) AS overdue_loans, COALESCE(SUM(b.principal_out),0) AS principal,
                  COALESCE(SUM(b.interest_out),0) AS interest, COALESCE(SUM(b.penalty_out),0) AS penalty, COALESCE(SUM(b.fee_out),0) AS fees, COALESCE(SUM(b.total_out),0) AS total
                  FROM loans l JOIN clients c ON c.id = l.client_id JOIN v_loan_balances b ON b.loan_id = l.id JOIN branches br ON br.id = l.branch_id WHERE l.status IN ('Active','Overdue') AND {$x['LB']}
                  GROUP BY br.name, c.id, c.client_no, c.full_name, c.phone ORDER BY total DESC"),
            ['loans', 'overdue_loans', 'principal', 'interest', 'penalty', 'fees', 'total'], 'Everything each client owes on open loans, largest balance first.');
    }

    private static function client_demographics(array $f): array
    {
        $x = self::x($f);
        $scope = $x['B']('c.branch_id') . client_scope('c');
        $total = (int)val("SELECT COUNT(*) FROM clients c WHERE 1 = 1 AND $scope");
        $out = [];
        $add = function (string $dim, array $pairs) use (&$out, $total) {
            foreach ($pairs as $label => $n) $out[] = ['dimension' => $dim, 'value' => $label === '' ? 'Not recorded' : (string)$label, 'n' => (int)$n, 'share' => $total > 0 ? round($n / $total * 100, 1) . '%' : '0%'];
        };
        foreach (['gender' => 'Gender', 'marital_status' => 'Marital status', 'category' => 'Client category', 'employment_type' => 'Employment type', 'residence_type' => 'Residence', 'district' => 'District'] as $col => $label) {
            $pairs = [];
            foreach (rows("SELECT COALESCE(c.$col, '') AS v, COUNT(*) AS n FROM clients c WHERE $scope GROUP BY COALESCE(c.$col, '') ORDER BY n DESC" . ($col === 'district' ? ' LIMIT 15' : '')) as $r) $pairs[$r['v']] = $r['n'];
            $add($label, $pairs);
        }
        $bands = ['Under 21' => 0, '21–30' => 0, '31–40' => 0, '41–50' => 0, '51–60' => 0, 'Over 60' => 0, 'Not recorded' => 0];
        foreach (rows("SELECT c.dob FROM clients c WHERE $scope") as $r) {
            if (empty($r['dob'])) { $bands['Not recorded']++; continue; }
            $age = (int)(new DateTimeImmutable($r['dob']))->diff(new DateTimeImmutable($x['asOf']))->y;
            $bands[$age < 21 ? 'Under 21' : ($age <= 30 ? '21–30' : ($age <= 40 ? '31–40' : ($age <= 50 ? '41–50' : ($age <= 60 ? '51–60' : 'Over 60'))))]++;
        }
        $add('Age group', array_filter($bands, fn($n) => $n > 0));
        $pairs = [];
        foreach (rows("SELECT COALESCE(c.client_status, c.status) AS v, COUNT(*) AS n FROM clients c WHERE $scope GROUP BY COALESCE(c.client_status, c.status)") as $r) $pairs[$r['v']] = $r['n'];
        $add('Client status', $pairs);
        return self::R(['dimension' => 'Dimension', 'value' => 'Value', 'n' => ['Clients', 'num'], 'share' => ['Share', 'pct']], $out, [], 'All ' . $total . ' registered clients in scope, counted several ways. Each dimension adds up to the same total.');
    }

    // ================================================================= loan reports
    private static function loan_performance(array $f): array
    {
        $x = self::x($f);
        $rs = rows("SELECT br.name AS branch, l.loan_no, c.full_name, u.full_name AS officer, COALESCE(pr.name, 'General lending policy') AS product, l.disbursement_date, l.approved_principal AS principal, (l.approved_principal + l.interest_amount) AS contractual,
                    COALESCE((SELECT SUM(a.amount) FROM payment_allocations a JOIN payments p ON p.id = a.payment_id WHERE a.loan_id = l.id AND p.status = 'Posted' AND a.component IN ('principal','interest')),0) AS paid,
                    COALESCE((SELECT SUM(s.total_due) FROM repayment_schedules s WHERE s.loan_id = l.id AND s.status = 'Current' AND s.due_date <= ?),0) AS expected,
                    b.total_out AS outstanding, l.overdue_since, l.status
                    FROM loans l JOIN clients c ON c.id = l.client_id JOIN users u ON u.id = l.officer_id JOIN branches br ON br.id = l.branch_id JOIN v_loan_balances b ON b.loan_id = l.id LEFT JOIN loan_products pr ON pr.id = l.product_id
                    WHERE l.disbursed_at IS NOT NULL AND l.disbursement_date BETWEEN ? AND ? AND {$x['LB']}{$x['offW']} ORDER BY l.disbursement_date, l.id", [$x['asOf'], $x['from'], $x['to']]);
        foreach ($rs as &$r) {
            $r['pct_repaid'] = (int)$r['contractual'] > 0 ? round($r['paid'] / $r['contractual'] * 100, 1) . '%' : '—';
            $r['days'] = $r['overdue_since'] ? days_between($r['overdue_since'], $x['asOf']) : 0;
            $r['performance'] = $r['status'] === 'Closed' ? 'Repaid' : ((int)$r['expected'] <= (int)$r['paid'] ? 'On track' : ($r['days'] > 30 ? 'Poor' : 'Behind'));
        }
        unset($r);
        return self::R($x['brCol'] + ['loan_no' => 'Loan', 'full_name' => 'Client', 'officer' => 'Officer', 'product' => 'Product', 'disbursement_date' => ['Disbursed', 'date'], 'principal' => ['Principal', 'money'], 'contractual' => ['Principal + interest', 'money'], 'paid' => ['Repaid', 'money'], 'pct_repaid' => ['% repaid', 'pct'],
            'expected' => ['Due by today', 'money'], 'outstanding' => ['Still owed', 'money'], 'days' => ['Days overdue', 'num'], 'performance' => ['Performance', 'badge'], 'status' => ['Status', 'badge']],
            $rs, ['principal', 'contractual', 'paid', 'expected', 'outstanding'], 'Loans released in the period. "On track" = repaid at least what the schedule says was due by today; "Behind" = less; "Poor" = more than 30 days overdue.');
    }

    private static function product_performance_real(array $f): array
    {
        $x = self::x($f);
        $rs = rows("SELECT COALESCE(pr.name, 'General lending policy') AS product, COUNT(*) AS n, COALESCE(SUM(l.approved_principal),0) AS principal, COALESCE(SUM(CASE WHEN l.status IN ('Active','Overdue') THEN b.principal_out ELSE 0 END),0) AS principal_out,
                    SUM(CASE WHEN l.status = 'Overdue' THEN 1 ELSE 0 END) AS overdue_n, COALESCE(SUM(CASE WHEN l.status = 'Overdue' AND l.overdue_since IS NOT NULL AND " . sql_daydiff('?', 'l.overdue_since') . " > 30 THEN b.principal_out ELSE 0 END),0) AS par30,
                    COALESCE(SUM(l.interest_amount),0) AS interest, SUM(CASE WHEN l.status = 'Closed' THEN 1 ELSE 0 END) AS closed_n
                    FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id LEFT JOIN loan_products pr ON pr.id = l.product_id WHERE l.disbursed_at IS NOT NULL AND l.disbursement_date BETWEEN ? AND ? AND {$x['LB']}
                    GROUP BY COALESCE(pr.name, 'General lending policy') ORDER BY principal DESC", [$x['asOf'], $x['from'], $x['to']]);
        $apps = [];
        foreach (rows("SELECT COALESCE(pr.name, 'General lending policy') AS product, COUNT(*) AS n, SUM(CASE WHEN l.approved_by IS NOT NULL THEN 1 ELSE 0 END) AS approved, SUM(CASE WHEN l.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected
                       FROM loans l LEFT JOIN loan_products pr ON pr.id = l.product_id WHERE l.application_date BETWEEN ? AND ? AND {$x['LB']} GROUP BY COALESCE(pr.name, 'General lending policy')", [$x['from'], $x['to']]) as $r) $apps[$r['product']] = $r;
        foreach (array_keys($apps) as $pn) if (!in_array($pn, array_column($rs, 'product'), true)) $rs[] = ['product' => $pn, 'n' => 0, 'principal' => 0, 'principal_out' => 0, 'overdue_n' => 0, 'par30' => 0, 'interest' => 0, 'closed_n' => 0];
        foreach ($rs as &$r) {
            $r['applications'] = (int)($apps[$r['product']]['n'] ?? 0); $r['approved'] = (int)($apps[$r['product']]['approved'] ?? 0); $r['rejected'] = (int)($apps[$r['product']]['rejected'] ?? 0);
            $r['par30_pct'] = (int)$r['principal_out'] > 0 ? round($r['par30'] / $r['principal_out'] * 100, 1) . '%' : '0%';
        }
        unset($r);
        return self::R(['product' => 'Loan product', 'applications' => ['Applications', 'num'], 'approved' => ['Approved', 'num'], 'rejected' => ['Rejected', 'num'], 'n' => ['Loans disbursed', 'num'], 'principal' => ['Principal disbursed', 'money'], 'interest' => ['Interest charged', 'money'], 'principal_out' => ['Principal outstanding', 'money'],
            'overdue_n' => ['Overdue loans', 'num'], 'par30_pct' => ['PAR 30', 'pct'], 'closed_n' => ['Fully repaid', 'num']], $rs, ['applications', 'approved', 'rejected', 'n', 'principal', 'interest', 'principal_out', 'overdue_n', 'closed_n'],
            'Applications are counted by application date and loans by disbursement date, both in the period. Outstanding and overdue figures are as at today. PAR 30 = principal of loans over 30 days overdue as a share of the principal outstanding.');
    }

    // ================================================================= repayment reports
    /** Repayments grouped by week or month, with the payment channel and what the money paid off. */
    private static function repaymentsByPeriod(array $f, string $by): array
    {
        $x = self::x($f);
        $pay = rows("SELECT p.business_date AS d, p.method, COUNT(*) AS n, COALESCE(SUM(p.amount),0) AS amt FROM payments p JOIN loans l ON l.id = p.loan_id WHERE p.status = 'Posted' AND p.business_date BETWEEN ? AND ? AND " . $x['B']('p.branch_id') . loan_scope('l') . $x['offW'] . ' GROUP BY p.business_date, p.method', [$x['from'], $x['to']]);
        $al = rows("SELECT p.business_date AS d, a.component, COALESCE(SUM(a.amount),0) AS amt FROM payment_allocations a JOIN payments p ON p.id = a.payment_id JOIN loans l ON l.id = a.loan_id WHERE p.status = 'Posted' AND p.business_date BETWEEN ? AND ? AND " . $x['B']('p.branch_id') . loan_scope('l') . $x['offW'] . ' GROUP BY p.business_date, a.component', [$x['from'], $x['to']]);
        $key = function (string $d) use ($by): array {
            $t = strtotime($d);
            if ($by === 'month') return [date('Y-m', $t), date('F Y', $t)];
            $mon = strtotime('monday this week', $t); $sun = strtotime('+6 days', $mon);
            return [date('Y-m-d', $mon), 'Week of ' . date('j M', $mon) . ' – ' . date('j M Y', $sun)];
        };
        $g = [];
        $blank = fn(string $label) => ['period' => $label, 'receipts' => 0, 'total' => 0, 'cash' => 0, 'bank' => 0, 'mobile' => 0, 'other' => 0, 'principal' => 0, 'interest' => 0, 'penalty' => 0, 'fees' => 0, 'credit' => 0];
        foreach ($pay as $r) {
            [$k, $label] = $key($r['d']);
            $g[$k] ??= $blank($label);
            $g[$k]['receipts'] += (int)$r['n']; $g[$k]['total'] += (int)$r['amt'];
            $m = ['Cash' => 'cash', 'Bank Transfer' => 'bank', 'Mobile Money' => 'mobile'][$r['method']] ?? 'other';
            $g[$k][$m] += (int)$r['amt'];
        }
        foreach ($al as $r) {
            [$k, $label] = $key($r['d']);
            $g[$k] ??= $blank($label);
            $c = ['principal' => 'principal', 'interest' => 'interest', 'penalty' => 'penalty', 'fee' => 'fees', 'credit' => 'credit'][$r['component']] ?? null;
            if ($c) $g[$k][$c] += (int)$r['amt'];
        }
        ksort($g);
        return self::R(['period' => $by === 'month' ? 'Month' : 'Week', 'receipts' => ['Receipts', 'num'], 'total' => ['Total repaid', 'money'], 'cash' => ['Cash', 'money'], 'bank' => ['Bank', 'money'], 'mobile' => ['Mobile money', 'money'], 'other' => ['Other', 'money'],
            'principal' => ['Principal', 'money'], 'interest' => ['Interest', 'money'], 'penalty' => ['Penalties', 'money'], 'fees' => ['Fees', 'money'], 'credit' => ['Held as credit', 'money']], array_values($g),
            ['receipts', 'total', 'cash', 'bank', 'mobile', 'other', 'principal', 'interest', 'penalty', 'fees', 'credit'], 'Posted repayments by business date, grouped by ' . $by . '. Reversed payments are not counted.');
    }

    private static function repayments_weekly(array $f): array { return self::repaymentsByPeriod($f, 'week'); }
    private static function repayments_monthly(array $f): array { return self::repaymentsByPeriod($f, 'month'); }

    private static function collection_by_branch(array $f): array
    {
        $x = self::x($f);
        $out = [];
        foreach ($x['only'] ?? accessible_branch_ids() as $b) {
            $b = (int)$b;
            $r = row("SELECT COUNT(*) AS n, COALESCE(SUM(p.amount),0) AS total FROM payments p JOIN loans l ON l.id = p.loan_id WHERE p.status = 'Posted' AND p.business_date BETWEEN ? AND ? AND p.branch_id = ?" . loan_scope('l'), [$x['from'], $x['to'], $b]);
            $comp = [];
            foreach (rows("SELECT a.component, COALESCE(SUM(a.amount),0) AS amt FROM payment_allocations a JOIN payments p ON p.id = a.payment_id JOIN loans l ON l.id = a.loan_id WHERE p.status = 'Posted' AND p.business_date BETWEEN ? AND ? AND p.branch_id = ?" . loan_scope('l') . ' GROUP BY a.component', [$x['from'], $x['to'], $b]) as $c) $comp[$c['component']] = (int)$c['amt'];
            $exp = (int)val("SELECT COALESCE(SUM(s.total_due),0) FROM repayment_schedules s JOIN loans l ON l.id = s.loan_id WHERE s.status = 'Current' AND s.due_date BETWEEN ? AND ? AND l.branch_id = ?" . loan_scope('l'), [$x['from'], $x['to'], $b]);
            $out[] = ['branch' => branch_name($b), 'receipts' => (int)$r['n'], 'total' => (int)$r['total'], 'principal' => $comp['principal'] ?? 0, 'interest' => $comp['interest'] ?? 0, 'penalty' => $comp['penalty'] ?? 0, 'fees' => $comp['fee'] ?? 0, 'expected' => $exp,
                'efficiency' => $exp > 0 ? round($r['total'] / $exp * 100, 1) . '%' : '—'];
        }
        usort($out, fn($a, $b) => $b['total'] <=> $a['total']);
        return self::R(['branch' => 'Branch', 'receipts' => ['Receipts', 'num'], 'total' => ['Collected', 'money'], 'principal' => ['Principal', 'money'], 'interest' => ['Interest', 'money'], 'penalty' => ['Penalties', 'money'], 'fees' => ['Fees', 'money'], 'expected' => ['Instalments due', 'money'], 'efficiency' => ['Collected ÷ due', 'pct']],
            $out, ['receipts', 'total', 'principal', 'interest', 'penalty', 'fees', 'expected'], 'Posted repayments of each branch\'s loans in the period, against the instalments that fell due in the same period.');
    }

    private static function componentCollection(array $f, string $comp, string $label): array
    {
        $x = self::x($f);
        return self::R($x['brCol'] + ['business_date' => ['Date', 'date'], 'receipt_no' => 'Receipt', 'loan_no' => 'Loan', 'full_name' => 'Client', 'officer' => 'Officer', 'method' => 'Channel', 'amount' => [$label . ' collected', 'money']],
            rows("SELECT br.name AS branch, p.business_date, r.receipt_no, l.loan_no, c.full_name, u.full_name AS officer, p.method, a.amount
                  FROM payment_allocations a JOIN payments p ON p.id = a.payment_id JOIN loans l ON l.id = a.loan_id JOIN clients c ON c.id = l.client_id JOIN users u ON u.id = l.officer_id JOIN branches br ON br.id = p.branch_id LEFT JOIN receipts r ON r.payment_id = p.id
                  WHERE a.component = ? AND a.amount > 0 AND p.status = 'Posted' AND p.business_date BETWEEN ? AND ? AND " . $x['B']('p.branch_id') . loan_scope('l') . $x['offW'] . ' ORDER BY p.business_date, p.id', [$comp, $x['from'], $x['to']]),
            ['amount'], $label . ' actually received through repayments in the period (cash basis), one line per payment.');
    }

    private static function interest_collection(array $f): array { return self::componentCollection($f, 'interest', 'Interest'); }
    private static function penalty_collection(array $f): array { return self::componentCollection($f, 'penalty', 'Penalty'); }

    // ================================================================= arrears
    private static function non_performing(array $f): array
    {
        $x = self::x($f);
        $limit = $x['days'] > 0 ? $x['days'] : 90;
        $rs = rows("SELECT br.name AS branch, l.loan_no, c.full_name, c.phone, u.full_name AS officer, ru.full_name AS recovery, " . sql_daydiff('?', 'l.overdue_since') . " AS days, b.principal_out, b.interest_out, b.penalty_out, b.total_out, b.last_payment_date, l.collection_status
                    FROM loans l JOIN clients c ON c.id = l.client_id JOIN users u ON u.id = l.officer_id JOIN branches br ON br.id = l.branch_id JOIN v_loan_balances b ON b.loan_id = l.id LEFT JOIN users ru ON ru.id = l.recovery_officer_id
                    WHERE l.status = 'Overdue' AND l.overdue_since IS NOT NULL AND " . sql_daydiff('?', 'l.overdue_since') . " > ? AND {$x['LB']}{$x['offW']} ORDER BY days DESC", [$x['asOf'], $x['asOf'], $limit]);
        foreach ($rs as &$r) $r['class'] = Recovery::classOf((int)$r['days']);
        unset($r);
        $port = (int)val("SELECT COALESCE(SUM(b.principal_out),0) FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.status IN ('Active','Overdue') AND {$x['LB']}");
        $np = array_sum(array_map(fn($r) => (int)$r['principal_out'], $rs));
        return self::R($x['brCol'] + ['loan_no' => 'Loan', 'full_name' => 'Client', 'phone' => 'Phone', 'officer' => 'Loan officer', 'recovery' => 'Recovery officer', 'days' => ['Days past due', 'num'], 'class' => ['Risk class', 'badge'], 'principal_out' => ['Principal', 'money'], 'interest_out' => ['Interest', 'money'],
            'penalty_out' => ['Penalty', 'money'], 'total_out' => ['Total owed', 'money'], 'last_payment_date' => ['Last payment', 'date'], 'collection_status' => ['Collection status', 'badge']], $rs, ['principal_out', 'interest_out', 'penalty_out', 'total_out'],
            'Loans more than ' . $limit . ' days past due (change the number in "Days"). Non-performing principal ' . ugx($np) . ' = ' . ($port > 0 ? round($np / $port * 100, 1) : 0) . '% of the principal outstanding.');
    }

    // ================================================================= financial
    private static function cashbook_statement(array $f): array
    {
        $x = self::x($f);
        $rows = [];
        foreach (CashBook::BASES as $k => $label) {
            foreach (CashBook::daily($x['from'], $x['to'], $k, $x['only'])['days'] as $d) $rows[] = ['basis' => $label] + $d;
        }
        usort($rows, fn($a, $b) => [$a['date'], $a['basis']] <=> [$b['date'], $b['basis']]);
        return self::R(['date' => ['Date', 'date'], 'basis' => 'Cash', 'opening' => ['Opening balance', 'money'], 'repayments' => ['Loan repayments', 'money'], 'other_receipts' => ['Other cash receipts', 'money'], 'transfers_in' => ['Transfers in', 'money'], 'disbursements' => ['Loan disbursements', 'money'],
            'expenses' => ['Operational expenses', 'money'], 'transfers_out' => ['Transfers out', 'money'], 'other_payments' => ['Other payments', 'money'], 'closing' => ['Expected closing', 'money'], 'counted' => ['Counted', 'money'], 'difference' => ['Difference', 'money']], $rows,
            ['repayments', 'other_receipts', 'transfers_in', 'disbursements', 'expenses', 'transfers_out', 'other_payments'], 'The daily cashbook for tills, safes, bank accounts and mobile-money wallets: opening balance plus receipts less payments gives the expected closing balance; for tills the counted cash and the difference are shown.');
    }

    private static function bank_recon_report(array $f): array
    {
        $x = self::x($f);
        $rows = [];
        foreach (Channels::accounts(true, $x['only']) as $a) {
            if ($a['type'] === 'safe') continue;
            $p = BankRecon::position((int)$a['id']);
            $rows[] = ['branch' => $a['branch'], 'account' => $a['name'], 'kind' => Channels::TYPES[$a['type']] ?? $a['type'], 'statement_date' => $p['statement']['date_to'] ?? null, 'statement' => $p['statement_balance'], 'book' => $p['book'], 'difference' => $p['diff'],
                'open_lines' => $p['unmatched_stmt_n'], 'open_lines_sum' => $p['unmatched_stmt_sum'], 'book_only' => $p['unmatched_book_n'], 'book_only_sum' => $p['unmatched_book_sum'], 'unexplained' => $p['unexplained'],
                'status' => !$p['statement'] ? 'No statement' : ($p['unexplained'] === 0 && !$p['unmatched_stmt_n'] ? 'Reconciled' : 'Differences'), 'signed' => $p['last_signoff']['as_at'] ?? null];
        }
        return self::R($x['brCol'] + ['account' => 'Account', 'kind' => 'Kind', 'statement_date' => ['Statement to', 'date'], 'statement' => ['Statement balance', 'money'], 'book' => ['Books say', 'money'], 'difference' => ['Difference', 'money'], 'open_lines' => ['Statement lines to resolve', 'num'], 'open_lines_sum' => ['Their total', 'money'],
            'book_only' => ['In books, not on statement', 'num'], 'book_only_sum' => ['Their total', 'money'], 'unexplained' => ['Unexplained', 'money'], 'signed' => ['Last signed off', 'date'], 'status' => ['Status', 'badge']], $rows, ['open_lines', 'open_lines_sum', 'book_only', 'book_only_sum'],
            'Each bank and mobile-money account against the latest statement uploaded for it. Unexplained must be nil before the reconciliation can be signed off.');
    }

    private static function income_expenditure(array $f): array
    {
        $x = self::x($f);
        $c = fn(string $comp) => (int)val("SELECT COALESCE(SUM(a.amount),0) FROM payment_allocations a JOIN payments p ON p.id = a.payment_id JOIN loans l ON l.id = a.loan_id WHERE a.component = ? AND p.status = 'Posted' AND p.business_date BETWEEN ? AND ? AND " . $x['B']('p.branch_id') . loan_scope('l'), [$comp, $x['from'], $x['to']]);
        $fees = (int)val("SELECT COALESCE(SUM(d.processing_fee + d.application_fee + d.inspection_fee + d.other_deductions),0) FROM disbursements d JOIN loans l ON l.id = d.loan_id WHERE d.business_date BETWEEN ? AND ? AND {$x['LB']}", [$x['from'], $x['to']]);
        $other = (int)val("SELECT COALESCE(SUM(m.amount),0) FROM cash_movements m WHERE m.ref_type = 'other_receipt' AND m.direction = 1 AND COALESCE(m.reference, '') <> 'capital' AND m.business_date BETWEEN ? AND ? AND " . $x['B']('m.branch_id'), [$x['from'], $x['to']]);
        $rows = [['section' => 'Income', 'item' => 'Interest received on repayments', 'amount' => $c('interest')], ['section' => 'Income', 'item' => 'Fees deducted at disbursement', 'amount' => $fees], ['section' => 'Income', 'item' => 'Fees paid through repayments', 'amount' => $c('fee')],
            ['section' => 'Income', 'item' => 'Penalties received', 'amount' => $c('penalty')], ['section' => 'Income', 'item' => 'Other income (forms, membership, donations, bank interest)', 'amount' => $other]];
        $inc = array_sum(array_column($rows, 'amount'));
        $rows[] = ['section' => 'Income', 'item' => 'TOTAL INCOME', 'amount' => $inc];
        $exp = 0;
        foreach (rows("SELECT c.name AS item, COALESCE(SUM(e.amount),0) AS amount FROM expenses e JOIN expense_categories c ON c.id = e.category_id WHERE e.status = 'Paid' AND e.paid_business_date BETWEEN ? AND ? AND " . $x['B']('e.branch_id') . ' GROUP BY c.id, c.name ORDER BY amount DESC', [$x['from'], $x['to']]) as $r) { $rows[] = ['section' => 'Expenditure', 'item' => $r['item'], 'amount' => (int)$r['amount']]; $exp += (int)$r['amount']; }
        $rows[] = ['section' => 'Expenditure', 'item' => 'TOTAL EXPENDITURE', 'amount' => $exp];
        $rows[] = ['section' => 'Result', 'item' => $inc >= $exp ? 'SURPLUS (income less expenditure)' : 'DEFICIT (expenditure exceeds income)', 'amount' => $inc - $exp];
        return self::R(['section' => 'Part', 'item' => 'Item', 'amount' => ['Amount (UGX)', 'money']], $rows, [], 'Cash basis: what was actually received and paid in the period. Interest accrued but not yet paid is not income here; see the Interest Report and the Profit and Loss Statement for the accounting view.');
    }

    private static function gl_tb(array $f): array { return self::gl_statements(array_merge($f, ['view' => 'tb'])); }
    private static function gl_pl(array $f): array { return self::gl_statements(array_merge($f, ['view' => 'is'])); }
    private static function gl_bs(array $f): array { return self::gl_statements(array_merge($f, ['view' => 'bs'])); }
    private static function gl_gl(array $f): array { return self::gl_statements(array_merge($f, ['view' => 'gl'])); }

    // ================================================================= management
    private static function management_figures(array $f): array
    {
        $x = self::x($f);
        $LB = $x['LB'];
        $open = "l.status IN ('Active','Overdue')";
        $tot = row("SELECT COUNT(*) AS n, COALESCE(SUM(b.principal_out),0) AS pr, COALESCE(SUM(b.total_out),0) AS owed, COUNT(DISTINCT l.client_id) AS borrowers FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE $open AND $LB");
        $od = row("SELECT COUNT(DISTINCT l.client_id) AS borrowers, COUNT(*) AS n, COALESCE(SUM(b.total_out),0) AS owed FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.status = 'Overdue' AND $LB");
        $earned = (int)val("SELECT COALESCE(SUM(g.amount),0) FROM loan_ledger g JOIN loans l ON l.id = g.loan_id WHERE g.component = 'interest' AND g.type IN ('interest','adjustment') AND g.entry_date <= ? AND $LB", [$x['to']]);
        $coll = fn(string $comp) => (int)val("SELECT COALESCE(SUM(a.amount),0) FROM payment_allocations a JOIN payments p ON p.id = a.payment_id JOIN loans l ON l.id = a.loan_id WHERE a.component = ? AND p.status = 'Posted' AND p.business_date BETWEEN ? AND ? AND " . $x['B']('p.branch_id') . loan_scope('l'), [$comp, $x['from'], $x['to']]);
        $dis = row("SELECT COUNT(*) AS n, COALESCE(SUM(d.approved_principal),0) AS pr FROM disbursements d JOIN loans l ON l.id = d.loan_id WHERE d.business_date BETWEEN ? AND ? AND $LB", [$x['from'], $x['to']]);
        $rep = row("SELECT COUNT(*) AS n, COALESCE(SUM(p.amount),0) AS amt FROM payments p JOIN loans l ON l.id = p.loan_id WHERE p.status = 'Posted' AND p.business_date BETWEEN ? AND ? AND " . $x['B']('p.branch_id') . loan_scope('l'), [$x['from'], $x['to']]);
        $par = function (int $n) use ($x, $LB, $tot) {
            $r = row("SELECT COUNT(*) AS n, COALESCE(SUM(b.principal_out),0) AS pr FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.status = 'Overdue' AND l.overdue_since IS NOT NULL AND $LB AND " . sql_daydiff('?', 'l.overdue_since') . ' > ?', [$x['asOf'], $n]);
            return [(int)$r['n'], (int)$r['pr'], (int)$tot['pr'] > 0 ? round($r['pr'] / $tot['pr'] * 100, 2) . '%' : '0%'];
        };
        $prin = fn(string $d) => (int)val("SELECT COALESCE(SUM(g.amount),0) FROM loan_ledger g JOIN loans l ON l.id = g.loan_id WHERE g.component = 'principal' AND g.entry_date <= ? AND $LB", [$d]);
        $prev = date('Y-m-t', strtotime('last day of previous month', strtotime($x['to'])));
        $now = $prin($x['to']); $then = $prin($prev);
        $rows = [
            ['figure' => 'Total loan portfolio (principal, interest, penalties and fees owed on open loans)', 'count' => (int)$tot['n'], 'amount' => (int)$tot['owed'], 'pct' => null],
            ['figure' => 'Total outstanding principal', 'count' => (int)$tot['n'], 'amount' => (int)$tot['pr'], 'pct' => null],
            ['figure' => 'Total interest earned (interest charged to loans up to ' . fmt_date($x['to']) . ')', 'count' => null, 'amount' => $earned, 'pct' => null],
            ['figure' => 'Total interest collected (in the period)', 'count' => null, 'amount' => $coll('interest'), 'pct' => null],
            ['figure' => 'Total loans disbursed (in the period, principal)', 'count' => (int)$dis['n'], 'amount' => (int)$dis['pr'], 'pct' => null],
            ['figure' => 'Total repayments collected (in the period)', 'count' => (int)$rep['n'], 'amount' => (int)$rep['amt'], 'pct' => null],
            ['figure' => 'Total active borrowers (clients with an open loan)', 'count' => (int)$tot['borrowers'], 'amount' => null, 'pct' => null],
            ['figure' => 'Total overdue borrowers', 'count' => (int)$od['borrowers'], 'amount' => (int)$od['owed'], 'pct' => null],
        ];
        foreach ([30, 60, 90] as $n) { [$cn, $cp, $pc] = $par($n); $rows[] = ['figure' => 'PAR ' . $n . ' (principal of loans more than ' . $n . ' days overdue)', 'count' => $cn, 'amount' => $cp, 'pct' => $pc]; }
        $rows[] = ['figure' => 'Monthly portfolio growth (principal now against the end of ' . date('F Y', strtotime($prev)) . ')', 'count' => null, 'amount' => $now - $then, 'pct' => $then > 0 ? round(($now - $then) / $then * 100, 1) . '%' : '—'];
        return self::R(['figure' => 'Key figure', 'count' => ['Loans / clients', 'num'], 'amount' => ['Amount (UGX)', 'money'], 'pct' => ['Rate', 'pct']], $rows, [], 'Stock figures are as at today; flow figures (collected, disbursed, repayments) are for the period chosen. Open portfolio figures follow the branch filter.');
    }
}
