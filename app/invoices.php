<?php
/* Invoices and payments. Every priced booking gets an invoice with its own number
   (INV-2026-0001), a due date and a PDF. Payments (card through Stripe, or check, cash
   and others recorded in the admin) are kept one by one, so each booking has a payment
   history. A booking's payment status is one of:
     unpaid             nothing invoiced or paid yet
     pending            invoiced (or an online payment started), waiting for the money
     verifying          the bank account still has to be checked with a 1 cent deposit (ACH)
     processing         a bank account payment (ACH) is on its way
     awaiting_transfer  the customer will send a bank or wire transfer
     deposit_paid       the deposit is paid, the rest is due before delivery
     paid               paid in full
     overdue            the invoice is past its due date
     failed, expired    the payment didn't go through, or never came in time
     refunded, disputed money went back, or the customer's bank questions the payment */
defined('CDI') || exit;

require_once __DIR__ . '/pdf.php';

const PAY_LABELS = [
    'unpaid' => 'Unpaid', 'discuss' => 'Awaiting payment discussion', 'pending' => 'Awaiting payment', 'verifying' => 'Bank check', 'processing' => 'Processing', 'awaiting_transfer' => 'Awaiting transfer', 'deposit_paid' => 'Deposit paid', 'paid' => 'Paid',
    'overdue' => 'Overdue', 'failed' => 'Payment failed', 'expired' => 'Expired', 'refunded' => 'Refunded', 'disputed' => 'Disputed',
];
// payment statuses where the customer still owes something
const PAY_OPEN = ['unpaid', 'discuss', 'pending', 'verifying', 'processing', 'awaiting_transfer', 'deposit_paid', 'overdue', 'failed', 'expired'];
const PAY_METHODS = [
    'check' => 'Check', 'cash' => 'Cash', 'bank transfer' => 'Bank transfer', 'wire transfer' => 'Wire transfer', 'card in person' => 'Card in person', 'other' => 'Other',
];

function pay_label(string $status): string
{
    return PAY_LABELS[$status] ?? ucfirst(str_replace('_', ' ', $status));
}

function booking_address(array $b): string
{
    return trim($b['street'] . ($b['unit'] ? ', ' . $b['unit'] : '') . ', ' . $b['city'] . ', ' . $b['state'] . ' ' . $b['zip'], ', ');
}

/* ---------- reading ---------- */
function current_invoice(array $b): ?array
{
    return row("SELECT * FROM invoices WHERE booking_id = ? AND status <> 'void' ORDER BY id DESC LIMIT 1", [(int) $b['id']]);
}

function invoice_by_id(int $id): ?array { return row('SELECT * FROM invoices WHERE id = ?', [$id]); }

function invoice_balance(array $inv): int
{
    return max(0, (int) $inv['total_cents'] - (int) $inv['paid_cents']);
}

/* open, overdue, paid or void, worked out from today's date */
function invoice_state(array $inv): string
{
    if ($inv['status'] === 'void' || $inv['status'] === 'paid') return $inv['status'];
    return $inv['due_on'] < now_local()->format('Y-m-d') ? 'overdue' : 'open';
}

function invoice_state_label(array $inv): string
{
    if (rest_open($inv)) return 'The rest is due ' . rest_when($inv);
    return ['open' => 'Due', 'overdue' => 'Overdue', 'paid' => 'Paid', 'void' => 'Replaced'][invoice_state($inv)];
}

/* What the dashboard calls it: Draft, Sent, Viewed, Partially paid, Paid, Overdue or
   Cancelled. (Customers see invoice_state_label.) */
function invoice_status(array $inv): string
{
    $s = invoice_state($inv);
    if ($s === 'void') return 'cancelled';
    if ($s !== 'open') return $s;
    if ((int) $inv['paid_cents'] > 0) return 'partial';
    return $inv['viewed_at'] ? 'viewed' : ($inv['sent_at'] ? 'sent' : 'draft');
}

