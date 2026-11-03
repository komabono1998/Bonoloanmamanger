<?php
/** Bank and mobile-money reconciliation: upload a statement, match it to the system's own record, sign off. */
$title = 'Bank & Mobile Reconciliation';
$manage = can('till.reconcile');
$accId = (int)get('account');
$a = get('a');
$back = url('bankrecon', ['account' => $accId]);

if ($a === 'upload') post_action(function () use ($accId, $back) {
    must(!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name']), 'Choose the statement file (CSV) to upload.');
    $fh = fopen($_FILES['file']['tmp_name'], 'r');
    must($fh !== false, 'The file could not be read.');
    $first = (string)fgets($fh); rewind($fh);
    $delim = substr_count($first, ';') > substr_count($first, ',') ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');
    $rows = (function () use ($fh, $delim) { while (($r = fgetcsv($fh, 0, $delim)) !== false) yield $r; })();
    $lines = BankRecon::parse($rows);
    fclose($fh);
    $closing = trim($_POST['closing_balance'] ?? '') === '' ? null : (int)preg_replace('/[^0-9-]/', '', $_POST['closing_balance']);
    BankRecon::importStatement($accId, $lines, (string)($_FILES['file']['name'] ?? ''), $closing);
    $n = BankRecon::autoMatch($accId);
    return [count($lines) . ' line(s) read; ' . $n . ' matched automatically.', $back];
}, $back);
if ($a === 'auto') post_action(fn() => [BankRecon::autoMatch($accId) . ' line(s) matched.', $back], $back);
if ($a === 'match') post_action(function () use ($back) { BankRecon::matchLine((int)($_POST['line'] ?? 0), (int)($_POST['movement'] ?? 0)); return ['Matched.', $back]; }, $back);
if ($a === 'ignore') post_action(function () use ($back) { BankRecon::ignoreLine((int)($_POST['line'] ?? 0), $_POST['note'] ?? ''); return ['Line set aside.', $back]; }, $back);
if ($a === 'reopen') post_action(function () use ($back) { BankRecon::reopenLine((int)($_POST['line'] ?? 0)); return ['Line re-opened.', $back]; }, $back);
if ($a === 'signoff') post_action(function () use ($accId, $back) { BankRecon::signOff($accId, $_POST['note'] ?? ''); return ['Reconciliation signed off.', $back]; }, $back);

// ------------------------------------------------------------------ overview of accounts
if (!$accId) {
    page_head('Bank & Mobile Reconciliation', '', 'Compare each bank and mobile-money account with its statement.');
    $accs = BankRecon::accounts();
    if (!$accs) { echo '<div class="notice info">There are no bank or mobile-money accounts yet. Add them under Cashier &amp; Till &rarr; Safe, bank &amp; mobile accounts.</div>'; return; }
    $rows = [];
    foreach ($accs as $x) { $p = BankRecon::position((int)$x['id']); $rows[] = $x + ['book' => $p['book'], 'stmt' => $p['statement_balance'], 'diff' => $p['diff'], 'open' => $p['unmatched_stmt_n'], 'ubook' => $p['unmatched_book_n'],
        'ok' => $p['last_signoff'] ? fmt_date($p['last_signoff']['as_at']) : 'never']; }
    echo '<div class="card">';
    data_table(['branch_name' => 'Branch', 'name' => 'Account', 'type' => ['Type', fn($r) => e($r['type'] === 'bank' ? 'Bank' : 'Mobile money')], 'book' => ['Books', 'money'], 'stmt' => ['Latest statement', 'money'], 'diff' => ['Difference', 'money'],
        'open' => ['Lines to resolve', 'num'], 'ubook' => ['Not on statement', 'num'], 'ok' => 'Last signed off'], $rows, ['class' => 'nofilter', 'link' => fn($r) => url('bankrecon', ['account' => $r['id']])]);
    echo '</div>';
    return;
}

// ------------------------------------------------------------------ one account
$acc = BankRecon::account($accId);
$p = BankRecon::position($accId);
page_head($acc['name'], btn('All accounts', url('bankrecon')), ($acc['type'] === 'bank' ? 'Bank account' : 'Mobile-money account') . ' · ' . $acc['branch_name']);
$tone = $p['unexplained'] === null ? '' : ($p['unexplained'] === 0 ? 'ok' : 'bad');
echo '<div class="kpis">' . kpi('Books say', ugx($p['book']), 'balance of this account in the system')
    . kpi('Statement says', $p['statement_balance'] === null ? '—' : ugx($p['statement_balance']), $p['statement'] ? 'as at ' . fmt_date($p['statement']['date_to']) : 'upload a statement')
    . kpi('Difference', $p['diff'] === null ? '—' : ugx($p['diff']), 'statement minus books')
    . kpi('Statement lines to resolve', num($p['unmatched_stmt_n']), ugx($p['unmatched_stmt_sum']) . ' not matched', $p['unmatched_stmt_n'] ? 'warn' : 'ok')
    . kpi('In books, not on statement', num($p['unmatched_book_n']), ugx($p['unmatched_book_sum']), $p['unmatched_book_n'] ? 'warn' : '')
    . kpi('Unexplained', $p['unexplained'] === null ? '—' : ugx($p['unexplained']), 'must be 0 to sign off', $tone) . '</div>';
if ($p['last_signoff']) echo '<p class="muted">Last signed off as at ' . e(fmt_date($p['last_signoff']['as_at'])) . ' by ' . e($p['last_signoff']['full_name']) . ' on ' . e(fmt_dt($p['last_signoff']['signed_at'])) . '.</p>';

if ($manage) {
    echo '<div class="grid g2"><div class="card"><h2>Upload a statement</h2><p class="muted">A CSV file with a header row: a Date column, and either Amount (money out negative) or Credit and Debit columns. Description and Reference columns help matching. Lines already uploaded are not added twice.</p>';
    form_open(url('bankrecon', ['account' => $accId, 'a' => 'upload']), ['upload' => true]);
    field('file', 'Statement (CSV)', ['type' => 'file', 'accept' => 'accept=".csv,text/csv,text/plain"', 'span' => 2]);
    field('closing_balance', 'Closing balance on the statement (UGX)', ['type' => 'money', 'span' => 2]);
    echo '<div class="form-actions">'; submit_btn('Upload and match'); echo '</div>'; form_close();
    echo '</div><div class="card"><h2>Match and sign off</h2><p class="muted">Matching pairs a statement line with the same amount in the books: same reference first, otherwise the nearest date within 5 days.</p><div class="btn-row">';
    form_open(url('bankrecon', ['account' => $accId, 'a' => 'auto']), ['class' => 'inline']); submit_btn('Match automatically'); form_close();
    echo '</div>';
    form_open(url('bankrecon', ['account' => $accId, 'a' => 'signoff']));
    field('note', 'Sign-off note (optional)', ['span' => 2]);
    echo '<div class="form-actions">'; submit_btn('Sign off reconciliation', 'primary', $p['unexplained'] === 0 && !$p['unmatched_stmt_n'] ? '' : 'disabled title="Resolve every line and clear the difference first"'); echo '</div>'; form_close();
    echo '</div></div>';
}

// statement lines still to resolve
$un = rows("SELECT * FROM bank_statement_lines WHERE account_id = ? AND status = 'Unmatched' ORDER BY line_date, id", [$accId]);
$book = BankRecon::unmatchedBook($accId);
echo '<div class="card"><h2>Statement lines to resolve</h2>';
if (!$un) echo '<p class="muted">Every statement line is matched or set aside.</p>';
else {
    echo '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>Date</th><th>Description</th><th>Reference</th><th class="r">Amount</th><th>Match with an entry in the books, or set aside</th></tr></thead><tbody>';
    foreach ($un as $l) {
        echo '<tr><td>' . e(fmt_date($l['line_date'])) . '</td><td>' . e($l['description']) . '</td><td>' . e($l['reference']) . '</td><td class="r">' . ($l['amount'] < 0 ? '−' : '') . e(num(abs($l['amount']))) . '</td><td>';
        if ($manage) {
            $cand = array_filter($book, fn($m) => (int)$m['amount'] === (int)$l['amount']);
            if ($cand) {
                echo '<form method="post" action="' . e(url('bankrecon', ['account' => $accId, 'a' => 'match'])) . '" class="inline-decision">' . csrf_field() . '<input type="hidden" name="line" value="' . (int)$l['id'] . '"><select name="movement" aria-label="Entry in the books">';
                foreach ($cand as $m) echo '<option value="' . (int)$m['id'] . '">' . e(fmt_date($m['business_date']) . ' · ' . ($m['reference'] ?: $m['description'] ?: $m['category'])) . '</option>';
                echo '</select> <button class="btn sm primary" type="submit">Match</button></form>';
            } else echo '<span class="muted">Nothing in the books with this amount. </span>';
            echo '<form method="post" action="' . e(url('bankrecon', ['account' => $accId, 'a' => 'ignore'])) . '" class="inline-decision">' . csrf_field() . '<input type="hidden" name="line" value="' . (int)$l['id'] . '"><input type="text" name="note" placeholder="Reason, e.g. bank charge" aria-label="Reason"> <button class="btn sm" type="submit">Set aside</button></form>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
}
echo '</div>';

echo '<div class="card"><h2>In the books, not yet on the statement</h2>';
data_table(['business_date' => ['Date', 'date'], 'description' => 'Description', 'reference' => 'Reference', 'category' => 'Type', 'amount' => ['Amount', 'money']], $book, ['class' => 'nofilter', 'empty' => 'Everything in the books appears on a statement.']);
echo '</div>';

$done = rows("SELECT * FROM bank_statement_lines WHERE account_id = ? AND status <> 'Unmatched' ORDER BY line_date DESC, id DESC LIMIT 60", [$accId]);
echo '<div class="card"><div class="card-h"><h2>Matched and set aside</h2><span class="muted">latest 60</span></div>';
data_table(['line_date' => ['Date', 'date'], 'description' => 'Description', 'reference' => 'Reference', 'amount' => ['Amount', 'money'], 'status' => ['Status', 'badge'], 'match_kind' => 'How', 'note' => 'Note'], $done, ['class' => 'nofilter', 'empty' => 'Nothing yet.']);
echo '</div>';
$sts = rows('SELECT s.*, u.full_name FROM bank_statements s LEFT JOIN users u ON u.id = s.uploaded_by WHERE s.account_id = ? ORDER BY s.id DESC LIMIT 12', [$accId]);
echo '<div class="card"><h2>Statements uploaded</h2>';
data_table(['uploaded_at' => ['Uploaded', 'dt'], 'filename' => 'File', 'date_from' => ['From', 'date'], 'date_to' => ['To', 'date'], 'line_count' => ['Lines', 'num'], 'closing_balance' => ['Closing balance', 'money'], 'full_name' => 'By'], $sts, ['class' => 'nofilter', 'empty' => 'No statements yet.']);
echo '</div>';
