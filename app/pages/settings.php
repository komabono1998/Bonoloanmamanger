<?php
$title = 'Settings & limits';
$a = get('a');

/** Lending / penalty / payment / EOD policy belongs to the COO. Until a COO exists the System Administrator may do the initial configuration. */
function group_allowed(string $perm): bool
{
    if (str_contains($perm, 'settings.policy') && policy_bootstrap_open()) return true;
    return can_any($perm);
}

/** tab => [label, required permission(s) 'a|b', fields key => [label, type, options|help]] */
$GROUPS = [
    'business' => ['Institution profile', 'settings.manage', [
        'business_name' => ['Institution name', 'text'], 'institution_type' => ['Type of institution', 'select', Sacco::TYPES], 'business_tagline' => ['Tagline (optional)', 'text', 'Shown under the name on documents.'],
        'institution_code' => ['Institution code (made for you)', 'static', 'Made from your organisation name and used at the start of staff IDs, for example EMG-S-0001. It stays the same even if the name changes.'], 'registration_no' => ['Registration number', 'text'], 'tax_id' => ['Tax ID (TIN)', 'text'],
        'business_address' => ['Street / address', 'text'], 'business_city' => ['Town / district', 'text'], 'business_country' => ['Country', 'text'],
        'business_phone' => ['Telephone', 'text'], 'business_phone2' => ['Alternative telephone', 'text'], 'business_email' => ['Email', 'text'], 'business_website' => ['Website', 'text'],
        'brand_color' => ['Brand colour', 'color', 'Colours the whole interface (menu, buttons, charts) and the letterhead line on documents.'],
        'currency' => ['Currency code', 'text', 'Three letters, for example UGX. Shown on every amount. Amounts are kept in whole units of this currency.'],
        'financial_year_start' => ['Financial year starts in', 'select', [1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December'], 'Drives the "This financial year" and "Last financial year" report periods.'],
        'receipt_title' => ['Receipt heading', 'text', 'Printed at the top of every receipt, for example PAYMENT RECEIPT.'], 'receipt_footer' => ['Receipt / document footer', 'text'],
        'receipt_paper' => ['Receipt paper size', 'select', ['A4' => 'A4', '80mm' => '80 mm roll']],
    ]],
    'numbering' => ['Numbering', 'settings.manage', [
        'loan_prefix' => ['Loan number prefix', 'text', 'e.g. BLM → BLM-2026-000001'], 'client_prefix' => ['Client number prefix', 'text'], 'receipt_prefix' => ['Receipt number prefix', 'text'],
        'staff_prefix' => ['Staff ID letter(s)', 'text', 'Staff IDs look like CODE-S-0001.'], 'guarantor_prefix' => ['Guarantor prefix', 'text'], 'security_prefix' => ['Security prefix', 'text'],
    ]],
    'lending' => ['Lending terms', 'settings.policy', [
        'interest_rate_pct' => ['Interest rate (% per month)', 'text', 'Applies to loans approved from now on; approved loans keep their own rate.'], 'interest_method' => ['Interest calculation', 'select', ['flat' => 'Flat (principal × rate × months)', 'reducing' => 'Reducing balance (interest on the balance still owed, equal instalments)']],
        'loan_period_months' => ['Standard loan period (months)', 'number'], 'processing_fee_pct' => ['Processing fee (% of approved principal)', 'text'], 'application_fee' => ['Application fee (UGX)', 'money'],
        'inspection_fee_min' => ['Inspection fee minimum (UGX)', 'money'], 'inspection_fee_max' => ['Inspection fee maximum (UGX)', 'money'], 'inspection_fee_default' => ['Default inspection fee (UGX)', 'money'],
        'fees_deducted' => ['Fees are deducted from principal at disbursement', 'checkbox', 'Untick if fees are normally paid separately by the client.'],
        'repayment_frequency' => ['Default repayment frequency', 'select', ['monthly' => 'Monthly', 'weekly' => 'Weekly', 'daily' => 'Daily']],
        'freq_mode' => ['Weekly / daily frequency means', 'select', ['collection_method' => 'Collection method only (single instalment at maturity)', 'installments' => 'Multiple instalments within the term']],
        'maturity_basis' => ['Maturity date counted from', 'select', ['disbursement' => 'Disbursement date', 'approval' => 'Approval date']],
        'maturity_holiday_roll' => ['Roll maturity forward to next working day', 'checkbox'], 'offer_validity_days' => ['Offer validity (working days)', 'number'],
        'assessment_required' => ['Credit assessment required before approval', 'checkbox'], 'requested_max_loan' => ['Maximum loan amount (UGX, 0 = none)', 'money'],
    ]],
    'workflow' => ['Loan workflow', 'settings.policy', [
        'wf_required_docs' => ['Documents required before an application can be submitted', 'dockinds', 'Each must be uploaded for the client and verified by an authorised user.'],
        'wf_min_guarantors' => ['Verified guarantors required (0 = guarantors not required by the product)', 'number'],
        'disb_authorization_required' => ['Disbursement needs a separate prior authorization', 'select', ['0' => 'No: the authorizing manager is chosen when the funds are released', '1' => 'Yes: a manager authorizes first, then the cashier releases the funds']],
        'account_prefix' => ['Loan account number prefix', 'text'], 'max_restructures' => ['Most times a loan may be rescheduled or restructured (0 = no limit)', 'number'],
        'refinance_allowed' => ['Refinancing a loan with a new loan', 'select', ['0' => 'Not permitted', '1' => 'Permitted (a new loan pays off the old one)']],
        'writeoff_after_days' => ['A loan may be written off after it has been overdue for (days)', 'number'], 'early_rebate_flat' => ['Early settlement of flat-rate loans', 'select', ['0' => 'Full interest is still due', '1' => 'Rebate the interest of instalments not yet due']],
        'cashier_assignment_required' => ['A cashier must be assigned before opening a till', 'select', ['0' => 'No: any cashier may open a till', '1' => 'Yes: a manager assigns the cashier to the business day first']],
        'eod_require_bank_recon' => ['End of Day needs bank and mobile-money accounts reconciled', 'select', ['0' => 'No: shown as a warning (statements often arrive later)', '1' => 'Yes: the day cannot close until they are reconciled']],
        'eod_block_pending_items' => ['End of Day with pending approvals or transfers', 'select', ['0' => 'Allowed, shown as a warning', '1' => 'Blocked until they are decided']],
        'eod_officer_verification' => ['Loan officers confirm the day\'s repayments before End of Day', 'select', ['0' => 'No', '1' => 'Yes: each officer with repayments confirms them']],
        'backdate_days_allowed' => ['Days an application may be dated before the open business date', 'number'],
        'expense_budget_control' => ['An expense that takes a category over its monthly budget', 'select', ['0' => 'Is allowed, with a warning', '1' => 'Needs approval even if it is under the usual limit']],
        'guarantor_max_active' => ['Most open loans one person may guarantee (0 = no limit)', 'number'],
        'wf_collateral' => ['Collateral / security', 'select', ['none' => 'Not taken by this product', 'optional' => 'Optional (unsecured lending allowed)', 'required' => 'Required: accepted security or an authorised exception']],
        'wf_allow_exceptions' => ['Allow an authorised exception to mandatory guarantor / collateral requirements', 'checkbox', 'The exception needs a documented reason and an approver who did not originate the application. If OFF, the requirements cannot be bypassed.'],
    ]],
    'penalty' => ['Penalties', 'settings.policy', [
        'penalty_enabled' => ['Penalties ACTIVE for newly approved loans', 'checkbox', 'Leave OFF until management confirms the rule.'], 'penalty_rate_pct' => ['Penalty rate (% per day)', 'text', 'Initial documented value: 3.5% per day — to be confirmed.'],
        'penalty_basis' => ['Rate applies to', 'select', ['outstanding_principal' => 'Outstanding principal', 'original_principal' => 'Original approved principal', 'total_outstanding' => 'Principal + interest + fees outstanding']],
        'penalty_compound' => ['Compound (include accrued penalties in the basis)', 'checkbox'], 'penalty_cap_pct' => ['Cap: max total penalty as % of principal (0 = none)', 'text'],
        'penalty_grace_days' => ['Grace days before penalties start', 'number'], 'default_after_days' => ['Classify as "defaulted" after (days overdue)', 'number'],
    ]],
    'sacco' => ['SACCO savings & lending', 'settings.policy', [
        'sacco_loan_multiplier' => ['A member may borrow up to this many times their money in the SACCO', 'text', 'For example 3. Use 0 for no limit.'],
        'sacco_loan_basis' => ['Money counted for that limit', 'select', ['savings_shares' => 'Savings and shares', 'savings' => 'Savings only']],
        'sacco_min_shares' => ['Shares a member must hold before borrowing (UGX, 0 = none)', 'money'],
        'sacco_min_months' => ['Months of membership before borrowing (0 = none)', 'number'],
        'sacco_min_balance' => ['Minimum savings balance that cannot be withdrawn (UGX)', 'money'],
        'sacco_lock_savings' => ['Hold back the savings that secure a member\'s loans', 'checkbox', 'Recommended ON: while a member owes money, they cannot withdraw the savings the loan was based on.'],
    ]],
    'payments' => ['Payments & clients', 'settings.policy', [
        'alloc_order' => ['Payment allocation priority', 'order', ['penalty,fee,interest,principal' => 'Penalty → Fees → Interest → Principal', 'fee,interest,principal,penalty' => 'Fees → Interest → Principal → Penalty',
            'interest,principal,penalty,fee' => 'Interest → Principal → Penalty → Fees', 'principal,interest,penalty,fee' => 'Principal → Interest → Penalty → Fees', 'interest,penalty,fee,principal' => 'Interest → Penalty → Fees → Principal']],
        'reversal_independent_approval' => ['Payment reversals need an independent approver', 'checkbox', 'Recommended ON: the requester can never approve their own reversal.'],
        'client_categories' => ['Client categories (comma-separated)', 'text', 'The list offered when registering a client, for example: Individual, Salaried employee, Small business / trader, Farmer. Leave blank for the standard list.'],
        'phone_duplicate_policy' => ['Duplicate phone numbers', 'select', ['warn' => 'Warn (allow shared phones after confirmation)', 'block' => 'Block', 'allow' => 'Allow silently']],
    ]],
    'eod' => ['Cash & End of Day', 'settings.policy', [
        'working_days' => ['Working days (1=Mon … 7=Sun, comma separated)', 'text', 'Institution default; each branch can override it.'], 'eod_close_time' => ['Normal closing time', 'time', 'Informational. Late items post to the open business date; the date never changes silently.'],
        'require_reconciliation' => ['Every till must be reconciled before EOD', 'checkbox'], 'expense_approval_limit' => ['Routine expense limit (UGX): above this needs approval', 'money'], 'eod_mode' => ['Who runs End of Day', 'select', ['admin' => 'One step: the System Administrator, after a backup (recommended)', 'workflow' => 'Two people: finance prepares, a manager approves']],
        'eod_pre_backup' => ['Backup BEFORE closing the business date', 'select', ['ask' => 'Offered at approval (ticked by default)', 'always' => 'Always — the day is not closed if the backup fails']],
        'eod_align_branches' => ['All branches share one system date', 'checkbox', 'ON: a branch cannot run End of Day while another branch is still on an earlier date, so every branch moves to the next day together.'],
        'collection_target_monthly' => ['Monthly collection target (UGX, 0 = none)', 'money', 'Shown as a dashed line on the Collections trend chart.'],
        'reopen_authority' => ['Reopening a closed business date is authorized by', 'select', ['branch_manager' => first_level_name(), 'coo' => top_name()]],
    ]],
    'email' => ['Email', 'settings.manage', [
        'smtp_host' => ['Mail server (SMTP host)', 'text', 'e.g. smtp.gmail.com or your provider. Leave empty to keep emails in a log file only.'], 'smtp_port' => ['Port', 'number', '587 (STARTTLS) or 465 (SSL).'],
        'smtp_security' => ['Connection security', 'select', ['tls' => 'STARTTLS (port 587)', 'ssl' => 'SSL/TLS (port 465)', 'none' => 'None (not recommended)']],
        'smtp_user' => ['SMTP username', 'text'], 'smtp_pass' => ['SMTP password', 'password', 'Stored encrypted. Leave blank to keep the current one. For Gmail use an app password.'],
        'mail_from_email' => ['Send emails from', 'text', 'Defaults to the institution email.'], 'mail_from_name' => ['Sender name', 'text', 'Defaults to the institution name.'],
    ]],
    'security' => ['Security & recovery', 'settings.manage', [
        'session_timeout_min' => ['Session timeout (minutes of inactivity)', 'number'], 'password_min_length' => ['Minimum password length', 'number'], 'password_max_age_days' => ['Passwords expire after (days, 0 = never)', 'number'],
        'password_complexity' => ['Strong passwords only', 'checkbox', 'Upper and lower case, a number and a symbol; common passwords, repeated characters and the person\'s own name are refused. Recommended ON.'], 'password_history' => ['Passwords that cannot be reused (0 = no check)', 'number'],
        'lockout_attempts' => ['Lock the account after this many failed sign-ins', 'number'], 'lockout_minutes' => ['Locked for (minutes)', 'number'],
        'temp_password_policy' => ['Temporary passwords (set by an administrator)', 'select', ['remind' => 'Everything works; remind the person to choose their own (recommended)', 'lock' => 'Lock the menu until they choose their own password']], 'temp_password_grace_days' => ['Days a temporary password may be used before the menu locks', 'number'],
        'mfa_enforced' => ['Require multi-factor authentication', 'checkbox', 'ON (recommended): the roles below must set up a second sign-in step. OFF: nobody is forced to; anyone who already turned it on keeps using it. Turn it back ON before real use.'],
        'mfa_required_roles' => ['Roles that must use multi-factor authentication', 'roles', 'System Administrator is always included.'],
        'backup_dir' => ['Backup folder', 'text', 'Relative to the app folder, or an absolute path on a separate volume. (BACKUP_DIR in the environment overrides this.)'],
        'backup_auto_hours' => ['Automatic backup if the last one is older than (hours, 0 = off)', 'number'], 'backup_keep' => ['Daily backups to keep', 'number'],
        'backup_weekly' => ['Also keep a weekly backup', 'checkbox', 'One extra backup a week, kept much longer than the daily ones. Recommended ON.'], 'backup_weekly_keep' => ['Weekly backups to keep', 'number'],
        'dr_contacts' => ['Who to call in a disaster', 'text', 'Names and phone numbers shown on the recovery plan, for example: System Administrator 0772 000000; hosting support 0700 000000.'],
        'backup_copy_dir' => ['Also copy every backup to this folder', 'text', 'A USB disk, network drive or cloud-synced folder (an absolute path). Every verified backup is copied there at once, so a copy exists away from the server.'],
        'restore_requires_authorization' => ['A restore needs COO authorization first', 'checkbox', 'Recommended ON (controlled recovery).'],
        'admin_manages_policy' => ['Administrator may also configure interest rates, fees, penalties and approval limits', 'checkbox', 'ON: the administrator configures everything here. OFF: once a COO exists, only the COO can change financial policy (strict separation of duties).'],
        'rto_hours' => ['Recovery time objective (hours) — set by the institution', 'number'], 'rpo_hours' => ['Recovery point objective (hours of acceptable data loss)', 'number'],
        'report_default_days' => ['Default report period (days)', 'number'],
    ]],
];
if (tenant()) unset($GROUPS['security'][2]['backup_dir'], $GROUPS['security'][2]['backup_copy_dir']);   // server folders are the system operator's, not an organisation's
if (!Sacco::enabled()) unset($GROUPS['sacco']);
if (!Sacco::appraises()) {   // no credit assessment or collateral in a SACCO
    foreach ($GROUPS as $gk => $g) {
        unset($GROUPS[$gk][2]['assessment_required'], $GROUPS[$gk][2]['wf_collateral']);
        if (isset($g[2]['wf_allow_exceptions'])) $GROUPS[$gk][2]['wf_allow_exceptions'][0] = 'Allow an authorised exception to the mandatory guarantor requirement';
    }
}
$tabs = [];
foreach ($GROUPS as $k => [$label, $perm]) if (group_allowed($perm)) $tabs[$k] = $label;
if (can('limits.manage') || policy_bootstrap_open()) $tabs['limits'] = 'Approval limits';
if (can_any('settings.manage|settings.policy|branch.settings')) $tabs['calendar'] = 'Business calendar';
if (can('branch.settings')) $tabs['mybranch'] = 'My branch';
must((bool)$tabs, 'You do not have permission to perform this action.');
$tab = get('tab', 'hub');
if ($tab !== 'hub' && !isset($tabs[$tab])) $tab = 'hub';

if ($a === 'save') post_action(function () use ($GROUPS, $tab) {
    $g = $GROUPS[$tab] ?? null;
    must((bool)$g, 'Unknown settings group.');
    must(group_allowed($g[1]), 'You do not have permission to perform this action.');
    tx(function () use ($g) {
        foreach ($g[2] as $key => $def) {
            $type = $def[1];
            if ($type === 'static') continue;   // shown for information, never typed
            if ($key === 'smtp_pass') {
                $pw = (string)($_POST[$key] ?? '');
                if ($pw !== '') set_setting($key, encrypt_secret($pw), uid(), false);
                continue;
            }
            if ($type === 'order') {
                $pick = [];
                foreach ([1, 2, 3, 4] as $i) $pick[] = (string)($_POST[$key . '_' . $i] ?? '');
                must(!array_diff($pick, ['penalty', 'fee', 'interest', 'principal']) && count(array_unique($pick)) === 4, 'Choose each of penalty, fees, interest and principal exactly once in the allocation order.');
                set_setting($key, implode(',', $pick), uid());
                continue;
            }
            if ($type === 'checkbox') $v = !empty($_POST[$key]) ? '1' : '0';
            elseif ($type === 'dockinds') $v = implode(',', array_values(array_intersect((array)($_POST[$key] ?? []), array_keys(Workflow::KYC_KINDS))));
            elseif ($type === 'roles') {
                $sel = array_values(array_intersect((array)($_POST[$key] ?? []), array_column(rows('SELECT role FROM roles'), 'role')));
                if (!in_array('System Administrator', $sel, true)) $sel[] = 'System Administrator';
                $v = implode(',', $sel);
            } else {
                $v = trim((string)($_POST[$key] ?? ''));
                if ($v === '' && (str_ends_with($key, '_pct') || ($type === 'number' && !in_array($key, ['rto_hours', 'rpo_hours'], true)))) $v = '0';   // an empty optional number means zero
                if ($type === 'money') $v = (string)parse_money($v, $def[0], true);
                elseif ($type === 'number') { must(ctype_digit($v) || ($v === '' && in_array($key, ['rto_hours', 'rpo_hours'], true)), $def[0] . ' must be a whole number.'); }
                elseif (str_ends_with($key, '_pct')) { must(is_numeric($v) && (float)$v >= 0 && (float)$v <= 1000, $def[0] . ' must be a percentage.'); }
                elseif ($type === 'select') { must(array_key_exists($v, $def[2]), $def[0] . ': invalid choice.'); }
                elseif (str_ends_with($key, '_prefix')) { $v = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', $v)); must($v !== '', $def[0] . ' is required.'); }
            }
            if ($key === 'inspection_fee_max') must((int)$v >= (int)(($_POST['inspection_fee_min'] ?? '') !== '' ? parse_money($_POST['inspection_fee_min'], 'x', true) : 0), 'Inspection fee maximum must be at least the minimum.');
            if ($key === 'working_days') { $v = implode(',', array_filter(array_map('trim', explode(',', $v)), fn($d) => preg_match('/^[1-7]$/', $d))); must($v !== '', 'Choose at least one working day.'); }
            if (false && $key === 'institution_code') { $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $v)); must(strlen($v) >= 2 && strlen($v) <= 6, 'Institution code must be 2-6 letters or numbers.'); }
            if ($key === 'brand_color') must(preg_match('/^#[0-9A-Fa-f]{6}$/', $v) === 1, 'Brand colour must look like #0B5C4D.');
            if ($key === 'business_email') must($v === '' || filter_var($v, FILTER_VALIDATE_EMAIL), 'Enter a valid email address.');
            if ($key === 'business_website') $v = preg_replace('~^https?://~i', '', $v);
            if ($key === 'business_name') must($v !== '', 'Institution name is required.');
            if ($key === 'session_timeout_min') must((int)$v >= 1 && (int)$v <= 480, 'Session timeout must be between 1 and 480 minutes.');
            if ($key === 'currency') { $v = strtoupper(trim($v)); must(preg_match('/^[A-Z]{3}$/', $v) === 1, 'The currency code is three letters, for example UGX.'); }
            if ($key === 'receipt_title') must($v !== '' && mb_strlen($v) <= 40, 'The receipt heading is required (up to 40 characters).');
            if ($key === 'backup_weekly_keep') must((int)$v >= 1 && (int)$v <= 104, 'Keep between 1 and 104 weekly backups.');
            if ($key === 'password_history') must((int)$v >= 0 && (int)$v <= 24, 'Password history must be between 0 and 24.');
            if ($key === 'lockout_attempts') must((int)$v >= 3 && (int)$v <= 20, 'Failed sign-ins before locking must be between 3 and 20.');
            if ($key === 'lockout_minutes') must((int)$v >= 1 && (int)$v <= 1440, 'Lock time must be between 1 and 1440 minutes.');
            if ($key === 'password_min_length') must((int)$v >= 8 && (int)$v <= 64, 'Minimum password length must be between 8 and 64.');
            set_setting($key, $v, uid());
        }
    });
    if ($tab === 'lending') set_setting('setup_lending_confirmed', '1', uid());
    return 'Settings saved. Existing approved loans keep their original terms.';
});
if ($a === 'testmail') post_action(function () {
    require_perm('settings.manage');
    $to = clean(post('to')) ?: (string)(user()['email'] ?? '');
    must($to !== '', 'Enter an address to send the test to.');
    $sent = send_mail($to, 'Test email from ' . business_name(), mail_template('Email is working', '<p>This is a test message sent from the settings page.</p>'));
    return $sent ? 'Test email sent to ' . $to . '.' : 'No mail server is configured, so the message was only written to storage/logs/mail.log.';
});
if ($a === 'limits') post_action(function () {
    must(can('limits.manage') || policy_bootstrap_open(), 'You do not have permission to perform this action.');
    tx(function () {
        foreach (Approvals::CATEGORIES as $cat => $_) {
            foreach ((array)($_POST['limit'][$cat] ?? []) as $bid => $raw) {
                $bid = (int)$bid;
                $raw = trim((string)$raw);
                $cur = val('SELECT max_amount FROM approval_limits WHERE category = ? AND branch_id = ?', [$cat, $bid]);
                $new = $raw === '' ? null : parse_money($raw, 'Limit', true);
                if (($cur === null ? null : (int)$cur) !== $new) {
                    if ($new === null) { q('DELETE FROM approval_limits WHERE category = ? AND branch_id = ?', [$cat, $bid]); audit('Approval limit cleared', 'Settings', 'approval_limit', $cat . '@' . $bid, $cur, 'not set'); }
                    else Approvals::setLimit($cat, $bid, $new);
                }
            }
        }
    });
    return 'Approval limits saved.';
});
if ($a === 'holiday') post_action(function () {
    $bid = (int)post('branch_id');
    must($bid === 0 ? can_any('settings.manage|settings.policy') : (can('branch.settings') && $bid === branch_id()) || can_any('settings.manage|settings.policy'), 'You do not have permission to perform this action.');
    if ($bid) assert_branch($bid);
    $d = must_date(post('date'), 'Date');
    $working = post('is_working') ? 1 : 0;
    q('INSERT INTO business_calendar(branch_id, date, is_working, note) VALUES (?,?,?,?) ON CONFLICT (branch_id, date) DO UPDATE SET is_working = excluded.is_working, note = excluded.note', [$bid, $d, $working, clean(post('note')) ?: null]);
    audit('Business calendar changed', 'Settings', 'calendar', $d . '@' . $bid, null, $working ? 'working day' : 'holiday', clean(post('note')));
    return ['Calendar updated.', url('settings', ['tab' => 'calendar'])];
});
if ($a === 'delholiday') post_action(function () {
    $bid = (int)post('branch_id');
    must($bid === 0 ? can_any('settings.manage|settings.policy') : (can('branch.settings') && $bid === branch_id()) || can_any('settings.manage|settings.policy'), 'You do not have permission to perform this action.');
    q('DELETE FROM business_calendar WHERE branch_id = ? AND date = ?', [$bid, post('date')]);
    audit('Business calendar entry removed', 'Settings', 'calendar', post('date') . '@' . $bid);
    return ['Entry removed.', url('settings', ['tab' => 'calendar'])];
});
if ($a === 'mybranch') post_action(function () {
    require_perm('branch.settings');
    $b = branch_row(branch_id());
    must((bool)$b, 'You are not assigned to a branch.');
    $days = implode(',', array_filter(array_map('trim', explode(',', post('working_days'))), fn($d) => preg_match('/^[1-7]$/', $d)));
    $time = post('close_time');
    must($time === '' || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1, 'Closing time must look like 18:00.');
    update('branches', ['working_days' => $days ?: null, 'close_time' => $time ?: null], 'id = :id', ['id' => $b['id']]);
    audit('Branch business-day settings changed', 'Branches', 'branch', $b['id'], ['days' => $b['working_days'], 'close' => $b['close_time']], ['days' => $days, 'close' => $time]);
    branches_changed();
    return 'Branch settings saved.';
});
if ($a === 'logo') post_action(function () {
    require_perm('settings.manage');
    $att = save_upload('logo', 'business', 1, 'logo');
    must((bool)$att, 'Choose an image to upload.');
    set_setting('business_logo', (string)$att, uid());
    return ['Logo updated.', url('settings', ['tab' => 'business'])];
});

page_head('Settings & limits', $tab !== 'hub' ? '<a class="btn" href="' . e(url('settings')) . '">‹ All settings</a>' : '', 'Changes are logged and apply to new loans only — they never rewrite the terms of loans already approved.');
if ($tab === 'hub') {
    $HUB = [
        'business' => ['building', 'Institution profile', 'Name, address, contacts, registration & tax numbers, logo and colour — printed on every receipt, report, form and statement.'],
        'numbering' => ['hash', 'IDs & numbering', 'Prefixes for client, loan, receipt, guarantor and staff IDs.'],
        'lending' => ['percent', 'Interest & fees', 'Interest rate, processing / application / inspection fees, loan period, maturity and offer rules.'],
        'penalty' => ['alert', 'Penalties', 'Overdue penalty rate, basis, grace days and cap.'],
        'payments' => ['card', 'Payments & clients', 'Payment allocation order, reversal approval, duplicate phone policy.'],
        'eod' => ['clock', 'Cash & End of Day', 'Working days, closing rules, expense limit, reopening authority.'],
        'email' => ['mail', 'Email', 'Mail server used for password reset and invitation emails; send a test message.'],
        'security' => ['lock', 'Security & recovery', 'Sessions, passwords, MFA roles, backups, RTO / RPO.'],
        'limits' => ['check', 'Approval limits', 'Levels, who holds them, and how much each may approve; anything above goes up a level.'],
        'calendar' => ['calendar', 'Business calendar', 'Holidays and special working days.'],
        'mybranch' => ['building', 'My branch', 'Working days and closing time for your branch.'],
    ];
    $unconf = Approvals::unconfigured();
    $pg = profile_gaps();
    $status = [
        'business' => $pg ? 'Missing: ' . implode(', ', $pg) : 'Complete',
        'lending' => setting('interest_rate_pct') . '% per month · processing ' . setting('processing_fee_pct') . '% · application ' . number_format(setting_int('application_fee')),
        'penalty' => setting('penalty_enabled') === '1' ? 'Active · ' . setting('penalty_rate_pct') . '% per day' : 'Off (awaiting management decision)',
        'limits' => $unconf ? count($unconf) . ' of ' . count(Approvals::CATEGORIES) . ' not configured' : 'Configured',
        'security' => 'Timeout ' . setting('session_timeout_min') . ' min',
        'numbering' => 'e.g. ' . setting('loan_prefix') . '-' . date('Y') . '-000001 · ' . institution_code() . '-' . setting('staff_prefix') . '-0001',
    ];
    if (can('settings.manage')) {
        $list = System::setupChecklist();
        $done = count(array_filter($list, fn($s) => $s[1]));
        echo '<div class="card"><div class="card-h"><h2>Set-up checklist</h2><span class="muted">' . $done . ' of ' . count($list) . ' complete</span></div><div class="steps">';
        foreach ($list as [$label, $ok, $hint, $link, $ic]) {
            echo '<a class="step' . ($ok ? ' done' : '') . '" href="' . e(url($link[0], $link[1])) . '"><span class="step-ic">' . icon($ok ? 'check' : $ic, 16) . '</span><span><b>' . e($label) . '</b><small>' . e($hint) . '</small></span></a>';
        }
        echo '</div></div>';
    }
    if (policy_bootstrap_open() && !can('settings.policy')) echo '<div class="notice info">As administrator you can configure interest rates, fees, penalties and approval limits. Every change is recorded in the audit trail. You can restrict this to the COO under Security &amp; recovery.</div>';
    echo '<div class="hub">';
    foreach ($HUB as $k => [$ic, $name, $desc]) {
        if (!isset($tabs[$k])) continue;
        echo '<a class="hub-card" href="' . e(url('settings', ['tab' => $k])) . '"><span class="hub-ic">' . icon($ic, 22) . '</span><span class="hub-body"><b>' . e($name) . '</b><small>' . e($desc) . '</small>'
            . (isset($status[$k]) ? '<em>' . e($status[$k]) . '</em>' : '') . '</span></a>';
    }
    echo '</div>';
    return;
}
tabs($tabs, $tab);

if ($tab === 'limits') {
    redirect(url('approvalrights'));   // levels, roles and limits now live on one page
    echo '<div class="notice info">Approval limits are set by the institution. <b>The system does not invent any amount.</b> A blank limit means “not configured”: nothing is escalated automatically for that category. Above the Branch Manager limit, approval goes to the COO.</div>';
    echo '<div class="card"><h2>Branch Manager limits (UGX)</h2>';
    form_open(url('settings', ['a' => 'limits', 'tab' => 'limits']), ['attrs' => 'style="display:block"']);
    echo '<div class="tbl-wrap"><table class="tbl nofilter"><thead><tr><th>Category</th><th class="r">Institution default</th>';
    foreach (all_branch_options(false) as $bid => $bn) echo '<th class="r">' . e($bn) . ' <small class="muted">(override)</small></th>';
    echo '</tr></thead><tbody>';
    foreach (Approvals::CATEGORIES as $cat => $label) {
        echo '<tr><td>' . e($label) . '</td>';
        foreach ([0] + array_keys(all_branch_options(false)) as $bid) {
            $v = val('SELECT max_amount FROM approval_limits WHERE category = ? AND branch_id = ?', [$cat, $bid]);
            echo '<td class="r"><input type="text" class="money" style="width:130px;text-align:right" name="limit[' . e($cat) . '][' . (int)$bid . ']" value="' . ($v === null ? '' : e(number_format((int)$v))) . '" placeholder="not set"></td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div><p class="muted">Loan / disbursement limits compare against the principal; expense, waiver and reversal limits against the amount; the End-of-Day variance limit against the total absolute cash variance of the day.</p>';
    echo '<div class="form-actions" style="display:flex;margin-top:.6rem">'; submit_btn('Save limits'); echo '</div>'; form_close(); echo '</div>';
    return;
}

if ($tab === 'calendar') {
    $mine = branch_id();
    $cal = rows('SELECT c.*, b.name AS branch FROM business_calendar c LEFT JOIN branches b ON b.id = c.branch_id ORDER BY c.date DESC LIMIT 150');
    $cal = array_values(array_filter($cal, fn($r) => (int)$r['branch_id'] === 0 || in_array((int)$r['branch_id'], accessible_branch_ids(), true)));
    echo '<div class="grid g2"><div class="card"><h2>Holidays & special working days</h2>';
    data_table(['date' => ['Date', 'date'], 'branch' => ['Applies to', fn($r) => e($r['branch'] ?: 'All branches')], 'is_working' => ['Type', fn($r) => $r['is_working'] ? 'working day' : 'Holiday / closed'], 'note' => 'Note',
        'x' => ['', fn($r) => '<form method="post" action="' . e(url('settings', ['a' => 'delholiday'])) . '" data-confirm="Remove this entry?">' . csrf_field() . '<input type="hidden" name="date" value="' . e($r['date']) . '"><input type="hidden" name="branch_id" value="' . (int)$r['branch_id'] . '"><button class="btn sm">Remove</button></form>']], $cal, ['class' => 'nofilter', 'empty' => 'No holidays defined.']);
    echo '</div><div class="card"><h2>Add / change a date</h2>';
    $opts = can_any('settings.manage|settings.policy') ? [0 => 'All branches (institution)'] + branch_options() : [$mine => branch_name($mine)];
    form_open(url('settings', ['a' => 'holiday']), ['attrs' => 'style="grid-template-columns:1fr"']);
    field('branch_id', 'Applies to', ['type' => 'select', 'options' => $opts]);
    field('date', 'Date', ['type' => 'date', 'required' => true]); field('note', 'Description (e.g. Independence Day)');
    field('is_working', 'This date is a WORKING day (untick for a holiday)', ['type' => 'checkbox']);
    echo '<div class="form-actions">'; submit_btn('Save date'); echo '</div>'; form_close();
    echo '<p class="muted">Used for offer expiry (working days), maturity rolling and the business-day opening check.</p></div></div>';
    return;
}

if ($tab === 'mybranch') {
    $b = branch_row(branch_id());
    echo '<div class="card"><h2>' . e($b['name'] ?? '') . ' — business-day settings</h2><p class="muted">Limited operational settings for your own branch. Financial policy is set by the COO.</p>';
    form_open(url('settings', ['a' => 'mybranch', 'tab' => 'mybranch']));
    field('working_days', 'Working days (1=Mon … 7=Sun)', ['value' => $b['working_days'] ?? '', 'help' => 'Empty = institution default (' . setting('working_days') . ').']);
    field('close_time', 'Normal closing time', ['type' => 'time', 'value' => $b['close_time'] ?? '']);
    echo '<div class="form-actions">'; submit_btn('Save'); echo '</div>'; form_close(); echo '</div>';
    return;
}

$g = $GROUPS[$tab];
echo '<div class="card"><h2>' . e($g[0]) . '</h2>';
if ($tab === 'penalty') echo '<div class="notice">The documented penalty is <b>3.5% per day</b> on outstanding principal. This is a very high rate and <b>must be confirmed by management</b> (and checked against applicable law) before activation. It is OFF by default.</div>';
if ($tab === 'security' && Backup::ageHours() === null) echo '<div class="notice bad">No verified backup exists yet.</div>';
form_open(url('settings', ['a' => 'save', 'tab' => $tab]));
foreach ($g[2] as $key => $def) {
    [$label, $type] = $def;
    $help = is_string($def[2] ?? null) ? $def[2] : '';
    if ($type === 'dockinds') {
        $cur = array_map('trim', explode(',', setting($key)));
        echo '<div class="fld span4"><label>' . e($label) . '</label><div class="perm-grid">';
        foreach (Workflow::KYC_KINDS as $k => $n) echo '<label><input type="checkbox" name="' . e($key) . '[]" value="' . e($k) . '"' . (in_array($k, $cur, true) ? ' checked' : '') . '> ' . e($n) . '</label>';
        echo '</div><small>' . e($help) . '</small></div>';
        continue;
    }
    if ($type === 'static') {
        field($key, $label, ['value' => institution_code(), 'help' => $help, 'attrs' => 'readonly tabindex="-1" style="background:var(--bg);color:var(--muted);cursor:default;font-weight:600;letter-spacing:.04em"']);
        continue;
    }
    if ($type === 'roles') {
        $cur = array_map('trim', explode(',', setting($key)));
        echo '<div class="fld span4"><label>' . e($label) . '</label><div class="perm-grid">';
        foreach (array_column(rows('SELECT role FROM roles ORDER BY sort_order'), 'role') as $r) echo '<label><input type="checkbox" name="' . e($key) . '[]" value="' . e($r) . '"' . (in_array($r, $cur, true) ? ' checked' : '') . ($r === 'System Administrator' ? ' disabled' : '') . '> ' . e($r) . '</label>';
        echo '</div><small>' . e($help) . '</small></div>';
        continue;
    }
    if ($type === 'color') {   // choose a colour from a palette or the colour picker; no codes to type
        $cur = preg_match('/^#[0-9A-Fa-f]{6}$/', setting($key)) ? strtolower(setting($key)) : '#e8631a';
        $palette = ['#e8631a' => 'Orange', '#c0283d' => 'Crimson', '#d6336c' => 'Pink', '#6d3fc0' => 'Purple', '#2563eb' => 'Blue', '#1b3a6b' => 'Navy', '#0b5c4d' => 'Teal', '#1e8e5a' => 'Green', '#d49a00' => 'Gold', '#475569' => 'Slate'];
        echo '<div class="fld span4 colour-pick"><label>' . e($label) . '</label><div class="swatches">';
        foreach ($palette as $hex => $nm) echo '<button type="button" class="swatch' . ($hex === $cur ? ' on' : '') . '" data-hex="' . $hex . '" style="background:' . $hex . '" title="' . e($nm) . '" aria-label="' . e($nm) . '"></button>';
        echo '<label class="swatch-any" title="Pick any colour"><input type="color" name="' . e($key) . '" value="' . e($cur) . '" data-colour-input> <span>Choose any colour</span></label></div>'
            . '<div class="colour-preview"><span class="cp-btn" data-cp-btn style="background:' . e($cur) . '">Sample button</span><span class="cp-bar" data-cp-bar style="background:' . e($cur) . '"></span></div><small>' . e($help) . '</small></div>';
        echo '<script>(function(){var w=document.querySelector(".colour-pick"),i=w.querySelector("[data-colour-input]");function set(h){i.value=h;w.querySelectorAll(".swatch").forEach(function(s){s.classList.toggle("on",s.getAttribute("data-hex")===h.toLowerCase())});w.querySelector("[data-cp-btn]").style.background=h;w.querySelector("[data-cp-bar]").style.background=h}w.querySelectorAll(".swatch").forEach(function(s){s.addEventListener("click",function(){set(s.getAttribute("data-hex"))})});i.addEventListener("input",function(){set(i.value)})})();</script>';
        continue;
    }
    if ($type === 'order') {
        $cur = Payments::allocationOrder();
        echo '<div class="fld span2"><label>' . e($label) . '</label><div class="order-pick">';
        foreach ([1, 2, 3, 4] as $i) {
            echo '<span><small>' . $i . (['', 'st', 'nd', 'rd', 'th'][$i]) . '</small><select name="' . e($key) . '_' . $i . '" aria-label="Priority ' . $i . '">';
            foreach (['penalty' => 'Penalties', 'fee' => 'Fees', 'interest' => 'Interest', 'principal' => 'Principal'] as $ck => $cl) echo '<option value="' . $ck . '"' . ($cur[$i - 1] === $ck ? ' selected' : '') . '>' . $cl . '</option>';
            echo '</select></span>';
        }
        echo '</div><small>The order every repayment is applied in, following the institution\'s approved lending policy. Each item is used once.</small></div>';
        continue;
    }
    $opts = ['value' => $key === 'smtp_pass' ? '' : setting($key), 'help' => $help, 'span' => in_array($key, ['business_address', 'receipt_footer', 'backup_dir', 'working_days'], true) ? 2 : 1];
    if ($type === 'select') { $opts['type'] = 'select'; $opts['options'] = $def[2]; }
    elseif ($type === 'checkbox') $opts['type'] = 'checkbox';
    elseif ($type === 'money') $opts['type'] = 'money';
    elseif ($type === 'number') { $opts['type'] = 'number'; $opts['attrs'] = 'min="0"'; }
    elseif ($type === 'time') $opts['type'] = 'time';
    elseif ($type === 'password') { $opts['type'] = 'password'; $opts['attrs'] = 'autocomplete="new-password" placeholder="' . (setting('smtp_pass') !== '' ? 'unchanged' : '') . '"'; }
    elseif ($type === 'color') { $opts['type'] = 'text'; $opts['attrs'] = 'maxlength="7" placeholder="#0B5C4D"'; }
    field($key, $label, $opts);
}
echo '<div class="form-actions">'; submit_btn('Save settings'); echo '</div>'; form_close();
if ($tab === 'email') {
    echo '<h3>Send a test email</h3>';
    form_open(url('settings', ['a' => 'testmail', 'tab' => 'email']), ['attrs' => 'style="grid-template-columns:1fr auto;align-items:end"']);
    field('to', 'Send to', ['value' => user()['email'] ?? '', 'type' => 'email']);
    echo '<div class="fld"><label>&nbsp;</label>'; submit_btn('Send test', 'default'); echo '</div>'; form_close();
    echo '<p class="muted">' . (mail_configured() ? 'Mail server configured.' : 'No mail server yet: emails are written to storage/logs/mail.log instead of being sent.') . ' Save your settings first, then test.</p>';
}
if ($tab === 'business') {
    echo '<div class="notice info">Staff sign in to this organisation with the code <b>' . e(org_code()) . '</b>, or by opening its sign-in link.</div>' . signin_link_box(signin_link(), business_name());
    echo '<h3>System date</h3><div style="display:flex;gap:.5rem;flex-wrap:wrap">';
    foreach (all_branch_options(false) as $bid => $bn) { $d = current_bd($bid); echo '<span class="chip">' . icon('building', 14) . ' ' . e($bn) . ': <b>' . ($d ? e(fmt_date($d)) : 'no day open') . '</b></span>'; }
    echo '</div><p class="muted">The system date is each branch’s open business date. It moves to the next working day when End-of-Day is closed. <a href="' . e(url('eodsys')) . '">End of Day &amp; backup ›</a></p>';
    echo '<h3>Logo</h3><div class="logo-row">';
    echo logo_url() ? '<img class="logo-prev" src="' . e(logo_url()) . '" alt="Current logo">' : '<div class="logo-prev ph">No logo yet</div>';
    echo '<div style="flex:1">';
    form_open(url('settings', ['a' => 'logo', 'tab' => 'business']), ['upload' => true]);
    field('logo', 'Upload logo (PNG or JPG; a square or wide logo works best)', ['type' => 'file', 'span' => 2, 'accept' => 'accept="image/*"']);
    echo '<div class="form-actions">'; submit_btn('Upload logo', 'default'); echo '</div>'; form_close();
    echo '</div></div>';
    echo '<h3>Preview — how it appears on documents</h3><div class="doc-prev">' . letterhead('SAMPLE DOCUMENT', 'Loan no. ' . setting('loan_prefix') . '-' . date('Y') . '-000001') . '<p class="muted" style="font-size:12px;margin:.5rem 0 0">' . e(setting('receipt_footer')) . '</p></div>';
    echo '<p class="muted">These details appear automatically on receipts, loan offers and forms, guarantor forms, schedules, statements, vouchers, End-of-Day summaries, reports (screen, print and Excel) and the sign-in page.</p>';
}
echo '</div>';
