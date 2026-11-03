<?php
/** SMS notifications: gateway settings, message wording, queue and history. */
$title = 'SMS Notifications';
require_perm('settings.manage');
$a = get('a');

if ($a === 'save') post_action(function () {
    $prov = $_POST['sms_provider'] ?? 'log';
    must(in_array($prov, ['log', 'africastalking'], true), 'Choose how messages are sent.');
    set_setting('sms_enabled', !empty($_POST['sms_enabled']) ? '1' : '0', uid());
    set_setting('sms_provider', $prov, uid());
    set_setting('sms_username', clean($_POST['sms_username'] ?? ''), uid());
    set_setting('sms_sender', clean($_POST['sms_sender'] ?? ''), uid());
    $days = (int)($_POST['sms_reminder_days'] ?? 2);
    must($days >= 0 && $days <= 14, 'Reminders go out 0 to 14 days before the due date.');
    set_setting('sms_reminder_days', (string)$days, uid());
    $md = (int)($_POST['maturity_notice_days'] ?? 7);
    must($md >= 1 && $md <= 30, 'The maturity notice goes out 1 to 30 days before the final due date.');
    set_setting('maturity_notice_days', (string)$md, uid());
    set_setting('notify_staff_email', !empty($_POST['notify_staff_email']) ? '1' : '0', uid());
    set_setting('notify_client_email', !empty($_POST['notify_client_email']) ? '1' : '0', uid());
    if (trim($_POST['sms_api_key'] ?? '') !== '') set_setting('sms_api_key', encrypt_secret(trim($_POST['sms_api_key'])), uid(), false);
    foreach (array_keys(Sms::TEMPLATES) as $ev) {
        $t = trim($_POST['sms_tpl_' . $ev] ?? '');
        must(mb_strlen($t) <= 320, 'A message can be at most 320 characters (two SMS).');
        set_setting('sms_tpl_' . $ev, $t === Sms::TEMPLATES[$ev] ? '' : $t, uid());
    }
    return ['SMS settings saved.', url('sms')];
});
if ($a === 'dispatch') post_action(function () { $r = Sms::dispatch(100); $m = Notify::flush(100); return ['SMS: sent ' . $r['sent'] . ', logged ' . $r['logged'] . ', failed ' . $r['failed'] . '. E-mail: sent ' . $m['sent'] . ', failed ' . $m['failed'] . '.', url('sms')]; });
if ($a === 'remind') post_action(function () {
    must(Sms::enabled() || Notify::clientEmailEnabled(), 'Switch SMS or client e-mail on first.');
    $n = Sms::dailyRun(branch_id());
    audit('SMS reminders queued', 'Administration', 'sms', 'reminders', null, $n . ' message(s)');
    return [$n . ' reminder / overdue message(s) queued.', url('sms')];
});
if ($a === 'test') post_action(function () {
    $p = Sms::phone($_POST['phone'] ?? '');
    must($p !== null, 'Enter a valid Ugandan phone number, for example 0772 123456.');
    Sms::queue('test', $p, 'Test message from ' . business_name() . '. SMS is working.', null, null, branch_id());
    $r = Sms::dispatch(5);
    return ['Test message ' . ($r['sent'] ? 'sent.' : ($r['logged'] ? 'recorded (no gateway is set, nothing was sent).' : 'could not be sent; see the history below.')), url('sms')];
});

page_head('SMS Notifications', '', 'Borrowers are told by SMS when a loan is approved or released, when a payment is received, before a due date and when a loan is overdue.');
$c = Sms::counts();
echo '<div class="kpis">' . kpi('Status', Sms::enabled() ? badge(setting('sms_provider') === 'africastalking' ? 'Active' : 'Test mode') : badge('Inactive'), Sms::enabled() ? (setting('sms_provider') === 'africastalking' ? 'sending through the gateway' : 'messages are recorded, not sent') : 'no messages are queued')
    . kpi('Queued', num($c['Queued']), 'waiting to be sent', $c['Queued'] ? 'warn' : '') . kpi('Sent', num($c['Sent']), '', 'ok') . kpi('Recorded only', num($c['Logged']), 'no gateway') . kpi('Failed', num($c['Failed']), '', $c['Failed'] ? 'bad' : '') . kpi('No phone', num($c['Skipped']), 'skipped') . '</div>';

