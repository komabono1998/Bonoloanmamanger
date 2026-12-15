<?php
/**
 * Scheduled backups for every organisation on this server. Run it hourly from cron (or the hosting panel's "Cron jobs"):
 *
 *   0 * * * *  php /path/to/app/tools/backup_cron.php >> /path/to/app/storage/logs/backup.log 2>&1
 *
 * Each organisation is backed up only when its last good backup is older than "Automatic backup" in Settings (default 24 h),
 * so running it more often costs nothing. Exit code 1 means at least one backup failed (most cron setups email that).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';

$failed = 0;
$run = function (string $label) use (&$failed): void {
    try {
        if (!is_installed()) { echo date('c') . " $label: not installed, skipped\n"; return; }
        $tried = Backup::autoIfDue();
        $r = $tried ? row('SELECT status, file, message FROM backup_history ORDER BY id DESC LIMIT 1') : null;
        if (!$tried) { echo date('c') . " $label: up to date (last backup " . (Backup::ageHours() ?? 'never') . " h ago)\n"; return; }
        if (($r['status'] ?? '') !== 'Success') $failed++;
        echo date('c') . " $label: " . ($r['status'] ?? '?') . ' ' . ($r['file'] ?? '') . ' ' . ($r['message'] ?? '') . "\n";
    } catch (Throwable $e) { $failed++; echo date('c') . " $label: ERROR " . $e->getMessage() . "\n"; }
};

$run('primary');
foreach (Tenancy::all() as $t) {
    if (($t['status'] ?? '') !== 'active') continue;
    tenant_use($t);
    $run('org ' . $t['slug']);
}
tenant_use(null);
exit($failed ? 1 : 0);
