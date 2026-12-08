<?php
/**
 * End-to-end smoke flows over HTTP, as real users: an administrator creates a new profile for each role, the new people sign in
 * (forced password change), and each performs the work of their role through the actual screens and buttons.
 *
 *   php tests/flows.php http://127.0.0.1:8097 [admin_user admin_pass]
 *
 * Needs a throw-away database made by `php tests/make_flow_db.php` (a fresh install with a Gulu branch; administrator siteadmin). Never run against production.
 *   BONO_DB=<new file> php tests/make_flow_db.php ; BONO_DB=<same file> php -S 127.0.0.1:8097 -t . ; php tests/flows.php http://127.0.0.1:8097
 */
if (PHP_SAPI !== 'cli') exit('CLI only');
require __DIR__ . '/http.php';
$base = $argv[1] ?? 'http://127.0.0.1:8097';
$adminUser = $argv[2] ?? 'siteadmin'; $adminPass = $argv[3] ?? 'Admin-pass-2026x';
$sfx = '_' . substr(md5((string)microtime(true)), 0, 4);
$TEMP = 'Temp-pass-2026x'; $NEW = 'Brand-new-pass-77a';
$SACCO = (bool)getenv('FLOW_SACCO');   // the database was made with FLOW_SACCO=1: savings and shares are checked along the way
$pass = 0; $fail = 0; $failures = [];
function step(string $name, bool $ok, string $info = ''): void
{
    global $pass, $fail, $failures;
    if ($ok) { $pass++; echo "  ok   $name\n"; } else { $fail++; $failures[] = $name; echo "  FAIL $name" . ($info !== '' ? "  -> $info" : '') . "\n"; }
}
function flashOk(Web $w, string $needle = ''): bool
{
    foreach ($w->flash() as [$cls, $txt]) if ($cls === 'ok' && ($needle === '' || stripos($txt, $needle) !== false)) return true;
    return false;
}
function info(Web $w): string { return $w->lastUrl . ' ' . $w->flashText() . (preg_match('~<h2>Notice</h2><p>([^<]*)~', $w->body, $m) ? ' NOTICE: ' . $m[1] : ''); }

// ================================================================= A. the administrator creates a new profile for every role
echo "\n== Administrator creates new profiles\n";
$admin = new Web($base);
step('administrator signs in', $admin->login($adminUser, $adminPass), $admin->flashText());
$admin->get($admin->url('users', ['a' => 'new']));
preg_match('~name="branches\[\]" value="(\d+)"> Gulu~', $admin->body, $gm); $B = (int)($gm[1] ?? 0);
step('the new-user form offers the Gulu branch', $B > 0);
$people = []; foreach (['flo' => ['Flow Loan Officer', 'Loan Officer'], 'ffo' => ['Flow Finance Officer', 'Finance Officer'], 'fbm' => ['Flow Branch Manager', 'Branch Manager'], 'fcash' => ['Flow Cashier', 'Cashier'], 'ffm' => ['Flow Finance Manager', 'Finance Manager']] as $k => $v) $people[$k . $sfx] = $v;
foreach ($people as $u => [$name, $role]) {
    $admin->get($admin->url('users', ['a' => 'new']));
    $admin->submit('a=create', ['full_name' => $name, 'username' => $u, 'phone' => '0700000' . rand(100, 999), 'email' => "$u@example.test", 'role' => $role, 'password' => $TEMP, 'branches[]' => [(string)$B], 'primary_branch' => (string)$B, 'must_change' => '1']);
    step("administrator creates the $role profile ($u)", flashOk($admin, 'User created'), info($admin));
}
$admin->get($admin->url('users'));
step('the user list shows the new staff IDs', substr_count($admin->body, 'EF-S-') >= 5 || preg_match('~[A-Z]{2,6}-S-\d{4}~', $admin->body) === 1);

// ================================================================= each new person signs in
echo "\n== New profiles sign in\n";
$W = [];
foreach ($people as $u => [$name, $role]) {
    $W[$u] = new Web($base);
    $ok = $W[$u]->login($u, $TEMP, $NEW);
    step("$u: forced password change, then signed in", $ok, info($W[$u]));
    $W[$u]->get($W[$u]->url('dashboard'));
    step("$u: dashboard loads with an unlocked menu", $W[$u]->code === 200 && !str_contains($W[$u]->body, 'nav-link disabled') && str_contains($W[$u]->body, 'Good '), info($W[$u]));
}

// the Finance Officer starts the branch's business day
echo "
== Finance Officer: start the business day
";
$fo = $W['ffo' . $sfx];
$fo->get($fo->url('eod'));
$fo->submit('a=open', ['allow_nonworking' => '1']);
step('open the branch business day', flashOk($fo, 'open'), info($fo));

// ================================================================= B. loan officer: client -> application
echo "\n== Loan Officer: register a client and prepare a loan\n";
$lo = $W['flo' . $sfx];
$lo->get($lo->url('clients', ['a' => 'new']));
$nin = 'CM' . rand(10000000, 99999999) . 'ZZ';
$lo->submit('a=save', ['full_name' => 'Flow Client' . $sfx, 'gender' => 'Female', 'dob' => '1990-05-05', 'nin' => $nin, 'phone' => '07' . rand(10000000, 99999999), 'address' => 'Plot 1 Gulu', 'district' => 'Gulu', 'occupation' => 'Trader', 'monthly_income' => '2,000,000', 'monthly_expenses' => '800,000']);
step('register a client', flashOk($lo, 'registered'), info($lo));
preg_match('~[?&]id=(\d+)~', $lo->lastUrl, $m); $clientId = (int)($m[1] ?? 0);
step('the client profile opens', $clientId > 0 && str_contains(strip_tags($lo->body), 'Flow Client' . $sfx), info($lo));
foreach (['overview', 'loans', 'payments', 'guarantors', 'securities'] as $tab) { $lo->get($lo->url('clients', ['a' => 'view', 'id' => $clientId, 'tab' => $tab])); step("client profile tab: $tab", $lo->code === 200 && !str_contains($lo->body, 'Something went wrong'), info($lo)); }
$lo->get($lo->url('guarantors', ['a' => 'new']));
$lo->submit('a=save', ['surname' => 'Guarantor', 'first_name' => 'Flow', 'phone' => '07' . rand(10000000, 99999999), 'nin' => 'CF' . rand(10000000, 99999999) . 'GG', 'address' => 'Gulu', 'gender' => 'Male']);
step('register a guarantor', flashOk($lo, 'egistered') || flashOk($lo, 'saved') || flashOk($lo), info($lo));
$lo->get($lo->url('loans', ['a' => 'new']));
step('the new application offers a search to attach an existing client', str_contains($lo->body, 'data-client-q') && str_contains($lo->body, $SACCO ? 'Attach an existing member' : 'Attach an existing client'), info($lo));
$cl = json_decode($lo->get($lo->url('clientlookup', ['q' => 'Flow Client'])), true);
step('the client search finds the existing client', is_array($cl) && count($cl) >= 1 && str_contains($cl[0]['name'], 'Flow Client') && str_contains($cl[0]['url'], 'client_id='), json_encode($cl));
$dist = json_decode($lo->get($lo->url('geo', ['level' => 'district'])), true);
step('the address drop-down lists the districts of Uganda', is_array($dist) && count($dist) >= 130 && in_array('Gulu', $dist, true) && in_array('Wakiso', $dist, true), 'count ' . count((array)$dist));
$cty = json_decode($lo->get($lo->url('geo', ['level' => 'county', 'district' => 'Gulu'])), true);
$sub = is_array($cty) && $cty ? json_decode($lo->get($lo->url('geo', ['level' => 'subcounty', 'district' => 'Gulu', 'county' => $cty[0]])), true) : [];
$par = !empty($sub) ? json_decode($lo->get($lo->url('geo', ['level' => 'parish', 'district' => 'Gulu', 'county' => $cty[0], 'subcounty' => $sub[0]])), true) : [];
$vil = !empty($par) ? json_decode($lo->get($lo->url('geo', ['level' => 'village', 'district' => 'Gulu', 'county' => $cty[0], 'subcounty' => $sub[0], 'parish' => $par[0]])), true) : [];
step('Gulu opens down to counties, sub-counties, parishes and villages', !empty($cty) && !empty($sub) && !empty($par) && !empty($vil), json_encode([count((array)$cty), count((array)$sub), count((array)$par), count((array)$vil)]));
$lo->get($lo->url('clients', ['a' => 'new']));
step('the client form has linked address drop-downs and a profession list', str_contains($lo->body, 'data-geo-level="district"') && str_contains($lo->body, 'data-geo-level="village"') && str_contains($lo->body, 'dl_professions') && str_contains($lo->body, 'Boda boda rider'), info($lo));
$lo->get($lo->url('dashboard'));
step('Guarantors is no longer a separate menu item', !preg_match('~class="nav-link[^"]*"[^>]*href="[^"]*p=guarantors"~', $lo->body), info($lo));
step('the page is ready for phones: theme colour, install manifest, phone menu search', str_contains($lo->body, 'name="theme-color"') && str_contains($lo->body, 'rel="manifest"') && str_contains($lo->body, 'side-search') && str_contains($lo->body, 'width=device-width'), info($lo));
$mf = json_decode($lo->get($lo->url('manifest')), true);
step('the web manifest lets a phone install the system to its home screen', is_array($mf) && ($mf['display'] ?? '') === 'standalone' && !empty($mf['name']) && !empty($mf['icons']), json_encode($mf));
$admin->get($admin->url('users'));
step('tables carry a label on every value so a phone can show them as cards', substr_count($admin->body, 'data-label="') >= 10, info($admin));
$lo->get($lo->url('loans', ['a' => 'new', 'client_id' => $clientId]));
$lo->submit('a=save', ['client_id' => (string)$clientId, 'amount_requested' => '1,000,000', 'period_months' => '1', 'purpose' => 'Stock', 'monthly_income' => '2,000,000', 'monthly_expenses' => '800,000', 'frequency' => 'monthly']);
step('create a loan application (draft)', flashOk($lo), info($lo));
preg_match('~[?&]id=(\d+)~', $lo->lastUrl, $m); $loanId = (int)($m[1] ?? 0);
step('the loan page opens', $loanId > 0 && str_contains($lo->body, 'BLM-'), info($lo));
$forms = array_map(fn($f) => $f['action'], $lo->forms());
echo '       loan page forms: ' . implode(' | ', $forms) . "\n";

