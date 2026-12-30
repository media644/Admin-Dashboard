<?php
/* The way in: email and password, then a code from the phone when two step login is on. */
require __DIR__ . '/../app/admin.php';

const HALF_SECONDS = 300; // to type the code after the password

if (admin()) redirect('index.php');
if (!row('SELECT id FROM admins LIMIT 1')) redirect('setup.php');

$error = '';
$email = '';
$go = function (int $id): never {
    sign_in($id);
    $next = (string) ($_GET['next'] ?? '');
    redirect(preg_match('/^[a-z-]+\.php(\?[^\s]*)?$/D', $next) ? $next : 'index.php');
};
$half = !empty($_SESSION['half']) && time() - (int) ($_SESSION['half_at'] ?? 0) < HALF_SECONDS ? row('SELECT * FROM admins WHERE id = ?', [(int) $_SESSION['half']]) : null;
if (isset($_GET['again'])) { unset($_SESSION['half']); $half = null; }

if (is_post()) {
    $email = strtolower(clean($_POST['email'] ?? '', 190));
    if (!csrf_ok()) {
        $error = 'This form expired. Try again.';
    } elseif (rate_limited('login', 8, 900)) {
        $error = 'Too many attempts. Wait 15 minutes and try again.';
    } elseif ($half) {
        if (rate_limited('login_code', 8, 900, 'admin ' . $half['id'])) $error = 'Too many attempts. Wait 15 minutes and try again.';
        elseif (twostep_check($half, (string) ($_POST['code'] ?? ''))) $go((int) $half['id']);
        else $error = 'That code isn\'t right, or it was used already. Type the newest one from your app.';
    } elseif (rate_limited('login_mail', 40, 3600, $email)) { // guesses at one login from many places
        $error = 'Too many attempts for this login. Wait an hour and try again.';
    } else {
        $a = row('SELECT * FROM admins WHERE email = ?', [$email]);
        $pass = (string) ($_POST['password'] ?? '');
        if (!$a) password_hash($pass, PASSWORD_DEFAULT); // takes as long as a check, so the time doesn't tell which emails have a login
        if ($a && password_verify($pass, $a['password_hash'])) {
            if (password_needs_rehash($a['password_hash'], PASSWORD_DEFAULT)) {
                update('admins', (int) $a['id'], ['password_hash' => password_hash($pass, PASSWORD_DEFAULT)]);
            }
            if (!twostep_on($a)) $go((int) $a['id']);
            session_regenerate_id(true);
            $_SESSION = ['half' => (int) $a['id'], 'half_at' => time(), 'csrf' => bin2hex(random_bytes(32))];
            redirect('login.php' . (isset($_GET['next']) ? '?next=' . rawurlencode((string) $_GET['next']) : ''));
        }
        $error = 'That email and password don\'t match.';
    }
}

admin_head('Log in');
?>
<div class="login">
  <img src="img/logo.png" alt="Complete Drone Imagery" width="220" height="146">
  <h1><?= $half ? 'One more step' : 'Admin login' ?></h1>
  <?php if ($error): ?><p class="flash flash-error" role="alert"><?= h($error) ?></p><?php endif; ?>
  <form method="post" class="card">
    <?= csrf_field() ?>
    <?php if ($half): ?>
      <?= input('code', '', 'Code from your phone', ['autocomplete' => 'one-time-code', 'inputmode' => 'numeric', 'maxlength' => '14', 'required' => true, 'autofocus' => true, 'hint' => 'Open your authenticator app and type its 6 digit code. No phone? Type one of your backup codes.']) ?>
      <button class="btn" type="submit">Continue</button>
      <p class="login-more"><a class="text-link" href="login.php?again=1">Use another login</a></p>
    <?php else: ?>
      <?= input('email', $email, 'Email', ['type' => 'email', 'autocomplete' => 'username', 'required' => true, 'autofocus' => true]) ?>
      <?= input('password', '', 'Password', ['type' => 'password', 'autocomplete' => 'current-password', 'required' => true]) ?>
      <button class="btn" type="submit">Log in</button>
    <?php endif; ?>
  </form>
  <?php if (!$half): ?><p class="login-more"><a class="text-link" href="forgot.php">Forgot password?</a></p><?php endif; ?>
</div>
<?php admin_foot();
