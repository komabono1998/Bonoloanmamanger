<?php
/** The loan account after disbursement: its status, summary, early settlement, rescheduling, restructuring, refinancing and write-off. */
final class LoanAccounts
{
    public const STATUSES = ['Pending Disbursement', 'Active', 'Performing', 'In Arrears', 'Overdue', 'Restructured', 'Fully Repaid', 'Written Off', 'Closed'];
    public const METHODS = ['flat' => 'Flat rate', 'reducing' => 'Reducing balance', 'amortized' => 'Amortized (equal instalments)'];

    /** The account status in the words of the loan officers. The stored status is unchanged, so every rule keeps working. */
    public static function statusOf(array $l): string
    {
        $s = $l['status'];
        if ($s === 'Approved') return 'Pending Disbursement';
        if ($s === 'Closed') {
            if ((int)($l['write_off_amount'] ?? 0) > 0) return 'Written Off';
            if (!empty($l['refinanced_by_loan_id'])) return 'Closed';
            $w = (int)val("SELECT COALESCE(SUM(amount),0) FROM loan_adjustments WHERE loan_id = ? AND type LIKE '%Waiver%'", [$l['id']]);
            return $w > 0 ? 'Closed' : 'Fully Repaid';
        }
        if ($s === 'Overdue') return !empty($l['due_date']) && $l['due_date'] >= reporting_date((int)$l['branch_id']) ? 'In Arrears' : 'Overdue';
        if ($s === 'Active') return (int)($l['restructure_count'] ?? 0) > 0 ? 'Restructured' : 'Performing';
        return $s;
    }

    /** The first instalment still owed. */
    public static function nextInstalment(array $loan): ?array
    {
        foreach (Loans::scheduleWithPaid($loan) as $s) if ((int)$s['remaining'] > 0) return $s;
        return null;
    }

    /** Everything the account page shows at a glance. */
    public static function summary(array $l): array
    {
        $b = Loans::balances((int)$l['id']);
        $interest = (int)$l['interest_amount'];
        $payments = -(int)val("SELECT COALESCE(SUM(amount),0) FROM loan_ledger WHERE loan_id = ? AND type IN ('payment','payment_reversal')", [$l['id']]);
        $next = in_array($l['status'], Loans::OPEN_STATUSES, true) ? self::nextInstalment($l) : null;
        $charged = (int)val("SELECT COALESCE(SUM(amount),0) FROM loan_ledger WHERE loan_id = ? AND type IN ('disbursement','interest','fee','penalty','adjustment')", [$l['id']]);   // everything ever charged to the account
        return ['account_no' => $l['account_no'] ?: $l['loan_no'], 'principal' => (int)$l['approved_principal'], 'interest' => $interest, 'obligation' => $charged,
            'repaid' => $payments, 'principal_out' => $b['principal'], 'interest_out' => $b['interest'], 'penalty_out' => $b['penalty'], 'fee_out' => $b['fee'], 'total_out' => $b['total'],
            'next_date' => $next['due_date'] ?? null, 'next_amount' => $next ? (int)$next['remaining'] : null, 'maturity' => $l['due_date'], 'status' => self::statusOf($l)];
    }

    // ---------------------------------------------------------------- early settlement
    /** What it takes to close the account today, and the interest that has not been earned yet (rebated for loans charged on the balance). */
    public static function payoff(array $loan, ?string $asOf = null): array
    {
        $asOf = $asOf ?? reporting_date((int)$loan['branch_id']);
        $b = Loans::balances((int)$loan['id']);
        $rebate = 0;
        if (in_array($loan['interest_method'], ['reducing', 'amortized'], true) || setting('early_rebate_flat') === '1') {
            foreach (Loans::scheduleWithPaid($loan) as $s) {
                if ($s['due_date'] <= $asOf || (int)$s['remaining'] <= 0 || (int)$s['total_due'] <= 0) continue;
                $rebate += intdiv((int)$s['interest_due'] * (int)$s['remaining'], (int)$s['total_due']);
            }
            $rebate = min($rebate, (int)$b['interest']);
        }
        return ['as_at' => $asOf, 'principal' => $b['principal'], 'interest' => $b['interest'], 'penalty' => $b['penalty'], 'fee' => $b['fee'], 'total' => $b['total'], 'rebate' => $rebate, 'settle' => $b['total'] - $rebate];
    }

