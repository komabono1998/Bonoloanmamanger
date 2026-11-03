<?php
/** Arrears and recovery: ageing by days past due, risk classes, follow-up records, promises to pay, recovery officers and the arrears dashboard. */
final class Recovery
{
    /** Days-past-due categories of the institution's arrears ageing. */
    public const BUCKETS = ['Current' => [0, 0], '1–30 days' => [1, 30], '31–60 days' => [31, 60], '61–90 days' => [61, 90], 'Above 90 days' => [91, PHP_INT_MAX]];
    /** Risk class of a loan by how late it is. */
    public const CLASSES = ['Current' => 'Performing', '1–30 days' => 'Watch', '31–60 days' => 'Substandard', '61–90 days' => 'Doubtful', 'Above 90 days' => 'Loss'];
    public const ACTIONS = ['Phone Call', 'SMS Sent', 'Field Visit', 'Office Meeting', 'Guarantor Contacted', 'Demand Letter', 'Promise to Pay', 'Under Follow-Up', 'Referred for Review', 'Disputed', 'Note', 'Contact Attempted'];
    public const CONTACTS = ['Client', 'Guarantor', 'Next of kin', 'Employer', 'Other'];

    public static function bucketOf(int $days): string
    {
        foreach (self::BUCKETS as $k => [$lo, $hi]) if ($days >= $lo && $days <= $hi) return $k;
        return 'Current';
    }

    public static function classOf(int $days): string { return self::CLASSES[self::bucketOf($days)]; }

    /** Collection status a recorded action leaves on the loan (a note changes nothing). */
    private static function statusFor(string $type): ?string
    {
        return match ($type) {
            'Note' => null,
            'Promise to Pay' => 'Promise to Pay', 'Referred for Review' => 'Referred for Review', 'Disputed' => 'Disputed',
            'Under Follow-Up' => 'Under Follow-Up', default => 'Contact Attempted',
        };
    }

    public static function logAction(int $loanId, array $in): int
    {
        require_perm('arrears.manage');
        $l = Loans::get($loanId);
        must(in_array($l['status'], Loans::OPEN_STATUSES, true), 'Follow-up applies to open loans.');
        $type = $in['type'] ?? '';
        must(in_array($type, self::ACTIONS, true), 'Choose an action type.');
        $promise = must_date($in['promise_date'] ?? '', 'Promised payment date', false);
        must($type !== 'Promise to Pay' || $promise, 'Enter the promised payment date.');
        must($type !== 'Promise to Pay' || $promise >= reporting_date((int)$l['branch_id']), 'The promised payment date cannot be in the past.');
        $contact = $in['contact_person'] ?? 'Client';
        must(in_array($contact, self::CONTACTS, true), 'Say who was contacted.');
        $gid = null;
        if ($type === 'Guarantor Contacted' || $contact === 'Guarantor') {
            $gid = (int)($in['guarantor_id'] ?? 0);
            must($gid > 0 && (bool)val("SELECT COUNT(*) FROM loan_guarantors WHERE loan_id = ? AND guarantor_id = ? AND status = 'Active'", [$loanId, $gid]), 'Choose which guarantor of this loan was contacted.');
        }
        $next = must_date($in['next_action_date'] ?? '', 'Next action date', false);
        $amount = trim((string)($in['promise_amount'] ?? '')) !== '' ? parse_money($in['promise_amount'], 'Promised amount') : null;
        return tx(function () use ($loanId, $l, $type, $promise, $amount, $contact, $gid, $next, $in) {
            $id = insert('collection_actions', ['loan_id' => $loanId, 'action_date' => reporting_date((int)$l['branch_id']), 'type' => $type, 'promise_date' => $promise, 'promise_amount' => $type === 'Promise to Pay' ? $amount : null,
                'promise_status' => $type === 'Promise to Pay' ? 'Pending' : null, 'baseline_payment_id' => $type === 'Promise to Pay' ? (int)val('SELECT COALESCE(MAX(id),0) FROM payments WHERE loan_id = ?', [$loanId]) : 0, 'notes' => trim($in['notes'] ?? '') ?: null, 'contact_person' => $contact, 'guarantor_id' => $gid, 'outcome' => clean($in['outcome'] ?? '') ?: null,
                'visit_place' => $type === 'Field Visit' ? (clean($in['visit_place'] ?? '') ?: null) : null, 'next_action_date' => $next, 'user_id' => uid(), 'created_at' => now()]);
            $st = self::statusFor($type);
            if ($st) update('loans', ['collection_status' => $st, 'updated_at' => now()], 'id = :id', ['id' => $loanId]);
            audit('Collection follow-up', 'Arrears', 'loan', $loanId, $l['collection_status'], $type, trim($in['notes'] ?? ''));
            return $id;
        });
    }

