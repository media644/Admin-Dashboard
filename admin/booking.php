<?php
/* One order and its booking: price, invoice, payments, agreement, delivery, status, time,
   what runs by itself for it, and history. */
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
            if (!in_array($status, ['pending', 'confirmed', 'completed', 'cancelled'], true)) throw new InvalidArgumentException('Choose a status.');
            if (!isset(PAY_LABELS[$pay])) throw new InvalidArgumentException('Choose a payment status.');
            $day = (string) ($_POST['day'] ?? '');
            $time = substr((string) ($_POST['start_time'] ?? ''), 0, 5);
            $duration = max(15, min(1440, (int) ($_POST['duration_minutes'] ?? $b['duration_minutes'])));
            $free = ($_POST['block_minutes'] ?? '') === '' ? null : max(15, min(WHOLE_DAY, (int) $_POST['block_minutes'])); // the calendar block
            // both can stay empty on an order that was placed without them
            $dated = $day !== '' || $time !== '' || asks_day($b);
            if ($dated && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || !preg_match('/^\d{2}:\d{2}$/', $time))) throw new InvalidArgumentException('Enter a date and a start time.');
            // the finished media goes out only once it's paid (or Net 30 was approved)
            $block = delivery_block($b);
            if ($status === 'completed' && $b['status'] !== 'completed' && $block !== null && $pay !== 'paid' && empty($_POST['deliver_anyway'])) {
                throw new InvalidArgumentException(kind_word($b, 'Hold the media: ', 'Not live yet: ') . lcfirst($block) . ' Collect it first, or tick "Complete it even though it isn\'t paid".');
            }
            $moved = $day !== $b['day'] || $time !== $b['start_time'] || ($dated && $duration !== (int) $b['duration_minutes']);
            $said = fn(string $d, string $t, string $sep) => $d === '' ? 'no date yet' : short_date($d) . $sep . nice_time($t);
            $was_block = $b['block_minutes'] === null ? null : (int) $b['block_minutes'];
            // a time that is new on the calendar: moved, longer, or back from a cancelled order
            $check = $dated && ($moved || $free !== $was_block || !in_array($b['status'], ACTIVE_STATUSES, true)) && in_array($status, ACTIVE_STATUSES, true) && empty($_POST['override']);
            $data = [
                'status' => $status,
                'payment_status' => $pay === 'paid' && $b['payment_status'] !== 'paid' ? $b['payment_status'] : $pay,
                'day' => $day,
                'start_time' => $time,
                'duration_minutes' => $duration,
                'block_minutes' => $free,
                'admin_notes' => clean($_POST['admin_notes'] ?? '', 5000),
                'hold_until' => $status === 'pending' ? $b['hold_until'] : null,
                'updated_at' => now_utc(),
            ];
            with_booking_lock(function () use ($check, $time, $day, $duration, $free, $b, $id, $data) {
                if ($check && clashes(minutes($time), ['minutes' => $duration, 'web' => is_web($b), 'block' => $free], busy_days($day, $day, $id)[$day] ?? [])) {
                    throw new InvalidArgumentException('That time overlaps another booking and its calendar block. Tick "Book it anyway" to keep it.');
                }
                update('bookings', $id, $data);
            });
            // "Paid" chosen here records a payment for whatever is still owed
            if ($pay === 'paid' && $b['payment_status'] !== 'paid') mark_paid(booking_by_id($id), 'marked paid in admin', '', null, false, $who);
            if ($status === 'cancelled' && $b['status'] !== 'cancelled') {
                // a payment that was started, or a transfer that was expected, isn't taken any more
                if (in_array($b['payment_status'], ['unpaid', 'pending', 'verifying', 'failed', 'awaiting_transfer', 'expired'], true)) stripe_cancel_payment($b['stripe_session_id']);
                if ($b['payment_status'] === 'awaiting_transfer') update('bookings', $id, ['payment_status' => 'expired']);
                void_invoice(booking_by_id($id), 'the booking was cancelled');
            }
            $changes = [];
            if ($status !== $b['status']) $changes[] = 'status to ' . $status;
            if ($pay !== $b['payment_status']) $changes[] = 'payment to ' . strtolower(pay_label($pay));
            if ($moved) $changes[] = 'time to ' . $said($day, $time, ' ');
            if ($free !== $was_block) $changes[] = 'calendar block to ' . ($free === null ? 'the general rule' : block_words($free));
            $event_id = $changes ? log_event($id, 'admin', $who . ' changed ' . implode(', ', $changes) . '.') : 0;
            $note = clean($_POST['email_note'] ?? '', 2000);
            $customer = null; // emailed the customer: true, false (failed) or null (not asked)
            if (!empty($_POST['notify'])) {
                $kind = $status !== $b['status'] && in_array($status, ['confirmed', 'cancelled', 'completed'], true) ? $status : ($moved && $dated ? (has_day($b) ? 'rescheduled' : 'scheduled') : ($status === 'confirmed' ? 'confirmed' : ''));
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
                if ($moved) $what[] = 'Time: ' . $said($b['day'], $b['start_time'], ', ') . ' to ' . $said($day, $time, ', ') . ($duration !== (int) $b['duration_minutes'] ? ' (' . $duration . ' minutes)' : '');
                $pay_changed = $pay !== $b['payment_status'] && $pay !== 'paid';
                if ($pay_changed) $what[] = 'Payment: ' . pay_label($b['payment_status']) . ' to ' . pay_label($pay);
                $told = $customer === true ? 'The customer was emailed.' : ($customer === false ? 'The email to the customer didn\'t send.' : 'The customer wasn\'t emailed.');
                $nb = booking_by_id($id);
                $options = [];
                if ($status !== $b['status']) {
                    $word = status_change_words($b['status'], $status);
                    $options[] = ['admin_status', 'Booking ' . $word . ': ' . $b['ref'] . ', ' . $b['name'], 'Booking ' . $b['ref'] . ' was ' . $word];
                }
                if ($moved) $options[] = ['admin_reschedule', $dated ? (has_day($b) ? 'Booking rescheduled: ' : 'Date set: ') . $b['ref'] . (has_day($b) ? ' to ' : ', ') . short_day($day) . ' at ' . nice_time($time) : 'Date taken off: ' . $b['ref'],
                    'Booking ' . $b['ref'] . ($dated ? (has_day($b) ? ' was rescheduled' : ' has a date') : ' has no date any more')];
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
                $items[] = ($_POST['kind'][$i] ?? '') === 'monthly' ? ['label' => $label, 'cents' => 0, 'kind' => 'monthly'] : ['label' => $label, 'cents' => parse_money((string) ($amounts[$i] ?? ''), true), 'kind' => ($_POST['kind'][$i] ?? '') === 'coupon' ? 'coupon' : 'line'];
            }
            if (!$items) throw new InvalidArgumentException('Keep at least one price line.');
            $travel = is_web($b) ? 0 : parse_money((string) ($_POST['travel'] ?? '')); // no travel for a website
            $unknown = $travel === null;
            $sub = 0;
            foreach ($items as $it) { if ($it['cents'] === null) $unknown = true; else $sub += $it['cents']; }
            if (!$unknown && $sub + (int) $travel < 0) throw new InvalidArgumentException('The discount is more than the price.');
            // sales tax is worked out again for the new amounts
            $tax = ['cents' => null, 'id' => null];
            if (!$unknown && tax_on()) {
                $tax = tax_for(array_merge(array_map(fn($it) => [$it['label'], (int) $it['cents']], $items), is_web($b) ? [] : [[travel_label($b), (int) $travel]]),
                    ['street' => $b['street'], 'city' => $b['city'], 'state' => $b['state'], 'zip' => $b['zip']], is_web($b));
            }
            $total = $unknown ? null : $sub + $travel + (int) $tax['cents'];
            update('bookings', $id, [
                'items' => json_encode($items, JSON_UNESCAPED_UNICODE),
                'travel_fee_cents' => $travel,
                'subtotal_cents' => $sub,
                'tax_cents' => $tax['cents'],
                'tax_calc_id' => $tax['id'],
                'total_cents' => $total,
                'updated_at' => now_utc(),
            ] + ($total !== null && is_deposit($b) && paid_so_far($b) <= 0 ? ['deposit_cents' => deposit_of($total, is_web($b))] : []));
            $event_id = log_event($id, 'admin', $who . ' set the price' . ($unknown ? ' (some amounts still to confirm).' : ' to ' . money($total) . '.'));
            $inv = current_invoice($b);
            $new_total = $total;
            notify_booking_alert('admin_invoice', 'admin:' . $event_id, $b, 'Price updated: ' . $b['ref'] . ', ' . $b['name'] . ', ' . ($unknown ? 'some amounts to confirm' : money($new_total)),
                'The price of ' . $b['ref'] . ' was updated', [h($who) . ' changed the price in the dashboard.'
                    . ($inv && $inv['status'] !== 'void' && $new_total !== (int) $inv['total_cents'] ? ' Invoice ' . h($inv['number']) . ' still shows the old total until a new invoice is sent.' : '')],
                ['Changed by' => $who, 'Old total' => money($b['total_cents'] === null ? null : (int) $b['total_cents']), 'New total' => $unknown ? 'To be confirmed' : money($new_total)]);
            flash($inv && $inv['status'] !== 'void' && $new_total !== (int) $inv['total_cents']
                ? 'Price saved. Invoice ' . $inv['number'] . ' still shows ' . money((int) $inv['total_cents'], true) . ': send a new invoice to replace it.'
                : 'Price saved.');
        } elseif ($action === 'invoice') {
            if (to_discuss($b) && is_web($b) && $b['total_cents'] !== null && web_deposit_percent() > 0) { // what was agreed with them: a first payment, or everything
                $part = ($_POST['ask'] ?? '') === 'deposit';
                update('bookings', $id, ['pay_plan' => $part ? 'deposit' : 'full', 'deposit_cents' => $part ? deposit_of((int) $b['total_cents'], true) : null, 'updated_at' => now_utc()]);
                $b = booking_by_id($id);
            }
            [$nb, $inv, $sent] = issue_invoice($b, $who);
            notify_booking_alert('admin_invoice', 'invoice_created:' . (int) $inv['id'], $nb, 'Invoice created' . ($sent ? ' and sent' : '') . ': ' . $inv['number'] . ', ' . $nb['name'] . ', ' . money((int) $inv['total_cents'], true),
                'Invoice ' . $inv['number'] . ' was created', [h($who) . ' made a new invoice in the dashboard. '
                    . ($inv['status'] === 'paid' ? 'It\'s already paid in full, so it wasn\'t emailed.' : ($sent ? 'It was emailed to ' . h($nb['email']) . '.' : 'The email to the customer didn\'t send.'))],
                ['Changed by' => $who, 'Invoice' => $inv['number'], 'Total' => money((int) $inv['total_cents'], true), 'Due' => due_day($inv)]);
            flash($inv['status'] === 'paid'
                ? 'Invoice ' . $inv['number'] . ' made. It\'s already paid in full, so it wasn\'t emailed.'
                : ($sent ? 'Invoice ' . $inv['number'] . ' made and emailed to ' . $b['email'] . '.' : 'Invoice ' . $inv['number'] . ' made, but the email didn\'t send. Check the email settings, then use "Email the invoice".'),
                $sent || $inv['status'] === 'paid' ? 'ok' : 'error');
        } elseif ($action === 'resend' || $action === 'remind') {
            $inv = current_invoice($b);
            if (!$inv) throw new InvalidArgumentException('There is no invoice to send yet.');
            // pressing twice within a minute sends one
            $ok = auto_now('invoice_send', $action . ':' . (int) $inv['id'] . ':' . gmdate('YmdHi'), ['booking' => $b, 'invoice' => (int) $inv['id'], 'trigger' => $action === 'remind' ? 'You sent a payment reminder' : 'You sent the invoice again'],
                fn() => send_invoice_email($b, $inv, $action === 'remind' ? 'reminder' : 'again'));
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
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) || $due < $inv['issued_on']) throw new InvalidArgumentException('Choose a due date on or after the day the invoice was made.');
            update('invoices', (int) $inv['id'], ['due_on' => $due, 'updated_at' => now_utc()]);
            $event_id = log_event($id, 'admin', $who . ' moved the due date of ' . $inv['number'] . ' to ' . short_day($due) . '.');
            notify_booking_alert('admin_invoice', 'admin:' . $event_id, $b, 'Invoice due date changed: ' . $inv['number'] . ' now due ' . short_day($due),
                'The due date of ' . $inv['number'] . ' changed', [h($who) . ' moved the due date in the dashboard.'],
                ['Changed by' => $who, 'Due date' => short_day($inv['due_on']) . ' to ' . short_day($due)]);
            flash('Due date changed.');
        } elseif ($action === 'final') {
            $ok = web_ask_rest($b, (string) ($_POST['due_on'] ?? ''), $who);
            flash($ok ? 'The invoice for the final payment was emailed to ' . $b['email'] . '.' : 'The final payment is due now, but the email didn\'t send. Check the email settings, then use "Email it again".', $ok ? 'ok' : 'error');
        } elseif ($action === 'payment') {
            $amount = parse_money((string) ($_POST['amount'] ?? ''));
            if ($amount === null || $amount <= 0) throw new InvalidArgumentException('Enter the amount received, like 350 or 350.50.');
            $method = (string) ($_POST['method'] ?? '');
            if (!isset(PAY_METHODS[$method])) throw new InvalidArgumentException('Choose how it was paid.');
            $ref = clean($_POST['reference'] ?? '', 120);
            if ($ref !== '' && row('SELECT id FROM payments WHERE booking_id = ? AND reference = ?', [$id, $ref])) throw new InvalidArgumentException('A payment with that reference is already recorded.');
            $nb = mark_paid($b, $method, $ref, $amount, !empty($_POST['receipt']), $who);
            flash($nb['payment_status'] === 'paid'
                ? 'Payment recorded. The booking is paid in full' . (!empty($_POST['receipt']) ? ' and the customer was emailed a receipt.' : '.')
                : (is_web($nb) && $nb['payment_status'] === 'deposit_paid' ? 'First payment recorded. The rest waits until the website is ready.' : 'Payment recorded. Part of the invoice is still owed.'));
        } elseif ($action === 'net30') {
            $yes = ($_POST['answer'] ?? '') === 'approve';
            [$nb, $inv, $sent] = decide_net30($b, $yes, $who);
            notify_booking_alert('admin_invoice', 'net30:' . $id, $nb, 'Net 30 ' . ($yes ? 'approved' : 'declined') . ': ' . $nb['ref'] . ', ' . $nb['name'], 'Net 30 was ' . ($yes ? 'approved' : 'declined') . ' for ' . $nb['ref'],
                [h($who) . ($yes ? ' approved' : ' declined') . ' it in the dashboard.'], ['Changed by' => $who, 'Invoice' => $inv['number'] . ', due ' . short_day($inv['due_on'])]);
            flash(($yes ? 'Net 30 approved. ' : 'Net 30 declined. ') . 'Invoice ' . $inv['number'] . ', due ' . short_day($inv['due_on']) . ($sent ? ', was emailed to ' . $b['email'] . '.' : ' was made, but the email didn\'t send. Check the email settings, then use "Email the invoice".'), $sent ? 'ok' : 'error');
        } elseif ($action === 'agreement') {
            $refs = ['booking' => $b, 'trigger' => 'You asked for it on the order'];
            $ok = auto_now('agreement_send', 'by_hand:' . $id . ':' . gmdate('YmdHi'), $refs, fn() => agreement_ask($b, $who), true);
            flash($ok ? $b['email'] . ' got a link to read and sign the agreement.' : 'The link is ready on the customer\'s order page, but the email didn\'t send. Check the email settings, then ask again.', $ok ? 'ok' : 'error');
        } elseif ($action === 'agreement_sign') {
            $a = agreement_of($b);
            if (!$a) throw new InvalidArgumentException('The customer has to sign first.');
            agreement_business_signs($b, $a, $who);
            flash('Your signature was added. The finished agreement is saved here and goes to ' . $b['email'] . '.');
        } elseif ($action === 'agreement_cancel') {
            $a = agreement_of($b);
            if (!$a || !agreement_cancel($b, $a, 'Taken back by ' . $who . '.')) throw new InvalidArgumentException('There is no open agreement to take back.');
            flash('The agreement was taken back. Its link no longer asks for a signature.');
        } elseif ($action === 'deliver') {
            $sent = deliver_booking($b, trim((string) ($_POST['delivery_url'] ?? '')), clean($_POST['delivery_note'] ?? '', 2000), $who, !empty($_POST['deliver_anyway']));
            flash($sent ? kind_word($b, 'Delivered', 'The website is live') . '. The order is completed and ' . $b['email'] . ' got the ' . kind_word($b, 'download link', 'address') . '.'
                : (auto_on('delivery_email') ? 'The link is saved and the order is completed, but the email didn\'t send. Try it again under Automations below.' : 'The link is saved and the order is completed. No email went out: Media delivery is switched off under Automations.'), $sent ? 'ok' : 'error');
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
    crm_sync($id); // its order status, reminders and agreement follow the change
    redirect($self . (in_array($_POST['action'] ?? '', ['agreement', 'agreement_sign', 'agreement_cancel'], true) ? '#agreement' : ''));
}

