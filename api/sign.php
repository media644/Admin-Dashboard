<?php
/* Signs the agreement of an order that is already placed, from the customer's own link
   (its price was set later, or a new signature was asked for). JSON:
   {ref, t, sign: {image, way, title, agree}}. New orders are signed in book.php. */
require __DIR__ . '/../app/api.php';

need_post();
if (rate_limited('sign', 12, 600)) fail('Too many requests. Wait a minute and try again.', 429);
$in = body_json();
$b = booking_by_ref((string) ($in['ref'] ?? ''), (string) ($in['t'] ?? ''));
if (!$b) fail('We couldn\'t find that booking.', 404);
// signed on what the customer saw: another price or date meanwhile, and they look again first
if (isset($in['seen']) && is_array($in['seen'])) {
    $now = agreement_facts($b);
    foreach (['services', 'place', 'day', 'time', 'amount'] as $k) if ((string) ($in['seen'][$k] ?? '') !== $now[$k]) fail('The order changed a moment ago. Check the agreement, then sign it again.', 409);
}
agreement_sign_order($b, signature_from($in, true, is_web($b)));
json_out(['ok' => true, 'booking' => booking_public(booking_by_id((int) $b['id']))]);
