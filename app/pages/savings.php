<?php
/** SACCO members' savings and share capital: balances of every member, and one member's statement with deposit and withdrawal forms. */
$title = 'Savings & shares';
require_perm('savings.view');
must(Sacco::enabled(), 'Savings and shares are for SACCOs. Change the type of institution under Settings.');
$a = get('a');
$id = (int)get('id');

if ($a === 'post') post_action(function () use ($id) {
    [$account, $type] = array_pad(explode(':', (string)post('what')), 2, '');
    Sacco::post($id, $account, $type, parse_money(post('amount'), 'Amount'), (string)post('method'), clean(post('reference')), clean(post('note')), (string)post('txn_token'));
    return [Sacco::label($account, $type) . ' recorded.', url('savings', ['id' => $id])];
});
if ($a === 'reverse') post_action(function () use ($id) {
    Sacco::reverse((int)post('txn'), clean(post('reason')));
    return ['Transaction reversed.', url('savings', ['id' => $id])];
});

if ($id) {
    $c = Sacco::member($id);
    $savings = Sacco::balance($id, 'savings'); $shares = Sacco::balance($id, 'shares'); $limit = Sacco::limit($id); $owed = Sacco::borrowed($id);
    page_head($c['full_name'], btn('All members', url('savings')) . btn('Member profile', url('clients', ['a' => 'view', 'id' => $id])) . '<button type="button" class="btn" data-print>Print statement</button>', $c['client_no'] . ' · savings and shares');
    echo '<div class="kpis">' . kpi('Savings', ugx($savings), '', 'ok') . kpi('Shares', ugx($shares), '', 'info') . kpi('Can withdraw', ugx(Sacco::withdrawable($id)), 'from savings')
        . kpi('Loans', ugx($owed), 'principal owed or approved', $owed ? 'warn' : '') . kpi('Borrowing limit', $limit === null ? 'no limit' : ugx($limit), $limit === null ? '' : 'still available: ' . ugx(max(0, $limit - $owed))) . '</div>';

    $canPost = can('savings.post'); $canOpen = can('savings.reverse');
    if ($canPost || $canOpen) {
        $what = [];
        if ($canPost) $what += ['savings:deposit' => 'Savings deposit', 'savings:withdrawal' => 'Savings withdrawal', 'shares:deposit' => 'Share purchase', 'shares:withdrawal' => 'Share refund'];
        if ($canOpen) $what += ['savings:opening' => 'Savings brought forward (from old books)', 'shares:opening' => 'Shares brought forward (from old books)'];
        echo '<div class="card"><h2>New transaction</h2>';
        form_open(url('savings', ['a' => 'post', 'id' => $id]));
        echo '<input type="hidden" name="txn_token" value="' . e(bin2hex(random_bytes(10))) . '">';
        field('what', 'Transaction', ['type' => 'select', 'options' => $what, 'required' => true]);
        field('amount', 'Amount (' . currency_code() . ')', ['type' => 'money', 'required' => true]);
        field('method', 'Paid by', ['type' => 'select', 'options' => array_combine(Sacco::METHODS, Sacco::METHODS), 'help' => 'Cash goes through your open till. Ignored for balances brought forward.']);
        field('reference', 'Reference', ['help' => 'Required for mobile money and bank.']);
        field('note', 'Note', ['span' => 4]);
        echo '<div class="form-actions">'; submit_btn('Record'); echo '</div>';
        form_close();
        echo '</div>';
    }

    $rows = rows('SELECT t.*, u.full_name AS by_name, (SELECT COUNT(*) FROM member_transactions r WHERE r.reverses_id = t.id) AS reversed FROM member_transactions t JOIN users u ON u.id = t.user_id WHERE t.client_id = ? ORDER BY t.id', [$id]);
    $run = ['savings' => 0, 'shares' => 0];
    foreach ($rows as &$r) { $run[$r['account']] += (int)$r['amount']; $r['run'] = $run[$r['account']]; }
    unset($r);
    echo '<div class="card"><h2>Statement</h2>';
    data_table(['business_date' => ['Date', 'date'], 'what' => ['Transaction', fn($r) => e(Sacco::label($r['account'], $r['type'])) . ($r['reversed'] ? ' <span class="badge b-muted">reversed</span>' : '')], 'amount' => ['Amount', 'money'],
        'run' => ['Balance', 'money'], 'method' => 'Paid by', 'reference' => 'Reference', 'note' => 'Note', 'by_name' => 'Recorded by',
        'act' => ['', fn($r) => can('savings.reverse') && $r['type'] !== 'reversal' && !$r['reversed'] && (int)$r['user_id'] !== (int)uid()
            ? '<form method="post" action="' . e(url('savings', ['a' => 'reverse', 'id' => $r['client_id']])) . '" data-confirm="Reverse this transaction?">' . csrf_field() . '<input type="hidden" name="txn" value="' . (int)$r['id'] . '"><input type="text" name="reason" placeholder="Reason" required aria-label="Reason for reversal"> <button class="btn sm danger">Reverse</button></form>' : '']],
        array_reverse($rows), ['empty' => 'No transactions yet.', 'class' => 'nofilter']);
    echo '</div>';
    return;
}

$scope = branch_scope('c.branch_id');
$list = rows("SELECT c.id, c.client_no, c.full_name, c.phone,
        COALESCE(SUM(CASE WHEN t.account = 'savings' THEN t.amount END), 0) AS savings, COALESCE(SUM(CASE WHEN t.account = 'shares' THEN t.amount END), 0) AS shares
    FROM clients c LEFT JOIN member_transactions t ON t.client_id = c.id WHERE $scope AND c.status = 'Active' OR ($scope AND t.id IS NOT NULL)
    GROUP BY c.id, c.client_no, c.full_name, c.phone ORDER BY c.full_name");
$totS = array_sum(array_column($list, 'savings')); $totH = array_sum(array_column($list, 'shares'));
page_head('Savings & shares', can('client.manage') ? btn('Register member', url('clients', ['a' => 'new']), 'primary') : '', 'Choose a member to record a deposit, a share purchase or a withdrawal.');
echo '<div class="kpis">' . kpi('Members', num(count($list))) . kpi('Total savings', ugx($totS), '', 'ok') . kpi('Total share capital', ugx($totH), '', 'info') . '</div>';
echo '<div class="card">';
data_table(['client_no' => 'Member no.', 'full_name' => 'Name', 'phone' => 'Phone', 'savings' => ['Savings', 'money'], 'shares' => ['Shares', 'money']], $list,
    ['link' => fn($r) => url('savings', ['id' => $r['id']]), 'totals' => ['savings', 'shares'], 'empty' => 'No members yet. Register your first member.']);
echo '</div>';
