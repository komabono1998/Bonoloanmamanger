<?php
/** Bank and mobile-money accounts: registering them, recording deposits and withdrawals, channel reports and transaction references. */
final class Channels
{
    public const TYPES = ['bank' => 'Bank account', 'mobile' => 'Mobile-money collection account', 'safe' => 'Safe'];
    public const MOBILE_PROVIDERS = ['MTN Mobile Money', 'Airtel Money', 'Other mobile network'];
    public const KINDS = ['deposit' => 'Deposit received', 'withdrawal' => 'Withdrawal', 'charge' => 'Bank / mobile charge', 'capital' => 'Capital introduced', 'opening' => 'Opening balance (go-live)'];

    public static function accounts(bool $activeOnly = true, ?array $only = null): array
    {
        return rows('SELECT a.*, b.name AS branch FROM cash_accounts a JOIN branches b ON b.id = a.branch_id WHERE ' . ($activeOnly ? 'a.active = 1 AND ' : '') . branch_scope('a.branch_id', $only) . ' ORDER BY b.name, a.type, a.name');
    }

    public static function register(array $in): int
    {
        must(can_any('settings.manage|till.reconcile'), 'You do not have permission to perform this action.');
        $branch = (int)($in['branch_id'] ?? 0) ?: branch_id();
        must(in_array($branch, accessible_branch_ids(), true), 'You do not have access to that branch.');
        assert_active_branch($branch);
        $type = $in['type'] ?? '';
        must(isset(self::TYPES[$type]), 'Choose the kind of account.');
        $name = clean($in['name'] ?? '');
        must($name !== '', 'Give the account a name.');
        must(!val('SELECT COUNT(*) FROM cash_accounts WHERE branch_id = ? AND LOWER(name) = LOWER(?)', [$branch, $name]), 'This branch already has an account with that name.');
        $provider = clean($in['provider'] ?? '');
        $accNo = clean($in['account_no'] ?? '');
        if ($type === 'bank') must($provider !== '' && $accNo !== '', 'Enter the bank and the account number.');
        if ($type === 'mobile') {
            must($provider !== '', 'Choose the mobile-money network.');
            if ($accNo !== '') { $p = Sms::phone($accNo); must($p !== null, 'The wallet number must be a valid phone number (for example 0772 123456).'); $accNo = $p; }
        }
        $opening = parse_money($in['opening_balance'] ?? '0', 'Opening balance', true);
        return tx(function () use ($branch, $type, $name, $provider, $accNo, $in, $opening) {
            $id = insert('cash_accounts', ['branch_id' => $branch, 'name' => $name, 'type' => $type, 'active' => 1, 'provider' => $provider ?: null, 'account_no' => $accNo ?: null, 'account_name' => clean($in['account_name'] ?? '') ?: null,
                'notes' => trim($in['notes'] ?? '') ?: null, 'created_at' => now()]);
            audit('Account registered', 'Cashier', 'cash_account', $id, null, self::TYPES[$type] . ': ' . $name . ($provider ? ' · ' . $provider : '') . ($accNo ? ' · ' . $accNo : ''), '', '', null, null, $branch);
            if ($opening > 0) {
                must(can('till.reconcile'), 'Recording an opening balance needs the right to reconcile accounts.');
                Cash::fundAccount($id, $opening, 'opening', 'Opening balance when the account was registered');
            }
            return $id;
        });
    }

    public static function update(int $id, array $in): void
    {
        must(can_any('settings.manage|till.reconcile'), 'You do not have permission to perform this action.');
        $a = row('SELECT * FROM cash_accounts WHERE id = ?', [$id]);
        must((bool)$a, 'Account not found.');
        assert_active_branch((int)$a['branch_id']);
        $name = clean($in['name'] ?? '');
        must($name !== '', 'Give the account a name.');
        must(!val('SELECT COUNT(*) FROM cash_accounts WHERE branch_id = ? AND LOWER(name) = LOWER(?) AND id <> ?', [$a['branch_id'], $name, $id]), 'This branch already has an account with that name.');
        $accNo = clean($in['account_no'] ?? '');
        if ($a['type'] === 'mobile' && $accNo !== '') { $p = Sms::phone($accNo); must($p !== null, 'The wallet number must be a valid phone number.'); $accNo = $p; }
        update('cash_accounts', ['name' => $name, 'provider' => clean($in['provider'] ?? '') ?: null, 'account_no' => $accNo ?: null, 'account_name' => clean($in['account_name'] ?? '') ?: null, 'notes' => trim($in['notes'] ?? '') ?: null], 'id = :id', ['id' => $id]);
        audit('Account details changed', 'Cashier', 'cash_account', $id, $a['name'], $name);
    }