sync_overdue();
q('UPDATE alerts SET read_at = ? WHERE booking_id = ? AND read_at IS NULL', [now_utc(), $id]); // seen now
$b = booking_by_id($id);
$block = delivery_block($b);
$transfer = transfer_of($b);
$asks_net30 = ($b['terms_status'] ?? '') === 'requested' && $b['status'] !== 'cancelled';
$items = json_decode((string) $b['items'], true) ?: [];
$inv = current_invoice($b);
$all_invoices = rows('SELECT * FROM invoices WHERE booking_id = ? ORDER BY id DESC', [$id]);
$payments = payments_of($id);
$events = rows('SELECT * FROM events WHERE booking_id = ? ORDER BY id DESC', [$id]);
$agreement = agreement_of($b);
[$agreed, , $agreement_say] = agreement_state($b, $agreement);
$agreement_changed = $agreement && in_array($agreement['status'], ['client_signed', 'signed'], true) ? agreement_changes($b, $agreement) : '';
$signed_open = $agreement && (json_decode((string) $agreement['facts'], true)['amount'] ?? '') === AMOUNT_OPEN; // signed while part of the price was still to confirm
$agreements_before = rows("SELECT id, signed_at FROM agreements WHERE booking_id = ? AND status = 'signed' AND id <> ? ORDER BY id DESC", [$id, (int) ($agreement['id'] ?? 0)]);
$can_deliver = in_array($b['status'], ['confirmed', 'completed'], true);
$runs = rows("SELECT r.*, e.status AS mail_status, e.recipient, e.kind AS mail_kind FROM automation_runs r LEFT JOIN email_log e ON e.id = r.email_id WHERE r.booking_id = ? ORDER BY CASE WHEN r.status = 'pending' THEN 0 ELSE 1 END, CASE WHEN r.status = 'pending' THEN r.due_at ELSE '' END, r.finished_at DESC, r.id DESC LIMIT 120", [$id]);
$address = booking_address($b);
$maps = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address);

