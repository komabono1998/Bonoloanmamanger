<?php
/** Public health probe for load balancers / uptime monitors. Reveals no records, users or configuration. */
$s = System::publicStatus();
http_response_code($s['status'] === 'down' ? 503 : 200);
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode($s);

// Uptime monitors call this every few minutes, so it also keeps backups running on quiet servers (after the reply is sent).
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
try { if (is_installed()) Backup::autoIfDue(); } catch (Throwable $e) { error_log('Automatic backup: ' . $e->getMessage()); }
