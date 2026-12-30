<?php
/* PayPal tells us here what happened to a payment. Add this address to the app at
   developer.paypal.com with the events in PAYPAL_EVENTS (app/webhooks.php), and put the
   webhook's id in PAYPAL_WEBHOOK_ID. PayPal itself confirms each event is genuine. */
require __DIR__ . '/../app/api.php';

if (!is_post()) fail('Use POST.', 405);
if (!paypal_on()) fail('PayPal is not set up.', 404);
if (rate_limited('paypal_hook', 300, 600)) fail('Too many requests.', 429); // each one is checked with PayPal
$payload = file_get_contents('php://input') ?: '';
$event = json_decode($payload, true);
if (!is_array($event) || empty($event['id'])) fail('Bad request.', 400);
$key = 'paypal:' . mb_substr((string) $event['id'], 0, 110);
if (!paypal_verify_webhook($payload)) fail('Bad signature.', 400);
if (row('SELECT id FROM stripe_events WHERE id = ?', [$key])) json_out(['ok' => true, 'repeat' => true]);

paypal_event($event);

try { insert('stripe_events', ['id' => $key, 'received_at' => now_utc()]); }
catch (PDOException $e) { /* the same event arrived twice at once */ }
json_out(['ok' => true]);
