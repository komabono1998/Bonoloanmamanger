<?php
/** Operational health and security monitoring for the cloud deployment. */
final class System
{
    public static function migrationsPending(): int
    {
        $files = array_map('basename', glob(BASE_PATH . '/database/migrations/*.sql') ?: []);
        try { $done = array_column(rows('SELECT name FROM schema_migrations'), 'name'); } catch (Throwable $e) { return count($files); }
        return count(array_diff($files, $done));
    }

    /** Guided first-time set-up for the administrator: [label, done, hint, [page, params], icon]. */
    public static function setupChecklist(): array
    {
        $gaps = profile_gaps();
        $profileGaps = array_values(array_diff($gaps, ['logo']));
        $coo = Approvals::topCount();   // people who hold the top approval level
        $staff = (int)val("SELECT COUNT(*) FROM users WHERE status = 'active' AND role <> 'System Administrator'");
        $branches = (int)val("SELECT COUNT(*) FROM branches WHERE status = 'active'");
        $myMfa = uid() ? (int)val('SELECT mfa_enabled FROM users WHERE id = ?', [uid()]) : 0;
        $unconf = Approvals::unconfigured();
        $last = Backup::lastSuccess();
        return [
            ['Institution profile', !$profileGaps, $profileGaps ? 'Missing: ' . implode(', ', $profileGaps) : 'Name, address and contacts are set', ['settings', ['tab' => 'business']], 'building'],
            ['Logo', setting('business_logo') !== '', setting('business_logo') !== '' ? 'Shown on every document' : 'Upload it for receipts, reports and forms', ['settings', ['tab' => 'business']], 'image'],
            ['Interest rate & fees confirmed', setting('setup_lending_confirmed') === '1', setting('interest_rate_pct') . '% per month · processing ' . setting('processing_fee_pct') . '%', ['settings', ['tab' => 'lending']], 'percent'],
            ['Branches', $branches >= 1, $branches . ' active branch(es)', ['branches', []], 'building'],
            ['Staff accounts', $staff >= 1, $staff . ' staff account(s), each with a Staff ID', ['users', []], 'user-plus'],
            ['COO appointed', $coo >= 1, $coo ? 'Policy and limits now belong to the COO' : 'Create a COO account for separation of duties', ['users', []], 'key'],
            ['Approval limits', !$unconf, !$unconf ? 'All categories configured' : count($unconf) . ' categor' . (count($unconf) === 1 ? 'y' : 'ies') . ' not set', ['settings', ['tab' => 'limits']], 'check'],
            ['Your multi-factor authentication', (bool)$myMfa, $myMfa ? 'On' : 'Protect this account', ['mfa', []], 'lock'],
            ['Recovery objectives (RTO / RPO)', setting('rto_hours') !== '' && setting('rpo_hours') !== '', 'Approved by management', ['settings', ['tab' => 'security']], 'clock'],
            ['First verified backup', $last !== null, $last ? 'Last: ' . fmt_dt($last['at']) : 'Run a backup now', ['backup', []], 'database'],
        ];
    }

