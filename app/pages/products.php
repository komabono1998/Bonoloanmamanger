<?php
/** Loan products: configure the named lending products an application can be created under. */
$title = 'Loan Products';
require_perm('settings.manage');
$editId = (int)get('id');

if (get('a') === 'save') post_action(function () use ($editId) {
    Products::save($_POST, $editId ?: null);
    return ['Loan product saved.', url('products')];
}, url('products', $editId ? ['id' => $editId] : ['a' => 'new']));
if (get('a') === 'seed') post_action(function () {
    $n = Products::seedStandard();
    return [$n ? $n . ' standard product(s) created, switched OFF. Review the rates and rules, then switch each one on.' : 'All the standard products already exist.', url('products')];
});

$form = get('a') === 'new' || $editId;
$p = $editId ? Products::get($editId) : null;
page_head('Loan Products', $form ? btn('All products', url('products')) : btn('New product', url('products', ['a' => 'new']), 'primary'),
    'Named sets of lending terms and rules: interest method, rate, limits, fees, penalties, requirements and who is eligible. An application is created under a product and takes its terms.');

if ($form) {
    $v = fn(string $k, $d = '') => $p[$k] ?? $d;
    echo '<div class="card"><h2>' . ($p ? 'Edit ' . e($p['name']) : 'New loan product') . '</h2>';
    form_open(url('products', ['a' => 'save'] + ($editId ? ['id' => $editId] : [])));
    field('name', 'Product name', ['value' => $v('name'), 'required' => true, 'span' => 2]);
    field('active', 'Available for new applications', ['type' => 'checkbox', 'value' => $p ? $p['active'] : 1]);
    echo '<span></span>';
    echo '<h3 class="full">Interest</h3>';
    field('interest_method', 'Interest method', ['type' => 'select', 'options' => Products::METHODS, 'value' => $v('interest_method', 'flat'), 'span' => 2]);
    field('rate_pct', 'Interest rate (% per month)', ['value' => $p ? bp_to_pct((int)$p['rate_bp']) : '', 'help' => 'Not used by the fixed-amount method.']);
    field('fixed_interest', 'Fixed interest amount (UGX)', ['type' => 'money', 'value' => $v('fixed_interest', 0), 'help' => 'Only for the fixed-amount method: the interest on every loan of this product.']);
    echo '<div class="full muted" style="font-size:.85rem"><ul style="margin:.2rem 0 .6rem 1.1rem">';
    foreach (Products::METHODS as $mk => $ml) echo '<li><b>' . e($ml) . ':</b> ' . e(Products::METHOD_HELP[$mk]) . '</li>';
    echo '</ul></div>';
    echo '<h3 class="full">Amount, period and repayment</h3>';
    field('min_amount', 'Minimum amount (UGX)', ['type' => 'money', 'value' => $v('min_amount', 0)]);
    field('max_amount', 'Maximum amount (UGX, 0 = no limit)', ['type' => 'money', 'value' => $v('max_amount', 0)]);
    field('min_months', 'Shortest period (months)', ['type' => 'number', 'value' => $v('min_months', 1), 'attrs' => 'min="1" max="60"']);
    field('max_months', 'Longest period (months)', ['type' => 'number', 'value' => $v('max_months', 12), 'attrs' => 'min="1" max="60"']);
    field('frequency', 'Repayment frequency', ['type' => 'select', 'options' => Products::FREQ, 'value' => $v('frequency', 'monthly')]);
    echo '<h3 class="full">Fees</h3>';
    field('processing_pct', 'Processing fee (%)', ['value' => $p ? bp_to_pct((int)$p['processing_fee_bp']) : setting('processing_fee_pct')]);
    field('application_fee', 'Application fee (UGX)', ['type' => 'money', 'value' => $v('application_fee', setting_int('application_fee'))]);
    field('inspection_fee', 'Inspection fee (UGX)', ['type' => 'money', 'value' => $v('inspection_fee', setting_int('inspection_fee_default'))]);
    field('insurance_pct', 'Insurance fee (% of the loan, 0 if none)', ['value' => $p ? bp_to_pct((int)$p['insurance_fee_bp']) : '0']);
    echo '<h3 class="full">Late payment</h3>';
    field('penalty_mode', 'Penalty', ['type' => 'select', 'options' => Products::PENALTY_MODES, 'value' => $v('penalty_mode', 'policy'), 'span' => 2]);
    field('penalty_rate_pct', 'Penalty rate (% per day)', ['value' => $p && $p['penalty_rate_bp'] ? bp_to_pct((int)$p['penalty_rate_bp']) : '', 'help' => 'Used when the product sets its own penalty.']);
    field('penalty_basis', 'Charged on', ['type' => 'select', 'options' => Products::PENALTY_BASIS, 'value' => $v('penalty_basis', 'outstanding_principal')]);
    field('penalty_grace_days', 'Grace period (days after the due date before a penalty starts)', ['type' => 'number', 'value' => $v('penalty_grace_days', 0), 'attrs' => 'min="0" max="60"', 'span' => 2]);
    field('penalty_cap_pct', 'Penalty cap (% of the loan, 0 = none)', ['value' => $p && $p['penalty_cap_bp'] ? bp_to_pct((int)$p['penalty_cap_bp']) : '0']);
    echo '<h3 class="full">Guarantors and security</h3>';
    field('min_guarantors', 'Guarantors required', ['type' => 'number', 'value' => $p && $p['min_guarantors'] !== null ? $p['min_guarantors'] : '', 'attrs' => 'min="0" max="10" placeholder="general policy"', 'help' => 'Blank follows the general policy; 0 means none are needed.']);
    if (Sacco::appraises()) field('collateral_rule', 'Security (collateral)', ['type' => 'select', 'options' => Products::COLLATERAL, 'value' => $v('collateral_rule', 'policy'), 'span' => 2]);
    if (Sacco::appraises()) field('min_collateral_cover_pct', 'Security must be worth at least (% of the loan)', ['type' => 'number', 'value' => $v('min_collateral_cover_pct', 0), 'attrs' => 'min="0" max="500"', 'help' => '0 = no minimum value. Checked against the security accepted for the loan.']);
    echo '<h3 class="full">Who is eligible</h3>';
    field('min_age', 'Minimum age (0 = none)', ['type' => 'number', 'value' => $v('min_age', 0), 'attrs' => 'min="0" max="100"']);
    field('max_age', 'Maximum age (0 = none)', ['type' => 'number', 'value' => $v('max_age', 0), 'attrs' => 'min="0" max="120"']);
    field('min_income', 'Minimum monthly income (UGX)', ['type' => 'money', 'value' => $v('min_income', 0)]);
    field('min_client_months', 'Registered at least (months)', ['type' => 'number', 'value' => $v('min_client_months', 0), 'attrs' => 'min="0" max="120"']);
    field('max_open_loans', 'Open loans allowed at once (0 = no limit)', ['type' => 'number', 'value' => $v('max_open_loans', 0), 'attrs' => 'min="0" max="20"']);
    field('block_overdue', 'Refuse clients who have an overdue loan', ['type' => 'checkbox', 'value' => $p ? $p['block_overdue'] : 1, 'span' => 2]);
    field('description', 'Description', ['type' => 'textarea', 'value' => $v('description'), 'span' => 4]);
    echo '<div class="form-actions">'; submit_btn('Save product'); echo '</div>';
    form_close();
    echo '</div>';
    return;
}

