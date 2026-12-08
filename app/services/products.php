<?php
/** Loan products: named sets of lending terms and rules. A loan created under a product takes its rate, method, fees, penalty, requirements and eligibility rules. */
final class Products
{
    public const METHODS = ['flat' => 'Flat rate', 'reducing' => 'Reducing balance', 'amortized' => 'Amortized (equal instalments)', 'fixed' => 'Fixed interest amount'];
    public const METHOD_HELP = [
        'flat' => 'Interest on the original principal for the whole term (principal × rate × months). Same interest however much has been repaid.',
        'reducing' => 'Interest on the balance still owed. Equal principal each period, so every payment is smaller than the last.',
        'amortized' => 'Interest on the balance still owed, paid as equal instalments that cover principal and interest over the term.',
        'fixed' => 'A predefined interest amount for the loan, whatever its size or the rate.',
    ];
    public const FREQ = ['monthly' => 'Monthly', 'weekly' => 'Weekly', 'daily' => 'Daily'];
    public const PENALTY_MODES = ['policy' => 'Use the general penalty policy', 'custom' => 'Charge a penalty set for this product', 'none' => 'No late-payment penalty on this product'];
    public const PENALTY_BASIS = ['outstanding_principal' => 'Outstanding principal', 'original_principal' => 'Original principal', 'total_outstanding' => 'Total outstanding'];
    public const COLLATERAL = ['policy' => 'Follow the general policy', 'none' => 'No security taken', 'optional' => 'Security optional', 'required' => 'Security required'];

