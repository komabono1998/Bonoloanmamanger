<?php
$title = 'Securities';
$a = get('a');
$statuses = ['Proposed', 'Under Verification', 'Accepted', 'Pledged', 'Held', 'Released', 'Under Recovery', 'Recovered', 'Sold', 'Disputed'];

if ($a === 'status') {
    post_action(function () use ($statuses) {
        $sid = (int)post('security_id');
        $s = row('SELECT s.*, l.status AS loan_status, l.loan_no FROM securities s JOIN loans l ON l.id = s.loan_id WHERE s.id = ?', [$sid]);
        must((bool)$s, 'Security not found.');
        assert_branch((int)val('SELECT branch_id FROM loans WHERE id = ?', [$s['loan_id']]));
        $new = post('new_status');
        must(in_array($new, $statuses, true), 'Choose a status.');
        must($new !== $s['status'], 'The security already has that status.');
        $note = clean(post('note'));
        must($note !== '', 'A reason / authority note is required for every status change.');
        if ($new === 'Released') {
            require_perm('security.release');
            must(in_array($s['loan_status'], ['Closed', 'Cancelled', 'Rejected'], true) || can('loan.close'), 'Security can only be released after the loan is closed (or with management authorization).');
            must(in_array($s['loan_status'], ['Closed', 'Cancelled', 'Rejected'], true) || clean(post('authorization')) !== '', 'Enter the release authorization reference for a loan that is still open.');
        } else {
            must(can('security.manage') || can('security.release'), 'You do not have permission to perform this action.');
            if (in_array($new, ['Under Recovery', 'Recovered', 'Sold'], true)) must(can('loan.close'), 'Enforcement actions need management authorization and must follow the signed agreement and applicable law.');
        }
        tx(function () use ($sid, $s, $new, $note) {
            $upd = ['status' => $new];
            if ($new === 'Released') $upd += ['date_released' => reporting_date(), 'released_by' => uid(), 'release_authorization' => clean(post('authorization')) ?: 'Loan ' . $s['loan_status']];
            update('securities', $upd, 'id = :id', ['id' => $sid]);
            insert('security_history', ['security_id' => $sid, 'old_status' => $s['status'], 'new_status' => $new, 'changed_by' => uid(), 'changed_at' => now(), 'note' => $note]);
            audit('Security status changed', 'Securities', 'security', $sid, $s['status'], $new, $note, clean(post('authorization')));
        });
        return ['Security status updated.', post('back') === 'view' ? url('securities', ['a' => 'view', 'id' => $sid]) : url('securities')];
    });
}

$sid = (int)get('id');
if ($a === 'value') post_action(function () use ($sid) {
    Collateral::value($sid, $_POST);
    return ['Valuation recorded.', url('securities', ['a' => 'view', 'id' => $sid])];
}, url('securities', ['a' => 'view', 'id' => $sid]));
if ($a === 'upload') post_action(function () use ($sid) {
    require_perm('security.manage');
    $s = row('SELECT s.*, l.branch_id FROM securities s JOIN loans l ON l.id = s.loan_id WHERE s.id = ?', [$sid]);
    must((bool)$s, 'Security not found.');
    assert_active_branch((int)$s['branch_id']);
    $kind = post('kind');
    must($kind === 'security_photo' || isset(Collateral::DOC_KINDS[$kind]), 'Choose what you are uploading.');
    $att = save_upload('doc', 'security', $sid, $kind, clean(post('note')));
    must((bool)$att, 'Choose a file to upload.');
    insert('security_history', ['security_id' => $sid, 'old_status' => $s['status'], 'new_status' => $s['status'], 'changed_by' => uid(), 'changed_at' => now(), 'note' => ($kind === 'security_photo' ? 'Photograph added' : 'Document added') . ': ' . ($_FILES['doc']['name'] ?? '')]);
    return [$kind === 'security_photo' ? 'Photograph uploaded.' : 'Document uploaded.', url('securities', ['a' => 'view', 'id' => $sid])];
}, url('securities', ['a' => 'view', 'id' => $sid]));