$rows = Products::all();
foreach ($rows as &$r) $r['loans'] = (int)val('SELECT COUNT(*) FROM loans WHERE product_id = ?', [$r['id']]);
unset($r);
echo '<div class="card">';
data_table(['name' => 'Product', 'interest_method' => ['Method', fn($r) => e(Products::METHODS[$r['interest_method']] ?? $r['interest_method'])],
    'rate_bp' => ['Rate / month', fn($r) => $r['interest_method'] === 'fixed' ? e(ugx($r['fixed_interest'])) . ' fixed' : e(bp_to_pct((int)$r['rate_bp'])) . '%'],
    'amounts' => ['Amount range', fn($r) => e(ugx($r['min_amount']) . ' – ' . ((int)$r['max_amount'] ? ugx($r['max_amount']) : 'no limit'))], 'months' => ['Period', fn($r) => e($r['min_months'] . '–' . $r['max_months'] . ' months')],
    'frequency' => ['Frequency', fn($r) => e(Products::FREQ[$r['frequency']] ?? $r['frequency'])], 'loans' => ['Loans', 'num'], 'active' => ['Status', fn($r) => badge($r['active'] ? 'Active' : 'Inactive')]],
    $rows, ['class' => 'nofilter', 'empty' => 'No products yet. Applications use the general lending policy in Settings until you add one.', 'link' => fn($r) => url('products', ['id' => $r['id']])]);
echo '<form method="post" action="' . e(url('products', ['a' => 'seed'])) . '" style="margin-top:.8rem">' . csrf_field()
    . '<button class="btn" type="submit">Add the standard products</button> <small class="muted">' . (Sacco::appraises() ? 'Business, Salary, Emergency, Group, Agricultural, School Fees and Asset Financing' : 'Salary, Emergency, Group, Agricultural and School Fees') . ', created switched off with suggested terms for you to review.</small></form>';
echo '</div>';

// the four interest methods side by side
$ca = parse_money(get('cmp_amount') ?: '1,000,000', 'Amount', true) ?: 1000000;
$cr = get('cmp_rate') !== '' ? get('cmp_rate') : '3';
$cm = max(1, min(60, (int)(get('cmp_months') ?: 6)));
$cf = in_array(get('cmp_freq'), ['monthly', 'weekly', 'daily'], true) ? get('cmp_freq') : 'monthly';
$cx = parse_money(get('cmp_fixed') ?: '50,000', 'Fixed interest', true);
echo '<div class="card"><h2>Compare the interest methods</h2><p class="muted">The same loan under each method. The methods give different repayments, so the choice matters.</p>';
form_open(url('products'), ['method' => 'get', 'attrs' => 'style="grid-template-columns:repeat(5,1fr)"']);
field('p', '', ['type' => 'hidden', 'value' => 'products']);
field('cmp_amount', 'Amount (UGX)', ['type' => 'money', 'value' => $ca]);
field('cmp_rate', 'Rate (% per month)', ['value' => $cr]);
field('cmp_months', 'Months', ['type' => 'number', 'value' => $cm, 'attrs' => 'min="1" max="60"']);
field('cmp_freq', 'Frequency', ['type' => 'select', 'options' => Products::FREQ, 'value' => $cf]);
field('cmp_fixed', 'Fixed interest (UGX)', ['type' => 'money', 'value' => $cx]);
echo '<div class="form-actions">'; submit_btn('Compare'); echo '</div>';
form_close();
data_table(['method' => 'Method', 'interest' => ['Total interest', 'money'], 'total' => ['Total to repay', 'money'], 'first' => ['First payment', 'money'], 'last' => ['Last payment', 'money'], 'n' => ['Payments', 'num'], 'how' => 'How it works'],
    Products::compare($ca, pct_to_bp($cr), $cm, $cf, $cx), ['class' => 'nofilter']);
echo '</div>';
