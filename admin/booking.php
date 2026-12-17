<?php
/* One booking: change its status, time or price, send the invoice, record payments. */
require __DIR__ . '/../app/admin.php';
$me = require_admin();

$b = booking_by_id((int) ($_GET['id'] ?? 0));
if (!$b) { http_response_code(404); admin_head('Not found', 'bookings'); echo '<p>That booking doesn\'t exist. <a class="text-link" href="bookings.php">Back to bookings</a></p>'; admin_foot(); exit; }
$id = (int) $b['id'];
$self = 'booking.php?id=' . $id;
$who = $me['name'] ?: $me['email'];

if (is_post()) {
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'save') {
            $status = (string) ($_POST['status'] ?? $b['status']);
            $pay = (string) ($_POST['payment_status'] ?? $b['payment_status']);
            if (!in_array($status, ['pending', 'confirmed', 'completed', 'cancelled'], true)) throw new InvalidArgumentException('Pick a status.');
            if (!isset(PAY_LABELS[$pay])) throw new InvalidArgumentException('Pick a payment status.');
            $day = (string) ($_POST['day'] ?? '');
            $time = substr((string) ($_POST['start_time'] ?? ''), 0, 5);
            $duration = max(15, min(1440, (int) ($_POST['duration_minutes'] ?? $b['duration_minutes'])));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || !preg_match('/^\d{2}:\d{2}$/', $time)) throw new InvalidArgumentException('Enter a date and a start time.');
            $moved = $day !== $b['day'] || $time !== $b['start_time'] || $duration !== (int) $b['duration_minutes'];
            if ($moved && in_array($status, ACTIVE_STATUSES, true) && empty($_POST['override'])) {
                $clash = false;
                foreach (busy_on($day, $id) as [$s, $e]) {
                    if (minutes($time) < $e && minutes($time) + $duration > $s) $clash = true;
                }
                if ($clash) throw new InvalidArgumentException('That time overlaps another booking (including travel time). Tick "Book it anyway" to keep it.');
            }
            $data = [
                'status' => $status,
                'payment_status' => $pay === 'paid' && $b['payment_status'] !== 'paid' ? $b['payment_status'] : $pay,
                'day' => $day,
                'start_time' => $time,
                'duration_minutes' => $duration,
                'admin_notes' => clean($_POST['admin_notes'] ?? '', 5000),
                'hold_until' => $status === 'pending' ? $b['hold_until'] : null,
                'updated_at' => now_utc(),
            ];
            update('bookings', $id, $data);
            // "Paid" chosen here records a payment for whatever is still owed
            if ($pay === 'paid' && $b['payment_status'] !== 'paid') mark_paid(booking_by_id($id), 'marked paid in admin', '', null, false, $who);
            if ($status === 'cancelled' && $b['status'] !== 'cancelled') void_invoice(booking_by_id($id), 'the booking was cancelled');
            $changes = [];
            if ($status !== $b['status']) $changes[] = 'status to ' . $status;
            if ($pay !== $b['payment_status']) $changes[] = 'payment to ' . strtolower(pay_label($pay));
            if ($moved) $changes[] = 'time to ' . short_date($day) . ' ' . nice_time($time);
            $event_id = $changes ? log_event($id, 'admin', $who . ' changed ' . implode(', ', $changes) . '.') : 0;
            $note = clean($_POST['email_note'] ?? '', 2000);
            $customer = null; // emailed the customer: true, false (failed) or null (not asked)
            if (!empty($_POST['notify'])) {
                $kind = $status !== $b['status'] && in_array($status, ['confirmed', 'cancelled', 'completed'], true) ? $status : ($moved ? 'rescheduled' : ($status === 'confirmed' ? 'confirmed' : ''));
                if ($kind === '') flash('Saved. No email was sent: nothing changed that the customer needs to hear about.', 'info');
                else flash(($customer = send_status_email(booking_by_id($id), $kind, $note)) ? 'Saved and emailed the customer.' : 'Saved, but the email didn\'t send. Check the email settings.', 'ok');
            } else {
                flash('Saved.');
            }
            // the business's alert: one email for this save, about its biggest change
            // (a payment marked "Paid" here sends its own alert from mark_paid)
            if ($event_id) {
                $what = [];
                if ($status !== $b['status']) $what[] = 'Status: ' . ucfirst($b['status']) . ' to ' . ucfirst($status);
                if ($moved) $what[] = 'Time: ' . short_date($b['day']) . ', ' . nice_time($b['start_time']) . ' to ' . short_date($day) . ', ' . nice_time($time) . ($duration !== (int) $b['duration_minutes'] ? ' (' . $duration . ' minutes)' : '');
                $pay_changed = $pay !== $b['payment_status'] && $pay !== 'paid';
                if ($pay_changed) $what[] = 'Payment: ' . pay_label($b['payment_status']) . ' to ' . pay_label($pay);
                $told = $customer === true ? 'The customer was emailed.' : ($customer === false ? 'The email to the customer didn\'t send.' : 'The customer wasn\'t emailed.');
                $nb = booking_by_id($id);
                $options = [];
                if ($status !== $b['status']) {
                    $word = status_change_words($b['status'], $status);
                    $options[] = ['admin_status', 'Booking ' . $word . ': ' . $b['ref'] . ', ' . $b['name'], 'Booking ' . $b['ref'] . ' was ' . $word];
                }
                if ($moved) $options[] = ['admin_reschedule', 'Booking rescheduled: ' . $b['ref'] . ' to ' . short_day($day) . ' at ' . nice_time($time), 'Booking ' . $b['ref'] . ' was rescheduled'];
                if ($pay_changed) $options[] = ['admin_payment', 'Payment status changed to ' . strtolower(pay_label($pay)) . ': ' . $b['ref'] . ', ' . $b['name'], 'Payment status of ' . $b['ref'] . ' changed'];
                foreach ($options as [$type, $subject, $title]) {
                    if (!notify_enabled($type)) continue;
                    notify_booking_alert($type, 'admin:' . $event_id, $nb, $subject, $title, [h($who) . ' made this change in the dashboard. ' . $told],
                        ['Changed by' => $who, 'What changed' => implode("\n", $what)]);
                    break;
                }
            }
        } elseif ($action === 'price') {
            $items = [];
            $labels = (array) ($_POST['label'] ?? []);
            $amounts = (array) ($_POST['amount'] ?? []);
            foreach ($labels as $i => $label) {
                $label = clean((string) $label, 200);
                if ($label === '') continue;
                $items[] = ['label' => $label, 'cents' => parse_money((string) ($amounts[$i] ?? '')), 'kind' => 'line'];
            }
            if (!$items) throw new InvalidArgumentException('Keep at least one price line.');
            $travel = parse_money((string) ($_POST['travel'] ?? ''));
            $unknown = $travel === null;
            $sub = 0;
            foreach ($items as $it) { if ($it['cents'] === null) $unknown = true; else $sub += $it['cents']; }
            update('bookings', $id, [
                'items' => json_encode($items, JSON_UNESCAPED_UNICODE),
                'travel_fee_cents' => $travel,
                'subtotal_cents' => $sub,
                'total_cents' => $unknown ? null : $sub + $travel,
                'updated_at' => now_utc(),
            ]);
            $event_id = log_event($id, 'admin', $who . ' set the price' . ($unknown ? ' (some amounts still to confirm).' : ' to ' . money($sub + $travel) . '.'));
            $inv = current_invoice($b);
            $new_total = $unknown ? null : $sub + $travel;
            notify_booking_alert('admin_invoice', 'admin:' . $event_id, $b, 'Price updated: ' . $b['ref'] . ', ' . $b['name'] . ', ' . ($unknown ? 'some amounts to confirm' : money($new_total)),
                'The price of ' . $b['ref'] . ' was updated', [h($who) . ' changed the price in the dashboard.'
                    . ($inv && $inv['status'] !== 'void' && $new_total !== (int) $inv['total_cents'] ? ' Invoice ' . h($inv['number']) . ' still shows the old total until a new invoice is sent.' : '')],
                ['Changed by' => $who, 'Old total' => money($b['total_cents'] === null ? null : (int) $b['total_cents']), 'New total' => $unknown ? 'To be confirmed' : money($new_total)]);
            flash($inv && $inv['status'] !== 'void' && $new_total !== (int) $inv['total_cents']
                ? 'Price saved. Invoice ' . $inv['number'] . ' still shows ' . money((int) $inv['total_cents'], true) . ': send a new invoice to replace it.'
                : 'Price saved.');
        } elseif ($action === 'invoice') {
            [$nb, $inv, $sent] = issue_invoice($b, $who);
            notify_booking_alert('admin_invoice', 'invoice_created:' . (int) $inv['id'], $nb, 'Invoice created' . ($sent ? ' and sent' : '') . ': ' . $inv['number'] . ', ' . $nb['name'] . ', ' . money((int) $inv['total_cents'], true),
                'Invoice ' . $inv['number'] . ' was created', [h($who) . ' made a new invoice in the dashboard. '
                    . ($inv['status'] === 'paid' ? 'It\'s already paid in full, so it wasn\'t emailed.' : ($sent ? 'It was emailed to ' . h($nb['email']) . '.' : 'The email to the customer didn\'t send.'))],
                ['Changed by' => $who, 'Invoice' => $inv['number'], 'Total' => money((int) $inv['total_cents'], true), 'Due' => short_day($inv['due_on'])]);
            flash($inv['status'] === 'paid'
                ? 'Invoice ' . $inv['number'] . ' made. It\'s already paid in full, so it wasn\'t emailed.'
                : ($sent ? 'Invoice ' . $inv['number'] . ' made and emailed to ' . $b['email'] . '.' : 'Invoice ' . $inv['number'] . ' made, but the email didn\'t send. Check the email settings, then use "Email it again".'),
                $sent || $inv['status'] === 'paid' ? 'ok' : 'error');
        } elseif ($action === 'resend' || $action === 'remind') {
            $inv = current_invoice($b);
            if (!$inv) throw new InvalidArgumentException('There is no invoice to send yet.');
            $ok = send_invoice_email($b, $inv, $action === 'remind' ? 'reminder' : 'again');
            if ($ok) {
                $event_id = log_event($id, 'admin', $who . ($action === 'remind' ? ' sent a payment reminder.' : ' emailed the invoice again.'));
                notify_booking_alert('admin_invoice', 'admin:' . $event_id, $b, ($action === 'remind' ? 'Payment reminder sent: ' : 'Invoice sent again: ') . $inv['number'] . ', ' . $b['name'],
                    $action === 'remind' ? 'A payment reminder was sent' : 'Invoice ' . $inv['number'] . ' was sent again',
                    [h($who) . ($action === 'remind' ? ' emailed a payment reminder for ' : ' emailed invoice ') . h($inv['number']) . ' to ' . h($b['email']) . '.'],
                    ['Changed by' => $who, 'Invoice' => $inv['number'] . ', ' . strtolower(invoice_state_label($inv)), 'Amount due' => money(invoice_balance($inv), true)]);
            }
            flash($ok ? ($action === 'remind' ? 'Reminder emailed to ' : 'Invoice emailed again to ') . $b['email'] . '.' : 'The email didn\'t send. Check the email settings.', $ok ? 'ok' : 'error');
        } elseif ($action === 'due') {
            $inv = current_invoice($b);
            $due = (string) ($_POST['due_on'] ?? '');
            if (!$inv || $inv['status'] !== 'open') throw new InvalidArgumentException('Only an unpaid invoice has a due date to change.');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) || $due < $inv['issued_on']) throw new InvalidArgumentException('Pick a due date on or after the day the invoice was made.');
            update('invoices', (int) $inv['id'], ['due_on' => $due, 'updated_at' => now_utc()]);
            $event_id = log_event($id, 'admin', $who . ' moved the due date of ' . $inv['number'] . ' to ' . short_day($due) . '.');
            notify_booking_alert('admin_invoice', 'admin:' . $event_id, $b, 'Invoice due date changed: ' . $inv['number'] . ' now due ' . short_day($due),
                'The due date of ' . $inv['number'] . ' changed', [h($who) . ' moved the due date in the dashboard.'],
                ['Changed by' => $who, 'Due date' => short_day($inv['due_on']) . ' to ' . short_day($due)]);
            flash('Due date changed.');
        } elseif ($action === 'payment') {
            $amount = parse_money((string) ($_POST['amount'] ?? ''));
            if ($amount === null || $amount <= 0) throw new InvalidArgumentException('Enter the amount received, like 350 or 350.50.');
            $method = (string) ($_POST['method'] ?? '');
            if (!isset(PAY_METHODS[$method])) throw new InvalidArgumentException('Pick how it was paid.');
            $ref = clean($_POST['reference'] ?? '', 120);
            if ($ref !== '' && row('SELECT id FROM payments WHERE booking_id = ? AND reference = ?', [$id, $ref])) throw new InvalidArgumentException('A payment with that reference is already recorded.');
            $nb = mark_paid($b, $method, $ref, $amount, !empty($_POST['receipt']), $who);
            flash($nb['payment_status'] === 'paid'
                ? 'Payment recorded. The booking is paid in full' . (!empty($_POST['receipt']) ? ' and the customer was emailed a receipt.' : '.')
                : 'Payment recorded. Part of the invoice is still owed.');
        } elseif ($action === 'note') {
            $note = clean($_POST['note'] ?? '', 1000);
            if ($note !== '') log_event($id, 'note', $who . ': ' . $note);
            flash('Note added.');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    } catch (Throwable $e) {
        error_log('Admin booking action failed: ' . $e->getMessage());
        flash('That didn\'t work: ' . $e->getMessage(), 'error');
    }
    redirect($self);
}

