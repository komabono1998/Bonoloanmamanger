<?php
/**
 * Organisations (platform administration, main organisation only): create organisations, see every code and sign-in link,
 * switch organisations on or off, e-mail a code to someone, and choose how people find their organisation when they sign in.
 */
$title = 'Organisations';
require_perm('settings.manage');
must(!tenant(), 'Organisations are managed from the main organisation. Sign in to it with a blank organisation code.');
$a = get('a');
Tenancy::ensureCodes();   // every organisation has its code, and its own database carries the same one

/** Run something inside another organisation without losing the signed-in administrator. */
$within = function (array $t, callable $fn) {
    $keepUser = $GLOBALS['__user'] ?? null; $keepSess = $_SESSION;
    try { tenant_use($t); return $fn(); } finally { tenant_use(null); $GLOBALS['__user'] = $keepUser; $_SESSION = $keepSess; reset_user_caches(); }
};

if ($a === 'options') post_action(function () {
    foreach (['allow_org_registration', 'show_org_list'] as $k) { $v = (string)post($k); must(in_array($v, ['', '0', '1'], true), 'Choose one of the listed options.'); set_setting($k, $v, uid()); }
    set_setting('email_org_discovery', !empty($_POST['email_org_discovery']) ? '1' : '0', uid());
    return ['Sign-in options saved.', url('organisations')];
});

if ($a === 'create') post_action(function () use ($within) {
    $keepUser = $GLOBALS['__user'] ?? null; $keepSess = $_SESSION;
    try {
        $slug = Tenancy::create(clean(post('name')), strtolower(post('slug')) ?: Tenancy::slugFromName(post('name')), clean(post('full_name')), strtolower(post('username')), clean(post('email')), $_POST['password'] ?? '',
            clean(post('branch_name')) ?: 'Head Office', post('branch_code') ?: 'HQ', ['institution_type' => (string)post('institution_type')], true);
    } finally { $GLOBALS['__user'] = $keepUser; $_SESSION = $keepSess; reset_user_caches(); }
    audit('Organisation created', 'Administration', 'organisation', (string)Tenancy::find($slug)['org_code'], null, clean(post('name')) . ' (' . $slug . ')');
    $email = clean(post('email'));
    if ($email !== '' && mail_configured()) { try { send_mail($email, 'Your organisation code', mail_template('Your organisation is ready', '<p>Your sign-in code is <b>' . e((string)Tenancy::find($slug)['org_code']) . '</b>. Sign in with the username your administrator gave you and choose your own password.</p>', 'Sign in', app_url('login', ['org' => (string)Tenancy::find($slug)['org_code']]))); } catch (Throwable $e) { error_log($e->getMessage()); } }
    return [null, url('organisations', ['created' => $slug])];
});

if ($a === 'status') post_action(function () {
    $t = row('SELECT * FROM tenants WHERE id = ?', [(int)get('id')]);
    must($t && in_array($t['status'], ['active', 'inactive'], true), 'Organisation not found.');
    $to = $t['status'] === 'active' ? 'inactive' : 'active';
    q('UPDATE tenants SET status = ? WHERE id = ?', [$to, $t['id']]);
    audit($to === 'active' ? 'Organisation activated' : 'Organisation deactivated', 'Administration', 'organisation', $t['org_code'], $t['status'], $to, clean(post('reason')));
    return [$t['name'] . ($to === 'active' ? ' can sign in again.' : ' is switched off: nobody in it can sign in until you switch it on again. Its data is kept.'), url('organisations')];
});

if ($a === 'mailcode') post_action(function () {
    $email = trim((string)post('email'));
    must(filter_var($email, FILTER_VALIDATE_EMAIL) !== false, 'Enter a valid email address.');
    $code = (string)post('slug');
    $t = Tenancy::resolve($code);
    $isMain = !$t && Tenancy::isMainInput($code);
    $name = $t ? $t['name'] : ($isMain ? business_name() : '');
    must($name !== '', 'Choose an organisation.');
    $shown = $t ? $t['org_code'] : Tenancy::primaryCode();
    $ok = send_mail($email, 'Your organisation code', mail_template('Your organisation code', '<p><b>' . e($name) . '</b></p><p>Sign-in code: <b>' . e($shown) . '</b></p>', 'Sign in', app_url('login', ['org' => $shown])));
    audit('Organisation code e-mailed', 'Administration', 'organisation', $shown, null, $email);
    return [$ok || !mail_configured() ? 'The code was sent' . (mail_configured() ? '.' : ' (email is not set up yet, so it was written to the mail log).') : 'The mail server did not accept the message.', url('organisations')];
});

