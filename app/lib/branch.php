<?php
/**
 * Branch context and branch-level access control (SRS v3 section 7).
 * A user sees only the branches assigned to them (COO: all, via `branch.all`). Every list query is scoped with
 * branch_scope(); every single-record fetch calls assert_branch(); every posting calls assert_active_branch().
 */

function branch_row(int $id): ?array
{
    static $cache = [];
    if (!isset($cache[$id]) || isset($GLOBALS['__branch_dirty'])) { unset($GLOBALS['__branch_dirty']); $cache = []; $cache[$id] = row('SELECT * FROM branches WHERE id = ?', [$id]); }
    return $cache[$id];
}

function branch_name(?int $id): string
{
    return $id ? (branch_row($id)['name'] ?? ('#' . $id)) : '—';
}

function branches_changed(): void { $GLOBALS['__branch_dirty'] = true; unset($GLOBALS['__branch_ids'], $GLOBALS['__branch']); }

/** Branch ids the user may access. */
function accessible_branch_ids(?int $userId = null): array
{
    $userId = $userId ?? uid();
    if (!$userId) return [];
    if ($userId === uid() && isset($GLOBALS['__branch_ids'])) return $GLOBALS['__branch_ids'];
    if (in_array('branch.all', user_permissions($userId), true)) {
        $ids = array_map('intval', array_column(rows('SELECT id FROM branches ORDER BY id'), 'id'));
    } else {
        $ids = array_map('intval', array_column(rows('SELECT ub.branch_id FROM user_branches ub WHERE ub.user_id = ? ORDER BY ub.is_primary DESC, ub.branch_id', [$userId]), 'branch_id'));
    }
    if ($userId === uid()) $GLOBALS['__branch_ids'] = $ids;
    return $ids;
}

/** The branch the user is currently working in (0 = none). */
function branch_id(): int
{
    if (isset($GLOBALS['__branch'])) return $GLOBALS['__branch'];
    $ids = accessible_branch_ids();
    $want = (int)($_SESSION['branch'] ?? 0);
    if ($want && in_array($want, $ids, true)) return $GLOBALS['__branch'] = $want;
    $primary = (int)val('SELECT branch_id FROM user_branches WHERE user_id = ? AND is_primary = 1', [uid() ?? 0]);
    if ($primary && in_array($primary, $ids, true)) return $GLOBALS['__branch'] = $primary;
    // prefer an active branch
    foreach ($ids as $i) { $b = branch_row($i); if ($b && $b['status'] === 'active') return $GLOBALS['__branch'] = $i; }
    return $GLOBALS['__branch'] = (int)($ids[0] ?? 0);
}

function set_branch_context(int $id): void
{
    must(in_array($id, accessible_branch_ids(), true), 'You do not have access to that branch.');
    $GLOBALS['__branch'] = $id;
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) $_SESSION['branch'] = $id;
}

/** SQL fragment restricting $col to the branches the user may see (optionally narrowed to $only). */
function branch_scope(string $col, ?array $only = null): string
{
    $ids = accessible_branch_ids();
    if ($only !== null) $ids = array_values(array_intersect($ids, array_map('intval', $only)));
    return $ids ? "$col IN (" . implode(',', array_map('intval', $ids)) . ')' : '1=0';
}

/** Throw if the user may not see records of this branch. Prevents cross-branch reads by guessing ids. */
function assert_branch(int $branchId): void
{
    if (!in_array($branchId, accessible_branch_ids(), true)) throw new AppError('You do not have access to records of that branch.');
}

/** Postings must happen in the user's current branch (and that branch must be active). */
function assert_active_branch(int $branchId): void
{
    assert_branch($branchId);
    must($branchId === branch_id(), 'This record belongs to ' . branch_name($branchId) . '. Switch to that branch before posting transactions to it.');
    $b = branch_row($branchId);
    must($b && $b['status'] === 'active', 'This branch is inactive.');
}