sync_overdue();
$b = booking_by_id($id);
$items = json_decode((string) $b['items'], true) ?: [];
$inv = current_invoice($b);
$all_invoices = rows('SELECT * FROM invoices WHERE booking_id = ? ORDER BY id DESC', [$id]);
$payments = payments_of($id);
$events = rows('SELECT * FROM events WHERE booking_id = ? ORDER BY id DESC', [$id]);
$address = booking_address($b);
$maps = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address);

admin_head($b['ref'], 'bookings');
?>
<p class="crumbs"><a class="text-link" href="bookings.php">Bookings</a></p>
<div class="page-head">
  <h1><?= h($b['ref']) ?> <?= badge($b['status']) ?> <?= badge($b['payment_status']) ?></h1>
  <p class="muted">Booked <?= h(local_stamp($b['created_at'])) ?>, <?= $b['payment_method'] === 'card' ? 'paying by card online' : 'paying by invoice' ?></p>
</div>

<div class="cols">
  <section class="card">
    <h2>Shoot</h2>
    <dl class="facts">
      <div><dt>When</dt><dd><?= h(nice_date($b['day'])) ?><br><?= h(nice_time($b['start_time'])) ?>, about <?= round((int) $b['duration_minutes'] / 60, 1) ?> hours</dd></div>
      <div><dt>Service</dt><dd><?= h($b['service_name']) ?><?php if ($b['package_name']): ?><br><?= h($b['package_name']) ?><?= $b['size_label'] ? ', ' . h($b['size_label']) : '' ?><?php endif; ?></dd></div>
      <div><dt>Address</dt><dd><?= h($address) ?><br><a class="text-link" href="<?= h($maps) ?>" target="_blank" rel="noopener">Open in Google Maps</a></dd></div>
      <div><dt>Area</dt><dd><?= h($b['area_name']) ?></dd></div>
      <?php if ($b['details'] !== ''): ?><div><dt>Details</dt><dd class="pre"><?= h($b['details']) ?></dd></div><?php endif; ?>
    </dl>
  </section>
  <section class="card">
    <h2>Customer</h2>
    <dl class="facts">
      <div><dt>Name</dt><dd><?= h($b['name']) ?><?= $b['company'] ? '<br>' . h($b['company']) : '' ?></dd></div>
      <div><dt>Email</dt><dd><a class="text-link" href="mailto:<?= h($b['email']) ?>?subject=<?= rawurlencode('Your booking ' . $b['ref']) ?>"><?= h($b['email']) ?></a></dd></div>
      <div><dt>Phone</dt><dd><a class="text-link" href="tel:<?= h(preg_replace('/[^0-9+]/', '', $b['phone'])) ?>"><?= h($b['phone']) ?></a></dd></div>
      <div><dt>Their page</dt><dd><a class="text-link" href="<?= h(booking_link($b)) ?>" target="_blank" rel="noopener">What the customer sees</a></dd></div>
    </dl>
  </section>
