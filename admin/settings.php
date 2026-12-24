<?php
/* Business details, payment options, connection status and admin logins. Email alerts
   and the email log are on notifications.php. */
require __DIR__ . '/../app/admin.php';
$me = require_admin();

if (is_post()) {
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'business') {
            $keys = ['business_name', 'phone', 'email', 'area_text', 'agreement_url', 'allow_card', 'allow_invoice', 'invoice_days', 'invoice_prefix', 'pay_instructions', 'invoice_address'];
            $before = [];
            $defaults = ['invoice_days' => '7', 'invoice_prefix' => 'INV']; // what the form shows when never saved
            foreach ($keys as $k) $before[$k] = setting($k, $defaults[$k] ?? '');
            $e = strtolower(clean($_POST['email'] ?? '', 190));
            if (!valid_email($e)) throw new InvalidArgumentException('Enter a valid email address.');
            foreach (['business_name' => 120, 'phone' => 40, 'area_text' => 400, 'agreement_url' => 300] as $k => $max) save_setting($k, clean($_POST[$k] ?? '', $max));
            save_setting('email', $e);
            save_setting('allow_card', empty($_POST['allow_card']) ? '0' : '1');
            save_setting('allow_invoice', empty($_POST['allow_invoice']) ? '0' : '1');
            save_setting('invoice_days', (string) max(1, min(90, (int) ($_POST['invoice_days'] ?? 7))));
            $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($_POST['invoice_prefix'] ?? '')));
            save_setting('invoice_prefix', substr($prefix, 0, 8) ?: 'INV');
            save_setting('pay_instructions', clean($_POST['pay_instructions'] ?? '', 800));
            save_setting('invoice_address', clean($_POST['invoice_address'] ?? '', 300));
            if (empty($_POST['allow_card']) && empty($_POST['allow_invoice'])) flash('Both payment options are off, so customers will be offered an invoice.', 'info');
            $after = [];
            foreach ($keys as $k) $after[$k] = setting_now($k);
            $what = change_lines($before, $after, ['business_name' => 'Business name', 'phone' => 'Phone', 'email' => 'Email customers reply to', 'area_text' => 'Service area note',
                'agreement_url' => 'Agreement link', 'allow_card' => 'Card payments', 'allow_invoice' => 'Invoice payments', 'invoice_days' => 'Invoice due after (days)',
                'invoice_prefix' => 'Invoice numbers start with', 'pay_instructions' => 'How to pay an invoice', 'invoice_address' => 'Address on invoices']);
            if ($what) notify_admin_change('admin_account', 'Business and payment settings changed', 'Business or payment settings changed', admin_who($me), $what, 'settings.php');
            flash('Settings saved.');
        } elseif ($action === 'password') {
            $a = row('SELECT * FROM admins WHERE id = ?', [(int) $me['id']]);
            $new = (string) ($_POST['new'] ?? '');
            if (!password_verify((string) ($_POST['current'] ?? ''), $a['password_hash'])) throw new InvalidArgumentException('Your current password isn\'t right.');
            if (strlen($new) < 12) throw new InvalidArgumentException('Use a new password of at least 12 characters.');
            update('admins', (int) $me['id'], ['password_hash' => password_hash($new, PASSWORD_DEFAULT)]);
            session_regenerate_id(true);
            notify_admin_change('admin_account', 'Dashboard password changed: ' . $me['email'], 'A dashboard password was changed', admin_who($me),
                ['Password changed for ' . $me['email'] . '. If this wasn\'t you, change it again and check the admin logins.'], 'settings.php');
            flash('Password changed.');
        } elseif ($action === 'add_admin') {
            $email = strtolower(clean($_POST['email'] ?? '', 190));
            $pass = (string) ($_POST['password'] ?? '');
            if (!valid_email($email)) throw new InvalidArgumentException('Enter a valid email address.');
            if (strlen($pass) < 12) throw new InvalidArgumentException('Use a password of at least 12 characters.');
            if (row('SELECT id FROM admins WHERE email = ?', [$email])) throw new InvalidArgumentException('That email already has a login.');
            insert('admins', ['email' => $email, 'name' => clean($_POST['name'] ?? '', 120), 'password_hash' => password_hash($pass, PASSWORD_DEFAULT), 'created_at' => now_utc()]);
            notify_admin_change('admin_account', 'Admin login added: ' . $email, 'A new dashboard login was added', admin_who($me), ['New login: ' . $email], 'settings.php');
            flash('Login added for ' . $email . '. Share the password with them privately.');
        } elseif ($action === 'remove_admin') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id === (int) $me['id']) throw new InvalidArgumentException('You can\'t remove your own login.');
            $gone = row('SELECT email FROM admins WHERE id = ?', [$id]);
            q('DELETE FROM admins WHERE id = ?', [$id]);
            if ($gone) notify_admin_change('admin_account', 'Admin login removed: ' . $gone['email'], 'A dashboard login was removed', admin_who($me), ['Removed login: ' . $gone['email']], 'settings.php');
            flash('Login removed.');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect('settings.php');
}

$admins = rows('SELECT id, email, name, last_login FROM admins ORDER BY id');
$webhook = app_url('api/stripe-webhook.php');
admin_head('Settings', 'settings');
?>
<div class="page-head"><h1>Settings</h1></div>

