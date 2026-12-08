<?php
/**
 * SACCO provision. An organisation is either a microfinance institution or a SACCO (Settings -> Institution profile). A SACCO's clients are
 * called members, they hold savings and share capital, and what a member may borrow can be tied to what the member has put in.
 * Money follows the same controls as everything else: an open business day, a till for cash, an append-only history and double-entry posting.
 */
final class Sacco
{
    public const TYPES = ['microfinance' => 'Microfinance institution / money lender', 'sacco' => 'SACCO (members save, buy shares and borrow)'];
    public const ACCOUNTS = ['savings' => 'Savings', 'shares' => 'Shares'];
    public const METHODS = ['Cash', 'Mobile Money', 'Bank Transfer'];

    public static function enabled(): bool { return setting('institution_type') === 'sacco'; }

    /** Screen wording: a SACCO has members, not clients. Applied to labels only, never to stored data. */
    public static function wording(string $label): string
    {
        if (stripos($label, 'client') === false || !self::enabled()) return $label;
        return preg_replace_callback('/\b(client)(s?)\b/i', fn($m) => (ctype_upper($m[1]) ? 'MEMBER' : (ctype_upper($m[1][0]) ? 'Member' : 'member')) . $m[2], $label);
    }

    /**
     * The menu for this kind of institution. A microfinance institution has no savings screen. A SACCO has its own modules: Members,
     * Savings & Shares, Member Loans and Loan Repayments; each screen keeps its own permission, only the grouping and wording change.
     */
    public static function arrange(array $routes): array
    {
        if (!self::enabled()) { unset($routes['savings']); return $routes; }
        $routes['clients'][2] = 'Members';
        $routes['savings'][2] = 'Savings';
        unset($routes['assessment'], $routes['securities']);
        $out = [];
        foreach ($routes as $k => $r) {
            if ($k === 'savings') continue;
            if ($r[3] !== null) $r[3] = self::wording($r[3]);
            $out[$k] = $r;
            if ($k === 'clients') $out['savings'] = $routes['savings'];   // the menu lists it before the loans
        }
        return $out;
    }

    /**
     * Credit assessment and the collateral register are business-lender steps. A SACCO lends against the member's savings, shares and
     * guarantors, so it has neither screen and its applications go straight from submission to approval.
     */
    public static function appraises(): bool { return !self::enabled(); }

    /** The name a module group is shown under. */
    public static function groupLabel(string $group): string
    {
        return self::enabled() ? (['Savings' => 'Savings & Shares', 'Lending' => 'Member Loans', 'Collections' => 'Loan Repayments'][$group] ?? $group) : $group;
    }

    public static function balance(int $clientId, string $account): int
    {
        return (int)val('SELECT COALESCE(SUM(amount),0) FROM member_transactions WHERE client_id = ? AND account = ?', [$clientId, $account]);
    }

    /** Principal the member owes or has been promised (approved loans not yet paid out), optionally leaving one loan out. */
    public static function borrowed(int $clientId, int $exceptLoan = 0): int
    {
        $out = (int)val("SELECT COALESCE(SUM(b.principal_out),0) FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.client_id = ? AND l.id <> ? AND l.disbursed_at IS NOT NULL AND l.status <> 'Closed'", [$clientId, $exceptLoan]);
        $promised = (int)val("SELECT COALESCE(SUM(approved_principal),0) FROM loans WHERE client_id = ? AND id <> ? AND status = 'Approved' AND disbursed_at IS NULL", [$clientId, $exceptLoan]);
        return $out + $promised;
    }

    private static function multiplier(): float { return max(0.0, (float)setting('sacco_loan_multiplier')); }

    /** What the member's borrowing limit is counted from. */
    private static function base(int $clientId): int
    {
        return self::balance($clientId, 'savings') + (setting('sacco_loan_basis') === 'savings' ? 0 : self::balance($clientId, 'shares'));
    }

    /** The most the member may have borrowed in total, or null when no multiple is set. */
    public static function limit(int $clientId): ?int
    {
        $x = self::multiplier();
        return $x > 0 ? (int)floor(self::base($clientId) * $x) : null;
    }

