<?php
/**
 * SMS notifications to borrowers: loan approved, loan released, payment received, repayment reminder, overdue notice.
 * Every message is queued in sms_outbox first. A gateway (Africa's Talking) sends it; with no gateway set up the message is only
 * recorded as "Logged", so the wording can be checked safely before real sending is switched on.
 */
final class Sms
{
    public const EVENTS = ['approved' => 'Loan approved', 'disbursed' => 'Loan released', 'payment' => 'Payment received', 'reminder' => 'Repayment reminder', 'overdue' => 'Overdue notice', 'maturity' => 'Loan maturity notice', 'rejected' => 'Loan not approved', 'guarantor' => 'Guarantor notice', 'promise' => 'Promise reminder', 'test' => 'Test message'];
    public const TEMPLATES = [
        'approved' => 'Dear {name}, your loan {loan_no} of UGX {amount} is approved. Total to repay UGX {total}. - {org}',
        'disbursed' => 'Dear {name}, loan {loan_no} of UGX {amount} has been released. Full repayment is due on {due_date}. - {org}',
        'payment' => 'Dear {name}, we received UGX {paid} on loan {loan_no}. Balance UGX {balance}. Thank you. - {org}',
        'reminder' => 'Dear {name}, UGX {balance} on loan {loan_no} falls due on {due_date}. Please pay on time. - {org}',
        'overdue' => 'Dear {name}, loan {loan_no} is overdue. Please pay UGX {balance} now to avoid penalties. - {org}',
        'maturity' => 'Dear {name}, loan {loan_no} reaches its final due date on {due_date}. The balance to settle is UGX {balance}. - {org}',
        'rejected' => 'Dear {name}, we are sorry: your loan application {loan_no} was not approved. Please visit the branch to talk about your options. - {org}',
        'guarantor' => 'Dear {name}, you guaranteed loan {loan_no} of {borrower}. It is overdue by UGX {balance}. Please help the borrower to pay. - {org}',
        'promise' => 'Dear {name}, you promised to pay on {promise_date} for loan {loan_no}. Balance UGX {balance}. - {org}',
    ];

    public static function enabled(): bool { return setting('sms_enabled') === '1'; }

    public static function template(string $event): string
    {
        $t = trim((string)setting('sms_tpl_' . $event));
        return $t !== '' ? $t : (self::TEMPLATES[$event] ?? '');
    }

    /** Ugandan numbers to international form without "+": 0772123456 -> 256772123456. Returns null when it is not a usable number. */
    public static function phone(?string $raw): ?string
    {
        $d = preg_replace('/\D+/', '', (string)$raw);
        if ($d === '') return null;
        if (str_starts_with($d, '00')) $d = substr($d, 2);
        if (str_starts_with($d, '0')) $d = '256' . substr($d, 1);
        elseif (strlen($d) === 9) $d = '256' . $d;
        return preg_match('/^256[1-9]\d{8}$/', $d) ? $d : null;
    }

    public static function render(string $tpl, array $v): string
    {
        $map = [];
        foreach ($v as $k => $x) $map['{' . $k . '}'] = (string)$x;
        return trim(strtr($tpl, $map));
    }

    /** Queue one message. $dedupe keeps a reminder from being queued twice. Returns the outbox id, or null when SMS is off or it was already queued. */
    public static function queue(string $event, ?string $phone, string $message, ?int $clientId = null, ?int $loanId = null, ?int $branchId = null, ?string $dedupe = null): ?int
    {
        if (!self::enabled() && $event !== 'test') return null;
        if ($dedupe !== null && val('SELECT COUNT(*) FROM sms_outbox WHERE dedupe_key = ?', [$dedupe])) return null;
        $p = self::phone($phone);
        return insert('sms_outbox', ['created_at' => now(), 'branch_id' => $branchId, 'client_id' => $clientId, 'loan_id' => $loanId, 'event' => $event, 'phone' => $p ?? ($phone ?: null),
            'message' => $message, 'status' => $p ? 'Queued' : 'Skipped', 'error' => $p ? null : 'No valid phone number for this client.', 'dedupe_key' => $dedupe]);
    }