</div>

<section class="card">
  <h2>Price</h2>
  <form method="post" class="price-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="price">
    <div class="table-wrap"><table class="lines">
      <thead><tr><th>Line</th><th class="num">Amount (USD)</th></tr></thead>
      <tbody>
      <?php foreach ($items as $i => $it): ?>
        <tr><td><label class="visually-hidden" for="l<?= $i ?>">Line</label><input id="l<?= $i ?>" name="label[]" value="<?= h($it['label']) ?>"></td>
            <td class="num"><label class="visually-hidden" for="a<?= $i ?>">Amount</label><input id="a<?= $i ?>" name="amount[]" inputmode="decimal" value="<?= h(money_input($it['cents'] === null ? null : (int) $it['cents'])) ?>" placeholder="To confirm"></td></tr>
      <?php endforeach; ?>
        <tr><td><label class="visually-hidden" for="lnew">New line</label><input id="lnew" name="label[]" placeholder="Add a line, for example Extra drone video"></td>
            <td class="num"><label class="visually-hidden" for="anew">Amount</label><input id="anew" name="amount[]" inputmode="decimal" placeholder="0"></td></tr>
        <tr><td>Travel fee, <?= h($b['area_name']) ?></td>
            <td class="num"><label class="visually-hidden" for="travel">Travel fee</label><input id="travel" name="travel" inputmode="decimal" value="<?= h(money_input($b['travel_fee_cents'] === null ? null : (int) $b['travel_fee_cents'])) ?>" placeholder="To confirm"></td></tr>
      </tbody>
      <tfoot><tr><th>Total</th><th class="num"><?= h(money($b['total_cents'] === null ? null : (int) $b['total_cents'], true)) ?></th></tr></tfoot>
    </table></div>
    <p class="hint">Empty an amount to mark it "to be confirmed". Clear a line's name to remove it.</p>
    <button class="btn btn-line" type="submit">Save price</button>
  </form>

