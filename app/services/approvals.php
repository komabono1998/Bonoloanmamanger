<?php
/**
 * Configurable approval limits and escalation (SRS v3 section 6).
 * Thresholds are set by the institution (COO / policy owner). The system ships with NONE: until a limit is configured
 * for a category, nothing is auto-escalated and administrators/COO see a warning. No monetary limit is invented here.
 */
final class Approvals
{
    public const CATEGORIES = [
        'loan' => 'Loan approval (approved principal)',
        'disbursement' => 'Disbursement authorization (gross principal)',
        'expense' => 'Expense approval',
        'waiver' => 'Penalty / interest / fee waiver',
        'reversal' => 'Payment reversal',
        'withdrawal' => 'Cash transfer or withdrawal between accounts',
        'eod_variance' => 'End-of-Day cash variance (total absolute)',
    ];

    // ------------------------------------------------------------------ the approval ladder
    // An organisation uses two levels (e.g. Branch Manager, then COO) or three (Branch Manager, Operations Manager, COO). The names are
    // its own; the keys below are what is stored with each request. Every role carries one approval level (or none).
    public const LEVEL_KEYS = ['Branch Manager', 'Operations Manager', 'COO'];

    /** The keys of the levels in use, lowest first. */
    public static function levels(): array { return (int)setting('approval_levels') >= 3 ? self::LEVEL_KEYS : ['Branch Manager', 'COO']; }

    public static function top(): string { $l = self::levels(); return end($l); }

    /** 1 = first level ... top; 0 = not an approver. An unknown or retired key counts as the top (the stricter reading). */
    public static function rankOf(?string $key): int
    {
        if ($key === null || $key === '') return 0;
        $i = array_search($key, self::levels(), true);
        return $i === false ? count(self::levels()) : $i + 1;
    }

    /** The name the organisation gives a level. */
    public static function name(string $key): string
    {
        $names = json_decode((string)setting('approval_level_names'), true);
        return is_array($names) && !empty($names[$key]) ? (string)$names[$key] : $key;
    }

    public static function isTop(?string $key): bool { return $key !== null && self::rankOf($key) >= count(self::levels()); }

    /** Limit of the first level: branch-specific, else the institution default (branch 0), else null (not configured). */
    public static function limit(string $category, int $branch): ?int
    {
        $v = val('SELECT max_amount FROM approval_limits WHERE category = ? AND branch_id = ?', [$category, $branch]);
        if ($v === null) $v = val('SELECT max_amount FROM approval_limits WHERE category = ? AND branch_id = 0', [$category]);
        return $v === null ? null : (int)$v;
    }

    /** Limit of a level above the first (null = no limit at that level). */
    public static function levelLimit(string $category, int $branch, int $rank): ?int
    {
        if ($rank <= 1) return self::limit($category, $branch);
        $row = row('SELECT max_amount FROM approval_level_limits WHERE category = ? AND branch_id = ? AND level = ?', [$category, $branch, $rank]);
        if (!$row) $row = row('SELECT max_amount FROM approval_level_limits WHERE category = ? AND branch_id = 0 AND level = ?', [$category, $rank]);
        return $row && $row['max_amount'] !== null ? (int)$row['max_amount'] : null;
    }

    /** The lowest level that may approve this amount. A level with no limit set may approve anything, so nothing is escalated until limits are configured. */
    public static function required(string $category, int $amount, int $branch): string
    {
        $levels = self::levels();
        foreach ($levels as $i => $key) {
            if ($i === count($levels) - 1) return $key;
            $limit = self::levelLimit($category, $branch, $i + 1);
            if ($limit === null || $amount <= $limit) return $key;
        }
        return self::top();
    }