$lo->submit('a=submit');
step('the submission is refused until the client KYC is verified', str_contains($lo->flashText(), 'cannot be submitted yet') && str_contains($lo->flashText(), 'National ID'), info($lo));
$lo->get($lo->url('loan', ['id' => $loanId]));
step('the loan page shows the stage tracker with the blocking reason', str_contains($lo->body, 'Application workflow') && str_contains($lo->body, 'wf-issues'), info($lo));
$kycPng = sys_get_temp_dir() . '/flow_kyc_' . getmypid() . '.png'; file_put_contents($kycPng, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
$lo->get($lo->url('clients', ['a' => 'view', 'id' => $clientId, 'tab' => 'kyc']));
step('the client KYC tab lists the required document', str_contains($lo->body, 'National ID') && str_contains($lo->body, 'Client KYC profile'), info($lo));
$lo->submit('a=kyc_upload', ['kind' => 'national_id', 'doc' => new CURLFile($kycPng, 'image/png', 'national_id.png')]);
step('the loan officer uploads the national ID', flashOk($lo, 'awaits verification'), info($lo));
$lo->get($lo->url('clients', ['a' => 'view', 'id' => $clientId, 'tab' => 'kyc']));
step('the loan officer cannot verify documents', !str_contains($lo->body, 'a=kyc_doc'), info($lo));
$bmk = $W['fbm' . $sfx];
$fo->get($fo->url('clients', ['a' => 'view', 'id' => $clientId, 'tab' => 'kyc']));
step('in the two-role process the Finance Officer does not verify KYC', !str_contains($fo->body, 'a=kyc_doc') && !str_contains($fo->body, 'a=kyc_verify'), info($fo));
$bmk->get($bmk->url('clients', ['a' => 'view', 'id' => $clientId, 'tab' => 'kyc']));
$bmk->submitWhere('a=kyc_doc', [], ['decision' => 'verify']);
step('the Branch Manager verifies the document', flashOk($bmk, 'verified'), info($bmk));
$bmk->submit('a=kyc_verify', ['decision' => 'verify', 'note' => 'ID checked']);
step('the Branch Manager verifies the client KYC profile', flashOk($bmk, 'verified'), info($bmk));
@unlink($kycPng);
$lo->get($lo->url('loan', ['id' => $loanId]));
step('the tracker now shows the KYC stage complete', str_contains($lo->body, 'wf-s done'), info($lo));
if ($SACCO) {
    echo "\n== SACCO: savings, shares and the borrowing limit\n";
    $admin->get($admin->url('settings', ['tab' => 'sacco']));
    $admin->submitByField('sacco_loan_multiplier', ['sacco_loan_multiplier' => '3']);
    step('the administrator sets members to borrow up to 3 times their money', flashOk($admin), info($admin));
    $cs = $W['fcash' . $sfx];
    $take = function (Web $w, string $what, string $amount, string $method, string $ref = '') use ($clientId) {
        $w->get($w->url('savings', ['id' => $clientId]));
        $w->submit('a=post', ['what' => $what, 'amount' => $amount, 'method' => $method, 'reference' => $ref]);
    };
    $take($cs, 'savings:deposit', '200,000', 'Mobile Money', 'MM-S1' . $sfx);
    step('the cashier records a savings deposit by mobile money', flashOk($cs, 'recorded'), info($cs));
    $lo->get($lo->url('loan', ['id' => $loanId]));
    $lo->submit('a=submit');
    step('a loan above the member\'s limit cannot be submitted', str_contains($lo->flashText(), 'above the member'), info($lo));
    $take($cs, 'shares:deposit', '150,000', 'Mobile Money', 'MM-S2' . $sfx);
    step('the member buys shares', flashOk($cs, 'recorded'), info($cs));
    $take($cs, 'savings:deposit', '10,000', 'Mobile Money', 'MM-S2' . $sfx);
    step('the same mobile money reference cannot be used twice', str_contains($cs->flashText(), 'already been recorded'), info($cs));
    $lo->get($lo->url('loan', ['id' => $loanId]));
}
$lo->submit('a=submit');
step('submit the application for review', flashOk($lo), info($lo));
if ($SACCO) {
    $lo->get($lo->url('assessment', ['id' => $loanId]));
    step('a SACCO has no credit assessment screen', $lo->code === 404, info($lo));
    $lo->get($lo->url('securities'));
    step('nor a securities register', $lo->code === 404, info($lo));
    $lo->get($lo->url('loan', ['id' => $loanId]));
    step('the loan file shows neither step', $lo->code === 200 && !str_contains($lo->body, 'Credit assessment') && !str_contains($lo->body, 'Collateral'), info($lo));
} else {
$lo->get($lo->url('assessment', ['id' => $loanId]));
step('the credit assessment page opens', $lo->code === 200 && !str_contains($lo->body, 'Something went wrong'), info($lo));
echo '       assessment forms: ' . implode(' | ', array_map(fn($f) => $f['action'] . ' {' . implode(',', $f['names']) . '}', $lo->forms())) . "\n";

$lo->submit('p=assessment&id=' . $loanId, ['recommendation' => 'Approve', 'recommended_amount' => '1,000,000', 'income' => '2,000,000', 'expenses' => '800,000', 'existing_obligations' => '0']);
step('record the credit assessment and recommendation', flashOk($lo), info($lo));
}

// ================================================================= C. branch manager approves
echo "\n== Branch Manager: approve the application\n";
$bm = $W['fbm' . $sfx];
$bm->get($bm->url('approvals'));
step('the approvals queue lists the application', $bm->code === 200 && str_contains($bm->body, 'Flow Client'), info($bm));
foreach (['documents' => 'Documents attached', 'guarantors' => 'Guarantors'] + ($SACCO ? [] : ['security' => 'Security']) as $rt => $rl) {
    $bm->get($bm->url('approvals', ['id' => $loanId, 'rtab' => $rt]));
    step("the review has a tab to check: $rl", $bm->code === 200 && str_contains($bm->body, $rl) && str_contains($bm->body, 'rtab=decision') === false && !str_contains($bm->body, 'Something went wrong'), info($bm));
}
$bm->get($bm->url('approvals', ['id' => $loanId]));
step('the approval screen opens', $bm->code === 200 && !str_contains($bm->body, 'Something went wrong'), info($bm));
$bm->submitByField('approved_principal', ['approved_principal' => '1,000,000', 'months' => '1', 'rate_pct' => '20', 'processing_pct' => '3']);
step('approve the loan', flashOk($bm), info($bm));
$bm->get($bm->url('loan', ['id' => $loanId]));
step('the approved loan shows status Approved', str_contains($bm->body, 'Approved'), info($bm));
function schedFiles(Web $w, int $loanId, string $kind): void
{
    $sigs = ['pdf' => '%PDF', 'xlsx' => 'PK', 'xls' => '<', 'doc' => '<', 'csv' => '', 'json' => '{'];
    foreach ($sigs as $f => $sig) {
        $ch = curl_init($w->url('export', ['kind' => 'schedule', 'id' => $loanId, 'format' => $f]));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEFILE => $w->jar, CURLOPT_FOLLOWLOCATION => true]);
        $resp = (string)curl_exec($ch); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
        $body = substr($resp, $hs);
        step("$kind schedule downloads as $f", preg_match('~Content-Disposition: attachment; filename="Repayment_Schedule_BLM[^"]*' . $kind . '_[^"]+\.' . $f . '"~i', $resp) === 1 && ($sig === '' ? strlen($body) > 50 : str_starts_with(ltrim($body, "ï»¿"), $sig)) && ($f === 'xlsx' || $f === 'pdf' || str_contains($body, '1,000,000') || str_contains($body, '1000000') || str_contains($body, '1 000 000')), $f . ' ' . substr($body, 0, 80));
    }
}
schedFiles($bm, $loanId, 'projected');
$bm->get($bm->url('loan', ['id' => $loanId, 'tab' => 'schedule']));
step('the approved loan already has a Projected repayment schedule with a download menu', str_contains($bm->body, 'Projected') && str_contains($bm->body, 'Download'), info($bm));
echo '       loan forms (manager): ' . implode(' | ', array_map(fn($f) => $f['action'] . ' {' . implode(',', $f['names']) . '}', $bm->forms())) . "\n";
$cash = $W['fcash' . $sfx];
$cash->get($cash->url('till'));
step('the cashier till page opens', $cash->code === 200 && !str_contains($cash->body, 'Something went wrong'), info($cash));
echo '       till forms: ' . implode(' | ', array_map(fn($f) => $f['action'] . ' {' . implode(',', $f['names']) . '}', $cash->forms())) . "\n";
$bm->get($bm->url('loan', ['id' => $loanId]));
$bm->submit('a=accept', ['decision' => 'accept', 'note' => 'accepted in branch']);
step('record the client\'s acceptance of the offer', flashOk($bm, 'acceptance'), info($bm));
$cash->get($cash->url('disbursements', ['id' => $loanId]));
step('in the two-role process the Cashier cannot release loans', $cash->code === 403 || !str_contains($cash->body, 'authorized_by'), info($cash));
$admin->get($admin->url('process'));
step('the administrator opens Loan Process Roles', $admin->code === 200 && str_contains($admin->body, 'Who does what') && str_contains($admin->body, 'Two roles: Loan Officer + Branch Manager'), info($admin));
$admin->submitWhere('a=preset', ['preset' => 'separate']);
step('the administrator switches to separated duties (cashier releases funds)', flashOk($admin, 'Profile applied'), info($admin));
$cash->get($cash->url('till'));
$cash->submit('a=open', ['opening_float' => '5,000,000', 'confirmed' => '1']);
step('the cashier opens a till with an opening float', flashOk($cash), info($cash));
$cash->get($cash->url('disbursements', ['id' => $loanId]));
step('the disbursement screen opens', $cash->code === 200 && !str_contains($cash->body, 'Something went wrong'), info($cash));
$cash->submitByField('authorized_by', ['authorized_by' => (string)$cash->optionValue('Flow Branch Manager'), 'doc_verified' => '1', 'client_ack' => '1', 'method' => 'Cash']);
step('the cashier releases the approved loan (voucher issued)', str_contains($cash->lastUrl, 'doc=voucher') || flashOk($cash, 'disbursed'), info($cash));
$bm->get($bm->url('loan', ['id' => $loanId]));
step('the loan is now Active with a repayment schedule', str_contains($bm->body, 'Active') && str_contains($bm->body, 'Repayment schedule'), info($bm));
schedFiles($bm, $loanId, 'final');
$admin->get($admin->url('process'));
$admin->submitWhere('a=preset', ['preset' => 'two_role']);
step('the administrator returns to the two-role process', flashOk($admin, 'Profile applied'), info($admin));

