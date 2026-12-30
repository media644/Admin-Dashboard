<?php
/* Stripe tells us here what happened to a payment. The Go live page in the dashboard adds
   this address in Stripe (or add it there by hand with the events in STRIPE_EVENTS, and put
   its signing secret in STRIPE_WEBHOOK_SECRET). An event without a valid signature is refused,
   and each event is handled once. */
require __DIR__ . '/../app/api.php';
require_once __DIR__ . '/../app/golive.php';

if (!is_post()) fail('Use POST.', 405);
$payload = file_get_contents('php://input') ?: '';
$event = null;
foreach (stripe_hook_secrets() as $secret) $event ??= stripe_verify_webhook($payload, (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), $secret);
if (!$event || empty($event['id'])) fail('Bad signature.', 400);
if (row('SELECT id FROM stripe_events WHERE id = ?', [$event['id']])) json_out(['ok' => true, 'repeat' => true]);

stripe_event($event);

try { insert('stripe_events', ['id' => $event['id'], 'received_at' => now_utc()]); }
catch (PDOException $e) { /* the same event arrived twice at once; payments are saved once anyway */ }
json_out(['ok' => true]);
