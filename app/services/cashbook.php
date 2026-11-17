<?php
/** The cashbook: daily statements with opening and expected closing balances, other receipts, authorised transfers, shortages and cashier assignment. */
final class CashBook
{
    public const BASES = ['till' => 'Cash with cashiers (tills)', 'safe' => 'Safe', 'bank' => 'Bank accounts', 'mobile' => 'Mobile-money wallets'];
    public const RECEIPT_CATEGORIES = ['Membership / registration fees', 'Sale of forms and passbooks', 'Donation or grant', 'Bank interest', 'Refund received', 'Capital introduced', 'Other receipt'];

    // ---------------------------------------------------------------- daily cashbook
    /**
     * One row per business date: opening balance, what came in (loan repayments, other receipts, transfers in), what went out (loan disbursements,
     * expenses, transfers out, other payments), the expected closing balance, and for tills the cash actually counted and the difference.
     * @return array{days:list<array>,totals:array}
     */
    public static function daily(string $from, string $to, string $basis, ?array $only = null): array
    {
        must(isset(self::BASES[$basis]), 'Choose which cash to show.');
        must($from <= $to, 'The start date is after the end date.');
        $days = [];
        if ($basis === 'till') {
            $bw = branch_scope('m.branch_id', $only);
            $mv = rows("SELECT m.business_date AS d, m.category, m.direction, m.ref_type, COALESCE(SUM(m.amount),0) AS amt FROM cash_movements m WHERE m.is_cash = 1 AND m.session_id IS NOT NULL AND m.business_date BETWEEN ? AND ? AND $bw GROUP BY m.business_date, m.category, m.direction, m.ref_type", [$from, $to]);
            $ss = rows("SELECT s.business_date AS d, COALESCE(SUM(s.counted_cash),0) AS counted, COALESCE(SUM(s.variance),0) AS variance, COUNT(*) AS n,
                        COALESCE(SUM(CASE WHEN s.counted_cash IS NOT NULL THEN 1 ELSE 0 END),0) AS counted_n FROM cashier_sessions s WHERE s.business_date BETWEEN ? AND ? AND " . branch_scope('s.branch_id', $only) . " GROUP BY s.business_date", [$from, $to]);
            $sByDay = array_column($ss, null, 'd');
            $dates = array_unique(array_merge(array_column($mv, 'd'), array_column($ss, 'd')));
            sort($dates);
            foreach ($dates as $d) $days[$d] = self::blank($d);
            foreach ($mv as $r) self::add($days[$r['d']], $r['category'], (int)$r['direction'], (string)$r['ref_type'], (int)$r['amt'], true);
            foreach ($days as $d => &$row) {
                $s = $sByDay[$d] ?? null;
                if ($s && (int)$s['counted_n'] > 0) { $row['counted'] = (int)$s['counted']; $row['variance'] = (int)$s['variance']; }
            }
            unset($row);
        } else {
            $type = $basis;
            $aw = branch_scope('a.branch_id', $only);
            $before = (int)val("SELECT COALESCE(SUM(m.direction*m.amount),0) FROM cash_movements m JOIN cash_accounts a ON a.id = m.account_id WHERE a.type = ? AND m.business_date < ? AND $aw", [$type, $from]);
            $mv = rows("SELECT m.business_date AS d, m.category, m.direction, m.ref_type, COALESCE(SUM(m.amount),0) AS amt FROM cash_movements m JOIN cash_accounts a ON a.id = m.account_id WHERE a.type = ? AND m.business_date BETWEEN ? AND ? AND $aw GROUP BY m.business_date, m.category, m.direction, m.ref_type", [$type, $from, $to]);
            $dates = array_unique(array_column($mv, 'd'));
            sort($dates);
            foreach ($dates as $d) $days[$d] = self::blank($d);
            foreach ($mv as $r) self::add($days[$r['d']], $r['category'], (int)$r['direction'], (string)$r['ref_type'], (int)$r['amt'], false);
            $run = $before;
            foreach ($days as &$row) { $row['opening'] = $run; $run += self::net($row); $row['closing'] = $run; }
            unset($row);
        }
        foreach ($days as &$row) {
            $row['closing'] = $basis === 'till' ? $row['opening'] + self::net($row) : $row['closing'];
            if ($row['counted'] !== null) $row['difference'] = (int)$row['counted'] - $row['closing'];
        }
        unset($row);
        $days = array_values($days);
        $tot = ['repayments' => 0, 'other_receipts' => 0, 'transfers_in' => 0, 'disbursements' => 0, 'expenses' => 0, 'transfers_out' => 0, 'other_payments' => 0];
        foreach ($days as $r) foreach ($tot as $k => $_) $tot[$k] += $r[$k];
        return ['days' => $days, 'totals' => $tot, 'opening' => $days ? $days[0]['opening'] : 0, 'closing' => $days ? $days[count($days) - 1]['closing'] : 0];
    }

    private static function blank(string $d): array
    {
        return ['date' => $d, 'opening' => 0, 'repayments' => 0, 'other_receipts' => 0, 'transfers_in' => 0, 'disbursements' => 0, 'expenses' => 0, 'transfers_out' => 0, 'other_payments' => 0, 'closing' => 0, 'counted' => null, 'variance' => null, 'difference' => null];
    }

    private static function net(array $r): int
    {
        return $r['repayments'] + $r['other_receipts'] + $r['transfers_in'] - $r['disbursements'] - $r['expenses'] - $r['transfers_out'] - $r['other_payments'];
    }

    private static function add(array &$day, string $category, int $dir, string $refType, int $amt, bool $till): void
    {
        $in = $dir === 1;
        switch ($category) {
            case 'float': if ($till && $in) $day['opening'] += $amt; elseif ($till) $day['other_payments'] += $amt; else ($in ? $day['other_receipts'] += $amt : $day['other_payments'] += $amt); break;
            case 'collection': $in ? $day['repayments'] += $amt : $day['other_payments'] += $amt; break;
            case 'reversal': $in ? $day['repayments'] += $amt : $day['other_payments'] += $amt; break;   // a reversed payment is money handed back
            case 'disbursement': $in ? $day['other_receipts'] += $amt : $day['disbursements'] += $amt; break;
            case 'expense': $in ? $day['other_receipts'] += $amt : $day['expenses'] += $amt; break;
            case 'transfer': $in ? $day['transfers_in'] += $amt : $day['transfers_out'] += $amt; break;
            default: $in ? $day['other_receipts'] += $amt : $day['other_payments'] += $amt;
        }
    }

    // ---------------------------------------------------------------- other cash receipts
    /** Cash that is not a loan repayment: fees for forms, membership, donations, bank interest, capital. Into the user's till, or into a safe, bank or mobile account. */
    public static function receipt(int $amount, string $category, ?int $accountId, string $reference, string $note): int
    {
        must($amount > 0, 'The amount must be greater than zero.');
        must(in_array($category, self::RECEIPT_CATEGORIES, true), 'Choose what the money is for.');
        must(trim($note) !== '' || trim($reference) !== '', 'Give a reference or a note so the receipt can be traced.');
        $capital = $category === 'Capital introduced';
        return tx(function () use ($amount, $category, $accountId, $reference, $note, $capital) {
            $base = ['direction' => 1, 'amount' => $amount, 'category' => 'adjustment', 'ref_type' => 'other_receipt', 'reference' => $capital ? 'capital' : ($reference ?: null), 'description' => 'Other receipt: ' . $category . (trim($note) !== '' ? ' · ' . trim($note) : '')];
            if ($accountId) {
                require_perm('till.reconcile');
                $acc = row('SELECT * FROM cash_accounts WHERE id = ? AND active = 1', [$accountId]);
                must((bool)$acc, 'Select a valid account.');
                assert_active_branch((int)$acc['branch_id']);
                $bd = posting_date((int)$acc['branch_id']);
                $id = Cash::record($base + ['session' => null, 'method' => $acc['type'] === 'bank' ? 'Bank Transfer' : ($acc['type'] === 'mobile' ? 'Mobile Money' : 'Cash'), 'bd' => $bd, 'branch' => (int)$acc['branch_id'], 'account_id' => $accountId, 'is_cash' => false]);
                $br = (int)$acc['branch_id'];
            } else {
                require_perm('till.use');
                $s = Cash::requireOpenSession();
                $br = (int)$s['branch_id'];
                $id = Cash::record($base + ['session' => $s['id'], 'method' => 'Cash', 'bd' => posting_date($br), 'branch' => $br]);
            }
            audit('Other cash receipt', 'Cashier', 'cash_movement', $id, null, ugx($amount) . ' · ' . $category, $note, (string)$reference, null, null, $br);
            return $id;
        });
    }

    // ---------------------------------------------------------------- transfers between accounts and branches, with authorization
    public static function requestTransfer(int $from, int $to, int $amount, string $reason, string $reference = ''): int
    {
        require_perm('till.reconcile');
        must($from !== $to, 'Choose two different accounts.');
        must($amount > 0, 'The amount must be greater than zero.');
        must(trim($reason) !== '', 'A reason is required for a transfer.');
        $a = row('SELECT * FROM cash_accounts WHERE id = ? AND active = 1', [$from]);
        $b = row('SELECT * FROM cash_accounts WHERE id = ? AND active = 1', [$to]);
        must($a && $b, 'Select valid accounts.');
        assert_active_branch((int)$a['branch_id']);
        must(in_array((int)$b['branch_id'], accessible_branch_ids(), true), 'You do not have access to the receiving branch.');
        $have = Cash::accountBalance($from);
        must($have >= $amount, $a['name'] . ' holds only ' . ugx($have) . ', so ' . ugx($amount) . ' cannot be taken out.');
        $need = Approvals::required('withdrawal', $amount, (int)$a['branch_id']);
        return tx(function () use ($a, $from, $to, $amount, $reason, $reference, $need) {
            $id = insert('cash_transfer_requests', ['from_account_id' => $from, 'to_account_id' => $to, 'amount' => $amount, 'reason' => $reason, 'reference' => $reference ?: null, 'status' => 'Pending', 'required_authority' => $need, 'requested_by' => uid(), 'requested_at' => now()]);
            audit('Transfer requested', 'Cashier', 'cash_transfer_request', $id, null, ugx($amount), $reason, 'needs ' . $need);
            Notify::staff('till.reconcile|eod.approve', (int)$a['branch_id'], 'cash', 'Cash transfer waiting for approval', 'A transfer of ' . ugx($amount) . ' needs authority (' . $need . '): ' . $reason, ['cashbook', ['tab' => 'transfers']], 'cash_transfer_request', $id, 'xfer:' . $id);
            return $id;
        });
    }

    public static function decideTransfer(int $id, bool $approve, string $note): void
    {
        require_perm('expense.approve');
        $r = row("SELECT * FROM cash_transfer_requests WHERE id = ? AND status = 'Pending'", [$id]);
        must((bool)$r, 'This request is not waiting for a decision.');
        must((int)$r['requested_by'] !== (int)uid(), 'Separation of duties: you cannot decide a transfer you requested.');
        must($approve || trim($note) !== '', 'State why the transfer is rejected.');
        $a = row('SELECT * FROM cash_accounts WHERE id = ?', [$r['from_account_id']]);
        $b = row('SELECT * FROM cash_accounts WHERE id = ?', [$r['to_account_id']]);
        assert_branch((int)$a['branch_id']);
        if ($approve) {
            must(Approvals::covers(Approvals::authority(), $r['required_authority']), 'This transfer of ' . ugx($r['amount']) . ' must be authorized by the ' . $r['required_authority'] . '.');
            must(Cash::accountBalance((int)$a['id']) >= (int)$r['amount'], $a['name'] . ' no longer holds enough for this transfer.');
        }
        tx(function () use ($r, $a, $b, $approve, $note, $id) {
            update('cash_transfer_requests', ['status' => $approve ? 'Completed' : 'Rejected', 'decided_by' => uid(), 'decided_at' => now(), 'decision_note' => trim($note) ?: null], 'id = :id', ['id' => $id]);
            if ($approve) {
                $desc = 'Transfer ' . $a['name'] . ' → ' . $b['name'] . ': ' . $r['reason'];
                $m = fn(array $acc) => $acc['type'] === 'bank' ? 'Bank Transfer' : ($acc['type'] === 'mobile' ? 'Mobile Money' : 'Cash');
                Cash::record(['session' => null, 'direction' => -1, 'amount' => (int)$r['amount'], 'category' => 'transfer', 'method' => $m($a), 'ref_type' => 'account_transfer', 'ref_id' => $id, 'reference' => $r['reference'], 'description' => $desc, 'bd' => posting_date((int)$a['branch_id']), 'branch' => (int)$a['branch_id'], 'account_id' => (int)$a['id'], 'is_cash' => false]);
                Cash::record(['session' => null, 'direction' => 1, 'amount' => (int)$r['amount'], 'category' => 'transfer', 'method' => $m($b), 'ref_type' => 'account_transfer', 'ref_id' => $id, 'reference' => $r['reference'], 'description' => $desc, 'bd' => posting_date((int)$b['branch_id']), 'branch' => (int)$b['branch_id'], 'account_id' => (int)$b['id'], 'is_cash' => false]);
            }
            audit($approve ? 'Transfer authorized and posted' : 'Transfer rejected', 'Cashier', 'cash_transfer_request', $id, null, ugx($r['amount']), $note);
        });
        if ($approve && (int)$a['branch_id'] !== (int)$b['branch_id'])
            Notify::staff('till.use|till.reconcile', (int)$b['branch_id'], 'cash', 'Money received from another branch', ugx((int)$r['amount']) . ' was transferred from ' . branch_row((int)$a['branch_id'])['name'] . ' into ' . $b['name'] . '.', ['branchperf', ['tab' => 'transfers']], 'cash_transfer_request', $id, 'xfer-in:' . $id);
    }

    // ---------------------------------------------------------------- shortages and excess
    /** Tills that did not count to the expected cash: negative = shortage, positive = excess. */
    public static function variances(string $from, string $to, ?array $only = null): array
    {
        $rows = rows("SELECT s.id, s.session_no, s.business_date, u.full_name AS cashier, br.name AS branch, s.status, s.expected_cash, s.counted_cash, s.variance, s.variance_reason
                      FROM cashier_sessions s JOIN users u ON u.id = s.cashier_id JOIN branches br ON br.id = s.branch_id
                      WHERE s.business_date BETWEEN ? AND ? AND s.counted_cash IS NOT NULL AND s.variance <> 0 AND " . branch_scope('s.branch_id', $only) . ' ORDER BY s.business_date DESC, s.id DESC', [$from, $to]);
        $short = 0; $excess = 0;
        foreach ($rows as $r) { if ((int)$r['variance'] < 0) $short += -(int)$r['variance']; else $excess += (int)$r['variance']; }
        return ['rows' => $rows, 'shortage' => $short, 'excess' => $excess, 'net' => $excess - $short];
    }

    // ---------------------------------------------------------------- cashier assignment
    public static function assign(int $userId, string $date, int $float, string $label = '', string $note = ''): int
    {
        require_perm('till.reconcile');
        $branch = branch_id();
        assert_active_branch($branch);
        must(in_array('till.use', user_permissions($userId), true), 'That person cannot work a till.');
        must(in_array($branch, accessible_branch_ids($userId), true), 'That person does not work in this branch.');
        $date = must_date($date, 'Business date');
        must($date >= reporting_date($branch), 'A cashier cannot be assigned to a date that has passed.');
        must($float >= 0, 'The opening float cannot be negative.');
        must(!val('SELECT COUNT(*) FROM cashier_assignments WHERE branch_id = ? AND user_id = ? AND business_date = ?', [$branch, $userId, $date]), 'This cashier is already assigned for that day.');
        $id = insert('cashier_assignments', ['branch_id' => $branch, 'user_id' => $userId, 'business_date' => $date, 'till_label' => clean($label) ?: null, 'float_amount' => $float, 'status' => 'Assigned', 'assigned_by' => uid(), 'assigned_at' => now(), 'note' => trim($note) ?: null]);
        audit('Cashier assigned', 'Cashier', 'cashier_assignment', $id, null, (string)val('SELECT full_name FROM users WHERE id = ?', [$userId]) . ' on ' . $date . ' · float ' . ugx($float), $note);
        return $id;
    }

    public static function cancelAssignment(int $id): void
    {
        require_perm('till.reconcile');
        $a = row("SELECT * FROM cashier_assignments WHERE id = ? AND status = 'Assigned'", [$id]);
        must((bool)$a, 'This assignment cannot be cancelled.');
        assert_branch((int)$a['branch_id']);
        update('cashier_assignments', ['status' => 'Cancelled'], 'id = :id', ['id' => $id]);
        audit('Cashier assignment cancelled', 'Cashier', 'cashier_assignment', $id, null, 'Cancelled');
    }

    /** The assignment waiting for this cashier today (used when the till is opened). */
    public static function todays(int $userId, int $branch, string $bd): ?array
    {
        return row("SELECT * FROM cashier_assignments WHERE user_id = ? AND branch_id = ? AND business_date = ? AND status = 'Assigned'", [$userId, $branch, $bd]) ?: null;
    }
}
