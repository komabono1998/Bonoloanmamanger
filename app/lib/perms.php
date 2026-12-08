<?php
/**
 * Permission catalogue and default role profiles (SRS v3 section 3-4).
 * Principal roles: Loan Officer, Finance Officer, Branch Manager, COO, System Administrator.
 * "Cashier" is an optional operational profile for tellers (the spec lets a Finance Officer be granted collection rights instead).
 */

function permission_catalogue(): array
{
    return [
        'Dashboard' => ['dashboard.view' => 'View dashboard (scope follows the role)'],
        'Clients' => ['client.view' => 'View clients', 'client.manage' => 'Register / edit clients', 'client.sensitive' => 'View NIN and income details'],
        'Guarantors' => ['guarantor.manage' => 'Manage guarantors'],
        'Loans' => [
            'loan.view' => 'View loans and applications', 'loan.create' => 'Create / submit applications', 'loan.assess' => 'Record credit assessments',
            'loan.approve' => 'Approve / reject / return loans (within authority)', 'loan.disburse' => 'Execute disbursements (release funds)',
            'loan.disburse.authorize' => 'Authorize disbursements (within authority)', 'loan.close' => 'Close loans / approve waivers (within authority)',
            'loan.adjust' => 'Adjust approved terms / restructure (authorized)',
        ],
        'Payments' => [
            'payment.view' => 'View payments and receipts', 'payment.record' => 'Record payments (collections)', 'payment.reverse.request' => 'Request a payment reversal',
            'payment.reverse' => 'Approve payment reversals', 'receipt.reprint' => 'Reprint receipts', 'credit.manage' => 'Apply / refund customer credits',
        ],
        'Savings & shares (SACCO)' => ['savings.view' => 'View members\' savings and shares', 'savings.post' => 'Record deposits, withdrawals and share purchases', 'savings.reverse' => 'Reverse savings transactions and enter balances brought forward'],
        'Portfolio' => ['portfolio.all' => 'See every client and loan in the branch (without it, only own clients and assigned loans)', 'portfolio.view' => 'View loan portfolio', 'arrears.manage' => 'Record collection follow-ups', 'penalty.adjust' => 'Adjust / waive penalties (within authority)'],
        'Security' => ['security.manage' => 'Register collateral', 'security.release' => 'Release collateral'],
        'Cash' => [
            'till.use' => 'Open and use a cashier till', 'till.reconcile' => 'Reconcile cashier sessions', 'expense.view' => 'View expenses and cashbook',
            'expense.create' => 'Record expenses', 'expense.approve' => 'Approve expenses (within authority)',
        ],
        'End of Day' => [
            'eod.view' => 'View End-of-Day', 'eod.manage' => 'Open day / prepare and submit EOD', 'eod.approve' => 'Approve & lock the business day',
            'eod.run' => 'Run End of Day (one step, after a backup)', 'eod.reset' => 'Reset the End-of-Day position (reopen the last closed day after an error)', 'eod.reopen' => 'Request / authorize reopening',
        ],
        'Verification' => ['kyc.verify' => 'Verify client KYC, documents and guarantors'],
        'General ledger' => ['gl.view' => 'View chart of accounts, journals, trial balance and statements', 'gl.post' => 'Post / reverse manual journals and run ledger posting', 'gl.manage' => 'Maintain the chart of accounts'],
        'Reports & data' => ['report.view' => 'View reports', 'report.export' => 'Export reports (CSV / Excel)', 'import.run' => 'Import data', 'export.run' => 'Export sensitive records'],
        'Oversight' => [
            'authority.branch' => 'Approval authority: Branch Manager level', 'authority.institution' => 'Approval authority: COO / institution level (escalations)',
            'branch.all' => 'Access all branches', 'compliance.view' => 'Institution compliance & EOD monitoring', 'limits.manage' => 'Configure approval limits',
            'settings.policy' => 'Approve operational / financial policy settings', 'branch.settings' => 'Edit own branch business-day settings',
        ],
        'Audit' => [
            'audit.own' => 'Audit trail: own activity', 'audit.financial' => 'Audit trail: financial scope', 'audit.branch' => 'Audit trail: branch scope',
            'audit.all' => 'Audit trail: institution-wide', 'audit.technical' => 'Audit trail: technical & security scope',
        ],
        'Administration' => [
            'user.manage' => 'Manage users, branch access and permissions', 'settings.manage' => 'Organization / technical settings', 'branch.manage' => 'Configure branches',
            'backup.request' => 'Request a backup', 'backup.authorize' => 'Authorize a recovery (restore)', 'backup.manage' => 'Execute and verify backups; execute authorized restore',
            'system.health' => 'View system health', 'security.monitor' => 'Review login activity and security events',
        ],
    ];
}