echo '<div class="card"><h2>Settings</h2>';
form_open(url('sms', ['a' => 'save']));
field('sms_enabled', 'Send SMS notifications', ['type' => 'checkbox', 'value' => setting('sms_enabled')]);
field('sms_provider', 'How messages are sent', ['type' => 'select', 'options' => ['log' => 'Test mode: record only, send nothing', 'africastalking' => "Africa's Talking gateway"], 'value' => setting('sms_provider'), 'help' => 'Start in test mode to check the wording; switch to the gateway when you have an account.']);
field('sms_username', "Gateway username (use 'sandbox' to test)", ['value' => setting('sms_username')]);
field('sms_api_key', 'Gateway API key', ['type' => 'password', 'attrs' => 'autocomplete="new-password" placeholder="' . (setting('sms_api_key') !== '' ? 'unchanged' : '') . '"', 'help' => 'Stored encrypted. Leave blank to keep the current key.']);
field('sms_sender', 'Sender name (optional)', ['value' => setting('sms_sender'), 'help' => 'Must be registered with the gateway; leave blank to use their default.']);
field('sms_reminder_days', 'Remind this many days before each instalment is due', ['type' => 'number', 'value' => setting('sms_reminder_days'), 'attrs' => 'min="0" max="14"']);
field('maturity_notice_days', 'Tell the client and the loan officer this many days before the final due date', ['type' => 'number', 'value' => setting('maturity_notice_days'), 'attrs' => 'min="1" max="30"']);
echo '<h3 class="full">E-mail</h3>';
if (!mail_configured()) echo '<div class="notice info full">E-mail is not set up yet (Settings &rarr; Email). These switches take effect once it is.</div>';
field('notify_client_email', 'Also e-mail clients who have an address (same wording as the SMS)', ['type' => 'checkbox', 'value' => setting('notify_client_email')]);
field('notify_staff_email', 'Also e-mail staff when something needs their attention', ['type' => 'checkbox', 'value' => setting('notify_staff_email')]);
echo '<h3 class="full">Message wording</h3><p class="full muted">Placeholders: {name} {loan_no} {amount} {total} {balance} {due_date} {paid} {org}</p>';
foreach (Sms::EVENTS as $ev => $label) if (isset(Sms::TEMPLATES[$ev])) field('sms_tpl_' . $ev, $label, ['type' => 'textarea', 'rows' => 2, 'value' => Sms::template($ev), 'span' => 2]);
echo '<div class="form-actions">'; submit_btn('Save settings'); echo '</div>';
form_close(); echo '</div>';

echo '<div class="grid g2"><div class="card"><h2>Send a test message</h2>';
form_open(url('sms', ['a' => 'test']));
field('phone', 'Phone number', ['type' => 'tel', 'placeholder' => '0772 123456', 'required' => true]);
echo '<div class="form-actions">'; submit_btn('Send test'); echo '</div>'; form_close();
echo '</div><div class="card"><h2>Queue and reminders</h2><p class="muted">Messages are sent automatically; reminders and overdue notices are also queued at every End of Day. Use these to do it now.</p><div class="btn-row">';
foreach (['remind' => 'Queue reminders now', 'dispatch' => 'Send queued messages now'] as $act => $lbl) {
    form_open(url('sms', ['a' => $act]), ['class' => 'inline']); submit_btn($lbl, $act === 'dispatch' ? 'primary' : ''); form_close();
}
echo '</div></div></div>';

$rows = rows('SELECT o.*, c.full_name FROM sms_outbox o LEFT JOIN clients c ON c.id = o.client_id WHERE ' . branch_scope('o.branch_id', null) . ' ORDER BY o.id DESC LIMIT 100');
echo '<div class="card"><div class="card-h"><h2>History</h2><span class="muted">latest 100</span></div>';
data_table(['created_at' => ['When', 'dt'], 'event' => ['Event', fn($r) => e(Sms::EVENTS[$r['event']] ?? $r['event'])], 'full_name' => 'Client', 'phone' => 'Phone', 'message' => 'Message', 'status' => ['Status', 'badge'], 'error' => 'Note'],
    $rows, ['class' => 'nofilter', 'empty' => 'No messages yet.']);
echo '</div>';
