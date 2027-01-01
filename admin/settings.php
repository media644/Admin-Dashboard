<?php
/* Business details, ways to pay, agreements, connection status and admin logins. Email alerts and the
   email log are on notifications.php. */
require __DIR__ . '/../app/admin.php';
require_once __DIR__ . '/../app/golive.php';
$me = require_admin();

const PAY_SWITCHES = [
    'allow_card' => 'Card: Visa, Mastercard, American Express, Discover',
    'allow_wallets' => 'Apple Pay and Google Pay',
    'allow_scan' => 'Pay on your phone: a QR code for customers on a computer',
    'card_verify' => 'Ask the customer\'s bank to confirm every card payment (a code or their bank\'s app)',
    'allow_paypal' => 'PayPal',
    'allow_ach' => 'Bank account (ACH), paid online',
    'allow_paylater' => 'Book now, pay later, for residential real estate only',
    'allow_contact' => 'Pay Later – We Will Contact You, for construction progress and web development only',
    'stripe_tax' => 'Add sales tax with Stripe Tax',
];

if (is_post()) {
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'business') {
            $names = ['business_name' => 'Business name', 'phone' => 'Phone', 'email' => 'Email customers reply to', 'area_text' => 'Service area note', 'agreement_url' => 'Agreement link'];
            $before = [];
            foreach ($names as $k => $label) $before[$k] = setting($k);
            $e = strtolower(clean($_POST['email'] ?? '', 190));
            if (!valid_email($e)) throw new InvalidArgumentException('Enter a valid email address.');
            foreach (['business_name' => 120, 'phone' => 40, 'area_text' => 400, 'agreement_url' => 300] as $k => $max) save_setting($k, clean($_POST[$k] ?? '', $max));
            save_setting('email', $e);
            $after = [];
            foreach ($names as $k => $label) $after[$k] = setting_now($k);
            $what = change_lines($before, $after, $names);
            if ($what) notify_admin_change('admin_account', 'Business details changed', 'Business details changed', admin_who($me), $what, 'settings.php');
            flash('Business details saved.');
        } elseif ($action === 'payments') {
            $names = PAY_SWITCHES + ['paylater_days' => 'Days to pay with Book now, pay later', 'deposit_percent' => 'Deposit (percent)',
                'stripe_tax_code' => 'Stripe tax code', 'invoice_prefix' => 'Invoice numbers start with', 'pay_instructions' => 'Other ways to pay an invoice', 'invoice_address' => 'Address on invoices',
                'coupon_code' => 'Coupon code', 'coupon_percent' => 'Coupon discount (percent)'];
            $defaults = PAY_DEFAULTS + CRM_DEFAULTS + ['invoice_prefix' => 'INV']; // what the form shows when never saved
            $before = [];
            foreach ($names as $k => $label) $before[$k] = setting($k, $defaults[$k] ?? '');
            $code = trim((string) ($_POST['stripe_tax_code'] ?? ''));
            if ($code !== '' && !preg_match('/^txcd_\d{8}$/', $code)) throw new InvalidArgumentException('A Stripe tax code looks like txcd_ and 8 digits. Leave it empty to use the one set in Stripe.');
            foreach (PAY_SWITCHES as $k => $label) save_setting($k, empty($_POST[$k]) ? '0' : '1');
            save_setting('paylater_days', (string) max(1, min(90, (int) ($_POST['paylater_days'] ?? 30))));
            save_setting('deposit_percent', (string) max(0, min(90, (int) ($_POST['deposit_percent'] ?? 0))));
            save_setting('stripe_tax_code', $code);
            $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($_POST['invoice_prefix'] ?? '')));
            save_setting('invoice_prefix', substr($prefix, 0, 8) ?: 'INV');
            save_setting('pay_instructions', clean($_POST['pay_instructions'] ?? '', 800));
            save_setting('invoice_address', clean($_POST['invoice_address'] ?? '', 300));
            if (isset($_POST['coupon_code'])) {
                save_setting('coupon_code', coupon_clean((string) $_POST['coupon_code']));
                save_setting('coupon_percent', (string) max(1, min(90, (int) ($_POST['coupon_percent'] ?? 10))));
            }
            $after = [];
            foreach ($names as $k => $label) $after[$k] = setting_now($k);
            $what = change_lines($before, $after, $names);
            if ($what) notify_admin_change('admin_account', 'Payment settings changed', 'Payment settings changed', admin_who($me), $what, 'settings.php');
            flash('Payment settings saved.');
        } elseif ($action === 'websites') {
            $names = ['web_deposit_percent' => 'First payment for a website (percent)', 'web_meeting_link' => 'Link for video meetings', 'web_tax_code' => 'Stripe tax code for websites'];
            $before = [];
            foreach ($names as $k => $label) $before[$k] = setting($k, WEB_DEFAULTS[$k]);
            $link = trim((string) ($_POST['web_meeting_link'] ?? ''));
            if ($link !== '' && (!filter_var($link, FILTER_VALIDATE_URL) || !preg_match('#^https://#i', $link) || strlen($link) > 300)) throw new InvalidArgumentException('Enter the full meeting link, starting with https://');
            $code = trim((string) ($_POST['web_tax_code'] ?? ''));
            if ($code !== '' && !preg_match('/^txcd_\d{8}$/', $code)) throw new InvalidArgumentException('A Stripe tax code looks like txcd_ and 8 digits. Leave it empty to use the one set in Stripe.');
            save_setting('web_deposit_percent', (string) max(0, min(90, (int) ($_POST['web_deposit_percent'] ?? 50))));
            save_setting('web_meeting_link', $link);
            save_setting('web_tax_code', $code);
            $after = [];
            foreach ($names as $k => $label) $after[$k] = setting_now($k);
            $what = change_lines($before, $after, $names);
            if ($what) notify_admin_change('admin_account', 'Website order settings changed', 'Website order settings changed', admin_who($me), $what, 'settings.php');
            flash('Website order settings saved.');
        } elseif ($action === 'agreements') {
            $names = ['signer_name' => 'Who signs for you', 'signer_title' => 'Their title'];
            $before = [];
            foreach ($names as $k => $label) $before[$k] = setting($k);
            $name = clean_line($_POST['signer_name'] ?? '', 160);
            $title = clean_line($_POST['signer_title'] ?? '', 120);
            if ($name === '' || $title === '') throw new InvalidArgumentException('Enter the full name and the title of the person who signs.');
            $new = (string) ($_POST['signature'] ?? '');
            $png = $new !== '' ? signature_read($new) : null;
            if ($png === null && company_signature() === null) throw new InvalidArgumentException('Draw the signature, or choose a picture of it.');
            save_setting('signer_name', $name);
            save_setting('signer_title', $title);
            if ($png !== null) save_company_signature($png);
            $after = [];
            foreach ($names as $k => $label) $after[$k] = setting_now($k);
            agreements_release(); // the ones that waited for this are signed now
            $what = array_merge(change_lines($before, $after, $names), $png !== null ? ['The signature on your agreements was changed'] : []);
            if ($what) notify_admin_change('admin_account', 'Agreement settings changed', 'Agreement settings changed', admin_who($me), $what, 'settings.php#agreements');
            flash('Saved. New agreements get this name, title and signature.');
        } elseif ($action === 'signature_remove') {
            save_company_signature(null);
            notify_admin_change('admin_account', 'Signature removed', 'The signature on your agreements was removed', admin_who($me), ['Agreements wait for a new signature before they are finished.'], 'settings.php#agreements');
            flash('The signature is removed. Agreements wait until you add a new one.');
        } elseif ($action === 'wallets') {
            // Apple Pay and Google Pay only show on websites registered with Stripe
            $host = (string) parse_url(site_url(''), PHP_URL_HOST);
            if (!stripe_on()) throw new InvalidArgumentException('Add the Stripe keys first.');
            try {
                $d = stripe('POST', 'payment_method_domains', ['domain_name' => $host]);
            } catch (Throwable $e) {
                throw new InvalidArgumentException('Stripe didn\'t accept ' . $host . ': ' . $e->getMessage());
            }
            $on = ($d['apple_pay']['status'] ?? '') === 'active';
            save_setting('wallet_domain', $host . '|' . (stripe_test_mode() ? 'test' : 'live'));
            notify_admin_change('admin_account', 'Apple Pay and Google Pay set up for ' . $host, 'A website was registered for Apple Pay and Google Pay', admin_who($me), ['Registered with Stripe: ' . $host], 'settings.php');
            flash($on ? $host . ' is registered for Apple Pay and Google Pay.' : $host . ' was sent to Stripe, but Apple Pay isn\'t active there yet: ' . ($d['apple_pay']['status_details']['error_message'] ?? 'check Payment method domains in Stripe') . '.', $on ? 'ok' : 'error');
        } elseif ($action === 'password') {
            $a = row('SELECT * FROM admins WHERE id = ?', [(int) $me['id']]);
            $new = (string) ($_POST['new'] ?? '');
            if (!password_verify((string) ($_POST['current'] ?? ''), $a['password_hash'])) throw new InvalidArgumentException('Your current password isn\'t right.');
            if (strlen($new) < 12) throw new InvalidArgumentException('Use a new password of at least 12 characters.');
            update('admins', (int) $me['id'], ['password_hash' => password_hash($new, PASSWORD_DEFAULT)]);
            sign_in((int) $me['id']); // this login goes on, every other one with this email ends
            notify_admin_change('admin_account', 'Dashboard password changed: ' . $me['email'], 'A dashboard password was changed', admin_who($me),
                ['Password changed for ' . $me['email'] . '. If this wasn\'t you, change it again and check the admin logins.'], 'settings.php');
            flash('Password changed. Anyone else who was logged in with it is out now.');
        } elseif ($action === 'twostep_start') {
            $_SESSION['totp_new'] = totp_new_secret();
            redirect('settings.php#twostep');
        } elseif ($action === 'twostep_on') {
            $secret = (string) ($_SESSION['totp_new'] ?? '');
            if ($secret === '') throw new InvalidArgumentException('Press Turn on again.');
            if (rate_limited('twostep', 10, 900)) throw new InvalidArgumentException('Too many attempts. Wait 15 minutes and try again.');
            $step = totp_step($secret, preg_replace('/\s/', '', (string) ($_POST['code'] ?? '')));
            if (!$step) { flash('That code isn\'t right. Type the newest one from the app, and check that the phone\'s clock is right.', 'error'); redirect('settings.php#twostep'); }
            update('admins', (int) $me['id'], ['totp' => secret_lock($secret), 'totp_last' => $step]);
            unset($_SESSION['totp_new']);
            $_SESSION['totp_show'] = backup_codes_new((int) $me['id']);
            notify_admin_change('admin_account', 'Two step login turned on: ' . $me['email'], 'Two step login is on', admin_who($me), ['Logging in as ' . $me['email'] . ' now needs a code from the phone too.'], 'settings.php');
            flash('Two step login is on. Keep the backup codes below somewhere safe.');
            redirect('settings.php#twostep');
        } elseif ($action === 'twostep_off' || $action === 'twostep_codes') {
            $a = row('SELECT * FROM admins WHERE id = ?', [(int) $me['id']]);
            if (rate_limited('twostep', 10, 900)) throw new InvalidArgumentException('Too many attempts. Wait 15 minutes and try again.');
            if (!password_verify((string) ($_POST['current'] ?? ''), $a['password_hash'])) throw new InvalidArgumentException('Your current password isn\'t right.');
            if ($action === 'twostep_codes') {
                $_SESSION['totp_show'] = backup_codes_new((int) $me['id']);
                flash('Here are your new backup codes. The old ones no longer work.');
                redirect('settings.php#twostep');
            }
            update('admins', (int) $me['id'], ['totp' => null, 'totp_codes' => null]);
            notify_admin_change('admin_account', 'Two step login turned off: ' . $me['email'], 'Two step login was turned off', admin_who($me), ['Logging in as ' . $me['email'] . ' needs only the password now. If this wasn\'t you, change the password right away.'], 'settings.php');
            flash('Two step login is off.');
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

$admins = rows('SELECT id, email, name, last_login, totp FROM admins ORDER BY id');
$pay = pay_options();
$host = (string) parse_url(site_url(''), PHP_URL_HOST);
$tax = null; // is Stripe Tax ready in the Stripe account?
if (tax_on()) {
    try { $tax = (string) (stripe('GET', 'tax/settings')['status'] ?? ''); }
    catch (Throwable $e) { $tax = 'error'; }
}
$ran = (int) setting('jobs_at', '0');
$on = fn(bool $yes, string $word_on, string $word_off) => '<span class="badge ' . ($yes ? 'badge-paid' : '') . '">' . h($yes ? $word_on : $word_off) . '</span> ';
admin_head('Settings', 'settings');
?>
<div class="page-head"><h1>Settings</h1></div>
<nav class="log-filter" aria-label="On this page"><a href="#business">Business</a><a href="#payments">Payments</a><a href="#websites">Websites</a><a href="#agreements">Agreements</a><a href="#connections">Connections</a><a href="#twostep">Two step login</a><a href="#logins">Logins</a><a href="golive.php">Go live</a></nav>

<section class="card" id="business">
  <h2>Business details</h2>
  <form method="post" class="grid-form is-wide">
    <?= csrf_field() ?><input type="hidden" name="action" value="business">
    <?= input('business_name', setting('business_name'), 'Business name', ['required' => true]) ?>
    <?= input('phone', setting('phone'), 'Phone') ?>
    <?= input('email', setting('email'), 'Email customers reply to', ['type' => 'email', 'required' => true]) ?>
    <div class="span-all"><?= input('area_text', setting('area_text'), 'Service area note', ['type' => 'textarea', 'rows' => '2']) ?></div>
    <div class="span-all"><?= input('agreement_url', setting('agreement_url'), 'Media Services Agreement link', ['hint' => 'Customers read it before booking. A new file under Documents is used instead of this link.']) ?></div>
    <div class="span-all"><button class="btn" type="submit">Save business details</button></div>
  </form>
</section>

<section class="card" id="payments">
  <h2>Payments</h2>
  <p>Customers pay in US dollars. A way to pay shows on the website when it's ticked here and its account is connected.</p>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="payments">
    <fieldset class="field switches"><legend>Ways to pay</legend>
      <?php foreach (PAY_SWITCHES as $k => $label):
        $ready = ['allow_card' => stripe_on(), 'allow_scan' => stripe_on(), 'card_verify' => stripe_on(), 'allow_wallets' => stripe_on() && stripe_publishable_key() !== '', 'allow_paypal' => paypal_on(), 'allow_ach' => stripe_on() ? ach_ready() : false, 'stripe_tax' => stripe_on()][$k] ?? true; ?>
        <div class="switch"><?= checkbox($k, setting($k, PAY_DEFAULTS[$k] ?? CRM_DEFAULTS[$k] ?? '1') === '1', $label) ?><?php if (!$ready): ?><span class="muted"><?= $k === 'allow_paypal' ? 'Needs PayPal\'s keys' : ($k === 'allow_ach' && stripe_on() ? 'Switch ACH Direct Debit on in Stripe first' : 'Needs the Stripe keys') ?></span><?php endif; ?></div>
      <?php endforeach; ?>
    </fieldset>
    <div class="grid-form">
      <?= input('paylater_days', paylater_days(), 'Days to pay with Book now, pay later', ['type' => 'number', 'min' => '1', 'max' => '90', 'hint' => 'Only for residential real estate. The invoice goes out with the booking and is due after this many days. Every other payment is due at booking.']) ?>
      <?= input('deposit_percent', deposit_percent(), 'Deposit (percent)', ['type' => 'number', 'min' => '0', 'max' => '90', 'hint' => 'Customers can pay this first and the rest before delivery. It isn\'t refundable, and the checkout says so. 0 turns deposits off.']) ?>
      <?= input('invoice_prefix', setting('invoice_prefix', 'INV'), 'Invoice numbers start with', ['maxlength' => '8', 'hint' => 'INV makes INV-2026-0001. Numbers count up by themselves.']) ?>
      <?= input('stripe_tax_code', setting('stripe_tax_code'), 'Stripe tax code (optional)', ['placeholder' => 'Uses the one set in Stripe', 'hint' => 'Ask your accountant which code fits your services.']) ?>
      <?= input('coupon_code', coupon_code(), 'Coupon code for the next order', ['maxlength' => '20', 'autocomplete' => 'off', 'hint' => 'Emailed with every booking confirmation. Customers who booked before can use it on the order page. Empty turns it off.']) ?>
      <?= input('coupon_percent', coupon_percent(), 'Coupon discount (percent)', ['type' => 'number', 'min' => '1', 'max' => '90', 'hint' => 'Off the package and add ons.']) ?>
      <div class="span-all"><?= input('pay_instructions', setting('pay_instructions'), 'Other ways to pay an invoice (optional)', ['type' => 'textarea', 'rows' => '3', 'hint' => 'Shown on invoices and in invoice emails, for example who to make a check out to. The online payment link is added by itself.']) ?></div>
      <div class="span-all"><?= input('invoice_address', setting('invoice_address'), 'Business address on invoices (optional)', ['type' => 'textarea', 'rows' => '2']) ?></div>
    </div>
    <button class="btn" type="submit">Save payment settings</button>
  </form>
</section>

<section class="card" id="websites">
  <h2>Website orders</h2>
  <p>Web development is ordered with a first meeting instead of a shoot. The rest of the price is due before the website goes live, once you ask for it on the order.</p>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="websites">
    <div class="grid-form">
      <?= input('web_deposit_percent', web_deposit_percent(), 'First payment (percent)', ['type' => 'number', 'min' => '0', 'max' => '90', 'hint' => 'Paid at booking, so the work can start. Customers can also pay in full. 0 means everyone pays in full.']) ?>
      <?= input('web_tax_code', setting('web_tax_code'), 'Stripe tax code for websites (optional)', ['placeholder' => 'Uses the one set in Stripe', 'hint' => 'Ask your accountant which code fits.']) ?>
      <div class="span-all"><?= input('web_meeting_link', setting('web_meeting_link'), 'Link for video meetings (optional)', ['type' => 'url', 'placeholder' => 'https://', 'maxlength' => '300', 'hint' => 'Your Zoom or Google Meet room. It goes in the confirmation and the reminders of customers who chose a video call. Leave it empty to email a link yourself.']) ?></div>
    </div>
    <button class="btn" type="submit">Save website settings</button>
  </form>
  <p class="hint">Packages, prices and monthly maintenance are under <a href="services.php">Services and prices</a>.</p>
</section>

<section class="card" id="agreements">
  <h2>Agreements</h2>
  <p>Customers read and sign the Media Services Agreement, or the Web Development Agreement for a website, on the order page before they pay. This name, title and signature are on it, with the date of the order. Once the booking is confirmed, you both get the signed PDF by email.</p>
  <?php $mine = company_signature(); $missing = agreement_problem(); ?>
  <?php if ($missing !== ''): ?><p class="flash flash-error"><?= h($missing) ?> Until then agreements wait with only the customer's signature.</p><?php endif; ?>
  <form method="post" data-sign-form>
    <?= csrf_field() ?><input type="hidden" name="action" value="agreements"><input type="hidden" name="signature" value="">
    <div class="grid-form">
      <?= input('signer_name', setting('signer_name'), 'Who signs for you', ['required' => true, 'placeholder' => 'Full name', 'maxlength' => '160']) ?>
      <?= input('signer_title', setting('signer_title'), 'Their title', ['required' => true, 'placeholder' => 'Owner', 'maxlength' => '120']) ?>
    </div>
    <?php if ($mine): ?>
    <div class="field"><span class="field-name">Signature now</span>
      <img class="signature" src="<?= h(signature_src($mine)) ?>" alt="The signature on your agreements"></div>
    <?php endif; ?>
    <div class="field"><span class="field-name"><?= $mine ? 'Replace it' : 'Signature' ?></span>
      <div class="sign" data-sign-pad></div>
      <p class="hint">Only use the signature of the person named above, with their permission. It's kept privately: a customer sees it on their own agreement, once they've filled in their order.</p></div>
    <button class="btn" type="submit">Save agreement settings</button>
  </form>
  <?php if ($mine): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="signature_remove"><button class="linkish" type="submit" data-confirm="Remove the signature? Agreements wait until you add a new one.">Remove the signature</button></form><?php endif; ?>
  <p class="hint">The document itself is under <a href="documents.php?use=agreement">Documents</a>.</p>
</section>

<section class="card" id="connections">
  <h2>Connections</h2>
  <dl class="facts">
    <div><dt>Stripe</dt><dd>
      <?php if (!stripe_on()): ?><?= $on(false, '', 'Not connected') ?>Add the company's keys as STRIPE_SECRET_KEY and STRIPE_PUBLISHABLE_KEY. Use the test keys first.
      <?php else: ?><?= $on(true, stripe_test_mode() ? 'Test mode' : 'Live', '') ?><?= stripe_publishable_key() !== '' ? 'Customers pay on the order page with Stripe\'s own fields.' : (cfg('STRIPE_PUBLISHABLE_KEY', '') ? 'The publishable key is for the other mode (test or live), so customers go to Stripe\'s page to pay.' : 'Add STRIPE_PUBLISHABLE_KEY to show the payment fields on the order page. Until then customers go to Stripe\'s page to pay.') ?><?php endif; ?>
    </dd></div>
    <div><dt>Stripe updates</dt><dd><?= $on((bool) stripe_hook_secrets(), 'Set', 'Not set') ?>
      Stripe tells this system when a payment goes through, fails or is refunded. <a class="text-link" href="golive.php">Connect it on the Go live page</a>
      <details><summary>Set it up by hand</summary><p>In Stripe, under Developers, Webhooks, add the address <code><?= h(app_url('api/stripe-webhook.php')) ?></code> and put its signing secret in STRIPE_WEBHOOK_SECRET.</p><p class="codes"><?php foreach (STRIPE_EVENTS as $e): ?><code><?= h($e) ?></code> <?php endforeach; ?></p></details>
    </dd></div>
    <div><dt>Apple Pay and Google Pay</dt><dd>
      <?php $reg = setting('wallet_domain') === $host . '|' . (stripe_test_mode() ? 'test' : 'live'); ?>
      <?= $on($pay['wallets'] && $reg, 'Registered', 'Not registered') ?><?= h($host) ?> has to be registered with Stripe once, in test mode and again in live mode.
      <?php if (stripe_on()): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="wallets"><button class="btn btn-line" type="submit">Register <?= h($host) ?></button></form><?php endif; ?>
    </dd></div>
    <div><dt>PayPal</dt><dd>
      <?php if (!paypal_on()): ?><?= $on(false, '', 'Not connected') ?>Needs the company's own PayPal business account: Stripe can't take PayPal for businesses in the United States. Add PAYPAL_CLIENT_ID and PAYPAL_SECRET.
      <?php else: ?><?= $on(true, paypal_live() ? 'Live' : 'Sandbox (test)', '') ?><?= cfg('PAYPAL_WEBHOOK_ID', '') ? 'Webhook set.' : 'Add a webhook for <code>' . h(app_url('api/paypal-webhook.php')) . '</code> and put its id in PAYPAL_WEBHOOK_ID.' ?>
      <details><summary>Events to choose</summary><p class="codes"><?php foreach (PAYPAL_EVENTS as $e): ?><code><?= h($e) ?></code> <?php endforeach; ?></p></details><?php endif; ?>
    </dd></div>
    <div><dt>Sales tax</dt><dd>
      <?php if ($tax === null): ?><?= $on(false, '', 'Off') ?><?= stripe_on() ? 'Orders have no sales tax.' : 'Needs the Stripe keys.' ?>
      <?php elseif ($tax === 'active'): ?><?= $on(true, 'On', '') ?>Stripe Tax works it out from the shoot address, for the states where you've added a registration in Stripe. With no registration, tax is $0.
      <?php else: ?><?= $on(false, '', 'Not finished') ?>Finish the setup in your Stripe dashboard, under Tax: your address and your state registrations. Until then no tax is added.<?php endif; ?>
    </dd></div>
    <div><dt>Email</dt><dd>
      <?php $ms = mail_status(); ?>
      <?= $on((bool) $ms['ready'], 'Working', 'Not sending yet') ?><?= $ms['ready'] ? 'Sending through ' . h($ms['how']) . ' as ' . h($ms['from']) . '.' : h($ms['note']) ?>
      <a class="text-link" href="notifications.php?view=email">Emails and alerts</a>
    </dd></div>
    <div><dt>Text messages</dt><dd>
      <?php $no_sms = sms_problem(); ?>
      <?= $on($no_sms === '', sms_testing() ? 'Test copy' : 'Connected', 'Not connected') ?><?= $no_sms === '' ? 'The customer and you get a text when a payment arrives.' : h($no_sms) ?>
      <?php if ($no_sms !== ''): ?>Open an account for the company at twilio.com, get a US number there and register it for business texts (A2P 10DLC): without that the phone networks block them. Then add TWILIO_ACCOUNT_SID, TWILIO_AUTH_TOKEN and TWILIO_FROM (the number).<?php endif; ?>
      <a class="text-link" href="notifications.php?view=email#texts">Numbers and a test</a>
    </dd></div>
    <div><dt>Automations</dt><dd><?= $on($ran > time() - 1800, 'Running', 'Not running') ?><?= $ran ? 'Last checked ' . h(local_stamp(gmdate('Y-m-d H:i:s', $ran))) . '.' : 'Not checked yet.' ?> The schedule in GitHub (Actions, Booking reminders) checks every few minutes.</dd></div>
  </dl>
  <p class="hint">Keys and passwords live in the hosting panel's environment settings (or app/config.php), never on this page.</p>
</section>

<section class="card" id="twostep">
  <h2>Two step login</h2>
  <?php $mine = row('SELECT * FROM admins WHERE id = ?', [(int) $me['id']]); $codes = $_SESSION['totp_show'] ?? []; if (!loaded_ahead()) unset($_SESSION['totp_show']); ?>
  <?php if ($codes): ?>
    <p>Your backup codes. Each one works once, for a day without your phone. <strong>They are shown only now:</strong> write them down or print them.</p>
    <ul class="backup-codes"><?php foreach ($codes as $c): ?><li><?= h($c) ?></li><?php endforeach; ?></ul>
  <?php endif; ?>
  <?php if (twostep_on($mine)): ?>
    <p><?= $on(true, 'On', '') ?>Logging in as <?= h($me['email']) ?> needs the password and a code from your phone. <?= count(json_decode((string) $mine['totp_codes'], true) ?: []) ?> backup codes are left.</p>
    <details>
      <summary>New backup codes, or turn it off</summary>
      <form method="post">
        <?= csrf_field() ?>
        <?= input('current', '', 'Current password', ['id' => 'f-twostep-pass', 'type' => 'password', 'required' => true, 'autocomplete' => 'current-password']) ?>
        <div class="row-actions"><button class="btn" type="submit" name="action" value="twostep_codes">Make new backup codes</button>
        <button class="linkish" type="submit" name="action" value="twostep_off" data-confirm="Turn two step login off?">Turn it off</button></div>
      </form>
    </details>
  <?php elseif (!empty($_SESSION['totp_new'])): $secret = (string) $_SESSION['totp_new']; ?>
    <p>1. Open an authenticator app on your phone (Google Authenticator, Microsoft Authenticator or Apple Passwords) and scan this code.</p>
    <div class="twostep-qr" data-qr="<?= h(totp_uri($secret, $me['email'])) ?>"></div>
    <p class="hint">Can't scan it? Type this key in the app: <strong><?= h(trim(chunk_split($secret, 4, ' '))) ?></strong></p>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="twostep_on">
      <?= input('code', '', '2. Type the 6 digit code the app shows', ['inputmode' => 'numeric', 'autocomplete' => 'one-time-code', 'maxlength' => '7', 'required' => true]) ?>
      <button class="btn" type="submit">Turn on</button>
    </form>
  <?php else: ?>
    <p><?= $on(false, '', 'Off') ?>With this on, a stolen password alone doesn't open the dashboard: logging in also needs a code from your phone. Recommended for every login.</p>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="twostep_start"><button class="btn" type="submit">Turn on</button></form>
  <?php endif; ?>
</section>

<div class="cols" id="logins">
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
        <li><span><?= h($a['name'] ?: $a['email']) ?><br><span class="muted"><?= h($a['email']) ?><?= $a['last_login'] ? ', last in ' . h(local_stamp($a['last_login'])) : '' ?>, two step login <?= twostep_on($a) ? 'on' : 'off' ?></span></span>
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