    /** Refuse a loan that breaks the SACCO's lending rules. Does nothing for a microfinance institution. */
    public static function assertLoanAllowed(array $loan, int $principal): void
    {
        if (!self::enabled()) return;
        $cid = (int)$loan['client_id'];
        $minShares = setting_int('sacco_min_shares');
        if ($minShares > 0) must(self::balance($cid, 'shares') >= $minShares, 'The member needs at least ' . ugx($minShares) . ' in shares before borrowing. They hold ' . ugx(self::balance($cid, 'shares')) . '.');
        $months = setting_int('sacco_min_months');
        if ($months > 0) {
            $joined = substr((string)val('SELECT registered_at FROM clients WHERE id = ?', [$cid]), 0, 10);
            must($joined <= date('Y-m-d', strtotime("-$months months", strtotime(today()))), "A member can borrow after $months month(s) of membership. This member joined on " . fmt_date($joined) . '.');
        }
        $limit = self::limit($cid);
        if ($limit === null) return;
        $already = self::borrowed($cid, (int)$loan['id']);
        must($principal + $already <= $limit, 'This is above the member\'s limit. They may borrow up to ' . ugx($limit) . ' in total (' . rtrim(rtrim(number_format(self::multiplier(), 2), '0'), '.') . ' times their '
            . (setting('sacco_loan_basis') === 'savings' ? 'savings' : 'savings and shares') . ')' . ($already ? ' and already have ' . ugx($already) . ' in loans' : '') . ', so the most for this loan is ' . ugx(max(0, $limit - $already)) . '.');
    }

    /** Savings the member can take out now: the balance, less the minimum balance, less the savings that still secure their loans. */
    public static function withdrawable(int $clientId): int
    {
        $held = setting_int('sacco_min_balance');
        $x = self::multiplier();
        if (setting('sacco_lock_savings') !== '0' && $x > 0) {
            $need = (int)ceil(self::borrowed($clientId) / $x);
            if (setting('sacco_loan_basis') !== 'savings') $need = max(0, $need - self::balance($clientId, 'shares'));
            $held = max($held, $need);
        }
        return max(0, self::balance($clientId, 'savings') - $held);
    }

    public static function member(int $clientId): array
    {
        must(self::enabled(), 'Savings and shares are for SACCOs. Change the type of institution under Settings.');
        $c = row('SELECT * FROM clients WHERE id = ?', [$clientId]);
        must((bool)$c, 'That member does not exist.');
        assert_branch((int)$c['branch_id']);
        return $c;
    }

    /** Deposit, share purchase, withdrawal, share refund, or a balance brought forward from the old books. Returns the transaction id. */
    public static function post(int $clientId, string $account, string $type, int $amount, string $method, string $ref = '', string $note = '', string $token = ''): int
    {
        require_perm($type === 'opening' ? 'savings.reverse' : 'savings.post');   // balances brought forward move no money, so a supervisor enters them
        must(isset(self::ACCOUNTS[$account]), 'Choose savings or shares.');
        must(in_array($type, ['opening', 'deposit', 'withdrawal'], true), 'Choose the kind of transaction.');
        must($amount > 0, 'The amount must be greater than zero.');
        if ($type === 'opening') { $method = 'Brought forward'; must($note !== '', 'Say where the balance comes from (for example the old ledger page).'); }
        else {
            must(in_array($method, self::METHODS, true), 'Select how the money moved.');
            must($method === 'Cash' || $ref !== '', 'A transaction reference is required for non-cash transactions.');
        }
        return (int)tx(function () use ($clientId, $account, $type, $amount, $method, $ref, $note, $token) {
            $c = self::member($clientId);
            $br = (int)$c['branch_id'];
            assert_active_branch($br);
            must($type === 'withdrawal' || $c['status'] === 'Active', 'This member is not active.');
            $bd = posting_date($br);
            $token = $token !== '' ? $token : bin2hex(random_bytes(10));
            must(!val('SELECT COUNT(*) FROM member_transactions WHERE txn_token = ?', [$token]), 'This has already been posted (duplicate submission blocked).');
            if ($ref !== '' && $method !== 'Cash') must(!val('SELECT COUNT(*) FROM member_transactions WHERE method = ? AND reference = ?', [$method, $ref]), 'A transaction with this reference has already been recorded.');
            $session = null;
            if ($type !== 'opening') {
                if ($method === 'Cash') $session = Cash::requireOpenSession(); else $session = Cash::mySession();
            }
            if ($type === 'withdrawal') {
                if ($account === 'savings') {
                    $free = self::withdrawable($clientId);
                    must($amount <= $free, 'Only ' . ugx($free) . ' can be withdrawn. The rest is the minimum balance or secures the member\'s loans.');
                } else {
                    must(self::borrowed($clientId) === 0, 'Shares cannot be refunded while the member has a loan.');
                    must($amount <= self::balance($clientId, 'shares'), 'The member holds ' . ugx(self::balance($clientId, 'shares')) . ' in shares.');
                }
                if ($method === 'Cash') must(Cash::expected((int)$session['id']) >= $amount, 'Your till holds only ' . ugx(Cash::expected((int)$session['id'])) . '.');
            }
            $signed = $type === 'withdrawal' ? -$amount : $amount;
            $id = (int)insert('member_transactions', ['client_id' => $clientId, 'branch_id' => $br, 'account' => $account, 'type' => $type, 'amount' => $signed, 'method' => $method,
                'reference' => $ref !== '' ? $ref : null, 'note' => $note !== '' ? $note : null, 'business_date' => $bd, 'session_id' => $session['id'] ?? null, 'txn_token' => $token, 'user_id' => uid(), 'created_at' => now()]);
            $what = self::label($account, $type);
            if ($type !== 'opening') {
                Cash::record(['session' => $session['id'] ?? null, 'branch' => $br, 'bd' => $bd, 'direction' => $signed > 0 ? 1 : -1, 'amount' => $amount, 'category' => 'adjustment', 'method' => $method,
                    'ref_type' => 'member_txn', 'ref_id' => $id, 'reference' => $ref !== '' ? $ref : null, 'description' => $what . ': ' . $c['full_name'] . ' (' . $c['client_no'] . ')']);
            }
            audit($what, 'Savings', 'client', $clientId, null, ($signed > 0 ? '+' : '-') . ugx($amount), $note, '', null, null, $br);
            return $id;
        });
    }

