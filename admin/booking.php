<?php
/* One booking: change its status, time or price, send the invoice, record a payment. */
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
            if (!in_array($pay, ['unpaid', 'invoice_sent', 'paid', 'refunded', 'failed'], true)) throw new InvalidArgumentException('Pick a payment status.');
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
                'payment_status' => $pay,
                'day' => $day,
                'start_time' => $time,
                'duration_minutes' => $duration,
                'admin_notes' => clean($_POST['admin_notes'] ?? '', 5000),
                'hold_until' => $status === 'pending' ? $b['hold_until'] : null,
                'updated_at' => now_utc(),
            ];
            if ($pay === 'paid' && $b['payment_status'] !== 'paid') $data['paid_at'] = now_utc();
            update('bookings', $id, $data);
            $changes = [];
            if ($status !== $b['status']) $changes[] = 'status to ' . $status;
            if ($pay !== $b['payment_status']) $changes[] = 'payment to ' . str_replace('_', ' ', $pay);
            if ($moved) $changes[] = 'time to ' . short_date($day) . ' ' . nice_time($time);
            if ($changes) log_event($id, 'admin', $who . ' changed ' . implode(', ', $changes) . '.');
            $note = clean($_POST['email_note'] ?? '', 2000);
            if (!empty($_POST['notify'])) {
                $kind = $status !== $b['status'] && in_array($status, ['confirmed', 'cancelled', 'completed'], true) ? $status : ($moved ? 'rescheduled' : ($status === 'confirmed' ? 'confirmed' : ''));
                if ($kind === '') flash('Saved. No email was sent: nothing changed that the customer needs to hear about.', 'info');
                else flash(send_status_email(booking_by_id($id), $kind, $note) ? 'Saved and emailed the customer.' : 'Saved, but the email didn\'t send. Check the email settings.', 'ok');
            } else {
                flash('Saved.');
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
            log_event($id, 'admin', $who . ' set the price' . ($unknown ? ' (some amounts still to confirm).' : ' to ' . money($sub + $travel) . '.'));
            flash($b['stripe_invoice_id'] && $b['payment_status'] !== 'paid'
                ? 'Price saved. The Stripe invoice already sent still shows the old amount: void it in Stripe, then send a new one here.'
                : 'Price saved.');
        } elseif ($action === 'invoice') {
            if (!stripe_on()) throw new InvalidArgumentException('Add the Stripe key in the settings to send invoices from here.');
            if ($b['total_cents'] === null) throw new InvalidArgumentException('Set every amount in the price first.');
            if ($b['payment_status'] === 'paid') throw new InvalidArgumentException('This booking is already paid.');
            $nb = issue_invoice($b);
            if ($nb['status'] === 'pending') update('bookings', $id, ['status' => 'confirmed', 'updated_at' => now_utc()]);
            log_event($id, 'admin', $who . ' sent the Stripe invoice.');
            flash('Invoice sent through Stripe to ' . $b['email'] . '.');
        } elseif ($action === 'paid') {
            $how = clean($_POST['how'] ?? '', 80) ?: 'recorded in admin';
            mark_paid($b, $how . ', by ' . $who);
            flash('Marked as paid. The customer was emailed a receipt.');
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

$items = json_decode((string) $b['items'], true) ?: [];
$events = rows('SELECT * FROM events WHERE booking_id = ? ORDER BY id DESC', [$id]);
$address = trim($b['street'] . ($b['unit'] ? ', ' . $b['unit'] : '') . ', ' . $b['city'] . ', ' . $b['state'] . ' ' . $b['zip'], ', ');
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
  <h2>Price and payment</h2>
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

  <div class="pay-actions">
    <?php if ($b['invoice_url']): ?>
      <p>Stripe invoice: <a class="text-link" href="<?= h($b['invoice_url']) ?>" target="_blank" rel="noopener">open</a><?= $b['invoice_pdf'] ? ', <a class="text-link" href="' . h($b['invoice_pdf']) . '" target="_blank" rel="noopener">PDF</a>' : '' ?></p>
    <?php endif; ?>
    <?php if ($b['payment_status'] !== 'paid'): ?>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="invoice">
        <button class="btn" type="submit" <?= stripe_on() && $b['total_cents'] !== null ? '' : 'disabled' ?> data-confirm="Send a Stripe invoice for <?= h(money($b['total_cents'] === null ? null : (int) $b['total_cents'])) ?> to <?= h($b['email']) ?>?"><?= $b['stripe_invoice_id'] ? 'Send a new invoice' : 'Send invoice through Stripe' ?></button>
        <?php if (!stripe_on()): ?><p class="hint">Needs the Stripe key in the settings. Until then, invoice the customer the way you do today.</p><?php elseif ($b['total_cents'] === null): ?><p class="hint">Set every amount first.</p><?php endif; ?>
      </form>
      <form method="post" class="inline-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="paid">
        <?= select('how', 'check', 'Paid another way', ['check' => 'Check', 'cash' => 'Cash', 'bank transfer' => 'Bank transfer', 'card in person' => 'Card in person', 'other' => 'Other']) ?>
        <button class="btn btn-line" type="submit" data-confirm="Mark this booking as paid and email the customer a receipt?">Mark as paid</button>
      </form>
    <?php endif; ?>
  </div>
</section>

<section class="card">
  <h2>Status and time</h2>
  <form method="post" class="grid-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="save">
    <?= select('status', $b['status'], 'Booking status', ['pending' => 'Pending', 'confirmed' => 'Confirmed', 'completed' => 'Completed', 'cancelled' => 'Cancelled']) ?>
    <?= select('payment_status', $b['payment_status'], 'Payment status', ['unpaid' => 'Not paid', 'invoice_sent' => 'Invoice sent', 'paid' => 'Paid', 'refunded' => 'Refunded', 'failed' => 'Payment failed']) ?>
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