const INVOICE_STATUSES = ['draft' => 'Draft', 'sent' => 'Sent', 'viewed' => 'Viewed', 'partial' => 'Partially paid', 'paid' => 'Paid', 'overdue' => 'Overdue', 'cancelled' => 'Cancelled'];

/* The customer opened their invoice or its page. The first two minutes don't count: that
   is the page they were on when it was sent. */
function invoice_seen(?array $inv): void
{
    if (!$inv || $inv['viewed_at'] || !$inv['sent_at'] || $inv['sent_at'] > gmdate('Y-m-d H:i:s', time() - 120)) return;
    q('UPDATE invoices SET viewed_at = ? WHERE id = ? AND viewed_at IS NULL', [now_utc(), (int) $inv['id']]);
}

function invoice_pdf_link(array $b): string
{
    return app_url('api/invoice.php?ref=' . rawurlencode($b['ref']) . '&t=' . rawurlencode($b['token']));
}

/* ---------- creating ---------- */
/* The invoice's lines: every priced line of the booking plus the travel fee. Monthly
   maintenance isn't one: it's billed by itself once the website is live. */
function invoice_lines_for(array $b): array
{
    $lines = [];
    foreach (json_decode((string) $b['items'], true) ?: [] as $it) {
        if (($it['cents'] ?? null) !== null && ($it['kind'] ?? '') !== 'monthly') $lines[] = ['label' => (string) $it['label'], 'cents' => (int) $it['cents']];
    }
    if ($b['travel_fee_cents'] !== null && (int) $b['travel_fee_cents'] > 0) {
        $lines[] = ['label' => travel_label($b), 'cents' => (int) $b['travel_fee_cents']];
    }
    if ((int) ($b['tax_cents'] ?? 0) > 0) $lines[] = ['label' => 'Sales tax', 'cents' => (int) $b['tax_cents'], 'kind' => 'tax'];
    return $lines;
}

/* When an invoice made today is due: today, because payment is due at booking (the client's
   rule, December 29, 2026). Only Book now, pay later, for residential real estate, gives
   more time (30 days), and Net 30 when that is switched on and the owner approved it.
   After a deposit the rest is due by the shoot; for a website, before it goes live. */
function invoice_due_day(array $b, DateTimeImmutable $today): string
{
    if (is_web($b)) return web_due_day($b, $today->format('Y-m-d'));
    $terms = $b['terms'] ?? '';
    if ($terms === 'paylater') {
        // a corrected invoice doesn't give more time than the first one did
        $before = row('SELECT due_on FROM invoices WHERE booking_id = ? AND terms = ? ORDER BY id LIMIT 1', [(int) $b['id'], 'paylater']);
        if ($before && $before['due_on'] >= $today->format('Y-m-d')) return $before['due_on'];
    }
    $days = $terms === 'paylater' ? paylater_days() : ($terms === 'net30' ? 30 : 0);
    $due = $today->modify('+' . $days . ' days')->format('Y-m-d');
    if (is_deposit($b)) return has_day($b) ? max($due, $b['day']) : REST_OPEN; // without a date: before delivery
    return $due;
}

/* Is it due on the day it was made? */
function due_at_booking(array $inv): bool { return $inv['due_on'] <= $inv['issued_on']; }

/* When it's due, as a sentence for the customer. */
function due_words(array $inv, array $b): string
{
    if (rest_open($inv)) return deposit_words($b, $inv);
    $first = is_web($b) && is_deposit($b) && (int) $inv['paid_cents'] < (int) $b['deposit_cents'];
    if ($first) return 'The first payment, ' . money(owed_now($b, $inv), true) . ', is due now. The rest is due before your website goes live.';
    if ((is_web($b) || $b['payment_method'] === 'contact') && $b['status'] !== 'pending' && due_at_booking($inv)) return 'Payment is due now.';
    return due_at_booking($inv) ? 'Payment is due at booking, so please pay it now.' : 'It\'s due by ' . short_day($inv['due_on']) . '.';
}

