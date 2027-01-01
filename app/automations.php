<?php
/* The CRM's automations: what happens by itself when a message, an order, a payment or a
   date comes, and the record of all of it.

   Every run is one row in automation_runs. The pair (automation, event_key) is unique in
   the database, so one event runs one automation once, however often a webhook repeats or
   two requests race. Work for later (reminders, invoice reminders, agreements) is a
   pending row with a due time in UTC; run_due_jobs() in reminders.php picks it up. Before
   anything is sent the booking or invoice is read again, so a paid, moved or cancelled
   one gets nothing. When a booking or invoice changes, crm_sync() plans its rows again.

   A run ends as successful, failed (it can be tried again) or skipped (with the reason). */
defined('CDI') || exit;

const AUTOMATION_GROUPS = ['inquiries' => 'Contacts and inquiries', 'bookings' => 'Orders and bookings', 'payments' => 'Payments and invoices', 'documents' => 'Agreements and documents'];

/* key => group, name, what starts it, what it does.
   switch: the setting that turns it on or off (default auto_<key>); alerts share theirs
   with the Notifications page. locked: always on, because other records depend on it.
   template: the email it sends (app/templates.php). */
const AUTOMATIONS = [
    'contact_save' => ['group' => 'inquiries', 'name' => 'Save the customer as a contact', 'trigger' => 'A message or an order arrives',
        'what' => 'Makes one contact for each email address, or updates the one that is there.', 'locked' => true],
    'inquiry_reply' => ['group' => 'inquiries', 'name' => 'Answer a new message', 'trigger' => 'Someone sends a message on the website',
        'what' => 'Emails them that you received it.', 'template' => 'inquiry_confirmation'],
    'alert_contact' => ['group' => 'inquiries', 'name' => 'Tell you about a new message', 'trigger' => 'Someone sends a message on the website',
        'what' => 'Emails you the message.', 'switch' => 'notify_on_contact'],
    'inquiry_converted' => ['group' => 'inquiries', 'name' => 'Mark messages as converted', 'trigger' => 'Someone who wrote to you places an order',
        'what' => 'Sets their open messages to Converted.'],

    'order_received' => ['group' => 'bookings', 'name' => 'Order received', 'trigger' => 'An order is placed that isn\'t confirmed yet',
        'what' => 'Emails the customer their order, and what happens next.', 'template' => 'order_confirmation'],
    'booking_confirmation' => ['group' => 'bookings', 'name' => 'Booking confirmation', 'trigger' => 'A booking is confirmed',
        'what' => 'Emails the customer the details with their invoice, the signed agreement, the coupon for their next order and the Client Guide for their service, all in one email.', 'template' => 'booking_confirmation'],
    'alert_booking_new' => ['group' => 'bookings', 'name' => 'Tell you about a new order', 'trigger' => 'An order is placed',
        'what' => 'Emails you the order.', 'switch' => 'notify_on_booking_new'],
    'reminder_24' => ['group' => 'bookings', 'name' => 'Reminder, 24 hours before', 'trigger' => '24 hours before a confirmed shoot, or the first meeting for a website',
        'what' => 'Emails the customer a reminder. A moved one gets a new time, a cancelled one gets none.', 'template' => 'reminder_24h'],
    'reminder_1' => ['group' => 'bookings', 'name' => 'Reminder, 1 hour before', 'trigger' => '1 hour before a confirmed shoot, or the first meeting for a website',
        'what' => 'Emails the customer a last reminder.', 'template' => 'reminder_1h'],
    'alert_booking_reminder' => ['group' => 'bookings', 'name' => 'Remind you of a shoot', 'trigger' => '24 hours and 1 hour before a shoot',
        'what' => 'Emails you a reminder.', 'switch' => 'notify_on_booking_reminder'],
    'status_update' => ['group' => 'bookings', 'name' => 'Order updates', 'trigger' => 'You confirm, move, cancel or complete an order and choose to email the customer',
        'what' => 'Emails the customer what changed.', 'template' => 'status_rescheduled'],
    'delivery_email' => ['group' => 'bookings', 'name' => 'Media delivery', 'trigger' => 'You deliver the finished media, or put a website live, on an order',
        'what' => 'Emails the customer the link and marks the order completed.', 'template' => 'delivery'],
    'alert_booking_cancelled' => ['group' => 'bookings', 'name' => 'Tell you about a released time', 'trigger' => 'An unpaid order runs out',
        'what' => 'Emails you that its time is free again.', 'switch' => 'notify_on_booking_cancelled'],

    'payment_receipt' => ['group' => 'payments', 'name' => 'Payment confirmation', 'trigger' => 'A payment arrives',
        'what' => 'Emails the customer a receipt with their invoice. When the payment confirms the booking, both come in one email.', 'template' => 'payment_confirmation'],
    'alert_payment_online' => ['group' => 'payments', 'name' => 'Tell you about a payment', 'trigger' => 'A payment arrives',
        'what' => 'Emails you the amount and how it was paid.', 'switch' => 'notify_on_payment_online'],
    'sms_payment' => ['group' => 'payments', 'name' => 'Text the customer about a payment', 'trigger' => 'A payment arrives, or a bank payment starts',
        'what' => 'Texts the customer\'s phone the amount, the order number and what is left to pay.'],
    'sms_payment_owner' => ['group' => 'payments', 'name' => 'Text you about a payment', 'trigger' => 'A payment arrives, or a bank payment starts',
        'what' => 'Texts your phone who paid, how much, and for which order.'],
    'payment_failed' => ['group' => 'payments', 'name' => 'Payment failed', 'trigger' => 'A bank payment fails, or a declined card isn\'t replaced within 10 minutes',
        'what' => 'Emails the customer why, with a secure link to pay again.', 'template' => 'payment_failed'],
    'alert_payment_problem' => ['group' => 'payments', 'name' => 'Tell you about a payment problem', 'trigger' => 'A payment fails, is refunded or disputed',
        'what' => 'Emails you what happened.', 'switch' => 'notify_on_payment_problem'],
    'invoice_create' => ['group' => 'payments', 'name' => 'Make the invoice', 'trigger' => 'An order has a price',
        'what' => 'Makes the invoice with its number, due date and PDF.', 'locked' => true],
    'invoice_send' => ['group' => 'payments', 'name' => 'Send the invoice', 'trigger' => 'You send an invoice from an order',
        'what' => 'Emails the invoice as a PDF with a secure payment link.', 'template' => 'invoice_delivery', 'locked' => true],
    'invoice_before' => ['group' => 'payments', 'name' => 'Invoice reminder before the due date', 'trigger' => 'Some days before an unpaid invoice is due',
        'what' => 'Emails the customer a reminder with the payment link.', 'template' => 'invoice_reminder'],
    'invoice_due' => ['group' => 'payments', 'name' => 'Invoice reminder on the due date', 'trigger' => 'An unpaid invoice is due today',
        'what' => 'Emails the customer a reminder with the payment link.', 'template' => 'invoice_due'],
    'invoice_overdue' => ['group' => 'payments', 'name' => 'Invoice reminder after the due date', 'trigger' => 'Some days after an unpaid invoice was due',
        'what' => 'Emails the customer that it\'s overdue. It stops when the invoice is paid or cancelled.', 'template' => 'invoice_overdue'],
    'alert_invoice_overdue' => ['group' => 'payments', 'name' => 'Tell you about an overdue invoice', 'trigger' => 'An unpaid invoice passes its due date',
        'what' => 'Emails you which invoice it is.', 'switch' => 'notify_on_invoice_overdue'],

    'agreement_send' => ['group' => 'documents', 'name' => 'Ask for a signature', 'trigger' => 'You set the price of an order that was placed without a signature. Every new order is signed on the website before it\'s placed',
        'what' => 'Emails the customer a secure link to read and sign their agreement.', 'template' => 'agreement_request'],
    'agreement_sign' => ['group' => 'documents', 'name' => 'Add your signature', 'trigger' => 'The customer signs on the website',
        'what' => 'Adds your name, title and signature from Settings with the same date, and saves the finished PDF with the order.'],
    'agreement_signed' => ['group' => 'documents', 'name' => 'Signed agreement', 'trigger' => 'The agreement of a confirmed booking is signed by both, and the signed copy wasn\'t in the booking confirmation',
        'what' => 'Emails the customer the signed copy on its own, for example when they sign later from their link.', 'template' => 'agreement_signed'],
    'alert_agreement' => ['group' => 'documents', 'name' => 'Tell you about an agreement', 'trigger' => 'A confirmed booking has its signed agreement, or a customer signs one from their link',
        'what' => 'Emails you, with the signed copy.', 'switch' => 'notify_on_agreement'],
    'preshoot' => ['group' => 'documents', 'name' => 'Pre shoot instructions', 'trigger' => 'A booking is confirmed, or some days before the shoot',
        'what' => 'Emails the documents marked as pre shoot instructions for that service.', 'template' => 'preshoot'],
];

