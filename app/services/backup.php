<?php
/**
 * Backup, verification, controlled restore and data-integrity checks - SQLite (VACUUM INTO) or PostgreSQL (pg_dump / pg_restore).
 * Backups are reported as successful only after they have been re-opened and verified. Restores need a COO-authorized request.
 */
final class Backup
{
    public static function ext(): string { return db_is_pg() ? 'dump' : 'sqlite'; }

    public static function dir(): string
    {
        $d = env('BACKUP_DIR') ?: self::serverFolder('backup_dir') ?: 'storage/backups';
        $abs = preg_match('~^([A-Za-z]:[\\\\/]|/)~', $d) ? $d : BASE_PATH . '/' . $d;
        $abs .= tenant_dir_suffix();
        if (!is_dir($abs)) @mkdir($abs, 0775, true);
        return rtrim(str_replace('\\', '/', $abs), '/');
    }

    /** A folder on the server. It is the platform's choice (the main organisation's setting): an organisation can never point the server somewhere else. */
    private static function serverFolder(string $key): string
    {
        return trim((string)(tenant() ? in_primary(fn() => setting($key)) : setting($key)));
    }

    /** Where verified backups are also copied: the platform's second location, with a folder of its own for each organisation ('' = none). */
    public static function copyDir(): string
    {
        $d = self::serverFolder('backup_copy_dir');
        return $d === '' ? '' : rtrim($d, '/\\') . tenant_dir_suffix();
    }