    /** Apply the unearned-interest rebate so the client can settle early; the client then pays the settlement figure and the loan closes by itself. */
    public static function earlySettle(int $loanId, string $reason): array
    {
        require_perm('loan.close');
        $l = Loans::get($loanId);
        must(in_array($l['status'], Loans::OPEN_STATUSES, true), 'Only an open loan can be settled early.');
        $p = self::payoff($l);
        must($p['rebate'] > 0, 'There is no unearned interest to rebate on this loan, so the full balance is due.');
        Loans::waive($loanId, 'interest', $p['rebate'], 'Early settlement rebate (unearned interest)' . (trim($reason) !== '' ? ': ' . trim($reason) : ''));
        return self::payoff(Loans::get($loanId));
    }

    // ---------------------------------------------------------------- rescheduling and restructuring
    private static function guard(array $l, string $what): void
    {
        require_perm('loan.adjust');
        must(in_array($l['status'], Loans::OPEN_STATUSES, true), 'Only an open loan can be ' . $what . '.');
        assert_active_branch((int)$l['branch_id']);
        $max = max(0, setting_int('max_restructures'));
        must($max === 0 || (int)$l['restructure_count'] < $max, 'This loan has already been rescheduled or restructured ' . (int)$l['restructure_count'] . ' time(s), the most the institution allows.');
    }

    private static function newDue(array $l, int $months): string
    {
        must($months >= 1 && $months <= 36, 'The new period must be between 1 and 36 months.');
        $due = Calc::addMonths(reporting_date((int)$l['branch_id']), $months);
        return setting('maturity_holiday_roll') === '1' ? Calc::nextWorkingDay($due, 'is_working_day') : $due;
    }

    /** The old schedule stays as history; the new one covers what is still owed. */
    private static function replaceSchedule(int $loanId, array $rows): void
    {
        $v = (int)val('SELECT COALESCE(MAX(version),0) FROM repayment_schedules WHERE loan_id = ?', [$loanId]) + 1;
        q("UPDATE repayment_schedules SET status = 'Superseded' WHERE loan_id = ? AND status = 'Current'", [$loanId]);
        foreach ($rows as $s) insert('repayment_schedules', ['loan_id' => $loanId, 'version' => $v, 'installment_no' => $s['no'], 'due_date' => $s['due_date'], 'principal_due' => $s['principal'], 'interest_due' => $s['interest'], 'total_due' => $s['total'], 'status' => 'Current', 'created_at' => now()]);
    }

