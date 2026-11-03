<?php
/** Expense categories, budgets and their monitoring, and the daily / monthly / category / branch summaries. */
final class Expenses
{
    public const STANDARD_CATEGORIES = ['Transport', 'Fuel', 'Salaries', 'Rent', 'Utilities', 'Stationery', 'Communication', 'Office maintenance'];
    public const DOC_KINDS = ['expense_receipt' => 'Receipt or invoice', 'expense_support' => 'Other supporting document'];

    public static function seedCategories(): int
    {
        require_perm('settings.manage');
        $n = 0;
        foreach (self::STANDARD_CATEGORIES as $c) {
            if ((int)val('SELECT COUNT(*) FROM expense_categories WHERE LOWER(name) = LOWER(?)', [$c])) continue;
            insert('expense_categories', ['name' => $c, 'active' => 1]);
            $n++;
        }
        if ($n) audit('Standard expense categories added', 'Settings', 'expense_category', 'standard', null, $n . ' categories');
        return $n;
    }

    // ---------------------------------------------------------------- budgets
    public static function setBudget(int $branch, int $categoryId, string $month, int $amount): void
    {
        must(can_any('settings.manage|expense.approve'), 'You do not have permission to perform this action.');
        must($branch === 0 || in_array($branch, accessible_branch_ids(), true), 'You do not have access to that branch.');
        must((bool)val('SELECT COUNT(*) FROM expense_categories WHERE id = ?', [$categoryId]), 'Choose an expense category.');
        must($month === '*' || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1, 'Choose a month.');
        must($amount >= 0, 'The budget cannot be negative.');
        $old = row('SELECT * FROM expense_budgets WHERE branch_id = ? AND category_id = ? AND month = ?', [$branch, $categoryId, $month]);
        if ($old) update('expense_budgets', ['amount' => $amount, 'created_by' => uid(), 'created_at' => now()], 'id = :id', ['id' => $old['id']]);
        else insert('expense_budgets', ['branch_id' => $branch, 'category_id' => $categoryId, 'month' => $month, 'amount' => $amount, 'created_by' => uid(), 'created_at' => now()]);
        audit('Expense budget set', 'Expenses', 'expense_budget', $categoryId . ':' . $branch . ':' . $month, $old ? ugx($old['amount']) : null, ugx($amount));
    }

    /** The budget that applies to a branch's category in a month: the specific month first, then the standing monthly budget; the branch's own before the all-branches one. */
    public static function budgetFor(int $branch, int $categoryId, string $month): ?int
    {
        foreach ([[$branch, $month], [0, $month], [$branch, '*'], [0, '*']] as [$b, $m]) {
            $v = val('SELECT amount FROM expense_budgets WHERE branch_id = ? AND category_id = ? AND month = ?', [$b, $categoryId, $m]);
            if ($v !== null) return (int)$v;
        }
        return null;
    }

    /** Paid so far in the month, and what is committed (recorded but not yet paid). */
    public static function spent(int $branch, int $categoryId, string $month): array
    {
        $from = $month . '-01'; $to = date('Y-m-t', strtotime($from));
        $paid = (int)val("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE branch_id = ? AND category_id = ? AND status = 'Paid' AND paid_business_date BETWEEN ? AND ?", [$branch, $categoryId, $from, $to]);
        $open = (int)val("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE branch_id = ? AND category_id = ? AND status IN ('Pending','Approved') AND business_date BETWEEN ? AND ?", [$branch, $categoryId, $from, $to]);
        return ['paid' => $paid, 'committed' => $open];
    }

    /** Would this new expense take the category over its budget for the month? (No budget set means no limit.) */
    public static function wouldExceed(int $branch, int $categoryId, int $amount, string $date): bool
    {
        $month = substr($date, 0, 7);
        $b = self::budgetFor($branch, $categoryId, $month);
        if ($b === null) return false;
        $s = self::spent($branch, $categoryId, $month);
        return $s['paid'] + $s['committed'] + $amount > $b;
    }

    /** Budget against actual for every category over the accessible branches. */
    public static function monitor(string $month, ?array $only = null): array
    {
        $branches = $only ?? accessible_branch_ids();
        $cats = rows('SELECT id, name FROM expense_categories WHERE active = 1 ORDER BY name');
        $out = [];
        foreach ($cats as $c) {
            $budget = 0; $has = false; $paid = 0; $committed = 0;
            foreach ($branches as $b) {
                $bd = self::budgetFor((int)$b, (int)$c['id'], $month);
                if ($bd !== null) { $budget += $bd; $has = true; }
                $s = self::spent((int)$b, (int)$c['id'], $month);
                $paid += $s['paid']; $committed += $s['committed'];
            }
            $used = $paid + $committed;
            $out[] = ['category_id' => (int)$c['id'], 'category' => $c['name'], 'budget' => $has ? $budget : null, 'paid' => $paid, 'committed' => $committed, 'remaining' => $has ? $budget - $used : null,
                'pct' => $has && $budget > 0 ? (int)round($used / $budget * 100) : null,
                'state' => !$has ? 'No budget' : ($used > $budget ? 'Over budget' : ($budget > 0 && $used >= $budget * 0.8 ? 'Near the limit' : 'Within budget'))];
        }
        return $out;
    }

    // ---------------------------------------------------------------- summaries
    /** Paid expenses grouped by day, month, category or branch. */
    public static function summary(string $from, string $to, string $by, ?array $only = null): array
    {
        must(in_array($by, ['day', 'month', 'category', 'branch'], true), 'Choose how to group the expenses.');
        $bw = branch_scope('e.branch_id', $only);
        $key = ['day' => 'e.paid_business_date', 'month' => "substr(e.paid_business_date, 1, 7)", 'category' => 'c.name', 'branch' => 'b.name'][$by];
        return rows("SELECT $key AS grp, COUNT(*) AS n, COALESCE(SUM(e.amount),0) AS total, COALESCE(SUM(CASE WHEN e.method = 'Cash' THEN e.amount END),0) AS cash,
                     COALESCE(SUM(CASE WHEN e.method = 'Bank Transfer' THEN e.amount END),0) AS bank, COALESCE(SUM(CASE WHEN e.method = 'Mobile Money' THEN e.amount END),0) AS mobile
                     FROM expenses e JOIN expense_categories c ON c.id = e.category_id JOIN branches b ON b.id = e.branch_id
                     WHERE e.status = 'Paid' AND e.paid_business_date BETWEEN ? AND ? AND $bw GROUP BY $key ORDER BY " . ($by === 'category' || $by === 'branch' ? 'total DESC' : 'grp'), [$from, $to]);
    }
}