</section>

<section class="card" id="invoice">
  <div class="card-head"><h2>Invoice and payments</h2><span><?= badge($b['payment_status']) ?></span></div>
  <?php if ($inv): ?>
    <?php $state = invoice_state($inv); $owed = invoice_balance($inv); ?>
    <dl class="facts">
      <div><dt>Invoice</dt><dd><strong><?= h($inv['number']) ?></strong> <?= badge($state) ?></dd></div>
      <div><dt>Issued</dt><dd><?= h(short_day($inv['issued_on'])) ?><?= $inv['sent_at'] ? ', emailed ' . h(local_stamp($inv['sent_at'])) : ', not emailed yet' ?></dd></div>
      <div><dt>Due</dt><dd><?= $inv['status'] === 'paid' ? 'Paid ' . h(local_day_of($inv['paid_at'])) : h(short_day($inv['due_on'])) ?><?= $inv['reminded_at'] ? '<br><span class="muted">Reminder sent ' . h(local_stamp($inv['reminded_at'])) . '</span>' : '' ?></dd></div>
      <div><dt>Total</dt><dd><?= h(money((int) $inv['total_cents'], true)) ?></dd></div>
      <div><dt>Paid</dt><dd><?= h(money((int) $inv['paid_cents'], true)) ?></dd></div>
      <div><dt>Amount due</dt><dd><strong><?= h(money($owed, true)) ?></strong></dd></div>
    </dl>
    <?php if ($b['total_cents'] !== null && (int) $b['total_cents'] !== (int) $inv['total_cents']): ?>
      <p class="flash flash-info">The price is now <?= h(money((int) $b['total_cents'], true)) ?> but this invoice shows <?= h(money((int) $inv['total_cents'], true)) ?>. Send a new invoice to replace it.</p>
    <?php endif; ?>
    <div class="btn-row">
      <a class="btn btn-line" href="invoice.php?id=<?= (int) $inv['id'] ?>" target="_blank" rel="noopener">Open PDF</a>
      <a class="btn btn-line" href="invoice.php?id=<?= (int) $inv['id'] ?>&amp;download=1">Download PDF</a>
      <?php if ($owed > 0): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="resend"><button class="btn btn-line" type="submit" data-confirm="Email invoice <?= h($inv['number']) ?> to <?= h($b['email']) ?> again?">Email it again</button></form>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="remind"><button class="btn btn-line" type="submit" data-confirm="Email a payment reminder to <?= h($b['email']) ?>?">Send a reminder</button></form>
      <?php endif; ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="invoice"><button class="btn btn-line" type="submit" <?= $b['total_cents'] === null ? 'disabled' : '' ?> data-confirm="Replace <?= h($inv['number']) ?> with a new invoice for <?= h(money($b['total_cents'] === null ? null : (int) $b['total_cents'], true)) ?> and email it to <?= h($b['email']) ?>?">Send a new invoice</button></form>
    </div>
    <?php if ($inv['status'] === 'open'): ?>
      <form method="post" class="inline-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="due">
        <?= input('due_on', $inv['due_on'], 'Due date', ['type' => 'date', 'min' => $inv['issued_on'], 'required' => true]) ?>
        <button class="btn btn-line" type="submit">Change due date</button>
      </form>
    <?php endif; ?>
  <?php else: ?>
    <p><?= $b['total_cents'] === null ? 'No invoice yet. Set every amount in the price above, then make the invoice.' : 'No invoice yet.' ?></p>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="invoice">
      <button class="btn" type="submit" <?= $b['total_cents'] === null || (int) $b['total_cents'] <= 0 ? 'disabled' : '' ?> data-confirm="Make an invoice for <?= h(money($b['total_cents'] === null ? null : (int) $b['total_cents'], true)) ?> and email it to <?= h($b['email']) ?>?">Make and email the invoice</button>
    </form>
  <?php endif; ?>

  <?php if ($b['payment_status'] !== 'paid' || ($inv && invoice_balance($inv) > 0)): ?>
    <h3>Record a payment</h3>
    <form method="post" class="inline-form">
      <?= csrf_field() ?><input type="hidden" name="action" value="payment">
      <?= input('amount', money_input($inv ? invoice_balance($inv) : ($b['total_cents'] === null ? null : (int) $b['total_cents'])), 'Amount (USD)', ['inputmode' => 'decimal', 'required' => true]) ?>
      <?= select('method', 'check', 'Paid by', PAY_METHODS) ?>
      <?= input('reference', '', 'Reference (optional)', ['placeholder' => 'Check number or note']) ?>
      <button class="btn" type="submit" data-confirm="Record this payment?">Record payment</button>
      <div class="checks"><?= checkbox('receipt', true, 'Email the customer a receipt') ?></div>
    </form>
    <?php if (stripe_on()): ?><p class="hint">Card payments made online are recorded here by themselves.</p><?php endif; ?>
  <?php endif; ?>

  <h3>Payment history</h3>
  <?php if (!$payments): ?><p class="muted">No payments yet.</p><?php else: ?>
  <div class="table-wrap"><table class="lines">
    <thead><tr><th>Date</th><th>How</th><th>Reference</th><th>By</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($payments as $p): ?>
      <tr><td><?= h(local_stamp($p['created_at'])) ?></td><td><?= h(ucfirst((string) $p['method'])) ?></td><td><?= h((string) $p['reference']) ?></td><td><?= h((string) ($p['created_by'] ?? '')) ?></td>
        <td class="num"><?= (int) $p['amount_cents'] < 0 ? 'Refund ' : '' ?><?= h(money(abs((int) $p['amount_cents']), true)) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <?php $older = array_values(array_filter($all_invoices, fn($x) => $x['status'] === 'void')); if ($older): ?>
    <p class="muted">Earlier invoices: <?php foreach ($older as $i => $o): ?><?= $i ? ', ' : '' ?><a class="text-link" href="invoice.php?id=<?= (int) $o['id'] ?>" target="_blank" rel="noopener"><?= h($o['number']) ?></a><?php endforeach; ?> (replaced)</p>
  <?php endif; ?>