    /** Give the client more time: the same principal and interest, spread over new dates. */
    public static function reschedule(int $loanId, array $in): int
    {
        $l = Loans::get($loanId);
        self::guard($l, 'rescheduled');
        $reason = clean($in['reason'] ?? '');
        must($reason !== '', 'A reason is required to reschedule a loan.');
        $freq = $in['frequency'] ?? $l['frequency'];
        must(in_array($freq, ['monthly', 'weekly', 'daily'], true), 'Choose a repayment frequency.');
        $b = Loans::balances($loanId);
        must($b['principal'] + $b['interest'] > 0, 'Nothing is outstanding to reschedule.');
        Approvals::assert('loan', (int)$b['principal'] + (int)$b['interest'], (int)$l['branch_id'], 'rescheduling');
        $today = reporting_date((int)$l['branch_id']);
        $due = self::newDue($l, (int)($in['new_months'] ?? 0));
        must($due > $today, 'The new final date must be after today.');
        return tx(function () use ($loanId, $l, $b, $reason, $freq, $today, $due) {
            self::replaceSchedule($loanId, Calc::schedule((int)$b['principal'], (int)$b['interest'], $today, $due, $freq, setting('freq_mode'), 'flat'));
            $rid = insert('loan_restructurings', ['loan_id' => $loanId, 'kind' => 'Reschedule', 'effective_date' => $today, 'old_due' => $l['due_date'], 'new_due' => $due, 'old_principal' => $b['principal'], 'old_interest' => $b['interest'], 'old_penalty' => $b['penalty'],
                'new_principal' => $b['principal'], 'new_interest' => $b['interest'], 'old_rate_bp' => $l['rate_bp'], 'new_rate_bp' => $l['rate_bp'], 'old_method' => $l['interest_method'], 'new_method' => $l['interest_method'], 'capitalised' => 0, 'reason' => $reason, 'approved_by' => uid(), 'created_at' => now()]);
            update('loans', ['due_date' => $due, 'frequency' => $freq, 'schedule_from_ledger_id' => (int)val('SELECT COALESCE(MAX(id),0) FROM loan_ledger WHERE loan_id = ?', [$loanId]), 'restructure_count' => (int)$l['restructure_count'] + 1, 'restructured_at' => now(), 'updated_at' => now()], 'id = :id', ['id' => $loanId]);
            Loans::refreshStatuses($loanId);
            audit('Loan rescheduled', 'Loans', 'loan', $loanId, $l['due_date'], $due, $reason);
            return $rid;
        });
    }

    /** New terms on what is still owed: a new rate and period, optionally capitalising the penalty into the principal. */
    public static function restructure(int $loanId, array $in): int
    {
        $l = Loans::get($loanId);
        self::guard($l, 'restructured');
        $reason = clean($in['reason'] ?? '');
        must($reason !== '', 'A reason is required to restructure a loan.');
        $method = $in['method'] ?? $l['interest_method'];
        must(isset(self::METHODS[$method]), 'Choose the interest method for the restructured loan.');
        $freq = $in['frequency'] ?? $l['frequency'];
        must(in_array($freq, ['monthly', 'weekly', 'daily'], true), 'Choose a repayment frequency.');
        $rateBp = pct_to_bp($in['rate_pct'] ?? '');
        must($rateBp > 0 && $rateBp <= 30000, 'The new interest rate must be above 0% and at most 300% per month.');
        $months = (int)($in['new_months'] ?? 0);
        $capitalise = !empty($in['capitalise_penalty']);
        $b = Loans::balances($loanId);
        must($b['principal'] > 0, 'Nothing is outstanding to restructure.');
        Approvals::assert('loan', (int)$b['total'], (int)$l['branch_id'], 'restructuring');
        $today = reporting_date((int)$l['branch_id']);
        $due = self::newDue($l, $months);
        must($due > $today, 'The new final date must be after today.');
        return tx(function () use ($loanId, $l, $b, $reason, $method, $freq, $rateBp, $months, $capitalise, $today, $due) {
            $cap = $capitalise ? (int)$b['penalty'] : 0;
            if ($cap > 0) {
                Loans::ledger($loanId, 'adjustment', 'penalty', -$cap, 'restructure', null, 'Restructuring: penalty capitalised into the principal', $today);
                Loans::ledger($loanId, 'adjustment', 'principal', $cap, 'restructure', null, 'Restructuring: penalty capitalised into the principal', $today);
            }
            $base = (int)$b['principal'] + $cap;
            $newInterest = Calc::terms($base, $rateBp, $months, 0, 0, 0, 0, false, $method, $freq)['interest'];
            $adj = $newInterest - (int)$b['interest'];
            if ($adj !== 0) Loans::ledger($loanId, 'adjustment', 'interest', $adj, 'restructure', null, 'Restructuring: interest re-worked at ' . bp_to_pct($rateBp) . '% (' . $method . ') on the new balance', $today);
            self::replaceSchedule($loanId, Calc::schedule($base, $newInterest, $today, $due, $freq, setting('freq_mode'), $method, $rateBp, $months));
            $rid = insert('loan_restructurings', ['loan_id' => $loanId, 'kind' => 'Restructure', 'effective_date' => $today, 'old_due' => $l['due_date'], 'new_due' => $due, 'old_principal' => $b['principal'], 'old_interest' => $b['interest'], 'old_penalty' => $b['penalty'],
                'new_principal' => $base, 'new_interest' => $newInterest, 'old_rate_bp' => $l['rate_bp'], 'new_rate_bp' => $rateBp, 'old_method' => $l['interest_method'], 'new_method' => $method, 'capitalised' => $cap, 'reason' => $reason, 'approved_by' => uid(), 'created_at' => now()]);
            update('loans', ['rate_bp' => $rateBp, 'interest_method' => $method, 'interest_amount' => (int)$l['interest_amount'] + $adj, 'due_date' => $due, 'frequency' => $freq,
                'schedule_from_ledger_id' => (int)val('SELECT COALESCE(MAX(id),0) FROM loan_ledger WHERE loan_id = ?', [$loanId]), 'restructure_count' => (int)$l['restructure_count'] + 1, 'restructured_at' => now(), 'updated_at' => now()], 'id = :id', ['id' => $loanId]);
            Loans::refreshStatuses($loanId);
            audit('Loan restructured', 'Loans', 'loan', $loanId, ugx($b['total']) . ' owed, ' . bp_to_pct((int)$l['rate_bp']) . '% ' . $l['interest_method'], ugx($base + $newInterest) . ' P+I, ' . bp_to_pct($rateBp) . '% ' . $method, $reason);
            return $rid;
        });
    }

