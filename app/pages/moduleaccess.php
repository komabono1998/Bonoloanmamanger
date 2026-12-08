<?php
/**
 * Module access: the administrator ticks which modules each role is shown. It controls what is DISPLAYED (the module screen and the menu);
 * what a person may open or do is still set by the role's permissions under Roles & access, so ticking a box never grants a right.
 */
global $ROUTES;
$title = 'Module access';
require_perm('user.manage');

$roles = array_values(array_filter(array_column(Roles::all(), 'role'), fn($r) => $r !== 'System Administrator'));
$modules = [];
foreach (Sacco::enabled() ? ['Members', 'Savings', 'Lending', 'Collections', 'Cash', 'Reports', 'Administration'] : ['Lending', 'Collections', 'Cash', 'Reports', 'Administration'] as $g)
    $modules[$g] = $g === 'Cash' ? 'Cash & Accounting' : Sacco::groupLabel($g);
$permsOf = fn(string $role) => array_column(rows('SELECT permission FROM role_permissions WHERE role = ?', [$role]), 'permission');
// does the role hold a right to at least one screen of the module? (without one there is nothing to show)
$hasScreen = function (array $perms, string $group) use ($ROUTES): bool {
    foreach ($ROUTES as [$f, $perm, $g, $label]) if ($g === $group && (!$perm || array_intersect(explode('|', $perm), $perms))) return true;
    return false;
};

if (get('a') === 'save') post_action(function () use ($roles, $modules, $permsOf, $hasScreen) {
    $posted = (array)($_POST['mod'] ?? []);
    $cfg = [];
    foreach ($roles as $i => $role) {
        $perms = $permsOf($role);
        $chosen = array_values(array_filter(array_keys($modules), fn($g) => !empty($posted[$i][$g]) && $hasScreen($perms, $g)));
        $default = array_values(array_filter(array_keys($modules), fn($g) => module_default($perms, $g) && $hasScreen($perms, $g)));
        if ($chosen !== $default) $cfg[$role] = $chosen;   // only the roles changed from the standard rule are remembered
    }
    set_setting(module_config_key(), $cfg ? json_encode($cfg, JSON_UNESCAPED_UNICODE) : '', uid());
    return ['Saved. People see the change at their next page.', url('moduleaccess')];
});
if (get('a') === 'reset') post_action(function () {
    set_setting(module_config_key(), '', uid());
    return ['Every role is back to the standard modules.', url('moduleaccess')];
});

page_head('Module access', btn('Roles & access', url('roles')), 'Tick the modules each role is shown on the module screen and in the menu. The System Administrator always sees everything.');
$cfg = module_config();

echo '<div class="card">';
form_open(url('moduleaccess', ['a' => 'save']), ['attrs' => 'style="grid-template-columns:1fr"']);
echo '<div class="tbl-wrap"><table class="tbl matrix keep-table mx-modules"><thead><tr><th>Role</th>';
foreach ($modules as $label) echo '<th>' . e($label) . '</th>';
echo '</tr></thead><tbody>';
echo '<tr><td><b>System Administrator</b></td>' . str_repeat('<td><input type="checkbox" checked disabled aria-label="Always shown"></td>', count($modules)) . '</tr>';
foreach ($roles as $i => $role) {
    $perms = $permsOf($role);
    echo '<tr><td><b>' . e($role) . '</b>' . (isset($cfg[$role]) ? ' <span class="badge b-info">changed</span>' : '') . '</td>';
    foreach ($modules as $g => $label) {
        if (!$hasScreen($perms, $g)) { echo '<td class="muted" title="This role has no right to any screen in ' . e($label) . '">—</td>'; continue; }
        $on = isset($cfg[$role]) ? in_array($g, $cfg[$role], true) : module_default($perms, $g);
        echo '<td><label class="mx-tick"><input type="checkbox" name="mod[' . $i . '][' . e($g) . ']" value="1"' . ($on ? ' checked' : '') . ' aria-label="' . e($role . ': ' . $label) . '"></label></td>';
    }
    echo '</tr>';
}
echo '</tbody></table></div>';
echo '<p class="muted">A dash means the role has no right to anything in that module; give it the permission under Roles &amp; access first. Hiding a module does not take any permission away.</p>';
echo '<div class="form-actions">'; submit_btn('Save module access', 'primary'); echo '</div>';
form_close();
if ($cfg) {
    form_open(url('moduleaccess', ['a' => 'reset']), ['attrs' => 'style="grid-template-columns:1fr" data-confirm="Put every role back to the standard modules?"']);
    echo '<div class="form-actions">'; submit_btn('Restore the standard modules', ''); echo '</div>';
    form_close();
}
echo '</div>';
