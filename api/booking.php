<?php
/* A customer's own booking, for the confirmation screen: ?ref=CDI-XXXXXX&t=token
   (&paid=pi_... or cs_... after paying by card on the page or on Stripe Checkout). */
require __DIR__ . '/../app/api.php';

if (rate_limited('booking', 120, 600)) fail('Too many requests. Wait a minute and try again.', 429);
$b = booking_by_ref((string) ($_GET['ref'] ?? ''), (string) ($_GET['t'] ?? ''));
if (!$b) fail('We couldn\'t find that booking. Check the link in your email.', 404);
if (!empty($_GET['paid'])) $b = check_checkout($b, (string) $_GET['paid']);
sync_overdue();
release_stale_card_holds();
json_out(['ok' => true, 'booking' => booking_public(booking_by_id((int) $b['id']))]);
