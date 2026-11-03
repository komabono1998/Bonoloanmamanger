<?php
/** Extra End-of-Day controls: bank and mobile-money reconciliation, pending items, data-integrity checks, officers' confirmation of repayments, the execution log. */
final class EodChecks
{
    /** Items added to the End-of-Day checklist (the same shape as Eod::checklist). */
    public static function items(string $date, int $branch): array
    {
        $items = [];
        // bank and mobile-money accounts that moved today must agree with a statement
        $unrec = [];
        foreach (rows("SELECT a.id, a.name FROM cash_accounts a WHERE a.branch_id = ? AND a.type IN ('bank','mobile') AND a.active = 1 AND EXISTS (SELECT 1 FROM cash_movements m WHERE m.account_id = a.id AND m.business_date = ?)", [$branch, $date]) as $a) {
            $so = row('SELECT as_at FROM bank_reconciliations WHERE account_id = ? ORDER BY as_at DESC, id DESC LIMIT 1', [$a['id']]);
            $open = (int)val("SELECT COUNT(*) FROM bank_statement_lines WHERE account_id = ? AND status = 'Unmatched'", [$a['id']]);
            if (!$so || $so['as_at'] < $date || $open > 0) $unrec[] = $a['name'] . ($open ? ' (' . $open . ' line(s) unmatched)' : '');
        }
        $items[] = ['ok' => !$unrec, 'label' => 'Bank and mobile-money accounts reconciled to their statements', 'detail' => $unrec ? implode('; ', $unrec) . ' (the statement may arrive after the day closes)' : 'every account that moved today is reconciled', 'blocking' => setting('eod_require_bank_recon') === '1'];
        // outstanding transactions waiting for a decision
        $pend = [];
        $n = (int)val("SELECT COUNT(*) FROM approval_requests WHERE branch_id = ? AND status = 'Pending'", [$branch]); if ($n) $pend[] = $n . ' approval request(s)';
        $n = (int)val("SELECT COUNT(*) FROM cash_transfer_requests r JOIN cash_accounts a ON a.id = r.from_account_id WHERE r.status = 'Pending' AND a.branch_id = ?", [$branch]); if ($n) $pend[] = $n . ' transfer(s)';
        $n = (int)val("SELECT COUNT(*) FROM eod_reopen_requests WHERE branch_id = ? AND status = 'Pending'", [$branch]); if ($n) $pend[] = $n . ' reopen request(s)';
        $n = (int)val("SELECT COUNT(*) FROM loans WHERE branch_id = ? AND status = 'Approved' AND disb_authorized_by IS NOT NULL", [$branch]); if ($n) $pend[] = $n . ' authorized disbursement(s) not yet released';
        $items[] = ['ok' => !$pend, 'label' => 'Outstanding transactions reviewed', 'detail' => $pend ? 'waiting: ' . implode(', ', $pend) : 'nothing is waiting for a decision', 'blocking' => setting('eod_block_pending_items') === '1'];
        // data integrity: nothing may be half-posted
        $bad = [];
        $n = (int)val("SELECT COUNT(*) FROM payments p WHERE p.branch_id = ? AND p.business_date = ? AND p.status = 'Posted' AND NOT EXISTS (SELECT 1 FROM receipts r WHERE r.payment_id = p.id)", [$branch, $date]); if ($n) $bad[] = $n . ' payment(s) without a receipt';
        $n = (int)val("SELECT COUNT(*) FROM payments p WHERE p.branch_id = ? AND p.business_date = ? AND p.status = 'Posted' AND p.amount <> COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.payment_id = p.id),0)", [$branch, $date]); if ($n) $bad[] = $n . ' payment(s) not fully allocated';
        $n = (int)val("SELECT COUNT(*) FROM disbursements d WHERE d.branch_id = ? AND d.business_date = ? AND NOT EXISTS (SELECT 1 FROM repayment_schedules s WHERE s.loan_id = d.loan_id)", [$branch, $date]); if ($n) $bad[] = $n . ' disbursement(s) without a repayment schedule';
        $n = (int)val("SELECT COUNT(*) FROM disbursements d WHERE d.branch_id = ? AND d.business_date = ? AND NOT EXISTS (SELECT 1 FROM cash_movements m WHERE m.ref_type = 'disbursement' AND m.ref_id = d.id)", [$branch, $date]); if ($n) $bad[] = $n . ' disbursement(s) without a cash movement';
        $items[] = ['ok' => !$bad, 'label' => 'Transactions fully posted (receipts, allocations, schedules, cash)', 'detail' => $bad ? implode('; ', $bad) : 'all of the day\'s transactions are complete', 'blocking' => true];
        // ledger entries that will be posted when the day closes (informational)
        $wait = Gl::pendingCount($branch);
        $items[] = ['ok' => true, 'label' => 'Ledger postings', 'detail' => $wait . ' source entr' . ($wait === 1 ? 'y' : 'ies') . ' will be posted to the general ledger as the day closes', 'blocking' => false];
        // loan officers confirm the repayment records of their loans
        if (setting('eod_officer_verification') === '1') {
            $todo = self::unverified($date, $branch);
            $items[] = ['ok' => !$todo, 'label' => 'Loan officers have verified the repayment records', 'detail' => $todo ? 'not yet verified by: ' . implode(', ', array_column($todo, 'full_name')) : 'every officer with repayments today has confirmed them', 'blocking' => true];
        }
        return $items;
    }

