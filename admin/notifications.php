<?php
/* Notifications: what happened on the website and in the dashboard (every alert is kept
   here, also when its email is off or failed), and with ?view=email who gets the emails,
   which ones are on, a test, and the log of every email, with failed ones to send again. */
require __DIR__ . '/../app/admin.php';
$me = require_admin();
$who = admin_who($me);
// failed, or stuck "sending" for over ten minutes (see mail_log_retryable)
const FAILED_SQL = "(status = 'failed' OR (status = 'sending' AND updated_at < ?))";
function stuck_before(): string { return gmdate('Y-m-d H:i:s', time() - 600); }

// open one: it counts as read, then its order or message opens
if (isset($_GET['open'])) {
    $a = row('SELECT * FROM alerts WHERE id = ?', [(int) $_GET['open']]);
    if ($a && !$a['read_at']) update('alerts', (int) $a['id'], ['read_at' => now_utc()]);
    redirect($a && preg_match('/^[a-z-]+\.php([?#][^\s]*)?$/', (string) $a['link']) ? $a['link'] : 'notifications.php');
}
$view = ($_GET['view'] ?? '') === 'email' ? 'email' : '';

if (is_post()) {
    if (($_POST['action'] ?? '') === 'read_all') {
        q('UPDATE alerts SET read_at = ? WHERE read_at IS NULL', [now_utc()]);
        flash('All marked as read.');
        redirect('notifications.php');
    }
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'smtp_pass') {
            if ((string) cfg('MAIL_TRANSPORT', 'log') !== 'smtp') throw new InvalidArgumentException('Emails aren\'t set to go through a mail server (MAIL_TRANSPORT), so there is no password to save.');
            if (smtp_pass_source() === 'env') throw new InvalidArgumentException('The password is already set in the hosting environment (SMTP_PASS), which is used instead.');
            $user = strtolower(clean($_POST['smtp_user'] ?? '', 190)) ?: (string) cfg('SMTP_USER', '');
            if (!valid_email($user)) throw new InvalidArgumentException('Enter the email address that should send the emails.');
            $pass = trim((string) ($_POST['smtp_pass'] ?? ''));
            unset($_POST['smtp_pass']);
            // Google shows app passwords in four groups of four letters
            if (preg_match('/(^|\.)(gmail|google|googlemail)\.com$/i', (string) cfg('SMTP_HOST', ''))) $pass = preg_replace('/\s+/', '', $pass);
            if ($pass === '') throw new InvalidArgumentException('Paste the app password first.');
            if (strlen($pass) > 200) throw new InvalidArgumentException('That is too long to be an app password.');
            try {
                smtp_login_test($pass, $user);
            } catch (Throwable $e) {
                throw new InvalidArgumentException('Not saved. ' . $e->getMessage());
            }
            save_setting('smtp_pass_enc', secret_lock($pass));
            save_setting('smtp_user', $user === strtolower((string) cfg('SMTP_USER', '')) ? '' : $user);
            save_setting('smtp_pass_saved', json_encode(['at' => now_utc(), 'by' => $who]));
            $pass = '';
            notify_admin_change('admin_account', 'Email account connected: ' . $user, 'The account that sends emails was connected', $who,
                ['Emails now go out from ' . $user . ', after a successful sign in'], 'notifications.php?view=email');
            $failed = (int) row('SELECT COUNT(*) AS n FROM email_log WHERE ' . FAILED_SQL, [stuck_before()])['n'];
            flash('The email account accepted the password and it\'s saved. Emails send from now on.'
                . ($failed ? ' Use "Send failed emails again" below for the ' . $failed . ' that failed before.' : ''));
        } elseif ($action === 'smtp_pass_remove') {
            if (smtp_pass_stored() === '') throw new InvalidArgumentException('No email password is saved here.');
            save_setting('smtp_pass_enc', '');
            save_setting('smtp_user', '');
            save_setting('smtp_pass_saved', '');
            flash('The saved email password was removed. Emails stop sending until a new one is added.');
        } elseif ($action === 'recipients') {
            $raw = (string) ($_POST['recipients'] ?? '');
            $bad = [];
            foreach (preg_split('/[\s,;]+/', strtolower($raw), -1, PREG_SPLIT_NO_EMPTY) as $e) if (!valid_email($e)) $bad[] = $e;
            if ($bad) throw new InvalidArgumentException('Check these addresses: ' . implode(', ', array_slice($bad, 0, 3)) . '.');
            $list = mail_recipients($raw);
            if (!$list) throw new InvalidArgumentException('Enter at least one email address.');
            if (count($list) > 5) throw new InvalidArgumentException('Use up to 5 addresses.');
            $old = implode(', ', notify_recipients());
            save_setting('notify_email', implode(', ', $list));
            if ($old !== implode(', ', $list)) {
                notify_admin_change('admin_account', 'Alert recipients changed', 'Who gets email alerts changed', $who, ['Before: ' . $old, 'Now: ' . implode(', ', $list)], 'notifications.php?view=email');
            }
            flash('Saved. Alerts go to ' . implode(', ', $list) . '.');
        } elseif ($action === 'sms_owner') {
            $list = [];
            foreach (preg_split('/[,;\n]+/', (string) ($_POST['sms_owner'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $p) {
                if (trim($p) === '') continue;
                if (($n = sms_number($p)) === '') throw new InvalidArgumentException('Check this number: ' . clean_line($p, 40) . '. Outside the United States, start with + and the country code.');
                if (!in_array($n, $list, true)) $list[] = $n;
            }
            if (count($list) > 3) throw new InvalidArgumentException('Use up to 3 numbers.');
            $words = fn(array $l) => implode(', ', array_map('sms_number_text', $l)) ?: 'nobody';
            $old = sms_owner_numbers();
            save_setting('sms_owner', implode(', ', $list));
            $now = $list ?: array_filter([sms_number((string) setting('phone', ''))]);
            if ($old !== $now) notify_admin_change('admin_account', 'Numbers for payment texts changed', 'Who gets texts about payments changed', $who, ['Before: ' . $words($old), 'Now: ' . $words($now)], 'notifications.php?view=email#texts');
            flash('Saved. Payment texts go to ' . $words($now) . '.');
        } elseif ($action === 'sms_test') {
            if (($why = sms_problem()) !== '') throw new InvalidArgumentException($why);
            $to = sms_owner_numbers();
            if (!$to) throw new InvalidArgumentException('Add a phone number first.');
            $said = [];
            $good = true;
            foreach ($to as $n) {
                try {
                    $id = sms_send($n, setting('business_name', '') . ': test text from your dashboard, sent ' . notify_stamp() . '. Payment texts will arrive here.');
                    if (!sms_testing()) sleep(4); // the phone networks answer a moment later
                    [$state, $bad] = sms_result($id);
                    if ($bad !== '') $good = false;
                    $said[] = sms_number_text($n) . ': ' . ($bad !== '' ? $bad : ['saved' => 'saved, not sent (this is the test copy)', 'delivered' => 'delivered'][$state] ?? 'on its way');
                } catch (Throwable $e) { $good = false; $said[] = sms_number_text($n) . ': ' . $e->getMessage(); }
            }
            flash(implode(' ', array_map(fn($s) => rtrim($s, '.') . '.', $said)), $good ? 'ok' : 'error');
        } elseif ($action === 'types') {
            $what = [];
            foreach (notify_types() as $type => [$name]) {
                $on = !empty($_POST['on'][$type]);
                if ($on !== notify_enabled($type)) $what[] = $name . ': ' . ($on ? 'on' : 'off');
                save_setting('notify_on_' . $type, $on ? '1' : '0');
            }
            // read the new choices, so turning "Logins and settings" off is respected now
            if ($what && setting_now('notify_on_admin_account', '1') !== '0') {
                notify_admin_change('admin_account', 'Alert choices changed', 'Which email alerts are on changed', $who, $what, 'notifications.php?view=email');
            }
            flash($what ? 'Saved.' : 'Nothing changed.');
        } elseif ($action === 'test') {
            $to = notify_recipients();
            if (!$to) throw new InvalidArgumentException('Add an address to send alerts to first.');
            $title = 'Test alert';
            $paras = ['Email alerts from your website and dashboard are working. When something happens, an email like this one arrives here.'];
            $rows = ['Date and time' => notify_stamp(), 'Sent to' => implode(', ', $to), 'Sent by' => $who];
            $o = ['label' => 'Test', 'note' => 'You get this because this address is set to receive website notifications.'];
            $button = ['Open notification settings', app_url('admin/notifications.php?view=email')];
            $ok = send_mail(implode(', ', $to), 'Test alert from your website', email_text($title, $paras, $rows, $button, [], $o), email_html($title, $paras, $rows, $button, [], $o),
                null, [], ['kind' => 'test', 'type' => 'test']);
            $err = $ok ? '' : (string) (row("SELECT error FROM email_log WHERE kind = 'test' ORDER BY id DESC LIMIT 1")['error'] ?? '');
            flash($ok ? 'Test alert sent to ' . implode(', ', $to) . '. It should arrive within a minute.' : 'The test didn\'t send: ' . ($err ?: 'check the email settings.'), $ok ? 'ok' : 'error');
        } elseif ($action === 'retry') {
            $id = (int) ($_POST['id'] ?? 0);
            $r = row('SELECT * FROM email_log WHERE id = ?', [$id]);
            if (!$r || !mail_log_retryable($r)) throw new InvalidArgumentException('That email isn\'t waiting to be sent again.');
            $ok = mail_retry($id);
            $err = $ok ? '' : (string) (row('SELECT error FROM email_log WHERE id = ?', [$id])['error'] ?? '');
            flash($ok ? 'Sent to ' . $r['recipient'] . '.' : 'Still not sent: ' . $err, $ok ? 'ok' : 'error');
        } elseif ($action === 'retry_all') {
            $failed = rows("SELECT id FROM email_log WHERE " . FAILED_SQL . " ORDER BY id DESC LIMIT 10", [stuck_before()]);
            $sent = 0;
            foreach ($failed as $r) if (mail_retry((int) $r['id'])) $sent++;
            $left = count($failed) - $sent;
            flash($sent . ' sent' . ($left ? ', ' . $left . ' still failing.' : '.'), $left ? 'error' : 'ok');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect('notifications.php?view=email' . (isset($_GET['show']) ? '&show=' . urlencode((string) $_GET['show']) : ''));
}

$status = mail_status();
$smtp = (string) cfg('MAIL_TRANSPORT', 'log') === 'smtp';
$saved = json_decode(setting_now('smtp_pass_saved'), true) ?: [];
$recipients = notify_recipients();
$show = (string) ($_GET['show'] ?? '');
$where = match ($show) {
    'failed' => FAILED_SQL,
    'alert' => "kind IN ('alert', 'test')",
    'customer' => "kind = 'customer'",
    default => '1 = 1',
};
$log = rows("SELECT id, kind, type, booking_id, recipient, subject, status, attempts, error, created_at, sent_at, updated_at FROM email_log WHERE $where ORDER BY id DESC LIMIT 100", $show === 'failed' ? [stuck_before()] : []);
$since = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
$sent_week = (int) row("SELECT COUNT(*) AS n FROM email_log WHERE status = 'sent' AND created_at >= ?", [$since])['n'];
$failed_n = (int) row('SELECT COUNT(*) AS n FROM email_log WHERE ' . FAILED_SQL, [stuck_before()])['n'];
$last_ok = row("SELECT sent_at FROM email_log WHERE status = 'sent' ORDER BY id DESC LIMIT 1");

$type_names = ['test' => 'Test', 'confirmation' => 'Booking confirmation', 'receipt' => 'Payment receipt', 'invoice_new' => 'Invoice',
    'invoice_again' => 'Invoice sent again', 'invoice_reminder' => 'Payment reminder', 'status_confirmed' => 'Booking confirmed',
    'payment_failed' => 'Payment failed', 'status_rescheduled' => 'New time', 'status_cancelled' => 'Booking cancelled', 'status_completed' => 'Thank you'];
foreach (EMAIL_TEMPLATES as $k => $t) $type_names += [$k => $t[0]]; // emails to customers (app/templates.php)
$type_names += ['invoice_due' => 'Invoice due today', 'invoice_overdue' => 'Invoice overdue'];
foreach (notify_types() as $k => $t) if (!isset($type_names[$k])) $type_names[$k] = $t[2];
$status_names = ['sent' => 'Sent', 'saved' => 'Saved only', 'failed' => 'Failed', 'sending' => 'Sending'];

admin_head('Notifications', 'notifications');
$unread = alerts_unread();
?>
<div class="page-head">
  <h1>Notifications</h1>
  <p class="muted"><?= $view === 'email' ? 'Who gets the alert emails, which ones are on, and every email sent to you and to customers.' : 'New orders, messages, payments and reminders, newest first. Each one is emailed to you as well.' ?></p>
</div>
<?= filter_tabs('notifications.php', 'view', $view, ['' => 'Alerts' . ($unread ? ' (' . $unread . ')' : ''), 'email' => 'Emails' . ($failed_n ? ' (' . $failed_n . ' failed)' : '')]) ?>
<?php if ($view === ''):
  $mine = ($_GET['from'] ?? '') === 'dashboard'; // what was done in the dashboard, kept as history
  $types = "'" . implode("','", array_keys(NOTIFY_TYPES[$mine ? 'dashboard' : 'website'])) . "'";
  $alerts = rows("SELECT * FROM alerts WHERE type IN ($types) ORDER BY id DESC LIMIT 200"); ?>
<section class="card">
  <div class="card-head">
    <?= filter_tabs('notifications.php', 'from', $mine ? 'dashboard' : '', ['' => 'From the website', 'dashboard' => 'Changes in the dashboard']) ?>
    <?php if ($unread): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="read_all"><button class="btn btn-line" type="submit">Mark all as read</button></form><?php endif; ?>
  </div>
  <?php if (!$alerts): ?><p class="muted">Nothing yet.</p><?php else: ?>
  <ul class="alerts">
    <?php foreach ($alerts as $a): ?>
      <li<?= $a['read_at'] ? '' : ' class="is-new"' ?>><a href="notifications.php?open=<?= (int) $a['id'] ?>">
        <strong><?= $a['read_at'] ? '' : '<span class="visually-hidden">New: </span>' ?><?= h($a['title']) ?></strong>
        <span><?= h((string) $a['body']) ?></span>
        <time><?= h(local_stamp($a['created_at'])) ?></time></a></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php admin_foot(); exit; endif; ?>

<section class="card">
  <h2>Email delivery</h2>
  <dl class="facts">
    <div><dt>Status</dt><dd><?= $status['ready'] ? '<span class="badge badge-paid">Working</span> Sending through ' . h($status['how']) . '.' : '<span class="badge badge-failed">Not sending yet</span> ' . h($status['note']) ?></dd></div>
    <div><dt>Sent from</dt><dd><?= h($status['from'] ?: 'Not set') ?></dd></div>
    <div><dt>Alerts go to</dt><dd><?= h(implode(', ', $recipients) ?: 'Nobody yet') ?></dd></div>
    <div><dt>Last 7 days</dt><dd><?= $sent_week ?> sent<?= $last_ok ? ', last one ' . h(local_stamp($last_ok['sent_at'])) : '' ?>.
      <?php if ($failed_n): ?><a class="text-link" href="?view=email&amp;show=failed#log"><?= $failed_n ?> failed</a><?php else: ?>None failed.<?php endif; ?></dd></div>
  </dl>
  <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="test">
    <button class="btn" type="submit">Send a test alert</button>
  </form>
</section>

<?php if ($smtp): ?>
<section class="card" id="password">
  <h2>Email account</h2>
  <?php if ($status['pass'] === 'env'): ?>
    <p>The password is set in the hosting environment (SMTP_PASS) and is used from there.</p>
  <?php else: ?>
    <p><?php if ($status['pass'] === 'saved'): ?>Saved<?= !empty($saved['at']) ? ' ' . h(local_stamp($saved['at'])) : '' ?><?= !empty($saved['by']) ? ' by ' . h($saved['by']) : '' ?>. To change it, paste a new one.
      <?php elseif ($status['pass'] === 'unreadable'): ?>The saved password can't be read any more. Paste it again.
      <?php else: ?>Nothing is sent until an account is connected. It can be <?= h(cfg('SMTP_USER', '')) ?>, or another Google account while you are testing.<?php endif; ?></p>
    <form method="post" class="inline-form" autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="action" value="smtp_pass">
      <?= input('smtp_user', smtp_user(), 'Email address that sends', ['type' => 'email', 'required' => true, 'autocomplete' => 'off', 'hint' => 'Customers see this address. Their answers go to ' . setting('email', '') . '.']) ?>
      <?= input('smtp_pass', '', 'App password of that account', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password', 'spellcheck' => 'false', 'autocapitalize' => 'off',
        'hint' => 'Not the normal password: Google makes one of 16 letters at myaccount.google.com/apppasswords. It is checked before it is saved, kept locked, and never shown again.']) ?>
      <button class="btn" type="submit">Check and save</button>
    </form>
    <?php if ($status['pass'] === 'saved' || $status['pass'] === 'unreadable'): ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="smtp_pass_remove">
        <button class="linkish" type="submit" data-confirm="Remove the saved email password? Emails stop sending until a new one is added.">Remove the saved password</button>
      </form>
    <?php endif; ?>
  <?php endif; ?>
</section>
<?php endif; ?>

<div class="cols">
  <section class="card">
    <h2>Who gets alerts</h2>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="recipients">
      <?= input('recipients', implode(', ', $recipients), 'Email addresses', ['type' => 'textarea', 'rows' => '3', 'required' => true,
        'hint' => 'Up to 5, separated by commas. Every alert goes to all of them.']) ?>
      <button class="btn" type="submit">Save</button>
    </form>
  </section>
  <section class="card" id="texts">
    <h2>Text messages</h2>
    <?php $no_sms = sms_problem(); ?>
    <p><?= $no_sms === '' ? '<span class="badge badge-paid">' . (sms_testing() ? 'Test copy' : 'Connected') . '</span> ' . (sms_testing() ? 'Texts are saved, not sent.' : 'Texts go out from ' . h(str_starts_with((string) cfg('TWILIO_FROM', ''), '+') ? sms_number_text((string) cfg('TWILIO_FROM', '')) : 'your Twilio messaging service') . '.')
      : '<span class="badge">Not connected</span> ' . h($no_sms) . ' They go through the company\'s own Twilio account: <a class="text-link" href="settings.php#connections">what to add</a>.' ?></p>
    <p>When a payment arrives, the customer and you each get a text. <a class="text-link" href="automations.php#a-sms_payment">Turn them on or off</a></p>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="sms_owner">
      <?= input('sms_owner', implode(', ', array_map('sms_number_text', sms_owner_numbers())), 'Your phone numbers', ['type' => 'textarea', 'rows' => '2',
        'hint' => 'Up to 3, separated by commas. Empty means your business phone. It has to be a mobile number that gets texts.']) ?>
      <button class="btn" type="submit">Save</button>
    </form>
    <?php if ($no_sms === ''): ?><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="sms_test"><button class="btn btn-line" type="submit">Send a test text</button></form><?php endif; ?>
  </section>
  <section class="card">
    <h2>Alerts on your phone</h2>
    <p>Alerts are normal emails, so your phone shows them like any other email. Sign in to an address above in the Gmail app (or your phone's mail app) and turn its notifications on.</p>
    <p class="hint">Alerts are sent from <?= h($status['from'] ?: 'the business email') ?>. Gmail doesn't pop up a notification for mail an account sends to itself, so for phone alerts add a second address, such as the owner's own Gmail. In Gmail's notification settings, choose All new mail so alerts aren't held back as low priority.</p>
  </section>
</div>

<section class="card">
  <h2>Which alerts to send</h2>
  <form method="post" class="notify-types">
    <?= csrf_field() ?><input type="hidden" name="action" value="types">
    <?php foreach (['website' => 'From the website', 'dashboard' => 'From this dashboard'] as $group => $heading): ?>
      <fieldset>
        <legend><?= h($heading) ?></legend>
        <?php foreach (NOTIFY_TYPES[$group] as $type => [$name, $desc]): ?>
          <label class="notify-type"><input type="checkbox" name="on[<?= h($type) ?>]" value="1"<?= notify_enabled($type) ? ' checked' : '' ?>>
            <span><strong><?= h($name) ?></strong><span class="muted"><?= h($desc) ?></span></span></label>
        <?php endforeach; ?>
      </fieldset>
    <?php endforeach; ?>
    <p class="hint">These choices are only for alerts to you. Emails to customers have their own switches under <a href="automations.php">Automations</a>.</p>
    <button class="btn" type="submit">Save alert choices</button>
  </form>
</section>

<section class="card" id="log">
  <div class="log-head">
    <h2>Email log</h2>
    <nav class="log-filter" aria-label="Show">
      <?php foreach (['' => 'All', 'failed' => 'Failed' . ($failed_n ? ' (' . $failed_n . ')' : ''), 'alert' => 'Alerts to you', 'customer' => 'To customers'] as $k => $label): ?>
        <a href="notifications.php?view=email<?= $k !== '' ? '&amp;show=' . $k : '' ?>#log"<?= $show === $k ? ' aria-current="page"' : '' ?>><?= h($label) ?></a>
      <?php endforeach; ?>
    </nav>
  </div>
  <?php if ($failed_n): ?>
    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="retry_all">
      <button class="btn btn-line" type="submit">Send failed emails again</button> <span class="hint">Up to 10 at a time, newest first.</span>
    </form>
  <?php endif; ?>
  <?php if ($log): ?>
  <div class="table-wrap"><table class="log">
    <thead><tr><th>When</th><th>What</th><th>To</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($log as $r):
      $st = mail_log_retryable($r) && $r['status'] === 'sending' ? 'failed' : $r['status']; ?>
      <tr>
        <td><?= h(local_stamp($r['created_at'])) ?></td>
        <td><strong><?= h($type_names[$r['type']] ?? ucfirst(str_replace('_', ' ', $r['type']))) ?></strong><br>
          <span class="muted"><?= h($r['subject']) ?></span>
          <?php if ($r['booking_id']): ?><br><a class="text-link" href="booking.php?id=<?= (int) $r['booking_id'] ?>">Booking</a><?php endif; ?></td>
        <td class="to"><?= implode('<br>', array_map('h', mail_recipients($r['recipient']) ?: [$r['recipient']])) ?></td>
        <td><span class="badge badge-<?= $st === 'sent' ? 'paid' : ($st === 'failed' ? 'failed' : 'pending') ?>"><?= h($status_names[$st] ?? $st) ?></span>
          <?php if ((int) $r['attempts'] > 1 && $r['type'] !== 'reset_code'): ?><br><span class="muted"><?= (int) $r['attempts'] ?> tries</span><?php endif; ?>
          <?php if ($st === 'failed' && $r['error']): ?><br><span class="log-error"><?= h($r['error']) ?></span><?php endif; ?></td>
        <td><?php if ($st === 'failed'): ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="retry"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="linkish nowrap" type="submit">Send again</button></form>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php else: ?>
    <p class="muted"><?= $show === 'failed' ? 'No failed emails.' : 'No emails yet.' ?></p>
  <?php endif; ?>
</section>
<?php admin_foot();