    /** Suggested starting products. They are created switched OFF so the institution sets and confirms its own rates before they are offered. */
    public const STANDARD = [
        'Business Loan' => ['interest_method' => 'amortized', 'rate_pct' => '3', 'min_amount' => 500000, 'max_amount' => 20000000, 'min_months' => 3, 'max_months' => 24, 'frequency' => 'monthly', 'min_guarantors' => 1, 'collateral_rule' => 'optional', 'min_client_months' => 3, 'description' => 'Working capital and stock for a trading or service business.'],
        'Salary Loan' => ['interest_method' => 'flat', 'rate_pct' => '5', 'min_amount' => 100000, 'max_amount' => 5000000, 'min_months' => 1, 'max_months' => 12, 'frequency' => 'monthly', 'min_guarantors' => 0, 'collateral_rule' => 'none', 'min_income' => 300000, 'insurance_pct' => '1', 'description' => 'For salaried employees, repaid from salary.'],
        'Emergency Loan' => ['interest_method' => 'fixed', 'rate_pct' => '0', 'fixed_interest' => 30000, 'min_amount' => 50000, 'max_amount' => 1000000, 'min_months' => 1, 'max_months' => 3, 'frequency' => 'monthly', 'min_guarantors' => 0, 'collateral_rule' => 'none', 'max_open_loans' => 1, 'description' => 'Small, quick loan with one stated interest amount.'],
        'Group Loan' => ['interest_method' => 'flat', 'rate_pct' => '4', 'min_amount' => 300000, 'max_amount' => 3000000, 'min_months' => 3, 'max_months' => 12, 'frequency' => 'weekly', 'min_guarantors' => 2, 'collateral_rule' => 'none', 'description' => 'For members of a savings or solidarity group, guaranteed by the group.'],
        'Agricultural Loan' => ['interest_method' => 'reducing', 'rate_pct' => '3', 'min_amount' => 500000, 'max_amount' => 10000000, 'min_months' => 4, 'max_months' => 12, 'frequency' => 'monthly', 'min_guarantors' => 1, 'collateral_rule' => 'optional', 'insurance_pct' => '1.5', 'description' => 'Seed, inputs and equipment for a farming season.'],
        'School Fees Loan' => ['interest_method' => 'flat', 'rate_pct' => '4', 'min_amount' => 200000, 'max_amount' => 5000000, 'min_months' => 2, 'max_months' => 6, 'frequency' => 'monthly', 'min_guarantors' => 1, 'collateral_rule' => 'none', 'description' => 'Tuition and school requirements, repaid over the term.'],
        'Asset Financing' => ['interest_method' => 'amortized', 'rate_pct' => '2.5', 'min_amount' => 1000000, 'max_amount' => 50000000, 'min_months' => 6, 'max_months' => 36, 'frequency' => 'monthly', 'min_guarantors' => 1, 'collateral_rule' => 'required', 'min_collateral_cover_pct' => 100, 'insurance_pct' => '1', 'description' => 'Equipment, vehicles and machinery, with the asset held as security.'],
    ];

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
        $fixed = parse_money($in['fixed_interest'] ?? '0', 'Fixed interest', true);
        if ($method === 'fixed') must($fixed > 0, 'Enter the fixed interest amount in UGX.');
        else must($rate > 0 && $rate <= 30000, 'The interest rate must be above 0% and at most 300% per month.');
        $min = parse_money($in['min_amount'] ?? '0', 'Minimum amount', true);
        $max = parse_money($in['max_amount'] ?? '0', 'Maximum amount', true);
        must($max === 0 || $max >= $min, 'The maximum amount cannot be below the minimum.');
        $minM = max(1, (int)($in['min_months'] ?? 1));
        $maxM = max($minM, (int)($in['max_months'] ?? 12));
        must($maxM <= 60, 'The longest period is 60 months.');
        $pmode = $in['penalty_mode'] ?? 'policy';
        must(isset(self::PENALTY_MODES[$pmode]), 'Choose how late payments are handled.');
        $pbasis = $in['penalty_basis'] ?? 'outstanding_principal';
        must(isset(self::PENALTY_BASIS[$pbasis]), 'Choose what the penalty is charged on.');
        $prate = pct_to_bp($in['penalty_rate_pct'] ?? '0');
        if ($pmode === 'custom') must($prate > 0 && $prate <= 1000, 'The daily penalty rate must be above 0% and at most 10% a day.');
        $coll = $in['collateral_rule'] ?? 'policy';
        must(isset(self::COLLATERAL[$coll]), 'Choose the security requirement.');
        $cover = max(0, (int)($in['min_collateral_cover_pct'] ?? 0));
        must($cover <= 500, 'Security cover above 500% is not sensible.');
        $minAge = max(0, (int)($in['min_age'] ?? 0)); $maxAge = max(0, (int)($in['max_age'] ?? 0));
        must($maxAge === 0 || $maxAge >= $minAge, 'The maximum age cannot be below the minimum age.');
        $guar = trim((string)($in['min_guarantors'] ?? ''));
        $data = ['name' => $name, 'description' => trim($in['description'] ?? '') ?: null, 'interest_method' => $method, 'rate_bp' => $method === 'fixed' ? max(0, $rate) : $rate, 'fixed_interest' => $method === 'fixed' ? $fixed : 0,
            'min_amount' => $min, 'max_amount' => $max, 'min_months' => $minM, 'max_months' => $maxM, 'frequency' => $freq, 'processing_fee_bp' => pct_to_bp($in['processing_pct'] ?? '0'),
            'application_fee' => parse_money($in['application_fee'] ?? '0', 'Application fee', true), 'inspection_fee' => parse_money($in['inspection_fee'] ?? '0', 'Inspection fee', true),
            'insurance_fee_bp' => pct_to_bp($in['insurance_pct'] ?? '0'),
            'penalty_mode' => $pmode, 'penalty_rate_bp' => $pmode === 'custom' ? $prate : 0, 'penalty_basis' => $pbasis, 'penalty_grace_days' => max(0, (int)($in['penalty_grace_days'] ?? 0)), 'penalty_cap_bp' => pct_to_bp($in['penalty_cap_pct'] ?? '0'),
            'min_guarantors' => $guar === '' ? null : max(0, (int)$guar), 'collateral_rule' => $coll, 'min_collateral_cover_pct' => $coll === 'none' ? 0 : $cover,
            'min_age' => $minAge, 'max_age' => $maxAge, 'min_income' => parse_money($in['min_income'] ?? '0', 'Minimum income', true), 'max_open_loans' => max(0, (int)($in['max_open_loans'] ?? 0)),
            'min_client_months' => max(0, (int)($in['min_client_months'] ?? 0)), 'block_overdue' => empty($in['block_overdue']) ? 0 : 1,
            'active' => empty($in['active']) ? 0 : 1];
        return tx(function () use ($id, $data) {
            if ($id) {
                $old = self::get($id);
                must((bool)$old, 'Product not found.');
                update('loan_products', $data + ['updated_at' => now()], 'id = :id', ['id' => $id]);
                $diff = [];
                foreach ($data as $k => $v) if ((string)$old[$k] !== (string)$v) $diff[$k] = [$old[$k], $v];
                audit('Loan product updated', 'Administration', 'loan_product', $id, array_map(fn($x) => $x[0], $diff), array_map(fn($x) => $x[1], $diff));
                return $id;
            }
            $newId = insert('loan_products', $data + ['created_at' => now()]);
            audit('Loan product created', 'Administration', 'loan_product', $newId, null, $data['name'] . ' @' . bp_to_pct($data['rate_bp']) . '% ' . $data['interest_method']);
            return $newId;
        });
    }

    /** The suggested products for this kind of institution: a SACCO is not offered business-lender products. */
    public static function standard(): array
    {
        return Sacco::appraises() ? self::STANDARD : array_diff_key(self::STANDARD, ['Business Loan' => 1, 'Asset Financing' => 1]);
    }

    /** Create the suggested standard products that do not exist yet (switched off, for the institution to review). Returns how many were created. */
    public static function seedStandard(): int
    {
        require_perm('settings.manage');
        $n = 0;
        foreach (self::standard() as $name => $d) {
            if ((int)val('SELECT COUNT(*) FROM loan_products WHERE LOWER(name) = LOWER(?)', [$name])) continue;
            self::save($d + ['name' => $name, 'processing_pct' => setting('processing_fee_pct'), 'application_fee' => setting_int('application_fee'), 'inspection_fee' => setting_int('inspection_fee_default'), 'active' => 0], null);
            $n++;
        }
        return $n;
    }

    /** Rejects an application that falls outside the product's amount or period range. */
    public static function check(array $p, int $amount, int $months): void
    {
        must($amount >= (int)$p['min_amount'], 'The minimum amount for ' . $p['name'] . ' is ' . ugx($p['min_amount']) . '.');
        must((int)$p['max_amount'] === 0 || $amount <= (int)$p['max_amount'], 'The maximum amount for ' . $p['name'] . ' is ' . ugx($p['max_amount']) . '.');
        must($months >= (int)$p['min_months'] && $months <= (int)$p['max_months'], $p['name'] . ' allows ' . $p['min_months'] . ' to ' . $p['max_months'] . ' month(s).');
    }

    /** Why this client does not qualify for the product (empty list = eligible). */
    public static function eligibility(array $p, array $client, ?int $exceptLoanId = null): array
    {
        $why = [];
        $today = reporting_date((int)$client['branch_id']);
        if ((int)$p['min_age'] > 0 || (int)$p['max_age'] > 0) {
            if (empty($client['dob'])) $why[] = 'the client\'s date of birth is not recorded (needed for the age rule)';
            else {
                $age = (int)(new DateTimeImmutable($client['dob']))->diff(new DateTimeImmutable($today))->y;
                if ((int)$p['min_age'] > 0 && $age < (int)$p['min_age']) $why[] = 'the client is ' . $age . ' and the minimum age is ' . $p['min_age'];
                if ((int)$p['max_age'] > 0 && $age > (int)$p['max_age']) $why[] = 'the client is ' . $age . ' and the maximum age is ' . $p['max_age'];
            }
        }
        if ((int)$p['min_income'] > 0 && (int)$client['monthly_income'] < (int)$p['min_income']) $why[] = 'monthly income is below the minimum of ' . ugx($p['min_income']);
        if ((int)$p['min_client_months'] > 0 && !empty($client['registered_at']) && Calc::addMonths(substr($client['registered_at'], 0, 10), (int)$p['min_client_months']) > $today) $why[] = 'the client must have been registered for at least ' . $p['min_client_months'] . ' month(s)';
        $ex = $exceptLoanId ? ' AND id <> ' . (int)$exceptLoanId : '';
        if ((int)$p['max_open_loans'] > 0 && (int)val("SELECT COUNT(*) FROM loans WHERE client_id = ? AND status IN ('Active','Overdue','Approved','Disbursed')" . $ex, [$client['id']]) >= (int)$p['max_open_loans']) $why[] = 'the client already has the maximum of ' . $p['max_open_loans'] . ' open loan(s) for this product';
        if ((int)$p['block_overdue'] === 1 && (int)val("SELECT COUNT(*) FROM loans WHERE client_id = ? AND status = 'Overdue'" . $ex, [$client['id']]) > 0) $why[] = 'the client has an overdue loan';
        return $why;
    }

    /** The penalty terms a loan under this product carries (null = use the general policy). */
    public static function penaltyTerms(?array $p): ?array
    {
        if (!$p || $p['penalty_mode'] === 'policy') return null;
        if ($p['penalty_mode'] === 'none') return ['enabled' => false, 'rate_bp' => 0, 'basis' => 'outstanding_principal', 'compound' => false, 'cap_bp' => 0, 'grace_days' => 0];
        return ['enabled' => true, 'rate_bp' => (int)$p['penalty_rate_bp'], 'basis' => $p['penalty_basis'], 'compound' => false, 'cap_bp' => (int)$p['penalty_cap_bp'], 'grace_days' => (int)$p['penalty_grace_days']];
    }

    /** The same loan worked out under every interest method, so the difference is plain to see. */
    public static function compare(int $amount, int $rateBp, int $months, string $frequency, int $fixedInterest): array
    {
        $n = Calc::periods($months, $frequency);
        $out = [];
        foreach (array_keys(self::METHODS) as $m) {
            if (in_array($m, ['reducing', 'amortized'], true)) {
                $rows = Calc::reducing($amount, $rateBp, $months, $frequency, $m);
                $int = array_sum(array_column($rows, 'interest'));
                $first = $rows[0]['total']; $last = $rows[count($rows) - 1]['total'];
            } else {
                $int = $m === 'fixed' ? $fixedInterest : Calc::pct($amount, $rateBp) * $months;
                $first = $last = intdiv($amount + $int, $n);
            }
            $out[] = ['method' => self::METHODS[$m], 'interest' => $int, 'total' => $amount + $int, 'first' => $first, 'last' => $last, 'n' => $n, 'how' => self::METHOD_HELP[$m]];
        }
        return $out;
    }
}
