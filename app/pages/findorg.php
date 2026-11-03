<?php
/** Public: "I forgot my organisation code" or "I am signing in from a new device". E-mails the person the codes of the organisations their address belongs to. */
$title = 'Find my organisation';
post_action(function () {
    $email = trim((string)post('email'));
    if (Tenancy::lookupAllowed() && ($orgs = Tenancy::orgsForEmail($email))) {
        $list = ''; foreach ($orgs as [$n, $c]) $list .= '<li><b>' . e($n) . '</b> &mdash; code: <b>' . ($c === '' ? 'leave blank' : e($c)) . '</b> &nbsp; <a href="' . e(app_url('login', $c === '' ? [] : ['org' => $c])) . '">Sign in</a></li>';
        try { send_mail($email, 'Your organisation sign-in code', mail_template('Your organisation code', '<p>This is where your account is:</p><ul>' . $list . '</ul><p>On the sign-in page type the code, then your own username (or this email address) and password.</p>')); } catch (Throwable $e) { error_log('Find org mail: ' . $e->getMessage()); }
    }
    return ['If that address belongs to a user, an email with the organisation code and a sign-in link has been sent.', url('login')];   // always the same answer: nobody can use this to find out who has an account
});
?>
<div class="card">
  <img class="sys-logo" src="<?= e(asset('bono-logo.png')) ?>" alt="Bono Loan Management System">
  <h1 style="text-align:center">Find my organisation</h1>
  <p class="muted" style="text-align:center">Signing in from a new phone or computer, or forgot your organisation code? Enter the email address on your account and we will email you the code and a sign-in link.</p>
  <?php form_open(null) ?>
    <?php field('email', 'Email address on your account', ['type' => 'email', 'required' => true, 'attrs' => 'autofocus autocomplete="email"']); ?>
    <div class="form-actions"><?php submit_btn('Email me my organisation code', 'primary') ?> <a class="btn" href="<?= e(url('login')) ?>">Back to sign in</a></div>
  <?php form_close() ?>
  <p class="muted" style="text-align:center;font-size:.85rem">No email on your account? Ask your administrator: the code is shown in their menu, under <b>Organisation code</b>.</p>
</div>
