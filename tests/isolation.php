<?php
/**
 * Two organisations sign themselves up through the website and then try to reach each other's records.
 * Needs the same throw-away database as the flow test, and BONO_DB set for BOTH the server and this script:
 *
 *   BONO_DB=<new file> php tests/make_flow_db.php ; BONO_DB=<same file> php -S 127.0.0.1:8097 -t . ; BONO_DB=<same file> php tests/isolation.php http://127.0.0.1:8097
 *
 * Never run against real data.
 */
if (PHP_SAPI !== 'cli') exit('CLI only');
if (!getenv('BONO_DB')) exit("Set BONO_DB to the throw-away database the server is using.\n");
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/http.php';
$base = $argv[1] ?? 'http://127.0.0.1:8097';
$pass = 0; $fail = 0;
function step(string $name, bool $ok, string $info = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok   $name\n"; } else { $fail++; echo "  FAIL $name" . ($info !== '' ? "  -> $info" : '') . "\n"; }
}
$sfx = substr(md5((string)microtime(true)), 0, 4);
$pw = 'Harbour-Kite-58!x';

echo "== Two organisations sign themselves up\n";
$org = [];
foreach (['a' => 'Alpha Microfinance ' . $sfx, 'b' => 'Beta Savings ' . $sfx] as $k => $name) {
    $w = new Web($base);
    $w->get($w->url('register'));
    $w->submitByField('agree', ['name' => $name, 'full_name' => ucfirst($k) . ' Admin', 'username' => 'admin', 'password' => $pw, 'password2' => $pw, 'agree' => '1']);
    $t = row('SELECT * FROM tenants WHERE name = ?', [$name]);
    step("$name is created from the sign-up page and shown its code", $t && str_contains($w->body, (string)$t['org_code']), $w->flashText());
    if (!$t) exit(1);
    tenant_use($t); set_setting('mfa_required_roles', '', null, false); set_setting('setup_seen', '1', null, false); set_setting('mfa_enforced', '0', null, false); tenant_use(null);
    $w = new Web($base);
    step("$name: its administrator signs in with its code (both are called \"admin\")", $w->login('admin', $pw, '', $t['org_code']), $w->flashText());
    $client = ucfirst($k) . 'only Borrower ' . $sfx;
    $w->get($w->url('clients', ['a' => 'new']));
    $w->submit('a=save', ['full_name' => $client, 'gender' => 'Female', 'dob' => '1990-05-05', 'nin' => 'CM' . random_int(10000000, 99999999) . 'ZZ', 'phone' => '07' . random_int(10000000, 99999999), 'address' => 'Plot 1', 'district' => 'Gulu', 'occupation' => 'Trader', 'monthly_income' => '2,000,000', 'monthly_expenses' => '800,000']);
    $w->get($w->url('clients'));
    step("$name registers a client of its own", str_contains($w->body, $client), $w->flashText());
    $w->get($w->url('backup'));
    $w->submit('a=create');
    tenant_use($t);
    $backup = (string)val("SELECT file FROM backup_history WHERE status = 'Success' ORDER BY id DESC LIMIT 1");
    $cid = (int)val('SELECT id FROM clients WHERE full_name = ?', [$client]);
    tenant_use(null);
    $org[$k] = ['t' => $t, 'w' => $w, 'client' => $client, 'cid' => $cid, 'backup' => $backup, 'name' => $name];
}

echo "== Each sees only its own\n";
foreach ([['a', 'b'], ['b', 'a']] as [$me, $other]) {
    $w = $org[$me]['w']; $o = $org[$other]; $n = $org[$me]['name'];
    $w->get($w->url('clients'));
    step("$n: the client list shows nothing of the other organisation", str_contains($w->body, $org[$me]['client']) && !str_contains($w->body, $o['client']));
    $w->get($w->url('search', ['q' => $o['client']]));
    step("$n: searching the other organisation's client by name finds no record", !preg_match('~<td[^>]*>[^<]*(<a[^>]*>)?' . preg_quote($o['client'], '~') . '~', $w->body));
    $w->get($w->url('clients', ['a' => 'view', 'id' => $o['cid']]));
    step("$n: opening the other's record number never shows the other's client", !str_contains($w->body, $o['client']));
    $w->get($w->url('users'));
    step("$n: the user list holds its own people only", str_contains($w->body, strtoupper($me) . ' Admin') && !str_contains($w->body, strtoupper($other) . ' Admin') && !str_contains($w->body, 'siteadmin'));
    $w->get($w->url('audit'));
    step("$n: the audit trail has nothing of the other organisation", !str_contains($w->body, $o['client']));
    if ($o['backup'] !== '' && $o['backup'] !== $org[$me]['backup']) {
        $w->get($w->url('backup', ['a' => 'download', 'file' => $o['backup']]));
        step("$n: the other organisation's backup cannot be downloaded", !str_starts_with($w->body, 'SQLite format') && str_contains($w->body, 'Backup file not found'));
    }
    $w->get($w->url('backup', ['a' => 'download', 'file' => '../t_' . $o['t']['slug'] . '/' . $o['backup']]));
    step("$n: nor by a folder path", !str_contains($w->body, $o['client']));
    $w->get($w->url('settings', ['tab' => 'security']));
    step("$n: no server folder settings are offered to an organisation", !str_contains($w->body, 'name="backup_dir"') && !str_contains($w->body, 'name="backup_copy_dir"'));
    $w->get($w->url('system'));
    step("$n: the server's error log is not shown to an organisation", $w->code === 200 && !str_contains($w->body, 'Recent technical errors'));
    $w->get($w->url('organisations'));
    step("$n: the platform's organisation list is closed to it", !str_contains($w->body, $o['name']));
}

