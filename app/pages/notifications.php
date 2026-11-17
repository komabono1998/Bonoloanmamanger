<?php
$title = 'Notifications';
$tab = get('tab', 'mine');
$a = get('a');
$canClients = can_any('loan.view|client.view|settings.manage');
if ($a === 'read') post_action(function () { Notify::markRead((int)get('id')); return ['', url('notifications')]; });
if ($a === 'readall') post_action(function () { Notify::markAllRead(); return ['All notifications marked as read.', url('notifications')]; });
if ($tab === 'clients' && !$canClients) $tab = 'mine';

page_head('Notifications', '', 'What needs your attention, and the history of every message sent to clients.');
tabs(['mine' => 'My notifications'] + ($canClients ? ['clients' => 'Client messages'] : []), $tab);

if ($tab === 'mine') {
    $n = Notify::unread();
    echo '<div class="card"><div class="card-h"><h2>My notifications</h2>';
    if ($n) { form_open(url('notifications', ['a' => 'readall']), ['class' => 'inline']); submit_btn('Mark all as read'); form_close(); }
    echo '</div>';
    $items = rows('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 200', [uid()]);
    data_table(['created_at' => ['When', 'dt'], 'kind' => ['Type', fn($r) => e(Notify::KINDS[$r['kind']] ?? $r['kind'])], 'title' => ['Notice', fn($r) => ($r['read_at'] ? '' : '<b>') . e($r['title']) . ($r['read_at'] ? '' : '</b>') . '<br><small class="muted">' . e($r['body']) . '</small>'],
        'go' => ['', fn($r) => $r['url'] ? '<a class="btn sm primary" href="' . e(Notify::href($r['url'])) . '">Open</a>' : ''],
        'read_at' => ['Read', fn($r) => $r['read_at'] ? e(fmt_dt($r['read_at'])) : badge('Pending')]], $items, ['empty' => 'Nothing yet. You will be told here when something needs you.', 'class' => 'nofilter']);
    echo '</div>';
} else {
    $ch = get('channel'); $st = get('status'); $from = get('from') ?: date('Y-m-d', strtotime('-30 days')); $to = get('to') ?: today();
    $sms = rows("SELECT 'SMS' AS channel, o.created_at, o.event, o.phone AS sent_to, o.message, o.status, o.error, c.full_name, o.sent_at FROM sms_outbox o LEFT JOIN clients c ON c.id = o.client_id WHERE " . branch_scope('o.branch_id') . ' AND substr(o.created_at,1,10) BETWEEN ? AND ? ORDER BY o.id DESC LIMIT 500', [$from, $to]);
    $mail = rows("SELECT 'Email' AS channel, o.created_at, o.event, o.to_email AS sent_to, o.subject || ': ' || o.body AS message, o.status, o.error, COALESCE(c.full_name, u.full_name) AS full_name, o.sent_at FROM email_outbox o LEFT JOIN clients c ON c.id = o.client_id LEFT JOIN users u ON u.id = o.user_id WHERE o.event LIKE 'client\_%' ESCAPE '\' AND " . branch_scope('o.branch_id') . ' AND substr(o.created_at,1,10) BETWEEN ? AND ? ORDER BY o.id DESC LIMIT 500', [$from, $to]);
    $all = array_merge($sms, $mail);
    usort($all, fn($x, $y) => strcmp($y['created_at'], $x['created_at']));
    if ($ch !== '') $all = array_values(array_filter($all, fn($r) => $r['channel'] === $ch));
    if ($st !== '') $all = array_values(array_filter($all, fn($r) => $r['status'] === $st));
    filter_bar(['from' => ['label' => 'From', 'type' => 'date'], 'to' => ['label' => 'To', 'type' => 'date'], 'channel' => ['label' => 'Channel', 'type' => 'select', 'options' => ['SMS' => 'SMS', 'Email' => 'Email']],
        'status' => ['label' => 'Status', 'type' => 'select', 'options' => array_combine(['Queued', 'Sent', 'Logged', 'Failed', 'Skipped'], ['Queued', 'Sent', 'Logged', 'Failed', 'Skipped'])]],
        ['from' => $from, 'to' => $to, 'channel' => $ch, 'status' => $st], 'notifications', ['tab' => 'clients']);
    echo '<div class="card"><h2>Messages sent to clients</h2>';
    data_table(['created_at' => ['When', 'dt'], 'channel' => 'Channel', 'event' => ['Event', fn($r) => e(Sms::EVENTS[preg_replace('/^client_/', '', $r['event'])] ?? $r['event'])], 'full_name' => 'Client', 'sent_to' => 'To', 'message' => 'Message', 'status' => ['Status', 'badge'], 'error' => 'Note'],
        $all, ['empty' => 'No messages in this period.', 'class' => 'nofilter']);
    echo '<p class="muted">The history is kept permanently and cannot be deleted.</p></div>';
}
