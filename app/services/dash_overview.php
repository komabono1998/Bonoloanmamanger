<?php
/** The management overview: the twelve headline indicators and the data behind the eight dashboard charts. All figures follow the user's branch and portfolio scope. */
final class DashOverview
{
    public const CASH_TYPES = ['till' => 'Tills', 'safe' => 'Safes', 'bank' => 'Bank', 'mobile' => 'Mobile money'];

    private static function mk(?array $only): array
    {
        return ['L' => branch_scope('l.branch_id', $only) . loan_scope('l'), 'C' => branch_scope('c.branch_id', $only) . client_scope('c'), 'only' => $only];
    }

    /** The last $n months ending with the current reporting month: [YYYY-MM => short label]. */
    public static function months(int $n): array
    {
        $end = strtotime(date('Y-m-01', strtotime(reporting_date())));
        $o = [];
        for ($i = $n - 1; $i >= 0; $i--) { $t = strtotime("-$i months", $end); $o[date('Y-m', $t)] = date('M', $t) . ($n > 12 ? ' ' . date('y', $t) : ''); }
        return $o;
    }

    /** Cash held across the chosen kinds of account. */
    public static function cash(?array $only, array $types): array
    {
        $out = ['till' => 0, 'safe' => 0, 'bank' => 0, 'mobile' => 0];
        if (in_array('till', $types, true)) {
            $out['till'] = (int)val("SELECT COALESCE(SUM(m.direction*m.amount),0) FROM cash_movements m JOIN cashier_sessions s ON s.id = m.session_id WHERE m.is_cash = 1 AND s.status IN ('Open','Submitted','Investigation') AND " . branch_scope('m.branch_id', $only));
        }
        foreach (['safe', 'bank', 'mobile'] as $t) {
            if (!in_array($t, $types, true)) continue;
            $out[$t] = (int)val("SELECT COALESCE(SUM(m.direction*m.amount),0) FROM cash_movements m JOIN cash_accounts a ON a.id = m.account_id WHERE a.type = ? AND " . branch_scope('m.branch_id', $only), [$t]);
        }
        return $out;
    }

    /** The headline indicators. */
    public static function kpis(?array $only, array $cashTypes): array
    {
        $x = self::mk($only); $asOf = reporting_date(); $L = $x['L'];
        $open = "l.status IN ('Active','Overdue')";
        $k = [];
        $k['clients'] = (int)val("SELECT COUNT(*) FROM clients c WHERE 1 = 1 AND " . $x['C']);
        $k['new_clients_month'] = (int)val("SELECT COUNT(*) FROM clients c WHERE substr(c.registered_at, 1, 7) = ? AND " . $x['C'], [substr($asOf, 0, 7)]);
        $bal = row("SELECT COUNT(*) AS n, COUNT(DISTINCT l.client_id) AS borrowers, COALESCE(SUM(b.principal_out),0) AS pr, COALESCE(SUM(b.interest_out),0) AS it FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE $open AND $L");
        $k['active_loans'] = (int)$bal['n']; $k['borrowers'] = (int)$bal['borrowers']; $k['outstanding'] = (int)$bal['pr']; $k['interest_receivable'] = (int)$bal['it'];
        $k['disbursed'] = (int)val("SELECT COALESCE(SUM(d.approved_principal),0) FROM disbursements d JOIN loans l ON l.id = d.loan_id WHERE $L");
        $k['disbursed_n'] = (int)val("SELECT COUNT(*) FROM disbursements d JOIN loans l ON l.id = d.loan_id WHERE $L");
        $mStart = date('Y-m-01', strtotime($asOf));
        $k['disbursed_month'] = (int)val("SELECT COALESCE(SUM(d.approved_principal),0) FROM disbursements d JOIN loans l ON l.id = d.loan_id WHERE d.business_date >= ? AND $L", [$mStart]);
        if (can('payment.view')) {
            $k['collections'] = (int)val("SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN loans l ON l.id = p.loan_id WHERE p.status = 'Posted' AND " . branch_scope('p.branch_id', $only) . loan_scope('l'));
            $k['collections_month'] = (int)val("SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN loans l ON l.id = p.loan_id WHERE p.status = 'Posted' AND p.business_date >= ? AND " . branch_scope('p.branch_id', $only) . loan_scope('l'), [$mStart]);
        }
        $k['interest_earned'] = (int)val("SELECT COALESCE(SUM(g.amount),0) FROM loan_ledger g JOIN loans l ON l.id = g.loan_id WHERE g.component = 'interest' AND g.type IN ('interest','adjustment') AND $L");
        $k['interest_collected'] = (int)val("SELECT COALESCE(SUM(a.amount),0) FROM payment_allocations a JOIN payments p ON p.id = a.payment_id JOIN loans l ON l.id = a.loan_id WHERE a.component = 'interest' AND p.status = 'Posted' AND " . branch_scope('p.branch_id', $only) . loan_scope('l'));
        $od = row("SELECT COUNT(*) AS n, COUNT(DISTINCT l.client_id) AS clients, COALESCE(SUM(b.total_out),0) AS owed FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.status = 'Overdue' AND $L");
        $k['overdue_n'] = (int)$od['n']; $k['overdue_clients'] = (int)$od['clients']; $k['overdue_owed'] = (int)$od['owed'];
        $p30 = (int)val("SELECT COALESCE(SUM(b.principal_out),0) FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.status = 'Overdue' AND l.overdue_since IS NOT NULL AND $L AND " . sql_daydiff('?', 'l.overdue_since') . ' > 30', [$asOf]);
        $k['par30_amount'] = $p30; $k['par30'] = $k['outstanding'] > 0 ? round($p30 / $k['outstanding'] * 100, 1) : 0.0;
        $k['awaiting'] = (int)val("SELECT COUNT(*) FROM loans l WHERE l.status IN ('Submitted','Under Review') AND $L");
        $due = row("SELECT COUNT(DISTINCT s.loan_id) AS n, COALESCE(SUM(s.total_due),0) AS amt FROM repayment_schedules s JOIN loans l ON l.id = s.loan_id WHERE s.status = 'Current' AND s.due_date = ? AND $open AND $L", [$asOf]);
        $k['due_today'] = (int)$due['n']; $k['due_today_amount'] = (int)$due['amt'];
        if (can_any('payment.view|till.reconcile|expense.view')) { $k['cash'] = self::cash($only, $cashTypes); $k['cash_total'] = array_sum($k['cash']); }
        return $k;
    }