    /** The approval level of the current (or given) user: the highest of their role's level and any individual authority grant. Null = not an approver. */
    public static function authority(?int $userId = null): ?string
    {
        $userId = $userId ?? uid();
        $p = user_permissions($userId);
        $rank = 0;
        if ($userId) { $lv = val('SELECT r.approval_level FROM users u JOIN roles r ON r.role = u.role WHERE u.id = ?', [$userId]); if ($lv !== null) $rank = (int)$lv; }
        if (in_array('authority.institution', $p, true)) $rank = max($rank, count(self::levels()));
        elseif (in_array('authority.branch', $p, true) && $rank < 1) $rank = 1;
        if ($rank < 1) return null;
        $levels = self::levels();
        return $levels[min($rank, count($levels)) - 1];
    }

    public static function covers(?string $have, string $need): bool
    {
        $h = self::rankOf($have);
        return $h > 0 && $h >= self::rankOf($need);
    }

    /** How many active people hold the top approval level (excluding the System Administrator, who holds every right). */
    public static function topCount(): int
    {
        return count(array_filter(self::approvers(0, self::top()), fn($u) => $u['role'] !== 'System Administrator'));
    }

    /** Active users who may approve at this level or above and work in the branch (or all branches). [id, full_name, email, role, level]. */
    public static function approvers(int $branch, ?string $atLeast = null): array
    {
        $min = max(1, self::rankOf($atLeast ?? self::levels()[0]));
        $out = [];
        foreach (rows("SELECT id, full_name, email, role FROM users WHERE status = 'active'") as $u) {
            $key = self::authority((int)$u['id']);
            if (self::rankOf($key) < $min) continue;
            if ($branch && !in_array('branch.all', user_permissions((int)$u['id']), true) && !val('SELECT COUNT(*) FROM user_branches WHERE user_id = ? AND branch_id = ?', [$u['id'], $branch])) continue;
            $out[] = $u + ['level' => $key];
        }
        return $out;
    }

    /** Throw unless the user's authority covers the amount. */
    public static function assert(string $category, int $amount, int $branch, string $what, ?int $userId = null): void
    {
        $need = self::required($category, $amount, $branch);
        $have = self::authority($userId);
        if (!self::covers($have, $need)) {
            if ($have === null) throw new AppError('You do not have approval authority for this action.');
            $rank = max(1, self::rankOf($have)); $lim = self::levelLimit($category, $branch, $rank); $next = self::levels()[min($rank, count(self::levels()) - 1)];
            throw new AppError("This $what of " . ugx($amount) . ' exceeds the ' . self::name(self::levels()[$rank - 1]) . ' limit' . ($lim !== null ? ' of ' . ugx($lim) : '') . '. It must be approved by the ' . self::name($need) . ' (escalated).');
        }
    }

    public static function setLimit(string $category, int $branch, ?int $max): void
    {
        must(can('limits.manage') || policy_bootstrap_open(), 'You do not have permission to perform this action.');
        must(isset(self::CATEGORIES[$category]), 'Unknown approval category.');
        must($max === null || $max >= 0, 'A limit cannot be negative.');
        if ($branch) assert_branch($branch);
        tx(function () use ($category, $branch, $max) {
            $old = row('SELECT max_amount FROM approval_limits WHERE category = ? AND branch_id = ?', [$category, $branch]);
            q('INSERT INTO approval_limits(category, branch_id, max_amount, updated_by, updated_at) VALUES (?,?,?,?,?)
               ON CONFLICT (category, branch_id) DO UPDATE SET max_amount = excluded.max_amount, updated_by = excluded.updated_by, updated_at = excluded.updated_at',
                [$category, $branch, $max, uid(), now()]);
            audit('Approval limit changed', 'Settings', 'approval_limit', $category . ($branch ? '@' . branch_name($branch) : ''), $old['max_amount'] ?? 'not set', $max === null ? 'not set' : $max);
        });
    }