page_head('Organisations', '', 'Every organisation on this system has its own private data, users and settings. Create one, share its code, or switch it off.');

// ---- just created: the code, big
if ($c = get('created')) {
    $t = Tenancy::find(strtolower($c));
    if ($t) {
        echo '<div class="card"><div class="notice info" style="text-align:center">Organisation <b>' . e($t['name']) . '</b> is ready. Its administrator must choose a new password at first sign-in.</div>';
        echo '<div class="org-code-card"><small>Organisation code</small><div class="org-code">' . e($t['org_code']) . '</div><button type="button" class="btn" data-copy="' . e($t['org_code']) . '">' . icon('clipboard', 15) . ' Copy code</button> <button type="button" class="btn" data-copy="' . e(app_url('login', ['org' => $t['org_code']])) . '">' . icon('layers', 15) . ' Copy sign-in link</button></div></div>';
    }
}

// ---- organisations and their codes
$rows = [['id' => 0, 'name' => business_name(), 'slug' => '', 'code' => Tenancy::primaryCode(), 'match' => true, 'status' => 'active', 'created_at' => (string)val('SELECT MIN(created_at) FROM users'), 'users' => (int)val("SELECT COUNT(*) FROM users WHERE status = 'active'"), 'admin' => (string)val("SELECT full_name FROM users WHERE role = 'System Administrator' ORDER BY id LIMIT 1")]];
foreach (Tenancy::all() as $t) {
    $info = $t['status'] === 'failed' ? ['users' => 0, 'admin' => ''] : $within($t, fn() => ['users' => (int)val("SELECT COUNT(*) FROM users WHERE status = 'active'"), 'admin' => (string)val("SELECT full_name FROM users WHERE role = 'System Administrator' ORDER BY id LIMIT 1")]);
    $rows[] = $t + $info + ['code' => $t['org_code'], 'match' => $t['status'] === 'failed' ? null : Tenancy::recordMatches($t)];
}
$active = count(array_filter($rows, fn($r) => $r['status'] === 'active'));
echo '<div class="kpis">' . kpi('Organisations', num(count($rows)), $active . ' active') . kpi('Self-registration', Tenancy::enabled() ? 'On' : 'Off', 'public "Set up a new organisation"', Tenancy::enabled() ? 'warn' : 'ok') . kpi('Code list on sign-in', Tenancy::listVisible() ? 'Shown' : 'Hidden', '', Tenancy::listVisible() ? 'warn' : 'ok')
    . kpi('Sign in with email alone', Tenancy::emailDiscovery() ? 'On' : 'Off') . '</div>';
echo '<div class="card"><h2>Organisations and their sign-in codes</h2>';
data_table(['name' => 'Organisation', 'code' => ['Organisation code', fn($r) => '<b>' . e($r['code']) . '</b> <button type="button" class="chip-copy" style="color:var(--brand-2)" data-copy="' . e($r['code']) . '" aria-label="Copy code">' . icon('clipboard', 13) . '</button>'],
    'match' => ['Database record', fn($r) => $r['match'] === null ? '<span class="muted">unreadable</span>' : ($r['match'] ? '<span class="ico-ok">&#10003;</span> matches' : '<span class="ico-bad">&#10007;</span> does not match')],
    'admin' => 'Administrator', 'users' => ['Active users', 'num'], 'created_at' => ['Created', 'dt'], 'status' => ['Status', 'badge'],
    'link' => ['Sign-in link', fn($r) => '<button type="button" class="btn sm" data-copy="' . e(app_url('login', ['org' => $r['code']])) . '">Copy link</button>'],
    'act' => ['', fn($r) => $r['id'] && in_array($r['status'], ['active', 'inactive'], true) ? '<form method="post" action="' . e(url('organisations', ['a' => 'status', 'id' => $r['id']])) . '" data-confirm="' . e(($r['status'] === 'active' ? 'Switch off ' : 'Switch on ') . $r['name'] . '?') . '" style="display:inline">' . csrf_field() . '<button class="btn sm ' . ($r['status'] === 'active' ? 'danger' : '') . '">' . ($r['status'] === 'active' ? 'Switch off' : 'Switch on') . '</button></form>' : '']],
    $rows, ['class' => 'nofilter']);
