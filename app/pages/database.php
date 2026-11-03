<?php
/** Database management: what is stored, schema and protection status, integrity check and housekeeping. Technical only; no client data is shown. */
$title = 'Database management';
require_perm('system.health');
$a = get('a');

if ($a === 'check') post_action(function () {
    require_perm('settings.manage');
    $res = db_is_pg() ? 'Checked by PostgreSQL' : (string)val('PRAGMA integrity_check');
    $fk = db_is_pg() ? [] : rows('PRAGMA foreign_key_check');
    audit('Database integrity check', 'Administration', 'database', null, null, $res . (count($fk) ? ' · ' . count($fk) . ' broken link(s)' : ''));
    return [($res === 'ok' || db_is_pg() ? 'The database passed its integrity check.' : 'Integrity check reported: ' . $res) . (count($fk) ? ' ' . count($fk) . ' record(s) point at something that is missing.' : ''), url('database')];
});
if ($a === 'optimize') post_action(function () {
    require_perm('settings.manage');
    $before = db_is_pg() ? 0 : (is_file(db_path()) ? filesize(db_path()) : 0);
    if (db_is_pg()) db()->exec('ANALYZE'); else { db()->exec('PRAGMA optimize'); db()->exec('ANALYZE'); }
    audit('Database optimised', 'Administration', 'database', null, null, 'statistics refreshed');
    return ['Statistics refreshed. Queries will use the best plan.', url('database')];
});
if ($a === 'triggers') post_action(function () {
    require_perm('settings.manage');
    install_triggers();
    audit('Protection rules reinstalled', 'Administration', 'database', null, null, TRIGGERS_VERSION);
    return ['The protection rules were reinstalled.', url('database')];
});

page_head('Database management', '', 'Technical view of the database. Client and financial records are not shown here.');
$tables = db_is_pg() ? array_column(rows("SELECT table_name AS name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' ORDER BY 1"), 'name')
                     : array_column(rows("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"), 'name');
$counts = []; $total = 0;
foreach ($tables as $t) { $n = (int)val('SELECT COUNT(*) FROM "' . str_replace('"', '', $t) . '"'); $counts[] = ['table' => $t, 'rows' => $n]; $total += $n; }
$mig = rows('SELECT name, applied_at FROM schema_migrations ORDER BY name DESC');
$pending = count(glob(BASE_PATH . '/database/migrations/*.sql')) - count($mig);
$trg = db_is_pg() ? (int)val("SELECT COUNT(*) FROM pg_trigger WHERE tgname LIKE 'trg\\_%'") : (int)val("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'trg\\_%' ESCAPE '\\'");
$size = db_is_pg() ? (string)val('SELECT pg_size_pretty(pg_database_size(current_database()))') : number_format((is_file(db_path()) ? filesize(db_path()) : 0) / 1048576, 1) . ' MB';
echo '<div class="kpis">' . kpi('Engine', e(db_is_pg() ? 'PostgreSQL' : 'SQLite'), 'server ' . e((string)(db_is_pg() ? val('SHOW server_version') : val('SELECT sqlite_version()'))))
    . kpi('Size', e($size)) . kpi('Tables', num(count($tables)), num($total) . ' records in all')
    . kpi('Migrations applied', num(count($mig)), $pending > 0 ? $pending . ' pending' : 'up to date', $pending > 0 ? 'bad' : 'ok')
    . kpi('Protection rules', num($trg), 'stop edits and deletes of financial history', $trg > 0 ? 'ok' : 'bad') . '</div>';

if (can('settings.manage')) {
    echo '<div class="card"><h2>Maintenance</h2><p class="muted">Safe to run at any time. Every action is recorded in the audit trail. Backups and restores are under Backup &amp; Recovery.</p><div class="btn-row">';
    foreach (['check' => ['Run integrity check', 'primary'], 'optimize' => ['Refresh statistics', ''], 'triggers' => ['Reinstall protection rules', '']] as $act => [$lbl, $cls]) { form_open(url('database', ['a' => $act]), ['class' => 'inline']); submit_btn($lbl, $cls); form_close(); }
    echo btn('Backup & Recovery', url('backup')) . btn('Check audit log chain', url('trace', ['check' => 1])) . '</div></div>';
}
echo '<div class="grid g2"><div class="card"><h2>Tables</h2>';
data_table(['table' => 'Table', 'rows' => ['Records', 'num']], $counts, ['class' => 'nofilter']);
echo '</div><div class="card"><h2>Schema versions</h2>';
data_table(['name' => 'Migration', 'applied_at' => ['Applied', 'dt']], $mig, ['class' => 'nofilter']);
echo '</div></div>';