    // ---------------------------------------------------------------- refinancing
    /** Start a new application that will pay off this loan from its proceeds (only where the institution permits it). Returns the new draft loan id. */
    public static function startRefinance(int $loanId, array $in): int
    {
        require_perm('loan.create');
        must(setting('refinance_allowed') === '1', 'Refinancing is not permitted by the institution\'s policy.');
        require_perm('loan.adjust');
        $l = Loans::get($loanId);
        must(in_array($l['status'], Loans::OPEN_STATUSES, true), 'Only an open loan can be refinanced.');
        must(empty($l['refinanced_by_loan_id']), 'This loan is already being refinanced.');
        must(!(int)val("SELECT COUNT(*) FROM loans WHERE refinances_loan_id = ? AND status NOT IN ('Rejected','Cancelled')", [$loanId]), 'A refinancing application already exists for this loan.');
        $pay = Loans::balances($loanId)['total'];
        $amount = parse_money($in['amount_requested'] ?? '', 'New loan amount');
        must($amount >= $pay, 'The new loan must at least cover what is owed on this loan (' . ugx($pay) . ').');
        $new = Loans::saveApplication(['client_id' => $l['client_id'], 'amount_requested' => (string)$amount, 'period_months' => (int)($in['period_months'] ?? $l['period_months']), 'frequency' => $in['frequency'] ?? $l['frequency'],
            'product_id' => $in['product_id'] ?? '', 'purpose' => 'Refinance of ' . $l['loan_no'] . (trim($in['purpose'] ?? '') !== '' ? ': ' . clean($in['purpose']) : ''), 'application_date' => reporting_date((int)$l['branch_id']),
            'monthly_income' => (string)$l['monthly_income'], 'monthly_expenses' => (string)$l['monthly_expenses']]);
        update('loans', ['refinances_loan_id' => $loanId], 'id = :id', ['id' => $new]);
        audit('Refinancing application started', 'Loans', 'loan', $new, null, 'to pay off ' . $l['loan_no'] . ' (' . ugx($pay) . ' owed)');
        return $new;
    }