admin_head($b['ref'], 'bookings');
?>
<p class="crumbs"><a class="text-link" href="orders.php">Orders</a> <a class="text-link" href="bookings.php">Bookings</a></p>
<div class="page-head">
  <h1><?= h($b['ref']) ?> <?= stage_badge($b) ?></h1>
  <p class="muted">Ordered <?= h(local_stamp($b['created_at'])) ?>, <?= $b['payment_method'] === 'paylater' ? 'with Book now, pay later' : ($b['payment_method'] === 'contact' ? 'with Pay Later – We Will Contact You' : 'paying by ' . h(lcfirst(pay_way_label($b['payment_method'])))) ?><?= is_deposit($b) ? ', ' . kind_word($b, 'deposit first', 'first payment to start') : '' ?></p>
</div>

<?php if ($asks_net30): ?>
<section class="card notice">
  <h2>Asks to pay within 30 days</h2>
  <p><strong><?= h($b['company'] ?: $b['name']) ?></strong> asked for Net 30. Approve it to send an invoice due in 30 days, or decline it to send one on your usual terms (due at booking).<?= $b['total_cents'] === null ? ' Set every amount in the price first.' : '' ?></p>
  <div class="btn-row">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="net30"><button class="btn" name="answer" value="approve" <?= $b['total_cents'] === null ? 'disabled' : '' ?> data-confirm="Approve Net 30 and email <?= h($b['email']) ?> an invoice for <?= h(money($b['total_cents'] === null ? null : (int) $b['total_cents'], true)) ?>, due in 30 days?">Approve Net 30</button></form>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="net30"><button class="btn btn-line" name="answer" value="decline" <?= $b['total_cents'] === null ? 'disabled' : '' ?> data-confirm="Decline Net 30 and email <?= h($b['email']) ?> an invoice on your usual terms?">Decline</button></form>
  </div>
