<?php
/* Creates the first admin login. Works only while there are no admins, and only with
   the setup key from ADMIN_SETUP_KEY, or a one-time code whose SHA-256 is ADMIN_SETUP_HASH
   (environment or app/config.php; the Dockerfile sets the hash for Vercel). */
require __DIR__ . '/../app/admin.php';

if (row('SELECT id FROM admins LIMIT 1')) redirect('login.php');
$key = (string) cfg('ADMIN_SETUP_KEY', '');
$hash = strtolower(trim((string) cfg('ADMIN_SETUP_HASH', '')));
if (!preg_match('/^[0-9a-f]{64}$/', $hash)) $hash = '';
$open = strlen($key) >= 12 || $hash !== '';
function setup_key_ok(string $key, string $hash, string $given): bool
{
    $given = trim($given);
    if ($given === '') return false;
    if (strlen($key) >= 12 && hash_equals($key, $given)) return true;
    return $hash !== '' && hash_equals($hash, hash('sha256', strtoupper($given)));
}
$error = '';
$v = ['name' => '', 'email' => ''];

if (is_post()) {
    $v = ['name' => clean($_POST['name'] ?? '', 120), 'email' => strtolower(clean($_POST['email'] ?? '', 190))];
    $pass = (string) ($_POST['password'] ?? '');
    if (!csrf_ok()) $error = 'This form expired. Try again.';
    elseif (rate_limited('setup', 8, 900)) $error = 'Too many attempts. Wait 15 minutes and try again.';
    elseif (!$open || !setup_key_ok($key, $hash, (string) ($_POST['key'] ?? ''))) $error = 'That setup code isn\'t right.';
    elseif (!valid_email($v['email'])) $error = 'Enter a valid email address.';
    elseif (strlen($pass) < 12) $error = 'Use a password of at least 12 characters.';
    elseif ($pass !== (string) ($_POST['password2'] ?? '')) $error = 'The two passwords don\'t match.';
    else {
        $id = insert('admins', ['email' => $v['email'], 'name' => $v['name'], 'password_hash' => password_hash($pass, PASSWORD_DEFAULT), 'created_at' => now_utc()]);
        session_regenerate_id(true);
        $_SESSION = ['admin_id' => $id, 'seen' => time(), 'csrf' => bin2hex(random_bytes(32))];
        flash('Your admin login is ready. The setup code no longer works.');
        redirect('index.php');
    }
}

admin_head('Set up');
?>
<div class="login">
  <img src="img/logo.png" alt="Complete Drone Imagery" width="220" height="146">
  <h1>Create the admin login</h1>
  <?php if (!$open): ?>
    <p class="flash flash-error">Setup is locked. Add ADMIN_SETUP_KEY (at least 12 characters) to app/config.php or the hosting environment, then reload this page.</p>
  <?php else: ?>
    <?php if ($error): ?><p class="flash flash-error" role="alert"><?= h($error) ?></p><?php endif; ?>
    <form method="post" class="card">
      <?= csrf_field() ?>
      <?= input('key', '', 'Setup code', ['type' => 'password', 'required' => true, 'autocomplete' => 'off', 'hint' => 'The one-time code or setup key you were given.']) ?>
      <?= input('name', $v['name'], 'Your name', ['autocomplete' => 'name']) ?>
      <?= input('email', $v['email'], 'Email', ['type' => 'email', 'required' => true, 'autocomplete' => 'username']) ?>
      <?= input('password', '', 'Password', ['type' => 'password', 'required' => true, 'minlength' => '12', 'autocomplete' => 'new-password', 'hint' => 'At least 12 characters.']) ?>
      <?= input('password2', '', 'Password again', ['type' => 'password', 'required' => true, 'minlength' => '12', 'autocomplete' => 'new-password']) ?>
      <button class="btn" type="submit">Create login</button>
    </form>
  <?php endif; ?>
</div>
<?php admin_foot();