function all_permissions(): array
{
    $o = [];
    foreach (permission_catalogue() as $g) foreach ($g as $k => $_) $o[] = $k;
    return $o;
}

/** Permissions that move or approve money. A System Administrator may never hold these (separation of duties). */
function financial_authority_permissions(): array
{
    return ['loan.approve', 'loan.disburse', 'loan.disburse.authorize', 'loan.close', 'loan.adjust', 'loan.create', 'loan.assess', 'payment.record', 'payment.reverse',
        'payment.reverse.request', 'credit.manage', 'savings.post', 'savings.reverse', 'penalty.adjust', 'expense.approve', 'expense.create', 'till.use', 'till.reconcile', 'eod.approve', 'eod.manage', 'eod.reopen',
        'authority.branch', 'authority.institution', 'security.release', 'gl.post', 'gl.manage'];
}

/** Technical permissions that only the System Administrator role may hold. */
function technical_permissions(): array
{
    return ['user.manage', 'settings.manage', 'branch.manage', 'backup.manage', 'system.health', 'security.monitor', 'audit.technical', 'eod.run', 'eod.reset'];
}

function role_descriptions(): array
{
    return [
        'Loan Officer' => 'Client registration, loan applications, appraisal and credit assessment, guarantor documentation, and repayment recording where authorized.',
        'Finance Officer' => 'Financial verification, cash management, reconciliation, accounting, financial reports and End-of-Day preparation.',
        'Branch Manager' => 'Branch supervision, loan approvals within the approval limit, staff monitoring, branch reports and End-of-Day authorization.',
        'COO' => 'COO / Operations Manager: institution-wide oversight, high-value approvals (above branch limits) and management reports.',
        'System Administrator' => 'System configuration, user accounts, permissions and technical management.',
        'Finance Manager' => 'Financial oversight across assigned branches: cash, collections, reconciliation, finance approvals and consolidated financial reporting.',
        'Auditor' => 'Read-only access to transactions, audit logs and financial reports across the institution; cannot change anything.',
        'Cashier' => 'Receives repayments, makes disbursement payments and manages the cash till.',
    ];
}

function principal_roles(): array
{
    return ['Loan Officer', 'Finance Officer', 'Branch Manager', 'COO', 'System Administrator'];
}

/** The System Administrator is the super administrator: every permission in the system, including any added later. Keeps the role's stored rights in step with the code. */
/** Roles that already carry approval authority through their permissions get the matching approval level (once; after that the level is the organisation's own choice). */
function backfill_role_levels(): void
{
    q("UPDATE roles SET approval_level = 1 WHERE approval_level IS NULL AND role IN (SELECT role FROM role_permissions WHERE permission = 'authority.branch')");
    q("UPDATE roles SET approval_level = 3 WHERE approval_level IS NULL AND role IN (SELECT role FROM role_permissions WHERE permission = 'authority.institution')");
}

/** What the organisation calls its top approval level (the COO by default) and its first level (the Branch Manager by default). */
function top_name(): string { return Approvals::name(Approvals::top()); }
function first_level_name(): string { return Approvals::name(Approvals::levels()[0]); }