    /** Called when the refinancing loan is disbursed: part of the proceeds pays off the old loan, which then closes. */
    public static function settleRefinanced(array $new, int $disbursementId, int $net, string $method, string $ref): void
    {
        $oldId = (int)($new['refinances_loan_id'] ?? 0);
        if (!$oldId) return;
        $old = Loans::get($oldId);
        must(in_array($old['status'], Loans::OPEN_STATUSES, true), 'The loan being refinanced (' . $old['loan_no'] . ') is no longer open.');
        $owed = Loans::balances($oldId)['total'];
        must($net >= $owed, 'The net amount released (' . ugx($net) . ') does not cover what is owed on ' . $old['loan_no'] . ' (' . ugx($owed) . ').');
        if ($owed > 0) Payments::record(['loan_id' => $oldId, 'amount' => (string)$owed, 'method' => $method, 'reference' => $ref ?: $new['loan_no'], 'remarks' => 'Settled from the proceeds of refinancing loan ' . $new['loan_no'], 'txn_token' => 'refi-' . $disbursementId]);
        update('loans', ['refinanced_by_loan_id' => (int)$new['id']], 'id = :id', ['id' => $oldId]);
        audit('Loan refinanced', 'Loans', 'loan', $oldId, $old['loan_no'], 'paid off by ' . $new['loan_no'], ugx($owed));
    }

    // ---------------------------------------------------------------- write-off
    public static function writeOff(int $loanId, string $reason): void
    {
        require_perm('loan.close');
        $l = Loans::get($loanId);
        must(in_array($l['status'], Loans::OPEN_STATUSES, true), 'Only an open loan can be written off.');
        must(trim($reason) !== '', 'A reason is required for a write-off.');
        assert_active_branch((int)$l['branch_id']);
        $min = max(0, setting_int('writeoff_after_days'));
        $days = Loans::overdueInfo($l)['days'];
        must($days >= $min, 'A loan can only be written off after it has been overdue for ' . $min . ' days (this one: ' . $days . ').');
        $b = Loans::balances($loanId);
        must($b['total'] > 0, 'Nothing is outstanding to write off.');
        Approvals::assert('waiver', (int)$b['total'], (int)$l['branch_id'], 'write-off');
        tx(function () use ($loanId, $l, $b, $reason) {
            $bd = posting_date((int)$l['branch_id']);
            foreach (['principal', 'interest', 'penalty', 'fee'] as $c) {
                if ($b[$c] <= 0) continue;
                insert('loan_adjustments', ['loan_id' => $loanId, 'type' => 'Write-off', 'component' => $c, 'amount' => $b[$c], 'reason' => $reason, 'approved_by' => uid(), 'created_by' => uid(), 'business_date' => $bd, 'created_at' => now()]);
                Loans::ledger($loanId, 'waiver', $c, -(int)$b[$c], 'adjustment', null, 'Write-off: ' . $reason, $bd);
            }
            insert('loan_closures', ['loan_id' => $loanId, 'client_id' => $l['client_id'], 'closure_date' => $bd, 'final_payment_ref' => null, 'final_principal' => 0, 'final_interest' => 0, 'final_penalty' => 0, 'waivers' => 0, 'closed_by' => uid(),
                'statement' => 'Loan written off: ' . ugx($b['total']) . ' (' . $reason . ')', 'created_at' => now()]);
            update('loans', ['closed_date' => $bd, 'overdue_since' => null, 'collection_status' => 'Written Off', 'write_off_date' => $bd, 'write_off_amount' => (int)$b['total'], 'write_off_reason' => $reason, 'write_off_by' => uid(), 'updated_at' => now()], 'id = :id', ['id' => $loanId]);
            Loans::setStatus($loanId, 'Closed', 'Written off');
            audit('Loan written off', 'Loans', 'loan', $loanId, ugx($b['total']) . ' outstanding', 'Written off', $reason);
        });
    }

    public static function history(int $loanId): array
    {
        return rows('SELECT r.*, u.full_name FROM loan_restructurings r LEFT JOIN users u ON u.id = r.approved_by WHERE r.loan_id = ? ORDER BY r.id DESC', [$loanId]);
    }
}
