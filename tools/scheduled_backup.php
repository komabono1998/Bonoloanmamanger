<?php
/**
 * Takes a verified backup of EVERY organisation from the command line, so it happens on schedule whether or not anyone is signed in.
 *
 *   php tools/scheduled_backup.php            (Windows: Task Scheduler; Linux / Hostinger: cron)
 *
 * Each organisation is backed up into its own folder and recorded in its own Backup & Recovery page.
 * Exit code 0 = every backup taken and verified, 1 = at least one failed (the reason is printed).
 */
if (PHP_SAPI !== 'cli') exit('Run from the command line.');
require __DIR__ . '/../app/bootstrap.php';
migrate();
if (!is_installed()) { fwrite(STDERR, "The system is not installed yet.\n"); exit(1); }
$failed = 0;
// switched-off organisations are backed up too: their data is kept
foreach (array_merge([null], array_filter(Tenancy::all(), fn($t) => $t['status'] !== 'failed')) as $t) {
    try {
        tenant_use($t);
        if ($t) migrate();
        $name = business_name();
        $r = Backup::create('Scheduled');
    } catch (Throwable $e) {
        $name = $t['name'] ?? 'main organisation';
        $r = ['ok' => false, 'message' => $e->getMessage()];
    }
    if (!$r['ok']) $failed++;
    echo $name . ': ' . ($r['ok'] ? 'Backup OK: ' . $r['file'] : 'Backup FAILED: ' . $r['message']) . "\n";
}
tenant_use(null);
exit($failed ? 1 : 0);