// ================================================================= D. collections
echo "\n== Cashier: receive a repayment\n";
$cash->get($cash->url('payments', ['loan_id' => $loanId]));
step('the payment screen opens for the loan', $cash->code === 200 && !str_contains($cash->body, 'Something went wrong'), info($cash));
$cash->submit('a=pay', ['amount' => '300,000', 'method' => 'Cash']);
step('record a cash repayment', flashOk($cash) || str_contains($cash->lastUrl, 'receipt'), info($cash));
$cash->get($cash->url('receipts'));
step('the receipt register lists the receipt', $cash->code === 200 && str_contains($cash->body, 'Flow Client'), info($cash));
$cash->get($cash->url('till'));
echo '       till forms (open session): ' . implode(' | ', array_map(fn($f) => $f['action'] . ' {' . implode(',', $f['names']) . '}', $cash->forms())) . "\n";
foreach (['sessions', 'transfers', 'movements'] as $tb) { $cash->get($cash->url('till', ['tab' => $tb])); step("till tab: $tb", $cash->code === 200 && !str_contains($cash->body, 'Something went wrong'), info($cash)); }
$cash->get($cash->url('cashbook', ['tab' => 'new']));
$cash->submit('a=add', ['description' => 'Stationery', 'amount' => '20,000', 'method' => 'Cash', 'category_id' => (string)$cash->optionValue('Stationery')]);
step('record a small expense', flashOk($cash), info($cash));
if ($SACCO) {
    echo "\n== SACCO: cash savings through the till\n";
    $tillNow = function () use ($cash): int { $cash->get($cash->url('till')); preg_match('~Expected[^0-9]{0,80}([\d,]{5,})~s', strip_tags($cash->body), $x); return (int)str_replace(',', '', $x[1] ?? '0'); };
    $before = $tillNow();
    $take($cash, 'savings:deposit', '50,000', 'Cash');
    step('a cash deposit goes into the open till', flashOk($cash, 'recorded'), info($cash));
    $take($cash, 'savings:withdrawal', '500,000', 'Cash');
    step('savings that secure a loan cannot be withdrawn', str_contains($cash->flashText(), 'can be withdrawn'), info($cash));
    $take($cash, 'shares:withdrawal', '10,000', 'Cash');
    step('shares are not refunded while the member has a loan', str_contains($cash->flashText(), 'cannot be refunded'), info($cash));
    $take($cash, 'savings:withdrawal', '40,000', 'Cash');
    step('a withdrawal within what is free is paid from the till', flashOk($cash, 'recorded'), info($cash));
    $take($cash, 'savings:deposit', '15,000', 'Cash');
    $mistake = flashOk($cash, 'recorded');
    $cash->get($cash->url('savings', ['id' => $clientId]));
    step('the cashier is offered no reversal', $mistake && !str_contains($cash->body, 'a=reverse'), info($cash));
    $bm->get($bm->url('savings', ['id' => $clientId]));
    $bm->submit('a=reverse', ['reason' => 'Posted to the wrong member']);   // the newest entry is listed first
    step('the Branch Manager reverses the mistaken deposit', flashOk($bm, 'reversed'), info($bm));
    step('the till holds exactly the net savings cash', $tillNow() - $before === 10000, 'moved ' . ($tillNow() - $before));
    foreach (['savings' => [$cash, 'Total savings'], 'members' => [$lo, 'Newest members'], 'lending' => [$bm, 'Member'], 'collections' => [$cash, 'Loan']] as $mk => [$who, $needle]) {
        $who->get($who->url('module', ['m' => $mk]));
        step("the $mk module dashboard opens", $who->code === 200 && str_contains($who->body, $needle) && !str_contains($who->body, 'could not be'), info($who));
    }
    $bm->get($bm->url('savings', ['id' => $clientId]));
    step('the member statement shows the balances', str_contains($bm->body, '210,000') && str_contains($bm->body, '150,000') && str_contains($bm->body, 'Statement'), info($bm));   // savings 200,000 + 50,000 - 40,000 + 15,000 - 15,000; shares 150,000
}
$cash->get($cash->url('till'));
preg_match('~Expected[^0-9]{0,80}([\d,]{5,})~s', strip_tags($cash->body), $em);
$expected = (int)str_replace(',', '', $em[1] ?? '0');
step('the till shows the expected cash', $expected > 0, 'expected text not found');
$sess = 0; foreach ($cash->forms() as $fm) if (isset($fm['fields']['session_id']) && str_contains($fm['action'], 'a=count')) $sess = (int)$fm['fields']['session_id'];
$cash->submit('a=count', ['counted' => number_format($expected)]);
step('count the till and submit it for reconciliation', flashOk($cash), info($cash));

