<?php
$title = 'Sign in';

function finish_login(): void
{
    $to = $_SESSION['after_login'] ?? '';
    unset($_SESSION['after_login']);
    try { Backup::autoIfDue(); } catch (Throwable $e) { error_log($e); }
    if (can('settings.manage') && setting('setup_seen') !== '1') redirect(url('start'));   // a new organisation's administrator starts at the guide, once
    $ok = $to && str_starts_with($to, '/') && !str_starts_with($to, '//') && str_contains($to, 'index.php') && !str_contains($to, 'p=login') && !str_contains($to, 'p=logout');
    redirect($ok ? $to : url('home'));   // sign-in opens the home screen
}

$mfaStep = !empty($_SESSION['mfa_uid']) && ($_SESSION['mfa_tenant'] ?? '') === tenant_slug() && time() - (int)($_SESSION['mfa_started'] ?? 0) <= 300;
$fresh = !is_installed();   // first installation: no organisation exists yet
if (is_post()) {
    try {
        csrf_check();
        if ($fresh) throw new AppError('No organisation has been set up on this system yet. Choose "Set up a new organisation" below.');
        if (trim((string)post('org')) !== '' && !empty($GLOBALS['__tenant_unknown'])) throw new AppError('There is no organisation with the code "' . trim((string)post('org')) . '". This page belongs to the system at ' . ($_SERVER['HTTP_HOST'] ?? 'this address') . ', whose main organisation is ' . business_name() . ' (' . Tenancy::primaryCode() . '). A code from a different installation, on another address, only works on that address. Check the code, or clear the box to sign in to ' . business_name() . '.');
        if (post('step') === 'mfa') {
            if (verify_mfa_login((string)post('code'))) finish_login();
            flash('error', 'That code is not valid. Check the time on your phone or use a recovery code.');
            redirect(url('login'));
        }
        unset($_SESSION['mfa_uid']);
        if (tenant()) Tenancy::adoptOwnCode(tenant());
        if (tenant() && ($m = Tenancy::recordMatches(tenant())) === false) throw new AppError('This organisation\'s record does not match its code. Ask your administrator to check it under Administration \u2192 Organisations.');
        $r = attempt_login(post('username'), $_POST['password'] ?? '');
        if ($r === 'fail' && trim((string)post('org')) === '' && str_contains((string)post('username'), '@') && Tenancy::emailDiscovery()) {
            $hits = Tenancy::organisationsForCredentials((string)post('username'), $_POST['password'] ?? '');
            if (count($hits) > 1) throw new AppError('Your email address is used in more than one organisation: ' . implode(', ', array_map(fn($t) => $t['name'] . ' (' . $t['org_code'] . ')', $hits)) . '. Type the organisation code of the one you want, then sign in again.');
            if (count($hits) === 1) {
                tenant_use($hits[0]);
                setcookie('bono_org', $hits[0]['slug'], ['expires' => time() + 86400 * 365, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => request_is_https()]);
                $r = attempt_login(post('username'), $_POST['password'] ?? '');
            }
        }
        if ($r === 'ok') finish_login();
        if ($r === 'mfa') redirect(url('login'));
        flash('error', 'Incorrect username or password.');
    } catch (AppError $e) {
        flash('error', $e->getMessage());
    }
    redirect(url('login', trim((string)post('org')) !== '' && !empty($GLOBALS['__tenant_unknown']) ? ['org' => trim((string)post('org'))] : []));
}
?>
<?php
// A cloud service serves many organisations: the sign-in page names none of them until one is chosen (a code typed, or remembered on this device).
$multi = !$fresh && (Tenancy::enabled() || (bool)Tenancy::all());
$badLink = !is_post() && trim((string)get('org')) !== '' && !empty($GLOBALS['__tenant_unknown']);   // a mistyped or switched-off link names nobody
$neutral = $multi && ($badLink || (!organisation_remembered() && trim((string)get('org')) === ''));
?>
<div class="card login-card">
  <?= animated_logo() ?>
  <?php if ($fresh || $neutral): ?><h1 style="text-align:center">Sign in</h1>
  <?php if ($neutral && !$mfaStep): ?><p class="muted" style="text-align:center;margin-top:-.4rem">Enter your organisation code, then your own username and password.</p><?php endif; ?>
  <?php else: ?><h1 style="text-align:center"><?php if (logo_url()): ?><img src="<?= e(logo_url()) ?>" alt="" class="inst-logo"><?php endif; ?><?= e(business_name()) ?></h1><?php endif; ?>
  <?php if ($badLink && empty($_SESSION['flash'])): ?><div class="notice">This sign-in link is not recognised. Check it with the person who sent it, or enter your organisation name or code.</div><?php endif; ?>
  <?php if ($mfaStep): ?>
    <p class="muted" style="text-align:center">Enter the 6-digit code from your authenticator app (or a recovery code).</p>
    <?php form_open(null) ?>
      <?php field('step', '', ['type' => 'hidden', 'value' => 'mfa']); ?>
      <?php field('code', 'Authentication code', ['required' => true, 'attrs' => 'autofocus autocomplete="one-time-code" inputmode="numeric"']); ?>
      <div class="form-actions"><?php submit_btn('Verify', 'primary') ?> <a class="btn" href="<?= e(url('login')) ?>?cancel=1">Cancel</a></div>
    <?php form_close() ?>
    <?php if (get('cancel')) { unset($_SESSION['mfa_uid']); redirect(url('login')); } ?>
  <?php else: ?>
    <?php form_open(null, ['attrs' => 'class="login-form"']) ?>
      <?php $orgShown = !$fresh && $neutral;   // once the device knows its organisation, nobody types a code ?>
      <?php if (!$fresh): ?>
        <div id="org-field"<?= $orgShown ? '' : ' hidden' ?>>
          <label for="lf-org">Organisation name or code :</label>
          <input id="lf-org" type="text" name="org" value="<?= e(tenant() ? org_code() : (string)get('org')) ?>" placeholder="<?= $neutral ? 'Your organisation name, or its code' : 'e.g. ' . e(Tenancy::primaryCode() ?: 'ABC-7KQ3') . '  (or leave blank for ' . e(business_name_primary()) . ')' ?>" autocapitalize="none" spellcheck="false" autocomplete="organization"<?= $orgShown ? '' : ' disabled' ?>>
          <small class="muted">Type your organisation name, or the code it gave you (like <b>ABC-7KQ3</b>). Or just use your email address and password below. This device will remember your organisation.</small>
        </div>
        <?php if ($neutral && Tenancy::listVisible() && count($dir = Tenancy::directory()) > 1): ?>
          <div class="org-switch"><button type="button" class="linkbtn" data-org-list><?= icon('layers', 14) ?> Show organisation codes</button></div>
          <div id="org-list" class="org-list" hidden>
            <?php foreach ($dir as [$on, $oc]): ?><button type="button" data-org-pick="<?= e($oc) ?>"><b><?= e($on) ?></b><code><?= $oc === '' ? 'leave blank' : e($oc) ?></code></button><?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if ($neutral): ?><div class="org-switch"><a href="<?= e(url('findorg')) ?>"><?= icon('mail', 14) ?> Forgot your organisation code? Email it to me</a></div><?php endif; ?>
        <?php if (!$orgShown && !$neutral && $multi): ?><div class="org-switch"><span class="muted">Not with <?= e(business_name()) ?>?</span> <button type="button" class="linkbtn" data-org-toggle><?= icon('building', 14) ?> Sign in to a different organisation</button></div><?php endif; ?>
      <?php endif; ?>
      <label for="lf-user">Username :</label>
      <input id="lf-user" type="text" name="username" placeholder="Username, email or Staff ID" required autofocus autocomplete="username" value="<?= e((string)old('username', '')) ?>">
      <label for="lf-pass">Password :</label>
      <div class="pw-wrap"><input id="lf-pass" type="password" name="password" placeholder="Password" required autocomplete="current-password"><button type="button" class="pw-toggle" data-toggle-pw aria-label="Show or hide the password"><?= icon('eye', 18) ?></button></div>
      <?php if (!$fresh): ?><div class="login-links"><a href="<?= e(url('forgot')) ?>">Forgot Password ?</a></div><?php endif; ?>
      <div class="login-go"><button class="btn-navy" type="submit">Sign In</button></div>
    <?php form_close() ?>
    <?php if ($fresh || Tenancy::enabled()): ?><div class="org-cta"><span>New here?</span><a class="btn<?= $fresh ? ' primary' : '' ?>" href="<?= e($fresh ? url('setup') : url('register')) ?>"><?= icon('building', 16) ?> Set up a new organisation</a></div><?php endif; ?>
  <?php endif; ?>
  <div class="login-foot"><span><?= icon('lock', 13) ?> <?= request_is_https() ? 'Secure connection' : 'Local connection' ?></span><span class="by">Powered by <img src="<?= e(asset('loanbridge-mark.png')) ?>" alt=""> <b>Loan Bridge</b></span></div>
</div>
