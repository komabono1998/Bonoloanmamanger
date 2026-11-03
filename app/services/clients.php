<?php
/** Client record helpers: the four states, classification, totals, the combined transaction history and statement. */
final class Clients
{
    /** The states a client can be in. The stored coarse "status" (Active / Archived / Blacklisted) keeps every existing rule working. */
    public const STATES = ['Active' => 'Active', 'Inactive' => 'Inactive', 'Blacklisted' => 'Blacklisted', 'Closed' => 'Closed'];
    public const COARSE = ['Active' => 'Active', 'Inactive' => 'Archived', 'Blacklisted' => 'Blacklisted', 'Closed' => 'Archived'];
    public const KIN = ['Spouse', 'Parent', 'Child', 'Brother / sister', 'Other relative', 'Friend', 'Employer', 'Other'];
    public const MARITAL = ['Single', 'Married', 'Divorced', 'Widowed', 'Separated'];
    public const RESIDENCE = ['Owned', 'Rented', 'Family home', 'Employer housing', 'Other'];
    public const EMPLOYMENT = ['Employed (salaried)', 'Self-employed / business', 'Farmer', 'Casual / daily worker', 'Retired', 'Other'];
    public const DEFAULT_CATEGORIES = 'Individual,Salaried employee,Small business / trader,Farmer,Transport operator,Group member,Other';

    public static function state(array $c): string
    {
        return $c['client_status'] ?: ($c['status'] === 'Archived' ? 'Inactive' : $c['status']);
    }

    public static function categories(): array
    {
        $l = array_values(array_filter(array_map('trim', explode(',', (string)(setting('client_categories') ?: self::DEFAULT_CATEGORIES)))));
        return array_combine($l, $l);
    }

    public static function setState(int $id, string $state, string $reason): void
    {
        require_perm('client.manage');
        must(isset(self::STATES[$state]), 'Invalid status.');
        must(trim($reason) !== '', 'A reason is required.');
        $c = row('SELECT * FROM clients WHERE id = ?', [$id]);
        must((bool)$c, 'Client ID does not exist.');
        assert_active_branch((int)$c['branch_id']);
        if ($state !== 'Active') must(!val("SELECT COUNT(*) FROM loans WHERE client_id = ? AND status IN ('Active','Overdue','Approved','Submitted','Under Review')", [$id]), 'This client has open loans and cannot be made ' . strtolower($state) . '.');
        if ($state === 'Closed') must(!val("SELECT COUNT(*) FROM customer_credits WHERE client_id = ? AND status = 'Open' AND remaining > 0", [$id]), 'This client still has an unrefunded credit balance; settle it before closing the account.');
        update('clients', ['status' => self::COARSE[$state], 'client_status' => $state, 'updated_at' => now(), 'updated_by' => uid()], 'id = :id', ['id' => $id]);
        audit('Client status changed', 'Clients', 'client', $id, self::state($c), $state, $reason);
    }

    /** Credit classification worked out from the loan record: New, Good, Fair (past arrears, now clear), Watch (overdue now), Defaulter. */
    public static function classification(int $clientId): string
    {
        $loans = rows('SELECT status, overdue_since, collection_status, disbursed_at, closed_date FROM loans WHERE client_id = ? AND disbursed_at IS NOT NULL', [$clientId]);
        if (!$loans) return 'New';
        $asOf = reporting_date();
        $limit = max(1, setting_int('default_after_days'));
        $past = false;
        foreach ($loans as $l) {
            if ($l['status'] === 'Overdue') {
                $days = $l['overdue_since'] ? days_between($l['overdue_since'], $asOf) : 0;
                if ($days > $limit || $l['collection_status'] === 'Referred for Review') return 'Defaulter';
                $watch = true;
            } elseif ($l['overdue_since']) $past = true;
        }
        return !empty($watch) ? 'Watch' : ($past ? 'Fair' : 'Good');
    }

    /** Totals for the profile: borrowed (principal released), repaid (payments applied to the loans), outstanding. */
    public static function totals(int $clientId): array
    {
        $borrowed = (int)val('SELECT COALESCE(SUM(d.approved_principal),0) FROM disbursements d JOIN loans l ON l.id = d.loan_id WHERE l.client_id = ?', [$clientId]);
        $repaid = -(int)val("SELECT COALESCE(SUM(g.amount),0) FROM loan_ledger g JOIN loans l ON l.id = g.loan_id WHERE l.client_id = ? AND g.type IN ('payment','payment_reversal')", [$clientId]);
        $out = (int)val('SELECT COALESCE(SUM(g.amount),0) FROM loan_ledger g JOIN loans l ON l.id = g.loan_id WHERE l.client_id = ?', [$clientId]);
        return ['borrowed' => $borrowed, 'repaid' => $repaid, 'outstanding' => $out, 'loans' => (int)val('SELECT COUNT(*) FROM loans WHERE client_id = ? AND disbursed_at IS NOT NULL', [$clientId])];
    }

    /** Every ledger entry on every loan of the client, oldest first, with a running balance (what the client owes after the entry). */
    public static function transactions(int $clientId): array
    {
        $rows = rows('SELECT g.entry_date, g.id, l.loan_no, g.type, g.component, g.description, g.amount FROM loan_ledger g JOIN loans l ON l.id = g.loan_id WHERE l.client_id = ? ORDER BY g.entry_date, g.id', [$clientId]);
        $run = 0;
        foreach ($rows as &$r) {
            $r['amount'] = (int)$r['amount'];
            $run += $r['amount'];
            $r['debit'] = $r['amount'] > 0 ? $r['amount'] : null;
            $r['credit'] = $r['amount'] < 0 ? -$r['amount'] : null;
            $r['balance'] = $run;
        }
        unset($r);
        return $rows;
    }
}