echo "\n== Finance Officer: reconcile the till, prepare End-of-Day\n";
$fo = $W['ffo' . $sfx];
$fo->get($fo->url('till', ['tab' => 'sessions']));
step('the sessions list opens', $fo->code === 200 && !str_contains($fo->body, 'Something went wrong'), info($fo));
$fo->get($fo->url('till', ['tab' => 'sessions', 'session' => $sess]));
$fo->submit('a=reconcile', ['notes' => 'Count verified']);
step('approve the cashier reconciliation', flashOk($fo, 'reconciled'), info($fo));
$fo->get($fo->url('eod'));
step('the End-of-Day screen opens', $fo->code === 200 && !str_contains($fo->body, 'Something went wrong'), info($fo));
$fo->get($fo->url('eod'));
step('finance sees that End of Day is run by the System Administrator (no submit button)', str_contains($fo->body, 'run once, by the System Administrator') && !str_contains($fo->body, 'a=submit'), info($fo));

echo "
== System Administrator: back up, then run End of Day (one step, one place)
";
$admin->get($admin->url('eodsys'));
step('the End of Day page shows each branch with its system date', $admin->code === 200 && str_contains($admin->body, 'Run End of Day') && str_contains($admin->body, 'System date'), info($admin));
preg_match('~data-eod(?: data-participant="1")? data-branch="' . $B . '" data-date="([^"]+)" data-datelabel="[^"]*" data-url="([^"]+)" data-csrf="([^"]+)"~', $admin->body, $em);
step('a ready branch offers one Run End of Day button with a progress runner', count($em) === 4 && str_contains($admin->body, 'eod-bar') && str_contains($admin->body, 'data-eod-all'), info($admin));
$eodStep = function (string $phase) use ($admin, $em, $B) { $admin->req(html_entity_decode($em[2]), ['_csrf' => $em[3], 'branch' => (string)$B, 'date' => $em[1], 'phase' => $phase, 'notes' => 'flow test close']); return json_decode($admin->body, true) ?: ['ok' => false, 'message' => substr($admin->body, 0, 120)]; };
$r = $eodStep('close');
step('the day cannot be closed before the backup', !$r['ok'] && str_contains($r['message'], 'backup first'), json_encode($r));
$allOk = true; $trace = [];
foreach (['check', 'backup', 'close', 'ledger', 'closing_backup', 'next', 'done'] as $ph) { $r = $eodStep($ph); $trace[] = $ph . ':' . ($r['ok'] ? 'ok' : 'FAIL ' . $r['message']); if (!$r['ok']) $allOk = false; }
step('run End of Day step by step: backup, close, ledger, closing backup, next day, notice', $allOk, implode(' | ', $trace));
$admin->get($admin->url('eodsys'));
preg_match('~data-eod(?: data-participant="1")? data-branch="' . $B . '" data-date="([^"]+)"~', $admin->body, $nd);
step('the system date moved to the next working day straight after End of Day', !empty($nd[1]) && $nd[1] > $em[1], 'before ' . $em[1] . ' after ' . ($nd[1] ?? 'none'));
$admin->get($admin->url('eodsys'));
step('the administrator sees the reset panel', str_contains($admin->body, 'Reset the End-of-Day position'), info($admin));
$admin->submitWhere('a=reset', ['branch' => (string)$B], ['reason' => 'flow test: closed by mistake', 'confirm' => '1']);
step('the administrator resets the End-of-Day position after an error', flashOk($admin, 'position reset'), info($admin));
$admin->get($admin->url('eodsys'));
preg_match('~data-eod(?: data-participant="1")? data-branch="' . $B . '" data-date="([^"]+)"~', $admin->body, $rd);
step('the system date went back to the reopened day', !empty($rd[1]) && $rd[1] === $em[1], 'expected ' . $em[1] . ' got ' . ($rd[1] ?? 'none'));
$em[1] = $rd[1] ?? $em[1];
$allOk2 = true; $trace2 = [];
foreach (['check', 'backup', 'close', 'ledger', 'closing_backup', 'next', 'done'] as $ph) { $r = $eodStep($ph); if (!$r['ok']) { $allOk2 = false; $trace2[] = $ph . ': ' . $r['message']; } }
step('End of Day runs again cleanly after the reset', $allOk2, implode(' | ', $trace2));
$bmk->get($bmk->url('till', ['tab' => 'accounts']));
step('the Branch Manager sees the safe, bank and mobile account balances', $bmk->code === 200 && str_contains($bmk->body, 'Balances held outside the tills') && str_contains($bmk->body, 'Record an entry'), info($bmk));
$bmk->submit('a=fund', ['account_id' => (string)$bmk->optionValue('Bank Account'), 'kind' => 'opening', 'amount' => '5,000,000', 'reason' => 'Opening balance per statement']);
step('the Branch Manager records an opening bank balance', flashOk($bmk, 'Recorded') || str_contains($bmk->flashText(), 'ok'), info($bmk));
$bm->get($bm->url('eod'));
step('the branch manager sees the new system date and no approval step', $bm->code === 200 && !str_contains($bm->body, 'a=approve'), info($bm));
$bm->get($bm->url('dashboard'));
step('the system date is shown under the profile', str_contains($bm->body, 'System date'), info($bm));

// the General Ledger was posted by End of Day
$fo = $W['ffo' . $sfx];
$fo->get($fo->url('ledger'));
step('the Finance Officer opens the General Ledger and sees the chart of accounts', $fo->code === 200 && str_contains($fo->body, 'Loans Receivable'), info($fo));
$fo->get($fo->url('ledger', ['a' => 'journals', 'from' => '2000-01-01', 'to' => '2099-12-31']));
step('End of Day posted journals to the ledger', $fo->code === 200 && str_contains($fo->body, 'GL-0000'), info($fo));
if ($SACCO) {
    $fo->get($fo->url('ledger'));
    step('the ledger carries members\' savings and share capital', str_contains($fo->body, 'Members&#039; Savings') && str_contains($fo->body, 'Share Capital'), info($fo));
}
$fo->get($fo->url('reports', ['r' => 'FN-12']));
step('FN-12 shows the trial balance and it agrees', $fo->code === 200 && str_contains($fo->body, 'trial balance agrees'), info($fo));
$bm->get($bm->url('ledger'));
step('a Branch Manager has no General Ledger access', $bm->code === 403 || !str_contains($bm->body, 'Chart of accounts'), info($bm));