    /** Undo a transaction with an opposite one. The person who entered it cannot reverse it. */
    public static function reverse(int $txnId, string $reason): int
    {
        require_perm('savings.reverse');
        must($reason !== '', 'A reason is required.');
        return (int)tx(function () use ($txnId, $reason) {
            $t = row('SELECT * FROM member_transactions WHERE id = ?', [$txnId]);
            must((bool)$t && $t['type'] !== 'reversal', 'That transaction cannot be reversed.');
            must(!val('SELECT COUNT(*) FROM member_transactions WHERE reverses_id = ?', [$txnId]), 'That transaction has already been reversed.');
            must((int)$t['user_id'] !== (int)uid(), 'Separation of duties: someone else must reverse a transaction you entered.');
            $c = self::member((int)$t['client_id']);
            $br = (int)$t['branch_id'];
            assert_active_branch($br);
            $bd = posting_date($br);
            $amount = (int)$t['amount'];
            if ($amount > 0) must(self::balance((int)$t['client_id'], $t['account']) >= $amount, 'The member has since used this money, so it cannot be reversed.');
            $session = null;
            if ($t['type'] !== 'opening' && $t['method'] === 'Cash') {
                $session = Cash::sessionForReversal($t['session_id'] ? (int)$t['session_id'] : null);
                if ($amount > 0) must(Cash::expected($session) >= $amount, 'The till does not hold enough cash to give this back.');
            }
            $id = (int)insert('member_transactions', ['client_id' => $t['client_id'], 'branch_id' => $br, 'account' => $t['account'], 'type' => 'reversal', 'amount' => -$amount, 'method' => $t['method'],
                'reference' => null, 'note' => $reason, 'business_date' => $bd, 'session_id' => $session, 'reverses_id' => $txnId, 'txn_token' => 'rev-' . $txnId, 'user_id' => uid(), 'created_at' => now()]);
            if ($t['type'] !== 'opening') {
                Cash::record(['session' => $session, 'branch' => $br, 'bd' => $bd, 'direction' => $amount > 0 ? -1 : 1, 'amount' => abs($amount), 'category' => 'reversal', 'method' => $t['method'],
                    'ref_type' => 'member_txn', 'ref_id' => $id, 'description' => 'Reversal of ' . strtolower(self::label($t['account'], $t['type'])) . ': ' . $c['full_name']]);
            }
            audit('Savings transaction reversed', 'Savings', 'client', (int)$t['client_id'], ugx($amount), ugx(0), $reason, '', null, null, $br);
            return $id;
        });
    }

    public static function label(string $account, string $type): string
    {
        return match (true) {
            $type === 'opening' => self::ACCOUNTS[$account] . ' brought forward',
            $type === 'reversal' => self::ACCOUNTS[$account] . ' reversal',
            $account === 'savings' => $type === 'deposit' ? 'Savings deposit' : 'Savings withdrawal',
            default => $type === 'deposit' ? 'Share purchase' : 'Share refund',
        };
    }
}
