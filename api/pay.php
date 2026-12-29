<?php
/* Paying online after ordering. JSON: {ref, t, method}.
   - An invoice or the rest after a deposit: card opens Stripe's page for what is due (it
     also takes bank accounts), paypal opens PayPal.
   - An order whose payment wasn't finished: the same.
   - An agreement that still has to be signed comes before any payment.
   - Method release: the customer went back to change the order, so this unpaid one is
     cancelled and its time freed. */
require __DIR__ . '/../app/api.php';

need_post();
if (rate_limited('pay', 15, 600)) fail('Too many requests. Wait a minute and try again.', 429);
$in = body_json();
$b = booking_by_ref((string) ($in['ref'] ?? ''), (string) ($in['t'] ?? ''));
if (!$b) fail('We couldn\'t find that booking.', 404);
$method = (string) ($in['method'] ?? 'card');
$id = (int) $b['id'];
if ($method === 'release' && $b['status'] === 'cancelled') json_out(['ok' => true, 'redirect' => null]);
if ($b['status'] === 'cancelled') fail('This booking was cancelled. Please contact us.', 409);
if ($method !== 'release' && agreement_due($b)) fail('Please read and sign the agreement first. Then you can pay.', 409);
$opt = pay_options();

// A payment started earlier may have gone through after all: then nothing is replaced.
if ($b['payment_status'] !== 'paid') $b = $b['payment_method'] === 'paypal' && $b['status'] === 'pending' ? paypal_capture($b) : check_checkout($b, (string) $b['stripe_session_id']);
if ($b['payment_status'] === 'paid') json_out(['ok' => true, 'redirect' => null, 'paid' => true]);
if ($b['payment_status'] === 'processing') json_out(['ok' => true, 'redirect' => null, 'paid' => true]);

$pay_page = function (array $b, ?array $inv) use ($method, $opt, $id): never {
    if ($method === 'paypal' && $opt['paypal']) {
        [$order, $url] = paypal_order_for($b, booking_due_now($b));
        update('bookings', $id, ['paypal_order_id' => $order, 'updated_at' => now_utc()] + ($inv ? [] : ['payment_method' => 'paypal', 'payment_status' => 'pending']));
        log_event($id, 'checkout', 'Customer opened PayPal for ' . money(booking_due_now($b), true) . '.');
        json_out(['ok' => true, 'redirect' => $url]);
    }
    if ($method !== 'card' || !($opt['card'] || $opt['ach'])) fail('That way to pay isn\'t available right now. Please contact us.', 409);
    $session = stripe_checkout_for($b, time(), $inv);
    update('bookings', $id, ['stripe_session_id' => $session['id'], 'updated_at' => now_utc()] + ($inv ? [] : ['payment_status' => 'pending'] + ($b['payment_method'] === 'paypal' ? ['payment_method' => 'card'] : [])));
    log_event($id, 'checkout', 'Customer opened Stripe\'s payment page for ' . money(booking_due_now($b), true) . '.');
    json_out(['ok' => true, 'redirect' => $session['url']]);
};

$waiting = $b['status'] === 'pending' && in_array($b['payment_method'], HELD_WAYS, true) && !in_array($b['payment_status'], ['deposit_paid', 'paid'], true);
if (!$waiting) {
    if ($method === 'release') fail('This booking can\'t be changed here. Please contact us.', 409);
    if (in_array($b['payment_status'], ['refunded', 'disputed'], true) || ($b['terms_status'] ?? '') === 'requested' || booking_due_now($b) <= 0) fail('There is nothing to pay on this booking right now.', 409);
    $inv = current_invoice($b);
    // a transfer that never came can be paid online instead: the bank details stop working
    if (!$inv && $b['payment_status'] !== 'paid') {
        stripe_cancel_payment($b['stripe_session_id']);
        $inv = create_invoice($b);
        $b = booking_by_id($id);
    }
    $pay_page($b, $inv);
}

if ($method === 'release') {
    stripe_cancel_payment($b['stripe_session_id']);
    $b = check_checkout($b, (string) $b['stripe_session_id']); // paid in the same moment?
    if (in_array($b['payment_status'], ['paid', 'deposit_paid', 'processing'], true)) json_out(['ok' => true, 'redirect' => null, 'paid' => true]);
    expire_booking($b, 'The customer went back to change the order before paying, so this one was cancelled.', false);
    json_out(['ok' => true, 'redirect' => null]);
}
if ($method === 'invoice' && (!$opt['invoice'] || (is_deposit($b) && !is_web($b)))) fail('Paying by invoice isn\'t available for this order. Please contact us.', 409);

// The time is held for 40 minutes; after that, check it's still free before holding it again.
$taken = with_booking_lock(function () use ($b, $method, $id) {
    $held = $b['hold_until'] && $b['hold_until'] > now_utc();
    if (!$held && !in_array($b['start_time'], open_times($b['day'], (int) $b['duration_minutes'], $id), true)) return true;
    update('bookings', $id, $method === 'invoice'
        ? ['payment_method' => 'invoice', 'payment_status' => 'unpaid', 'status' => 'pending', 'hold_until' => null, 'updated_at' => now_utc()]
        : ['hold_until' => gmdate('Y-m-d H:i:s', time() + HOLD_SECONDS), 'updated_at' => now_utc()]);
    return false;
});
// the payment started before is replaced, so it can't also be paid
stripe_cancel_payment($b['stripe_session_id']);
if ($taken) {
    expire_booking($b, 'The customer came back to pay after the hold ran out, and the time had been booked by someone else, so this booking was cancelled.');
    fail('Sorry, that time was booked by someone else while payment was open. Please book a new time.', 409);
}
$b = booking_by_id($id);
if ($method !== 'invoice') $pay_page($b, null);
log_event($id, 'switched', 'Customer chose to pay by invoice instead.');
after_booking($b);
json_out(['ok' => true, 'redirect' => null]);