    /**
     * The guide an organisation follows to set itself up, in the order that works: [group => [[key, label, done, hint, [page, params], manual?]]].
     * Most steps tick themselves from what exists; the few that are a judgement ("I have reviewed the roles") are ticked by hand.
     */
    public static function setupGuide(): array
    {
        $flag = fn(string $k) => setting('setup_done_' . $k) === '1';
        $profileGaps = array_values(array_diff(profile_gaps(), ['logo']));
        $branches = (int)val("SELECT COUNT(*) FROM branches WHERE status = 'active'");
        $staff = (int)val("SELECT COUNT(*) FROM users WHERE status = 'active' AND role <> 'System Administrator'");
        $nobody = Process::stepsWithoutPeople();
        $noApprover = [];
        foreach (rows("SELECT id, name FROM branches WHERE status = 'active'") as $b) if (!array_filter(Approvals::approvers((int)$b['id']), fn($u) => $u['role'] !== 'System Administrator')) $noApprover[] = $b['name'];
        $unconf = Approvals::unconfigured();
        $products = (int)val('SELECT COUNT(*) FROM loan_products');
        $myMfa = uid() ? (int)val('SELECT mfa_enabled FROM users WHERE id = ?', [uid()]) : 0;
        $last = Backup::lastSuccess();
        $mfaOff = setting('mfa_enforced') === '0';
        return [
            '1 · Your organisation' => [
                ['profile', 'Organisation profile', !$profileGaps, $profileGaps ? 'Still missing: ' . implode(', ', $profileGaps) : 'Name, address and contacts are set', ['settings', ['tab' => 'business']], false],
                ['logo', 'Logo and colour', setting('business_logo') !== '', setting('business_logo') !== '' ? 'Shown on every receipt, report and form' : 'Upload your logo for receipts, reports and forms', ['settings', ['tab' => 'business']], false],
                ['offices', 'Offices (branches)', $branches >= 1, $branches . ' active office' . ($branches === 1 ? '' : 's') . '. Add one for every place that serves clients.', ['branches', []], false],
            ],
            '2 · People and roles' => [
                ['roles', 'Review the roles', $flag('roles'), 'Standard roles are ready to use. Change them or add your own.', ['roles', []], true],
                ['staff', 'Add your staff', $staff >= 1, $staff . ' staff account' . ($staff === 1 ? '' : 's') . '. Give each person a role and their offices.', ['users', []], false],
            ],
            '3 · How a loan moves' => [
                ['process', 'Choose who does each step', !$nobody, $nobody ? 'Nobody can do yet: ' . implode(', ', array_map('mb_strtolower', $nobody)) : 'Every step of the loan process has someone to do it', ['process', []], false],
                ['products', 'Loan products and terms', $products >= 1 || setting('setup_lending_confirmed') === '1', $products . ' loan product' . ($products === 1 ? '' : 's') . ' · interest ' . setting('interest_rate_pct') . '% a month. Fees and penalties are on the same pages.', ['products', []], false],
                ['workflow', 'Loan workflow rules', $flag('workflow'), 'What must be checked before a loan can move on (documents, guarantors, assessment).', ['settings', ['tab' => 'workflow']], true],
            ],
            '4 · Who may approve' => [
                ['levels', 'Approval levels and who holds them', !$noApprover && (int)val('SELECT COUNT(*) FROM roles WHERE approval_level IS NOT NULL') > 0, $noApprover ? 'No approver yet in: ' . implode(', ', $noApprover) : 'Every office has someone who can approve', ['approvalrights', []], false],
                ['limits', 'Approval limits', !isset($unconf['loan']) && !isset($unconf['expense']), !$unconf ? 'All amounts are set' : count($unconf) . ' of ' . count(Approvals::CATEGORIES) . ' not set (until set, the first level may approve any amount)', ['approvalrights', []], false],
            ],
            '5 · Money and the first day' => [
                ['cash', 'Opening cash and bank balances', (int)val("SELECT COUNT(*) FROM cash_movements WHERE ref_type = 'account_funding'") > 0 || $flag('cash'), 'Enter what each till, safe, bank and mobile-money account holds today.', ['cashbook', ['tab' => 'receipt']], true],
                ['day', 'Open the first business day', (int)val('SELECT COUNT(*) FROM business_days') > 0, 'The system date and each day End of Day start here.', ['eod', []], false],
            ],
            '6 · Keep it safe' => [
                ['mfa', 'Multi-factor sign-in', !$mfaOff && ($myMfa || setting('mfa_required_roles') !== ''), $mfaOff ? 'Switched off. Turn it on before real use.' : ($myMfa ? 'Your account is protected' : 'Protect your own account'), $mfaOff ? ['settings', ['tab' => 'security']] : ['mfa', []], false],
                ['backup', 'First verified backup', $last !== null, $last ? 'Last: ' . fmt_dt($last['at']) : 'Take one now, then keep a second copy somewhere else.', ['backup', []], false],
                ['email', 'Email (for password resets and notices)', mail_configured(), mail_configured() ? 'Connected' : 'Optional, but people cannot reset their own passwords without it.', ['settings', ['tab' => 'email']], false],
            ],
        ];
    }

    /** [done, total] of the setup guide, remembered for ten minutes so the dashboard stays quick. */
    public static function setupProgress(bool $fresh = false): array
    {
        $memo = explode('|', (string)setting('cache.setup_progress'));
        if (!$fresh && count($memo) === 3 && time() - (int)$memo[2] < 600) return [(int)$memo[0], (int)$memo[1]];
        $t = 0; $d = 0;
        foreach (self::setupGuide() as $items) foreach ($items as $it) { $t++; if ($it[2]) $d++; }
        set_setting('cache.setup_progress', $d . '|' . $t . '|' . time(), null, false);
        return [$d, $t];
    }