// ================================================================= the home screen of each profile
foreach ($W as $u => $web) {
    $web->get($web->url('home'));
    $ok = $web->code === 200 && str_contains($web->body, 'Needs your attention') && !str_contains($web->body, 'could not be') && str_contains($web->body, $SACCO ? '· SACCO' : '· Loan business');
    step("$u: the home screen is the " . ($SACCO ? 'SACCO' : 'loan business') . ' one', $ok, info($web));
}

// ================================================================= E. day-to-day screens for every profile
echo "\n== Every profile: the screens in their menu open and their filters work\n";
foreach ($W as $u => $web) {
    $web->get($web->url('home'));
    preg_match_all('~<a class="nav-link[^"]*" href="([^"]+)"~', $web->body, $mm);
    $bad = [];
    foreach (array_unique($mm[1]) as $h) {
        $h = html_entity_decode($h); if (str_contains($h, 'p=logout')) continue;
        $web->get($h);
        if ($web->code >= 400 || str_contains($web->body, 'Something went wrong') || preg_match('~<h2>Notice</h2><p>[^<]*(permission|does not exist)~', $web->body)) $bad[] = preg_replace('~^.*p=~', '', $h);
    }
    step("$u: all " . count(array_unique($mm[1])) . ' menu items open', !$bad, implode(', ', $bad));
}
$lo->get($lo->url('search', ['q' => 'Flow']));
step('global search finds the new client', str_contains($lo->body, 'Flow Client'), info($lo));
$lo->get($lo->url('reports'));
step('the Report Centre lists reports for the new Loan Officer', str_contains($lo->body, 'LP-02') && !str_contains($lo->body, 'FN-01'), info($lo));
foreach (['LP-02', 'CL-01', 'LA-01', 'AR-02', $SACCO ? 'GC-01' : 'GC-02'] as $rid) { $lo->get($lo->url('reports', ['r' => $rid])); step("report $rid opens", $lo->code === 200 && str_contains($lo->body, 'Generated by'), info($lo)); }
$admin->get($admin->url('settings', ['tab' => 'workflow']));
step('the loan workflow rules are configurable in Settings', $admin->code === 200 && str_contains($admin->body, 'Documents required before an application can be submitted') && str_contains($admin->body, 'wf_min_guarantors'), info($admin));
foreach (['pdf', 'xlsx', 'csv'] as $dlf) {
    $ch = curl_init($lo->url('export', ['kind' => 'report', 'format' => $dlf, 'r' => 'LP-02']));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEFILE => $lo->jar, CURLOPT_FOLLOWLOCATION => true]);
    $resp = (string)curl_exec($ch); curl_close($ch);
    step("downloading LP-02 as $dlf saves a file named after the report", preg_match('~Content-Disposition: attachment; filename="Active_Loans_Register_LP-02_[^"]+\.' . $dlf . '"~i', $resp) === 1, substr($resp, 0, 300));
}
$lo->get($lo->url('reports', ['r' => 'FN-01']));
step('a finance report is refused to the Loan Officer', $lo->code === 403, 'status ' . $lo->code);
$ffo = $W['ffo' . $sfx];
foreach (['CR-01', 'FN-01', 'EOD-03', 'CR-06'] as $rid) { $ffo->get($ffo->url('reports', ['r' => $rid])); step("finance report $rid opens", $ffo->code === 200 && str_contains($ffo->body, 'Generated by'), info($ffo)); }
$ffo->get($ffo->url('export', ['kind' => 'report', 'format' => 'csv', 'r' => 'CR-01']));
step('a permitted report exports to CSV', $ffo->code === 200 && (str_contains($ffo->body, 'Business date') || str_contains($ffo->body, 'Payments')), info($ffo));
foreach (['csv' => 'Business date', 'pdf' => '%PDF-1.4', 'xlsx' => 'PK', 'doc' => '<table>', 'json' => '"report"'] as $fmt => $sig) {
    $ffo->get($ffo->url('export', ['kind' => 'report', 'format' => $fmt, 'r' => 'CR-01', 'preset' => 'year']));
    step("download a report as " . strtoupper($fmt), $ffo->code === 200 && str_contains(substr($ffo->body, 0, 4000), $sig), 'status ' . $ffo->code . ' starts: ' . substr($ffo->body, 0, 60));
}
$ffo->get($ffo->url('reports', ['r' => 'CR-01', 'preset' => 'month', 'q' => 'zzz-nothing']));
step('report filters (period preset + text search) apply on screen', $ffo->code === 200 && str_contains($ffo->body, 'Text:') && str_contains($ffo->body, 'Showing 0 of') || str_contains($ffo->body, '0 row'), info($ffo));
$lo->get($lo->url('export', ['kind' => 'report', 'format' => 'pdf', 'r' => 'FN-01']));
step('a download of a report the profile does not have is refused', $lo->code !== 200 || !str_starts_with($lo->body, '%PDF'), 'status ' . $lo->code);

// ================================================================= F. administrator: settings, branches, users, report access, backup
echo "\n== Administrator: settings, branches, users, report access, backup\n";
$admin->get($admin->url('settings', ['tab' => 'business']));
$admin->submit('a=save', ['business_tagline' => 'Flow test tagline', 'business_address' => 'Plot 9, Test Road', 'business_phone' => '+256700000001', 'business_email' => 'info@flowtest.example']);
step('save the institution profile', flashOk($admin, 'Settings saved'), info($admin));
$admin->get($admin->url('settings', ['tab' => 'business']));
step('the profile page shows the saved address in the letterhead preview', str_contains($admin->body, 'Plot 9, Test Road'), info($admin));
$lo->get($lo->url('reports', ['r' => 'LP-02']));
step('reports now print the new address automatically', str_contains($lo->body, 'Plot 9, Test Road') && str_contains($lo->body, 'Flow test tagline'), info($lo));
$admin->get($admin->url('settings', ['tab' => 'lending']));
$admin->submit('a=save', ['interest_rate_pct' => '18']);
step('change the interest rate', flashOk($admin, 'Settings saved'), info($admin));
$admin->get($admin->url('settings', ['tab' => 'lending']));
step('the new interest rate is stored', str_contains($admin->body, 'value="18"'), info($admin));
foreach (['numbering', 'penalty', 'payments', 'eod', 'security', 'email'] as $tb) {
    $admin->get($admin->url('settings', ['tab' => $tb]));
    $admin->submit('a=save');
    step("save settings tab: $tb", flashOk($admin, 'Settings saved'), info($admin));
}
$admin->get($admin->url('settings', ['tab' => 'limits']));
$admin->submit('a=limits', ['limit[loan][1][0]' => '5,000,000', 'limit[expense][1][0]' => '500,000']);
step('set approval limits', flashOk($admin, 'limits saved'), info($admin));
$admin->get($admin->url('settings', ['tab' => 'calendar']));
$admin->submit('a=holiday', ['date' => date('Y-12-25'), 'note' => 'Christmas', 'branch_id' => '0']);
step('add a holiday', flashOk($admin, 'Calendar'), info($admin));
$admin->get($admin->url('branches', ['a' => 'new']));
$admin->submit('a=create', ['code' => 'MBL' . substr($sfx, 1, 2), 'name' => 'Mbale Branch' . $sfx, 'location' => 'Mbale', 'phone' => '0700111222', 'collection_target' => '10,000,000']);
step('create a new branch', flashOk($admin, 'Branch created'), info($admin));
$admin->get($admin->url('users'));
preg_match('~p=users&a=edit&id=(\d+)~', preg_replace('~&amp;~', '&', $admin->body), $um);
$flo = array_keys($people)[0]; $floId = 0;
foreach ($W as $u => $_) { }
if (preg_match_all('~<a href="([^"]*a=edit&amp;id=(\d+))">([^<]*)</a>~', $admin->body, $ul, PREG_SET_ORDER)) foreach ($ul as $x) if (str_contains($x[3], '-S-') && $floId === 0) { }
$admin->get($admin->url('users', ['a' => 'edit', 'id' => (int)($um[1] ?? 0)]));
step('open a user for editing', $admin->code === 200 && str_contains($admin->body, 'Individual permissions'), info($admin));
$editUrl = $admin->url('users', ['a' => 'edit', 'id' => (int)($um[1] ?? 0)]);
$admin->submitByField('staff_no', ['phone' => '0700999000']);
step('edit a user profile (all fields)', flashOk($admin, 'User updated'), info($admin));
$admin->get($editUrl);
$admin->submit('a=reset');
step('send a password reset link by email (logged when SMTP is not set)', flashOk($admin) || str_contains($admin->flashText(), 'mail'), info($admin));
$admin->get($editUrl);
$admin->submit('a=reports', ['reason' => 'flow test']);
step('save per-user report access', flashOk($admin, 'Report access saved'), info($admin));
$admin->get($admin->url('reportaccess'));
$admin->submit('a=save', ['reason' => 'flow test']);
step('save the report access matrix', flashOk($admin), info($admin));
$admin->get($admin->url('backup'));
$admin->submit('a=create');
step('take a backup now', flashOk($admin) || str_contains($admin->flashText(), 'ackup'), info($admin));
$admin->get($admin->url('eodsys'));
step('the End of Day & System Date page opens for the administrator', $admin->code === 200 && str_contains($admin->body, 'Run End of Day'), info($admin));
foreach (['audit', 'security', 'system', 'branches', 'users'] as $pg) { $admin->get($admin->url($pg)); step("administrator page: $pg", $admin->code === 200 && !str_contains($admin->body, 'Something went wrong'), info($admin)); }