echo '</div>';

echo '<div class="grid g2"><div class="card"><h2>Create an organisation</h2><p class="muted">A new, separate workspace with its own database, first branch and administrator. The administrator must choose a new password at first sign-in. The organisation gets a unique, permanent code like <b>ABC-7KQ3</b>.</p>';
form_open(url('organisations', ['a' => 'create']));
field('name', 'Organisation name', ['required' => true, 'span' => 2, 'attrs' => 'data-slug-source']);
field('slug', 'Short name (optional)', ['help' => 'Used inside the system and in web addresses. The organisation code that staff type to sign in is generated for you, and is permanent.', 'attrs' => 'data-slug-target autocapitalize="none" spellcheck="false"']);
field('institution_type', 'Type of institution', ['type' => 'select', 'options' => Sacco::TYPES, 'value' => 'microfinance', 'span' => 2]);
field('branch_name', 'First branch', ['placeholder' => 'Head Office']); field('branch_code', 'Branch code', ['placeholder' => 'HQ']);
field('full_name', 'Administrator\'s full name', ['required' => true, 'span' => 2]);
field('username', 'Administrator username', ['required' => true]); field('email', 'Administrator email', ['type' => 'email', 'help' => 'The code is emailed here when email is set up.']);
field('password', 'Temporary password', ['type' => 'password', 'required' => true, 'attrs' => 'autocomplete="new-password"', 'help' => 'Upper and lower case, a number and a symbol. They change it at first sign-in.']);
echo '<div class="form-actions">'; submit_btn('Create organisation', 'primary'); echo '</div>'; form_close();
echo '</div><div class="card"><h2>How people sign in</h2>';
form_open(url('organisations', ['a' => 'options']));
$tri = ['' => 'Follow the server setting', '1' => 'On', '0' => 'Off'];
field('allow_org_registration', 'Let anyone set up a new organisation from the sign-in page', ['type' => 'select', 'options' => $tri, 'value' => Tenancy::platformSetting('allow_org_registration'), 'help' => 'Off is safest on the internet: only you create organisations, here.']);
field('show_org_list', 'Show the list of organisation codes on the sign-in page', ['type' => 'select', 'options' => $tri, 'value' => Tenancy::platformSetting('show_org_list'), 'help' => 'Anyone who opens the page can read it. Keep it Off on the internet.']);
field('email_org_discovery', 'Staff can sign in with their email and password alone (the system finds their organisation)', ['type' => 'checkbox', 'value' => Tenancy::emailDiscovery() ? '1' : '0', 'span' => 2]);
echo '<div class="form-actions">'; submit_btn('Save sign-in options'); echo '</div>'; form_close();
echo '<h3>Send a code by email</h3>';
form_open(url('organisations', ['a' => 'mailcode']));
$opts = [Tenancy::primaryCode() => business_name() . ' (' . Tenancy::primaryCode() . ')']; foreach (Tenancy::all() as $t) if ($t['status'] === 'active') $opts[$t['org_code']] = $t['name'] . ' (' . $t['org_code'] . ')';
field('slug', 'Organisation', ['type' => 'select', 'options' => $opts]); field('email', 'Send to', ['type' => 'email', 'required' => true]);
echo '<div class="form-actions">'; submit_btn('Email the code'); echo '</div>'; form_close();
echo '<p class="muted">Staff can also use <b>Forgot your organisation code?</b> on the sign-in page: it emails them the codes of the organisations their email address belongs to.</p></div></div>';
