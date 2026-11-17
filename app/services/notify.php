<?php
/**
 * Notifications. Staff get notices inside the system (the bell) and, if switched on, by e-mail; clients get an e-mail copy of the SMS
 * wording when they have an address. Every e-mail is queued in email_outbox, so there is one history to look at (SMS is in sms_outbox).
 * A messaging problem never interrupts the business transaction it reports.
 */
final class Notify
{
    public const KINDS = ['approval' => 'Waiting for approval', 'decision' => 'Decision made', 'reversal' => 'Reversal request', 'cash' => 'Cash and tills', 'info' => 'Information'];

    public static function emailEnabled(): bool { return mail_configured() && setting('notify_staff_email') === '1'; }
    public static function clientEmailEnabled(): bool { return mail_configured() && setting('notify_client_email') === '1'; }

    /** Notify every active user who holds any of the permissions ('a|b') and works in the branch. Returns the number of people told. */
    public static function staff(string $perms, ?int $branch, string $kind, string $title, string $body, ?array $url = null, ?string $refType = null, $refId = null, ?string $dedupe = null, ?int $except = null): int
    {
        try {
            $n = 0; $except ??= uid();
            foreach (rows("SELECT id, role, email FROM users WHERE status = 'active'") as $u) {
                $uid = (int)$u['id'];
                if ($uid === $except) continue;
                $have = user_permissions($uid);
                if (!array_intersect(explode('|', $perms), $have)) continue;
                if ($branch && !in_array($u['role'], ['System Administrator', 'COO'], true) && !in_array('branch.all', $have, true)
                    && !val('SELECT COUNT(*) FROM user_branches WHERE user_id = ? AND branch_id = ?', [$uid, $branch])) continue;
                $n += self::toUser($uid, $branch, $kind, $title, $body, $url, $refType, $refId, $dedupe, $u['email']) ? 1 : 0;
            }
            return $n;
        } catch (Throwable $e) { error_log('Notify: ' . $e->getMessage()); return 0; }
    }

    /** One notice for one person. False if the same notice (same $dedupe) was already sent to them. */
    public static function toUser(int $userId, ?int $branch, string $kind, string $title, string $body, ?array $url = null, ?string $refType = null, $refId = null, ?string $dedupe = null, ?string $email = null): bool
    {
        try {
            if ($dedupe !== null && val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND dedupe = ?', [$userId, $dedupe])) return false;
            insert('notifications', ['user_id' => $userId, 'branch_id' => $branch, 'kind' => $kind, 'title' => $title, 'body' => $body, 'url' => $url ? http_build_query(['p' => $url[0]] + ($url[1] ?? [])) : null,   // the query only: the web address is built when it is shown, so it is right on any server or folder
               
                'ref_type' => $refType, 'ref_id' => $refId === null ? null : (string)$refId, 'dedupe' => $dedupe, 'created_at' => now()]);
            if (self::emailEnabled()) {
                $email = $email ?? val('SELECT email FROM users WHERE id = ?', [$userId]);
                if ($email) self::queueEmail('staff_' . $kind, $email, null, $title, $body, $branch, null, null, $userId, $dedupe ? 'u' . $userId . ':' . $dedupe : null, $url);
            }
            return true;
        } catch (Throwable $e) { error_log('Notify: ' . $e->getMessage()); return false; }
    }

    public static function queueEmail(string $event, string $to, ?string $toName, string $subject, string $body, ?int $branch = null, ?int $clientId = null, ?int $loanId = null, ?int $userId = null, ?string $dedupe = null, ?array $link = null): ?int
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return null;
        if ($dedupe !== null && val('SELECT COUNT(*) FROM email_outbox WHERE dedupe = ?', [$dedupe])) return null;
        $id = insert('email_outbox', ['branch_id' => $branch, 'event' => $event, 'to_email' => $to, 'to_name' => $toName, 'subject' => $subject, 'body' => $body, 'client_id' => $clientId, 'loan_id' => $loanId, 'user_id' => $userId,
            'status' => 'Queued', 'dedupe' => $dedupe, 'created_at' => now()]);
        self::$links[$id] = $link;
        self::flushLater();
        return $id;
    }

