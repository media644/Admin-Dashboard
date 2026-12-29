<?php
/* Places an order from the booking form (JSON). Card and bank account: returns a Stripe
   payment the page pays with Stripe's fields (in_page), or a Stripe page to go to.
   With scan, the address for a QR code: the customer pays on a phone.
   PayPal: a PayPal page to go to. Transfer, pay later and invoice: finished.
   With a final price the order carries the customer's signature on the agreement (sign).
   The browser sends the total it showed (expect), so nobody pays an amount they haven't
   seen, and a request_id, so an order sent twice is made once. */
require __DIR__ . '/../app/api.php';

need_post();
$in = body_json();
if (!empty($in['website'])) fail('Your booking could not be sent.', 400); // filled only by bots
if (rate_limited('book', 12, 3600)) fail('Too many bookings from this connection. Please call or email us.', 429);

$in_page = !empty($in['in_page']) && stripe_publishable_key() !== '';
$scan = !empty($in['scan']) && ($in['payment'] ?? '') === 'card' && pay_options()['scan']; // a QR code to pay on a phone
$b = booking_by_request((string) ($in['request_id'] ?? ''));
if ($b && $b['status'] !== 'cancelled') {
    $next = resume_booking($b, $scan);
} else {
    if ($b) unset($in['request_id']);
    try {
        $b = create_booking($in);
    } catch (PriceChanged $e) {
        fail($e->getMessage(), 409, ['code' => 'price_changed']);
    }
    try {
        $next = after_booking($b, $in_page, $scan);
    } catch (Throwable $e) {
        // the payment couldn't start: release the time and say so
        update('bookings', (int) $b['id'], ['status' => 'cancelled', 'payment_status' => 'failed', 'hold_until' => null, 'updated_at' => now_utc()]);
        log_event((int) $b['id'], 'payment_error', 'Could not start the payment (' . pay_way_label($b['payment_method']) . '): ' . $e->getMessage());
        crm_sync((int) $b['id']);
        error_log('Payment failed to start for ' . $b['ref'] . ': ' . $e->getMessage());
        fail(pay_way_label($b['payment_method']) . ' isn\'t available right now. Choose another way to pay, or try again in a few minutes.', 502);
    }
}
json_out(['ok' => true, 'ref' => $b['ref'], 'token' => $b['token'], 'redirect' => $next['redirect'], 'client_secret' => $next['client_secret'] ?? null, 'amount' => $next['amount'] ?? null, 'link' => $next['link'] ?? null]);
