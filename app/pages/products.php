<?php
/** Loan products: configure the named lending products an application can be created under. */
$title = 'Loan Products';
require_perm('settings.manage');
$editId = (int)get('id');

if (get('a') === 'save') post_action(function () use ($editId) {
    $id = Products::save($_POST, $editId ?: null);
    return ['Loan product saved.', url('products')];
}, url('products', $editId ? ['id' => $editId] : ['a' => 'new']));

$form = get('a') === 'new' || $editId;
$p = $editId ? Products::get($editId) : null;
page_head('Loan Products', $form ? btn('All products', url('products')) : btn('New product', url('products', ['a' => 'new']), 'primary'),
    'Named sets of lending terms: interest method, rate, amount and period limits, frequency and fees. An application is created under a product and takes its terms.');

if ($form) {
    $v = fn(string $k, $d = '') => $p[$k] ?? $d;
    echo '<div class="card"><h2>' . ($p ? 'Edit ' . e($p['name']) : 'New loan product') . '</h2>';
    form_open(url('products', ['a' => 'save'] + ($editId ? ['id' => $editId] : [])));
    field('name', 'Product name', ['value' => $v('name'), 'required' => true, 'span' => 2]);
    field('interest_method', 'Interest method', ['type' => 'select', 'options' => Products::METHODS, 'value' => $v('interest_method', 'flat'), 'help' => 'Reducing balance charges interest on what is still owed and gives equal instalments.']);
    field('rate_pct', 'Interest rate (% per month)', ['value' => $p ? bp_to_pct((int)$p['rate_bp']) : '', 'required' => true]);
    field('min_amount', 'Minimum amount (UGX)', ['type' => 'money', 'value' => $v('min_amount', 0)]);
    field('max_amount', 'Maximum amount (UGX, 0 = no limit)', ['type' => 'money', 'value' => $v('max_amount', 0)]);
    field('min_months', 'Shortest period (months)', ['type' => 'number', 'value' => $v('min_months', 1), 'attrs' => 'min="1" max="60"']);
    field('max_months', 'Longest period (months)', ['type' => 'number', 'value' => $v('max_months', 12), 'attrs' => 'min="1" max="60"']);
    field('frequency', 'Repayment frequency', ['type' => 'select', 'options' => Products::FREQ, 'value' => $v('frequency', 'monthly')]);
    field('processing_pct', 'Processing fee (%)', ['value' => $p ? bp_to_pct((int)$p['processing_fee_bp']) : setting('processing_fee_pct')]);
    field('application_fee', 'Application fee (UGX)', ['type' => 'money', 'value' => $v('application_fee', setting_int('application_fee'))]);
    field('inspection_fee', 'Inspection fee (UGX)', ['type' => 'money', 'value' => $v('inspection_fee', setting_int('inspection_fee_default'))]);
    field('description', 'Description', ['type' => 'textarea', 'value' => $v('description'), 'span' => 2]);
    field('active', 'Available for new applications', ['type' => 'checkbox', 'value' => $p ? $p['active'] : 1]);
    echo '<div class="form-actions">'; submit_btn('Save product'); echo '</div>';
    form_close();
    echo '</div>';
    return;
}

$rows = Products::all();
foreach ($rows as &$r) $r['loans'] = (int)val('SELECT COUNT(*) FROM loans WHERE product_id = ?', [$r['id']]);
unset($r);
echo '<div class="card">';
data_table(['name' => 'Product', 'interest_method' => ['Method', fn($r) => e(Products::METHODS[$r['interest_method']] ?? $r['interest_method'])], 'rate_bp' => ['Rate / month', fn($r) => e(bp_to_pct((int)$r['rate_bp'])) . '%'],
    'amounts' => ['Amount range', fn($r) => e(ugx($r['min_amount']) . ' – ' . ((int)$r['max_amount'] ? ugx($r['max_amount']) : 'no limit'))], 'months' => ['Period', fn($r) => e($r['min_months'] . '–' . $r['max_months'] . ' months')],
    'frequency' => ['Frequency', fn($r) => e(Products::FREQ[$r['frequency']] ?? $r['frequency'])], 'loans' => ['Loans', 'num'], 'active' => ['Status', fn($r) => badge($r['active'] ? 'Active' : 'Inactive')]],
    $rows, ['class' => 'nofilter', 'empty' => 'No products yet. Applications use the general lending policy in Settings until you add one.', 'link' => fn($r) => url('products', ['id' => $r['id']])]);
echo '</div>';
