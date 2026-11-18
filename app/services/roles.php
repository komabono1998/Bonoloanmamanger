<?php
/**
 * Roles an organisation defines for itself: a name, what the role may do (permissions in plain language), its approval level, and which
 * steps of the loan process it carries. The seven standard roles are starting points; any role can be changed, new ones added, and
 * unused custom ones removed. Everything is audited.
 */
final class Roles
{
    /** Names the system keeps for itself. */
    private const RESERVED = ['system administrator'];

    /** Every role with how many people hold it. */
    public static function all(): array
    {
        $rows = rows('SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role = r.role AND u.status = \'active\') AS users,
                      (SELECT COUNT(*) FROM role_permissions p WHERE p.role = r.role) AS perms FROM roles r ORDER BY r.sort_order, r.role');
        return $rows;
    }

    public static function levelLabel(?int $rank): string
    {
        if (!$rank) return 'No approval authority';
        $levels = Approvals::levels();
        return Approvals::name($levels[min($rank, count($levels)) - 1]);
    }

    /** Keep the authority permissions in step with the chosen approval level (they are what the rest of the system reads for individual grants). */
    private static function syncAuthority(string $role, ?int $rank): void
    {
        q("DELETE FROM role_permissions WHERE role = ? AND permission IN ('authority.branch', 'authority.institution')", [$role]);
        if (!$rank) return;
        $top = $rank >= count(Approvals::levels());
        q('INSERT INTO role_permissions(role, permission) VALUES (?, ?) ON CONFLICT (role, permission) DO NOTHING', [$role, $top ? 'authority.institution' : 'authority.branch']);
    }

    private static function checkName(string $name): string
    {
        $name = trim(preg_replace('/\s+/', ' ', $name));
        must(mb_strlen($name) >= 3 && mb_strlen($name) <= 40, 'A role name is 3 to 40 characters.');
        must(preg_match('/^[\p{L}\p{N} &_\-\.\/]+$/u', $name) === 1, 'A role name can use letters, numbers, spaces and & _ - . /');
        must(!in_array(mb_strtolower($name), self::RESERVED, true), 'That name is kept by the system.');
        must(!val('SELECT COUNT(*) FROM roles WHERE lower(role) = lower(?)', [$name]), 'A role with that name already exists.');
        return $name;
    }

    /** Add a role, optionally starting from another role's permissions and report access. */
    public static function create(string $name, string $description, ?string $startFrom, ?int $approvalRank): string
    {
        require_perm('user.manage');
        $name = self::checkName($name);
        $maxRank = count(Approvals::levels());
        must($approvalRank === null || ($approvalRank >= 1 && $approvalRank <= $maxRank), 'Choose a valid approval level.');
        $perms = [];
        if ($startFrom !== null && $startFrom !== '') {
            must((bool)val('SELECT COUNT(*) FROM roles WHERE role = ?', [$startFrom]), 'Choose an existing role to start from.');
            $perms = array_column(rows('SELECT permission FROM role_permissions WHERE role = ?', [$startFrom]), 'permission');
            $perms = array_values(array_diff($perms, technical_permissions(), ['authority.branch', 'authority.institution']));
        }
        tx(function () use ($name, $description, $startFrom, $approvalRank, $perms) {
            q('INSERT INTO roles(role, description, sort_order, is_principal, is_custom, approval_level) VALUES (?,?,?,?,?,?)',
                [$name, clean($description) ?: null, (int)val('SELECT COALESCE(MAX(sort_order),0) + 1 FROM roles'), 0, 1, $approvalRank]);
            foreach ($perms as $p) q('INSERT INTO role_permissions(role, permission) VALUES (?, ?) ON CONFLICT (role, permission) DO NOTHING', [$name, $p]);
            if ($startFrom) foreach (rows('SELECT report_id, allowed FROM report_role_access WHERE role = ?', [$startFrom]) as $r)
                q('INSERT INTO report_role_access(role, report_id, allowed, updated_by, updated_at) VALUES (?,?,?,?,?) ON CONFLICT (role, report_id) DO NOTHING', [$name, $r['report_id'], $r['allowed'], uid(), now()]);
            self::syncAuthority($name, $approvalRank);
            audit('Role created', 'Users', 'role', $name, null, ['from' => $startFrom ?: 'blank', 'approval' => self::levelLabel($approvalRank)]);
        });
        return $name;
    }

    /** Change a role's description, approval level and permissions in one step. $perms null = leave the permissions alone. */
    public static function save(string $role, string $description, ?int $approvalRank, ?array $perms, string $reason): void
    {
        require_perm('user.manage');
        $r = row('SELECT * FROM roles WHERE role = ?', [$role]);
        must((bool)$r, 'Unknown role.');
        must($role !== 'System Administrator', 'The System Administrator role always holds every right.');
        $maxRank = count(Approvals::levels());
        must($approvalRank === null || ($approvalRank >= 1 && $approvalRank <= $maxRank), 'Choose a valid approval level.');
        if ($perms !== null) {
            $perms = array_values(array_intersect($perms, all_permissions()));
            assert_permission_boundaries($role, $perms);
        }
        tx(function () use ($role, $r, $description, $approvalRank, $perms, $reason) {
            $before = array_column(rows('SELECT permission FROM role_permissions WHERE role = ?', [$role]), 'permission');
            q('UPDATE roles SET description = ?, approval_level = ? WHERE role = ?', [clean($description) ?: null, $approvalRank, $role]);
            if ($perms !== null) {
                $perms = array_values(array_diff($perms, ['authority.branch', 'authority.institution']));   // these follow the approval level
                q('DELETE FROM role_permissions WHERE role = ?', [$role]);
                foreach ($perms as $p) q('INSERT INTO role_permissions(role, permission) VALUES (?, ?)', [$role, $p]);
            }
            self::syncAuthority($role, $approvalRank);
            $after = array_column(rows('SELECT permission FROM role_permissions WHERE role = ?', [$role]), 'permission');
            audit('Role changed', 'Users', 'role', $role, ['approval' => self::levelLabel($r['approval_level'] === null ? null : (int)$r['approval_level'])],
                ['approval' => self::levelLabel($approvalRank), 'granted' => array_values(array_diff($after, $before)), 'revoked' => array_values(array_diff($before, $after))], $reason);
        });
    }

    /** Remove a role that was added by the organisation and has nobody in it. */
    public static function delete(string $role): void
    {
        require_perm('user.manage');
        $r = row('SELECT * FROM roles WHERE role = ?', [$role]);
        must((bool)$r, 'Unknown role.');
        must((int)$r['is_custom'] === 1, 'Only roles you added can be removed. A standard role can be changed but not deleted.');
        must(!val('SELECT COUNT(*) FROM users WHERE role = ?', [$role]), 'Move the people in this role to another role first.');
        tx(function () use ($role) {
            q('DELETE FROM role_permissions WHERE role = ?', [$role]);
            q('DELETE FROM report_role_access WHERE role = ?', [$role]);
            q('DELETE FROM roles WHERE role = ?', [$role]);
            audit('Role deleted', 'Users', 'role', $role);
        });
    }

    /** What a role is for, in one plain sentence, from its permissions. */
    public static function summary(string $role): string
    {
        $p = array_column(rows('SELECT permission FROM role_permissions WHERE role = ?', [$role]), 'permission');
        if ($role === 'System Administrator') return 'Everything: configuration, people, security and all business functions.';
        $bits = [];
        $has = fn(string $perms) => (bool)array_intersect(explode('|', $perms), $p);
        if ($has('client.manage')) $bits[] = 'registers clients';
        if ($has('loan.create')) $bits[] = 'prepares loan applications';
        if ($has('loan.assess')) $bits[] = 'assesses credit';
        if ($has('loan.approve')) $bits[] = 'approves loans';
        if ($has('loan.disburse|loan.disburse.authorize')) $bits[] = 'authorises or releases loans';
        if ($has('payment.record')) $bits[] = 'records repayments';
        if ($has('till.use')) $bits[] = 'works a till';
        if ($has('till.reconcile|eod.approve|eod.manage')) $bits[] = 'reconciles and closes the day';
        if ($has('expense.create|expense.approve')) $bits[] = 'handles expenses';
        if ($has('gl.view|gl.post')) $bits[] = 'sees the ledger';
        if ($has('report.view')) $bits[] = 'reads reports';
        if ($has('user.manage|settings.manage')) $bits[] = 'administers the system';
        return $bits ? ucfirst(implode(', ', array_slice($bits, 0, 6))) . '.' : 'No permissions yet.';
    }
}