// ================================================================= G. corrections, follow-up, collateral, files
echo "\n== Corrections, recovery follow-up, collateral and documents\n";
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$pngFile = sys_get_temp_dir() . '/flow_' . getmypid() . '.png'; file_put_contents($pngFile, $png);
$file = fn() => new CURLFile($pngFile, 'image/png', 'photo.png');
$lo->get($lo->url('account'));
$lo->submit('a=photo', ['photo' => $file()]);
step('upload my own profile photo', flashOk($lo, 'photo'), info($lo));
$lo->get($lo->url('dashboard'));
preg_match('~<img class="pfp"[^>]*src="([^"]+)"~', $lo->body, $pm);
$img = $pm ? $lo->get(html_entity_decode($pm[1])) : '';
step('the photo is served back (top-bar avatar)', $pm && str_starts_with($img, "\x89PNG"), $pm ? 'not an image' : 'no avatar image in the page');
$lo->get($lo->url('clients', ['a' => 'view', 'id' => $clientId, 'tab' => 'admin']));
$lo->submit('a=photo', ['photo' => $file()]);
step('upload a client photograph', flashOk($lo), info($lo));
// a second client and application, to exercise guarantor, collateral and document screens
$lo->get($lo->url('clients', ['a' => 'new']));
$lo->submit('a=save', ['full_name' => 'Second Client' . $sfx, 'gender' => 'Male', 'dob' => '1985-02-02', 'nin' => 'CM' . rand(10000000, 99999999) . 'QQ', 'phone' => '07' . rand(10000000, 99999999), 'address' => 'Gulu', 'monthly_income' => '1,500,000', 'monthly_expenses' => '500,000']);
preg_match('~[?&]id=(\d+)~', $lo->lastUrl, $m); $c2 = (int)($m[1] ?? 0);
$lo->get($lo->url('loans', ['a' => 'new', 'client_id' => $c2]));
$lo->submit('a=save', ['client_id' => (string)$c2, 'amount_requested' => '500,000', 'period_months' => '1', 'purpose' => 'Seeds', 'frequency' => 'monthly']);
preg_match('~[?&]id=(\d+)~', $lo->lastUrl, $m); $loan2 = (int)($m[1] ?? 0);
step('create a second application', $loan2 > 0 && flashOk($lo), info($lo));
$lo->get($lo->url('loan', ['id' => $loan2, 'tab' => 'guarantors']));
$gid = $lo->optionValue('Guarantor');
$lo->submit('a=link_guarantor', ['guarantor_id' => (string)$gid, 'guarantee_amount' => '500,000', 'declaration_accepted' => '1']);
step('link a guarantor to the application', flashOk($lo), info($lo));
if (!$SACCO) {
$lo->get($lo->url('loan', ['id' => $loan2, 'tab' => 'securities']));
$lo->submit('a=add_security', ['type' => 'Land title', 'description' => 'Plot 12 Gulu', 'est_value' => '3,000,000', 'owner_type' => 'Client']);
step('record collateral', flashOk($lo), info($lo));
}
$lo->get($lo->url('loan', ['id' => $loan2, 'tab' => 'documents']));
$lo->submit('a=upload', ['doc' => $file(), 'kind' => 'application_form']);
step('upload an application document', flashOk($lo), info($lo));
$lo->get($lo->url('loan', ['id' => $loan2, 'tab' => 'documents']));
step('the uploaded document is listed and downloadable', str_contains($lo->body, 'photo.png'), info($lo));
$lo->get($lo->url('loan', ['id' => $loan2]));
$lo->submit('a=cancel', ['reason' => 'client withdrew']);
step('cancel an application with a reason', flashOk($lo), info($lo));
// a new profile created WITH a photo: the person still has to choose a password, and the photo must show on that very first screen
$admin->get($admin->url('users', ['a' => 'new']));
$admin->submit('a=create', ['full_name' => 'Photo Person', 'username' => 'fphoto' . $sfx, 'phone' => '0700123456', 'email' => 'fphoto' . $sfx . '@example.test', 'role' => 'Loan Officer', 'password' => $TEMP, 'branches[]' => [(string)$B], 'primary_branch' => (string)$B, 'must_change' => '1', 'photo' => $file()]);
step('create a profile together with a photo', flashOk($admin, 'User created'), info($admin));
$ph = new Web($base);
$ph->login('fphoto' . $sfx, $TEMP);
step('first sign-in: every module is active, with a reminder to choose a password', str_contains($ph->body, 'pw-remind') && !str_contains($ph->body, 'nav-link disabled') && str_contains($ph->body, 'home-jobs') && str_contains($ph->body, 'p=dashboard'), info($ph));
$ph->get($ph->url('clients'));
step('the new profile can open Clients straight away', $ph->code === 200 && str_contains($ph->body, $SACCO ? 'Members' : 'Clients') && !str_contains($ph->title(), 'My account'), info($ph));
preg_match('~<img class="pfp"[^>]*src="([^"]+)"~', $ph->body, $pm);
$img = $pm ? $ph->get(html_entity_decode($pm[1])) : '';
step('the photo already loads on that first screen', $pm && str_starts_with($img, "\x89PNG"), $pm ? 'not an image (redirected?)' : 'no photo in the page');
@unlink($pngFile);

// ================================================================= access control is enforced on the server
echo "\n== Access control: the server refuses what a role may not do, whatever the screen shows\n";
$roleWeb = ['Loan Officer' => $W['flo' . $sfx], 'Finance Officer' => $W['ffo' . $sfx], 'Branch Manager' => $W['fbm' . $sfx], 'Cashier' => $W['fcash' . $sfx]];
foreach ($roleWeb as $role => $w) {
    foreach (in_array($role, ['Loan Officer', 'Cashier'], true) ? ['users', 'settings', 'security', 'backup'] : ['users', 'security'] as $page) {
        $w->get($w->url($page));
        step("$role is refused the $page page (HTTP 403)", $w->code === 403, 'status ' . $w->code);
    }
}
// a forged request: the button is not on the screen, but the request is sent anyway
$lo = $roleWeb['Loan Officer'];
$lo->get($lo->url('account'));
$tok = preg_match('~name="_csrf" value="([^"]+)"~', $lo->body, $tm) ? $tm[1] : '';
step('the Loan Officer has a valid form token to forge with', $tok !== '');
$lo->req($lo->url('users', ['a' => 'create']), ['_csrf' => $tok, 'full_name' => 'Forged Admin', 'username' => 'forged' . $sfx, 'role' => 'System Administrator', 'password' => 'Forged-pass-77a!']);
step('a forged "create user" request from a Loan Officer is refused', $lo->code === 403, 'status ' . $lo->code);
$admin->get($admin->url('users'));
step('and no such user exists', !str_contains($admin->body, 'forged' . $sfx));
$lo->req($lo->url('settings', ['tab' => 'security']), ['_csrf' => $tok, 'session_timeout_min' => '480']);
step('a forged settings change from a Loan Officer is refused', $lo->code === 403, 'status ' . $lo->code);
$cash = $roleWeb['Cashier'];
$cash->get($cash->url('account'));
$cash->req($cash->url('users', ['a' => 'setstatus', 'id' => 1]), ['_csrf' => preg_match('~name="_csrf" value="([^"]+)"~', $cash->body, $tm) ? $tm[1] : '', 'to' => 'inactive']);
step('a forged "deactivate user" request from a Cashier is refused', $cash->code === 403, 'status ' . $cash->code);

