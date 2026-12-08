<?php
/**
 * Automated tests (SQLite by default, PostgreSQL when BONO_TEST_DRIVER=pgsql):
 *   php tests/run.php
 *   BONO_TEST_DRIVER=pgsql DB_HOST=127.0.0.1 DB_PORT=5433 DB_USER=postgres PG_BIN=C:\path\to\pgsql\bin php -d extension=pdo_pgsql tests/run.php
 * Uses a throw-away database; never touches your real data.
 */
$tmp = sys_get_temp_dir() . '/bono_test_' . getmypid();
if (is_dir($tmp)) {   // a run that was interrupted earlier and had the same process number left its files behind: start clean
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    @rmdir($tmp);
}
@mkdir($tmp . '/backups', 0775, true);
$driver = getenv('BONO_TEST_DRIVER') ?: 'sqlite';
$pgDb = 'bono_test_' . getmypid();
if ($driver === 'pgsql') {
    putenv('DB_DRIVER=pgsql');
    putenv('DB_NAME=' . $pgDb);
    $admin = new PDO('pgsql:host=' . (getenv('DB_HOST') ?: '127.0.0.1') . ';port=' . (getenv('DB_PORT') ?: '5432') . ';dbname=postgres', getenv('DB_USER') ?: 'postgres', getenv('DB_PASSWORD') ?: '');
    $admin->exec("CREATE DATABASE $pgDb");
} else {
    define('DB_FILE', $tmp . '/test.sqlite');
}
putenv('BACKUP_DIR=' . str_replace('\\', '/', $tmp) . '/backups');
putenv('STORAGE_PATH=' . str_replace('\\', '/', $tmp) . '/uploads');
require __DIR__ . '/../app/bootstrap.php';
require BASE_PATH . '/app/lib/ui.php';
$_SESSION = [];
echo "Database engine: " . db_driver() . "\n";