</section>
<?php endif; ?>
<?php if (to_discuss($b) && $b['status'] !== 'cancelled'): ?>
<section class="card notice">
  <h2>Awaiting payment discussion</h2>
  <p>Nothing was paid. Contact <strong><?= h($b['name']) ?></strong> at <a class="text-link" href="tel:<?= h(preg_replace('/[^0-9+]/', '', $b['phone'])) ?>"><?= h($b['phone']) ?></a> or <a class="text-link" href="mailto:<?= h($b['email']) ?>"><?= h($b['email']) ?></a> to discuss the project timeline and the payment. Then check the price and <a class="text-link" href="#invoice">make the invoice</a>, or record a payment you received.</p>
</section>
<?php endif; ?>
<?php if ($b['status'] !== 'cancelled'): ?>
<p class="gate <?= $block === null ? 'is-ready' : 'is-hold' ?>"><strong><?= $block === null ? (!has_day($b) && !is_web($b) && $b['status'] !== 'completed' ? 'Plan the dates.' : kind_word($b, 'Ready to deliver.', 'The website can go live.')) : kind_word($b, 'Hold the finished media.', $b['payment_status'] === 'deposit_paid' ? 'You can start the work.' : 'No work before the first payment.') ?></strong> <?= $block === null ? (is_pay_after($b) && $b['payment_status'] !== 'paid' ? ($b['payment_method'] === 'paylater' ? 'It\'s a Book now, pay later order' : 'Net 30 was approved') . ', so the media can go out before it\'s paid.' : 'It\'s paid in full.') : h($block) ?><?= $block !== null && is_web($b) && $b['payment_status'] === 'deposit_paid' ? ' Collect it before the website goes live.' : '' ?>
  <?php if ($agreed !== 'signed' && $b['status'] === 'confirmed' && since_crm($b['created_at'])): ?><br><strong>The agreement isn't signed yet.</strong> It says no work starts before it is. <a href="#agreement">Agreement</a><?php endif; ?></p>
<?php endif; ?>

