<?php
/* Stripe tells us here when a card payment finishes or is refunded. Add this address in
   Stripe, Developers, Webhooks, with the events: payment_intent.succeeded,
   payment_intent.payment_failed, checkout.session.completed,
   checkout.session.async_payment_succeeded, checkout.session.async_payment_failed,
   checkout.session.expired and charge.refunded. Put its signing secret in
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
    $b = row('SELECT * FROM bookings WHERE stripe_session_id = ?', [$obj['id']]);
}
if (!$b && ($event['type'] === 'charge.refunded') && !empty($obj['payment_intent'])) {
    // Refunds carry the payment, not the booking: a payment made on the booking page is
    // saved on the booking; one made on Stripe Checkout is found through its session.
    $b = row('SELECT * FROM bookings WHERE stripe_session_id = ?', [$obj['payment_intent']]);
}
if (!$b && ($event['type'] === 'charge.refunded') && !empty($obj['payment_intent'])) {
    try {
        $s = stripe('GET', 'checkout/sessions', ['payment_intent' => $obj['payment_intent'], 'limit' => 1]);
        $r = $s['data'][0]['client_reference_id'] ?? null;
        if ($r) $b = row('SELECT * FROM bookings WHERE ref = ?', [$r]);
    } catch (Throwable $e) {}
}

if ($b) {
    $id = (int) $b['id'];
    switch ($event['type']) {
        case 'payment_intent.succeeded':
            // Paid with the card fields on the booking page (Checkout payments carry the same
            // payment id, so a payment is never counted twice).
            mark_paid($b, 'card, Stripe', (string) $obj['id'], isset($obj['amount_received']) ? (int) $obj['amount_received'] : null);
            break;
        case 'payment_intent.payment_failed':
            if ($b['payment_status'] !== 'paid') {
                $why = (string) ($obj['last_payment_error']['message'] ?? '');
                log_event($id, 'payment_failed', 'A card payment didn\'t go through' . ($why !== '' ? ': ' . $why : '.'));
                notify_booking_alert('payment_problem', 'stripe:' . $event['id'], $b, 'Card payment failed: ' . $b['ref'] . ', ' . $b['name'],
                    'A card payment didn\'t go through', ['Stripe declined a card payment for booking ' . h($b['ref']) . '. The customer can try again on the booking page.'],
                    $why !== '' ? ['Reason from Stripe' => $why] : []);
            }
            break;
        case 'checkout.session.completed':
        case 'checkout.session.async_payment_succeeded':
            if (($obj['payment_status'] ?? '') === 'paid') {
                mark_paid($b, 'card, Stripe', (string) ($obj['payment_intent'] ?? $obj['id']), isset($obj['amount_total']) ? (int) $obj['amount_total'] : null);
            }
            break;
        case 'checkout.session.async_payment_failed':
            if ($b['payment_status'] !== 'paid') {
                update('bookings', $id, ['payment_status' => 'failed', 'updated_at' => now_utc()]);
                log_event($id, 'payment_failed', 'A bank payment through Stripe failed.');
                notify_booking_alert('payment_problem', 'stripe:' . $event['id'], $b, 'Bank payment failed: ' . $b['ref'] . ', ' . $b['name'],
                    'A bank payment failed', ['A bank payment through Stripe for booking ' . h($b['ref']) . ' failed. The booking is marked "Payment failed".']);
            }
            break;
        case 'checkout.session.expired':
            if ($b['payment_status'] !== 'paid' && $b['status'] === 'pending' && $b['payment_method'] === 'card' && $b['stripe_session_id'] === $obj['id']) {
                update('bookings', $id, ['status' => 'cancelled', 'payment_status' => 'unpaid', 'hold_until' => null, 'updated_at' => now_utc()]);
                log_event($id, 'released', 'Card payment wasn\'t finished in time, so the booking was cancelled and the time released.');
                notify_cancelled_unpaid($b, 'The customer opened Stripe\'s payment page but didn\'t pay in time, so the booking was cancelled and its time released.');
            }
            break;
        case 'charge.refunded':
            // amount_refunded is the running total for this charge: save only what's new
            $key = 'refund:' . ($obj['id'] ?? '');
            $total = (int) ($obj['amount_refunded'] ?? 0);
            $before = -(int) (row('SELECT SUM(amount_cents) AS s FROM payments WHERE booking_id = ? AND reference LIKE ?', [$id, $key . '%'])['s'] ?? 0);
            if ($total > $before) {
                record_payment($b, -($total - $before), 'refund, Stripe', $key . ':' . $total);
                $full = $total >= (int) ($obj['amount'] ?? PHP_INT_MAX);
                if ($full) update('bookings', $id, ['payment_status' => 'refunded', 'updated_at' => now_utc()]);
                log_event($id, 'refund', ($full ? 'Refunded in full: ' : 'Partly refunded: ') . money($total - $before, true) . '.');
                notify_booking_alert('payment_problem', 'stripe:' . $event['id'], $b, ($full ? 'Refunded: ' : 'Part refund: ') . money($total - $before, true) . ' for ' . $b['ref'] . ', ' . $b['name'],
                    $full ? 'A payment was refunded in full' : 'A payment was partly refunded', [h(money($total - $before, true)) . ' was refunded in Stripe for booking ' . h($b['ref']) . '.']);
            }
            break;
    }
}

insert('stripe_events', ['id' => $event['id'], 'received_at' => now_utc()]);
json_out(['ok' => true]);