    public static function setActive(int $id, bool $active): void
    {
        must(can_any('settings.manage|till.reconcile'), 'You do not have permission to perform this action.');
        $a = row('SELECT * FROM cash_accounts WHERE id = ?', [$id]);
        must((bool)$a, 'Account not found.');
        assert_active_branch((int)$a['branch_id']);
        if (!$active) {
            must(Cash::accountBalance($id) === 0, 'The account still holds ' . ugx(Cash::accountBalance($id)) . '. Transfer the money out before closing it.');
            must(!val("SELECT COUNT(*) FROM cash_transfer_requests WHERE status = 'Pending' AND (from_account_id = ? OR to_account_id = ?)", [$id, $id]), 'A transfer to or from this account is waiting for authorization.');
        }
        update('cash_accounts', ['active' => $active ? 1 : 0], 'id = :id', ['id' => $id]);
        audit($active ? 'Account reopened' : 'Account closed', 'Cashier', 'cash_account', $id, null, $a['name']);
    }

    /** Each account with its balance, last movement and reconciliation state. */
    public static function overview(?array $only = null): array
    {
        $out = [];
        foreach (self::accounts(true, $only) as $a) {
            $so = row('SELECT as_at FROM bank_reconciliations WHERE account_id = ? ORDER BY as_at DESC, id DESC LIMIT 1', [$a['id']]);
            $a['balance'] = Cash::accountBalance((int)$a['id']);
            $a['last_move'] = val('SELECT MAX(business_date) FROM cash_movements WHERE account_id = ?', [$a['id']]);
            $a['reconciled'] = $a['type'] === 'safe' ? 'n/a' : ($so ? $so['as_at'] : 'never');
            $a['open_lines'] = (int)val("SELECT COUNT(*) FROM bank_statement_lines WHERE account_id = ? AND status = 'Unmatched'", [$a['id']]);
            $out[] = $a;
        }
        return $out;
    }

    /** Record a deposit, withdrawal, charge, capital or opening balance, with its transaction reference. */
    public static function record(int $accountId, string $kind, int $amount, string $reason, string $reference): int
    {
        must(isset(self::KINDS[$kind]), 'Choose what the entry is.');
        $a = row('SELECT type FROM cash_accounts WHERE id = ?', [$accountId]);
        must((bool)$a, 'Select a valid account.');
        if ($a['type'] !== 'safe' && in_array($kind, ['deposit', 'withdrawal'], true)) must(trim($reference) !== '', 'Enter the transaction reference (slip number, cheque number or transaction ID).');
        return Cash::fundAccount($accountId, $amount, $kind, $reason, trim($reference));
    }

