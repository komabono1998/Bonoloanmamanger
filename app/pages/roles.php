<?php
/** Roles & access: see every role, add your own, choose what each may do and at which approval level. */
$title = 'Roles & access';
require_perm('user.manage');
$a = get('a');
$sel = get('role');
$levels = Approvals::levels();
$levelOpts = ['' => 'No approval authority'];
foreach ($levels as $i => $key) $levelOpts[$i + 1] = 'Level ' . ($i + 1) . ' — ' . Approvals::name($key);
$rankOf = fn($v) => $v === '' || $v === null ? null : (int)$v;

if ($a === 'create') post_action(function () use ($rankOf) {
    $name = Roles::create(post('name'), post('description'), post('start_from'), $rankOf(post('approval_level')));
    return ['The role "' . $name . '" was added. Choose what it may do below.', url('roles', ['role' => $name])];
});
if ($a === 'save') post_action(function () use ($rankOf) {
    $role = post('role');
    $perms = isset($_POST['perm']) || post('perms_posted') ? array_keys((array)($_POST['perm'] ?? [])) : null;
    Roles::save($role, post('description'), $rankOf(post('approval_level')), $perms, clean(post('reason')));
    return ['Saved. ' . $role . ' now works as you set it; people in this role get the change at their next page.', url('roles', ['role' => $role])];
});
if ($a === 'delete') post_action(function () {
    $role = post('role'); Roles::delete($role);
    return ['The role "' . $role . '" was removed.', url('roles')];
});

page_head('Roles & access', $a === 'new' ? btn('All roles', url('roles')) : btn('New role', url('roles', ['a' => 'new']), 'primary'),
    'A role is a set of things a person may do. Start from a standard role, change it to fit your organisation, or add your own. Who approves what is set under Approval rights.');

if ($a === 'new') {
    echo '<div class="card"><h2>New role</h2>';
    form_open(url('roles', ['a' => 'create']));
    field('name', 'Role name', ['required' => true, 'span' => 2, 'placeholder' => 'e.g. Credit Committee, Field Agent, Regional Manager']);
    field('description', 'What is this role for? (optional)', ['span' => 2]);
    $opts = ['' => 'Start empty'] ; foreach (Roles::all() as $r) if ($r['role'] !== 'System Administrator') $opts[$r['role']] = 'Copy of ' . $r['role'];
    field('start_from', 'Start from', ['type' => 'select', 'options' => $opts, 'help' => 'Copies that role\'s permissions and the reports it can open. You can change everything afterwards.']);
    field('approval_level', 'Approval level', ['type' => 'select', 'options' => $levelOpts, 'help' => 'Whether people in this role may approve, and at which level. The limits of each level are under Approval rights.']);
    echo '<div class="form-actions">'; submit_btn('Add role', 'primary'); echo btn('Cancel', url('roles')); echo '</div>'; form_close();
    echo '</div>';
    return;
}

$roles = Roles::all();
if ($sel === '' || !array_filter($roles, fn($r) => $r['role'] === $sel)) {
    // ---- the list of roles
    echo '<div class="role-grid">';
    foreach ($roles as $r) {
        echo '<a class="role-card" href="' . e(url('roles', ['role' => $r['role']])) . '"><div class="rc-h"><b>' . e($r['role']) . '</b><span class="badge ' . ($r['is_custom'] ? 'b-info' : '') . '">' . ($r['is_custom'] ? 'Yours' : 'Standard') . '</span></div>'
            . '<p>' . e(Roles::summary($r['role'])) . '</p>'
            . '<div class="rc-f"><span>' . icon('users', 14) . ' ' . (int)$r['users'] . ' ' . ((int)$r['users'] === 1 ? 'person' : 'people') . '</span>'
            . '<span class="rc-lv' . ($r['role'] === 'System Administrator' || $r['approval_level'] ? ' on' : '') . '">' . e($r['role'] === 'System Administrator' ? 'Approves everything' : Roles::levelLabel($r['approval_level'] === null ? null : (int)$r['approval_level'])) . '</span></div></a>';
    }
    echo '</div><p class="muted">Standard roles can be changed but not deleted. Roles you add can be removed when nobody holds them.</p>';
    return;
}

// ---- one role
$r = array_values(array_filter($roles, fn($x) => $x['role'] === $sel))[0];
$isAdmin = $sel === 'System Administrator';
echo '<div class="card"><div class="card-h"><h2>' . e($sel) . ' <span class="badge ' . ($r['is_custom'] ? 'b-info' : '') . '">' . ($r['is_custom'] ? 'Yours' : 'Standard') . '</span></h2>' . btn('All roles', url('roles')) . '</div>';
echo '<p class="muted">' . e(Roles::summary($sel)) . ' · ' . (int)$r['users'] . ' ' . ((int)$r['users'] === 1 ? 'person holds' : 'people hold') . ' this role.</p>';
if ($isAdmin) {
    echo '<div class="notice info">The System Administrator role always holds every right in the system, so there is nothing to change here.</div></div>';
    return;
}
form_open(url('roles', ['a' => 'save']));
field('role', '', ['type' => 'hidden', 'value' => $sel]); field('perms_posted', '', ['type' => 'hidden', 'value' => '1']);
field('description', 'Description', ['value' => $r['description'] ?? role_descriptions()[$sel] ?? '', 'span' => 2]);
field('approval_level', 'Approval level', ['type' => 'select', 'options' => $levelOpts, 'value' => $r['approval_level'] === null ? '' : (int)$r['approval_level'], 'span' => 2,
    'help' => 'People in this role may approve loans, expenses, reversals and similar items up to the limit of this level (Approval rights). Leave on "No approval authority" for roles that only prepare work.']);
echo '<h3 class="full">What this role may do</h3><p class="muted full">Tick what people in this role are allowed to do. Items marked <span class="badge b-warn">financial</span> move or approve money.</p>';
$cur = array_column(rows('SELECT permission FROM role_permissions WHERE role = ?', [$sel]), 'permission');
echo '<div class="full" style="grid-column:1/-1">'; perm_grid(array_values(array_diff($cur, ['authority.branch', 'authority.institution'])), default_role_permissions()[$sel] ?? []); echo '</div>';
field('reason', 'Reason for the change (kept in the audit trail)', ['span' => 4, 'required' => true]);
echo '<div class="form-actions">'; submit_btn('Save role', 'primary'); echo '</div>'; form_close();
if ($r['is_custom']) {
    echo '<h3>Remove this role</h3>';
    if ((int)$r['users'] === 0) { form_open(url('roles', ['a' => 'delete']), ['attrs' => 'style="grid-template-columns:1fr" data-confirm="Remove the role ' . e($sel) . '?"']); field('role', '', ['type' => 'hidden', 'value' => $sel]); echo '<div class="form-actions">'; submit_btn('Remove role', 'danger'); echo '</div>'; form_close(); }
    else echo '<p class="muted">' . (int)$r['users'] . ' people still hold this role. Move them to another role first (Users &amp; access).</p>';
}
echo '</div>';