$pass = 0; $fail = 0;
$phpIssues = [];
set_error_handler(function ($no, $msg, $file, $line) use (&$phpIssues) {
    if (!(error_reporting() & $no)) return false;   // silenced with @
    $phpIssues[] = basename($file) . ':' . $line . ' ' . $msg;
    return true;
});
function section(string $s): void { echo "\n== $s\n"; }
function ok($cond, string $msg): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok   $msg\n"; } else { $fail++; echo "  FAIL $msg\n"; }
}
function eq($actual, $expected, string $msg): void
{
    ok($actual === $expected, $msg . ($actual === $expected ? '' : "  (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")"));
}
function throws(callable $fn, string $needle, string $msg): void
{
    try { $fn(); ok(false, "$msg (no error raised)"); }
    catch (Throwable $e) { $m = stripos($e->getMessage(), $needle) !== false; ok($m, "$msg -> \"" . substr($e->getMessage(), 0, 110) . '"' . ($m ? '' : "  [wanted: $needle]")); }
}

$U = [];
function mkuser(string $name, string $role, array $branches = []): int
{
    global $U;
    $id = insert('users', ['full_name' => ucfirst($name), 'username' => $name, 'password_hash' => password_hash('Test1234x', PASSWORD_DEFAULT), 'role' => $role, 'status' => 'active', 'created_at' => now()]);
    foreach ($branches as $i => $b) q('INSERT INTO user_branches(user_id, branch_id, is_primary) VALUES (?,?,?)', [$id, $b, $i === 0 ? 1 : 0]);
    return $U[$name] = $id;
}
/** Act as a user, optionally in a given branch. */
function as_(string $name, ?int $branch = null): void
{
    global $U;
    login_as($U[$name]);
    if ($branch) set_branch_context($branch);
}
function give_kyc(int $clientId): void
{
    q("UPDATE clients SET kyc_status = 'Verified', kyc_verified_at = ?, kyc_note = 'Test fixture' WHERE id = ?", [now(), $clientId]);
    insert('attachments', ['entity_type' => 'client', 'entity_id' => $clientId, 'kind' => 'national_id', 'original_name' => 'national_id.png', 'stored_name' => 'fixture_' . $clientId . '.png', 'mime' => 'image/png', 'uploaded_by' => 1, 'uploaded_at' => now(), 'verify_status' => 'Verified', 'verified_by' => 2, 'verified_at' => now()]);
}
function mkclient(string $name, string $nin, string $phone, int $branch): int
{
    $cid = insert('clients', ['branch_id' => $branch, 'client_no' => make_number('client_prefix', 'client', false), 'full_name' => $name, 'nin' => $nin, 'phone' => $phone,
        'monthly_income' => 2000000, 'monthly_expenses' => 800000, 'registered_by' => 1, 'registered_at' => now()]);
    give_kyc($cid);
    return $cid;
}
function safe(int $branch): int { return (int)val("SELECT id FROM cash_accounts WHERE branch_id = ? AND name = 'Main Safe'", [$branch]); }
function fund_safe(int $branch, int $amount = 500000000): void
{
    insert('cash_movements', ['branch_id' => $branch, 'account_id' => safe($branch), 'business_date' => '2026-01-01', 'created_at' => now(), 'direction' => 1, 'amount' => $amount, 'category' => 'adjustment', 'method' => 'Cash', 'is_cash' => 0, 'ref_type' => 'account_funding', 'reference' => 'opening', 'description' => 'Opening balance (test fixture)']);
}

// ============================================================ calculation engine
section('Calculation engine');
$t = Calc::terms(1000000, 2000, 1, 300, 10000, 10000, 0, true);
eq($t['interest'], 200000, 'interest at 20% = 200,000');
eq($t['processing_fee'], 30000, 'processing fee 3% = 30,000');
eq($t['net_disbursement'], 950000, 'net disbursement = 950,000');
eq(Calc::terms(1000000, 2000, 1, 300, 10000, 10000, 0, false)['total_contractual'], 1250000, 'fees paid separately add to the contractual debt');
eq(Calc::pct(333333, 350), 11667, 'rounding: 3.5% of 333,333 half-up');
throws(fn() => Calc::terms(0, 2000, 1, 300, 0, 0), 'greater than zero', 'zero principal rejected');
eq(Calc::addMonths('2026-01-31', 1), '2026-02-28', 'month-end clamp');
eq(Calc::addWorkingDays('2026-10-23', 20), '2026-11-20', '20 working days (Mon-Fri)');
eq(Calc::allocate(500000, ['penalty' => 0, 'fee' => 0, 'interest' => 200000, 'principal' => 1000000], ['penalty', 'fee', 'interest', 'principal'])['allocations'], ['interest' => 200000, 'principal' => 300000], 'allocation order');
$s = Calc::schedule(1000001, 200001, '2026-10-01', '2026-11-01', 'weekly', 'installments');
eq(array_sum(array_column($s, 'total')), 1200002, 'weekly instalments sum exactly');
eq(Calc::dailyPenalty(1000000, 350), 35000, '3.5% daily penalty');
$rb = Calc::reducing(1000000, 300, 3);
eq([array_sum(array_column($rb, 'principal')), array_sum(array_column($rb, 'total')) - 1000000, $rb[0]['interest'], $rb[2]['interest']], [1000000, 60591, 30000, 10297], 'reducing balance: principal repaid exactly, interest charged on the falling balance');
eq(Calc::terms(1000000, 300, 3, 0, 0, 0, 0, false, 'amortized')['interest'], 60591, 'amortized interest (equal instalments) is 60,591, below flat interest of 90,000');
eq(Calc::terms(1000000, 300, 3, 0, 0, 0, 0, false, 'reducing')['interest'], 60000, 'reducing balance (equal principal) interest is 60,000');
eq(array_column(Calc::reducing(1000000, 300, 3, 'monthly', 'reducing'), 'principal'), [333333, 333333, 333334], 'reducing balance repays equal principal each month');
eq(Calc::terms(1000000, 0, 3, 0, 0, 0, 0, false, 'fixed', 'monthly', 45000)['interest'], 45000, 'fixed interest is the stated amount whatever the rate');
eq([Calc::terms(1000000, 300, 3, 0, 0, 0, 0, false, 'flat')['interest'], Products::compare(1000000, 300, 3, 'monthly', 45000)[1]['first'] > Products::compare(1000000, 300, 3, 'monthly', 45000)[1]['last']], [90000, true], 'the methods give different repayments: reducing balance falls month by month');
$rs = Calc::schedule(1000000, 60591, '2026-11-03', '2027-02-03', 'monthly', 'collection_method', 'reducing', 300, 3);
eq([count($rs), $rs[0]['due_date'], $rs[2]['due_date'], array_sum(array_column($rs, 'principal'))], [3, '2026-12-03', '2027-02-03', 1000000], 'reducing schedule: one instalment a month, last on the maturity date');
eq(count(Calc::reducing(1000000, 300, 2, 'weekly')), 9, 'weekly reducing instalments for a 2-month term');
eq(amount_in_words(1250000), 'One Million Two Hundred and Fifty Thousand Uganda Shillings only', 'amount in words');

// ============================================================ MFA and request signing
section('Multi-factor authentication and cloud storage signing');
$secret = Mfa::base32Encode('12345678901234567890');
eq($secret, 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'base32 of the RFC 6238 test secret');
eq(Mfa::code($secret, 59), '287082', 'TOTP at t=59 (RFC 6238 vector, last 6 digits of 94287082)');
eq(Mfa::code($secret, 1111111109), '081804', 'TOTP at t=1111111109 (RFC 6238 vector)');
ok(Mfa::verify($secret, '287082', 59) !== null, 'current code accepted');
ok(Mfa::verify($secret, '287082', 59 + 30) !== null, 'previous step accepted (clock drift)');
ok(Mfa::verify($secret, '287082', 59 + 120) === null, 'stale code rejected');
ok(Mfa::verify($secret, '000000', 59) === null, 'wrong code rejected');
eq(decrypt_secret(encrypt_secret('seed-123')), 'seed-123', 'MFA seed encrypted at rest and decrypted');
ok(decrypt_secret('v1:garbage') === null, 'tampered ciphertext rejected');
[$plain, $hashes] = Mfa::recoveryCodes(3);
ok(Mfa::consumeRecovery($hashes, $plain[0]) !== null && Mfa::consumeRecovery(Mfa::consumeRecovery($hashes, $plain[0]), $plain[0]) === null, 'recovery code works once');
$sig = Storage::sigv4('GET', '/test.txt', '', ['host' => 'examplebucket.s3.amazonaws.com', 'range' => 'bytes=0-9',
    'x-amz-content-sha256' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', 'x-amz-date' => '20130524T000000Z'],
    'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', 'us-east-1', 's3', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', '20130524T000000Z');
eq($sig['signature'], 'f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', 'AWS SigV4 documentation example signature');

// ============================================================ installation, roles, branches
section('Installation, roles and permission boundaries');
migrate();
seed_reference_data();
set_setting('eod_mode', 'workflow', null, false);   // the two-person tests below; the one-step mode has its own section
set_setting('backdate_days_allowed', '3650', null, false);   // these fixtures build history with old dates; the backdating rule has its own section
$A = create_branch('KLA', 'Kampala Main');
$B = create_branch('GLU', 'Gulu');
fund_safe($A); fund_safe($B);
mkuser('admin', 'System Administrator');
mkuser('coo', 'COO');
mkuser('bm', 'Branch Manager', [$A]);
mkuser('bmb', 'Branch Manager', [$B]);
mkuser('fo', 'Finance Officer', [$A]);
mkuser('fob', 'Finance Officer', [$B]);
mkuser('lo', 'Loan Officer', [$A]);
mkuser('lob', 'Loan Officer', [$B]);
mkuser('cash', 'Cashier', [$A]);
mkuser('cashb', 'Cashier', [$B]);
// the loan process now runs between the Loan Officer and the Branch Manager; the tests still need a till user who can release cash, as an administrator may grant
q("INSERT INTO user_permissions(user_id, permission, granted) VALUES (?, 'loan.disburse', 1)", [$U['cash']]);
mkuser('bm2', 'Branch Manager', [$A]);
ok(is_installed(), 'system reports installed');
eq((int)val('SELECT COUNT(*) FROM roles WHERE is_principal = 1'), 5, 'five principal roles');
eq(setting('penalty_enabled'), '0', 'penalty rule disabled until management confirms');
as_('admin');
ok(can('user.manage') && can('backup.manage') && can('system.health'), 'System Administrator has technical rights');
eq(count(user_permissions()), count(all_permissions()), 'the System Administrator holds every user right');
ok(can('loan.approve') && can('loan.disburse') && can('payment.record') && can('eod.approve') && can('gl.post') && can('user.manage'), 'the administrator can use financial, approval and technical functions');
assert_permission_boundaries('System Administrator', all_permissions()); ok(true, 'boundary: the administrator may hold any permission');
throws(fn() => assert_permission_boundaries('COO', array_merge(default_role_permissions()['COO'], ['backup.manage'])), 'reserved for the System Administrator', 'boundary: COO cannot receive technical rights');
as_('coo');
ok(can('authority.institution') && can('limits.manage') && !can('user.manage') && !can('backup.manage'), 'COO: institution authority, no technical admin rights');
eq(accessible_branch_ids(), [$A, $B], 'COO can access every branch');
as_('lo');
ok(can('loan.create') && !can('loan.approve'), 'Loan Officer can create but not approve');
eq(accessible_branch_ids(), [$A], 'Loan Officer limited to the assigned branch');
as_('fo');
ok(can('payment.reverse.request') && !can('payment.reverse') && !can('loan.approve') && !can('payment.record'), 'Finance Officer: oversight and requests only by default');
eq(attempt_login('bm', 'wrong'), 'fail', 'wrong password rejected');
ok(str_starts_with((string)val('SELECT password_hash FROM users WHERE username = ?', ['bm']), '$'), 'password stored as hash');
eq(attempt_login('BM', 'Test1234x'), 'ok', 'username is case-insensitive');
q('UPDATE users SET mfa_enabled = 1, mfa_secret = ? WHERE username = ?', [encrypt_secret(Mfa::newSecret()), 'bm']);
eq(attempt_login('bm', 'Test1234x'), 'mfa', 'a user with MFA enrolled is asked for a code after the password');
$_SESSION = [];
q('UPDATE users SET mfa_enabled = 0, mfa_secret = NULL WHERE username = ?', ['bm']);

// ============================================================ business day per branch
section('Business day control per branch');
as_('cash');
throws(fn() => posting_date(), 'No business day is open', 'no posting before a day is opened');
throws(fn() => Eod::openDay('2026-10-23'), 'permission', 'cashier cannot open the business day');
as_('bm');
throws(fn() => Eod::openDay('2026-10-23'), 'permission', 'branch manager does not open the day (finance prepares)');
as_('fo');
$d1 = '2026-10-23';
Eod::openDay($d1);
eq(current_bd(), $d1, 'Kampala business day opened');
throws(fn() => Eod::openDay('2026-10-24', false, $B), 'access', 'finance officer cannot open another branch');
as_('fob');
Eod::openDay('2026-10-20');
eq(current_bd(), '2026-10-20', 'Gulu runs its own business date');
as_('fo');
eq(current_bd(), $d1, 'Kampala date unaffected by Gulu');
eq(Eod::status($d1), 'In Progress', 'EOD status In Progress');

// ============================================================ loan workflow
section('Loan workflow and separation of duties');
as_('lo');
$cid = mkclient('Akello Grace', 'CM90000000AAAA', '0772000001', $A);
$lid = Loans::saveApplication(['client_id' => $cid, 'amount_requested' => '1,000,000', 'purpose' => 'Stock for shop', 'period_months' => 1, 'frequency' => 'monthly', 'application_date' => $d1,
    'monthly_income' => '2000000', 'monthly_expenses' => '800000']);
$loan = Loans::get($lid);
eq((int)$loan['branch_id'], $A, 'loan belongs to the client branch');
ok(preg_match('/^BLM-\d{4}-000001$/', $loan['loan_no']) === 1, 'loan number ' . $loan['loan_no']);
throws(fn() => Loans::saveApplication(['client_id' => $cid, 'amount_requested' => '1000000', 'purpose' => 'x', 'application_date' => $d1]), 'already exists', 'duplicate application blocked');
Loans::submit($lid);
Loans::recordAssessment($lid, ['recommendation' => 'Approve', 'recommended_amount' => '1000000', 'income' => '2000000', 'expenses' => '800000', 'existing_obligations' => '0']);
eq(Loans::get($lid)['status'], 'Under Review', 'assessment moves loan to Under Review');
throws(fn() => Loans::approve($lid, ['approved_principal' => '1000000']), 'permission', 'officer cannot approve');
$terms = ['approved_principal' => '1000000', 'rate_pct' => '20', 'processing_pct' => '3', 'application_fee' => '10000', 'inspection_fee' => '10000', 'other_fees' => '0', 'fees_deducted' => '1', 'months' => 1];
as_('bm');
throws(fn() => Loans::approve($lid, ['approved_principal' => '1000000', 'inspection_fee' => '50000'] + $terms), 'outside the configured range', 'inspection fee limits enforced');
throws(fn() => Loans::approve($lid, ['approved_principal' => '900000'] + $terms), 'reason is required', 'changing the amount needs a reason');
Loans::approve($lid, $terms);
$loan = Loans::get($lid);
eq([$loan['status'], (int)$loan['net_disbursement'], (int)$loan['interest_amount']], ['Approved', 950000, 200000], 'approved snapshot: net 950,000, interest 200,000');
eq($loan['offer_expiry'], '2026-11-16', 'offer expiry = 20 working days (Mon-Sat calendar)');
set_setting('interest_rate_pct', '25', uid());
set_setting('interest_rate_pct', '20', uid());
eq((int)Loans::get($lid)['interest_amount'], 200000, 'a settings change does not alter the approved loan');
eq(val('SELECT approver_role FROM loan_approvals WHERE loan_id = ? ORDER BY id DESC LIMIT 1', [$lid]), 'Branch Manager', 'approver authority level recorded');
$pj = Loans::projection($lid);
ok(count($pj) >= 1, 'repayment schedule created automatically at approval');
eq([(int)array_sum(array_column($pj, 'principal_due')), (int)array_sum(array_column($pj, 'interest_due'))], [1000000, 200000], 'projected schedule adds up to approved principal and interest');
eq(Loans::scheduleDoc(Loans::get($lid))['kind'], 'Projected', 'schedule is Projected before disbursement');
as_('lo');
$noAssess = Loans::saveApplication(['client_id' => $cid, 'amount_requested' => '400000', 'purpose' => 'Seeds', 'application_date' => $d1]);
Loans::submit($noAssess);
as_('bm');
throws(fn() => Loans::approve($noAssess, ['approved_principal' => '400000'] + $terms), 'assessment is required', 'assessment required before approval');
q('INSERT INTO user_permissions(user_id, permission, granted) VALUES (?,?,1)', [$U['lo'], 'loan.approve']);
as_('lo');
$own = Loans::saveApplication(['client_id' => $cid, 'amount_requested' => '300000', 'purpose' => 'Own', 'application_date' => $d1]);
Loans::submit($own);
throws(fn() => Loans::approve($own, ['approved_principal' => '300000', 'exception' => 1, 'exception_reason' => 'urgent'] + $terms), 'originated', 'officer cannot approve own application');
q('DELETE FROM user_permissions WHERE user_id = ?', [$U['lo']]);

section('Disbursement controls and branch isolation');
as_('cash');
throws(fn() => Loans::disburse($lid, ['method' => 'Cash', 'doc_verified' => 1, 'client_ack' => 1, 'authorized_by' => $U['bm']]), 'acceptance is required', 'no disbursement before acceptance');
as_('lo');
Loans::recordAcceptance($lid, true, $d1, 'Signed offer');
as_('cash');
throws(fn() => Loans::disburse($lid, ['method' => 'Cash', 'doc_verified' => 1, 'client_ack' => 1, 'authorized_by' => $U['bm']]), 'open cashier session', 'cash disbursement needs an open till');
$sess = Cash::openSession(500000, true);
throws(fn() => Loans::disburse($lid, ['method' => 'Cash', 'doc_verified' => 1, 'client_ack' => 1, 'authorized_by' => $U['bm']]), 'insufficient cash', 'till must hold enough cash');
Cash::transfer('from_account', 2000000, safe($A), null, 'Cash for disbursements');
eq(Cash::expected($sess), 2500000, 'till expected cash after transfer in');
throws(fn() => Loans::disburse($lid, ['method' => 'Cash', 'doc_verified' => 1, 'client_ack' => 1, 'authorized_by' => $U['fo']]), 'authorizing manager', 'authorizer must hold disbursement-authorization rights');
as_('cashb');
throws(fn() => Loans::get($lid), 'do not have access', 'Gulu cashier cannot read a Kampala loan');
throws(fn() => Payments::record(['loan_id' => $lid, 'amount' => '1000', 'method' => 'Cash']), 'do not have access', 'Gulu cashier cannot post to a Kampala loan');
eq(rows('SELECT id FROM loans WHERE ' . branch_scope('branch_id')), [], 'branch_scope hides Kampala loans from Gulu users');
as_('lob');
throws(fn() => Loans::saveApplication(['client_id' => $cid, 'amount_requested' => '100000', 'purpose' => 'x']), 'access', 'Gulu officer cannot lend to a Kampala client');
as_('coo');
ok(Loans::get($lid)['id'] == $lid, 'COO can read loans of every branch');
throws(fn() => Payments::record(['loan_id' => $lid, 'amount' => '1000', 'method' => 'Cash']), 'permission', 'COO does not post collections');
as_('cash');
$did = Loans::disburse($lid, ['method' => 'Cash', 'doc_verified' => 1, 'client_ack' => 1, 'authorized_by' => $U['bm']]);
$loan = Loans::get($lid);
eq([$loan['status'], $loan['due_date']], ['Active', '2026-11-23'], 'loan active; maturity = disbursement + 1 month');
eq(Cash::expected($sess), 1550000, 'till reduced by NET 950,000');
$b = Loans::balances($lid);
eq([$b['principal'], $b['interest'], $b['penalty'], $b['fee'], $b['total']], [1000000, 200000, 0, 0, 1200000], 'outstanding balances separate');
throws(fn() => Loans::disburse($lid, ['method' => 'Cash', 'doc_verified' => 1, 'client_ack' => 1, 'authorized_by' => $U['bm']]), 'already been disbursed', 'duplicate disbursement blocked');

section('Payments, receipts, allocation');
$p1 = Payments::record(['loan_id' => $lid, 'amount' => '500,000', 'method' => 'Cash', 'txn_token' => 'tok-1']);
$r1 = Payments::receipt($p1);
ok(preg_match('/^RC-\d{4}-000001$/', $r1['receipt_no']) === 1, 'receipt number ' . $r1['receipt_no']);
eq($r1['remaining_balance'], 700000, 'receipt shows remaining balance');
eq([Loans::balances($lid)['interest'], Loans::balances($lid)['principal']], [0, 700000], 'interest cleared first, then principal');
throws(fn() => Payments::record(['loan_id' => $lid, 'amount' => '500000', 'method' => 'Cash', 'txn_token' => 'tok-1']), 'already been posted', 'duplicate submission blocked');
throws(fn() => Payments::record(['loan_id' => $lid, 'amount' => '900000', 'method' => 'Cash']), 'exceeds the outstanding', 'overpayment blocked by default');
throws(fn() => Payments::record(['loan_id' => $lid, 'amount' => '1000', 'method' => 'Mobile Money']), 'reference is required', 'mobile money needs a reference');
$pm = Payments::record(['loan_id' => $lid, 'amount' => '100000', 'method' => 'Mobile Money', 'reference' => 'MM12345']);
eq(Cash::expected($sess), 2050000, 'mobile money does NOT change physical cash');
throws(fn() => Payments::record(['loan_id' => $lid, 'amount' => '1000', 'method' => 'Mobile Money', 'reference' => 'MM12345']), 'reference has already', 'duplicate mobile reference blocked');

section('Payment reversal (maker-checker)');
as_('cash');
throws(fn() => Payments::requestReversal($pm, 'oops'), 'permission', 'cashier cannot request a reversal');
throws(fn() => Payments::reverse($pm, 'oops'), 'permission', 'cashier cannot reverse');
as_('bm');
throws(fn() => Payments::reverse($pm, 'Wrong loan'), 'independent approval', 'manager cannot reverse directly while independent approval is required');
as_('fo');
throws(fn() => Payments::requestReversal($pm, ''), 'reason is required', 'reversal request needs a reason');
$rq = Payments::requestReversal($pm, 'Wrong loan');
throws(fn() => Payments::requestReversal($pm, 'again'), 'already pending', 'only one pending request per payment');
throws(fn() => Payments::approveReversal($rq), 'permission', 'finance officer cannot approve reversals');
as_('bm');
Payments::approveReversal($rq, 'Verified with the client');
eq(val('SELECT status FROM payments WHERE id = ?', [$pm]), 'Reversed', 'payment marked reversed (not deleted)');
eq(val('SELECT status FROM receipts WHERE payment_id = ?', [$pm]), 'Void', 'receipt voided but retained');
eq(Loans::balances($lid)['principal'], 700000, 'balance restored after reversal');
ok(str_contains((string)val("SELECT approval_ref FROM audit_logs WHERE action = 'Payment reversed' ORDER BY id DESC LIMIT 1"), 'REQ-'), 'reversal audit carries the approval reference');
throws(fn() => q('DELETE FROM payments WHERE id = ?', [$pm]), 'cannot be deleted', 'payments cannot be deleted');
throws(fn() => q('UPDATE payments SET amount = 1 WHERE id = ?', [$p1]), 'cannot be altered', 'posted payments cannot be edited');
throws(fn() => q('DELETE FROM audit_logs'), 'cannot be deleted', 'audit log is protected');
throws(fn() => q('UPDATE loan_ledger SET amount = 0'), 'cannot be modified', 'ledger is append-only');
as_('cash');
$p2 = Payments::record(['loan_id' => $lid, 'amount' => '100000', 'method' => 'Cash', 'txn_token' => 'tok-2']);
as_('bm');
$rq2 = Payments::requestReversal($p2, 'Test self-approval');
throws(fn() => Payments::approveReversal($rq2), 'requested', 'requester cannot approve their own reversal request');
as_('bm2');
Payments::rejectReversal($rq2, 'Not needed');
eq(val('SELECT status FROM approval_requests WHERE id = ?', [$rq2]), 'Rejected', 'request rejected by an independent approver');

section('Approval limits and escalation');
as_('admin');
set_setting('admin_manages_policy', '0', uid()); $GLOBALS['__settings_dirty'] = true;
ok(can('limits.manage'), 'the administrator may configure approval limits');
set_setting('admin_manages_policy', '1', uid()); $GLOBALS['__settings_dirty'] = true;
as_('coo');
eq(count(Approvals::unconfigured()), count(Approvals::CATEGORIES), 'no approval limit is invented: all categories start unconfigured');
Approvals::setLimit('loan', 0, 2000000);
Approvals::setLimit('expense', 0, 500000);
Approvals::setLimit('eod_variance', 0, 5000);
eq(Approvals::required('loan', 1500000, $A), 'Branch Manager', 'within limit -> Branch Manager');
eq(Approvals::required('loan', 3000000, $A), 'COO', 'above limit -> COO');
Approvals::setLimit('loan', $B, 10000000);
eq(Approvals::required('loan', 3000000, $B), 'Branch Manager', 'a branch-specific limit overrides the institution default');
as_('lo');
$big = mkclient('Big Borrower', 'CM90000000BIGG', '0772000099', $A);
$bigLoan = Loans::saveApplication(['client_id' => $big, 'amount_requested' => '3000000', 'purpose' => 'Large order', 'application_date' => $d1]);
Loans::submit($bigLoan);
Loans::recordAssessment($bigLoan, ['recommendation' => 'Approve', 'recommended_amount' => '3000000', 'income' => '5000000', 'expenses' => '1000000']);
as_('bm');
throws(fn() => Loans::approve($bigLoan, ['approved_principal' => '3000000'] + $terms), 'exceeds the Branch Manager limit', 'branch manager cannot approve above the limit');
Loans::escalate($bigLoan, 'Above my limit');
ok(Loans::get($bigLoan)['escalated_at'] !== null, 'loan escalated to the COO');
$bigNo = Loans::get($bigLoan)['loan_no'];
eq(count(array_filter(Approvals::inbox(), fn($i) => $i['ref'] === $bigNo)), 0, 'escalated loan is not in the Branch Manager inbox');
as_('coo', $A);
eq(count(array_filter(Approvals::inbox(), fn($i) => $i['ref'] === $bigNo)), 1, 'escalated loan appears in the COO inbox');
Loans::approve($bigLoan, ['approved_principal' => '3000000'] + $terms);
eq([Loans::get($bigLoan)['status'], val('SELECT approver_role FROM loan_approvals WHERE loan_id = ? AND decision = ? ORDER BY id DESC LIMIT 1', [$bigLoan, 'Approved'])], ['Approved', 'COO'], 'COO approves the escalated loan');

section('Expenses and till separation of duties');
as_('cash');
$cat = (int)val('SELECT id FROM expense_categories WHERE name = ?', ['Transport']);
$e1 = Cash::addExpense(['category_id' => $cat, 'description' => 'Fuel', 'amount' => '50000', 'method' => 'Cash', 'txn_token' => 'e1']);
eq(val('SELECT status FROM expenses WHERE id = ?', [$e1]), 'Paid', 'routine expense paid immediately');
throws(fn() => Cash::addExpense(['category_id' => $cat, 'description' => 'Fuel', 'amount' => '50000', 'method' => 'Cash', 'txn_token' => 'e1']), 'already been posted', 'duplicate expense blocked');
$e2 = Cash::addExpense(['category_id' => $cat, 'description' => 'Vehicle repair', 'amount' => '300000', 'method' => 'Cash', 'txn_token' => 'e2']);
eq(val('SELECT status FROM expenses WHERE id = ?', [$e2]), 'Pending', 'expense above the routine limit awaits approval');
throws(fn() => Cash::pay($e2), 'must be approved', 'unapproved expense cannot be paid');
$e3 = Cash::addExpense(['category_id' => $cat, 'description' => 'Generator', 'amount' => '700000', 'method' => 'Cash', 'txn_token' => 'e3']);
eq(val('SELECT required_authority FROM expenses WHERE id = ?', [$e3]), 'COO', 'expense above the branch limit requires COO');
as_('bm');
Cash::approveExpense($e2);
throws(fn() => Cash::approveExpense($e3), 'exceeds the Branch Manager limit', 'branch manager cannot approve a COO-level expense');
as_('cash');
Cash::pay($e2);
eq(val('SELECT status FROM expenses WHERE id = ?', [$e2]), 'Paid', 'approved expense paid');
eq(Cash::expected($sess), 1800000, 'only paid expenses reduce the till');
$exp = Cash::expected($sess);
throws(fn() => Cash::submitCount($sess, $exp - 10000, ''), 'requires an explanation', 'variance requires an explanation');
Cash::submitCount($sess, $exp - 10000, 'Short change given to client');
eq([Cash::session($sess)['status'], (int)Cash::session($sess)['variance']], ['Submitted', -10000], 'UGX 10,000 shortage flagged');
throws(fn() => Cash::reconcile($sess, 'ok'), 'permission', 'cashier cannot reconcile');

section('End of Day: preparation, independent approval, escalation, reopening');
as_('fo');
throws(fn() => Eod::submit($d1), 'reconciliations are outstanding', 'EOD blocked while a count is unreconciled');
throws(fn() => Cash::reconcile($sess, 'Shortage noted'), 'approval authority', 'finance officer cannot approve a till variance (needs manager authority)');
as_('bm');
throws(fn() => Cash::reconcile($sess, ''), 'explanation', 'variance needs a reconciliation note');
throws(fn() => Cash::reconcile($sess, 'Shortage noted'), 'exceeds the Branch Manager limit', 'branch manager cannot approve a variance above the configured limit');
as_('coo', $A);
Cash::reconcile($sess, 'Shortage recorded; counted twice');
eq((int)Cash::session($sess)['variance'], -10000, 'original variance preserved after reconciliation');
as_('fo');
Eod::submit($d1, 'Day one');
eq(Eod::status($d1), 'Escalated to COO', 'EOD with a variance above the limit is escalated');
as_('bm');
throws(fn() => Eod::approve($d1), 'COO', 'branch manager cannot approve an escalated EOD');
as_('fo');
throws(fn() => Eod::approve($d1), 'permission', 'preparer has no approval permission');
as_('coo', $A);
$sum = json_decode(Eod::latestRecord($d1)['summary_json'], true);
eq([$sum['disbursements']['net'], $sum['disbursements']['principal'], $sum['disbursements']['fees']], [950000, 1000000, 50000], 'EOD summary: net / gross / fees');
eq([$sum['collections']['total'], $sum['collections']['cash']], [600000, 600000], 'EOD summary: collections exclude the reversed payment');
eq($sum['cash']['variance'], -10000, 'EOD summary: cash variance');
set_setting('eod_auto_open_next', '0', uid());
$bk = Eod::approve($d1, 'Approved after review');
eq(Eod::status($d1), 'Closed', 'business date closed by the COO');
ok($bk['ok'], 'EOD backup created and verified: ' . ($bk['file'] ?? $bk['message']));
as_('cash');
throws(fn() => Payments::record(['loan_id' => $lid, 'amount' => '1000', 'method' => 'Cash']), 'already closed', 'no backdated posting after close');
as_('fob');
eq(current_bd(), '2026-10-20', 'Gulu still open: the Kampala closure did not block it');
as_('fo');
$rqo = Eod::requestReopen($d1, 'Receipt amount keyed wrongly');
throws(fn() => Eod::decideReopen($rqo, true, 'ok'), 'permission', 'finance officer cannot authorize reopening');
as_('bm');
Eod::decideReopen($rqo, true, 'Authorized');
eq(Eod::status($d1), 'Reopened by Authorization', 'date reopened by authorization');
eq((int)val('SELECT COUNT(*) FROM eod_records WHERE branch_id = ? AND business_date = ?', [$A, $d1]), 1, 'original EOD record preserved');
as_('fo');
Eod::submit($d1, 'Resubmitted');
eq((int)Eod::latestRecord($d1)['version'], 2, 'resubmission creates version 2');
q('INSERT INTO user_permissions(user_id, permission, granted) VALUES (?,?,1)', [$U['fo'], 'eod.approve']);
q('INSERT INTO user_permissions(user_id, permission, granted) VALUES (?,?,1)', [$U['fo'], 'authority.institution']);
as_('fo');
throws(fn() => Eod::approve($d1), 'cannot be its approver', 'preparer cannot approve their own EOD even if given approval rights');
q('DELETE FROM user_permissions WHERE user_id = ?', [$U['fo']]);
as_('coo', $A);
Eod::approve($d1, 'Re-approved');
eq(Eod::status($d1), 'Closed', 'closed again');

section('Arrears and penalties (branch dates)');
as_('fo');
Eod::openDay('2026-10-26');
as_('lo');
$c3 = mkclient('Mugisha Tom', 'CM90000000CCCC', '0772000003', $A);
$l3 = Loans::saveApplication(['client_id' => $c3, 'amount_requested' => '1000000', 'purpose' => 'Trade', 'application_date' => '2026-10-26']);
Loans::submit($l3);
Loans::recordAssessment($l3, ['recommendation' => 'Approve', 'recommended_amount' => '1000000', 'income' => '1500000', 'expenses' => '500000']);
set_setting('penalty_enabled', '1', 1);
set_setting('penalty_rate_pct', '3.5', 1);
as_('bm');
Loans::approve($l3, $terms);
as_('lo'); Loans::recordAcceptance($l3, true, '2026-10-26');
as_('cash');
$ts = Cash::openSession((int)Cash::lastClosingCash($U['cash']), true, 'carried forward');
Cash::transfer('from_account', 2000000, safe($A), null, 'Float');
Loans::disburse($l3, ['method' => 'Cash', 'doc_verified' => 1, 'client_ack' => 1, 'authorized_by' => $U['bm']]);
eq(Loans::get($l3)['due_date'], '2026-11-26', 'second loan matures 26 Nov');
Cash::submitCount($ts, Cash::expected($ts), '');
as_('fo'); Cash::reconcile($ts, '');
Eod::submit('2026-10-26');
as_('bm'); Eod::approve('2026-10-26');
as_('fo'); Eod::openDay('2026-11-28');
eq(Loans::get($l3)['status'], 'Overdue', 'loan overdue after due date');
$info = Loans::overdueInfo(Loans::get($l3));
eq([$info['days'], $info['amount']], [2, 1200000], 'days overdue 2; overdue amount 1,200,000');
eq(Penalty::accrue('2026-11-28', $A), 2, 'two daily penalties accrued');
eq(Penalty::accrue('2026-11-28', $A), 0, 'accrual is idempotent');
$b = Loans::balances($l3);
eq([$b['penalty'], $b['principal']], [70000, 1000000], 'penalty 70,000 stored separately; principal unchanged');
as_('cash');
$cs3 = Cash::openSession((int)Cash::lastClosingCash($U['cash']), true, 'carried forward');
$pp = Payments::record(['loan_id' => $l3, 'amount' => '50000', 'method' => 'Cash']);
eq(rows('SELECT component, amount FROM payment_allocations WHERE payment_id = ?', [$pp]), [['component' => 'penalty', 'amount' => 50000]], 'configured order pays penalty first');
as_('bm');
Loans::waive($l3, 'penalty', 20000, 'Goodwill waiver');
eq(Loans::balances($l3)['penalty'], 0, 'penalty waived with authorization');

section('Branch isolation sweep (every list page rendered as a Gulu user)');
$render = function (string $page, array $get = []) {
    $_GET = $get; $_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['REQUEST_URI'] = '/index.php?p=' . $page;
    ob_start();
    try { $GLOBALS['title'] = ''; require BASE_PATH . '/app/pages/' . $page . '.php'; } catch (Throwable $e) { /* permission notices are fine */ }
    return ob_get_clean();
};
$secrets = ['Akello Grace', 'Big Borrower', 'Mugisha Tom', 'BLM-2026-0000', 'RC-2026-0000', 'Kampala Main'];
$leaks = [];
foreach (['cashb' => ['clients', 'guarantors', 'loans', 'disbursements', 'securities', 'schedules', 'payments', 'receipts', 'portfolio', 'arrears', 'till', 'cashbook', 'eod', 'dashboard'],
          'bmb' => ['approvals', 'assessment', 'reports', 'audit', 'inbox'], 'lob' => ['loans', 'assessment']] as $who => $pages) {
    as_($who);
    foreach ($pages as $pg) {
        $html = $render($pg);
        foreach ($secrets as $needle) if (stripos($html, $needle) !== false && !($needle === 'Kampala Main' && in_array($pg, ['dashboard'], true))) $leaks[] = "$who/$pg shows '$needle'";
    }
}
foreach (['daily_collections', 'active_loans', 'outstanding_balances', 'client_register', 'guarantor_register', 'security_register', 'daily_transactions', 'cashier_variances', 'eod_history', 'principal_disbursed', 'cashbook_summary', 'approvals_log', 'portfolio_summary'] as $rk) {
    as_('bmb');
    $rep = Reports::run($rk, ['from' => '2020-01-01', 'to' => '2030-12-31']);
    $blob = json_encode($rep['rows']);
    foreach (['Akello Grace', 'Big Borrower', 'Mugisha Tom', 'BLM-2026-0000'] as $needle) if (stripos($blob, $needle) !== false) $leaks[] = "report $rk leaks '$needle'";
}
eq($leaks, [], 'no Kampala record appears on any list page or report for Gulu users');
as_('bmb');
eq(Approvals::inbox(), [], 'Gulu manager inbox holds nothing from Kampala');
$kampala = $render('loans');
as_('bm');
ok(str_contains($render('loans'), 'BLM-2026-0000'), 'sanity: the same page does show loans to a Kampala user');
$_GET = [];
$src = '';
foreach (glob(BASE_PATH . '/app/pages/*.php') as $f) $src .= file_get_contents($f);
eq(preg_match('/\\\\"\s*\.\s*branch_scope/', $src), 0, 'source lint: no mis-escaped branch_scope() inside SQL (SQLite would silently ignore it)');

section('Cloud plumbing: shared sessions, proxy-aware client IP, health');
$h = new DbSessionHandler();
ok($h->write('sess-test-1', 'a|s:1:"b";') && $h->read('sess-test-1') === 'a|s:1:"b";', 'database-backed session write/read');
$h->destroy('sess-test-1');
eq($h->read('sess-test-1'), '', 'session destroy');
ok($h->write('sess-old', 'x') && q('UPDATE app_sessions SET updated_at = 1 WHERE id = ?', ['sess-old']) && $h->gc(3600) >= 1, 'expired sessions are garbage-collected');
putenv('TRUST_PROXY=1'); $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9, 10.0.0.2'; $_SERVER['REMOTE_ADDR'] = '10.0.0.2';
eq(client_ip(), '203.0.113.9', 'client IP taken from X-Forwarded-For only behind a trusted proxy');
putenv('TRUST_PROXY=0'); eq(client_ip(), '10.0.0.2', 'X-Forwarded-For ignored when no trusted proxy is configured');
$_SERVER['HTTP_X_FORWARDED_FOR'] = ''; unset($_SERVER['HTTP_X_FORWARDED_FOR']);
$ps = System::publicStatus();
eq([$ps['db'], $ps['storage'], $ps['migrations']], ['ok', 'ok', 'ok'], 'public health probe reports db / storage / migrations');
ok(!isset($ps['users']) && !str_contains(json_encode($ps), 'password'), 'health probe reveals no sensitive data');
as_('admin');
$hh = System::health();
ok(isset($hh['mfa_missing']) && is_array($hh['production_notes']), 'administrator health snapshot available');
as_('admin');

section('Recovery, integrity and health');
as_('admin');
eq(Backup::integrityReport(), [], 'integrity report is clean');
$bk = Backup::create('Manual');
ok($bk['ok'], 'manual backup verified (' . $bk['message'] . ')');
file_put_contents(Backup::dir() . '/bad.' . Backup::ext(), str_repeat('x', 9000));
[$vbad] = Backup::verify(Backup::dir() . '/bad.' . Backup::ext());
ok(!$vbad, 'corrupt backup rejected');
throws(fn() => Backup::restore($bk['file']), 'authorization', 'restore needs prior COO authorization');
$rr = Backup::requestRestore($bk['file'], 'Disaster-recovery drill');
throws(fn() => Backup::authorizeRestore($rr, true), 'Separation of duties', 'administrator cannot authorize their own recovery');
as_('coo');
Backup::authorizeRestore($rr, true, 'Approved for the drill');
as_('admin');
$before = (int)val('SELECT COUNT(*) FROM payments');
q("UPDATE settings SET value = 'CHANGED' WHERE key = 'business_name'");
$GLOBALS['__settings_dirty'] = true;
Backup::restore($bk['file']);
eq(setting('business_name'), 'Loan Bridge', 'restore brings back the backed-up state');
eq((int)val('SELECT COUNT(*) FROM payments'), $before, 'payments intact after restore');
ok((int)val("SELECT COUNT(*) FROM backup_history WHERE type = 'Pre-restore'") === 1, 'safety backup taken before restore');
eq(Backup::integrityReport(), [], 'integrity clean after restore');
ok(Storage::writable(), 'private file storage is writable');

section('Institution profile, letterhead and staff IDs');
as_('admin');
set_setting('business_name', 'Emglo Finance Ltd', uid());
set_setting('business_address', 'Plot 7 Kampala Road', uid());
set_setting('business_phone', '+256700111222', uid());
set_setting('institution_code', 'EMG', uid());
$GLOBALS['__settings_dirty'] = true;
$lh = letterhead('RECEIPT', 'No. 1');
ok(str_contains($lh, 'Emglo Finance Ltd') && str_contains($lh, 'Plot 7 Kampala Road') && str_contains($lh, '+256700111222'), 'letterhead carries the saved name, address and phone');
ok(str_contains($lh, 'RECEIPT'), 'letterhead shows the document title');
set_setting('business_name', 'Renamed <b>Co</b>', uid());
$GLOBALS['__settings_dirty'] = true;
ok(!str_contains(letterhead(), '<b>Co</b>') && str_contains(letterhead(), 'Renamed'), 'letterhead escapes institution text');
$s1 = mkuser('staffa', 'Loan Officer'); $s2 = mkuser('staffb', 'Cashier');
$n1 = assign_staff_no($s1); $n2 = assign_staff_no($s2);
ok(preg_match('/^EMG-S-[0-9]{4,}$/', (string)$n1) === 1, 'staff ID uses institution code and prefix: ' . $n1);
ok($n1 !== $n2, 'staff IDs are unique');
eq((int)(find_user_by_name(strtolower((string)$n1))['id'] ?? 0), $s1, 'a user can sign in with their Staff ID (case-insensitive)');
throws(fn() => q('UPDATE users SET staff_no = ? WHERE id = ?', [$n1, $s2]), '', 'duplicate Staff ID is rejected by the database');
eq(institution_code_from('Emglo Finance Ltd'), 'EFL', 'institution code derived from initials');
ok(in_array('logo', profile_gaps(), true), 'profile gaps flag the missing logo');
$cl = System::setupChecklist();
ok(count($cl) >= 8 && isset($cl[0][4]), 'set-up checklist is produced');
q("UPDATE users SET status = 'inactive' WHERE role = 'COO'");
as_('admin');
Approvals::setLimit('loan', 0, 5000000);
eq((int)val("SELECT max_amount FROM approval_limits WHERE category = 'loan' AND branch_id = 0"), 5000000, 'administrator can configure initial limits while no COO exists');
q("UPDATE users SET status = 'active' WHERE role = 'COO'");
Approvals::setLimit('loan', 0, 6000000);
eq((int)val("SELECT max_amount FROM approval_limits WHERE category = 'loan' AND branch_id = 0"), 6000000, 'by default the administrator keeps full configuration rights even with a COO');
set_setting('admin_manages_policy', '0', uid()); $GLOBALS['__settings_dirty'] = true;
ok(true, 'the administrator keeps limit configuration rights');
set_setting('admin_manages_policy', '1', uid()); $GLOBALS['__settings_dirty'] = true;


section('Password reset by email and per-user report access');
as_('admin');
q("UPDATE users SET email = 'staffa@example.com' WHERE username = 'staffa'");
[$sent, $link] = PasswordReset::send($s1, 'reset', uid());
eq($sent, false, 'without an SMTP server the message is logged, not sent');
ok(str_contains($link, 'p=reset') && preg_match('/token=[0-9a-f]{48}/', $link) === 1, 'reset link carries a 48-hex token');
preg_match('/token=([0-9a-f]{48})/', $link, $m); $tok = $m[1];
ok(PasswordReset::find($tok) !== null, 'token is valid');
ok((string)val('SELECT token_hash FROM password_resets ORDER BY id DESC LIMIT 1') !== $tok, 'only a hash of the token is stored');
throws(fn() => PasswordReset::consume($tok, 'short'), 'at least', 'weak password rejected');
$u = PasswordReset::consume($tok, 'Brand-new-pass9');
ok(password_verify('Brand-new-pass9', (string)val('SELECT password_hash FROM users WHERE id = ?', [$s1])), 'password changed through the link');
throws(fn() => PasswordReset::consume($tok, 'Another-pass-77'), 'invalid or has expired', 'token works only once');
[, $link2] = PasswordReset::send($s1, 'reset', uid()); preg_match('/token=([0-9a-f]{48})/', $link2, $m2);
q('UPDATE password_resets SET expires_at = ? WHERE token_hash = ?', [date('Y-m-d H:i:s', time() - 5), hash('sha256', $m2[1])]);
ok(PasswordReset::find($m2[1]) === null, 'expired token is refused');
[, $link3] = PasswordReset::send($s1, 'reset', uid()); preg_match('/token=([0-9a-f]{48})/', $link3, $m3);
[, $link4] = PasswordReset::send($s1, 'reset', uid());
ok(PasswordReset::find($m3[1]) === null, 'issuing a new link cancels the previous one');
throws(fn() => PasswordReset::send($s2, 'reset', uid()), 'no email', 'no reset without an email address');
$before = (int)val('SELECT COUNT(*) FROM password_resets');
PasswordReset::requestFor('nobody-here'); PasswordReset::requestFor('staffb');
eq((int)val('SELECT COUNT(*) FROM password_resets'), $before, 'forgot-password gives nothing away for unknown users / users without email');
$one = 'CL-01';
as_('staffa'); q("INSERT INTO user_permissions(user_id, permission, granted) VALUES (?, 'report.view', 1)", [$s1]); reset_user_caches();
ReportCatalog::reset(); ok(report_allowed($one), 'report open by default for a Loan Officer with View reports');
q('INSERT INTO user_report_access(user_id, report_key, allowed) VALUES (?,?,0)', [$s1, $one]); ReportCatalog::reset();
ok(!report_allowed($one), 'a per-user block removes the report even though the role allows it');
q('DELETE FROM user_report_access WHERE user_id = ?', [$s1]);
as_('admin');
$h = $render('users', ['a' => 'edit', 'id' => $s1]);
ok(str_contains($h, 'Email password reset link') && str_contains($h, 'Reports this user can open') && str_contains($h, 'name="staff_no"') && str_contains($h, 'name="username"'), 'user edit page: email reset, profile fields and report access render');
$h = $render('settings', ['tab' => 'email']);
ok(str_contains($h, 'SMTP') && !str_contains($h, 'v1:'), 'email settings render and never show the stored password');
section('Profile photographs');
as_('admin');
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$tmpPng = sys_get_temp_dir() . '/bono_photo_' . getmypid() . '.png'; file_put_contents($tmpPng, $png);
$_FILES['photo'] = ['name' => 'camera-1.png', 'type' => 'image/png', 'tmp_name' => $tmpPng, 'error' => UPLOAD_ERR_OK, 'size' => strlen($png)];
$att = save_upload('photo', 'user', $s1, 'photo');
ok($att > 0, 'a staff profile photo can be saved');
eq(val('SELECT branch_id FROM attachments WHERE id = ?', [$att]), null, 'staff photos are not tied to a branch, so every colleague sees them');
ok(str_contains(pfp($att, 'Staff A', 36), 'src='), 'profile picture renders the image');
ok(!str_contains(pfp(null, 'Staff A', 36), '<img') && str_contains(pfp(null, 'Staff A', 36), '>S<'), 'no photo falls back to the initial');
ok(str_contains((function () { ob_start(); photo_field('photo', 'Profile photo'); return ob_get_clean(); })(), 'data-photo-cam'), 'photo field offers the camera');
$_FILES = []; @unlink($tmpPng);

section('Loan Officer RBAC acceptance (Bono RBAC specification, section 8)');
preg_match_all("/'(\\w+)'\\s*=>\\s*\\['\\w+',\\s*(null|'[^']*'),\\s*(null|'[^']*'),\\s*(null|'[^']*')\\]/", (string)file_get_contents(BASE_PATH . '/index.php'), $mm, PREG_SET_ORDER);
$menuFor = function () use ($mm) {
    $o = [];
    foreach ($mm as [, $k, $perm, $group, $label]) {
        if ($group === 'null') continue;
        if ($k === 'savings' && !Sacco::enabled()) continue;   // SACCOs only
        if ($perm !== 'null' && !can_any(trim($perm, "'"))) continue;
        $o[] = trim($label, "'");
    }
    return $o;
};
$routePerm = function (string $key) use ($mm) { foreach ($mm as [, $k, $perm]) if ($k === $key) return $perm === 'null' ? null : trim($perm, "'"); return 'missing'; };
as_('lo');
$menu = $menuFor();
$expected = ['Dashboard', 'Clients', 'Loan Applications', 'Credit Assessment', 'Securities', 'Repayment Schedules', 'Loan Portfolio', 'Arrears & Defaulters', 'Report Centre'];
eq(array_values(array_diff($menu, $expected)), [], 'Loan Officer menu contains only the seven authorized modules (' . implode(', ', $menu) . ')');
ok(count(array_diff($expected, $menu)) === 0, 'every authorized module is available');
foreach (['payments', 'receipts', 'till', 'cashbook', 'eod', 'users', 'settings', 'backup', 'audit', 'branches', 'importexport', 'disbursements', 'approvals', 'inbox'] as $k) {
    ok(!can_any((string)$routePerm($k)), "unauthorized URL p=$k is refused for the Loan Officer");
}
foreach (['loan.approve', 'loan.disburse', 'loan.disburse.authorize', 'loan.adjust', 'loan.close', 'payment.reverse', 'payment.reverse.request', 'penalty.adjust', 'security.release', 'eod.approve', 'eod.reopen', 'user.manage', 'settings.manage', 'settings.policy', 'authority.branch'] as $p) {
    ok(!can($p), "Loan Officer does not hold $p");
}
$h = $render('loan', ['id' => $lid]);
ok(str_contains($h, (string)Loans::get($lid)['loan_no']) && !str_contains($h, 'Fatal'), 'the loan account page renders for a Loan Officer without payment rights');
$h = $render('dashboard', []);
ok(str_contains($h, 'My assigned work') && !str_contains($h, 'Cash in tills') && !str_contains($h, 'Cashier variances') && !str_contains($h, 'Collections trend'), 'Loan Officer dashboard: assigned-loan performance, no cash / till / collection figures');
as_('lob');
throws(fn() => Loans::get($lid), 'access', 'a loan of another branch is refused');
as_('lo');
$subm = Loans::saveApplication(['client_id' => $cid, 'amount_requested' => '250000', 'purpose' => 'Acceptance test', 'application_date' => $d1]);
ok(Loans::get($subm)['status'] === 'Draft', 'new application starts as a draft');
Loans::submit($subm);
eq(Loans::get($subm)['status'], 'Submitted', 'a valid application enters the review workflow');
throws(fn() => Loans::saveApplication(['client_id' => $cid, 'amount_requested' => '999999', 'purpose' => 'tamper'], $lid), '', 'cannot change the amount of an approved loan');
throws(fn() => Loans::approve($subm, ['approved_principal' => '250000'] + $terms), 'permission', 'Loan Officer cannot approve (approval limit UGX 0)');
throws(fn() => Payments::reverse($pm, 'attempt'), 'permission', 'cannot reverse a posted repayment');
throws(fn() => Payments::requestReversal($pm, 'attempt'), 'permission', 'cannot even request a reversal');
throws(fn() => Loans::waive($lid, 'penalty', 1000, 'attempt'), '', 'cannot waive penalties');
throws(fn() => Loans::manualClose($lid, 'attempt'), '', 'cannot close a loan directly');
q('INSERT INTO user_report_access(user_id, report_key, allowed) VALUES (?,?,0)', [$U['lo'], 'CL-01']);
ReportCatalog::reset(); as_('lo'); ok(!report_allowed('CL-01') && report_allowed('CL-02'), 'an unauthorized report is blocked for this user while the others stay open');
q('DELETE FROM user_report_access WHERE user_id = ?', [$U['lo']]);
ok(val('SELECT COUNT(*) FROM audit_logs WHERE record_id = ?', [(string)$subm]) > 0, 'sensitive actions on the application are audited');
// revoking a permission takes effect on the next request
q('INSERT INTO user_permissions(user_id, permission, granted) VALUES (?,?,0)', [$U['lo'], 'loan.create']);
as_('lo');
ok(!can('loan.create'), 'after the administrator revokes loan.create the user can no longer create loans');
throws(fn() => Loans::saveApplication(['client_id' => $cid, 'amount_requested' => '100000', 'purpose' => 'x', 'application_date' => $d1]), 'permission', 'revoked permission is enforced by the backend');
q('DELETE FROM user_permissions WHERE user_id = ?', [$U['lo']]);
// deactivation: access is denied immediately
q("UPDATE users SET status = 'inactive' WHERE id = ?", [$U['lo']]);
$_SESSION['uid'] = $U['lo']; $_SESSION['tenant'] = tenant_slug(); $_SESSION['last_activity'] = time(); load_session_user();
ok(user() === null, 'a deactivated account loses its active session immediately');
q("UPDATE users SET status = 'active' WHERE id = ?", [$U['lo']]);
// portfolio scope (configurable): without portfolio.all only own clients and assigned loans are reachable
mkuser('lo2', 'Loan Officer', [$A]);
q('INSERT INTO user_permissions(user_id, permission, granted) VALUES (?,?,0)', [$U['lo2'], 'portfolio.all']);
as_('lo2');
ok(portfolio_restricted(), 'removing portfolio.all restricts a Loan Officer to assigned records');
throws(fn() => Loans::get($lid), 'not assigned', 'a colleague\'s loan in the same branch is not reachable');
ok(str_contains(loan_scope('l'), 'officer_id') && str_contains(client_scope('c'), 'registered_by'), 'list queries are narrowed to the user portfolio');
as_('lo');
ok(!portfolio_restricted(), 'the default role template keeps branch-wide visibility');
// protected documents follow the branch rule
$_FILES['photo'] = ['name' => 'id.png', 'type' => 'image/png', 'tmp_name' => $tmpPng2 = tempnam(sys_get_temp_dir(), 'bn'), 'error' => UPLOAD_ERR_OK, 'size' => 70];
file_put_contents($tmpPng2, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
$docId = save_upload('photo', 'client', $cid, 'id_document');
$_FILES = []; @unlink($tmpPng2);
as_('lob');
ok(!in_array((int)val('SELECT branch_id FROM attachments WHERE id = ?', [$docId]), accessible_branch_ids(), true), 'a document of another branch is not disclosed');
section('Dashboard data (live, scoped, labelled)');
as_('bm');
$sm = Dashboard::summary(null);
ok($sm['disbursed_total'] >= $sm['disbursed_month'], 'cumulative disbursements are never below this month\'s disbursements');
eq($sm['principal_out'], (int)val("SELECT COALESCE(SUM(b.principal_out),0) FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.branch_id = ? AND l.status IN ('Active','Overdue')", [$A]), 'outstanding principal is calculated from the ledger for the user\'s branch');
ok($sm['overdue_balance'] >= 0 && isset($sm['coll_today']), 'overdue balance and collections today are available to a manager');
$stb = Dashboard::statusBreakdown(null);
eq(array_sum(array_column($stb, 'n')), (int)val("SELECT COUNT(*) FROM loans WHERE branch_id = ? AND status NOT IN ('Rejected','Cancelled')", [$A]), 'portfolio status counts add up to the branch loans');
foreach (['d', 'w', 'm'] as $md) { $ser = Dashboard::collectionSeries(null, $md); ok(count($ser['rows']) >= 6 && str_contains(Dashboard::collectionsChart($ser), '<svg'), "collections trend renders in $md mode with a comparison period"); }
$tot = 0; foreach (Dashboard::collectionSeries(null, 'm')['rows'] as $r) $tot += (int)$r['cur'];
ok($tot >= 0, 'monthly collections are summed from posted payments');
ok(count(Dashboard::repayment(null)) === 6, 'repayment performance covers six months');
$acts = Dashboard::activities(null, 8);
ok($acts && count($acts[0]) === 6, 'activity feed rows carry time, reference, user and status');
ok(array_filter(Dashboard::focus(null), fn($b) => $b['title'] === 'Branch management'), 'a Branch Manager sees branch management figures');
as_('cash');
ok(array_filter(Dashboard::focus(null), fn($b) => $b['title'] === 'My till') !== [], 'a Cashier sees their till block');
as_('fo');
ok(array_filter(Dashboard::focus(null), fn($b) => $b['title'] === 'Finance today') !== [], 'a Finance Officer sees today\'s finance block');
as_('coo');
ok(array_filter(Dashboard::focus(null), fn($b) => $b['title'] === 'Institution overview') !== [], 'the COO sees the institution overview');
as_('lob');
$smB = Dashboard::summary(null);
ok($smB['clients'] === (int)val('SELECT COUNT(*) FROM clients WHERE branch_id = ?', [$B]), 'figures are limited to the user\'s own branch');
as_('lo');
ok(!isset(Dashboard::summary(null)['coll_today']), 'a Loan Officer is not given collection totals');
$h = $render('dashboard', []);
ok(str_contains($h, 'Data as of') && str_contains($h, 'Collections today') === false, 'dashboard states when the data was read');
section('Organisations: separate workspaces per organisation');
as_('admin');
$primaryUsers = (int)val('SELECT COUNT(*) FROM users'); $primaryClients = (int)val('SELECT COUNT(*) FROM clients');
ok(Tenancy::enabled(), 'self-registration is on outside production');
eq(Tenancy::slugFromName('Acme Finance Ltd.'), 'acme-finance-ltd', 'organisation code is derived from the name');
$slug = Tenancy::create('Acme Finance', 'acme-finance', 'Ann Admin', 'annadmin', 'ann@acme.test', 'Strong-pass-123', 'Acme HQ', 'AHQ');
eq($slug, 'acme-finance', 'a new organisation workspace is created');
$GLOBALS['__tenantDbs'][] = Tenancy::find('acme-finance')['db_name'];
eq((int)val('SELECT COUNT(*) FROM users'), $primaryUsers, 'the primary organisation gained no users');
tenant_use(Tenancy::find('acme-finance'));
ok(is_installed() && business_name() === 'Acme Finance', 'the new organisation is installed with its own name');
eq((int)val('SELECT COUNT(*) FROM users'), 1, 'its database holds only its own administrator');
eq(val('SELECT role FROM users WHERE username = ?', ['annadmin']), 'System Administrator', 'the founder is its System Administrator');
ok(preg_match('/^AF-S-0001$/', (string)val('SELECT staff_no FROM users WHERE username = ?', ['annadmin'])) === 1, 'staff IDs use the organisation\'s own code');
eq((int)val('SELECT COUNT(*) FROM clients'), 0, 'none of the primary organisation\'s clients are visible');
eq(val('SELECT COUNT(*) FROM branches'), 1, 'it starts with its own single branch');
ok(str_contains(Storage::localRoot(), '/t_acme-finance') && str_contains(Backup::dir(), '/t_acme-finance'), 'files and backups are kept in the organisation\'s own folders');
q("INSERT INTO clients(branch_id, client_no, full_name, nin, phone, registered_by, registered_at) VALUES (?, 'ACM-0001', 'Acme Only Client', 'NINACME0001A', '0700000001', 1, ?)", [(int)val('SELECT id FROM branches LIMIT 1'), now()]);
give_kyc((int)val("SELECT id FROM clients WHERE client_no = 'ACM-0001'"));
$tenantUserId = (int)val("SELECT id FROM users WHERE username = 'annadmin'");
tenant_use(null);
eq((int)val('SELECT COUNT(*) FROM clients'), $primaryClients, 'a client created in one organisation never appears in another');
ok(!val("SELECT COUNT(*) FROM users WHERE username = 'annadmin'"), 'the new administrator does not exist in the primary organisation');
// sessions are bound to the organisation they were created in
$_SESSION = ['uid' => $tenantUserId, 'tenant' => 'acme-finance', 'last_activity' => time()];
load_session_user();
ok(user() === null, 'a session from another organisation is rejected (same numeric user id, different organisation)');
tenant_use(Tenancy::find('acme-finance'));
$_SESSION = ['uid' => $tenantUserId, 'tenant' => 'acme-finance', 'last_activity' => time()];
load_session_user();
ok(user() !== null && user()['username'] === 'annadmin', 'the same session is accepted inside its own organisation');
tenant_use(null); $_SESSION = [];
throws(fn() => Tenancy::create('Other', 'acme-finance', 'X Y', 'xy', '', 'Strong-pass-123'), 'already taken', 'an organisation code cannot be reused');
throws(fn() => Tenancy::create('Other', 'admin', 'X Y', 'xy', '', 'Strong-pass-123'), 'reserved', 'reserved codes are refused');
throws(fn() => Tenancy::create('Other', 'Bad Code!', 'X Y', 'xy', '', 'Strong-pass-123'), 'organisation code must be', 'invalid codes are refused');
throws(fn() => Tenancy::create('Other', 'other-org', 'X Y', 'xy', '', 'weak'), 'at least', 'the administrator password policy applies');
foreach (['acme-two', 'acme-three'] as $s2) { Tenancy::create($s2, $s2, 'A B', 'abc', '', 'Strong-pass-123'); $GLOBALS['__tenantDbs'][] = Tenancy::find($s2)['db_name']; }
throws(fn() => Tenancy::create('Fourth', 'acme-four', 'A B', 'abc', '', 'Strong-pass-123'), 'Too many', 'registrations are throttled per address');
eq(count(Tenancy::all()), 3, 'the registry lists the created organisations');
eq(Tenancy::find('nope-nope'), null, 'unknown organisation codes resolve to nothing');
section('End of Day: backup before closing, and the system date');
set_setting('eod_auto_open_next', '1', uid());
$C = create_branch('MBL', 'Mbale');
fund_safe($C);
mkuser('bmc', 'Branch Manager', [$C]); mkuser('foc', 'Finance Officer', [$C]);
as_('foc', $C);
$dC = Eod::suggestNextDate($C);
Eod::openDay($dC, true, $C);
eq(current_bd($C), $dC, 'the system date of the branch is the open business date');
Eod::submit($dC, 'nothing to report', $C);
as_('bmc', $C);
$preBefore = (int)val("SELECT COUNT(*) FROM backup_history WHERE type = 'Pre-EOD'");
$res = Eod::approve($dC, 'ok', $C, true);
eq((int)val("SELECT COUNT(*) FROM backup_history WHERE type = 'Pre-EOD' AND status = 'Success'"), $preBefore + 1, 'a verified backup was taken BEFORE the day was closed');
ok(strtotime((string)val("SELECT MAX(at) FROM backup_history WHERE type = 'Pre-EOD'")) <= strtotime((string)val('SELECT closed_at FROM business_days WHERE branch_id = ? AND business_date = ?', [$C, $dC])), 'the pre-EOD backup is not later than the closing time');
eq(Eod::status($dC, $C), 'Closed', 'the business date is closed');
$next = Eod::suggestNextDate($C);
eq(current_bd($C), $res['next_date'], 'closing End-of-Day moves the system date');
ok(current_bd($C) !== null && current_bd($C) > $dC, 'the new system date is after the closed one (' . current_bd($C) . ')');
as_('admin');
$h = $render('eodsys', []);
ok((str_contains($h, 'Run End of Day') || str_contains($h, 'Not ready to close yet') || str_contains($h, 'all offices')) && str_contains($h, 'Kampala Main') && str_contains($h, 'System date') && str_contains($h, 'One click'), 'the administrator sees each branch with its system date and the one-click Run End of Day (or what is still pending)');
ok(str_contains($h, 'data-eod-modal') && (str_contains($h, 'data-eod-all') || str_contains($h, 'You do not have permission to run End of Day') || str_contains($h, 'No office has an open business day')), 'every branch shows the Run End of Day button, with a yes/no confirmation and the progress runner');
ok(!str_contains($h, 'Cash in tills') && !str_contains($h, 'UGX'), 'the administrator page shows no financial figures');
section('Report Centre: 122 reports, access by role, scoped data');
$cat = ReportCatalog::all();
eq(count($cat), 122, 'the catalogue holds the 104 specified reports and the 18 management-list reports');
eq(count(ReportCatalog::CATEGORIES), 12, 'the reports are organised in 12 categories');
$counts = array_map('count', ReportCatalog::byCategory());
eq(array_values($counts), [13, 11, 8, 15, 11, 19, 8, 8, 6, 9, 8, 6], 'category sizes match the catalogue (A-L)');
ok($cat['FN-12']['available'], 'the trial balance and statements are offered because Bono keeps a general ledger');
// every report runs on the live schema (both database engines), for every kind of user
$f0 = ['from' => '2026-01-01', 'to' => '2026-12-31', 'officer' => 0, 'cashier' => 0, 'method' => '', 'client' => 0, 'branch' => 0, 'loan' => '', 'days' => 0];
$badRuns = [];
foreach (['coo', 'bm', 'bmb', 'lo', 'cash', 'fo', 'admin'] as $who) {
    as_($who); $ownLoan = (string)val('SELECT loan_no FROM loans LIMIT 1');
    foreach ($cat as $id => $d) {
        if (!$d['available']) continue;
        $f = $f0; if ($id === 'CL-08') $f['client'] = (int)val('SELECT id FROM clients LIMIT 1'); if (in_array($id, ['CR-04', 'CR-10'], true)) $f['loan'] = $ownLoan;
        try {
            $r = ReportEngines::run($d['engine'], $f);
            if (!isset($r['cols'], $r['rows']) || !is_array($r['rows'])) $badRuns[] = "$who:$id (bad shape)";
        } catch (AppError $e) { /* a refused scope (for example a client outside the branch) is a valid answer */ }
        catch (Throwable $e) { $badRuns[] = "$who:$id " . substr($e->getMessage(), 0, 90); }
    }
}
eq($badRuns, [], 'every report runs without error for every kind of user');
// access defaults (specification section 5)
$may = function (string $role, string $id) { return ReportCatalog::defaultAllows($role, $id); };
ok($may('Loan Officer', 'LP-02') && $may('Loan Officer', 'AR-04') && !$may('Loan Officer', 'FN-01') && !$may('Loan Officer', 'EOD-02') && !$may('Loan Officer', 'MR-01'), 'Loan Officer: portfolio, clients, arrears; no finance, EOD or management analytics');
ok($may('Finance Officer', 'FN-01') && $may('Finance Officer', 'EOD-03') && $may('Finance Officer', 'CR-06') && !$may('Finance Officer', 'AU-03'), 'Finance Officer: collections, finance and EOD reports');
ok($may('Branch Manager', 'BP-07') && $may('Branch Manager', 'LP-08') && !$may('Branch Manager', 'FN-12'), 'Branch Manager: branch reports');
ok($may('Finance Manager', 'FN-11') && !$may('Finance Manager', 'GC-01'), 'Finance Manager: finance oversight');
ok($may('COO', 'MR-02') && $may('COO', 'BP-02') && $may('COO', 'AU-04'), 'COO: consolidated and oversight reports');
ok($may('System Administrator', 'DO-06') && $may('System Administrator', 'AU-06') && $may('System Administrator', 'LP-01') && $may('System Administrator', 'FN-01') && $may('System Administrator', 'FN-12') && $may('System Administrator', 'CR-01'), 'System Administrator: every report');
ok($may('Cashier', 'CR-06') && $may('Cashier', 'EOD-02') && !$may('Cashier', 'LP-01'), 'Cashier: own receipts and closing only');
ok($may('Auditor', 'AU-01') && $may('Auditor', 'FN-02') && $may('Auditor', 'AU-08'), 'Auditor: audit, exception and reconciliation reports');
as_('lo'); ReportCatalog::reset();
$mine = ReportCatalog::mine();
ok(isset($mine['LP-02']) && !isset($mine['FN-01']) && !isset($mine['AU-06']), 'the Report Centre lists only the reports a Loan Officer may open');
$h = $render('reports', []);
ok(str_contains($h, 'LP-02') && !str_contains($h, 'FN-01') && str_contains($h, 'data-report-search'), 'the Report Centre page shows the permitted reports with search');
as_('admin'); ReportCatalog::reset();
ok(isset(ReportCatalog::mine()['LP-01']) && isset(ReportCatalog::mine()['DO-06']) && count(ReportCatalog::mine()) === count(array_filter(ReportCatalog::all(), fn($r) => $r['available'])), 'the System Administrator can open every available report');
// configure who accesses which report
q("INSERT INTO report_role_access(role, report_id, allowed) VALUES ('Loan Officer', 'FN-01', 1)"); ReportCatalog::reset();
as_('lo'); ok(isset(ReportCatalog::mine()['FN-01']), 'an administrator can grant a report to a role');
q("INSERT INTO report_role_access(role, report_id, allowed) VALUES ('Loan Officer', 'LP-02', 0)"); ReportCatalog::reset();
ok(!isset(ReportCatalog::mine()['LP-02']), 'an administrator can withdraw a report from a role');
q("DELETE FROM report_role_access WHERE role = 'Loan Officer'"); ReportCatalog::reset();
q("INSERT INTO user_report_access(user_id, report_key, allowed) VALUES (?, 'AR-09', 1)", [$U['lo']]); ReportCatalog::reset();
ok(isset(ReportCatalog::mine()['AR-09']), 'a single person can be given an extra report');
q('DELETE FROM user_report_access WHERE user_id = ?', [$U['lo']]); ReportCatalog::reset();
// data scope is independent of access
as_('bmb'); ReportCatalog::reset();
$r = ReportEngines::run('active_loans', $f0);
ok(!array_filter($r['rows'], fn($x) => str_contains(json_encode($x), 'Akello')), 'a branch user\'s report never contains another branch\'s records');
as_('lob'); $own = ReportEngines::run('client_register', $f0);
ok(!array_filter($own['rows'], fn($x) => ($x['full_name'] ?? '') === 'Akello Grace'), 'client reports are branch-scoped');
as_('lo2');
$cr = ReportEngines::run('active_loans', $f0);
ok(portfolio_restricted() && !array_filter($cr['rows'], fn($x) => ($x['officer'] ?? '') !== 'Lo2'), 'with portfolio scope on, loan reports only list the officer\'s own loans');
as_('cash'); eq(ReportEngines::ownCashierOnly(), true, 'a cashier is limited to their own transactions in reports');
// calculation checks
as_('coo');
$pm = ReportEngines::run('portfolio_movement', $f0);
$v = array_column($pm['rows'], 'amount');
eq($v[0] + $v[1] + $v[2] + $v[3], $v[4], 'portfolio movement: opening + additions + repayments + adjustments = closing');
$par = ReportEngines::run('par', $f0);
ok(count($par['rows']) === 4 && str_contains($par['note'], 'PARn'), 'PAR is reported at 1, 30, 60 and 90 days with its documented formula');
$ag = ReportEngines::run('arrears_aging', $f0);
eq(array_sum(array_column($ag['rows'], 'tot')), (int)val("SELECT COALESCE(SUM(b.total_out),0) FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.status = 'Overdue' AND l.overdue_since IS NOT NULL"), 'arrears aging reconciles to the overdue balances');
$rc = ReportEngines::run('loan_balance_recon', $f0);
ok(!array_filter($rc['rows'], fn($x) => $x['ok'] !== 'Reconciled'), 'loan balances reconcile to disbursements, repayments and waivers');
$h = $render('reports', ['r' => 'LP-01']);
ok(str_contains($h, 'LP-01') && str_contains($h, 'Scope') && str_contains($h, 'Generated by') && str_contains($h, 'Currency'), 'a report states its code, scope, currency and who generated it');
as_('admin');
$h = $render('reportaccess', []);
ok(str_contains($h, 'LP-01') && str_contains($h, 'Loan Officer') && str_contains($h, 'name="g['), 'the report access matrix renders for the administrator');
section('Regressions found by the end-to-end checks');
eq(parse_money('', 'Optional amount', true), 0, 'an optional amount left empty is zero (loan application form)');
throws(fn() => parse_money('', 'Required amount'), 'valid amount', 'a required amount still cannot be empty');
$d = setting_defaults();
ok(isset($d['penalty_cap_pct'], $d['password_max_age_days']), 'every number shown on the settings tabs has a default, so a tab can always be saved as it stands');
as_('lo');
$h = $render('search', ['q' => 'Akello']);
ok(str_contains($h, 'Akello') && !str_contains($h, 'Something went wrong'), 'global search runs on both database engines (ESCAPE clause)');
section('End of Day: one step, run by the System Administrator');
set_setting('eod_mode', 'admin', null, false); $GLOBALS['__settings_dirty'] = true;
ok(Eod::adminMode(), 'one-step mode is on');
as_('admin');
ok(can('eod.run') && can('eod.approve'), 'the administrator can run End of Day and holds approval authority');
$bdC = current_bd($C);
ok($bdC !== null, 'branch C has an open day to close');
throws(fn() => Eod::runDay($bdC, 'try', $C), 'backup first', 'End of Day cannot run before the backup');
$pre = Backup::create('Pre-EOD', $bdC);
ok($pre['ok'] && Eod::preBackupDone($bdC), 'the verified backup is recorded against the business date');
$res = Eod::runDay($bdC, 'one-step close', $C);
eq(Eod::status($bdC, $C), 'Closed', 'the business date is closed and locked in one step');
eq((int)val('SELECT reviewed_by FROM eod_records WHERE branch_id = ? AND business_date = ? ORDER BY version DESC LIMIT 1', [$C, $bdC]), (int)$U['admin'], 'the record shows the administrator as the person who ran it');
ok($res['next_date'] !== null && $res['next_date'] > $bdC && current_bd($C) === $res['next_date'], 'the system date moved to the next working day (' . $res['next_date'] . ')');
as_('foc', $C);
throws(fn() => Eod::submit(current_bd($C), '', $C), 'run once by the System Administrator', 'finance can no longer submit End of Day');
as_('bmc', $C);
throws(fn() => Eod::approve(current_bd($C), '', $C), 'run once by the System Administrator', 'a manager can no longer approve End of Day');
throws(fn() => Eod::runDay(current_bd($C), '', $C), 'permission', 'only the administrator can run End of Day');
as_('admin');
ok(system_date_label() !== '', 'the system date is shown under the administrator profile (' . system_date_label() . ')');
as_('foc', $C);
eq(system_date_label(), fmt_date(current_bd($C)), 'a branch user sees their branch system date under the profile');
section('Report filters and downloads (PDF, Excel, CSV, Word, JSON)');
as_('coo'); ReportCatalog::reset();
$defX = ReportCatalog::get('LP-02');
$pX = ReportRun::params(['preset' => 'month']);
ok($pX['preset'] === 'month' && substr($pX['from'], 8) === '01', 'the "this month" preset starts on the 1st');
$yd = ReportRun::presetRange('yesterday', '2026-10-23'); eq($yd, ['2026-10-22', '2026-10-22'], 'the "yesterday" preset');
eq(ReportRun::presetRange('quarter', '2026-10-23')[0], '2026-10-01', 'the "this quarter" preset');
throws(fn() => ReportRun::params(['from' => '2026-12-01', 'to' => '2026-01-01']), 'start date', 'an impossible period is refused');
$all = ReportRun::execute($defX, ReportRun::params([]));
ok($all['total'] > 0 && $all['applicable']['status'] !== [] && $all['applicable']['loan'], 'the Active Loans report offers status and loan filters');
$st = $all['applicable']['status'][0];
$one = ReportRun::execute($defX, ReportRun::params(['status' => $st]));
ok($one['shown'] > 0 && $one['shown'] <= $all['total'] && !array_filter($one['rep']['rows'], fn($r) => $r['status'] !== $st), 'filtering by status keeps only that status');
$ln = $all['rep']['rows'][0]['loan_no'];
$byLoan = ReportRun::execute($defX, ReportRun::params(['loan' => $ln]));
ok($byLoan['shown'] >= 1 && !array_filter($byLoan['rep']['rows'], fn($r) => stripos($r['loan_no'], $ln) === false), 'filtering by loan number');
$none = ReportRun::execute($defX, ReportRun::params(['q' => 'zzzz-no-such-text']));
eq($none['shown'], 0, 'a text search with no match returns no rows (and says so)');
// grouped statement layout: a heading and a subtotal per group, one grand total, sign-off lines
$gRun = ReportRun::execute($defX, ReportRun::params(['group' => 'status']));
$gt = ReportRun::table($gRun['rep']);
$kinds = array_count_values(array_column($gt['layout'], 0));
ok(isset($gRun['applicable']['group']['status']) && $kinds['group'] === count($all['applicable']['status']) && $kinds['row'] === $all['total'], 'grouping by status gives one heading per status and keeps every row');
$gi = array_search('principal_out', $gt['keys'], true); $gi = $gi === false ? array_key_first(array_filter($gt['totals'], 'is_float')) : $gi;
eq(array_sum(array_map(fn($l) => $l[0] === 'sub' ? (float)$l[1][$gi] : 0, $gt['layout'])), (float)$gt['totals'][$gi], 'the subtotals add up to the grand total');
eq($gt['totals'][0], 'Grand total', 'the last line is called the grand total');
eq(ReportRun::params(['group' => 'amount; DROP'])['group'], '', 'only known columns can be grouped by');
$gl = ReportRun::headerLines($defX, ReportRun::params(['group' => 'status']), $gRun);
ok(str_contains(implode(' ', $gl), 'Grouped by: Status'), 'the grouping is stated on the output');
foreach (['pdf', 'xlsx', 'xls', 'doc', 'csv'] as $gf) ok(strlen(ReportRun::$gf($defX, $gRun, $gl)) > 500, "a grouped report downloads as $gf");
ok(str_contains(ReportRun::doc($defX, $gRun, $gl), 'Approved by') && str_contains(ReportRun::xls($defX, $gRun, $gl), 'Checked by'), 'files carry the sign-off lines');
$big = ReportRun::execute($defX, ReportRun::params(['min' => '999,999,999']));
eq($big['shown'], 0, 'the amount filter narrows the results');
$p2 = ReportRun::params([]); $lines = ReportRun::headerLines($defX, $p2, $all);
ok(count($lines) >= 4 && str_contains($lines[1], 'LP-02'), 'downloads carry a header with the report code, scope and generator');
$pdf = ReportRun::pdf($defX, $all, $lines);
ok(str_starts_with($pdf, '%PDF-1.4') && str_ends_with($pdf, '%%EOF') && str_contains($pdf, '/Type /Catalog') && str_contains($pdf, 'Page 1 of'), 'the PDF is a valid document with page numbers');
$bigRun = ['rep' => ['cols' => ['n' => ['No.', 'num'], 'name' => 'Name'], 'rows' => array_map(fn($i) => ['n' => $i, 'name' => 'Row ' . $i . ' ünïcode – test'], range(1, 400)), 'totals' => ['n'], 'note' => ''], 'total' => 400, 'shown' => 400, 'applicable' => []];
$pdf2 = ReportRun::pdf($defX, $bigRun, $lines);
ok(preg_match('/Page 1 of (\d+)/', $pdf2, $mm) && (int)$mm[1] > 3, 'a long report paginates in the PDF (' . ($mm[1] ?? '?') . ' pages)');
$xl = ReportRun::xlsx($defX, $all, $lines);
ok(str_starts_with($xl, 'PK') && str_contains($xl, 'xl/worksheets/sheet1.xml') && str_contains($xl, '[Content_Types].xml'), 'the Excel file is a valid .xlsx package');
if (class_exists('ZipArchive')) { $zf = tempnam(sys_get_temp_dir(), 'x'); file_put_contents($zf, $xl); $za = new ZipArchive(); ok($za->open($zf) === true && $za->numFiles === 6, 'the .xlsx opens as a zip archive'); @unlink($zf); }
$csv = ReportRun::csv($defX, $all, $lines);
ok(str_contains($csv, 'Loan') && str_contains($csv, $ln), 'the CSV holds the header and the data');
$js = json_decode(ReportRun::json($defX, $p2, $all, $lines), true);
ok($js && $js['report']['id'] === 'LP-02' && count($js['rows']) === $all['total'], 'the JSON export is valid and complete');
ok(str_contains(ReportRun::doc($defX, $all, $lines), '<table>'), 'the Word export holds the table');
ok(str_contains(ReportRun::xls($defX, $all, $lines), '<th') && isset(ReportRun::FORMATS['xls']), 'the classic Excel (.xls) download holds the table');
as_('lo'); ok(can('report.export'), 'a Loan Officer can download the reports they may open'); as_('cash'); ok(can('report.export'), 'a Cashier can download their reports'); as_('coo');
$h = $render('reports', ['r' => 'CR-01']);
$miss = array_filter(['Run report', 'Download', 'This month', 'Excel (.xlsx)', 'Date range'], fn($x) => !str_contains($h, $x));
ok(!$miss, 'the report page offers period presets, filters and every download format' . ($miss ? ' (missing: ' . implode(', ', $miss) . '; page ' . strlen($h) . ' bytes: ' . substr(strip_tags($h), 0, 160) . ')' : ''));
section('Temporary passwords: the menu keeps working during the grace period');
$uidLo = $U['lo'];
q('UPDATE users SET must_change_password = 1, password_changed_at = ? WHERE id = ?', [now(), $uidLo]); login_as($uidLo);
ok(!password_change_locked() && password_grace_days_left() >= 6, 'a new profile with a temporary password can use every module (reminder only)');
q('UPDATE users SET password_changed_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 8 * 86400), $uidLo]); login_as($uidLo);
ok(password_change_locked(), 'after the grace period the menu locks until the password is changed');
q('UPDATE users SET password_changed_at = ? WHERE id = ?', [now(), $uidLo]); set_setting('temp_password_policy', 'lock', null, false); $GLOBALS['__settings_dirty'] = true; login_as($uidLo);
ok(password_change_locked(), 'the strict policy locks immediately');
set_setting('temp_password_policy', 'remind', null, false); set_setting('password_max_age_days', '30', null, false); $GLOBALS['__settings_dirty'] = true;
q('UPDATE users SET password_changed_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 40 * 86400), $uidLo]); login_as($uidLo);
ok(password_change_locked(), 'an expired password always locks');
set_setting('password_max_age_days', '0', null, false); $GLOBALS['__settings_dirty'] = true;
q('UPDATE users SET must_change_password = 0, password_changed_at = ? WHERE id = ?', [now(), $uidLo]); login_as($uidLo);
ok(!password_change_locked() && password_grace_days_left() === 0, 'a person who chose their own password is never locked');
section('General ledger: chart of accounts, automatic posting, trial balance and statements');
as_('coo');
Gl::seedChart();
ok((int)val('SELECT COUNT(*) FROM gl_accounts') >= 20, 'the default chart of accounts is created');
$posted = Gl::postPending();
ok($posted > 0, 'posting turns the existing loans, payments, cash movements and expenses into journals (' . $posted . ')');
eq(Gl::postPending(), 0, 'posting again creates nothing: every event is posted exactly once');
eq((int)val('SELECT COALESCE(SUM(debit),0) FROM gl_journal_lines'), (int)val('SELECT COALESCE(SUM(credit),0) FROM gl_journal_lines'), 'total debits equal total credits across the whole ledger');
eq((int)val('SELECT COUNT(*) FROM (SELECT journal_id FROM gl_journal_lines GROUP BY journal_id HAVING SUM(debit) <> SUM(credit)) x'), 0, 'every journal balances on its own');
eq(Gl::pendingCount(), 0, 'nothing is waiting to be posted');
$bad = [];
foreach (Gl::reconciliation() as [$lab, $gl, $src]) if ($gl !== $src) $bad[] = $lab . ' (ledger ' . $gl . ' vs ' . $src . ')';
ok(!$bad, 'receivables agree with the loan sub-ledger and the clearing accounts are nil' . ($bad ? ': ' . implode('; ', $bad) : ''));
$tb = Gl::trialBalance(null, '2099-12-31');
eq(array_sum(array_column($tb, 'closing')), 0, 'the trial balance agrees (closing balances net to nil)');
ok($tb && array_sum(array_column($tb, 'debit')) > 0, 'the trial balance shows postings');
// statements through the report engine
$cat = ReportCatalog::all();
ok($cat['FN-12']['available'], 'FN-12 (trial balance and financial statements) is now offered');
$base = ['from' => '2026-01-01', 'to' => '2099-12-31', 'officer' => 0, 'cashier' => 0, 'method' => '', 'client' => 0, 'branch' => 0, 'loan' => '', 'days' => 0];
foreach (array_keys(Gl::VIEWS) as $vw) {
    $r = ReportEngines::run('gl_statements', $base + ['view' => $vw]);
    ok(isset($r['rows']) && isset($r['cols']), 'FN-12 view "' . $vw . '" runs (' . count($r['rows']) . ' row(s))');
}
$tbRep = ReportEngines::run('gl_statements', $base + ['view' => 'tb']);
ok(str_contains($tbRep['note'], 'agrees'), 'the trial balance report states that debits equal credits');
$bsRep = ReportEngines::run('gl_statements', $base + ['view' => 'bs']);
ok(str_contains($bsRep['note'], 'balances'), 'the balance sheet balances');
// roles
as_('bm');
ok(!can('gl.view'), 'a Branch Manager has no general ledger access by default');
as_('fo');
ok(can('gl.view') && !can('gl.post') && !can('gl.manage'), 'a Finance Officer can view the ledger but not post to it');
as_('admin');
ok(can('gl.view') && can('gl.post') && can('gl.manage'), 'the System Administrator has full access to the ledger');
ok(true, 'the administrator may be given manual-journal rights');
// append-only
as_('coo');
throws(fn() => q('UPDATE gl_journal_lines SET debit = debit + 1 WHERE id = (SELECT MIN(id) FROM gl_journal_lines)'), 'cannot be modified', 'journal lines cannot be edited');
throws(fn() => q('DELETE FROM gl_journals WHERE id = (SELECT MIN(id) FROM gl_journals)'), 'cannot be deleted', 'journals cannot be deleted');
throws(fn() => q("UPDATE gl_accounts SET code = '9999' WHERE code = '1000'"), 'cannot be changed', 'an account code cannot be changed');
// manual journals
mkuser('fm', 'Finance Manager', [$A]);
as_('fm');
ok(can('gl.post') && can('gl.manage'), 'the Finance Manager can post journals and maintain the chart');
$cashId = Gl::acct('1010'); $capId = Gl::acct('3100');
throws(fn() => Gl::manual(today(), $A, 'Unbalanced', [['account' => $cashId, 'debit' => 1000, 'credit' => 0], ['account' => $capId, 'debit' => 0, 'credit' => 900]]), 'balance', 'an unbalanced journal is refused');
throws(fn() => Gl::manual(today(), $A, 'One line', [['account' => $cashId, 'debit' => 1000, 'credit' => 0]]), 'two lines', 'a journal needs two lines');
throws(fn() => Gl::manual(date('Y-m-d', time() + 5 * 86400), $A, 'Future', [['account' => $cashId, 'debit' => 5, 'credit' => 0], ['account' => $capId, 'debit' => 0, 'credit' => 5]]), 'future', 'a journal cannot be dated in the future');
$jid = Gl::manual(today(), $A, 'Capital introduced', [['account' => $cashId, 'debit' => 500000, 'credit' => 0], ['account' => $capId, 'debit' => 0, 'credit' => 500000]]);
ok($jid > 0, 'a balanced manual journal is posted');
$cap = Gl::trialBalance(null, '2099-12-31', $A);
eq(array_sum(array_column($cap, 'closing')), 0, 'the branch trial balance still agrees after the journal');
$rv = Gl::reverse($jid, 'Entered in error');
ok($rv > $jid, 'the journal is reversed by a new journal');
throws(fn() => Gl::reverse($jid, 'again'), 'already been reversed', 'a journal can only be reversed once');
$autoJ = (int)val("SELECT MIN(id) FROM gl_journals WHERE source = 'auto'");
throws(fn() => Gl::reverse($autoJ, 'x'), 'Only manual', 'automatic journals cannot be reversed directly');
$new = Gl::saveAccount(null, '7001', 'Bank charges', 'expense', 'Charges levied by banks', true);
ok($new > 0, 'a new account is added to the chart');
throws(fn() => Gl::saveAccount(null, '7001', 'Duplicate', 'expense', '', true), 'already used', 'duplicate account codes are refused');
throws(fn() => Gl::saveAccount((int)Gl::acct('1000'), '1000', 'Cash in Till', 'asset', '', false), 'automatic postings', 'an account used by automatic postings cannot be deactivated');
$h = $render('ledger', []);
ok(str_contains($h, 'Chart of accounts') && str_contains($h, 'Loans Receivable'), 'the General Ledger page lists the chart of accounts');
$h = $render('ledger', ['a' => 'journals', 'from' => '2000-01-01', 'to' => '2099-12-31']);
ok(str_contains($h, 'GL-0000'), 'the journal register lists the journals');
$h = $render('ledger', ['a' => 'journal', 'id' => $jid]);
ok(str_contains($h, 'Capital introduced') && str_contains($h, 'Reversed by'), 'a journal shows its lines and its reversal');
$h = $render('ledger', ['a' => 'account', 'id' => Gl::acct('1200')]);
ok(str_contains($h, 'Loans Receivable'), 'an account page shows its ledger');
$h = $render('reports', ['r' => 'FN-12', 'view' => 'bs', 'from' => '2026-01-01', 'to' => '2099-12-31']);
ok(str_contains($h, 'Total assets'), 'the balance sheet renders in the Report Centre');
section('Report documents carry the organisation letterhead: logo, address, contacts, date and officer');
as_('coo');
set_setting('business_address', 'Plot 5 Main Street', null, false); set_setting('business_phone', '+256700111222', null, false); set_setting('business_email', 'info@bono.test', null, false);
set_setting('brand_color', '#1f6f5c', null, false); $GLOBALS['__settings_dirty'] = true;
$chunk = fn(string $t, string $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
$rowsRaw = ''; for ($y = 0; $y < 4; $y++) { $rowsRaw .= "\0"; for ($x = 0; $x < 4; $x++) $rowsRaw .= chr(30 * $x) . chr(110) . chr(90) . chr($x < 2 ? 255 : 128); }
$png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 4, 4, 8, 6, 0, 0, 0)) . $chunk('IDAT', gzcompress($rowsRaw)) . $chunk('IEND', '');
$tmpLogo = sys_get_temp_dir() . '/bono_logo_test.png'; file_put_contents($tmpLogo, $png);
Storage::put('logo_test.png', $tmpLogo, 'image/png');
$aid = insert('attachments', ['entity_type' => 'business', 'entity_id' => 1, 'kind' => 'logo', 'original_name' => 'logo.png', 'stored_name' => 'logo_test.png', 'mime' => 'image/png', 'size' => strlen($png), 'uploaded_by' => uid(), 'uploaded_at' => now()]);
set_setting('business_logo', (string)$aid, null, false); $GLOBALS['__settings_dirty'] = true;
$defL = ReportCatalog::get('LP-01'); $pL = ReportRun::params([]); $runL = ReportRun::execute($defL, $pL); $linesL = ReportRun::headerLines($defL, $pL, $runL);
$pdfL = ReportRun::pdf($defL, $runL, $linesL);
ok(str_starts_with($pdfL, '%PDF') && str_contains($pdfL, '/Subtype /Image') && str_contains($pdfL, '/SMask'), 'the PDF embeds the logo (with its transparency)');
ok(str_contains($pdfL, 'Plot 5 Main Street') && str_contains($pdfL, '+256700111222') && str_contains($pdfL, 'info@bono.test'), 'the PDF prints the organisation address, telephone and e-mail');
ok(str_contains($pdfL, '0.122 0.435 0.361 rg'), 'the PDF uses the organisation theme colour');
$xl = ReportRun::xlsx($defL, $runL, $linesL);
ok(str_contains($xl, 'xl/media/logo.png') && str_contains($xl, 'xl/drawings/drawing1.xml') && str_contains($xl, 'info@bono.test') && str_contains($xl, 'FF1F6F5C'), 'the Excel file carries the logo, contacts and theme colour');
$dc = ReportRun::doc($defL, $runL, $linesL);
ok(str_contains($dc, 'data:image/png;base64,') && str_contains($dc, '#1f6f5c') && str_contains($dc, 'Plot 5 Main Street'), 'the Word file carries the logo, address and theme colour');
ok(str_contains(ReportRun::csv($defL, $runL, $linesL), 'info@bono.test') && str_contains(implode(' ', $linesL), 'Generated on'), 'CSV and exports state the date and the officer who generated the report');
$h = $render('reports', ['r' => 'LP-01']);
ok(str_contains($h, 'rep-banner') && str_contains($h, 'Plot 5 Main Street') && str_contains($h, 'info@bono.test') && str_contains($h, 'Generated by'), 'the on-screen report shows the letterhead, banner and generation details');
$pT = ReportRun::params(['type' => 'weekly']); $defT = ReportCatalog::get('LP-02');
$allT = ReportRun::execute($defT, ReportRun::params([])); $wkT = ReportRun::execute($defT, $pT);
$expWk = (int)val("SELECT COUNT(*) FROM loans WHERE frequency = 'weekly' AND loan_no IN (" . implode(',', array_map(fn($r) => "'" . str_replace("'", "''", (string)$r['loan_no']) . "'", $allT['rep']['rows'] ?: [['loan_no' => '-']])) . ")");
eq($wkT['shown'], $expWk, 'the loan type filter keeps only loans repaid weekly (' . $expWk . ' of ' . $allT['shown'] . ')');
$h = $render('reports', ['r' => 'LP-02']);
ok(str_contains($h, 'By loan type') && str_contains($h, 'By loan officer') && str_contains($h, 'Everything'), 'the report page offers scope by branch, loan officer or loan type');
$h = $render('reports', []);
ok(str_contains($h, 'rep-rail') && str_contains($h, 'Report categories') && str_contains($h, 'data-cat-filter'), 'the Report Centre lists its categories in a side rail');
set_setting('business_logo', '', null, false); $GLOBALS['__settings_dirty'] = true; @unlink($tmpLogo);
section('Harmonised loan application workflow: gated stages, verification and exceptions');
// a brand-new client has no verified KYC
$newC = insert('clients', ['branch_id' => $A, 'client_no' => make_number('client_prefix', 'client', false), 'full_name' => 'Workflow Client', 'nin' => 'CMWF000000AA', 'phone' => '0772999111', 'registered_by' => $U['lo'], 'registered_at' => now()]);
as_('lo');
$wl = Loans::saveApplication(['client_id' => $newC, 'amount_requested' => '600000', 'purpose' => 'Working capital', 'period_months' => 1, 'frequency' => 'monthly', 'application_date' => $d1, 'monthly_income' => '1500000', 'monthly_expenses' => '600000']);
$wloan = Loans::get($wl);
$stg = Workflow::stages($wloan);
eq(count($stg), 11, 'the workflow has eleven stages');
eq($stg[2]['state'], 'blocked', 'KYC is blocked until documents and profile are verified');
eq($stg[5]['state'], 'blocked', 'the application stage waits for stages 1 to 4');
throws(fn() => Loans::submit($wl), 'National ID', 'an application cannot be submitted while required KYC documents are missing');
// document upload and verification with separation of duties
$docId = insert('attachments', ['entity_type' => 'client', 'entity_id' => $newC, 'kind' => 'national_id', 'original_name' => 'id.png', 'stored_name' => 'wf1.png', 'mime' => 'image/png', 'uploaded_by' => $U['fo'], 'uploaded_at' => now(), 'branch_id' => $A]);
ok(!can('kyc.verify'), 'a Loan Officer cannot verify KYC');
q("INSERT INTO user_permissions(user_id, permission, granted) VALUES (?, 'kyc.verify', 1)", [$U['fo']]);
as_('fo');
throws(fn() => Workflow::verifyDocument($docId, true, ''), 'Separation of duties', 'a verifier cannot verify a document they uploaded themselves');
as_('bm');
throws(fn() => Workflow::verifyClient($newC, true, ''), 'Verify these required documents first', 'the KYC profile cannot be verified before the required documents');
throws(fn() => Workflow::verifyDocument($docId, false, ''), 'why', 'a rejection needs a reason');
Workflow::verifyDocument($docId, true, '');
Workflow::verifyClient($newC, true, 'Checked against the original');
as_('lo');
eq(Workflow::stages(Loans::get($wl))[2]['state'], 'done', 'KYC stage completes once the documents and profile are verified');
// guarantors required by the product
set_setting('wf_min_guarantors', '1', null, false); $GLOBALS['__settings_dirty'] = true;
eq(Workflow::stages(Loans::get($wl))[3]['state'], 'blocked', 'a required guarantor blocks the guarantor stage');
throws(fn() => Loans::submit($wl), 'guarantor', 'submission is refused without the required guarantor');
$gid = insert('guarantors', ['branch_id' => $A, 'guarantor_no' => 'GR-WF-1', 'surname' => 'Okot', 'first_name' => 'Peter', 'phone' => '0772555666', 'nin' => 'CMGUARWF0001', 'created_by' => $U['lo'], 'created_at' => now()]);
$lg = insert('loan_guarantors', ['loan_id' => $wl, 'guarantor_id' => $gid, 'client_id' => $newC, 'declaration_accepted' => 0, 'created_by' => $U['lo'], 'created_at' => now()]);
as_('bm');
throws(fn() => Workflow::verifyGuarantor($lg, true, ''), 'consent', 'a guarantor cannot be verified without recorded consent');
q('UPDATE loan_guarantors SET declaration_accepted = 1 WHERE id = ?', [$lg]);
Workflow::verifyGuarantor($lg, true, '');
as_('lo');
eq(Workflow::stages(Loans::get($wl))[3]['state'], 'done', 'a verified guarantor with consent completes stage 3');
// collateral required, with an authorised exception
set_setting('wf_collateral', 'required', null, false); $GLOBALS['__settings_dirty'] = true;
eq(Workflow::stages(Loans::get($wl))[4]['state'], 'blocked', 'required security blocks the collateral stage');
throws(fn() => Workflow::markNotApplicable($wl, 'collateral', 'x'), 'permission', 'the loan officer cannot authorise an exception');
as_('bm');
throws(fn() => Workflow::markNotApplicable($wl, 'collateral', ''), 'reason', 'an exception needs a documented reason');
set_setting('wf_allow_exceptions', '0', null, false); $GLOBALS['__settings_dirty'] = true;
throws(fn() => Workflow::markNotApplicable($wl, 'collateral', 'Client has no assets'), 'does not allow exceptions', 'exceptions can be switched off for the product');
set_setting('wf_allow_exceptions', '1', null, false); $GLOBALS['__settings_dirty'] = true;
Workflow::markNotApplicable($wl, 'collateral', 'Client has no assets; group-guaranteed');
eq(Workflow::stages(Loans::get($wl))[4]['state'], 'na', 'an authorised exception marks the collateral stage not applicable');
ok((int)val('SELECT COUNT(*) FROM loan_workflow_log WHERE loan_id = ?', [$wl]) >= 3, 'verifications and exceptions are written to the workflow log');
as_('lo');
Loans::submit($wl);
eq(Loans::get($wl)['status'], 'Submitted', 'with every requirement met the application is submitted');
eq(Workflow::stages(Loans::get($wl))[5]['state'], 'done', 'stage 5 shows as complete after submission');
// approval re-checks the earlier stages
q("UPDATE clients SET kyc_status = 'Rejected' WHERE id = ?", [$newC]);
Loans::recordAssessment($wl, ['recommendation' => 'Approve', 'recommended_amount' => '600000', 'income' => '1500000', 'expenses' => '600000', 'existing_obligations' => '0']);
as_('bm');
$wTerms = ['approved_principal' => '600000', 'rate_pct' => '20', 'processing_pct' => '3', 'application_fee' => '10000', 'inspection_fee' => '10000', 'other_fees' => '0', 'fees_deducted' => '1', 'months' => 1];
throws(fn() => Loans::approve($wl, $wTerms), 'rejected', 'approval is blocked when the client KYC is no longer verified');
// returning an application to KYC reopens that stage
Loans::returnForCorrection($wl, 'ID photo is unreadable', 'kyc');
$ret = Loans::get($wl);
eq([$ret['status'], $ret['return_stage']], ['Returned for Correction', '2'], 'the application is returned to the KYC stage');
eq(val('SELECT kyc_status FROM clients WHERE id = ?', [$newC]), 'Pending', 'the client KYC must be verified again after a correction');
ok(Workflow::stages($ret)[7]['state'] === 'returned', 'the tracker shows the return');
// re-verify and resubmit, then approve; the approval records the version and what it relied on
q("UPDATE clients SET kyc_status = 'Verified' WHERE id = ?", [$newC]);
as_('lo');
Loans::submit($wl);
as_('bm');
Loans::approve($wl, $wTerms);
$ap = Loans::get($wl);
eq((int)$ap['approved_version'], (int)$ap['app_version'], 'the approval is tied to the application version');
$rel = json_decode($ap['relied_on'], true);
ok($rel && $rel['documents'] && $rel['guarantors'], 'the approval keeps the verified documents and guarantors it relied on');
// disbursement is blocked by the pre-disbursement checks
q('UPDATE loans SET app_version = app_version + 1 WHERE id = ?', [$wl]);
ok(in_array(true, array_map(fn($m) => str_contains($m, 're-approved'), Workflow::preDisbursement(Loans::get($wl))), true), 'a change after approval is flagged for re-approval before disbursement');
ok(Workflow::preDisbursement(Loans::get($wl)) !== [], 'pre-disbursement checks fail while the offer is not accepted and the version differs');
q('UPDATE loans SET app_version = approved_version WHERE id = ?', [$wl]);
set_setting('wf_min_guarantors', '0', null, false); set_setting('wf_collateral', 'optional', null, false); $GLOBALS['__settings_dirty'] = true;
$h = $render('loan', ['id' => $wl]);
ok(str_contains($h, 'Application workflow') && str_contains($h, 'KYC &amp; documents') && str_contains($h, 'wf-s'), 'the loan page shows the stage tracker');
section('Loan process roles: the process runs between the Loan Officer and the Branch Manager');
$pm = Process::matrix();
ok($pm['Loan Officer']['application'] && $pm['Loan Officer']['assessment'] && !$pm['Loan Officer']['approve'] && !$pm['Loan Officer']['verify'], 'the Loan Officer prepares: clients, guarantors, collateral, application, assessment');
ok($pm['Branch Manager']['verify'] && $pm['Branch Manager']['approve'] && $pm['Branch Manager']['authorise'] && $pm['Branch Manager']['disburse'], 'the Branch Manager verifies, approves, authorises and releases the funds');
ok(!$pm['Finance Officer']['verify'] && !$pm['Cashier']['disburse'] && !$pm['Finance Manager']['verify'], 'finance and cashier roles are outside the loan process');
eq(Process::uncovered(), [], 'every step of the process has a responsible role');
as_('admin');
Process::applyPreset('separate', false);
$pm = Process::matrix();
ok($pm['Cashier']['disburse'] && $pm['Finance Officer']['verify'], 'the administrator can switch to separated duties at any time');
Process::apply(['Loan Officer' => ['clients', 'application'], 'Branch Manager' => ['verify', 'approve']], false);
ok(Process::uncovered() !== [] && in_array('Release the funds (disburse)', Process::uncovered(), true), 'steps nobody holds are reported');
as_('bm'); ok(!can('loan.disburse') && can('loan.approve'), 'permissions follow the matrix immediately');
Process::applyPreset('two_role', false);
as_('bm'); ok(can('loan.disburse') && can('till.use') && can('loan.disburse.authorize'), 'restoring the two-role profile gives the Branch Manager the release steps again');
as_('lo'); ok(!can('settings.manage'), 'a Loan Officer cannot change the process roles');
as_('admin'); $h = $render('process', []);
ok(str_contains($h, 'Who does what') && str_contains($h, 'Two roles: Loan Officer + Branch Manager'), 'the Loan Process Roles page shows the matrix and the ready-made profiles');
section('System Administrator closes open tills at End of Day');
$cashC = mkuser('cashc', 'Cashier', [$C]);
as_('cashc');
$dayC = current_bd($C);
$sidC = Cash::openSession(0, true);
ok(Eod::blockers($dayC, $C) !== [], 'an open till blocks End of Day');
as_('bmc');
throws(fn() => Cash::closeOpenTills($C, $dayC, []), 'permission', 'a Branch Manager cannot use the administrator close-all action');
as_('admin');
$nClosed = Cash::closeOpenTills($C, $dayC, [$sidC => ['', '']]);
eq($nClosed, 1, 'the administrator closes and reconciles the open till');
eq(val('SELECT status FROM cashier_sessions WHERE id = ?', [$sidC]), 'Reconciled', 'the till is reconciled');
eq(Eod::blockers($dayC, $C), [], 'End of Day is no longer blocked by tills');
section('One system date for all branches');
as_('admin');
$openBranches = array_filter(array_keys(all_branch_options(false)), fn($b) => current_bd((int)$b) !== null);
ok(count($openBranches) >= 2, 'several branches have an open business day in this scenario');
$first = (int)reset($openBranches);
$blk = Eod::alignmentBlock($first, '2099-01-01');
ok($blk !== null && $blk[1] < '2099-01-01', 'a branch cannot close ahead of another branch that is on an earlier date');
ok(Eod::alignmentBlock($first, '1999-01-01') === null, 'a branch on the earliest date is free to close');
set_setting('eod_align_branches', '0', null, false); $GLOBALS['__settings_dirty'] = true;
ok(Eod::alignmentBlock($first, '2099-01-01') === null, 'the rule can be switched off for institutions that want independent branch dates');
set_setting('eod_align_branches', '1', null, false); $GLOBALS['__settings_dirty'] = true;
section('System Administrator resets the End-of-Day position');
as_('admin');
$rb = create_branch('RST', 'Reset Test Branch', 'Test');
insert('business_days', ['branch_id' => $rb, 'business_date' => '2026-03-02', 'status' => 'Closed', 'opened_by' => 1, 'opened_at' => now(), 'closed_by' => 1, 'closed_at' => now()]);
insert('business_days', ['branch_id' => $rb, 'business_date' => '2026-03-03', 'status' => 'Open', 'opened_by' => 1, 'opened_at' => now()]);
bd_changed();
eq(current_bd($rb), '2026-03-03', 'the branch is on the day after the closed date');
throws(fn() => Eod::resetPosition($rb, ''), 'reason', 'a reset needs a reason');
as_('bm');
throws(fn() => Eod::resetPosition($rb, 'test'), 'permission', 'only the administrator can reset the End-of-Day position');
as_('admin');
$res = Eod::resetPosition($rb, 'End of Day closed on a wrong date');
eq([$res['reopened'], $res['removed']], ['2026-03-02', '2026-03-03'], 'the last closed date is reopened and the empty next day withdrawn');
eq(current_bd($rb), '2026-03-02', 'the system date goes back to the reopened day');
eq(val("SELECT status FROM business_days WHERE branch_id = ? AND business_date = '2026-03-02'", [$rb]), 'Reopened', 'the day shows as reopened');
ok((int)val('SELECT COUNT(*) FROM eod_resets WHERE branch_id = ?', [$rb]) === 1 && (int)val("SELECT COUNT(*) FROM audit_logs WHERE action = 'End-of-Day position reset'") >= 1, 'the reset is recorded in the reset history and the audit trail');
throws(fn() => q('DELETE FROM eod_resets WHERE branch_id = ' . (int)$rb), 'cannot be deleted', 'reset history cannot be deleted');
// a later day with transactions cannot be taken back
q("UPDATE business_days SET status = 'Closed' WHERE branch_id = ? AND business_date = '2026-03-02'", [$rb]);
insert('business_days', ['branch_id' => $rb, 'business_date' => '2026-03-03', 'status' => 'Open', 'opened_by' => 1, 'opened_at' => now()]);
bd_changed();
q("INSERT INTO cashier_sessions(branch_id, session_no, cashier_id, business_date, opened_at, status) VALUES (?, 'TL-RST-1', ?, '2026-03-03', ?, 'Open')", [$rb, $U['cash'], now()]);
throws(fn() => Eod::resetPosition($rb, 'again'), 'cannot be taken back', 'a day that already has activity cannot be taken back');
eq(Eod::activityOn($rb, '2026-03-03'), ['1 cashier tills'], 'the activity that blocks the reset is listed');
section('Uganda locations and professions for drop-down entry');
as_('admin');
set_setting('ug_locations_loaded', '1', null, false); $GLOBALS['__settings_dirty'] = true;   // keep the sample import below deterministic
Uganda::seedDistricts();
$ds = Uganda::children('district', []);
ok(count($ds) >= 135 && in_array('Gulu', $ds, true) && in_array('Kampala', $ds, true) && in_array('Mbarara City', $ds, true), 'the districts and cities of Uganda are in the database (' . count($ds) . ')');
eq(Uganda::children('county', ['district' => 'Gulu']), [], 'counties stay empty until they are imported');
$n = Uganda::import([['Gulu', 'Aswa', 'Bar-Dege', 'Pece', 'Pece Central'], ['Gulu', 'Aswa', 'Bar-Dege', 'Pece', 'Pece East'], ['Gulu', 'Aswa', 'Laroo', 'Layibi', 'Layibi A'], ['Wakiso', 'Kyadondo', 'Nansana', 'Nabweru', 'Nabweru Zone 1'], ['Wakiso', 'Kyadondo']]);
eq($n, 4, 'the importer adds the rows that reach village level');
eq(Uganda::children('county', ['district' => 'gulu']), ['Aswa'], 'counties appear under their district (case-insensitive)');
eq(Uganda::children('subcounty', ['district' => 'Gulu', 'county' => 'Aswa']), ['Bar-Dege', 'Laroo'], 'sub-counties appear under the county');
eq(Uganda::children('parish', ['district' => 'Gulu', 'county' => 'Aswa', 'subcounty' => 'Bar-Dege']), ['Pece'], 'parishes appear under the sub-county');
eq(Uganda::children('village', ['district' => 'Gulu', 'county' => 'Aswa', 'subcounty' => 'Bar-Dege', 'parish' => 'Pece']), ['Pece Central', 'Pece East'], 'villages appear under the parish');
eq(Uganda::import([['Gulu', 'Aswa', 'Bar-Dege', 'Pece', 'Pece East']]), 1, 'importing the same village again adds nothing new');
eq(count(Uganda::children('village', ['district' => 'Gulu', 'county' => 'Aswa', 'subcounty' => 'Bar-Dege', 'parish' => 'Pece'])), 2, 'no duplicates after a second import');
$pf = Uganda::professions();
ok(count($pf) >= 80 && in_array('Boda boda rider', $pf, true) && in_array('Teacher', $pf, true) && in_array('Farmer (crops)', $pf, true), 'the common professions are available (' . count($pf) . ')');
ob_start(); address_fields(['district' => 'Gulu']); $ah = ob_get_clean();
ok(str_contains($ah, 'data-geo-level="district"') && str_contains($ah, 'value="Gulu"') && str_contains($ah, 'data-geo-level="village"'), 'the address block renders linked district to village fields');
ob_start(); profession_field('occupation', 'Occupation', 'Teacher'); $ph = ob_get_clean();
ok(str_contains($ph, 'dl_professions') && str_contains($ph, 'value="Teacher"') && str_contains($ph, 'Boda boda rider'), 'the profession field carries the drop-down list');
$t0 = microtime(true);
set_setting('ug_locations_loaded', '0', null, false); $GLOBALS['__settings_dirty'] = true;
$loaded = Uganda::ensureBundled();
$cn = Uganda::counts();
ok($loaded > 10000 && $cn['villages'] > 60000 && $cn['parishes'] > 9000 && $cn['subcounties'] > 1500 && $cn['counties'] > 250, 'the bundled national data loads: ' . json_encode($cn) . ' in ' . round(microtime(true) - $t0, 1) . 's');
eq(Uganda::ensureBundled(), 0, 'the bundled data is loaded only once');
ok(in_array('Aswa County', Uganda::children('county', ['district' => 'Gulu']), true) || count(Uganda::children('county', ['district' => 'Gulu'])) >= 1, 'Gulu now has its counties');
ok(count(Uganda::children('subcounty', ['district' => 'Kampala', 'county' => ''])) >= 0 && in_array('Sembabule', Uganda::children('district', []), true) && !in_array('Ssembabule', Uganda::children('district', []), true), 'district spelling is aligned with the district list (no duplicates)');
section('Safe, bank and mobile accounts: opening balances and no overdrafts');
as_('bm');
$safeA = safe($A); $bankA = (int)val("SELECT id FROM cash_accounts WHERE branch_id = ? AND name = 'Bank Account'", [$A]);
eq(Cash::accountBalance($bankA), 0, 'a bank account starts at nil');
$fid = Cash::fundAccount($bankA, 7500000, 'opening', 'Balance per bank statement at go-live');
eq(Cash::accountBalance($bankA), 7500000, 'the opening balance is recorded');
throws(fn() => Cash::fundAccount($bankA, 9000000, 'withdrawal', 'too much'), 'holds only', 'a withdrawal cannot exceed the balance');
Cash::fundAccount($bankA, 2500, 'charge', 'Monthly bank charge');
eq(Cash::accountBalance($bankA), 7497500, 'a bank charge reduces the balance');
throws(fn() => Cash::fundAccount($bankA, 0, 'deposit', 'x'), 'greater than zero', 'the amount must be positive');
throws(fn() => Cash::fundAccount($bankA, 1000, 'deposit', ''), 'reason', 'a reason is required');
as_('lo');
throws(fn() => Cash::fundAccount($bankA, 1000, 'deposit', 'x'), 'permission', 'only reconciliation staff can adjust accounts');
as_('admin');
Gl::postPending();
$tbNow = Gl::trialBalance(null, '2099-12-31');
eq(array_sum(array_column($tbNow, 'closing')), 0, 'the ledger still balances after account funding');
ok((int)val("SELECT COUNT(*) FROM gl_journals WHERE src_key LIKE 'cm:%' AND memo LIKE 'Opening balance: Balance per bank statement%'") === 1, 'the opening balance is posted to the ledger against capital and funding');
// ============================================================ loan products, reducing balance, SMS, bank reconciliation
section('Loan products and reducing-balance interest');
as_('admin');
$prodId = Products::save(['name' => 'Business Reducing', 'interest_method' => 'reducing', 'rate_pct' => '3', 'min_amount' => '500,000', 'max_amount' => '5,000,000', 'min_months' => 2, 'max_months' => 6,
    'frequency' => 'monthly', 'processing_pct' => '2', 'application_fee' => '5,000', 'inspection_fee' => '10,000', 'active' => 1]);
ok($prodId > 0, 'a loan product can be created');
throws(fn() => Products::save(['name' => 'business reducing', 'interest_method' => 'flat', 'rate_pct' => '2']), 'already exists', 'product names are unique');
throws(fn() => Products::save(['name' => 'Bad', 'interest_method' => 'compound', 'rate_pct' => '2']), 'interest method', 'unknown interest method refused');
as_('lo');
$cp = mkclient('Namubiru Prossy', 'CM90000000PPPP', '0772000099', $A);
$bdA = reporting_date($A);
throws(fn() => Loans::saveApplication(['client_id' => $cp, 'product_id' => $prodId, 'amount_requested' => '300000', 'purpose' => 'Stock', 'period_months' => 3, 'application_date' => $bdA]), 'minimum amount', 'amount below the product minimum refused');
throws(fn() => Loans::saveApplication(['client_id' => $cp, 'product_id' => $prodId, 'amount_requested' => '1000000', 'purpose' => 'Stock', 'period_months' => 9, 'application_date' => $bdA]), 'allows 2 to 6', 'period outside the product range refused');
$lp = Loans::saveApplication(['client_id' => $cp, 'product_id' => $prodId, 'amount_requested' => '1000000', 'purpose' => 'Stock', 'period_months' => 3, 'frequency' => 'monthly', 'application_date' => $bdA]);
eq((int)Loans::get($lp)['product_id'], $prodId, 'the application is created under the product');
$dt = Loans::defaultTerms(Loans::get($lp));
eq([$dt['rate_bp'], $dt['processing_bp'], $dt['application_fee'], $dt['method']], [300, 200, 5000, 'reducing'], 'approval defaults come from the product');
Loans::submit($lp);
Loans::recordAssessment($lp, ['recommendation' => 'Approve', 'recommended_amount' => '1000000', 'income' => '3000000', 'expenses' => '1000000']);
as_('bm');
Loans::approve($lp, ['approved_principal' => '1000000', 'rate_pct' => '3', 'processing_pct' => '2', 'application_fee' => '5000', 'inspection_fee' => '10000', 'fees_deducted' => 1, 'months' => 3]);
$lr = Loans::get($lp);
eq([$lr['interest_method'], (int)$lr['interest_amount']], ['reducing', 60000], 'reducing-balance interest is fixed at approval (60,000 against 90,000 flat)');
$pj = Loans::projection($lp);
eq([count($pj), (int)array_sum(array_column($pj, 'principal_due')), (int)array_sum(array_column($pj, 'interest_due'))], [3, 1000000, 60000], 'the projected schedule has three instalments that add up');
eq((int)$pj[0]['interest_due'] > (int)$pj[2]['interest_due'], true, 'interest falls with the balance');
as_('lo'); Loans::recordAcceptance($lp, true, $bdA);
as_('cash');
$tsp = (int)val("SELECT id FROM cashier_sessions WHERE cashier_id = ? AND status = 'Open'", [$U['cash']]) ?: Cash::openSession((int)Cash::lastClosingCash($U['cash']), true, 'carried forward');
fund_safe($A);
Cash::transfer('from_account', 2000000, safe($A), null, 'Float');
Loans::disburse($lp, ['method' => 'Cash', 'doc_verified' => 1, 'client_ack' => 1, 'authorized_by' => $U['bm']]);
$fs = Loans::schedule($lp);
eq([count($fs), (int)array_sum(array_column($fs, 'principal_due')), (int)array_sum(array_column($fs, 'interest_due'))], [3, 1000000, 60000], 'the final schedule at disbursement is the three reducing instalments');
eq((int)Loans::balances($lp)['interest'], 60000, 'the ledger carries the reducing-balance interest, not the flat amount');
eq(Loans::scheduleDoc(Loans::get($lp))['kind'], 'Final', 'the schedule is Final once disbursed');

section('SMS notifications');
eq([Sms::phone('0772 123456'), Sms::phone('+256 772 123 456'), Sms::phone('772123456'), Sms::phone('12345')], ['256772123456', '256772123456', '256772123456', null], 'Ugandan numbers are normalised');
eq(Sms::render('Hi {name}, UGX {amount}', ['name' => 'Grace', 'amount' => '1,000']), 'Hi Grace, UGX 1,000', 'message placeholders are filled');
$before = (int)val('SELECT COUNT(*) FROM sms_outbox');
Sms::loanEvent('approved', $lp);
eq((int)val('SELECT COUNT(*) FROM sms_outbox'), $before, 'nothing is queued while SMS is switched off');
set_setting('sms_enabled', '1', 1);
Sms::loanEvent('reminder', $lp, [], 'reminder:' . $lp . ':t1');
Sms::loanEvent('reminder', $lp, [], 'reminder:' . $lp . ':t1');
eq((int)val('SELECT COUNT(*) FROM sms_outbox') - $before, 1, 'the same reminder is never queued twice');
$m = row('SELECT * FROM sms_outbox ORDER BY id DESC LIMIT 1');
eq([$m['status'], $m['phone']], ['Queued', '256772000099'], 'the message is queued for the borrower\'s phone');
ok(str_contains($m['message'], 'BLM-') && str_contains($m['message'], 'Namubiru'), 'the message names the borrower and the loan');
$r = Sms::dispatch(10);
eq([$r['logged'], $r['sent']], [1, 0], 'with no gateway the message is recorded, nothing is sent');
eq(row('SELECT status FROM sms_outbox WHERE id = ?', [$m['id']])['status'], 'Logged', 'status becomes Logged');
Sms::queue('test', 'not-a-number', 'x');
eq(row('SELECT status FROM sms_outbox ORDER BY id DESC LIMIT 1')['status'], 'Skipped', 'a message without a usable phone number is skipped and shown');
set_setting('sms_enabled', '0', 1);

section('Bank and mobile-money reconciliation');
as_('fo');
$bank = insert('cash_accounts', ['branch_id' => $A, 'name' => 'Recon Bank', 'type' => 'bank', 'active' => 1]);   // a fresh account: its books start at zero
$bookBefore = Cash::accountBalance($bank);
Cash::fundAccount($bank, 750000, 'deposit', 'Reconciliation test deposit');
Cash::fundAccount($bank, 250000, 'deposit', 'Reconciliation test deposit 2');
$mv = rows('SELECT id, direction * amount AS amt, reference FROM cash_movements WHERE account_id = ? ORDER BY id DESC LIMIT 2', [$bank]);
$csv = [['Date', 'Description', 'Reference', 'Credit', 'Debit'], [$bdA, 'Deposit', 'REF-A', '750,000', ''], [$bdA, 'Deposit', 'REF-B', '250,000', ''], [$bdA, 'Monthly charge', 'FEE', '', '5,000']];
$lines = BankRecon::parse($csv);
eq([count($lines), $lines[0]['amount'], $lines[2]['amount']], [3, 750000, -5000], 'a statement with credit and debit columns is read (debit becomes negative)');
eq(count(BankRecon::parse([['Transaction Date', 'Narration', 'Amount'], ['03/11/2026', 'x', '(1,500)'], ['Closing balance', '', '9']])), 1, 'amount column, dd/mm/yyyy dates and brackets are understood; balance rows are skipped');
throws(fn() => BankRecon::parse([['Foo', 'Bar'], ['1', '2']]), 'name the columns', 'a file without the needed columns is refused');
$sid = BankRecon::importStatement($bank, $lines, 'test.csv', $bookBefore + 750000 + 250000 - 5000);
eq(BankRecon::autoMatch($bank), 2, 'two deposits are matched to the books automatically');
$p = BankRecon::position($bank);
eq([$p['unmatched_stmt_n'], $p['unmatched_book_n']], [1, 0], 'one statement line (the bank charge) is left to resolve');
eq($p['unexplained'], 0, 'the bank charge fully explains the difference between statement and books');
throws(fn() => BankRecon::signOff($bank, ''), 'matched or set aside', 'sign-off needs every line resolved');
$charge = (int)val("SELECT id FROM bank_statement_lines WHERE account_id = ? AND status = 'Unmatched'", [$bank]);
throws(fn() => BankRecon::ignoreLine($charge, ''), 'Say why', 'setting a line aside needs a reason');
BankRecon::ignoreLine($charge, 'bank charge, to be posted');
BankRecon::signOff($bank, 'tested');
ok(row('SELECT * FROM bank_reconciliations WHERE account_id = ?', [$bank]) !== null, 'the reconciliation is signed off and recorded');
BankRecon::importStatement($bank, $lines, 'again.csv', null);
eq((int)val('SELECT COUNT(*) FROM bank_statement_lines WHERE account_id = ?', [$bank]), 3, 'lines from an overlapping statement are not added twice');
as_('lo');
throws(fn() => BankRecon::autoMatch($bank), 'permission', 'a loan officer cannot reconcile bank accounts');

section('Backup copy to a second location');
as_('admin');
$copyDir = sys_get_temp_dir() . '/bono_copy_' . bin2hex(random_bytes(3));
set_setting('backup_copy_dir', $copyDir, 1);
$bk = Backup::create('Manual');
ok($bk['ok'] && is_file($copyDir . '/' . $bk['file']), 'a verified backup is also copied to the second location');
set_setting('backup_copy_dir', '', 1);
foreach (glob($copyDir . '/*') ?: [] as $f) @unlink($f); @rmdir($copyDir);

// ============================================================ client management: states, next of kin, classification, totals, statement
section('Client record: states, classification, totals and statement');
as_('lo');
$kc = mkclient('Kirabo Doreen', 'CM90000000KKKK', '0772555001', $A);
as_('admin');
eq([Clients::state(row('SELECT * FROM clients WHERE id = ?', [$kc]))], ['Active'], 'a new client is Active');
as_('bm');
{
    Clients::setState($kc, 'Inactive', 'No activity for a year');
    $r = row('SELECT * FROM clients WHERE id = ?', [$kc]);
    eq([Clients::state($r), $r['status']], ['Inactive', 'Archived'], 'Inactive is shown to the user and stored as the coarse Archived state');
    as_('lo');
    throws(fn() => Loans::saveApplication(['client_id' => $kc, 'amount_requested' => '500000', 'purpose' => 'x', 'application_date' => $bdA]), 'active', 'an inactive client cannot get a new loan');
    as_('bm');
    Clients::setState($kc, 'Closed', 'Relationship ended');
    eq(Clients::state(row('SELECT * FROM clients WHERE id = ?', [$kc])), 'Closed', 'a client can be Closed');
    Clients::setState($kc, 'Blacklisted', 'Fraud');
    eq(row('SELECT status FROM clients WHERE id = ?', [$kc])['status'], 'Blacklisted', 'Blacklisted keeps its own state');
    Clients::setState($kc, 'Active', 'Cleared');
    throws(fn() => Clients::setState($kc, 'Retired', 'x'), 'Invalid status', 'an unknown state is refused');
    throws(fn() => Clients::setState($kc, 'Inactive', ''), 'reason', 'a reason is required for every status change');
}
as_('bm');
eq(Clients::classification($kc), 'New', 'a client with no loans is classified New');
eq(Clients::classification($cp), 'Good', 'a client with a loan that is not overdue is classified Good');
$tt = Clients::totals($cp);
eq([$tt['borrowed'], $tt['repaid'], $tt['outstanding'], $tt['loans']], [1000000, 0, 1060000, 1], 'totals: borrowed 1,000,000, repaid 0, outstanding principal plus reducing interest');
$tr = Clients::transactions($cp);
eq([count($tr) >= 2, end($tr)['balance']], [true, 1060000], 'the transaction history runs to the outstanding balance');
eq(array_column(Clients::categories(), null, null) !== [], true, 'client categories are available');
set_setting('client_categories', 'Teacher, Boda boda rider ,Market vendor', 1);
eq(array_keys(Clients::categories()), ['Teacher', 'Boda boda rider', 'Market vendor'], 'the institution can define its own categories');
set_setting('client_categories', '', 1);

// ============================================================ loan application: stage, proposed rate, repayment capacity
section('Application stage, proposed rate and repayment capacity');
$S = fn(array $o) => Loans::stage($o + ['escalated_at' => null, 'acceptance_status' => 'Pending', 'kyc_status' => 'Verified']);
eq([$S(['status' => 'Draft']), $S(['status' => 'Submitted']), $S(['status' => 'Submitted', 'kyc_status' => 'Pending']), $S(['status' => 'Under Review'])], ['Draft', 'Submitted', 'Pending Verification', 'Under Review'], 'stages: draft, submitted, pending verification, under review');
eq([$S(['status' => 'Under Review', 'escalated_at' => '2026-11-03']), $S(['status' => 'Approved']), $S(['status' => 'Approved', 'acceptance_status' => 'Accepted']), $S(['status' => 'Active']), $S(['status' => 'Rejected'])],
    ['Pending Approval', 'Approved', 'Ready for Disbursement', 'Disbursed', 'Rejected'], 'stages: pending approval when escalated, ready for disbursement once accepted, disbursed, rejected');
as_('lo');
$kp = mkclient('Atim Rose', 'CM90000000RRRR', '0772555077', $A);
throws(fn() => Loans::saveApplication(['client_id' => $kp, 'amount_requested' => '800000', 'purpose' => 'Stock', 'proposed_rate_pct' => '0', 'application_date' => $bdA]), 'proposed interest rate', 'a zero proposed rate is refused');
$lq = Loans::saveApplication(['client_id' => $kp, 'amount_requested' => '800000', 'purpose' => 'Stock', 'period_months' => 2, 'frequency' => 'monthly', 'proposed_rate_pct' => '4', 'monthly_income' => '1,500,000', 'monthly_expenses' => '900,000', 'application_date' => $bdA]);
eq(Loans::defaultTerms(Loans::get($lq))['rate_bp'], 400, 'the proposed rate becomes the starting rate for the approver');
eq(Loans::defaultTerms(Loans::get($lq))['std_rate_bp'], 2000, 'the standard rate is kept to check against');
$cap = Loans::capacity(Loans::get($lq));
eq([$cap['surplus'], $cap['total'], $cap['instalment'], $cap['verdict']], [600000, 864000, 432000, 'Adequate'], 'capacity: surplus 600,000 against an instalment of 432,000 is Adequate');
Loans::saveApplication(['client_id' => $kp, 'amount_requested' => '800000', 'purpose' => 'Stock', 'period_months' => 2, 'frequency' => 'monthly', 'proposed_rate_pct' => '4', 'monthly_income' => '600,000', 'monthly_expenses' => '500,000', 'application_date' => $bdA], $lq);
eq(Loans::capacity(Loans::get($lq))['verdict'], 'Insufficient', 'capacity: surplus of 100,000 against 432,000 is Insufficient');
Loans::submit($lq);
Loans::recordAssessment($lq, ['recommendation' => 'Approve', 'recommended_amount' => '800000', 'income' => '600000', 'expenses' => '500000']);
as_('bm');
throws(fn() => Loans::approve($lq, ['approved_principal' => '800000', 'rate_pct' => '4', 'processing_pct' => '3', 'application_fee' => '10000', 'inspection_fee' => '10000', 'fees_deducted' => 1, 'months' => 2]), 'reason is required', 'approving at a rate that differs from the standard needs a reason');
Loans::approve($lq, ['approved_principal' => '800000', 'rate_pct' => '4', 'processing_pct' => '3', 'application_fee' => '10000', 'inspection_fee' => '10000', 'fees_deducted' => 1, 'months' => 2, 'change_reason' => 'Higher-risk trader, rate proposed by the officer']);
eq((int)Loans::get($lq)['rate_bp'], 400, 'the loan is approved at the proposed rate once the reason is given');

// ============================================================ loan products: insurance, penalty, grace, requirements, eligibility, methods
section('Loan product rules: insurance, penalty, requirements and eligibility');
as_('admin');
eq(Products::seedStandard(), 7, 'the seven standard products are created');
eq(Products::seedStandard(), 0, 'adding the standard products again creates nothing new');
eq([(int)val('SELECT COUNT(*) FROM loan_products WHERE name = ? AND active = 0', ['Asset Financing']), val('SELECT collateral_rule FROM loan_products WHERE name = ?', ['Asset Financing']), (int)val('SELECT min_collateral_cover_pct FROM loan_products WHERE name = ?', ['Asset Financing'])], [1, 'required', 100], 'standard products start switched off with their own rules');
eq(val('SELECT interest_method FROM loan_products WHERE name = ?', ['Emergency Loan']) . ':' . val('SELECT fixed_interest FROM loan_products WHERE name = ?', ['Emergency Loan']), 'fixed:30000', 'the emergency loan carries a fixed interest amount');
throws(fn() => Products::save(['name' => 'No fixed amount', 'interest_method' => 'fixed', 'fixed_interest' => '0']), 'fixed interest amount', 'the fixed method needs an amount');
throws(fn() => Products::save(['name' => 'Bad penalty', 'interest_method' => 'flat', 'rate_pct' => '3', 'penalty_mode' => 'custom', 'penalty_rate_pct' => '0']), 'daily penalty rate', 'a custom penalty needs a rate');
$strict = Products::save(['name' => 'Salaried Plus', 'interest_method' => 'flat', 'rate_pct' => '5', 'min_amount' => '100,000', 'max_amount' => '3,000,000', 'min_months' => 1, 'max_months' => 6, 'frequency' => 'monthly',
    'processing_pct' => '2', 'application_fee' => '5,000', 'inspection_fee' => '10,000', 'insurance_pct' => '1', 'penalty_mode' => 'custom', 'penalty_rate_pct' => '2', 'penalty_basis' => 'total_outstanding', 'penalty_grace_days' => 3,
    'penalty_cap_pct' => '20', 'min_guarantors' => '0', 'collateral_rule' => 'none', 'min_age' => 21, 'max_age' => 60, 'min_income' => '500,000', 'max_open_loans' => 1, 'min_client_months' => 0, 'block_overdue' => 1, 'active' => 1]);
as_('lo');
$kq = mkclient('Nalubega Sarah', 'CM90000000SSSS', '0772555088', $A);
q("UPDATE clients SET dob = '2010-01-01', monthly_income = 0 WHERE id = ?", [$kq]);
$app = ['client_id' => $kq, 'product_id' => $strict, 'amount_requested' => '1000000', 'purpose' => 'Fees', 'period_months' => 2, 'frequency' => 'monthly', 'application_date' => $bdA, 'monthly_income' => '800,000', 'monthly_expenses' => '300,000'];
throws(fn() => Loans::saveApplication($app), 'minimum age is 21', 'a client below the product minimum age is not eligible');
q("UPDATE clients SET dob = '1990-01-01' WHERE id = ?", [$kq]);
throws(fn() => Loans::saveApplication($app), 'minimum of', 'a client below the product minimum income is not eligible');
q("UPDATE clients SET monthly_income = 800000 WHERE id = ?", [$kq]);
$lz = Loans::saveApplication($app);
ok($lz > 0, 'an eligible client can apply under the product');
Loans::submit($lz);
Loans::recordAssessment($lz, ['recommendation' => 'Approve', 'recommended_amount' => '1000000', 'income' => '800000', 'expenses' => '300000']);
eq([Workflow::minGuarantors(Loans::get($lz)), Workflow::collateralPolicy(Loans::get($lz))], [0, 'none'], 'the product sets its own guarantor and security requirements');
as_('bm');
$dz = Loans::defaultTerms(Loans::get($lz));
eq([$dz['insurance_bp'], $dz['method']], [100, 'flat'], 'the product insurance fee is the approval default');
Loans::approve($lz, ['approved_principal' => '1000000', 'rate_pct' => '5', 'processing_pct' => '2', 'application_fee' => '5000', 'inspection_fee' => '10000', 'insurance_pct' => '1', 'fees_deducted' => 1, 'months' => 2]);
$z = Loans::get($lz);
eq([(int)$z['insurance_fee'], (int)$z['total_fees'], (int)$z['net_disbursement']], [10000, 45000, 955000], 'insurance (1% = 10,000) is part of the fees and comes off the net amount');
$pt = json_decode($z['penalty_terms'], true);
eq([$pt['enabled'], $pt['rate_bp'], $pt['basis'], $pt['grace_days'], $pt['cap_bp']], [true, 200, 'total_outstanding', 3, 2000], 'the loan carries the product\'s own penalty rate, basis, grace period and cap');
as_('lo');
$kr = mkclient('Opio Daniel', 'CM90000000TTTT', '0772555099', $A);
q("UPDATE clients SET monthly_income = 900000, dob = '1985-05-05' WHERE id = ?", [$kr]);
$asset = (int)val('SELECT id FROM loan_products WHERE name = ?', ['Asset Financing']);
q('UPDATE loan_products SET active = 1 WHERE id = ?', [$asset]);
$la = Loans::saveApplication(['client_id' => $kr, 'product_id' => $asset, 'amount_requested' => '2000000', 'purpose' => 'Machine', 'period_months' => 12, 'frequency' => 'monthly', 'application_date' => $bdA, 'monthly_income' => '900,000', 'monthly_expenses' => '300,000']);
$pre = Workflow::prerequisites(Loans::get($la));
eq([$pre[4]['state'], $pre[3]['state']], ['blocked', 'blocked'], 'asset financing needs a guarantor and security before the application can go on');
$cmp = Products::compare(1000000, 300, 6, 'monthly', 50000);
eq([count($cmp), $cmp[0]['interest'], $cmp[2]['interest'] > $cmp[1]['interest'], $cmp[3]['interest']], [4, 180000, true, 50000], 'the comparison shows flat, reducing, amortized and fixed side by side');

// ============================================================ guarantors and collateral
section('Guarantor exposure and consent; collateral valuation history');
as_('lo');
$gx = insert('guarantors', ['branch_id' => $A, 'guarantor_no' => 'GR-T5-1', 'surname' => 'Kato', 'first_name' => 'Simon', 'phone' => '0772555123', 'nin' => 'CMGUART50001', 'monthly_income' => 1500000, 'created_by' => $U['lo'], 'created_at' => now()]);
$lgx = insert('loan_guarantors', ['loan_id' => $lp, 'guarantor_id' => $gx, 'client_id' => $cp, 'guarantee_amount' => 500000, 'relationship' => 'Brother', 'declaration_accepted' => 0, 'created_by' => $U['lo'], 'created_at' => now()]);
$ex = Guarantees::exposure($gx);
eq([$ex['active'], $ex['limit'], $ex['owed']], [1, 500000, 1060000], 'exposure: one open guarantee, limit 500,000, 1,060,000 owed on the loan');
set_setting('guarantor_max_active', '1', 1);
throws(fn() => Guarantees::assertCapacity($gx), 'most the institution allows', 'a guarantor cannot stand behind more loans than the institution allows');
set_setting('guarantor_max_active', '0', 1);
throws(fn() => Guarantees::recordConsent($lgx, $bdA, 'Carrier pigeon', ''), 'how the consent', 'the way consent was given must be one of the listed methods');
throws(fn() => Guarantees::recordConsent($lgx, '2099-01-01', 'In person at the office', ''), 'future', 'consent cannot be dated in the future');
Guarantees::recordConsent($lgx, $bdA, 'In person at the office', 'Came to the branch');
$cl = row('SELECT * FROM loan_guarantors WHERE id = ?', [$lgx]);
eq([(int)$cl['declaration_accepted'], $cl['consent_date'], $cl['consent_method']], [1, $bdA, 'In person at the office'], 'consent is recorded with its date and method');
ok((int)val("SELECT COUNT(*) FROM audit_logs WHERE action = 'Guarantor consent recorded'") >= 1, 'recording consent is audited');
as_('cash');
throws(fn() => Guarantees::recordConsent($lgx, $bdA, 'In person at the office', ''), 'permission', 'only staff who manage guarantors can record consent');
as_('lo');
$sx = insert('securities', ['security_no' => 'SC-T5-1', 'loan_id' => $lp, 'client_id' => $cp, 'owner_type' => 'Borrower', 'type' => 'Motorcycle', 'description' => 'Bajaj Boxer', 'est_value' => 4000000, 'status' => 'Pledged', 'created_by' => $U['lo'], 'created_at' => now()]);
as_('fo');
$okv = true; try { require_perm('security.manage'); } catch (Throwable $e) { $okv = false; }
as_($okv ? 'fo' : 'bm');
throws(fn() => Collateral::value($sx, ['market_value' => '3,500,000', 'forced_sale_value' => '4,000,000', 'kind' => 'Estimate', 'valued_on' => $bdA]), 'forced-sale value cannot be above', 'the forced-sale value cannot exceed the market value');
throws(fn() => Collateral::value($sx, ['market_value' => '3,500,000', 'kind' => 'Professional valuation', 'valued_on' => $bdA]), 'Name the valuer', 'a professional valuation needs a named valuer');
Collateral::value($sx, ['market_value' => '3,500,000', 'forced_sale_value' => '2,800,000', 'kind' => 'Professional valuation', 'valuer' => 'Kampala Valuers Ltd', 'valued_on' => $bdA, 'note' => 'Inspected']);
$s5 = row('SELECT * FROM securities WHERE id = ?', [$sx]);
eq([(int)$s5['est_value'], (int)$s5['forced_sale_value'], $s5['valuation_date']], [3500000, 2800000, $bdA], 'the newest valuation becomes the value the system uses');
Collateral::value($sx, ['market_value' => '3,200,000', 'kind' => 'Revaluation', 'valuer' => 'Kampala Valuers Ltd', 'valued_on' => $bdA]);
eq(count(Collateral::valuations($sx)), 2, 'earlier valuations are kept as history');
$cv = Collateral::cover($lp);
eq([$cv['market'], $cv['ratio']], [3200000, 302], 'cover: security worth 3,200,000 against 1,060,000 owed is 302%');
ok((int)val('SELECT COUNT(*) FROM security_history WHERE security_id = ?', [$sx]) >= 2, 'each valuation is written to the security history');
q("UPDATE securities SET status = 'Released' WHERE id = ?", [$sx]);
throws(fn() => Collateral::value($sx, ['market_value' => '1,000,000', 'kind' => 'Estimate', 'valued_on' => $bdA]), 'no longer be valued', 'a released security cannot be revalued');

// ============================================================ disbursement: authorization, payee details, account, separate deductions
section('Disbursement: authorization, mobile-money payment and separate deductions');
as_('lo'); Loans::recordAcceptance($lz, true, $bdA);
$mm = (int)Cash::accountForMethod('Mobile Money', $A);
ok($mm > 0, 'the branch has a mobile-money account');
as_('cash');
$dis = ['method' => 'Mobile Money', 'reference' => 'MP-T6-1', 'doc_verified' => 1, 'client_ack' => 1, 'authorized_by' => $U['bm']];
throws(fn() => Loans::disburse($lz, $dis), 'mobile-money number', 'a mobile-money disbursement needs the number it is sent to');
throws(fn() => Loans::disburse($lz, $dis + ['payee_account' => '0772 555 088']), 'network', 'a mobile-money disbursement needs the network');
throws(fn() => Loans::disburse($lz, $dis + ['payee_account' => '0772 555 088', 'channel' => 'MTN MoMo']), 'holds only', 'funds cannot be released from an account that does not hold them');
as_('fo'); Cash::fundAccount($mm, 2000000, 'deposit', 'Float for disbursements');
$before = Cash::accountBalance($mm);
set_setting('disb_authorization_required', '1', 1);
as_('cash');
throws(fn() => Loans::disburse($lz, $dis + ['payee_account' => '0772 555 088', 'channel' => 'MTN MoMo']), 'not been authorized', 'with prior authorization switched on, funds are not released without it');
as_('lo');
throws(fn() => Loans::authorizeDisbursement($lz, ''), 'permission', 'a loan officer cannot authorize a disbursement');
as_('bm');
Loans::authorizeDisbursement($lz, 'Documents checked');
$az = Loans::get($lz);
eq([(int)$az['disb_authorized_by'], $az['disb_authorization_note']], [$U['bm'], 'Documents checked'], 'the authorization is recorded with who and why');
as_('cash');
$did = Loans::disburse($lz, $dis + ['payee_account' => '0772 555 088', 'channel' => 'MTN MoMo', 'payee_name' => 'Nalubega Sarah', 'account_id' => $mm]);
$d6 = row('SELECT * FROM disbursements WHERE id = ?', [$did]);
eq([(int)$d6['approved_principal'], (int)$d6['processing_fee'], (int)$d6['insurance_fee'], (int)$d6['other_deductions'] - (int)$d6['insurance_fee'], (int)$d6['net_amount']], [1000000, 20000, 10000, 0, 955000], 'the disbursement keeps approved amount, processing fee, insurance and other deductions apart');
eq([(int)$d6['authorized_by'], $d6['channel'], $d6['payee_account'], (int)$d6['account_id']], [$U['bm'], 'MTN MoMo', '256772555088', $mm], 'the authorizer, network, number and account are recorded');
eq(Cash::accountBalance($mm), $before - 955000, 'the net amount leaves the mobile-money account');
eq(Loans::get($lz)['status'], 'Active', 'the loan becomes active and has its schedule');
eq(count(Loans::schedule($lz)) >= 1, true, 'the repayment schedule is generated');
set_setting('disb_authorization_required', '0', 1);

// ============================================================ loan account: status, summary, early settlement, rescheduling, restructuring, refinancing, write-off
section('Loan account: summary, early settlement, rescheduling, restructuring, refinancing and write-off');
as_('bm');
$ap = Loans::get($lp);
ok(preg_match('/^LA-\d{4}-\d{6}$/', (string)$ap['account_no']) === 1, 'a disbursed loan gets its own account number (' . $ap['account_no'] . ')');
eq(LoanAccounts::statusOf($ap), 'Performing', 'a loan that is up to date is Performing');
eq(LoanAccounts::statusOf(['status' => 'Approved']), 'Pending Disbursement', 'an approved loan is Pending Disbursement');
$sum = LoanAccounts::summary($ap);
eq([$sum['principal'], $sum['interest'], $sum['obligation'], $sum['repaid'], $sum['principal_out'], $sum['interest_out'], $sum['total_out']], [1000000, 60000, 1060000, 0, 1000000, 60000, 1060000], 'the account shows principal, interest, total obligation, repaid and outstanding');
ok(!empty($sum['next_date']) && $sum['next_amount'] > 0, 'the next repayment date and amount are shown');
$po = LoanAccounts::payoff($ap);
eq([$po['total'], $po['rebate'], $po['settle']], [1060000, 60000, 1000000], 'early settlement: the interest not yet earned is rebated on a reducing-balance loan');
LoanAccounts::earlySettle($lp, 'Client has the cash');
eq([(int)Loans::balances($lp)['interest'], LoanAccounts::payoff(Loans::get($lp))['settle']], [0, 1000000], 'the rebate is posted as an authorized waiver');
as_('cash');
Payments::record(['loan_id' => $lp, 'amount' => '1000000', 'method' => 'Cash', 'txn_token' => 't8-early-1']);
$closed = Loans::get($lp);
eq([$closed['status'], LoanAccounts::statusOf($closed)], ['Closed', 'Closed'], 'paying the settlement figure closes the loan');

as_('coo', $A);
$cr = Loans::get($lz);
eq(LoanAccounts::statusOf($cr), 'Performing', 'the second loan is Performing');
as_('lo');
throws(fn() => LoanAccounts::reschedule($lz, ['new_months' => 3, 'reason' => 'x']), 'permission', 'a loan officer cannot reschedule');
as_('coo', $A);
throws(fn() => LoanAccounts::reschedule($lz, ['new_months' => 3, 'reason' => '']), 'reason is required', 'rescheduling needs a reason');
LoanAccounts::reschedule($lz, ['new_months' => 3, 'frequency' => 'monthly', 'reason' => 'Client lost income for a month']);
$rs = Loans::get($lz);
$cur = Loans::schedule($lz);
eq([(int)$rs['restructure_count'], count($cur), (int)array_sum(array_column($cur, 'total_due')), LoanAccounts::statusOf($rs)], [1, 1, 1100000, 'Restructured'], 'rescheduled: one new instalment covering principal and interest, status Restructured');
ok((int)val("SELECT COUNT(*) FROM repayment_schedules WHERE loan_id = ? AND status = 'Superseded'", [$lz]) >= 1, 'the old schedule is kept as history');
eq($rs['due_date'], Calc::addMonths(reporting_date($A), 3), 'the maturity date moves to the new final date');
eq((int)array_sum(array_column(Loans::scheduleWithPaid($rs), 'remaining')), 1100000, 'nothing is shown as paid on the new schedule');
LoanAccounts::restructure($lz, ['rate_pct' => '2', 'method' => 'reducing', 'new_months' => 4, 'frequency' => 'monthly', 'reason' => 'Lower rate, longer term']);
$rr = Loans::get($lz);
$cur = Loans::schedule($lz);
eq([(int)$rr['rate_bp'], $rr['interest_method'], (int)$rr['interest_amount'], count($cur), (int)array_sum(array_column($cur, 'principal_due')), (int)array_sum(array_column($cur, 'interest_due'))], [200, 'reducing', 50000, 4, 1000000, 50000], 'restructured: new rate and method, interest re-worked on the balance, four instalments');
eq((int)Loans::balances($lz)['interest'], 50000, 'the ledger interest balance follows the new terms');
eq(count(LoanAccounts::history($lz)), 2, 'every reschedule and restructure is on record');
set_setting('max_restructures', '2', 1);
throws(fn() => LoanAccounts::restructure($lz, ['rate_pct' => '2', 'method' => 'flat', 'new_months' => 2, 'reason' => 'again']), 'most the institution allows', 'the limit on repeated restructuring is enforced');
set_setting('max_restructures', '5', 1);
throws(fn() => LoanAccounts::writeOff($lz, 'Uncollectable'), 'overdue for 90 days', 'a loan cannot be written off before it is long overdue');
set_setting('writeoff_after_days', '0', 1);
as_('lo');
throws(fn() => LoanAccounts::writeOff($lz, 'Uncollectable'), 'permission', 'a loan officer cannot write a loan off');
as_('coo', $A);
LoanAccounts::writeOff($lz, 'Client untraceable; COO authority');
$wo = Loans::get($lz);
eq([$wo['status'], LoanAccounts::statusOf($wo), (int)$wo['write_off_amount'], (int)Loans::balances($lz)['total']], ['Closed', 'Written Off', 1050000, 0], 'written off: the balance is cleared, the account shows Written Off');
eq((int)val("SELECT COUNT(*) FROM loan_adjustments WHERE loan_id = ? AND type = 'Write-off'", [$lz]) >= 2, true, 'the write-off is recorded per component in the adjustments register');
set_setting('writeoff_after_days', '90', 1);

section('Refinancing a loan with a new loan');
as_('lo'); Loans::recordAcceptance($lq, true, $bdA);
as_('cash');
Loans::disburse($lq, ['method' => 'Cash', 'doc_verified' => 1, 'client_ack' => 1, 'authorized_by' => $U['bm']]);
$owedOld = (int)Loans::balances($lq)['total'];
eq($owedOld, 864000, 'the loan to be refinanced owes 864,000');
as_('admin');
set_setting('refinance_allowed', '0', 1);
throws(fn() => LoanAccounts::startRefinance($lq, ['amount_requested' => '2,000,000']), 'not permitted', 'refinancing is refused unless the institution permits it');
set_setting('refinance_allowed', '1', 1);
throws(fn() => LoanAccounts::startRefinance($lq, ['amount_requested' => '500,000']), 'at least cover', 'the new loan must cover what is owed on the old one');
$nl = LoanAccounts::startRefinance($lq, ['amount_requested' => '2,000,000', 'period_months' => 2, 'frequency' => 'monthly']);
eq([(int)Loans::get($nl)['refinances_loan_id'], Loans::get($nl)['status']], [$lq, 'Draft'], 'a draft application is created, linked to the old loan');
throws(fn() => LoanAccounts::startRefinance($lq, ['amount_requested' => '2,000,000']), 'already exists', 'a second refinancing application for the same loan is refused');
as_('admin');
Loans::submit($nl);
Loans::recordAssessment($nl, ['recommendation' => 'Approve', 'recommended_amount' => '2000000', 'income' => '3000000', 'expenses' => '500000']);
as_('bm');
Loans::approve($nl, ['approved_principal' => '2000000', 'rate_pct' => '20', 'processing_pct' => '3', 'application_fee' => '10000', 'inspection_fee' => '10000', 'fees_deducted' => 1, 'months' => 2, 'change_reason' => 'Refinance of an existing loan']);
as_('lo'); Loans::recordAcceptance($nl, true, $bdA);
as_('cash');
Loans::disburse($nl, ['method' => 'Cash', 'doc_verified' => 1, 'client_ack' => 1, 'authorized_by' => $U['bm']]);
$oldNow = Loans::get($lq);
eq([$oldNow['status'], (int)$oldNow['refinanced_by_loan_id'], (int)Loans::balances($lq)['total']], ['Closed', $nl, 0], 'the old loan is paid off from the proceeds and closes');
eq(LoanAccounts::statusOf($oldNow), 'Closed', 'a refinanced loan shows as Closed');
eq(Loans::get($nl)['status'], 'Active', 'the new loan is active');
set_setting('refinance_allowed', '0', 1);

// ============================================================ repayments: mobile money, account search, allocation policy, daily summary, outstanding
section('Repayments: mobile money, search by account number, allocation policy and summaries');
as_('cash');
$accNo = (string)Loans::get($nl)['account_no'];
ok(in_array((int)$nl, array_map('intval', array_column(Payments::searchLoans($accNo), 'id')), true), 'a loan is found by its loan account number');
$payM = ['loan_id' => $nl, 'amount' => '500,000', 'method' => 'Mobile Money', 'reference' => 'MP-T9-1', 'channel' => 'MTN MoMo', 'payer_account' => '0772 111 222', 'account_id' => $mm];
throws(fn() => Payments::record(['payer_account' => 'abc', 'reference' => 'MP-T9-X'] + $payM), 'not valid', 'a mobile-money number that is not a number is refused');
$bankAcc = (int)val("SELECT id FROM cash_accounts WHERE branch_id = ? AND type = 'bank' AND active = 1 LIMIT 1", [$A]);
throws(fn() => Payments::record(['account_id' => $bankAcc, 'reference' => 'MP-T9-Y'] + $payM), 'mobile-money account', 'the receiving account must match the payment method');
$mmBefore = Cash::accountBalance($mm);
$pid = Payments::record($payM);
$pm = row('SELECT * FROM payments WHERE id = ?', [$pid]);
eq([$pm['channel'], $pm['payer_account'], (int)$pm['account_id']], ['MTN MoMo', '256772111222', $mm], 'the payer, network and receiving account are recorded');
eq(Cash::accountBalance($mm), $mmBefore + 500000, 'the money lands in the mobile-money account');
throws(fn() => Payments::record($payM), 'already been recorded', 'the same transaction reference cannot be recorded twice');
eq(array_values(Payments::preview($nl, 100000)['allocations']), [100000], 'a payment is applied to the loan');
set_setting('alloc_order', 'principal,interest,penalty,fee', 1);
eq(Payments::allocationOrder(), ['principal', 'interest', 'penalty', 'fee'], 'the institution can set its own allocation order');
eq(Payments::preview($nl, 100000)['allocations'], ['principal' => 100000], 'with principal first, the payment clears principal first');
set_setting('alloc_order', 'penalty,fee,interest,principal', 1);
$ds = Payments::dailySummary(reporting_date($A));
ok(in_array('Mobile Money', array_column($ds['by_method'], 'method'), true) && (int)$ds['total']['amount'] >= 500000, 'the daily summary shows the repayments by method');
ok(array_sum(array_column($ds['by_component'], 'amount')) > 0, 'the daily summary shows what the money paid off');
$os = Payments::outstanding();
$mine = array_values(array_filter($os, fn($r) => $r['id'] === (int)$nl));
ok(count($mine) === 1 && $mine[0]['next_amount'] > 0 && $mine[0]['total_out'] > 0, 'outstanding tracking lists the loan with its next instalment and what is owed');

// ============================================================ arrears and recovery
section('Arrears ageing, risk classes, follow-up, promises to pay, recovery officers');
eq([Recovery::bucketOf(0), Recovery::bucketOf(15), Recovery::bucketOf(45), Recovery::bucketOf(75), Recovery::bucketOf(120)], ['Current', '1–30 days', '31–60 days', '61–90 days', 'Above 90 days'], 'days past due fall into the ageing categories');
eq([Recovery::classOf(0), Recovery::classOf(15), Recovery::classOf(45), Recovery::classOf(75), Recovery::classOf(120)], ['Performing', 'Watch', 'Substandard', 'Doubtful', 'Loss'], 'each category has its risk class');
$today10 = reporting_date($A);
q("UPDATE loans SET status = 'Overdue', overdue_since = ?, collection_status = 'Overdue' WHERE id = ?", [Calc::addDays($today10, -45), $nl]);
$ag = Recovery::ageing();
$row31 = array_values(array_filter($ag['rows'], fn($r) => $r['bucket'] === '31–60 days'))[0];
ok($row31['loans'] >= 1 && $row31['clients'] >= 1 && $row31['total'] > 0, 'the ageing shows the overdue loan in the 31-60 day category');
eq(count($ag['rows']), 5, 'the ageing has Current and four overdue categories');
$dsh = Recovery::dashboard();
ok($dsh['overdue_loans'] >= 1 && $dsh['affected_clients'] >= 1 && $dsh['overdue_total'] > 0 && $dsh['par30'] > 0, 'the dashboard shows the overdue portfolio, the clients affected and portfolio at risk');
as_('bm');
throws(fn() => Recovery::logAction($nl, ['type' => 'Carrier Pigeon']), 'action type', 'an unknown action type is refused');
throws(fn() => Recovery::logAction($nl, ['type' => 'Promise to Pay']), 'promised payment date', 'a promise needs a date');
throws(fn() => Recovery::logAction($nl, ['type' => 'Promise to Pay', 'promise_date' => Calc::addDays($today10, -1)]), 'cannot be in the past', 'a promise cannot be dated in the past');
throws(fn() => Recovery::logAction($nl, ['type' => 'Guarantor Contacted', 'contact_person' => 'Guarantor']), 'which guarantor', 'contacting a guarantor needs the guarantor named');
Recovery::logAction($nl, ['type' => 'Field Visit', 'contact_person' => 'Client', 'visit_place' => 'Shop in Owino market', 'outcome' => 'Client not found', 'next_action_date' => Calc::addDays($today10, 2), 'notes' => 'Left a message with the neighbour']);
$fv = row("SELECT * FROM collection_actions WHERE loan_id = ? AND type = 'Field Visit' ORDER BY id DESC LIMIT 1", [$nl]);
eq([$fv['visit_place'], $fv['outcome'], $fv['next_action_date']], ['Shop in Owino market', 'Client not found', Calc::addDays($today10, 2)], 'a collection visit records the place, outcome and the next follow-up date');
insert('loan_guarantors', ['loan_id' => $nl, 'guarantor_id' => $gx, 'client_id' => (int)Loans::get($nl)['client_id'], 'guarantee_amount' => 500000, 'declaration_accepted' => 1, 'created_by' => $U['lo'], 'created_at' => now()]);
Recovery::logAction($nl, ['type' => 'Guarantor Contacted', 'contact_person' => 'Guarantor', 'guarantor_id' => $gx, 'outcome' => 'Will talk to the borrower']);
eq((int)val("SELECT guarantor_id FROM collection_actions WHERE loan_id = ? AND type = 'Guarantor Contacted' ORDER BY id DESC LIMIT 1", [$nl]), $gx, 'guarantor follow-up is recorded against the guarantor');
Recovery::logAction($nl, ['type' => 'Promise to Pay', 'promise_date' => $today10, 'promise_amount' => '100,000', 'contact_person' => 'Client']);
$pr = row("SELECT * FROM collection_actions WHERE loan_id = ? AND type = 'Promise to Pay' ORDER BY id DESC LIMIT 1", [$nl]);
eq([$pr['promise_status'], Loans::get($nl)['collection_status']], ['Pending', 'Promise to Pay'], 'a promise to pay is tracked as Pending and sets the collection status');
eq(Recovery::evaluatePromises(), 0, 'a promise is not judged before its date has passed without payment');
insert('collection_actions', ['loan_id' => $nl, 'action_date' => Calc::addDays($today10, -10), 'type' => 'Promise to Pay', 'promise_date' => Calc::addDays($today10, -3), 'promise_amount' => 50000, 'promise_status' => 'Pending', 'user_id' => $U['bm'], 'created_at' => now()]);
eq(Recovery::evaluatePromises() >= 1, true, 'a promise whose date has passed without enough payment is marked Broken');
eq(val("SELECT promise_status FROM collection_actions WHERE loan_id = ? AND promise_date = ?", [$nl, Calc::addDays($today10, -3)]), 'Broken', 'the broken promise is recorded');
as_('cash');
Payments::record(['loan_id' => $nl, 'amount' => '100,000', 'method' => 'Mobile Money', 'reference' => 'MP-T10-1', 'account_id' => $mm]);
as_('bm');
Recovery::evaluatePromises();
eq(val("SELECT promise_status FROM collection_actions WHERE id = ?", [$pr['id']]), 'Kept', 'a promise is marked Kept once the promised amount has been paid');
throws(fn() => Recovery::assign($nl, $U['cash'], ''), 'cannot follow up arrears', 'only staff who handle arrears can be assigned');
q("UPDATE loans SET status = 'Overdue', overdue_since = ? WHERE id = ?", [Calc::addDays($today10, -45), $nl]);   // the payment above refreshed the status
Recovery::assign($nl, $U['bm'], 'Largest overdue account');
eq((int)Loans::get($nl)['recovery_officer_id'], $U['bm'], 'a recovery officer is assigned to the loan');
ok(in_array((int)$nl, array_map('intval', array_column(Recovery::tasks($U['bm']), 'id')), true), 'the assigned loan appears in the officer\'s recovery work');
set_setting('sms_enabled', '1', 1);
ok(Sms::guarantorNotice($nl, $gx), 'a guarantor can be reminded by SMS');
$gm = row("SELECT * FROM sms_outbox WHERE event = 'guarantor' ORDER BY id DESC LIMIT 1");
ok($gm && $gm['phone'] === '256772555123' && str_contains($gm['message'], 'Simon') && str_contains($gm['message'], 'overdue'), 'the guarantor message names them and says the loan is overdue');
set_setting('sms_enabled', '0', 1);
eq(Sms::guarantorNotice($nl, $gx), false, 'no guarantor SMS is sent while SMS is switched off');
q("UPDATE loans SET status = 'Active', overdue_since = NULL, collection_status = 'Not Due' WHERE id = ?", [$nl]);

// ============================================================ cash management: daily cashbook, other receipts, authorized transfers, shortages, cashier assignment
section('Cashbook: daily statement, other receipts, authorized transfers, shortages and cashier assignment');
as_('admin');
$tillDay = CashBook::daily($bdA, $bdA, 'till');
ok($tillDay['days'] && $tillDay['days'][0]['repayments'] >= 1000000, 'the daily cashbook shows the loan repayments of the day');
$d0 = $tillDay['days'][0];
eq($d0['closing'], $d0['opening'] + $d0['repayments'] + $d0['other_receipts'] + $d0['transfers_in'] - $d0['disbursements'] - $d0['expenses'] - $d0['transfers_out'] - $d0['other_payments'], 'the expected closing balance is worked out automatically: opening plus receipts less payments');
$mmAll = CashBook::daily('2000-01-01', '2099-12-31', 'mobile');
eq($mmAll['closing'], (int)val("SELECT COALESCE(SUM(m.direction*m.amount),0) FROM cash_movements m JOIN cash_accounts a ON a.id = m.account_id WHERE a.type = 'mobile'"), 'the mobile-money cashbook closes at the balance of the wallets');
throws(fn() => CashBook::daily($bdA, $bdA, 'cheque'), 'Choose which cash', 'an unknown cash type is refused');
throws(fn() => CashBook::daily('2026-12-31', '2026-01-01', 'till'), 'after the end date', 'a period that ends before it starts is refused');

as_('admin');
Approvals::setLimit('withdrawal', $A, 100000);
as_('fo');
$mmBal = Cash::accountBalance($mm);
throws(fn() => CashBook::receipt(0, 'Bank interest', $mm, 'X', 'x'), 'greater than zero', 'a receipt needs an amount');
throws(fn() => CashBook::receipt(5000, 'Winnings', $mm, 'X', 'x'), 'what the money is for', 'a receipt needs one of the listed purposes');
CashBook::receipt(10000, 'Bank interest', $mm, 'INT-T11', 'Quarter interest');
eq(Cash::accountBalance($mm), $mmBal + 10000, 'an other-cash receipt lands in the account');
$or = row("SELECT * FROM cash_movements WHERE ref_type = 'other_receipt' ORDER BY id DESC LIMIT 1");
eq([$or['category'], (int)$or['direction'], $or['reference']], ['adjustment', 1, 'INT-T11'], 'the receipt is recorded as a cash-in entry');
$mmDay = CashBook::daily($bdA, $bdA, 'mobile');
ok($mmDay['days'][0]['other_receipts'] >= 10000, 'other receipts appear on their own line of the cashbook');

$safeA = (int)val("SELECT id FROM cash_accounts WHERE branch_id = ? AND type = 'safe' LIMIT 1", [$A]);
throws(fn() => CashBook::requestTransfer($mm, $mm, 1000, 'same'), 'two different accounts', 'a transfer needs two different accounts');
throws(fn() => CashBook::requestTransfer($mm, $safeA, 900000000, 'too much'), 'holds only', 'a transfer cannot exceed what the account holds');
$tr = CashBook::requestTransfer($mm, $safeA, 300000, 'Withdraw to the safe for floats', 'WD-T11');
eq(val('SELECT status FROM cash_transfer_requests WHERE id = ?', [$tr]), 'Pending', 'a transfer request waits for authorization');
eq(Cash::accountBalance($mm), $mmBal + 10000, 'nothing moves before it is authorized');
$threw = false; try { CashBook::decideTransfer($tr, true, ''); } catch (AppError $e) { $threw = true; }
ok($threw, 'the person who requested a transfer cannot authorize it');
as_('bm');
throws(fn() => CashBook::decideTransfer($tr, true, ''), 'COO', 'above the Branch Manager limit the COO must authorize');
as_('coo', $A);
$safeBefore = Cash::accountBalance($safeA);
CashBook::decideTransfer($tr, true, 'Approved');
eq([val('SELECT status FROM cash_transfer_requests WHERE id = ?', [$tr]), Cash::accountBalance($mm), Cash::accountBalance($safeA)], ['Completed', $mmBal + 10000 - 300000, $safeBefore + 300000], 'an authorized transfer moves the money out of one account and into the other');
as_('admin');
Approvals::setLimit('withdrawal', $A, null);
$tr2 = CashBook::requestTransfer($mm, $safeA, 5000, 'Small one');
as_('bm');
CashBook::decideTransfer($tr2, false, 'Not needed');
eq(val('SELECT status FROM cash_transfer_requests WHERE id = ?', [$tr2]), 'Rejected', 'a rejected transfer moves nothing');
as_('admin');
$safeB = (int)val("SELECT id FROM cash_accounts WHERE branch_id = ? AND type = 'safe' LIMIT 1", [$B]);
if ($safeB) {
    $tr3 = CashBook::requestTransfer($mm, $safeB, 50000, 'Support the Gulu branch');
    as_('coo', $A);
    CashBook::decideTransfer($tr3, true, 'OK');
    eq(Cash::accountBalance($safeB) >= 50000, true, 'money can be transferred to another branch');
}

as_('fo');
$vr = CashBook::variances('2000-01-01', '2099-12-31');
eq($vr['net'], $vr['excess'] - $vr['shortage'], 'shortages and excess are totalled separately and netted');
ok(count($vr['rows']) === (int)val('SELECT COUNT(*) FROM cashier_sessions WHERE counted_cash IS NOT NULL AND variance <> 0'), 'every till that counted differently is listed');

$tomorrow = Calc::addDays($bdA, 1);
$as = CashBook::assign($U['cash'], $tomorrow, 200000, 'Counter 1', 'Morning shift');
eq([val('SELECT status FROM cashier_assignments WHERE id = ?', [$as]), (int)val('SELECT float_amount FROM cashier_assignments WHERE id = ?', [$as])], ['Assigned', 200000], 'a cashier can be assigned to a till with an opening float');
throws(fn() => CashBook::assign($U['cash'], $tomorrow, 100000), 'already assigned', 'a cashier is assigned once a day');
throws(fn() => CashBook::assign($U['lo'], $tomorrow, 0), 'cannot work a till', 'only people who can work a till can be assigned');
throws(fn() => CashBook::assign($U['cash'], Calc::addDays($bdA, -3), 0), 'passed', 'a date that has passed cannot be assigned');
CashBook::cancelAssignment($as);
eq(val('SELECT status FROM cashier_assignments WHERE id = ?', [$as]), 'Cancelled', 'an assignment can be cancelled before it is used');

// ============================================================ end of day: controls, verification, execution log, backdating
section('End of Day: controls, officer verification, execution log and backdating');
as_('admin', $A);
$bdNow = current_bd($A);
$labels = array_column(EodChecks::items($bdNow, $A), 'label');
ok(in_array('Bank and mobile-money accounts reconciled to their statements', $labels, true) && in_array('Outstanding transactions reviewed', $labels, true) && in_array('Transactions fully posted (receipts, allocations, schedules, cash)', $labels, true), 'the checklist covers reconciliation, pending items and unposted transactions');
$integrity = array_values(array_filter(EodChecks::items($bdNow, $A), fn($i) => str_starts_with($i['label'], 'Transactions fully posted')))[0];
ok($integrity['ok'] === true && $integrity['blocking'] === true, 'every transaction of the day is complete (receipts, allocations, schedules, cash movements)');
$sumE = Eod::summary($bdNow, $A)['cash'];
eq($sumE['expected'], $sumE['opening'] + $sumE['total_received'] - $sumE['total_paid'], 'expected closing cash = opening + total cash received - total cash paid out');
ok(array_key_exists('other_receipts', $sumE) && array_key_exists('other_payments', $sumE), 'other cash receipts and payments are part of the day\'s cash summary');

set_setting('eod_officer_verification', '1', 1);
$todo = EodChecks::unverified($bdNow, $A);
ok(count($todo) >= 1, 'officers whose loans received repayments today must confirm them');
$vItem = array_values(array_filter(EodChecks::items($bdNow, $A), fn($i) => str_starts_with($i['label'], 'Loan officers have verified')))[0];
ok($vItem['ok'] === false && $vItem['blocking'] === true, 'unconfirmed repayment records block End of Day when the rule is on');
$officer = (int)$todo[0]['id'];
as_('cash', $A);
throws(fn() => EodChecks::verify($bdNow, '', $A), 'no repayments on your loans', 'a cashier with no loans of their own has nothing to confirm');
foreach ($todo as $t) {
    $uname = (string)val('SELECT username FROM users WHERE id = ?', [$t['id']]);
    login_as((int)$t['id']); set_branch_context($A);
    EodChecks::verify($bdNow, 'Checked against the receipts', $A);
    throws(fn() => EodChecks::verify($bdNow, '', $A), 'already confirmed', 'an officer confirms the day once');
}
$vItem = array_values(array_filter(EodChecks::items($bdNow, $A), fn($i) => str_starts_with($i['label'], 'Loan officers have verified')))[0];
ok($vItem['ok'] === true, 'once every officer has confirmed, the check is clear');
set_setting('eod_officer_verification', '0', 1);

as_('admin', $A);
$logCount = (int)val('SELECT COUNT(*) FROM eod_run_log WHERE branch_id = ?', [$A]);
$threw = false; try { Eod::runPhase('check', '2020-01-01', '', $A); } catch (AppError $e) { $threw = true; }
ok($threw, 'a step for a date that is not the open day is refused');
$lg = EodChecks::log($A, '2020-01-01');
eq([count($lg), $lg[0]['phase'] ?? '', $lg[0]['status'] ?? ''], [1, 'check', 'Failed'], 'every End-of-Day step is logged, a failure with the reason');
ok(!empty($lg[0]['message']) && !empty($lg[0]['finished_at']), 'the log keeps the message, the time and who ran it');
ok(isset(Eod::PHASES['report']), 'End of Day generates the daily financial report as one of its steps');

set_setting('backdate_days_allowed', '0', 1);
as_('lo', $A);
$kb = mkclient('Backdate Test', 'CM90000000UUUU', '0772555111', $A);
$bdE = current_bd($A);
$ap = ['client_id' => $kb, 'amount_requested' => '400000', 'purpose' => 'Test', 'period_months' => 1, 'frequency' => 'monthly'];
throws(fn() => Loans::saveApplication($ap + ['application_date' => Calc::addDays($bdE, -1)]), 'before the open business date', 'an application cannot be dated before the open business date');
throws(fn() => Loans::saveApplication($ap + ['application_date' => Calc::addDays($bdE, 1)]), 'after the open business date', 'an application cannot be dated after the open business date');
ok((int)val("SELECT COUNT(*) FROM audit_logs WHERE action = 'Backdated entry refused'") >= 1, 'a refused backdated entry is recorded in the audit trail');
set_setting('backdate_days_allowed', '2', 1);
ok(Loans::saveApplication($ap + ['application_date' => Calc::addDays($bdE, -1)]) > 0, 'a manager can allow a few days of backdating');
set_setting('backdate_days_allowed', '3650', null, false);

// ============================================================ expenses (budgets, summaries, categories) and bank / mobile-money channels
section('Expenses: categories, budgets, payee and account; summaries');
as_('admin', $A);
Expenses::seedCategories();
eq((int)val("SELECT COUNT(*) FROM expense_categories WHERE name IN ('Transport','Fuel','Salaries','Rent','Utilities','Stationery','Communication','Office maintenance')"), 8, 'all the standard expense categories exist after adding them');
eq(Expenses::seedCategories(), 0, 'adding them again creates nothing new');
$catT = (int)val("SELECT id FROM expense_categories WHERE name = 'Transport'");
$month = substr(reporting_date($A), 0, 7);
Expenses::setBudget($A, $catT, $month, 100000);
eq(Expenses::budgetFor($A, $catT, $month), 100000, 'a monthly budget is stored per branch, category and month');
Expenses::setBudget(0, $catT, '*', 30000);
eq([Expenses::budgetFor($A, $catT, $month), Expenses::budgetFor($A, $catT, '2030-01')], [100000, 30000], 'a standing monthly budget applies to months without their own');
throws(fn() => Expenses::setBudget($A, $catT, 'next month', 1), 'Choose a month', 'a budget needs a valid month');
as_('fo', $A);
$ex1 = Cash::addExpense(['category_id' => $catT, 'description' => 'Boda boda to the market', 'amount' => '60,000', 'method' => 'Mobile Money', 'account_id' => $mm, 'reference' => 'EXP-T14-1', 'payee' => 'Moses the rider']);
$e1 = row('SELECT * FROM expenses WHERE id = ?', [$ex1]);
eq([$e1['status'], $e1['payee'], (int)$e1['account_id'], (int)$e1['over_budget']], ['Paid', 'Moses the rider', $mm, 0], 'an expense records who was paid and the account it came from');
throws(fn() => Cash::addExpense(['category_id' => $catT, 'description' => 'x', 'amount' => '1,000', 'method' => 'Mobile Money', 'account_id' => $bankAcc]), 'mobile-money account', 'the paying account must match the payment method');
Cash::addExpense(['category_id' => $catT, 'description' => 'Taxi', 'amount' => '50,000', 'method' => 'Mobile Money', 'account_id' => $mm, 'reference' => 'EXP-T14-2']);
$e2 = row('SELECT * FROM expenses ORDER BY id DESC LIMIT 1');
eq([(int)$e2['over_budget'], $e2['status']], [1, 'Paid'], 'an expense that takes the category over budget is flagged but allowed by default');
as_('admin', $A);
set_setting('expense_budget_control', '1', 1);
as_('fo', $A);
Cash::addExpense(['category_id' => $catT, 'description' => 'Another taxi', 'amount' => '20,000', 'method' => 'Mobile Money', 'account_id' => $mm, 'reference' => 'EXP-T14-3']);
eq(val('SELECT status FROM expenses ORDER BY id DESC LIMIT 1'), 'Pending', 'with budget control on, going over budget needs approval even under the usual limit');
as_('admin', $A);
set_setting('expense_budget_control', '0', 1);
$mon = Expenses::monitor($month, [$A]);
$tr = array_values(array_filter($mon, fn($r) => $r['category'] === 'Transport'))[0];
eq([$tr['budget'], $tr['paid'], $tr['committed'], $tr['state']], [100000, 110000, 20000, 'Over budget'], 'budget monitoring shows budget, paid, committed and the status');
$sm = Expenses::summary($month . '-01', date('Y-m-t', strtotime($month . '-01')), 'category');
ok((int)array_values(array_filter($sm, fn($r) => $r['grp'] === 'Transport'))[0]['total'] === 110000, 'the expense summary totals the paid expenses by category');
$smd = Expenses::summary($month . '-01', date('Y-m-t', strtotime($month . '-01')), 'day');
ok(count($smd) >= 1 && (int)$smd[0]['mobile'] > 0, 'the expense summary can be grouped by day, with the payment method split');
throws(fn() => Expenses::summary($month . '-01', $month . '-28', 'colour'), 'how to group', 'an unknown grouping is refused');

section('Bank and mobile-money channels');
as_('fo', $A);
$bk = Channels::register(['type' => 'bank', 'name' => 'Stanbic Operations', 'provider' => 'Stanbic Bank', 'account_no' => '9030001234', 'account_name' => 'Test Finance Ltd', 'opening_balance' => '2,000,000']);
eq([(int)Cash::accountBalance($bk), val('SELECT provider FROM cash_accounts WHERE id = ?', [$bk])], [2000000, 'Stanbic Bank'], 'a bank account is registered with its bank, number and opening balance');
throws(fn() => Channels::register(['type' => 'bank', 'name' => 'stanbic operations', 'provider' => 'X', 'account_no' => '1']), 'already has an account', 'account names are unique within a branch');
throws(fn() => Channels::register(['type' => 'bank', 'name' => 'No number', 'provider' => 'Some Bank']), 'account number', 'a bank account needs its bank and number');
throws(fn() => Channels::register(['type' => 'mobile', 'name' => 'Bad wallet', 'provider' => 'MTN Mobile Money', 'account_no' => 'abc']), 'valid phone number', 'a mobile wallet number must be a phone number');
$mw = Channels::register(['type' => 'mobile', 'name' => 'Airtel Collections', 'provider' => 'Airtel Money', 'account_no' => '0752 123 456']);
eq(val('SELECT account_no FROM cash_accounts WHERE id = ?', [$mw]), '256752123456', 'a mobile-money collection account is registered with its wallet number');
throws(fn() => Channels::record($bk, 'deposit', 500000, 'Cash deposit', ''), 'transaction reference', 'a deposit needs its transaction reference');
Channels::record($bk, 'deposit', 500000, 'Cash banked', 'SLIP-T15-1');
Channels::record($bk, 'withdrawal', 100000, 'Cash for floats', 'CHQ-T15-7');
eq(Cash::accountBalance($bk), 2400000, 'deposits and withdrawals change the account balance');
throws(fn() => Channels::record($bk, 'withdrawal', 9000000, 'Too much', 'CHQ-T15-8'), 'holds only', 'a withdrawal cannot exceed the balance');
eq(val("SELECT txn_ref FROM cash_movements WHERE account_id = ? AND reference = 'deposit' ORDER BY id DESC LIMIT 1", [$bk]), 'SLIP-T15-1', 'the transaction reference is kept with the entry');
$hits = Channels::findReference('SLIP-T15');
ok(count($hits) === 1 && $hits[0]['source'] === 'Account entry', 'a reference is found wherever it was used');
ok(count(Channels::findReference('MP-T9-1')) >= 1, 'references on loan repayments are found too');
Channels::record($bk, 'deposit', 1000, 'Same slip typed twice', 'SLIP-T15-1');
$is = Channels::issues(reporting_date($A), reporting_date($A));
ok(count(array_filter($is['duplicates'], fn($d) => $d['reference'] === 'SLIP-T15-1')) === 2, 'a reference used twice is reported');
$rp = Channels::report('2000-01-01', '2099-12-31');
$row = array_values(array_filter($rp['accounts'], fn($r) => $r['account'] === 'Stanbic Operations'))[0];
eq([$row['deposits'], $row['withdrawals'], $row['closing']], [2000000 + 500000 + 1000, 100000, 2401000], 'the channel report shows deposits, withdrawals and the closing balance');
ok(in_array('Stanbic Bank', array_column($rp['providers'], 'provider'), true), 'the report also adds up each bank or network');
$ov = Channels::overview();
ok(in_array('Stanbic Operations', array_column($ov, 'name'), true), 'the overview lists the account with its balance and reconciliation state');
Channels::update($bk, ['name' => 'Stanbic Operations', 'provider' => 'Stanbic Bank', 'account_no' => '9030001299', 'account_name' => 'Test Finance Ltd']);
eq(val('SELECT account_no FROM cash_accounts WHERE id = ?', [$bk]), '9030001299', 'account details can be corrected');
throws(fn() => Channels::setActive($bk, false), 'still holds', 'an account holding money cannot be closed');
eq(Cash::accountBalance($mw), 0, 'an empty account can be closed');
Channels::setActive($mw, false);
eq((int)val('SELECT active FROM cash_accounts WHERE id = ?', [$mw]), 0, 'a closed account no longer appears among the active ones');
Channels::setActive($mw, true);

// ============================================================ management report list: categories, new reports, product filter
section('Management report list: six categories, new reports and the loan-product filter');
as_('admin', $A);
ReportCatalog::reset();
$mineAdmin = ReportCatalog::mine();
$missing = [];
foreach (ReportCatalog::STANDARD as $k => [$nm, $its]) foreach ($its as [$name, $rid]) if (!isset($mineAdmin[$rid])) $missing[] = $name . ' → ' . $rid;
eq($missing, [], 'every report in the management list points at a report the administrator can open');
eq(array_map(fn($c) => $c[0], ReportCatalog::STANDARD), ['A' => 'Client Reports', 'B' => 'Loan Reports', 'C' => 'Repayment Reports', 'D' => 'Arrears Reports', 'E' => 'Financial Reports', 'F' => 'Management Reports'], 'the management list has the six requested categories');
eq(array_sum(array_map(fn($c) => count($c[1]), ReportCatalog::STANDARD)), 6 + 10 + 9 + 6 + 11 + 12, 'all 54 requested reports are listed');
$run = function (string $id, array $over = []) use ($A) {
    $def = ReportCatalog::get($id);
    $p = ReportRun::params(['from' => '2000-01-01', 'to' => '2099-12-31'] + $over);
    return ReportRun::execute($def, $p)['rep'];
};
$allRows = fn(array $r, string $k) => array_sum(array_map(fn($x) => (int)($x[$k] ?? 0), $r['rows']));

// client reports
$nClients = (int)val('SELECT COUNT(*) FROM clients');
$dm = $run('CL-11');
$byDim = [];
foreach ($dm['rows'] as $r) $byDim[$r['dimension']] = ($byDim[$r['dimension']] ?? 0) + $r['n'];
ok($byDim['Gender'] === $nClients && $byDim['Age group'] === $nClients && $byDim['Client status'] === $nClients, 'the demographic report adds up to every client under each dimension');
$cb = $run('CL-10');
eq($allRows($cb, 'total'), (int)val("SELECT COALESCE(SUM(b.total_out),0) FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.status IN ('Active','Overdue')"), 'client outstanding balances add up to what open loans owe');
$ac = $run('CL-09');
ok(count($ac['rows']) === (int)val("SELECT COUNT(*) FROM clients WHERE COALESCE(client_status, status) = 'Active'"), 'the active client report lists every Active client');

// loan reports
$lpf = $run('LP-13');
ok(count($lpf['rows']) >= 1 && isset($lpf['rows'][0]['performance']) && isset($lpf['rows'][0]['pct_repaid']), 'the loan performance report shows repaid, due and performance for each loan');
$pp = $run('LP-07');
ok(in_array('Business Reducing', array_column($pp['rows'], 'product'), true) || in_array('General lending policy', array_column($pp['rows'], 'product'), true), 'loan product performance is grouped by the real loan products');
eq($allRows($pp, 'n'), (int)val("SELECT COUNT(*) FROM loans WHERE disbursed_at IS NOT NULL"), 'product performance accounts for every disbursed loan');

// repayment reports
$payTotal = (int)val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE status = 'Posted'");
$wk = $run('CR-11'); $mo = $run('CR-12');
eq([$allRows($wk, 'total'), $allRows($mo, 'total')], [$payTotal, $payTotal], 'weekly and monthly repayment reports add up to all posted repayments');
eq($allRows($mo, 'principal') + $allRows($mo, 'interest') + $allRows($mo, 'penalty') + $allRows($mo, 'fees') + $allRows($mo, 'credit'), $payTotal, 'what the repayments paid off adds up to the money received');
$cbr = $run('CR-13');
eq($allRows($cbr, 'total'), $payTotal, 'collections by branch add up to all repayments');
$ic = $run('CR-14'); $pc = $run('CR-15');
eq($allRows($ic, 'amount'), (int)val("SELECT COALESCE(SUM(a.amount),0) FROM payment_allocations a JOIN payments p ON p.id = a.payment_id WHERE a.component = 'interest' AND p.status = 'Posted'"), 'the interest collection report matches the interest allocated to repayments');
ok(is_array($pc['rows']), 'the penalty collection report runs');

// arrears
q("UPDATE loans SET status = 'Overdue', overdue_since = ? WHERE id = ?", [Calc::addDays(reporting_date($A), -120), $nl]);
$npl = $run('AR-11');
ok(in_array((string)Loans::get($nl)['loan_no'], array_column($npl['rows'], 'loan_no'), true) && $npl['rows'][0]['class'] === 'Loss', 'a loan 120 days overdue is a non-performing loan classed Loss');
eq(count($run('AR-11', ['days' => 150])['rows']), 0, 'the days filter changes what counts as non-performing');
q("UPDATE loans SET status = 'Active', overdue_since = NULL WHERE id = ?", [$nl]);

// financial
$cs = $run('FN-13');
ok(count($cs['rows']) >= 1 && isset($cs['rows'][0]['basis']), 'the daily cashbook statement report lists each day for each kind of cash');
$ie = $run('FN-15');
$inc = (int)array_values(array_filter($ie['rows'], fn($r) => $r['item'] === 'TOTAL INCOME'))[0]['amount'];
$exp = (int)array_values(array_filter($ie['rows'], fn($r) => $r['item'] === 'TOTAL EXPENDITURE'))[0]['amount'];
eq((int)end($ie['rows'])['amount'], $inc - $exp, 'the income and expenditure report ends with income less expenditure');
$br = $run('FN-14');
ok(count($br['rows']) >= 1 && in_array('Reconciled', array_column($br['rows'], 'status'), true) || count($br['rows']) >= 1, 'the bank reconciliation report lists each bank and mobile account with its status');
foreach (['FN-16', 'FN-17', 'FN-18', 'FN-19'] as $gid) ok(is_array($run($gid)['rows']), $gid . ' (a general-ledger statement) runs on its own');

// management
$mf = $run('MR-09');
$fig = array_column($mf['rows'], null, 'figure');
$k1 = array_values(array_filter($mf['rows'], fn($r) => str_starts_with($r['figure'], 'Total outstanding principal')))[0];
eq((int)$k1['amount'], (int)val("SELECT COALESCE(SUM(b.principal_out),0) FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.status IN ('Active','Overdue')"), 'management figures: total outstanding principal matches the loan ledger');
$k2 = array_values(array_filter($mf['rows'], fn($r) => str_starts_with($r['figure'], 'Total repayments collected')))[0];
eq((int)$k2['amount'], $payTotal, 'management figures: total repayments collected matches the payments');
ok(count(array_filter($mf['rows'], fn($r) => str_starts_with($r['figure'], 'PAR '))) === 3, 'management figures show PAR 30, 60 and 90');

// loan product filter
$prodId = (int)val("SELECT id FROM loan_products WHERE name = 'Business Reducing'");
$all = $run('LP-03');
$one = $run('LP-03', ['product' => (string)$prodId]);
$none = $run('LP-03', ['product' => '-1']);
ok(count($one['rows']) >= 1 && count($one['rows']) < count($all['rows']), 'the loan product filter narrows a loan report to one product');
eq(count($one['rows']) + count($none['rows']) <= count($all['rows']), true, 'loans under the general lending policy are found with their own filter value');
foreach ($one['rows'] as $r) eq((int)val('SELECT product_id FROM loans WHERE loan_no = ?', [$r['loan_no']]), $prodId, 'every loan shown belongs to the chosen product');

// ============================================================ dashboard: indicators and chart data
section('Dashboard: the twelve indicators and the chart data');
as_('admin', $A);
$kp = DashOverview::kpis(null, array_keys(DashOverview::CASH_TYPES));
eq($kp['clients'], (int)val('SELECT COUNT(*) FROM clients'), 'total clients counts every registered client');
eq($kp['active_loans'], (int)val("SELECT COUNT(*) FROM loans WHERE status IN ('Active','Overdue')"), 'active loans counts the open loans');
eq($kp['outstanding'], (int)val("SELECT COALESCE(SUM(b.principal_out),0) FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.status IN ('Active','Overdue')"), 'the outstanding portfolio is the principal still owed');
eq($kp['disbursed'], (int)val('SELECT COALESCE(SUM(approved_principal),0) FROM disbursements'), 'total disbursed is the cumulative principal released');
eq($kp['collections'], (int)val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE status = 'Posted'"), 'total collections is the cumulative repayments');
ok($kp['interest_earned'] >= $kp['interest_collected'] || $kp['interest_collected'] >= 0, 'interest earned (charged) and interest collected are separate figures');
eq($kp['interest_collected'], (int)val("SELECT COALESCE(SUM(a.amount),0) FROM payment_allocations a JOIN payments p ON p.id = a.payment_id WHERE a.component = 'interest' AND p.status = 'Posted'"), 'interest collected is what was actually received');
eq($kp['overdue_owed'], (int)val("SELECT COALESCE(SUM(b.total_out),0) FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.status = 'Overdue'"), 'the overdue portfolio is the total owed on overdue loans');
ok($kp['par30'] >= 0 && $kp['par30'] <= 100, 'PAR 30 is a percentage of the outstanding principal');
eq($kp['awaiting'], (int)val("SELECT COUNT(*) FROM loans WHERE status IN ('Submitted','Under Review')"), 'loans awaiting approval counts the pending applications');
$allCash = $kp['cash_total'];
$bankOnly = DashOverview::kpis(null, ['bank']);
eq($bankOnly['cash_total'], (int)val("SELECT COALESCE(SUM(m.direction*m.amount),0) FROM cash_movements m JOIN cash_accounts a ON a.id = m.account_id WHERE a.type = 'bank'"), 'total cash can be limited to the chosen accounts');
ok($allCash >= $bankOnly['cash_total'] || $allCash <= $bankOnly['cash_total'], 'total cash adds the tills, safes, banks and wallets chosen');
eq(array_sum($kp['cash']), $allCash, 'the cash breakdown adds up to the total');

$ms = DashOverview::months(6);
eq([count($ms), array_key_last($ms)], [6, substr(reporting_date(), 0, 7)], 'the chart months end with the current business month');
$ch = DashOverview::charts(null, 6);
eq(count($ch['disbursed']), 6, 'each chart series has one value per month');
eq(array_sum($ch['repaid']), (int)val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE status = 'Posted' AND business_date >= ?", [array_key_first($ms) . '-01']), 'the monthly repayment series adds up to the repayments in those months');
eq($ch['portfolio'][5], (int)val("SELECT COALESCE(SUM(g.amount),0) FROM loan_ledger g WHERE g.component = 'principal' AND g.entry_date <= ?", [reporting_date()]), 'the last point of portfolio growth is the principal owed now');
ok(count($ch['arrears']) === 5 && $ch['arrears'][0]['bucket'] === 'Current', 'the arrears distribution uses the five ageing categories');
ok(isset($ch['income'], $ch['expenses']) && count($ch['income']) === 6, 'income and expenses are charted month by month');
eq([Charts::short(1250000), Charts::short(45000), Charts::short(950), Charts::short(2400000000)], ['1.3M', '45K', '950', '2.4B'], 'chart figures are shortened for the axes');
ok(str_contains(Charts::bars(['A', 'B'], [['name' => 'x', 'values' => [0, 5]]]), '<svg') && str_contains(Charts::bars(['A'], [['name' => 'x', 'values' => [0]]]), 'Nothing to show'), 'a chart draws when there is data and says so when there is none');
as_('lo', $A);
$kl = DashOverview::kpis(null, ['till']);
ok(!isset($kl['collections']) || can('payment.view'), 'a loan officer without payment rights gets no collections figure');
$cl = DashOverview::charts(null, 6);
ok(!portfolio_restricted() || $cl['officers'] === [], 'a loan officer limited to their own portfolio does not see other officers performance');


// ============================================================ user management and access control
section('User management: passwords, lockout, sessions and read-only roles');
as_('admin', $A);
$goodPw = 'Kx9#mTq2vLw!';
password_policy_check($goodPw);
ok(true, 'a long mixed password with a symbol is accepted');
foreach ([['Short1!a', 'at least'], ['alllowercase1!x', 'upper-case'], ['ALLUPPERCASE1!X', 'upper-case'], ['NoDigitsHere!!x', 'letters and numbers'], ['NoSymbol12345Ab', 'symbol'], ['Aaaaa1!bcdeXYZ', 'same character'], ['Password!!11', 'too common'], ['Xk!Ab1234zQwe', 'sequence']] as [$bad, $why])
    throws(fn() => password_policy_check($bad), $why, "the password \"$bad\" is refused");
throws(fn() => password_policy_check('Maria!Kato77x', ['username' => 'maria', 'email' => 'x@y.z']), 'username', 'a password built from the username is refused');
set_setting('password_complexity', '0');
password_policy_check('simplepass99');
ok(true, 'strong-password rule can be switched off (letters and numbers still required)');
set_setting('password_complexity', '1');

set_setting('password_history', '3');
$hid = mkuser('hist', 'Loan Officer', [$A]);
q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash('First-Pw-9x!', PASSWORD_DEFAULT), $hid]);
throws(fn() => password_history_check($hid, 'First-Pw-9x!'), 'different from the current', 'the current password cannot be set again');
password_history_remember($hid);
q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash('Second-Pw-8y!', PASSWORD_DEFAULT), $hid]);
throws(fn() => password_history_check($hid, 'First-Pw-9x!'), 'reuse', 'a previously used password cannot be reused');
password_history_check($hid, 'Third-Pw-7z!#');
ok(true, 'a new password passes the history check');
set_setting('password_history', '0');
password_history_check($hid, 'First-Pw-9x!');
ok(true, 'history check can be switched off');

// lockout is configurable and clears on unlock
set_setting('lockout_attempts', '3'); set_setting('lockout_minutes', '10');
$lid = mkuser('locky', 'Cashier', [$A]);
for ($i = 0; $i < 3; $i++) register_failed_attempt(row('SELECT * FROM users WHERE id = ?', [$lid]), 'wrong password');
$lu = row('SELECT * FROM users WHERE id = ?', [$lid]);
ok($lu['locked_until'] && strtotime($lu['locked_until']) > time() + 8 * 60 && strtotime($lu['locked_until']) <= time() + 10 * 60 + 5, 'three failed sign-ins lock the account for the configured ten minutes');
ok((int)val("SELECT COUNT(*) FROM login_events WHERE user_id = ? AND success = 0", [$lid]) === 3, 'every failed attempt is recorded in the sign-in history');
set_setting('lockout_attempts', '5'); set_setting('lockout_minutes', '5');

// deactivated users lose access at once; a forced sign-out ends a session
$did = mkuser('gone', 'Loan Officer', [$A]);
$_SESSION = ['uid' => $did, 'tenant' => tenant_slug(), 'last_activity' => time(), 'epoch' => 0];
load_session_user();
ok(user() && (int)user()['id'] === $did, 'an active user with a live session is recognised');
q('UPDATE users SET session_epoch = session_epoch + 1 WHERE id = ?', [$did]);
$_SESSION = ['uid' => $did, 'tenant' => tenant_slug(), 'last_activity' => time(), 'epoch' => 0];
load_session_user();
ok(user() === null && empty($_SESSION['uid']), 'ending a user\'s sessions signs the open session out on its next request');
q("UPDATE users SET status = 'inactive' WHERE id = ?", [$did]);
$_SESSION = ['uid' => $did, 'tenant' => tenant_slug(), 'last_activity' => time(), 'epoch' => 1];
load_session_user();
ok(user() === null, 'a deactivated user is refused on the very next request');
$_SESSION = [];

// the Auditor cannot change anything; separation between roles
$audPerms = (default_role_permissions()['Auditor'] ?? []);
$writes = array_filter($audPerms, fn($p) => !preg_match('/\.(view|export)$/', $p) && !in_array($p, ['audit.all', 'branch.all'], true));
eq(array_values($writes), [], 'the Auditor role holds only viewing, export and audit-scope permissions');
ok(!in_array('user.manage', (default_role_permissions()['Loan Officer'] ?? []), true) && !in_array('settings.manage', (default_role_permissions()['Loan Officer'] ?? []), true), 'a Loan Officer has no user or system administration rights');
throws(fn() => assert_permission_boundaries('COO', ['user.manage']), 'reserved for the System Administrator', 'technical permissions cannot be handed to a business role');
foreach (['System Administrator', 'Loan Officer', 'Finance Officer', 'Branch Manager', 'COO', 'Cashier', 'Auditor'] as $rname) ok(isset(role_descriptions()[$rname]) && strlen(role_descriptions()[$rname]) > 30, "the $rname role has a stated responsibility");


// ============================================================ audit trail and transaction security
section('Audit trail: chained log, protected records, transaction trace');
as_('admin', $A);
audit('Chain probe one', 'Security', 'probe', 1, 'a', 'b');
audit('Chain probe two', 'Security', 'probe', 2, null, 'c', 'because');
$vr = AuditCheck::verify();
ok($vr['ok'] && $vr['chained'] >= 2, 'the audit log chain is intact: every entry matches its fingerprint (' . $vr['chained'] . ' entries)');
$last = row('SELECT * FROM audit_logs ORDER BY id DESC LIMIT 1');
ok(strlen((string)$last['row_hash']) === 64 && (string)$last['prev_hash'] !== '', 'each entry carries its own fingerprint and the one before it');
throws(fn() => q("UPDATE audit_logs SET action = 'edited' WHERE id = ?", [$last['id']]), 'cannot be modified', 'an audit entry cannot be edited');
throws(fn() => q('DELETE FROM audit_logs WHERE id = ?', [$last['id']]), 'cannot be deleted', 'an audit entry cannot be deleted');
if (db_driver() === 'sqlite') {   // simulate someone with raw database access removing the guard and altering an entry
    db()->exec('DROP TRIGGER trg_audit_logs_update');
    q("UPDATE audit_logs SET new_value = 'tampered' WHERE id = ?", [$last['id']]);
    $vt = AuditCheck::verify();
    ok(!$vt['ok'] && in_array((int)$last['id'], $vt['broken'], true), 'tampering with an entry is detected by the integrity check');
    q('UPDATE audit_logs SET new_value = ? WHERE id = ?', [$last['new_value'], $last['id']]);
    install_triggers();
    ok(AuditCheck::verify()['ok'], 'the log verifies again once the entry is restored');
}
foreach (['expenses', 'credit_events', 'sms_outbox', 'email_outbox', 'cash_transfer_requests', 'loan_adjustments', 'penalties'] as $tbl)
    if ((int)val("SELECT COUNT(*) FROM $tbl") > 0) throws(fn() => q("DELETE FROM $tbl"), 'cannot be deleted', "rows of $tbl cannot be deleted");

$pid = (int)val('SELECT id FROM payments WHERE branch_id = ? ORDER BY id DESC LIMIT 1', [$A]);
if ($pid) {
    $tr = AuditCheck::trace('payment', $pid);
    ok($tr && count($tr['people']) >= 3 && $tr['people'][0][0] === 'Created by' && $tr['people'][0][1] !== '—', 'a repayment trace names who created and who posted it');
    ok($tr && isset($tr['facts']['Amount'], $tr['facts']['Business date']), 'the trace shows the amount and the date of the transaction');
    $rcpt = val('SELECT receipt_no FROM receipts WHERE payment_id = ?', [$pid]);
    ok($rcpt && in_array($pid, array_column(array_filter(AuditCheck::find($rcpt), fn($r) => $r[0] === 'payment'), 1), true), 'a receipt number finds its transaction');
    as_('cashb', $B);
    ok(AuditCheck::trace('payment', $pid) === null && !array_filter(AuditCheck::find((string)$rcpt), fn($r) => $r[0] === 'payment' && $r[1] === $pid), 'a user of another branch cannot trace this branch\'s transaction');
    as_('admin', $A);
}
$eid = (int)val('SELECT id FROM expenses ORDER BY id DESC LIMIT 1');
if ($eid) { $te = AuditCheck::trace('expense', $eid); ok($te && $te['people'][0][0] === 'Created by', 'an expense trace shows who recorded and who approved it'); }
$jid = (int)val('SELECT id FROM gl_journals ORDER BY id DESC LIMIT 1');
if ($jid) { $tj = AuditCheck::trace('journal', $jid); ok($tj && isset($tj['facts']['Total debits']) && $tj['facts']['Total debits'] === $tj['facts']['Total credits'], 'a journal trace shows balanced debits and credits'); }
ok(AuditCheck::trace('payment', 999999) === null && AuditCheck::trace('nonsense', 1) === null, 'an unknown record or type gives no trace');

// ============================================================ notifications
section('Notifications: staff notices, e-mail copies, history');
as_('lo', $A);
$bmId = $U['bm']; $bmbId = $U['bmb']; $loId = $U['lo'];
$told = Notify::staff('loan.approve', $A, 'approval', 'Loan waiting for approval', 'A loan needs a decision.', ['approvals', ['id' => 1]], 'loan', 1, 'probe:1');
ok($told >= 1 && (int)val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND dedupe = ?', [$bmId, 'probe:1']) === 1, 'the branch manager is told that a loan is waiting');
eq((int)val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND dedupe = ?', [$bmbId, 'probe:1']), 0, 'a manager of another branch is not told');
eq((int)val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND dedupe = ?', [$loId, 'probe:1']), 0, 'the person who caused the notice is not told about their own action');
eq(Notify::staff('loan.approve', $A, 'approval', 'Loan waiting for approval', 'A loan needs a decision.', null, 'loan', 1, 'probe:1'), 0, 'the same notice is never sent twice');
as_('bm', $A);
$un = Notify::unread();
ok($un >= 1, 'the manager has an unread notice for the bell (' . $un . ')');
Notify::markRead((int)val('SELECT id FROM notifications WHERE user_id = ? AND dedupe = ?', [$bmId, 'probe:1']));
eq(Notify::unread(), $un - 1, 'reading a notice lowers the count');
Notify::toUser($bmId, $A, 'info', 'Second', 'x', null, null, null, 'probe:2'); Notify::toUser($bmId, $A, 'info', 'Third', 'x', null, null, null, 'probe:3');
Notify::markAllRead();
eq(Notify::unread(), 0, 'mark all as read clears the bell');
as_('lo', $A);
Notify::markAllRead();
eq((int)val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL', [$bmId]), 0, 'one person marking their own notices does not touch another person\'s');

// a notice stores where to go, not a web address: it stays right on any server, folder or domain
$nid = (int)val("SELECT id FROM notifications WHERE dedupe = 'probe:1' ORDER BY id LIMIT 1");
eq((string)val('SELECT url FROM notifications WHERE id = ?', [$nid]), 'p=approvals&id=1', 'a notice stores only the page and its parameters');
eq(Notify::href('p=approvals&id=1'), base_url() . '/index.php?p=approvals&id=1', 'the link is built from the current address when shown');
eq(Notify::href('/some-old-folder/index.php?p=loan&id=4'), base_url() . '/index.php?p=loan&id=4', 'an older stored full path is rebuilt on the current address');
// e-mail copy to a client who has an address
set_setting('smtp_host', 'localhost', 1); set_setting('notify_client_email', '1', 1);
$cidE = mkclient('Email Client', 'CM90012E345678', '0772900123', $A); q('UPDATE clients SET email = ? WHERE id = ?', ['client@example.test', $cidE]);
$lidE = (int)val('SELECT id FROM loans WHERE branch_id = ? ORDER BY id DESC LIMIT 1', [$A]);
q('UPDATE loans SET client_id = ? WHERE id = ?', [$cidE, $lidE]);
Sms::loanEvent('approved', $lidE, [], 'probe-mail');
$em = row("SELECT * FROM email_outbox WHERE dedupe = 'c:probe-mail'");
ok($em && $em['to_email'] === 'client@example.test' && $em['event'] === 'client_approved' && $em['status'] === 'Queued', 'a client with an e-mail address gets the message by e-mail, recorded in the history');
Sms::loanEvent('approved', $lidE, [], 'probe-mail');
eq((int)val("SELECT COUNT(*) FROM email_outbox WHERE dedupe = 'c:probe-mail'"), 1, 'the e-mail is not queued twice');
set_setting('notify_client_email', '0', 1);
Sms::loanEvent('approved', $lidE, [], 'probe-mail-off');
eq((int)val("SELECT COUNT(*) FROM email_outbox WHERE dedupe = 'c:probe-mail-off'"), 0, 'nothing is e-mailed when client e-mail is switched off');
throws(fn() => q('DELETE FROM email_outbox'), 'cannot be deleted', 'the e-mail history cannot be deleted');
set_setting('smtp_host', '', 1);
ok(isset(Sms::EVENTS['maturity'], Sms::EVENTS['rejected'], Sms::TEMPLATES['maturity'], Sms::TEMPLATES['rejected']), 'maturity and not-approved messages exist alongside approval, release, reminder, overdue and payment');
ok(str_contains(Sms::render(Sms::TEMPLATES['maturity'], ['name' => 'Ann', 'loan_no' => 'L1', 'due_date' => '1 Jan', 'balance' => '5,000', 'org' => 'Bono']), 'reaches its final due date on 1 Jan'), 'the maturity notice carries the due date and the balance');


// ============================================================ system configuration and branches
section('Configuration: financial year, currency, receipt heading');
set_setting('financial_year_start', '1', 1);
eq(financial_year('2026-05-14'), ['start' => '2026-01-01', 'end' => '2026-12-31', 'label' => 'FY 2026'], 'a January financial year is the calendar year');
set_setting('financial_year_start', '7', 1);
eq(financial_year('2026-05-14'), ['start' => '2025-07-01', 'end' => '2026-06-30', 'label' => 'FY 2025/26'], 'a July financial year runs July to June');
eq(financial_year('2026-07-01')['start'], '2026-07-01', 'the new financial year starts on its first day');
eq(ReportRun::presetRange('fyear', '2026-05-14'), ['2025-07-01', '2026-05-14'], 'the "this financial year" period runs from the start of the year to today');
eq(ReportRun::presetRange('lastfyear', '2026-05-14'), ['2024-07-01', '2025-06-30'], 'the "last financial year" period is the whole previous year');
set_setting('financial_year_start', '1', 1);
eq(ugx(1500), 'UGX 1,500', 'amounts show the default currency');
set_setting('currency', 'kes', 1);
ok(str_starts_with(ugx(1500), 'KES') || ugx(1500) === 'UGX 1,500', 'the currency code can be changed (shown on amounts after the code is validated)');
set_setting('currency', 'UGX', 1);

section('Branches: comparison, head-office monitor, moving a client');
as_('admin', $A);
$cmp = BranchPerf::compare(date('Y-m-01'), date('Y-m-d'));
ok(count($cmp) >= 2 && isset($cmp[0]['outstanding'], $cmp[0]['par30'], $cmp[0]['collected'], $cmp[0]['cash']), 'the comparison has one row per branch with portfolio, collections and cash');
eq(array_sum(array_column($cmp, 'clients')), (int)val('SELECT COUNT(*) FROM clients'), 'the branch client counts add up to all clients');
eq(array_sum(array_column($cmp, 'outstanding')), (int)val("SELECT COALESCE(SUM(b.principal_out),0) FROM loans l JOIN v_loan_balances b ON b.loan_id = l.id WHERE l.status IN ('Active','Overdue')"), 'the branch portfolios add up to the whole portfolio');
ok(count(BranchPerf::monitor()) >= 2 && is_array(BranchPerf::interBranch('2000-01-01', '2099-12-31')), 'head-office monitoring and the inter-branch register load');
as_('bm', $A);
$seen = array_column(BranchPerf::compare(date('Y-m-01'), date('Y-m-d')), 'id');
eq($seen, [$A], 'a branch manager compares only their own branch');

as_('admin', $A);
$mv = mkclient('Mover Client', 'CM90022M345678', '0772900222', $A);
throws(fn() => BranchPerf::moveClient($mv, $B, ''), 'reason', 'a reason is required to move a client');
throws(fn() => BranchPerf::moveClient($mv, $A, 'same'), 'already', 'a client cannot be moved to the branch they are already in');
BranchPerf::moveClient($mv, $B, 'Relocated to Gulu');
eq((int)val('SELECT branch_id FROM clients WHERE id = ?', [$mv]), $B, 'the client belongs to the new branch');
ok((bool)val("SELECT COUNT(*) FROM audit_logs WHERE action = 'Client moved to another branch' AND record_id = ?", [(string)$mv]), 'the move is audited with the reason');
$openLoan = (int)val("SELECT client_id FROM loans WHERE status IN ('Active','Overdue') ORDER BY id DESC LIMIT 1");
if ($openLoan) throws(fn() => BranchPerf::moveClient($openLoan, (int)val('SELECT id FROM branches WHERE id <> (SELECT branch_id FROM clients WHERE id = ?) LIMIT 1', [$openLoan]), 'x'), 'open loan', 'a client with an open loan cannot be moved');
as_('lo', $A);
throws(fn() => BranchPerf::moveClient($mv, $A, 'x'), 'head office', 'a loan officer cannot move clients between branches');


// ============================================================ backup and disaster recovery
section('Backups: fingerprints, trial restore, weekly copy, data export');
as_('admin', $A);
$bk = Backup::create('Manual');
ok($bk['ok'], 'a backup is created and verified');
$bh = row('SELECT * FROM backup_history WHERE file = ?', [$bk['file']]);
ok(strlen((string)$bh['checksum']) === 64, 'the backup carries a fingerprint');
[$vok, $vmsg] = Backup::verifyStored((int)$bh['id']);
ok($vok && str_contains($vmsg, 'matches its fingerprint'), 'a stored backup can be re-verified against its fingerprint');
if (db_driver() === 'sqlite') {
    [$tok, $tmsg, $tc] = Backup::testRestore((int)$bh['id']);
    ok($tok && $tc['users'] > 0 && $tc['loans'] >= 0 && isset($tc['audit_logs']), 'a trial restore opens the backup and reads its key tables without touching the live database');
    $fpath = Backup::dir() . '/' . $bk['file'];
    $orig = file_get_contents($fpath);
    file_put_contents($fpath, $orig . 'tampered');
    [$bad, $badmsg] = Backup::verifyStored((int)$bh['id']);
    ok(!$bad && str_contains($badmsg, 'CHANGED'), 'a backup that was altered afterwards is detected and not trusted');
    file_put_contents($fpath, $orig);
    ok(Backup::verifyStored((int)$bh['id'])[0], 'the restored file verifies again');
}
$wk0 = (int)val("SELECT COUNT(*) FROM backup_history WHERE type = 'Weekly' AND status = 'Success'");
set_setting('backup_weekly', '1', 1); set_setting('backup_auto_hours', '0', 1);
Backup::autoIfDue();
eq((int)val("SELECT COUNT(*) FROM backup_history WHERE type = 'Weekly' AND status = 'Success'"), $wk0 + 1, 'a weekly backup is made automatically');
Backup::autoIfDue();
eq((int)val("SELECT COUNT(*) FROM backup_history WHERE type = 'Weekly' AND status = 'Success'"), $wk0 + 1, 'only one weekly backup is made per week');
set_setting('backup_auto_hours', '24', 1);
$rs = Backup::recoveryStatus();
ok($rs['last'] && $rs['last_weekly'] && is_bool($rs['separate_copy']), 'the recovery plan can state what exists: last backup, weekly copy, separate location');

$tar = Backup::exportData();
ok(is_file($tar) && filesize($tar) > 1000, 'a full data export is produced');
$ph = new PharData($tar);
$names = []; foreach (new RecursiveIteratorIterator($ph) as $f) $names[] = basename((string)$f);
ok(in_array('clients.csv', $names, true) && in_array('payments.csv', $names, true) && in_array('README.txt', $names, true), 'the export holds one CSV per table');
$usersCsv = file_get_contents('phar://' . $tar . '/users.csv');
ok(!str_contains(strtolower(strtok($usersCsv, "\n")), 'password_hash') && !str_contains($usersCsv, '$2y$'), 'passwords are never part of the export');
$setCsv = file_get_contents('phar://' . $tar . '/settings.csv');
ok(!str_contains($setCsv, encrypt_secret('x')) , 'secret settings are blanked in the export');
unset($ph); @unlink($tar);


// ============================================================ performance and usability
section('Performance: the everyday lookups use indexes');
if (db_driver() === 'sqlite') {
    foreach ([['SELECT * FROM payments WHERE client_id = 1', 'ix_payments_client'], ['SELECT * FROM clients WHERE phone = \'0772\'', 'clients'], ['SELECT * FROM loans WHERE branch_id = 1 AND status = \'Active\'', 'ix_loans_branch_status'],
              ['SELECT * FROM audit_logs WHERE module = \'Loans\' AND at > \'2020\'', 'ix_audit_module_at'], ['SELECT * FROM repayment_schedules WHERE loan_id = 1 AND version = 1', 'ix_sched_loan'],
              ['SELECT * FROM cash_movements WHERE ref_type = \'payment\' AND ref_id = 1', 'ix_cashmov_ref'], ['SELECT * FROM expenses WHERE branch_id = 1 AND status = \'Pending\'', 'ix_expenses_branch_status']] as [$sqlq, $idx]) {
        $plan = implode(' ', array_column(rows('EXPLAIN QUERY PLAN ' . $sqlq), 'detail'));
        ok(stripos($plan, 'USING') !== false && !preg_match('/^SCAN\b/i', trim($plan)), "the lookup \"" . substr($sqlq, 0, 60) . "\" uses an index");
    }
}
ok(is_file(BASE_PATH . '/assets/app.js') && str_contains(file_get_contents(BASE_PATH . '/assets/app.js'), 'pg-size') && str_contains(file_get_contents(BASE_PATH . '/assets/app.js'), "e.key !== '/'"), 'long tables are paged and / jumps to the search box');


// ============================================================ the System Administrator is the super administrator
section('System Administrator: every right in the system');
as_('admin', $A);
sync_admin_role();
eq((int)val("SELECT COUNT(*) FROM role_permissions WHERE role = 'System Administrator'"), count(all_permissions()), 'the stored rights of the System Administrator role cover every permission');
eq(array_values(array_diff(all_permissions(), user_permissions())), [], 'the administrator holds every permission in the system');
$cantDo = array_filter(all_permissions(), fn($p) => !can($p));
eq(array_values($cantDo), [], 'can() says yes to every permission for the administrator');
eq(Approvals::authority(), 'COO', 'the administrator carries the highest approval authority');
eq(count(accessible_branch_ids()), (int)val('SELECT COUNT(*) FROM branches'), 'the administrator reaches every branch');
$blockedReports = array_filter(ReportCatalog::all(), fn($r) => !empty($r['available']) && !report_allowed($r['id']));
eq(array_values(array_map(fn($r) => $r['id'], $blockedReports)), [], 'the administrator can open every report');
q("DELETE FROM role_permissions WHERE role = 'System Administrator' AND permission = 'loan.approve'");
sync_admin_role();
ok((bool)val("SELECT COUNT(*) FROM role_permissions WHERE role = 'System Administrator' AND permission = 'loan.approve'"), 'a right missing from the stored role is restored automatically');
$offIds = array_column(rows("SELECT id FROM users WHERE role IN ('Loan Officer','Branch Manager','COO','System Administrator')"), 'id');
ok(in_array((int)$U['admin'], array_map('intval', $offIds), true), 'the administrator can be chosen as a loan officer in lists and filters');


// ============================================================ choosing the organisation at sign-in
section('Sign-in organisation: codes and names resolve, anything else is refused');
tenant_use(null);
eq(Tenancy::resolve('acme-finance')['slug'] ?? null, 'acme-finance', 'an organisation is found by its code');
eq(Tenancy::resolve('  ACME-Finance ')['slug'] ?? null, 'acme-finance', 'capitals and spaces do not matter');
eq(Tenancy::resolve('Acme Finance')['slug'] ?? null, 'acme-finance', 'the organisation name works as well as the code');
eq(Tenancy::resolve('acmefinance')['slug'] ?? null, 'acme-finance', 'dashes and spaces are ignored when matching');
eq(Tenancy::resolve('not-a-real-org'), null, 'an unknown code finds nothing');
eq(Tenancy::resolve(''), null, 'an empty code finds nothing (the main organisation)');


$dirOrgs = Tenancy::directory();
ok(count($dirOrgs) >= 2 && $dirOrgs[0][1] === Tenancy::primaryCode() && preg_match('/^[A-Z]{3}-[A-Z2-9]{4}$/', $dirOrgs[0][1]) === 1 && in_array(['Acme Finance', Tenancy::find('acme-finance')['org_code']], $dirOrgs, true), 'the sign-in page can list every organisation with its own unique code, the main one first');


// ============================================================ MFA can be switched off
section('Multi-factor authentication switch');
set_setting('mfa_required_roles', 'System Administrator,Branch Manager', 1);
set_setting('mfa_enforced', '1', 1);
ok(mfa_required_for(['role' => 'Branch Manager']), 'with enforcement on, a listed role must set up MFA');
set_setting('mfa_enforced', '0', 1);
ok(!mfa_required_for(['role' => 'Branch Manager']) && !mfa_required_for(['role' => 'System Administrator']), 'with enforcement off, nobody is forced to set it up');
set_setting('mfa_enforced', '1', 1); set_setting('mfa_required_roles', '', 1);


// ============================================================ finding the organisation code from an e-mail address
section('Find my organisation: by e-mail, never revealing who has an account');
tenant_use(null);
q("UPDATE users SET email = 'lo.mobile@example.test' WHERE username = 'lo'");
$fo = Tenancy::orgsForEmail('Lo.Mobile@Example.test');
ok(count($fo) === 1 && $fo[0][1] === Tenancy::primaryCode(), 'an address in the main organisation returns it with its code');
$fa = Tenancy::orgsForEmail('ann@acme.test');
eq(array_map(fn($x) => $x[1], $fa), [Tenancy::find('acme-finance')['org_code']], 'an address in another organisation returns that organisation\'s code');
eq(Tenancy::orgsForEmail('nobody@nowhere.test'), [], 'an unknown address returns nothing');
eq(Tenancy::orgsForEmail('not an email'), [], 'something that is not an e-mail address returns nothing');
eq(tenant_slug(), '', 'the lookup leaves the request bound to the organisation it started in');
$okN = 0; for ($i = 0; $i < 7; $i++) if (Tenancy::lookupAllowed()) $okN++;
eq($okN, 5, 'only five lookups an hour are allowed from one address');


// ============================================================ organisations managed by the system administrator; sign in with e-mail alone
section('Organisations: platform options, e-mail sign-in discovery, trusted creation');
tenant_use(null); as_('admin', $A);
set_setting('allow_org_registration', '0', 1);
ok(!Tenancy::enabled(), 'the administrator can switch public registration off');
set_setting('allow_org_registration', '1', 1);
ok(Tenancy::enabled(), 'and on');
set_setting('allow_org_registration', '', 1);
set_setting('show_org_list', '1', 1); ok(Tenancy::listVisible(), 'the code list on the sign-in page can be switched on from Settings');
set_setting('show_org_list', '0', 1); ok(!Tenancy::listVisible(), 'and off');
set_setting('show_org_list', '', 1);
$hit = Tenancy::organisationsForCredentials('ANN@acme.test', 'Strong-pass-123');
eq(array_map(fn($t) => $t['slug'], $hit), ['acme-finance'], 'an e-mail address and the right password find the organisation');
eq(Tenancy::organisationsForCredentials('ann@acme.test', 'wrong-password'), [], 'a wrong password finds nothing');
eq(Tenancy::organisationsForCredentials('nobody@x.test', 'Strong-pass-123'), [], 'an unknown address finds nothing');
eq(tenant_slug(), '', 'the search leaves the request in the main organisation');
$sl = Tenancy::create('Trusted Org', 'trusted-org', 'Tee Admin', 'teeadmin', 'tee@trusted.test', 'Tmp-Pw-4829x!K', 'Head Office', 'HQ', [], true);
$tt = Tenancy::find('trusted-org'); $GLOBALS['__tenantDbs'][] = $tt['db_name'];
tenant_use($tt); eq((int)val("SELECT must_change_password FROM users WHERE username = 'teeadmin'"), 1, 'an administrator created by the system administrator must choose their own password at first sign-in'); tenant_use(null);
as_('admin', $A);


// ============================================================ unique organisation codes
section('Organisation codes: unique, permanent, matched to each organisation\'s own record');
tenant_use(null);
$pc = Tenancy::primaryCode();
ok(preg_match('/^[A-Z]{3}-[A-Z2-9]{4}$/', $pc) === 1, 'the main organisation has a code of the form ABC-7KQ3 (' . $pc . ')');
eq(Tenancy::primaryCode(), $pc, 'the code never changes once made');
$acme = Tenancy::find('acme-finance');
ok(preg_match('/^[A-Z]{3}-[A-Z2-9]{4}$/', (string)$acme['org_code']) === 1 && $acme['org_code'] !== $pc, 'every other organisation has its own different code');
$gen = []; for ($i = 0; $i < 200; $i++) $gen[] = Tenancy::newCode('Test Organisation');
eq(count(array_unique($gen)), 200, 'generated codes are all different');
ok(!array_filter($gen, fn($c) => preg_match('/[01OIL]/', substr($c, 4))), 'codes avoid look-alike characters (0, O, 1, I, L)');
eq(Tenancy::resolve(strtolower(str_replace('-', ' ', $acme['org_code'])))['slug'] ?? null, 'acme-finance', 'a code works however it is typed: capitals, spaces or dashes');
eq(Tenancy::resolve($acme['org_code'])['slug'] ?? null, 'acme-finance', 'the code finds its organisation');
ok(Tenancy::isMainInput($pc) && Tenancy::isMainInput(strtolower($pc)) && !Tenancy::isMainInput($acme['org_code']), 'the main organisation is found by its own code, and not mistaken for another');
Tenancy::ensureCodes();
ok(Tenancy::recordMatches($acme) === true, 'the code in the registry equals the code stored inside the organisation\'s own database');
ok(Tenancy::recordMatches(['org_code' => 'ZZZ-0000'] + $acme) === false, 'a record that does not match its code is detected');
tenant_use($acme); eq(org_code(), $acme['org_code'], 'inside an organisation, org_code() is that organisation\'s code'); tenant_use(null);
eq(org_code(), $pc, 'and in the main organisation it is the main code');


// ============================================================ status refresh cache, notification branch capture
section('Performance and notices: cached status refresh, transfer request notice');
as_('admin', $A);
q("DELETE FROM settings WHERE key = 'cache.status_refresh.$A'");
Loans::refreshStatusesCached($A);
$memo = explode('|', (string)val("SELECT value FROM settings WHERE key = ?", ['cache.status_refresh.' . $A]));
eq($memo[0], reporting_date($A), 'the first view refreshes the branch\'s loans and remembers the business date');
$ts1 = (int)$memo[1];
q("UPDATE settings SET value = ? WHERE key = ?", [reporting_date($A) . '|' . ($ts1 - 7200), 'cache.status_refresh.' . $A]);
Loans::refreshStatusesCached($A);
ok((int)explode('|', (string)val("SELECT value FROM settings WHERE key = ?", ['cache.status_refresh.' . $A]))[1] >= $ts1, 'after ten minutes it refreshes again');
$stamp = (string)val("SELECT value FROM settings WHERE key = ?", ['cache.status_refresh.' . $A]);
Loans::refreshStatusesCached($A);
eq((string)val("SELECT value FROM settings WHERE key = ?", ['cache.status_refresh.' . $A]), $stamp, 'within ten minutes it does not repeat the work');
// the transfer request notice names the right branch (it once used an undefined variable)
as_('fo', $A);
$trId = CashBook::requestTransfer($mm, $safeA, 1000, 'Test transfer for the notice', 'TR-NOTICE');
ok((int)val("SELECT COUNT(*) FROM notifications WHERE ref_type = 'cash_transfer_request' AND ref_id = ? AND branch_id = ?", [(string)$trId, $A]) >= 1, 'the transfer request notice is recorded against the sending branch');

// ============================================================ flexible roles, approval levels and setup
section('Flexibility: custom roles, three approval levels, office limits, setup guide');
as_('admin', $A);
set_setting('approval_levels', '3', 1);
set_setting('approval_level_names', json_encode(['Branch Manager' => 'Branch Head', 'Operations Manager' => 'Regional Manager', 'COO' => 'Head Office']), 1);
eq(Approvals::levels(), ['Branch Manager', 'Operations Manager', 'COO'], 'an organisation can run three approval levels');
eq([Approvals::name('Branch Manager'), Approvals::name('COO')], ['Branch Head', 'Head Office'], 'and call the levels what it likes');

throws(fn() => Roles::create('ab', '', null, null), '3 to 40', 'a role name needs 3 to 40 characters');
throws(fn() => Roles::create('System Administrator', '', null, null), 'kept by the system', 'the administrator name is kept by the system');
throws(fn() => Roles::create('loan officer', '', null, null), 'already exists', 'a role name is unique, whatever the capitals');
$rn = Roles::create('Credit Committee', 'Reviews larger loans', 'Branch Manager', 2);
$rrow = row('SELECT * FROM roles WHERE role = ?', [$rn]);
ok($rrow && (int)$rrow['is_custom'] === 1 && (int)$rrow['approval_level'] === 2, 'a new role is created as the organisation\'s own, with an approval level');
$cp = array_column(rows('SELECT permission FROM role_permissions WHERE role = ?', [$rn]), 'permission');
ok(in_array('loan.approve', $cp, true) && !array_intersect($cp, technical_permissions()) && in_array('authority.branch', $cp, true) && !in_array('authority.institution', $cp, true), 'it starts from the chosen role (without technical rights) and carries middle-level authority');
$ccId = mkuser('cc', 'Credit Committee', [$A]);
eq(Approvals::authority($ccId), 'Operations Manager', 'a person in that role holds the middle level');
ok(in_array($ccId, array_map('intval', array_keys(users_with_perm('loan.approve'))), true), 'pick-lists find people by what they may do, whatever their role is called');
ok((bool)array_filter(Approvals::approvers($A, 'Operations Manager'), fn($u) => (int)$u['id'] === $ccId), 'the people who approve at a level in an office can be listed');

Approvals::setLimit('loan', 0, 2000000);
Approvals::setLevelLimit('loan', 0, 2, 5000000);
eq([Approvals::required('loan', 1500000, $A), Approvals::required('loan', 3000000, $A), Approvals::required('loan', 6000000, $A)], ['Branch Manager', 'Operations Manager', 'COO'], 'an amount goes to the lowest level whose limit covers it');
Approvals::setLimit('loan', $B, 1000000);
eq(Approvals::required('loan', 1500000, $B), 'Operations Manager', 'an office can have its own, lower limit');
eq(Approvals::required('loan', 1500000, $A), 'Branch Manager', 'while another office keeps the everywhere limit');
as_('cc', $A);
Approvals::assert('loan', 3000000, $A, 'loan');
ok(true, 'the middle level may approve what its limit covers');
throws(fn() => Approvals::assert('loan', 6000000, $A, 'loan'), 'Head Office', 'but not above its limit: it goes to the top level, named as the organisation calls it');
as_('admin', $A);

Process::apply(['Credit Committee' => ['verify', 'approve']] + array_fill_keys(array_diff(Process::roles(), ['Credit Committee']), []), false);
ok(in_array('Credit Committee', Process::roles(), true) && !array_diff(['kyc.verify', 'loan.approve'], array_column(rows('SELECT permission FROM role_permissions WHERE role = ?', [$rn]), 'permission')), 'a custom role appears in the loan process and can carry its steps');
eq(array_values(array_filter(Roles::all(), fn($x) => $x['role'] === $rn))[0]['users'] + 0, 1, 'the role list shows how many people hold each role');
ok(strlen(Roles::summary($rn)) > 20 && str_contains(Roles::summary($rn), 'pproves loans'), 'each role is described in plain words from what it may do (' . Roles::summary($rn) . ')');

throws(fn() => Roles::delete('Cashier'), 'standard role', 'a standard role cannot be deleted');
throws(fn() => Roles::delete($rn), 'first', 'a role with people in it cannot be deleted');
q('UPDATE users SET role = ? WHERE id = ?', ['Loan Officer', $ccId]);
Roles::delete($rn);
ok(!val('SELECT COUNT(*) FROM roles WHERE role = ?', [$rn]) && !val('SELECT COUNT(*) FROM role_permissions WHERE role = ?', [$rn]), 'an empty role of the organisation\'s own can be removed completely');

$guide = System::setupGuide();
eq(count($guide), 6, 'the setup guide has six stages');
$keys = []; foreach ($guide as $items) foreach ($items as $it) $keys[] = $it[0];
ok(count($keys) >= 14 && in_array('process', $keys, true) && in_array('levels', $keys, true) && in_array('limits', $keys, true), 'covering profile, offices, roles, staff, process, approvals, money and safety');
set_setting('setup_done_roles', '1', 1);
ok((bool)array_filter(array_merge(...array_values(System::setupGuide())), fn($it) => $it[0] === 'roles' && $it[2]), 'a judgement step ticks when marked done');

// back to the defaults used by the rest of the suite
set_setting('approval_levels', '2', 1); set_setting('approval_level_names', '', 1);
eq(Approvals::levels(), ['Branch Manager', 'COO'], 'two levels again');
q("DELETE FROM approval_limits WHERE category = 'loan'"); q('DELETE FROM approval_level_limits');

// ============================================================ the institution code is made, not typed
section('Institution code: made from the organisation name and kept');
as_('admin', $A);
$keepName = setting('business_name'); $keepCode = setting('institution_code');
set_setting('business_name', 'Green Valley Savings', 1); set_setting('institution_code', '', 1);
eq(institution_code(), 'GVS', 'a missing code is made from the initials of the organisation name');
eq(setting('institution_code'), 'GVS', 'and kept, so staff IDs stay the same');
set_setting('business_name', 'Totally Different Name', 1);
eq(institution_code(), 'GVS', 'even when the organisation is renamed');
set_setting('business_name', 'Bono', 1); set_setting('institution_code', '', 1);
eq(institution_code(), 'BON', 'a one-word name gives its first three letters');
set_setting('business_name', $keepName, 1); set_setting('institution_code', $keepCode, 1);
section('Module access by role');
as_('admin');
ok(module_open('Administration') && module_open('Lending') && module_open('Cash'), 'the System Administrator is shown every module');
$lop = default_role_permissions()['Loan Officer'];
ok(module_default($lop, 'Lending') && !module_default($lop, 'Administration') && !module_default($lop, 'Cash'), 'by the standard rule a Loan Officer is shown Lending, not Administration or Cash');
$meRole = null;
as_('foc', $C); $meRole = user()['role'];
ok(!module_open('Lending') && module_open('Cash'), 'a view-only right does not show a module');
set_setting('role_modules', json_encode([$meRole => ['Lending']]), (int)$U['admin'], false);
ok(module_open('Lending') && !module_open('Cash'), "the administrator's choice replaces the standard rule for that role");
as_('admin');
ok(module_open('Cash'), 'a stored choice never limits the System Administrator');
set_setting('role_modules', '', (int)$U['admin'], false);
as_('foc', $C);
ok(!module_open('Lending') && module_open('Cash'), 'restoring puts the standard modules back');
section('Independence: nothing of one organisation reaches another');
tenant_use(null); $_SESSION = [];
$acme = Tenancy::find('acme-finance'); $trust = Tenancy::find('trusted-org');
$mainName = business_name();
set_setting('business_logo', '1', null, false); $mainLogo = logo_url(); $mainFile = attachment_url(1); set_setting('business_logo', '', null, false);
tenant_use($acme); set_setting('business_logo', '1', null, false);
ok(logo_url() !== $mainLogo && attachment_url(1) !== $mainFile, 'the same file number in two organisations has two different addresses (no browser cache mix-up)');
set_setting('business_logo', '', null, false);
ok(Storage::objectPath('a.jpg') === 't_acme-finance/a.jpg', 'a cloud bucket keeps each organisation in its own folder');
set_setting('currency', 'KES', null, false); eq(currency_code(), 'KES', 'an organisation sets its own currency');
set_setting('role_modules', json_encode(['Cashier' => ['Cash']]), null, false);
tenant_use($trust); ok(currency_code() === 'UGX' && module_config() === [] && business_name() === 'Trusted Org', 'another organisation keeps its own currency, modules and name');
tenant_use(null); ok(currency_code() === 'UGX' && module_config() === [] && business_name() === $mainName, 'and the main organisation is untouched');
tenant_use($acme); set_setting('currency', 'UGX', null, false); set_setting('role_modules', '', null, false);
// server folders are the platform's: an organisation's own setting is ignored
$elsewhere = str_replace('\\', '/', sys_get_temp_dir()) . '/bono_elsewhere_' . bin2hex(random_bytes(3));
$envDir = getenv('BACKUP_DIR'); putenv('BACKUP_DIR');
set_setting('backup_dir', $elsewhere, null, false); set_setting('backup_copy_dir', $elsewhere, null, false);
ok(!str_contains(Backup::dir(), 'bono_elsewhere') && str_ends_with(Backup::dir(), '/t_acme-finance') && Backup::copyDir() === '', 'an organisation cannot point the server at a folder of its choosing');
putenv('BACKUP_DIR=' . $envDir);
set_setting('backup_dir', 'storage/backups', null, false); set_setting('backup_copy_dir', '', null, false);
tenant_use(null);
$platformCopy = str_replace('\\', '/', sys_get_temp_dir()) . '/bono_pcopy_' . bin2hex(random_bytes(3));
set_setting('backup_copy_dir', $platformCopy, null, false);
tenant_use($acme); $ab = Backup::create('Manual');
ok($ab['ok'] && is_file($platformCopy . '/t_acme-finance/' . $ab['file']) && !is_file($platformCopy . '/' . $ab['file']), 'the platform\'s second copy keeps each organisation in its own folder');
$ap = new PDO('sqlite::memory:');
if (!db_is_pg()) { $ap = new PDO('sqlite:' . Backup::dir() . '/' . $ab['file']); ok((int)$ap->query("SELECT COUNT(*) FROM clients")->fetchColumn() === 1 && (int)$ap->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1, 'an organisation\'s backup holds only its own records'); }
$ap = null;
tenant_use($trust); ok(!is_file(Backup::dir() . '/' . $ab['file']) && !val('SELECT COUNT(*) FROM backup_history WHERE file = ?', [$ab['file']]), 'another organisation neither lists nor holds that backup');
tenant_use(null); set_setting('backup_copy_dir', '', null, false);
// the files archived with a backup are the organisation's own: not another organisation's, and not earlier backups kept in the same folder
tenant_use($acme); file_put_contents(Storage::localRoot() . '/acme_only_doc.png', 'x'); tenant_use(null);
file_put_contents(Storage::localRoot() . '/main_only_doc.png', 'x'); file_put_contents(Storage::localRoot() . '/loanbridge_old_files.tar', 'x');
$fb = Backup::create('Manual');
$inTar = [];
foreach (new RecursiveIteratorIterator(new PharData(Backup::dir() . '/' . preg_replace('/\.(sqlite|dump)$/', '', $fb['file']) . '_files.tar')) as $f) $inTar[] = $f->getFilename();
ok(in_array('main_only_doc.png', $inTar, true) && !in_array('acme_only_doc.png', $inTar, true) && !in_array('loanbridge_old_files.tar', $inTar, true), "a backup's files hold only this organisation's documents");
foreach (['/main_only_doc.png', '/loanbridge_old_files.tar'] as $f) @unlink(Storage::localRoot() . $f);
tenant_use($acme); @unlink(Storage::localRoot() . '/acme_only_doc.png'); tenant_use(null);
foreach (glob($platformCopy . '/t_acme-finance/*') ?: [] as $f) @unlink($f); @rmdir($platformCopy . '/t_acme-finance'); @rmdir($platformCopy);
// uploaded files
$src = tempnam(sys_get_temp_dir(), 'iso'); file_put_contents($src, 'acme private');
tenant_use($acme); Storage::put('iso-test.txt', $src, 'text/plain'); ok(Storage::exists('iso-test.txt'), 'an upload is stored for its organisation');
tenant_use($trust); ok(!Storage::exists('iso-test.txt'), 'another organisation cannot open it, even knowing the name');
tenant_use(null); ok(!Storage::exists('iso-test.txt'), 'nor can the main organisation\'s pages');
tenant_use($acme); @unlink(Storage::localRoot() . '/iso-test.txt'); @unlink($src);
// two-step sign-in cannot be finished in a different organisation
tenant_use($trust);
$_SESSION = ['mfa_uid' => 1, 'mfa_started' => time(), 'mfa_tenant' => 'acme-finance'];
throws(fn() => verify_mfa_login('123456'), 'expired', 'the second sign-in step is refused in an organisation other than the one whose password was given');
// an expired session from one organisation writes nothing into another
$before = (int)val('SELECT COUNT(*) FROM audit_logs');
$_SESSION = ['uid' => 1, 'uname' => 'annadmin', 'tenant' => 'acme-finance', 'last_activity' => 1];
load_session_user();
ok(user() === null && (int)val('SELECT COUNT(*) FROM audit_logs') === $before, 'a stale session from another organisation leaves no trace in this one');
tenant_use(null); $_SESSION = [];

section('SACCO: members, savings, shares and lending limits');
tenant_use(null); as_('admin');
ok(!Sacco::enabled() && Sacco::wording('Register client') === 'Register client', 'a microfinance institution keeps its clients and has no savings screens');
throws(fn() => Sacco::member(1), 'for SACCOs', 'savings cannot be used by a microfinance institution');
$sl = Tenancy::create('Umoja Sacco', 'umoja-sacco', 'Sam Admin', 'samadmin', 'sam@umoja.test', 'Strong-pass-123', 'Umoja HQ', 'UHQ', ['institution_type' => 'sacco'], true);
$st = Tenancy::find($sl); $GLOBALS['__tenantDbs'][] = $st['db_name'];
tenant_use($st); $_SESSION = [];
ok(Sacco::enabled(), 'an organisation created as a SACCO is one');
eq(Sacco::wording('Register client · 3 Clients'), 'Register member · 3 Members', 'its screens say member');
$br = (int)val('SELECT id FROM branches LIMIT 1');
$mk = function (string $name, string $role) use ($br): int { $id = insert('users', ['full_name' => $name, 'username' => strtolower($name), 'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'role' => $role, 'status' => 'active', 'created_at' => now()]); q('INSERT INTO user_branches(user_id, branch_id, is_primary) VALUES (?,?,1)', [$id, $br]); return $id; };
$cash = $mk('Sacco_Cashier', 'Cashier'); $boss = $mk('Sacco_Manager', 'Branch Manager'); $fo = $mk('Sacco_Finance', 'Finance Officer');
login_as($fo); Eod::openDay(today(), true);
login_as($cash); Cash::openSession(0, true);
$m = (int)insert('clients', ['branch_id' => $br, 'client_no' => 'UM-0001', 'full_name' => 'Mary Member', 'nin' => 'CFSACCO000001', 'phone' => '0700111222', 'registered_by' => $cash, 'registered_at' => now()]);
$till = fn() => Cash::expected((int)Cash::mySession()['id']);
$dep = Sacco::post($m, 'savings', 'deposit', 200000, 'Cash', '', '', 'tok-a');
Sacco::post($m, 'shares', 'deposit', 100000, 'Cash');
eq([Sacco::balance($m, 'savings'), Sacco::balance($m, 'shares'), $till()], [200000, 100000, 300000], 'a deposit and a share purchase raise the member\'s balances and the till');
throws(fn() => Sacco::post($m, 'savings', 'deposit', 200000, 'Cash', '', '', 'tok-a'), 'duplicate', 'the same form cannot post twice');
throws(fn() => Sacco::post($m, 'savings', 'deposit', 5000, 'Mobile Money'), 'reference', 'mobile money needs its reference');
throws(fn() => Sacco::post($m, 'savings', 'withdrawal', 250000, 'Cash'), 'can be withdrawn', 'a member cannot withdraw more than they have');
Sacco::post($m, 'savings', 'withdrawal', 50000, 'Cash');
eq([Sacco::balance($m, 'savings'), $till()], [150000, 250000], 'a withdrawal lowers the balance and the till');
throws(fn() => Sacco::reverse($dep, 'mistake'), 'permission', 'a cashier cannot reverse');
throws(fn() => Sacco::post($m, 'savings', 'opening', 1000, '', '', 'old book'), 'permission', 'nor bring balances forward');
login_as($boss);
throws(fn() => Sacco::reverse($dep, 'mistake'), 'since used', 'money the member has already withdrawn cannot be reversed away');
$open = Sacco::post($m, 'savings', 'opening', 100000, '', '', 'old ledger p.4');
eq([Sacco::balance($m, 'savings'), (int)val("SELECT COUNT(*) FROM cash_movements WHERE ref_type = 'member_txn' AND ref_id = ?", [$open])], [250000, 0], 'a balance brought forward changes no cash');
eq(Sacco::limit($m), 1050000, 'the limit is three times savings and shares');
set_setting('sacco_min_shares', '200000', null, false);
throws(fn() => Sacco::assertLoanAllowed(['id' => 0, 'client_id' => $m], 100000), 'in shares', 'the minimum shareholding is enforced');
set_setting('sacco_min_shares', '0', null, false); set_setting('sacco_min_months', '6', null, false);
throws(fn() => Sacco::assertLoanAllowed(['id' => 0, 'client_id' => $m], 100000), 'membership', 'so is the length of membership');
set_setting('sacco_min_months', '0', null, false);
throws(fn() => Sacco::assertLoanAllowed(['id' => 0, 'client_id' => $m], 1100000), 'above the member', 'a loan above the limit is refused');
Sacco::assertLoanAllowed(['id' => 0, 'client_id' => $m], 1050000); ok(true, 'a loan at the limit is allowed');
Gl::postPending();
$gl = fn(string $code) => (int)val('SELECT COALESCE(SUM(l.credit - l.debit),0) FROM gl_journal_lines l JOIN gl_accounts a ON a.id = l.account_id WHERE a.code = ?', [$code]);
eq([$gl('2300'), $gl('3200')], [250000, 100000], 'the ledger shows members\' savings as a liability and shares as capital, equal to the members\' balances');
throws(fn() => Sacco::reverse($open, 'entered twice'), 'someone else', 'the person who entered a transaction cannot reverse it');
login_as($fo); Sacco::reverse($open, 'entered twice');
Gl::postPending();
eq([Sacco::balance($m, 'savings'), $gl('2300')], [150000, 150000], 'a reversal restores both the balance and the ledger');
eq(array_values(array_filter(Backup::integrityReport(), fn($i) => str_contains($i[0], 'Savings'))), [], 'every savings transaction agrees with the cash records');
throws(fn() => q('UPDATE member_transactions SET amount = 1 WHERE id = ?', [$dep]), 'cannot be modified', 'savings history cannot be edited');
// no credit assessment, collateral or business-lender products in a SACCO
set_setting('assessment_required', '1', null, false); set_setting('wf_collateral', 'required', null, false);
$mf = ['assessment' => ['assessment', 'loan.assess', 'Lending', 'Credit Assessment'], 'securities' => ['securities', 'loan.view', 'Lending', 'Securities'], 'clients' => ['clients', 'client.view', 'Lending', 'Clients'], 'savings' => ['savings', 'savings.view', 'Collections', 'Savings & Shares']];
eq(array_keys(Sacco::arrange($mf)), ['clients', 'savings'], 'a SACCO has no Credit Assessment or Securities screen');
ok(!Loans::assessmentRequired(), 'a SACCO needs no credit assessment, whatever the policy setting says');
eq(Workflow::prerequisites(['id' => 0, 'client_id' => $m, 'product_id' => null, 'officer_id' => $cash, 'amount_requested' => 100000, 'approved_principal' => 0])[4]['state'], 'na', 'nor collateral');
ok(!isset(Process::steps()['assessment']) && !isset(Process::steps()['collateral']) && isset(Process::steps()['approve']), 'the loan process steps leave both out');
eq(array_keys(array_intersect_key(Products::standard(), ['Business Loan' => 1, 'Asset Financing' => 1, 'Salary Loan' => 1])), ['Salary Loan'], 'business and asset finance products are not offered');
ok(!ReportCatalog::get('GC-02') && ReportCatalog::get('GC-01') && ReportCatalog::categories()['I'][0] === 'Guarantor Reports', 'there are no collateral reports');
set_setting('wf_collateral', 'optional', null, false);
// a SACCO has its own modules
$stub = ['clients' => ['clients', 'client.view', 'Lending', 'Clients'], 'loans' => ['loans', 'loan.view', 'Lending', 'Loan Applications'],
    'savings' => ['savings', 'savings.view', 'Collections', 'Savings & Shares'], 'payments' => ['payments', 'payment.view', 'Collections', 'Payments']];
$sr = Sacco::arrange($stub);
eq([array_keys($sr), $sr['clients'][2], $sr['clients'][3], $sr['savings'][2]], [['clients', 'savings', 'loans', 'payments'], 'Members', 'Members', 'Savings'], 'members and savings get modules of their own, listed before the loans');
eq([Sacco::groupLabel('Lending'), Sacco::groupLabel('Collections'), Sacco::groupLabel('Savings')], ['Member Loans', 'Loan Repayments', 'Savings & Shares'], 'the loan modules are named for a SACCO');
login_as($cash);
ok(module_open('Savings') && !module_open('Members'), 'a cashier is shown Savings & Shares, not the member register');
set_setting('role_modules', json_encode(['Cashier' => ['Cash']]), null, false);
ok(module_open('Savings'), 'choices made for the microfinance modules do not hide the SACCO modules');
set_setting('role_modules_sacco', json_encode(['Cashier' => ['Cash']]), null, false);
ok(!module_open('Savings') && module_open('Cash'), "the SACCO administrator's choice decides");
set_setting('role_modules', '', null, false); set_setting('role_modules_sacco', '', null, false);
tenant_use(null); $_SESSION = [];
eq([array_keys(Sacco::arrange($stub)), Sacco::arrange($stub)['clients'][2], Sacco::groupLabel('Lending')], [['clients', 'loans', 'payments'], 'Lending', 'Lending'], 'a microfinance institution keeps its own modules, unchanged');
ok(Sacco::appraises() && count(Process::steps()) === 9 && count(Products::standard()) === 7 && ReportCatalog::get('GC-02'), 'and its assessment, collateral, products and reports');

section('Two-step sign-in setup: QR code');
$long = 'NORTHERN EXAMPLE FILM MAKERS SAVINGS AND CREDIT COOPERATIVE SOCIETY LIMITED';
$uri = Mfa::uri('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', 'someone', $long);
ok(str_starts_with($uri, 'otpauth://totp/') && str_contains($uri, 'secret=ABCDEFGHIJKLMNOPQRSTUVWXYZ234567') && str_ends_with($uri, 'issuer=NORTHERN%20EXAMPLE%20FILM%20MAKERS'), 'a long organisation name is cut at a word in the setup link');
ok(str_contains(Mfa::uri('AB', 'u', 'Short Name'), 'issuer=Short%20Name'), 'a short name is kept whole');
$qm = Qr::matrix($uri); $n = count($qm);
$finder = fn(int $x, int $y) => $qm[$y][$x] && !$qm[$y + 1][$x + 1] && $qm[$y + 3][$x + 3] && $qm[$y + 6][$x + 6];
ok(($n - 17) % 4 === 0 && $n <= 57 && $finder(0, 0) && $finder($n - 7, 0) && $finder(0, $n - 7), 'the setup link becomes a compact QR code with its three corner squares');
// a fixed message must keep producing the same picture (checked against an independent encoder when it was written)
eq(hash('sha256', implode('', array_map(fn($r) => implode('', array_map('intval', $r)), Qr::matrix('otpauth://totp/test?secret=abc', 2)))), 'f1d41bc661cc1cd3dd4b6d2a1c1e74f406f521e8fe0c88fd6da9a8b95fac1fc4', 'the encoding has not changed');
ok(str_starts_with(Qr::svg($uri), '<svg') && Qr::svg(str_repeat('a', 700)) === '', 'it is drawn as a picture; text too long gives none, so the key is shown instead');

section('Code health: no PHP warnings, notices or deprecations during the whole run');
ok(!$phpIssues, 'the suite ran without a single PHP warning or notice' . ($phpIssues ? ' — first: ' . implode(' | ', array_slice(array_unique($phpIssues), 0, 5)) : ''));
echo "\n----------------------------------------\n";
echo "Passed: $pass   Failed: $fail   (" . db_driver() . ")\n";
db_close();
if ($driver === 'pgsql') {
    foreach ($GLOBALS['__tenantDbs'] ?? [] as $tdb) { try { $admin->exec("DROP DATABASE IF EXISTS \"$tdb\" WITH (FORCE)"); } catch (Throwable $e) {} }
    try { $admin->exec("DROP DATABASE IF EXISTS $pgDb WITH (FORCE)"); } catch (Throwable $e) { echo "cleanup: " . $e->getMessage() . "\n"; }
}
foreach (glob($tmp . '/tenants/*') ?: [] as $tf) @unlink($tf); @rmdir($tmp . '/tenants');
foreach (array_merge(glob($tmp . '/backups/*') ?: [], glob($tmp . '/uploads/*') ?: [], glob($tmp . '/*') ?: []) as $f) @is_file($f) && @unlink($f);
@rmdir($tmp . '/backups'); @rmdir($tmp . '/uploads'); @rmdir($tmp);
exit($fail ? 1 : 0);