/* Makes a new invoice for the booking's current price. An earlier invoice is replaced
   (marked void) and what was already paid on it carries over. $plan: false when a payment
   is being saved, which plans the reminders itself afterwards. */
function create_invoice(array $b, string $by = 'the website', bool $plan = true): array
{
    if ($b['total_cents'] === null) throw new InvalidArgumentException('Set every amount in the price first.');
    if ((int) $b['total_cents'] <= 0) throw new InvalidArgumentException('The total is $0, so there is nothing to invoice.');
    $today = now_local();
    $issued = $today->format('Y-m-d');
    $due = invoice_due_day($b, $today);
    $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) setting('invoice_prefix', 'INV'))) ?: 'INV';
    $year = (int) $today->format('Y');
    $total = (int) $b['total_cents'];
    $id = (int) $b['id'];

    [$inv_id, $old] = with_lock('invoice', function () use ($b, $id, $issued, $due, $prefix, $year, $total) {
        $old = current_invoice($b);
        $seq = (int) (row('SELECT MAX(seq) AS m FROM invoices WHERE year = ?', [$year])['m'] ?? 0) + 1;
        $number = sprintf('%s-%d-%04d', $prefix, $year, $seq);
        while (row('SELECT id FROM invoices WHERE number = ?', [$number])) $number = sprintf('%s-%d-%04d', $prefix, $year, ++$seq);
        $carry = $old ? (int) $old['paid_cents'] : 0;
        if ($old) update('invoices', (int) $old['id'], ['status' => 'void', 'updated_at' => now_utc()]);
        $now = now_utc();
        $inv_id = insert('invoices', [
            'number' => $number,
            'year' => $year,
            'seq' => $seq,
            'booking_id' => $id,
            'status' => $carry >= $total ? 'paid' : 'open',
            'issued_on' => $issued,
            'due_on' => $due,
            'bill_name' => $b['name'],
            'bill_company' => $b['company'],
            'bill_email' => ($b['bill_email'] ?? '') ?: $b['email'],
            'bill_phone' => $b['phone'],
            'bill_address' => ($b['bill_address'] ?? '') ?: booking_address($b),
            'bill_ein' => $b['company_ein'] ?? null,
            'po_number' => $b['po_number'] ?? null,
            'terms' => $b['terms'] ?? 'standard',
            'tax_cents' => $b['tax_cents'] ?? null,
            'items' => json_encode(invoice_lines_for($b), JSON_UNESCAPED_UNICODE),
            'total_cents' => $total,
            'paid_cents' => $carry,
            'paid_at' => $carry >= $total ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if ($old) q('UPDATE payments SET invoice_id = ? WHERE invoice_id = ?', [$inv_id, (int) $old['id']]);
        return [$inv_id, $old];
    });

    $inv = invoice_by_id($inv_id);
    if (!in_array($b['payment_status'], ['verifying', 'processing', 'awaiting_transfer', 'refunded', 'disputed'], true)) {
        update('bookings', $id, ['payment_status' => settled_status($b), 'updated_at' => now_utc()]);
    }
    $when = $due === REST_OPEN ? 'due ' . kind_word($b, 'before delivery', 'before launch') : 'due ' . short_day($due);
    log_event($id, 'invoice', 'Invoice ' . $inv['number'] . ' for ' . money($total, true) . ', ' . $when . ', made by ' . $by
        . ($old ? ' (replaces ' . $old['number'] . ')' : '') . '.');
    run_note('invoice_create', 'invoice:' . $inv_id, ['booking' => $b, 'invoice' => $inv_id], 'successful', $inv['number'] . ', ' . money($total, true) . ', ' . $when . '.');
    if ($plan) crm_sync($id);
    return $inv;
}

/* Cancels an open invoice nobody has paid anything on (the booking was cancelled).
   It stays in the records, marked void. */
function void_invoice(array $b, string $why): void
{
    $inv = current_invoice($b);
    if (!$inv || $inv['status'] !== 'open' || (int) $inv['paid_cents'] > 0) return;
    update('invoices', (int) $inv['id'], ['status' => 'void', 'updated_at' => now_utc()]);
    log_event((int) $b['id'], 'invoice', 'Invoice ' . $inv['number'] . ' cancelled: ' . $why . '.');
    crm_sync((int) $b['id']);
}

function short_day(string $day): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $day, business_tz());
    return $d ? $d->format('M j, Y') : $day;
}

