<?php
/**
 * Approval rights: how many approval levels the organisation uses and what it calls them, which role sits at which level,
 * how much each level may approve (everywhere, and per office), and who approves in each office.
 * The system ships with no amounts: until a limit is set, the first level may approve any amount.
 */
$title = 'Approval rights';
must(can('limits.manage') || can('user.manage') || policy_bootstrap_open(), 'You do not have permission to perform this action.');
$a = get('a');
$levels = Approvals::levels();
$topKey = Approvals::top();

if ($a === 'levels') post_action(function () {
    must(can('limits.manage') || policy_bootstrap_open(), 'You do not have permission to perform this action.');
    $n = (int)post('approval_levels'); must(in_array($n, [2, 3], true), 'Use two or three approval levels.');
    $names = [];
    foreach (Approvals::LEVEL_KEYS as $k) {
        $v = clean(post('name_' . str_replace(' ', '_', $k)));
        if ($v !== '') { must(mb_strlen($v) <= 30, 'A level name is at most 30 characters.'); $names[$k] = $v; }
    }
    must(count($names) === count(array_unique(array_map('mb_strtolower', $names))), 'Give each level a different name.');
    set_setting('approval_levels', (string)$n, uid());
    set_setting('approval_level_names', json_encode($names, JSON_UNESCAPED_UNICODE), uid());
    return ['Approval levels saved.', url('approvalrights')];
});

if ($a === 'roles') post_action(function () {
    require_perm('user.manage');
    $changed = 0;
    foreach ((array)($_POST['level'] ?? []) as $role => $v) {
        $row = row('SELECT * FROM roles WHERE role = ?', [$role]);
        if (!$row || $role === 'System Administrator') continue;
        $new = $v === '' ? null : (int)$v;
        $old = $row['approval_level'] === null ? null : (int)$row['approval_level'];
        if ($new === $old) continue;
        Roles::save($role, (string)$row['description'], $new, null, 'Approval level changed on the Approval rights page');
        $changed++;
    }
    return [$changed ? 'Approval levels of roles saved (' . $changed . ' changed).' : 'Nothing changed.', url('approvalrights')];
});

if ($a === 'limits') post_action(function () {
    must(can('limits.manage') || policy_bootstrap_open(), 'You do not have permission to perform this action.');
    tx(function () {
        foreach (Approvals::CATEGORIES as $cat => $_) {
            foreach ((array)($_POST['limit'][$cat] ?? []) as $rank => $perScope) {
                foreach ((array)$perScope as $bid => $raw) {
                    $rank = (int)$rank; $bid = (int)$bid; $raw = trim((string)$raw);
                    $new = $raw === '' ? null : parse_money($raw, 'Limit', true);
                    Approvals::setLevelLimit($cat, $bid, $rank, $new);
                }
            }
        }
    });
    return ['Approval limits saved.', url('approvalrights')];
});

page_head('Approval rights', '', 'Decide who may approve what, and up to which amount, in each office. Nothing is approved above a person\'s limit: it goes up to the next level.');
$branches = all_branch_options(false);

// ---- 1. the levels
echo '<div class="card"><h2>1 · Approval levels</h2><p class="muted">Most organisations use two levels: a first approver and someone senior for large amounts. Add a middle level if you need one.</p>';
form_open(url('approvalrights', ['a' => 'levels']));
field('approval_levels', 'Number of levels', ['type' => 'select', 'options' => [2 => 'Two levels', 3 => 'Three levels'], 'value' => count($levels), 'span' => 2]);
foreach (Approvals::LEVEL_KEYS as $i => $k) {
    $inUse = in_array($k, $levels, true);
    field('name_' . str_replace(' ', '_', $k), ($k === $topKey ? 'Top level' : 'Level ' . ($i + 1)) . ' name', ['value' => $inUse ? Approvals::name($k) : Approvals::name($k), 'help' => $k === 'Operations Manager' && count($levels) < 3 ? 'Used only with three levels.' : '']);
}
echo '<div class="form-actions">'; submit_btn('Save levels'); echo '</div>'; form_close();
echo '</div>';

