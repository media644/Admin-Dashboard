<?php
/* Stripe tells us here when a payment or invoice changes. Add this address in Stripe,
   Developers, Webhooks, with the events: checkout.session.completed,
   checkout.session.async_payment_succeeded, checkout.session.expired, invoice.paid,
   invoice.payment_failed, invoice.voided, charge.refunded. Put its signing secret in
   STRIPE_WEBHOOK_SECRET. */
require __DIR__ . '/../app/api.php';

if (!is_post()) fail('Use POST.', 405);
$payload = file_get_contents('php://input') ?: '';
$event = stripe_verify_webhook($payload, (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), (string) cfg('STRIPE_WEBHOOK_SECRET', ''));
if (!$event) fail('Bad signature.', 400);

// Each event is handled once, even if Stripe sends it again.
if (row('SELECT id FROM stripe_events WHERE id = ?', [$event['id']])) json_out(['ok' => true, 'repeat' => true]);

$obj = $event['data']['object'] ?? [];
$ref = $obj['metadata']['booking_ref'] ?? ($obj['client_reference_id'] ?? null);
$b = $ref ? row('SELECT * FROM bookings WHERE ref = ?', [$ref]) : null;
if (!$b && !empty($obj['id'])) {
    $b = row('SELECT * FROM bookings WHERE stripe_session_id = ? OR stripe_invoice_id = ?', [$obj['id'], $obj['id']]);
}
if (!$b && ($event['type'] === 'charge.refunded') && !empty($obj['payment_intent'])) {
    // Refunds carry the payment, not the booking: look the booking up through Checkout.
    try {
        $s = stripe('GET', 'checkout/sessions', ['payment_intent' => $obj['payment_intent'], 'limit' => 1]);
        $r = $s['data'][0]['client_reference_id'] ?? null;
        if ($r) $b = row('SELECT * FROM bookings WHERE ref = ?', [$r]);
    } catch (Throwable $e) {}
}

if ($b) {
    $id = (int) $b['id'];
    switch ($event['type']) {
        case 'checkout.session.completed':
        case 'checkout.session.async_payment_succeeded':
            if (($obj['payment_status'] ?? '') === 'paid') mark_paid($b, 'card, Stripe Checkout');
            break;
        case 'checkout.session.expired':
            if ($b['payment_status'] !== 'paid' && $b['status'] === 'pending' && $b['stripe_session_id'] === $obj['id']) {
                update('bookings', $id, ['status' => 'cancelled', 'hold_until' => null, 'updated_at' => now_utc()]);
                log_event($id, 'released', 'Card payment wasn\'t finished in time, so the booking was cancelled and the time released.');
            }
            break;
        case 'invoice.paid':
            update('bookings', $id, ['invoice_url' => $obj['hosted_invoice_url'] ?? $b['invoice_url'], 'invoice_pdf' => $obj['invoice_pdf'] ?? $b['invoice_pdf']]);
            mark_paid(booking_by_id($id), 'Stripe invoice');
            break;
        case 'invoice.payment_failed':
            update('bookings', $id, ['payment_status' => 'failed', 'updated_at' => now_utc()]);
            log_event($id, 'payment_failed', 'An invoice payment attempt failed.');
            break;
        case 'invoice.voided':
            if ($b['payment_status'] !== 'paid') update('bookings', $id, ['payment_status' => 'unpaid', 'updated_at' => now_utc()]);
            log_event($id, 'invoice_voided', 'The Stripe invoice was voided.');
            break;
        case 'charge.refunded':
            $full = ($obj['amount_refunded'] ?? 0) >= ($obj['amount'] ?? PHP_INT_MAX);
            if ($full) update('bookings', $id, ['payment_status' => 'refunded', 'updated_at' => now_utc()]);
            log_event($id, 'refund', ($full ? 'Refunded in full: ' : 'Partly refunded: ') . money((int) ($obj['amount_refunded'] ?? 0), true) . '.');
            break;
    }
}

insert('stripe_events', ['id' => $event['id'], 'received_at' => now_utc()]);
json_out(['ok' => true]);