    /** Mark each pending promise kept (paid in full, or any payment when no amount was promised) or broken (the date passed). Returns how many were settled. */
    public static function evaluatePromises(?int $branch = null): int
    {
        $n = 0;
        $sql = "SELECT a.*, l.branch_id FROM collection_actions a JOIN loans l ON l.id = a.loan_id WHERE a.type = 'Promise to Pay' AND a.promise_status = 'Pending'" . ($branch ? ' AND l.branch_id = ' . (int)$branch : '');
        foreach (rows($sql) as $a) {
            $today = reporting_date((int)$a['branch_id']);
            $paid = (int)val("SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.loan_id = ? AND p.status = 'Posted' AND p.id > ? AND p.business_date <= ?", [$a['loan_id'], (int)$a['baseline_payment_id'], $a['promise_date']]);   // only money that came in after the promise was made
            $need = $a['promise_amount'] !== null ? (int)$a['promise_amount'] : 1;
            $new = $paid >= $need ? 'Kept' : ($a['promise_date'] < $today ? 'Broken' : null);
            if ($new === null) continue;
            update('collection_actions', ['promise_status' => $new, 'promise_checked_at' => now()], 'id = :id', ['id' => $a['id']]);
            audit('Promise to pay ' . strtolower($new), 'Arrears', 'loan', (int)$a['loan_id'], 'Pending', $new, $a['promise_date'] . ($a['promise_amount'] !== null ? ' ' . ugx($a['promise_amount']) : ''));
            $n++;
        }
        return $n;
    }

    public static function assign(int $loanId, int $userId, string $note = ''): void
    {
        require_perm('arrears.manage');
        $l = Loans::get($loanId);
        must(in_array($l['status'], Loans::OPEN_STATUSES, true), 'Recovery officers are assigned to open loans.');
        must(in_array('arrears.manage', user_permissions($userId), true), 'That person cannot follow up arrears.');
        must(in_array((int)$l['branch_id'], accessible_branch_ids($userId), true), 'That person does not work in this loan\'s branch.');
        update('loans', ['recovery_officer_id' => $userId, 'recovery_assigned_at' => now(), 'updated_at' => now()], 'id = :id', ['id' => $loanId]);
        insert('collection_actions', ['loan_id' => $loanId, 'action_date' => reporting_date((int)$l['branch_id']), 'type' => 'Note', 'notes' => 'Assigned to ' . (string)val('SELECT full_name FROM users WHERE id = ?', [$userId]) . (trim($note) !== '' ? ': ' . trim($note) : ''), 'contact_person' => null, 'user_id' => uid(), 'created_at' => now()]);
        audit('Recovery officer assigned', 'Arrears', 'loan', $loanId, (string)($l['recovery_officer_id'] ?? ''), (string)$userId, $note);
    }