    private static array $links = [];
    private static bool $hooked = false;
    private static function flushLater(): void
    {
        if (self::$hooked || PHP_SAPI === 'cli') return;
        self::$hooked = true;
        register_shutdown_function(function () { try { if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); self::flush(20); } catch (Throwable $e) { error_log('Email flush: ' . $e->getMessage()); } });
    }

    /** Send what is queued. Returns ['sent' => n, 'failed' => n]. */
    public static function flush(int $limit = 50): array
    {
        $r = ['sent' => 0, 'failed' => 0];
        foreach (rows("SELECT * FROM email_outbox WHERE status = 'Queued' ORDER BY id LIMIT " . (int)$limit) as $m) {
            $link = self::$links[$m['id']] ?? null;
            $html = mail_template($m['subject'], '<p>' . nl2br(e($m['body'])) . '</p>', $link ? 'Open' : '', $link ? app_url($link[0], $link[1] ?? []) : '');
            try { $ok = send_mail($m['to_email'], $m['subject'], $html, $m['body']); $err = $ok ? null : 'The mail server did not accept the message.'; }
            catch (Throwable $e) { $ok = false; $err = $e->getMessage(); }
            q('UPDATE email_outbox SET status = ?, error = ?, sent_at = ? WHERE id = ?', [$ok ? 'Sent' : 'Failed', $err, $ok ? now() : null, $m['id']]);
            $ok ? $r['sent']++ : $r['failed']++;
        }
        return $r;
    }

    /** An e-mail to the client with the same wording as the SMS. */
    public static function clientEmail(string $event, int $clientId, ?int $loanId, ?int $branch, string $subject, string $message, ?string $dedupe = null): void
    {
        try {
            if (!self::clientEmailEnabled()) return;
            $c = row('SELECT full_name, email FROM clients WHERE id = ?', [$clientId]);
            if (!$c || trim((string)$c['email']) === '') return;
            self::queueEmail('client_' . $event, trim($c['email']), $c['full_name'], $subject, $message, $branch, $clientId, $loanId, null, $dedupe ? 'c:' . $dedupe : null);
        } catch (Throwable $e) { error_log('Client e-mail: ' . $e->getMessage()); }
    }

    // ------------------------------------------------------------------ the bell
    /** The link of a stored notice, on this server's address. (Older notices stored a full path: only its query is used.) */
    public static function href(?string $stored): ?string
    {
        if ($stored === null || $stored === '') return null;
        $q = str_contains($stored, '?') ? substr($stored, strpos($stored, '?') + 1) : $stored;
        return base_url() . '/index.php?' . $q;
    }

    public static function unread(?int $userId = null): int { return (int)val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL', [$userId ?? uid()]); }
    public static function markRead(int $id): void { q('UPDATE notifications SET read_at = ? WHERE id = ? AND user_id = ? AND read_at IS NULL', [now(), $id, uid()]); }
    public static function markAllRead(): void { q('UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL', [now(), uid()]); }

    /** Tell the loan officer about loans reaching their due date soon. Called with the daily run. Returns the number of notices. */
    public static function maturityDigest(?int $branch = null): int
    {
        $asOf = reporting_date($branch); $n = 0; $days = max(1, setting_int('maturity_notice_days') ?: 7);
        $bw = $branch ? ' AND l.branch_id = ' . (int)$branch : '';
        foreach (rows("SELECT l.id, l.loan_no, l.branch_id, l.due_date, l.officer_id, c.full_name FROM loans l JOIN clients c ON c.id = l.client_id WHERE l.status = 'Active' AND l.due_date BETWEEN ? AND ?" . $bw, [$asOf, Calc::addDays($asOf, $days)]) as $l)
            $n += self::toUser((int)$l['officer_id'], (int)$l['branch_id'], 'info', 'Loan reaching maturity', $l['loan_no'] . ' (' . $l['full_name'] . ') is due in full on ' . fmt_date($l['due_date']) . '.', ['loan', ['id' => $l['id']]], 'loan', $l['id'], 'maturity:' . $l['id']) ? 1 : 0;
        return $n;
    }
}