function sync_admin_role(): void
{
    if (!(int)val("SELECT COUNT(*) FROM roles WHERE role = 'System Administrator'")) return;   // a brand-new system: the roles are created with the reference data
    $have = (int)val("SELECT COUNT(*) FROM role_permissions WHERE role = 'System Administrator'");
    if ($have === count(all_permissions())) return;
    foreach (all_permissions() as $p) q("INSERT INTO role_permissions(role, permission) VALUES ('System Administrator', ?) ON CONFLICT (role, permission) DO NOTHING", [$p]);
}

/** Active users who hold any of the permissions ('a|b'): for pick-lists (loan officers, cashiers), so a role of any name works. [id => full name]. */
function users_with_perm(string $perms): array
{
    $out = [];
    foreach (rows("SELECT id, full_name FROM users WHERE status = 'active' ORDER BY full_name") as $u) if (array_intersect(explode('|', $perms), user_permissions((int)$u['id']))) $out[$u['id']] = $u['full_name'];
    return $out;
}

function default_role_permissions(): array
{
    $d = [
        'Loan Officer' => ['dashboard.view', 'client.view', 'client.manage', 'client.sensitive', 'guarantor.manage', 'loan.view', 'loan.create', 'loan.assess', 'portfolio.view', 'portfolio.all', 'arrears.manage',
            'security.manage', 'report.view', 'report.export'],
        'Finance Officer' => ['gl.view', 'dashboard.view', 'client.view', 'loan.view', 'payment.view', 'payment.reverse.request', 'receipt.reprint', 'portfolio.view', 'expense.view', 'expense.create',
            'till.reconcile', 'eod.view', 'eod.manage', 'eod.reopen', 'report.view', 'report.export', 'audit.financial'],
        'Branch Manager' => ['kyc.verify', 'loan.disburse', 'till.use', 'dashboard.view', 'client.view', 'client.manage', 'client.sensitive', 'guarantor.manage', 'loan.view', 'loan.approve', 'loan.disburse.authorize', 'loan.close', 'payment.view',
            'payment.reverse', 'receipt.reprint', 'credit.manage', 'portfolio.view', 'arrears.manage', 'penalty.adjust', 'security.manage', 'security.release', 'expense.view', 'expense.approve',
            'till.reconcile', 'eod.view', 'eod.approve', 'eod.reopen', 'report.view', 'report.export', 'authority.branch', 'branch.settings', 'backup.request', 'audit.branch', 'import.run', 'export.run'],
        'COO' => ['kyc.verify', 'gl.view', 'dashboard.view', 'client.view', 'client.sensitive', 'loan.view', 'loan.approve', 'loan.disburse.authorize', 'loan.close', 'loan.adjust', 'payment.view', 'payment.reverse',
            'portfolio.view', 'arrears.manage', 'penalty.adjust', 'expense.view', 'expense.approve', 'till.reconcile', 'eod.view', 'eod.approve', 'eod.reopen', 'report.view', 'report.export',
            'export.run', 'authority.institution', 'branch.all', 'compliance.view', 'limits.manage', 'settings.policy', 'backup.authorize', 'audit.all'],
        'System Administrator' => ['dashboard.view', 'report.view', 'eod.run', 'user.manage', 'settings.manage', 'branch.manage', 'backup.manage', 'system.health', 'security.monitor', 'audit.technical'],
        'Finance Manager' => ['gl.view', 'gl.post', 'gl.manage', 'dashboard.view', 'client.view', 'loan.view', 'payment.view', 'payment.reverse.request', 'receipt.reprint', 'portfolio.view', 'expense.view', 'expense.approve', 'till.reconcile', 'eod.view', 'eod.manage', 'eod.reopen', 'report.view', 'report.export', 'audit.financial'],
        'Auditor' => ['gl.view', 'dashboard.view', 'client.view', 'loan.view', 'payment.view', 'portfolio.view', 'expense.view', 'eod.view', 'report.view', 'report.export', 'audit.all', 'branch.all', 'compliance.view'],
        'Cashier' => ['dashboard.view', 'report.view', 'report.export', 'client.view', 'loan.view', 'payment.view', 'payment.record', 'receipt.reprint', 'portfolio.view', 'till.use', 'expense.view', 'expense.create', 'eod.view'],
    ];
    foreach (savings_role_grants() as $role => $grant) $d[$role] = array_merge($d[$role], $grant);
    $d['System Administrator'] = all_permissions();   // the administrator holds every right
    return $d;
}