    /** Ageing of the whole open portfolio in the institution's categories. */
    public static function ageing(?array $only = null): array
    {
        $asOf = reporting_date();
        $rows = rows("SELECT l.id, l.client_id, l.branch_id, l.recovery_officer_id, " . sql_daydiff('?', 'COALESCE(l.overdue_since, ?)') . " AS days, b.principal_out, b.interest_out, b.penalty_out, b.total_out
                      FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.status IN ('Active','Overdue') AND " . branch_scope('l.branch_id', $only) . loan_scope('l'), [$asOf, $asOf]);
        $portfolio = array_sum(array_map(fn($r) => (int)$r['principal_out'], $rows));
        $out = [];
        foreach (self::BUCKETS as $k => [$lo, $hi]) {
            $in = array_filter($rows, fn($r) => (int)$r['days'] >= $lo && (int)$r['days'] <= $hi);
            $pr = array_sum(array_map(fn($r) => (int)$r['principal_out'], $in));
            $out[] = ['bucket' => $k, 'class' => self::CLASSES[$k], 'loans' => count($in), 'clients' => count(array_unique(array_column($in, 'client_id'))), 'principal' => $pr,
                'interest' => array_sum(array_map(fn($r) => (int)$r['interest_out'], $in)), 'penalty' => array_sum(array_map(fn($r) => (int)$r['penalty_out'], $in)), 'total' => array_sum(array_map(fn($r) => (int)$r['total_out'], $in)),
                'share' => $portfolio > 0 ? round($pr / $portfolio * 100, 1) : 0.0];
        }
        return ['rows' => $out, 'portfolio' => $portfolio, 'loans' => $rows];
    }

    /** Everything the arrears dashboard shows. */
    public static function dashboard(?array $only = null): array
    {
        $ag = self::ageing($only);
        $od = array_filter($ag['loans'], fn($r) => (int)$r['days'] > 0);
        $par = fn(int $d) => $ag['portfolio'] > 0 ? round(array_sum(array_map(fn($r) => (int)$r['days'] > $d ? (int)$r['principal_out'] : 0, $ag['loans'])) / $ag['portfolio'] * 100, 1) : 0.0;
        $asOf = reporting_date();
        $bw = branch_scope('l.branch_id', $only);
        return ['ageing' => $ag['rows'], 'overdue_loans' => count($od), 'overdue_total' => array_sum(array_map(fn($r) => (int)$r['total_out'], $od)), 'overdue_principal' => array_sum(array_map(fn($r) => (int)$r['principal_out'], $od)),
            'affected_clients' => count(array_unique(array_column($od, 'client_id'))), 'par30' => $par(30), 'par90' => $par(90), 'portfolio' => $ag['portfolio'],
            'unassigned' => count(array_filter($od, fn($r) => empty($r['recovery_officer_id']))),
            'promises_today' => (int)val("SELECT COUNT(*) FROM collection_actions a JOIN loans l ON l.id = a.loan_id WHERE a.type = 'Promise to Pay' AND a.promise_status = 'Pending' AND a.promise_date = ? AND $bw", [$asOf]),
            'promises_broken' => (int)val("SELECT COUNT(*) FROM collection_actions a JOIN loans l ON l.id = a.loan_id WHERE a.type = 'Promise to Pay' AND a.promise_status = 'Broken' AND a.promise_checked_at >= ? AND $bw", [Calc::addDays($asOf, -30)]),
            'actions_due' => (int)val("SELECT COUNT(DISTINCT a.loan_id) FROM collection_actions a JOIN loans l ON l.id = a.loan_id WHERE a.next_action_date IS NOT NULL AND a.next_action_date <= ? AND l.status = 'Overdue' AND $bw AND a.id = (SELECT MAX(x.id) FROM collection_actions x WHERE x.loan_id = a.loan_id)", [$asOf]),
            'by_officer' => rows("SELECT COALESCE(u.full_name, 'Not assigned') AS officer, COUNT(*) AS loans, COALESCE(SUM(b.total_out),0) AS total FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id LEFT JOIN users u ON u.id = l.recovery_officer_id WHERE l.status = 'Overdue' AND $bw GROUP BY COALESCE(u.full_name, 'Not assigned') ORDER BY total DESC", []),
            'by_branch' => rows("SELECT br.name AS branch, COUNT(*) AS loans, COUNT(DISTINCT l.client_id) AS clients, COALESCE(SUM(b.total_out),0) AS total FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id JOIN branches br ON br.id = l.branch_id WHERE l.status = 'Overdue' AND $bw GROUP BY br.name ORDER BY total DESC", [])];
    }

    /** The recovery work waiting for a person: their assigned overdue loans, promises due and follow-ups that are due. */
    public static function tasks(int $userId): array
    {
        $asOf = reporting_date();
        $rows = rows("SELECT l.id, l.loan_no, c.full_name, c.phone, l.overdue_since, " . sql_daydiff('?', 'l.overdue_since') . " AS days, b.total_out,
                      (SELECT MAX(x.action_date) FROM collection_actions x WHERE x.loan_id = l.id AND x.type <> 'Note') AS last_contact,
                      (SELECT x.next_action_date FROM collection_actions x WHERE x.loan_id = l.id ORDER BY x.id DESC LIMIT 1) AS next_action,
                      (SELECT x.promise_date FROM collection_actions x WHERE x.loan_id = l.id AND x.type = 'Promise to Pay' AND x.promise_status = 'Pending' ORDER BY x.id DESC LIMIT 1) AS promise_date
                      FROM loans l JOIN clients c ON c.id = l.client_id JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.status = 'Overdue' AND l.recovery_officer_id = ? ORDER BY l.overdue_since", [$asOf, $userId]);
        foreach ($rows as &$r) {
            $r['class'] = self::classOf((int)$r['days']);
            $r['due'] = ($r['promise_date'] && $r['promise_date'] <= $asOf) ? 'Promise due' : (($r['next_action'] && $r['next_action'] <= $asOf) ? 'Follow-up due' : (empty($r['last_contact']) ? 'Not yet contacted' : ''));
        }
        unset($r);
        return $rows;
    }
}
