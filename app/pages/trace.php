<?php
$title = 'Transaction trace';
$q = get('q'); $type = get('type'); $id = (int)get('id');
$verify = get('check') === '1' && (can('audit.all') || can('audit.technical'));
page_head('Transaction trace', btn('Audit trail', url('audit')) . ((can('audit.all') || can('audit.technical')) ? ' ' . btn('Check log integrity', url('trace', ['check' => 1])) : ''),
    'Look up any receipt, voucher, expense, journal or transfer reference: who created it, who approved it, who posted it, when, and every change made afterwards.');

if ($verify) {
    $v = AuditCheck::verify();
    audit('Audit log integrity checked', 'Security', 'audit_logs', null, null, $v['ok'] ? 'intact' : count($v['broken']) . ' altered, ' . count($v['gaps']) . ' gaps');
    echo '<div class="card"><h2>Audit log integrity</h2>';
    echo '<div class="notice ' . ($v['ok'] ? 'info' : 'bad') . '">' . ($v['ok'] ? '<b>The chain is intact.</b> Every entry matches its fingerprint and follows the one before it.' : '<b>The log does not match its fingerprints.</b> Entries: ' . e(implode(', ', array_map('strval', $v['broken']))) . ($v['gaps'] ? '. Missing entry numbers: ' . e(implode(', ', $v['gaps'])) : '') . '. Escalate to the COO and keep a copy of the database.') . '</div>';
    desc_list(['Entries in the log' => num($v['entries']), 'Protected by the chain' => num($v['chained']), 'Before the chain was introduced' => num($v['legacy']), 'Altered or unlinked' => num(count($v['broken'])), 'Missing numbers' => num(count($v['gaps']))], 3);
    echo '</div>';
}

echo '<form class="filters" method="get" action="' . e(url('trace')) . '"><input type="hidden" name="p" value="trace"><label>Reference<input name="q" value="' . e($q) . '" placeholder="Receipt, voucher, expense or journal no., loan no., reference" size="48"></label> <button class="btn primary">Find</button></form>';

if ($type !== '' && $id) {
    $t = AuditCheck::trace($type, $id);
    if (!$t) { echo '<div class="notice bad">That record does not exist, or it belongs to a branch you cannot see.</div>'; }
    else {
        echo '<div class="card"><h2>' . e($t['title']) . '</h2>';
        $pairs = []; foreach ($t['facts'] as $k => $val) $pairs[$k] = e((string)$val);
        desc_list($pairs, 3);
        echo '<h3>Who did what</h3>';
        data_table(['0' => 'Step', '1' => 'Person', '2' => ['When', fn($r) => e(fmt_dt($r[2]))]], $t['people'], ['class' => 'nofilter']);
        if ($t['related']) {
            echo '<h3>Approval requests</h3>';
            data_table(['type' => 'Request', 'status' => 'Status', 'requested_by' => ['Requested by', fn($r) => e(AuditCheck::who($r['requested_by']))], 'requested_at' => ['Requested', 'dt'],
                'decided_by' => ['Decided by', fn($r) => e(AuditCheck::who($r['decided_by']))], 'decided_at' => ['Decided', 'dt'], 'reason' => 'Reason', 'decision_notes' => 'Decision note'], $t['related'], ['class' => 'nofilter']);
        }
        echo '<h3>Every recorded change</h3>';
        data_table(['at' => ['When', 'dt'], 'username' => 'User', 'action' => 'Action', 'prev_value' => 'Before', 'new_value' => 'After', 'reason' => 'Reason', 'approval_ref' => 'Approval ref', 'ip' => 'IP'], $t['audit'], ['empty' => 'No changes were recorded after the transaction was created.', 'class' => 'nofilter']);
        echo '<p class="muted">Posted financial records are never deleted. A correction appears here as a reversal or an adjustment, linked to the original.</p></div>';
    }
} elseif ($q !== '') {
    $found = AuditCheck::find($q);
    data_table(['0' => ['Type', fn($r) => e(AuditCheck::TYPES[$r[0]] ?? $r[0])], '2' => 'Reference', '3' => 'What', '4' => ['Amount', fn($r) => ugx($r[4])], '5' => ['Business date', fn($r) => e(fmt_date($r[5]))],
        'go' => ['', fn($r) => '<a class="btn sm primary" href="' . e(url('trace', ['type' => $r[0], 'id' => $r[1]])) . '">Trace</a>']], $found, ['empty' => 'Nothing matches that reference in the branches you can see.', 'class' => 'nofilter']);
}
