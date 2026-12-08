<?php
/**
 * Builds the throw-away database the HTTP flow test expects: a fresh installation (no business day open yet) with a Gulu branch.
 *
 *   BONO_DB=/tmp/flows.sqlite php tests/make_flow_db.php
 *   BONO_DB=/tmp/flows.sqlite php -S 127.0.0.1:8097 -t .          (second terminal)
 *   php tests/flows.php http://127.0.0.1:8097                      (siteadmin / Admin-pass-2026x)
 *
 * Set FLOW_SACCO=1 here AND for flows.php to check the same work in a SACCO.
 *
 * Never point it at a real database.
 */
if (PHP_SAPI !== 'cli') exit('CLI only');
if (!getenv('BONO_DB')) exit("Set BONO_DB to a new, empty file first.\n");
require __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/lib/ui.php';
$_SESSION = [];
migrate();
if (is_installed()) exit("That database is already installed; use a new file.\n");
install_system('Flow Test Finance', 'System Administrator', 'siteadmin', 'Admin-pass-2026x', 'Kampala Main', 'KLA');
create_branch('GLU', 'Gulu Branch', 'Gulu City');
set_setting('mfa_required_roles', '', null, false);
// FLOW_SACCO=1 runs the same flows as a SACCO (no borrowing multiple, so the loan steps are the same; savings rules are tested separately)
if (getenv('FLOW_SACCO')) { set_setting('institution_type', 'sacco', null, false); set_setting('sacco_loan_multiplier', '0', null, false); }
echo "Flow-test database ready.\n";