/* ---------- payments ---------- */
/* Saves one payment and updates the invoice. A payment with a reference that was
   already saved (Stripe can report the same payment twice) is skipped: returns null. */
function record_payment(array $b, int $amount, string $method, string $reference = '', string $note = '', string $by = ''): ?array
{
    $id = (int) $b['id'];
    return with_lock('payment', function () use ($b, $id, $amount, $method, $reference, $note, $by) {
        if ($reference !== '' && row('SELECT id FROM payments WHERE booking_id = ? AND reference = ?', [$id, $reference])) return null;
        $inv = current_invoice($b);
        $pid = insert('payments', [
            'booking_id' => $id,
            'invoice_id' => $inv ? (int) $inv['id'] : null,
            'amount_cents' => $amount,
            'method' => mb_substr($method, 0, 60),
            'reference' => $reference === '' ? null : mb_substr($reference, 0, 160),
            'note' => $note === '' ? null : mb_substr($note, 0, 300),
            'created_by' => $by === '' ? null : mb_substr($by, 0, 160),
            'created_at' => now_utc(),
        ]);
        // A refund is kept in the history but doesn't reopen the invoice.
        if ($inv && $amount > 0) {
            $paid = (int) $inv['paid_cents'] + $amount;
            $full = $paid >= (int) $inv['total_cents'];
            update('invoices', (int) $inv['id'], [
                'paid_cents' => $paid,
                'status' => $full ? 'paid' : 'open',
                'paid_at' => $full ? ($inv['paid_at'] ?: now_utc()) : null,
                'updated_at' => now_utc(),
            ] + (!$full && is_web($b) && is_deposit($b) && (int) $inv['paid_cents'] < (int) $b['deposit_cents'] && $paid >= (int) $b['deposit_cents'] ? ['due_on' => REST_OPEN] : [])); // the rest waits for the launch
        }
        return row('SELECT * FROM payments WHERE id = ?', [$pid]);
    });
}

function payments_of(int $booking_id): array
{
    return rows('SELECT * FROM payments WHERE booking_id = ? ORDER BY id', [$booking_id]);
}