    /** Sum a (date => amount) list into the given months. */
    private static function byMonth(array $rows, array $months): array
    {
        $o = array_fill_keys(array_keys($months), 0);
        foreach ($rows as $r) { $m = substr((string)$r['d'], 0, 7); if (isset($o[$m])) $o[$m] += (int)$r['amt']; }
        return array_values($o);
    }

    /** All the series behind the charts. */
    public static function charts(?array $only, int $nMonths): array
    {
        $x = self::mk($only); $L = $x['L']; $months = self::months($nMonths);
        $from = array_key_first($months) . '-01'; $to = date('Y-m-t', strtotime(array_key_last($months) . '-01'));
        $out = ['months' => array_values($months)];
        $out['disbursed'] = self::byMonth(rows("SELECT d.business_date AS d, d.approved_principal AS amt FROM disbursements d JOIN loans l ON l.id = d.loan_id WHERE d.business_date BETWEEN ? AND ? AND $L", [$from, $to]), $months);
        $cnt = array_fill_keys(array_keys($months), 0);
        foreach (rows("SELECT d.business_date AS d FROM disbursements d JOIN loans l ON l.id = d.loan_id WHERE d.business_date BETWEEN ? AND ? AND $L", [$from, $to]) as $r) { $m = substr($r['d'], 0, 7); if (isset($cnt[$m])) $cnt[$m]++; }
        $out['disbursed_n'] = array_values($cnt);
        if (can('payment.view')) {
            $out['repaid'] = self::byMonth(rows("SELECT p.business_date AS d, p.amount AS amt FROM payments p JOIN loans l ON l.id = p.loan_id WHERE p.status = 'Posted' AND p.business_date BETWEEN ? AND ? AND " . branch_scope('p.branch_id', $only) . loan_scope('l'), [$from, $to]), $months);
            $out['expected'] = self::byMonth(rows("SELECT s.due_date AS d, s.total_due AS amt FROM repayment_schedules s JOIN loans l ON l.id = s.loan_id WHERE s.status = 'Current' AND s.due_date BETWEEN ? AND ? AND $L", [$from, min($to, reporting_date())]), $months);
        }
        // portfolio growth: the principal still owed at each month end
        $growth = [];
        foreach (array_keys($months) as $m) {
            $end = min(date('Y-m-t', strtotime($m . '-01')), reporting_date());
            $growth[] = (int)val("SELECT COALESCE(SUM(g.amount),0) FROM loan_ledger g JOIN loans l ON l.id = g.loan_id WHERE g.component = 'principal' AND g.entry_date <= ? AND $L", [$end]);
        }
        $out['portfolio'] = $growth;
        // income against expenses (cash basis, the same definition as the Income and Expenditure report)
        if (can_any('expense.view|payment.view')) {
            $inc = array_fill_keys(array_keys($months), 0);
            foreach (rows("SELECT p.business_date AS d, a.amount AS amt FROM payment_allocations a JOIN payments p ON p.id = a.payment_id JOIN loans l ON l.id = a.loan_id WHERE a.component IN ('interest','fee','penalty') AND p.status = 'Posted' AND p.business_date BETWEEN ? AND ? AND " . branch_scope('p.branch_id', $only) . loan_scope('l'), [$from, $to]) as $r) { $mm = substr($r['d'], 0, 7); if (isset($inc[$mm])) $inc[$mm] += (int)$r['amt']; }
            foreach (rows("SELECT d.business_date AS d, (d.processing_fee + d.application_fee + d.inspection_fee + d.other_deductions) AS amt FROM disbursements d JOIN loans l ON l.id = d.loan_id WHERE d.business_date BETWEEN ? AND ? AND $L", [$from, $to]) as $r) { $mm = substr($r['d'], 0, 7); if (isset($inc[$mm])) $inc[$mm] += (int)$r['amt']; }
            foreach (rows("SELECT m.business_date AS d, m.amount AS amt FROM cash_movements m WHERE m.ref_type = 'other_receipt' AND m.direction = 1 AND COALESCE(m.reference, '') <> 'capital' AND m.business_date BETWEEN ? AND ? AND " . branch_scope('m.branch_id', $only), [$from, $to]) as $r) { $mm = substr($r['d'], 0, 7); if (isset($inc[$mm])) $inc[$mm] += (int)$r['amt']; }
            $out['income'] = array_values($inc);
            $out['expenses'] = self::byMonth(rows("SELECT e.paid_business_date AS d, e.amount AS amt FROM expenses e WHERE e.status = 'Paid' AND e.paid_business_date BETWEEN ? AND ? AND " . branch_scope('e.branch_id', $only), [$from, $to]), $months);
        }
        // by product
        $out['products'] = rows("SELECT COALESCE(pr.name, 'General lending policy') AS product, COUNT(*) AS n, COALESCE(SUM(l.approved_principal),0) AS disbursed,
                COALESCE(SUM(CASE WHEN l.status IN ('Active','Overdue') THEN b.principal_out ELSE 0 END),0) AS outstanding,
                COALESCE(SUM(CASE WHEN l.status = 'Overdue' AND l.overdue_since IS NOT NULL AND " . sql_daydiff('?', 'l.overdue_since') . " > 30 THEN b.principal_out ELSE 0 END),0) AS par30
                FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id LEFT JOIN loan_products pr ON pr.id = l.product_id WHERE l.disbursed_at IS NOT NULL AND $L GROUP BY COALESCE(pr.name, 'General lending policy') ORDER BY outstanding DESC", [reporting_date()]);
        // arrears distribution
        $out['arrears'] = Recovery::ageing($only)['rows'];
        // loan officers
        $out['officers'] = portfolio_restricted() ? [] : rows("SELECT u.full_name AS officer, COUNT(*) AS loans, COALESCE(SUM(b.principal_out),0) AS outstanding,
                COALESCE(SUM(CASE WHEN l.status = 'Overdue' AND l.overdue_since IS NOT NULL AND " . sql_daydiff('?', 'l.overdue_since') . " > 30 THEN b.principal_out ELSE 0 END),0) AS par30
                FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id JOIN users u ON u.id = l.officer_id WHERE l.status IN ('Active','Overdue') AND $L GROUP BY u.id, u.full_name ORDER BY outstanding DESC LIMIT 8", [reporting_date()]);
        if ($out['officers'] && can('payment.view')) {
            $coll = array_column(rows("SELECT u.full_name AS officer, COALESCE(SUM(p.amount),0) AS amt FROM payments p JOIN loans l ON l.id = p.loan_id JOIN users u ON u.id = l.officer_id WHERE p.status = 'Posted' AND p.business_date BETWEEN ? AND ? AND " . branch_scope('p.branch_id', $only) . loan_scope('l') . ' GROUP BY u.id, u.full_name', [$from, $to]), 'amt', 'officer');
            foreach ($out['officers'] as &$o) $o['collected'] = (int)($coll[$o['officer']] ?? 0);
            unset($o);
        }
        return $out;
    }
}
