<?php
/* Email alerts: who gets them, which ones are on, a test email, and the log of every
   email the system sent, with failed ones to send again. */
require __DIR__ . '/../app/admin.php';
$me = require_admin();
$who = admin_who($me);
// failed, or stuck "sending" for over ten minutes (see mail_log_retryable)
const FAILED_SQL = "(status = 'failed' OR (status = 'sending' AND updated_at < ?))";
function stuck_before(): string { return gmdate('Y-m-d H:i:s', time() - 600); }

if (is_post()) {
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'recipients') {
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
                notify_admin_change('admin_account', 'Alert recipients changed', 'Who gets email alerts changed', $who, ['Before: ' . $old, 'Now: ' . implode(', ', $list)], 'notifications.php');
            }
            flash('Saved. Alerts go to ' . implode(', ', $list) . '.');
        } elseif ($action === 'types') {
            $what = [];
            foreach (notify_types() as $type => [$name]) {
                $on = !empty($_POST['on'][$type]);
                if ($on !== notify_enabled($type)) $what[] = $name . ': ' . ($on ? 'on' : 'off');
                save_setting('notify_on_' . $type, $on ? '1' : '0');
            }
            // read the new choices, so turning "Logins and settings" off is respected now
            if ($what && setting_now('notify_on_admin_account', '1') !== '0') {
                notify_admin_change('admin_account', 'Alert choices changed', 'Which email alerts are on changed', $who, $what, 'notifications.php');
            }
            flash($what ? 'Saved.' : 'Nothing changed.');
        } elseif ($action === 'test') {
            $to = notify_recipients();
            if (!$to) throw new InvalidArgumentException('Add an address to send alerts to first.');
            $title = 'Test alert';
            $paras = ['Email alerts from your website and dashboard are working. When something happens, an email like this one arrives here.'];
            $rows = ['Date and time' => notify_stamp(), 'Sent to' => implode(', ', $to), 'Sent by' => $who];
            $o = ['label' => 'Test', 'note' => 'You get this because this address is set to receive website notifications.'];
            $button = ['Open notification settings', app_url('admin/notifications.php')];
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
    redirect('notifications.php' . (isset($_GET['show']) ? '?show=' . urlencode((string) $_GET['show']) : ''));
}

$status = mail_status();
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
    'status_rescheduled' => 'New time', 'status_cancelled' => 'Booking cancelled', 'status_completed' => 'Thank you'];
foreach (notify_types() as $k => $t) $type_names[$k] = $t[2];
$status_names = ['sent' => 'Sent', 'saved' => 'Saved only', 'failed' => 'Failed', 'sending' => 'Sending'];

admin_head('Notifications', 'notifications');
?>
<div class="page-head">
  <h1>Notifications</h1>
  <p class="muted">Email alerts about what happens on the website and in this dashboard, and a log of every email sent to you and to customers.</p>
</div>

<section class="card">
  <h2>Email delivery</h2>
  <dl class="facts">
    <div><dt>Status</dt><dd><?= $status['ready'] ? '<span class="badge badge-paid">Working</span> Sending through ' . h($status['how']) . '.' : '<span class="badge badge-failed">Not sending yet</span> ' . h($status['note']) ?></dd></div>
    <div><dt>Sent from</dt><dd><?= h($status['from'] ?: 'Not set') ?></dd></div>
    <div><dt>Alerts go to</dt><dd><?= h(implode(', ', $recipients) ?: 'Nobody yet') ?></dd></div>
    <div><dt>Last 7 days</dt><dd><?= $sent_week ?> sent<?= $last_ok ? ', last one ' . h(local_stamp($last_ok['sent_at'])) : '' ?>.
      <?php if ($failed_n): ?><a class="text-link" href="?show=failed"><?= $failed_n ?> failed</a><?php else: ?>None failed.<?php endif; ?></dd></div>
  </dl>
  <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="test">
    <button class="btn" type="submit">Send a test alert</button>
  </form>
</section>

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
    <p class="hint">Customers' own emails (confirmations, invoices, receipts) are always sent; these choices are only for alerts to you.</p>
    <button class="btn" type="submit">Save alert choices</button>
  </form>
</section>

<section class="card" id="log">
  <div class="log-head">
    <h2>Email log</h2>
    <nav class="log-filter" aria-label="Show">
      <?php foreach (['' => 'All', 'failed' => 'Failed' . ($failed_n ? ' (' . $failed_n . ')' : ''), 'alert' => 'Alerts to you', 'customer' => 'To customers'] as $k => $label): ?>
        <a href="notifications.php<?= $k !== '' ? '?show=' . $k : '' ?>#log"<?= $show === $k ? ' aria-current="page"' : '' ?>><?= h($label) ?></a>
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
          <?php if ((int) $r['attempts'] > 1): ?><br><span class="muted"><?= (int) $r['attempts'] ?> tries</span><?php endif; ?>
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