/* Marks invoices that went past their due date, and back again when a due date moves. */
function sync_overdue(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $today = now_local()->format('Y-m-d');
    $late = rows("SELECT b.id, i.id AS invoice_id, i.number, i.due_on FROM bookings b JOIN invoices i ON i.booking_id = b.id AND i.status = 'open'
                   WHERE b.payment_status IN ('unpaid', 'pending', 'deposit_paid', 'failed') AND b.status <> 'cancelled' AND i.due_on < ?", [$today]);
    foreach ($late as $r) {
        q("UPDATE bookings SET payment_status = 'overdue' WHERE id = ?", [(int) $r['id']]);
        log_event((int) $r['id'], 'overdue', 'Invoice ' . $r['number'] . ' is past its due date.');
        $b = booking_by_id((int) $r['id']);
        $inv = invoice_by_id((int) $r['invoice_id']);
        if ($b && $inv) {
            notify_booking_alert('invoice_overdue', 'overdue:' . (int) $inv['id'] . ':' . $inv['due_on'], $b, 'Invoice overdue: ' . $inv['number'] . ', ' . $b['name'] . ', ' . money(owed_now($b, $inv), true),
                'Invoice ' . $inv['number'] . ' is overdue', ['It was due on ' . h(short_day($inv['due_on'])) . ' and ' . h(money(owed_now($b, $inv), true)) . ' is still owed.' . (auto_on('invoice_overdue') && since_crm($inv['created_at']) ? ' The customer gets reminders by email until it\'s paid.' : ' You can send a reminder from the order.')],
                ['Invoice' => $inv['number'] . ', due ' . short_day($inv['due_on']), 'Still owed' => money(owed_now($b, $inv), true)]);
        }
        crm_sync((int) $r['id']);
    }
    $back = rows("SELECT b.* FROM bookings b WHERE b.payment_status = 'overdue'
                   AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.booking_id = b.id AND i.status = 'open' AND i.due_on < ?)", [$today]);
    foreach ($back as $r) {
        q('UPDATE bookings SET payment_status = ? WHERE id = ?', [settled_status($r), (int) $r['id']]);
    }
}

/* ---------- emails ---------- */
function invoice_attachment(array $inv, array $b): array
{
    return [$inv['number'] . '.pdf', 'application/pdf', invoice_pdf($inv, $b)];
}

/* $b: its booking, which knows about a website's first payment. */
function invoice_rows(array $inv, array $b): array
{
    $rows = ['Invoice' => $inv['number'], 'Issued' => short_day($inv['issued_on'])];
    if ($inv['status'] !== 'paid') $rows['Due'] = due_day($inv);
    $rows['Total'] = money((int) $inv['total_cents'], true);
    if ((int) $inv['paid_cents'] > 0) $rows['Paid'] = money((int) $inv['paid_cents'], true);
    $now = owed_now($b, $inv);
    if ($now < invoice_balance($inv)) $rows += ['Due now, first payment' => money($now, true), 'Before launch' => money(invoice_balance($inv) - $now, true)];
    elseif ($inv['status'] !== 'paid') $rows['Amount due'] = money(invoice_balance($inv), true);
    return $rows;
}

/* ", by card, bank account or PayPal" for the ways that are on. */
function pay_online_words(array $pay): string
{
    $ways = array_values(array_filter([$pay['card'] ? 'card' : null, $pay['ach'] ? 'bank account' : null, $pay['paypal'] ? 'PayPal' : null]));
    return $ways ? ', by ' . (count($ways) > 1 ? implode(', ', array_slice($ways, 0, -1)) . ' or ' . end($ways) : $ways[0]) : '';
}

/* How the customer can pay, as short paragraphs for emails. */
function how_to_pay(array $b): array
{
    $out = [];
    $pay = pay_options();
    if ($pay['card'] || $pay['ach'] || $pay['paypal']) $out[] = 'Pay online with the button below' . pay_online_words($pay) . '.';
    $note = trim((string) setting('pay_instructions', ''));
    if ($note !== '') $out[] = nl2br(h($note));
    if (!$out) $out[] = 'To pay, reply to this email or call ' . h(setting('phone')) . '.';
    return $out;
}

/* Who an invoice is emailed to: the customer, and the billing email they gave. */
function bill_to(array $b): string { return $b['email'] . (!empty($b['bill_email']) ? ', ' . $b['bill_email'] : ''); }

/* Emails the invoice (as a PDF) to the customer. $kind: new, again, reminder (before it's
   due, or after when it's late), due (today), overdue, or final (a website is ready, and
   the rest of its price is due). $key names the event, so an
   automatic one goes out once. */
function send_invoice_email(array $b, array $inv, string $kind = 'new', ?string $key = null): bool
{
    $today = now_local()->format('Y-m-d');
    if ($kind === 'reminder' && $inv['due_on'] <= $today) $kind = $inv['due_on'] === $today ? 'due' : 'overdue';
    $remind = in_array($kind, ['reminder', 'due', 'overdue'], true);
    $terms = ['approved' => 'We approved your request to pay within 30 days (Net 30). ', 'declined' => 'We can\'t offer 30 days on this order, so our usual terms apply. '][$b['terms_status'] ?? ''] ?? '';
    if ($b['payment_method'] === 'paylater') $terms = 'With Book now, pay later you have until ' . short_day($inv['due_on']) . ' to pay it. ';
    elseif (due_at_booking($inv) || is_web($b)) $terms .= due_words($inv, $b) . ' ';
    $event = 'Your ' . order_word($b);
    $words = $kind === 'again' ? '' : $terms . ($b['status'] === 'confirmed' ? (is_web($b) && booking_starts($b) <= now_local() ? '' : $event . ' is confirmed.')
        : ($b['status'] === 'pending' ? $event . ' is confirmed when ' . (is_web($b) && is_deposit($b) ? 'the first payment arrives.' : 'this invoice is paid.') : ''));
    $ok = send_template(['reminder' => 'invoice_reminder', 'due' => 'invoice_due', 'overdue' => 'invoice_overdue', 'final' => 'web_final_payment'][$kind] ?? 'invoice_delivery', [
        'booking' => $b,
        'to' => bill_to($b),
        'vars' => ['how_to_pay' => ['html' => implode('<br><br>', how_to_pay($b))], 'payment' => trim($words)] + booking_vars($b, $inv),
        'rows' => invoice_rows($inv, $b) + (is_web($b) ? ['Website' => $b['package_name'] ?? $b['service_name']] : ['Shoot' => $b['service_name'] . (has_day($b) ? ', ' . short_day($b['day']) . ' at ' . nice_time($b['start_time']) : '')]),
        'button' => ['View and pay invoice', booking_link($b)],
        'key' => $key,
        'type' => 'invoice_' . $kind,
        'files' => ['invoice' => (int) $inv['id']],
    ]);
    if ($ok) update('invoices', (int) $inv['id'], [$remind ? 'reminded_at' : 'sent_at' => now_utc()]);
    log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? 'Emailed ' : 'Could not email ') . ($remind ? 'a reminder for ' : 'invoice ') . $inv['number'] . ' to ' . bill_to($b) . '.');
    return $ok;
}