// the administrator ends a session, then deactivates the account
$admin->get($admin->url('users'));
preg_match_all('~a=edit&(?:amp;)?id=(\d+)~', $admin->body, $im);
$cid = 0; foreach (array_unique($im[1]) as $try) { $admin->get($admin->url('users', ['a' => 'edit', 'id' => $try])); if (str_contains($admin->body, '@fcash' . $sfx)) { $cid = (int)$try; break; } }
step('the user list shows the Cashier', $cid > 0);
$admin->get($admin->url('users', ['a' => 'edit', 'id' => $cid]));
step('the user page shows sign-in history and the sign-out control', str_contains($admin->body, 'Sign-in history') && str_contains($admin->body, 'Sign out everywhere'));
$admin->submit('a=signout', ['reason' => 'Lost phone']);
step('the administrator signs the Cashier out everywhere', flashOk($admin, 'signed out'), info($admin));
$cash->get($cash->url('dashboard'));
step('the Cashier\'s open session ends on the next request', str_contains($cash->title(), 'Sign in') || str_contains($cash->body, 'name="password"'), $cash->lastUrl);
step('the Cashier can sign in again with the same password', $cash->login('fcash' . $sfx, $TEMP), info($cash));
$admin->get($admin->url('users'));
$admin->req($admin->url('users', ['a' => 'setstatus', 'id' => $cid]), ['_csrf' => preg_match('~name="_csrf" value="([^"]+)"~', $admin->body, $tm) ? $tm[1] : '', 'to' => 'inactive', 'reason' => 'Left the company']);
$cash->get($cash->url('dashboard'));
step('a deactivated Cashier is refused on the very next request', str_contains($cash->title(), 'Sign in') || str_contains($cash->body, 'name="password"'), $cash->lastUrl);
$fresh = new Web($base);
step('and cannot sign in again', !$fresh->login('fcash' . $sfx, $TEMP));

// password policy at the screen
$admin->get($admin->url('users', ['a' => 'new']));
$admin->submit('a=create', ['full_name' => 'Weak Pw', 'username' => 'weak' . $sfx, 'role' => 'Loan Officer', 'password' => 'abcdefghij12', 'branches[]' => [(string)$B]]);
step('a weak temporary password is refused by the screen', !flashOk($admin, 'User created'), info($admin));

// ================================================================= audit trail and notifications on screen
echo "\n== Audit trail and notifications\n";
$fb = $W['fbm' . $sfx];
$fb->get($fb->url('notifications'));
step('the Branch Manager was told that a loan was waiting for approval', $fb->code === 200 && str_contains($fb->body, 'Loan waiting for approval'), info($fb));
$fb->get($fb->url('dashboard'));
step('the bell shows unread notifications', str_contains($fb->body, 'title="Notifications"') && preg_match('~title="Notifications">.*?bell-n~s', $fb->body) === 1);
$admin->get($admin->url('trace', ['q' => 'RC']));
step('a receipt number can be looked up in the transaction trace', $admin->code === 200 && str_contains($admin->body, 'Trace'), info($admin));
if (preg_match('~type=payment&(?:amp;)?id=(\d+)~', $admin->body, $tm2)) {
    $admin->get($admin->url('trace', ['type' => 'payment', 'id' => $tm2[1]]));
    step('the trace shows who created it, who approved it and who posted it', str_contains($admin->body, 'Created by') && str_contains($admin->body, 'Approved by') && str_contains($admin->body, 'Posted by'), info($admin));
}
$admin->get($admin->url('trace', ['check' => 1]));
step('the audit log integrity check passes', str_contains($admin->body, 'The chain is intact'), info($admin));
$lo = $W['flo' . $sfx];
$lo->get($lo->url('trace', ['check' => 1]));
step('a Loan Officer cannot run the integrity check', !str_contains($lo->body, 'The chain is intact'));

// ================================================================= configuration and branches on screen
echo "\n== Configuration and branch management\n";
$admin->get($admin->url('database'));
step('the administrator sees the database management page', $admin->code === 200 && str_contains($admin->body, 'Protection rules') && str_contains($admin->body, 'Schema versions'), info($admin));
$admin->submit('a=check');
step('the database integrity check passes and is audited', flashOk($admin, 'integrity check'), info($admin));
$admin->get($admin->url('activity'));
step('system activity monitoring shows sign-ins and the busiest modules', $admin->code === 200 && str_contains($admin->body, 'Busiest modules') && str_contains($admin->body, 'Failed sign-ins'), info($admin));
$admin->get($admin->url('branchperf'));
step('the branch comparison lists every branch with portfolio and collections', $admin->code === 200 && str_contains($admin->body, 'Gulu') && str_contains($admin->body, 'Outstanding'), info($admin));
$admin->get($admin->url('branchperf', ['tab' => 'monitor']));
step('the head-office monitor shows each branch business date and End of Day status', str_contains($admin->body, 'Every branch at a glance') && str_contains($admin->body, 'Business date'), info($admin));
$admin->get($admin->url('branchperf', ['tab' => 'transfers']));
step('the inter-branch transfer register opens', $admin->code === 200 && str_contains($admin->body, 'Money moved between branches'), info($admin));
$admin->get($admin->url('branchperf', ['tab' => 'move']));
step('the administrator can move a client between branches', $admin->code === 200 && str_contains($admin->body, 'Move a client to another branch'), info($admin));
$bmc = $W['fbm' . $sfx];
$bmc->get($bmc->url('branchperf'));
step('a Branch Manager sees only their own branch in the comparison', $bmc->code === 200 && str_contains($bmc->body, 'Gulu') && !str_contains($bmc->body, 'Kampala Main</td>'), info($bmc));
$bmc->get($bmc->url('branchperf', ['tab' => 'move']));
step('a Branch Manager cannot open the move-a-client form', !str_contains($bmc->body, 'Move a client to another branch'));
$loc = $W['flo' . $sfx];
foreach (['database', 'activity', 'branchperf'] as $pg) { $loc->get($loc->url($pg)); step("a Loan Officer is refused the $pg page", $loc->code === 403, 'status ' . $loc->code); }

// ================================================================= backup, recovery and usability on screen
echo "\n== Backup and recovery\n";
$admin->get($admin->url('backup'));
step('the backup page shows the recovery plan and the data export', str_contains($admin->body, 'Recovery plan') && str_contains($admin->body, 'Download full data export'), info($admin));
$admin->submit('a=create');
step('the administrator makes a backup', flashOk($admin, 'Backup created'), info($admin));
$admin->get($admin->url('backup'));
$admin->submitWhere('a=verify', []);
step('a stored backup can be verified again', flashOk($admin, 'intact'), info($admin));
$admin->get($admin->url('backup'));
$admin->submitWhere('a=testrestore', []);
step('a trial restore proves the backup can be read, without touching live data', flashOk($admin, 'trial restore'), info($admin));
$exp = $admin->get($admin->url('backup', ['a' => 'export']));
step('the full data export downloads as an archive', $admin->code === 200 && strlen($exp) > 2000 && !str_contains($exp, '<!doctype html>'), 'status ' . $admin->code);
$lob = $W['flo' . $sfx];
$lob->get($lob->url('backup', ['a' => 'export']));
step('a Loan Officer cannot export all data', $lob->code === 403, 'status ' . $lob->code);
$admin->get($admin->url('audit', ['from' => '2000-01-01']));
step('long tables are rendered for paging in the browser', str_contains($admin->body, 'datatable') && str_contains(file_get_contents(__DIR__ . '/../assets/app.js'), 'pg-size'), info($admin));

