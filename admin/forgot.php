<?php
/* "Forgot password?": see app/reset.php for how it is proved. */
require __DIR__ . '/../app/admin.php';
require_once __DIR__ . '/../app/reset.php';

if (admin()) redirect('settings.php#logins');
if (!row('SELECT id FROM admins LIMIT 1')) redirect('setup.php');

if (isset($_GET['again'])) { reset_end(); redirect('forgot.php'); }
$r = reset_now();
$a = $r && $r['admin_id'] ? row('SELECT * FROM admins WHERE id = ?', [(int) $r['admin_id']]) : null;
$by_key = isset($_GET['key']) && !$r;
$ready = mail_status()['ready'] || (string) cfg('MAIL_TRANSPORT', 'log') === 'log';
$error = '';
$email = '';
$gone = 'That code isn\'t right, or it is no longer good. After 5 wrong tries you need a new one.';

if (is_post()) {
    $action = (string) ($_POST['action'] ?? '');
    $email = strtolower(clean($_POST['email'] ?? '', 190));
    if (!csrf_ok()) $error = 'This form expired. Try again.';
    elseif (rate_limited('reset', 20, 3600)) $error = 'Too many attempts. Wait an hour and try again.';
    elseif ($action === 'start' && !$r) {
        if (!valid_email($email)) $error = 'Enter the email address you log in with.';
        elseif (!$ready) $error = 'No email account is connected to this dashboard yet, so no code can be sent.';
        elseif (rate_limited('reset_start', 5, 3600) || rate_limited('reset_mail', 4, 3600, $email) || rate_limited('reset_day', 10, 86400, $email)) $error = 'Too many codes were asked for. Wait an hour or more and try again.';
        else { reset_start($email); redirect('forgot.php'); }
    } elseif ($action === 'key' && !$r) {
        if (rate_limited('reset_key', 5, 3600) || rate_limited('reset_key_all', 20, 3600, 'everyone')) $error = 'Too many attempts. Wait an hour and try again.';
        elseif (reset_by_key($email, (string) ($_POST['key'] ?? ''))) redirect('forgot.php');
        else $error = 'That email and key don\'t match, or the key was used before.';
    } elseif ($action === 'code' && $r && in_array($r['stage'], ['email', 'app'], true)) {
        $code = (string) ($_POST['code'] ?? '');
        if ($r['stage'] === 'app') {
            if ($a && !rate_limited('login_code', 8, 900, 'admin ' . $a['id']) && twostep_check($a, $code)) { reset_proved($r); redirect('forgot.php'); }
            $error = 'That code isn\'t right, or it was used already. Type the newest one from your app.';
        } elseif (reset_try($r, 'email', $code) && $a) {
            reset_next($r, $a);
            redirect('forgot.php');
        } else $error = $gone;
    } elseif ($action === 'resend' && $r && $r['stage'] === 'email') {
        if (reset_send((int) $r['id'], $a)) flash('A new code is on its way. Use the newest one.');
        else flash('No more codes for now. Start again.', 'error');
        redirect('forgot.php');
    } elseif ($action === 'password' && $r && $r['stage'] === 'password' && $a) {
        $new = (string) ($_POST['password'] ?? '');
        $error = password_problem($new, $a);
        if ($error === '' && !hash_equals($new, (string) ($_POST['password2'] ?? ''))) $error = 'The two passwords don\'t match.';
        if ($error === '') {
            try {
                reset_finish($r, $a, $new);
                flash('Your password is changed. Log in with the new one.');
                redirect('login.php');
            } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
        }
    } else redirect('forgot.php'); // the page was open too long: where it stands now
    $r = reset_now();
}