    /** Set (or clear, with null) the limit of one level for one office (0 = everywhere). */
    public static function setLevelLimit(string $category, int $branch, int $rank, ?int $max): void
    {
        must(can('limits.manage') || policy_bootstrap_open(), 'You do not have permission to perform this action.');
        must(isset(self::CATEGORIES[$category]), 'Unknown approval category.');
        must($rank >= 1 && $rank < count(self::levels()), 'The top level has no limit.');
        must($max === null || $max >= 0, 'A limit cannot be negative.');
        if ($branch) assert_branch($branch);
        $cur = $rank === 1 ? val('SELECT max_amount FROM approval_limits WHERE category = ? AND branch_id = ?', [$category, $branch])
                           : val('SELECT max_amount FROM approval_level_limits WHERE category = ? AND branch_id = ? AND level = ?', [$category, $branch, $rank]);
        if (($cur === null ? null : (int)$cur) === $max) return;
        if ($max === null) {
            if ($rank === 1) q('DELETE FROM approval_limits WHERE category = ? AND branch_id = ?', [$category, $branch]);
            else q('DELETE FROM approval_level_limits WHERE category = ? AND branch_id = ? AND level = ?', [$category, $branch, $rank]);
            audit('Approval limit cleared', 'Settings', 'approval_limit', $category . '@' . ($branch ?: 'all') . '#L' . $rank, $cur, 'no limit');
        } elseif ($rank === 1) {
            self::setLimit($category, $branch, $max);
        } else {
            q('INSERT INTO approval_level_limits(category, branch_id, level, max_amount, updated_by, updated_at) VALUES (?,?,?,?,?,?)
               ON CONFLICT (category, branch_id, level) DO UPDATE SET max_amount = excluded.max_amount, updated_by = excluded.updated_by, updated_at = excluded.updated_at', [$category, $branch, $rank, $max, uid(), now()]);
            audit('Approval limit changed', 'Settings', 'approval_limit', $category . '@' . ($branch ?: 'all') . '#L' . $rank, $cur ?? 'no limit', $max);
        }
    }

    /** Categories with no institution-wide limit configured. */
    public static function unconfigured(): array
    {
        $out = [];
        foreach (self::CATEGORIES as $k => $label) if (val('SELECT COUNT(*) FROM approval_limits WHERE category = ? AND branch_id = 0 AND max_amount IS NOT NULL', [$k]) == 0) $out[$k] = $label;
        return $out;
    }

    /**
     * Everything waiting for the current user's decision, newest first.
     * @return list<array{type:string,ref:string,detail:string,branch:string,amount:int,age:string,url:array}>
     */
    public static function inbox(): array
    {
        $items = [];
        $have = self::authority();
        $b = fn(string $col) => branch_scope($col);
        if (can('loan.approve')) {
            foreach (rows("SELECT l.id, l.loan_no, l.amount_requested, l.branch_id, l.status, l.escalated_at, l.updated_at, c.full_name FROM loans l JOIN clients c ON c.id = l.client_id
                           WHERE l.status IN ('Submitted','Under Review') AND " . $b('l.branch_id') . ' ORDER BY l.id') as $l) {
                $need = self::required('loan', (int)$l['amount_requested'], (int)$l['branch_id']);
                $esc = $l['escalated_at'] || self::isTop($need);
                if (!self::covers($have, $l['escalated_at'] ? self::top() : $need)) continue;                 // escalated items go to the top level
                $items[] = ['type' => $esc ? 'Loan (escalated)' : 'Loan approval', 'ref' => $l['loan_no'], 'detail' => $l['full_name'] . ' · ' . $l['status'], 'branch' => branch_name((int)$l['branch_id']),
                    'amount' => (int)$l['amount_requested'], 'age' => (string)($l['updated_at'] ?? ''), 'url' => ['approvals', ['id' => $l['id']]]];
            }
        }
        if (can('payment.reverse')) {
            foreach (rows("SELECT a.*, r.receipt_no, u.full_name AS req FROM approval_requests a LEFT JOIN receipts r ON r.payment_id = a.ref_id JOIN users u ON u.id = a.requested_by
                           WHERE a.type = 'payment_reversal' AND a.status = 'Pending' AND " . $b('a.branch_id')) as $a) {
                if (!self::covers($have, (string)($a['required_authority'] ?: self::levels()[0]))) continue;
                $items[] = ['type' => 'Payment reversal', 'ref' => $a['receipt_no'] ?: '#' . $a['ref_id'], 'detail' => $a['req'] . ': ' . $a['reason'], 'branch' => branch_name((int)$a['branch_id']),
                    'amount' => (int)$a['amount'], 'age' => $a['requested_at'], 'url' => ['payments', ['tab' => 'requests']]];
            }
        }
        if (can('expense.approve')) {
            foreach (rows("SELECT e.*, c.name AS cat FROM expenses e JOIN expense_categories c ON c.id = e.category_id WHERE e.status = 'Pending' AND " . $b('e.branch_id')) as $e) {
                if (!self::covers($have, (string)($e['required_authority'] ?: self::levels()[0]))) continue;
                $items[] = ['type' => 'Expense', 'ref' => $e['expense_no'], 'detail' => $e['cat'] . ': ' . $e['description'], 'branch' => branch_name((int)$e['branch_id']), 'amount' => (int)$e['amount'],
                    'age' => $e['created_at'], 'url' => ['cashbook', ['tab' => 'expenses', 'status' => 'Pending']]];
            }
        }
        if (can('till.reconcile')) {
            foreach (rows("SELECT s.*, u.full_name AS cashier FROM cashier_sessions s JOIN users u ON u.id = s.cashier_id WHERE s.status = 'Submitted' AND s.cashier_id <> ? AND " . $b('s.branch_id'), [uid()]) as $s) {
                $items[] = ['type' => 'Till reconciliation', 'ref' => $s['session_no'], 'detail' => $s['cashier'] . ' · variance ' . ugx((int)$s['variance']), 'branch' => branch_name((int)$s['branch_id']),
                    'amount' => abs((int)$s['variance']), 'age' => (string)$s['closed_at'], 'url' => ['till', ['tab' => 'sessions', 'session' => $s['id']]]];
            }
        }
        if (can('eod.approve')) {
            foreach (rows("SELECT e.*, u.full_name AS sub FROM eod_records e LEFT JOIN users u ON u.id = e.submitted_by WHERE e.status IN ('Awaiting Manager Review','Escalated to COO') AND e.submitted_by <> ? AND " . $b('e.branch_id'), [uid()]) as $e) {
                if ($e['status'] === 'Escalated to COO' && !self::isTop($have)) continue;
                $items[] = ['type' => $e['status'] === 'Escalated to COO' ? 'EOD (escalated)' : 'End-of-Day', 'ref' => $e['business_date'], 'detail' => 'Prepared by ' . $e['sub'], 'branch' => branch_name((int)$e['branch_id']), 'amount' => 0,
                    'age' => (string)$e['submitted_at'], 'url' => ['eod', ['branch' => $e['branch_id']]]];
            }
            foreach (rows("SELECT q.*, u.full_name AS req FROM eod_reopen_requests q JOIN users u ON u.id = q.requested_by WHERE q.status = 'Pending' AND q.requested_by <> ? AND " . $b('q.branch_id'), [uid()]) as $q) {
                $items[] = ['type' => 'EOD reopen request', 'ref' => $q['business_date'], 'detail' => $q['req'] . ': ' . $q['reason'], 'branch' => branch_name((int)$q['branch_id']), 'amount' => 0,
                    'age' => $q['requested_at'], 'url' => ['eod', ['branch' => $q['branch_id']]]];
            }
        }
        if (can('backup.authorize')) {
            foreach (rows("SELECT a.*, u.full_name AS req FROM approval_requests a JOIN users u ON u.id = a.requested_by WHERE a.type = 'restore' AND a.status = 'Pending'") as $a) {
                $items[] = ['type' => 'System recovery (restore)', 'ref' => $a['reason'], 'detail' => 'Requested by ' . $a['req'], 'branch' => 'Institution', 'amount' => 0, 'age' => $a['requested_at'], 'url' => ['backup', []]];
            }
        }
        return $items;
    }
}
