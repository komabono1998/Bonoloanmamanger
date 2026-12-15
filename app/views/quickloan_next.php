<?php
/**
 * Simple loan process: the three-step bar and the one thing to do next, at the top of the loan page.
 * In scope (from pages/loan.php): $loan, $id, $st.
 */
$qs = QuickLoan::steps($loan);
$cur = QuickLoan::current($loan);
$todo = QuickLoan::todo($loan);
$mine = QuickLoan::canAct($loan);
echo '<ol class="qflow" aria-label="Loan process">';
$n = 0;
foreach (QuickLoan::STEPS as $k => $label) {
    $n++;
    $s = $qs[$k];
    $mark = ['done' => '&#10003;', 'stopped' => '&#10005;'][$s['state']] ?? $n;
    echo '<li class="' . e($s['state']) . '"><span>' . $mark . '</span><div>' . e($label) . ($s['note'] !== '' ? '<small>' . e($s['note']) . '</small>' : '') . '</div></li>';
}
echo '</ol>';

if (!$cur) {
    if (in_array($st, ['Rejected', 'Cancelled'], true)) echo '<div class="notice bad"><b>' . e($st) . '.</b> ' . e($loan['rejection_reason'] ?? '') . '</div>';
    return;
}

$todoHtml = '';
if ($todo) {
    $todoHtml = '<ul class="qtodo">';
    foreach ($todo as $t) $todoHtml .= '<li><span>' . e($t['text']) . '</span>' . ($t['url'] ? '<a class="btn sm" href="' . e($t['url']) . '">' . e($t['label']) . '</a>' : '') . '</li>';
    $todoHtml .= '</ul>';
}
$post = fn(string $a) => e(url('loan', ['id' => $id, 'a' => $a]));
echo '<div class="card qnext">';

// ---------------------------------------------------------------- 1. apply
if ($cur === 'apply') {
    echo '<h2>' . ($st === 'Returned for Correction' ? 'Correct and send again' : 'Send for approval') . '</h2>';
    if ($st === 'Returned for Correction') {
        $why = val("SELECT comments FROM loan_approvals WHERE loan_id = ? AND decision LIKE 'Returned%' ORDER BY id DESC LIMIT 1", [$id]);
        if ($why) echo '<div class="notice">Returned by the manager: ' . e($why) . '</div>';
    }
    if (!$mine) { echo '<p class="lead">Waiting for ' . e(QuickLoan::waitingFor($loan)) . '.</p></div>'; return; }
    if ($todo) {
        echo '<p class="lead">Almost there. Finish these, then send it:</p>' . $todoHtml;
        echo '<button class="btn primary" disabled>Send for approval</button> ' . btn('Edit application', url('loans', ['a' => 'edit', 'id' => $id]));
    } else {
        echo '<p class="lead">Everything needed is in place.</p><form method="post" action="' . $post('q_send') . '" style="display:inline">' . csrf_field()
            . '<button class="btn primary">Send for approval</button></form> ' . btn('Edit application', url('loans', ['a' => 'edit', 'id' => $id]));
    }
    echo '</div>';
    return;
}

