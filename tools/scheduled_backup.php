<?php
/**
 * Takes a verified backup from the command line, so it happens on schedule whether or not anyone is signed in.
 *
 *   php tools/scheduled_backup.php            (Windows: Task Scheduler; Linux / Hostinger: cron)
 *
 * Exit code 0 = verified backup taken, 1 = failed (the reason is printed and recorded in Backup & Recovery).
 */
if (PHP_SAPI !== 'cli') exit('Run from the command line.');
require __DIR__ . '/../app/bootstrap.php';
migrate();
if (!is_installed()) { fwrite(STDERR, "The system is not installed yet.\n"); exit(1); }
$r = Backup::create('Scheduled');
echo ($r['ok'] ? 'Backup OK: ' . $r['file'] : 'Backup FAILED: ' . $r['message']) . "\n";
exit($r['ok'] ? 0 : 1);