    /** Full health snapshot for administrators / COO. */
    public static function health(): array
    {
        $h = [];
        try { val('SELECT 1'); $h['db'] = ['ok' => true, 'engine' => db_is_pg() ? 'PostgreSQL' : 'SQLite (single server)']; }
        catch (Throwable $e) { $h['db'] = ['ok' => false, 'engine' => 'unreachable']; }
        $h['storage'] = ['ok' => (bool)Storage::writable(), 'driver' => Storage::driver() === 's3' ? 'S3-compatible bucket' : 'local private folder'];
        $age = Backup::ageHours();
        $maxAge = max(24, setting_int('backup_auto_hours') * 2);
        $last = Backup::lastSuccess();
        $h['backup'] = ['age_hours' => $age, 'last' => $last ? $last['type'] . ' · ' . fmt_dt($last['at']) : null, 'ok' => $age !== null && $age <= $maxAge,
            'failed_recent' => (int)val("SELECT COUNT(*) FROM backup_history WHERE status = 'Failed' AND at > ?", [date('Y-m-d H:i:s', time() - 7 * 86400)])];
        $since = date('Y-m-d H:i:s', time() - 86400);
        $h['security'] = ['failed_24h' => (int)val('SELECT COUNT(*) FROM login_events WHERE success = 0 AND at > ?', [$since]),
            'locked' => (int)val('SELECT COUNT(*) FROM users WHERE locked_until > ?', [now()]), 'new_ip_24h' => (int)val("SELECT COUNT(*) FROM login_events WHERE success = 1 AND reason LIKE 'new IP%' AND at > ?", [$since])];
        $h['users'] = ['active' => (int)val("SELECT COUNT(*) FROM users WHERE status = 'active'"), 'mfa' => (int)val("SELECT COUNT(*) FROM users WHERE status = 'active' AND mfa_enabled = 1")];
        $h['branches'] = ['active' => (int)val("SELECT COUNT(*) FROM branches WHERE status = 'active'")];
        $h['migrations_pending'] = self::migrationsPending();
        $req = array_map('trim', explode(',', setting('mfa_required_roles')));
        $miss = rows("SELECT username, role FROM users WHERE status = 'active' AND mfa_enabled = 0");
        $h['mfa_missing'] = array_values(array_map(fn($u) => $u['username'], array_filter($miss, fn($u) => in_array($u['role'], $req, true))));
        $h['mfa_ok'] = !$h['mfa_missing'];
        $notes = [];
        if (!is_production()) $notes[] = 'APP_ENV is not "production"';
        if (!request_is_https()) $notes[] = 'this request is not over HTTPS';
        if (!env('APP_KEY')) $notes[] = 'APP_KEY is not set (MFA seeds use a development key)';
        if (!db_is_pg()) $notes[] = 'running on SQLite — use managed PostgreSQL for multi-user cloud production';
        if (!setting('rto_hours') || !setting('rpo_hours')) $notes[] = 'recovery objectives (RTO/RPO) are not recorded';
        $h['production_notes'] = $notes;
        $h['production_ready'] = !$notes;
        return $h;
    }

    /** Minimal, non-sensitive status for load balancers and uptime monitors. */
    public static function publicStatus(): array
    {
        $out = ['status' => 'ok', 'time' => gmdate('c'), 'version' => '3.0'];
        if (!is_installed()) return ['status' => 'not_installed'] + $out;
        $h = self::health();
        $out['db'] = $h['db']['ok'] ? 'ok' : 'down';
        $out['storage'] = $h['storage']['ok'] ? 'ok' : 'down';
        $out['migrations'] = $h['migrations_pending'] ? 'pending' : 'ok';
        $out['backup'] = $h['backup']['ok'] ? 'ok' : 'stale';
        if (!$h['db']['ok'] || !$h['storage']['ok'] || $h['migrations_pending']) $out['status'] = 'down';
        elseif (!$h['backup']['ok']) $out['status'] = 'degraded';
        return $out;
    }
}