/** What each built-in role may do with members' savings and shares. */
function savings_role_grants(): array
{
    return ['Cashier' => ['savings.view', 'savings.post'], 'Branch Manager' => ['savings.view', 'savings.reverse'], 'Finance Officer' => ['savings.view', 'savings.reverse'],
        'Finance Manager' => ['savings.view', 'savings.reverse'], 'Loan Officer' => ['savings.view'], 'COO' => ['savings.view'], 'Auditor' => ['savings.view']];
}

/** Validate a proposed permission set against the mandatory security boundaries. Throws AppError. */
function assert_permission_boundaries(string $role, array $perms): void
{
    if ($role !== 'System Administrator') {
        $bad = array_values(array_intersect($perms, technical_permissions()));
        if ($bad) throw new AppError('Security boundary: technical permissions (' . implode(', ', $bad) . ') are reserved for the System Administrator role. The COO and business roles do not receive technical administrator rights.');
    }
    // Combinations such as creating AND approving a loan are allowed in small branches, but the services still
    // refuse self-approval, self-reconciliation and self-authorization at transaction time.
}

/** May the signed-in user open this report? (module permission + role grant / user grant, see ReportCatalog) */
function report_allowed(string $id): bool
{
    return isset(ReportCatalog::mine()[strtoupper($id)]);
}

/**
 * Which modules a role is shown. A module appears only for people whose role does that module's WORK (a view-only right is not enough),
 * so the super administrator, who holds every right, is the one who sees everything. This is about what is displayed: what a person
 * may actually open is still decided by the permission on each screen.
 */
const MODULE_DUTIES = [
    'Members' => 'client.manage',                 // SACCOs only
    'Savings' => 'savings.post|savings.reverse',  // SACCOs only
    'Lending' => 'client.manage|loan.create|loan.assess|loan.approve|loan.disburse|loan.disburse.authorize',
    'Collections' => 'payment.record|payment.reverse|portfolio.view|savings.post',
    'Cash' => 'till.use|till.reconcile|expense.create|expense.approve|gl.view|eod.approve',
    'Reports' => 'report.view',
    'Administration' => 'user.manage|settings.manage|branch.manage|system.health',
];

/** The standard rule for a set of permissions, before any choice by the administrator. */
function module_default(array $perms, string $group): bool
{
    return !isset(MODULE_DUTIES[$group]) || (bool)array_intersect(explode('|', MODULE_DUTIES[$group]), $perms);
}

/** A SACCO has different modules from a microfinance institution, so each kind keeps its own choices. */
function module_config_key(): string
{
    return Sacco::enabled() ? 'role_modules_sacco' : 'role_modules';
}

/** The administrator's choices (Administration > Module access): role => [modules shown]. Roles not listed follow the standard rule. */
function module_config(): array
{
    $c = json_decode(setting(module_config_key()), true);
    return is_array($c) ? $c : [];
}

function module_open(string $group): bool
{
    if (!isset(MODULE_DUTIES[$group])) return true;
    $role = (string)(user()['role'] ?? '');
    if ($role === 'System Administrator') return true;   // the super administrator always sees everything
    $cfg = module_config();
    if (isset($cfg[$role]) && is_array($cfg[$role])) return in_array($group, $cfg[$role], true);
    return can_any(MODULE_DUTIES[$group]);
}
