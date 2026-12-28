<?php
/* A customer's own booking, for the confirmation screen: ?ref=CDI-XXXXXX&t=token
   (&paid=pi_... or cs_... after paying on the page or on Stripe's page, &paypal=1 after
   coming back from PayPal). */
require __DIR__ . '/../app/api.php';

if (rate_limited('booking', 120, 600)) fail('Too many requests. Wait a minute and try again.', 429);
$b = booking_by_ref((string) ($_GET['ref'] ?? ''), (string) ($_GET['t'] ?? ''));
if (!$b) fail('We couldn\'t find that booking. Check the link in your email.', 404);
if (!empty($_GET['paid'])) $b = check_checkout($b, (string) $_GET['paid']);
if (!empty($_GET['paypal']) && $b['payment_status'] !== 'paid') $b = paypal_capture($b);
sync_overdue();
release_stale_holds();
run_due_jobs_later();
$b = booking_by_id((int) $b['id']);
invoice_seen(current_invoice($b));
// back from signing: ask how it stands instead of waiting for the webhook
$a = agreement_of($b);
if ($a && in_array($a['status'], ['sent', 'viewed'], true) && (string) $a['checked_at'] < gmdate('Y-m-d H:i:s', time() - 60)) {
    try { agreement_check($a); } catch (Throwable $e) { error_log('Agreement check: ' . $e->getMessage()); }
}
json_out(['ok' => true, 'booking' => booking_public($b)]);
