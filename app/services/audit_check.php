<?php
/**
 * Accountability tools over the audit trail: the integrity check of the chained log, and the "transaction trace" that answers, for any
 * financial record, who created it, who approved it, who posted it, when, with which reference, and what changed afterwards.
 */
final class AuditCheck
{
    public const TYPES = ['payment' => 'Repayment', 'disbursement' => 'Disbursement', 'expense' => 'Expense', 'journal' => 'Ledger journal', 'transfer' => 'Cash transfer request', 'adjustment' => 'Loan adjustment'];

    private static array $names = [];
    public static function who($id): string
    {
        if (!$id) return '—';
        $id = (int)$id;
        return self::$names[$id] ??= (string)(val('SELECT full_name FROM users WHERE id = ?', [$id]) ?: 'User #' . $id);
    }

    /** Re-compute every fingerprint and check the chain. Entries from before the chain was introduced are counted, not judged. */
    public static function verify(): array
    {
        $seen = ['' => true]; $broken = []; $chained = 0; $legacy = 0; $first = null; $last = null; $prevId = null; $gaps = [];
        $st = db()->query('SELECT * FROM audit_logs ORDER BY id');
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            if ($prevId !== null && (int)$r['id'] !== $prevId + 1) $gaps[] = ($prevId + 1) . '–' . ((int)$r['id'] - 1);
            $prevId = (int)$r['id'];
            if ($r['row_hash'] === null || $r['row_hash'] === '') { $legacy++; continue; }
            $chained++;
            $first ??= (int)$r['id']; $last = (int)$r['id'];
            $row = [$r['branch_id'], $r['user_id'], $r['username'], $r['at'], $r['business_date'], $r['action'], $r['module'], $r['record_type'], $r['record_id'], $r['prev_value'], $r['new_value'], $r['reason'], $r['approval_ref'], $r['ip']];
            if (!hash_equals(audit_fingerprint((string)$r['prev_hash'], $row), (string)$r['row_hash'])) $broken[] = (int)$r['id'];
            elseif ((string)$r['prev_hash'] !== '' && !isset($seen[$r['prev_hash']])) $broken[] = (int)$r['id'];   // points at an entry that is not there
            $seen[$r['row_hash']] = true;
        }
        return ['entries' => $chained + $legacy, 'chained' => $chained, 'legacy' => $legacy, 'broken' => $broken, 'gaps' => $gaps, 'ok' => !$broken && !$gaps, 'first' => $first, 'last' => $last];
    }

    /** Look a reference up across the financial records the user may see. Returns [type, id, ref, what, amount, date]. */
    public static function find(string $q): array
    {
        $q = trim($q);
        if ($q === '') return [];
        $like = '%' . $q . '%'; $n = ctype_digit($q) ? (int)$q : -1; $out = [];
        $pb = branch_scope('p.branch_id');
        foreach (rows("SELECT p.id, p.amount, p.business_date, p.reference, p.status, r.receipt_no, l.loan_no FROM payments p LEFT JOIN receipts r ON r.payment_id = p.id LEFT JOIN loans l ON l.id = p.loan_id
                       WHERE $pb AND (r.receipt_no LIKE ? OR p.reference LIKE ? OR l.loan_no LIKE ? OR p.id = ?) ORDER BY p.id DESC LIMIT 25", [$like, $like, $like, $n]) as $r)
            $out[] = ['payment', (int)$r['id'], $r['receipt_no'] ?: 'Payment #' . $r['id'], 'Repayment on ' . $r['loan_no'] . ' · ' . $r['status'], (int)$r['amount'], $r['business_date']];
        foreach (rows("SELECT d.id, d.disb_no, d.net_amount, d.business_date, l.loan_no FROM disbursements d JOIN loans l ON l.id = d.loan_id WHERE " . branch_scope('d.branch_id') . " AND (d.disb_no LIKE ? OR d.reference LIKE ? OR l.loan_no LIKE ? OR d.id = ?) ORDER BY d.id DESC LIMIT 25", [$like, $like, $like, $n]) as $r)
            $out[] = ['disbursement', (int)$r['id'], $r['disb_no'], 'Disbursement of ' . $r['loan_no'], (int)$r['net_amount'], $r['business_date']];
        foreach (rows("SELECT e.id, e.expense_no, e.amount, e.business_date, e.status, e.description FROM expenses e WHERE " . branch_scope('e.branch_id') . " AND (e.expense_no LIKE ? OR e.reference LIKE ? OR e.payee LIKE ? OR e.id = ?) ORDER BY e.id DESC LIMIT 25", [$like, $like, $like, $n]) as $r)
            $out[] = ['expense', (int)$r['id'], $r['expense_no'], 'Expense · ' . $r['status'] . ' · ' . $r['description'], (int)$r['amount'], $r['business_date']];
        foreach (rows("SELECT j.id, j.journal_no, j.journal_date, j.memo, (SELECT COALESCE(SUM(debit),0) FROM gl_journal_lines x WHERE x.journal_id = j.id) AS amt FROM gl_journals j WHERE (j.branch_id IS NULL OR " . branch_scope('j.branch_id') . ") AND (j.journal_no LIKE ? OR j.memo LIKE ? OR j.id = ?) ORDER BY j.id DESC LIMIT 25", [$like, $like, $n]) as $r)
            $out[] = ['journal', (int)$r['id'], $r['journal_no'], 'Ledger journal · ' . ($r['memo'] ?? ''), (int)$r['amt'], $r['journal_date']];
        foreach (rows("SELECT t.id, t.amount, t.status, t.reference, t.requested_at FROM cash_transfer_requests t JOIN cash_accounts a ON a.id = t.from_account_id WHERE " . branch_scope('a.branch_id') . " AND (t.reference LIKE ? OR t.id = ?) ORDER BY t.id DESC LIMIT 25", [$like, $n]) as $r)
            $out[] = ['transfer', (int)$r['id'], $r['reference'] ?: 'Transfer #' . $r['id'], 'Cash transfer request · ' . $r['status'], (int)$r['amount'], substr($r['requested_at'], 0, 10)];
        return $out;
    }

    /** The full accountability record of one transaction, or null if it does not exist or is outside the user's branches. */
    public static function trace(string $type, int $id): ?array
    {
        $f = []; $people = []; $rel = []; $title = ''; $types = [$type];
        switch ($type) {
            case 'payment':
                $p = row('SELECT p.*, r.receipt_no, r.issued_by, r.issued_at, l.loan_no, c.full_name AS client FROM payments p LEFT JOIN receipts r ON r.payment_id = p.id JOIN loans l ON l.id = p.loan_id JOIN clients c ON c.id = p.client_id WHERE p.id = ?', [$id]);
                if (!$p || !in_array((int)$p['branch_id'], accessible_branch_ids(), true)) return null;
                $title = 'Repayment ' . ($p['receipt_no'] ?: '#' . $id);
                $f = ['Receipt' => $p['receipt_no'], 'Loan' => $p['loan_no'], 'Client' => $p['client'], 'Amount' => ugx((int)$p['amount']), 'Method' => $p['method'], 'Reference' => $p['reference'], 'Status' => $p['status'], 'Business date' => $p['business_date'], 'Recorded at' => $p['created_at']];
                $people = [['Created by', self::who($p['cashier_id']), $p['created_at']], ['Approved by', 'Not required for a receipt; a reversal needs approval (below)', null], ['Posted by', self::who($p['cashier_id']), $p['created_at']]];
                if ($p['status'] === 'Reversed') { $people[] = ['Reversed by', self::who($p['reversed_by']), $p['reversed_at']]; $f['Reversal reason'] = $p['reversal_reason']; $f['Reversal business date'] = $p['reversal_business_date']; }
                $rel = rows("SELECT * FROM approval_requests WHERE ref_type = 'payment' AND ref_id = ? ORDER BY id", [$id]);
                break;
            case 'disbursement':
                $d = row('SELECT d.*, l.loan_no, c.full_name AS client FROM disbursements d JOIN loans l ON l.id = d.loan_id JOIN clients c ON c.id = d.client_id WHERE d.id = ?', [$id]);
                if (!$d || !in_array((int)$d['branch_id'], accessible_branch_ids(), true)) return null;
                $title = 'Disbursement ' . $d['disb_no'];
                $f = ['Voucher' => $d['disb_no'], 'Loan' => $d['loan_no'], 'Client' => $d['client'], 'Approved principal' => ugx((int)$d['approved_principal']), 'Net paid out' => ugx((int)$d['net_amount']), 'Method' => $d['method'], 'Reference' => $d['reference'], 'Business date' => $d['business_date'], 'Recorded at' => $d['created_at']];
                $ap = row("SELECT * FROM loan_approvals WHERE loan_id = ? ORDER BY id DESC LIMIT 1", [$d['loan_id']]);
                $people = [['Created by', self::who($d['disbursed_by']), $d['created_at']], ['Loan approved by', $ap ? self::who($ap['approver_id'] ?? $ap['user_id'] ?? null) : '—', $ap['decided_at'] ?? $ap['created_at'] ?? null], ['Release authorized by', self::who($d['authorized_by']), $d['created_at']], ['Posted by', self::who($d['disbursed_by']), $d['created_at']]];
                break;
            case 'expense':
                $e = row('SELECT e.*, k.name AS category FROM expenses e JOIN expense_categories k ON k.id = e.category_id WHERE e.id = ?', [$id]);
                if (!$e || !in_array((int)$e['branch_id'], accessible_branch_ids(), true)) return null;
                $title = 'Expense ' . $e['expense_no'];
                $f = ['Expense no.' => $e['expense_no'], 'Category' => $e['category'], 'Description' => $e['description'], 'Payee' => $e['payee'], 'Amount' => ugx((int)$e['amount']), 'Method' => $e['method'], 'Reference' => $e['reference'], 'Status' => $e['status'], 'Business date' => $e['business_date'], 'Paid on' => $e['paid_business_date'], 'Reversal reason' => $e['reversal_reason'], 'Recorded at' => $e['created_at']];
                $people = [['Created by', self::who($e['entered_by']), $e['created_at']], ['Approved by', $e['approved_by'] ? self::who($e['approved_by']) : ($e['required_authority'] ? 'Awaiting / not recorded' : 'Not required (within limit)'), null], ['Posted (paid) by', in_array($e['status'], ['Paid', 'Reversed'], true) ? self::who($e['approved_by'] ?: $e['entered_by']) : '—', $e['paid_at']]];
                break;
            case 'journal':
                $j = row('SELECT * FROM gl_journals WHERE id = ?', [$id]);
                if (!$j || ($j['branch_id'] && !in_array((int)$j['branch_id'], accessible_branch_ids(), true))) return null;
                $title = 'Journal ' . $j['journal_no'];
                $t = row('SELECT COALESCE(SUM(debit),0) AS d, COALESCE(SUM(credit),0) AS c FROM gl_journal_lines WHERE journal_id = ?', [$id]);
                $f = ['Journal no.' => $j['journal_no'], 'Journal date' => $j['journal_date'], 'Source' => $j['source'], 'Source key' => $j['src_key'], 'Memo' => $j['memo'], 'Total debits' => ugx((int)$t['d']), 'Total credits' => ugx((int)$t['c']), 'Reverses journal' => $j['reverses_id'] ? '#' . $j['reverses_id'] : null, 'Recorded at' => $j['created_at']];
                $people = [['Created by', self::who($j['posted_by']), $j['created_at']], ['Posted by', self::who($j['posted_by']), $j['created_at']]];
                break;
            case 'transfer':
                $t = row('SELECT t.*, a.branch_id FROM cash_transfer_requests t JOIN cash_accounts a ON a.id = t.from_account_id WHERE t.id = ?', [$id]);
                if (!$t || !in_array((int)$t['branch_id'], accessible_branch_ids(), true)) return null;
                $title = 'Cash transfer request #' . $id;
                $f = ['Amount' => ugx((int)$t['amount']), 'Reason' => $t['reason'], 'Reference' => $t['reference'], 'Status' => $t['status'], 'Required authority' => $t['required_authority'], 'Decision note' => $t['decision_note']];
                $people = [['Requested by', self::who($t['requested_by']), $t['requested_at']], ['Approved / decided by', self::who($t['decided_by']), $t['decided_at']]];
                $types = ['cash_transfer_request', 'cash_transfer'];
                break;
            case 'adjustment':
                $a = row('SELECT a.*, l.loan_no, l.branch_id FROM loan_adjustments a JOIN loans l ON l.id = a.loan_id WHERE a.id = ?', [$id]);
                if (!$a || !in_array((int)$a['branch_id'], accessible_branch_ids(), true)) return null;
                $title = 'Loan adjustment #' . $id;
                $f = ['Loan' => $a['loan_no'], 'Type' => $a['type'], 'Component' => $a['component'], 'Amount' => ugx((int)$a['amount']), 'Reason' => $a['reason'], 'Business date' => $a['business_date']];
                $people = [['Created by', self::who($a['created_by']), $a['created_at']], ['Approved by', self::who($a['approved_by']), null]];
                $types = ['loan_adjustment', 'adjustment'];
                break;
            default: return null;
        }
        $in = implode(',', array_fill(0, count($types), '?'));
        $audit = rows("SELECT * FROM audit_logs WHERE record_type IN ($in) AND record_id = ? ORDER BY id", array_merge($types, [(string)$id]));
        return ['type' => $type, 'id' => $id, 'title' => $title, 'facts' => array_filter($f, fn($v) => $v !== null && $v !== ''), 'people' => $people, 'related' => $rel, 'audit' => $audit];
    }
}