    /** What went through each account in a period, and the position of each. */
    public static function report(string $from, string $to, ?array $only = null): array
    {
        must($from <= $to, 'The start date is after the end date.');
        $rows = [];
        foreach (self::accounts(true, $only) as $a) {
            $id = (int)$a['id'];
            $open = (int)val('SELECT COALESCE(SUM(direction*amount),0) FROM cash_movements WHERE account_id = ? AND business_date < ?', [$id, $from]);
            $s = row("SELECT
                COALESCE(SUM(CASE WHEN ref_type = 'account_funding' AND direction = 1 THEN amount ELSE 0 END),0) AS deposits,
                COALESCE(SUM(CASE WHEN ref_type = 'account_funding' AND direction = -1 AND reference = 'withdrawal' THEN amount ELSE 0 END),0) AS withdrawals,
                COALESCE(SUM(CASE WHEN ref_type = 'account_funding' AND direction = -1 AND reference = 'charge' THEN amount ELSE 0 END),0) AS charges,
                COALESCE(SUM(CASE WHEN category = 'collection' AND direction = 1 THEN amount WHEN category IN ('collection','reversal') AND direction = -1 THEN -amount ELSE 0 END),0) AS collections,
                COALESCE(SUM(CASE WHEN category = 'disbursement' AND direction = -1 THEN amount ELSE 0 END),0) AS disbursements,
                COALESCE(SUM(CASE WHEN category = 'expense' AND direction = -1 THEN amount ELSE 0 END),0) AS expenses,
                COALESCE(SUM(CASE WHEN ref_type = 'other_receipt' AND direction = 1 THEN amount ELSE 0 END),0) AS other_receipts,
                COALESCE(SUM(CASE WHEN category = 'transfer' AND direction = 1 THEN amount ELSE 0 END),0) AS transfers_in,
                COALESCE(SUM(CASE WHEN category = 'transfer' AND direction = -1 THEN amount ELSE 0 END),0) AS transfers_out,
                COALESCE(SUM(direction*amount),0) AS net, COUNT(*) AS n FROM cash_movements WHERE account_id = ? AND business_date BETWEEN ? AND ?", [$id, $from, $to]);
            $rows[] = ['account' => $a['name'], 'branch' => $a['branch'], 'type' => self::TYPES[$a['type']] ?? $a['type'], 'provider' => (string)$a['provider'], 'opening' => $open] + array_map('intval', $s) + ['closing' => $open + (int)$s['net']];
        }
        $prov = [];
        foreach ($rows as $r) {
            $k = $r['provider'] !== '' ? $r['provider'] : $r['type'];
            $prov[$k] ??= ['provider' => $k, 'accounts' => 0, 'collections' => 0, 'disbursements' => 0, 'expenses' => 0, 'deposits' => 0, 'withdrawals' => 0, 'closing' => 0];
            $prov[$k]['accounts']++;
            foreach (['collections', 'disbursements', 'expenses', 'deposits', 'withdrawals', 'closing'] as $c) $prov[$k][$c] += $r[$c];
        }
        return ['accounts' => $rows, 'providers' => array_values($prov)];
    }

    // ---------------------------------------------------------------- transaction references
    /** Where a reference appears: payments, disbursements, expenses, account entries and bank statement lines. */
    public static function findReference(string $term): array
    {
        $term = trim($term);
        if ($term === '') return [];
        $like = '%' . $term . '%';
        $out = [];
        foreach (rows("SELECT p.id, p.reference, p.business_date AS d, p.amount, p.method, l.loan_no AS ref2 FROM payments p JOIN loans l ON l.id = p.loan_id WHERE p.reference LIKE ? AND " . branch_scope('p.branch_id') . ' ORDER BY p.id DESC LIMIT 50', [$like]) as $r)
            $out[] = ['source' => 'Loan repayment', 'reference' => $r['reference'], 'date' => $r['d'], 'amount' => (int)$r['amount'], 'detail' => $r['method'] . ' · ' . $r['ref2'], 'url' => url('receipts', ['a' => 'view', 'id' => $r['id']])];
        foreach (rows("SELECT d.id, d.reference, d.business_date AS d, d.net_amount AS amount, d.method, l.loan_no FROM disbursements d JOIN loans l ON l.id = d.loan_id WHERE d.reference LIKE ? AND " . branch_scope('d.branch_id') . ' ORDER BY d.id DESC LIMIT 50', [$like]) as $r)
            $out[] = ['source' => 'Loan disbursement', 'reference' => $r['reference'], 'date' => $r['d'], 'amount' => (int)$r['amount'], 'detail' => $r['method'] . ' · ' . $r['loan_no'], 'url' => url('print', ['doc' => 'voucher', 'id' => $r['id']])];
        foreach (rows("SELECT e.id, e.reference, e.business_date AS d, e.amount, e.method, e.expense_no FROM expenses e WHERE e.reference LIKE ? AND " . branch_scope('e.branch_id') . ' ORDER BY e.id DESC LIMIT 50', [$like]) as $r)
            $out[] = ['source' => 'Expense', 'reference' => $r['reference'], 'date' => $r['d'], 'amount' => (int)$r['amount'], 'detail' => $r['method'] . ' · ' . $r['expense_no'], 'url' => url('cashbook', ['a' => 'view', 'id' => $r['id']])];
        foreach (rows("SELECT m.id, m.txn_ref, m.business_date AS d, m.amount, m.direction, m.description FROM cash_movements m WHERE m.txn_ref LIKE ? AND " . branch_scope('m.branch_id') . ' ORDER BY m.id DESC LIMIT 50', [$like]) as $r)
            $out[] = ['source' => 'Account entry', 'reference' => $r['txn_ref'], 'date' => $r['d'], 'amount' => (int)$r['amount'] * (int)$r['direction'], 'detail' => (string)$r['description'], 'url' => url('cashbook', ['tab' => 'cashbook'])];
        foreach (rows("SELECT s.id, s.reference, s.line_date AS d, s.amount, s.status, a.name FROM bank_statement_lines s JOIN cash_accounts a ON a.id = s.account_id WHERE s.reference LIKE ? AND " . branch_scope('a.branch_id') . ' ORDER BY s.id DESC LIMIT 50', [$like]) as $r)
            $out[] = ['source' => 'Bank statement line', 'reference' => $r['reference'], 'date' => $r['d'], 'amount' => (int)$r['amount'], 'detail' => $r['name'] . ' · ' . $r['status'], 'url' => url('bankrecon', ['account' => (int)val('SELECT account_id FROM bank_statement_lines WHERE id = ?', [$r['id']])])];
        usort($out, fn($a, $b) => strcmp((string)$b['date'], (string)$a['date']));
        return $out;
    }

    /** References used more than once across the institution's own transactions, and non-cash transactions with no reference. */
    public static function issues(string $from, string $to): array
    {
        $seen = [];
        $add = function (string $src, ?string $ref, string $date, int $amt, string $detail) use (&$seen) {
            $k = mb_strtolower(trim((string)$ref));
            if ($k === '') return;
            $seen[$k][] = ['source' => $src, 'reference' => trim((string)$ref), 'date' => $date, 'amount' => $amt, 'detail' => $detail];
        };
        foreach (rows("SELECT p.reference, p.business_date, p.amount, p.method, l.loan_no FROM payments p JOIN loans l ON l.id = p.loan_id WHERE p.status = 'Posted' AND p.method <> 'Cash' AND p.business_date BETWEEN ? AND ? AND " . branch_scope('p.branch_id'), [$from, $to]) as $r) $add('Loan repayment', $r['reference'], $r['business_date'], (int)$r['amount'], $r['method'] . ' · ' . $r['loan_no']);
        foreach (rows("SELECT d.reference, d.business_date, d.net_amount, d.method, l.loan_no FROM disbursements d JOIN loans l ON l.id = d.loan_id WHERE d.method <> 'Cash' AND d.business_date BETWEEN ? AND ? AND " . branch_scope('d.branch_id'), [$from, $to]) as $r) $add('Loan disbursement', $r['reference'], $r['business_date'], (int)$r['net_amount'], $r['method'] . ' · ' . $r['loan_no']);
        foreach (rows("SELECT e.reference, e.business_date, e.amount, e.method, e.expense_no FROM expenses e WHERE e.status = 'Paid' AND e.method <> 'Cash' AND e.business_date BETWEEN ? AND ? AND " . branch_scope('e.branch_id'), [$from, $to]) as $r) $add('Expense', $r['reference'], $r['business_date'], (int)$r['amount'], $r['method'] . ' · ' . $r['expense_no']);
        foreach (rows("SELECT m.txn_ref, m.business_date, m.amount, m.description FROM cash_movements m WHERE m.txn_ref IS NOT NULL AND m.business_date BETWEEN ? AND ? AND " . branch_scope('m.branch_id'), [$from, $to]) as $r) $add('Account entry', $r['txn_ref'], $r['business_date'], (int)$r['amount'], (string)$r['description']);
        $dups = [];
        foreach ($seen as $k => $list) if (count($list) > 1) foreach ($list as $x) $dups[] = $x + ['count' => count($list)];
        $missing = rows("SELECT e.business_date AS date, e.amount, e.method, e.expense_no AS detail FROM expenses e WHERE e.status = 'Paid' AND e.method <> 'Cash' AND (e.reference IS NULL OR e.reference = '') AND e.business_date BETWEEN ? AND ? AND " . branch_scope('e.branch_id'), [$from, $to]);
        foreach ($missing as &$m) $m = ['source' => 'Expense', 'reference' => '', 'date' => $m['date'], 'amount' => (int)$m['amount'], 'detail' => $m['method'] . ' · ' . $m['detail']];
        unset($m);
        return ['duplicates' => $dups, 'missing' => $missing];
    }
}