    /** Queue the message for a loan event. Never lets a messaging problem interrupt the business transaction. */
    public static function loanEvent(string $event, int $loanId, array $extra = [], ?string $dedupe = null): void
    {
        try {
            $smsOn = self::enabled();
            if (!$smsOn && !Notify::clientEmailEnabled()) return;
            $l = row('SELECT l.*, c.full_name, c.phone FROM loans l JOIN clients c ON c.id = l.client_id WHERE l.id = ?', [$loanId]);
            if (!$l) return;
            $bal = (int)val('SELECT COALESCE(SUM(amount),0) FROM loan_ledger WHERE loan_id = ?', [$loanId]);
            $due = $l['due_date'] ?: Loans::maturityDate($l, reporting_date((int)$l['branch_id']));
            $vars = $extra + ['name' => explode(' ', trim($l['full_name']))[0], 'loan_no' => $l['loan_no'], 'amount' => number_format((int)$l['approved_principal'] ?: (int)$l['amount_requested']),
                'total' => number_format((int)$l['approved_principal'] + (int)$l['interest_amount']), 'balance' => number_format($bal), 'due_date' => fmt_date($due), 'org' => business_name()];
            $msg = self::render(self::template($event), $vars);
            if ($smsOn && self::queue($event, $l['phone'], $msg, (int)$l['client_id'], $loanId, (int)$l['branch_id'], $dedupe)) self::flushLater();
            Notify::clientEmail($event, (int)$l['client_id'], $loanId, (int)$l['branch_id'], self::EVENTS[$event] ?? 'Notice', $msg, $dedupe);
        } catch (Throwable $e) { error_log('SMS not queued: ' . $e->getMessage()); }
    }

    /** Tell a guarantor that the loan they stand behind is overdue. Returns false when SMS is off or the guarantor has no usable number. */
    public static function guarantorNotice(int $loanId, int $guarantorId): bool
    {
        if (!self::enabled()) return false;
        $l = row('SELECT l.*, c.full_name AS borrower FROM loans l JOIN clients c ON c.id = l.client_id WHERE l.id = ?', [$loanId]);
        $g = row('SELECT * FROM guarantors WHERE id = ?', [$guarantorId]);
        if (!$l || !$g) return false;
        $bal = (int)val('SELECT COALESCE(SUM(amount),0) FROM loan_ledger WHERE loan_id = ?', [$loanId]);
        $msg = self::render(self::template('guarantor'), ['name' => $g['first_name'], 'loan_no' => $l['loan_no'], 'borrower' => $l['borrower'], 'balance' => number_format($bal), 'org' => business_name()]);
        $id = self::queue('guarantor', $g['phone'], $msg, (int)$l['client_id'], $loanId, (int)$l['branch_id']);
        if ($id !== null) self::flushLater();
        return $id !== null && (string)val('SELECT status FROM sms_outbox WHERE id = ?', [$id]) === 'Queued';
    }

    /** Reminders for loans falling due soon and notices for overdue loans (run at End of Day, or by hand). Returns how many were queued. */
    public static function dailyRun(?int $branch = null): int
    {
        if (!self::enabled() && !Notify::clientEmailEnabled()) return 0;
        $asOf = reporting_date($branch);
        $days = max(0, setting_int('sms_reminder_days'));
        $bw = $branch ? ' AND l.branch_id = ' . (int)$branch : '';
        $n = 0;
        // each instalment, a few days ahead (loans with no schedule are reminded on their due date)
        $due = rows("SELECT l.id, s.due_date, s.total_due FROM loans l JOIN repayment_schedules s ON s.loan_id = l.id AND s.version = (SELECT MAX(version) FROM repayment_schedules WHERE loan_id = l.id)
                     WHERE l.status = 'Active' AND s.due_date = ?" . $bw, [Calc::addDays($asOf, $days)]);
        foreach (rows("SELECT l.id, l.due_date, l.due_date AS total_due FROM loans l WHERE l.status = 'Active' AND l.due_date = ? AND NOT EXISTS (SELECT 1 FROM repayment_schedules s WHERE s.loan_id = l.id)" . $bw, [Calc::addDays($asOf, $days)]) as $x) $due[] = ['id' => $x['id'], 'due_date' => $x['due_date'], 'total_due' => null];
        foreach ($due as $l) {
            $before = (int)val('SELECT COUNT(*) FROM sms_outbox'); self::loanEvent('reminder', (int)$l['id'], $l['total_due'] ? ['balance' => number_format((int)$l['total_due'])] : [], 'reminder:' . $l['id'] . ':' . $l['due_date']); $n += (int)val('SELECT COUNT(*) FROM sms_outbox') > $before;
        }
        foreach (rows("SELECT a.id, a.loan_id, a.promise_date FROM collection_actions a JOIN loans l ON l.id = a.loan_id WHERE a.type = 'Promise to Pay' AND a.promise_status = 'Pending' AND a.promise_date = ? AND l.status IN ('Active','Overdue')" . $bw, [$asOf]) as $p) {
            $before = (int)val('SELECT COUNT(*) FROM sms_outbox'); self::loanEvent('promise', (int)$p['loan_id'], ['promise_date' => fmt_date($p['promise_date'])], 'promise:' . $p['id']); $n += (int)val('SELECT COUNT(*) FROM sms_outbox') > $before;
        }
        $mdays = max(1, setting_int('maturity_notice_days') ?: 7);
        foreach (rows("SELECT l.id, l.due_date FROM loans l WHERE l.status = 'Active' AND l.due_date = ?" . $bw, [Calc::addDays($asOf, $mdays)]) as $l) {
            $before = (int)val('SELECT COUNT(*) FROM sms_outbox'); self::loanEvent('maturity', (int)$l['id'], [], 'maturity:' . $l['id']); $n += (int)val('SELECT COUNT(*) FROM sms_outbox') > $before;
        }
        try { Notify::maturityDigest($branch); } catch (Throwable $e) { error_log('Maturity digest: ' . $e->getMessage()); }
        $week = date('o-W', strtotime($asOf));
        foreach (rows("SELECT l.id FROM loans l WHERE l.status = 'Overdue'" . $bw) as $l) {
            $before = (int)val('SELECT COUNT(*) FROM sms_outbox'); self::loanEvent('overdue', (int)$l['id'], [], 'overdue:' . $l['id'] . ':' . $week); $n += (int)val('SELECT COUNT(*) FROM sms_outbox') > $before;
        }
        return $n;
    }

    private static bool $flushHooked = false;
    /** Send what is queued once the page has finished, so approving or recording a payment is never slowed by the gateway. */
    private static function flushLater(): void
    {
        if (self::$flushHooked || setting('sms_provider') === 'log') return;
        self::$flushHooked = true;
        register_shutdown_function(function () { try { if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); self::dispatch(20); } catch (Throwable $e) { error_log('SMS dispatch: ' . $e->getMessage()); } });
    }

