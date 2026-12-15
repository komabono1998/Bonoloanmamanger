<?php
/**
 * The simple loan process: three steps instead of eleven screens.
 *
 *   1. Apply    (loan officer)   one form; saving it also records the credit assessment and sends it for approval
 *   2. Approve  (manager)        one click with the standard terms; records the client's acceptance at the same time
 *   3. Pay out  (manager/cashier) choose cash, bank or mobile money and confirm
 *
 * Nothing is skipped underneath: every step calls the same Loans:: functions as the full process, so the calculations, ledger,
 * approval limits, offer expiry, KYC/guarantor/collateral rules and "nobody approves their own loan" all still apply.
 * Settings -> Lending -> "Loan process" switches back to the detailed 11-stage screens at any time.
 */
class QuickLoan
{
    public const STEPS = ['apply' => 'Apply', 'approve' => 'Approve', 'payout' => 'Pay out'];

    public static function enabled(): bool { return setting('loan_flow') !== 'full'; }

    /** Which of the three steps the loan is at: [key => ['state' => done|current|pending|stopped, 'note' => '']]. */
    public static function steps(array $l): array
    {
        $st = $l['status'];
        $paid = in_array($st, ['Active', 'Overdue', 'Closed', 'Written Off', 'Disbursed'], true) || !empty($l['disbursed_at']);
        $approved = $paid || $st === 'Approved';
        $sent = $approved || in_array($st, ['Submitted', 'Under Review'], true);
        $stopped = in_array($st, ['Rejected', 'Cancelled'], true) || ($st === 'Approved' && $l['acceptance_status'] === 'Declined');
        $s = [
            'apply' => ['state' => $sent ? 'done' : ($stopped ? 'stopped' : 'current'), 'note' => $sent ? 'Sent ' . fmt_date($l['application_date']) : ($st === 'Returned for Correction' ? 'Returned for correction' : 'Draft')],
            'approve' => ['state' => $approved ? 'done' : ($stopped ? 'stopped' : ($sent ? 'current' : 'pending')), 'note' => $approved && $l['approved_principal'] ? ugx($l['approved_principal']) : ($st === 'Rejected' ? 'Rejected' : '')],
            'payout' => ['state' => $paid ? 'done' : ($stopped ? 'stopped' : ($approved ? 'current' : 'pending')), 'note' => $paid && $l['disbursement_date'] ? fmt_date($l['disbursement_date']) : ''],
        ];
        if ($st === 'Cancelled') $s['apply']['note'] = 'Cancelled';
        if ($st === 'Approved' && $l['acceptance_status'] === 'Declined') $s['payout']['note'] = 'Client declined the offer';
        return $s;
    }

    /** The current step key, or null when the loan is finished or stopped. */
    public static function current(array $l): ?string
    {
        foreach (self::steps($l) as $k => $s) if ($s['state'] === 'current') return $k;
        return null;
    }

    /** What still has to be done before the loan can go forward, in plain words, each with the tab that fixes it. */
    public static function todo(array $l): array
    {
        $out = [];
        $client = url('clients', ['a' => 'view', 'id' => (int)$l['client_id'], 'tab' => 'kyc']);
        $fix = [1 => [$client, 'Open client'], 2 => [$client, 'Upload / verify'], 3 => [url('loan', ['id' => (int)$l['id'], 'tab' => 'guarantors']), 'Add guarantor'], 4 => [url('loan', ['id' => (int)$l['id'], 'tab' => 'securities']), 'Add security']];
        foreach (Workflow::prerequisites($l) as $n => $s) {
            if ($s['state'] !== 'blocked') continue;
            foreach ($s['issues'] as $m) $out[] = ['text' => $m, 'url' => $fix[$n][0] ?? null, 'label' => $fix[$n][1] ?? '', 'stage' => $n];
        }
        if ($l['status'] === 'Approved' && Loans::offerExpired($l)) $out[] = ['text' => 'The approval expired on ' . fmt_date($l['offer_expiry']) . '. A manager must extend it.', 'url' => null, 'label' => '', 'stage' => 8];
        if ($l['status'] === 'Approved' && (int)($l['approved_version'] ?? 0) !== (int)$l['app_version']) $out[] = ['text' => 'The application changed after approval and must be approved again.', 'url' => null, 'label' => '', 'stage' => 7];
        return $out;
    }