<section class="card">
  <h2>Connections</h2>
  <dl class="facts">
    <div><dt>Card payments</dt><dd>
      <?php if (!stripe_on()): ?>Off. Add the company's Stripe secret key as STRIPE_SECRET_KEY to turn them on.
      <?php else: ?>Stripe connected, <strong><?= stripe_test_mode() ? 'test mode' : 'live mode' ?></strong>.<?php endif; ?>
    </dd></div>
    <div><dt>Card form on the booking page</dt><dd>
      <?php if (stripe_publishable_key() !== ''): ?>On: customers type their card into Stripe's fields on the booking page.
      <?php elseif (stripe_on() && cfg('STRIPE_PUBLISHABLE_KEY', '')): ?>The publishable key doesn't match the secret key's mode (test or live). Until it does, card payers go to Stripe's own page.
      <?php else: ?>Add the publishable key (pk_...) from the same Stripe page as STRIPE_PUBLISHABLE_KEY to show the card fields on the booking page. Without it, card payers go to Stripe's own page.<?php endif; ?>
    </dd></div>
    <div><dt>Stripe updates</dt><dd>
      <?= cfg('STRIPE_WEBHOOK_SECRET', '') ? 'Webhook signing secret is set.' : 'Not set up yet.' ?>
      In Stripe, add a webhook endpoint at <code><?= h($webhook) ?></code> for the events payment_intent.succeeded, payment_intent.payment_failed, checkout.session.completed, checkout.session.async_payment_succeeded, checkout.session.async_payment_failed, checkout.session.expired and charge.refunded, then put its signing secret in STRIPE_WEBHOOK_SECRET.
    </dd></div>
    <div><dt>Email</dt><dd>
      <?php $ms = mail_status(); ?>
      <?= $ms['ready'] ? 'Sending through ' . h($ms['how']) . ' as ' . h($ms['from']) . '.' : 'Not sending yet. ' . h($ms['note']) ?>
      <a class="text-link" href="notifications.php">Notification settings and email log</a>
    </dd></div>
  </dl>
  <p class="hint">Keys and passwords live in app/config.php or the hosting panel's environment settings, never in this page.</p>
</section>

<section class="card">
  <h2>Business and payments</h2>
  <form method="post" class="grid-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="business">
    <?= input('business_name', setting('business_name'), 'Business name', ['required' => true]) ?>
    <?= input('phone', setting('phone'), 'Phone') ?>
    <?= input('email', setting('email'), 'Email customers reply to', ['type' => 'email', 'required' => true]) ?>
    <div class="span-all"><?= input('area_text', setting('area_text'), 'Service area note', ['type' => 'textarea', 'rows' => '2']) ?></div>
    <?= input('agreement_url', setting('agreement_url'), 'Media Services Agreement link', ['hint' => 'Customers agree to it before booking. A file added under Documents is used instead of this link.']) ?>
    <?= input('invoice_days', setting('invoice_days', '7'), 'Invoices are due after (days)', ['type' => 'number', 'min' => '1', 'max' => '90']) ?>
    <?= input('invoice_prefix', setting('invoice_prefix', 'INV'), 'Invoice numbers start with', ['maxlength' => '8', 'hint' => 'For example INV makes INV-2026-0001. Numbers count up by themselves.']) ?>
    <div class="span-all"><?= input('pay_instructions', setting('pay_instructions'), 'How customers can pay an invoice', ['type' => 'textarea', 'rows' => '3', 'hint' => 'Shown on invoices and in invoice emails, for example who to make a check out to. Card payment online is added by itself when Stripe is on. Leave it empty if there is nothing to add.']) ?></div>
    <div class="span-all"><?= input('invoice_address', setting('invoice_address'), 'Business address on invoices (optional)', ['type' => 'textarea', 'rows' => '2']) ?></div>
    <div class="span-all checks">
      <?= checkbox('allow_card', setting('allow_card') === '1', 'Customers can pay by card when they book (needs Stripe)') ?>
      <?= checkbox('allow_invoice', setting('allow_invoice') === '1', 'Customers can choose to pay by invoice') ?>
    </div>
    <div class="span-all"><button class="btn" type="submit">Save</button></div>
  </form>
</section>

<div class="cols">
  <section class="card">
    <h2>Your password</h2>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="password">
      <?= input('current', '', 'Current password', ['type' => 'password', 'required' => true, 'autocomplete' => 'current-password']) ?>
      <?= input('new', '', 'New password', ['type' => 'password', 'required' => true, 'minlength' => '12', 'autocomplete' => 'new-password', 'hint' => 'At least 12 characters.']) ?>
      <button class="btn" type="submit">Change password</button>
    </form>
  </section>
  <section class="card">
    <h2>Admin logins</h2>
    <ul class="plain-list">
      <?php foreach ($admins as $a): ?>
        <li><span><?= h($a['name'] ?: $a['email']) ?><br><span class="muted"><?= h($a['email']) ?><?= $a['last_login'] ? ', last in ' . h(local_stamp($a['last_login'])) : '' ?></span></span>
          <?php if ((int) $a['id'] !== (int) $me['id']): ?>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="remove_admin"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><button class="linkish" type="submit" data-confirm="Remove this login?">Remove</button></form>
          <?php else: ?><span class="muted">You</span><?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <details>
      <summary>Add a login</summary>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="add_admin">
        <?= input('name', '', 'Name') ?>
        <?= input('email', '', 'Email', ['type' => 'email', 'required' => true, 'autocomplete' => 'off']) ?>
        <?= input('password', '', 'Password', ['type' => 'password', 'required' => true, 'minlength' => '12', 'autocomplete' => 'new-password']) ?>
        <button class="btn" type="submit">Add login</button>
      </form>
    </details>
  </section>
</div>
<?php admin_foot();
