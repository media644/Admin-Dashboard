<?php
require __DIR__ . '/../app/admin.php';

if (admin()) redirect('index.php');
if (!row('SELECT id FROM admins LIMIT 1')) redirect('setup.php');

$error = '';
$email = '';
if (is_post()) {
    $email = strtolower(clean($_POST['email'] ?? '', 190));
    if (!csrf_ok()) {
        $error = 'This form expired. Try again.';
    } elseif (rate_limited('login', 8, 900)) {
        $error = 'Too many attempts. Wait 15 minutes and try again.';
    } else {
        $a = row('SELECT * FROM admins WHERE email = ?', [$email]);
        if ($a && password_verify((string) ($_POST['password'] ?? ''), $a['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION = ['admin_id' => (int) $a['id'], 'seen' => time(), 'csrf' => bin2hex(random_bytes(32))];
            if (password_needs_rehash($a['password_hash'], PASSWORD_DEFAULT)) {
                update('admins', (int) $a['id'], ['password_hash' => password_hash((string) $_POST['password'], PASSWORD_DEFAULT)]);
            }
            update('admins', (int) $a['id'], ['last_login' => now_utc()]);
            $next = (string) ($_GET['next'] ?? '');
            redirect(preg_match('/^[a-z-]+\.php(\?[^\s]*)?$/', $next) ? $next : 'index.php');
        }
        $error = 'That email and password don\'t match.';
    }
}

admin_head('Log in');
?>
<div class="login">
  <img src="../assets/img/logo.png" alt="Complete Drone Imagery" width="220" height="146">
  <h1>Admin login</h1>
  <?php if ($error): ?><p class="flash flash-error" role="alert"><?= h($error) ?></p><?php endif; ?>
  <form method="post" class="card">
    <?= csrf_field() ?>
    <?= input('email', $email, 'Email', ['type' => 'email', 'autocomplete' => 'username', 'required' => true, 'autofocus' => true]) ?>
    <?= input('password', '', 'Password', ['type' => 'password', 'autocomplete' => 'current-password', 'required' => true]) ?>
    <button class="btn" type="submit">Log in</button>
  </form>
</div>
<?php admin_foot();