/** id => name of branches the user can access (for selectors). */
function branch_options(): array
{
    $o = [];
    foreach (accessible_branch_ids() as $i) $o[$i] = branch_name($i);
    return $o;
}

/** Active branches (for assignment forms). */
function all_branch_options(bool $activeOnly = true): array
{
    $o = [];
    foreach (rows('SELECT id, name FROM branches ' . ($activeOnly ? "WHERE status = 'active' " : '') . 'ORDER BY name') as $b) $o[$b['id']] = $b['name'];
    return $o;
}

/** Branch filter chosen on a page/report (0 = all accessible) -> list of ids to scope to. */
function branch_filter_ids(int $chosen): ?array
{
    return $chosen && in_array($chosen, accessible_branch_ids(), true) ? [$chosen] : null;
}

/** Create the standard cash accounts for a new branch. */
function seed_branch_accounts(int $branchId): void
{
    foreach ([['Main Safe', 'safe'], ['Bank Account', 'bank'], ['Mobile Money', 'mobile']] as [$n, $t]) {
        q('INSERT INTO cash_accounts(branch_id, name, type) VALUES (?,?,?) ON CONFLICT (branch_id, name) DO NOTHING', [$branchId, $n, $t]);
    }
}

// ------------------------------------------------------------------ portfolio scope (record ownership)
/**
 * Loan originators WITHOUT the "portfolio.all" permission are limited to the clients they registered and the loans
 * assigned to them (on top of the branch restriction). Everyone else works at branch level.
 */
function portfolio_restricted(): bool
{
    static $c = [];
    $u = (int)(uid() ?? 0);
    $k = tenant_slug() . ':' . $u;
    if (!isset($c[$k])) $c[$k] = $u > 0 && can('loan.create') && !can('portfolio.all');
    return $c[$k];
}

function loan_scope(string $alias = 'l'): string
{
    return portfolio_restricted() ? " AND $alias.officer_id = " . (int)uid() : '';
}

function client_scope(string $alias = 'c'): string
{
    return portfolio_restricted() ? " AND ($alias.registered_by = " . (int)uid() . " OR EXISTS (SELECT 1 FROM loans px WHERE px.client_id = $alias.id AND px.officer_id = " . (int)uid() . '))' : '';
}

function assert_portfolio_loan(array $loan): void
{
    must(!portfolio_restricted() || (int)$loan['officer_id'] === (int)uid(), 'This loan is not assigned to you.');
}

function assert_portfolio_client(array $client): void
{
    must(!portfolio_restricted() || (int)($client['registered_by'] ?? 0) === (int)uid()
        || (int)val('SELECT COUNT(*) FROM loans WHERE client_id = ? AND officer_id = ?', [$client['id'], uid()]) > 0, 'This client is not in your portfolio.');
}

/** The date shown under the signed-in profile: the open business date of the user's branch (or of all branches, for the administrator). */
/** The system date as Y-m-d when it is a single date (branch user, or all branches on the same date), else null. */
function system_date_raw(): ?string
{
    try {
        $own = branch_id() ? current_bd(branch_id()) : null;
        if ($own) return $own;
        $dates = [];
        foreach (array_keys(all_branch_options(false)) as $b) { $d = current_bd((int)$b); if ($d) $dates[$d] = 1; }
        if (count($dates) === 1) return (string)array_key_first($dates);
    } catch (Throwable $e) {}
    return null;
}

function system_date_label(): string
{
    try {
        $own = branch_id() ? current_bd(branch_id()) : null;
        if ($own) return fmt_date($own);
        $dates = [];
        foreach (array_keys(all_branch_options(false)) as $b) { $d = current_bd((int)$b); if ($d) $dates[$d] = 1; }
        if (count($dates) === 1) return fmt_date((string)array_key_first($dates));
        if (count($dates) > 1) return 'varies by branch';
    } catch (Throwable $e) {}
    return 'no day open';
}