// ================================================================= stale links lead somewhere useful
echo "\n== Stale links and hidden buttons\n";
$fb2 = $W['fbm' . $sfx];
$fb2->get($fb2->url('approvals', ['id' => $loanId]));
step('a link to an application that was already decided opens its loan file, not an error', $fb2->code === 200 && str_contains($fb2->lastUrl, 'p=loan') && str_contains($fb2->body, 'no longer waiting for approval'), $fb2->lastUrl . ' ' . $fb2->code);
$lo3 = $W['flo' . $sfx];
$lo3->get($lo3->url('loan', ['id' => $loanId]));
step('a Loan Officer is not offered the disbursement voucher they cannot print', !str_contains($lo3->body, 'doc=voucher') && !str_contains($lo3->body, 'doc=disbreceipt'), $lo3->lastUrl);

// ================================================================= an organisation sets itself up: roles, approval rights, guide
echo "\n== Roles, approval rights and the setup guide\n";
$pub = new Web($base); $pub->get($pub->url('login'));
step('the sign-in page names no organisation (it serves many)', !str_contains($pub->body, 'Flow Test Finance') || str_contains($pub->body, 'name="org"'), 'organisation name shown');
foreach (['roles', 'approvalrights', 'start'] as $pg) { $admin->get($admin->url($pg)); step("the administrator opens $pg", $admin->code === 200 && !preg_match('~(Fatal error|Warning:|Notice:)~', $admin->body), 'status ' . $admin->code); }
$admin->get($admin->url('roles', ['a' => 'new']));
$admin->submitByField('start_from', ['name' => 'Field Agent ' . substr($sfx, 1), 'description' => 'Visits clients in the villages', 'start_from' => 'Loan Officer', 'approval_level' => '']);
step('a new role is added from the Loan Officer', flashOk($admin, 'was added'), info($admin));
$admin->get($admin->url('roles', ['role' => 'Field Agent ' . substr($sfx, 1)]));
step('its editor shows what the role may do, in plain words', str_contains($admin->body, 'What this role may do') && str_contains($admin->body, 'Remove this role'));
$admin->submitByField('perms_posted', ['reason' => 'Agents read reports too', 'perm[report.view]' => '1', 'perm[client.view]' => '1', 'perm[loan.view]' => '1', 'approval_level' => '']);
step('the role\'s permissions are saved', flashOk($admin, 'Saved'), info($admin));
$admin->get($admin->url('process'));
step('the new role appears in the loan process', str_contains($admin->body, 'Field Agent ' . substr($sfx, 1)));
$admin->get($admin->url('approvalrights'));
$admin->submitByField('approval_levels', ['approval_levels' => '3', 'name_Branch_Manager' => 'Branch Head', 'name_Operations_Manager' => 'Regional Manager', 'name_COO' => 'Head Office']);
step('three approval levels with the organisation\'s own names', flashOk($admin, 'levels saved'), info($admin));
$admin->get($admin->url('approvalrights'));
$admin->submitWhere('a=limits', [], ['limit[loan][1][0]' => '2,000,000', 'limit[loan][2][0]' => '5,000,000']);
step('approval limits are set for two levels', flashOk($admin, 'limits saved'), info($admin));
$admin->get($admin->url('approvalrights'));
step('the page shows the levels and who holds them', str_contains($admin->body, 'Regional Manager') && str_contains($admin->body, 'Who holds each level') && str_contains($admin->body, 'Who approves in each office'));
$admin->get($admin->url('settings', ['tab' => 'limits']));
step('the old limits tab leads to the new page', str_contains($admin->lastUrl, 'approvalrights'), $admin->lastUrl);
$lo9 = $W['flo' . $sfx]; $lo9->get($lo9->url('roles'));
step('a Loan Officer cannot open Roles & access', $lo9->code === 403, 'status ' . $lo9->code);
$lo9->get($lo9->url('approvalrights'));
step('nor Approval rights', $lo9->code === 403, 'status ' . $lo9->code);
// put the approval levels back so nothing after this depends on them
$admin->get($admin->url('approvalrights'));
$admin->submitByField('approval_levels', ['approval_levels' => '2', 'name_Branch_Manager' => '', 'name_Operations_Manager' => '', 'name_COO' => '']);

// ================================================================= a new organisation: its name on the landing page, sign-in without any code
echo "\n== New organisation: remembered on the device, no code to type\n";
$orgName = 'Green Valley ' . strtoupper(substr(md5($sfx), 0, 4));
$h1 = fn(Web $w) => trim(preg_replace('/\s+/', ' ', strip_tags(preg_match('~<h1[^>]*>(.*?)</h1>~s', $w->body, $mm) ? $mm[1] : '')));
$nw = new Web($base); $nw->get($nw->url('register'));
$nw->submitByField('agree', ['name' => $orgName, 'full_name' => 'Grace Owner', 'username' => 'graceowner', 'email' => 'grace@greenvalley.test', 'password' => 'Kx9#mTq2vLw!', 'password2' => 'Kx9#mTq2vLw!', 'agree' => '1', 'branch_name' => 'Head Office', 'branch_code' => 'HQ']);
step('an organisation can be created from the sign-in page', str_contains($nw->body, 'org-code'), info($nw));
$nw->get($nw->url('login'));
step('the creating device shows the organisation name under the Loan Bridge logo', $h1($nw) === $orgName, $h1($nw));
step('and asks for no organisation code', preg_match('~<div id="org-field" hidden>~', $nw->body) === 1 && preg_match('~id="lf-org"[^>]*disabled~', $nw->body) === 1);
$nw->submitByField('password', ['username' => 'graceowner', 'password' => 'Kx9#mTq2vLw!']);
preg_match('~<title>([^<]*)~', $nw->body, $tt);
step('a user signs in with only a username and password', str_contains($tt[1] ?? '', $orgName), ($tt[1] ?? '') . ' ' . $nw->flashText());
$dev = new Web($base); $dev->get($dev->url('login'));
step('a device that has never seen it names no organisation', $h1($dev) === 'Sign in', $h1($dev));
$dev->submitByField('password', ['org' => $orgName, 'username' => 'graceowner', 'password' => 'Kx9#mTq2vLw!']);
preg_match('~<title>([^<]*)~', $dev->body, $t2);
step('typing the organisation name (no code) signs in', str_contains($t2[1] ?? '', $orgName), ($t2[1] ?? '') . ' ' . $dev->flashText());
$dev->get($dev->url('logout')); $dev->get($dev->url('login'));
step('and that device then remembers the organisation', $h1($dev) === $orgName, $h1($dev));
$em = new Web($base); $em->get($em->url('login')); $em->submitByField('password', ['username' => 'grace@greenvalley.test', 'password' => 'Kx9#mTq2vLw!']);
preg_match('~<title>([^<]*)~', $em->body, $t3);
step('email and password alone find the organisation', str_contains($t3[1] ?? '', $orgName), $t3[1] ?? '');

// ================================================================= the institution code is shown, not typed
$admin->get($admin->url('settings', ['tab' => 'business']));
step('the institution code is shown, made for the organisation, and cannot be typed over', preg_match('~name="institution_code"[^>]*readonly~', $admin->body) === 1 && preg_match('~name="institution_code"[^>]*value="[A-Z0-9]{2,6}"~', $admin->body) === 1, info($admin));

echo "\n== Summary\n";
echo "Passed: $pass   Failed: $fail\n";
if ($failures) echo "Failures:\n - " . implode("\n - ", $failures) . "\n";
exit($fail ? 1 : 0);