<div class="cols">
  <section class="card">
    <h2><?= kind_word($b, 'Shoot', 'Website') ?></h2>
    <dl class="facts">
      <div><dt>Booking</dt><dd><?= badge($b['status'], ['pending' => 'Not confirmed yet'][$b['status']] ?? null) ?></dd></div>
      <div><dt><?= kind_word($b, 'When', 'First meeting') ?></dt><dd><?php if (!has_day($b)): ?>No date yet. Plan it with the customer, then <a class="text-link" href="#time">add it here</a>.<?php else: ?><?= h(nice_date($b['day'])) ?><br><?= h(nice_time($b['start_time'])) ?>, about <?php if (is_web($b)): ?><?= (int) $b['duration_minutes'] ?> minutes<?php else: ?><?= round((int) $b['duration_minutes'] / 60, 1) ?> hour<?= (int) $b['duration_minutes'] === 60 ? '' : 's' ?><?php endif; ?><br><span class="muted">Blocks <?= h(block_words(kept_minutes(slot_of_booking($b)))) ?> on the calendar.</span><?php endif; ?><?php if (has_day($b)): ?><br><a class="text-link" href="calendar.php?day=<?= h($b['day']) ?>#day">See the day in the calendar</a><?php endif; ?></dd></div>
      <?php if (is_web($b)): $about = web_details($b); ?><div><dt>How</dt><dd><?= $about['meeting'] === 'video' ? 'Video call. ' . (meeting_way($b)[1] !== '' ? '<a class="text-link" href="' . h(meeting_way($b)[1]) . '" target="_blank" rel="noopener">Open the meeting link</a>' : 'Email the customer a link, or <a class="text-link" href="settings.php#websites">save one for every meeting</a>.') : 'Phone call. You call <a class="text-link" href="tel:' . h(preg_replace('/[^0-9+]/', '', $b['phone'])) . '">' . h($b['phone']) . '</a>.' ?></dd></div><?php endif; ?>
      <div><dt>Service</dt><dd><?= h($b['service_name']) ?><?php if ($b['package_name']): ?><br><?= h($b['package_name']) ?><?= $b['size_label'] ? ', ' . h($b['size_label']) : '' ?><?php endif; ?></dd></div>
      <?php if (is_web($b)): ?>
      <div><dt>Business address</dt><dd><?= h($address) ?></dd></div>
      <?php foreach (['site' => 'Current website', 'like' => 'Website they like'] as $k => $label): if ($about[$k] !== ''): ?><div><dt><?= $label ?></dt><dd><?= h($about[$k]) ?></dd></div><?php endif; endforeach; ?>
      <?php else: ?>
      <div><dt>Address</dt><dd><?= h($address) ?><br><a class="text-link" href="<?= h($maps) ?>" target="_blank" rel="noopener">Open in Google Maps</a></dd></div>
      <?php if ($b['area_name'] !== ''): ?><div><dt>Area</dt><dd><?= h($b['area_name']) ?></dd></div><?php endif; ?>
      <?php endif; ?>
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
      <?php if ($b['contact_id']): ?><div><dt>Contact</dt><dd><a class="text-link" href="inquiries.php?contact=<?= (int) $b['contact_id'] ?>">All their orders and messages</a></dd></div><?php endif; ?>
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
        <tr><td><label class="visually-hidden" for="l<?= $i ?>">Line</label><input id="l<?= $i ?>" name="label[]" value="<?= h($it['label']) ?>"><input type="hidden" name="kind[]" value="<?= h($it['kind'] ?? 'line') ?>"></td>
            <td class="num"><?php if (($it['kind'] ?? '') === 'monthly'): ?><input type="hidden" name="amount[]" value="0"><span class="muted">Billed monthly after launch</span></td></tr>
      <?php continue; endif; ?><label class="visually-hidden" for="a<?= $i ?>">Amount</label><input id="a<?= $i ?>" name="amount[]" inputmode="decimal" value="<?= h(money_input($it['cents'] === null ? null : (int) $it['cents'])) ?>" placeholder="To confirm"></td></tr>
      <?php endforeach; ?>
        <tr><td><label class="visually-hidden" for="lnew">New line</label><input id="lnew" name="label[]" placeholder="Add a line, for example <?= kind_word($b, 'an extra video', 'extra pages') ?>"></td>
            <td class="num"><label class="visually-hidden" for="anew">Amount</label><input id="anew" name="amount[]" inputmode="decimal" placeholder="0"></td></tr>
        <?php if ($b['tax_cents'] !== null): ?><tr><td>Sales tax<br><span class="muted">Worked out by Stripe Tax, again when you save</span></td><td class="num"><?= h(money((int) $b['tax_cents'], true)) ?></td></tr><?php endif; ?>
        <?php if (!is_web($b)): ?><tr><td><?= h(travel_label($b)) ?></td>
            <td class="num"><label class="visually-hidden" for="travel">Travel fee</label><input id="travel" name="travel" inputmode="decimal" value="<?= h(money_input($b['travel_fee_cents'] === null ? null : (int) $b['travel_fee_cents'])) ?>" placeholder="To confirm"></td></tr><?php endif; ?>

      </tbody>
      <tfoot><tr><th>Total</th><th class="num"><?= h(money($b['total_cents'] === null ? null : (int) $b['total_cents'], true)) ?></th></tr></tfoot>
    </table></div>
    <p class="hint">Empty an amount to mark it "to be confirmed". Clear a line's name to remove it. A discount or a coupon is a line with a minus, like -50.<?= is_web($b) ? ' After the first meeting, set the final price here, then send a new invoice and ask for a new signature.' : '' ?></p>
    <button class="btn btn-line" type="submit">Save price</button>
  </form>

</section>