/* ---------- the PDF ---------- */
function invoice_pdf(array $inv, array $b): string
{
    $pdf = new Pdf();
    $L = 50;
    $R = Pdf::W - 50;
    $black = [0, 0, 0];
    $white = [255, 255, 255];
    $grey = [105, 105, 105];
    $rule = [210, 210, 210];
    $shade = [242, 242, 242];
    $state = invoice_state($inv);
    $biz = (string) setting('business_name', 'Complete Drone Imagery');

    // Header: the logo on black, as on the website
    $pdf->rect(0, 0, Pdf::W, 120, $black);
    $logo = ROOT . '/admin/img/invoice-logo.jpg';
    if (!is_file($logo) || !$pdf->jpeg($logo, $L, 20, 125)) $pdf->text($L, 68, $biz, 16, true, $white);
    $pdf->text($R, 56, 'Invoice', 26, true, $white, 'right');
    $pdf->text($R, 78, $inv['number'], 12, false, $white, 'right');
    $now = owed_now($b, $inv);
    $part = $now < invoice_balance($inv); // a website's first payment is asked for, the rest comes before launch
    $stamp = ['open' => rest_open($inv) ? money(invoice_balance($inv), true) . ' due ' . rest_when($inv) : ($part ? 'First payment due ' . money($now, true) : 'Amount due ' . money(invoice_balance($inv), true)), 'overdue' => 'Overdue', 'paid' => 'Paid in full', 'void' => 'Replaced by a newer invoice'][$state];
    $pdf->text($R, 98, $stamp, 10, true, $white, 'right');

    // Billed to (left) and invoice details (right)
    $y = 158;
    $pdf->text($L, $y, 'Billed to', 9, false, $grey);
    $by = $y + 17;
    $pdf->text($L, $by, $inv['bill_name'], 11, true);
    $by += 15;
    foreach (array_filter([$inv['bill_company'], !empty($inv['bill_ein']) ? 'EIN ' . $inv['bill_ein'] : '', $inv['bill_email'], $inv['bill_phone']]) as $t) { $pdf->text($L, $by, $t, 10); $by += 14; }
    foreach ($pdf->wrap((string) $inv['bill_address'], 230, 10) as $t) { $pdf->text($L, $by, $t, 10); $by += 14; }

    $dx = 340;
    $details = [
        'Invoice number' => $inv['number'],
        'Issued' => short_day($inv['issued_on']),
    ];
    if ($state === 'paid') $details['Paid'] = local_day_of($inv['paid_at'] ?: $inv['updated_at']);
    else $details['Due'] = due_day($inv);
    $details += [
        'Terms' => ($inv['terms'] ?? '') === 'net30' ? 'Net 30' : (($inv['terms'] ?? '') === 'paylater' ? 'Book now, pay later' : (is_deposit($b) ? kind_word($b, 'Deposit, rest before delivery', 'First payment, rest before launch') : (due_at_booking($inv) ? ($b['payment_method'] === 'contact' ? 'Due now' : 'Due at booking') : 'Net ' . max(1, (int) ((strtotime($inv['due_on']) - strtotime($inv['issued_on'])) / 86400))))),
        'Booking' => $b['ref'],
    ];
    if (!empty($inv['po_number'])) $details['PO number'] = $inv['po_number'];
    $dy = $y;
    foreach ($details as $label => $value) {
        $pdf->text($dx, $dy, $label, 9, false, $grey);
        $pdf->text($R, $dy, $value, 10, $label === 'Invoice number', $black, 'right');
        $dy += 17;
    }
    $y = max($by, $dy) + 14;

    // The shoot, or the website and its first meeting
    $pdf->line($L, $y, $R, $y, 0.6, $rule);
    $y += 22;
    $pdf->text($L, $y, kind_word($b, 'Shoot', 'Website'), 9, false, $grey);
    $shoot = [
        $b['service_name'] . ($b['package_name'] ? ', ' . $b['package_name'] : '') . ($b['size_label'] ? ', ' . $b['size_label'] : ''),
        has_day($b) ? kind_word($b, '', 'First meeting: ') . nice_date($b['day']) . ' at ' . nice_time($b['start_time']) . ' Eastern Time' : '',
        kind_word($b, booking_address($b), ''),
    ];
    $sy = $y;
    foreach (array_filter($shoot) as $i => $t) {
        foreach ($pdf->wrap($t, $R - $L - 90, 10, $i === 0) as $line) { $pdf->text($L + 90, $sy, $line, 10, $i === 0); $sy += 14; }
    }
    $y = $sy + 14;

    // Lines
    $need = function (float $h) use (&$y, $pdf): void {
        if ($y + $h <= Pdf::H - 70) return;
        $pdf->addPage();
        $y = 60;
    };
    $pdf->rect($L, $y, $R - $L, 24, $shade);
    $pdf->text($L + 10, $y + 16, 'Description', 9, true);
    $pdf->text($R - 10, $y + 16, 'Amount', 9, true, $black, 'right');
    $y += 24;
    foreach (json_decode((string) $inv['items'], true) ?: [] as $it) {
        $wrapped = $pdf->wrap((string) $it['label'], $R - $L - 130, 10);
        $h = 12 + 14 * count($wrapped);
        $need($h);
        $ly = $y + 17;
        foreach ($wrapped as $line) { $pdf->text($L + 10, $ly, $line, 10); $ly += 14; }
        $pdf->text($R - 10, $y + 17, money((int) $it['cents'], true), 10, false, $black, 'right');
        $y += $h;
        $pdf->line($L, $y, $R, $y, 0.5, $rule);
    }

    // Totals
    $need(80);
    $y += 22;
    $tx = $R - 210;
    $pdf->text($tx, $y, 'Total', 10);
    $pdf->text($R - 10, $y, money((int) $inv['total_cents'], true), 10, false, $black, 'right');
    if ((int) $inv['paid_cents'] > 0) {
        $y += 18;
        $pdf->text($tx, $y, 'Paid', 10);
        $pdf->text($R - 10, $y, '-' . money((int) $inv['paid_cents'], true), 10, false, $black, 'right');
    }
    $y += 12;
    $pdf->rect($tx - 10, $y, $R - $tx + 10, 30, $black);
    $pdf->text($tx, $y + 20, $state === 'paid' ? 'Paid in full' : ($part ? 'First payment due' : (rest_open($inv) ? 'Due ' . rest_when($inv) : 'Amount due')), 11, true, $white);
    $pdf->text($R - 10, $y + 20, money($now, true), 12, true, $white, 'right');
    if ($part) {
        $y += 18;
        $pdf->text($tx, $y + 30, 'Rest, before launch', 10);
        $pdf->text($R - 10, $y + 30, money(invoice_balance($inv) - $now, true), 10, false, $black, 'right');
    }
    $y += 52;

    // Payments received
    $pays = $inv['status'] === 'void' ? [] : rows('SELECT * FROM payments WHERE invoice_id = ? ORDER BY id', [(int) $inv['id']]);
    if ($pays) {
        $need(40 + 16 * count($pays));
        $pdf->text($L, $y, 'Payments received', 10, true);
        $y += 18;
        foreach ($pays as $p) {
            $amount = (int) $p['amount_cents'];
            $pdf->text($L, $y, local_day_of($p['created_at']), 9, false, $grey);
            $pdf->text($L + 90, $y, ucfirst((string) $p['method']) . ($p['reference'] && !str_starts_with((string) $p['reference'], 'pi_') && !str_starts_with((string) $p['reference'], 'refund:') ? ', ' . $p['reference'] : ''), 9);
            $pdf->text($R - 10, $y, ($amount < 0 ? 'Refund ' : '') . money(abs($amount), true), 9, false, $black, 'right');
            $y += 16;
        }
        $y += 12;
    }

    // How to pay
    if ($state === 'open' || $state === 'overdue') {
        $how = [];
        $pay = pay_options();
        if ($pay['card'] || $pay['ach'] || $pay['paypal']) $how[] = 'Pay online' . pay_online_words($pay) . ': ' . booking_link($b);
        $note = trim((string) setting('pay_instructions', ''));
        if ($note !== '') $how[] = $note;
        if (!$how) $how[] = 'To pay, contact us at ' . setting('email') . ' or ' . setting('phone') . '.';
        $lines = [];
        foreach ($how as $t) foreach ($pdf->wrap($t, $R - $L, 9.5) as $l) $lines[] = $l;
        $need(26 + 13 * count($lines));
        $pdf->text($L, $y, 'How to pay', 10, true);
        $y += 17;
        foreach ($lines as $l) { $pdf->text($L, $y, $l, 9.5); $y += 13; }
    }

    // Footer on the last page
    $fy = Pdf::H - 46;
    $pdf->line($L, $fy - 14, $R, $fy - 14, 0.5, $rule);
    $site = parse_url(site_url(), PHP_URL_HOST) ?: '';
    $pdf->text($L, $fy, $biz, 9, true);
    $pdf->text($R, $fy, implode('    ', array_filter([setting('email'), setting('phone'), $site])), 9, false, $grey, 'right');
    $address = trim((string) setting('invoice_address', ''));
    if ($address !== '') $pdf->text($L, $fy + 13, str_replace(["\r\n", "\n"], ', ', $address), 8.5, false, $grey);
    $pdf->text($R, $fy + 13, 'Thank you for your business.', 8.5, false, $grey, 'right');

    return $pdf->output('Invoice ' . $inv['number']);
}

/* A stored UTC stamp as the business's local date. */
function local_day_of(?string $utc): string
{
    if (!$utc) return '';
    $d = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    return $d->setTimezone(business_tz())->format('M j, Y');
}