if ($a === 'view') {
    $s = row('SELECT s.*, l.loan_no, l.status AS loan_status, l.branch_id, l.client_id, c.full_name AS client_name, c.client_no, g.surname || \' \' || g.first_name AS owner_name
              FROM securities s JOIN loans l ON l.id = s.loan_id JOIN clients c ON c.id = l.client_id LEFT JOIN guarantors g ON g.id = s.guarantor_id WHERE s.id = ?', [$sid]);
    must((bool)$s, 'Security not found.');
    assert_branch((int)$s['branch_id']);
    page_head($s['security_no'] . ' · ' . $s['type'], btn('Loan file', url('loan', ['id' => $s['loan_id'], 'tab' => 'securities'])) . btn('All collateral', url('securities')), $s['description']);
    $cv = Collateral::cover((int)$s['loan_id']);
    echo '<div class="kpis">' . kpi('Status', badge($s['status'])) . kpi('Market value', ugx($s['est_value']), $s['valuation_date'] ? 'valued ' . fmt_date($s['valuation_date']) : 'no valuation date')
        . kpi('Forced-sale value', (int)$s['forced_sale_value'] ? ugx($s['forced_sale_value']) : '—', 'what it would fetch in a quick sale')
        . kpi('Loan', e($s['loan_no']), $s['client_name'] . ' · loan ' . strtolower($s['loan_status']), '') . kpi('Cover of the loan', $cv['ratio'] === null ? '—' : $cv['ratio'] . '%', 'all accepted security against what is owed') . '</div>';
    echo '<div class="card"><h2>Details</h2>';
    desc_list(['Security ID' => e($s['security_no']), 'Type' => e($s['type']), 'Description' => e($s['description']), 'Serial / registration no.' => e($s['serial_no']),
        'Owner' => e($s['owner_type'] . ($s['owner_name'] ? ' · ' . $s['owner_name'] : '')), 'Ownership details' => e($s['ownership_details']), 'Stored at' => e($s['storage_location']), 'Date pledged' => e(fmt_date($s['date_pledged'])),
        'Released' => $s['date_released'] ? e(fmt_date($s['date_released'])) . ' · ' . e((string)$s['release_authorization']) : '', 'Borrower' => e($s['client_name'] . ' (' . $s['client_no'] . ')')], 3);
    echo '</div>';

    $atts = rows("SELECT a.*, u.full_name AS up_by FROM attachments a LEFT JOIN users u ON u.id = a.uploaded_by WHERE a.entity_type = 'security' AND a.entity_id = ? ORDER BY a.id DESC", [$sid]);
    $photos = array_filter($atts, fn($x) => $x['kind'] === 'security_photo' && str_starts_with((string)$x['mime'], 'image/'));
    $docs = array_filter($atts, fn($x) => $x['kind'] !== 'security_photo');
    echo '<div class="card"><h2>Photographs</h2>';
    if ($photos) { echo '<div class="gallery">'; foreach ($photos as $ph) echo '<a href="' . e(attachment_url((int)$ph['id'])) . '" target="_blank"><img src="' . e(attachment_url((int)$ph['id'])) . '" alt="' . e($ph['original_name']) . '" loading="lazy"><small>' . e(fmt_date(substr($ph['uploaded_at'], 0, 10))) . '</small></a>'; echo '</div>'; }
    else echo '<p class="muted">No photographs yet.</p>';
    echo '</div><div class="card"><h2>Ownership and other documents</h2>';
    data_table(['original_name' => ['File', fn($r) => '<a target="_blank" href="' . e(attachment_url((int)$r['id'])) . '">' . e($r['original_name']) . '</a>'], 'kind' => ['Kind', fn($r) => e(Collateral::DOC_KINDS[$r['kind']] ?? $r['kind'])],
        'uploaded_at' => ['Uploaded', 'dt'], 'up_by' => 'By', 'verify_status' => ['Status', 'badge']], array_values($docs), ['class' => 'nofilter', 'empty' => 'No documents yet. Upload the title, logbook or purchase receipt.']);
    echo '</div>';
    $live = !in_array($s['status'], ['Released', 'Recovered', 'Sold'], true);
    if (can('security.manage') && $live) {
        echo '<div class="grid g2"><div class="card"><h2>Add a photograph or document</h2>';
        form_open(url('securities', ['a' => 'upload', 'id' => $sid]), ['upload' => true, 'attrs' => 'style="grid-template-columns:1fr"']);
        field('kind', 'What is it', ['type' => 'select', 'options' => ['security_photo' => 'Photograph of the item'] + Collateral::DOC_KINDS]);
        field('doc', 'File (JPG, PNG or PDF, max 5 MB)', ['type' => 'file']);
        field('note', 'Note');
        echo '<div class="form-actions">'; submit_btn('Upload'); echo '</div>'; form_close();
        echo '</div><div class="card"><h2>Record a valuation</h2>';
        form_open(url('securities', ['a' => 'value', 'id' => $sid]), ['upload' => true, 'attrs' => 'style="grid-template-columns:1fr 1fr"']);
        field('market_value', 'Market value (UGX)', ['type' => 'money', 'required' => true]);
        field('forced_sale_value', 'Forced-sale value (UGX)', ['type' => 'money', 'help' => 'Optional: what it would fetch in a quick sale.']);
        field('kind', 'Kind of valuation', ['type' => 'select', 'options' => array_combine(Collateral::KINDS, Collateral::KINDS)]);
        field('valued_on', 'Valuation date', ['type' => 'date', 'value' => reporting_date((int)$s['branch_id']), 'required' => true]);
        field('valuer', 'Valuer (needed unless it is an estimate)', ['span' => 2]);
        field('note', 'Note', ['span' => 2]);
        field('doc', 'Valuation report (optional)', ['type' => 'file', 'span' => 2]);
        echo '<div class="form-actions">'; submit_btn('Record valuation'); echo '</div>'; form_close();
        echo '</div></div>';
    }
    echo '<div class="card"><h2>Valuation history</h2>';
    data_table(['valued_on' => ['Date', 'date'], 'kind' => 'Kind', 'market_value' => ['Market value', 'money'], 'forced_sale_value' => ['Forced-sale value', 'money'], 'valuer' => 'Valuer', 'note' => 'Note', 'full_name' => 'Recorded by'],
        Collateral::valuations($sid), ['class' => 'nofilter', 'empty' => 'No valuation recorded yet.']);
    echo '</div><div class="card"><h2>History of this security</h2>';
    $hist = rows('SELECT h.*, u.full_name FROM security_history h LEFT JOIN users u ON u.id = h.changed_by WHERE h.security_id = ? ORDER BY h.id DESC', [$sid]);
    data_table(['changed_at' => ['When', 'dt'], 'new_status' => ['Status', 'badge'], 'note' => 'What happened', 'full_name' => 'By'], $hist, ['class' => 'nofilter']);
    echo '</div>';
    if (can('security.manage') || can('security.release')) {
        $opts = ''; foreach ($statuses as $x) if ($x !== $s['status']) $opts .= '<option>' . e($x) . '</option>';
        echo '<div class="card"><h2>Change the status or release the security</h2><p class="muted">Release is allowed once the loan is closed, or with a management authorization reference. Every change is recorded above.</p>'
            . '<form method="post" action="' . e(url('securities', ['a' => 'status'])) . '" data-confirm="Change the security status? This is audited." class="form">' . csrf_field()
            . '<input type="hidden" name="security_id" value="' . $sid . '"><input type="hidden" name="back" value="view"><div class="fld"><label>New status</label><select name="new_status">' . $opts . '</select></div>'
            . '<div class="fld span2"><label>Reason</label><input type="text" name="note" required></div><div class="fld"><label>Release authorization (if the loan is open)</label><input type="text" name="authorization"></div>'
            . '<div class="form-actions"><button class="btn primary" type="submit">Update status</button></div></form></div>';
    }
    return;
}

page_head('Security & collateral register', btn('Print register', url('print', ['doc' => 'securities']), ''), 'Assets pledged by borrowers and guarantors. Register new security from the loan file.');
$q = get('q'); $st = get('status'); $lid = (int)get('loan_id');
$w = [branch_scope('l.branch_id') . loan_scope('l')]; $p = [];
if ($q !== '') { $w[] = '(s.security_no LIKE ? OR s.description LIKE ? OR s.serial_no LIKE ? OR l.loan_no LIKE ? OR c.full_name LIKE ?)'; array_push($p, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%"); }
if ($st !== '') { $w[] = 's.status = ?'; $p[] = $st; }
if ($lid) { $w[] = 's.loan_id = ?'; $p[] = $lid; }
$list = rows("SELECT s.*, l.loan_no, l.status AS loan_status, c.full_name, g.surname AS gname FROM securities s JOIN loans l ON l.id = s.loan_id JOIN clients c ON c.id = s.client_id
              LEFT JOIN guarantors g ON g.id = s.guarantor_id WHERE " . implode(' AND ', $w) . ' ORDER BY s.id DESC LIMIT 500', $p);
filter_bar(['q' => ['label' => 'Search', 'placeholder' => 'Security, description, serial, loan, client'], 'status' => ['label' => 'Status', 'type' => 'select', 'options' => array_combine($statuses, $statuses)]], ['q' => $q, 'status' => $st], 'securities', $lid ? ['loan_id' => $lid] : []);
echo '<div class="kpis">' . kpi('Items listed', num(count($list))) . kpi('Estimated value held', ugx(array_sum(array_map(fn($r) => in_array($r['status'], ['Pledged', 'Held', 'Accepted'], true) ? $r['est_value'] : 0, $list)))) . '</div>';
data_table(['security_no' => 'Security ID', 'loan_no' => 'Loan', 'full_name' => 'Client', 'type' => 'Type', 'description' => 'Description', 'serial_no' => 'Serial / Reg.',
    'owner' => ['Owner', fn($r) => e($r['owner_type'] . ($r['gname'] ? ' · ' . $r['gname'] : ''))], 'est_value' => ['Market value', 'money'], 'forced_sale_value' => ['Forced-sale', 'money'], 'storage_location' => 'Stored at', 'status' => ['Status', 'badge'],
    'act' => ['Update status', function ($r) use ($statuses) {
        if (!can('security.manage') && !can('security.release')) return '';
        $o = '';
        foreach ($statuses as $s) if ($s !== $r['status']) $o .= '<option>' . e($s) . '</option>';
        return '<form method="post" action="' . e(url('securities', ['a' => 'status'])) . '" data-confirm="Change the security status? This is audited." style="display:flex;gap:.25rem;flex-wrap:wrap">' . csrf_field()
            . '<input type="hidden" name="security_id" value="' . (int)$r['id'] . '"><select name="new_status" style="width:auto">' . $o . '</select><input type="text" name="note" placeholder="reason" required style="width:110px"><input type="text" name="authorization" placeholder="auth. ref (release)" style="width:110px"><button class="btn sm">Save</button></form>';
    }]], $list, ['link' => fn($r) => url('securities', ['a' => 'view', 'id' => $r['id']]), 'empty' => 'No securities registered.']);
