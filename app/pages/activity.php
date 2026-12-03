<?php
/** System activity monitoring: who is using the system, what they are doing, and what is going wrong. */
$title = 'System activity';
$hours = in_array((int)get('hours'), [1, 24, 168], true) ? (int)get('hours') : 24;
$since = date('Y-m-d H:i:s', time() - $hours * 3600);
$now15 = date('Y-m-d H:i:s', time() - 900);
page_head('System activity', '', 'Who is using the system and what they are doing. Counts cover the period you choose; the audit trail has the detail.');
echo '<div class="seg" style="margin-bottom:1rem">';
foreach ([1 => 'Last hour', 24 => 'Last 24 hours', 168 => 'Last 7 days'] as $h => $l) echo '<a class="' . ($h === $hours ? 'on' : '') . '" href="' . e(url('activity', ['hours' => $h])) . '">' . e($l) . '</a>';
echo '</div>';

$active = (int)val("SELECT COUNT(DISTINCT user_id) FROM audit_logs WHERE at >= ? AND user_id IS NOT NULL", [$now15]);
$signins = (int)val('SELECT COUNT(*) FROM login_events WHERE success = 1 AND at >= ?', [$since]);
$failed = (int)val('SELECT COUNT(*) FROM login_events WHERE success = 0 AND at >= ?', [$since]);
$actions = (int)val('SELECT COUNT(*) FROM audit_logs WHERE at >= ?', [$since]);
$locked = (int)val("SELECT COUNT(*) FROM users WHERE locked_until IS NOT NULL AND locked_until > ?", [now()]);
$log = BASE_PATH . '/storage/logs/php-error.log';
$errs = !tenant() && is_file($log) ? count(array_filter(array_slice(file($log, FILE_IGNORE_NEW_LINES) ?: [], -500), fn($l) => str_contains($l, 'PHP ') && str_contains($l, date('d-M-Y')))) : 0;
echo '<div class="kpis">' . kpi('Active in the last 15 min', num($active), 'people doing something', 'info') . kpi('Sign-ins', num($signins), '', 'ok') . kpi('Failed sign-ins', num($failed), '', $failed > 10 ? 'bad' : ($failed ? 'warn' : 'ok'))
    . kpi('Actions recorded', num($actions)) . kpi('Accounts locked now', num($locked), '', $locked ? 'warn' : 'ok') . (tenant() ? '' : kpi('Technical errors today', num($errs), '', $errs ? 'bad' : 'ok')) . '</div>';

$mods = rows('SELECT module, COUNT(*) AS n FROM audit_logs WHERE at >= ? GROUP BY module ORDER BY n DESC LIMIT 10', [$since]);
$users = rows('SELECT COALESCE(username, \'system\') AS username, COUNT(*) AS n, MAX(at) AS last FROM audit_logs WHERE at >= ? GROUP BY username ORDER BY n DESC LIMIT 10', [$since]);
echo '<div class="grid g2"><div class="card"><h2>Busiest modules</h2>';
echo Charts::hbars(array_map(fn($r) => ['label' => $r['module'], 'value' => (int)$r['n']], $mods), ['label' => 'Actions by module', 'fmt' => fn($v) => num((int)$v), 'empty' => 'No activity in this period.']);
echo '</div><div class="card"><h2>Most active people</h2>';
data_table(['username' => 'User', 'n' => ['Actions', 'num'], 'last' => ['Last action', 'dt']], $users, ['class' => 'nofilter', 'empty' => 'No activity in this period.']);
echo '</div></div>';

echo '<div class="card"><div class="card-h"><h2>Sign-ins and failures</h2>' . (can('security.monitor') ? btn('Security monitoring', url('security')) : '') . '</div>';
data_table(['at' => ['When', 'dt'], 'username' => 'User', 'ip' => 'IP address', 'success' => ['Result', fn($r) => $r['success'] ? 'signed in' : '<b class="ico-bad">failed</b>'], 'reason' => 'Note'],
    rows('SELECT * FROM login_events WHERE at >= ? ORDER BY id DESC LIMIT 25', [$since]), ['class' => 'nofilter', 'empty' => 'No sign-ins in this period.']);
echo '</div>';

echo '<div class="card"><div class="card-h"><h2>Latest actions</h2>' . btn('Audit trail', url('audit')) . '</div>';
data_table(['at' => ['When', 'dt'], 'username' => 'User', 'module' => 'Module', 'action' => 'Action', 'ip' => 'IP address'],
    rows('SELECT * FROM audit_logs WHERE at >= ? ORDER BY id DESC LIMIT 25', [$since]), ['class' => 'nofilter', 'empty' => 'No activity in this period.']);
echo '</div>';