    /** Officers whose loans received repayments on the date and who have not confirmed them. */
    public static function unverified(string $date, int $branch): array
    {
        return rows("SELECT u.id, u.full_name, COUNT(*) AS n, COALESCE(SUM(p.amount),0) AS total FROM payments p JOIN loans l ON l.id = p.loan_id JOIN users u ON u.id = l.officer_id
                     WHERE p.branch_id = ? AND p.business_date = ? AND p.status = 'Posted' AND NOT EXISTS (SELECT 1 FROM eod_verifications v WHERE v.branch_id = p.branch_id AND v.business_date = p.business_date AND v.user_id = u.id)
                     GROUP BY u.id, u.full_name ORDER BY u.full_name", [$branch, $date]);
    }

    /** The signed-in officer confirms that the day's repayments on their loans are correct. */
    public static function verify(string $date, string $note = '', ?int $branch = null): array
    {
        $branch = $branch ?? branch_id();
        must(can_any('loan.create|portfolio.view'), 'Only loan officers confirm repayment records.');
        assert_active_branch($branch);
        must(current_bd($branch) === $date, 'Repayments can only be confirmed for the open business date.');
        $r = row("SELECT COUNT(*) AS n, COALESCE(SUM(p.amount),0) AS total FROM payments p JOIN loans l ON l.id = p.loan_id WHERE p.branch_id = ? AND p.business_date = ? AND p.status = 'Posted' AND l.officer_id = ?", [$branch, $date, uid()]);
        must((int)$r['n'] > 0, 'There are no repayments on your loans today to confirm.');
        must(!val('SELECT COUNT(*) FROM eod_verifications WHERE branch_id = ? AND business_date = ? AND user_id = ?', [$branch, $date, uid()]), 'You have already confirmed today\'s repayments.');
        insert('eod_verifications', ['branch_id' => $branch, 'business_date' => $date, 'user_id' => uid(), 'payments_count' => (int)$r['n'], 'payments_total' => (int)$r['total'], 'note' => trim($note) ?: null, 'verified_at' => now()]);
        audit('Repayment records verified', 'End of Day', 'business_day', $date, null, (int)$r['n'] . ' payment(s), ' . ugx($r['total']), $note, '', null, null, $branch);
        return ['count' => (int)$r['n'], 'total' => (int)$r['total']];
    }

    // ---------------------------------------------------------------- execution log
    public static function logStart(int $branch, string $date, string $phase): ?int
    {
        try { return insert('eod_run_log', ['branch_id' => $branch, 'business_date' => $date, 'phase' => $phase, 'status' => 'Started', 'user_id' => uid(), 'started_at' => now()]); }
        catch (Throwable $e) { error_log('EOD log: ' . $e->getMessage()); return null; }
    }

    public static function logEnd(?int $id, string $status, string $message, float $t0): void
    {
        if (!$id) return;
        try { update('eod_run_log', ['status' => $status, 'message' => mb_substr($message, 0, 400), 'finished_at' => now(), 'duration_ms' => (int)round((microtime(true) - $t0) * 1000)], 'id = :id', ['id' => $id]); }
        catch (Throwable $e) { error_log('EOD log: ' . $e->getMessage()); }
    }

    public static function log(int $branch, string $date): array
    {
        return rows('SELECT l.*, u.full_name FROM eod_run_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.branch_id = ? AND l.business_date = ? ORDER BY l.id', [$branch, $date]);
    }
}
