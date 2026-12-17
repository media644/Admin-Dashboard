<?php
/* Creates a booking from the booking form (JSON). Card: returns a Stripe payment the page
   pays with Stripe's card fields (in_page), or a Stripe Checkout page to go to. Invoice:
   the confirmation. */
require __DIR__ . '/../app/api.php';

need_post();
$in = body_json();
if (!empty($in['website'])) fail('Your booking could not be sent.', 400); // filled only by bots
if (rate_limited('book', 8, 3600)) fail('Too many bookings from this connection. Please call or email us.', 429);

$b = create_booking($in);
try {
    $next = after_booking($b, !empty($in['in_page']) && stripe_publishable_key() !== '');
} catch (Throwable $e) {
    // Stripe couldn't start the payment: release the time and say so.
    update('bookings', (int) $b['id'], ['status' => 'cancelled', 'hold_until' => null, 'updated_at' => now_utc()]);
    log_event((int) $b['id'], 'payment_error', 'Could not start card payment: ' . $e->getMessage());
    error_log('Checkout failed for ' . $b['ref'] . ': ' . $e->getMessage());
    fail('Online payment isn\'t available right now. Choose to pay by invoice, or try again in a few minutes.', 502);
}
json_out(['ok' => true, 'ref' => $b['ref'], 'token' => $b['token'], 'redirect' => $next['redirect'], 'client_secret' => $next['client_secret'] ?? null, 'amount' => $next['amount'] ?? null]);
