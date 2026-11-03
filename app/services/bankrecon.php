<?php
/**
 * Bank and mobile-money reconciliation. A statement (CSV) is uploaded for a bank or mobile-money account and each line is matched to the
 * system's own record of that account (cash_movements). Lines that match nothing are shown for a decision: record, match by hand or ignore.
 */
final class BankRecon
{
    public static function accounts(): array
    {
        return rows("SELECT a.*, b.name AS branch_name FROM cash_accounts a JOIN branches b ON b.id = a.branch_id WHERE a.type IN ('bank','mobile') AND a.active = 1 AND " . branch_scope('a.branch_id', null) . ' ORDER BY b.name, a.name');
    }

    public static function account(int $id): array
    {
        $a = row('SELECT a.*, b.name AS branch_name FROM cash_accounts a JOIN branches b ON b.id = a.branch_id WHERE a.id = ?', [$id]);
        must((bool)$a && in_array($a['type'], ['bank', 'mobile'], true), 'Choose a bank or mobile-money account.');
        assert_branch((int)$a['branch_id']);
        return $a;
    }

    // ---------------------------------------------------------------- reading a statement file
    private static function date(string $s): ?string
    {
        $s = trim($s);
        if ($s === '') return null;
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'j/n/Y', 'j-n-Y', 'd M Y', 'j M Y', 'd-M-Y', 'd/m/y', 'Y/m/d', 'Y-m-d H:i:s', 'd/m/Y H:i:s', 'd/m/Y H:i'] as $f) {
            $d = DateTimeImmutable::createFromFormat('!' . $f, $s);
            $e = DateTimeImmutable::getLastErrors();
            if ($d && (!$e || ($e['warning_count'] === 0 && $e['error_count'] === 0))) return $d->format('Y-m-d');
        }
        return null;
    }

    private static function money(string $s): ?int
    {
        $s = trim($s);
        if ($s === '' || $s === '-') return null;
        $neg = str_contains($s, '(') || str_starts_with($s, '-');
        $n = preg_replace('/[^0-9.]/', '', $s);
        if ($n === '' || !is_numeric($n)) return null;
        $v = (int)round((float)$n);
        return $neg ? -$v : $v;
    }

    /**
     * Turn CSV rows into statement lines. Needs a header row naming a date column and either an amount column or credit and debit columns.
     * @return list<array{date:string,description:string,reference:string,amount:int}>
     */
    public static function parse(iterable $rows): array
    {
        $map = null; $out = []; $n = 0;
        foreach ($rows as $r) {
            $n++;
            $r = array_map(fn($x) => trim((string)preg_replace('/^\xEF\xBB\xBF/', '', (string)$x)), $r);
            if (!array_filter($r, fn($x) => $x !== '')) continue;
            if ($map === null) {
                $m = [];
                foreach ($r as $i => $h) {
                    $h = mb_strtolower($h);
                    if (!isset($m['date']) && preg_match('/date/', $h)) $m['date'] = $i;
                    elseif (!isset($m['credit']) && preg_match('/^(credit|deposit|money in|paid in|cr)\b|received/', $h)) $m['credit'] = $i;
                    elseif (!isset($m['debit']) && preg_match('/^(debit|withdraw|money out|paid out|dr)\b/', $h)) $m['debit'] = $i;
                    elseif (!isset($m['amount']) && preg_match('/amount/', $h)) $m['amount'] = $i;
                    elseif (!isset($m['reference']) && preg_match('/ref|transaction id|txn|receipt|cheque/', $h)) $m['reference'] = $i;
                    elseif (!isset($m['description']) && preg_match('/desc|detail|narrat|particular|memo|remark/', $h)) $m['description'] = $i;
                }
                must(isset($m['date']) && (isset($m['amount']) || isset($m['credit']) || isset($m['debit'])), 'The first row must name the columns: a date column and either Amount, or Credit and Debit.');
                $map = $m;
                continue;
            }
            $d = self::date($r[$map['date']] ?? '');
            if ($d === null) continue;   // opening/closing balance rows and totals carry no date
            if (isset($map['amount'])) $amt = self::money($r[$map['amount']] ?? '');
            else $amt = (self::money($r[$map['credit'] ?? -1] ?? '') ?? 0) - abs(self::money($r[$map['debit'] ?? -1] ?? '') ?? 0);
            if ($amt === null || $amt === 0) continue;
            $out[] = ['date' => $d, 'description' => mb_substr($r[$map['description'] ?? -1] ?? '', 0, 200), 'reference' => mb_substr($r[$map['reference'] ?? -1] ?? '', 0, 80), 'amount' => $amt];
        }
        must($map !== null, 'The file is empty.');
        must((bool)$out, 'No dated transactions were found in the file.');
        return $out;
    }

    public static function importStatement(int $accountId, array $lines, string $filename, ?int $closing): int
    {
        require_perm('till.reconcile');
        $acc = self::account($accountId);
        return tx(function () use ($acc, $lines, $filename, $closing) {
            $dates = array_column($lines, 'date');
            $sid = insert('bank_statements', ['account_id' => $acc['id'], 'filename' => mb_substr($filename, 0, 120), 'date_from' => min($dates), 'date_to' => max($dates),
                'closing_balance' => $closing, 'line_count' => count($lines), 'uploaded_by' => uid(), 'uploaded_at' => now()]);
            $new = 0;
            foreach ($lines as $l) {
                // a line already imported from an overlapping statement is not added twice
                if (val('SELECT COUNT(*) FROM bank_statement_lines WHERE account_id = ? AND line_date = ? AND amount = ? AND COALESCE(reference, \'\') = ? AND COALESCE(description, \'\') = ?', [$acc['id'], $l['date'], $l['amount'], $l['reference'], $l['description']])) continue;
                insert('bank_statement_lines', ['statement_id' => $sid, 'account_id' => $acc['id'], 'line_date' => $l['date'], 'description' => $l['description'] ?: null, 'reference' => $l['reference'] ?: null, 'amount' => $l['amount']]);
                $new++;
            }
            audit('Bank statement uploaded', 'Cash', 'bank_statement', $sid, null, $acc['name'] . ': ' . $new . ' new line(s) of ' . count($lines), $filename);
            return $sid;
        });
    }

    // ---------------------------------------------------------------- matching
    /** Book movements of the account that no statement line has been matched to. Signed amount: money in is positive. */
    public static function unmatchedBook(int $accountId, ?string $from = null): array
    {
        return rows('SELECT m.id, m.business_date, m.direction * m.amount AS amount, m.reference, m.description, m.category, m.method FROM cash_movements m
                     WHERE m.account_id = ? AND NOT EXISTS (SELECT 1 FROM bank_statement_lines s WHERE s.movement_id = m.id)' . ($from ? ' AND m.business_date >= ?' : '') . ' ORDER BY m.business_date, m.id', $from ? [$accountId, $from] : [$accountId]);
    }

    /** Match every unmatched line to a book movement of the same amount: the same reference first, then the nearest date within 5 days. */
    public static function autoMatch(int $accountId): int
    {
        require_perm('till.reconcile');
        self::account($accountId);
        $n = 0;
        tx(function () use ($accountId, &$n) {
            $book = self::unmatchedBook($accountId);
            foreach (rows("SELECT * FROM bank_statement_lines WHERE account_id = ? AND status = 'Unmatched' ORDER BY line_date, id", [$accountId]) as $l) {
                $best = null; $bestScore = null;
                foreach ($book as $i => $m) {
                    if ((int)$m['amount'] !== (int)$l['amount']) continue;
                    $gap = abs(days_between($l['line_date'], $m['business_date']));
                    $sameRef = $l['reference'] && $m['reference'] && strcasecmp(trim($l['reference']), trim($m['reference'])) === 0;
                    if (!$sameRef && $gap > 5) continue;
                    $score = ($sameRef ? 0 : 100) + $gap;
                    if ($bestScore === null || $score < $bestScore) { $best = $i; $bestScore = $score; }
                }
                if ($best === null) continue;
                update('bank_statement_lines', ['status' => 'Matched', 'movement_id' => $book[$best]['id'], 'match_kind' => 'Auto', 'resolved_by' => uid(), 'resolved_at' => now()], 'id = :id', ['id' => $l['id']]);
                unset($book[$best]);
                $n++;
            }
            audit('Bank statement auto-matched', 'Cash', 'cash_account', $accountId, null, $n . ' line(s) matched');
        });
        return $n;
    }

    public static function matchLine(int $lineId, int $movementId): void
    {
        require_perm('till.reconcile');
        $l = row('SELECT * FROM bank_statement_lines WHERE id = ?', [$lineId]);
        must((bool)$l, 'Statement line not found.');
        self::account((int)$l['account_id']);
        must($l['status'] === 'Unmatched', 'This line is already resolved.');
        $m = row('SELECT id, account_id, direction * amount AS amount FROM cash_movements WHERE id = ?', [$movementId]);
        must($m && (int)$m['account_id'] === (int)$l['account_id'], 'That entry belongs to another account.');
        must((int)$m['amount'] === (int)$l['amount'], 'The amounts differ: only entries of exactly the same amount can be matched.');
        must(!val('SELECT COUNT(*) FROM bank_statement_lines WHERE movement_id = ?', [$movementId]), 'That entry is already matched to another line.');
        update('bank_statement_lines', ['status' => 'Matched', 'movement_id' => $movementId, 'match_kind' => 'Manual', 'resolved_by' => uid(), 'resolved_at' => now()], 'id = :id', ['id' => $lineId]);
        audit('Bank line matched by hand', 'Cash', 'bank_statement_line', $lineId, null, ugx($l['amount']) . ' matched to entry ' . $movementId);
    }

    public static function ignoreLine(int $lineId, string $note): void
    {
        require_perm('till.reconcile');
        $l = row('SELECT * FROM bank_statement_lines WHERE id = ?', [$lineId]);
        must((bool)$l, 'Statement line not found.');
        self::account((int)$l['account_id']);
        must($l['status'] === 'Unmatched', 'This line is already resolved.');
        must(trim($note) !== '', 'Say why this line is set aside (for example "bank charge, to be posted").');
        update('bank_statement_lines', ['status' => 'Ignored', 'note' => trim($note), 'resolved_by' => uid(), 'resolved_at' => now()], 'id = :id', ['id' => $lineId]);
        audit('Bank line set aside', 'Cash', 'bank_statement_line', $lineId, null, ugx($l['amount']) . ' ' . trim($note));
    }

    public static function reopenLine(int $lineId): void
    {
        require_perm('till.reconcile');
        $l = row('SELECT * FROM bank_statement_lines WHERE id = ?', [$lineId]);
        must((bool)$l, 'Statement line not found.');
        self::account((int)$l['account_id']);
        update('bank_statement_lines', ['status' => 'Unmatched', 'movement_id' => null, 'match_kind' => null, 'note' => null, 'resolved_by' => null, 'resolved_at' => null], 'id = :id', ['id' => $lineId]);
        audit('Bank line re-opened', 'Cash', 'bank_statement_line', $lineId, $l['status'], 'Unmatched');
    }

    // ---------------------------------------------------------------- position and sign-off
    /** Where the account stands: the books, the statement, and what explains the difference. */
    public static function position(int $accountId): array
    {
        $book = Cash::accountBalance($accountId);
        $st = row('SELECT * FROM bank_statements WHERE account_id = ? AND closing_balance IS NOT NULL ORDER BY date_to DESC, id DESC LIMIT 1', [$accountId]);
        $uStmt = (int)val("SELECT COALESCE(SUM(amount),0) FROM bank_statement_lines WHERE account_id = ? AND status <> 'Matched'", [$accountId]);
        $nStmt = (int)val("SELECT COUNT(*) FROM bank_statement_lines WHERE account_id = ? AND status = 'Unmatched'", [$accountId]);
        $ub = self::unmatchedBook($accountId);
        $uBook = array_sum(array_map(fn($m) => (int)$m['amount'], $ub));
        $diff = $st ? (int)$st['closing_balance'] - $book : null;
        return ['book' => $book, 'statement' => $st, 'statement_balance' => $st ? (int)$st['closing_balance'] : null, 'diff' => $diff, 'unmatched_stmt_sum' => $uStmt, 'unmatched_stmt_n' => $nStmt,
            'unmatched_book_sum' => $uBook, 'unmatched_book_n' => count($ub),
            'unexplained' => $diff === null ? null : $diff - ($uStmt - $uBook),
            'last_signoff' => row('SELECT r.*, u.full_name FROM bank_reconciliations r JOIN users u ON u.id = r.signed_by WHERE r.account_id = ? ORDER BY r.id DESC LIMIT 1', [$accountId])];
    }

    public static function signOff(int $accountId, string $note): int
    {
        require_perm('till.reconcile');
        self::account($accountId);
        $p = self::position($accountId);
        must($p['statement'] !== null, 'Upload a statement with its closing balance first.');
        must($p['unmatched_stmt_n'] === 0, 'Every statement line must be matched or set aside with a reason before sign-off.');
        must($p['unexplained'] === 0, 'There is still a difference of ' . ugx(abs((int)$p['unexplained'])) . ' that the listed items do not explain.');
        $id = insert('bank_reconciliations', ['account_id' => $accountId, 'statement_id' => $p['statement']['id'], 'as_at' => $p['statement']['date_to'], 'statement_balance' => $p['statement_balance'], 'book_balance' => $p['book'],
            'unmatched_statement' => $p['unmatched_stmt_sum'], 'unmatched_book' => $p['unmatched_book_sum'], 'signed_by' => uid(), 'signed_at' => now(), 'note' => trim($note) ?: null]);
        audit('Bank reconciliation signed off', 'Cash', 'cash_account', $accountId, null, 'as at ' . $p['statement']['date_to'] . ', statement ' . ugx($p['statement_balance']) . ', books ' . ugx($p['book']), $note);
        return $id;
    }
}