const RUN_STATUSES = ['successful' => 'Successful', 'pending' => 'Pending', 'failed' => 'Failed', 'skipped' => 'Skipped'];
const RUN_LEASE = 600; // a run that was started and never finished is picked up again after this many seconds

const ORDER_STAGES = [
    'new' => 'New order', 'discuss' => 'Awaiting payment discussion', 'awaiting_payment' => 'Awaiting payment', 'deposit_paid' => 'Deposit paid', 'processing' => 'Payment processing', 'paid' => 'Paid',
    'in_progress' => 'In progress', 'awaiting_delivery' => 'Awaiting delivery', 'completed' => 'Completed', 'cancelled' => 'Cancelled',
];
const INQUIRY_STATUSES = ['new' => 'New', 'contacted' => 'Contacted', 'in_progress' => 'In progress', 'converted' => 'Converted', 'closed' => 'Closed'];

function auto_switch(string $key): string { return AUTOMATIONS[$key]['switch'] ?? 'auto_' . $key; }

function auto_on(string $key): bool
{
    return !empty(AUTOMATIONS[$key]['locked']) || (string) setting(auto_switch($key), '1') !== '0';
}

/* A business date and time as the database's UTC. */
function utc_at(string $day, string $time): string
{
    return (new DateTimeImmutable($day . ' ' . $time . ':00', business_tz()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/* ---------- the runs ---------- */
function run_find(string $key, string $event): ?array
{
    return row('SELECT * FROM automation_runs WHERE automation = ? AND event_key = ?', [$key, mb_substr($event, 0, 150)]);
}

/* Adds one run. Returns its id, or 0 when this event already has one.
   $refs: booking (its row), invoice, inquiry and contact (ids). */
function run_add(string $key, string $event, array $refs, array $more = []): int
{
    if (run_find($key, $event)) return 0;
    $b = $refs['booking'] ?? null;
    try {
        return insert('automation_runs', $more + [
            'automation' => $key,
            'event_key' => mb_substr($event, 0, 150),
            'trigger_text' => mb_substr($refs['trigger'] ?? AUTOMATIONS[$key]['trigger'], 0, 200),
            'contact_id' => $refs['contact'] ?? ($b['contact_id'] ?? null),
            'booking_id' => $b ? (int) $b['id'] : null,
            'invoice_id' => $refs['invoice'] ?? null,
            'inquiry_id' => $refs['inquiry'] ?? null,
            'status' => 'pending',
            'due_at' => now_utc(),
            'attempts' => 0,
            'created_at' => now_utc(),
            'updated_at' => now_utc(),
        ]);
    } catch (PDOException $e) {
        if (in_array((string) $e->getCode(), ['23000', '23505'], true)) return 0; // another request added it a moment ago
        throw $e;
    }
}

function run_finish(int $id, string $status, ?string $detail = null, ?string $error = null, ?int $email_id = null): void
{
    update('automation_runs', $id, [
        'status' => $status,
        'error' => $error === null ? null : mb_substr($error, 0, 500),
        'finished_at' => $status === 'pending' ? null : now_utc(),
        'updated_at' => now_utc(),
    ] + ($detail === null ? [] : ['detail' => $detail === '' ? null : mb_substr($detail, 0, 500)]) + ($email_id ? ['email_id' => $email_id] : []));
}

/* Writes down something that already happened (an alert, a saved contact). */
function run_note(string $key, string $event, array $refs, string $status, string $detail = '', string $error = '', int $email_id = 0): void
{
    try {
        $id = run_add($key, $event, $refs, ['attempts' => 1]);
        if (!$id) {
            $old = run_find($key, $event);
            if (!$old || $old['status'] === 'successful') return;
            $id = (int) $old['id'];
        }
        run_finish($id, $status, $detail ?: null, $error ?: null, $email_id ?: null);
    } catch (Throwable $e) {
        error_log('Automation log: ' . $e->getMessage());
    }
}

/* Runs an automation now, once for this event. $do does the work and returns true, false
   (its email failed), a sentence (skipped, and why) or ['status' => ...]. Without $do the
   automation's own handler runs. $force: someone pressed a button, so a switched off
   automation still runs. Returns true when it worked. */
function auto_now(string $key, string $event, array $refs, ?callable $do = null, bool $force = false): bool
{
    try {
        if (!$force && !auto_on($key)) {
            run_note($key, $event, $refs, 'skipped', 'Switched off on the Automations page.');
            return false;
        }
        $id = run_add($key, $event, $refs, ['due_at' => gmdate('Y-m-d H:i:s', time() + RUN_LEASE)]);
        if (!$id) {
            $old = run_find($key, $event);
            if (!$old || $old['status'] !== 'failed') return $old && $old['status'] === 'successful'; // done, or being done
            $id = (int) $old['id'];
        }
        return run_execute(row('SELECT * FROM automation_runs WHERE id = ?', [$id]), $do) === 'successful';
    } catch (Throwable $e) {
        error_log('Automation ' . $key . ' failed: ' . $e->getMessage());
        return false;
    }
}

/* Does one run's work and saves how it went. */
function run_execute(array $r, ?callable $do = null): string
{
    $id = (int) $r['id'];
    $do = $do ?? run_handler($r['automation']);
    q('UPDATE automation_runs SET attempts = attempts + 1, updated_at = ? WHERE id = ?', [now_utc(), $id]);
    mail_last_id(0);
    try {
        $out = $do ? $do($r) : ['status' => 'failed', 'error' => 'This one can\'t be run again by itself. Do it again on the order.'];
    } catch (Throwable $e) {
        error_log('Automation ' . $r['automation'] . ' (' . $r['event_key'] . '): ' . $e->getMessage());
        $out = ['status' => 'failed', 'error' => $e instanceof PDOException ? 'The database had a problem. Try it again.' : $e->getMessage()];
    }
    $mail = mail_last_id();
    if (is_string($out)) $out = ['status' => 'skipped', 'detail' => $out];
    if (is_bool($out)) $out = ['status' => $out ? 'successful' : 'failed'];
    if ($out['status'] === 'failed' && empty($out['error'])) {
        $log = $mail ? row('SELECT error FROM email_log WHERE id = ?', [$mail]) : null;
        $out['error'] = $log['error'] ?? 'The email wasn\'t sent.';
    }
    if (!isset($out['detail']) && str_starts_with((string) $r['detail'], 'Waiting.')) $out['detail'] = ''; // it waited, and no longer does
    if (isset($out['again'])) update('automation_runs', $id, ['due_at' => $out['again']]);
    run_finish($id, $out['status'], $out['detail'] ?? null, $out['error'] ?? null, $mail ?: null);
    return $out['status'];
}

/* Runs what is due. Each run is claimed first (its due time moves on), so two requests
   never do the same one. */
function process_due_runs(int $max = 25, int $seconds = 40): int
{
    $stop = time() + $seconds;
    $n = 0;
    foreach (rows("SELECT * FROM automation_runs WHERE status = 'pending' AND due_at <= ? ORDER BY due_at, id LIMIT " . $max, [now_utc()]) as $r) {
        if (time() >= $stop) break;
        $claimed = q("UPDATE automation_runs SET due_at = ?, updated_at = ? WHERE id = ? AND status = 'pending' AND due_at = ?",
            [gmdate('Y-m-d H:i:s', time() + RUN_LEASE), now_utc(), (int) $r['id'], $r['due_at']])->rowCount();
        if ($claimed !== 1) continue;
        if (!auto_on($r['automation'])) { run_finish((int) $r['id'], 'skipped', 'Switched off on the Automations page.'); continue; }
        run_execute($r);
        $n++;
    }
    return $n;
}

/* The same, after the visitor's page was sent. */
function process_due_runs_later(): void
{
    static $set = false;
    if ($set) return;
    $set = true;
    after_page(function () {
        try { process_due_runs(10, 25); } catch (Throwable $e) { error_log('Automations: ' . $e->getMessage()); }
    });
}

/* Tries a failed run again (the button on the Automations page). */
function run_retry(int $id): string
{
    $r = row('SELECT * FROM automation_runs WHERE id = ?', [$id]);
    if (!$r || $r['status'] !== 'failed') throw new InvalidArgumentException('Only a failed run can be tried again.');
    $mail = $r['email_id'] ? row('SELECT * FROM email_log WHERE id = ?', [(int) $r['email_id']]) : null;
    if ($mail && in_array($mail['status'], ['sent', 'saved'], true)) { run_finish($id, 'successful'); return 'successful'; }
    if ($mail) {
        // the same email, unless what it says is no longer true
        $why = mail_outdated($mail, now_local());
        if ($why !== '') { run_finish($id, 'skipped', $why); return 'skipped'; }
        q('UPDATE automation_runs SET attempts = attempts + 1 WHERE id = ?', [$id]);
        mail_retry((int) $mail['id']); // the email log updates this run
        return (string) row('SELECT status FROM automation_runs WHERE id = ?', [$id])['status'];
    }
    $claimed = q("UPDATE automation_runs SET status = 'pending', due_at = ?, updated_at = ? WHERE id = ? AND status = 'failed'", [gmdate('Y-m-d H:i:s', time() + RUN_LEASE), now_utc(), $id])->rowCount();
    return $claimed === 1 ? run_execute($r) : 'pending';
}

/* What each automation does when it's run from its row alone (later, or again). */
function run_handler(string $key): ?callable
{
    $booking = fn(callable $fn) => function (array $r) use ($fn) {
        $b = booking_by_id((int) $r['booking_id']);
        return $b ? $fn($b, $r) : 'The order was deleted.';
    };
    return match ($key) {
        'inquiry_reply' => fn(array $r) => send_inquiry_reply((int) $r['inquiry_id']),
        'order_received', 'booking_confirmation' => $booking(fn($b) => send_booking_email($b, current_invoice($b))),
        'reminder_24' => $booking(fn($b, $r) => send_customer_reminder($b, $r, 24)),
        'reminder_1' => $booking(fn($b, $r) => send_customer_reminder($b, $r, 1)),
        'preshoot' => $booking(fn($b) => send_preshoot($b)),
        'payment_failed' => $booking(fn($b, $r) => send_payment_failed_email($b, (string) $r['detail'])),
        'sms_payment' => $booking(fn($b, $r) => sms_payment_run($b, $r, false)),
        'sms_payment_owner' => $booking(fn($b, $r) => sms_payment_run($b, $r, true)),
        'payment_receipt' => $booking(function ($b, $r) {
            $p = row('SELECT * FROM payments WHERE id = ?', [(int) substr($r['event_key'], strlen('payment:'))]);
            return $p ? send_receipt_email($b, current_invoice($b), $p) : 'That payment was deleted.';
        }),
        'invoice_before', 'invoice_due', 'invoice_overdue' => $booking(fn($b, $r) => send_invoice_reminder($b, $r)),
        'agreement_send' => $booking(fn($b) => agreement_send_due($b)),
        'agreement_sign' => $booking(fn($b) => agreement_sign_due($b)),
        'agreement_signed' => $booking(fn($b) => send_signed_agreement($b)),
        'delivery_email' => $booking(fn($b) => send_delivery_email($b)),
        'invoice_send' => $booking(function ($b, $r) {
            $inv = invoice_by_id((int) $r['invoice_id']);
            return $inv && $inv['status'] !== 'void' ? send_invoice_email($b, $inv, 'new') : 'Not sent: the invoice was replaced or cancelled.';
        }),
        default => null,
    };
}

/* ---------- planning ---------- */
/* Makes the pending runs of one booking match $want, a list of
   [automation, event key, due time (UTC), invoice id or null]. Ones that no longer apply
   are skipped with $why. A new one is added only while its time hasn't passed. */
function runs_plan(array $b, array $keys, array $want, string $why): void
{
    $late = gmdate('Y-m-d H:i:s', time() - RUN_LEASE);
    $have = [];
    foreach (rows('SELECT * FROM automation_runs WHERE booking_id = ? AND automation IN (' . implode(',', array_fill(0, count($keys), '?')) . ')', [(int) $b['id'], ...$keys]) as $r) {
        $have[$r['automation'] . '|' . $r['event_key']] = $r;
    }
    $wanted = [];
    foreach ($want as [$key, $event, $due, $invoice]) {
        $wanted[$key . '|' . $event] = true;
        $r = $have[$key . '|' . $event] ?? null;
        if (!$r) {
            if ($due >= $late) run_add($key, $event, ['booking' => $b, 'invoice' => $invoice], ['due_at' => $due]);
        } elseif ($r['status'] === 'pending') {
            if ($r['due_at'] !== $due && (int) $r['attempts'] === 0) q("UPDATE automation_runs SET due_at = ?, updated_at = ? WHERE id = ? AND status = 'pending'", [$due, now_utc(), (int) $r['id']]);
        } elseif ($r['status'] === 'skipped' && str_starts_with((string) $r['detail'], 'Not needed') && $due >= $late) {
            // moved away and back, or cancelled and booked again
            q("UPDATE automation_runs SET status = 'pending', due_at = ?, detail = NULL, finished_at = NULL, updated_at = ? WHERE id = ? AND status = 'skipped'", [$due, now_utc(), (int) $r['id']]);
        }
    }
    foreach ($have as $k => $r) {
        if ($r['status'] !== 'pending' || isset($wanted[$k])) continue;
        q("UPDATE automation_runs SET status = 'skipped', detail = ?, finished_at = ?, updated_at = ? WHERE id = ? AND status = 'pending'", ['Not needed: ' . $why, now_utc(), now_utc(), (int) $r['id']]);
    }
}

/* Orders from before this system get no automatic agreements, reminders to pay or
   documents: they were agreed in another way. */
function since_crm(string $created_at): bool { return $created_at >= (string) setting('crm_since', '0'); }

function plan_booking(array $b): void
{
    $want = [];
    if ($b['status'] === 'confirmed') {
        $start = booking_starts($b)->getTimestamp();
        if (has_day($b) && $start > time()) {
            foreach ([24, 1] as $h) $want[] = ['reminder_' . $h, $b['id'] . ':' . $b['day'] . 'T' . $b['start_time'], gmdate('Y-m-d H:i:s', $start - $h * 3600), null];
            if (since_crm($b['created_at']) && documents_for('preshoot', $b)) {
                $days = max(0, (int) setting('preshoot_days', '0'));
                $first = run_find('preshoot', 'booking:' . $b['id']);
                $due = $days ? max($first['created_at'] ?? now_utc(), utc_at(DateTimeImmutable::createFromFormat('!Y-m-d', $b['day'])->modify("-$days days")->format('Y-m-d'), '09:00'))
                    : ($first['due_at'] ?? now_utc());
                $want[] = ['preshoot', 'booking:' . $b['id'], $due, null];
            }
        }
    }
    runs_plan($b, ['reminder_24', 'reminder_1', 'preshoot'], $want, 'the ' . event_word($b) . ' was moved, cancelled or finished.');
}

/* "7, 2" as [7, 2]: up to six numbers of days. */
function day_list(string $s): array
{
    $n = array_unique(array_filter(array_map('intval', preg_split('/[^0-9]+/', $s, -1, PREG_SPLIT_NO_EMPTY)), fn($d) => $d > 0 && $d <= 90));
    rsort($n);
    return array_slice($n, 0, 6);
}

function plan_invoice(array $b): void
{
    $want = [];
    $inv = current_invoice($b);
    if ($inv && $inv['status'] === 'open' && !rest_open($inv) && $b['status'] !== 'cancelled' && since_crm($inv['created_at']) && $b['payment_method'] !== 'transfer') {
        $due = new DateTimeImmutable($inv['due_on'], business_tz());
        $id = (int) $inv['id'];
        foreach (day_list((string) setting('remind_before', '')) as $d) {
            $day = $due->modify("-$d days")->format('Y-m-d');
            if ($day > $inv['issued_on']) $want[] = ['invoice_before', $id . ':' . $inv['due_on'] . ':' . $d, utc_at($day, '09:00'), $id];
        }
        if ($inv['due_on'] > $inv['issued_on']) $want[] = ['invoice_due', $id . ':' . $inv['due_on'], utc_at($inv['due_on'], '09:00'), $id];
        foreach (day_list((string) setting('remind_after', '')) as $d) {
            $want[] = ['invoice_overdue', $id . ':' . $inv['due_on'] . ':' . $d, utc_at($due->modify("+$d days")->format('Y-m-d'), '09:00'), $id];
        }
    }
    runs_plan($b, ['invoice_before', 'invoice_due', 'invoice_overdue'], $want, 'the invoice was paid, cancelled or got a new due date.');
}

/* Brings everything about one order up to date: its status, and what is planned for it.
   Call it after a change is saved. It never throws. */
function crm_sync(int $id): void
{
    try {
        $b = booking_by_id($id);
        if (!$b) return;
        $stage = order_stage($b);
        if ($stage !== $b['stage']) q('UPDATE bookings SET stage = ? WHERE id = ?', [$stage, $id]);
        plan_booking($b);
        plan_invoice($b);
        plan_agreement($b);
        process_due_runs_later();
    } catch (Throwable $e) {
        error_log('Order ' . $id . ' could not be brought up to date: ' . $e->getMessage());
    }
}

/* The same for every order that changed since the last time, and once an hour for all
   that are still open, in case a change slipped by. Part of run_due_jobs(). */
function crm_sweep(): int
{
    $now = time();
    $last = (int) setting_now('crm_swept', '0');
    $full = (int) setting_now('crm_full', '0') < $now - 3600;
    $since = gmdate('Y-m-d H:i:s', $last - 120);
    $ids = array_column($full
        ? rows("SELECT id FROM bookings WHERE status IN ('pending', 'confirmed') OR updated_at >= ? OR payment_status = 'overdue' ORDER BY id DESC LIMIT 400", [$since])
        : rows('SELECT id FROM bookings WHERE updated_at >= ? ORDER BY id DESC LIMIT 100', [$since]), 'id');
    foreach ($ids as $id) crm_sync((int) $id);
    save_setting('crm_swept', (string) $now);
    if ($full) save_setting('crm_full', (string) $now);
    stages_refresh();
    return count($ids);
}

/* ---------- order status ---------- */
/* Where an order stands, from its booking, its payment and the clock. */
function order_stage(array $b): string
{
    if ($b['status'] === 'cancelled') return 'cancelled';
    if ($b['status'] === 'completed') return 'completed';
    if ($b['status'] === 'confirmed') {
        $start = booking_starts($b)->getTimestamp();
        // work of many days: under way once it's paid for, or from its first date, until it's delivered or live
        if (!has_day($b) && in_array($b['payment_status'], ['paid', 'deposit_paid'], true)) return 'in_progress';
        if (time() >= $start && (is_web($b) || !asks_day($b))) return 'in_progress';
        if (time() >= $start) return time() < $start + 60 * (int) $b['duration_minutes'] ? 'in_progress' : 'awaiting_delivery';
    }
    if (to_discuss($b)) return 'discuss';
    if ($b['total_cents'] === null || ($b['terms_status'] ?? '') === 'requested') return 'new';
    return ['paid' => 'paid', 'processing' => 'processing', 'deposit_paid' => 'deposit_paid', 'disputed' => 'processing'][$b['payment_status']] ?? 'awaiting_payment';
}

/* Shoots that started or ended since the last look. */
function stages_refresh(): void
{
    foreach (rows("SELECT * FROM bookings WHERE status = 'confirmed' AND day <> '' AND day <= ? AND stage <> 'awaiting_delivery'", [now_local()->format('Y-m-d')]) as $b) {
        $stage = order_stage($b);
        if ($stage !== $b['stage']) q('UPDATE bookings SET stage = ? WHERE id = ?', [$stage, (int) $b['id']]);
    }
}

/* ---------- contacts ---------- */
/* One contact per email address. Returns [id, true when it's new]. New details replace
   old ones; an empty one never wipes what is there. */
function contact_save(string $source, string $name, string $email, string $phone = '', string $company = ''): array
{
    $email = strtolower(trim($email));
    $now = now_utc();
    $c = row('SELECT * FROM contacts WHERE email = ?', [$email]);
    if (!$c) {
        try {
            return [insert('contacts', ['email' => $email, 'name' => $name, 'phone' => $phone ?: null, 'company' => $company ?: null, 'source' => $source, 'created_at' => $now, 'last_at' => $now, 'updated_at' => $now]), true];
        } catch (PDOException $e) {
            if (!in_array((string) $e->getCode(), ['23000', '23505'], true)) throw $e;
            $c = row('SELECT * FROM contacts WHERE email = ?', [$email]); // someone else added it just now
        }
    }
    update('contacts', (int) $c['id'], array_filter(['name' => $name, 'phone' => $phone, 'company' => $company], fn($v) => $v !== '') + ['last_at' => $now, 'updated_at' => $now]);
    return [(int) $c['id'], false];
}

/* Links an order to its customer's contact. */
function contact_for_booking(array $b): array
{
    try {
        [$cid, $new] = contact_save('order', $b['name'], $b['email'], (string) $b['phone'], (string) $b['company']);
        update('bookings', (int) $b['id'], ['contact_id' => $cid]);
        $b['contact_id'] = $cid;
        run_note('contact_save', 'order:' . $b['id'], ['booking' => $b], 'successful', $new ? 'New contact.' : 'Already a contact. The details were updated.');
    } catch (Throwable $e) {
        error_log('Contact for ' . $b['ref'] . ': ' . $e->getMessage());
        run_note('contact_save', 'order:' . $b['id'], ['booking' => $b], 'failed', '', $e->getMessage());
    }
    return $b;
}

/* An order was really placed: this person's open messages led to it. */
function convert_inquiries(array $b): void
{
    if (empty($b['contact_id'])) return;
    $open = rows("SELECT id FROM inquiries WHERE contact_id = ? AND status IN ('new', 'contacted', 'in_progress')", [(int) $b['contact_id']]);
    if (!$open) return;
    auto_now('inquiry_converted', 'booking:' . $b['id'], ['booking' => $b], function () use ($b, $open) {
        q("UPDATE inquiries SET status = 'converted', updated_at = ? WHERE contact_id = ? AND status IN ('new', 'contacted', 'in_progress')", [now_utc(), (int) $b['contact_id']]);
        return ['status' => 'successful', 'detail' => count($open) . (count($open) === 1 ? ' message' : ' messages') . ' marked as converted.'];
    });
}

/* ---------- a new message ---------- */
/* Saves a message from the website with its contact, tells the business and answers the
   customer. The same message sent twice within ten minutes is saved once. */
function save_inquiry(array $data): int
{
    $same = row('SELECT id FROM inquiries WHERE email = ? AND message = ? AND service = ? AND created_at >= ? ORDER BY id DESC LIMIT 1',
        [$data['email'], $data['message'], $data['service'], gmdate('Y-m-d H:i:s', time() - 600)]);
    if ($same) return (int) $same['id'];
    $id = insert('inquiries', $data + ['status' => 'new', 'created_at' => now_utc()]);
    $contact = null;
    try {
        [$contact, $new] = contact_save('inquiry', $data['name'], $data['email'], (string) $data['phone']);
        update('inquiries', $id, ['contact_id' => $contact]);
        run_note('contact_save', 'inquiry:' . $id, ['inquiry' => $id, 'contact' => $contact], 'successful', $new ? 'New contact.' : 'Already a contact. The message was added to it.');
    } catch (Throwable $e) {
        error_log('Contact for message ' . $id . ': ' . $e->getMessage());
        run_note('contact_save', 'inquiry:' . $id, ['inquiry' => $id], 'failed', '', $e->getMessage());
    }
    $rows = ['From' => $data['name'], 'Email' => $data['email'], 'Phone' => $data['phone'] ?: 'Not given', 'Service' => $data['service'] ?: 'Not given', 'Message' => $data['message']];
    notify_admin('contact', 'contact:' . $id, 'Contact form: ' . $data['name'] . ($data['service'] ? ', ' . $data['service'] : ''), 'New message from ' . $data['name'],
        ['A message came in through the website. Reply to this email to answer ' . h(first_name($data['name'])) . ' directly.'], $rows,
        ['Open the message', app_url('admin/inquiries.php?id=' . $id)], null, $data['email'], ['inquiry' => $id, 'contact' => $contact]);
    auto_now('inquiry_reply', 'inquiry:' . $id, ['inquiry' => $id, 'contact' => $contact]);
    return $id;
}

function send_inquiry_reply(int $id): bool|string
{
    $m = row('SELECT * FROM inquiries WHERE id = ?', [$id]);
    if (!$m) return 'The message was deleted.';
    // several messages in a row get one answer
    $recent = row("SELECT id FROM email_log WHERE type = 'inquiry_confirmation' AND recipient = ? AND status IN ('sent', 'saved') AND created_at >= ?", [$m['email'], gmdate('Y-m-d H:i:s', time() - 3600)]);
    if ($recent) return 'They already got this answer within the last hour.';
    $safe = fn(string $name) => preg_match("/^[\\p{L}\\p{M}' .-]{1,40}$/u", $name) && !preg_match('/\\w\\.\\w/', $name) ? $name : 'there';
    return send_template('inquiry_confirmation', [
        'to' => $m['email'],
        // never what they typed: anyone can type someone else's address, and this comes from the business
        'vars' => ['first_name' => $safe(first_name($m['name'])), 'name' => $safe($m['name']), 'service' => row('SELECT id FROM services WHERE name = ?', [$m['service']]) ? $m['service'] : 'our services'],
        'key' => 'customer:inquiry:' . $id,
    ]);
}

/* ---------- reminders to the customer ---------- */
function send_customer_reminder(array $b, array $r, int $hours): bool|string
{
    if ($b['status'] !== 'confirmed') return 'Not sent: the booking is ' . $b['status'] . '.';
    $slot = $b['day'] . 'T' . $b['start_time'];
    if (!has_day($b) || !str_ends_with($r['event_key'], ':' . $slot)) return 'Not sent: the ' . event_word($b) . ' was moved.';
    $left = booking_starts($b)->getTimestamp() - time();
    if ($left <= 0) return 'Not sent: the ' . event_word($b) . ' had already started.';
    if ($hours === 24 && $left < 2 * 3600) return 'Not sent: the ' . event_word($b) . ' was less than 2 hours away.';
    $name = $hours === 24 ? 'reminder_24h' : 'reminder_1h';
    $rows = booking_rows_short($b);
    $ok = send_template($name, ['booking' => $b, 'vars' => booking_vars($b), 'rows' => $rows, 'button' => ['View your booking', booking_link($b)], 'key' => 'customer:' . $name . ':' . $b['id'] . ':' . $slot]);
    log_event((int) $b['id'], $ok ? 'reminder' : 'email_failed', ($ok ? 'Reminder ' . REMINDERS[$hours] . ' before the ' . event_word($b) . ' emailed to ' : 'Could not email the ' . REMINDERS[$hours] . ' reminder to ') . $b['email'] . '.');
    return $ok;
}

/* The pre shoot documents for this customer's service. */
function send_preshoot(array $b): bool|string
{
    if ($b['status'] !== 'confirmed') return 'Not sent: the booking is ' . $b['status'] . '.';
    if (!has_day($b)) return 'Not sent: the shoot has no date yet.';
    if (booking_starts($b)->getTimestamp() <= time()) return 'Not sent: the shoot had already started.';
    $docs = documents_for('preshoot', $b);
    if (!$docs) return 'No pre shoot document is set for ' . $b['service_name'] . '.';
    $rows = booking_rows_short($b);
    $names = implode(', ', array_column($docs, 'title'));
    $ok = send_template('preshoot', ['booking' => $b, 'vars' => booking_vars($b) + ['documents' => $names], 'rows' => $rows,
        'files' => ['docs' => array_map('intval', array_column($docs, 'id'))], 'key' => 'customer:preshoot:' . $b['id']]);
    log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? 'Emailed to the customer: ' : 'Could not email to the customer: ') . $names . '.');
    return $ok;
}

/* ---------- invoice reminders ---------- */
function send_invoice_reminder(array $b, array $r): bool|string
{
    $inv = invoice_by_id((int) $r['invoice_id']);
    if (!$inv || $inv['status'] !== 'open' || invoice_balance($inv) <= 0) return 'Not sent: the invoice was paid or cancelled.';
    if ($b['status'] === 'cancelled') return 'Not sent: the booking was cancelled.';
    if ((explode(':', $r['event_key'])[1] ?? '') !== $inv['due_on']) return 'Not sent: the due date moved.';
    if (in_array($b['payment_status'], ['processing', 'verifying'], true)) return 'Not sent: the customer\'s bank payment is on its way.';
    if (in_array($b['payment_status'], ['refunded', 'disputed'], true)) return 'Not sent: the payment is ' . $b['payment_status'] . '.';
    $today = now_local()->format('Y-m-d');
    if ($r['automation'] === 'invoice_before' && $today >= $inv['due_on']) return 'Not sent: the due date had already come.';
    if ($r['automation'] === 'invoice_due' && $today > $inv['due_on']) return 'Not sent: the due date had passed.';
    // after days without the clock running, only the newest reminder goes out
    $days = fn(array $x): int => (int) (explode(':', $x['event_key'])[2] ?? 0) * ($x['automation'] === 'invoice_before' ? -1 : 1);
    foreach (rows("SELECT automation, event_key FROM automation_runs WHERE invoice_id = ? AND id <> ? AND status <> 'skipped' AND automation IN ('invoice_before', 'invoice_due', 'invoice_overdue')", [(int) $inv['id'], (int) $r['id']]) as $x) {
        if ((explode(':', $x['event_key'])[1] ?? '') !== $inv['due_on'] || $days($x) <= $days($r) || !auto_on($x['automation'])) continue;
        $day = (new DateTimeImmutable($inv['due_on'], business_tz()))->modify($days($x) . ' days')->format('Y-m-d');
        if (utc_at($day, '09:00') <= now_utc()) return 'Not sent: a newer reminder took its place.';
    }
    return send_invoice_email($b, $inv, ['invoice_before' => 'reminder', 'invoice_due' => 'due', 'invoice_overdue' => 'overdue'][$r['automation']], 'customer:' . $r['automation'] . ':' . $r['event_key']);
}