<section class="card" id="invoice">
  <div class="card-head"><h2>Invoice and payments</h2><span><?= pay_badge($b) ?></span></div>
  <dl class="facts">
    <div><dt>Paying by</dt><dd><?= h(pay_way_label($b['payment_method'])) ?><?= ['requested' => ', asks for Net 30', 'approved' => ', Net 30 approved', 'declined' => ', Net 30 declined'][$b['terms_status'] ?? ''] ?? '' ?></dd></div>
    <?php if (is_deposit($b)): ?><div><dt><?= kind_word($b, 'Deposit', 'First payment') ?></dt><dd><?= h(money((int) $b['deposit_cents'], true)) ?>, <?= paid_so_far($b) >= (int) $b['deposit_cents'] ? 'paid' : 'not paid yet' ?>.<?= kind_word($b, ' Not refundable.', ' The rest is due before the website goes live.') ?></dd></div><?php endif; ?>
    <?php if ($b['total_cents'] === null && $b['pay_wish']): ?><div><dt>Would like to pay by</dt><dd><?= h(ucfirst(WISH_WAYS[$b['pay_wish']] ?? '')) ?>, once the price is final. The invoice email has the link.</dd></div><?php endif; ?>
    <?php if ($b['bill_email']): ?><div><dt>Billing email</dt><dd><?= h($b['bill_email']) ?></dd></div><?php endif; ?>
    <?php if ($b['bill_address']): ?><div><dt>Billing address</dt><dd><?= h($b['bill_address']) ?></dd></div><?php endif; ?>
    <?php if ($b['po_number']): ?><div><dt>PO number</dt><dd><?= h($b['po_number']) ?></dd></div><?php endif; ?>
    <?php if ($b['company_ein']): ?><div><dt>EIN</dt><dd><?= h($b['company_ein']) ?></dd></div><?php endif; ?>
    <?php if ($b['payment_status'] === 'verifying' && $b['status'] === 'pending'): ?><div><dt>Bank check</dt><dd>Stripe sent 1 cent with a code to the customer's account and emailed them a link to enter it. <?= has_day($b) ? 'The time is held' : 'The order waits' ?> until <?= h((new DateTimeImmutable((string) $b['hold_until'], new DateTimeZone('UTC')))->setTimezone(business_tz())->format('F j, g:i A')) ?>.<br><span class="muted">It books itself once the code is right. Nothing was taken yet.</span></dd></div><?php endif; ?>
    <?php if ($transfer && in_array($b['payment_status'], ['awaiting_transfer', 'expired'], true)): ?><div><dt>Transfer</dt><dd><?= h(money((int) $transfer['amount'], true)) ?>, reference <strong><?= h($transfer['reference']) ?></strong><?= $b['pay_by'] ? ', expected by ' . h(short_day($b['pay_by'])) : '' ?>.<br><span class="muted"><?= $transfer['via'] === 'stripe' ? 'Stripe matches it and marks this order paid by itself.' : 'It goes to your own bank account: record it below when it arrives.' ?></span></dd></div><?php endif; ?>
  </dl>
  <?php if ($inv): ?>
    <?php $owed = invoice_balance($inv); ?>
    <dl class="facts">
      <div><dt>Invoice</dt><dd><strong><?= h($inv['number']) ?></strong> <?= badge('invoice-' . invoice_status($inv), INVOICE_STATUSES[invoice_status($inv)]) ?></dd></div>
      <div><dt>Issued</dt><dd><?= h(short_day($inv['issued_on'])) ?><?= $inv['sent_at'] ? ', emailed ' . h(local_stamp($inv['sent_at'])) : ', not emailed yet' ?><?= $inv['viewed_at'] ? '<br><span class="muted">Opened by the customer ' . h(local_stamp($inv['viewed_at'])) . '</span>' : '' ?></dd></div>
      <div><dt>Due</dt><dd><?= $inv['status'] === 'paid' ? 'Paid ' . h(local_day_of($inv['paid_at'])) : h(due_day($inv)) ?><?= $inv['reminded_at'] ? '<br><span class="muted">Reminder sent ' . h(local_stamp($inv['reminded_at'])) . '</span>' : '' ?></dd></div>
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
        <button class="btn btn-line" type="button" data-copy="<?= h(booking_link($b)) ?>">Copy the payment link</button>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="resend"><button class="btn btn-line" type="submit" data-confirm="Email invoice <?= h($inv['number']) ?> to <?= h($b['email']) ?><?= $inv['sent_at'] ? ' again' : '' ?>?"><?= $inv['sent_at'] ? 'Email it again' : 'Email the invoice' ?></button></form>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="remind"><button class="btn btn-line" type="submit" data-confirm="Email a payment reminder to <?= h($b['email']) ?>?">Send a reminder</button></form>
      <?php endif; ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="invoice"><button class="btn btn-line" type="submit" <?= $b['total_cents'] === null ? 'disabled' : '' ?> data-confirm="Replace <?= h($inv['number']) ?> with a new invoice for <?= h(money($b['total_cents'] === null ? null : (int) $b['total_cents'], true)) ?> and email it to <?= h($b['email']) ?>?">Send a new invoice</button></form>
    </div>
    <?php if (rest_open($inv)): ?>
      <h3>Ask for the final payment</h3>
      <p>When the website is ready, email the invoice for the last <?= h(money($owed, true)) ?>. It goes live once that's paid.</p>
      <form method="post" class="inline-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="final">
        <?= input('due_on', now_local()->format('Y-m-d'), 'Due date', ['type' => 'date', 'min' => now_local()->format('Y-m-d'), 'required' => true]) ?>
        <button class="btn" type="submit" data-confirm="Email <?= h($b['email']) ?> the invoice for the final payment of <?= h(money($owed, true)) ?>?">Ask for the final payment</button>
      </form>
    <?php elseif ($inv['status'] === 'open'): ?>
      <form method="post" class="inline-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="due">
        <?= input('due_on', $inv['due_on'], 'Due date', ['type' => 'date', 'min' => $inv['issued_on'], 'required' => true]) ?>
        <button class="btn btn-line" type="submit">Change due date</button>
      </form>
    <?php endif; ?>
  <?php else: ?>
    <p><?= $b['total_cents'] === null ? 'No invoice yet. Set every amount in the price above, then make the invoice.' : (agreement_due($b) ? 'No invoice yet. The customer hasn\'t signed the agreement, so it\'s best to wait for that.' : 'No invoice yet.') ?></p>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="invoice">
      <?php if (to_discuss($b) && is_web($b) && $b['total_cents'] !== null && web_deposit_percent() > 0): ?>
        <?= select('ask', 'deposit', 'Ask for', ['deposit' => web_deposit_percent() . '% to start, ' . money(deposit_of((int) $b['total_cents'], true), true) . ', the rest before launch', 'full' => 'The full price, ' . money((int) $b['total_cents'], true)]) ?>
      <?php endif; ?>
      <button class="btn" type="submit" <?= $b['total_cents'] === null || (int) $b['total_cents'] <= 0 ? 'disabled' : '' ?> data-confirm="Make an invoice for <?= h(money($b['total_cents'] === null ? null : (int) $b['total_cents'], true)) ?> and email it to <?= h($b['email']) ?>?">Make and email the invoice</button>
    </form>
  <?php endif; ?>

  <?php if ($b['payment_status'] !== 'paid' || ($inv && invoice_balance($inv) > 0)): ?>
    <h3>Record a payment</h3>
    <form method="post" class="inline-form">
      <?= csrf_field() ?><input type="hidden" name="action" value="payment">
      <?= input('amount', money_input($inv ? owed_now($b, $inv) : ($b['total_cents'] === null ? null : (int) $b['total_cents'])), 'Amount (USD)', ['inputmode' => 'decimal', 'required' => true]) ?>
      <?= select('method', 'check', 'Paid by', PAY_METHODS) ?>
      <?= input('reference', '', 'Reference (optional)', ['placeholder' => 'Check number or note']) ?>
      <button class="btn" type="submit" data-confirm="Record this payment?">Record payment</button>
      <div class="checks"><?= checkbox('receipt', true, 'Email the customer a receipt') ?></div>
    </form>
    <?php if (stripe_on()): ?><p class="hint">Payments made online are recorded here by themselves. To refund one, use your Stripe or PayPal dashboard; it then shows up here.</p><?php endif; ?>
  <?php endif; ?>

  <h3>Payment history</h3>
  <?php if (!$payments): ?><p class="muted">No payments yet.</p><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Date</th><th>How</th><th>Reference</th><th>By</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($payments as $p): ?>
      <tr><td><?= h(local_stamp($p['created_at'])) ?></td><td><?= h(ucfirst((string) $p['method'])) ?></td><td class="ref"><?= h((string) $p['reference']) ?></td><td><?= h((string) ($p['created_by'] ?? '')) ?></td>
        <td class="num"><?= (int) $p['amount_cents'] < 0 ? 'Refund ' : '' ?><?= h(money(abs((int) $p['amount_cents']), true)) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <?php $older = array_values(array_filter($all_invoices, fn($x) => $x['status'] === 'void')); if ($older): ?>
    <p class="muted">Earlier invoices: <?php foreach ($older as $i => $o): ?><?= $i ? ', ' : '' ?><a class="text-link" href="invoice.php?id=<?= (int) $o['id'] ?>" target="_blank" rel="noopener"><?= h($o['number']) ?></a><?php endforeach; ?> (replaced)</p>
  <?php endif; ?>