</section>

<section class="card">
  <h2>Status and time</h2>
  <form method="post" class="grid-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="save">
    <?= select('status', $b['status'], 'Booking status', ['pending' => 'Pending', 'confirmed' => 'Confirmed', 'completed' => 'Completed', 'cancelled' => 'Cancelled']) ?>
    <?= select('payment_status', $b['payment_status'], 'Payment status', PAY_LABELS) ?>
    <?= input('day', $b['day'], 'Date', ['type' => 'date', 'required' => true]) ?>
    <?= input('start_time', $b['start_time'], 'Start time', ['type' => 'time', 'step' => '900', 'required' => true]) ?>
    <?= input('duration_minutes', $b['duration_minutes'], 'Length in minutes', ['type' => 'number', 'min' => '15', 'max' => '1440', 'step' => '15']) ?>
    <div class="span-all"><?= input('admin_notes', $b['admin_notes'] ?? '', 'Private notes', ['type' => 'textarea', 'rows' => '3', 'hint' => 'Only you see these.']) ?></div>
    <div class="span-all checks">
      <?= checkbox('notify', false, 'Email the customer about this change') ?>
      <?= checkbox('override', false, 'Book it anyway if it overlaps another booking') ?>
    </div>
    <div class="span-all"><?= input('email_note', '', 'Add a message to the email (optional)', ['type' => 'textarea', 'rows' => '2']) ?></div>
    <div class="span-all"><button class="btn" type="submit">Save changes</button></div>
  </form>
</section>

<section class="card">
  <h2>History</h2>
  <form method="post" class="inline-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="note">
    <?= input('note', '', 'Add a note', ['placeholder' => 'Called the customer, gate code changed']) ?>
    <button class="btn btn-line" type="submit">Add</button>
  </form>
  <ol class="history">
    <?php foreach ($events as $e): ?>
      <li class="ev-<?= h($e['type']) ?>"><time><?= h(local_stamp($e['created_at'])) ?></time> <?= h($e['message']) ?></li>
    <?php endforeach; ?>
  </ol>
</section>
<?php admin_foot();