    /** Who acts next, for "waiting for …" messages. */
    public static function waitingFor(array $l): string
    {
        return match (self::current($l)) {
            'apply' => 'the loan officer to send the application',
            'approve' => (int)$l['officer_id'] === (int)uid() ? 'a manager to approve it (you cannot approve your own application)' : 'a manager to approve it',
            'payout' => 'the person who pays out loans',
            default => '',
        };
    }

    /** May the signed-in user do the loan's current step? */
    public static function canAct(array $l): bool
    {
        return match (self::current($l)) {
            'apply' => can('loan.create') && ((int)$l['officer_id'] === (int)uid() || can('loan.approve')),
            'approve' => can('loan.approve') && (int)$l['officer_id'] !== (int)uid(),
            'payout' => can('loan.disburse'),
            default => false,
        };
    }

    /** Largest principal the client can repay from monthly disposable income on the standard terms (rounded down to 10,000). */
    public static function affordable(int $disposable, int $months): int
    {
        if ($disposable <= 0 || $months <= 0) return 0;
        $rate = pct_to_bp(setting('interest_rate_pct'));
        // flat interest: total = P * (1 + rate * months), instalment = total / months
        $factor = (1 + ($rate / 10000) * $months) / $months;
        return (int)(floor(($disposable / $factor) / 10000) * 10000);
    }

    /** Monthly instalment of a principal on the standard terms (for the affordability hint). */
    public static function instalment(int $principal, int $months): int
    {
        if ($principal <= 0 || $months <= 0) return 0;
        $rate = pct_to_bp(setting('interest_rate_pct'));
        return (int)round($principal * (1 + ($rate / 10000) * $months) / $months);
    }

    /**
     * Step 1. Save the application and, when nothing is missing, send it straight for approval with an automatic credit assessment.
     * Returns [loan id, list of things still missing]. When something is missing the application stays a draft, nothing is lost,
     * and the loan page lists exactly what to add.
     */
    public static function apply(array $in, ?int $id = null, bool $send = true): array
    {
        $lid = Loans::saveApplication($in, $id);
        if (!$send) return [$lid, []];
        $l = Loans::get($lid);
        $missing = array_column(self::todo($l), 'text');
        if ($missing) return [$lid, $missing];
        try {
            tx(function () use ($lid) {   // sending and assessing happen together or not at all
                Loans::submit($lid);
                if (setting('assessment_required') === '1' && can('loan.assess')) self::autoAssess($lid);
            });
        } catch (AppError $e) { return [$lid, [$e->getMessage()]]; }   // the draft is kept; the loan page shows what to fix
        return [$lid, []];
    }

    /** The credit assessment worked out from the application's own figures. */
    public static function autoAssess(int $id): void
    {
        $l = Loans::get($id);
        if (Loans::latestAssessment($id)) return;
        $income = (int)$l['monthly_income']; $expenses = (int)$l['monthly_expenses'];
        $disp = $income - $expenses;
        $want = (int)$l['amount_requested']; $months = (int)$l['period_months'];
        $inst = self::instalment($want, $months);
        $max = self::affordable($disp, $months);
        if ($income <= 0) { $rec = 'Approve'; $amount = $want; $why = 'No income figures were entered, so affordability was not checked.'; }
        elseif ($max >= $want) { $rec = 'Approve'; $amount = $want; $why = 'Repayment about ' . ugx($inst) . ' a month against disposable income of ' . ugx($disp) . ' (' . round($inst * 100 / max(1, $disp)) . '%).'; }
        elseif ($max > 0) { $rec = 'Approve with changes'; $amount = $max; $why = 'Repayment about ' . ugx($inst) . ' a month is more than the disposable income of ' . ugx($disp) . '. Largest affordable amount over ' . $months . ' months: ' . ugx($max) . '.'; }
        else { $rec = 'Reject'; $amount = 0; $why = 'Expenses are equal to or higher than income, so no instalment is affordable.'; }
        Loans::recordAssessment($id, ['recommendation' => $rec, 'recommended_amount' => (string)$amount, 'income' => (string)$income, 'expenses' => (string)$expenses,
            'existing_obligations' => '0', 'business_details' => $l['purpose'], 'notes' => 'Automatic assessment from the application. ' . $why]);
    }