// ---------------------------------------------------------------- 2. approve
if ($cur === 'approve') {
    echo '<h2>Approve this loan</h2>';
    if (!$mine) { echo '<p class="lead">Waiting for ' . e(QuickLoan::waitingFor($loan)) . '.</p></div>'; return; }
    $assess = Loans::latestAssessment($id);
    $def = Loans::defaultTerms($loan);
    $amount = (int)$def['approved_principal'];
    $months = (int)$def['months'];
    try { $t = Calc::terms($amount, $def['rate_bp'], $months, $def['processing_bp'], $def['application_fee'], $def['inspection_fee'], 0, $def['fees_deducted']); } catch (AppError $e) { $t = null; }
    $ex = Loans::clientExposure((int)$loan['client_id'], $id);
    if ($ex['overdue_count']) echo '<div class="notice bad">This client has ' . (int)$ex['overdue_count'] . ' overdue loan(s) and owes ' . ugx($ex['outstanding']) . '.</div>';
    if ($assess) echo '<div class="notice ' . ($assess['recommendation'] === 'Approve' ? 'ok' : ($assess['recommendation'] === 'Reject' ? 'bad' : '')) . '"><b>Assessment: ' . e($assess['recommendation']) . '.</b> ' . e($assess['notes'] ?? '') . '</div>';
    if ($todo) echo $todoHtml;
    if ($t) {
        echo '<div class="terms"><span>Amount<b>' . ugx($t['principal']) . '</b></span><span>Period<b>' . $months . ' month' . ($months > 1 ? 's' : '') . '</b></span><span>Interest<b>' . e(bp_to_pct($t['rate_bp'])) . '% a month</b></span>'
            . '<span>Monthly equivalent<b>~' . ugx((int)round($t['total_contractual'] / max(1, $months))) . '</b></span><span>Fees<b>' . ugx($t['total_fees']) . '</b></span><span>Client receives<b>' . ugx($t['net_disbursement']) . '</b></span></div>';
    }
    echo '<form method="post" action="' . $post('q_approve') . '" class="form">' . csrf_field();
    field('amount', 'Amount to approve (UGX)', ['type' => 'money', 'value' => $amount, 'help' => 'Requested: ' . ugx($loan['amount_requested'])]);
    field('months', 'Months', ['type' => 'number', 'value' => $months, 'attrs' => 'min="1" max="60"']);
    field('reason', 'Reason (only if you change the amount)', ['span' => 2]);
    echo '<label class="qcheck"><input type="checkbox" name="client_accepted" value="1" checked> The client has accepted these terms</label>';
    echo '<div class="form-actions"><button class="btn primary"' . ($todo ? ' disabled' : '') . '>Approve</button></div></form>';
    echo '<details class="qmore"><summary>Reject or send back</summary><form method="post" class="form" action="' . $post('q_return') . '">' . csrf_field();
    field('reason', 'What should be corrected, or why it is rejected', ['span' => 4, 'required' => true]);
    echo '<div class="form-actions"><button class="btn">Send back to the officer</button> <button class="btn danger" formaction="' . $post('q_reject') . '" data-confirm="Reject this application? This cannot be undone.">Reject</button></div></form></details>';
    echo '</div>';
    return;
}

// ---------------------------------------------------------------- 3. pay out
if ($cur === 'payout') {
    echo '<h2>Pay out ' . ugx($loan['net_disbursement']) . '</h2>';
    if ($loan['acceptance_status'] === 'Declined') { echo '<p class="lead">The client declined the offer.</p></div>'; return; }
    if (!$mine) { echo '<p class="lead">Approved. Waiting for ' . e(QuickLoan::waitingFor($loan)) . '.</p></div>'; return; }
    if ($todo) echo $todoHtml;
    echo '<form method="post" action="' . $post('q_payout') . '" class="form">' . csrf_field();
    field('method', 'Pay by', ['type' => 'select', 'options' => ['Cash' => 'Cash from my till', 'Mobile Money' => 'Mobile money', 'Bank Transfer' => 'Bank transfer', 'Other' => 'Other']]);
    field('reference', 'Transaction reference', ['help' => 'Needed for mobile money and bank transfers.']);
    $selfAuth = can('loan.disburse.authorize') && (int)$loan['officer_id'] !== (int)uid();
    if (!$selfAuth) field('authorized_by', 'Authorised by', ['type' => 'select', 'options' => QuickLoan::authorisers($loan), 'required' => true, 'span' => 2]);
    if ($loan['acceptance_status'] !== 'Accepted') echo '<label class="qcheck"><input type="checkbox" name="client_accepted" value="1" required> The client has accepted the loan offer</label>';
    echo '<label class="qcheck"><input type="checkbox" name="confirm" value="1" required> I checked the documents and the client received the money</label>';
    echo '<div class="form-actions"><button class="btn primary"' . ($todo ? ' disabled' : '') . '>Pay out</button> ' . btn('Offer letter', url('print', ['doc' => 'offer', 'id' => $id])) . '</div></form>';
    echo '</div>';
}