    /** Locate a PostgreSQL client tool (pg_dump / pg_restore). */
    public static function pgTool(string $tool): ?string
    {
        $bin = env('PG_BIN');
        $win = DIRECTORY_SEPARATOR === '\\';
        if ($bin) { $p = rtrim($bin, '/\\') . DIRECTORY_SEPARATOR . $tool . ($win ? '.exe' : ''); return is_file($p) ? $p : null; }
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $d) {
            $p = rtrim($d, '/\\') . DIRECTORY_SEPARATOR . $tool . ($win ? '.exe' : '');
            if ($d !== '' && is_file($p)) return $p;
        }
        return null;
    }

    /** Run a PostgreSQL client tool with the connection settings; returns [exitCode, output]. */
    private static function pgRun(string $tool, array $args): array
    {
        $exe = self::pgTool($tool);
        if (!$exe) return [127, "$tool was not found. Install the PostgreSQL client tools on the application server or set PG_BIN."];
        $cmd = escapeshellarg($exe) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        $envv = array_merge(getenv(), ['PGPASSWORD' => (string)env('DB_PASSWORD', ''), 'PGSSLMODE' => (string)env('DB_SSLMODE', is_production() ? 'require' : 'prefer')]);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $envv);
        if (!is_resource($proc)) return [126, 'Could not start ' . $tool];
        $out = stream_get_contents($pipes[1]); fclose($pipes[1]); fclose($pipes[2]);
        return [proc_close($proc), trim($out)];
    }

    private static function pgConn(): array
    {
        $a = ['-h', (string)env('DB_HOST', 'localhost'), '-p', (string)env('DB_PORT', '5432'), '-U', (string)env('DB_USER', 'postgres')];
        return $a;
    }

    /** Open a backup read-only and confirm it is a complete, consistent Loan Bridge database. */
    public static function verify(string $file): array
    {
        if (!is_file($file) || filesize($file) < 1024) return [false, 'Backup file is missing or incomplete.'];
        if (db_is_pg()) {
            [$code, $out] = self::pgRun('pg_restore', ['--list', $file]);
            if ($code !== 0) return [false, 'pg_restore could not read the backup: ' . substr($out, 0, 200)];
            foreach (['TABLE public users', 'TABLE public loans', 'TABLE public payments', 'TABLE public loan_ledger', 'TABLE public audit_logs'] as $needle) {
                if (!preg_match('/' . preg_quote(str_replace('public', env('DB_SCHEMA') ?: 'public', $needle), '/') . '\b/', $out)) return [false, "Backup does not contain $needle."];
            }
            return [true, 'Verified'];
        }
        try {
            $p = new PDO('sqlite:' . $file);
            $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $ic = $p->query('PRAGMA integrity_check')->fetchColumn();
            if ($ic !== 'ok') return [false, 'Integrity check failed: ' . $ic];
            if ($p->query('PRAGMA foreign_key_check')->fetchAll()) return [false, 'Foreign key violations found in backup.'];
            foreach (['users', 'clients', 'loans', 'payments', 'loan_ledger', 'audit_logs'] as $t) $p->query("SELECT COUNT(*) FROM $t")->fetchColumn();
            $n = (int)$p->query('SELECT COUNT(*) FROM users')->fetchColumn();
            $p = null;
            return $n > 0 ? [true, 'Verified'] : [false, 'Backup contains no users.'];
        } catch (Throwable $e) {
            return [false, 'Backup could not be read: ' . $e->getMessage()];
        }
    }

    /** Create a consistent copy, then verify it. Never claims success unless verification passed. */
    public static function create(string $type = 'Manual', ?string $businessDate = null): array
    {
        $name = 'loanbridge_' . strtolower(preg_replace('/\W+/', '', $type)) . '_' . date('Ymd_His') . ($businessDate ? '_bd' . str_replace('-', '', $businessDate) : '') . '.' . self::ext();
        $file = self::dir() . '/' . $name;
        $ok = false; $msg = '';
        try {
            if (file_exists($file)) unlink($file);
            if (db_is_pg()) {
                $args = array_merge(self::pgConn(), ['-Fc', '--no-owner', '-f', $file, db_name()]);
                if (env('DB_SCHEMA')) { $args[] = '-n'; $args[] = (string)env('DB_SCHEMA'); }
                [$code, $out] = self::pgRun('pg_dump', $args);
                if ($code !== 0) throw new RuntimeException($out);
            } else {
                db()->exec('VACUUM INTO ' . db()->quote($file));
            }
            [$ok, $msg] = self::verify($file);
            if (!$ok && is_file($file)) @unlink($file);
        } catch (Throwable $e) {
            $msg = 'Backup failed: ' . $e->getMessage();
            if (is_file($file)) @unlink($file);
        }
        $filesMsg = '';
        if ($ok && Storage::driver() === 'local') { $filesMsg = self::backupFiles($name); }
        q('INSERT INTO backup_history(at, type, file, size, status, verified, message, user_id, checksum) VALUES (?,?,?,?,?,?,?,?,?)',
            [now(), $type, $ok ? $name : null, $ok ? filesize($file) : null, $ok ? 'Success' : 'Failed', $ok ? 1 : 0, $msg . ($filesMsg ? ' · ' . $filesMsg : ''), uid(), $ok ? hash_file('sha256', $file) : null]);
        audit($ok ? 'Backup created' : 'Backup FAILED', 'Backup', 'backup', $name, null, $ok ? 'verified' : $msg);
        $copyMsg = $ok ? self::copyOut($name) : '';
        if ($ok) self::prune();
        return ['ok' => $ok, 'message' => $msg . ($copyMsg ? ' · ' . $copyMsg : ''), 'file' => $ok ? $name : null];
    }

    /** Copy a verified backup (and its documents archive) to the second location, when one is configured. Returns a short status text. */
    private static function copyOut(string $name): string
    {
        $dir = self::copyDir();
        if ($dir === '') return '';
        try {
            if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return 'second copy NOT made: the folder ' . $dir . ' cannot be created';
            if (!is_writable($dir)) return 'second copy NOT made: the folder ' . $dir . ' is not writable';
            $n = 0;
            foreach ([$name, preg_replace('/\.(sqlite|dump)$/', '', $name) . '_files.tar'] as $f) {
                $src = self::dir() . '/' . $f;
                if (is_file($src) && @copy($src, rtrim($dir, '/\\') . '/' . $f)) $n++;
            }
            return $n ? 'copied to the second location' : 'second copy NOT made';
        } catch (Throwable $e) { return 'second copy failed: ' . $e->getMessage(); }
    }

    /** Archive private uploads next to the database backup (local storage driver). Returns a short status text. */
    private static function backupFiles(string $dbBackupName): string
    {
        try {
            // only this organisation's own files: they sit directly in its folder. Sub-folders belong to other organisations and must never
            // end up in this one's backup, and backups kept in the same folder must not be archived into the next one.
            $files = [];
            foreach (glob(Storage::localRoot() . '/*') ?: [] as $f) {
                if (is_file($f) && !preg_match('~^(loanbridge|bono)_.*\.(tar|sqlite|dump)$~', basename($f))) $files[basename($f)] = $f;
            }
            if (!$files) return 'no uploaded files to archive';
            $tar = self::dir() . '/' . preg_replace('/\.(sqlite|dump)$/', '', $dbBackupName) . '_files.tar';
            $ph = new PharData($tar);
            $ph->buildFromIterator(new ArrayIterator($files));
            $n = count($files);
            return "files archived ($n)";
        } catch (Throwable $e) {
            return 'file archive failed: ' . $e->getMessage();
        }
    }

    public static function prune(): void
    {
        $keep = max(5, setting_int('backup_keep'));
        $weeklyKeep = max(1, setting_int('backup_weekly_keep') ?: 8);
        $rows = array_merge(
            array_slice(rows("SELECT id, file FROM backup_history WHERE status = 'Success' AND file IS NOT NULL AND type NOT IN ('Pre-restore', 'Weekly') ORDER BY id DESC"), $keep),
            array_slice(rows("SELECT id, file FROM backup_history WHERE status = 'Success' AND file IS NOT NULL AND type = 'Weekly' ORDER BY id DESC"), $weeklyKeep));
        foreach ($rows as $r) {
            $f = self::dir() . '/' . $r['file'];
            if (is_file($f)) @unlink($f);
            $t = preg_replace('/\.(sqlite|dump)$/', '', $f) . '_files.tar';
            if (is_file($t)) @unlink($t);
            q("UPDATE backup_history SET status = 'Pruned' WHERE id = ?", [$r['id']]);
        }
    }

    /** Take an automatic backup if none succeeded within the configured number of hours. */
    public static function autoIfDue(): void
    {
        $h = setting_int('backup_auto_hours');
        if ($h > 0) {
            $last = val("SELECT MAX(at) FROM backup_history WHERE status = 'Success'");
            if (!$last || strtotime($last) < time() - $h * 3600) self::create('Scheduled');
        }
        if (setting('backup_weekly') !== '0') {   // one backup a week is kept for much longer than the daily ones
            $w = val("SELECT MAX(at) FROM backup_history WHERE status = 'Success' AND type = 'Weekly'");
            if (!$w || strtotime($w) < time() - 7 * 86400) self::create('Weekly');
        }
    }

    /** Re-check a stored backup: the file is still there, still matches the fingerprint taken when it was made, and is still readable. */
    public static function verifyStored(int $historyId): array
    {
        $h = row("SELECT * FROM backup_history WHERE id = ? AND status = 'Success' AND file IS NOT NULL", [$historyId]);
        if (!$h) return [false, 'That backup is not available.'];
        $f = self::dir() . '/' . $h['file'];
        if (!is_file($f)) return [false, 'The backup file is missing from the backup folder.'];
        if (!empty($h['checksum']) && !hash_equals($h['checksum'], hash_file('sha256', $f))) return [false, 'The file has CHANGED since it was made (its fingerprint no longer matches). Do not restore from it.'];
        [$ok, $msg] = self::verify($f);
        return [$ok, $ok ? 'The backup is intact' . (!empty($h['checksum']) ? ' and matches its fingerprint.' : ' (it was made before fingerprints were kept).') : $msg];
    }

    /** Prove a backup can be restored without touching the live database: open a copy and read the key tables. SQLite only; PostgreSQL backups are checked by listing them. */
    public static function testRestore(int $historyId): array
    {
        [$ok, $msg] = self::verifyStored($historyId);
        if (!$ok) return [false, $msg, []];
        $h = row('SELECT * FROM backup_history WHERE id = ?', [$historyId]);
        if (db_is_pg()) return [true, 'The backup lists correctly with pg_restore. A full trial restore needs a spare database: do it on a test server as part of the recovery drill.', []];
        $tmp = sys_get_temp_dir() . '/bono_restore_test_' . bin2hex(random_bytes(4)) . '.sqlite';
        try {
            if (!copy(self::dir() . '/' . $h['file'], $tmp)) return [false, 'The backup could not be copied for the test.', []];
            $pdo = new PDO('sqlite:' . $tmp);
            $ic = (string)$pdo->query('PRAGMA integrity_check')->fetchColumn();
            if ($ic !== 'ok') return [false, 'The restored copy failed its integrity check: ' . $ic, []];
            $counts = [];
            foreach (['users', 'clients', 'loans', 'payments', 'loan_ledger', 'audit_logs'] as $t) $counts[$t] = (int)$pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
            $pdo = null;
            return [true, 'A trial restore of this backup opened cleanly and its integrity check passed.', $counts];
        } catch (Throwable $e) { return [false, 'The trial restore failed: ' . $e->getMessage(), []];
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }

    private const SECRET_COLUMNS = ['password_hash', 'mfa_secret', 'mfa_recovery', 'recovery_codes', 'token', 'token_hash', 'api_key'];
    private const SECRET_SETTINGS = ['sms_api_key', 'smtp_pass', 'backup_key'];

    /** Every table as a CSV file in one .tar archive, for data portability. Passwords, MFA secrets and keys are left out. Returns the path of the temporary archive. */
    public static function exportData(): string
    {
        $dir = sys_get_temp_dir() . '/bono_export_' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        $tables = db_is_pg() ? array_column(rows("SELECT table_name AS name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' ORDER BY 1"), 'name')
                             : array_column(rows("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"), 'name');
        $files = [];
        foreach ($tables as $t) {
            if (in_array($t, ['app_sessions', 'password_resets', 'schema_migrations'], true) || !preg_match('/^[a-z0-9_]+$/', $t)) continue;
            $st = db()->query("SELECT * FROM $t");
            $fp = fopen($dir . '/' . $t . '.csv', 'w');
            $head = null; $skip = [];
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                if ($head === null) { $head = array_values(array_diff(array_keys($r), self::SECRET_COLUMNS)); fputcsv($fp, $head); }
                if ($t === 'settings' && in_array($r['key'] ?? '', self::SECRET_SETTINGS, true)) $r['value'] = '';
                fputcsv($fp, array_map(fn($c) => $r[$c], $head));
            }
            if ($head === null) { $cols = []; for ($i = 0; $i < $st->columnCount(); $i++) $cols[] = $st->getColumnMeta($i)['name'] ?? ''; fputcsv($fp, array_values(array_diff($cols, self::SECRET_COLUMNS))); }
            fclose($fp);
            $files[] = $t . '.csv';
        }
        file_put_contents($dir . '/README.txt', "Data export of " . business_name() . " taken " . now() . ".\nOne CSV file per table. Passwords, MFA secrets and API keys are not included.\nThis is for portability and review; use a database backup to restore the system.\n");
        $tar = sys_get_temp_dir() . '/bono_data_export_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.tar';
        $ph = new PharData($tar);
        $ph->buildFromDirectory($dir);
        foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($dir);
        return $tar;
    }

    /** The facts a recovery plan rests on. */
    public static function recoveryStatus(): array
    {
        $last = self::lastSuccess();
        return [
            'last' => $last, 'age_hours' => self::ageHours(),
            'last_weekly' => val("SELECT MAX(at) FROM backup_history WHERE status = 'Success' AND type = 'Weekly'"),
            'last_verified' => val("SELECT MAX(at) FROM audit_logs WHERE action = 'Backup verified'"),
            'last_tested' => val("SELECT MAX(at) FROM audit_logs WHERE action = 'Backup restore tested'"),
            'separate_copy' => self::copyDir() !== '',
            'copy_dir' => tenant() ? 'managed by the system operator' : self::copyDir(),
            'count' => (int)val("SELECT COUNT(*) FROM backup_history WHERE status = 'Success'"),
        ];
    }

    public static function lastSuccess(): ?array
    {
        return row("SELECT * FROM backup_history WHERE status = 'Success' ORDER BY id DESC LIMIT 1");
    }

    /** Hours since the last verified backup (null = never). */
    public static function ageHours(): ?float
    {
        $l = self::lastSuccess();
        return $l ? round((time() - strtotime($l['at'])) / 3600, 1) : null;
    }

    // ---------------------------------------------------------------- controlled recovery
    public static function requestRestore(string $file, string $reason): int
    {
        require_perm('backup.manage');
        must(self::safeName($file) && is_file(self::dir() . '/' . $file), 'Backup file not found.');
        must($reason !== '', 'State why the database must be restored.');
        $branch = (int)val('SELECT MIN(id) FROM branches');
        $id = insert('approval_requests', ['branch_id' => $branch, 'type' => 'restore', 'ref_type' => 'backup', 'ref_id' => 0, 'amount' => 0, 'reason' => $file . ' — ' . $reason,
            'required_authority' => Approvals::top(), 'requested_by' => uid(), 'requested_at' => now()]);
        audit('Restore requested', 'Backup', 'backup', $file, null, 'requested', $reason, 'REQ-' . $id, null, null, $branch);
        return $id;
    }

    public static function authorizeRestore(int $requestId, bool $approve, string $notes = ''): void
    {
        require_perm('backup.authorize');
        $r = row("SELECT * FROM approval_requests WHERE id = ? AND type = 'restore' AND status = 'Pending'", [$requestId]);
        must((bool)$r, 'That request is no longer pending.');
        must((int)$r['requested_by'] !== (int)uid(), 'Separation of duties: the requester cannot authorize their own recovery.');
        update('approval_requests', ['status' => $approve ? 'Approved' : 'Rejected', 'decided_by' => uid(), 'decided_at' => now(), 'decision_notes' => $notes ?: null], 'id = :id', ['id' => $requestId]);
        audit($approve ? 'Restore authorized' : 'Restore rejected', 'Backup', 'backup', $r['reason'], null, $approve ? 'authorized' : 'rejected', $notes, 'REQ-' . $requestId);
    }

    private static function safeName(string $n): bool
    {
        return preg_match('/^[A-Za-z0-9_.-]+\.(sqlite|dump)$/', $n) === 1;
    }

    public static function restore(string $name): void
    {
        require_perm('backup.manage');
        must(self::safeName($name), 'Invalid backup file name.');
        $file = self::dir() . '/' . $name;
        $authId = null;
        if (setting('restore_requires_authorization') !== '0') {
            $r = row("SELECT * FROM approval_requests WHERE type = 'restore' AND status = 'Approved' AND ref_type = 'backup' AND reason LIKE ? AND decided_at > ? ORDER BY id DESC LIMIT 1",
                [$name . ' — %', date('Y-m-d H:i:s', time() - 86400)]);
            must((bool)$r, 'A restore needs prior authorization from the COO (request it first; authorization is valid for 24 hours).');
            $authId = (int)$r['id'];
        }
        [$ok, $msg] = self::verify($file);
        must($ok, 'Database backup verification failed: ' . $msg);
        $safety = self::create('Pre-restore');
        must($safety['ok'], 'A safety backup of the current database could not be created, so the restore was cancelled.');
        $safetyFile = self::dir() . '/' . $safety['file'];
        if (db_is_pg()) {
            db_close();
            $args = array_merge(self::pgConn(), ['--clean', '--if-exists', '--no-owner', '--single-transaction', '-d', db_name(), $file]);
            [$code, $out] = self::pgRun('pg_restore', $args);
            must($code === 0, 'The restore failed and the database was left unchanged: ' . substr($out, 0, 300));
            db_close();
        } else {
            $live = db_path();
            db_close();
            foreach (['-wal', '-shm'] as $x) if (is_file($live . $x)) @unlink($live . $x);
            must(copy($file, $live), 'The backup could not be copied into place. The previous database is unchanged.');
            $chk = self::verify($live);
            if (!$chk[0]) {
                copy($safetyFile, $live);
                throw new AppError('Restored database failed verification and the previous database was put back: ' . $chk[1]);
            }
        }
        $GLOBALS['__settings_dirty'] = true;
        bd_changed();
        branches_changed();
        // the restored database predates the safety-backup record, so write both history rows again
        q('INSERT INTO backup_history(at, type, file, size, status, verified, message, user_id) VALUES (?,?,?,?,?,?,?,?)',
            [now(), 'Pre-restore', $safety['file'], filesize($safetyFile), 'Success', 1, 'Safety copy of the database taken before restoring ' . $name, uid()]);
        q('INSERT INTO backup_history(at, type, file, size, status, verified, message, user_id) VALUES (?,?,?,?,?,?,?,?)',
            [now(), 'Restore', $name, filesize($file), 'Success', 1, 'Restored from ' . $name, uid()]);
        audit('Database restored', 'Backup', 'backup', $name, null, 'restored', 'Safety backup: ' . $safety['file'], $authId ? 'REQ-' . $authId : '');
    }

    /** Cross-check derived balances against transaction history. Returns a list of problems (empty = healthy). */
    public static function integrityReport(): array
    {
        $issues = [];
        if (!db_is_pg()) {
            $ic = val('PRAGMA integrity_check');
            if ($ic !== 'ok') $issues[] = ['Database', 'SQLite integrity check: ' . $ic];
            $fk = rows('PRAGMA foreign_key_check');
            if ($fk) $issues[] = ['Database', count($fk) . ' foreign key violation(s).'];
        }
        // payment amount = allocations
        foreach (rows("SELECT p.id, p.amount, (SELECT COALESCE(SUM(a.amount),0) FROM payment_allocations a WHERE a.payment_id = p.id) AS s FROM payments p") as $r) {
            if ((int)$r['amount'] !== (int)$r['s']) $issues[] = ['Payment #' . $r['id'], 'Amount ' . $r['amount'] . ' does not equal allocations ' . $r['s']];
        }
        // principal outstanding = approved principal - principal paid - principal waived
        foreach (rows("SELECT l.id, l.loan_no, l.approved_principal, bl.paid_principal, bl.principal_out,
                       (SELECT COALESCE(-SUM(g.amount),0) FROM loan_ledger g WHERE g.loan_id = l.id AND g.type = 'waiver' AND g.component = 'principal') AS waived
                       FROM loans l JOIN v_loan_balances bl ON bl.loan_id = l.id WHERE l.disbursed_at IS NOT NULL") as $r) {
            if ((int)$r['approved_principal'] - (int)$r['paid_principal'] - (int)$r['waived'] !== (int)$r['principal_out']) $issues[] = [$r['loan_no'], 'Principal outstanding does not reconcile to payments.'];
        }
        // posted payment cash = movement
        foreach (rows("SELECT p.id, p.amount, p.status, (SELECT COALESCE(SUM(m.direction*m.amount),0) FROM cash_movements m WHERE m.ref_type = 'payment' AND m.ref_id = p.id) AS s
                       FROM payments p WHERE p.method <> 'Customer Credit'") as $r) {
            if (($r['status'] === 'Posted' && (int)$r['s'] !== (int)$r['amount']) || ($r['status'] === 'Reversed' && (int)$r['s'] !== 0)) $issues[] = ['Payment #' . $r['id'], 'Cash movements do not match the payment.'];
        }
        // savings and share transactions = cash movements
        foreach (rows("SELECT t.id FROM member_transactions t LEFT JOIN member_transactions o ON o.id = t.reverses_id WHERE t.type <> 'opening' AND COALESCE(o.type,'') <> 'opening'
                       AND t.amount <> (SELECT COALESCE(SUM(m.direction*m.amount),0) FROM cash_movements m WHERE m.ref_type = 'member_txn' AND m.ref_id = t.id)") as $r) {
            $issues[] = ['Savings transaction #' . $r['id'], 'Cash movements do not match the transaction.'];
        }
        // closed loans must have zero balance
        foreach (rows("SELECT l.loan_no FROM loans l JOIN v_loan_balances bl ON bl.loan_id = l.id WHERE l.status = 'Closed' AND bl.total_out <> 0") as $r) {
            $issues[] = [$r['loan_no'], 'Loan is closed but has a non-zero balance.'];
        }
        // sessions: stored expected = movements
        foreach (rows("SELECT s.id, s.session_no, s.expected_cash FROM cashier_sessions s WHERE s.status IN ('Submitted','Reconciled')") as $r) {
            if ((int)$r['expected_cash'] !== Cash::expected((int)$r['id'])) $issues[] = [$r['session_no'], 'Expected cash changed after the session was counted.'];
        }
        // branch consistency: a payment must be in the same branch as its loan
        foreach (rows('SELECT p.id FROM payments p JOIN loans l ON l.id = p.loan_id WHERE p.branch_id <> l.branch_id') as $r) $issues[] = ['Payment #' . $r['id'], 'Payment branch differs from its loan branch.'];
        return $issues;
    }
}
