<?php
/**
 * Simple loan process, step 1: the whole application on one form. Included by pages/loans.php (new/edit) when Settings ->
 * Lending -> Loan process is "Simple". In scope: $l (loan or []), $id, $cid, $client.
 */
$v = fn($k, $d = '') => $l[$k] ?? $d;
$rate = (float)setting('interest_rate_pct');
$needs = [];
foreach (Workflow::requiredDocs() as $k) {
    // only list what this client is still missing
    if ($cid && val("SELECT COUNT(*) FROM attachments WHERE kind = ? AND entity_type = 'client' AND entity_id = ? AND verify_status = 'Verified'", [$k, $cid])) continue;
    $needs[] = Workflow::KYC_KINDS[$k] . ($cid ? ' (upload or verify it on the client profile)' : ' (verified)');
}
if ($client && $client['kyc_status'] !== 'Verified') $needs[] = 'verified client KYC';
if (Workflow::minGuarantors() > 0) $needs[] = Workflow::minGuarantors() . ' verified guarantor' . (Workflow::minGuarantors() > 1 ? 's' : '');
if (Workflow::collateralPolicy() === 'required') $needs[] = 'accepted security';
?>
<ol class="qflow" aria-label="Loan process">
  <li class="on"><span>1</span> Apply</li><li><span>2</span> Approve</li><li><span>3</span> Pay out</li>
</ol>
<?php if ($needs): ?>
<p class="muted qneeds">Before it can be approved this loan needs: <?= e(implode(' · ', $needs)) ?>. You can add these after saving.</p>
<?php endif; ?>
<div class="card">
<?php form_open(url('loans', ['a' => 'save', 'id' => $id ?: ''])); ?>
<input type="hidden" name="quick" value="1">
<input type="hidden" name="application_date" value="<?= e($v('application_date', reporting_date())) ?>">
<?php
if ($id) {
    echo '<div class="fld span4"><label>Client</label><div style="padding:.5rem 0;font-weight:600">' . e($l['client_name']) . ' · ' . e($l['client_no']) . '</div></div>';
    echo '<input type="hidden" name="client_id" value="' . (int)$cid . '">';
} else {
    echo '<div class="fld span4 client-pick" data-lookup="' . e(url('clientlookup')) . '"><label for="client_q">Client <b class="req">*</b></label>';
    if ($client) {
        echo '<div class="client-chosen"><div><b>' . e($client['full_name']) . '</b> &middot; ' . e($client['client_no']) . ' &middot; ' . e($client['phone']) . ' &middot; KYC ' . badge($client['kyc_status']) . '</div>'
            . '<a class="btn sm" href="' . e(url('loans', ['a' => 'new'])) . '">Change</a></div>';
    } else {
        echo '<input type="search" id="client_q" data-client-q autocomplete="off" placeholder="Type a name, phone number, client ID or NIN"><div class="client-results" data-client-results hidden></div>'
            . (can('client.manage') ? '<small>New client? <a href="' . e(url('clients', ['a' => 'new'])) . '">Register them first</a>.</small>' : '');
    }
    echo '<input type="hidden" name="client_id" value="' . (int)$cid . '"></div>';
}
field('amount_requested', 'How much? (UGX)', ['type' => 'money', 'value' => $v('amount_requested'), 'required' => true, 'attrs' => 'data-q-amount']);
field('period_months', 'For how many months?', ['type' => 'number', 'value' => $v('period_months', setting('loan_period_months')), 'attrs' => 'min="1" max="60" data-q-months', 'required' => true]);
field('frequency', 'Pays back', ['type' => 'select', 'options' => ['monthly' => 'Monthly', 'weekly' => 'Weekly', 'daily' => 'Daily'], 'value' => $v('frequency', setting('repayment_frequency'))]);
field('purpose', 'What is the loan for?', ['value' => $v('purpose'), 'required' => true, 'placeholder' => 'e.g. Stock for the shop', 'attrs' => 'list="q-purposes"']);
echo '<datalist id="q-purposes"><option value="Business stock"><option value="School fees"><option value="Farming inputs"><option value="Building / renovation"><option value="Medical"><option value="Asset purchase"></datalist>';
field('monthly_income', 'Monthly income (UGX)', ['type' => 'money', 'value' => $v('monthly_income', $client['monthly_income'] ?? ''), 'attrs' => 'data-q-income', 'help' => 'Used to check the client can afford it.']);
field('monthly_expenses', 'Monthly expenses (UGX)', ['type' => 'money', 'value' => $v('monthly_expenses', $client['monthly_expenses'] ?? ''), 'attrs' => 'data-q-expenses']);
?>
<div class="fld span2 qafford" data-q-afford data-rate="<?= e((string)$rate) ?>" aria-live="polite"></div>
<details class="full qmore"<?= ($v('officer_comments') || $v('security_offered') || $v('existing_loans_info')) ? ' open' : '' ?>><summary>More details (optional)</summary><div class="form">
<?php
field('requested_disb_date', 'Wanted by', ['type' => 'date', 'value' => $v('requested_disb_date')]);
field('existing_debt', 'Other debts (UGX)', ['type' => 'money', 'value' => $v('existing_debt', $client['other_debt'] ?? 0)]);
field('security_offered', 'Security offered', ['value' => $v('security_offered'), 'span' => 2]);
field('existing_loans_info', 'Other loans', ['value' => $v('existing_loans_info'), 'span' => 2]);
field('officer_comments', 'Your comments', ['type' => 'textarea', 'value' => $v('officer_comments'), 'span' => 4]);
?>
</div></details>
<div class="form-actions">
  <button type="submit" class="btn primary" name="send" value="1">Send for approval</button>
  <button type="submit" class="btn" name="send" value="0">Save draft</button>
  <a class="btn ghost" href="<?= e($id ? url('loan', ['id' => $id]) : url('loans')) ?>">Cancel</a>
</div>
<?php form_close(); ?>
</div>
<script>
(function () {
  var box = document.querySelector('[data-q-afford]'); if (!box) return;
  var f = box.closest('form'), rate = parseFloat(box.getAttribute('data-rate')) || 0;
  function n(sel) { var i = f.querySelector(sel); return i ? parseInt(String(i.value).replace(/[^0-9]/g, ''), 10) || 0 : 0; }
  function fmt(x) { return 'UGX ' + Math.round(x).toLocaleString('en-US'); }
  function upd() {
    var p = n('[data-q-amount]'), m = n('[data-q-months]'), inc = n('[data-q-income]'), exp = n('[data-q-expenses]');
    if (!p || !m) { box.innerHTML = ''; box.className = 'fld span2 qafford'; return; }
    var inst = p * (1 + rate / 100 * m) / m, disp = inc - exp, txt = 'About <b>' + fmt(inst) + '</b> a month';
    var cls = '';
    if (inc > 0) {
      if (disp <= 0) { txt += ' · expenses are higher than income'; cls = 'bad'; }
      else if (inst > disp) { txt += ' · more than the ' + fmt(disp) + ' left each month'; cls = 'bad'; }
      else { txt += ' · ' + Math.round(inst * 100 / disp) + '% of the ' + fmt(disp) + ' left each month'; cls = inst > disp * 0.7 ? 'warn' : 'ok'; }
    }
    box.innerHTML = txt; box.className = 'fld span2 qafford ' + cls;
  }
  f.addEventListener('input', upd); upd();
})();
</script>