echo "== A sign-in is good in one organisation only\n";
foreach ([['to the other organisation', $org['b']['t']['org_code']], ['to the main organisation', 'default']] as [$label, $code]) {
    $w = $org['a']['w'];
    $w->get($w->url('clients', ['org' => $code]));
    step("switching a signed-in browser $label asks for a sign-in", str_contains($w->title(), 'Sign in') && !str_contains($w->body, 'Borrower'), $w->title());
    $w = new Web($base); $org['a']['w'] = $w;
    $w->login('admin', $pw, '', $org['a']['t']['org_code']);
}
$w = new Web($base);
step('one organisation\'s password does not open another with the same username', (function () use ($w, $org, $pw) {
    tenant_use($org['b']['t']); q("UPDATE users SET password_hash = ? WHERE username = 'admin'", [password_hash('Different-Pass-41#q', PASSWORD_DEFAULT)]); tenant_use(null);
    return !$w->login('admin', $pw, '', $org['b']['t']['org_code']);
})());

echo "== Each organisation's own sign-in link\n";
$link = fn(Web $w): string => preg_match('~data-copy="(http[^"\n]*/\?org=[^"\n]+)"~', $w->body, $m) ? html_entity_decode($m[1]) : '';
$w = $org['a']['w'];
$w->get($w->url('users'));
$mine = $link($w);
step('the user list shows this organisation\'s own link', str_ends_with($mine, '/?org=' . $org['a']['t']['org_code']), $mine);
$w->get($w->url('users', ['a' => 'new']));
tenant_use($org['a']['t']); $hq = (int)val('SELECT MIN(id) FROM branches'); tenant_use(null);
$w->submit('a=create', ['full_name' => 'Linked Person', 'username' => 'linked', 'role' => 'Branch Manager', 'password' => 'Temporary-Pass-73!k', 'branches[]' => [$hq], 'primary_branch' => $hq]);
step('a new profile comes with the link and a message to send', $link($w) === $mine && str_contains($w->body, 'Your username: linked') && !str_contains($w->body, 'Temporary-Pass-73!k'), $w->flashText());
$p = new Web($base);
$p->get($mine);
step('the link opens that organisation\'s sign-in page, no code to type', str_contains($p->title(), 'Sign in') && str_contains($p->body, e($org['a']['name'])) && str_contains($p->body, 'id="org-field" hidden'), $p->lastUrl);
$p->submitByField('password', ['username' => 'linked', 'password' => 'Temporary-Pass-73!k']);
step('the new person signs in from the link', !str_contains($p->title(), 'Sign in') && !str_contains($p->body, 'Incorrect username'), $p->flashText());
$p = new Web($base);
$p->get($base . '/?org=' . rawurlencode((string)Tenancy::primaryCode()));
step('the main organisation has a link too', str_contains($p->body, 'Flow Test Finance') && !str_contains($p->body, 'not recognised'), $p->lastUrl);
$p = new Web($base);
$p->get($base . '/?org=NO-SUCH1');
step('a wrong link says so and names no organisation', str_contains($p->body, 'not recognised') && (bool)preg_match('~<h1[^>]*>Sign in</h1>~', $p->body), $p->title());

echo "== The scheduled backup covers every organisation\n";
$out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../tools/scheduled_backup.php'));
step('both new organisations and the main one are backed up', str_contains($out, $org['a']['name'] . ': Backup OK') && str_contains($out, $org['b']['name'] . ': Backup OK') && str_contains($out, 'Flow Test Finance: Backup OK') && !str_contains($out, 'FAILED'), trim($out));

echo "\nPassed: $pass   Failed: $fail\n";
db_close();
exit($fail ? 1 : 0);