$stage = $r['stage'] ?? ($by_key ? 'key' : 'start');
$titles = ['start' => 'Forgot your password?', 'key' => 'Use the hosting key', 'email' => 'Enter your code', 'app' => 'One more code', 'password' => 'Choose a new password'];
$step = ['start' => 1, 'key' => 1, 'email' => 2, 'app' => 2, 'password' => 3][$stage];
admin_head('Forgot password');
?>
<div class="login">
  <img src="img/logo.png" alt="Complete Drone Imagery" width="220" height="146">
  <h1><?= $titles[$stage] ?></h1>
  <ol class="proofs" aria-label="Step <?= $step ?> of 3"><?php foreach (['Your email', 'Code', 'New password'] as $i => $t): ?><li class="<?= $i + 1 < $step ? 'is-done' : ($i + 1 === $step ? 'is-now' : '') ?>"><?= $t ?></li><?php endforeach; ?></ol>
  <?php if ($error): ?><p class="flash flash-error" role="alert"><?= h($error) ?></p><?php endif; ?>
  <form method="post" class="card" action="forgot.php<?= $stage === 'key' ? '?key=1' : '' ?>">
    <?= csrf_field() ?>
    <?php if ($stage === 'start'): ?>
      <input type="hidden" name="action" value="start">
      <?php if (!$ready): ?><p class="flash flash-info">No email account is connected to this dashboard yet, so no code can be sent. Someone who can log in connects it under Notifications, Email account.</p><?php endif; ?>
      <?= input('email', $email, 'The email you log in with', ['type' => 'email', 'autocomplete' => 'username', 'required' => true, 'autofocus' => true, 'hint' => 'We email you a code of 6 digits.']) ?>
      <button class="btn" type="submit"<?= $ready ? '' : ' disabled' ?>>Email me a code</button>
    <?php elseif ($stage === 'key'): ?>
      <input type="hidden" name="action" value="key">
      <?php if (!reset_key_set()): ?><p>For when no email can reach you. Whoever runs the hosting adds <strong>ADMIN_RESET_KEY</strong>, a new phrase of at least 20 characters, in Vercel (the dashboard's project, Settings, Environment Variables) and deploys again. Then this page takes it, once.</p>
      <?php else: ?>
      <?= input('email', $email, 'The email you log in with', ['type' => 'email', 'autocomplete' => 'username', 'required' => true, 'autofocus' => true]) ?>
      <?= input('key', '', 'The key from the hosting', ['type' => 'password', 'autocomplete' => 'off', 'required' => true, 'hint' => 'ADMIN_RESET_KEY. It works once, and turns two step login off for this login.']) ?>
      <button class="btn" type="submit">Continue</button><?php endif; ?>
    <?php elseif ($stage === 'email'): ?>
      <input type="hidden" name="action" value="code">
      <p>If that address has a login here, a code of 6 digits is on its way to it. It can take a minute. Look in the spam folder too.</p>
      <?= input('code', '', 'Code from the email', ['autocomplete' => 'one-time-code', 'inputmode' => 'numeric', 'maxlength' => '7', 'pattern' => '[0-9 ]{6,7}', 'required' => true, 'autofocus' => true, 'hint' => 'It works for 10 minutes, and only in this browser.']) ?>
      <button class="btn" type="submit">Continue</button>
    <?php elseif ($stage === 'app'): ?>
      <input type="hidden" name="action" value="code">
      <?= input('code', '', 'Code from your authenticator app', ['autocomplete' => 'one-time-code', 'inputmode' => 'numeric', 'maxlength' => '14', 'required' => true, 'autofocus' => true, 'hint' => 'Two step login is on for this login. No phone? Type one of your backup codes.']) ?>
      <button class="btn" type="submit">Continue</button>
    <?php else: ?>
      <input type="hidden" name="action" value="password">
      <input type="text" name="username" value="<?= h((string) ($a['email'] ?? '')) ?>" autocomplete="username" hidden>
      <?= input('password', '', 'New password', ['type' => 'password', 'autocomplete' => 'new-password', 'minlength' => '12', 'required' => true, 'autofocus' => true, 'hint' => 'At least 12 characters. A few random words are easy to remember and hard to guess.']) ?>
      <?= input('password2', '', 'New password again', ['type' => 'password', 'autocomplete' => 'new-password', 'minlength' => '12', 'required' => true]) ?>
      <button class="btn" type="submit">Change password</button>
    <?php endif; ?>
  </form>
  <?php if ($stage === 'email'): ?><form method="post" class="login-more" action="forgot.php"><?= csrf_field() ?><input type="hidden" name="action" value="resend"><button class="linkish" type="submit">Send a new code</button><a class="text-link" href="forgot.php?again=1">Use another email</a></form><?php endif; ?>
  <p class="login-more"><?php if ($r): ?><?php if ($stage !== 'email'): ?><a class="text-link" href="forgot.php?again=1">Start again</a><?php endif; ?><?php else: ?><a class="text-link" href="login.php">Back to login</a><?php if ($stage === 'start'): ?><a class="text-link" href="forgot.php?key=1">I can't get the email</a><?php endif; endif; ?></p>
</div>
<?php admin_foot();