// ---- 2. which role sits at which level
$opts = ['' => 'No approval authority']; foreach ($levels as $i => $k) $opts[$i + 1] = 'Level ' . ($i + 1) . ' — ' . Approvals::name($k);
echo '<div class="card"><h2>2 · Who holds each level</h2><p class="muted">Pick the level for each role. People in a role approve at that level in the offices they work in.</p>';
form_open(url('approvalrights', ['a' => 'roles']), ['attrs' => 'style="display:block"']);
echo '<div class="tbl-wrap"><table class="tbl nofilter"><thead><tr><th>Role</th><th>People</th><th>Approval level</th></tr></thead><tbody>';
foreach (Roles::all() as $r) {
    if ($r['role'] === 'System Administrator') { echo '<tr><td data-label="Role">' . e($r['role']) . '</td><td data-label="People">' . (int)$r['users'] . '</td><td data-label="Approval level"><span class="muted">Approves everything</span></td></tr>'; continue; }
    $cur = $r['approval_level'] === null ? '' : min((int)$r['approval_level'], count($levels));
    echo '<tr><td data-label="Role">' . (can('user.manage') ? '<a href="' . e(url('roles', ['role' => $r['role']])) . '">' . e($r['role']) . '</a>' : e($r['role'])) . '</td><td data-label="People">' . (int)$r['users'] . '</td><td data-label="Approval level"><select name="level[' . e($r['role']) . ']">';
    foreach ($opts as $v => $l) echo '<option value="' . e((string)$v) . '"' . ((string)$v === (string)$cur ? ' selected' : '') . '>' . e($l) . '</option>';
    echo '</select></td></tr>';
}
echo '</tbody></table></div><div class="form-actions" style="display:flex;margin-top:.6rem">'; submit_btn('Save'); echo '</div>'; form_close();
echo '</div>';

// ---- 3. limits
echo '<div class="card"><h2>3 · How much each level may approve</h2><p class="muted">Leave a box empty for "no limit at this level". Set an office column to give that office its own limit; empty means it follows the "Everywhere" column. Anything above the highest limit goes to the top level (' . e(Approvals::name($topKey)) . ').</p>';
form_open(url('approvalrights', ['a' => 'limits']), ['attrs' => 'style="display:block"']);
foreach ($levels as $i => $k) {
    if ($k === $topKey) continue;
    $rank = $i + 1;
    echo '<h3>' . e(Approvals::name($k)) . ' (level ' . $rank . ') may approve up to</h3><div class="tbl-wrap"><table class="tbl nofilter"><thead><tr><th>What</th><th class="r">Everywhere</th>';
    foreach ($branches as $bn) echo '<th class="r">' . e($bn) . '</th>';
    echo '</tr></thead><tbody>';
    foreach (Approvals::CATEGORIES as $cat => $label) {
        echo '<tr><td data-label="What">' . e($label) . '</td>';
        foreach ([0] + array_keys($branches) as $bid) {
            $v = $rank === 1 ? val('SELECT max_amount FROM approval_limits WHERE category = ? AND branch_id = ?', [$cat, $bid]) : val('SELECT max_amount FROM approval_level_limits WHERE category = ? AND branch_id = ? AND level = ?', [$cat, $bid, $rank]);
            echo '<td class="r" data-label="' . e($bid ? $branches[$bid] : 'Everywhere') . '"><input type="text" class="money" style="width:120px;text-align:right" name="limit[' . e($cat) . '][' . $rank . '][' . (int)$bid . ']" value="' . ($v === null ? '' : e(number_format((int)$v))) . '" placeholder="no limit"></td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}
echo '<p class="muted">Loan and disbursement limits compare against the principal; expense, waiver, reversal and transfer limits against the amount; the End-of-Day limit against the total cash variance. Amounts are in ' . e(currency_code()) . '.</p>';
echo '<div class="form-actions" style="display:flex;margin-top:.6rem">'; submit_btn('Save limits', 'primary'); echo '</div>'; form_close();
$unc = Approvals::unconfigured();
if ($unc) echo '<div class="notice info">No amount is set yet for: ' . e(implode(', ', array_map('mb_strtolower', $unc))) . '. Until you set one, the first level may approve any amount.</div>';
echo '</div>';

// ---- 4. who approves where
echo '<div class="card"><h2>4 · Who approves in each office</h2>';
$rowsOut = [];
foreach ($branches as $bid => $bn) {
    $row = ['office' => $bn];
    foreach ($levels as $i => $k) {
        $names = array_map(fn($u) => $u['full_name'], array_filter(Approvals::approvers((int)$bid, $k), fn($u) => Approvals::rankOf($u['level']) === $i + 1 && $u['role'] !== 'System Administrator'));
        $row['l' . ($i + 1)] = $names ? implode(', ', $names) : '<span class="ico-bad">nobody yet</span>';
    }
    $rowsOut[] = $row;
}
$cols = ['office' => 'Office']; foreach ($levels as $i => $k) $cols['l' . ($i + 1)] = ['Level ' . ($i + 1) . ' — ' . Approvals::name($k), fn($r) => $r['l' . ($i + 1)]];
data_table($cols, array_map(function ($r) { foreach ($r as $k => $v) if ($k !== 'office' && !str_contains($v, '<span')) $r[$k] = e($v); return $r; }, $rowsOut), ['class' => 'nofilter']);
echo '<p class="muted">People are assigned to offices under Users &amp; access. A person with no approver in their office has nobody to escalate to: assign at least one person at every level.</p></div>';