</section>

<div class="cols">
  <section class="card" id="agreement">
    <div class="card-head"><h2>Agreement</h2><?= agreement_badge($b, $agreement) ?></div>
    <?php if ($agreement_say !== ''): ?><p><?= h($agreement_say) ?></p><?php endif; ?>
    <?php if ($agreement): ?>
    <?php $sign = in_array($agreement['status'], ['client_signed', 'signed'], true) ? row('SELECT client_sign, file_pdf FROM agreements WHERE id = ?', [(int) $agreement['id']]) : null; ?>
    <dl class="facts">
      <div><dt>Document</dt><dd><?= h(agreement_title($agreement)) ?></dd></div>
      <?php if ($agreement['sent_at']): ?><div><dt>Link sent</dt><dd><?= h(local_stamp($agreement['sent_at'])) ?> to <?= h($agreement['client_email']) ?></dd></div><?php endif; ?>
      <?php if ($sign): ?>
      <div><dt>Customer</dt><dd><?php if ($sign['client_sign']): ?><img class="signature" src="<?= h('data:image/png;base64,' . $sign['client_sign']) ?>" alt="Signature of <?= h($agreement['client_name']) ?>"><?php endif; ?>
        <?= h($agreement['client_name'] . ($agreement['client_title'] ? ', ' . $agreement['client_title'] : '')) ?><br><span class="muted"><?= $agreement['sign_way'] === 'upload' ? 'Photo of the signature' : 'Drawn on the screen' ?>, <?= h(local_stamp($agreement['client_signed_at'])) ?></span></dd></div>
      <?php endif; ?>
      <?php if ($agreement['signed_at']): ?><div><dt>You</dt><dd><?= h($agreement['signer_name'] . ', ' . $agreement['signer_title']) ?><br><span class="muted"><?= h(local_stamp($agreement['signed_at'])) ?></span></dd></div><?php endif; ?>
    </dl>
    <?php if ($agreement['status'] === 'signed' && $agreement_changed !== '' && $b['status'] !== 'cancelled'): ?><p class="flash flash-info"><?php if ($agreement_changed === 'the amount' && $signed_open): ?>It was signed before the price was final, so it says "To be confirmed". Ask for a new signature to have the final price in it.<?php else: ?>Since it was signed, <?= h($agreement_changed) ?> changed on the order. Ask for a new signature if the agreement has to show that.<?php endif; ?></p><?php endif; ?>
    <?php endif; ?>
    <div class="btn-row">
      <?php if ($sign ?? null): ?><a class="btn" href="agreement.php?id=<?= (int) $agreement['id'] ?>&amp;view=1" target="_blank" rel="noopener"><?= $agreed === 'signed' ? 'Open the signed copy' : 'Open it' ?></a>
        <?php if ($sign['file_pdf']): ?><a class="btn btn-line" href="agreement.php?id=<?= (int) $agreement['id'] ?>&amp;part=1">The document</a><?php endif; ?><?php endif; ?>
      <?php if ($agreed === 'client_signed' && $b['status'] !== 'cancelled'): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="agreement_sign"><button class="btn btn-line" type="submit" <?= agreement_problem() !== '' ? 'disabled' : '' ?> data-confirm="<?= $b['status'] === 'pending' ? 'The booking isn\'t confirmed yet. ' : '' ?>Add your signature now and email <?= h($b['email']) ?> the finished agreement?">Add your signature now</button></form><?php endif; ?>
      <?php if (in_array($b['status'], ['pending', 'confirmed'], true) && ($agreed !== 'client_signed' && $agreed !== 'signed' || $agreement_changed !== '')): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="agreement"><button class="btn btn-line" type="submit" <?= (int) $b['total_cents'] <= 0 ? 'disabled' : '' ?> data-confirm="Email <?= h($b['email']) ?> a link to read and sign the agreement?"><?= $agreed === 'sent' ? 'Email the link again' : ($agreement_changed !== '' ? 'Ask for a new signature' : 'Ask for a signature') ?></button></form><?php endif; ?>
      <?php if ($agreed === 'sent'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="agreement_cancel"><button class="btn btn-line" type="submit" data-confirm="Take this agreement back? Its link no longer asks for a signature.">Take it back</button></form><?php endif; ?>
    </div>
    <?php foreach ($agreements_before as $old): ?><p><a class="text-link" href="agreement.php?id=<?= (int) $old['id'] ?>&amp;view=1" target="_blank" rel="noopener">Earlier signed copy, <?= h(local_stamp($old['signed_at'])) ?></a></p><?php endforeach; ?>
    <?php if (agreement_problem() !== '' && $agreed !== 'signed'): ?><p class="hint"><?= h(agreement_problem()) ?> <a href="settings.php#agreements">Settings</a></p><?php endif; ?>
  </section>
  <section class="card" id="deliver">
    <div class="card-head"><h2><?= kind_word($b, 'Deliver the media', 'Put the website live') ?></h2><?= $b['delivered_at'] ? badge('completed', kind_word($b, 'Delivered', 'Live')) : '' ?></div>
    <?php if ($b['delivered_at']): ?><p><?= kind_word($b, 'Delivered', 'Live since') ?> <?= h(local_stamp($b['delivered_at'])) ?>. <a class="text-link" href="<?= h((string) $b['delivery_url']) ?>" target="_blank" rel="noopener"><?= kind_word($b, 'Open the download link', 'Open the website') ?></a></p><?php endif; ?>
    <?php if (!$can_deliver): ?><p class="muted"><?= $b['status'] === 'cancelled' ? 'The booking was cancelled.' : 'Once the booking is confirmed you can ' . kind_word($b, 'send the download link here.', 'send the address of the finished website here.') ?></p><?php else: ?>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="deliver">
      <?= input('delivery_url', '', $b['delivered_at'] ? kind_word($b, 'Send another link', 'Send another address') : kind_word($b, 'Download link', 'Website address'), ['type' => 'url', 'required' => true, 'maxlength' => '500', 'placeholder' => 'https://', 'pattern' => 'https://.+']) ?>
      <?= input('delivery_note', '', 'Message to the customer (optional)', ['type' => 'textarea', 'rows' => '2', 'maxlength' => '2000']) ?>
      <?php if ($block !== null): ?><div class="checks"><?= checkbox('deliver_anyway', false, kind_word($b, 'Deliver anyway: ', 'Go live anyway: ') . lcfirst(rtrim($block, '.'))) ?></div><?php endif; ?>
      <button class="btn" type="submit" data-confirm="Email the <?= kind_word($b, 'download link', 'website address') ?> to <?= h($b['email']) ?><?= $b['status'] === 'completed' ? '' : ' and mark the order completed' ?>?">Email the <?= kind_word($b, 'link', 'address') ?><?= $b['status'] === 'completed' ? '' : ' and complete the order' ?></button>
    </form>
    <?php endif; ?>
  </section>
</div>

<section class="card" id="time">
  <h2>Status and time</h2>
  <form method="post" class="grid-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="save">
    <?= select('status', $b['status'], 'Booking status', ['pending' => 'Not confirmed yet', 'confirmed' => 'Confirmed', 'completed' => 'Completed', 'cancelled' => 'Cancelled']) ?>
    <?= select('payment_status', $b['payment_status'], 'Payment status', PAY_LABELS) ?>
    <?= input('day', $b['day'], kind_word($b, 'Date', 'First meeting'), ['type' => 'date'] + (asks_day($b) ? ['required' => true] : ['hint' => 'Leave both empty until the date is planned.'])) ?>
    <?= input('start_time', $b['start_time'], 'Start time', ['type' => 'time', 'step' => '900'] + (asks_day($b) ? ['required' => true] : [])) ?>
    <?= input('duration_minutes', $b['duration_minutes'], 'Length in minutes', ['type' => 'number', 'min' => '15', 'max' => '1440', 'step' => '15']) ?>
    <?= select('block_minutes', $b['block_minutes'], 'Calendar block, with setup and drive time', block_choices('General rule', $b['block_minutes'] === null ? null : (int) $b['block_minutes'])) ?>
    <div class="span-all"><?= input('admin_notes', $b['admin_notes'] ?? '', 'Private notes', ['type' => 'textarea', 'rows' => '3', 'hint' => 'Only you see these.']) ?></div>
    <div class="span-all checks">
      <?= checkbox('notify', false, 'Email the customer about this change') ?>
      <?= checkbox('override', false, 'Book it anyway if it overlaps another booking') ?>
      <?php if ($block !== null && $b['status'] !== 'completed'): ?><?= checkbox('deliver_anyway', false, 'Complete it even though it isn\'t paid') ?><?php endif; ?>
    </div>
    <div class="span-all"><?= input('email_note', '', 'Add a message to the email (optional)', ['type' => 'textarea', 'rows' => '2']) ?></div>
    <div class="span-all"><button class="btn" type="submit">Save changes</button></div>
  </form>
</section>

<section class="card" id="automations">
  <div class="card-head"><h2>Automations for this order</h2><a class="text-link" href="automations.php?view=log&amp;q=<?= h($b['ref']) ?>">Activity log</a></div>
  <?php if (!$runs): ?><p class="muted">Nothing is planned or has run for this order.</p><?php else: ?><?= runs_table($runs, false, 'q=' . $b['ref']) ?><?php endif; ?>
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
