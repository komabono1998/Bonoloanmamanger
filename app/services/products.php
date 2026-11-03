<?php
/** Loan products: named sets of lending terms. A loan created under a product takes its rate, method, fees and limits. */
final class Products
{
    public const METHODS = ['flat' => 'Flat rate', 'reducing' => 'Reducing balance'];
    public const FREQ = ['monthly' => 'Monthly', 'weekly' => 'Weekly', 'daily' => 'Daily'];

    public static function all(bool $activeOnly = false): array
    {
        return rows('SELECT * FROM loan_products' . ($activeOnly ? ' WHERE active = 1' : '') . ' ORDER BY name');
    }

    public static function get(?int $id): ?array
    {
        return $id ? (row('SELECT * FROM loan_products WHERE id = ?', [$id]) ?: null) : null;
    }

    public static function options(): array
    {
        $o = [];
        foreach (self::all(true) as $p) $o[$p['id']] = $p['name'];
        return $o;
    }

    public static function save(array $in, ?int $id = null): int
    {
        require_perm('settings.manage');
        $name = clean($in['name'] ?? '');
        must($name !== '', 'A product name is required.');
        must((int)val('SELECT COUNT(*) FROM loan_products WHERE LOWER(name) = LOWER(?) AND id <> ?', [$name, (int)$id]) === 0, 'A product with this name already exists.');
        $method = $in['interest_method'] ?? 'flat';
        must(isset(self::METHODS[$method]), 'Choose an interest method.');
        $freq = $in['frequency'] ?? 'monthly';
        must(isset(self::FREQ[$freq]), 'Choose a repayment frequency.');
        $rate = pct_to_bp($in['rate_pct'] ?? '');
        must($rate > 0 && $rate <= 30000, 'The interest rate must be above 0% and at most 300% per month.');
        $min = parse_money($in['min_amount'] ?? '0', 'Minimum amount', true);
        $max = parse_money($in['max_amount'] ?? '0', 'Maximum amount', true);
        must($max === 0 || $max >= $min, 'The maximum amount cannot be below the minimum.');
        $minM = max(1, (int)($in['min_months'] ?? 1));
        $maxM = max($minM, (int)($in['max_months'] ?? 12));
        must($maxM <= 60, 'The longest period is 60 months.');
        $data = ['name' => $name, 'description' => trim($in['description'] ?? '') ?: null, 'interest_method' => $method, 'rate_bp' => $rate, 'min_amount' => $min, 'max_amount' => $max,
            'min_months' => $minM, 'max_months' => $maxM, 'frequency' => $freq, 'processing_fee_bp' => pct_to_bp($in['processing_pct'] ?? '0'),
            'application_fee' => parse_money($in['application_fee'] ?? '0', 'Application fee', true), 'inspection_fee' => parse_money($in['inspection_fee'] ?? '0', 'Inspection fee', true),
            'active' => empty($in['active']) ? 0 : 1];
        return tx(function () use ($id, $data) {
            if ($id) {
                $old = self::get($id);
                must((bool)$old, 'Product not found.');
                update('loan_products', $data + ['updated_at' => now()], 'id = :id', ['id' => $id]);
                audit('Loan product updated', 'Administration', 'loan_product', $id, $old['name'] . ' @' . bp_to_pct((int)$old['rate_bp']) . '%', $data['name'] . ' @' . bp_to_pct($data['rate_bp']) . '%');
                return $id;
            }
            $newId = insert('loan_products', $data + ['created_at' => now()]);
            audit('Loan product created', 'Administration', 'loan_product', $newId, null, $data['name'] . ' @' . bp_to_pct($data['rate_bp']) . '% ' . $data['interest_method']);
            return $newId;
        });
    }

    /** Rejects an application that falls outside the product's amount or period range. */
    public static function check(array $p, int $amount, int $months): void
    {
        must($amount >= (int)$p['min_amount'], 'The minimum amount for ' . $p['name'] . ' is ' . ugx($p['min_amount']) . '.');
        must((int)$p['max_amount'] === 0 || $amount <= (int)$p['max_amount'], 'The maximum amount for ' . $p['name'] . ' is ' . ugx($p['max_amount']) . '.');
        must($months >= (int)$p['min_months'] && $months <= (int)$p['max_months'], $p['name'] . ' allows ' . $p['min_months'] . ' to ' . $p['max_months'] . ' month(s).');
    }
}
