<?php
/** Multi-branch management: branch comparison, head-office monitoring, inter-branch transfers and moving a client between branches. */
final class BranchPerf
{
    /** One row per branch the user may see, for a period. */
    public static function compare(string $from, string $to): array
    {
        $asOf = reporting_date();
        $out = [];
        foreach (accessible_branch_ids() as $b) {
            $br = branch_row($b);
            if (!$br) continue;
            $loans = row("SELECT COUNT(*) AS n, COALESCE(SUM(x.principal_out),0) AS principal,
                    COALESCE(SUM(CASE WHEN l.status = 'Overdue' THEN 1 ELSE 0 END),0) AS overdue_n,
                    COALESCE(SUM(CASE WHEN l.status = 'Overdue' AND l.overdue_since IS NOT NULL AND " . sql_daydiff('?', 'l.overdue_since') . " > 30 THEN x.principal_out ELSE 0 END),0) AS par30
                FROM loans l JOIN v_loan_balances x ON x.loan_id = l.id WHERE l.branch_id = ? AND l.status IN ('Active','Overdue')", [$asOf, $b]);
            $principal = (int)$loans['principal'];
            $collected = (int)val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE branch_id = ? AND status = 'Posted' AND business_date BETWEEN ? AND ?", [$b, $from, $to]);
            $target = (int)$br['collection_target'];
            $months = max(1, (int)round((strtotime($to) - strtotime($from)) / 86400 / 30));
            $out[] = [
                'id' => $b, 'name' => $br['name'], 'status' => $br['status'],
                'staff' => (int)val('SELECT COUNT(*) FROM user_branches ub JOIN users u ON u.id = ub.user_id WHERE ub.branch_id = ? AND u.status = ?', [$b, 'active']),
                'clients' => (int)val('SELECT COUNT(*) FROM clients WHERE branch_id = ?', [$b]),
                'new_clients' => (int)val('SELECT COUNT(*) FROM clients WHERE branch_id = ? AND substr(registered_at,1,10) BETWEEN ? AND ?', [$b, $from, $to]),
                'active_loans' => (int)$loans['n'], 'outstanding' => $principal, 'overdue_loans' => (int)$loans['overdue_n'], 'par30' => $principal > 0 ? round((int)$loans['par30'] / $principal * 100, 1) : 0.0,
                'disbursed' => (int)val('SELECT COALESCE(SUM(approved_principal),0) FROM disbursements WHERE branch_id = ? AND business_date BETWEEN ? AND ?', [$b, $from, $to]),
                'collected' => $collected,
                'target' => $target ? $target * $months : 0, 'achievement' => $target ? round($collected / ($target * $months) * 100) : null,
                'expenses' => (int)val("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE branch_id = ? AND status = 'Paid' AND paid_business_date BETWEEN ? AND ?", [$b, $from, $to]),
                'cash' => (int)val('SELECT COALESCE(SUM(m.direction * m.amount),0) FROM cash_movements m JOIN cash_accounts a ON a.id = m.account_id WHERE a.branch_id = ?', [$b]),
            ];
        }
        return $out;
    }

    /** What head office needs to see at a glance for each branch. */
    public static function monitor(): array
    {
        $rows = [];
        foreach (Eod::overview() as $o) {
            $b = (int)$o['id'];
            $rows[] = $o + [
                'pending_loans' => (int)val("SELECT COUNT(*) FROM loans WHERE branch_id = ? AND status IN ('Submitted','Under Review')", [$b]),
                'pending_other' => (int)val("SELECT COUNT(*) FROM approval_requests WHERE branch_id = ? AND status = 'Pending'", [$b]) + (int)val("SELECT COUNT(*) FROM expenses WHERE branch_id = ? AND status = 'Pending'", [$b])
                    + (int)val("SELECT COUNT(*) FROM cash_transfer_requests t JOIN cash_accounts a ON a.id = t.from_account_id WHERE a.branch_id = ? AND t.status = 'Pending'", [$b]),
                'overdue' => (int)val("SELECT COUNT(*) FROM loans WHERE branch_id = ? AND status = 'Overdue'", [$b]),
                'last_activity' => val('SELECT MAX(at) FROM audit_logs WHERE branch_id = ?', [$b]),
                'manager' => val('SELECT u.full_name FROM branches br JOIN users u ON u.id = br.manager_id WHERE br.id = ?', [$b]),
            ];
        }
        return $rows;
    }

    /** Transfers whose two accounts belong to different branches. */
    public static function interBranch(string $from, string $to): array
    {
        return rows("SELECT t.*, fa.name AS from_account, ta.name AS to_account, fb.name AS from_branch, tb.name AS to_branch, ru.full_name AS requester, du.full_name AS decider
                     FROM cash_transfer_requests t JOIN cash_accounts fa ON fa.id = t.from_account_id JOIN cash_accounts ta ON ta.id = t.to_account_id
                     JOIN branches fb ON fb.id = fa.branch_id JOIN branches tb ON tb.id = ta.branch_id
                     LEFT JOIN users ru ON ru.id = t.requested_by LEFT JOIN users du ON du.id = t.decided_by
                     WHERE fa.branch_id <> ta.branch_id AND substr(t.requested_at,1,10) BETWEEN ? AND ? AND (" . branch_scope('fa.branch_id') . ' OR ' . branch_scope('ta.branch_id') . ') ORDER BY t.id DESC', [$from, $to]);
    }

    /**
     * Move a client to another branch. Their open loans stay with the branch that owns the cash and ledger, so a client with an
     * open loan or application cannot be moved until it is settled.
     */
    public static function moveClient(int $clientId, int $toBranch, string $reason): void
    {
        must(can('branch.manage') || can('authority.institution'), 'Only head office or a System Administrator can move a client to another branch.');
        must(trim($reason) !== '', 'A reason is required.');
        $c = row('SELECT * FROM clients WHERE id = ?', [$clientId]);
        must((bool)$c, 'Client not found.');
        $to = branch_row($toBranch);
        must($to && $to['status'] === 'active', 'Choose an active branch.');
        must((int)$c['branch_id'] !== $toBranch, 'The client is already in that branch.');
        $open = (int)val("SELECT COUNT(*) FROM loans WHERE client_id = ? AND status IN ('Draft','Submitted','Under Review','Pending Approval','Approved','Active','Overdue','Returned for Correction')", [$clientId]);
        must($open === 0, 'This client still has ' . $open . ' open loan(s) or application(s). Settle or cancel them first: loans stay with the branch that holds their cash and ledger.');
        $from = branch_row((int)$c['branch_id']);
        tx(function () use ($clientId, $toBranch, $c, $from, $to, $reason) {
            update('clients', ['branch_id' => $toBranch, 'updated_at' => now(), 'updated_by' => uid()], 'id = :id', ['id' => $clientId]);
            audit('Client moved to another branch', 'Clients', 'client', $clientId, $from['name'] ?? $c['branch_id'], $to['name'], $reason, '', null, null, $toBranch);
        });
        Notify::staff('client.view', $toBranch, 'info', 'Client moved to your branch', $c['full_name'] . ' (' . $c['client_no'] . ') moved from ' . ($from['name'] ?? 'another branch') . '. Reason: ' . $reason, ['clients', ['a' => 'view', 'id' => $clientId]], 'client', $clientId, 'move:' . $clientId . ':' . now());
    }
}