    /** Step 2. Approve on the standard terms (amount and months may be changed, with a reason) and record the client's acceptance. */
    public static function approve(int $id, array $in): void
    {
        $l = Loans::get($id);
        // the officer could not assess (custom roles): the approver's system records the same automatic assessment first
        if (!Loans::latestAssessment($id) && setting('assessment_required') === '1' && can('loan.assess')) { self::autoAssess($id); $l = Loans::get($id); }
        $def = Loans::defaultTerms($l);
        $amount = trim((string)($in['amount'] ?? '')) !== '' ? parse_money($in['amount'], 'Amount to approve') : (int)$def['approved_principal'];
        $months = (int)($in['months'] ?? 0) ?: (int)$def['months'];
        $reason = trim((string)($in['reason'] ?? ''));
        must($amount === (int)$def['approved_principal'] || $reason !== '', 'Please give a reason for approving a different amount than ' . ugx($def['approved_principal']) . '.');
        tx(function () use ($id, $def, $amount, $months, $reason, $in) {
            Loans::approve($id, [
                'approved_principal' => (string)$amount, 'months' => $months,
                'rate_pct' => bp_to_pct($def['rate_bp']), 'processing_pct' => bp_to_pct($def['processing_bp']),
                'application_fee' => (string)$def['application_fee'], 'inspection_fee' => (string)$def['inspection_fee'], 'other_fees' => '0',
                'fees_deducted' => $def['fees_deducted'] ? '1' : '', 'change_reason' => $reason, 'comments' => trim((string)($in['comments'] ?? '')),
            ]);
            if (!empty($in['client_accepted'])) Loans::recordAcceptance($id, true, reporting_date(), 'Accepted when approved');
        });
    }

    /** Step 3. Release the money. One confirmation covers "documents checked" and "client received the funds". */
    public static function payOut(int $id, array $in): int
    {
        $l = Loans::get($id);
        must(!empty($in['confirm']), 'Please confirm that the documents were checked and the client received the money.');
        return tx(function () use ($id, $l, $in) {
            if ($l['acceptance_status'] !== 'Accepted') {
                must(!empty($in['client_accepted']), 'The client must accept the loan offer before it is paid out.');
                Loans::recordAcceptance($id, true, reporting_date(), 'Accepted at pay-out');
            }
            return Loans::disburse($id, ['method' => $in['method'] ?? 'Cash', 'reference' => $in['reference'] ?? '', 'authorized_by' => $in['authorized_by'] ?? '',
                'doc_verified' => '1', 'client_ack' => '1', 'notes' => $in['notes'] ?? '']);
        });
    }

    /** Managers who may authorise a pay-out by someone else (for the pay-out form when the cashier cannot authorise). */
    public static function authorisers(array $l): array
    {
        $out = [];
        foreach (rows("SELECT id, full_name, role FROM users WHERE status = 'active' AND id <> ? ORDER BY full_name", [(int)$l['officer_id']]) as $u) {
            if (in_array('loan.disburse.authorize', user_permissions((int)$u['id']), true)) $out[$u['id']] = $u['full_name'] . ' (' . $u['role'] . ')';
        }
        return $out;
    }

    /** Counts for the loan list's quick filters. */
    public static function queueCounts(): array
    {
        $scope = branch_scope('l.branch_id', accessible_branch_ids());
        return [
            'mine' => can('loan.create') ? (int)val("SELECT COUNT(*) FROM loans l WHERE $scope AND l.officer_id = ? AND l.status IN ('Draft','Returned for Correction')", [uid()]) : 0,
            'approve' => can('loan.approve') ? (int)val("SELECT COUNT(*) FROM loans l WHERE $scope AND l.status IN ('Submitted','Under Review') AND l.officer_id <> ?", [uid()]) : 0,
            'payout' => can('loan.disburse') ? (int)val("SELECT COUNT(*) FROM loans l WHERE $scope AND l.status = 'Approved' AND COALESCE(l.acceptance_status,'') <> 'Declined'") : 0,
        ];
    }
}