    /** Send queued messages. Returns ['sent' => n, 'failed' => n, 'logged' => n]. */
    public static function dispatch(int $limit = 50): array
    {
        $out = ['sent' => 0, 'failed' => 0, 'logged' => 0];
        $provider = setting('sms_provider');
        foreach (rows("SELECT * FROM sms_outbox WHERE status = 'Queued' AND attempts < 3 ORDER BY id LIMIT " . (int)$limit) as $m) {
            if ($provider !== 'africastalking') {   // no gateway: keep the text so it can be reviewed, nothing leaves the system
                update('sms_outbox', ['status' => 'Logged', 'attempts' => (int)$m['attempts'] + 1, 'sent_at' => now()], 'id = :id', ['id' => $m['id']]);
                $out['logged']++;
                continue;
            }
            [$ok, $ref, $err] = self::sendAfricasTalking($m['phone'], $m['message']);
            update('sms_outbox', ['status' => $ok ? 'Sent' : ((int)$m['attempts'] + 1 >= 3 ? 'Failed' : 'Queued'), 'attempts' => (int)$m['attempts'] + 1, 'provider_ref' => $ref, 'error' => $ok ? null : $err, 'sent_at' => $ok ? now() : null], 'id = :id', ['id' => $m['id']]);
            $out[$ok ? 'sent' : 'failed']++;
        }
        return $out;
    }

    /** @return array{0:bool,1:?string,2:?string} ok, provider reference, error */
    private static function sendAfricasTalking(string $phone, string $message): array
    {
        $key = env('SMS_API_KEY') ?: (decrypt_secret(setting('sms_api_key')) ?? '');
        $user = env('SMS_USERNAME') ?: setting('sms_username');
        if ($key === '' || $user === '') return [false, null, 'The gateway username or API key is not set.'];
        if (!function_exists('curl_init')) return [false, null, 'PHP curl is not available.'];
        $host = $user === 'sandbox' ? 'https://api.sandbox.africastalking.com' : 'https://api.africastalking.com';
        $post = ['username' => $user, 'to' => '+' . $phone, 'message' => $message];
        if (setting('sms_sender') !== '') $post['from'] = setting('sms_sender');
        $ch = curl_init($host . '/version1/messaging');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER => ['apiKey: ' . $key, 'Accept: application/json', 'Content-Type: application/x-www-form-urlencoded']]);
        $resp = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
        if ($resp === false) return [false, null, 'Gateway not reachable: ' . $err];
        $j = json_decode((string)$resp, true);
        $r = $j['SMSMessageData']['Recipients'][0] ?? null;
        if ($code >= 200 && $code < 300 && $r && stripos((string)($r['status'] ?? ''), 'Success') !== false) return [true, (string)($r['messageId'] ?? ''), null];
        return [false, null, 'Gateway answered ' . $code . ': ' . ($r['status'] ?? substr((string)$resp, 0, 120))];
    }

    public static function counts(): array
    {
        $o = ['Queued' => 0, 'Sent' => 0, 'Logged' => 0, 'Failed' => 0, 'Skipped' => 0];
        foreach (rows('SELECT status, COUNT(*) n FROM sms_outbox GROUP BY status') as $r) $o[$r['status']] = (int)$r['n'];
        return $o;
    }
}
