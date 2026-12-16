<?php
/* For a card booking that wasn't paid (the customer left Stripe Checkout): start a new
   card payment, or switch the booking to an invoice. JSON: {ref, t, method}. */
require __DIR__ . '/../app/api.php';

need_post();
if (rate_limited('pay', 10, 600)) fail('Too many requests. Wait a minute and try again.', 429);
$in = body_json();
$b = booking_by_ref((string) ($in['ref'] ?? ''), (string) ($in['t'] ?? ''));
if (!$b) fail('We couldn\'t find that booking.', 404);
if ($b['payment_status'] === 'paid') json_out(['ok' => true, 'redirect' => null]);
if ($b['payment_method'] !== 'card' || $b['status'] !== 'pending') fail('This booking can\'t be paid online. Please contact us.', 409);

$method = (string) ($in['method'] ?? 'card');
$pay = catalog()['payments'];
if ($method === 'invoice' && !$pay['invoice']) fail('Paying by invoice isn\'t available. Please contact us.', 409);
if ($method === 'card' && !$pay['card']) fail('Online payment isn\'t available right now. Choose to pay by invoice.', 409);

// The time is held for 40 minutes; after that, check it's still free before holding it again.
$taken = with_booking_lock(function () use ($b, $method) {
    $held = $b['hold_until'] && $b['hold_until'] > now_utc();
    if (!$held && !in_array($b['start_time'], open_times($b['day'], (int) $b['duration_minutes'], (int) $b['id']), true)) {
        update('bookings', (int) $b['id'], ['status' => 'cancelled', 'hold_until' => null, 'updated_at' => now_utc()]);
        log_event((int) $b['id'], 'released', 'Payment wasn\'t finished and the time was taken by another booking.');
        return true;
    }
    if ($method === 'card') {
        update('bookings', (int) $b['id'], ['hold_until' => gmdate('Y-m-d H:i:s', time() + 40 * 60), 'updated_at' => now_utc()]);
    } else {
        update('bookings', (int) $b['id'], ['payment_method' => 'invoice', 'status' => 'confirmed', 'hold_until' => null, 'updated_at' => now_utc()]);
    }
    return false;
});
if ($taken) fail('Sorry, that time was booked by someone else while payment was open. Please book a new time.', 409);

$b = booking_by_id((int) $b['id']);
if ($method === 'card') {
    $session = stripe_checkout_for($b, time());
    update('bookings', (int) $b['id'], ['stripe_session_id' => $session['id'], 'updated_at' => now_utc()]);
    json_out(['ok' => true, 'redirect' => $session['url']]);
}
log_event((int) $b['id'], 'switched', 'Customer chose to pay by invoice instead.');
after_booking($b);
json_out(['ok' => true, 'redirect' => null]);
